<?php
/**
 * TackQuote for Zen Cart: the size and color grid, ready to use, or null while it is off.
 *
 * It is on when the seller turned it on, the quote button is on, TackQuote still accepts the
 * saved key, and this TackQuote has the grid (its ping says so).
 */

if (!function_exists('tack_quote_option_grid')) {
    /** @return TackOptionGrid|null */
    function tack_quote_option_grid()
    {
        if (!defined('TACK_ENABLE_WIDGET') || TACK_ENABLE_WIDGET !== 'true' || tack_quote_key_revoked()) {
            return null;
        }
        $grid = tack_quote_option_grid_service();

        return $grid !== null && TackOptionGrid::isEnabled() && $grid->isSupported() ? $grid : null;
    }

    /**
     * The grid's own code without asking whether the grid is on: a quote request made from it
     * is still read when it was switched off a moment ago.
     *
     * @return TackOptionGrid|null null without a key
     */
    function tack_quote_option_grid_service()
    {
        if (!defined('TACK_API_KEY') || TACK_API_KEY === '') {
            return null;
        }
        require_once DIR_FS_CATALOG . 'includes/classes/tack_api_client.php';
        require_once DIR_FS_CATALOG . 'includes/classes/tack_option_grid.php';
        $url = defined('TACK_API_URL') && TACK_API_URL !== '' ? TACK_API_URL : 'https://api.tackquote.com/v1';

        return new TackOptionGrid(new TackApiClient($url, TACK_API_KEY), $url . '|' . TACK_API_KEY);
    }

    /**
     * May this visitor send another quote request? 30 in ten minutes: a buyer may ask for one product after another.
     *
     * @return bool
     */
    function tack_quote_within_limit()
    {
        $sent = isset($_SESSION['tack_quote_sent']) && is_array($_SESSION['tack_quote_sent']) ? $_SESSION['tack_quote_sent'] : array();
        $now = time();
        $sent = array_values(array_filter($sent, function ($at) use ($now) {
            return is_int($at) && $now - $at < 600;
        }));
        $may = count($sent) < 30 && tack_quote_address_within_limit();
        if ($may) {
            $sent[] = $now;
        }
        $_SESSION['tack_quote_sent'] = $sent;

        return $may;
    }

    /**
     * The same by address, for a script that sends no session cookie: 120 in ten minutes, as an
     * office shares one. Kept in the store's cache folder as a keyed hash, and dropped by the
     * first request after the ten minutes. Not counted: a private address, which is the store's
     * own proxy and so every shopper, and a store whose cache folder cannot be written.
     *
     * @return bool
     */
    function tack_quote_address_within_limit()
    {
        $address = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || !defined('TACK_API_KEY') || !defined('DIR_FS_SQL_CACHE') || !is_dir(DIR_FS_SQL_CACHE)) {
            return true;
        }
        $handle = @fopen(rtrim(DIR_FS_SQL_CACHE, '/') . '/tack_quote_sent.json', 'c+');
        if (!$handle) {
            return true;
        }
        // One visitor can have every address of an IPv6 network (/64).
        $packed = inet_pton($address);
        $who = hash_hmac('sha256', strlen($packed) === 16 ? substr($packed, 0, 8) : $packed, TACK_API_KEY);
        flock($handle, LOCK_EX);
        $kept = json_decode((string) stream_get_contents($handle), true);
        $now = time();
        $kept = array_filter(is_array($kept) ? $kept : array(), function ($one) use ($now) {
            return isset($one['until'], $one['sent']) && (int) $one['until'] > $now;
        });
        $mine = isset($kept[$who]) ? $kept[$who] : array('until' => $now + 600, 'sent' => 0);
        $may = (int) $mine['sent'] < 120;
        if ($may) {
            $mine['sent'] = (int) $mine['sent'] + 1;
            $kept[$who] = $mine;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($kept));
        }
        fclose($handle);

        return $may;
    }
}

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
        $may = count($sent) < 30;
        if ($may) {
            $sent[] = $now;
        }
        $_SESSION['tack_quote_sent'] = $sent;

        return $may;
    }
}

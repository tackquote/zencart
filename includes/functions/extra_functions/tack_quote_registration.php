<?php
/**
 * TackQuote for Zen Cart: the registration policy and the revoked-key flag (lane n10).
 *
 * Both are kept in the `configuration` table in hidden group 6 (core's group for module
 * internals), like the General forms list, because a storefront request must see what an
 * earlier one learned. Zen Cart defines every configuration key as a constant on the next
 * page load.
 *
 *   TACK_KEY_REVOKED           the hash of a key TackQuote refused (401 api_key_invalid);
 *                              the button is hidden while it matches TACK_API_KEY. A
 *                              successful Test connection clears it, and a new key starts
 *                              clean because its hash differs.
 *   TACK_REGISTRATION_POLICY   the last registration-config answer (JSON, '' = none), and
 *   TACK_REGISTRATION_UNTIL    when it must be fetched again (unix time).
 *
 * zc_install/uninstall.sql deletes all three.
 */

if (!function_exists('tack_quote_config_write')) {
    /**
     * Insert or update one hidden configuration value.
     *
     * @param string $key
     * @param string $value
     */
    function tack_quote_config_write($key, $value)
    {
        global $db;
        if (!is_object($db) || !defined('TABLE_CONFIGURATION')) {
            return;
        }
        $row = $db->Execute(
            "SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . zen_db_input((string) $key) . "' LIMIT 1",
            // Zen Cart answers a SELECT it has run before in this request from memory: a second
            // write of the same new key would be a second INSERT.
            false,
            false,
            0,
            true
        );
        if ($row->EOF) {
            $db->Execute(
                "INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added)"
                . " VALUES ('TackQuote (internal)', '" . zen_db_input((string) $key) . "', '"
                . zen_db_input((string) $value) . "', 'Written by the TackQuote module.', 6, 0, now())"
            );
        } else {
            $db->Execute(
                "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . zen_db_input((string) $value)
                . "', last_modified = now() WHERE configuration_key = '" . zen_db_input((string) $key) . "'"
            );
        }
    }

    /**
     * Whether TackQuote refused the saved key.
     *
     * @return bool
     */
    function tack_quote_key_revoked()
    {
        if (!defined('TACK_API_KEY') || TACK_API_KEY === '' || !defined('TACK_KEY_REVOKED') || TACK_KEY_REVOKED === '') {
            return false;
        }
        require_once DIR_FS_CATALOG . 'includes/classes/tack_registration_form.php';

        return hash_equals(TackRegistrationForm::revokedMarker(TACK_API_KEY), (string) TACK_KEY_REVOKED);
    }

    /** @param string $apiKey */
    function tack_quote_mark_key_revoked($apiKey)
    {
        require_once DIR_FS_CATALOG . 'includes/classes/tack_registration_form.php';
        tack_quote_config_write('TACK_KEY_REVOKED', TackRegistrationForm::revokedMarker($apiKey));
    }

    function tack_quote_clear_key_revoked()
    {
        if (defined('TACK_KEY_REVOKED') && TACK_KEY_REVOKED !== '') {
            tack_quote_config_write('TACK_KEY_REVOKED', '');
        }
    }

    /**
     * The seller's registration policy, fetched at most every TackRegistrationForm::TTL
     * seconds. A failed fetch is kept for the same time, so a TackQuote that is down is not
     * asked on every product page.
     *
     * @return array|null
     */
    function tack_quote_registration_policy()
    {
        if (!defined('TACK_API_KEY') || TACK_API_KEY === '') {
            return null;
        }
        require_once DIR_FS_CATALOG . 'includes/classes/tack_registration_form.php';
        if (defined('TACK_REGISTRATION_UNTIL') && (int) TACK_REGISTRATION_UNTIL > time() && defined('TACK_REGISTRATION_POLICY')) {
            $saved = json_decode((string) TACK_REGISTRATION_POLICY, true);

            return is_array($saved) ? $saved : null;
        }
        require_once DIR_FS_CATALOG . 'includes/classes/tack_api_client.php';
        $client = new TackApiClient(defined('TACK_API_URL') ? TACK_API_URL : 'https://api.tackquote.com/v1', TACK_API_KEY);
        $policy = $client->getRegistrationConfig();
        tack_quote_config_write('TACK_REGISTRATION_POLICY', is_array($policy) ? (string) json_encode($policy) : '');
        tack_quote_config_write('TACK_REGISTRATION_UNTIL', (string) (time() + TackRegistrationForm::TTL));

        return $policy;
    }
}

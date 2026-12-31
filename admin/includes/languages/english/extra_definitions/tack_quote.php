<?php
/**
 * TackQuote for Zen Cart: admin text.
 *
 * A plain define() file, not a `lang.*.php` array: Zen Cart 2.x still loads every
 * non-`lang.` file in admin extra_definitions/ (AdminFilesLanguageLoader), and 1.5.7
 * loads nothing else. Each define is guarded, so a second load can never raise a
 * "constant already defined" notice.
 *
 * The two BOX_ constants are the admin menu labels named by the admin_pages rows in
 * zc_install/install.sql; a row whose label constant is undefined is left out of the menu.
 */

$tackQuoteAdminText = array(
    'BOX_TACK_QUOTE_CONNECTION' => 'TackQuote Test connection',
    'BOX_CONFIGURATION_TACKQUOTE' => 'TackQuote',
    'TACK_QUOTE_HEADING_TITLE' => 'TackQuote: Test connection',
    'TACK_QUOTE_TEXT_INTRO' => 'Checks that this store can reach the TackQuote API at the API URL set under Configuration > TackQuote, and that TackQuote accepts the API key. It sends one request to TackQuote and changes nothing.',
    'TACK_QUOTE_TEXT_API_URL' => 'TackQuote API URL:',
    'TACK_QUOTE_TEXT_API_KEY' => 'TackQuote API key:',
    'TACK_QUOTE_TEXT_KEY_SET' => 'set',
    'TACK_QUOTE_TEXT_KEY_NOT_SET' => 'not set',
    'TACK_QUOTE_TEXT_NOT_SET' => '(not set)',
    'TACK_QUOTE_BUTTON_TEST' => 'Test connection',
    'TACK_QUOTE_TEXT_SETTINGS_LINK' => 'Edit the TackQuote settings',
    'TACK_QUOTE_TEXT_CONNECTED' => 'Connected: TackQuote accepted this API key.',
    'TACK_QUOTE_TEXT_NOT_CONNECTED' => 'Not connected:',
    'TACK_QUOTE_TEXT_CLIENT_MISSING' => 'The TackQuote API client is missing: copy includes/classes/tack_api_client.php from the TackQuote release into your store.',
    'TACK_QUOTE_TEXT_TOKEN_INVALID' => 'Your admin session expired. Reload the page and test again.',
    'TACK_QUOTE_TEXT_GRID_NEEDS_KEY' => 'The size and color grid is switched on, but shoppers do not see it because your API key does not have permission for it. Press "Connect with TackQuote" again to get a new key. If you pasted a key yourself, you can also create a new one in TackQuote under Settings > Developer > API Keys with the permissions "Quotes: Write" and "Storefront: Read" and paste it under Configuration > TackQuote. Everything else keeps working.',
    'TACK_QUOTE_FORMS_HEADING' => 'TackQuote forms on your pages',
    'TACK_QUOTE_FORMS_INTRO' => 'Show a form you built in TackQuote (Forms) on your store: paste its line into a define page (Tools > Define Pages Editor) or a template, or name it in Configuration > TackQuote for the "TackQuote form" sidebox. The form opens from TackQuote inside the page, and TackQuote checks and receives every submission. Load your forms again after you add one in TackQuote.',
    'TACK_QUOTE_FORMS_COL_NAME' => 'Form',
    'TACK_QUOTE_FORMS_COL_SNIPPET' => 'Paste into a define page or template',
    'TACK_QUOTE_BUTTON_FORMS' => 'Load my forms from TackQuote',
    'TACK_QUOTE_TEXT_FORMS_LOADED' => 'Your TackQuote forms are loaded and saved for the storefront.',
    'TACK_QUOTE_TEXT_FORMS_KEY_REJECTED' => 'TackQuote rejected this API key. Check it in TackQuote under Settings > Developer > API keys.',
    'TACK_QUOTE_TEXT_FORMS_MISSING' => 'This TackQuote server does not list General forms yet. Try again after TackQuote is updated.',
    'TACK_QUOTE_TEXT_FORMS_SHAPE' => 'TackQuote answered the form list in a shape this plugin does not read. Update the plugin, or try again later.',
);
foreach ($tackQuoteAdminText as $tackQuoteKey => $tackQuoteText) {
    if (!defined($tackQuoteKey)) {
        define($tackQuoteKey, $tackQuoteText);
    }
}
unset($tackQuoteAdminText, $tackQuoteKey, $tackQuoteText);

// ── Connect with TackQuote (1.3.0) ─────────────────────────────────────────
// Guarded like the block above: a translated file loaded first always wins.
$tackQuoteConnectText = array(
    'TACK_QUOTE_CONNECT_HEADING' => 'Connect with TackQuote',
    'TACK_QUOTE_CONNECT_INTRO' => 'Sign in to TackQuote (or create a free workspace) and approve: TackQuote creates this plugin\'s API key and it is saved under Configuration > TackQuote, with nothing to copy. It counts as one of your TackQuote plan\'s storefronts. Your store must use https. You can still paste a key under Configuration > TackQuote instead.',
    'TACK_QUOTE_BUTTON_CONNECT' => 'Connect with TackQuote',
    'TACK_QUOTE_BUTTON_DISCONNECT' => 'Disconnect',
    'TACK_QUOTE_TEXT_CONNECT_CONNECTED' => 'Connected to TackQuote. The connection test passed.',
    'TACK_QUOTE_TEXT_CONNECT_CONNECTED_WORKSPACE' => 'Connected to TackQuote (workspace: %s). The connection test passed.',
    'TACK_QUOTE_TEXT_CONNECT_CONNECTED_UNTESTED' => 'TackQuote sent an API key and it was saved, but the connection test did not pass.',
    'TACK_QUOTE_TEXT_CONNECT_CANCELLED' => 'TackQuote was not connected. Nothing changed.',
    'TACK_QUOTE_TEXT_CONNECT_UNVERIFIED' => 'TackQuote was not connected: this sign-in could not be verified, expired, or was already used. Nothing was changed. Press Connect with TackQuote again.',
    'TACK_QUOTE_TEXT_CONNECT_NOT_FINISHED' => 'TackQuote was not connected: the sign-in did not finish. Nothing was changed. Press Connect with TackQuote again.',
    'TACK_QUOTE_TEXT_CONNECT_NO_CODE' => 'TackQuote was not connected: the sign-in response carried no usable code. Nothing was changed. Press Connect with TackQuote again.',
    'TACK_QUOTE_TEXT_CONNECT_NO_KEY' => 'TackQuote answered without a usable API key, so nothing was changed. Press Connect with TackQuote again, or paste an API key.',
    'TACK_QUOTE_TEXT_CONNECT_NO_SETTING' => 'TackQuote sent an API key, but this store has no TackQuote API Key setting to save it in: run zc_install/install.sql first, then press Connect with TackQuote again.',
    'TACK_QUOTE_TEXT_CONNECT_HTTPS_REQUIRED' => 'Connect needs your store to use https. Paste an API key instead, or switch your store to https.',
    'TACK_QUOTE_TEXT_CONNECT_ADMIN_SHAPE' => 'Connect needs your Zen Cart admin to be one folder under your store address, on the same host. Paste an API key instead.',
    'TACK_QUOTE_TEXT_CONNECT_BAD_CONSENT_URL' => 'TackQuote answered with a sign-in address this plugin will not open, so nothing was changed. Check the TackQuote API URL, or paste an API key instead.',
    'TACK_QUOTE_TEXT_CONNECT_UNREACHABLE' => 'Could not reach TackQuote, so nothing was changed. Check the TackQuote API URL, then try again in a few minutes.',
    'TACK_QUOTE_TEXT_CONNECT_UNSUPPORTED' => 'This TackQuote server does not support Connect with TackQuote for Zen Cart. Paste an API key instead.',
    'TACK_QUOTE_TEXT_CONNECT_BUSY' => 'TackQuote is busy or unavailable right now, so nothing was changed. Try again in a few minutes.',
    'TACK_QUOTE_TEXT_CONNECT_PLAN' => 'TackQuote did not connect this store: your TackQuote plan does not allow it. Nothing was changed on this store.',
    'TACK_QUOTE_TEXT_CONNECT_REFUSED_START' => 'TackQuote refused to start connecting this store, so nothing was changed.',
    'TACK_QUOTE_TEXT_CONNECT_REFUSED_CODE' => 'TackQuote refused the sign-in code: it is invalid, expired or already used. Nothing was changed.',
    'TACK_QUOTE_TEXT_DISCONNECT_NOTHING' => 'No API key is saved, so there was nothing to disconnect.',
    'TACK_QUOTE_TEXT_DISCONNECT_REVOKED' => 'Disconnected. The API key was removed from this store and revoked in TackQuote.',
    'TACK_QUOTE_TEXT_DISCONNECT_PASTED' => 'Disconnected. The pasted API key was removed from this store. It keeps working in TackQuote until you revoke it there under Settings > Developer > API Keys.',
    'TACK_QUOTE_TEXT_DISCONNECT_UNCONFIRMED' => 'Disconnected on this store, but TackQuote did not confirm the key was revoked. Revoke it in TackQuote under Settings > Developer > API Keys.',
);
foreach ($tackQuoteConnectText as $tackQuoteKey => $tackQuoteText) {
    if (!defined($tackQuoteKey)) {
        define($tackQuoteKey, $tackQuoteText);
    }
}
unset($tackQuoteConnectText, $tackQuoteKey, $tackQuoteText);

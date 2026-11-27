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

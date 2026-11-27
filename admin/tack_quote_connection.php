<?php
/**
 * TackQuote for Zen Cart: admin "Test connection" page.
 *
 * Calls TackApiClient::checkConnection() with the saved TACK_API_URL / TACK_API_KEY
 * and shows the verdict: one GET to TackQuote, nothing written. Since 1.2.0 its "Load my
 * forms" button (also a token-checked POST) asks TackQuote for the General forms list and
 * WRITES it to the configuration table (TACK_GENERAL_FORMS and TACK_GENERAL_FORMS_UNTIL,
 * hidden group 6), inserting those two rows the first time.
 *
 * Built the way Zen Cart's own admin pages are (admin/server_info.php): application_top,
 * admin_html_head.php (Zen Cart 1.5.7+), header.php, footer.php, application_bottom.php.
 * The test runs only on a POST from zen_draw_form(), which carries the admin session's
 * securityToken; init_sessions.php already refuses a POST with an `action` whose token
 * does not match, and this page checks the token again before it calls TackQuote.
 * Every value printed (the API URL, TackQuote's own error text) goes through
 * zen_output_string_protected().
 *
 * Registered in the admin menu by zc_install/install.sql (or upgrade_admin_page.sql)
 * as page key `toolsTackQuoteConnection` under Tools.
 */

require 'includes/application_top.php';

$tackQuoteApiUrl = defined('TACK_API_URL') ? trim((string) TACK_API_URL) : '';
$tackQuoteApiKey = defined('TACK_API_KEY') ? trim((string) TACK_API_KEY) : '';

/** @var array{ok: bool, text: string}|null $tackQuoteVerdict */
$tackQuoteVerdict = null;

$tackQuoteAction = isset($_GET['action']) ? (string) $_GET['action'] : '';
if ($tackQuoteAction === 'test' && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_SESSION['securityToken'], $_POST['securityToken'])
        || !hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken'])) {
        $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_TOKEN_INVALID);
    } else {
        $tackQuoteClientFile = DIR_FS_CATALOG . 'includes/classes/tack_api_client.php';
        if (!is_file($tackQuoteClientFile)) {
            $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_CLIENT_MISSING);
        } else {
            require_once $tackQuoteClientFile;
            $tackQuoteClient = new TackApiClient($tackQuoteApiUrl, $tackQuoteApiKey);
            $tackQuoteMessage = TackApiClient::connectionMessage($tackQuoteClient->checkConnection());
            $tackQuoteVerdict = $tackQuoteMessage === true
                ? array('ok' => true, 'text' => TACK_QUOTE_TEXT_CONNECTED)
                : array('ok' => false, 'text' => TACK_QUOTE_TEXT_NOT_CONNECTED . ' ' . (string) $tackQuoteMessage);
        }
    }
}

// 1.2.0: TackQuote General forms. The list is asked from TackQuote ONLY when the
// "Load my forms" button posts (token-checked like the test above), and the answer is
// saved in configuration key TACK_GENERAL_FORMS (hidden group 6), which the storefront's
// tack_quote_general_form() reads. A failure keeps the saved list.
$tackQuoteForms = array();
$tackQuoteFormsNotice = null;
if (defined('TACK_GENERAL_FORMS')) {
    $tackQuoteSavedForms = json_decode((string) TACK_GENERAL_FORMS, true);
    $tackQuoteForms = is_array($tackQuoteSavedForms) ? $tackQuoteSavedForms : array();
}
if ($tackQuoteAction === 'forms' && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_SESSION['securityToken'], $_POST['securityToken'])
        || !hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken'])) {
        $tackQuoteFormsNotice = array('ok' => false, 'text' => TACK_QUOTE_TEXT_TOKEN_INVALID);
    } elseif (!is_file(DIR_FS_CATALOG . 'includes/classes/tack_api_client.php')
        || !is_file(DIR_FS_CATALOG . 'includes/classes/tack_general_forms.php')) {
        $tackQuoteFormsNotice = array('ok' => false, 'text' => TACK_QUOTE_TEXT_CLIENT_MISSING);
    } else {
        require_once DIR_FS_CATALOG . 'includes/classes/tack_api_client.php';
        require_once DIR_FS_CATALOG . 'includes/classes/tack_general_forms.php';
        $tackQuoteRefresh = TackGeneralForms::refresh(
            new TackApiClient($tackQuoteApiUrl, $tackQuoteApiKey),
            $tackQuoteApiUrl !== '' ? $tackQuoteApiUrl : 'https://api.tackquote.com/v1',
            defined('TACK_GENERAL_FORMS') ? TACK_GENERAL_FORMS : '',
            0,
            true,
            time()
        );
        if ($tackQuoteRefresh['ok']) {
            $tackQuoteForms = $tackQuoteRefresh['forms'];
            foreach (array(TackGeneralForms::CONFIG_FORMS => $tackQuoteRefresh['save'], TackGeneralForms::CONFIG_FORMS_UNTIL => (string) (time() + TackGeneralForms::TTL)) as $tackQuoteCfgKey => $tackQuoteCfgValue) {
                $tackQuoteRow = $db->Execute(
                    "SELECT configuration_id FROM " . TABLE_CONFIGURATION
                    . " WHERE configuration_key = '" . zen_db_input($tackQuoteCfgKey) . "' LIMIT 1"
                );
                if ($tackQuoteRow->EOF) {
                    // Hidden group 6 (core's group for module internals): not an editable setting.
                    $db->Execute(
                        "INSERT INTO " . TABLE_CONFIGURATION
                        . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added)"
                        . " VALUES ('TackQuote General forms (saved list)', '" . zen_db_input($tackQuoteCfgKey) . "', '"
                        . zen_db_input((string) $tackQuoteCfgValue) . "', 'Written by Tools > TackQuote Test connection.', 6, 0, now())"
                    );
                } else {
                    $db->Execute(
                        "UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . zen_db_input((string) $tackQuoteCfgValue)
                        . "', last_modified = now() WHERE configuration_key = '" . zen_db_input($tackQuoteCfgKey) . "'"
                    );
                }
            }
            $tackQuoteFormsNotice = array('ok' => true, 'text' => TACK_QUOTE_TEXT_FORMS_LOADED);
        } else {
            $tackQuoteStatus = (int) $tackQuoteRefresh['status'];
            if ($tackQuoteStatus === 401) {
                $tackQuoteText = TACK_QUOTE_TEXT_FORMS_KEY_REJECTED;
            } elseif ($tackQuoteStatus === 404) {
                $tackQuoteText = TACK_QUOTE_TEXT_FORMS_MISSING;
            } elseif ($tackQuoteRefresh['message'] === 'shape') {
                $tackQuoteText = TACK_QUOTE_TEXT_FORMS_SHAPE;
            } else {
                $tackQuoteText = TACK_QUOTE_TEXT_NOT_CONNECTED . ' ' . (string) $tackQuoteRefresh['message'];
            }
            $tackQuoteFormsNotice = array('ok' => false, 'text' => $tackQuoteText);
        }
    }
}

// The settings live in the "TackQuote" configuration group that install.sql created.
$tackQuoteSettingsHref = '';
$tackQuoteGroup = $db->Execute(
    "SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
    . " WHERE configuration_group_title = 'TackQuote' LIMIT 1"
);
if (!$tackQuoteGroup->EOF) {
    $tackQuoteSettingsHref = zen_href_link(
        FILENAME_CONFIGURATION,
        'gID=' . (int) $tackQuoteGroup->fields['configuration_group_id']
    );
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
    <?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<!-- header //-->
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<!-- header_eof //-->
<!-- body //-->
<div class="container-fluid">
    <h1 class="pageHeading"><?php echo TACK_QUOTE_HEADING_TITLE; ?></h1>
    <p><?php echo zen_output_string_protected(TACK_QUOTE_TEXT_INTRO); ?></p>

<?php if ($tackQuoteVerdict !== null) { ?>
    <div class="alert <?php echo $tackQuoteVerdict['ok'] ? 'alert-success' : 'alert-danger'; ?>" role="status" id="tack-quote-verdict"><?php echo zen_output_string_protected($tackQuoteVerdict['text']); ?></div>
<?php } ?>

    <dl class="dl-horizontal">
        <dt><?php echo TACK_QUOTE_TEXT_API_URL; ?></dt>
        <dd><?php echo $tackQuoteApiUrl === '' ? TACK_QUOTE_TEXT_NOT_SET : zen_output_string_protected($tackQuoteApiUrl); ?></dd>
        <dt><?php echo TACK_QUOTE_TEXT_API_KEY; ?></dt>
        <dd><?php echo $tackQuoteApiKey === '' ? TACK_QUOTE_TEXT_KEY_NOT_SET : TACK_QUOTE_TEXT_KEY_SET; ?></dd>
    </dl>

    <?php echo zen_draw_form('tack_quote_test', FILENAME_TACK_QUOTE_CONNECTION, 'action=test', 'post'); ?>
        <button type="submit" class="btn btn-primary"><?php echo TACK_QUOTE_BUTTON_TEST; ?></button>
<?php if ($tackQuoteSettingsHref !== '') { ?>
        <a class="btn btn-default" href="<?php echo $tackQuoteSettingsHref; /* zen_href_link() of an int gID: nothing to escape */ ?>"><?php echo TACK_QUOTE_TEXT_SETTINGS_LINK; ?></a>
<?php } ?>
    </form>

    <h2><?php echo TACK_QUOTE_FORMS_HEADING; ?></h2>
    <p><?php echo zen_output_string_protected(TACK_QUOTE_FORMS_INTRO); ?></p>
<?php if ($tackQuoteFormsNotice !== null) { ?>
    <div class="alert <?php echo $tackQuoteFormsNotice['ok'] ? 'alert-success' : 'alert-danger'; ?>" role="status" id="tack-quote-forms-notice"><?php echo zen_output_string_protected($tackQuoteFormsNotice['text']); ?></div>
<?php } ?>
<?php if ($tackQuoteForms) { ?>
    <table class="table" id="tack-quote-forms">
        <thead><tr><th><?php echo TACK_QUOTE_FORMS_COL_NAME; ?></th><th><?php echo TACK_QUOTE_FORMS_COL_SNIPPET; ?></th></tr></thead>
        <tbody>
<?php foreach ($tackQuoteForms as $tackQuoteForm) {
    if (!is_array($tackQuoteForm) || !isset($tackQuoteForm['slug'], $tackQuoteForm['name'])) {
        continue;
    } ?>
            <tr>
                <td><?php echo zen_output_string_protected((string) $tackQuoteForm['name']); ?></td>
                <td><code><?php echo zen_output_string_protected("<?php echo tack_quote_general_form('" . preg_replace('/[^a-z0-9-]/', '', (string) $tackQuoteForm['slug']) . "'); ?>"); ?></code></td>
            </tr>
<?php } ?>
        </tbody>
    </table>
<?php } ?>
    <?php echo zen_draw_form('tack_quote_forms', FILENAME_TACK_QUOTE_CONNECTION, 'action=forms', 'post'); ?>
        <button type="submit" class="btn btn-default"><?php echo TACK_QUOTE_BUTTON_FORMS; ?></button>
    </form>
</div>
<!-- body_eof //-->
<!-- footer //-->
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<!-- footer_eof //-->
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>

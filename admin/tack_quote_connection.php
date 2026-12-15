<?php
/**
 * TackQuote for Zen Cart: admin "Test connection" page.
 *
 * Calls TackApiClient::checkConnection() with the saved TACK_API_URL / TACK_API_KEY
 * and shows the verdict. It reads settings and sends one GET to TackQuote; it writes
 * nothing.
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

// ── Connect with TackQuote (1.3.0) ─────────────────────────────────────────
//
// Three more actions on this page (see includes/classes/tack_connect.php for the flow):
//   POST action=connect           start: securityToken checked (init_sessions.php refuses a
//                                 mismatched POST with an action, and this page checks again)
//   GET  action=connect_callback  TackQuote's return: bound to THIS admin session by the
//                                 pending connect kept in $_SESSION (taken once, state
//                                 compared in constant time); a GET from anyone else finds
//                                 nothing to finish
//   POST action=disconnect        securityToken checked; revokes a Connect key in TackQuote
// The key is saved where a pasted key lives (configuration TACK_API_KEY), so the storefront
// button and Test connection use it unchanged. Nothing here prints the key.
$tackQuoteConnectFile = DIR_FS_CATALOG . 'includes/classes/tack_connect.php';
$tackQuotePosted = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
$tackQuoteTokenOk = isset($_SESSION['securityToken'], $_POST['securityToken'])
    && hash_equals((string) $_SESSION['securityToken'], (string) $_POST['securityToken']);

if (!function_exists('tack_quote_connect_flow')) {
    /** The Connect flow, built on the real API client. */
    function tack_quote_connect_flow($apiUrl)
    {
        return new TackConnect($apiUrl, function ($apiKey) use ($apiUrl) {
            return new TackApiClient($apiUrl !== '' ? $apiUrl : TackConnect::DEFAULT_API_BASE_URL, $apiKey);
        });
    }
}

if (!function_exists('tack_quote_save_api_key')) {
    /** Store the key where a pasted key lives. False when install.sql never created the row. */
    function tack_quote_save_api_key($apiKey)
    {
        global $db;
        $row = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = 'TACK_API_KEY' LIMIT 1");
        if ($row->EOF) {
            return false;
        }
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . zen_db_input((string) $apiKey)
            . "', last_modified = now() WHERE configuration_key = 'TACK_API_KEY'");

        return true;
    }
}

if (!function_exists('tack_quote_connect_message')) {
    /** One plain sentence per Connect outcome, plus TackQuote's own sentence when it sent one. */
    function tack_quote_connect_message($result, $detail = '', $workspace = '')
    {
        $constant = 'TACK_QUOTE_TEXT_CONNECT_' . strtoupper((string) $result);
        $message = defined($constant) ? constant($constant) : TACK_QUOTE_TEXT_CONNECT_REFUSED_CODE;
        if ($result === TackConnect::FINISH_CONNECTED && $workspace !== '') {
            $message = sprintf(TACK_QUOTE_TEXT_CONNECT_CONNECTED_WORKSPACE, $workspace);
        }

        return $detail !== '' && $detail !== $message ? $message . ' ' . $detail : $message;
    }
}

if (in_array($tackQuoteAction, array('connect', 'connect_callback', 'disconnect'), true)) {
    if (!is_file($tackQuoteConnectFile) || !is_file(DIR_FS_CATALOG . 'includes/classes/tack_api_client.php')) {
        $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_CLIENT_MISSING);
    } else {
        require_once DIR_FS_CATALOG . 'includes/classes/tack_api_client.php';
        require_once $tackQuoteConnectFile;
        $tackQuoteSiteUrl = defined('HTTP_CATALOG_SERVER') && defined('DIR_WS_CATALOG') ? HTTP_CATALOG_SERVER . DIR_WS_CATALOG : '';
        $tackQuoteAdminUrl = defined('HTTP_SERVER') && defined('DIR_WS_ADMIN') ? HTTP_SERVER . DIR_WS_ADMIN : '';
        $tackQuoteFlow = tack_quote_connect_flow($tackQuoteApiUrl);

        if ($tackQuoteAction === 'connect' && $tackQuotePosted) {
            if (!$tackQuoteTokenOk) {
                $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_TOKEN_INVALID);
            } else {
                $tackQuoteResult = $tackQuoteFlow->start($_SESSION, array(
                    'siteUrl' => $tackQuoteSiteUrl,
                    'adminUrl' => $tackQuoteAdminUrl,
                    'siteName' => defined('STORE_NAME') ? STORE_NAME : '',
                    'platformVersion' => defined('PROJECT_VERSION_MAJOR') ? PROJECT_VERSION_MAJOR . '.' . PROJECT_VERSION_MINOR : '',
                    'locale' => isset($_SESSION['language']) ? (string) $_SESSION['language'] : '',
                ));
                if (isset($tackQuoteResult['redirect'])) {
                    zen_redirect($tackQuoteResult['redirect']);
                }
                $tackQuoteVerdict = array('ok' => false, 'text' => tack_quote_connect_message(
                    $tackQuoteResult['result'],
                    isset($tackQuoteResult['detail']) ? $tackQuoteResult['detail'] : ''
                ));
            }
        } elseif ($tackQuoteAction === 'connect_callback') {
            $tackQuoteResult = $tackQuoteFlow->finish($_SESSION, $_GET, $tackQuoteSiteUrl);
            $tackQuoteSaved = true;
            if (isset($tackQuoteResult['apiKey'])) {
                $tackQuoteSaved = tack_quote_save_api_key($tackQuoteResult['apiKey']);
            }
            $_SESSION['tack_quote_connect_notice'] = $tackQuoteSaved
                ? array(
                    'ok' => $tackQuoteResult['result'] === TackConnect::FINISH_CONNECTED,
                    'text' => tack_quote_connect_message(
                        $tackQuoteResult['result'],
                        isset($tackQuoteResult['detail']) ? $tackQuoteResult['detail'] : '',
                        isset($tackQuoteResult['workspace']) ? $tackQuoteResult['workspace'] : ''
                    ),
                )
                : array('ok' => false, 'text' => TACK_QUOTE_TEXT_CONNECT_NO_SETTING);
            // Off the callback URL at once, so a reload cannot replay it and the code
            // leaves the address bar.
            zen_redirect(zen_href_link(FILENAME_TACK_QUOTE_CONNECTION));
        } elseif ($tackQuoteAction === 'disconnect' && $tackQuotePosted) {
            if (!$tackQuoteTokenOk) {
                $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_TOKEN_INVALID);
            } elseif ($tackQuoteApiKey === '') {
                $tackQuoteVerdict = array('ok' => false, 'text' => TACK_QUOTE_TEXT_DISCONNECT_NOTHING);
            } else {
                $tackQuoteOutcome = $tackQuoteFlow->revokeIfConnected($tackQuoteApiKey);
                tack_quote_save_api_key('');
                $_SESSION['tack_quote_connect_notice'] = array(
                    'ok' => $tackQuoteOutcome !== 'unconfirmed',
                    'text' => $tackQuoteOutcome === 'revoked'
                        ? TACK_QUOTE_TEXT_DISCONNECT_REVOKED
                        : ($tackQuoteOutcome === 'pasted' ? TACK_QUOTE_TEXT_DISCONNECT_PASTED : TACK_QUOTE_TEXT_DISCONNECT_UNCONFIRMED),
                );
                zen_redirect(zen_href_link(FILENAME_TACK_QUOTE_CONNECTION));
            }
        }
    }
}

// The outcome of a Connect return or a Disconnect, shown once.
if ($tackQuoteVerdict === null && isset($_SESSION['tack_quote_connect_notice']) && is_array($_SESSION['tack_quote_connect_notice'])) {
    $tackQuoteVerdict = array(
        'ok' => !empty($_SESSION['tack_quote_connect_notice']['ok']),
        'text' => (string) $_SESSION['tack_quote_connect_notice']['text'],
    );
}
unset($_SESSION['tack_quote_connect_notice']);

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

    <h2><?php echo TACK_QUOTE_CONNECT_HEADING; ?></h2>
    <p><?php echo zen_output_string_protected(TACK_QUOTE_CONNECT_INTRO); ?></p>
    <?php echo zen_draw_form('tack_quote_connect', FILENAME_TACK_QUOTE_CONNECTION, 'action=connect', 'post'); ?>
        <button type="submit" class="btn btn-primary"><?php echo TACK_QUOTE_BUTTON_CONNECT; ?></button>
    </form>
<?php if ($tackQuoteApiKey !== '') { ?>
    <?php echo zen_draw_form('tack_quote_disconnect', FILENAME_TACK_QUOTE_CONNECTION, 'action=disconnect', 'post'); ?>
        <button type="submit" class="btn btn-default"><?php echo TACK_QUOTE_BUTTON_DISCONNECT; ?></button>
    </form>
<?php } ?>
    <hr>

    <?php echo zen_draw_form('tack_quote_test', FILENAME_TACK_QUOTE_CONNECTION, 'action=test', 'post'); ?>
        <button type="submit" class="btn btn-primary"><?php echo TACK_QUOTE_BUTTON_TEST; ?></button>
<?php if ($tackQuoteSettingsHref !== '') { ?>
        <a class="btn btn-default" href="<?php echo $tackQuoteSettingsHref; /* zen_href_link() of an int gID: nothing to escape */ ?>"><?php echo TACK_QUOTE_TEXT_SETTINGS_LINK; ?></a>
<?php } ?>
    </form>
</div>
<!-- body_eof //-->
<!-- footer //-->
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<!-- footer_eof //-->
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>

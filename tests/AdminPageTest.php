<?php
/**
 * admin/tack_quote_connection.php, the Zen Cart admin "Test connection" page.
 *
 * Each case runs the page in its own PHP process (tests/admin-page/run-case.php) against
 * a stand-in TackQuote API served by `php -S` on 127.0.0.1, so the page's code, the
 * real TackApiClient and its real cURL transport all run; only the Zen Cart core
 * functions the page calls are stubbed.
 *
 * Run: php tests/AdminPageTest.php   (exit 0 = all passed)
 */

$passed = 0;
$failures = array();
function check($label, $condition)
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
        echo '  ok   ' . $label . PHP_EOL;
    } else {
        $failures[] = $label;
        echo '  FAIL ' . $label . PHP_EOL;
    }
}

if (!function_exists('curl_init')) {
    echo "cURL is required for this test\n";
    exit(1);
}

$port = 18000 + (getmypid() % 1000);
$log = sys_get_temp_dir() . '/tack-fake-' . getmypid() . '.log';
$server = proc_open(
    // A string, because proc_open() takes a list only from PHP 7.4. `exec`, so that
    // proc_terminate() ends the server itself and not a shell around it.
    'exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/admin-page/fake-tackquote.php'),
    array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')),
    $pipes,
    null,
    array('TACK_FAKE_LOG' => $log)
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$api = 'http://127.0.0.1:' . $port;

function page($case)
{
    global $log;
    @unlink($log);
    @unlink($log . '.ua');
    touch($log);
    touch($log . '.ua');
    $case += array('apiUrl' => '', 'apiKey' => '', 'post' => false, 'token' => 'session_token_123');
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/admin-page/run-case.php')
        . ' ' . escapeshellarg(json_encode($case)) . ' 2>&1');

    return array('html' => (string) $out, 'requests' => trim(file_get_contents($log)), 'ua' => trim(file_get_contents($log . '.ua')));
}

$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key'));
check('GET shows the form, sends nothing to TackQuote', strpos($r['html'], 'action="index.php?cmd=tack_quote_connection&action=test" method="post"') !== false && $r['requests'] === '');
check('GET form carries the session securityToken', strpos($r['html'], 'name="securityToken" value="session_token_123"') !== false);
check('GET shows no verdict yet', strpos($r['html'], 'tack-quote-verdict') === false);
check('GET links to the TackQuote settings group', strpos($r['html'], 'cmd=configuration&gID=42') !== false);
check('GET never prints the API key', strpos($r['html'], 'good_key') === false);
check('page runs without PHP notices', stripos($r['html'], 'Warning:') === false && stripos($r['html'], 'Notice:') === false && stripos($r['html'], 'Fatal') === false);

$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true));
check('POST, accepted key -> "Connected" (alert-success)', strpos($r['html'], 'alert-success') !== false && strpos($r['html'], 'Connected: TackQuote accepted this API key.') !== false);
check('POST calls the ping, through checkConnection()', $r['requests'] === 'GET /v1/integrations/zencart/ping');

$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'wrong_key', 'post' => true));
check('POST, wrong key -> not connected, names the rejected key', strpos($r['html'], 'alert-danger') !== false && strpos($r['html'], 'rejected this API key') !== false);

$r = page(array('apiUrl' => $api, 'apiKey' => 'good_key', 'post' => true));
check('POST, API URL without /v1 -> the "not at the API address" message',
    strpos($r['html'], 'TackQuote answered, but not at the API address: check the TackQuote API URL setting (it should end in /v1).') !== false
    && $r['requests'] === "GET /integrations/zencart/ping\nGET /health");

$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'html_key', 'post' => true));
check("POST, TackQuote's own message is escaped", strpos($r['html'], 'Plan &lt;img src=x onerror=alert(1)&gt; limit') !== false && strpos($r['html'], '<img src=x') === false);

$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true, 'token' => 'forged'));
check('POST with a wrong securityToken -> refused, nothing sent to TackQuote', strpos($r['html'], 'session expired') !== false && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true, 'token' => null));
check('POST without a securityToken -> refused, nothing sent', strpos($r['html'], 'session expired') !== false && $r['requests'] === '');

$r = page(array('apiUrl' => 'https://x.example/"><script>alert(1)</script>', 'apiKey' => ''));
check('the API URL setting is escaped when shown', strpos($r['html'], '&quot;&gt;&lt;script&gt;') !== false && strpos($r['html'], '<script>alert') === false);
check('an empty API key shows "not set"', strpos($r['html'], 'not set') !== false);

// User-Agent: the module's real version, the same one tack-connector reports.
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true));
preg_match("/'version'\s*=>\s*'([0-9.]+)'/", file_get_contents(__DIR__ . '/../tack-connector/index.php'), $cv);
check('User-Agent is TackQuote-ZenCart/<module version>, equal to tack-connector\'s version',
    isset($cv[1]) && $r['ua'] === 'TackQuote-ZenCart/' . $cv[1]);

// ── Connect with TackQuote (1.3.0) ──────────────────────────────────────────
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => ''));
check('Connect: GET shows the Connect form with the securityToken and no Disconnect without a key',
    strpos($r['html'], 'action="index.php?cmd=tack_quote_connection&action=connect" method="post"') !== false
    && strpos($r['html'], 'action=disconnect') === false && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key'));
check('Connect: Disconnect is offered once a key is saved', strpos($r['html'], 'action="index.php?cmd=tack_quote_connection&action=disconnect" method="post"') !== false);

$r = page(array('apiUrl' => $api . '/v1', 'post' => true, 'action' => 'connect', 'token' => 'forged'));
check('Connect: a POST with a wrong securityToken asks TackQuote nothing', strpos($r['html'], 'session expired') !== false && $r['requests'] === '');

$r = page(array('apiUrl' => $api . '/v1', 'post' => true, 'action' => 'connect'));
$sent = json_decode((string) @file_get_contents($log . '.body'), true);
check('Connect: start asks TackQuote for a request and redirects to its consent page',
    strpos($r['html'], 'REDIRECT https://app.tackquote.com/auth/connect/zencart?request=zcr_AAAAAAAAAAAAAAAAAAAAAA') !== false
    && $r['requests'] === 'POST /v1/storefront-connect/zencart/requests');
check('Connect: start sends the store, the admin and this page as the return, with an S256 challenge',
    is_array($sent) && $sent['siteUrl'] === 'https://shop.example/' && $sent['adminUrl'] === 'https://shop.example/myadmin42/'
    && $sent['redirectUri'] === 'https://shop.example/myadmin42/index.php?cmd=tack_quote_connection&action=connect_callback'
    && $sent['codeChallengeMethod'] === 'S256' && preg_match('/^[A-Za-z0-9_-]{43}$/', $sent['codeChallenge']) === 1);
check('Connect: the pending connect is in the admin session, with only the state hash',
    strpos($r['html'], '"tack_quote_connect_pending":{"v":1') !== false
    && is_array($sent) && strpos($r['html'], $sent['state']) === false && strpos($r['html'], hash('sha256', $sent['state'])) !== false);

$r = page(array('apiUrl' => $api . '/v1', 'post' => true, 'action' => 'connect', 'catalogServer' => 'http://shop.example', 'adminServer' => 'http://shop.example'));
check('Connect: a public http store is refused before TackQuote is asked', strpos($r['html'], 'needs your store to use https') !== false && $r['requests'] === '');

$r = page(array('apiUrl' => $api . '/v1', 'action' => 'connect_callback', 'get' => array('code' => str_repeat('c', 43), 'state' => str_repeat('s', 43))));
check('Connect: a return with no pending connect (another session, a replay) exchanges nothing and leaves the callback URL',
    strpos($r['html'], 'REDIRECT index.php?cmd=tack_quote_connection') !== false
    && strpos($r['html'], 'could not be verified') !== false && $r['requests'] === '');

// A non-English admin: Zen Cart loads no TackQuote language file, the init script fills in English.
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'language' => 'french', 'menuOnly' => true));
check('non-English admin: both menu labels and the page filename are defined (menu rows listed)',
    strpos($r['html'], 'UNDEFINED') === false && strpos($r['html'], 'BOX_TACK_QUOTE_CONNECTION=TackQuote Test connection') !== false
    && strpos($r['html'], 'BAD AUTOLOAD') === false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'language' => 'french', 'post' => true));
check('non-English admin: the page renders and tests without an undefined constant',
    strpos($r['html'], 'Connected: TackQuote accepted this API key.') !== false
    && stripos($r['html'], 'Error') === false && stripos($r['html'], 'Warning:') === false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'language' => 'french', 'menuOnly' => true,
    'translated' => array('BOX_TACK_QUOTE_CONNECTION' => 'TackQuote : tester la connexion')));
check('a translated label loaded first wins over the English fallback, without a redefinition warning',
    strpos($r['html'], 'BOX_TACK_QUOTE_CONNECTION=TackQuote : tester la connexion') !== false
    && stripos($r['html'], 'already defined') === false && stripos($r['html'], 'Warning') === false);

// The English file missing: the init script must not take the whole admin down.
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'language' => 'french', 'menuOnly' => true, 'noEnglishFile' => true));
check('English file missing: init script loads without a fatal, menu labels simply absent',
    strpos($r['html'], 'BOX_TACK_QUOTE_CONNECTION=UNDEFINED') !== false
    && stripos($r['html'], 'Fatal') === false && stripos($r['html'], 'Warning') === false);

// 1.4.0: TackQuote General forms. The list is asked only on the "Load my forms" POST.
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key'));
check('forms: GET does not ask TackQuote for the form list', $r['requests'] === '' && strpos($r['html'], 'action=forms') !== false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true, 'action' => 'forms'));
check('forms: Load my forms asks /integrations/zencart/general-forms once', $r['requests'] === 'GET /v1/integrations/zencart/general-forms');
check('forms: the cleaned list is saved (bad link dropped, name tag-free)',
    strpos($r['html'], 'TACK_GENERAL_FORMS') !== false && strpos($r['html'], 'contact-us') !== false
    && strpos($r['html'], 'evil.example') === false && strpos($r['html'], 'Contact us') !== false);
check('forms: the snippet is shown escaped', strpos($r['html'], "&lt;?php echo tack_quote_general_form('contact-us'); ?&gt;") !== false);
check('forms: success notice', strpos($r['html'], 'Your TackQuote forms are loaded') !== false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'wrong_key', 'post' => true, 'action' => 'forms'));
check('forms: a refused key reads like Test connection and saves nothing',
    strpos($r['html'], 'TackQuote rejected this API key') !== false && strpos($r['html'], 'UPDATE') === false && strpos($r['html'], 'INSERT') === false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'post' => true, 'action' => 'forms', 'token' => 'forged'));
check('forms: a wrong securityToken is refused, nothing sent', strpos($r['html'], 'session expired') !== false && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key',
    'savedForms' => json_encode(array(array('id' => 'x', 'name' => '<script>x</script>', 'slug' => 'a"b', 'embedUrl' => 'https://tackquote.com/f/acme/a?embed=1')))));
check('forms: a saved list is shown escaped, slug reduced to its safe characters',
    strpos($r['html'], '&lt;script&gt;x&lt;/script&gt;') !== false && strpos($r['html'], "tack_quote_general_form('ab')") !== false
    && strpos($r['html'], '<script>x') === false);

// The size and color grid: the page says when only the API key keeps it hidden.
$ping = 'GET /v1/integrations/zencart/ping';
$on = array('TACK_OPTION_GRID' => 'true');
$notice = function ($r) {
    return strpos($r['html'], 'id="tack-quote-grid-notice"') !== false;
};
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'config' => $on));
check('grid: a key without the permission is told to connect again, or to make a new key',
    $notice($r) && strpos($r['html'], 'Press &quot;Connect with TackQuote&quot; again') !== false
    && strpos($r['html'], '&quot;Quotes: Write&quot; and &quot;Storefront: Read&quot;') !== false && $r['requests'] === $ping);
check('grid: the answer is kept, so the next page does not ask',
    preg_match('/configuration_value = &#039;(.*?)&#039;, last_modified/', $r['html'], $kept) === 1);
$kept = stripslashes(htmlspecialchars_decode(isset($kept[1]) ? $kept[1] : '', ENT_QUOTES));
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'config' => $on + array('TACK_GRID_SUPPORT' => $kept)));
check('grid: and it still says so', $notice($r) && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'grid_key', 'config' => $on + array('TACK_GRID_SUPPORT' => $kept)));
check('grid: a new key ends the message at once', !$notice($r) && $r['requests'] === $ping);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'post' => true,
    'config' => $on + array('TACK_GRID_SUPPORT' => json_encode(array('needs_key' => false) + (array) json_decode($kept, true)))));
check('grid: a passed test asks again', $notice($r) && $r['requests'] === $ping . "\n" . $ping && strpos($r['html'], 'Connected: TackQuote accepted') !== false);
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'good_key', 'config' => $on));
check('grid: an older TackQuote or an ended subscription: nothing is said about the key', !$notice($r) && $r['requests'] === $ping);
$r = page(array('apiUrl' => $api . '/nowhere', 'apiKey' => 'old_key', 'config' => $on));
check('grid: no answer: nothing is said about the key', !$notice($r) && $r['requests'] !== '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'config' => array('TACK_OPTION_GRID' => 'false')));
check('grid: switched off: nothing is said and nothing is asked', !$notice($r) && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'post' => true, 'token' => 'forged', 'config' => $on));
check('grid: a refused test asks nothing', !$notice($r) && $r['requests'] === '');
$r = page(array('apiUrl' => $api . '/v1', 'apiKey' => 'old_key', 'language' => 'french', 'config' => $on));
check('grid: the message shows in a non-English admin too', $notice($r) && stripos($r['html'], 'Error') === false && stripos($r['html'], 'Warning:') === false);

proc_terminate($server);
proc_close($server);
@unlink($log);
@unlink($log . '.ua');

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit(empty($failures) ? 0 : 1);

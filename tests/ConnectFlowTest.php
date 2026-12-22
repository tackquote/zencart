<?php
/**
 * TackConnect ("Connect with TackQuote", 1.3.0): URL rules, start, the return, the
 * exchange and Disconnect, with TackQuote's answers scripted at the cURL seam
 * (`transport()`), so JSON decoding and every rule after it are the shipped code. Answer
 * shapes are tack's `/v1/storefront-connect/zencart/*` and
 * `/v1/integrations/zencart/{ping,plugin-key/revoke}`.
 *
 * Mutations (applied, red, restored):
 *   Z1 finish() keeps the pending connect after a match             -> "a replayed return"
 *   Z1b finish() spends the pending connect on a wrong state         -> "does NOT cancel"
 *   Z2 verifierOf() skips the state compare                         -> "a wrong state"
 *   Z3 consentHost() drops the app.tackquote.com rule               -> "consent URL table"
 *   Z4 returnUrl() accepts a nested admin path                      -> "return URL table"
 *   Z5 revokeIfConnected() revokes a pasted key                     -> "a pasted key is only removed"
 *
 * Run: php tests/ConnectFlowTest.php   (exit 0 = all passed)
 */

define('TACK_QUOTE_STANDALONE_TEST', true);
require __DIR__ . '/../includes/classes/tack_api_client.php';
require __DIR__ . '/../includes/classes/tack_connect.php';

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

class ScriptedConnectClient extends TackApiClient
{
    public $answers = array();
    public static $log = array();

    protected function transport($method, $path, $body = null, $base = null)
    {
        self::$log[] = array('call' => $method . ' ' . $path, 'body' => $body, 'headers' => $this->headers());

        return isset($this->answers[$method . ' ' . $path])
            ? $this->answers[$method . ' ' . $path]
            : array('error' => 'Connection error: timed out', 'status' => 0, 'body' => '');
    }
}

function flow(array $answers, $apiUrl = '')
{
    ScriptedConnectClient::$log = array();

    return new TackConnect($apiUrl, function ($key) use ($answers, $apiUrl) {
        $client = new ScriptedConnectClient($apiUrl !== '' ? $apiUrl : TackConnect::DEFAULT_API_BASE_URL, $key);
        foreach ($answers as $call => $a) {
            $client->answers[$call] = array('error' => null, 'status' => $a[0], 'body' => $a[1]);
        }

        return $client;
    });
}

$REQ = 'zcr_AAAAAAAAAAAAAAAAAAAAAA';
$KEY = 'tack_sk_' . str_repeat('a', 44);
$CONSENT = 'https://app.tackquote.com/auth/connect/zencart?request=' . $REQ;
$store = array('siteUrl' => 'https://shop.example/', 'adminUrl' => 'https://shop.example/myadmin42/', 'siteName' => 'Shop');
$requestAnswer = array('POST /storefront-connect/zencart/requests' => array(201, json_encode(array('requestId' => $REQ, 'connectUrl' => $CONSENT, 'expiresIn' => 900))));
$exchangeAnswers = array(
    'POST /storefront-connect/zencart/exchange' => array(200, json_encode(array('apiKey' => $KEY, 'scopes' => array('quotes:write'), 'tenantName' => 'Acme <b>Ltd</b>'))),
    'GET /integrations/zencart/ping' => array(200, '{"ok":true,"connectedVia":"connect","capabilities":["lifecycle","plugin_key_revoke"]}'),
);

function started($requestAnswer, $store)
{
    $session = array();
    $res = flow($requestAnswer)->start($session, $store);
    $sent = ScriptedConnectClient::$log[0]['body'];

    return array($session, (string) $sent['state'], $res, ScriptedConnectClient::$log[0]);
}

// ── URL rules ───────────────────────────────────────────────────────────────

$okUrls = array('https://shop.example/' => true, 'http://shop.example/' => false, 'http://localhost/' => true, 'http://shop.test/' => true, 'http://10.0.0.2/' => true, 'http://1.1.1.1/' => false);
$allOk = true;
foreach ($okUrls as $url => $want) {
    $allOk = $allOk && TackConnect::isAllowedUrl($url) === $want;
}
check('store URL rule: https, or http on a non-public host only', $allOk);

check('consent URL table', TackConnect::consentHost($CONSENT, $REQ, '') === 'app.tackquote.com'
    && TackConnect::consentHost('https://evil.example/auth/connect/zencart?request=' . $REQ, $REQ, '') === ''
    && TackConnect::consentHost('https://app.tackquote.com/auth/connect/opencart?request=' . $REQ, $REQ, '') === ''
    && TackConnect::consentHost($CONSENT, 'zcr_BBBBBBBBBBBBBBBBBBBBBB', '') === ''
    && TackConnect::consentHost($CONSENT . '&next=x', $REQ, '') === ''
    && TackConnect::consentHost($CONSENT . '#f', $REQ, '') === ''
    && TackConnect::consentHost('http://app.tackquote.com/auth/connect/zencart?request=' . $REQ, $REQ, '') === ''
    && TackConnect::consentHost('https://app.stage.example/auth/connect/zencart?request=' . $REQ, $REQ, 'https://api.stage.example/v1') === 'app.stage.example');

check('return URL table: one admin folder directly under the store, same host, port and scheme',
    TackConnect::returnUrl('https://shop.example/', 'https://shop.example/myadmin42/') === 'https://shop.example/myadmin42/index.php?cmd=tack_quote_connection&action=connect_callback'
    && TackConnect::returnUrl('https://shop.example/store/', 'https://shop.example/store/adm_1/') === 'https://shop.example/store/adm_1/index.php?cmd=tack_quote_connection&action=connect_callback'
    && TackConnect::returnUrl('https://shop.example/', 'https://shop.example/a/b/') === ''
    && TackConnect::returnUrl('https://shop.example/', 'https://admin.shop.example/x/') === ''
    && TackConnect::returnUrl('https://shop.example/', 'http://shop.example/x/') === ''
    && TackConnect::returnUrl('https://shop.example/store/', 'https://shop.example/x/') === '');

// ── Start ───────────────────────────────────────────────────────────────────

list($session, $state, $res, $call) = started($requestAnswer, $store);
$noKeyHeader = true;
foreach ($call['headers'] as $h) {
    $noKeyHeader = $noKeyHeader && stripos($h, 'Authorization') !== 0 && stripos($h, 'X-Api-Key') !== 0;
}
check('start redirects to the consent URL and sends no key header', isset($res['redirect']) && $res['redirect'] === $CONSENT && $noKeyHeader);
check('start keeps the verifier and only the state hash in the session',
    isset($session[TackConnect::SESSION_KEY]) && $session[TackConnect::SESSION_KEY]['state'] === hash('sha256', $state)
    && TackConnect::challenge($session[TackConnect::SESSION_KEY]['verifier']) === $call['body']['codeChallenge']);
check('start names this admin page as the return', $call['body']['redirectUri'] === 'https://shop.example/myadmin42/index.php?cmd=tack_quote_connection&action=connect_callback'
    && $call['body']['pluginVersion'] === TackApiClient::VERSION);

$s = array();
$f = flow(array('POST /storefront-connect/zencart/requests' => array(201, json_encode(array('requestId' => $REQ, 'connectUrl' => 'https://evil.example/auth/connect/zencart?request=' . $REQ)))));
check('start refuses a consent URL that is not TackQuote\'s, keeping nothing', $f->start($s, $store) === array('result' => TackConnect::START_BAD_CONSENT_URL) && $s === array());
$s = array();
$f = flow($requestAnswer);
check('start refuses a public http store and an odd admin, asking nothing',
    $f->start($s, array('siteUrl' => 'http://shop.example/', 'adminUrl' => 'http://shop.example/a/')) === array('result' => TackConnect::START_HTTPS_REQUIRED)
    && $f->start($s, array('siteUrl' => 'https://shop.example/', 'adminUrl' => 'https://shop.example/a/b/')) === array('result' => TackConnect::START_ADMIN_SHAPE)
    && ScriptedConnectClient::$log === array() && $s === array());

// ── Finish ──────────────────────────────────────────────────────────────────

list($session, $state) = started($requestAnswer, $store);
$verifier = $session[TackConnect::SESSION_KEY]['verifier'];
$code = str_repeat('c', 43);
$res = flow($exchangeAnswers)->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/');
check('finish exchanges with the kept verifier, tests the new key, and spends the pending connect',
    $res['result'] === TackConnect::FINISH_CONNECTED && $res['apiKey'] === $KEY && $res['workspace'] === 'Acme Ltd'
    && ScriptedConnectClient::$log[0]['body'] === array('code' => $code, 'codeVerifier' => $verifier, 'siteUrl' => 'https://shop.example/')
    && in_array('X-Api-Key: ' . $KEY, ScriptedConnectClient::$log[1]['headers'], true)
    && !isset($session[TackConnect::SESSION_KEY]));
$again = flow($exchangeAnswers)->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/');
check('a replayed return finds nothing and asks TackQuote nothing', $again['result'] === TackConnect::FINISH_UNVERIFIED && ScriptedConnectClient::$log === array());

list($session, $state) = started($requestAnswer, $store);
$res = flow($exchangeAnswers)->finish($session, array('code' => $code, 'state' => str_repeat('s', 43)), 'https://shop.example/');
check('a wrong state (a forged cross-site GET) is refused and does NOT cancel the connect in flight',
    $res['result'] === TackConnect::FINISH_UNVERIFIED && ScriptedConnectClient::$log === array() && isset($session[TackConnect::SESSION_KEY]));
$real = flow($exchangeAnswers)->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/');
check('the real return still finishes after a forged one, and the match spends it',
    $real['result'] === TackConnect::FINISH_CONNECTED && !isset($session[TackConnect::SESSION_KEY]));

list($session, $state) = started($requestAnswer, $store);
$res = flow($exchangeAnswers)->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/', time() + TackConnect::TTL + 1);
check('an expired pending connect is refused', $res['result'] === TackConnect::FINISH_UNVERIFIED);

list($session, $state) = started($requestAnswer, $store);
$res = flow($exchangeAnswers)->finish($session, array('error' => 'access_denied', 'state' => $state), 'https://shop.example/');
check('cancel exchanges nothing', $res['result'] === TackConnect::FINISH_CANCELLED && ScriptedConnectClient::$log === array());

list($session, $state) = started($requestAnswer, $store);
$res = flow(array('POST /storefront-connect/zencart/exchange' => array(400, '{"error":"invalid_grant","message":"invalid"}')))->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/');
check('a refused code saves nothing', $res['result'] === TackConnect::FAIL_REFUSED_CODE && !isset($res['apiKey']));

list($session, $state) = started($requestAnswer, $store);
$a = $exchangeAnswers;
$a['GET /integrations/zencart/ping'] = array(403, '{"message":"limit"}');
$res = flow($a)->finish($session, array('code' => $code, 'state' => $state), 'https://shop.example/');
check('a key whose test fails is saved with a warning, never "connected"', $res['result'] === TackConnect::FINISH_CONNECTED_UNTESTED && $res['apiKey'] === $KEY && $res['detail'] === 'limit');

// ── Disconnect ──────────────────────────────────────────────────────────────

$f = flow(array(
    'GET /integrations/zencart/ping' => array(200, '{"ok":true,"connectedVia":"connect","capabilities":["plugin_key_revoke"]}'),
    'POST /integrations/zencart/plugin-key/revoke' => array(204, ''),
));
check('a Connect key is revoked with the saved key', $f->revokeIfConnected($KEY) === 'revoked'
    && ScriptedConnectClient::$log[1]['call'] === 'POST /integrations/zencart/plugin-key/revoke'
    && in_array('X-Api-Key: ' . $KEY, ScriptedConnectClient::$log[1]['headers'], true));
$f = flow(array('GET /integrations/zencart/ping' => array(200, '{"ok":true,"connectedVia":"api_key","capabilities":["plugin_key_revoke"]}')));
check('a pasted key is only removed (no revoke call)', $f->revokeIfConnected($KEY) === 'pasted' && count(ScriptedConnectClient::$log) === 1);
$f = flow(array('GET /integrations/zencart/ping' => array(200, '{"ok":true}')));
check('an older TackQuote (no connectedVia or capability) is "unconfirmed" and revokes nothing', $f->revokeIfConnected($KEY) === 'unconfirmed' && count(ScriptedConnectClient::$log) === 1);

// Every outcome has a sentence.
require __DIR__ . '/../admin/includes/languages/english/extra_definitions/tack_quote.php';
$missing = array();
$ref = new ReflectionClass('TackConnect');
foreach ($ref->getConstants() as $name => $value) {
    if (preg_match('/^(START|FINISH|FAIL)_/', $name) && !defined('TACK_QUOTE_TEXT_CONNECT_' . strtoupper($value))) {
        $missing[] = $value;
    }
}
check('every Connect outcome has its own admin sentence (' . implode(', ', $missing) . ')', $missing === array());

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit(empty($failures) ? 0 : 1);

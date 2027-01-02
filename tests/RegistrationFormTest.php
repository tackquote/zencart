<?php
/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key recognition (G5) and the lifecycle notice (G2).
 *
 * Self-contained (no Zen Cart, no network): only transport() is scripted.
 *
 * Mutations, each turns a check here red:
 *   Z1 TackRegistrationForm::shopperError(): drop the status check, return $message at the end,
 *      or drop `$fields ||`.
 *   Z6 ajax_tack_quote_request.php: drop the error_log() line.
 *   Z5 TackApiClient::refusedFields(): return array().
 *   Z2 TackRegistrationForm::collect(): read every posted key, not only the policy's.
 *   Z3 TackApiClient::exchange(): stop recording `code` in lastFailure.
 *   Z4 TackApiClient::notifyLifecycle(): drop the capability check.
 *
 * Run: php tests/RegistrationFormTest.php   (exit 0 = all passed)
 */

// Without this the client's bootstrap guard calls exit('...'), which exits 0 and makes
// this file pass without running a single check.
define('TACK_QUOTE_STANDALONE_TEST', true);
require __DIR__ . '/../includes/classes/tack_api_client.php';
require __DIR__ . '/../includes/classes/tack_registration_form.php';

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

class RegScriptedClient extends TackApiClient
{
    public $answers = array();
    public $calls = array();

    protected function transport($method, $path, $body = null, $base = null)
    {
        $this->calls[] = array($method . ' ' . $path, $body, $this->timeout);

        return isset($this->answers[$path])
            ? array('error' => null, 'status' => $this->answers[$path][0], 'body' => $this->answers[$path][1])
            : array('error' => 'Connection error: refused', 'status' => 0, 'body' => '');
    }
}

if (isset($argv[1]) && $argv[1] === 'refused') {
    // The real endpoint, run by the check below. The grid stands in for TackQuote's answer.
    class RefusingGrid
    {
        public function product($id)
        {
            return array('products_id' => $id);
        }

        public function chosenLines()
        {
            return array(array('sku' => 'A', 'name' => 'A', 'quantity' => 1, 'unitPrice' => 1.0));
        }

        public function sendQuote($client, $payload)
        {
            $client->lastFailure = array('status' => 400, 'code' => '', 'fields' => array('note', 'lineItems.0.name'));

            return 'lineItems.0.name must be shorter than or equal to 500 characters';
        }
    }
    function tack_quote_option_grid_service()
    {
        return new RefusingGrid();
    }
    define('TABLE_PRODUCTS', 'p');
    define('TABLE_PRODUCTS_DESCRIPTION', 'pd');
    define('TACK_API_URL', 'https://api.example.test/v1');
    define('TACK_API_KEY', 'tk_test');
    define('DIR_WS_CLASSES', __DIR__ . '/../includes/classes/');
    $_SESSION = array('languages_id' => 1);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = array('email' => 'a@example.com', 'products_id' => '7');
    $db = new class {
        public $EOF = false;
        public $fields = array('products_model' => 'A', 'products_price' => '1', 'products_name' => 'A');

        public function Execute($sql)
        {
            return $this;
        }
    };
    $root = sys_get_temp_dir() . '/tack-refused-test-' . getmypid();
    mkdir($root . '/includes', 0700, true);
    touch($root . '/includes/application_top.php');
    register_shutdown_function(function () use ($root) {
        unlink($root . '/includes/application_top.php');
        rmdir($root . '/includes');
        rmdir($root);
    });
    ini_set('error_log', $argv[2]);
    chdir($root);
    require __DIR__ . '/../ajax_tack_quote_request.php';
}

$policy = array(
    'mode' => 'both',
    'allowCompany' => true,
    'requiredCompanyFields' => array('taxRegistrationNumber'),
    'companyFieldLabels' => array('taxRegistrationNumber' => 'Tax / VAT registration number'),
    'customFields' => array(
        array('key' => 'industry', 'label' => 'Industry <b>', 'type' => 'select', 'required' => true, 'options' => array('Retail', 'Trade'), 'appliesTo' => 'both'),
        array('key' => 'terms', 'label' => 'I accept', 'type' => 'checkbox', 'required' => true, 'options' => array(), 'appliesTo' => 'company'),
        array('key' => 'bad key!', 'label' => 'x', 'type' => 'text', 'required' => false, 'options' => array(), 'appliesTo' => 'both'),
    ),
);

// G3
check('no policy (older TackQuote): no fields, nothing sent', TackRegistrationForm::fields(null) === array()
    && TackRegistrationForm::html(null) === '' && TackRegistrationForm::collect(null, array(), array('industry' => 'Retail'), false) === array());
$keys = array();
foreach (TackRegistrationForm::fields($policy) as $f) {
    $keys[] = $f['key'];
}
check('the policy renders its fields, bad keys dropped', $keys === array('taxRegistrationNumber', 'industry', 'terms'));
$html = TackRegistrationForm::html($policy);
check('labels are escaped', strpos($html, 'Industry &lt;b&gt;') !== false && strpos($html, '<b>') === false);
$answers = TackRegistrationForm::collect($policy, array(), array('industry' => ' Trade ', 'injected' => 'x'), false);
check('an individual request sends only the policy\'s answers', $answers === array('customFields' => array('industry' => 'Trade')));

// G4
$say = array('unavailable' => 'Later.', 'email' => 'Email?', 'check' => 'Check: %s.', 'company_only' => 'Company?', 'work_email' => 'Work email?',
    'labels' => array('note' => 'Note', 'company' => 'Details', 'customFields' => 'Details'));
$shown = function ($status, $text, $fields = array()) use ($say) {
    return TackRegistrationForm::shopperError(array('status' => $status, 'code' => '', 'fields' => $fields), $text, $say);
};
foreach (array(400, 422) as $status) {
    check($status . ' says which fields, in the store\'s words', $shown($status, 'buyerEmail must be an email', array('buyerEmail')) === 'Email?'
        && $shown($status, 'x', array('customFields', 'lineItems.0.name', 'note', 'company.city')) === 'Check: Note, Details.');
    $raw = array($shown($status, 'lineItems.0.name must be shorter than or equal to 500 characters', array('lineItems.0.name')), $shown($status, 'The widget is required.', array('lineItems')));
    foreach (array('buyerEmail is required', 'Invalid tenant', 'Plan limit reached', '', str_repeat('Industry is required. ', 60)) as $text) {
        $raw[] = $shown($status, $text);
    }
    check($status . ' never shows raw server text', array_unique($raw) === array('Later.'));
    $own = true;
    foreach (array('Industry is required.', 'Industry is required. Terms must be accepted.', 'Size must be one of: 1, 2.5.') as $text) {
        $own = $own && $shown($status, $text) === $text;
    }
    check($status . ' shows what the seller asks for', $own && $shown($status, 'A company name is required to register, this store sells to businesses only.') === 'Company?'
        && $shown($status, 'Please register with your company email address. Personal and temporary email providers are not accepted for company accounts.') === 'Work email?');
}
$allFixed = TackRegistrationForm::shopperError(null, 'Industry is required.', $say) === 'Later.';
foreach (array(0, 401, 403, 404, 500, 503) as $status) {
    $allFixed = $allFixed && $shown($status, 'Industry is required.', array('buyerEmail')) === 'Later.';
}
check('401/403/404/5xx/no answer show the fixed line', $allFixed);
$c = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live');
$fields = function ($answer) use ($c) {
    $c->answers['/integrations/zencart/quote-requests'] = array(400, json_encode($answer));
    $c->createQuoteRequest(array());

    return $c->lastFailure['fields'];
};
$texts = array('buyerEmail must be an email', 'lineItems.0.name must be shorter than or equal to 500 characters');
check('an answer tells which fields it refuses, an older TackQuote\'s too', $fields(array('message' => $texts)) === array('buyerEmail', 'lineItems.0.name')
    && $fields(array('message' => $texts, 'fields' => array(array('field' => 'phone', 'message' => 'x')))) === array('phone')
    && $fields(array('message' => 'Industry is required.')) === array());

$log = tempnam(sys_get_temp_dir(), 'tack');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' refused ' . escapeshellarg($log), $out);
check('the shopper reads the store\'s words and the log has the original', json_decode(end($out), true) === array('success' => false, 'message' => 'Please check these details. They may be missing, too long or not valid: Note.')
    && strpos(file_get_contents($log), 'HTTP 400): lineItems.0.name must be shorter') !== false);
unlink($log);

// G5
$c = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live');
$c->answers['/integrations/zencart/quote-requests'] = array(401, '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key"}');
$out = $c->createQuoteRequest(array('buyerEmail' => 'b@example.com'));
check('a 401 api_key_invalid is recognised as a revoked key', is_string($out) && TackRegistrationForm::isKeyRevoked($c->lastFailure));
$c->answers['/integrations/zencart/quote-requests'] = array(403, '{"error":"PLAN_LIMIT_EXCEEDED","message":"limit"}');
$c->createQuoteRequest(array('buyerEmail' => 'b@example.com'));
check('a 403 is not a revoked key', !TackRegistrationForm::isKeyRevoked($c->lastFailure));
check('the revoked marker is a short hash, never the key', TackRegistrationForm::revokedMarker('sk_live') !== 'sk_live'
    && strlen(TackRegistrationForm::revokedMarker('sk_live')) === 16);

// G2
$c = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live');
$c->answers['/integrations/zencart/plugin-lifecycle'] = array(200, '{"ok":true,"recorded":true}');
check('lifecycle is sent with {event, pluginVersion} and a 3 s timeout', $c->notifyLifecycle('deactivated', array('lifecycle'))
    && $c->calls[0][0] === 'POST /integrations/zencart/plugin-lifecycle'
    && $c->calls[0][1] === array('event' => 'deactivated', 'pluginVersion' => TackApiClient::VERSION)
    && $c->calls[0][2] === 3);
$c->calls = array();
check('an older TackQuote (no lifecycle capability) is not asked', !$c->notifyLifecycle('deactivated', array('quotes')) && $c->calls === array());
check('an unknown event is refused', !$c->notifyLifecycle('exploded', null));

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit(empty($failures) ? 0 : 1);

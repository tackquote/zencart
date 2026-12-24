<?php
/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key recognition (G5) and the lifecycle notice (G2).
 *
 * Self-contained (no Zen Cart, no network): only transport() is scripted.
 *
 * Mutations, each turns a check here red:
 *   Z1 TackRegistrationForm::shopperError(): pass the server message for every status.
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
$fixed = 'We could not send your quote request right now.';
check('422 passes the server message', TackRegistrationForm::shopperError(array('status' => 422, 'code' => ''), 'Industry is required.', $fixed) === 'Industry is required.');
$allFixed = true;
foreach (array(0, 401, 403, 404, 500, 503) as $status) {
    $allFixed = $allFixed && TackRegistrationForm::shopperError(array('status' => $status, 'code' => ''), 'Plan limit reached', $fixed) === $fixed;
}
check('401/403/404/5xx/no answer show the fixed line', $allFixed);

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

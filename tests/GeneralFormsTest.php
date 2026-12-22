<?php
/**
 * TackQuote General forms (1.4.0): link rules, the saved-list lookup, the frame, the
 * storefront function and the sidebox. Self-contained (no Zen Cart, no network).
 *
 * Mutations (applied, red, restored):
 *   Z1  isAllowedHost() returns true          -> accept/refuse table
 *   Z2  `e.source!==f.contentWindow` removed   -> listener checks
 *   Z3  findSaved() skips the second validate -> "a tampered saved link renders nothing"
 *   Z4  html() drops the escaper on the title -> "the title is escaped"
 *
 * Run: php tests/GeneralFormsTest.php   (exit 0 = all passed)
 */

define('TACK_QUOTE_STANDALONE_TEST', true);
require __DIR__ . '/../includes/classes/tack_api_client.php';
require __DIR__ . '/../includes/classes/tack_general_forms.php';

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

$api = 'https://api.tackquote.com/v1';
$ok = 'https://tackquote.com/f/acme/contact-us?embed=1';
$cases = array(
    array($ok, $api, $ok),
    array('https://TackQuote.com/f/acme/contact-us?embed=1', $api, $ok),
    array('https://tackquote.com/f/Old_Slug-2/form1?embed=1', $api, 'https://tackquote.com/f/Old_Slug-2/form1?embed=1'),
    array('http://tackquote.com/f/acme/contact-us?embed=1', $api, ''),
    array('https://evil.example/f/acme/contact-us?embed=1', $api, ''),
    array('https://tackquote.com.evil.example/f/acme/contact-us?embed=1', $api, ''),
    array('https://app.tackquote.com/f/acme/contact-us?embed=1', $api, ''),
    array('https://tackquote.com:8443/f/acme/contact-us?embed=1', $api, ''),
    array('https://u:p@tackquote.com/f/acme/contact-us?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/contact-us?embed=1#x', $api, ''),
    array('https://tackquote.com/f/acme/contact-us?embed=1&x=2', $api, ''),
    array('https://tackquote.com/f/acme/contact-us?embed=0', $api, ''),
    array('https://tackquote.com/f/acme/contact-us', $api, ''),
    array('https://tackquote.com/f/acme/contact-us/?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/Contact?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/a--b?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/x/y?embed=1', $api, ''),
    array('https://tackquote.com/f/../admin?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/contact%2Dus?embed=1', $api, ''),
    array($ok . "\n", $api, ''),
    array(' ' . $ok, $api, ''),
    array('https://tackquote.com\\@evil.example/f/acme/contact-us?embed=1', $api, ''),
    array('https:/tackquote.com/f/acme/contact-us?embed=1', $api, ''),
    array('//tackquote.com/f/acme/contact-us?embed=1', $api, ''),
    array('javascript:alert(1)//tackquote.com/f/a/b?embed=1', $api, ''),
    array('https://tackquote.com/f/acme/' . str_repeat('a', 121) . '?embed=1', $api, ''),
    array('', $api, ''),
    array(array('x'), $api, ''),
    array('https://example.org/f/acme/contact-us?embed=1', 'https://api.example.org/v1', 'https://example.org/f/acme/contact-us?embed=1'),
    array($ok, 'https://api.example.org/v1', ''),
    array($ok, 'http://localhost:3001/v1', $ok),
    array('https://staging.tackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', 'https://staging.tackquote.com/f/acme/contact-us?embed=1'),
    array('https://nottackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', ''),
);
foreach ($cases as $i => $c) {
    $got = TackGeneralForms::validateEmbedUrl($c[0], $c[1]);
    check('link case ' . $i . ' ' . json_encode($c[0]) . ' (got ' . json_encode($got) . ')', $got === $c[2]);
}

$saved = json_encode(array(array('id' => 'x', 'name' => 'Trade "quote" <b>', 'slug' => 'contact-us', 'embedUrl' => $ok)));
check('a saved form is found by slug', TackGeneralForms::findSaved('contact-us', $saved, $api) !== null);
check('an unknown or malformed slug renders nothing', TackGeneralForms::findSaved('nope', $saved, $api) === null
    && TackGeneralForms::findSaved("contact-us'", $saved, $api) === null && TackGeneralForms::findSaved(null, $saved, $api) === null);
check('a saved link that no longer passes (API URL changed) renders nothing', TackGeneralForms::findSaved('contact-us', $saved, 'https://api.example.org/v1') === null);
$tampered = json_encode(array(array('name' => 'x', 'slug' => 'contact-us', 'embedUrl' => 'https://evil.example/f/acme/contact-us?embed=1')));
check('a tampered saved link renders nothing', TackGeneralForms::findSaved('contact-us', $tampered, $api) === null);
check('an unreadable saved list renders nothing', TackGeneralForms::findSaved('contact-us', '{not json', $api) === null);

$esc = function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};
$html = TackGeneralForms::html(TackGeneralForms::findSaved('contact-us', $saved, $api), $esc);
check('the iframe frames the checked link', strpos($html, 'src="https://tackquote.com/f/acme/contact-us?embed=1"') !== false);
check('the frame id is tackquote-form-<slug>-<8 hex>', preg_match('/id="tackquote-form-contact-us-[0-9a-f]{8}"/', $html) === 1);
check('sandbox, referrer policy and lazy loading as the contract says',
    strpos($html, 'sandbox="allow-scripts allow-forms allow-same-origin allow-popups"') !== false
    && strpos($html, 'referrerpolicy="strict-origin-when-cross-origin"') !== false && strpos($html, 'loading="lazy"') !== false);
check('the title is escaped', strpos($html, 'title="Trade &quot;quote&quot; &lt;b&gt;"') !== false);
foreach (array('o="https:\/\/tackquote.com"', 'e.origin!==o', 'e.source!==f.contentWindow', 'd.type!=="tackquote:form-height"',
    'typeof h!=="number"||!isFinite(h)', 'Math.min(10000,Math.max(100,') as $needle) {
    check('listener has ' . $needle, strpos($html, $needle) !== false);
}

// The list: route, cleaning, freshness, failures.
class GfClient extends TackApiClient
{
    public $calls = array();
    public $answer;
    protected function exchange($method, $path, $body = null, $base = null)
    {
        $this->calls[] = $method . ' ' . $path;
        return $this->answer;
    }
}
$client = new GfClient($api, 'k');
$client->answer = array('status' => 200, 'error' => null, 'data' => array('forms' => array(
    array('id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'name' => 'Contact <b>us</b>', 'embedUrl' => $ok),
    array('id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Bad', 'embedUrl' => 'https://evil.example/f/acme/x?embed=1'),
)));
$r = TackGeneralForms::refresh($client, $api, '', 0, false, 1000);
check('the list is asked from /integrations/zencart/general-forms', $client->calls === array('GET /integrations/zencart/general-forms'));
check('only valid entries are kept and saved', $r['ok'] && count($r['forms']) === 1 && $r['forms'][0]['name'] === 'Contact us'
    && json_decode($r['save'], true) === $r['forms']);
$r2 = TackGeneralForms::refresh($client, $api, $r['save'], 1200, false, 1000);
check('a fresh saved list is not asked again', count($client->calls) === 1 && $r2['forms'] === $r['forms'] && $r2['save'] === null);
$client->answer = array('status' => 401, 'error' => 'Invalid API key', 'data' => array());
$r3 = TackGeneralForms::refresh($client, $api, $r['save'], 0, true, 1000);
check('a failure keeps the saved list and saves nothing', $r3['ok'] === false && $r3['status'] === 401 && $r3['save'] === null && $r3['forms'] === $r['forms']);
$noKey = new TackApiClient($api, '');
$nk = $noKey->getGeneralForms();
check('no API key: no request, an error', $nk['error'] !== null);

// The storefront function and the sidebox.
define('DIR_FS_CATALOG', dirname(__DIR__) . '/');
define('DIR_WS_CLASSES', 'includes/classes/');
define('TACK_API_URL', $api);
define('TACK_GENERAL_FORMS', $saved);
define('TACK_GENERAL_FORM_SIDEBOX', 'contact-us');
function zen_output_string_protected($s)
{
    return htmlspecialchars((string) $s, ENT_COMPAT, 'UTF-8');
}
require __DIR__ . '/../includes/functions/extra_functions/tack_quote_general_forms.php';
check('tack_quote_general_form() renders a saved form', strpos(tack_quote_general_form('contact-us'), '<iframe src="https://tackquote.com/f/acme/contact-us?embed=1"') === 0
    || strpos(tack_quote_general_form('contact-us'), '<iframe src="https://tackquote.com/f/acme/contact-us?embed=1"') !== false);
check('tack_quote_general_form() renders nothing for an unknown form', tack_quote_general_form('other') === '');

class GfTemplate
{
    public function get_template_dir($file, $a, $b, $kind)
    {
        return $kind === 'sideboxes' ? dirname(__DIR__) . '/includes/templates/template_default/sideboxes' : sys_get_temp_dir();
    }
}
define('DIR_WS_TEMPLATE', 'includes/templates/template_default/');
$template = new GfTemplate();
$current_page_base = 'index';
$box_id = 'tackquoteform';
$column_box_default = 'tack_gf_column_box_' . getmypid() . '.php';
file_put_contents(sys_get_temp_dir() . '/' . $column_box_default, '<?php $GLOBALS["gf_box"] = array($title, $content);');
require __DIR__ . '/../includes/modules/sideboxes/tack_quote_form.php';
check('the sidebox renders the configured form in a column box', isset($GLOBALS['gf_box'])
    && strpos($GLOBALS['gf_box'][1], 'class="sideBoxContent"') !== false && strpos($GLOBALS['gf_box'][1], '<iframe') !== false);
@unlink(sys_get_temp_dir() . '/' . $column_box_default);

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit(empty($failures) ? 0 : 1);

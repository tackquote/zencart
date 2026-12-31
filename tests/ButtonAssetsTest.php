<?php
/**
 * The button loads its styles and scripts from the theme it was copied to, and from
 * template_default when that theme holds only the button. Run: php tests/ButtonAssetsTest.php
 */

$failed = 0;
function check($name, $ok)
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failed += $ok ? 0 : 1;
}

define('TACK_ENABLE_WIDGET', 'true');
define('TACK_API_KEY', 'test');
define('FILENAME_SHOPPING_CART', 'shopping_cart');
$_GET['products_id'] = '7';

function zen_href_link($page)
{
    return 'index.php?main_page=' . $page;
}

class GridStub
{
    public function product($id)
    {
        return array($id);
    }

    public function fits($product)
    {
        return true;
    }
}

function tack_quote_option_grid()
{
    return new GridStub();
}

$module = __DIR__ . '/../includes/templates/template_default/';
$files = array(
    'css/tack_quote_button.css',
    'jscript/tack_quote_button.js',
    'jscript/tack_option_grid.js',
    'jscript/shared/tack_option_grid.js',
);
$root = sys_get_temp_dir() . '/tack-button-' . getmypid() . '/includes/templates/';
$themes = array(
    'template_default' => array('files' => true, 'loads' => 'template_default'),
    'responsive_classic' => array('files' => true, 'loads' => 'responsive_classic'),
    'only_button' => array('files' => false, 'loads' => 'template_default'),
);
foreach ($themes as $theme => $case) {
    foreach (array('templates', 'css', 'jscript/shared') as $folder) {
        mkdir($root . $theme . '/' . $folder, 0777, true);
    }
    copy($module . 'templates/tpl_tack_quote_button.php', $root . $theme . '/templates/tpl_tack_quote_button.php');
    if ($case['files']) {
        foreach ($files as $file) {
            copy($module . $file, $root . $theme . '/' . $file);
        }
    }
}
foreach ($themes as $theme => $case) {
    ob_start();
    include $root . $theme . '/templates/tpl_tack_quote_button.php';
    $html = ob_get_clean();
    preg_match_all('~(?:href|src|data-script)="(includes/[^"?]+)\?v=\d+"~', $html, $found);
    $expected = array();
    foreach ($files as $file) {
        $expected[] = 'includes/templates/' . $case['loads'] . '/' . $file;
    }
    check($theme . ' loads its four files from ' . $case['loads'], $found[1] === $expected);
}

echo $failed ? "$failed failed\n" : "All checks passed\n";
exit($failed ? 1 : 0);

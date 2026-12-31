<?php
/**
 * TackQuote for Zen Cart: the size and color grid's requests, all POST and all JSON.
 *
 * URL (once copied into the storefront root): /ajax_tack_quote_grid.php
 *
 * `do` is grid (what to draw), check (price and check what is typed) or add (into the
 * store's cart; it needs this session's token). Called by
 * includes/templates/template_default/jscript/tack_option_grid.js; the answers come from
 * includes/classes/tack_option_grid.php.
 */

require('includes/application_top.php');

if (!class_exists('TackOptionGrid')) {
    require_once(DIR_FS_CATALOG . 'includes/classes/tack_option_grid.php');
}

list($tackStatus, $tackBody) = TackOptionGrid::respond(
    isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '',
    $_POST,
    tack_quote_option_grid(),
    isset($_SESSION['securityToken']) ? (string) $_SESSION['securityToken'] : ''
);

http_response_code($tackStatus);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($tackBody);
exit;

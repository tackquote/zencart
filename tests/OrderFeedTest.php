<?php
/**
 * GET /orders and GET /orders/{id} of tack-connector/index.php, run as a request in a store of
 * stand-ins, and the setting behind `paid`.
 *
 * Mutations, each turns a check here red:
 *   F1 send `paid` while no status is chosen, or for a status the store no longer has.
 *   F2 send 1 as the rate of an order that has none.
 *   F3 stop converting the amounts.
 *   F4 post the boxes as a list (Zen Cart 1.5.7 cannot save one).
 *
 * Run: php tests/OrderFeedTest.php   (exit 0 = all passed)
 */
$passed = 0;
$failures = array();
function check($label, $ok, $seen = null)
{
    global $passed, $failures;
    $ok ? $passed++ : $failures[] = $label;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $seen === null ? '' : ' -- ' . json_encode($seen)) . PHP_EOL;
}

$root = sys_get_temp_dir() . '/tack-order-feed-' . getmypid();
mkdir("$root/includes", 0700, true);
mkdir("$root/tack-connector");
copy(__DIR__ . '/../tack-connector/index.php', "$root/tack-connector/index.php");
file_put_contents("$root/includes/application_top.php", <<<'PHP'
<?php
foreach (array('ORDERS', 'ORDERS_STATUS', 'ORDERS_PRODUCTS', 'ORDERS_STATUS_HISTORY') as $t) define('TABLE_' . $t, 'zen_' . strtolower($t));
define('DIR_FS_CATALOG', dirname(__DIR__) . '/');
define('TACK_CONNECTOR_TOKEN', 'feed-token');
define('DEFAULT_CURRENCY', 'USD');
if (getenv('PAID') !== false) define('TACK_PAID_ORDER_STATUSES', getenv('PAID'));
$_SESSION = array('languages_id' => 1);
class Rows
{
    public $EOF; public $fields = array(); private $rows;
    public function __construct($rows) { $this->rows = $rows; $this->MoveNext(); }
    public function MoveNext() { $this->EOF = !$this->rows; $this->fields = $this->rows ? array_shift($this->rows) : array(); }
}
class FeedDb
{
    public function Execute($sql)
    {
        if (strpos($sql, 'SELECT DISTINCT orders_status_id') === 0) {
            preg_match('/IN \(([\d,]+)\)/', $sql, $m);
            $rows = array();
            foreach (array_intersect(array(1, 2, 3, 5), explode(',', $m[1])) as $id) $rows[] = array('orders_status_id' => (string) $id);
            return new Rows($rows);
        }
        if (strpos($sql, 'FROM zen_orders o') !== false) {
            $rows = array();
            foreach (array(array(7, 5, 'Delivered', '0.920000'), array(8, 3, 'Shipped', '0.000000'), array(9, 1, 'Pending', null)) as $o) {
                if (strpos($sql, 'o.orders_id = ') !== false && strpos($sql, 'o.orders_id = ' . $o[0]) === false) continue;
                $rows[] = array('orders_id' => (string) $o[0], 'orders_status' => (string) $o[1], 'orders_status_name' => $o[2],
                    'order_total' => '100.0000', 'currency' => 'EUR', 'currency_value' => $o[3], 'date_purchased' => '2027-01-02 10:00:00');
            }
            return new Rows($rows);
        }
        if (strpos($sql, 'FROM zen_orders_products') !== false) {
            return new Rows(array(array('orders_id' => '7', 'products_id' => '1', 'products_model' => 'A', 'products_name' => 'Tee', 'products_quantity' => '2', 'final_price' => '50.0000')));
        }
        return new Rows(array());
    }
}
$db = new FeedDb();
PHP);
file_put_contents("$root/run.php", '<?php $_SERVER = array("REQUEST_METHOD" => "GET", "HTTP_AUTHORIZATION" => "Bearer feed-token"); $_GET = array("tack_path" => $argv[1]); require __DIR__ . "/tack-connector/index.php";');

/** The answer's text: whether `paid` is a boolean can only be seen there. */
function feed($paid = null, $path = 'orders')
{
    global $root;
    return (string) shell_exec(($paid === null ? 'env -u PAID ' : 'PAID=' . escapeshellarg($paid) . ' ')
        . escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg("$root/run.php") . ' ' . $path . ' 2>&1');
}

foreach (array('a store before the upgrade patch' => null, 'as installed' => '', 'only a status that was deleted' => '99') as $when => $paid) {
    $text = feed($paid);
    check("$when: no paid field", strpos($text, '"id":7') !== false && strpos($text, '"paid"') === false, $text);
}
$text = feed('5, 99');
check('a chosen status is paid, another is not, as true and false', substr_count($text, '"paid":true') === 1 && substr_count($text, '"paid":false') === 2, $text);
$orders = json_decode($text, true)['orders'];
check('the chosen one is the one that is paid', array_column($orders, 'paid', 'id') === array(7 => true, 8 => false, 9 => false));
check('the same for one order', json_decode(feed('5', 'orders/7'), true)['paid'] === true && json_decode(feed('5', 'orders/8'), true)['paid'] === false);
check('the rate is the stored one, not 1', array_column($orders, 'currency_value') === array('0.920000', '0.000000', null), $orders);
check('with the currency the store keeps amounts in', array_column($orders, 'base_currency') === array('USD', 'USD', 'USD'));
check('amounts are still converted', $orders[0]['total'] === '92.0000' && $orders[0]['lineItems'][0]['price'] == 46 && $orders[1]['total'] === '100.0000', $orders[0]);

foreach (array('tack-connector/index.php', 'includes/application_top.php', 'run.php') as $file) unlink("$root/$file");
foreach (array('tack-connector', 'includes', '') as $dir) rmdir("$root/$dir");

// ---- The setting in Configuration > TackQuote.
define('IS_ADMIN_FLAG', true);
define('TABLE_ORDERS_STATUS', 'zen_orders_status');
$_SESSION['languages_id'] = 1;
function zen_output_string_protected($text) { return htmlspecialchars($text, ENT_QUOTES); }
function zen_draw_hidden_field($name, $value) { return '<input type="hidden" name="' . $name . '" value="' . $value . '">'; }
class StatusRows
{
    public $EOF = false; public $fields; private $rows = array(array(2, 'Processing'), array(5, 'Paid <now>'));
    public function __construct() { $this->MoveNext(); }
    public function MoveNext() { $r = array_shift($this->rows); $this->EOF = $r === null; $this->fields = $r ? array('orders_status_id' => (string) $r[0], 'orders_status_name' => $r[1]) : array(); }
}
$db = new class { public function Execute($sql) { return new StatusRows(); } };
require __DIR__ . '/../admin/includes/functions/extra_functions/tack_quote_order_statuses.php';
$html = tack_quote_cfg_order_statuses('5, 99', 'cfg_12');
check('one field is posted, with the statuses that exist', substr_count($html, 'name=') === 1 && strpos($html, 'name="configuration[cfg_12]" value="5"') !== false, $html);
check('each status has a box, and the chosen one is ticked', substr_count($html, 'type="checkbox"') === 2 && preg_match('/value="5" checked/', $html) === 1 && preg_match('/value="2" checked/', $html) === 0, $html);
check('a status name cannot be markup', strpos($html, '<now>') === false && strpos(tack_quote_cfg_order_status_names('5'), '<now>') === false);
check('the older page posts the field it reads', strpos(tack_quote_cfg_order_statuses(''), 'name="configuration_value" value=""') !== false);
check('and lists the names', tack_quote_cfg_order_status_names('5, 2, 99') === 'Processing, Paid &lt;now&gt;');

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit($failures ? 1 : 0);

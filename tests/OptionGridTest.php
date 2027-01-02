<?php
/**
 * The size and color grid (includes/classes/tack_option_grid.php, ajax_tack_quote_grid.php,
 * the partial and the quote request's `lines`).
 *
 * Runs the REAL TackOptionGrid and TackApiClient. Only the raw cURL call is scripted, and the
 * store's functions, cart and tables are small stand-ins that name the Zen Cart 2.2.3 source
 * they follow.
 *
 * Mutations, each turns a check here red:
 *   G1 tack_quote_option_grid(): drop isSupported() (older TackQuote).
 *   G2 tack_quote_option_grid(): drop isEnabled() (an update changes a storefront).
 *   G3 optionsOf(): drop the option type check.
 *   G4 describe(): keep TackQuote's unitPrice.
 *   G5 pricesShown(): ignore the visitor switch.
 *   G6 breaksOf(): invert products_mixed_discount_quantity.
 *   G7 pricesOf(): forget what the cart holds.
 *   G8 respond(): accept any token for `add`.
 *   G0 quoteLines(): drop the store_ids check -> "model, name with the options".
 *   G0b sendQuote(): drop the second request, the config write, or the `!== 400` check
 *       -> "gets the request without them", "stay out until the next ping", "is sent once".
 *   G9 quoteLines(): send externalProductId, or accept another product's option.
 *   G10 add(): report every line as added.
 *   G11 add(): pass only the typed units (add_cart() sets a quantity).
 *   G12 pricedRows(): leave the copy in the session.
 *   G13 storeProblems(): judge the smallest quantity on each option although it is mixed.
 *   G14 canBuy(): always yes.
 *   G15 optionsOf(): drop the one-time charge check, or keep a display only value.
 *   G16 pricesShown(): drop zen_check_show_prices().
 *   G17 idOf(): keep the page's order (two orders of one choice become two ids).
 *   G18 breaksOf(): ignore products_priced_by_attribute.
 *   G19 the request endpoint: ignore `lines`.
 *   G20 evaluate(): let layout() ask, or drop rulesBroken().
 *   G22 chosenLines(): let a missing option pass, keep a display only value, ignore the quantity,
 *       drop the one-time charge, or send externalProductId; the endpoint: ignore its answer.
 *   G21 countAsk(): always yes. layout(): forget the old layout.
 *
 * Run: php tests/OptionGridTest.php   (exit 0 = all passed)
 */

define('TACK_QUOTE_STANDALONE_TEST', true);
define('IS_ADMIN_FLAG', false);
define('DIR_FS_CATALOG', dirname(__DIR__) . '/');
define('DIR_WS_IMAGES', 'images/');
define('DIR_FS_SQL_CACHE', sys_get_temp_dir() . '/tack-grid-test-' . getmypid());
foreach (array('PRODUCTS', 'PRODUCTS_DESCRIPTION', 'PRODUCTS_OPTIONS', 'PRODUCTS_ATTRIBUTES', 'PRODUCTS_OPTIONS_VALUES', 'PRODUCTS_DISCOUNT_QUANTITY') as $table) {
    define('TABLE_' . $table, 'zc_' . strtolower($table));
}
define('PRODUCTS_OPTIONS_TYPE_SELECT', 0);
define('PRODUCTS_OPTIONS_TYPE_RADIO', '2');
define('PRODUCTS_OPTIONS_TYPE_TEXT', '1');
define('PRODUCTS_OPTIONS_TYPE_CHECKBOX', '3');
define('PRODUCTS_OPTIONS_TYPE_FILE', '4');
define('PRODUCTS_OPTIONS_TYPE_READONLY', '5');
define('PRODUCTS_OPTIONS_SORT_ORDER', '0');
define('PRODUCTS_OPTIONS_SORT_BY_PRICE', '1');
define('DEFAULT_CURRENCY', 'USD');
define('CUSTOMERS_APPROVAL', '0');
define('PROJECT_VERSION_MAJOR', '2');
// The cases that need another value of a constant run this file again in a new process.
$case = isset($argv[1]) ? $argv[1] : '';
define('STOCK_ALLOW_CHECKOUT', $case === 'backorder' ? 'true' : 'false');
define('TACK_API_URL', 'https://api.example.test/v1');
define('TACK_API_KEY', 'tk_test');
define('TACK_ENABLE_WIDGET', 'true');
if ($case !== 'unpatched') {
    define('TACK_OPTION_GRID', $case === 'off' ? 'false' : 'true');
    define('TACK_GRID_VISITOR_PRICES', $case === 'hidden' ? 'false' : 'true');
}
if ($case === 'french') {
    define('TACK_GRID_ADD_ALL', 'Tout ajouter au panier');
}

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

/** queryFactoryResult: fields, EOF and foreach. */
class ZenRows implements IteratorAggregate
{
    public $fields = array();
    public $EOF = true;
    private $rows;

    public function __construct($rows)
    {
        $this->rows = array_values($rows);
        if ($rows) {
            $this->fields = $this->rows[0];
            $this->EOF = false;
        }
    }

    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        return new ArrayIterator($this->rows);
    }
}

class Store
{
    public static $product;
    public static $options;
    public static $values;
    public static $discounts;
    public static $stock;
    public static $signedIn = false;
    public static $showPrices = true;
    public static $canBuy = true;
    public static $tellsStock = '1';
    public static $config = array();

    public static function reset()
    {
        self::$product = array(
            'products_id' => '7', 'products_model' => 'SHIRT', 'products_name' => 'Work shirt &amp; tie', 'products_price' => '10.0000',
            'products_status' => '1', 'products_tax_class_id' => '1', 'products_priced_by_attribute' => '0',
            'products_discount_type' => '0', 'products_mixed_discount_quantity' => '1', 'products_quantity_mixed' => '1',
            'products_quantity_order_min' => '1', 'products_quantity_order_max' => '0', 'products_quantity_order_units' => '1',
            'product_is_call' => '0',
        );
        // The page shows color (id 5) before size (id 3): ids sort, the cart row keeps the order.
        self::$options = array(5 => array('Color', '2'), 3 => array('Size', '0'));
        self::$values = array(
            5 => array(self::value(21, 'Navy'), self::value(22, 'Red')),
            3 => array(self::value(11, 'S'), self::value(12, 'XL', array('options_values_price' => '2.5000'))),
        );
        self::$discounts = array();
        self::$stock = array('' => 100);
        self::$signedIn = false;
        self::$showPrices = true;
        self::$canBuy = true;
        self::$tellsStock = '1';
        $_SESSION = array('languages_id' => '1', 'currency' => 'USD', 'cart' => new ZenCartStandIn(), 'securityToken' => 'secret', 'cart_errors' => 'kept');
        array_map('unlink', glob(DIR_FS_SQL_CACHE . '/*') ?: array());
        $GLOBALS['api']->calls = array();
        $GLOBALS['api']->answers = array();
    }

    public static function value($id, $name, $more = array())
    {
        return $more + array(
            'options_values_id' => (string) $id, 'products_options_values_id' => (string) $id, 'products_options_values_name' => $name,
            'options_values_price' => '0.0000', 'attributes_display_only' => '0', 'attributes_price_onetime' => '0.0000',
            'attributes_required' => '0', 'attributes_price_factor_onetime' => '0.0000', 'attributes_qty_prices_onetime' => '', 'attributes_qty_prices' => '', 'attributes_image' => '',
        );
    }
}

require __DIR__ . '/query_cache.php';

class DbStandIn
{
    use RemembersQueries;

    public $sql = array();

    /** A change of the store is a later request. */
    protected function request()
    {
        return md5(serialize(array(Store::$product, Store::$options, Store::$values, Store::$discounts)));
    }

    private function run($sql)
    {
        $this->sql[] = $sql;
        $kept = ChoiceRows::answer($sql);
        if ($kept !== null) {
            return new ZenRows($kept);
        }
        if (strpos($sql, TABLE_PRODUCTS_DISCOUNT_QUANTITY) !== false) {
            return new ZenRows(array_filter(Store::$discounts, function ($row) {
                return $row['discount_qty'] > 1;
            }));
        }
        if (strpos($sql, 'FROM ' . TABLE_PRODUCTS_OPTIONS . ' ') !== false) {
            $rows = array();
            foreach (Store::$options as $id => $option) {
                $rows[] = array('products_options_id' => (string) $id, 'products_options_name' => $option[0], 'products_options_type' => $option[1]);
            }

            return new ZenRows($rows);
        }
        if (preg_match('/pa\.options_id = (\d+)/', $sql, $m)) {
            return new ZenRows(Store::$values[(int) $m[1]]);
        }
        if (strpos($sql, 'FROM ' . TABLE_PRODUCTS . ' ') !== false) {
            return new ZenRows(strpos($sql, 'p.products_id = 7') !== false && Store::$product['products_status'] === '1' ? array(Store::$product) : array());
        }
        throw new Exception('Unexpected query: ' . $sql);
    }
}

/** includes/classes/shopping_cart.php, as far as the grid uses it. */
class ZenCartStandIn
{
    public $contents = array();
    public static $refuse = false;

    public function get_quantity($id)
    {
        return isset($this->contents[$id]) ? $this->contents[$id]['qty'] : 0;
    }

    /** add_cart() then update_quantity(): the row's quantity is SET. */
    public function add_cart($productId, $qty, $attributes)
    {
        if (self::$refuse) {
            return;
        }
        $this->contents[zen_get_uprid($productId, $attributes)] = array('qty' => (float) $qty, 'attributes' => $attributes);
    }

    public function remove($id)
    {
        unset($this->contents[$id]);
    }

    /** get_products(): base or quantity price, plus each option's price. */
    public function get_products($check = false)
    {
        $_SESSION['cart_errors'] .= 'noise';
        $rows = array();
        foreach ($this->contents as $id => $row) {
            // zen_get_products_discount_price_qty() reads the SESSION's cart for a mixed product.
            $counted = Store::$product['products_mixed_discount_quantity'] === '1'
                ? array_sum(array_column($_SESSION['cart']->contents, 'qty'))
                : $row['qty'];
            $price = (float) Store::$product['products_price'];
            foreach (Store::$discounts as $discount) {
                if ($counted >= $discount['discount_qty']) {
                    $price = (float) $discount['discount_price'];
                }
            }
            $once = 0;
            foreach ($row['attributes'] as $option => $value) {
                foreach (Store::$values[(int) $option] as $known) { // `5_chk21`, as add_cart() writes a checkbox
                    $price += $known['options_values_id'] === (string) $value ? (float) $known['options_values_price'] : 0;
                    $once += $known['options_values_id'] === (string) $value ? (float) $known['attributes_price_onetime'] : 0;
                }
            }
            $rows[] = array('id' => $id, 'quantity' => $row['qty'], 'final_price' => $price, 'onetime_charges' => $once);
        }

        return $rows;
    }
}

class CurrenciesStandIn
{
    public function format($number, $convert = true)
    {
        return '$' . number_format($number, 2);
    }

    public function rateAdjusted($number)
    {
        return round($number * ($_SESSION['currency'] === 'EUR' ? 0.5 : 1), 2);
    }
}

function zen_get_uprid($id, $attributes) // functions_products.php
{
    $text = (string) $id;
    foreach ($attributes as $option => $value) {
        $text .= '{' . $option . '}' . trim((string) $value);
    }

    return $id . ':' . md5($text);
}
function zen_is_logged_in() { return Store::$signedIn; }
function zen_check_show_prices() { return Store::$showPrices; }
function zen_get_buy_now_button($id, $link) { return Store::$canBuy ? $link : 'Call for price'; }
function zen_get_show_product_switch($id, $field) { return $field === 'quantity' ? Store::$tellsStock : ''; }
function zen_get_products_stock($id) { return isset(Store::$stock[$id]) ? Store::$stock[$id] : Store::$stock['']; }
function zen_get_tax_rate($class) { return 10; }
function zen_add_tax($price, $rate) { return $price * (1 + $rate / 100); }
function zen_round($value, $places) { return round($value, $places); }
function zen_db_input($value) { return addslashes($value); }
function tack_quote_config_write($key, $value) { Store::$config[$key] = $value; }
function tack_quote_key_revoked() { return !empty(Store::$config['revoked']); }

require __DIR__ . '/../includes/classes/tack_api_client.php';
require __DIR__ . '/../includes/classes/tack_option_grid.php';
require __DIR__ . '/choice_rows.php';
define('DB_PREFIX', 'zc_');
require __DIR__ . '/../includes/functions/extra_functions/tack_quote_option_grid.php';

class ScriptedApi extends TackApiClient
{
    public $answers = array();
    public $calls = array();
    public $capabilities = array('lifecycle', 'option_grid');
    /** The seller's rules: by combination id, and for the whole grid. */
    public $rules = array();
    public $totals = array();

    protected function transport($method, $path, $body = null, $base = null)
    {
        $this->calls[] = array($method . ' ' . $path, $body, $this->timeout);
        if ($path === '/integrations/zencart/ping') {
            return array('error' => null, 'status' => 200, 'body' => json_encode(array('ok' => true, 'capabilities' => $this->capabilities)));
        }
        if (isset($this->answers[$path])) {
            return $this->answers[$path];
        }
        if ($path !== '/storefront-pricing/option-grid') {
            return array('error' => 'refused', 'status' => 0, 'body' => '');
        }
        $cells = array();
        foreach ($body['variants'] as $variant) {
            $cells[] = (isset($this->rules[$variant['id']]) ? $this->rules[$variant['id']] : array()) + array('id' => $variant['id'], 'label' => $variant['name'], 'row' => array_search($variant['values'][0], $body['options'][0]['values'], true),
                'column' => array_search($variant['values'][1], $body['options'][1]['values'], true), 'unitPrice' => 999);
        }

        return array('error' => null, 'status' => 200, 'body' => json_encode(array('status' => 'ok', 'grid' => array('rows' => array('Navy', 'Red'), 'cells' => $cells, 'breaks' => 'each') + $this->totals)));
    }

    public function last()
    {
        return $this->calls[count($this->calls) - 1];
    }
}

function ask($do, $lines = array(), $token = 'secret')
{
    $post = array('do' => $do, 'products_id' => '7', 'token' => $token, 'lines' => json_encode($lines));

    return TackOptionGrid::respond('POST', $post, $GLOBALS['grid'], 'secret');
}
function data($do, $lines = array())
{
    $got = ask($do, $lines);

    return isset($got[1]['data']) ? $got[1]['data'] : null;
}
function line($id, $quantity)
{
    return array('id' => $id, 'quantity' => $quantity);
}
function codes($answer)
{
    return array_map(function ($problem) {
        return ($problem['id'] === null ? 'all' : $problem['id']) . ' ' . $problem['code'] . (isset($problem['limit']) ? ' ' . $problem['limit'] : '') . (isset($problem['use']) ? ' use ' . $problem['use'] : '');
    }, $answer['problems']);
}
function child($case)
{
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $case, $out, $code);

    return $code === 0 ? json_decode(end($out), true) : null;
}

@mkdir(DIR_FS_SQL_CACHE);
register_shutdown_function(function () {
    array_map('unlink', glob(DIR_FS_SQL_CACHE . '/*') ?: array());
    @rmdir(DIR_FS_SQL_CACHE);
});
$db = new DbStandIn();
$currencies = new CurrenciesStandIn();
$api = new ScriptedApi(TACK_API_URL, TACK_API_KEY);
class TestGrid extends TackOptionGrid
{
    /** Each question is a request of its own, unless a check says otherwise. */
    public static $oneRequest = false;

    protected function keeper()
    {
        return new TestChoice();
    }

    protected function kept()
    {
        if (!self::$oneRequest) {
            $this->written = null;
        }

        return parent::kept();
    }
}
$grid = new TestGrid($api, 'account');
Store::reset();

$navyS = '3:11,5:21';
$navyXl = '3:12,5:21';
$redS = '3:11,5:22';

if ($case === 'after-update') {
    define('TACK_GRID_SUPPORT', json_encode(array('supported' => true, 'needs_key' => false, 'account' => substr(hash('sha256', 'account'), 0, 32), 'until' => time() + 3000)));
    $api->capabilities = array('option_grid', 'store_line_ids');
    $line = $grid->quoteLines($grid->product(7), array($navyXl => 1));
    echo json_encode(array_intersect_key($line[0], array('storeProductId' => 1, 'storeOption' => 1))) . PHP_EOL;
    exit(0);
}
if ($case === 'throttled') {
    $_SESSION['tack_quote_sent'] = array_fill(0, 30, time());
}
if ($case === 'request' || $case === 'throttled') {
    // The real endpoint, with these stand-ins for application_top.php.
    $root = sys_get_temp_dir() . '/tack-request-test-' . getmypid();
    mkdir($root . '/includes', 0700, true);
    touch($root . '/includes/application_top.php');
    register_shutdown_function(function () use ($root) {
        unlink($root . '/includes/application_top.php');
        rmdir($root . '/includes');
        rmdir($root);
    });
    chdir($root);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = array('email' => 'a@b.test', 'products_id' => '7', 'quantity' => '2', 'id' => array('5' => '21'));
    require __DIR__ . '/../ajax_tack_quote_request.php';
}
if ($case !== '') {
    $got = data('grid');
    Store::$stock = array('' => 0);
    $ready = function () {
        // What tack_quote_option_grid() does, with the scripted client.
        return TackOptionGrid::isEnabled();
    };
    echo json_encode(array(
        'price' => isset($got['grid']['cells'][0]['unitPrice']), 'prices' => $got['prices'], 'noPrice' => $got['noPrice'], 'money' => $got['money'],
        'enabled' => $ready(), 'soldOut' => data('grid')['grid']['cells'][0]['stock'], 'empty' => codes(data('check', array(line($navyS, 1)))),
        'words' => $got['text']['tackquote.widget.grid_add_all'], 'other' => $got['text']['tackquote.widget.grid_clear'],
        'typedPrice' => isset(data('check', array(line($navyS, 1)))['lines'][0]['unitPrice']),
    )) . PHP_EOL;
    exit(0);
}

echo 'The shared grid' . PHP_EOL;
$shared = file_get_contents(__DIR__ . '/../includes/templates/template_default/jscript/shared/tack_option_grid.js');
check('is the same file as in TackQuote', hash('sha256', $shared) === 'a0ca72f042a1ba00f5c6c2509b7284047933db645749f546473c0dade7d3203f');
preg_match_all("/tackquote\.widget\.([a-z_]+)/", $shared, $m);
$used = array_unique($m[1]);
check('every sentence it can show is written here', $used && !array_diff($used, array_keys(TackOptionGrid::words())));
$words = implode(' ', TackOptionGrid::words());
check('no long dashes in the words', !preg_match('/\x{2013}|\x{2014}/u', $words));

echo 'When there is a grid' . PHP_EOL;
check('this TackQuote has it', $grid->isSupported());
$kept = json_decode(Store::$config['TACK_GRID_SUPPORT'], true);
check('kept an hour', $kept['supported'] === true && $kept['until'] > time() + 3500);
$api->capabilities = array('lifecycle');
check('an older TackQuote has none', !$grid->isSupported());
check('and nothing is said about the key', !$grid->needsKey());
$api->capabilities = array('lifecycle', 'option_grid_needs_key');
check('only the key is in the way: no grid, and the admin page can say why', !$grid->isSupported() && $grid->needsKey());
$api->capabilities = array('lifecycle', 'option_grid');
$source = file_get_contents(__DIR__ . '/../includes/functions/extra_functions/tack_quote_option_grid.php');
check('the store asks the switch and TackQuote before it shows one', strpos($source, 'TackOptionGrid::isEnabled() && $grid->isSupported()') !== false);
Store::$config['revoked'] = true;
check('a refused key shows none', tack_quote_option_grid() === null);
Store::$config['revoked'] = false;
$off = child('off');
$unpatched = child('unpatched');
check('off until the seller turns it on, also without the SQL patch', $off['enabled'] === false && $unpatched['enabled'] === false);
check('no price switch yet means prices are shown', $unpatched['price'] === true);

echo 'What fits a grid' . PHP_EOL;
$product = $grid->product(7);
check('two choice lists fit', $grid->fits($product));
foreach (array('1' => 'text', '3' => 'checkbox', '4' => 'file', '5' => 'read-only') as $type => $name) {
    Store::$options[3][1] = (string) $type;
    check('a ' . $name . ' option keeps the product form', !$grid->fits($product));
}
Store::reset();
foreach (array('attributes_price_onetime' => '5.0000', 'attributes_price_factor_onetime' => '1.0000', 'attributes_qty_prices_onetime' => '3:5.00') as $field => $value) {
    Store::$values[3][1][$field] = $value;
    check('a one-time charge keeps the product form (' . $field . ')', !$grid->fits($product));
    Store::reset();
}
Store::$values[3][] = Store::value(11, 's&nbsp;', array('products_options_values_name' => 'S'));
check('two values that read the same keep the product form', !$grid->fits($product));
Store::reset();
check('parts of a unit keep the product form', !$grid->fits(array('products_quantity_order_units' => '0.5') + $product));
Store::$options = array();
check('no options, no grid', !$grid->fits($product));
Store::reset();
Store::$product['products_status'] = '0';
check('a product that is off has no grid', ask('grid')[0] === 404);
Store::reset();
Store::$values[3][] = Store::value(13, 'Please choose', array('attributes_display_only' => '1'));
data('grid');
check('a display only value is not an option', $api->last()[1]['options'][1]['values'] === array('S', 'XL'));

echo 'Drawing it' . PHP_EOL;
Store::reset();
$got = data('grid');
$call = $api->last();
check('one question, and no waiting', $call[0] === 'POST /storefront-pricing/option-grid' && $call[2] === 5);
check('only the fields the route takes', array_keys($call[1]) === array('options', 'variants') && array_keys($call[1]['variants'][0]) === array('id', 'name', 'values'));
check('in the order of the page', $call[1]['options'][0] === array('name' => 'Color', 'values' => array('Navy', 'Red')) && $call[1]['variants'][0]['values'] === array('Navy', 'S'));
check('ids go by option id', $call[1]['variants'][1]['id'] === $navyXl && $call[1]['variants'][1]['name'] === 'Color: Navy, Size: XL');
check('the store\'s price with tax, never TackQuote\'s', $got['grid']['cells'][0]['unitPrice'] === 11.0 && $got['grid']['cells'][1]['unitPrice'] === 13.75);
check('says it is the store\'s price', $got['prices'] === 'store' && $got['money'] === '$1,234.56' && $got['cart'] === true && $got['token'] === 'secret');
check('plain text name', $got['name'] === 'Work shirt & tie');
check('how many are left', $got['grid']['cells'][0]['left'] === 100);
check('no quantity prices, no word about them', !isset($got['grid']['breaks']));
check('the shopper\'s cart is untouched', $_SESSION['cart']->contents === array() && $_SESSION['cart_errors'] === 'kept' && !isset($_SESSION['valid_to_checkout']));
$count = count($api->calls);
data('grid');
check('the layout is kept', count($api->calls) === $count);
Store::$values[3][0]['products_options_values_name'] = 'Small';
data('grid');
check('until the options change', count($api->calls) === $count + 1);
Store::reset();
$_SESSION['currency'] = 'EUR';
$got = data('grid');
check('in the shopper\'s currency', $got['grid']['currency'] === 'EUR' && $got['grid']['cells'][0]['unitPrice'] === 5.5);
Store::reset();
Store::$tellsStock = '0';
check('no number where the store tells none', !isset(data('grid')['grid']['cells'][0]['left']));
Store::reset();
$api->answers['/storefront-pricing/option-grid'] = array('error' => null, 'status' => 400, 'body' => '{"message":"internal words"}');
$got = ask('grid');
check('TackQuote cannot answer: no grid and no message', $got === array(404, array('success' => false, 'code' => 'no_grid')));
Store::reset();
$product = array('products_quantity_order_min' => '12', 'products_quantity_order_max' => '48') + $grid->product(7);
$drawn = $grid->describe($product);
check('the total the product must reach', $drawn['grid']['minTotal'] === 12 && $drawn['grid']['maxTotal'] === 48);
$drawn = $grid->describe(array('products_quantity_mixed' => '0') + $product);
check('not said when it counts for each option', !isset($drawn['grid']['minTotal']));

echo 'Who sees prices' . PHP_EOL;
Store::$showPrices = false;
$got = data('grid');
check('never where the store hides them', $got['prices'] === null && $got['money'] === '' && !isset($got['grid']['cells'][0]['unitPrice']));
Store::reset();
check('nor for a call for price product', $grid->describe(array('product_is_call' => '1') + $grid->product(7))['prices'] === null);
$_SESSION['customers_authorization'] = '2';
check('nor for an account that may not see them', data('grid')['prices'] === null);
$hidden = child('hidden');
check('the seller\'s switch hides them from visitors', $hidden['price'] === false && $hidden['typedPrice'] === false && $hidden['money'] === '' && $hidden['noPrice'] === 'sign_in');
$french = child('french');
check('a translation wins, English stands for the rest', $french['words'] === 'Tout ajouter au panier' && $french['other'] === 'Clear');

echo 'Quantity prices follow the product\'s own setting' . PHP_EOL;
$discounts = array(array('discount_qty' => 10, 'discount_price' => '8.0000'));
Store::reset();
Store::$discounts = $discounts;
Store::$product['products_discount_type'] = '2';
check('options together', data('grid')['grid']['breaks'] === 'together');
$got = data('check', array(line($navyS, 6), line($navyXl, 4)));
check('6 and 4 reach the price for 10', $got['lines'][0]['unitPrice'] === 8.8 && $got['lines'][1]['unitPrice'] === 11.55);
check('line totals add up', $got['lines'][0]['lineTotal'] === 52.8 && abs($got['total'] - 99.0) < 0.001 && $got['unpriced'] === 0);
Store::$product['products_mixed_discount_quantity'] = '0';
check('or each on its own', data('grid')['grid']['breaks'] === 'each');
$got = data('check', array(line($navyS, 6), line($navyXl, 4)));
check('6 and 4 stay below 10', $got['lines'][0]['unitPrice'] === 11.0);
$_SESSION['cart']->add_cart(7, 4, array(5 => '21', 3 => '11'));
$got = data('check', array(line($navyS, 6)));
check('what the cart holds counts too', $got['lines'][0]['unitPrice'] === 8.8 && $got['cart']['count'] === 4);
check('and the cart still holds it', $_SESSION['cart']->get_quantity(zen_get_uprid(7, array(5 => '21', 3 => '11'))) === 4.0);
Store::$product['products_priced_by_attribute'] = '1';
check('priced by options: no product discount', !isset(data('grid')['grid']['breaks']));
Store::reset();
Store::$values[3][0]['attributes_qty_prices'] = '10:8.00';
check('an option\'s own quantity prices count for each', data('grid')['grid']['breaks'] === 'each');

echo 'What the store would refuse' . PHP_EOL;
Store::reset();
Store::$product = array('products_quantity_order_min' => '6', 'products_quantity_order_max' => '24', 'products_quantity_order_units' => '6') + Store::$product;
check('smallest, all options together', codes(data('check', array(line($navyS, 2), line($redS, 2)))) === array('all MIN_PARENT_QTY 6'));
check('met in any mix', codes(data('check', array(line($navyS, 2), line($redS, 4)))) === array());
check('step, all options together', codes(data('check', array(line($navyS, 5), line($redS, 4)))) === array('all ORDER_MULTIPLE 6'));
check('largest, all options together', codes(data('check', array(line($navyS, 18), line($redS, 12)))) === array('all MAX_PARENT_QTY 24'));
Store::$product['products_quantity_mixed'] = '0';
check('each on its own', codes(data('check', array(line($navyS, 2), line($redS, 8), line($navyXl, 30)))) === array(
    $navyS . ' MIN_ORDER_QTY 6 use 6', $redS . ' ORDER_MULTIPLE 6 use 12', $navyXl . ' MAX_ORDER_QTY 24 use 24'));
$_SESSION['cart']->add_cart(7, 6, array(5 => '21', 3 => '11'));
check('counting what the cart holds', codes(data('check', array(line($navyS, 20)))) === array($navyS . ' MAX_ORDER_QTY 18 use 18')
    && codes(data('check', array(line($navyS, 6)))) === array());
Store::reset();
Store::$stock = array('' => 10);
check('stock of the product', codes(data('check', array(line($navyS, 11)))) === array($navyS . ' INSUFFICIENT_STOCK 10 use 10')
    && codes(data('check', array(line($navyS, 6), line($redS, 6)))) === array('all INSUFFICIENT_STOCK 10'));
Store::$stock[zen_get_uprid(7, array(5 => '22', 3 => '11'))] = 0;
check('or of one option, when an add-on keeps it', codes(data('check', array(line($redS, 1)))) === array($redS . ' SOLD_OUT'));
$back = child('backorder');
check('a store that sells without stock says back order and lets it in', $back['soldOut'] === 'backorder' && $back['empty'] === array());
check('one that does not says sold out', $off['soldOut'] === 'sold_out' && $off['empty'] === array($navyS . ' SOLD_OUT'));
Store::reset();
Store::$canBuy = false;
check('no cart where the store has no buy button', data('grid')['cart'] === false && codes(data('check', array(line($navyS, 1)))) === array($navyS . ' CART_NOT_AVAILABLE')
    && data('check', array(line($navyS, 1)))['problems'][0]['blocks'] === 'cart');
Store::reset();
check('an option that is gone cannot be quoted either', data('check', array(line('3:99,5:21', 1)))['problems'][0]['blocks'] === 'all');
$api->answers['/storefront-pricing/option-grid'] = array('error' => 'timeout', 'status' => 0, 'body' => '');
check('the store\'s prices answer while TackQuote is away', data('check', array(line($navyS, 2)))['total'] === 22.0);
$many = array();
for ($i = 1; $i <= 101; $i++) {
    $many[] = line('3:' . $i . ',5:21', 1);
}
check('too many boxes', codes(data('check', $many)) === array('all TOO_MANY_LINES'));

echo 'What TackQuote is asked' . PHP_EOL;
/** A store nobody has visited, with these rules of the seller. */
function fresh($rules = array(), $totals = array())
{
    global $api;
    Store::reset();
    array_map('unlink', glob(DIR_FS_SQL_CACHE . '/tack_grid_*') ?: array());
    $api->answers = $api->calls = array();
    $api->rules = $rules;
    $api->totals = $totals;
}
function grids()
{
    return count(array_filter($GLOBALS['api']->calls, function ($call) {
        return $call[0] === 'POST /storefront-pricing/option-grid';
    }));
}
/** Every kept layout is past its time. */
function expire()
{
    foreach (glob(DIR_FS_SQL_CACHE . '/tack_grid_7_*') as $file) {
        file_put_contents($file, json_encode(array('until' => 1) + json_decode(file_get_contents($file), true)));
    }
}
fresh(array($navyS => array('min' => 12, 'step' => 6, 'max' => 18)));
data('grid');
check('the layout holds the seller\'s rules', codes(data('check', array(line($navyS, 5)))) === array($navyS . ' ORDER_MULTIPLE 6 use 12')
    && codes(data('check', array(line($navyS, 6)))) === array($navyS . ' MIN_ORDER_QTY 12 use 12')
    && codes(data('check', array(line($navyS, 24)))) === array($navyS . ' MAX_ORDER_QTY 18 use 18')
    && codes(data('check', array(line($navyS, 20)))) === array($navyS . ' ORDER_MULTIPLE 6 use 18')
    && codes(data('check', array(line($navyS, 12), line($redS, 1)))) === array());
fresh(array(), array('minTotal' => 4, 'maxTotal' => 10));
data('grid');
check('and the totals across all options', codes(data('check', array(line($navyS, 1), line($redS, 2)))) === array('all MIN_PARENT_QTY 4')
    && codes(data('check', array(line($navyS, 6), line($redS, 6)))) === array('all MAX_PARENT_QTY 10'));
expire();
for ($i = 1; $i < 60; $i++) {
    data('check', array(line($navyS, $i)));
}
check('typed numbers never reach TackQuote, an old layout still speaks', grids() === 1 && codes(data('check', array(line($navyS, 1)))) === array('all MIN_PARENT_QTY 4'));
fresh();
data('check', array(line($navyS, 1)));
check('not without a layout either', grids() === 0);
$api->answers['/storefront-pricing/option-grid'] = array('error' => 'timeout', 'status' => 0, 'body' => '');
data('grid');
data('grid');
check('no answer: not asked again on the next page', grids() === 1);
fresh();
for ($i = 0; $i < 90; $i++) {
    Store::$values[3][0]['products_options_values_name'] = 'Small ' . $i;
    data('grid');
}
check('a robot walking through products stops at 60 calls in five minutes', grids() === 60);
fresh();
data('grid');
expire();
$asked = glob(DIR_FS_SQL_CACHE . '/tack_grid_asked_*');
file_put_contents($asked[0], json_encode(array('until' => time() + 60, 'asked' => 60)));
$got = data('grid');
check('and shoppers keep the layouts there are', $got['status'] === 'ok' && grids() === 1);
file_put_contents($asked[0], json_encode(array('until' => time(), 'asked' => 60)));
data('grid');
check('until the five minutes are over', grids() === 2);
$kept = json_decode(file_get_contents(DIR_FS_SQL_CACHE . '/tack_grid_7_' . (int) $_SESSION['languages_id'] . '.json'), true);
check('a layout is kept 30 minutes', abs($kept['until'] - time() - 1800) < 5);
expire();
$api->answers['/storefront-pricing/option-grid'] = array('error' => 'timeout', 'status' => 0, 'body' => '');
$before = grids();
data('grid');
$got = data('grid');
check('TackQuote away: the old layout stays in use, and is asked for once', $got['status'] === 'ok' && grids() === $before + 1);
$api->capabilities = null;
check('no answer, and never had a grid: none', !$grid->isSupported());
define('TACK_GRID_SUPPORT', json_encode(array('until' => 1, 'supported' => true, 'store_ids' => true) + json_decode(Store::$config['TACK_GRID_SUPPORT'], true)));
$stays = $grid->isSupported();
$kept = json_decode(Store::$config['TACK_GRID_SUPPORT'], true);
check('no answer, and had one: it stays, asked again in half an hour', $stays && abs($kept['until'] - time() - 1800) < 5);
TestGrid::$oneRequest = true;
$pings = count($api->calls);
$once = new TestGrid($api, 'a third key');
$once->isSupported();
$once->isSupported();
$once->needsKey();
check('asked once in a request, however often it is needed', count($api->calls) === $pings + 1, count($api->calls) - $pings);
TestGrid::$oneRequest = false;
$other = new TackOptionGrid($api, 'another key');
check('but not for another key', !$other->isSupported());
$api->capabilities = array('lifecycle');
check('and an answer without it ends it', !$grid->isSupported());
$api->capabilities = array('lifecycle', 'option_grid');
fresh();

echo 'Into the cart' . PHP_EOL;
Store::reset();
check('not from another site', ask('add', array(line($navyS, 1)), 'guess')[0] === 403 && $_SESSION['cart']->contents === array());
check('not without a session token', TackOptionGrid::respond('POST', array('do' => 'add', 'token' => ''), $grid, '')[0] === 403);
check('POST only', TackOptionGrid::respond('GET', array('do' => 'grid', 'products_id' => 7), $grid, 'secret')[0] === 405);
check('off means off', TackOptionGrid::respond('POST', array('do' => 'grid', 'products_id' => 7), null, 'secret')[0] === 404);
check('nothing typed', ask('add')[0] === 400);
$row = zen_get_uprid(7, array(5 => '21', 3 => '11'));
$_SESSION['cart']->add_cart(7, 3, array(5 => '21', 3 => '11'));
$got = data('add', array(line($navyS, 2), line($navyXl, 1)));
check('added to the row the product page makes', $got['added'] === array($navyS, $navyXl) && $_SESSION['cart']->get_quantity($row) === 5.0 && count($_SESSION['cart']->contents) === 2);
check('and the cart is told by option', $got['cart']['count'] === 6 && ((array) $got['cart']['units'])[$navyS] === 5);
$got = data('add', array(line($navyS, 1), line('3:99,5:21', 1)));
check('one that is gone stays out, with the reason', $got['added'] === array($navyS) && $got['refused'] === array('3:99,5:21') && ((array) $got['reasons'])['3:99,5:21'] === 'This option is no longer available.');
Store::$product['products_quantity_order_min'] = '20';
$got = data('add', array(line($navyS, 1)));
check('below the smallest nothing goes in', $got['added'] === array() && $_SESSION['cart']->get_quantity($row) === 6.0);
Store::reset();
ZenCartStandIn::$refuse = true;
$got = data('add', array(line($navyS, 1)));
ZenCartStandIn::$refuse = false;
check('never says added when the store did not take it', $got['added'] === array() && $got['refused'] === array($navyS));

echo 'Into a quote request' . PHP_EOL;
Store::reset();
$_SESSION['currency'] = 'EUR';
$items = $grid->quoteLines($grid->product(7), array($navyXl => 3));
check('model, name with the options, net price in the store\'s currency', $items === array(array(
    'sku' => 'SHIRT', 'name' => 'Work shirt & tie (Color: Navy, Size: XL)', 'quantity' => 3, 'unitPrice' => 12.5)));
$api->capabilities = array('option_grid', 'store_line_ids');
$items = $grid->quoteLines($grid->product(7), array($navyXl => 3));
check('product and options named in the store, once TackQuote takes them',
    $items[0]['storeProductId'] === '7' && $items[0]['storeOption'] === $navyXl && !isset($items[0]['externalProductId']));

/** A TackQuote put back to a release that does not know the store ids. */
class OlderTackQuote
{
    public $lastFailure = null;
    public $status = 400;
    public $says = 'lineItems.0.property storeProductId should not exist';
    public $calls = array();

    public function createQuoteRequest($payload)
    {
        $this->calls[] = $payload;
        $this->lastFailure = isset($payload['lineItems'][0]['storeProductId']) ? array('status' => $this->status, 'code' => '') : null;

        return $this->lastFailure === null ? array('id' => 'q-1') : $this->says;
    }
}
$older = new OlderTackQuote();
$older->status = 422;
check('any other failure is sent once', is_string($grid->sendQuote($older, array('note' => 'n', 'lineItems' => $items))) && count($older->calls) === 1);
$older = new OlderTackQuote();
$older->says = 'firstName must be shorter than or equal to 100 characters';
unset(Store::$config['TACK_GRID_SUPPORT']);
check('a 400 about what the shopper typed is the answer, and is sent once', $grid->sendQuote($older, array('note' => 'n', 'lineItems' => $items)) === $older->says && count($older->calls) === 1);
check('and no other shopper loses the store ids', !isset(Store::$config['TACK_GRID_SUPPORT']));
$older = new OlderTackQuote();
check('a TackQuote that no longer takes them gets the request without them', $grid->sendQuote($older, array('note' => 'n', 'lineItems' => $items)) === array('id' => 'q-1')
    && count($older->calls) === 2 && $older->calls[1]['note'] === 'n'
    && $older->calls[1]['lineItems'] === array(array_diff_key($items[0], array('storeProductId' => 1, 'storeOption' => 1))));
$kept = json_decode(Store::$config['TACK_GRID_SUPPORT'], true);
check('and they stay out until the next ping', $kept['store_ids'] === false && $kept['supported'] === true && isset($kept['account']));
$api->capabilities = array('lifecycle', 'option_grid');
check('not another product\'s option', $grid->quoteLines($grid->product(7), array($navyXl => 3, '3:99,5:21' => 1)) === null);
check('no lines, no request', $grid->quoteLines($grid->product(7), array()) === null);
check('lines are read strictly', TackOptionGrid::parseLines('[{"id":"3:11,5:21","quantity":"2"},{"id":"3:11,5:21","quantity":1},{"id":"x","quantity":1},{"id":"3:12","quantity":-1}]') === array($navyS => 3)
    && TackOptionGrid::parseLines(array('x')) === array());
$endpoint = file_get_contents(__DIR__ . '/../ajax_tack_quote_request.php');
check('the request uses them', strpos($endpoint, '$tackGrid->sendQuote($client, $payload)') !== false && strpos($endpoint, "'lineItems' => \$gridItems !== null ? \$gridItems : (!empty(\$chosenItems) ? \$chosenItems : array(") !== false && strpos($endpoint, 'TackOptionGrid::parseLines($_POST[\'lines\'])') !== false);

echo 'The product\'s own button' . PHP_EOL;
Store::reset();
$pick = function ($posted, $quantity = 1) use ($grid) {
    return $grid->chosenLines($grid->product(7), $posted, $quantity);
};
check('the chosen options, at the price the cart charges, and no product id', $pick(array('5' => '21', '3' => '12'), 3) === array(array(
    'sku' => 'SHIRT', 'name' => 'Work shirt & tie (Color: Navy, Size: XL)', 'quantity' => 3, 'unitPrice' => 12.5)));
$api->capabilities = array('option_grid', 'store_line_ids');
$named = $pick(array('5' => '21', '3' => '12'), 3);
check('named in the store for the order of the quote, in the grid\'s own form, once TackQuote takes it',
    count($named) === 1 && $named[0]['storeProductId'] === '7' && $named[0]['storeOption'] === $navyXl);
Store::$values[3][1]['attributes_price_onetime'] = '5.0000';
$named = $pick(array('5' => '21', '3' => '12'), 3);
check('a one-time charge is no product of the store', count($named) === 2 && $named[0]['storeOption'] === $navyXl && !isset($named[1]['storeProductId']));
Store::reset();
Store::$options = array(5 => array('Extras', '3'), 3 => array('Size', '2'), 8 => array('Engraving', '1'));
Store::$values[8] = array(Store::value(15, ''));
$ids = function ($posted) use ($pick) {
    $line = $pick($posted);
    return isset($line[0]['storeProductId']) ? $line[0]['storeProductId'] . '|' . $line[0]['storeOption'] : 'none of ' . count($line);
};
check('a radio choice is named, and a text left empty changes nothing', $ids(array('3' => '12', 'txt_8' => ' ')) === '7|3:12');
check('and needs nothing kept', ChoiceRows::$rows === array());
check('a ticked box or a text is kept in the store, and the line names it', $ids(array('3' => '12', '5' => array('21' => '21'))) === '7|9999999999:1' && $ids(array('3' => '12', 'txt_8' => "Bea's")) === '7|9999999999:2');
check('whole', json_decode(ChoiceRows::$rows[1]['choice'], true) === array('values' => array(5 => array(21), 3 => array(12)), 'texts' => array(), 'files' => array())
    && json_decode(ChoiceRows::$rows[2]['choice'], true)['texts'] === array(8 => "Bea's"), ChoiceRows::$rows);
check('the same choice is kept once', $ids(array('3' => '12', 'txt_8' => "Bea's")) === '7|9999999999:2' && count(ChoiceRows::$rows) === 2);
ChoiceRows::$month = 24;
$ids(array('3' => '12', 'txt_8' => "Bea's"));
$ids(array('3' => '12', 'txt_8' => 'later'));
check('a kept choice stays two years, a quote can still be open', array_keys(ChoiceRows::$rows) === array(1, 2, 3));
ChoiceRows::$month = 25;
$ids(array('3' => '12', 'txt_8' => 'later still'));
check('then it goes, unless it was quoted since', array_keys(ChoiceRows::$rows) === array(2, 3, 4), ChoiceRows::$rows);
ChoiceRows::$month = 0;
ChoiceRows::$rows = array_slice(ChoiceRows::$rows, 0, 2, true);
ChoiceRows::$rows = array(1 => array('hash' => '') + reset(ChoiceRows::$rows), 2 => reset(ChoiceRows::$rows));
check('a shopper cannot name a kept choice', $pick(array('9999999999' => '1')) === 'Size');
Store::$options[8] = array('Artwork', '4');
$ids(array('3' => '12', 'txt_8' => 'logo.pdf'));
check('a file is kept as a file', json_decode(ChoiceRows::$rows[3]['choice'], true)['files'] === array(8 => 'logo.pdf'));
Store::$options = array(8 => array('Engraving', '1'));
check('a product whose options were all left out says so', $pick(array()) === null && $grid->nothingChosen($grid->product(7)) === array('storeProductId' => '7', 'storeOption' => '9999999999:4')
    && json_decode(ChoiceRows::$rows[4]['choice'], true) === TackChosenOptions::NOTHING);
ChoiceRows::$made = ChoiceRows::$mayCreate = false;
$line = $pick(array('txt_8' => 'AB'));
check('when it cannot be kept the quote still goes, and its order will ask', $line[0]['storeProductId'] === '7' && !isset($line[0]['storeOption']));
Store::$options = array(8 => array('Care', '5'));
check('one without options says nothing', $grid->nothingChosen($grid->product(7)) === array());
Store::$options = array(8 => array('Engraving', '1'));
$api->capabilities = array('option_grid');
check('nor does one for an older TackQuote', $grid->nothingChosen($grid->product(7)) === array());
check('the request uses it', strpos($endpoint, '+ ($chooserProduct !== null ? $chooser->nothingChosen($chooserProduct) : array())') !== false && strpos($endpoint, '$tackGrid = $gridItems !== null ? $grid : $chooser;') !== false);
$api->capabilities = array('lifecycle', 'option_grid');
Store::reset();
Store::$discounts = array(array('discount_qty' => '10', 'discount_price' => '8.0000'));
check('the price of this quantity', $pick(array('5' => '21', '3' => '11'), 10)[0]['unitPrice'] === 8.0);
check('the shopper\'s cart is as it was', $_SESSION['cart']->contents === array() && $_SESSION['cart_errors'] === 'kept');
check('an option not chosen is named', $pick(array('5' => '21')) === 'Size' && $pick(array()) === 'Color, Size' && $pick('x') === 'Color, Size');
check('another product\'s value, or a list for one choice, is no choice', $pick(array('5' => '99', '3' => '11')) === 'Color' && $pick(array('5' => array('21'), '3' => '11')) === 'Color');
Store::$values[3][] = Store::value(10, 'Please choose', array('attributes_display_only' => '1'));
check('"Please choose" is no choice', $pick(array('5' => '21', '3' => '10')) === 'Size');
Store::$values[3][0]['attributes_price_onetime'] = '5.0000';
$got = $pick(array('5' => '21', '3' => '11'), 4);
check('a one-time charge is a line of its own', count($got) === 2 && $got[0]['unitPrice'] === 10.0 && $got[1] === array(
    'name' => 'One-time charge: Work shirt & tie (Color: Navy, Size: S)', 'quantity' => 1, 'unitPrice' => 5.0));
Store::$options = array(5 => array('Extras', '3'), 3 => array('Engraving', '1'), 8 => array('Artwork', '4'), 9 => array('Care', '5'));
Store::$values[5][0]['options_values_price'] = '1.0000';
Store::$values[5][1]['options_values_price'] = '1.5000';
Store::$values[3] = Store::$values[8] = array(Store::value(15, ''));
Store::$values[9] = array(Store::value(31, 'Wash cold'));
check('several ticked boxes, text and a file\'s name', $pick(array('5' => array('21' => '21', '22' => '22'), 'txt_3' => ' <3 ', 'txt_8' => 'logo.png')) === array(array(
    'sku' => 'SHIRT', 'name' => 'Work shirt & tie (Extras: Navy, Extras: Red, Engraving: <3, Artwork: logo.png)', 'quantity' => 1, 'unitPrice' => 12.5)));
check('a box that is gone is not left out without a word', $pick(array('5' => array('21', '99'))) === 'Extras');
check('nothing to choose, or nothing chosen: the product itself', $pick(array('txt_3' => '', 'txt_8' => '')) === null);
Store::$values[3][0]['attributes_required'] = '1';
check('a text that must be filled in', $pick(array('txt_3' => ' ')) === 'Engraving');
Store::$options = array();
check('a product without options goes as before', $pick(array()) === null);
$_SESSION['tack_quote_sent'] = array(time() - 700, 'x');
$may = array();
for ($i = 0; $i < 32; $i++) {
    $may[] = tack_quote_within_limit();
}
check('30 quote requests in ten minutes, and no more', $may === array_merge(array_fill(0, 30, true), array(false, false)) && count($_SESSION['tack_quote_sent']) === 30);
/** Requests that each start a session of their own. */
function strangers($address, $count)
{
    $_SERVER['REMOTE_ADDR'] = $address;
    $may = 0;
    for ($i = 0; $i < $count; $i++) {
        $_SESSION['tack_quote_sent'] = array();
        $may += tack_quote_within_limit() ? 1 : 0;
    }

    return $may;
}
$sentFile = DIR_FS_SQL_CACHE . '/tack_quote_sent.json';
check('a script without the session cookie stops at 120', strangers('8.8.8.8', 125) === 120);
check('another address is another visitor', strangers('8.8.4.4', 2) === 2);
check('an IPv6 network is one visitor', strangers('2606:4700::1', 100) + strangers('2606:4700::2', 30) === 120);
check('the store\'s own proxy is not one visitor', strangers('127.0.0.1', 130) + strangers('10.0.0.5', 130) === 260);
$keptText = file_get_contents($sentFile);
check('no address is kept as it is, nor a plain hash', strpos($keptText, '8.8.') === false && strpos($keptText, hash('sha256', inet_pton('8.8.8.8'))) === false && count(json_decode($keptText, true)) === 3);
file_put_contents($sentFile, json_encode(array_map(function ($one) {
    return array('until' => time()) + $one;
}, json_decode($keptText, true))));
check('after ten minutes it starts again, and the others are gone', strangers('8.8.8.8', 1) === 1 && count(json_decode(file_get_contents($sentFile), true)) === 1);
unlink($sentFile);
mkdir($sentFile);
check('a folder that cannot be written refuses nobody', strangers('8.8.8.8', 125) === 125);
rmdir($sentFile);
unset($_SERVER['REMOTE_ADDR']);
$got = child('throttled');
check('the shopper is told to wait', $got === array('success' => false, 'message' => 'You have sent many quote requests in a short time. What you filled in is still here. Please wait a few minutes and send it again.'), $got);
$old = child('after-update');
check('what 1.6.1 kept about TackQuote is asked again, at once', $old === array('storeProductId' => '7', 'storeOption' => '3:12,5:21'), $old);
$got = child('request');
check('the shopper is told what to choose', $got === array('success' => false, 'message' => 'Choose or fill in on the product page first: Size.'));

echo 'What ships' . PHP_EOL;
$package = file_get_contents(__DIR__ . '/../scripts/package.sh');
check('the new address is in the zip', strpos($package, ' ajax_tack_quote_grid.php;') !== false);
$install = file_get_contents(__DIR__ . '/../zc_install/install.sql');
$patch = file_get_contents(__DIR__ . '/../zc_install/upgrade_option_grid.sql');
$uninstall = file_get_contents(__DIR__ . '/../zc_install/uninstall.sql');
foreach (array('TACK_OPTION_GRID' => 'false', 'TACK_GRID_VISITOR_PRICES' => 'true') as $key => $value) {
    check($key . ' is added and removed', strpos($install, "'" . $key . "', '" . $value . "'") !== false && strpos($patch, "'" . $key . "', '" . $value . "'") !== false && strpos($uninstall, "'" . $key . "'") !== false);
}
check('the kept answer is removed too', strpos($uninstall, "'TACK_GRID_SUPPORT'") !== false);

echo PHP_EOL . 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit($failures ? 1 : 0);

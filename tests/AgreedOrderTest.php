<?php
/**
 * An accepted quote placed at its agreed prices (includes/classes/tack_agreed_order.php and
 * the `priced-orders` route of tack-connector/index.php).
 *
 * Runs the REAL class and the REAL connector script. The database is a small stand-in that
 * keeps the rows the class inserts, so a second request meets the first one's order.
 *
 * Mutations, each turns a check here red:
 *   A1 index.php: drop the token check -> "nobody without the token".
 *   A2 placeLocked(): drop the look for an existing order -> "sent twice".
 *   A3 place(): ignore the GET_LOCK answer -> "while the first still runs".
 *   A4 inStoreCurrency(): drop the line check -> "names the line whose price".
 *   A5 inStoreCurrency(): drop the sum check -> "does not add up".
 *   A6 inStoreCurrency(): drop the currency_rounding refusal -> "a rate that cannot hold".
 *   A7 minor(): always answer -> "finer than the store shows".
 *   A8 products(): drop the own-option check -> "option of another product".
 *   A9 write(): insert orders_status other than 0 first -> "left unfinished".
 *   A10 text(): keep < and > -> "cannot put markup".
 *   A11 read(): accept any quantity -> "half a piece".
 *   A12 inStoreCurrency(): never fill `rounded` -> "the admin shows differently".
 *   A13 products(): `incomplete` always false -> "without its option".
 *   A14 placeLocked(): drop the order_deleted answer -> "deleted in the store".
 *   A15 isCancelled(): always false -> "says when the store has cancelled".
 *   A16 write(): drop `$addresses +` -> "ready to ship".
 *   A17 addressColumns(): do not cut -> "longer than its column".
 *   A18 products(): drop option_twice -> "one option with two values".
 *   A19 products(): drop option_display_only -> "a value set to display only".
 *   A21 placeLocked(): drop the LOWER(customers_email_address) condition -> "gave to another order".
 *   A22 keep(): always now() -> "changes the buyer's email".
 *   A23 placeLocked(): drop the 600 seconds branch -> "an order of version 1.7.0".
 *   A24 literal(): bindVars(..., 'string') instead -> "with NULL in them".
 *   A20 capabilities(): list it without hasTable() -> "may not create the table".
 *
 * Run: php tests/AgreedOrderTest.php   (exit 0 = all passed)
 */

foreach (array('ORDERS', 'ORDERS_PRODUCTS', 'ORDERS_PRODUCTS_ATTRIBUTES', 'ORDERS_TOTAL', 'ORDERS_STATUS_HISTORY', 'ORDERS_STATUS',
    'PRODUCTS', 'PRODUCTS_DESCRIPTION', 'PRODUCTS_ATTRIBUTES', 'PRODUCTS_OPTIONS', 'PRODUCTS_OPTIONS_VALUES', 'CUSTOMERS', 'CURRENCIES', 'COUNTRIES', 'ZONES') as $table) {
    define('TABLE_' . $table, 'zc_' . strtolower($table));
}
require __DIR__ . '/query_cache.php';
define('DB_PREFIX', 'zc_');
define('PRODUCTS_OPTIONS_TYPE_SELECT', 0);
define('PRODUCTS_OPTIONS_TYPE_RADIO', '2');
define('PRODUCTS_OPTIONS_TYPE_TEXT', '1');
define('PRODUCTS_OPTIONS_TYPE_CHECKBOX', '3');
define('PRODUCTS_OPTIONS_TYPE_FILE', '4');
define('PRODUCTS_OPTIONS_TYPE_READONLY', '5');
define('TEXT_PREFIX', 'txt_');
function zen_db_input($value) { return addslashes($value); }
define('DEFAULT_ORDERS_STATUS_ID', '1');
define('DEFAULT_LANGUAGE', 'en');
require __DIR__ . '/../includes/classes/tack_agreed_order.php';
require __DIR__ . '/choice_rows.php';

$passed = 0;
$failures = array();

function check($label, $condition, $seen = null)
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
        echo '  ok   ' . $label . PHP_EOL;
    } else {
        $failures[] = $label;
        echo '  FAIL ' . $label . ($seen === null ? '' : ' ' . json_encode($seen)) . PHP_EOL;
    }
}

class FakeRows
{
    public $EOF;
    public $fields = array();
    private $rows;

    public function __construct($rows)
    {
        $this->rows = array_values($rows);
        $this->MoveNext();
    }

    public function MoveNext()
    {
        $row = array_shift($this->rows);
        $this->EOF = $row === null;
        $this->fields = $row === null ? array() : $row;
    }
}

/** The real class, with the one statement that goes around `$db->Execute()` stood in for. */
class TestOrder extends TackAgreedOrder
{
    protected function keeper()
    {
        return new TestChoice();
    }

    protected function createTable($sql)
    {
        global $db;
        $db->ownTable = $db->ownTable || ($db->mayCreate && strpos($sql, 'CREATE TABLE IF NOT EXISTS zc_tackquote_order (') === 0);
    }
}

class FakeDb
{
    use RemembersQueries;

    /** The database's clock, in seconds. */
    public $now = 1000000;
    public $ownTable = false;
    public $messageRequired = 0;
    public $mayCreate = true;
    /** reference => array(orders_id, placed) */
    public $kept = array();
    public $statusName = 'Pending';
    /** table => id => row */
    public $tables = array();
    public $locked = false;
    public $failOn = '';
    /** The table whose next row is the last thing written. */
    public $diesAfter = '';
    private $last = 100;
    public $currencies = array(
        'USD' => array('value' => '1.000000', 'decimal_places' => '2'),
        'EUR' => array('value' => '0.900000', 'decimal_places' => '2'),
        'JPY' => array('value' => '150.000000', 'decimal_places' => '0'),
        'IDR' => array('value' => '16000.000000', 'decimal_places' => '2'),
    );

    public function bindVars($sql, $name, $value, $type)
    {
        // As Zen Cart does it: a text with NULL in it is no text.
        $bound = $type === 'string' ? (preg_match('/NULL/', $value) ? 'null' : "'" . addslashes($value) . "'") : (string) ($type === 'integer' ? (int) $value : (float) $value);

        return str_replace($name, $bound, $sql);
    }

    public function prepare_input($value)
    {
        return addslashes($value);
    }

    public function insert_ID()
    {
        return $this->last;
    }

    public function rows($table)
    {
        return array_values(isset($this->tables[$table]) ? $this->tables[$table] : array());
    }

    private function run($sql)
    {
        if ($this->failOn !== '' && strpos($sql, $this->failOn) !== false) {
            throw new RuntimeException('database stopped');
        }
        $kept = ChoiceRows::answer($sql);
        if ($kept !== null) {
            return new FakeRows($kept);
        }
        if (preg_match('/^INSERT INTO (\w+) \(([^)]*)\) VALUES \((.*)\)$/s', $sql, $m)) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|([^,\s']+)/s", $m[3], $v, PREG_SET_ORDER);
            $values = array();
            foreach ($v as $one) {
                $values[] = isset($one[2]) ? $one[2] : stripslashes($one[1]);
            }
            $this->tables[$m[1]][++$this->last] = array_combine(explode(', ', $m[2]), $values);
            if (isset($this->tables[$m[1]][$this->last]['date_purchased'])) {
                // Later than the reference was kept first, and before it is kept again.
                $this->now += 2;
                $this->tables[$m[1]][$this->last]['date_purchased'] = $this->now;
                $this->now += 2;
            }
            if ($this->diesAfter !== '' && $m[1] === $this->diesAfter) {
                throw new RuntimeException('the process stopped');
            }

            return new FakeRows(array());
        }
        if (preg_match('/^DELETE FROM (\w+) WHERE orders_id = (\d+)$/', $sql, $m)) {
            foreach (isset($this->tables[$m[1]]) ? $this->tables[$m[1]] : array() as $id => $row) {
                if ((int) (isset($row['orders_id']) ? $row['orders_id'] : $id) === (int) $m[2]) {
                    unset($this->tables[$m[1]][$id]);
                }
            }

            return new FakeRows(array());
        }
        if (preg_match('/^UPDATE zc_orders SET orders_status = (\d+), payment_method = \'(\w+)\' WHERE orders_id = (\d+)$/', $sql, $m)) {
            $this->tables['zc_orders'][(int) $m[3]] = array('orders_status' => $m[1], 'payment_method' => $m[2]) + $this->tables['zc_orders'][(int) $m[3]];

            return new FakeRows(array());
        }
        if (strpos($sql, 'GET_LOCK') !== false) {
            return new FakeRows(array(array('got' => $this->locked ? 0 : 1)));
        }
        if ($sql === "SHOW TABLES LIKE 'zc\\_tackquote\\_order'") {
            return new FakeRows($this->ownTable ? array(array('t' => 'zc_tackquote_order')) : array());
        }
        if ($sql === 'SHOW COLUMNS FROM zc_orders') {
            return new FakeRows(array(
                array('Field' => 'delivery_city', 'Type' => 'varchar(32)'),
                array('Field' => 'delivery_address_format_id', 'Type' => 'int(5)'),
            ));
        }
        if (preg_match("/^REPLACE INTO zc_tackquote_order .*VALUES \('(\w+)', (\d+), (\d),\s+(COALESCE\(\(SELECT o\.date_purchased FROM zc_orders o WHERE o\.orders_id = \\2\), )?now\(\)\)?\)$/s", $sql, $m)) {
            $made = !empty($m[4]) && isset($this->tables['zc_orders'][(int) $m[2]]) ? $this->tables['zc_orders'][(int) $m[2]]['date_purchased'] : $this->now;
            $this->kept[$m[1]] = array('orders_id' => (int) $m[2], 'placed' => $m[3], 'date_added' => $made);

            return new FakeRows(array());
        }
        if (preg_match("/FROM zc_tackquote_order t.*t\.reference = '(\w+)'/s", $sql, $m)) {
            if (!isset($this->kept[$m[1]])) {
                return new FakeRows(array());
            }
            $kept = $this->kept[$m[1]];
            $order = isset($this->tables['zc_orders'][$kept['orders_id']]) ? $this->tables['zc_orders'][$kept['orders_id']] : null;
            // The statement's own conditions on the joined order.
            $joined = $order !== null && (strpos($sql, 'AND (o.payment_method = ') === false
                || $order['payment_method'] === 'TackQuote ' . $m[1]
                || ($order['orders_status'] > 0 && strpos($sql, 'o.orders_status > 0 AND (') !== false
                    && ((strpos($sql, 'o.date_purchased = t.date_added') !== false && $kept['date_added'] === $order['date_purchased'])
                        || (strpos($sql, 'ABS(TIMESTAMPDIFF(SECOND, t.date_added, o.date_purchased)) <= 600') !== false
                            && abs($kept['date_added'] - $order['date_purchased']) <= 600
                            && (!preg_match("/\s+AND LOWER\(o\.customers_email_address\) = LOWER\('([^']*)'\)/", $sql, $e)
                                || strtolower($e[1]) === strtolower($order['customers_email_address']))))));

            return new FakeRows(array($kept + array('orders_status' => $joined ? $order['orders_status'] : null)));
        }
        if (preg_match("/FROM zc_orders\s+WHERE payment_method = '([^']*)' AND orders_status = 0 LIMIT 1$/", $sql, $m)) {
            foreach (isset($this->tables['zc_orders']) ? $this->tables['zc_orders'] : array() as $id => $row) {
                if ($row['payment_method'] === $m[1] && (string) $row['orders_status'] === '0') {
                    return new FakeRows(array(array('orders_id' => $id, 'placed' => '0', 'orders_status' => '0')));
                }
            }

            return new FakeRows(array());
        }
        if (strpos($sql, 'SELECT orders_status_name FROM zc_orders_status') === 0) {
            return new FakeRows(array(array('orders_status_name' => $this->statusName)));
        }
        if (strpos($sql, 'FROM zc_countries') !== false) {
            return new FakeRows(strpos($sql, "'US'") !== false ? array(array('countries_id' => 223, 'countries_name' => 'United States', 'address_format_id' => 2)) : array());
        }
        if (strpos($sql, 'FROM zc_zones WHERE zone_country_id = 223') !== false) {
            return new FakeRows(strpos($sql, "'CA'") !== false ? array(array('zone_name' => 'California')) : array());
        }
        if (preg_match("/FROM zc_currencies WHERE code = '(\w+)'/", $sql, $m)) {
            return new FakeRows(isset($this->currencies[$m[1]]) ? array(array('code' => $m[1]) + $this->currencies[$m[1]]) : array());
        }
        if (strpos($sql, 'FROM zc_products p') !== false) {
            preg_match('/IN \(([\d,]+)\)/', $sql, $m);
            $rows = array();
            foreach (array(array(7, 1, 'Widget'), array(8, 1, 'Shirt'), array(9, 0, 'Gone')) as $p) {
                if (in_array((string) $p[0], explode(',', $m[1]), true)) {
                    $rows[] = array('products_id' => $p[0], 'products_model' => 'M' . $p[0], 'products_price' => '20.0000', 'products_status' => $p[1], 'products_name' => $p[2]);
                }
            }

            return new FakeRows($rows);
        }
        if (strpos($sql, 'FROM zc_products_attributes pa') !== false) {
            $row = array('products_id' => 8, 'attributes_display_only' => 0, 'attributes_required' => 0);

            return new FakeRows(array(
                $row + array('options_id' => 1, 'options_values_id' => 11, 'products_options_name' => 'Size', 'products_options_type' => 0, 'products_options_values_name' => 'Large'),
                $row + array('options_id' => 2, 'options_values_id' => 21, 'products_options_name' => 'Color', 'products_options_type' => 2, 'products_options_values_name' => 'Red'),
                array('attributes_display_only' => 1) + $row + array('options_id' => 1, 'options_values_id' => 12, 'products_options_name' => 'Size', 'products_options_type' => 0, 'products_options_values_name' => 'Small'),
                $row + array('options_id' => 1, 'options_values_id' => 13, 'products_options_name' => 'Size', 'products_options_type' => 0, 'products_options_values_name' => 'Medium'),
                // A gift message: text, not a choice.
                array('attributes_required' => $this->messageRequired) + $row + array('options_id' => 3, 'options_values_id' => 0, 'products_options_name' => 'Message', 'products_options_type' => 1, 'products_options_values_name' => 'TEXT'),
                $row + array('options_id' => 4, 'options_values_id' => 41, 'products_options_name' => 'Extras', 'products_options_type' => 3, 'products_options_values_name' => 'Gift box'),
                $row + array('options_id' => 4, 'options_values_id' => 42, 'products_options_name' => 'Extras', 'products_options_type' => 3, 'products_options_values_name' => 'Ribbon'),
                $row + array('options_id' => 5, 'options_values_id' => 0, 'products_options_name' => 'Artwork', 'products_options_type' => 4, 'products_options_values_name' => 'TEXT'),
                $row + array('options_id' => 6, 'options_values_id' => 61, 'products_options_name' => 'Care', 'products_options_type' => 5, 'products_options_values_name' => 'Wash cold'),
            ));
        }
        if (preg_match('/WHERE o\.orders_id = (\d+)/', $sql, $m)) {
            $order = $this->tables['zc_orders'][(int) $m[1]];

            return new FakeRows(array($order + array('decimal_places' => $this->currencies[$order['currency']]['decimal_places'], 'orders_status_name' => $this->statusName)));
        }

        return new FakeRows(array());
    }
}

function quote($over = array())
{
    return $over + array(
        'reference' => 'tqo_0123456789abcdef01234567',
        'customer' => array('email' => 'buyer@example.com', 'firstName' => 'Ana', 'lastName' => "O'Dea"),
        'currency' => 'USD', 'note' => 'Quote Q-000123',
        'lines' => array(
            array('productId' => 7, 'quantity' => 10, 'unitPrice' => '17.99', 'lineTotal' => '179.90'),
            array('productId' => 8, 'option' => '1:11,2:21', 'quantity' => 3, 'unitPrice' => '5.00', 'lineTotal' => '15.00'),
        ),
        'discount' => '5.00', 'charges' => '1.00', 'shipping' => '12.50', 'tax' => '16.03', 'total' => '219.43',
    );
}

function place($over = array(), $fake = null)
{
    global $db;
    $db = $fake === null ? new FakeDb() : $fake;
    $db->forget();
    $placer = new TestOrder();

    // Through JSON, as the connector reads it.
    return $placer->place(json_decode(json_encode(quote($over)), true), 1);
}

function refused($label, $over, $code, $line = null)
{
    global $db;
    list($status, $body) = place($over);
    check($label, $status >= 400 && $status < 500 && $body['code'] === $code && $body['line'] === $line && !$db->rows('zc_orders'), array($status, $body));
}

function two($second)
{
    $line = array('productId' => 7, 'quantity' => 2, 'unitPrice' => '10.00', 'lineTotal' => '20.00');

    return array('lines' => array($line, $second + $line), 'discount' => '0', 'charges' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '40.00');
}

list($status, $body) = place();
$order = $db->rows('zc_orders');
$order = $order[0];
$lines = $db->rows('zc_orders_products');
$options = $db->rows('zc_orders_products_attributes');
check('places the order and answers its total', $status === 201 && $body['total'] === '219.43' && $body['replayed'] === false, $body);
check('the order holds the agreed total and tax, and a real status', $order['order_total'] === '219.43' && $order['order_tax'] === '16.03' && $order['orders_status'] === '1' && $order['payment_method'] === 'TackQuote', $order);
check('each line keeps its agreed price beside the catalog price', $lines[0]['final_price'] === '17.99' && $lines[0]['products_price'] === '20', $lines);
check('the chosen options are on their line', array_column($options, 'products_options_values') === array('Large', 'Red') && array_column($options, 'products_options_id') === array('1', '2'), $options);
check('every amount of the quote is its own row', array_column($db->rows('zc_orders_total'), 'text', 'class') === array(
    'ot_subtotal' => '194.90 USD', 'ot_group_pricing' => '-5.00 USD', 'ot_loworderfee' => '1.00 USD',
    'ot_shipping' => '12.50 USD', 'ot_tax' => '16.03 USD', 'ot_total' => '219.43 USD',
), $db->rows('zc_orders_total'));
check('a full order has nothing to warn about', $body['roundedLines'] === array() && $body['optionsMissing'] === array(), $body);

list($status, $again) = place(array(), $db);
check('the same order sent twice is placed once', $status === 200 && $again['id'] === $body['id'] && $again['replayed'] === true && count($db->rows('zc_orders')) === 1, $again);
check('the coupon column of the store\'s reports is left alone', !isset($order['coupon_code']), $order);
$db->statusName = 'Cancelled';
list($status, $again) = place(array(), $db);
check('a second request says when the store has cancelled the order', $status === 200 && $again['replayed'] === true && $again['cancelled'] === true && $again['status'] === 'Cancelled', $again);
$db->statusName = 'Pending';
place(array('reference' => 'tqo_ffffffffffffffffffffffff'), $db);
check('another quote is another order', count($db->rows('zc_orders')) === 2);

unset($db->tables['zc_orders'][$body['id']]);
list($status, $again) = place(array(), $db);
check('an order deleted in the store is not placed again', $status === 409 && $again['code'] === 'order_deleted' && $again['id'] === $body['id'] && count($db->rows('zc_orders')) === 1, $again);

$strict = new FakeDb();
$strict->mayCreate = false;
list($status, $body) = place(array(), $strict);
$placer = new TestOrder();
check('a store that may not create the table does not offer priced orders', $placer->capabilities() === array() && $status === 409 && $body['code'] === 'not_ready' && !$strict->rows('zc_orders'), $body);

$ship = array('firstName' => 'Dock', 'lastName' => 'Two', 'company' => 'Acme', 'street' => '1 Main St', 'street2' => 'Unit 4', 'city' => 'Fresno', 'region' => 'CA', 'postcode' => '93650', 'country' => 'US', 'phone' => '555 0100');
place(array('shippingAddress' => $ship));
$order = $db->rows('zc_orders');
check('the quote\'s address is on the order, ready to ship', $order[0]['delivery_name'] === 'Dock Two' && $order[0]['delivery_street_address'] === '1 Main St' && $order[0]['delivery_state'] === 'California'
    && $order[0]['delivery_country'] === 'United States' && $order[0]['delivery_address_format_id'] === '2' && $order[0]['customers_telephone'] === '555 0100', $order);
check('an address the quote does not have stays blank', !isset($order[0]['billing_street_address']) && $order[0]['billing_name'] === "Ana O'Dea", $order);
place(array('shippingAddress' => array('city' => str_repeat('a', 40)) + $ship));
$order = $db->rows('zc_orders');
$history = $db->rows('zc_orders_status_history');
check('an address part longer than its column is cut, and whole in the comment', strlen($order[0]['delivery_city']) === 32 && strpos($history[0]['comments'], str_repeat('a', 40)) !== false, $history);

$busy = new FakeDb();
$busy->locked = true;
list($status, $body) = place(array(), $busy);
check('a retry while the first still runs writes nothing', $status === 409 && $body['code'] === 'order_in_progress' && !$busy->rows('zc_orders'), $body);

$broken = new FakeDb();
$broken->failOn = 'INSERT INTO zc_orders_total';
try {
    place(array(), $broken);
} catch (RuntimeException $e) {
    $broken->failOn = '';
}
$half = $broken->rows('zc_orders');
list($status, $body) = place(array(), $broken);
check('an order left unfinished is not taken for a placed one', $half[0]['orders_status'] === '0' && $status === 201 && count($broken->rows('zc_orders')) === 1 && count($broken->rows('zc_orders_products')) === 2, $body);

$broken = new FakeDb();
$broken->diesAfter = 'zc_orders';
try {
    place(array(), $broken);
} catch (RuntimeException $e) {
    $broken->diesAfter = '';
}
$broken->now += 5000;
list($status, $body) = place(array(), $broken);
check('one that stopped before its number was kept is found, and no second one stays', $status === 201 && count($broken->rows('zc_orders')) === 1, $broken->rows('zc_orders'));

$named = new FakeDb();
$null = array('customer' => array('email' => 'NULL@example.com', 'firstName' => 'Ana', 'lastName' => 'NULL'), 'note' => 'NULL MODEM CABLE');
list($status, $body) = place($null, $named);
$row = $named->rows('zc_orders');
check('texts with NULL in them are written as they are', $status === 201 && $row[0]['customers_name'] === 'Ana NULL' && $row[0]['customers_email_address'] === 'NULL@example.com', $row);
$named->kept['tqo_0123456789abcdef01234567']['date_added'] = $named->tables['zc_orders'][$body['id']]['date_purchased'] - 60;
list($status, $again) = place($null, $named);
check('and an order of version 1.7.0 for such a buyer is found again', $status === 200 && $again['id'] === $body['id'], $again);

$old = new FakeDb();
list(, $body) = place(array(), $old);
$old->tables['zc_orders'][$body['id']]['customers_email_address'] = 'other@example.com';
list($status, $again) = place(array(), $old);
check('an edit that changes the buyer\'s email does not hide the order', $status === 200 && $again['id'] === $body['id'], $again);
$old->tables['zc_orders'][$body['id']]['customers_email_address'] = 'BUYER@example.com';
$old->kept['tqo_0123456789abcdef01234567']['date_added'] = 1000000;
list($status, $again) = place(array(), $old);
check('an order of version 1.7.0, kept with another time, is still found and now kept with its own', $status === 200 && $again['id'] === $body['id']
    && $old->kept['tqo_0123456789abcdef01234567']['date_added'] === $old->tables['zc_orders'][$body['id']]['date_purchased'], array($again, $old->kept));

// An order without a status and one with, of another day and of the next minute.
foreach (array(array('0', 1005000), array('1', 1005000), array('0', 1000060), array('1', 1000060)) as $their) {
    $theirs = array('payment_method' => 'Check', 'customers_email_address' => 'shopper@example.com', 'orders_status' => $their[0], 'date_purchased' => $their[1]);
    $reused = new FakeDb();
    list(, $body) = place(array(), $reused);
    $reused->tables['zc_orders'][$body['id']] = $theirs;
    list($status, $again) = place(array(), $reused);
    check('a number the store gave to another order is not ours: placed, and deleted since', $status === 409 && $again['code'] === 'order_deleted' && $reused->tables['zc_orders'] === array($body['id'] => $theirs), $again);
    $reused->kept['tqo_0123456789abcdef01234567']['placed'] = '0';
    list($status, $again) = place(array(), $reused);
    check('started only: an order of its own, and theirs is not deleted', $status === 201 && $again['id'] !== $body['id'] && $reused->tables['zc_orders'][$body['id']] === $theirs, $again);
}

$twice = new FakeDb();
$db = $twice;
$keeper = new TestChoice();
$first = $keeper->keep(8, array('texts' => array(3 => 'seen once')) + TackChosenOptions::NOTHING);
check('the first quote with a choice names it already', $first !== '' && $first === $keeper->keep(8, array('texts' => array(3 => 'seen once')) + TackChosenOptions::NOTHING), $first);

list($status, $body) = place(array('lines' => array(
    array('productId' => 7, 'quantity' => 1, 'unitPrice' => '10', 'lineTotal' => '10.00'),
    array('productId' => 7, 'quantity' => 2, 'unitPrice' => '8', 'lineTotal' => '16.00'),
), 'discount' => '0', 'charges' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '26.00'));
check('one product agreed at two prices stays two lines', array_column($db->rows('zc_orders_products'), 'final_price') === array('10', '8'), $body);
check('an amount of zero has no row', count($db->rows('zc_orders_total')) === 2);

refused('names the line whose price does not come to its agreed total', two(array('unitPrice' => '10.01')), 'line_total_mismatch', 1);
refused('refuses an order that does not add up', array('total' => '219.44'), 'total_mismatch');
refused('refuses an option of another product', two(array('option' => '1:11')), 'unknown_option', 1);
refused('refuses one option with two values', two(array('productId' => 8, 'option' => '1:11,1:13')), 'option_twice', 1);
refused('refuses a value set to display only', two(array('productId' => 8, 'option' => '1:12,2:21')), 'option_display_only', 1);
refused('refuses an unknown product', two(array('productId' => 99)), 'unknown_product', 1);
refused('refuses a disabled product', two(array('productId' => 9)), 'product_disabled', 1);
refused('refuses half a piece', two(array('quantity' => 2.5)), 'invalid_line', 1);
refused('refuses a price that is not exact text', two(array('unitPrice' => 10.1)), 'invalid_line', 1);
refused('refuses a negative price', two(array('unitPrice' => '-10')), 'invalid_line', 1);
refused('refuses a currency the store does not have', array('currency' => 'GBP'), 'unknown_currency');
refused('refuses an amount finer than the store shows', array('currency' => 'JPY'), 'currency_decimals');
refused('refuses a rate that cannot hold the amount', array('currency' => 'IDR'), 'currency_rounding');
refused('refuses a reference that is not ours', array('reference' => "x' OR 1=1"), 'invalid_reference');

list($status, $body) = place(two(array('productId' => 8)));
check('a line without its option is placed and named', $status === 201 && $body['optionsMissing'] === array(1), $body);
check('every option a shopper can answer may be what was agreed', (array) $body['optionsMissingNames'] === array(1 => array('Size', 'Color', 'Message', 'Extras', 'Artwork')), $body);

/** An order of product 8 with this choice kept for it. */
function choice($kept, $fake = null, $productId = 8)
{
    global $db;
    $db = $fake === null ? new FakeDb() : $fake;
    $keeper = new TestChoice();
    $option = $keeper->keep($productId, $kept + TackChosenOptions::NOTHING);

    return place(two(array('productId' => 8, 'option' => $option)), $db);
}
$both = array(1 => array(11), 2 => array(21));
list($status, $body) = choice(array('values' => $both + array(4 => array(41, 42)), 'texts' => array(3 => "Bea's \"<b>\"")));
$rows = $db->rows('zc_orders_products_attributes');
check('ticked boxes and a text are on the order as the cart writes them', $status === 201 && $body['optionsMissing'] === array()
    && array_column($rows, 'products_options_values') === array('Large', 'Red', 'Gift box', 'Ribbon', "Bea's \"_b_\"")
    && array_column($rows, 'products_options_id') === array('1', '2', '4', '4', '3')
    && array_column($rows, 'products_options_values_id') === array('11', '21', '41', '42', '0'), array($body, $rows));
$store = new FakeDb();
list($status, $body) = choice(array('values' => $both, 'files' => array(5 => 'logo.pdf')), $store);
check('a file is named for the seller', $status === 201 && $body['optionsMissing'] === array(1) && (array) $body['optionsMissingNames'] === array(1 => array('Artwork')), $body);
list($status, $body) = choice(array('values' => $both, 'files' => array(5 => 'logo.pdf')), $store);
check('also when the request is sent again', $status === 200 && $body['optionsMissing'] === array(1) && (array) $body['optionsMissingNames'] === array(1 => array('Artwork')), $body);
list($status, $body) = choice(array('values' => $both));
check('options left out on purpose are no warning', $status === 201 && $body['optionsMissing'] === array(), $body);
$store = new FakeDb();
$store->messageRequired = 1;
list($status, $body) = choice(array('values' => $both), $store);
check('a text the store asks for is', (array) $body['optionsMissingNames'] === array(1 => array('Message')), $body);
list($status, $body) = choice(array('values' => $both), null, 7);
check('a choice made for another product says nothing', $body['optionsMissing'] === array(1) && count($body['optionsMissingNames']->{1}) === 5, $body);
list($status, $body) = place(two(array('productId' => 8, 'option' => '9999999999:77777')));
check('nor does one that is gone', $status === 201 && count($body['optionsMissingNames']->{1}) === 5, $body);
list($status, $body) = choice(array('values' => $both, 'texts' => array(33 => 'x')));
check('a kept text whose option is gone is refused', $status === 422 && $body['code'] === 'unknown_option' && $body['line'] === 1 && !$db->rows('zc_orders'), array($status, $body));
list($status, $body) = choice(array('values' => $both, 'texts' => array(5 => 'x')));
check('so is one whose option takes a file now', $status === 422 && $body['code'] === 'unknown_option', array($status, $body));
ChoiceRows::$made = false;
list($status, $body) = place(two(array('productId' => 8, 'option' => '9999999999:1')));
check('a store without the table still places the order, and says so', $status === 201 && $body['optionsMissing'] === array(1), $body);

list($status, $body) = place(array('currency' => 'EUR'));
$order = $db->rows('zc_orders');
check('another currency is kept at the store\'s rate and comes back as agreed', $status === 201 && $body['total'] === '219.43' && $order[0]['order_total'] === '243.8111', array($body, $order));

list($status, $body) = place(array('lines' => array(
    array('productId' => 7, 'quantity' => 1000, 'unitPrice' => '0.1234', 'lineTotal' => '123.40'),
), 'discount' => '0', 'charges' => '0', 'shipping' => '0', 'tax' => '0', 'total' => '123.40'));
check('names a line the admin shows differently', $status === 201 && $body['total'] === '123.40' && $body['roundedLines'] === array(0), $body);

list($status, $body) = place(array('currency' => 'JPY', 'lines' => array(
    array('productId' => 7, 'quantity' => 7, 'unitPrice' => '1428.5714', 'lineTotal' => '10000'),
), 'discount' => '0', 'charges' => '0', 'shipping' => '500', 'tax' => '1050', 'total' => '11550'));
check('a currency without decimals is compared without them', $status === 201 && $body['total'] === '11550', $body);

place(array('note' => '<script>x</script>', 'customer' => array('email' => 'b@example.com', 'firstName' => '<b>Ana', 'lastName' => '')));
$order = $db->rows('zc_orders');
$history = $db->rows('zc_orders_status_history');
check('a buyer\'s text cannot put markup in the store\'s admin', strpbrk($order[0]['customers_name'] . $history[0]['comments'], '<>') === false && substr($order[0]['customers_name'], -6) === ' Buyer', $order);

/** The module's real config writer, in a store that has not kept anything yet. */
class ConfigDb
{
    use RemembersQueries;
    public $rows = array();
    public $inserts = 0;
    private function run($sql)
    {
        if (strpos($sql, 'INSERT') === 0) {
            $this->inserts++;
            $this->rows[] = array('configuration_id' => 1);
        }

        return new FakeRows(strpos($sql, 'SELECT') === 0 ? $this->rows : array());
    }
}
define('TABLE_CONFIGURATION', 'zc_configuration');
require __DIR__ . '/../includes/functions/extra_functions/tack_quote_registration.php';
$db = new ConfigDb();
tack_quote_config_write('TACK_GRID_SUPPORT', 'a');
tack_quote_config_write('TACK_GRID_SUPPORT', 'b');
check('a setting written twice in one request is one row', $db->inserts === 1);

// The connector script itself, in its own process with a stand-in for application_top.php.
$store = sys_get_temp_dir() . '/tack-agreed-order-' . getmypid();
mkdir($store . '/tack-connector', 0777, true);
mkdir($store . '/includes/classes', 0777, true);
copy(__DIR__ . '/../tack-connector/index.php', $store . '/tack-connector/index.php');
copy(__DIR__ . '/../includes/classes/tack_agreed_order.php', $store . '/includes/classes/tack_agreed_order.php');
copy(__DIR__ . '/../includes/classes/tack_chosen_options.php', $store . '/includes/classes/tack_chosen_options.php');
file_put_contents($store . '/includes/application_top.php', '<?php
define("DIR_FS_CATALOG", ' . var_export($store . '/', true) . ');
define("TACK_CONNECTOR_TOKEN", "store-token");
$_SESSION = array("languages_id" => 1);
define("DB_PREFIX", "");
class Found { public $EOF = false; public $fields = array(); }
class Db { public function Execute($sql) {
    if (strpos($sql, "FROM currencies") !== false) { echo "<b>Warning</b> in /srv/www/store/includes/x.php"; die("WARNING: An Error occurred, please refresh the page and try again."); }
    return new Found();
} }
define("TABLE_CURRENCIES", "currencies");
$db = new Db();
');
file_put_contents($store . '/run.php', '<?php
$_SERVER["REQUEST_METHOD"] = $argv[1];
$_GET["tack_path"] = $argv[2];
$_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . $argv[3];
ob_start(function ($out) { return $out . "\n" . http_response_code(); });
require __DIR__ . "/tack-connector/index.php";
');
function connector($method, $path, $token, $body = null)
{
    global $store;
    // php://input is empty on the command line.
    $script = file_get_contents(__DIR__ . '/../tack-connector/index.php');
    file_put_contents($store . '/tack-connector/index.php', str_replace("file_get_contents('php://input')", var_export((string) ($body === null ? '' : json_encode($body)), true), $script));
    $out = explode("\n", (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($store . '/run.php') . ' ' . $method . ' ' . escapeshellarg($path) . ' ' . $token));

    return array((int) array_pop($out), json_decode(implode("\n", $out), true));
}
list($status, $body) = connector('GET', '', 'store-token');
check('the discovery document offers priced orders', $status === 200 && $body['capabilities'] === array('priced_orders'), array($status, $body));
list($status, $body) = connector('POST', 'priced-orders', 'wrong');
check('nobody without the token can place an order', $status === 401 && $body['code'] === 'invalid_token', array($status, $body));
list($status, $body) = connector('POST', 'priced-orders', 'store-token');
check('the route reaches the order code', $status === 400 && $body['code'] === 'invalid_body', array($status, $body));
list($status, $body) = connector('GET', 'priced-orders', 'store-token');
check('the route is POST only', $status === 405, array($status, $body));
list($status, $body) = connector('POST', 'priced-orders', 'store-token', quote());
check('a request the store stopped is answered in JSON, without paths', $status === 500 && $body === array('error' => 'Zen Cart stopped while it worked on this request. The reason is in its logs folder.', 'code' => 'internal_error'), array($status, $body));
unlink($store . '/includes/classes/tack_chosen_options.php');
list($status, $body) = connector('GET', '', 'store-token');
check('a store without the class does not offer the route', $status === 200 && $body['capabilities'] === array(), array($status, $body));
foreach (array('/includes/classes/tack_agreed_order.php', '/run.php', '/includes/application_top.php', '/tack-connector/index.php') as $file) {
    unlink($store . $file);
}
foreach (array('/includes/classes', '/includes', '/tack-connector', '') as $dir) {
    rmdir($store . $dir);
}

echo PHP_EOL . $passed . ' passed, ' . count($failures) . ' failed' . PHP_EOL;
exit($failures ? 1 : 0);

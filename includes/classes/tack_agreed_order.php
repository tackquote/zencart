<?php
/**
 * An accepted quote placed as an order at the prices the buyer accepted
 * (`POST /tack-connector/priced-orders`).
 *
 * The request states every line's agreed unit price and line total, and the quote's own
 * discount, charges, shipping, tax and total. Nothing of it comes from a shopper's browser:
 * the connector answers only the store's own TackQuote token. What is for sale, its options,
 * the currency and the sum are still checked against this store, and an order that would not
 * come to the agreed total is refused before anything is written, naming the line.
 *
 * Amounts are worked out in whole minor units of the order's currency, as the STORE shows
 * that currency (`currencies.decimal_places`), so a currency without decimals is compared
 * without decimals. Zen Cart keeps an order in the store's default currency, DECIMAL(15,4),
 * beside the rate into the buyer's currency (`orders.currency_value`, DECIMAL(14,6)), and
 * shows amount times rate. An amount that would not come back as agreed is refused.
 *
 * Prices are without tax, as `orders_products.final_price` is, so a store that shows prices
 * with tax is no special case. The quote's tax is one amount and goes in one row.
 *
 * Zen Cart's own `order` class takes its data from a checkout session, so the rows are
 * written here as it writes them (includes/classes/order.php `create()` and
 * `create_add_products()` in v1.5.8a and v2.1.0). Like `POST /orders` it takes no stock.
 */
class TackAgreedOrder
{
    /** What the discovery document lists when this route is here. */
    const CAPABILITY = 'priced_orders';

    const MAX_LINES = 250;
    const MAX_QUANTITY = 1000000;

    /** TackQuote's own reference for one order of one quote. Never shown to a shopper. */
    const REFERENCE = '/^tqo_[0-9a-f]{24}$/D';
    const AMOUNT = '/^\d{1,11}(?:\.\d{1,4})?$/D';
    /** `<option id>:<value id>`, comma joined, as the option grid names a combination. */
    const OPTION = '/^[1-9]\d{0,9}:[1-9]\d{0,9}(?:,[1-9]\d{0,9}:[1-9]\d{0,9}){0,9}$/D';

    /**
     * Place the order, or say what is wrong.
     *
     * 201 with the new order; 200 with the order already placed for this `reference`, so a
     * request sent twice places one order; else `{error, code, line}`.
     *
     * @param mixed $data       the decoded JSON body
     * @param int   $languageId
     *
     * @return array array(HTTP status, body)
     */
    public function place($data, $languageId)
    {
        global $db;

        $order = self::read($data);
        if (isset($order['error'])) {
            return array(400, $order);
        }
        $currency = $this->currency($order['currency']);
        if ($currency === null) {
            return array(422, self::refuse('unknown_currency', 'Currency ' . $order['currency'] . ' is not set up in this store.'));
        }

        // Two requests for one quote can arrive together (a retry while the first still
        // runs), so looking for the order and placing it happen under one lock.
        $lock = 'tackquote_' . md5(TABLE_ORDERS . $order['reference']);
        $got = $db->Execute("SELECT GET_LOCK('" . $lock . "', 10) AS got");
        if ($got->EOF || (int) $got->fields['got'] !== 1) {
            return array(409, self::refuse('order_in_progress', 'This order is being placed already. Try again in a moment.'));
        }
        try {
            return $this->placeLocked($order, $currency, (int) $languageId);
        } finally {
            $db->Execute("SELECT RELEASE_LOCK('" . $lock . "') AS released");
        }
    }

    /**
     * @param array $order
     * @param array $currency
     * @param int   $languageId
     *
     * @return array
     */
    private function placeLocked($order, $currency, $languageId)
    {
        global $db;

        // `orders.coupon_code` is the code of the coupon used at checkout, which this order
        // never has. Core reads it only for an `ot_coupon` row (order.php query()), and the
        // reference is written with the order itself, so no order exists without it.
        $existing = $db->Execute(
            "SELECT orders_id, orders_status FROM " . TABLE_ORDERS . "
             WHERE coupon_code = '" . $order['reference'] . "' ORDER BY orders_id ASC LIMIT 1"
        );
        if (!$existing->EOF) {
            $id = (int) $existing->fields['orders_id'];
            if ((int) $existing->fields['orders_status'] > 0) {
                return array(200, $this->answer($id, $languageId, true));
            }
            // Ours and never finished: the status is set last, in write(). Zen Cart's order
            // tables are MyISAM on many stores, so there is no transaction to undo it.
            foreach (array(TABLE_ORDERS_PRODUCTS_ATTRIBUTES, TABLE_ORDERS_PRODUCTS, TABLE_ORDERS_TOTAL, TABLE_ORDERS_STATUS_HISTORY, TABLE_ORDERS) as $table) {
                $db->Execute("DELETE FROM " . $table . " WHERE orders_id = " . $id);
            }
        }

        $products = $this->products($order['lines'], $languageId);
        if (isset($products['error'])) {
            return array(422, $products);
        }
        $money = self::inStoreCurrency($order, $currency['value'], $currency['decimals']);
        if (isset($money['error'])) {
            return array(422, $money);
        }

        return array(201, $this->write($order, $currency, $products, $money, $languageId));
    }

    /**
     * The request as this class uses it, or what is wrong with it.
     *
     * @param mixed $data
     *
     * @return array
     */
    public static function read($data)
    {
        if (!is_array($data)) {
            return self::refuse('invalid_body', 'The body must be a JSON object.');
        }
        $reference = isset($data['reference']) ? $data['reference'] : null;
        if (!is_string($reference) || preg_match(self::REFERENCE, $reference) !== 1) {
            return self::refuse('invalid_reference', 'The order reference is missing or not valid.');
        }
        $customer = isset($data['customer']) && is_array($data['customer']) ? $data['customer'] : array();
        $email = self::text($customer, 'email', 96);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::refuse('invalid_email', 'A valid buyer email is required.');
        }
        $currency = self::text($data, 'currency', 3);
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return self::refuse('unknown_currency', 'The order currency is missing.');
        }
        $first = self::text($customer, 'firstName', 32);
        $last = self::text($customer, 'lastName', 31);
        $order = array(
            'reference' => $reference,
            'email' => $email,
            'name' => ($first !== '' ? $first : 'Guest') . ' ' . ($last !== '' ? $last : 'Buyer'),
            'currency' => $currency,
            'note' => self::text($data, 'note', 1000),
            'lines' => array(),
        );
        foreach (array('discount', 'charges', 'shipping', 'tax', 'total') as $key) {
            $order[$key] = self::amount($data, $key);
            if ($order[$key] === null) {
                return self::refuse('invalid_amount', 'The ' . $key . ' is not an amount.');
            }
        }

        $lines = isset($data['lines']) ? $data['lines'] : null;
        if (!is_array($lines) || !$lines || count($lines) > self::MAX_LINES) {
            return self::refuse('invalid_lines', 'An order needs 1 to ' . self::MAX_LINES . ' lines.');
        }
        foreach (array_values($lines) as $i => $line) {
            $line = (is_array($line) ? $line : array()) + array('productId' => null, 'quantity' => null, 'option' => '');
            $unitPrice = self::amount($line, 'unitPrice');
            $lineTotal = self::amount($line, 'lineTotal');
            if (!is_int($line['productId']) || $line['productId'] < 1
                || !is_int($line['quantity']) || $line['quantity'] < 1 || $line['quantity'] > self::MAX_QUANTITY
                || !is_string($line['option']) || ($line['option'] !== '' && preg_match(self::OPTION, $line['option']) !== 1)
                || $unitPrice === null || $lineTotal === null) {
                return self::refuse('invalid_line', 'Line ' . ($i + 1) . ' is not complete.', $i);
            }
            $order['lines'][] = array(
                'productId' => $line['productId'],
                'quantity' => $line['quantity'],
                'option' => $line['option'],
                'unitPrice' => $unitPrice,
                'lineTotal' => $lineTotal,
            );
        }

        return $order;
    }

    /**
     * Add the order up again in the store's own currency, or say which line or amount does
     * not come out as agreed.
     *
     * `rounded` lists the lines the admin will show at another line total. Zen Cart keeps no
     * line total: admin/orders.php rounds the unit price to the currency's decimals first
     * and multiplies after, so a price with more decimals reads differently there. The
     * order's own total is right.
     *
     * @param array $order
     * @param float $rate
     * @param int   $decimals
     *
     * @return array
     */
    public static function inStoreCurrency($order, $rate, $decimals)
    {
        $decimals = max(0, min(4, (int) $decimals));
        // `orders.currency_value` holds six decimals, and that is what the store multiplies by.
        $rate = round((float) $rate, 6) > 0 ? round((float) $rate, 6) : 1.0;
        $minor = array();
        foreach (array('discount', 'charges', 'shipping', 'tax', 'total') as $key) {
            $minor[$key] = self::minor($order[$key], $decimals);
            if ($minor[$key] === null) {
                return self::decimalsRefusal($order['currency'], $decimals, null);
            }
        }

        $out = array('prices' => array(), 'rounded' => array());
        $sum = 0;
        foreach ($order['lines'] as $i => $line) {
            $lineTotal = self::minor($line['lineTotal'], $decimals);
            if ($lineTotal === null) {
                return self::decimalsRefusal($order['currency'], $decimals, $i);
            }
            if (self::times($line['unitPrice'], $line['quantity'], $decimals) !== $lineTotal) {
                return self::refuse('line_total_mismatch', 'Line ' . ($i + 1) . ': the unit price times the quantity is not the agreed line total.', $i);
            }
            $price = round((float) $line['unitPrice'] / $rate, 4);
            $shown = round(round($price, $decimals) * $line['quantity'] * $rate, $decimals);
            if ((int) round($shown * pow(10, $decimals)) !== $lineTotal) {
                $out['rounded'][] = $i;
            }
            $sum += $lineTotal;
            $out['prices'][] = $price;
        }

        // The whole order, not only its lines: a total the rows do not come to is a wrong order.
        if ($sum - $minor['discount'] + $minor['charges'] + $minor['shipping'] + $minor['tax'] !== $minor['total']) {
            return self::refuse('total_mismatch', 'The lines, discount, charges, shipping and tax do not add up to the agreed total.');
        }
        foreach ($minor + array('sub_total' => $sum) as $key => $amount) {
            $kept = round($amount / pow(10, $decimals) / $rate, 4);
            if ((int) round(round($kept * $rate, $decimals) * pow(10, $decimals)) !== $amount) {
                return self::refuse('currency_rounding', 'The store\'s exchange rate for ' . $order['currency'] . ' cannot hold this amount exactly.');
            }
            $out[$key] = $kept;
        }
        $out['rate'] = $rate;

        return $out;
    }

    /**
     * What each line is in this store, or what it cannot sell. Lines are never merged: the
     * same product can be agreed at two prices.
     *
     * @param array $lines
     * @param int   $languageId
     *
     * @return array
     */
    private function products($lines, $languageId)
    {
        global $db;

        $ids = implode(',', array_unique(array_map('intval', array_column($lines, 'productId'))));
        $catalog = array();
        $rows = $db->Execute(
            "SELECT p.products_id, p.products_model, p.products_price, p.products_status, pd.products_name
             FROM " . TABLE_PRODUCTS . " p
             LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
               ON pd.products_id = p.products_id AND pd.language_id = " . $languageId . "
             WHERE p.products_id IN (" . $ids . ")"
        );
        while (!$rows->EOF) {
            $catalog[(int) $rows->fields['products_id']] = $rows->fields;
            $rows->MoveNext();
        }

        $options = array();
        $rows = $db->Execute(
            "SELECT pa.products_id, pa.options_id, pa.options_values_id, pa.attributes_display_only,
                    popt.products_options_name, popt.products_options_type, pov.products_options_values_name
             FROM " . TABLE_PRODUCTS_ATTRIBUTES . " pa
             INNER JOIN " . TABLE_PRODUCTS_OPTIONS . " popt
               ON popt.products_options_id = pa.options_id AND popt.language_id = " . $languageId . "
             LEFT JOIN " . TABLE_PRODUCTS_OPTIONS_VALUES . " pov
               ON pov.products_options_values_id = pa.options_values_id AND pov.language_id = " . $languageId . "
             WHERE pa.products_id IN (" . $ids . ")"
        );
        $choices = array((int) PRODUCTS_OPTIONS_TYPE_SELECT, (int) PRODUCTS_OPTIONS_TYPE_RADIO);
        while (!$rows->EOF) {
            $row = $rows->fields;
            // Only dropdown and radio options are a choice the grid can name.
            if (in_array((int) $row['products_options_type'], $choices, true)) {
                $options[(int) $row['products_id']][(int) $row['options_id']]['name'] = (string) $row['products_options_name'];
                if ((int) $row['attributes_display_only'] !== 1) {
                    $options[(int) $row['products_id']][(int) $row['options_id']]['values'][(int) $row['options_values_id']] = (string) $row['products_options_values_name'];
                }
            }
            $rows->MoveNext();
        }

        $out = array();
        foreach ($lines as $i => $line) {
            $id = $line['productId'];
            if (!isset($catalog[$id])) {
                return self::refuse('unknown_product', 'Line ' . ($i + 1) . ': product ' . $id . ' is not in this store.', $i);
            }
            if ((int) $catalog[$id]['products_status'] !== 1) {
                return self::refuse('product_disabled', 'Line ' . ($i + 1) . ': product ' . $id . ' is disabled in this store.', $i);
            }
            $own = isset($options[$id]) ? $options[$id] : array();
            $chosen = array();
            foreach ($line['option'] === '' ? array() : explode(',', $line['option']) as $pair) {
                list($optionId, $valueId) = array_map('intval', explode(':', $pair));
                if (isset($chosen[$optionId]) || !isset($own[$optionId]['values'][$valueId])) {
                    return self::refuse('unknown_option', 'Line ' . ($i + 1) . ': the chosen option is no longer in this store.', $i);
                }
                $chosen[$optionId] = array('name' => $own[$optionId]['name'], 'valueId' => $valueId, 'value' => $own[$optionId]['values'][$valueId]);
            }
            $out[] = array(
                'row' => $catalog[$id],
                'chosen' => $chosen,
                // A person can agree the options in words. The price is right, so the line is
                // placed and named for the seller to finish.
                'incomplete' => count(array_diff_key($own, $chosen)) > 0,
            );
        }

        return $out;
    }

    /**
     * @param array $order
     * @param array $currency
     * @param array $products
     * @param array $money
     * @param int   $languageId
     *
     * @return array the answer
     */
    private function write($order, $currency, $products, $money, $languageId)
    {
        global $db;

        $sql = $db->bindVars(
            "SELECT customers_id FROM " . TABLE_CUSTOMERS . " WHERE LOWER(customers_email_address) = :email: LIMIT 1",
            ':email:',
            strtolower($order['email']),
            'string'
        );
        $customer = $db->Execute($sql);

        // Status 0 until every row is there (see placeLocked()).
        $this->insert(TABLE_ORDERS, array(
            'customers_id' => $customer->EOF ? 0 : (int) $customer->fields['customers_id'],
            'customers_name' => $order['name'],
            'customers_email_address' => $order['email'],
            'delivery_name' => $order['name'],
            'billing_name' => $order['name'],
            'payment_method' => 'TackQuote',
            'coupon_code' => $order['reference'],
            'orders_status' => 0,
            'currency' => $currency['code'],
            'currency_value' => $money['rate'],
            'order_total' => $money['total'],
            'order_tax' => $money['tax'],
            'ip_address' => isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '',
            'language_code' => defined('DEFAULT_LANGUAGE') ? (string) DEFAULT_LANGUAGE : 'en',
        ), array('date_purchased', 'last_modified'));
        $id = (int) $db->insert_ID();

        $incomplete = array();
        foreach ($order['lines'] as $i => $line) {
            $row = $products[$i]['row'];
            $chosen = $products[$i]['chosen'];
            $prid = (string) $line['productId'];
            if ($chosen && function_exists('zen_get_uprid')) {
                $prid = (string) zen_get_uprid($line['productId'], array_combine(array_keys($chosen), array_column($chosen, 'valueId')));
            }
            $this->insert(TABLE_ORDERS_PRODUCTS, array(
                'orders_id' => $id,
                'products_id' => $line['productId'],
                'products_model' => (string) $row['products_model'],
                'products_name' => (string) $row['products_name'],
                'products_price' => (float) $row['products_price'],
                'final_price' => $money['prices'][$i],
                'products_tax' => 0,
                'products_quantity' => $line['quantity'],
                'products_prid' => $prid,
            ));
            $lineId = (int) $db->insert_ID();
            foreach ($chosen as $optionId => $choice) {
                // No price of its own: the agreed unit price already has the option in it.
                $this->insert(TABLE_ORDERS_PRODUCTS_ATTRIBUTES, array(
                    'orders_id' => $id,
                    'orders_products_id' => $lineId,
                    'products_options' => self::cut($choice['name'], 32),
                    'products_options_values' => $choice['value'],
                    'products_options_id' => $optionId,
                    'products_options_values_id' => $choice['valueId'],
                    'products_prid' => $prid,
                ));
            }
            if ($products[$i]['incomplete']) {
                $incomplete[] = $i;
            }
        }

        // The admin prints these rows as they are. The class names are core's own; a
        // discount is a positive value with a minus in its text, as ot_group_pricing has it.
        $totals = array(array('Sub-Total:', 'ot_subtotal', $money['sub_total'], 100, ''));
        foreach (array(
            array('Quote discount:', 'ot_group_pricing', $money['discount'], 200, '-'),
            array('Other charges:', 'ot_loworderfee', $money['charges'], 300, ''),
            array('Shipping:', 'ot_shipping', $money['shipping'], 400, ''),
            array('Tax:', 'ot_tax', $money['tax'], 500, ''),
        ) as $row) {
            if ($row[2] > 0) {
                $totals[] = $row;
            }
        }
        $totals[] = array('Total:', 'ot_total', $money['total'], 999, '');
        foreach ($totals as $row) {
            $this->insert(TABLE_ORDERS_TOTAL, array(
                'orders_id' => $id,
                'title' => $row[0],
                'text' => $row[4] . number_format($row[2] * $money['rate'], $currency['decimals'], '.', ',') . ' ' . $currency['code'],
                'value' => $row[2],
                'class' => $row[1],
                'sort_order' => $row[3],
            ));
        }

        $statusId = defined('DEFAULT_ORDERS_STATUS_ID') ? max(1, (int) DEFAULT_ORDERS_STATUS_ID) : 1;
        $this->insert(TABLE_ORDERS_STATUS_HISTORY, array(
            'orders_id' => $id,
            'orders_status_id' => $statusId,
            'customer_notified' => 0,
            'comments' => trim('Created from TackQuote. ' . $order['note']),
            'updated_by' => 'TackQuote connector',
        ), array('date_added'));
        $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status = " . $statusId . " WHERE orders_id = " . $id);

        return $this->answer($id, $languageId, false, $money['rounded'], $incomplete);
    }

    /**
     * The order as this store now holds it, read back, so the total is the store's own.
     *
     * @param int   $id
     * @param int   $languageId
     * @param bool  $replayed
     * @param array $rounded    lines the admin shows at another line total
     * @param array $incomplete lines whose product still needs an option chosen
     *
     * @return array
     */
    private function answer($id, $languageId, $replayed, $rounded = array(), $incomplete = array())
    {
        global $db;

        $row = $db->Execute(
            "SELECT o.order_total, o.currency, o.currency_value, c.decimal_places, os.orders_status_name
             FROM " . TABLE_ORDERS . " o
             LEFT JOIN " . TABLE_CURRENCIES . " c ON c.code = o.currency
             LEFT JOIN " . TABLE_ORDERS_STATUS . " os
               ON os.orders_status_id = o.orders_status AND os.language_id = " . (int) $languageId . "
             WHERE o.orders_id = " . (int) $id
        );
        $rate = (float) $row->fields['currency_value'] > 0 ? (float) $row->fields['currency_value'] : 1.0;

        return array(
            'id' => (int) $id,
            'orderNumber' => (string) $id,
            'status' => (string) $row->fields['orders_status_name'],
            'total' => number_format((float) $row->fields['order_total'] * $rate, max(0, min(4, (int) $row->fields['decimal_places'])), '.', ''),
            'currency' => (string) $row->fields['currency'],
            'replayed' => (bool) $replayed,
            'roundedLines' => $rounded,
            'optionsMissing' => $incomplete,
        );
    }

    /**
     * @param string $table
     * @param array  $values column => value
     * @param array  $now    columns set to the database's time
     */
    private function insert($table, $values, $now = array())
    {
        global $db;

        $sql = array();
        foreach ($values as $column => $value) {
            $type = is_int($value) ? 'integer' : (is_float($value) ? 'float' : 'string');
            // One value at a time: bindVars() replaces inside what is already bound.
            $sql[$column] = $db->bindVars(':value:', ':value:', $value, $type);
        }
        foreach ($now as $column) {
            $sql[$column] = 'now()';
        }
        $db->Execute("INSERT INTO " . $table . " (" . implode(', ', array_keys($sql)) . ") VALUES (" . implode(', ', $sql) . ")");
    }

    /**
     * @param string $code
     *
     * @return array|null
     */
    private function currency($code)
    {
        global $db;

        $row = $db->Execute("SELECT code, value, decimal_places FROM " . TABLE_CURRENCIES . " WHERE code = '" . $code . "' LIMIT 1");
        if ($row->EOF) {
            return null;
        }

        return array('code' => (string) $row->fields['code'], 'value' => (float) $row->fields['value'], 'decimals' => max(0, min(4, (int) $row->fields['decimal_places'])));
    }

    /**
     * @param string   $code
     * @param string   $message
     * @param int|null $line
     *
     * @return array
     */
    private static function refuse($code, $message, $line = null)
    {
        return array('error' => $message, 'code' => $code, 'line' => $line);
    }

    private static function decimalsRefusal($currency, $decimals, $line)
    {
        return self::refuse('currency_decimals', 'This store shows ' . $currency . ' with ' . $decimals . ' decimals, and an agreed amount has more.', $line);
    }

    /** A plain amount as its own text, or null. A float is not taken: it has no exact text. */
    private static function amount($data, $key)
    {
        $value = isset($data[$key]) ? $data[$key] : null;
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match(self::AMOUNT, $value) === 1 ? $value : null;
    }

    private static function tenThousandths($amount)
    {
        $parts = explode('.', $amount . '.');

        return (int) $parts[0] * 10000 + (int) str_pad($parts[1], 4, '0');
    }

    /** Whole minor units, or null when the amount is finer than the store's currency. */
    private static function minor($amount, $decimals)
    {
        $exact = self::tenThousandths($amount);
        $unit = (int) pow(10, 4 - $decimals);

        return $exact % $unit === 0 ? (int) ($exact / $unit) : null;
    }

    /** Price times quantity in minor units, half up, without floating point; null when too large. */
    private static function times($unitPrice, $quantity, $decimals)
    {
        $exact = self::tenThousandths($unitPrice) * $quantity;
        if (!is_int($exact)) {
            return null; // PHP turns an integer product that does not fit into a float.
        }
        $unit = (int) pow(10, 4 - $decimals);
        $exact += (int) ($unit / 2);

        return (int) (($exact - $exact % $unit) / $unit);
    }

    /** As Zen Cart cleans what a shopper types (zen_sanitize_string()): no `<` or `>` is kept. */
    private static function text($data, $key, $max)
    {
        $value = isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';

        return self::cut(str_replace(array('<', '>'), '_', $value), $max);
    }

    private static function cut($value, $max)
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
    }
}

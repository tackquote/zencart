<?php
/**
 * TackQuote for Zen Cart: the size and color grid on the product page. A quantity for each
 * combination of options, then all of them into the cart, or onto one quote request, at once.
 *
 * Who answers what. Zen Cart answers everything about money: its cart charges its own
 * prices, so the grid shows those and TackQuote is never asked for one (no buyer email is
 * sent, and without it the route returns no price). TackQuote
 * (`POST /storefront-pricing/option-grid`) says how the combinations lie in a grid and the
 * seller's own quantity rules.
 *
 * How a price is found: the store's own shopping cart class prices a COPY of the cart
 * (pricedRows()), so specials, sales, wholesale prices, option prices, quantity discounts
 * and any add-on that listens to the cart all count exactly as they will after adding.
 *
 * The rules follow the source of Zen Cart 1.5.7, 1.5.8a, 2.1.0 and 2.2.3:
 * includes/classes/shopping_cart.php (get_products, add_cart, actionAddProduct),
 * includes/functions/functions_prices.php (zen_get_products_discount_price_qty) and
 * includes/modules/attributes.php. UNVERIFIED: 2.0.x was not read.
 *
 * `jscript/shared/tack_option_grid.js` is a byte for byte copy of the grid TackQuote's other
 * storefronts use (tests/OptionGridTest.php pins its hash); `jscript/tack_option_grid.js`
 * hands it this store's data. Nothing is asked until the shopper is about to see the grid,
 * and if anything is missing the page stays as it was.
 */

if (!defined('TACK_QUOTE_STANDALONE_TEST') && !defined('IS_ADMIN_FLAG')) {
    exit('Direct access not allowed.');
}

require_once __DIR__ . '/tack_chosen_options.php';

class TackOptionGrid
{
    const CAPABILITY = 'option_grid';

    /** Listed instead of CAPABILITY when only the API key is in the way: it lacks `storefront:read`. */
    const CAPABILITY_NEEDS_KEY = 'option_grid_needs_key';

    /** A quote line may name its product and options (see quoteLines()). */
    const CAPABILITY_STORE_IDS = 'store_line_ids';

    /** The route's own bounds. */
    const MIN_VARIANTS = 2;
    const MAX_VARIANTS = 500;
    const MAX_OPTIONS = 10;
    const MAX_LINES = 100;
    const MAX_QUANTITY = 100000;

    /**
     * Any visitor can open the grid, so TackQuote is asked about the PRODUCT, never about what
     * a shopper types. A product changed here is asked
     * about again at once; a rule changed in TackQuote shows within TTL_LAYOUT.
     */
    const TTL_SUPPORTED = 3600;
    const TTL_LAYOUT = 1800;
    /** Seconds until asking again: after "no grid route here", and after no answer. */
    const TTL_UNSUPPORTED = 1800;
    const TTL_FAILED = 300;
    /** Layouts the whole store may ask for, whoever causes it, in so many seconds. */
    const ASKS = 60;
    const ASKS_SECONDS = 300;

    /** Seconds one call to TackQuote may take while a shopper waits. */
    const TIMEOUT = 5;

    /** `<options_id>:<options_values_id>`, comma joined, by option id. */
    const ID = '/^[1-9]\d{0,9}:[1-9]\d{0,9}(?:,[1-9]\d{0,9}:[1-9]\d{0,9}){0,9}$/D';

    /** @var TackApiClient */
    protected $client;

    /** @var string what the kept answers belong to: another address or key has others */
    protected $account;

    /** @var string|null what this request kept: the constant still has what was kept before it */
    protected $written = null;

    /**
     * @param TackApiClient $client
     * @param string        $account
     */
    public function __construct($client, $account)
    {
        $this->client = $client;
        $this->account = substr(hash('sha256', (string) $account), 0, 32);
    }

    /** The seller's switch. Off until the seller turns it on, also before the SQL patch ran. */
    public static function isEnabled()
    {
        return defined('TACK_OPTION_GRID') && TACK_OPTION_GRID === 'true';
    }

    /**
     * Does this TackQuote have the grid route? Its ping says so. Asked once an hour,
     * and every half hour while it is not there. No answer at all changes nothing: a grid
     * that was there stays.
     *
     * @return bool
     */
    public function isSupported()
    {
        $support = $this->support(false);

        return $support['supported'];
    }

    /**
     * Is the API key all that is missing? True only when TackQuote says so, never for no
     * answer. For the admin page; the storefront shows no grid then.
     *
     * @param bool $again ask TackQuote now, whatever is kept
     *
     * @return bool
     */
    public function needsKey($again = false)
    {
        $support = $this->support($again);

        return $support['needs_key'];
    }

    /**
     * @param bool $again
     *
     * @return array supported, needs_key, store_ids: each true or false
     */
    private function support($again)
    {
        $kept = $this->kept();
        // `store_ids` is not in what 1.6.1 kept: ask again, not an hour after the update.
        if (!$again && is_array($kept) && isset($kept['account'], $kept['until'], $kept['supported'], $kept['store_ids'])
            && $kept['account'] === $this->account && (int) $kept['until'] > time()) {
            return array(
                'supported' => $kept['supported'] === true,
                'needs_key' => isset($kept['needs_key']) && $kept['needs_key'] === true,
                'store_ids' => $kept['store_ids'] === true,
            );
        }
        $capabilities = $this->client->capabilities();
        $supported = is_array($capabilities)
            ? in_array(self::CAPABILITY, $capabilities, true)
            : isset($kept['account'], $kept['supported']) && $kept['account'] === $this->account && $kept['supported'] === true;
        $support = array(
            'supported' => $supported,
            'needs_key' => !$supported && is_array($capabilities) && in_array(self::CAPABILITY_NEEDS_KEY, $capabilities, true),
            'store_ids' => is_array($capabilities)
                ? in_array(self::CAPABILITY_STORE_IDS, $capabilities, true)
                : isset($kept['account'], $kept['store_ids']) && $kept['account'] === $this->account && $kept['store_ids'] === true,
        );
        $this->keep($support + array(
            'account' => $this->account,
            'until' => time() + (is_array($capabilities) && $supported ? self::TTL_SUPPORTED : self::TTL_UNSUPPORTED),
        ));

        return $support;
    }

    /** @return array|null what support() kept last */
    protected function kept()
    {
        $kept = $this->written !== null ? $this->written : (defined('TACK_GRID_SUPPORT') ? (string) TACK_GRID_SUPPORT : '');

        return json_decode($kept, true);
    }

    /** @param array $support */
    private function keep($support)
    {
        $this->written = (string) json_encode($support);
        tack_quote_config_write('TACK_GRID_SUPPORT', $this->written);
    }

    /**
     * The product's own row, when it is on sale here.
     *
     * @param int $productId
     *
     * @return array|null
     */
    public function product($productId)
    {
        global $db;
        if ((int) $productId < 1) {
            return null;
        }
        $row = $db->Execute(
            "SELECT p.*, pd.products_name
             FROM " . TABLE_PRODUCTS . " p
             LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
               ON pd.products_id = p.products_id AND pd.language_id = " . (int) $_SESSION['languages_id'] . "
             WHERE p.products_id = " . (int) $productId . " AND p.products_status = 1"
        );

        return $row->EOF ? null : $row->fields;
    }

    /** Can this product's options be one grid? Read from the store only. */
    public function fits($product)
    {
        return $this->optionsOf($product) !== null;
    }

    // The questions

    /**
     * One request of the script: `do` is grid (what to draw), check (price and check what is
     * typed) or add (into the store's cart).
     *
     * @param string                $method the HTTP method
     * @param array                 $post
     * @param TackOptionGrid|null   $grid   null while the grid is off
     * @param string                $token  this session's secret
     *
     * @return array array(HTTP status, body)
     */
    public static function respond($method, $post, $grid, $token)
    {
        if ($method !== 'POST') {
            return array(405, array('success' => false, 'code' => 'method'));
        }
        $do = isset($post['do']) ? $post['do'] : '';
        $sent = isset($post['token']) && is_string($post['token']) ? $post['token'] : '';
        if ($do === 'add' && ($token === '' || !hash_equals($token, $sent))) {
            // Another site's page cannot read the token, so it cannot fill this cart.
            return array(403, array('success' => false, 'code' => 'token'));
        }
        $lines = self::parseLines(isset($post['lines']) ? $post['lines'] : '');
        if ($do === 'add' && (!$lines || count($lines) > self::MAX_LINES)) {
            return array(400, array('success' => false, 'code' => 'lines'));
        }
        $productId = isset($post['products_id']) && is_numeric($post['products_id']) ? (int) $post['products_id'] : 0;
        $product = $grid === null ? null : $grid->product($productId);
        $data = null;
        if ($product !== null && $do === 'grid') {
            $data = $grid->describe($product);
            if ($data !== null) {
                $data['token'] = $token;
            }
        } elseif ($product !== null && $do === 'check') {
            $data = $grid->evaluate($product, $lines);
        } elseif ($product !== null && $do === 'add') {
            $data = $grid->add($product, $lines);
        }
        if ($data === null) {
            return array(404, array('success' => false, 'code' => 'no_grid'));
        }

        return array(200, array('success' => true, 'data' => $data));
    }

    /**
     * Everything the script needs to draw the grid, or null for no grid.
     *
     * @param array $product
     *
     * @return array|null
     */
    public function describe($product)
    {
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }
        $answer = $this->layout($product, $options);
        if (empty($answer['grid']['cells']) || !is_array($answer['grid']['cells'])) {
            return null;
        }

        $grid = $answer['grid'];
        $shown = $this->pricesShown($product);
        foreach ($grid['cells'] as $i => $cell) {
            $id = isset($cell['id']) ? (string) $cell['id'] : '';
            if (!isset($options['combinations'][$id])) {
                return null;
            }
            // TackQuote is not asked for a price; should one ever come, it is not this store's.
            unset($cell['unitPrice'], $cell['accountPrice']);
            if ($shown) {
                $prices = $this->pricesOf($product, array($id => 1), $options['combinations'], array());
                $cell['unitPrice'] = $this->shownPrice($product, $prices[$id], 1);
            }
            $grid['cells'][$i] = array_merge($cell, $this->stockShown($product, $options['combinations'][$id]));
        }
        unset($grid['breaks']);
        $breaks = $shown ? $this->breaksOf($product, $options) : null;
        if ($breaks !== null) {
            $grid['breaks'] = $breaks;
        }
        $canBuy = $this->canBuy($product);
        if ($canBuy && (int) $product['products_quantity_mixed'] === 1) {
            $rules = $this->rulesOf($product);
            if (!isset($grid['minTotal']) && $rules['min'] > 1) {
                $grid['minTotal'] = $rules['min'];
            }
            if (!isset($grid['maxTotal']) && $rules['max'] > 0) {
                $grid['maxTotal'] = $rules['max'];
            }
        }
        $grid['currency'] = isset($_SESSION['currency']) ? (string) $_SESSION['currency'] : (string) DEFAULT_CURRENCY;
        $images = $this->imagesOf($grid, $options['combinations']);
        if ($images) {
            $grid['images'] = $images;
        }

        return array(
            'status' => 'ok',
            'grid' => $grid,
            'name' => self::plain($product['products_name'], 500),
            'prices' => $shown ? 'store' : null,
            'noPrice' => zen_is_logged_in() || self::visitorPrices() ? 'quote' : 'sign_in',
            'cart' => $canBuy,
            'money' => $shown ? self::moneySample() : '',
            'text' => self::text(),
        );
    }

    /**
     * The typed boxes priced and checked. Adds nothing anywhere. The store's own prices and
     * rules still answer while TackQuote is away.
     *
     * @param array $product
     * @param array $lines combination id => units
     *
     * @return array|null null when the product no longer has a grid
     */
    public function evaluate($product, $lines)
    {
        $inCart = $this->cartUnits((int) $product['products_id']);
        $out = array('lines' => array(), 'problems' => array(), 'notes' => array(), 'cart' => self::cartAnswer($inCart));
        if (!$lines) {
            return $out;
        }
        if (count($lines) > self::MAX_LINES) {
            foreach ($lines as $id => $quantity) {
                $out['lines'][] = array('id' => $id, 'quantity' => $quantity);
            }
            $out['problems'][] = array(
                'id' => null,
                'code' => 'TOO_MANY_LINES',
                'message' => strtr(self::say('grid_too_many_lines'), array('{count}' => (string) self::MAX_LINES)),
                'blocks' => 'all',
            );

            return $out;
        }
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }

        $layout = $this->layout($product, $options, false);
        if (isset($layout['status']) && $layout['status'] === 'none') {
            return null;
        }
        $problems = isset($layout['grid']) && is_array($layout['grid']) ? $this->rulesBroken($layout['grid'], $lines) : array();

        $shown = $this->pricesShown($product);
        $prices = $shown ? $this->pricesOf($product, $lines, $options['combinations'], $inCart) : array();
        $total = 0.0;
        $unpriced = 0;
        foreach ($lines as $id => $quantity) {
            $line = array('id' => $id, 'quantity' => $quantity);
            if (isset($prices[$id])) {
                $line['unitPrice'] = $this->shownPrice($product, $prices[$id], 1);
                $line['lineTotal'] = $this->shownPrice($product, $prices[$id], $quantity);
                $total += $line['lineTotal'];
            } else {
                $unpriced++;
            }
            $out['lines'][] = $line;
        }
        foreach ($this->storeProblems($product, $lines, $options['combinations'], $inCart) as $problem) {
            if (!self::alreadySaid($problem, $problems)) {
                $problems[] = $problem;
            }
        }
        $out['problems'] = $problems;
        if ($shown) {
            $out['unpriced'] = $unpriced;
            if ($unpriced === 0) {
                $out['total'] = $total;
            }
        }

        return $out;
    }

    /**
     * Put the lines in the store's cart. What the store would cut down or refuse at checkout
     * is refused here instead, with the reason, before it goes in.
     *
     * add_cart() SETS the quantity of a row it already has, so the row's own units are added
     * first, as actionAddProduct() does. The options go in the order of the product page,
     * because the row's id is a hash of them in that order.
     *
     * @param array $product
     * @param array $lines combination id => units
     *
     * @return array
     */
    public function add($product, $lines)
    {
        $options = $this->optionsOf($product);
        $combinations = $options === null ? array() : $options['combinations'];
        $productId = (int) $product['products_id'];
        $problems = array();
        $all = null;
        foreach ($this->storeProblems($product, $lines, $combinations, $this->cartUnits($productId)) as $problem) {
            if ($problem['id'] === null) {
                $all = $all === null ? $problem : $all;
            } else {
                $problems[$problem['id']] = $problem;
            }
        }
        $out = array('added' => array(), 'refused' => array(), 'reasons' => array());
        $cart = $_SESSION['cart'];
        foreach ($lines as $id => $quantity) {
            $problem = isset($problems[$id]) ? $problems[$id] : $all;
            if ($problem === null) {
                $option = $combinations[$id]['option'];
                $rowId = zen_get_uprid($productId, $option);
                $before = (float) $cart->get_quantity($rowId);
                $cart->add_cart($productId, $before + $quantity, $option);
                if ((float) $cart->get_quantity($rowId) >= $before + $quantity) {
                    $out['added'][] = $id;
                    continue;
                }
                // An add-on, or stock sold a moment ago: put the row back as it was.
                if ($before > 0) {
                    $cart->add_cart($productId, $before, $option);
                } else {
                    $cart->remove($rowId);
                }
                $problem = $this->problem($id, 'STORE_REFUSED');
            }
            $out['refused'][] = $id;
            $out['reasons'][$id] = self::reason($problem);
        }
        $out['reasons'] = (object) $out['reasons'];
        $out['cart'] = self::cartAnswer($this->cartUnits($productId));

        return $out;
    }

    /**
     * Lines for one TackQuote quote request: the product's model, its name with the chosen
     * options, and the store's own price without tax at the quantity this request reaches,
     * in the store's default currency (as the single product request sends).
     *
     * No `externalProductId`: TackQuote would take the line for the product itself and
     * write this line's name and price over the synced one. `storeProductId` and
     * `storeOption` name it for the order of the quote, and only when TackQuote lists the
     * capability: an older one refuses a field it does not know, and the request with it.
     *
     * @param array $product
     * @param array $lines combination id => units
     *
     * @return array|null null when a line is not one of this product's combinations
     */
    public function quoteLines($product, $lines)
    {
        $options = $this->optionsOf($product);
        if ($options === null || !$lines || count($lines) > self::MAX_LINES || array_diff_key($lines, $options['combinations'])) {
            return null;
        }
        $prices = $this->pricesOf($product, $lines, $options['combinations'], array());
        $support = $this->support(false);
        $out = array();
        foreach ($lines as $id => $quantity) {
            $out[] = array(
                'sku' => self::plain($product['products_model'], 128),
                'name' => self::plain($product['products_name'] . ' (' . $options['combinations'][$id]['name'] . ')', 500),
                'quantity' => $quantity,
                'unitPrice' => round($prices[$id], 4),
            ) + ($support['store_ids']
                ? array('storeProductId' => (string) (int) $product['products_id'], 'storeOption' => (string) $id)
                : array());
        }

        return $out;
    }

    /**
     * The lines of the options chosen on the product page, for the product's own button: the
     * price the cart would charge for them at this quantity, and the options in the name, as
     * quoteLines() writes them. A one-time charge is no part of a unit's price, so it is a
     * line of its own.
     *
     * Every kind of option can be quoted here. Of a file only its name is sent.
     *
     * @param array $product
     * @param mixed $posted  the product form's `id` fields, as Zen Cart's own cart takes them
     * @param int   $quantity
     * @param string $onceWords what a one-time charge is called
     *
     * @return array|string|null null when there is nothing to choose or nothing was chosen, or
     *                           the names of the options that still need an answer
     */
    public function chosenLines($product, $posted, $quantity, $onceWords = 'One-time charge')
    {
        $posted = is_array($posted) ? $posted : array();
        $prefix = defined('TEXT_PREFIX') ? TEXT_PREFIX : 'txt_';
        $words = array();
        $missing = array();
        $single = true;
        $choice = TackChosenOptions::NOTHING;
        $contents = array('qty' => (float) $quantity, 'attributes' => array());
        foreach ($this->optionRows($product) as $option) {
            $id = (int) $option['products_options_id'];
            $type = (int) $option['products_options_type'];
            $name = self::plain($option['products_options_name'], 255);
            if ($type === (int) PRODUCTS_OPTIONS_TYPE_READONLY) {
                continue;
            }
            $rows = $this->valueRows($product, $id);
            if ($type === (int) PRODUCTS_OPTIONS_TYPE_TEXT || $type === (int) PRODUCTS_OPTIONS_TYPE_FILE) {
                $text = isset($posted[$prefix . $id]) && is_scalar($posted[$prefix . $id]) ? trim((string) $posted[$prefix . $id]) : '';
                if ($text !== '') {
                    $single = false;
                    $contents['attributes'][$id] = (int) $rows->fields['options_values_id'];
                    $contents['attributes_values'][$id] = $text;
                    $choice[$type === (int) PRODUCTS_OPTIONS_TYPE_FILE ? 'files' : 'texts'][$id] = $text;
                    $words[] = $name . ': ' . self::cut($text, 200);
                } elseif ((int) $rows->fields['attributes_required'] === 1) {
                    $missing[] = $name;
                }
                continue;
            }
            $many = $type === (int) PRODUCTS_OPTIONS_TYPE_CHECKBOX;
            $chosen = isset($posted[$id]) ? $posted[$id] : array();
            if (is_array($chosen) !== $many && $chosen !== array()) {
                $chosen = $many ? array($chosen) : array();
            }
            $chosen = array_map('intval', array_filter((array) $chosen, 'is_scalar'));
            $known = array();
            foreach ($rows as $row) {
                // "Please choose" is a value too, one the store does not let be ordered.
                if ((int) $row['attributes_display_only'] !== 1 && in_array((int) $row['options_values_id'], $chosen, true)) {
                    $known[(int) $row['options_values_id']] = self::plain($row['products_options_values_name'], 255);
                }
            }
            if (count($known) !== count(array_unique($chosen)) || (!$many && !$known)) {
                $missing[] = $name;
                continue;
            }
            $single = $single && !($many && $known);
            if ($known) {
                $choice['values'][$id] = array_keys($known);
            }
            foreach ($known as $valueId => $text) {
                $contents['attributes'][$many ? $id . '_chk' . $valueId : $id] = $valueId;
                $words[] = $name . ': ' . $text;
            }
        }
        if ($missing) {
            return implode(', ', $missing);
        }
        if (!$words) {
            return null;
        }
        $row = $this->pricedRows(array(zen_get_uprid((int) $product['products_id'], $contents['attributes']) => $contents));
        $name = self::plain($product['products_name'], 255) . ' (' . implode(', ', $words) . ')';
        $lines = array(array(
            'sku' => self::plain($product['products_model'], 128),
            'name' => self::cut($name, 500),
            'quantity' => $quantity,
            'unitPrice' => round((float) $row[0]['final_price'], 4),
        ) + $this->storeIds($product, $single ? self::idOf($contents['attributes']) : '', $choice));
        $once = isset($row[0]['onetime_charges']) ? round((float) $row[0]['onetime_charges'], 4) : 0;
        if ($once > 0) {
            $lines[] = array(
                'name' => self::cut($onceWords . ': ' . $name, 500),
                'quantity' => 1,
                'unitPrice' => $once,
            );
        }

        return $lines;
    }

    /**
     * The product and the chosen options as this store's own ids, for the order of the quote.
     * Select and radio choices are named themselves; any other choice, and none, is kept in
     * the store and named by its row.
     *
     * @param array  $product
     * @param string $option  a combination id, or '' for another choice
     * @param array  $choice  as TackChosenOptions keeps it
     *
     * @return array
     */
    private function storeIds($product, $option, $choice)
    {
        $support = $this->support(false);
        if (!$support['store_ids']) {
            return array();
        }
        $productId = (int) $product['products_id'];
        if (preg_match(self::ID, $option) !== 1) {
            $keeper = $this->keeper();
            $option = $keeper->keep($productId, $choice);
        }

        return array('storeProductId' => (string) $productId) + ($option !== '' ? array('storeOption' => $option) : array());
    }

    /** @return TackChosenOptions */
    protected function keeper()
    {
        return new TackChosenOptions();
    }

    /**
     * For the line of the product itself: that it has options and none was chosen. Without this
     * its order would ask the seller. Nothing for a product without options.
     *
     * @param array $product
     *
     * @return array
     */
    public function nothingChosen($product)
    {
        foreach ($this->optionRows($product) as $option) {
            if ((int) $option['products_options_type'] !== (int) PRODUCTS_OPTIONS_TYPE_READONLY) {
                return $this->storeIds($product, '', TackChosenOptions::NOTHING);
            }
        }

        return array();
    }

    /**
     * Send a quote request with quoteLines(). A TackQuote that no longer takes the store ids (an
     * older release put back within the hour support() is kept) answers 400 for the whole request
     * and names them: nothing was created, so it is sent once more without them, and they stay out
     * until the next ping. A 400 about anything else is the shopper's to fix, and changes nothing.
     *
     * @param TackApiClient $client
     * @param array         $payload
     *
     * @return array|string as TackApiClient::createQuoteRequest()
     */
    public function sendQuote($client, $payload)
    {
        $result = $client->createQuoteRequest($payload);
        $known = array();
        foreach ($payload['lineItems'] as $line) {
            unset($line['storeProductId'], $line['storeOption']);
            $known[] = $line;
        }
        $status = is_array($client->lastFailure) ? (int) $client->lastFailure['status'] : 0;
        if (!is_string($result) || $status !== 400 || $known === $payload['lineItems']
            || preg_match('/\bstore(?:ProductId|Option)\b/', $result) !== 1) {
            return $result;
        }
        $kept = $this->kept();
        if (is_array($kept)) {
            $this->keep(array('store_ids' => false) + $kept);
        }

        return $client->createQuoteRequest(array('lineItems' => $known) + $payload);
    }

    /**
     * The posted `[{id, quantity}]` JSON as combination id => units. One line more than
     * allowed is kept, so the shopper can be told instead of losing some without a word.
     *
     * @param mixed $json
     *
     * @return array
     */
    public static function parseLines($json)
    {
        $rows = is_string($json) && strlen($json) <= 131072 ? json_decode($json, true) : null;
        $lines = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            $id = is_array($row) && isset($row['id']) ? $row['id'] : null;
            $quantity = is_array($row) && isset($row['quantity']) && is_numeric($row['quantity']) ? (int) $row['quantity'] : 0;
            if (!is_string($id) || strlen($id) > 191 || !preg_match(self::ID, $id) || $quantity < 1) {
                continue;
            }
            $lines[$id] = min(self::MAX_QUANTITY, (isset($lines[$id]) ? $lines[$id] : 0) + $quantity);
            if (count($lines) > self::MAX_LINES) {
                break;
            }
        }

        return $lines;
    }

    // TackQuote

    /**
     * The laid out grid with the seller's quantity rules, kept in the store's cache folder
     * for each product and language. It holds no price, stock or person. An old one stays in
     * use while TackQuote is away or was asked often enough just now. A folder that cannot be
     * written means no grid: TackQuote would be asked on every page.
     *
     * @param array $product
     * @param array $options
     * @param bool  $mayAsk false: only what is kept, TackQuote is never asked
     *
     * @return array|null null when there is nothing to go by
     */
    protected function layout($product, $options, $mayAsk = true)
    {
        $folder = defined('DIR_FS_SQL_CACHE') && is_dir(DIR_FS_SQL_CACHE) ? rtrim(DIR_FS_SQL_CACHE, '/') : '';
        $file = $folder . '/tack_grid_' . (int) $product['products_id'] . '_' . (int) $_SESSION['languages_id'] . '.json';
        $asked = sha1((string) json_encode(array($options['options'], $options['variants'], $this->account)));
        $kept = $folder !== '' && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $kept = is_array($kept) && isset($kept['asked'], $kept['until']) && $kept['asked'] === $asked ? $kept : null;
        $old = isset($kept['answer']) && is_array($kept['answer']) ? $kept['answer'] : null;
        if (!$mayAsk || ($kept !== null && (int) $kept['until'] > time())
            || !self::countAsk($folder === '' ? '' : $folder . '/tack_grid_asked_' . substr(sha1($this->account), 0, 16) . '.json')) {
            return $old;
        }
        $answer = $this->client->optionGrid(array('options' => $options['options'], 'variants' => $options['variants']), self::TIMEOUT);
        $failed = !is_array($answer);
        if ($failed) {
            $answer = $old;
        }
        @file_put_contents($file, json_encode(array(
            'asked' => $asked,
            'until' => time() + ($failed ? self::TTL_FAILED : self::TTL_LAYOUT),
            'answer' => $answer,
        )), LOCK_EX);

        return $answer;
    }

    /**
     * Count one more question to TackQuote, or refuse it: a robot walking through every
     * product must not flood it. Locked, so that many requests at once
     * are still counted one by one. Nowhere to count means not asking.
     *
     * @param string $file
     *
     * @return bool
     */
    protected static function countAsk($file)
    {
        $handle = $file === '' ? false : @fopen($file, 'c+');
        if (!$handle) {
            return false;
        }
        flock($handle, LOCK_EX);
        $kept = json_decode((string) stream_get_contents($handle), true);
        if (!is_array($kept) || !isset($kept['until'], $kept['asked']) || (int) $kept['until'] <= time()) {
            $kept = array('until' => time() + self::ASKS_SECONDS, 'asked' => 0);
        }
        $may = (int) $kept['asked'] < self::ASKS;
        if ($may) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(array('until' => $kept['until'], 'asked' => $kept['asked'] + 1)));
        }
        fclose($handle);

        return $may;
    }

    /**
     * The seller's rules the typed units break, read from the kept layout. A box's `min` is
     * already a multiple of its `step`, which joins the pack size and the order multiple.
     * What the cart holds is not counted, as in TackQuote.
     *
     * @param array $grid
     * @param array $lines combination id => units
     *
     * @return array
     */
    protected function rulesBroken($grid, $lines)
    {
        $problems = array();
        $total = 0;
        foreach (isset($grid['cells']) && is_array($grid['cells']) ? $grid['cells'] : array() as $cell) {
            $id = isset($cell['id']) ? (string) $cell['id'] : '';
            if (!isset($lines[$id])) {
                continue;
            }
            $quantity = (int) $lines[$id];
            $total += $quantity;
            $step = max(1, isset($cell['step']) ? (int) $cell['step'] : 1);
            $min = max(1, isset($cell['min']) ? (int) $cell['min'] : 1);
            $max = isset($cell['max']) && is_numeric($cell['max']) ? (int) floor($cell['max']) : null;
            if ($quantity % $step !== 0) {
                $broken = array('ORDER_MULTIPLE', $step);
            } elseif ($quantity < $min) {
                $broken = array('MIN_ORDER_QTY', $min);
            } elseif ($max !== null && $quantity > $max) {
                $broken = array('MAX_ORDER_QTY', $max);
            } else {
                continue;
            }
            $use = max($min, (int) ceil($quantity / $step) * $step);
            if ($max !== null && $use > $max) {
                $use = (int) floor($max / $step) * $step;
            }
            $problems[] = $this->problem($id, $broken[0], 'all', array('limit' => $broken[1]) + ($use >= $min ? array('use' => $use) : array()));
        }
        foreach (array('minTotal' => 'MIN_PARENT_QTY', 'maxTotal' => 'MAX_PARENT_QTY') as $key => $code) {
            $limit = isset($grid[$key]) && is_numeric($grid[$key]) ? $grid[$key] + 0 : null;
            if ($total > 0 && $limit !== null && ($key === 'minTotal' ? $total < $limit : $total > $limit)) {
                $problems[] = $this->problem(null, $code, 'all', array('limit' => $limit, 'actual' => $total));
            }
        }

        return $problems;
    }



    // What the store knows

    /**
     * The product's options and every combination of them, in the order of the product page
     * (includes/modules/attributes.php), or null when they cannot be one grid.
     *
     * Only dropdown and radio options: each is one choice from a list. A text, file,
     * checkbox or read-only option keeps the product's own form, because a box in a grid has
     * nowhere to put it. So does a one-time charge, which the grid could not show, and a
     * product sold in parts of a unit, because the boxes take whole numbers.
     *
     * Zen Cart has no SKU for a combination, so none is sent.
     *
     * @param array $product
     *
     * @return array|null array(options, variants, combinations, qtyPrices)
     */
    protected function optionsOf($product)
    {
        $units = (float) $product['products_quantity_order_units'];
        if ($units !== floor($units)) {
            return null;
        }
        $rows = $this->optionRows($product);
        $axes = array();
        foreach ($rows as $row) {
            if (!in_array((int) $row['products_options_type'], array((int) PRODUCTS_OPTIONS_TYPE_SELECT, (int) PRODUCTS_OPTIONS_TYPE_RADIO), true)) {
                return null;
            }
            $axes[] = array('id' => (int) $row['products_options_id'], 'name' => self::plain($row['products_options_name'], 255), 'values' => array());
        }

        $qtyPrices = false;
        $count = 1;
        foreach ($axes as $i => $axis) {
            $rows = $this->valueRows($product, $axis['id']);
            foreach ($rows as $row) {
                if ((int) $row['attributes_display_only'] === 1) {
                    continue; // "Please choose": the store does not let it be ordered.
                }
                if ((float) $row['attributes_price_onetime'] != 0 || (float) $row['attributes_price_factor_onetime'] != 0
                    || (string) $row['attributes_qty_prices_onetime'] !== '') {
                    return null;
                }
                $qtyPrices = $qtyPrices || (string) $row['attributes_qty_prices'] !== '';
                $axes[$i]['values'][] = array(
                    'id' => (int) $row['options_values_id'],
                    'text' => self::plain($row['products_options_values_name'], 255),
                    'image' => (string) $row['attributes_image'],
                );
            }
            $names = array_column($axes[$i]['values'], 'text');
            // Two values that read the same would be one box for two combinations.
            if (!$names || in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                return null;
            }
            $count *= count($names);
        }
        $names = array_column($axes, 'name');
        if (!$axes || count($axes) > self::MAX_OPTIONS || in_array('', $names, true) || count(array_unique($names)) !== count($names)
            || $count < self::MIN_VARIANTS || $count > self::MAX_VARIANTS) {
            return null;
        }

        $chosen = array(array());
        foreach ($axes as $axis) {
            $next = array();
            foreach ($chosen as $before) {
                foreach ($axis['values'] as $value) {
                    $next[] = array_merge($before, array($value));
                }
            }
            $chosen = $next;
        }
        $variants = array();
        $combinations = array();
        foreach ($chosen as $values) {
            $option = array();
            $words = array();
            $image = '';
            foreach ($values as $i => $value) {
                $option[$axes[$i]['id']] = (string) $value['id'];
                $words[] = $axes[$i]['name'] . ': ' . $value['text'];
                $image = $image === '' ? $value['image'] : $image;
            }
            $id = self::idOf($option);
            $name = self::plain(implode(', ', $words), 500);
            $combinations[$id] = array('option' => $option, 'name' => $name, 'image' => $image);
            $variants[] = array('id' => $id, 'name' => $name, 'values' => array_column($values, 'text'));
        }
        $sent = array();
        foreach ($axes as $axis) {
            $sent[] = array('name' => $axis['name'], 'values' => array_column($axis['values'], 'text'));
        }

        return array('options' => $sent, 'variants' => $variants, 'combinations' => $combinations, 'qtyPrices' => $qtyPrices);
    }

    /** The product's options, in the order of the product page. */
    protected function optionRows($product)
    {
        global $db;

        return $db->Execute(
            "SELECT DISTINCT popt.products_options_id, popt.products_options_name, popt.products_options_sort_order, popt.products_options_type
             FROM " . TABLE_PRODUCTS_OPTIONS . " popt
             LEFT JOIN " . TABLE_PRODUCTS_ATTRIBUTES . " patrib ON (patrib.options_id = popt.products_options_id)
             WHERE patrib.products_id = " . (int) $product['products_id'] . "
             AND popt.language_id = " . (int) $_SESSION['languages_id'] .
            (PRODUCTS_OPTIONS_SORT_ORDER == '0'
                ? " ORDER BY LPAD(popt.products_options_sort_order,11,'0'), popt.products_options_name"
                : " ORDER BY popt.products_options_name")
        );
    }

    /** The values of one option, in the order of the product page. */
    protected function valueRows($product, $optionId)
    {
        global $db;

        return $db->Execute(
            "SELECT pov.products_options_values_id, pov.products_options_values_name, pa.*
             FROM " . TABLE_PRODUCTS_ATTRIBUTES . " pa
             LEFT JOIN " . TABLE_PRODUCTS_OPTIONS_VALUES . " pov ON (pa.options_values_id = pov.products_options_values_id AND pov.language_id = " . (int) $_SESSION['languages_id'] . ")
             WHERE pa.products_id = " . (int) $product['products_id'] . "
             AND pa.options_id = " . (int) $optionId .
            (PRODUCTS_OPTIONS_SORT_BY_PRICE == '1'
                ? " ORDER BY LPAD(pa.products_options_sort_order,11,'0'), pov.products_options_values_name"
                : " ORDER BY LPAD(pa.products_options_sort_order,11,'0'), pa.options_values_price")
        );
    }

    /** @param array $option option id => value id */
    protected static function idOf($option)
    {
        ksort($option);
        $pairs = array();
        foreach ($option as $optionId => $valueId) {
            $pairs[] = (int) $optionId . ':' . (int) $valueId;
        }

        return implode(',', $pairs);
    }

    /**
     * One unit of each line without tax, in the store's default currency, as the store's cart
     * will charge it once these lines are in: it counts what the cart already holds, for each
     * option alone or for the product together, as the product's own setting says.
     *
     * @param array $product
     * @param array $lines        combination id => units
     * @param array $combinations
     * @param array $inCart       combination id => units already in the cart
     *
     * @return array combination id => price
     */
    protected function pricesOf($product, $lines, $combinations, $inCart)
    {
        $contents = array();
        $ids = array();
        foreach ($lines + $inCart as $id => $quantity) {
            if (!isset($combinations[$id])) {
                continue; // Gone since: the cart drops it at checkout.
            }
            $rowId = zen_get_uprid((int) $product['products_id'], $combinations[$id]['option']);
            $contents[$rowId] = array(
                'qty' => (float) ((isset($lines[$id]) ? $lines[$id] : 0) + (isset($inCart[$id]) ? $inCart[$id] : 0)),
                'attributes' => $combinations[$id]['option'],
            );
            $ids[$rowId] = $id;
        }
        $prices = array();
        foreach ($this->pricedRows($contents) as $row) {
            if (isset($ids[$row['id']], $lines[$ids[$row['id']]])) {
                $prices[$ids[$row['id']]] = (float) $row['final_price'];
            }
        }

        return $prices;
    }

    /**
     * get_products() of a copy of the shopper's cart that holds only these rows. The price
     * functions read `$_SESSION['cart']` themselves, so the copy stands there while they
     * run; the shopper's own cart and its messages are always put back.
     *
     * get_products(false) reads only. It would drop a row whose product is gone, from the
     * saved basket too, which is why product() has always found the product first.
     *
     * @param array $contents
     *
     * @return array
     */
    protected function pricedRows($contents)
    {
        $kept = array();
        foreach (array('cart', 'valid_to_checkout', 'cart_errors') as $name) {
            if (isset($_SESSION[$name])) {
                $kept[$name] = $_SESSION[$name];
            }
        }
        $copy = clone $_SESSION['cart'];
        $copy->contents = $contents;
        $_SESSION['cart'] = $copy;
        if (!isset($_SESSION['cart_errors'])) {
            $_SESSION['cart_errors'] = '';
        }
        try {
            $rows = $contents ? $copy->get_products(false) : array();
        } finally {
            unset($_SESSION['valid_to_checkout'], $_SESSION['cart_errors']);
            foreach ($kept as $name => $value) {
                $_SESSION[$name] = $value;
            }
        }

        return is_array($rows) ? $rows : array();
    }

    /**
     * A price as the store's cart page shows it (shopping_cart/header_php.php): with tax
     * where the store shows tax, in the shopper's currency. Before 2.x that page rounds one
     * unit first and multiplies after.
     */
    protected function shownPrice($product, $price, $quantity)
    {
        global $currencies;
        $each = zen_add_tax($price, zen_get_tax_rate($product['products_tax_class_id']));
        if (defined('PROJECT_VERSION_MAJOR') && (int) PROJECT_VERSION_MAJOR < 2) {
            $each = zen_round($each, $currencies->get_decimal_places($_SESSION['currency']));
        }

        return (float) $currencies->rateAdjusted($each * $quantity);
    }

    /** One amount as this store writes money, or '' where the store writes none. */
    protected static function moneySample()
    {
        global $currencies;

        return (string) $currencies->format(1234.56, false);
    }

    /**
     * Do quantity discounts count every option together or each on its own? Null when there
     * is nothing to count. The product's setting is `products_mixed_discount_quantity`; a
     * product priced by its options has no product discount (get_products()), and an option's
     * own quantity prices are always read for one row.
     *
     * @return string|null
     */
    protected function breaksOf($product, $options)
    {
        global $db;
        if ((string) $product['products_discount_type'] !== '0' && (int) $product['products_priced_by_attribute'] !== 1) {
            $row = $db->Execute(
                "SELECT discount_qty FROM " . TABLE_PRODUCTS_DISCOUNT_QUANTITY
                . " WHERE products_id = " . (int) $product['products_id'] . " AND discount_qty > 1 LIMIT 1"
            );
            if (!$row->EOF) {
                return (int) $product['products_mixed_discount_quantity'] === 1 ? 'together' : 'each';
            }
        }

        return $options['qtyPrices'] ? 'each' : null;
    }

    /**
     * May this visitor see prices in the grid? Never where the store's own page hides them
     * (zen_get_products_display_price(), zen_check_show_prices(), a call for price product,
     * and prices off during maintenance, when the store writes no money at all).
     */
    protected function pricesShown($product)
    {
        $signedIn = zen_is_logged_in();
        if ((int) $product['product_is_call'] === 1
            || (string) CUSTOMERS_APPROVAL === '3'
            || (in_array((string) CUSTOMERS_APPROVAL, array('1', '2'), true) && !$signedIn)
            || (isset($_SESSION['customers_authorization']) && (int) $_SESSION['customers_authorization'] === 2)
            || !zen_check_show_prices()
            || self::moneySample() === '') {
            return false;
        }

        return $signedIn || self::visitorPrices();
    }

    /** The seller's switch for visitors who are not signed in. On unless turned off. */
    protected static function visitorPrices()
    {
        return !defined('TACK_GRID_VISITOR_PRICES') || TACK_GRID_VISITOR_PRICES !== 'false';
    }

    /**
     * May this visitor put the product in the cart at all? The store's own buy button knows:
     * it comes back unchanged only when they may (showcase, sign-in to buy, an account that
     * waits for approval, call for price, no cart for this product type).
     */
    protected function canBuy($product)
    {
        return zen_get_buy_now_button((int) $product['products_id'], 'tackquote-buy') === 'tackquote-buy';
    }

    /** Does checkout refuse what is not in stock? */
    protected static function stockLimits()
    {
        return (string) STOCK_ALLOW_CHECKOUT === 'false';
    }

    /**
     * Units in stock. Zen Cart keeps stock for the product; an add-on that keeps it for each
     * option answers zen_get_products_stock() for the row's own id.
     *
     * @param array      $product
     * @param array|null $combination null for the product as a whole
     *
     * @return int
     */
    protected function stockOf($product, $combination)
    {
        $productId = (int) $product['products_id'];

        return (int) floor((float) zen_get_products_stock(
            $combination === null ? $productId : zen_get_uprid($productId, $combination['option'])
        ));
    }

    /** Does the product page tell shoppers how many are left? */
    protected static function tellsStock($product)
    {
        return (string) zen_get_show_product_switch((int) $product['products_id'], 'quantity') === '1';
    }

    /** What the page may say about stock. */
    protected function stockShown($product, $combination)
    {
        $stock = $this->stockOf($product, $combination);
        if ($stock <= 0) {
            return array('stock' => self::stockLimits() ? 'sold_out' : 'backorder');
        }

        return self::tellsStock($product) ? array('left' => $stock) : array();
    }

    /** The product's own smallest, largest (0 = none) and step. */
    protected function rulesOf($product)
    {
        return array(
            'min' => (int) ceil((float) $product['products_quantity_order_min']),
            'max' => (int) floor((float) $product['products_quantity_order_max']),
            'step' => max(1, (int) $product['products_quantity_order_units']),
        );
    }

    /**
     * What the store's cart or checkout would refuse or cut down for this product
     * (get_products(true) and actionAddProduct()). None of it stops a quote request, except
     * an option that is gone.
     *
     * `products_quantity_mixed` says whether smallest, largest and step are judged on all
     * options together (those are about the whole grid, `id` null) or on each.
     *
     * @param array $product
     * @param array $lines
     * @param array $combinations
     * @param array $inCart
     *
     * @return array
     */
    protected function storeProblems($product, $lines, $combinations, $inCart)
    {
        $limited = self::stockLimits();
        $tells = self::tellsStock($product);
        $canBuy = $this->canBuy($product);
        $together = (int) $product['products_quantity_mixed'] === 1;
        $rules = $this->rulesOf($product);
        $problems = array();
        foreach ($lines as $id => $quantity) {
            if (!isset($combinations[$id])) {
                $problems[] = $this->problem($id, 'NOT_AVAILABLE', 'all');
                continue;
            }
            $stock = $limited ? $this->stockOf($product, $combinations[$id]) : 0;
            $held = isset($inCart[$id]) ? $inCart[$id] : 0;
            if ($limited && $stock <= 0) {
                $problems[] = $this->problem($id, 'SOLD_OUT');
            } elseif (!$canBuy) {
                $problems[] = $this->problem($id, 'CART_NOT_AVAILABLE');
            } elseif ($limited && $held + $quantity > $stock) {
                $fits = $stock - $held;
                $problems[] = $this->problem($id, 'INSUFFICIENT_STOCK', 'cart', $tells && $fits > 0 ? array('limit' => $fits, 'use' => $fits) : array());
            } elseif (!$together) {
                $problem = $this->ruleProblem($id, $quantity, $held, $rules);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }
        if (!$canBuy || !$combinations || $problems) {
            return $problems;
        }
        $held = array_sum($inCart);
        $all = array_sum($lines) + $held;
        $stock = $limited ? $this->stockOf($product, null) : 0;
        if ($limited && $all > $stock) {
            $fits = $stock - $held;
            $problems[] = $this->problem(null, 'INSUFFICIENT_STOCK', 'cart', $tells && $fits > 0 ? array('limit' => $fits) : array());
        }
        if (!$together) {
            return $problems;
        }
        if ($all < $rules['min']) {
            $problems[] = $this->problem(null, 'MIN_PARENT_QTY', 'cart', array('limit' => $rules['min'], 'actual' => $all));
        } elseif ($rules['max'] > 0 && $all > $rules['max']) {
            $problems[] = $this->problem(null, 'MAX_PARENT_QTY', 'cart', array('limit' => $rules['max'], 'actual' => $all));
        } elseif ($all % $rules['step'] !== 0) {
            $problems[] = $this->problem(null, 'ORDER_MULTIPLE', 'cart', array('limit' => $rules['step']));
        }

        return $problems;
    }

    /**
     * Smallest, largest and step for one option on its own, counting what the cart holds.
     * `use` is the nearest quantity the store takes.
     *
     * @return array|null
     */
    protected function ruleProblem($id, $quantity, $held, $rules)
    {
        $all = $held + $quantity;
        $step = $rules['step'];
        $most = $rules['max'] > 0 ? (int) floor($rules['max'] / $step) * $step - $held : PHP_INT_MAX;
        if ($rules['max'] > 0 && $all > $rules['max']) {
            return $most > 0
                ? $this->problem($id, 'MAX_ORDER_QTY', 'cart', array('limit' => $rules['max'] - $held, 'use' => $most))
                : $this->problem($id, 'STORE_REFUSED');
        }
        $next = (int) ceil(max($all, $rules['min']) / $step) * $step - $held;
        $use = $next <= $most ? array('use' => $next) : array();
        if ($all < $rules['min']) {
            return $this->problem($id, 'MIN_ORDER_QTY', 'cart', array('limit' => $rules['min'] - $held) + $use);
        }

        return $all % $step === 0 ? null : $this->problem($id, 'ORDER_MULTIPLE', 'cart', array('limit' => $step) + $use);
    }

    /**
     * One problem in the shape the grid reads; the grid has its own sentence for each code.
     *
     * @param string|null $id
     * @param string      $code
     * @param string      $blocks 'cart', or 'all' when it cannot be quoted either
     * @param array       $more   `limit`, `use`, `actual`
     *
     * @return array
     */
    protected function problem($id, $code, $blocks = 'cart', $more = array())
    {
        return array('id' => $id, 'code' => $code, 'message' => self::say('grid_problem_store_refused'), 'blocks' => $blocks) + $more;
    }

    /** One sentence for a box, and one of a kind for the whole grid: the seller's first. */
    protected static function alreadySaid($problem, $problems)
    {
        foreach ($problems as $theirs) {
            $id = isset($theirs['id']) ? $theirs['id'] : null;
            if ($id === $problem['id'] && ($id !== null || (isset($theirs['code']) && $theirs['code'] === $problem['code']))) {
                return true;
            }
        }

        return false;
    }

    /** Why a box was not added, in one sentence. */
    protected static function reason($problem)
    {
        $keys = array(
            'NOT_AVAILABLE' => 'grid_problem_gone',
            'CART_NOT_AVAILABLE' => 'grid_problem_quote_only',
            'SOLD_OUT' => 'grid_sold_out',
            'INSUFFICIENT_STOCK' => 'grid_problem_stock',
            'MIN_ORDER_QTY' => 'grid_problem_min',
            'MAX_ORDER_QTY' => 'grid_problem_max',
            'MIN_PARENT_QTY' => 'grid_problem_min_total',
            'MAX_PARENT_QTY' => 'grid_problem_max_total',
            'ORDER_MULTIPLE' => 'grid_problem_multiple',
            'STORE_REFUSED' => 'grid_problem_store_refused',
        );

        return strtr(self::say($keys[$problem['code']]), array(
            '{limit}' => (string) (isset($problem['limit']) ? $problem['limit'] : ''),
            '{count}' => (string) (isset($problem['actual']) ? $problem['actual'] : ''),
        ));
    }

    /**
     * One small picture beside each row, when the rows have different ones (an option's own
     * image from the Attributes Controller).
     *
     * @return array empty without pictures
     */
    protected function imagesOf($grid, $combinations)
    {
        $ofRow = array();
        foreach (array_values($grid['cells']) as $i => $cell) {
            $image = $combinations[$cell['id']]['image'];
            $row = isset($cell['row']) ? (int) $cell['row'] : $i;
            if (!isset($ofRow[$row])) {
                $ofRow[$row] = $image;
            } elseif ($ofRow[$row] !== $image) {
                return array(); // The picture belongs to the other option.
            }
        }
        if (count(array_unique(array_filter($ofRow))) < 2) {
            return array();
        }
        ksort($ofRow);
        $urls = array();
        foreach ($ofRow as $image) {
            $urls[] = $image !== '' && is_file(DIR_FS_CATALOG . DIR_WS_IMAGES . $image)
                ? DIR_WS_IMAGES . implode('/', array_map('rawurlencode', explode('/', $image)))
                : null;
        }

        return $urls;
    }

    /**
     * Units of this product in the shopper's cart, by combination.
     *
     * @param int $productId
     *
     * @return array
     */
    protected function cartUnits($productId)
    {
        $units = array();
        $contents = isset($_SESSION['cart']) && is_object($_SESSION['cart']) ? $_SESSION['cart']->contents : null;
        foreach (is_array($contents) ? $contents : array() as $rowId => $row) {
            if ((int) $rowId !== $productId) {
                continue;
            }
            $id = self::idOf(isset($row['attributes']) && is_array($row['attributes']) ? $row['attributes'] : array());
            $units[$id] = (isset($units[$id]) ? $units[$id] : 0) + (int) $row['qty'];
        }

        return $units;
    }

    protected static function cartAnswer($units)
    {
        return array('units' => (object) $units, 'count' => array_sum($units));
    }

    /** At most `$max` characters of plain text. Zen Cart prints names as HTML. */
    protected static function plain($text, $max)
    {
        return self::cut(trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8')), $max);
    }

    protected static function cut($text, $max)
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    // Words

    /**
     * One sentence. A store in another language defines `TACK_` + the name in capitals
     * (`TACK_GRID_ADD_ALL`) in its own includes/languages/<language>/extra_definitions/;
     * the English below stands for every one it does not define.
     *
     * @param string $key
     *
     * @return string
     */
    protected static function say($key)
    {
        $constant = 'TACK_' . strtoupper($key);
        $words = self::words();

        return defined($constant) && (string) constant($constant) !== '' ? (string) constant($constant) : $words[$key];
    }

    /** The grid's text by the shared grid's own keys. */
    public static function text()
    {
        $text = array();
        foreach (array_keys(self::words()) as $key) {
            $text['tackquote.widget.' . $key] = self::say($key);
        }

        return $text;
    }

    /** The words in {braces} are filled in by the script, so a translation must keep them. */
    public static function words()
    {
        return array(
            'grid_add_all' => 'Add all to cart',
            'grid_added' => 'Added to your cart: {options}.',
            'grid_adding' => 'Adding',
            'grid_ask_price' => 'Request a quote to get your price.',
            'grid_backorder' => 'Back order',
            'grid_box_name' => '{option}, quantity',
            'grid_breaks_axes' => 'Price breaks count per {row} and {column}.',
            'grid_breaks_each' => 'Price breaks count for each option on its own.',
            'grid_breaks_together' => 'All options count together toward a price break.',
            'grid_cart_unsure' => 'We could not confirm your cart. Check it before you add these again.',
            'grid_clear' => 'Clear',
            'grid_cleared' => 'All quantities cleared.',
            'grid_empty' => 'No quantities yet',
            'grid_estimated' => 'Estimated total',
            'grid_find' => 'Find an option',
            'grid_intro_between' => 'Order between {min} and {max} in total, in any mix.',
            'grid_intro_max' => 'Order {max} at most in total, in any mix.',
            'grid_intro_min' => 'Order at least {min} in total, in any mix.',
            'grid_intro_quote_price' => 'Prices are quote prices for one unit.',
            'grid_intro_store_price' => 'The price of one unit is shown.',
            'grid_intro_your_price' => 'Your price is shown for one unit.',
            'grid_left' => '{count} left',
            'grid_low_stock' => 'Low stock',
            'grid_more' => 'Show more',
            'grid_more_to_check' => '{count} more to check.',
            'grid_not_accepted' => 'The store did not accept: {refused}.',
            'grid_not_made' => 'Not made',
            'grid_nothing_added' => 'Nothing was added yet. {reason}',
            'grid_options_many' => '{count} options',
            'grid_options_one' => '{count} option',
            'grid_paste_ignored' => 'Left out: {count}. These were not whole numbers, or were outside the grid.',
            'grid_pasted' => 'Quantities pasted: {count}.',
            'grid_preorder' => 'Pre-order',
            'grid_price_failed' => 'Prices could not be updated. Please try again.',
            'grid_problem_gone' => 'This option is no longer available.',
            'grid_problem_max' => 'Order {limit} at most.',
            'grid_problem_max_total' => 'Order {limit} at most in total across all options. You have {count}.',
            'grid_problem_min' => 'Order at least {limit}.',
            'grid_problem_min_total' => 'Order at least {limit} in total across all options. You have {count}.',
            'grid_problem_multiple' => 'Order in multiples of {limit}.',
            'grid_problem_only_left' => 'Only {limit} left.',
            'grid_problem_pack' => 'Sold in packs of {limit}.',
            'grid_problem_quote_only' => 'This option can be quoted, but not added to the cart.',
            'grid_problem_stock' => 'Not enough in stock for this quantity.',
            'grid_problem_store_refused' => 'The store did not accept this quantity.',
            'grid_quote' => 'Request a quote',
            'grid_quote_total' => 'Quote total',
            'grid_quoted' => 'In your quote request: {options}. It is sent when you press "Send request".',
            'grid_refused_all' => 'The store did not accept: {refused}. Nothing was added.',
            'grid_remove' => 'Remove',
            'grid_row_total' => 'Units and total',
            'grid_sign_in' => 'Sign in to see your price, or request a quote.',
            'grid_sold_out' => 'Sold out',
            'grid_still_quote' => 'You can still request a quote.',
            'grid_title' => 'Order by {row} and {column}',
            'grid_title_list' => 'Order several at once',
            'grid_total_includes' => 'including {options} to check',
            'grid_type_first' => 'Type a quantity in at least one box first.',
            'grid_undo' => 'Undo',
            'grid_units' => 'Units',
            'grid_units_many' => '{count} units',
            'grid_units_one' => '{count} unit',
            'grid_unpriced' => 'Some options have no price yet. Request a quote to get one.',
            'grid_use' => 'Use {count}',
            'grid_view_cart' => 'View cart',
            'price_on_request' => 'Price on request',
            'view_quote_cart' => 'Open the quote request',
            'grid_too_many_lines' => 'Fill in at most {count} options at a time.',
        );
    }
}

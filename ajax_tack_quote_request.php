<?php
/**
 * TackQuote for Zen Cart — storefront AJAX endpoint.
 *
 * URL (once copied into the storefront root): /ajax_tack_quote_request.php
 *
 * Zen Cart has no MVC front-controller layer (unlike PrestaShop's
 * ModuleFrontController), so — following the same pattern Zen Cart itself
 * uses for its own `ajax.php`-style endpoints — this is a plain top-level
 * PHP script that bootstraps the storefront (`includes/application_top.php`)
 * for DB access + configuration constants, then handles one POST action and
 * exits with a JSON body. It never touches the cart or checkout.
 *
 * Called by includes/templates/template_default/jscript/tack_quote_button.js
 * from includes/templates/template_default/templates/tpl_tack_quote_button.php.
 */

require('includes/application_top.php');

header('Content-Type: application/json');

/**
 * @param string $message
 * @param int    $httpCode
 */
function tack_json_error($message, $httpCode = 400)
{
    http_response_code($httpCode);
    echo json_encode(array('success' => false, 'message' => $message));
    exit;
}

/**
 * @param array $data
 */
function tack_json_success($data)
{
    echo json_encode(array_merge(array('success' => true), $data));
    exit;
}

if (empty($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    tack_json_error('Invalid request method.', 405);
}

$email = isset($_POST['email']) ? trim((string) $_POST['email']) : '';
$note = isset($_POST['note']) ? (string) $_POST['note'] : '';
$productId = isset($_POST['products_id']) ? (int) $_POST['products_id'] : 0;
$quantity = isset($_POST['quantity']) ? max(1, (int) $_POST['quantity']) : 1;

if (!$email || !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
    tack_json_error('A valid email address is required.', 400);
}

if (!$productId) {
    tack_json_error('No product to quote.', 400);
}

// Before anything is read or kept for this request.
if (function_exists('tack_quote_within_limit') && !tack_quote_within_limit()) {
    tack_json_error(defined('TACK_QUOTE_TEXT_THROTTLED') ? TACK_QUOTE_TEXT_THROTTLED : 'You have sent many quote requests in a short time. What you filled in is still here. Please wait a few minutes and send it again.', 429);
}

// Load the product being quoted using Zen Cart's own products table + query
// pattern (TABLE_PRODUCTS / TABLE_PRODUCTS_DESCRIPTION constants and the
// bootstrapped $db object are both provided by application_top.php).
$productQuery = $db->Execute(
    "SELECT p.products_model, p.products_price, pd.products_name
     FROM " . TABLE_PRODUCTS . " p
     LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
       ON pd.products_id = p.products_id AND pd.language_id = " . (int) $_SESSION['languages_id'] . "
     WHERE p.products_id = " . (int) $productId
);

if ($productQuery->EOF) {
    tack_json_error('Product not found.', 404);
}

// The size and color grid sends several options of this one product at once.
$gridItems = null;
if (isset($_POST['lines'])) {
    $grid = function_exists('tack_quote_option_grid_service') ? tack_quote_option_grid_service() : null;
    $gridProduct = $grid !== null ? $grid->product($productId) : null;
    $gridLines = $gridProduct !== null ? TackOptionGrid::parseLines($_POST['lines']) : array();
    if (count($gridLines) > 100) {
        tack_json_error('Request at most 100 options at a time.', 422);
    }
    $gridItems = $gridProduct !== null ? $grid->quoteLines($gridProduct, $gridLines) : null;
    if (!$gridItems) {
        tack_json_error('Some of these options are no longer available. Reload the page and choose again.', 422);
    }
}

// The product's own button: the options the shopper chose. Zen Cart's product price and name
// are those of the product without them.
if ($gridItems === null) {
    $chooser = function_exists('tack_quote_option_grid_service') ? tack_quote_option_grid_service() : null;
    $chooserProduct = $chooser !== null ? $chooser->product($productId) : null;
    $chosenItems = $chooserProduct !== null ? $chooser->chosenLines(
        $chooserProduct,
        isset($_POST['id']) ? $_POST['id'] : array(),
        $quantity,
        defined('TACK_QUOTE_TEXT_ONE_TIME') ? TACK_QUOTE_TEXT_ONE_TIME : 'One-time charge'
    ) : null;
    if (is_string($chosenItems)) {
        // Nothing was kept or sent: does not count.
        if (!empty($_SESSION['tack_quote_sent'])) {
            array_pop($_SESSION['tack_quote_sent']);
        }
        tack_json_error(sprintf(defined('TACK_QUOTE_TEXT_CHOOSE') ? TACK_QUOTE_TEXT_CHOOSE : 'Choose or fill in on the product page first: %s.', $chosenItems), 422);
    }
}

$apiUrl = defined('TACK_API_URL') ? TACK_API_URL : '';
$apiKey = defined('TACK_API_KEY') ? TACK_API_KEY : '';

if (!$apiUrl || !$apiKey) {
    tack_json_error('TackQuote is not configured on this store yet.', 503);
}

require_once(DIR_WS_CLASSES . 'tack_api_client.php');
require_once(DIR_WS_CLASSES . 'tack_registration_form.php');

$client = new TackApiClient($apiUrl, $apiKey);

$payload = array(
    'buyerEmail' => $email,
    'note' => $note,
    'source' => 'zencart',
    'lineItems' => $gridItems !== null ? $gridItems : (!empty($chosenItems) ? $chosenItems : array(
        array(
            'sku' => $productQuery->fields['products_model'],
            'name' => $productQuery->fields['products_name'],
            'quantity' => $quantity,
            'unitPrice' => (float) $productQuery->fields['products_price'],
            'externalProductId' => (string) $productId,
        ) + ($chooserProduct !== null ? $chooser->nothingChosen($chooserProduct) : array()),
    )),
);

// products_price is stored in the store's DEFAULT currency, not the session currency, so
// that is the currency this quote is denominated in — sending the session currency here
// would label an unconverted amount with the wrong code, which is worse than the original
// bug. Without any currency Tack fell back to a hardcoded 'USD'.
//
// `DEFAULT_CURRENCY` is the store's configured default; this repo's own Zen Cart connector
// already treats it as such (see tack-connector/index.php, tack_connector_currency()).
// Sent only when it looks like ISO 4217 alpha-3, so a misconfigured store falls back to
// the tenant's configured currency rather than receiving junk.
$currency = defined('DEFAULT_CURRENCY') ? strtoupper(trim((string) DEFAULT_CURRENCY)) : '';

if (preg_match('/^[A-Z]{3}$/', $currency)) {
    $payload['currency'] = $currency;
}

// Lane n10 G3: the seller's own questions (this form makes individual requests only).
// TackRegistrationForm::collect() reads only the keys the policy names.
if (function_exists('tack_quote_registration_policy')) {
    $tackAnswers = TackRegistrationForm::collect(
        tack_quote_registration_policy(),
        array(),
        isset($_POST['tq_custom']) ? $_POST['tq_custom'] : array(),
        false
    );
    if (isset($tackAnswers['customFields'])) {
        $payload['customFields'] = $tackAnswers['customFields'];
    }
}

$tackGrid = $gridItems !== null ? $grid : $chooser;
$result = $tackGrid !== null ? $tackGrid->sendQuote($client, $payload) : $client->createQuoteRequest($payload);

if (is_string($result)) {
    // The shopper reads the store's own words (shopperError()); what TackQuote wrote is for the
    // store's log. G5: a revoked key hides the button until a successful Test connection.
    if (TackRegistrationForm::isKeyRevoked($client->lastFailure) && function_exists('tack_quote_mark_key_revoked')) {
        tack_quote_mark_key_revoked($apiKey);
    }
    $tackStatus = is_array($client->lastFailure) ? (int) $client->lastFailure['status'] : 0;
    error_log('TackQuote: a quote request was not taken (HTTP ' . $tackStatus . '): ' . substr(preg_replace('/\s+/', ' ', $result), 0, 500));
    // A store may still have the language file of an older version.
    $tackSay = function ($name, $english) {
        return defined($name) ? constant($name) : $english;
    };
    $tackDetails = $tackSay('TACK_QUOTE_TEXT_DETAILS', 'Details the store asks for');
    tack_json_error(
        TackRegistrationForm::shopperError(
            $client->lastFailure,
            $result,
            array(
                'unavailable' => $tackSay('TACK_QUOTE_TEXT_UNAVAILABLE', 'We could not send your quote request right now. Please try again later.'),
                'email' => 'A valid email address is required.',
                'check' => $tackSay('TACK_QUOTE_TEXT_CHECK', 'Please check these details. They may be missing, too long or not valid: %s.'),
                'company_only' => $tackSay('TACK_QUOTE_TEXT_COMPANY_ONLY', 'This store sells to businesses only. Please contact the store to get a quote.'),
                'work_email' => $tackSay('TACK_QUOTE_TEXT_WORK_EMAIL', 'Please use your company email address. Personal and temporary email addresses are not accepted here.'),
                'labels' => array(
                    'note' => $tackSay('TACK_QUOTE_TEXT_NOTE', 'Note'),
                    'customFields' => $tackDetails,
                    'company' => $tackDetails,
                ),
            )
        ),
        ($tackStatus === 400 || $tackStatus === 422) ? 422 : 502
    );
}

tack_json_success(array(
    'quoteId' => isset($result['id']) ? $result['id'] : null,
    'portalUrl' => isset($result['portalUrl']) ? $result['portalUrl'] : '',
));

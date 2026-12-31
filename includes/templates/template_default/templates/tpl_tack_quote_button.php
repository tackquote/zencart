<?php
/**
 * TackQuote for Zen Cart — storefront "Request a Quote" button + modal.
 *
 * This is a template *partial*, not an auto-wired hook: Zen Cart's default
 * product_info template has no plugin hook point at the "Add to Cart" button
 * the way PrestaShop's `displayProductActions` does, so wiring this in
 * requires one manual line in your template's product_info file — see
 * README.md "Installation" step 4 for the exact line and file
 * (`tpl_product_info_display.php`) to edit. Once required, it renders on the
 * product info page for the product identified by `$_GET['products_id']`.
 *
 * Its css/ and jscript/ files are loaded from the theme this file was copied to.
 */

if (!defined('TACK_ENABLE_WIDGET') || TACK_ENABLE_WIDGET !== 'true') {
    return;
}
if (!defined('TACK_API_KEY') || TACK_API_KEY === '') {
    // Not configured yet — don't show a button that can't work.
    return;
}

if (function_exists('tack_quote_key_revoked') && tack_quote_key_revoked()) {
    // TackQuote refused this key (lane n10 G5): every request would fail, so no button
    // until Tools > TackQuote Test connection succeeds again.
    return;
}

$tackProductId = isset($_GET['products_id']) ? (int) $_GET['products_id'] : 0;
if (!$tackProductId) {
    return;
}

// Lane n10 G3: the seller's own questions for an individual request (this form has no
// company input, so company-only details are not asked). '' when TackQuote has no policy.
$tackRegistrationHtml = '';
if (function_exists('tack_quote_registration_policy')) {
    $tackPolicy = tack_quote_registration_policy();
    if (is_array($tackPolicy)) {
        $tackPolicy['requiredCompanyFields'] = array();
        $tackPolicy['customFields'] = array_values(array_filter(
            isset($tackPolicy['customFields']) && is_array($tackPolicy['customFields']) ? $tackPolicy['customFields'] : array(),
            function ($field) {
                return !is_array($field) || !isset($field['appliesTo']) || $field['appliesTo'] !== 'company';
            }
        ));
        $tackRegistrationHtml = TackRegistrationForm::html($tackPolicy);
    }
}

// The size and color grid (its own setting, off by default). Null for a product whose options
// cannot be one grid, or a TackQuote that has none: the page then stays as it was.
$tackGrid = function_exists('tack_quote_option_grid') ? tack_quote_option_grid() : null;
$tackGridProduct = $tackGrid !== null ? $tackGrid->product($tackProductId) : null;
$tackHasGrid = $tackGridProduct !== null && $tackGrid->fits($tackGridProduct);

// The styles and scripts sit beside this file in whichever theme it was copied to. A theme that
// has only this file uses the ones in template_default. The version makes browsers fetch a new
// file after an update.
$tackAsset = function ($file) {
    $here = dirname(__DIR__);
    $theme = is_file($here . '/' . $file) ? basename($here) : 'template_default';
    $path = dirname($here) . '/' . $theme . '/' . $file;
    return htmlspecialchars(
        'includes/templates/' . rawurlencode($theme) . '/' . $file . (is_file($path) ? '?v=' . filemtime($path) : ''),
        ENT_QUOTES,
        'UTF-8'
    );
};

$tackButtonLabel = defined('TACK_BUTTON_LABEL') && TACK_BUTTON_LABEL !== ''
    ? TACK_BUTTON_LABEL
    : 'Request a Quote';
?>
<link rel="stylesheet" type="text/css" href="<?php echo $tackAsset('css/tack_quote_button.css'); ?>">
<script type="text/javascript" src="<?php echo $tackAsset('jscript/tack_quote_button.js'); ?>" defer></script>
<?php if ($tackHasGrid) { ?>
<script type="text/javascript" src="<?php echo $tackAsset('jscript/tack_option_grid.js'); ?>" defer></script>
<div class="tackQuoteGrid"
     data-tack-quote-grid="<?php echo (int) $tackProductId; ?>"
     data-url="ajax_tack_quote_grid.php"
     data-script="<?php echo $tackAsset('jscript/shared/tack_option_grid.js'); ?>"
     data-cart-url="<?php echo htmlspecialchars(str_replace('&amp;', '&', zen_href_link(FILENAME_SHOPPING_CART, '', 'SSL')), ENT_QUOTES, 'UTF-8'); ?>"></div>
<?php } ?>

<div class="tackQuoteWidget" id="tackQuoteWidget">
    <button type="button"
            class="tackQuoteOpenBtn"
            id="tackQuoteOpenBtn"
            data-product-id="<?php echo (int) $tackProductId; ?>"
            data-ajax-url="ajax_tack_quote_request.php">
        <?php echo htmlspecialchars($tackButtonLabel, ENT_QUOTES, 'UTF-8'); ?>
    </button>

    <div class="tackQuoteModal" id="tackQuoteModal" style="display:none;">
        <div class="tackQuoteModalContent">
            <button type="button" class="tackQuoteClose" id="tackQuoteClose" aria-label="Close">&times;</button>
            <h4><?php echo htmlspecialchars($tackButtonLabel, ENT_QUOTES, 'UTF-8'); ?></h4>
            <div class="tackQuoteField">
                <label for="tackQuoteEmail">Email</label>
                <input type="email" id="tackQuoteEmail" required>
            </div>
            <?php // The options added from the size and color grid, filled in by tack_quote_button.js. ?>
            <ul class="tackQuoteLines" id="tackQuoteLines" style="display:none;"></ul>
            <div class="tackQuoteField">
                <label for="tackQuoteQuantity">Quantity</label>
                <input type="number" id="tackQuoteQuantity" value="1" min="1">
            </div>
            <div class="tackQuoteField">
                <label for="tackQuoteNote">Note (optional)</label>
                <textarea id="tackQuoteNote" rows="3"></textarea>
            </div>
            <?php if ($tackRegistrationHtml !== '') { ?>
            <div class="tackQuoteRegistration" id="tackQuoteRegistration">
                <?php echo $tackRegistrationHtml; // built and escaped by TackRegistrationForm::html() ?>
            </div>
            <?php } ?>
            <div class="tackQuoteError" id="tackQuoteError" style="display:none;"></div>
            <div class="tackQuoteSuccess" id="tackQuoteSuccess" style="display:none;"></div>
            <button type="button" class="tackQuoteSubmit" id="tackQuoteSubmit">Send request</button>
        </div>
    </div>
</div>

<?php
/**
 * TackQuote for Zen Cart: storefront text for the "TackQuote form" sidebox (1.4.0).
 * A guarded define(), loaded by Zen Cart from extra_definitions/.
 */
if (!defined('BOX_HEADING_TACK_QUOTE_FORM')) {
    define('BOX_HEADING_TACK_QUOTE_FORM', 'Contact us');
}
// Lane n10 G4: the one line a shopper sees for any failure except a field to fix.
if (!defined('TACK_QUOTE_TEXT_UNAVAILABLE')) {
    define('TACK_QUOTE_TEXT_UNAVAILABLE', 'We could not send your quote request right now. Please try again later or contact the store.');
}
if (!defined('TACK_QUOTE_TEXT_THROTTLED')) {
    define('TACK_QUOTE_TEXT_THROTTLED', 'You have sent many quote requests in a short time. What you filled in is still here. Please wait a few minutes and send it again.');
}
// The quote button on a product with options. %s is the names of the options still to choose.
if (!defined('TACK_QUOTE_TEXT_CHOOSE')) {
    define('TACK_QUOTE_TEXT_CHOOSE', 'Choose or fill in on the product page first: %s.');
}
// A quote line of its own, in front of the product's name.
if (!defined('TACK_QUOTE_TEXT_ONE_TIME')) {
    define('TACK_QUOTE_TEXT_ONE_TIME', 'One-time charge');
}

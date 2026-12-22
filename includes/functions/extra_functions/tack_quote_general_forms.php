<?php
/**
 * TackQuote for Zen Cart: show one of your TackQuote General forms (1.4.0).
 *
 * In a define page (Tools > Define Pages Editor; define pages are PHP files) or any
 * template:  <?php echo tack_quote_general_form('contact-us'); ?>
 * The slug is the form's link name, listed on Tools > TackQuote Test connection. The
 * "TackQuote form" sidebox shows the form named in Configuration > TackQuote.
 *
 * Renders only a form in the list the admin page saved (TACK_GENERAL_FORMS), its link
 * checked again against TACK_API_URL; anything else renders nothing. Never asks
 * TackQuote. Every attribute goes through zen_output_string_protected().
 */

if (!function_exists('tack_quote_general_form')) {
    /**
     * @param string $slug
     *
     * @return string
     */
    function tack_quote_general_form($slug)
    {
        if (!class_exists('TackGeneralForms')) {
            require_once DIR_FS_CATALOG . DIR_WS_CLASSES . 'tack_general_forms.php';
        }
        $api = defined('TACK_API_URL') ? trim((string) TACK_API_URL) : '';
        if ($api === '') {
            $api = 'https://api.tackquote.com/v1';
        }
        $form = TackGeneralForms::findSaved($slug, defined('TACK_GENERAL_FORMS') ? TACK_GENERAL_FORMS : '', $api);

        return $form === null ? '' : TackGeneralForms::html($form, 'tack_quote_general_form_escape');
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    function tack_quote_general_form_escape($value)
    {
        return function_exists('zen_output_string_protected')
            ? zen_output_string_protected((string) $value)
            : htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

<?php
/**
 * TackQuote for Zen Cart: "TackQuote form" sidebox (1.2.0).
 *
 * Turn it on under Tools > Layout Boxes Controller (sideboxes/tack_quote_form.php) and name
 * the form in Configuration > TackQuote > "Form in the TackQuote form sidebox". Renders
 * nothing when no saved form has that name. Same pattern as core's information sidebox.
 */

$tackQuoteFormHtml = (function_exists('tack_quote_general_form') && defined('TACK_GENERAL_FORM_SIDEBOX'))
    ? tack_quote_general_form(trim((string) TACK_GENERAL_FORM_SIDEBOX))
    : '';

if ($tackQuoteFormHtml !== '') {
    require $template->get_template_dir('tpl_tack_quote_form.php', DIR_WS_TEMPLATE, $current_page_base, 'sideboxes') . '/tpl_tack_quote_form.php';
    $title = defined('BOX_HEADING_TACK_QUOTE_FORM') ? BOX_HEADING_TACK_QUOTE_FORM : 'TackQuote';
    $title_link = false;
    require $template->get_template_dir($column_box_default, DIR_WS_TEMPLATE, $current_page_base, 'common') . '/' . $column_box_default;
}

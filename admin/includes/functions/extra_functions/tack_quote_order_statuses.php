<?php
/**
 * TackQuote for Zen Cart: how Configuration > TackQuote draws the setting
 * TACK_PAID_ORDER_STATUSES, a tick box for each of the store's order statuses.
 *
 * Zen Cart's own multi-choice field posts a list, which admin/configuration.php joins from 2.x
 * on and cannot save in 1.5.7 (v1.5.7d, `case 'save'`). So the boxes only fill one hidden
 * field with the ids, "2, 5", which every version saves.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

/** @return array<int, string> the store's order statuses, id to name */
function tack_quote_order_statuses()
{
    global $db;

    $statuses = array();
    $rows = $db->Execute("SELECT orders_status_id, orders_status_name FROM " . TABLE_ORDERS_STATUS
        . " WHERE language_id = " . (int) $_SESSION['languages_id'] . " ORDER BY orders_status_id");
    while (!$rows->EOF) {
        $statuses[(int) $rows->fields['orders_status_id']] = (string) $rows->fields['orders_status_name'];
        $rows->MoveNext();
    }

    return $statuses;
}

/** The chosen ids that are still a status of this store. */
function tack_quote_chosen_statuses($value, $statuses)
{
    $ids = array_map('intval', preg_split('/[^0-9]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY));

    return array_values(array_intersect(array_keys($statuses), $ids));
}

/** `set_function`: $key is the name the newer configuration page gives the field. */
function tack_quote_cfg_order_statuses($value, $key = '')
{
    $statuses = tack_quote_order_statuses();
    $chosen = tack_quote_chosen_statuses($value, $statuses);
    $join = "var b=this.closest('.tack-quote-statuses');b.querySelector('input[type=hidden]').value="
        . "Array.prototype.map.call(b.querySelectorAll('input:checked'),function(c){return c.value}).join(', ')";
    $html = '<div class="tack-quote-statuses">'
        . zen_draw_hidden_field($key !== '' ? 'configuration[' . $key . ']' : 'configuration_value', implode(', ', $chosen));
    foreach ($statuses as $id => $name) {
        $html .= '<div class="checkbox"><label><input type="checkbox" value="' . $id . '"'
            . (in_array($id, $chosen, true) ? ' checked' : '') . ' onchange="' . $join . '"> '
            . zen_output_string_protected($name) . '</label></div>';
    }

    return $html . '</div>';
}

/** `use_function`: the names, where the older configuration page lists the values. */
function tack_quote_cfg_order_status_names($value)
{
    $statuses = tack_quote_order_statuses();
    $names = array_intersect_key($statuses, array_flip(tack_quote_chosen_statuses($value, $statuses)));

    return zen_output_string_protected(implode(', ', $names));
}

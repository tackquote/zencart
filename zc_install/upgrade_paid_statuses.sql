-- TackQuote for Zen Cart: upgrade patch for 1.7.0. Adds the setting 'Order statuses that
-- mean the order is paid', empty, to a store that ran an earlier install.sql. Copy the
-- module's files first: the setting is drawn by the admin file
-- includes/functions/extra_functions/tack_quote_order_statuses.php. Safe to re-run.
-- Each SELECT sits on its own line ON PURPOSE (see install.sql).

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Order statuses that mean the order is paid', 'TACK_PAID_ORDER_STATUSES', '',
  'TackQuote marks a quote paid when its order reaches one of these statuses. Choose only statuses you use after the money has arrived, and the ones an order moves on to from there. Leave empty and TackQuote goes by the name of the status: Complete or Paid.',
  cg.configuration_group_id, 9, now(), 'tack_quote_cfg_order_status_names', 'tack_quote_cfg_order_statuses('
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM configuration c WHERE c.configuration_key = 'TACK_PAID_ORDER_STATUSES'
  );

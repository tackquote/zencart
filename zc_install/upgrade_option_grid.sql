-- TackQuote for Zen Cart: upgrade patch for the size and color grid. Adds ONLY its two
-- settings to a store that ran an earlier install.sql. Safe to re-run: guarded by NOT EXISTS
-- on each key. Requires the "TackQuote" configuration group from install.sql.
-- Each SELECT sits on its own line ON PURPOSE (see install.sql: Tools > Install SQL
-- Patches prefixes table names line by line).

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Show the size and color grid', 'TACK_OPTION_GRID', 'false',
  'When true, a product with dropdown or radio options shows a grid with a quantity box for each combination. Shoppers add them all to the cart or to one quote request at once. Prices in the grid are your own store prices. The API key needs the storefront:read scope.',
  cg.configuration_group_id, 7, now(), NULL, 'zen_cfg_select_option(array(''true'', ''false''), '
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM configuration c WHERE c.configuration_key = 'TACK_OPTION_GRID'
  );

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Show grid prices to visitors', 'TACK_GRID_VISITOR_PRICES', 'true',
  'When false, shoppers who are not signed in see the size and color grid without prices.',
  cg.configuration_group_id, 8, now(), NULL, 'zen_cfg_select_option(array(''true'', ''false''), '
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM configuration c WHERE c.configuration_key = 'TACK_GRID_VISITOR_PRICES'
  );

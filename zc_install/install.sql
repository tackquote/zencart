-- TackQuote for Zen Cart — installer SQL.
--
-- Zen Cart's admin "Configuration" screen (admin/configuration.php) auto-renders
-- an editable form for any row present in `configuration_group` + `configuration`
-- — this is the same mechanism Zen Cart core uses for every built-in setting
-- (e.g. STORE_STATUS, SHIPPING_ORIGIN). Running this file gives TackQuote a
-- real admin settings screen without any custom admin PHP page: after import,
-- an admin sees "Configuration > TackQuote" in the left sidebar.
--
-- Zen Cart also auto-defines every `configuration_key` as a PHP constant at
-- bootstrap (see includes/classes/db_helper style loading in
-- includes/application_top.php via `define()` over configuration rows), so
-- TACK_API_URL / TACK_API_KEY / etc. are available anywhere in the storefront
-- and admin without extra code.
--
-- Run this against your Zen Cart database (phpMyAdmin, `mysql < install.sql`,
-- or Zen Cart's admin "Install SQL Patches" tool if enabled).

INSERT INTO configuration_group
  (configuration_group_title, configuration_group_description, sort_order, visible)
VALUES
  ('TackQuote', 'TackQuote B2B quoting connector — API connection and storefront button settings.', 1, 1);

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'TackQuote API URL', 'TACK_API_URL', 'https://api.tackquote.com/v1',
  'Base URL of the TackQuote API, e.g. https://api.tackquote.com/v1 (no trailing slash). Change only for a custom/staging deployment.',
  configuration_group_id, 1, now(), NULL, NULL
FROM configuration_group WHERE configuration_group_title = 'TackQuote';

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'TackQuote API Key', 'TACK_API_KEY', '',
  'Your TackQuote API key (TackQuote > Settings > Developer > API Keys). Sent as both `Authorization: Bearer` and `X-Api-Key`.',
  configuration_group_id, 2, now(), NULL, NULL
FROM configuration_group WHERE configuration_group_title = 'TackQuote';

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Show "Request a Quote" button', 'TACK_ENABLE_WIDGET', 'true',
  'When true, product info pages show a "Request a Quote" button. It never adds to cart or affects checkout — it only posts a quote request to TackQuote.',
  configuration_group_id, 3, now(), NULL, 'zen_cfg_select_option(array(''true'', ''false''), '
FROM configuration_group WHERE configuration_group_title = 'TackQuote';

INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Button label', 'TACK_BUTTON_LABEL', 'Request a Quote',
  'Text shown on the storefront button, e.g. "Request a Quote" or "Get a B2B quote".',
  configuration_group_id, 4, now(), NULL, NULL
FROM configuration_group WHERE configuration_group_title = 'TackQuote';

-- Inbound direction (TackQuote -> this store): the Bearer token that
-- tack-connector/index.php accepts on /products and /orders. This is a
-- DIFFERENT secret from TACK_API_KEY above, which authenticates this store when
-- it calls OUT to the TackQuote API. Empty = the connector is switched off and
-- answers 503, so a store that has merely copied the files in never serves
-- catalog or order data to an unauthenticated caller.
INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'TackQuote connector token', 'TACK_CONNECTOR_TOKEN', '',
  'Bearer token TackQuote must present to read this store''s catalog and orders and to place quote-accepted orders. Generate a long random URL-safe string (letters, digits, - and _), paste it here, and paste the SAME string into TackQuote under Settings > Integrations > Zen Cart. Leave empty to keep the connector switched off.',
  configuration_group_id, 5, now(), NULL, NULL
FROM configuration_group WHERE configuration_group_title = 'TackQuote';

-- 1.4.0: which TackQuote General form the "TackQuote form" sidebox shows. The saved
-- form list itself (TACK_GENERAL_FORMS, TACK_GENERAL_FORMS_UNTIL) is written by the
-- admin page Tools > TackQuote Test connection when you press Load my forms.
INSERT INTO configuration
  (configuration_title, configuration_key, configuration_value, configuration_description,
   configuration_group_id, sort_order, date_added, use_function, set_function)
SELECT
  'Form in the TackQuote form sidebox', 'TACK_GENERAL_FORM_SIDEBOX', '',
  'The link name (slug) of one of your TackQuote forms, as listed on Tools > TackQuote Test connection after Load my forms. The "TackQuote form" sidebox (Tools > Layout Boxes Controller) shows it. Empty = the sidebox shows nothing.',
  cg.configuration_group_id, 6, now(), NULL, NULL
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM configuration c WHERE c.configuration_key = 'TACK_GENERAL_FORM_SIDEBOX'
  );

-- The size and color grid on product pages: off until the seller turns it on.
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

-- Which statuses mean that the money has arrived. Drawn by
-- admin/includes/functions/extra_functions/tack_quote_order_statuses.php.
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

-- Admin menu entries (Zen Cart 1.5.0+ builds the admin menu ONLY from `admin_pages`;
-- zen_get_admin_pages() lists a row when its main_page and language_key constants
-- are defined). Both are guarded by NOT EXISTS on the page key, so this is safe to re-run.
-- Each subquery's SELECT sits on its own line ON PURPOSE: Tools > Install SQL Patches
-- (admin/sqlpatch.php) adds the store's table prefix line by line, and only to a line
-- that STARTS with a keyword it knows (INSERT INTO, SELECT ... FROM, FROM, ...). A
-- `FROM admin_pages` in the middle of an `AND NOT EXISTS (...)` line stays unprefixed,
-- and a prefixed store then fails with MySQL error 1146. tests/SqlPatchPrefixTest.php
-- runs every file here through that parser's rules.
--   * Configuration > TackQuote: the settings above.
--   * Tools > TackQuote Test connection: admin/tack_quote_connection.php.
-- The constants come from admin/includes/extra_datafiles/tack_quote.php and
-- admin/includes/languages/english/extra_definitions/tack_quote.php.
INSERT INTO admin_pages
  (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)
SELECT 'configTackQuote', 'BOX_CONFIGURATION_TACKQUOTE', 'FILENAME_CONFIGURATION',
       CONCAT('gID=', cg.configuration_group_id), 'configuration', 'Y', 99
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM admin_pages ap WHERE ap.page_key = 'configTackQuote'
  )
LIMIT 1;

INSERT INTO admin_pages
  (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)
SELECT 'toolsTackQuoteConnection', 'BOX_TACK_QUOTE_CONNECTION', 'FILENAME_TACK_QUOTE_CONNECTION',
       '', 'tools', 'Y', 99
FROM configuration_group cg
WHERE cg.configuration_group_title = 'TackQuote'
  AND NOT EXISTS (
    SELECT 1 FROM admin_pages ap WHERE ap.page_key = 'toolsTackQuoteConnection'
  )
LIMIT 1;

-- TackQuote for Zen Cart — uninstaller SQL. Removes the settings and admin menu
-- entries added by install.sql. Safe to re-run.
--
-- BEFORE running this, press Tools > TackQuote > Disconnect (lane n10): this SQL cannot
-- call TackQuote, so Disconnect is what tells TackQuote the module is going away and
-- revokes a key that Connect with TackQuote issued.
--
-- The table tackquote_order is left: it says which order was placed for which quote, so a
-- store that installs the module again does not place one twice. Delete it by hand if you
-- will not use TackQuote again.

DELETE FROM configuration WHERE configuration_key IN (
  'TACK_API_URL', 'TACK_API_KEY', 'TACK_ENABLE_WIDGET', 'TACK_BUTTON_LABEL',
  'TACK_CONNECTOR_TOKEN', 'TACK_GENERAL_FORM_SIDEBOX', 'TACK_GENERAL_FORMS', 'TACK_GENERAL_FORMS_UNTIL',
  'TACK_KEY_REVOKED', 'TACK_REGISTRATION_POLICY', 'TACK_REGISTRATION_UNTIL',
  'TACK_OPTION_GRID', 'TACK_GRID_VISITOR_PRICES', 'TACK_GRID_SUPPORT'
);

DELETE FROM admin_pages_to_profiles WHERE page_key IN ('configTackQuote', 'toolsTackQuoteConnection');
DELETE FROM admin_pages WHERE page_key IN ('configTackQuote', 'toolsTackQuoteConnection');

DELETE FROM configuration_group WHERE configuration_group_title = 'TackQuote';

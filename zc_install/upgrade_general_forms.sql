-- TackQuote for Zen Cart: upgrade patch for 1.2.0 (TackQuote General forms). Adds ONLY the
-- "Form in the TackQuote form sidebox" setting to a store that ran install.sql before
-- 1.2.0. Safe to re-run: guarded by NOT EXISTS on the key. Requires the "TackQuote"
-- configuration group from install.sql. The define-page function and the admin page's
-- "Load my forms" button work without it; only the sidebox needs it.
-- Each SELECT sits on its own line ON PURPOSE (see install.sql: Tools > Install SQL
-- Patches prefixes table names line by line).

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

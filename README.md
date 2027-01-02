# TackQuote for Zen Cart

> Part of the TackQuote integrations family. All platforms are listed on the TackQuote GitHub organization page: [github.com/tackquote](https://github.com/tackquote) (TackQuote integrations index).

A Zen Cart storefront + admin companion that adds a "Request a Quote" button
to product info pages and connects the store to a TackQuote B2B quoting
account (API base URL + API key). It mirrors the pattern used by the
TackQuote WooCommerce and PrestaShop companions,
adapted to Zen Cart's classic PHP architecture — no DI container and (unlike
PrestaShop's `displayProductActions` hook) no plugin hook point on the default
product info template, so this ships as a set of files you copy into your Zen
Cart install plus one SQL patch and one manual template edit. Zen Cart *does*
have a self-installing package format — "encapsulated plugins" under
`zc_plugins/`, admin-only from 1.5.7 and extended to the storefront through
2.1.0 (<https://docs.zen-cart.com/dev/plugins/encapsulated/>) — but this module
is **not** packaged as one; it is a plain file overlay plus a SQL patch, which
is what the rest of this README describes.

This directory holds **two independent halves**:

| Half | Direction | What it is |
|------|-----------|------------|
| **Quote button** | store → TackQuote | `ajax_tack_quote_request.php` + the template partial. Posts to `POST /v1/integrations/zencart/quote-requests` on the TackQuote API with a **TackQuote API key** (`TACK_API_KEY`). |
| **Connector** | TackQuote → store | `tack-connector/` — JSON at `{store}/tack-connector/{products,orders}`, authenticated with a **token you generate in this store** (`TACK_CONNECTOR_TOKEN`). This is what `ZenCartService` in the TackQuote API calls to sync products, import orders and place quote-accepted orders. |

The two halves use **different secrets on purpose**. `TACK_API_KEY` lets this
store talk to TackQuote; `TACK_CONNECTOR_TOKEN` lets TackQuote talk to this
store. Neither is usable in the other direction.

Distribution authority: the public GitHub release asset is
[`tack-zencart.zip`](https://github.com/tackquote/zencart/releases/latest/download/tack-zencart.zip),
built by `bash scripts/package.sh` (writes `dist/tack-zencart.zip`).
This repository is build/source only. No Zen Cart plugin-directory listing
is claimed.

> **New in 1.7.1.**
>
> - **Errors a shopper can read.** When TackQuote refuses a request, the shopper reads your store's
>   own sentence with the name of the field to check. What TackQuote wrote is in Zen Cart's log
>   folder. The sentences are in
>   `includes/languages/english/extra_definitions/tack_quote_form.php`.
> - **A reused order number is told apart.** When the order of a quote was deleted and your database
>   gave its number to another order within ten minutes, that order was taken for the quote's.
> - **The quantity on the product page is used.** The quote form opens with the number beside
>   "Add to Cart". It always opened with 1 in Zen Cart's own templates.
> - **Names with NULL in them.** An order at agreed prices with the word NULL in capitals in a name, a
>   product or the email, such as "NULL MODEM CABLE", is placed. Before, it could not be written.
>
> To upgrade from 1.7.0, copy the files of the new zip over the old ones. There is no SQL to run.
>
> **New in 1.7.0 (2027-01-02).**
>
> - **Orders at the agreed prices.** An accepted quote that TackQuote turns into an order here has
>   the prices, options, discount, shipping and tax the buyer accepted, and is placed once.
> - **The quote button asks for what the shopper chose.** The chosen options are in the name of the
>   quote line, at the price your cart would charge for them. Before, the quote had the product's own
>   name and base price. If an option still has to be chosen, the shopper is told which.
>   Ticked boxes, a text and a date are placed on the order too. Of a file only the name is known, so
>   TackQuote tells you to add it.
> - **Is the order paid?** A new setting, *Order statuses that mean the order is paid*, tells TackQuote
>   when to mark the quote of an order paid (see [the order feed](#the-connector-routes)).
> - The quote form starts with the quantity the shopper set on the product page, and shows only the
>   newest message. It takes 30 requests from one visitor in ten minutes, and 120 from one
>   internet address; after that it asks to wait, and keeps what was filled in. Addresses are kept
>   only as a keyed hash in the store's cache folder, and dropped by the first request after the
>   ten minutes.
> - Long option names in the grid wrap instead of being cut, on a phone too. Small text in the grid can
>   be read on gray pages, and its message no longer touches the buttons or hides behind others.
>
> To upgrade, copy the files of the new zip over the old ones, and copy `tpl_tack_quote_button.php`
> to your own template again if it has a copy. `includes/classes/tack_agreed_order.php`,
> `includes/classes/tack_chosen_options.php` and
> `includes/functions/extra_functions/tack_quote_order_statuses.php` in your admin folder are new.
> Copy the files first, then run `zc_install/upgrade_paid_statuses.sql` once under Tools > Install SQL
> Patches. Details: [the connector routes](#the-connector-routes) and
> [the quote button](#the-quote-button-and-a-products-options).
>
> **New in 1.6.1 (2027-01-02).** Messages, order limits and quantity boxes of the size and color
> grid can now be read on gray page backgrounds. White, light and dark pages look as before.
>
> **New in 1.6.0 (2027-01-01).** A size and color grid, off by default (see *Size and color grid*). The quote
> button now loads its styles and scripts from the theme you copied it to; before, on any theme
> other than `template_default` it had neither, so pressing it did nothing. The button and the
> form are easier to read and press on a phone, and Installation step 4 says where to put the
> line in each standard theme.
>
> **New in 1.5.0 (2026-12-24).** The quote form now asks the questions you set up in
> TackQuote's buyer settings, so a request that needs them is no longer refused. If a request
> still fails, the shopper sees one plain line instead of a technical message; only a message
> that names a field to fix is shown as TackQuote wrote it. If TackQuote stops accepting this
> store's API key, the quote button hides until Test connection succeeds again. Before you
> remove the module, press **Disconnect** under Tools ▸ TackQuote: it tells TackQuote the store
> stopped using it and revokes a key that Connect with TackQuote created. An older TackQuote
> simply keeps the form as it was. Copy the new files
> `includes/classes/tack_registration_form.php` and
> `includes/functions/extra_functions/tack_quote_registration.php` with the others; no SQL
> patch is needed. Details: [Registration policy, errors and removal](#registration-policy-errors-and-removal-150).
>
> **New in 1.4.0 — your TackQuote forms on your pages.** A General form is a form you
> build in TackQuote under Forms, for any purpose. The store now shows one by framing its
> hosted page from the TackQuote website, which runs the form, its spam check and its
> limits, and receives the submission; nothing a visitor types reaches Zen Cart and no
> storefront endpoint is added. On **Tools ▸ TackQuote Test connection**, press **Load my
> forms from TackQuote** (`GET /integrations/zencart/general-forms`, only on that press;
> TackQuote's route needs no scope, so a key from Connect works too): the list is saved (configuration key
> `TACK_GENERAL_FORMS`, hidden group 6) and shown with one line per form to paste into a
> define page (Tools ▸ Define Pages Editor) or a template:
> `<?php echo tack_quote_general_form('contact-us'); ?>`. The **TackQuote form** sidebox
> (Tools ▸ Layout Boxes Controller) shows the form named in **Configuration ▸ TackQuote ▸
> Form in the TackQuote form sidebox** (new setting: run `zc_install/upgrade_general_forms.sql`
> on a store that ran `install.sql` before 1.4.0). The storefront never asks TackQuote; it
> renders only a saved form, its link checked again on every render (https, the website
> host that belongs to the API URL — `api.tackquote.com` gives `tackquote.com`; an API URL
> that is not `api.<host>` allows tackquote.com and its subdomains — `/f/<workspace>/<form>`,
> the query exactly `embed=1`), escaped with `zen_output_string_protected()`. The iframe is
> sandboxed (`allow-scripts allow-forms allow-same-origin allow-popups`), lazy, sends only the
> origin as referrer, and grows with the form through a listener that accepts only its own
> iframe and TackQuote's origin, type `tackquote:form-height`, a finite height clamped to
> 100 to 10,000 px. New files: `includes/classes/tack_general_forms.php`,
> `includes/functions/extra_functions/tack_quote_general_forms.php`,
> `includes/modules/sideboxes/tack_quote_form.php`,
> `includes/templates/template_default/sideboxes/tpl_tack_quote_form.php`,
> `includes/languages/english/extra_definitions/tack_quote_form.php`. Test:
> `php tests/GeneralFormsTest.php`.
>
> **New in 1.3.0 — Connect with TackQuote, no key to copy.** Tools ▸ TackQuote Test
> connection has a **Connect with TackQuote** button. It sends you to TackQuote to sign in (or
> create a workspace, with no email-confirmation step), you approve, and you come back to the same
> admin page with the plugin's API key saved in `TACK_API_KEY` (exactly where a pasted key goes)
> and tested. The key carries `quotes:write`, and since the size and color grid
> `storefront:read` too; it is named `Zen Cart plugin (Connect) - <store
> host>` in TackQuote under Settings > Developer > API Keys, and counts as one of your TackQuote
> plan's storefronts, all stores and plugins together (the Free plan includes one, so it works on
> Free while it is your only connected store). Pressing Connect again for the same store
> replaces its key. Pasting a key under Configuration ▸ TackQuote keeps working exactly as before.
> **Disconnect** clears the key and, when Connect issued it, revokes it in TackQuote
> (`POST /integrations/zencart/plugin-key/revoke`, used only when the ping lists
> `plugin_key_revoke`). Copy the new `includes/classes/tack_connect.php` with the other files.
> (Version 1.2.0 was held for General forms, which shipped as 1.4.0.)
>
> How it is kept safe: the store must be https (plain http only on a local development host);
> the Connect and Disconnect buttons are POST forms carrying the admin `securityToken`; a PKCE
> S256 verifier and a random `state` stay in **your admin session** (only the state's SHA-256 is
> kept) and are used once, so the return page finishes only in the admin session that pressed the
> button; the browser is sent only to TackQuote's Zen Cart consent page for the request TackQuote
> just opened; the one-time code is exchanged server to server and is useless without the
> verifier; and the return URL is this admin page
> (`<admin folder>/index.php?cmd=tack_quote_connection&action=connect_callback`), which TackQuote
> accepts only on your store's host with your admin one folder under the store. Zen Cart's admin
> session cookie is `SameSite=Lax` by default, which is what lets the return from TackQuote arrive
> signed in; a store that set `COOKIE_SAMESITE` to `strict` lands on the admin login instead and
> should paste a key. Needs Zen Cart 1.5.7 or later and TackQuote with
> `/v1/storefront-connect/zencart` (an older server answers 404 and the page says to paste a key).

> **New in 1.1.1 — the API key check no longer passes a wrong key.**
> `TackApiClient::testConnection()` calls `GET /integrations/zencart/ping`, which
> TackQuote authenticates with the API key. It used to fall back to `GET /health`
> when the ping failed for any reason, and `/health` answers 200 without a key, so a
> wrong or revoked key passed. Now a 401 (TackQuote's answer to a wrong, revoked or
> expired key) returns *TackQuote rejected this API key*; a 403 comes with a valid key
> (for example the plan's monthly API-call limit) and returns TackQuote's own message.
> `/health` is tried only when the ping got no answer, a 404 or a 5xx, and it counts
> only when the body is TackQuote's own health answer (`"status": "ok"`,
> `"database": "connected"`, a numeric `uptime`), never a web page or another service's
> `{"status":"ok"}`. After no answer or a 5xx it returns *TackQuote is reachable, but the
> API key could not be checked*, never success. After a 404 the API URL setting is
> almost always wrong (usually missing `/v1`): when TackQuote's `/health` answers at
> that host it returns *TackQuote answered, but not at the API address: check the
> TackQuote API URL setting (it should end in /v1)*. A 2xx counts only when it is the
> ping's own `{"ok": true}`. `checkConnection()` returns the same verdict as data.
>
> **Admin: Tools ▸ TackQuote Test connection** (new admin page,
> `admin/tack_quote_connection.php`) runs that check with the saved settings and shows
> the result. The SQL now also registers **Configuration ▸ TackQuote** in the admin
> menu: Zen Cart 1.5+ builds its menu only from the `admin_pages` table, so the settings
> group created by earlier versions of `install.sql` had no menu entry. Stores that
> already ran `install.sql`: copy the new `admin/` files and run
> `zc_install/upgrade_admin_page.sql`.
>
> Tests: `php tests/ConnectionTest.php`, `php tests/AdminPageTest.php` and
> `php tests/SqlPatchPrefixTest.php` (every table in `zc_install/*.sql` gets the store's
> table prefix under Tools ▸ Install SQL Patches) run in CI and before every release.
> The API client's User-Agent now carries the real module version. The storefront button and the connector are unchanged.

> **New in 1.1.0.** The connector half did not exist before. `ZenCartService`
> had always called `{baseUrl}/tack-connector/*`, but TackQuote published
> nothing that answered there, so every catalog/order sync 404'd and this README
> described the token as "a Bearer token you generate on your side" for a
> companion the merchant was expected to write. It now ships here.

## Requirements

> **1.3.1 (2026-12-22):** no new features. The API client no longer calls `curl_close()` on
> PHP 8 (PHP 8.5 deprecates it), and this section now names the current Zen Cart release.

- **Zen Cart 1.5.7 or later**, including the 2.x line. The current Zen Cart release is
  **2.2.3** (2026-12-20, a security patch on top of 2.2.2; patches 2.1.1 and 2.0.2 came out
  the same day). Source: the `zencart/zencart` GitHub releases.
- **PHP**: whatever your Zen Cart version accepts. The 2.2.3 installer refuses PHP below
  8.2.0 and from 8.6 up, and recommends 8.4 (`zc_install/includes/systemChecks.yml` at the
  `v2.2.3` tag). The 2.2.3 release notes also say "PHP 8.6 support". This module's PHP files
  lint clean on PHP 8.5 with every deprecation reported, and the API client no longer calls
  `curl_close()` on PHP 8 (it has done nothing since 8.0 and PHP 8.5 deprecates it).
- Not yet run on a live 2.2.3 store. The SQL patch was written against the v1.5.8a schema
  (see Installation); check it on 2.2.3 before relying on it there.

## What's in the release zip

`tack-zencart.zip` unpacks to a single top-level folder. **Only what is inside
`store-root/` belongs on your web server** — the SQL patches and this README
are deliberately kept outside it so they cannot end up publicly downloadable
under your docroot:

```
tack-zencart/
├── README.md                            ← this file. Do NOT copy to the server.
├── zc_install/                          ← run these in admin. Do NOT copy to the server.
│   ├── install.sql                      Adds the TackQuote settings group (see below)
│   ├── uninstall.sql                    Removes them
│   ├── upgrade_connector.sql            Adds ONLY the new connector token, for
│   │                                    stores that ran install.sql before 1.1.0
│   ├── upgrade_admin_page.sql           Adds ONLY the admin menu entries, for
│   │                                    stores that ran install.sql before 1.1.1
│   ├── upgrade_general_forms.sql        Adds ONLY the sidebox form setting, for
│   │                                    stores that ran install.sql before 1.4.0
│   ├── upgrade_paid_statuses.sql        Adds the setting for paid order statuses, for
│   │                                    stores that ran install.sql before 1.7.0
│   └── upgrade_option_grid.sql          Adds the two size and color grid settings and the
│                                        true/false choices of the button setting, for
│                                        stores that ran an earlier install.sql
└── store-root/                          ← copy the CONTENTS of this folder into
    │                                      your Zen Cart docroot (not the folder itself)
    ├── admin/                           Rename to YOUR admin folder's name (see step 1)
    │   ├── tack_quote_connection.php                           Test connection page
    │   └── includes/
    │       ├── extra_datafiles/tack_quote.php                  Page filename constant
    │       ├── functions/extra_functions/tack_quote_order_statuses.php  Draws the paid statuses setting
    │       ├── languages/english/extra_definitions/tack_quote.php  Admin text
    │       ├── auto_loaders/config.tack_quote.php              Runs the English fallback
    │       └── init_includes/init_tack_quote_language.php      English text for non-English admins
    ├── ajax_tack_quote_request.php                             Storefront AJAX endpoint
    ├── ajax_tack_quote_grid.php                                Size and color grid requests
    ├── tack-connector/index.php          Inbound catalog/order connector
    ├── tack-connector/.htaccess          Sub-path rewrite + Authorization passthrough
    └── includes/
        ├── classes/tack_api_client.php                         API client (cURL)
        ├── classes/tack_connect.php                            Connect with TackQuote (1.3.0)
        ├── classes/tack_general_forms.php                      1.4.0: General form link rules + frame
        ├── classes/tack_agreed_order.php                       Orders at the prices of an accepted quote
        ├── classes/tack_chosen_options.php                     Keeps chosen boxes, texts and files for the order
        ├── classes/tack_option_grid.php                        Size and color grid
        ├── functions/extra_functions/tack_quote_option_grid.php  Size and color grid: is it on?
        ├── functions/extra_functions/tack_quote_general_forms.php  1.4.0: tack_quote_general_form()
        ├── modules/sideboxes/tack_quote_form.php               1.4.0: "TackQuote form" sidebox
        ├── languages/english/extra_definitions/tack_quote_form.php  1.4.0: sidebox heading
        └── templates/template_default/
            ├── templates/tpl_tack_quote_button.php  Button + modal template partial
            ├── sideboxes/tpl_tack_quote_form.php   1.4.0: sidebox template
            ├── css/tack_quote_button.css
            ├── jscript/tack_option_grid.js            Size and color grid on the product page
            ├── jscript/shared/tack_option_grid.js     The grid itself, shared by TackQuote's stores
            └── jscript/tack_quote_button.js
```

Every path under `store-root/` is named and laid out exactly as it should sit
inside your Zen Cart storefront root, so the copy is a straight merge into your
existing `includes/` tree — do not overwrite unrelated files, and do not create
a `store-root` directory on the server.

In this repository the same files sit flat at the repository root
(`zc_install/`, `README.md`, and the store files side by side); the
`store-root/` wrapper is created by the release packaging step
(`scripts/package.sh`).

## Installation

1. **Copy files.** From `store-root/` in the unpacked zip, copy:
   - `ajax_tack_quote_request.php` → your store root.
   - `tack-connector/` (the whole folder, **including the hidden `.htaccess`**)
     → your store root, so it sits at `{store}/tack-connector/`. Only needed if
     you want catalog/order sync; skip it for the quote button alone.
   - `includes/classes/tack_api_client.php` and `includes/classes/tack_connect.php`
     → your store's `includes/classes/`.
   - `admin/` → **your admin folder** (Zen Cart asks you to rename `admin` at
     install, so it is rarely called `admin`): `tack_quote_connection.php` goes in that
     folder, and the four `includes/...` files into the matching folders under its
     `includes/` (`extra_datafiles/`, `languages/english/extra_definitions/`,
     `auto_loaders/`, `init_includes/`). The last two make the English labels the
     fallback on an admin that uses another language; without them the menu entries
     and the page have no text there. The Test connection page needs
     Zen Cart 1.5.7 or later.
   - `includes/templates/template_default/templates/tpl_tack_quote_button.php`,
     `.../css/tack_quote_button.css`, `.../jscript/tack_quote_button.js` → the
     matching folders under your store's active template (`template_default`
     if you haven't customized templates; otherwise your custom template's
     equivalent folders).
2. **Run the settings SQL.** Import `zc_install/install.sql` into your Zen
   Cart database. The supported route is Zen Cart admin ▸ **Tools ▸ Install SQL
   Patches**, which takes either pasted SQL or an uploaded `.sql` file and
   applies your store's database table prefix for you
   (<https://docs.zen-cart.com/user/admin_pages/tools/install_sql_patches/>).
   phpMyAdmin or `mysql your_db < zc_install/install.sql` also work, but there
   you must add the table prefix yourself if your store uses one. This adds a
   "TackQuote" configuration group and two admin menu entries,
   **Configuration ▸ TackQuote** and **Tools ▸ TackQuote Test connection**
   (`admin_pages` rows; an admin who is not a superuser needs them added to their
   profile under Admins ▸ Admin Profiles).

   **Already ran `install.sql` from 1.1.0 or earlier?** Run
   `zc_install/upgrade_admin_page.sql` for the menu entries; it is guarded by
   `NOT EXISTS` on each page key and safe to re-run.

   **Already installed a pre-1.1.0 version?** Run
   `zc_install/upgrade_connector.sql` instead — it adds only the new
   `TACK_CONNECTOR_TOKEN` setting, is guarded by a `NOT EXISTS` on the key, and
   is safe to re-run.

   **Do not re-run `install.sql` on a store that already has the group.** It is
   not written to be idempotent: the `configuration_group` row inserts again
   (creating a **second**, empty "TackQuote" entry in the admin Configuration
   menu), and the very next statement then aborts on Zen Cart's
   `unq_config_key_zen` unique index with `ERROR 1062 Duplicate entry
   'TACK_API_URL'`. Nothing is lost, but you are left with an orphan group to
   clean up:
   `DELETE FROM configuration_group WHERE configuration_group_title = 'TackQuote' AND configuration_group_id NOT IN (SELECT configuration_group_id FROM configuration);`
   (Verified on the Zen Cart v1.5.8a `configuration` / `configuration_group`
   schema; `uninstall.sql` and `upgrade_connector.sql` are both re-runnable.)
3. **Configure in admin.** In Zen Cart admin, go to **Configuration ▸
   TackQuote** (the menu entry comes from the `admin_pages` row the SQL patch adds;
   Zen Cart's admin configuration screen then renders a form for the group, same
   as every built-in setting).
   Set:
   - **TackQuote API URL** — defaults to `https://api.tackquote.com/v1`.
   - **TackQuote API Key** — create one in TackQuote under Settings ▸
     Developer ▸ API Keys.

     > **The key must carry the `quotes:write` scope.** *Test connection* uses the unscoped `ping` route, so a key without it passes the test and then fails every real quote submission with a 403.

     Then open **Tools ▸ TackQuote Test connection** and press *Test connection*.
     It shows *Connected* only when TackQuote accepted the key; otherwise it says
     why (a rejected key, a wrong API URL, or TackQuote's own message).
   - **Show "Request a Quote" button** — `true`/`false`.
   - **Show the size and color grid** and **Show grid prices to visitors**: see
     [Size and color grid](#size-and-color-grid).
   - **Button label** — e.g. "Request a Quote" or "Get a B2B quote".
   - **TackQuote connector token** — *optional; only needed for catalog/order
     sync.* Generate a long random URL-safe string (`openssl rand -hex 32`),
     paste it here **and** into TackQuote → Settings → Integrations → Zen Cart.
     Leave it empty and `{store}/tack-connector/*` answers `503 feed_disabled`.
4. **Add one line to your product template.** Zen Cart's default product
   info template has no hook point at the "Add to Cart" button the way
   PrestaShop's module system does, so wiring in the button requires a
   one-line manual edit. In your active template's `tpl_product_info_display.php`, add:
   ```php
   <?php require(DIR_WS_TEMPLATE . 'templates/tpl_tack_quote_button.php'); ?>
   ```
   - **`responsive_classic`** (Zen Cart's standard theme): directly above
     `<!--bof Product description -->`. The size and color grid then has the full width of
     the page. Inside the cart box it would get half a phone screen.
   - **`template_default`**: directly below `<!--eof Add to Cart Box-->`.
   - **Another theme**: below its add-to-cart button, where the page is at full width.
   The button loads its `css/` and `jscript/` files from the theme it was copied to.
5. Visit a product page — you should see the button. Submitting it does not
   touch the cart or checkout; it only posts a quote request to TackQuote.

## What's real today

- **Admin settings screen** — a genuine, working Zen Cart admin configuration
  page using Zen Cart's own `configuration_group`/`configuration` tables and
  built-in `admin/configuration.php` renderer (`zc_install/install.sql`).
  This is the standard, documented Zen Cart extension pattern for
  simple key/value settings — no custom admin controller code needed, and
  every setting (API URL, API key, button visibility toggle, button label)
  is genuinely persisted and editable there. Zen Cart's bootstrap also
  auto-`define()`s every `configuration_key` as a PHP constant
  (`TACK_API_URL`, `TACK_API_KEY`, `TACK_ENABLE_WIDGET`, `TACK_BUTTON_LABEL`),
  so the storefront files below read real, live config with no extra
  wiring.
- **Admin Test connection page** (`admin/tack_quote_connection.php`, Tools ▸
  TackQuote Test connection) — calls `TackApiClient::checkConnection()` with the saved
  API URL and key on a POST carrying the admin session's `securityToken`, and shows
  the verdict; everything it prints is escaped with `zen_output_string_protected()`.
  `tests/AdminPageTest.php` runs the page against a stand-in TackQuote API with the
  real client and cURL transport (only the Zen Cart core functions it calls are stubbed).
- **Storefront button + modal** (`tpl_tack_quote_button.php` +
  `tack_quote_button.css` + `tack_quote_button.js`) — a real template partial
  that renders a button and a small modal (email, quantity, note) for the
  product identified by `$_GET['products_id']`, matching the WooCommerce and
  PrestaShop widgets' UX. It is off by default until `TACK_ENABLE_WIDGET` is
  `true` and an API key is set.
- **AJAX endpoint** (`ajax_tack_quote_request.php`) — a real, working
  top-level PHP script (Zen Cart's own equivalent of a "front controller",
  since Zen Cart has no MVC front-controller layer). It bootstraps
  `includes/application_top.php`, validates the posted email, loads the
  product via a real query against `TABLE_PRODUCTS` /
  `TABLE_PRODUCTS_DESCRIPTION`, builds a single-product line item (model as
  SKU, description-table name, quantity, price, product ID), and calls
  `TackApiClient::createQuoteRequest()`.
- **API client** (`includes/classes/tack_api_client.php`) — a real cURL-based
  HTTP client authenticated the same way the WooCommerce/PrestaShop plugins'
  clients are: `Authorization: Bearer <key>` + `X-Api-Key: <key>` headers,
  matching how `ApiKeyGuard` on the Tack API accepts credentials
  (`apps/api/src/common/guards/api-key.guard.ts`).
- **Backend endpoint** —
  `apps/api/src/modules/integrations/zencart/zencart-plugin.controller.ts`
  exposes `GET /integrations/zencart/ping`,
  `POST /integrations/zencart/quote-requests`, and
  `POST /integrations/zencart/order-sync`, all behind `ApiKeyGuard`, mirroring
  `PrestaShopPluginController`/`WooCommercePluginController` exactly. It IS
  registered in `integrations.module.ts` (an earlier revision of this file said
  the registration was still outstanding; it is not).
  `createQuoteRequest()` genuinely creates a draft quote (buyer
  lookup/creation + quote + line items) tagged `['zencart', 'plugin-request']`
  via the same canonical pipeline `PrestaShopService`/`WooCommerceService`
  use, and `order-sync` upserts into `b2b_orders` and can mark a quote paid.
- **Inbound connector** (`tack-connector/`) — see "The connector routes" below.

## The connector routes

All routes require `Authorization: Bearer <TACK_CONNECTOR_TOKEN>` and fail
**closed**: with no token configured they answer `503`, never an open feed. The
token is compared with `hash_equals()`.

`{store}/tack-connector/products` is not a real file, so the shipped
`.htaccess` rewrites everything under the directory to its `index.php` with the
sub-path in `?tack_path=`. Requests that DO resolve to a real file or directory
are passed straight through, so `{store}/tack-connector/index.php` and
`{store}/tack-connector/` still work; the `.htaccess` itself is protected by
Apache's stock global `.ht*` deny, not by anything in this file. It needs `AllowOverride FileInfo` (or `All`), which
Zen Cart already requires for its own `.htaccess` files. **nginx** has no
`.htaccess`; add to the server block instead:

```nginx
location /tack-connector/ {
    try_files $uri /tack-connector/index.php?tack_path=$uri&$args;
}
# and, in the php-fpm location:
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

`GET {store}/tack-connector/` (authenticated, no sub-path) returns a small
discovery document — the quickest way to check the rewrite works.

### `GET /tack-connector/products`

```json
{ "products": [ { "id": 7, "model": "MDL-7", "name": "Widget",
                  "description": "…", "price": "19.9900",
                  "image": "widget.jpg", "active": true, "quantity": 12 } ],
  "page": 1, "limit": 0 }
```

Unpaginated by default: TackQuote's `syncProducts()` makes one call with no
paging, so a default page size here would silently import the first page and
report success. `page`/`limit` are honoured if sent. Disabled products are
included with `active: false` so TackQuote deactivates its copy rather than
leaving a stale product live.

### `GET /tack-connector/orders?page=1&limit=50` · `GET /tack-connector/orders/{id}`

```json
{ "orders": [ { "id": 51, "orderNumber": "51", "status": "Processing",
                "total": "250.0000", "currency": "EUR",
                "base_currency": "USD", "currency_value": "0.920000", "paid": true,
                "orderedAt": "2026-02-02T10:00:00+00:00",
                "note": "Created from TackQuote.",
                "lineItems": [ { "productId": 7, "name": "Widget",
                                 "sku": "MDL-7", "quantity": 2,
                                 "price": 125 } ] } ],
  "page": 1, "limit": 50 }
```

- `limit` defaults to 50, caps at 250. Ordered by `orders_id` **ASC** so orders
  placed mid-walk cannot shift the window and hide a row.
- Excludes `orders_status = 0`.
- `total` and line `price` are **converted into the order's own currency**
  (`x currency_value`), because Zen Cart stores them in the store's default
  currency and reporting the raw number next to `currency` would label a EUR
  order with a USD amount.
- `base_currency` is the store's default currency, and `currency_value` the rate stored on the
  order, exactly as in the column. Where that is 0, less, or empty, the amounts are still in
  `base_currency`. If that is not the order's own currency, TackQuote lists the order as an error
  of the sync instead of recording a wrong amount.
- `paid` says whether the order's status is one you chose under **Configuration > TackQuote > Order
  statuses that mean the order is paid**. It is left out while you have chosen none, as installed;
  TackQuote then goes by the name of the status, such as Complete or Paid. TackQuote reads orders every
  2 hours, so also choose the statuses a paid order moves on to, such as Delivered.
- `note` is the first status-history comment, if any.
- `orderedAt` is ISO-8601 with an offset, not a bare MySQL `DATETIME`.

### `POST /tack-connector/priced-orders`

The order of an accepted quote, with everything the buyer accepted. TackQuote uses it when
`GET /tack-connector/` lists the capability `priced_orders`; an older connector gets
`POST /orders`, as before.

```json
{ "reference": "tqo_0123456789abcdef01234567",
  "customer": { "email": "buyer@acme.com", "firstName": "Bea", "lastName": "Buyer" },
  "currency": "EUR", "note": "TackQuote Q-000123",
  "lines": [ { "productId": 7, "option": "5:50,6:60", "quantity": 10, "unitPrice": "17.9910", "lineTotal": "179.91" } ],
  "discount": "5.00", "charges": "0.00", "shipping": "12.00", "tax": "8.00", "total": "194.91" }
```

Amounts are text in the order's currency, and prices are without tax. `option` names the chosen
options as the size and color grid does (`<option id>:<value id>`), and can be left out.

- The options are written to `orders_products_attributes`. Their price is 0 there, because the
  agreed unit price already holds it.
- **Never at another total.** The unit price times the quantity must be the line total, and the
  lines, discount, charges, shipping and tax must add up to the total, in the currency's own
  decimals. If not, nothing is written and the answer names the line:
  `{ "error": "…", "code": "line_total_mismatch", "line": 0 }`.
- **Sent twice, placed once.** The `reference` and its order are kept in the module's own table
  `tackquote_order` (with the store's table prefix). The module makes it on first use; if the
  database user may not create tables, `priced_orders` is not listed. A second request answers
  `200`, `"replayed": true` and the order already placed, with `"cancelled": true` when the
  order has a status named Canceled, Refunded, Voided or the like. An order deleted in the store
  is refused (`order_deleted`), not placed again. `zc_install/uninstall.sql` leaves the table.
- **What it does not do.** Zen Cart takes no stock for such an order and sends the buyer no email.
  Lower the stock yourself if you count it here, and tell the buyer about the order; a later status
  update in the admin can email them as usual. Payment is not taken either: it is as agreed on the quote.
- An order that stopped halfway has the status 0 and a payment method that starts with
  `TackQuote tqo_`. The next request removes it and writes the order again, so there is one order.
- `billingAddress` and `shippingAddress` (`firstName, lastName, company, street, street2, city,
  region, postcode, country, phone`, country as its ISO code) are written to the order when the
  quote has them. What the quote does not have stays blank. A part longer than its column is cut
  there, and the whole address is in the order's first comment.
- The discount, other charges, shipping and tax are `orders_total` rows.
- `roundedLines` lists lines that the Zen Cart admin shows with a rounded unit price. It rounds
  the price before it multiplies. The order total is the agreed one.
- The quote button also lets a shopper tick boxes, type a text or pick a file. Such a choice is kept
  in the table `tackquote_choice`, made on first use, and the quote line points to it. The order gets
  the ticked boxes, texts and dates; a file is not in the quote, only its name.
- A product with an option that could not be placed, or that the quote does not name, is still
  placed, and its line is in `optionsMissing`; TackQuote tells the seller to choose it.
  `optionsMissingNames` has the names of those options for each line, optional ones too.
- `zc_install/uninstall.sql` leaves `tackquote_choice`, because open quotes point to it.
- **Privacy.** `tackquote_choice` can hold text that shoppers typed and the names of their files, but
  not who they are. The store cannot know which quotes are still open, so a row is deleted 24 months
  after it was last part of a quote request, when a new one is kept. An order placed after that names
  the options as missing. To remove a text sooner, delete its row in the database.

### `POST /tack-connector/orders`

The request an older TackQuote sends, and the one for an order without agreed totals.

```json
{ "customer": { "email": "buyer@acme.com", "firstName": "Bea", "lastName": "Buyer" },
  "lineItems": [ { "productId": 7, "quantity": 3, "price": 12.5 } ],
  "currency": "EUR", "note": "Quote TK-2026-000001" }
```

Zen Cart's own `order` class is checkout-session driven and cannot place an
order from arbitrary data, so this writes the four tables Zen Cart's checkout
writes — `orders`, `orders_products`, `orders_total`, `orders_status_history` —
using `$db->bindVars()` for every non-integer value and `(int)` casts elsewhere.

- **`price` is honoured** when supplied, because it is the whole point of a
  quote: the negotiated unit price. It is stored as `final_price` with the
  catalog price kept in `products_price`, which is exactly how Zen Cart records
  a discounted line, so the discount stays visible in admin. A negative price is
  rejected.
- Unknown or disabled product ids **reject the whole order** rather than placing
  a short one; an unknown currency is refused rather than defaulted.
- The order lands on `DEFAULT_ORDERS_STATUS_ID` with `customer_notified = 0`. No stock is taken and
  no email is sent.
- It is attached to an existing customer account when the email matches exactly;
  **no account is created** (guest order, `customers_id = 0`, otherwise).
- **No tax and no shipping** are calculated: there is no address to resolve a
  tax zone or a shipping quote from, so `order_tax` is 0 and no `ot_shipping`
  row is written. TackQuote is the system of record for tax on a quote.
  Recorded, not guessed.

## Registration policy, errors and removal (1.5.0)

- **Registration policy.** The quote form shows the seller's own questions for an
  individual request, from TackQuote's `GET /integrations/zencart/registration-config`,
  kept for five minutes in hidden configuration rows (`TACK_REGISTRATION_POLICY`,
  `TACK_REGISTRATION_UNTIL`). This form has no company input, so company-only details are
  not asked. An older TackQuote answers 404 and the form stays as it was.
- **Shopper errors.** A failed request shows one fixed line (`TACK_QUOTE_TEXT_UNAVAILABLE`), or
  for 400 and 422 the fields to check (`TACK_QUOTE_TEXT_CHECK`). Only a sentence about the
  seller's own questions ("Industry is required.") is shown as TackQuote wrote it. The original
  goes to Zen Cart's log folder.
- **Revoked key.** A `401` with `code: api_key_invalid` stores a hash of the key in
  `TACK_KEY_REVOKED` and hides the button. A successful Test connection under
  Tools > TackQuote clears it; a newly saved key starts clean.
- **Removing the module: press Disconnect first.** `zc_install/uninstall.sql` is plain SQL
  and cannot call TackQuote. Disconnect tells TackQuote the store stopped using it
  (`deactivated`, 3 s, only when its ping lists `lifecycle`) and revokes a key that Connect
  with TackQuote issued.

## Size and color grid

A product with dropdown or radio options can show a grid: sizes across, colors down, and a
quantity box for each combination. The shopper fills in several boxes and adds them all to the
cart, or to one quote request, at once. It is off until you turn it on.

**To use it**

1. Copy `ajax_tack_quote_grid.php`, `includes/classes/tack_option_grid.php`,
   `includes/functions/extra_functions/tack_quote_option_grid.php`,
   `jscript/tack_option_grid.js` and the folder `jscript/shared/` with the other files, and
   copy the changed ones again: `ajax_tack_quote_request.php`,
   `includes/classes/tack_api_client.php`, `tpl_tack_quote_button.php`,
   `tack_quote_button.css` and `tack_quote_button.js`.
2. On a store that already ran `install.sql`, run `zc_install/upgrade_option_grid.sql` once
   under Tools > Install SQL Patches. It can be run again without harm.
3. Set **Show the size and color grid** to `true` under Configuration > TackQuote.
4. Open Tools > TackQuote Test connection. The grid needs an API key with the `storefront:read`
   scope as well as `quotes:write`. If yours was made before the grid, the page says that your API
   key does not have permission for it: press **Connect with TackQuote** again to get a new key.
   If you paste keys yourself, you can also create a new one in TackQuote under Settings >
   Developer > API Keys with both permissions, *Quotes: Write* and *Storefront: Read*, and paste
   it. Until then everything else keeps working with the old key.

It appears where the quote button is, so no other template edit is needed. If your template has
its own copy of `tpl_tack_quote_button.php`, copy the new one there too.

**Prices and rules**

- The prices are your store's own, worked out by your store's own cart: specials, sales, option
  prices, tax and currency included. The cart charges the same prices as before.
- Quantity discounts count all options together, or each option alone, as the product's
  **Discount Qty Applies to Mixed Attributes** setting says.
- The product's minimum, maximum and units count all options together, or each alone, as its
  **Product Qty Min/Unit Mix** setting says. Quantity rules set in TackQuote apply as well.
- **Calls to TackQuote:** what shoppers type is checked in your store. TackQuote is only asked how a
  product's options lie in the grid and for its quantity rules. The answer is kept 30 minutes, so a
  rule you change in TackQuote shows within 30 minutes. Your store asks at most 60 times in five
  minutes; a product past that shows its usual form until the next visit.
- **Show grid prices to visitors**: set it to `false` to show the grid without prices to
  shoppers who are not signed in. Where your store hides its prices, the grid hides them too.
- Zen Cart keeps no SKU for an option, so a quote line carries the product's model and its name
  with the chosen options.

**When the normal product page stays as it is**

- The product has a text, file, checkbox or read-only option, or an option with a one-time charge.
- It is sold in parts of a unit, has fewer than 2 or more than 500 combinations, or has two
  options that read the same.
- TackQuote does not have the grid yet, does not accept the key, or cannot be reached.

**Another language.** The words are in `TackOptionGrid::words()`. To translate one, define `TACK_`
and its name in capitals in your language's `extra_definitions` folder, for example
`define('TACK_GRID_ADD_ALL', 'Tout ajouter au panier');`. Keep the words in {braces}.

**To remove it**, run `uninstall.sql` with the rest of the module and delete
`cache/tack_grid_*.json`.

Tests: `php tests/OptionGridTest.php` and `node tests/option-grid-browser.test.js`.

## The quote button and a product's options

- The button asks for the options the shopper chose, at the price your cart would charge for them
  and that quantity, with the options in the name of the quote line. Before, the quote had the
  product's own name and base price, whatever was chosen.
- If an option still has to be chosen or filled in, the shopper is told which. To change the two
  sentences, define `TACK_QUOTE_TEXT_CHOOSE` and `TACK_QUOTE_TEXT_ONE_TIME` in your language's
  `extra_definitions` folder.
- A one-time charge of an option is a quote line of its own. It is no product of your store, so an
  order with such a line is refused with a message; place that order by hand.
- Of an uploaded file only its name is in the quote. Ask the shopper for the file itself.
- The order TackQuote places for the accepted quote has the chosen options: lists, radio buttons,
  ticked boxes, texts and dates. When something the shopper chose is not on the order, a file for
  example, TackQuote warns you and names the line, whose name has all the chosen options.

## Known gaps / what is not automatic

- **No module-zip install.** Zen Cart has no equivalent of PrestaShop's Module
  Manager upload flow. Files are copied manually and the SQL patch run manually,
  which is how most third-party Zen Cart add-ons are distributed.
- **No auto-injecting hook** for the storefront button — step 4 above is a real
  one-line template edit.
- **A custom template needs two more edits.**
  `tpl_tack_quote_button.php` references its own CSS/JS with the literal paths
  `includes/templates/template_default/css/tack_quote_button.css` and
  `.../jscript/tack_quote_button.js`. If you copy the partial into a template
  other than `template_default`, edit those two `href`/`src` values to your
  template's directory as well, or the button renders unstyled and does
  nothing when clicked.
- **Test connection checks the outbound half only** (this store → TackQuote, with
  `TACK_API_KEY`). It is a separate admin page, not a button on the
  Configuration ▸ TackQuote form, because Zen Cart renders that form itself. Check the
  connector half with
  `curl -H "Authorization: Bearer <token>" {store}/tack-connector/` or
  TackQuote's own Test connection.
- **Order options/attributes** are carried by `POST /priced-orders` only, never by
  `POST /orders`.
- **No outbound webhook.** `ZenCartService.importPluginOrder` /
  `POST /v1/integrations/zencart/order-sync` exist on the TackQuote side for
  parity with the WooCommerce plugin, but nothing in this module calls them —
  order import happens by pull, through `GET /tack-connector/orders`.
- **Translations.** User-facing strings in the template partial, the JavaScript
  and the connector's JSON errors are plain English, not run through
  `includes/languages/`.
- **`checkoutUrl`** (`index.php?main_page=checkout_shipping`) renders the
  visitor's own session cart, so a buyer following it only lands somewhere
  useful if their session already holds the items. Seeding a stranger's session
  from a server-to-server call is not something Zen Cart supports; unchanged and
  still unverified.
- Not verified against a running Zen Cart install. Table and column names are
  taken from the v1.5.8a schema and `includes/database_tables.php`, and the PHP
  is syntax-checked (`php -l`), but there is no integration test against a live
  store.

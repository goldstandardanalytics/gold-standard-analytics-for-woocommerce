# Changelog

## 2.1.1

- Readme and listing improvements; source code link (`== Source code ==`, github.com/goldstandardanalytics/gold-standard-analytics-for-woocommerce). Tags: coa, certificate of analysis, lab results, product testing, peptide testing. No code changes besides the version.

## 2.1.0

WordPress.org review (pending submission `gold-standard-analytics-for-woocommerce`, pre-review 21 Sep 2026):

- Changed: display name "COA Library – Certificates of Analysis for WooCommerce" (slug, folder and text domain unchanged).
- Changed: prefix `goldstan_` / `GOLDSTAN_` / `Goldstan_` for every option, transient, meta key, cron hook, action, filter, nonce, shortcode, handle, menu slug, JS global and constant. `Migration` (`includes/class-migration.php`) moves `gsa_wc_*` options (including queued webhook events and their index), `_gsa_*` meta on posts, orders (both storages) and order lines, Action Scheduler certificate emails, and unschedules old cron hooks, on the first load or activation; `goldstan_legacy_aliases` keeps the old shortcode names on upgraded stores. Values sent to the API (idempotency key prefixes) and the heartbeat key salt are unchanged.
- Changed: class files `includes/class-<class>.php`; `API_Exception` in its own file.
- Changed: escaping at output: `Kses::allowed()` with `wp_kses()` for every pre-built panel, badge, receipt, preview and Elementor output; JSON-LD through `wp_print_inline_script_tag()` / `wp_get_inline_script_tag()` (`JSON_HEX_TAG | JSON_HEX_AMP`), the library's in the footer; exception messages `esc_html__()`.
- Changed: the label and packing-slip pages print `assets/css/print.css` through `wp_print_styles()`; no inline `<style>`.
- Changed: action notices and the monitoring notice render only on the plugin's screens (and the product or order screen an action returns to); the WooCommerce-missing notice only on Plugins.
- Changed: `verified_link` setting (off) renders the "Verified by Gold Standard Analytics" link, following the attribution nofollow choice; `directory_listed` no longer does (an upgraded store that was listed gets `verified_link` on, the link it agreed to). Heartbeat `backlink.enabled/followed` follow it. `service_links` defaults to off.
- Changed: nonces verified inline before form fields are read; `GOLDSTAN_API_KEY` (and the old `GSA_WC_API_KEY`) in wp-config.php.
- Tooling: phpcs WordPress-Extra (prefixes `goldstan`, `GoldStandardAnalytics`) and PHPCompatibilityWP 7.4+ report nothing; Plugin Check (all categories) reports nothing.

## 2.0.0

Storefront, receipts, emails, growth and monitoring (audit: `SEO/COA-Plugin-Audit-2026-12-09`):

- New: `Experience` (`gsa_wc_experience`, autoloaded, small): settings for four tabs (Appearance, Emails and receipts, Growth, Monitoring), each allowlisted in `Experience::sanitize()` and saved per tab by `Experience::save_tab()`, so no screen switches off a setting it does not render.
- New: `Storefront`. The COA panel renders in four layouts (cards, list, table, compact), with presets (classic graphite, Gold Standard, minimal, clinical teal, dark; none blue) or custom colors as CSS variables, dark mode following the device, corner radius, button style, per-field toggles (lab, lot, purity, date, sample type, PDF, verify, icon), PDFs in a new tab, an on-page viewer or download, and admin-only custom CSS (`Experience::clean_css()`). `assets/css/coa.css` loads only where certificates, badges or the library show; `assets/js/coa.js` (~1 KB) only for the viewer, the buy-box button in tab mode, or a variable product whose variations carry their own certificates (certificates follow the chosen variation).
- New: "View lab results" button under Add to cart, a "Lab tested" chip on shop and category cards, a product badge linking the product's own certificate, and optional testing questions and answers drawn from the certificate.
- New: `Receipts`. Each order line remembers its product's certificates at checkout (`_gsa_coas` item meta, classic and block checkout) and shows them as order-line details through `woocommerce_order_item_get_formatted_meta_data`: in WooCommerce emails and email customizers, on the thank-you and My Account order pages, the admin order screen, and PDF Invoices & Packing Slips. Lines without a snapshot (orders before 2.0, upsells added after checkout) use the product's current certificates; retracted certificates drop out. PDFs attach to chosen WooCommerce emails within a size limit. Optional My Account "Lab certificates" tab. `[gsa_order_coas]` for custom thank-you pages (order key or owner checked).
- New: `Email_Customer_COA` (WooCommerce email `gsa_customer_coa`, off by default) and `COA_Emails`: sent after the chosen status with an optional delay (Action Scheduler), again when a certificate arrives later for a product bought in the last 90 days, and on demand (Order actions). Through `wp_mail()`, so the store's SMTP plugin delivers it. Templates overridable in the theme.
- New: `Growth`. Badge wording ("Verified by Gold Standard Analytics", "Tested by Gold Standard", "Gold Standard Authentic") and style; `[gsa_trust_badge]` with an optional `rel`; draft results posts (never published by the plugin; links to the laboratory `rel="nofollow"`); one-click Lab results page.
- New: `Store_API`. Monitoring (opt-in) adds a health summary to check-ins and opens `GET /store/health`, `GET /store/coas` and `POST /store/command`, signed with the heartbeat secret over `<t>.<nonce>.<METHOD>.<route>.<body>`, 5-minute window, single-use nonces, 60 requests a minute. Commands: ping, verify_files and (with "Allow maintenance actions") heartbeat, sync_coas, sync_catalog, sync_statuses, refresh_updates, notice, clear_notice; `config` changes display settings only with "Allow display settings". Optional public `GET /coas` feed of public certificates.
- New: `Connectors`: blocks (certificates, library, trust badge, order certificates), Elementor widget, FunnelKit Automations merge tag `{{gsa_coa_links}}`, AutomateWoo variable `{{ order.gsa_coa_links }}`, `[gsa_coa_links]`, an order note "Lab certificates ready" for FunnelKit/AutomateWoo "Order note added" triggers, and actions `gsa_wc_coa_attached`, `gsa_wc_coa_retracted`, `gsa_wc_coa_email_sent`.
- New: certificate PDFs are fingerprinted (SHA-256) on arrival; monitoring reports changed or missing files.
- Fixed: the certificate's `issuedBy` now uses `https://www.goldstandardanalytics.com/#organization`, the @id the Gold Standard site publishes (it lacked the slash).
- Changed: private certificates can show a "Verify with key" button to the verification page.
- Changed: the footer badge uses the chosen wording and style (still `rel="sponsored nofollow"`).
- Changed: WordPress.org package: `scripts/build-woocommerce-plugin.sh` also writes `build/wordpress-org/` without the updater or the Update URI header. The direct download keeps both.

## 1.9.0

Connected stores and the Gold Standard directory (contract: `docs/VENDOR_ONBOARDING.md`):

- New: `Integration` (`includes/class-gsa-wc-integration.php`). `POST /integrations/heartbeat` with the saved key: `activated` (queued on activation and on the first admin load after an update, sent by WP-Cron), `settings_saved` (when settings are saved with the listing ticked, or once on untick, which sends `directory.listed: false`), `heartbeat` hourly (`gsa_wc_integration_heartbeat`, schedule self-healed on `admin_init`), `deactivated` (deactivation hook, 3 s) and `uninstalled` (`uninstall.php`, 3 s, unsigned). Hourly heartbeats are signed `X-GSA-Signature: t=<unix>,v1=<hmac>` over the exact body bytes with the issued `heartbeatSecret` (non-autoloaded `gsa_wc_heartbeat_secret`, bound to the key); a 401 `INTEGRATION_SIGNATURE_*` drops the secret and resends once as an unsigned `settings_saved` to rotate it. The body carries `sampleUrls` (up to 5 published product permalinks with a published certificate), certificate counts, backlink state and the directory choice. The answer (`integration`, `listing`, `onboarding`) is kept in `gsa_wc_integration_state`, ignored if the key changes.
- Gating: heartbeats go out only with a saved key and "List my store in the Gold Standard directory" ticked; `deactivated`/`uninstalled` also for a store that has a site id. `directory.listed` is omitted (unchanged) unless the box is ticked or was just unticked, so a store that never ticked it cannot withdraw a listing made on the website. A store whose last status was `removed` restarts with `activated` on the next save.
- New: `wp_head` prints `<meta name="gsa-site-verification" content="gss_…">` once the site id is known.
- New: while listed, the COA panel (product summary, product tab and `[gsa_coa_panel]`) renders `<a href="https://www.goldstandardanalytics.com/coa/<accession>" data-gsa-site="gss_…" class="gsa-verified-link">Verified by Gold Standard Analytics</a>` (the product's newest public GSA certificate, else `/verify`), with no `rel`. The library adds the same link to `/verify`. The attribution line, its nofollow option and the footer badge are unchanged.
- New: `[gsa_coa_library]` search (`gsa_q`), compound (`gsa_compound`) and lot (`gsa_lot`) filters and pagination (`gsa_page`; attributes `per_page`, default 25, and `search="no"`). JSON-LD covers the certificates on the page shown.
- New: `[gsa_coa_badge accession="…"]`.
- New: settings section "Gold Standard directory": connected-store status, site id, last check-in, site check and problems in plain words, listing status, the onboarding offer line, and **Check my store now** (`POST /integrations/check`).
- New: `Updater`. `Update URI: https://www.goldstandardanalytics.com/woocommerce`; `update_plugins_www.goldstandardanalytics.com` reads `GET /api/integrations/woocommerce/update` (12 h transient, 1 h after a failure; https only; package host must be goldstandardanalytics.com); `upgrader_pre_download` checks the package SHA-256 when the server gives one; `plugins_api` fills "View details".
- Changed: `API_Client::request_body()` sends a pre-encoded body unchanged (used for signing); `request()` is unchanged for callers.
- Changed: the settings save stores a new API key before sending the directory listing; before, the first save with a new key and the box ticked was refused for lack of a key.
- Changed: listing texts no longer promise a manual review; `suspended` has its own text. Privacy-policy text and readme External service describe the check-in, the site check and the update check.
- Changed: a certificate counts as public only when it says so, as on the website (`coa_listed_v1`). A record stored before 1.8.0 with no `is_public` flag, or an API result without `isPublic`, now counts as private: still shown, but never linked by accession, never attached by lot, copied to the Media Library under a random name, and left out of the backlink's certificate choice (the link then points to `/verify`). Before, a missing flag counted as public.
- Not changed: `POST /directory/listing` is still sent on save (it carries the categories the heartbeat does not).

## 1.8.3

- Changed: the "About … testing" link next to a certificate opens that sample type's own service page (`Public_Site::service_path`, for example `/services/peptide-testing`) instead of the `/services#slug` fragment of the services index.

## 1.8.2

Security review of 2026-10-23 (two low findings):

- Fixed: draft, pending, private or scheduled products (and variations of them) could appear through the `[gsa_coa_library]` table, the `[gsa_coa_panel product="…"]` shortcode and lot matching. All three now skip any product shoppers cannot see (`Product::is_storefront_visible`). Lot matching still lists such a product as a suggestion on the waiting list, and the certificate attaches on the next hourly run once the product is published.
- Fixed: a private certificate (`isPublic: false`) from this store's own order was copied to the Media Library as `gold-standard-analytics-coa-<accession>.pdf`, a name anyone could guess. Private copies now carry a random suffix. Whether such a certificate shows on the product page is unchanged (shown, never linked by accession, as in 1.8.0); lot matching still never attaches one. Copies made by earlier versions keep their names.

## 1.8.1

- Fixed: lot matching could publish a certificate the customer had kept private (`isPublic: false`) on the product page. Private certificates never attach by lot; they wait in the list for the merchant.
- Changed: stores that saved their settings before 1.8.0 never chose lot matching, so it stays off for them until the merchant turns it on. New installs start with it on.
- Fixed: a certificate for a console order placed under 1.7.x stayed on the waiting list when a webhook, a manual check or a Refresh reached it before the hourly run mapped the order. The order is now mapped before matching, and waiting certificates are retried by order as well as by lot.

## 1.8.0

Ordering from WordPress, checked against the live API contract:

- Fixed: the quote showed no price. The console read `totalDisplay`/`total`; the API returns `amount.cents`. Quotes now show the itemized line items and the total.
- Fixed: the Pay button never appeared. The payment link is `payment.hostedUrl` in the create-order response, not a field on `order`.
- Fixed: every peptide quote failed. The console sent every applicable test id, including `conformity`, which the API rejects (conformity is the `conformitySamples` count). The merchant now picks the tests, or a package whose tests are added for them.
- Fixed: an order without a lot failed. `sampleMetadata` entries need a lot or `matrixNotes`; each entry now carries notes naming the WooCommerce product and store, and a lot only when one was entered.
- Fixed: the "USDC (crypto)" option sent `usdc_erc20`, which the API does not accept (and on-chain payment needs a payer wallet). The console offers Mercury invoice and Stripe checkout; a contract test reads the server's enum so they cannot drift again.
- Fixed: the shipping label was never found. The endpoint answers `{ label: { labelUrl, ... } }`; the console read `url`. The label page now also shows tracking and the server's instructions.
- Fixed: the compound was a free-text box, so any spelling the catalog did not have was rejected. It is now a list of the category's compounds.
- New: one order can cover several products (one compound each), with an optional package, turnaround, conformity samples for peptides, and the sample requirements for the category.
- New: the ordering screen reads `GET /account` and says what would block an order: missing key permissions, unaccepted terms, no address on file, or a spent daily limit.
- New: "Order testing for this product" on a product's GSA Testing tab, with the number of certificates the product holds.
- New: the orders list shows a plain-language status, payment state and Pay button, tracking, label and packing slip, and the certificates published for each order. A Refresh button reads one order now; statuses also update from webhooks and hourly.

Certificates attach without manual work:

- Fixed: console orders stored no mapping, so their certificates were never attached and their status never updated. Every product on a console order now gets a mapping; certificates match by order and compound. Console orders placed with 1.7.x are mapped once on the next hourly run.
- New: certificates from orders placed outside the store (for example on goldstandardanalytics.com) attach when their compound and lot match exactly one product set up for testing. A compound alone never attaches. Everything else waits under "Certificates waiting for a product" on the settings screen, with matching products suggested and a one-click Attach. Setting the lot on a product later attaches a waiting certificate on the next hourly run.
- New: an hourly check of the newest published results catches any certificate a webhook missed, bounded to five downloads per run. "Check for new certificates" runs it on demand.
- Fixed: recurring events were scheduled only on activation, so an in-place update never added them. They are checked on admin page loads.
- Status webhooks for payment, label and transit read the order detail right away, so payment state and tracking do not wait for the hourly poll.

Links and markup on product pages:

- Certificate links read like "BPC-157 certificate of analysis GSA-2026-018901" and go to the canonical `https://www.goldstandardanalytics.com/coa/{accession}`, with the issuer and lot next to them. They are ordinary links: they point at the certificate itself, not a credit. The optional attribution line and footer badge are unchanged and still off until the merchant turns them on.
- Private certificates (`is_public: false`) are no longer linked by accession, in the panel, the library, or order emails; they only open with the key printed on the PDF.
- Each GSA certificate's Certification node has a stable `@id` on its certificate page and names the issuer by the same Organization `@id` the GSA site publishes. WooCommerce's Product markup now lists the certificates as `hasCertification`. The JSON-LD is encoded so no field can close the script tag.
- The `[gsa_coa_library]` table links each certificate to its page with the same descriptive text and shows lot and laboratory.

Other fixes:

- Fixed: creating GSA orders from a WooCommerce order showed an error after the orders were created. The code called `WC_Admin_Meta_Boxes::add_message()`, which does not exist; success notices now use the plugin's own notice.
- Fixed: uploading another laboratory's COA on the product screen did nothing, because the product form is not multipart. Upload errors are now reported.
- The packing slip ships to Gold Standard Analytics, 5151 Mitchelldale St A10, Houston, TX 77092.
- The product sync screen is translatable.
- Uninstall also removes product sync, directory and waiting-certificate data, and every queued webhook event (events with arguments were left behind before). Deactivation unschedules queued webhook events; their records stay pending and are processed after reactivation.
- The compound picker on the product screen is grouped by category.

## 1.7.0

- Fixed: saving the settings screen silently switched off the "Order Lab Testing" console, the store-sent COA links and the checkout opt-in. The form rendered them but the save handler did not read them, and saving rebuilds the whole settings record. Every on/off setting now comes from one list that the form, the save handler and the sanitizer share, with a test that keeps them in step.
- Merchant directory: tick "List my store" to ask Gold Standard to list your shop at goldstandardanalytics.com/vendors. It sends your store name, your store address and the categories you choose — nothing about products, certificates or customers — and Gold Standard reviews each request. Unticking withdraws the listing immediately.

## 1.6.0

- Certificates from other laboratories now carry schema.org Certification markup too, credited to the laboratory that issued them. Only GSA-issued certificates carry the GSA registry URL.
- Every certificate has its own anchor on the product panel and the [gsa_coa_library] page, so a single certificate can be linked directly.
- Attribution is never pre-ticked: saving the settings screen can no longer switch on a credit link the merchant did not choose. The site-wide footer badge is marked rel="sponsored nofollow"; the per-certificate links inside the COA panel are unchanged.

## 1.5.0

- Checkout block support: the customer COA opt-in now renders on stores that use WooCommerce's Checkout block (registered as an additional checkout field, WooCommerce 8.9+), with consent captured from the Store API. Classic checkouts keep the existing hooks, so the box never appears twice.
- Declares `cart_checkout_blocks` compatibility, clearing WooCommerce's incompatibility warning.
- "Verify" links now open the certificate itself. They previously pointed at `/coa-lookup?acc=…`, which redirected to a lookup page that reads the accession from the fragment only — so every shopper landed on an empty form.

## 1.4.0

- Opt-in product sync to GSA accounts and sample submission with a separate product-only key.
- Resumable product batches and safe reconciliation only after a complete snapshot.
- Runtime version corrected to match the release header.

## 1.3.1 — 2026-08-18 (security)
- Order console: deterministic idempotency key (no double-billing on double-submit); `testIds` sent correctly (was serializing "Array").
- No `wp_safe_redirect` to external hosts for payment/label (silently broke); label action scoped to the store's own orders.
- CSV exports neutralize formula-injection (`= + - @` prefixes).
- API-key hint masks all but last 4; audit-clear requires `manage_options`; uninstall clears `gsa_wc_audit_log` + `gsa_wc_console_orders`; audit log de-noised + cap raised to 2000.


## 1.3.0 — 2026-08-18
- In-WordPress testing-order console: product picker → live quote → order → hosted-checkout payment (Mercury / Stripe / crypto; no card data in WP) → shipping label + locally generated packing slip.
- Customer COA emails, two consented layers: store-sent verifiable GSA links on the store's own order emails, and consent-gated GSA-domain sending for checkout opt-ins (email shared with GSA only on opt-in, with consent timestamp).
- Audit log across orders, labels, and customer emails — admin viewer + CSV export; emails stored only as a one-way hash.
- Data boundary preserved: nothing leaves the store except opted-in customers' emails (for the sends they requested) and the merchant's own testing orders to the lab.
- PHP 8.4-safe fputcsv.


## 1.2.0 — 2026-08-18
- Manual certificates from any laboratory (per-product PDF upload + lab name/accession/compound/lot); labeled by lab, never linked into the GSA registry, excluded from Certification JSON-LD.
- Auto-tag products holding a published COA (configurable label); tag removed when the last certificate is retracted.
- Panel placement setting (summary / tab / none) + `[gsa_coa_panel]` shortcode + custom heading.
- Merchant-side CSV exports (testing orders, COA library) from the settings screen — capability + nonce checked, downloads to the merchant only.


## 1.1.0 — 2026-08-18
- Every displayed COA links to its permanent public-registry page (goldstandardanalytics.com/coa/{accession}) and a pre-filled Verify lookup.
- `[gsa_coa_library]` shortcode: store-wide indexable Lab Results page (product, compound, PDF, registry link per certificate).
- schema.org `Certification` JSON-LD emitted for displayed certificates (issuing lab + public certificate URL).
- Optional per-COA test-panel explainer links (merchant-controlled).
- Consent-gated attribution line + site-wide footer badge with optional `rel="nofollow"`; disabled until the merchant saves settings.
- Plugin URI updated to /woocommerce.


All notable changes to Gold Standard Analytics for WooCommerce are documented here.

## [1.0.1] - 2026-07-17

- Fixed the Additional tests field layout in current WooCommerce product admin screens.
- Improved the WordPress.org directory description, search terms, FAQs, and screenshot captions.

## [1.0.0] - 2026-07-17

- Added explicit administrator-controlled API connection and signed webhook registration.
- Added non-autoloaded, masked credential storage and optional `wp-config.php` key support.
- Added catalog caching and exact product/variation testing configuration with optional lot/batch.
- Added quote-first, idempotent GSA order creation from selected WooCommerce order lines.
- Added HPOS-compatible status synchronization and WP-Cron fallbacks.
- Added timestamped raw-body HMAC verification, event deduplication, and durable queued processing.
- Added fail-closed COA matching, authorized PDF retrieval, Media Library persistence, retraction handling, and storefront display.
- Added redacted opt-in logs, privacy-policy content, and uninstall cleanup.

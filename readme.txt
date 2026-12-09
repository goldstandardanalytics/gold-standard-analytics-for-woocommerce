=== COA Library – Certificates of Analysis for WooCommerce ===
Contributors: goldstandardanalytics
Tags: coa, certificate of analysis, lab results, product testing, peptide testing
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A COA library for WooCommerce: certificates of analysis from product testing, peptide testing and any third-party lab on product pages and receipts.

== Description ==

COA Library is a WooCommerce plugin for brands that publish third-party product testing results: peptides, supplements, cosmetics and other products tested by an independent laboratory. It puts each product's certificates of analysis (COAs) and lab test results where shoppers look for proof: on the product page, in a searchable COA library page, in order emails, on receipts and on invoices. Upload certificates from any laboratory, or connect a Gold Standard Analytics account so its certificates attach to the right product and lot on their own.

Everything below works with certificates from any lab and without an account or payment. An account adds the laboratory's own services: ordering tests and receiving its certificates automatically.

= How it works =

1. Upload a COA PDF on a product, with the laboratory name, certificate number, compound and lot.
2. The product page shows a "Certificates of analysis" panel with the PDF, the lab and the lot.
3. A COA library page lists every certificate in the store, searchable by product, compound and lot.
4. Each order line remembers the certificate of the product as it was bought, so receipts and order emails show the right lab results.

= For peptide, supplement and cosmetics brands =

* Peptide testing: show each lot's certificate with the laboratory and the lot next to the PDF, and the purity for certificates from Gold Standard Analytics.
* Supplement and cosmetics testing: publish potency, heavy metals or microbial results from any lab as a COA PDF, labelled with the lab and the lot.
* One certificate per product, per size or per lot: variable products can carry a certificate for each variation.

= Lab results on the product page =

* A certificates panel in the product summary, in its own product tab, or anywhere with a block, an Elementor widget or the [goldstan_coa_panel] shortcode.
* Four layouts (cards, list, table, compact), color presets or your own colors, dark mode, corner radius and button style. A live preview shows changes as you make them.
* Choose what each certificate shows: laboratory, lot, purity, date, sample type, PDF and verification buttons. Open PDFs in a new tab, in a viewer on the page, or as a download.
* Variable products: each variation can have its own certificate, and the panel follows the shopper's choice.
* Optional: a "View lab results" button under Add to cart, a "Lab tested" chip on shop pages, and short questions and answers drawn from the certificate.

= A COA library page for your store =

* One page listing every certificate of analysis in the store, searchable by product, compound and lot. Create it with one click on the Growth tab, or place the block or the [goldstan_coa_library] shortcode on any page.
* Each certificate is described with schema.org Certification markup, credited to the laboratory that issued it, and added to WooCommerce's product markup.
* Optional JSON feed of your public certificates.

= Product certificates on receipts and in emails =

* Certificates under each order line in WooCommerce order emails, on the thank-you page, in My Account, on the admin order screen, and on PDF invoices and packing slips (PDF Invoices & Packing Slips for WooCommerce).
* Attach certificate PDFs to the WooCommerce emails you choose, within a size limit you set.
* A "Certificates of analysis" customer email: after the order status you choose, again when a certificate arrives after the purchase, and on demand from the order screen. It is a WooCommerce email, so it uses your email template and your SMTP plugin delivers it.
* A "Lab certificates" tab in My Account listing every certificate for what the customer bought.

= Works with =

* WooCommerce block and classic checkout, High-Performance Order Storage (HPOS).
* FunnelKit ([goldstan_order_coas] on thank-you pages, {{goldstan_coa_links}} in FunnelKit Automations), CartFlows, AutomateWoo ({{ order.goldstan_coa_links }}), Elementor and the block editor.
* An order note "Lab certificates ready" when a certificate arrives for an order, and the actions goldstan_coa_attached, goldstan_coa_retracted and goldstan_coa_email_sent.

= Gold Standard Analytics laboratory (optional) =

Gold Standard Analytics is an independent analytical laboratory in Houston, Texas. With an account you can also:

* Order testing for your products from WordPress (WooCommerce > Order Lab Testing) and pay on Gold Standard's own page. No card details are entered in WordPress.
* Have each certificate attach to its product when the laboratory publishes it, checked against the order, compound and lot.
* Link each certificate to its page at goldstandardanalytics.com, where anyone can check it.
* Ask to be listed in the Gold Standard directory of tested vendors, and let Gold Standard monitor that your certificates keep showing (each opt-in).

= Links, credits and privacy =

* The plugin adds no links or credits to your store on its own. Attribution, badges, the footer badge and the "Verified by Gold Standard Analytics" link are each off until you tick them, and nothing depends on them.
* A certificate from Gold Standard links to its own page at the laboratory, where shoppers can verify it. You can turn these links off.
* No remote fonts, images or scripts on your storefront, no tracking, and nothing is sent anywhere until you connect an account.
* Results posts are always drafts for you to review.

== Installation ==

1. Install and activate WooCommerce.
2. In WordPress, go to Plugins > Add New Plugin, search for "COA Library", then install and activate it. Or upload the zip with Upload Plugin on the same screen.
3. Open Products, edit a product and scroll to "Certificates of Analysis — any laboratory". Enter the laboratory name, certificate number, compound and lot, choose the PDF and update the product. The certificate now shows on the product page.
4. Open WooCommerce > Gold Standard Analytics. On the Appearance tab choose the layout, colors and fields; the preview shows the result.
5. On the Growth tab, select "Create the Lab results page" to publish your COA library page.
6. On the Emails and receipts tab, choose where certificates appear after a purchase and turn on the "Certificates of analysis" email if you want it.

To connect a Gold Standard Analytics account (optional): on the Connection tab paste your gsa_live_ API key (Account > Developer at goldstandardanalytics.com), select Save settings, then Connect and register webhook. Set each product's compound and lot under Product data > GSA Testing.

WP-Cron must run for scheduled emails and certificate checks. On low-traffic sites, set up a real cron job for wp-cron.php.

== Frequently Asked Questions ==

= Can I show peptide testing COAs? =

Yes. Upload the COA PDF on the peptide product with the laboratory, certificate number, compound and lot; the panel shows the lab and the lot next to the PDF. Each size or lot of a variable product can have its own certificate. Peptide testing COAs from Gold Standard Analytics attach on their own and also show the purity.

= Does it work with product testing results from any lab? =

Yes. Certificates from any third-party testing laboratory work without an account and without payment: the product panel, the COA library page, emails, receipts and invoices. Each one is labelled with the laboratory that issued it.

= How do I show a certificate of analysis on a WooCommerce product page? =

Edit the product, scroll to "Certificates of Analysis — any laboratory", enter the laboratory name and upload the COA PDF. The panel appears in the product summary. To move it, choose Product tab or Nowhere on the Connection tab and place the block or [goldstan_coa_panel] where you want it.

= How do I make a COA library page? =

On the Growth tab select "Create the Lab results page", or add the COA library block or [goldstan_coa_library] to any page. It lists every certificate in the store with search by product, compound and lot.

= Do I need a Gold Standard Analytics account? =

No. Certificates from any third-party testing lab work without an account and without payment: the panel, the COA library, emails, receipts and invoices. An account only adds the laboratory's services: ordering tests from WordPress and certificates that attach themselves.

= Does the plugin add links to my site? =

Only links you turn on. Attribution, badges, the footer badge and the "Verified by Gold Standard Analytics" link are off by default. A Gold Standard certificate links to its own page at the laboratory so shoppers can verify it; you can turn that off under Public verification links.

= Does activating the plugin contact anyone? =

No. Activation creates local settings only. Nothing is sent until an administrator saves an API key and connects, and the directory listing and monitoring each need their own opt-in.

= Can I email customers their lab results? =

Yes. Turn on the "Certificates of analysis" email on the Emails and receipts tab. It is sent through WordPress's mailer, so your SMTP plugin delivers it. You can also attach the PDFs to WooCommerce's own order emails.

= Can certificates appear on invoices and packing slips? =

Yes, with PDF Invoices & Packing Slips for WooCommerce: tick "On PDF invoices and packing slips" on the Emails and receipts tab.

= What if the certificate is not ready when the customer buys? =

The customer gets the certificates email when it arrives (for purchases in the last 90 days), and the order gets a "Lab certificates ready" note that FunnelKit Automations or AutomateWoo can use as a trigger.

= Will it slow my store down? =

No. It adds one small stylesheet only on pages that show certificates, a small script only where it is needed, and no remote requests on your storefront.

= Is the product SKU used as the lot? =

No. Lot is its own field. When set, a Gold Standard certificate must match it exactly before it attaches.

= Where is the API key stored? =

In its own option that is not loaded on every page, masked on screen and never shown again. You can also define GOLDSTAN_API_KEY in wp-config.php.

= I used [gsa_coa_panel] or [gsa_coa_library] before version 2.1. Do they still work? =

Yes, on stores updated from an earlier version. The current names are [goldstan_coa_panel], [goldstan_coa_library], [goldstan_coa_badge], [goldstan_trust_badge], [goldstan_order_coas] and [goldstan_coa_links].

= What happens on uninstall? =

The plugin removes its settings, credentials, mappings, certificate data on products and order lines, queued tasks, and the certificate PDFs it downloaded from Gold Standard. Your posts and pages stay. A store connected to Gold Standard sends one "uninstalled" notice first so a directory listing is paused.

== Screenshots ==

1. A peptide testing certificate of analysis on a WooCommerce product page: lab, lot, purity, PDF and verification buttons, and the "View lab results" button.
2. The COA library page: every product testing result in the store, searchable by product, compound and lot.
3. Appearance tab: layouts, color presets, fields and how PDFs open, with a live preview.
4. Emails and receipts tab: the certificates email, receipts, invoices and PDF attachments.
5. Lab certificates under each order line on the customer's order confirmation.
6. Product screen: add a certificate of analysis from any third-party testing laboratory.

== External services ==

This plugin can connect to Gold Standard Analytics (https://www.goldstandardanalytics.com), the laboratory that issues the certificates. Nothing is sent until an administrator saves a Gold Standard API key and chooses to connect, and each feature below sends data only while it is turned on. Certificates from other laboratories never leave the store.

* Service: Gold Standard Analytics Agent API, https://www.goldstandardanalytics.com/api/v1/agent
* Terms of service: https://www.goldstandardanalytics.com/terms
* Privacy policy: https://www.goldstandardanalytics.com/privacy

What is sent, and when:

* Connect and register webhook (button): the API key, the store's webhook URL (https://YOUR-SITE/wp-json/gold-standard-analytics/v1/webhook) and the events it wants (order.created, order.status_changed, order.cancelled, coa.published, coa.retracted). Gold Standard then sends signed events to that URL.
* Catalog and certificates (while connected): reads the testing catalog, order statuses, shipping labels and published results; downloads published certificate PDFs from the HTTPS address the API returns (which may be Gold Standard's storage provider) into your Media Library.
* Ordering testing (when you place an order): selected categories, compounds and tests, turnaround, optional lot, product and variation names and IDs, quantities and a site-derived reference.
* Customer certificate email from Gold Standard (checkout opt-in, off by default): the customer's email address, order number, certificate numbers and consent time, only for customers who tick the box.
* Product sync (WooCommerce > GSA Product Sync, separate key, off by default): products enabled for testing, with IDs, names, SKUs, URLs, attributes, chosen tests and lots. No customer, order or payment data.
* Directory listing and monitoring check-ins (only while "List my store in the Gold Standard directory" or "Share this store's health with Gold Standard" is on): hourly, after settings are saved, when "Check my store now" is selected, after activation or an update, and on deactivation or uninstall. They carry the store address, platform and plugin versions, certificate counts, up to five product page addresses that show a certificate, the directory choice and store name, whether the optional "Verified by" link is on, and with monitoring, a health summary (certificate counts and file fingerprints, scheduled tasks, which related plugins are active) and the address of this store's signed API. Hourly check-ins are signed (HMAC-SHA256) with a secret Gold Standard issues to the store. While listed, pages carry an invisible gsa-site-verification meta tag.
* Site check (directory listing): Gold Standard's server loads your home page and up to three product pages, as any visitor would, to find the verification tag.
* Store monitoring (opt-in): Gold Standard may call this store's signed API (/wp-json/gold-standard-analytics/v1/store/...) to read the same health summary and the certificate list, and, only if you allow each, run maintenance actions or change certificate display settings. Requests must be signed with the store's secret within five minutes and each works once. No customer, order or payment data is available through it, and it cannot change code or plugins.

The copy of this plugin downloaded directly from goldstandardanalytics.com (not the WordPress.org copy) also asks goldstandardanalytics.com about twice a day whether a newer version exists, sending only its version number.

A developer can point the plugin at another API address with the goldstan_api_base_url filter; that changes where the data above is sent.

== Privacy ==

The plugin suggests privacy-policy text under Settings > Privacy. Review it against your own practices. Customer data never goes to Gold Standard Analytics unless a customer ticks the optional checkout box to receive certificates from Gold Standard. Email addresses in the plugin's activity log are stored only as a one-way hash.

== Source code ==

The plugin's source code is public at https://github.com/goldstandardanalytics/gold-standard-analytics-for-woocommerce. Each release there is the same package as on WordPress.org.

== Changelog ==

= 2.1.1 =
* Readme and listing improvements; source code link.

= 2.1.0 =
* Changed: the plugin is now called "COA Library – Certificates of Analysis for WooCommerce" in the plugin directory.
* Changed: every setting, option, scheduled task, shortcode, script and style uses the goldstan_ prefix. Existing settings, certificates and order data move automatically on the first load after the update, and [gsa_coa_panel], [gsa_coa_library] and the other old shortcode names keep working on updated stores.
* Changed: the "Verified by Gold Standard Analytics" link is now its own setting, off by default; the directory listing no longer adds it. A store that was listed before keeps the link it agreed to and can untick it under Attribution. Links to Gold Standard's testing pages next to a certificate are off by default on new installs.
* Changed: plugin notices show only on the plugin's own screens.
* Changed: output is escaped where it is printed; structured data and styles load through WordPress's script and style functions.
* Changed: the API key constant in wp-config.php is GOLDSTAN_API_KEY (GSA_WC_API_KEY still works).

= 2.0.0 =
* New: Appearance tab: four layouts, color presets or your own colors, dark mode, corner radius, button style, choice of details, PDF viewer, custom CSS, live preview.
* New: certificates under each order line in emails, on thank-you and My Account pages, the admin order screen and PDF invoices; PDF attachments for chosen emails; My Account "Lab certificates" tab.
* New: "Certificates of analysis" customer email (WooCommerce email, through your SMTP plugin), with delay, late sending when a certificate arrives after purchase, and resend from the order screen.
* New: "View lab results" button, "Lab tested" chip on shop cards, product trust badge with three wordings and styles, testing questions and answers, certificates that follow the chosen variation.
* New: blocks, Elementor widget, [gsa_order_coas], [gsa_coa_links], [gsa_trust_badge], FunnelKit Automations merge tag, AutomateWoo variable, "Lab certificates ready" order note and developer actions.
* New: draft results posts, one-click Lab results page, public certificate feed.
* New: opt-in store monitoring with a signed API, certificate file fingerprints and opt-in maintenance actions.
* Fixed: certificate markup now names the laboratory with the same identifier as goldstandardanalytics.com.

= 1.9.0 =
* New: Gold Standard directory for stores. Ticking "List my store in the Gold Standard directory" connects the store: the plugin checks in hourly (signed), when settings are saved, after activation or an update, and on deactivation or uninstall. The settings screen shows the connected store's status, site id, last check-in, the site-check result and problems in plain words, the listing, and the $49.99 onboarding test when it applies, with a "Check my store now" button.
* New: while listed, product pages that show a certificate carry a followed "Verified by Gold Standard Analytics" link (with the store's site id) and pages carry a gsa-site-verification meta tag. Nothing appears unless the box is ticked.
* New: [gsa_coa_library] search, compound and lot filters, and pages; [gsa_coa_badge accession="…"] shortcode.
* New: updates from goldstandardanalytics.com (Update URI), cached 12 hours, https only, SHA-256 checked.
* Changed: directory listings no longer wait for a manual review; they publish once the store is verified and has a public certificate.
* Fixed: the first save with a new key and the listing ticked sent the listing before the key was stored, so it was refused.

= 1.8.3 =
* Changed: the "About … testing" link next to a certificate opens that sample type's own service page (for example /services/peptide-testing) instead of the services index.

= 1.8.2 =
* Certificates on a product shoppers cannot see (draft, pending, private or scheduled, or a variation of one) are left out of the [gsa_coa_library] table, and [gsa_coa_panel product="…"] shows nothing for such a product.
* Lot matching attaches only to published products. A draft with the same lot is still suggested on the waiting list, and the certificate attaches on the next hourly run after you publish the product.
* A private certificate's PDF copy in the Media Library gets a random file name, so it cannot be found from the accession number.

= 1.8.1 =
* Lot matching never publishes a certificate the customer kept private; it waits for you instead.
* Stores that saved their settings before 1.8.0 keep lot matching off until they turn it on, so nothing attaches to a product they did not choose.
* Certificates from console orders placed under 1.7.x attach as soon as their order is mapped, even when a webhook or a manual check reaches them first.

= 1.8.0 =
* Fixed: ordering from WordPress. The quote showed no price, the Pay button never appeared, peptide quotes were rejected, an order without a lot was rejected, the crypto option could never succeed, and the shipping label was never found. The console now sends and reads what the GSA API actually uses.
* New: order several products in one GSA order, with tests or a package chosen from the catalog, an itemized quote, payment by invoice or card, and status, tracking, label, packing slip and certificates in one list. "Order testing for this product" on the product's GSA Testing tab.
* New: certificates from orders placed on goldstandardanalytics.com attach when compound and lot match exactly one product; others wait in a list with one-click attach.
* New: hourly check for certificates a webhook missed, and console orders now update their status and attach their certificates.
* Certificate links name the compound and accession, private certificates are no longer linked to a page they cannot open, and WooCommerce's Product markup now lists each certificate as hasCertification.
* Fixed: uploading another lab's COA on the product screen silently did nothing; creating orders from a WooCommerce order showed an error after succeeding.
* Packing slip ship-to address corrected to 5151 Mitchelldale St A10, Houston, TX 77092.
* Product sync screen is now translatable; uninstall also removes product sync, directory and waiting-certificate data.

= 1.7.0 =
* Fixed: saving the settings screen could silently switch off the ordering console, the COA links in your order emails, and the checkout opt-in. All settings now save together, with a test that keeps the form and the saver in step.
* New: ask to be listed in the public Gold Standard merchant directory. Sends only your store name, address and chosen testing categories; reviewed before it appears; untick to withdraw immediately.

= 1.6.0 =
* Certificates from any laboratory now emit schema.org Certification markup, credited to the issuing laboratory — your other-lab COAs become machine-readable too. Only GSA-issued certificates link to the GSA registry.
* Each certificate gets its own anchor on the product panel and the library page, so you can link a customer to one certificate.
* Attribution links are strictly opt-in and never pre-selected, and the optional site-wide footer badge is marked sponsored.

= 1.5.0 =
* The customer COA opt-in now works on stores using the WooCommerce Checkout block, registered as an additional checkout field (WooCommerce 8.9 or newer). Stores on the classic checkout are unchanged, and the opt-in never renders twice.
* Declares compatibility with cart and checkout blocks, so WooCommerce no longer reports the plugin as incompatible.
* Fixed: "Verify" links now open the certificate on goldstandardanalytics.com instead of an empty lookup form.

= 1.4.0 =
* Add opt-in, product-only synchronization to the GSA account and sample picker. Separate scoped key, resumable batches, safe removal reconciliation, and connection status.
* Align the runtime version with the plugin release.

= 1.3.1 =
* Security hardening from a full audit: order console now uses a deterministic idempotency key (a double-submit can no longer create two billable orders); testing-order and shipping-label flows no longer rely on wp_safe_redirect to external hosts; the shipping-label action verifies the order belongs to this store.
* CSV exports (COA library, testing orders, activity log) neutralize spreadsheet formula-injection prefixes.
* API-key hint now reveals only the last 4 characters; clearing the activity log now requires full admin (manage_options); uninstall removes the activity log and console-order options; the audit log no longer floods with per-email events and holds more history.


= 1.3.0 =
* In-WordPress testing-order console (WooCommerce → Order Lab Testing): product picker, live quote, order, and hosted-checkout payment (Mercury / Stripe / crypto) — no card data handled by WordPress — plus shipping-label retrieval and a locally generated packing slip.
* Customer COA emails: store-sent verification links added to your own order emails, and an opt-in for GSA to email the certificate from its own domain (consent captured and logged; customer email shared with GSA only on opt-in).
* Audit log of orders, labels, and customer emails, viewable in admin and exportable as CSV; email addresses stored only as a one-way hash.
* PHP 8.4 compatibility: explicit fputcsv arguments.


= 1.2.0 =
* Manual certificates from any laboratory: upload COA PDFs per product with lab name, accession, compound, and lot. Clearly labeled; only GSA-issued certificates carry public-registry verification links and Certification JSON-LD.
* Auto-tagging: optionally tag products holding a published COA (custom label), removed on retraction of the last certificate.
* Panel placement (summary / tab / manual) with the new [gsa_coa_panel] shortcode, and a customizable panel heading.
* Merchant-side CSV exports of testing orders and the COA library (capability- and nonce-protected, downloads only to the store admin).


= 1.1.0 =
* Every displayed COA now links to its permanent page in the Gold Standard Analytics public registry and to a pre-filled verification lookup.
* New [gsa_coa_library] shortcode: a store-wide, indexable Lab Results page of every published certificate.
* New schema.org Certification JSON-LD on COA surfaces citing the issuing laboratory and public certificate URL.
* New optional test-panel explainer links per COA (merchant-controlled).
* New merchant-controlled attribution line and site-wide verification footer badge, with an optional rel="nofollow"; both are consent-gated on the settings screen and disabled until saved.


= 1.0.1 =
* Improves the WooCommerce product-testing field layout for current admin styles.
* Adds merchant-focused directory copy, search terms, FAQs, and screenshot captions.

= 1.0.0 =
* Initial WordPress.org-compatible release.
* Adds intentional connection, catalog sync, exact product/variation configuration, idempotent quote/order creation, signed webhook processing, status polling, and fail-closed local COA publishing.

== Upgrade Notice ==

= 2.1.1 =
Readme and listing improvements, and a link to the public source code. No code changes.

= 2.1.0 =
New name in the plugin directory, goldstan_ names for everything the plugin stores (moved automatically), and the "Verified by" link as its own opt-in.
= 2.0.0 =
Certificates on receipts, emails and invoices, a certificates email, four layouts with colors and a live preview, badges, blocks, Elementor, FunnelKit and AutomateWoo, and opt-in store monitoring.

= 1.9.0 =
Gold Standard directory: connected-store check-ins, the "Verified by" link for listed stores, library search, and updates from goldstandardanalytics.com.

= 1.8.3 =
Certificate panels link each sample type to its own service page.

= 1.8.2 =
Certificates no longer appear for unpublished products in the COA library, the panel shortcode or lot matching, and private certificate PDFs get unguessable file names.

= 1.8.1 =
Private certificates are never attached by lot match, and lot matching stays off for existing stores until you turn it on.

= 1.8.0 =
Ordering from WordPress works end to end, and certificates from orders placed on goldstandardanalytics.com can attach automatically. Check the key permissions listed on the settings screen.

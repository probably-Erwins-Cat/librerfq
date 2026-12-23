# LibreRFQ

<img src="docs/images/logo.png" alt="LibreRFQ logo" width="460">

LibreRFQ adds requests for quotation and PDF offers to WooCommerce. Customers can request quantities beyond available stock, and shop staff can prepare, revise and send offers before creating a WooCommerce order.

## Who LibreRFQ is for

LibreRFQ is designed for small and independent shops that regularly sell made-to-order products, work with limited inventory, or need to accommodate larger quantities and individually agreed lead times. It supports shops that combine everyday online sales with quotation-based orders, including sales to schools, institutions and businesses.

The goal is to make a practical quotation workflow accessible to small businesses and keeping the financial overhead light. **LibreRFQ will remain free to use and open source forever.** All features are available free of charge under the GPL, and contributions to development are entirely voluntary.

**Release candidate 1.0.0-rc.1** — local integration and browser tested. Complete acceptance testing with the live shop's configuration before enabling automatic offers.

See the [illustrated quick-start manual](docs/MANUAL.md) for a step-by-step guide to configuring the plugin, receiving requests, preparing offers and transferring accepted quotations to WooCommerce.

[![Support LibreRFQ on Ko-fi](https://img.shields.io/badge/Ko--fi-Support%20LibreRFQ-FF5E5B?logo=ko-fi&logoColor=white)](https://ko-fi.com/probably_erwins_cat)

If LibreRFQ is useful to you, you can support its continued development with a voluntary contribution on Ko-fi.

## Installation

- WordPress 6.5 or later, WooCommerce, 64-bit PHP 8.1 or later.
- Tested locally with WordPress 7.2, WooCommerce 11.4.1 and PHP 8.2.
- Upload the plugin ZIP under Plugins → Add New → Upload Plugin, then activate it for the individual site.
- Set up WooCommerce products, currency, taxes, shipping zones and payment methods.
- Configure LibreRFQ → Numbering, Quote layout and Quote delivery before the first real request. Enable automatic offers only after testing the manual workflow.
- Configure WordPress mail delivery and verify incoming requests and PDF attachments in a test mailbox.

The plugin includes tFPDF with embedded Unicode fonts and requires no separate paid PDF or quotation service.

## Workflow

1. Customers request an offer from their cart or collect products in a quote list, including quantities exceeding stock. Staff can also create requests manually.
2. LibreRFQ stores the request and its contact, address and item snapshot. Online submissions send acknowledgments to the customer and shop.
3. In **Requests**, review the inquiry, use **Edit contact** to correct contact details and addresses, create a draft offer and adjust quantities, prices, discounts, VAT, shipping and terms. Contact changes propagate to editable drafts and new revisions. Changes to address locations require reviewing tax and shipping again. Use the language tabs to enter translated terms and product names. Missing required fields link directly to their controls. Save the draft and review its totals before finalizing.
4. Finalize the offer to lock its contents. Generate German and English PDFs, select either or both for delivery, and send them through customer communication. German and English PDFs plus any additional languages selected at first issue are archived for later access and resending. A new revision is needed to issue a previously unarchived language.
5. For negotiated changes, create a new revision. The original request reference remains stable and each revision gets its own offer number. Finalized revisions retain the contact details and commercial terms recorded at finalization.
6. Customers can accept or decline a sent offer through a signed link in the offer email or their account. The decision is permanent for that revision; both parties receive a notification. After acceptance, use **Create WooCommerce order** to transfer the agreed items, quantities, prices, taxes and shipping directly into a linked WooCommerce order with pending payment status. Customers can then pay through WooCommerce's order payment page using the available payment methods, after staff shares the payment link or sends the order details. Registered customers with an assigned order can also use the payment option in their account. Continue accounting and fulfillment in WooCommerce and the shop's existing tools. See [Paying for orders](https://woocommerce.com/document/managing-orders/paying-for-orders/).

## Payment options, including purchase on invoice

LibreRFQ's order handoff supports your WooCommerce payment workflow, including online payment gateways, bank transfer and purchase on invoice. This is especially useful for schools, public institutions and business customers who need an invoice with an agreed payment term.

An accepted offer can be converted into a WooCommerce order for purchase on invoice. You can issue an invoice using your existing invoicing workflow, agree on a payment term with the customer and record payment when it arrives. WooCommerce supports [direct bank transfer](https://woocommerce.com/document/bacs/) and can be extended with a dedicated "Pay by invoice" checkout option. This makes LibreRFQ particularly suitable for institutional and business customers who purchase through established procurement processes.

## Configuration

- **Numbering:** configurable prefixes, date components, separators, sequence mode and revision suffix. A seeded permutation offers unique identifiers without exposing sequential request counts. The seed is locked after allocation. References are identifiers, not access credentials.
- **Quote layout:** seller information, logo, paper size (A4, US Letter, US Legal), colors, repeated header and footer, page numbering and bilingual PDF previews. Tables include net, VAT and gross totals.
- **Quote delivery:** notification address, bilingual standard terms, validity and automatic offer eligibility by shipping country. Choose all allowed countries, an inclusion list or an exclusion list.

- **Email templates:** customize subjects and message text for customer acknowledgments, shop notifications, quote delivery and status updates in German and English. Placeholders include {shop}, {name}, {reference} and (for status updates) {status}. Empty fields use the defaults. Structured request details and offer PDFs are attached as usual.
- **Product rules:** in Products → Edit product → Product data → General, choose automatic button, shortcode placement, or disabled. Variations inherit the parent product rule. Products with no explicit setting inherit their nearest configured product category; for conflicting assigned categories, disabled takes precedence over shortcode and automatic display. Explicit product settings take precedence. Disabled products are omitted from online quote requests, remain available for normal purchase, and can still be included in manual admin requests.
- **Shortcode:** use [librerfq_request] in a product template for the current product, or [librerfq_request product_id="123"] on a page for a specific product. Set the product to shortcode placement to suppress its automatic product-page button. Without a product on a regular page, the shortcode links to the cart request form.

- **Customer account:** signed-in customers who submit a request with their account email can view the request and previously sent PDF revisions in My account → My quotations. Existing or guest inquiries can be linked by staff after identity verification. Account and email authorization are checked on each download. Account links are installation-specific and are not exported with JSON.
- **Expiry reminders:** under Quote delivery, optionally enable one automatic reminder per latest sent offer, 1–30 days before expiry. The hourly WordPress Cron checks active offers at least 24 hours after delivery, skips expired, closed, superseded or converted offers, and logs one attempt per revision. Reminder subject and body are editable under Email templates. Failed attempts are recorded in delivery history for manual review. WordPress Cron must be working on the live site.

- **Quote editor:** add or remove catalogue items, or enter free lines such as services. A service-only manual inquiry is supported. Quote drafts may contain prices or taxes still to be entered; the finalization check requires complete values. Free lines use manually agreed prices and tax classes. Confirm availability manually before transferring them to WooCommerce, where they are independent product line items without a catalogue product ID.
- **Quote buttons:** customize button and hint text by language, optional hint visibility and background, text and hover colors in LibreRFQ → Quote buttons. Default colors and translated labels are used unless customized.
- **Online decisions:** the email link includes the public offer reference and a signed token. It is a bearer link and should be shared only with authorized decision makers. GET requests display the confirmation screen; a POST with explicit confirmation records the decision. Expired, superseded or converted offers reject new decisions. Timely recorded acceptances can still be transferred after expiry. Decided offers are skipped by reminders. Declined offers require a new revision before order handoff. Customer decisions are included in full JSON exports and privacy records. Links are site-specific; resend after migration if necessary.

## Automatic offers

Automation is optional and disabled by default. It requires configured WooCommerce taxes, eligible shipping countries and complete German and English terms. Requests with insufficient or uncertain stock, additional customer messages, unsupported or ambiguous tax or shipping calculations require manual review.

The calculator handles supported WooCommerce flat rates and unconditional free shipping. Review coupons, complex tax setups, carrier rates and other extensions manually. Automatic offers use the request language and do not reserve stock. Staff must recheck availability when accepting an offer and creating the order.

## Data exchange and backups

Use the full JSON export for transferring requests and quote revisions between installations. The current envelope uses schema librerfq.requests, version 1.3. Older formats 1.0, 1.1 and 1.2 remain supported. Identical records are skipped; explicit correction mode preserves the previous request snapshot. Import does not send emails or create WooCommerce orders. An existing order reference is retained for review.

CSV exports inquiry lines in UTF-8 with BOM and semicolon separators for spreadsheets. Reduced exports omit contact data, free text and quote revisions.

Full exports contain personal data and issued documents. Store them securely. For a complete backup, include the WordPress database, options, media and all LibreRFQ tables. Full JSON includes request corrections, communication history, reminder attempt state issued language PDFs and recorded customer decisions. Customer and local order IDs are installation-specific. Imported successful communication and pending reminders retain their ordinary behavior if automation is enabled. Deactivation and removal retain stored data.

## Integrations

Offers transfer into WooCommerce through its CRUD API. New orders retain the agreed quantities, amounts, tax, shipping, account binding, customer reference, locale and quote snapshot using the private order metadata keys _librerfq_request, _librerfq_quote, _librerfq_terms, _librerfq_customer_reference, _librerfq_locale and _librerfq_quote_snapshot and _librerfq_request_message. A WooCommerce-calculated shipping method and instance ID are also retained when available. An uncertain or insufficient stock check requires explicit shop-staff confirmation; this does not reserve stock. Order creation does not initiate payment or fulfillment.

WordPress action hooks expose stable identifiers after the respective operation:
- librerfq_request_created (request ID)
- librerfq_quote_finalized (quote ID)
- librerfq_message_sent (request ID, quote ID or 0, message kind, success boolean)
- librerfq_order_created (WooCommerce order ID, request ID, quote ID)
- librerfq_quote_decided (request ID, quote ID, accepted or declined)

Trusted PHP extensions may retrieve the corresponding records with LibreRFQ\Requests::find and LibreRFQ\Quotes::find. No public REST endpoints expose customer records. A plugin may supply translated catalog labels using the librerfq_product_name filter (original name, product/variation ID, locale), and additional locale keys with librerfq_supported_languages. Hooks are synchronous notifications, so consumers should maintain their own idempotency and background jobs if needed.

## Translation contributions

The languages directory includes the gettext template (librerfq.pot), German editable PO catalog and compiled MO file. Create or edit a locale catalog in WordPress-compatible gettext tooling, compile it to librerfq-LOCALE.mo, and place it in the plugin languages directory or WordPress wp-content/languages/plugins. Use WP-CLI i18n make-pot to regenerate the template when adding source strings. Shop-specific text is kept in the plugin's editable templates and quote snapshots.

## Privacy and limitations

WordPress personal-data export and erasure integration and basic rate limiting are included. Issued offers, linked orders and corrected requests require individual review before erasure. Shop operators must decide applicable retention periods, customer notices and commercial terms.

The interface uses the WordPress Gettext system. German translations are included alongside the English source strings. Add further WordPress translation catalogs using the librerfq text domain. The offered document languages expand to installed locales and recognized catalogs. Quote drafts provide language-specific fields for negotiated terms and product names; untranslated terms are explicitly marked as original language. Unicode PDFs embed Latin, Greek, Cyrillic and common Chinese/Japanese characters. The current renderer requires additional support for bidirectional or complex-script shaping, Korean and uncommon supplementary-plane characters. Unsupported characters cause document generation to fail. HPOS and legacy WooCommerce order storage passed local fixture testing. Compatibility with arbitrary themes, third-party checkout, multilingual, shipping and accounting extensions requires further testing. Local browser workflows and delivery to a local test mailbox passed testing. Live mail, cron, taxes, shipping and payment remain deployment checks.

Before live operation, test mobile and desktop cart flows; guest inquiries beyond stock; both confirmation emails; PDF content and delivery in both languages; manual corrections and revisions; automatic offer eligibility; JSON roundtrips; and an accepted offer transferred into a WooCommerce order using real shop tax and shipping settings. Verify subsequent payment, inventory and fulfillment workflows separately.

## License

Copyright (C) 2026 LibreRFQ contributors. LibreRFQ's original source code and project documentation are provided under GPL-2.0-or-later. See [LICENSE](LICENSE). The project logo is an original generated asset included with the documentation. The bundled tFPDF library is distributed under LGPL 2.1, and the fonts retain their respective licenses. See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for sources, copyright notices and modifications.

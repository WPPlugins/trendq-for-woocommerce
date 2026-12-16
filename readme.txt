=== TrendQ for WooCommerce ===
Contributors: trendq
Tags: woocommerce, trends, analytics, merchandising, forecasting
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 10.8
WC tested up to: 11.3
Stable tag: 1.4.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to TrendQ for private trend analysis, demand intelligence, and weekly merchandising recommendations.

== Description ==

TrendQ for WooCommerce is the free connector for the hosted TrendQ merchandising intelligence service. It securely mirrors product, variation, inventory, and privacy-minimized order-line data into TrendQ, then displays trends, reports, and recommendations in native WordPress Admin screens.

TrendQ at https://trendq.app is operated by CognaLabs Studio (https://cognalabs.com), which develops and maintains this official connector. This plugin is independently developed and is not affiliated with or endorsed by WooCommerce or Automattic.

The connector is free and open source. Using the TrendQ service requires an account and a paid subscription after the 14-day trial; there is no permanent free service tier. Pricing is based on the number of active product variants and is shown before checkout under WooCommerce > TrendQ > Plans & pricing.

= What the plugin does =

* Creates a read-only WooCommerce REST API key only after an administrator explicitly connects the store.
* Analyzes catalog, inventory, and product-level order demand without changing products, orders, prices, or stock.
* Displays the TrendQ dashboard, weekly plan, trends, history, settings, privacy controls, and subscription controls natively in WordPress Admin.
* Sends signed metadata-only product and order change notices through WooCommerce Action Scheduler.
* Keeps TrendQ session tokens and WooCommerce credentials out of browser JavaScript.

= External services =

This plugin connects to external services only as described below.

TrendQ and its Supabase-hosted backend are required for connection, synchronization, analysis, reports, and account management. Nothing is sent until an administrator selects Connect to TrendQ. Connecting sends the store host and site URL, the WordPress admin URL, the WooCommerce REST API base URL, and plugin-generated connection secrets; after read-only access is approved, WooCommerce sends TrendQ the read-only REST API key and the approving user's numeric WordPress ID.

While connected, TrendQ receives catalog and variation data; inventory status and quantities; order IDs, status, currency, totals, and timestamps; order-line product IDs, quantities, unit prices, and line totals; refunded line quantities; metadata-only change notices; and the settings saved on TrendQ screens. It does not send customer names, postal addresses, email addresses, payment details, or arbitrary order metadata.

Deleting the plugin after a connection was started sends one request containing the store host, site URL, and site token so TrendQ can revoke access and schedule deletion of the store's data. A plugin that was never connected contacts no external service when it is deleted.

TrendQ service: https://trendq.app — terms: https://trendq.app/terms — privacy: https://trendq.app/privacy — support: https://trendq.app/support

Supabase hosts TrendQ's authentication, database, storage, and server functions. Data sent to TrendQ is processed on this infrastructure.

Supabase: https://supabase.com — terms: https://supabase.com/terms — privacy: https://supabase.com/privacy

Stripe processes TrendQ subscription checkout and account billing management. Stripe is contacted only after an administrator chooses to start, change, manage, or cancel a subscription. The plugin requests a Stripe-hosted Checkout or Billing Portal link from TrendQ. Payment details are entered directly on Stripe and are not sent through or stored by this plugin.

Stripe: https://stripe.com — consumer terms: https://stripe.com/legal/consumer — privacy: https://stripe.com/privacy

= Supported environment =

TrendQ supports WordPress 6.9–7.2, WooCommerce 10.8–11.3, PHP 7.4–8.5, public HTTPS sites, WordPress subdirectory installs, and correctly configured reverse proxies. Multisite/network activation and production HTTP sites are not supported.

= Connection and retention =

Connecting creates a read-only WooCommerce REST key. TrendQ encrypts the credentials at rest. Disconnecting revokes the exact local key, invalidates active sessions, stops synchronization, and clears backend credentials while retaining existing analysis and subscription records. Uninstall requests subscription cancellation at period end and schedules remote store data for deletion within 30 days. Delete analysis data removes analysis immediately without disconnecting WooCommerce or cancelling a subscription.

Incoming purchase-order quantities are not available from WooCommerce. Reorder quantities remain suppressed unless the merchant explicitly confirms there are no incoming purchase orders outside WooCommerce.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate TrendQ for WooCommerce from Plugins > Add New.
3. Open WooCommerce > TrendQ > Connection.
4. Review the external-service disclosure and approve read-only WooCommerce access.
5. After catalog setup, open WooCommerce > TrendQ > Plans & pricing to review the required tier and start the 14-day trial on Stripe.

== Privacy ==

The WordPress privacy exporter and eraser report that TrendQ stores no WooCommerce customer personal data locally and do not transmit the requester's email. Merchant-level export requests, export history, signed downloads, and explicitly confirmed analysis deletion are available in TrendQ settings. Export artifacts expire after 30 days. Analysis deletion does not uninstall the plugin, disconnect WooCommerce, or cancel a subscription.

For the current privacy policy, terms, retention details, and support contact, visit https://trendq.app/privacy, https://trendq.app/terms, and https://trendq.app/support.

== Frequently Asked Questions ==

= Is the plugin free? =

Yes. The connector plugin is free and GPL-licensed. TrendQ is a hosted subscription service with a 14-day trial and no permanent free service tier. The required plan and price are shown before Stripe Checkout.

= Does TrendQ write to WooCommerce? =

No. The REST key is read-only. Product and order changes are detected by the local signed event relay.

= Where are subscriptions managed? =

Start a trial from WooCommerce > TrendQ > Plans & pricing. Checkout, payment-method updates, plan management, and cancellation use Stripe-hosted pages. This plugin never receives card details.

= What happens when I disconnect? =

TrendQ revokes its exact WooCommerce REST key, invalidates sessions, stops sync, and clears backend credentials. Existing analysis and subscription records are retained until separately deleted or cancelled.

= Why are reorder quantities hidden? =

WooCommerce does not expose external incoming purchase orders. Confirm “Assume there are no incoming purchase orders outside WooCommerce” in settings only when that is true.

== Screenshots ==

1. The weekly plan lists this week's recommended decisions, with the evidence behind each one.
2. Published and archived weekly plans stay available as read-only history.
3. Settings show sync status and let you describe your audience and inventory planning.
4. Plans and pricing show the tier your catalog requires before you start a trial on Stripe.
5. Connection uses read-only WooCommerce access and lists the external services involved.

== Changelog ==

= 1.4.3 =
* Contacts TrendQ during plugin deletion only if an administrator previously started a connection.
* Validates the connection callback address, and no longer reads connection error text from the URL.
* Expands the external-service disclosure and adds suggested privacy-policy text.
* Verifies compatibility with WordPress 7.2.

= 1.4.2 =
* Verifies compatibility with WordPress 7.1.5 and WooCommerce 11.3.1.
* Updates the installation instructions for the public plugin listing.

= 1.4.1 =
* Limits the missing WooCommerce notice to the Plugins screen for users who can activate plugins, with clear resolution instructions.
* Clarifies that TrendQ is operated by CognaLabs Studio and that the plugin is independent of WooCommerce.

= 1.4.0 =
* Prepares the free connector for WordPress.org distribution while retaining paid TrendQ SaaS subscriptions.
* Adds TrendQ-authenticated Stripe Checkout and Billing Portal actions for the hosted subscription service.
* Validates all hosted billing destinations against exact Stripe domains in PHP and JavaScript.
* Expands the external-service, account, trial, pricing, payment, and privacy disclosures.

= 1.3.1 =
* Keeps Plans usable while hosted billing is unavailable or still being provisioned, with every billing control disabled until the service is ready.
* Bumps the packaged admin asset version so WordPress requests the patched native UI with a new cache key instead of reusing the long-lived 1.3.0 script.

= 1.3.0 =
* Replaces the remote embedded dashboard with native WordPress and WooCommerce admin screens that load service data through a nonce- and capability-protected API gateway.
* Keeps short-lived TrendQ merchant tokens server-side and exposes only an explicit, validated merchant API action allowlist.
* Routes exact-tier plan creation, changes, cancellation, and interrupted-confirmation recovery through a dedicated hosted billing integration that fails closed while unavailable.
* Adds native store-data export history/download and explicitly confirmed analysis-data deletion controls.

= 1.2.6 =
* Keeps embedded app deep links hidden from the WooCommerce menu while preserving authorized direct access and browser reloads.

= 1.2.5 =
* Adds a privacy-minimized order analytics projection so WooCommerce 11 catalog syncs include order lines without exposing customer or arbitrary line-item metadata.

= 1.2.4 =
* Adds WordPress 7.1, PHP 7.4, and PHP 8.5 compatibility; fails closed when a secure dashboard session cannot be created; and minimizes order data at the REST source.

= 1.2.3 =
* Prepares the extension review build with canonical TrendQ metadata and one WooCommerce submenu entry instead of a branded top-level admin menu.

= 1.2.2 =
* Adds WooCommerce 11.0 compatibility, hardened internal job authentication, encrypted-only credential migration, and clearer loading/billing states.

= 1.2.1 =
* Restores accessible settings controls in the earlier embedded admin experience and securely hands billing navigation to WordPress Admin.

= 1.2.0 =
* Encrypted connection credentials, mandatory single-use state, revocable sessions, and SSRF-safe URL validation.
* Read-only signed Action Scheduler event relay with idempotent backend processing.
* Correct refund/status demand reconciliation and explicit unknown inventory states.
* Stripe Checkout/Portal hardening, native WordPress return paths, updated privacy and lifecycle behavior.

= 1.0.0 =
* Initial connection and embedded dashboard release.

== Upgrade Notice ==

= 1.4.3 =
Privacy and hardening update. Tested with WordPress 7.2.

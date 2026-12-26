=== SyncFluently – Connector for Printful with FluentCart ===
Contributors: printfluently
Tags: fluentcart, printful, print on demand, fulfillment, ecommerce
Requires at least: 6.5
Requires PHP: 8.0
Tested up to: 7.2
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect FluentCart to Printful for product imports, live shipping and paid order fulfillment.

== Description ==
SyncFluently provides a standalone integration for merchants using FluentCart and Printful for print-on-demand product imports, live shipping, automatic paid-order fulfillment and tracking. No license or paid upgrade is required. Requires FluentCart and a Printful account. Single-site WordPress installations only; WordPress Multisite is not supported.

= Features =
* **Product imports and updates:** Import or sync individual or multiple products. Filter by category and mapping status, and review mapping and availability information.
* **Store connection:** Connect your Printful store, check connection requirements and currency compatibility, and synchronize webhooks.
* **Customer shipping:** Choose Standard, Express and Standard DDP live services where eligible, or unconditional free shipping. Turn all four shipping switches off and save to use native FluentCart customer shipping. Printful fulfillment and shipping charges still apply.
* **Order fulfillment:** Live-mode paid mapped orders are submitted automatically. Test-mode orders are not sent to production. Monitor fulfillment orders and supplier statuses.
* **Customer tracking:** Customize customer order tracking colours.
* **Tools and logs:** Review mapping and scheduler health, manage error logs, and configure local scheduled or manual data retention.

Printfluently Professional, a product of SyncFluently, is separately distributed at [printfluently.com](https://printfluently.com/) and offers additional merchant tools. This package does not include the paid licensing or update client.

SyncFluently is an independently developed integration and is not affiliated with or endorsed by Printful or FluentCart.

== External services ==
This plugin relies on [Printful](https://www.printful.com/) for product data, shipping quotes, fulfillment and tracking. It sends authorization tokens, product identifiers, order information and customer delivery details as required for these operations. Printful terms: [Terms of Service](https://www.printful.com/policies/terms-of-service); privacy: [Privacy Policy](https://www.printful.com/policies/privacy).

The Printfluently OAuth connection service at [https://printfluently.com/wp-json/printfluently/v1/oauth](https://printfluently.com/wp-json/printfluently/v1/oauth) brokers authorization and token refresh. When an administrator initiates connection, it receives the merchant website URL, callback URL, edition identifier and authorization proof; completing connection sends the authorization claim, proof and website URL. Token renewal sends the refresh token and edition identifier. These requests enable authorization and continued access to Printful. Free does not report periodic installation or connection status or request commercial access approval. The broker exchanges and renews Printful OAuth tokens using the developer-owned application credentials on the server. Connection failures may be recorded for service diagnostics; local logs exclude raw supplier payloads and recognizable credential and customer fields. Store authorization also registers the webhook URL with Printful. Product and size-guide illustrations can be retrieved from Printful during import or displayed from the supplier service. Service website: [printfluently.com](https://printfluently.com/). [Terms of Service](https://printfluently.com/terms-of-service/); [Privacy Policy](https://printfluently.com/privacy-policy/).

== Installation ==
1. Install and activate FluentCart.
2. Install and activate SyncFluently on a test site.
3. Open SyncFluently and connect your Printful store.
4. Sync webhooks and import products.
5. Test shipping and fulfillment in a controlled environment before opening checkout. Live-mode paid mapped orders are submitted automatically. Test-mode orders are not sent to production.

If upgrading from a manually installed ZIP with the old printfluently directory, deactivate the old plugin before installing this ZIP. Both versions use the same stored configuration. Do not delete data or disconnect your store.

Upgrade to the separately distributed edition on a single-site test installation: back up the database, stop checkout traffic and wait for active fulfillment requests to finish, deactivate Free (do not delete, reset or disconnect Printful), install and activate Professional, and verify the existing connection, products and orders before reopening checkout. Both editions use the same connector storage. Resolve any held orders before switching editions. Verify the edition transition on a test site before relying on it in production.

Existing legacy held orders can be reviewed and explicitly submitted or marked for manual handling from Orders. Ordinary order recovery requires payment and identity verification; existing customized artwork orders must be managed manually. Neither action changes a customer refund or cancels an existing supplier order.

== Data retention ==
Configure daily error-log, detached-audit and eligible obsolete order index retention in Tools / Health. All are retained indefinitely by default; a merchant can select a retention period or run saved retention settings manually. Existing native orders and active/submitted fulfillment audit records remain protected. Obsolete order index deletion applies only to cancelled records without a native order, supplier ID, audit trail or active fulfillment data, and never below 90 days. The same operation is available manually. Audit records store order and invoice references, action, result, time, and the WordPress user identity for a merchant retry. Cleanup uses local WordPress database operations and WP-Cron; no purchase or external service is needed.

Deactivation and deletion of plugin files do not erase connector settings, product mappings, order records or stored credentials. This preserves data for reinstallation and edition transitions. Disconnect Printful before permanent removal if no migration is intended. Back up data before any manual database cleanup.

== Source code ==
The complete, editable PHP, JavaScript and CSS source is included in this package. The files in assets/ are directly authored source files; no transpilation, bundling, minification build tool or separate source repository is required. In particular, assets/free-actions.js and assets/customer-picker.js are readable, unminified source files loaded directly by WordPress. No external JavaScript dependencies or remote executable code are required. Included source and original plugin assets are GPL-2.0-or-later.

== Screenshots ==
1. Dashboard – connection status, mapped variations, shipping, webhooks, scheduler and order overview.
2. Products – import, update, search and filter products; review mapping and availability.
3. Orders – search and filter fulfillment orders and review payment, fulfillment and supplier status.
4. Settings – choose live shipping options, free shipping or native FluentCart shipping; customize tracking colours.
5. Connection – pre-flight checks, Printful authorization, webhooks and currency compatibility.
6. Tools / Health – check mappings and scheduler health; configure scheduled and manual data retention.
7. Logs – review and search recent errors and clear logs manually.

== Changelog ==
= 1.0.5 =
* Make all local retention operations available for scheduled and manual execution.
* Preserve existing held orders and enable safe merchant recovery without requiring an upgrade.
* Protect existing customized order references and prevent new connector checkout during storage or authorization failure.
* Harden API response handling and verify renewed authorization storage.
* Remove unused operational and commercial-extension remnants.
* Restrict promotional content to the dedicated information page.

= 1.0.4 =
* Provide configurable local log and eligible audit retention and daily scheduled maintenance to every merchant.
* Verify actual order, audit and log table schemas and indexes before recording successful installation; retry incomplete schemas.
* Initialize local database tables during activation without contacting external services.
* Preserve legacy logs if database migration fails.
* Record paid-order submission and merchant retry activity in the fulfillment audit, and display the latest activity in Orders.
* Remove unused commercial campaign, alternative rate calculation and queue helpers from this package.
= 1.0.3 =
* Refresh the SyncFluently administration header and Professional information page.
* Keep optional Professional information limited to the dashboard and its dedicated page.
= 1.0.2 =
* Allow merchants to turn off all connector customer shipping services and use FluentCart shipping.
* Correct logger database schema formatting and repair existing indexes.
* Correct policy URLs and the syncfluently translation domain.
* Supply readable JavaScript source and simplify related-product notices.
* Prevent test-mode orders from being sent to production.
= 1.0.1 =
* Explain confirmed destination restrictions after unsuccessful live shipping quotes.
* Remove dormant premium shipping, product override and monitoring code from Free.
* Remove inherited feature gates and unauthenticated OAuth diagnostic writes.
* Preserve original live shipping and inventory behavior.
= 1.0.0 =
* Initial public release candidate.
* Align edition naming and administration menu placement.
* Correct cancelled order filtering using FluentCart order status. Order management remains manual.

=== Tappd for WooCommerce ===
Contributors: tappd
Tags: woocommerce, abandoned cart, email marketing, sms, push notifications
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync WooCommerce customers, orders and carts to Tappd. Recover abandoned checkouts and send email, SMS, push and in-app journeys.

== Description ==

Tappd is a customer engagement platform for online stores. This plugin connects your WooCommerce store to your Tappd workspace, so every view, cart and order lands on a live customer timeline. From there you can segment shoppers by what they browse and buy, and reach them by email, SMS, web push and on-site messages.

**Why store owners use Tappd**

* **Win back abandoned carts.** Timed reminders by email, SMS or push, each with a one-click link that rebuilds the shopper's cart.
* **Build journeys with drag and drop.** Welcome series, post-purchase follow-ups and win-back flows with waits, branches ("Purchased?") and channel steps.
* **Target the right shoppers.** Segments built from real behaviour: order count, total spent, last purchase date, products and categories viewed.
* **Know every customer.** One profile per shopper with their orders, lifetime value and every tracked event.
* **Popups that convert.** Sign-up forms, banners and in-app messages on your store, without code.
* **Sell out, then sell again.** A "Notify me" form on sold-out products. When stock is back, Tappd tells everyone who asked.

**What syncs**

* **Customers**: new and updated accounts become Tappd profiles, with name, email, phone, location, order count, total spent and last order date.
* **Orders**: order created, order updated, purchase (first time an order is paid) and refunds. Sent from your server in the background, so checkout is never slowed down and ad blockers cannot drop them.
* **Browsing**: product views, add to cart and remove from cart, through the Tappd Web SDK. Works with classic themes, AJAX add-to-cart buttons and the Cart and Checkout blocks.
* **Checkout**: checkout started and checkout abandoned, with a one-click `recoveryUrl` that rebuilds the shopper's cart.
* **Stock**: in stock, out of stock and on backorder changes for products and variations, and "Notify me" requests, for back in stock alerts.

**Billing**

The plugin is free. Using it requires a Tappd account with an active plan. Plans are purchased and managed in your Tappd account at app.tappd.io (billed by Tappd through Stripe). Nothing is charged through WordPress or WooCommerce, and no plugin features are locked behind a license key.

**Built for WooCommerce**

* Compatible with High-Performance Order Storage (HPOS) and the Cart and Checkout blocks
* Uses Action Scheduler for background delivery, with automatic retries
* Optional: waits for visitor consent through the WP Consent API
* Developer filters for event names, properties, identities and profile attributes

== External services ==

This plugin connects to Tappd, a third-party service operated by Tappd (https://tappd.io). It is required for the plugin to work.

1. **Tappd ingestion API** (`https://sdk.tappd.io`): your server sends customer profiles (name, email, phone, billing location, order statistics) and store events (orders, refunds, checkouts, account changes) when they happen. When the shopper enters an email at checkout and abandoned checkout tracking is on, that email and the cart contents are sent before the order is placed.
2. **Tappd Web SDK** (`https://cdn.tappd.io/web-sdk/v1/tappd-sdk.min.js`): loaded in visitors' browsers when the Web SDK setting is on. It sends page views, product views, cart events and session data to `https://sdk.tappd.io`, identifies logged-in customers, and displays in-app messages. It stores an anonymous visitor ID in local storage and in a `tappd_aid` cookie.
3. **Tappd web push service worker** (`https://cdn.tappd.io/web-sdk/v1/tappd-sw.js`): loaded in visitors' browsers when web push is turned on in Tappd. It shows push notifications and reports clicks to `https://sdk.tappd.io`. Your store serves a one-line script that loads it, so there is no file to upload.

Data is sent only after you add a Tappd App ID in the settings.

* Terms of Service: https://tappd.io/terms
* Privacy Policy: https://tappd.io/privacy

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Create a Tappd account at https://app.tappd.io/register and choose a plan.
3. In Tappd, go to **Settings → Developers → Apps**, create a **Web** app for your store and copy its **App ID**.
4. In WordPress, go to **WooCommerce → Settings → Integration → Tappd**, paste the App ID and save. The plugin checks the connection and tells you if the App ID or subscription has a problem.
5. Optional: click **Import customers** to create profiles for your existing customers.

== Frequently Asked Questions ==

= Do I need a paid Tappd plan? =

Yes. The plugin is free, but Tappd only accepts store data for workspaces with an active plan. If your plan lapses, the plugin shows a notice in wp-admin with a link to Tappd billing.

= Where do I manage my plan and invoices? =

In your Tappd account at app.tappd.io, under Settings → Billing.

= Are my past orders imported? =

Existing customers are imported as profiles with their order count, total spent and last order date. Past orders are not replayed as events, so they cannot inflate today's revenue or trigger purchase journeys. Orders placed after you connect are synced in full.

= Does it work with the block-based Cart and Checkout? =

Yes. Classic shortcode checkout and the Checkout block are both supported.

= Does it slow down my store? =

No. Server-side events are queued with Action Scheduler and sent in the background. The Web SDK is loaded asynchronously.

= Can I wait for cookie consent? =

Yes. Turn on "Wait for visitor consent" and use any consent plugin that supports the WP Consent API. The SDK loads after the visitor accepts marketing cookies.

= Can Tappd create WooCommerce coupon codes? =

Not yet. You can add a coupon you created in WooCommerce to any Tappd message. Automatic WooCommerce coupons (shared and unique codes) are not supported in this version.

= Is my data safe? =

Data goes only to your own Tappd workspace, over HTTPS. Removing the plugin deletes its settings from WordPress. To erase a shopper's data, delete their profile in Tappd. The plugin also adds suggested text to your privacy policy (Settings → Privacy → Policy Guide).

= Can I change event names or add properties? =

Yes. See the filters `tappd_wc_event_name`, `tappd_wc_event_properties`, `tappd_wc_order_properties`, `tappd_wc_customer_traits`, `tappd_wc_external_id`, `tappd_wc_track_order` and `tappd_wc_storefront_config`.

== Screenshots ==

1. One store, every channel: email, push, SMS and on-site messages.
2. Abandoned cart reminders with a one-click cart recovery link.
3. Drag-and-drop journeys from first visit to repeat purchase.
4. Segments built from real browsing and buying behaviour.
5. A live timeline of every view, cart and order for each customer.
6. Sign-up popups and banners on your store, no code required.

== Changelog ==

= 1.1.1 =
* Web push now works without uploading a file. The plugin serves the service worker from your store and does not replace one used by another plugin.
* The Tappd Web SDK no longer depends on a cross-origin (CORS) header from the CDN to load. Without that header, browsers blocked product views, cart events, popups and in-app messages.

= 1.1.0 =
* Back in stock alerts: stock changes are sent to Tappd, and an optional "Notify me" form on sold-out product pages lets shoppers ask to hear when a product is back. Tappd then starts your "Back in stock" journey for each of them.
* New shortcode: [tappd_notify_me].

= 1.0.0 =
* First release: customers, orders, purchases, refunds, product views, cart events, checkout started/abandoned with cart recovery links, customer import, WP Consent API support.

== Upgrade Notice ==

= 1.1.1 =
Web push now works on your store. If the automatic push prompt is turned on in Tappd, shoppers start seeing it after this update.

= 1.1.0 =
Adds back in stock alerts. Turn on the "Notify me" form under WooCommerce → Settings → Integration → Tappd.

= 1.0.0 =
First release.

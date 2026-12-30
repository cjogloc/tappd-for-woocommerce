# Tappd for WooCommerce

The WordPress plugin that connects a WooCommerce store to Tappd, the WooCommerce counterpart of `apps/shopify`.

- **Plugin code:** [`tappd-for-woocommerce/`](tappd-for-woocommerce/)
- **Publishing guide:** [PUBLISHING.md](PUBLISHING.md)
- **Build the zip:** `bin/build-zip.sh`, which writes `dist/tappd-for-woocommerce-<version>.zip`

## How it works

```
WooCommerce hooks ──► Action Scheduler job ──► POST sdk.tappd.io/api/v1/sdk/{identify,track}   (X-App-Id)
Storefront ──► Tappd Web SDK (cdn.tappd.io/web-sdk/v1) ──► sdk.tappd.io
```

- **Auth:** the merchant pastes the public **App ID** of a Tappd Web app. No secret is stored in WordPress, just like the Shopify pixel.
- **Billing:** Tappd Stripe, managed at app.tappd.io. The API's subscription gate returns 403 `SUBSCRIPTION_REQUIRED` / `TRIAL_EXPIRED`. The plugin records that response and shows a "Manage billing in Tappd" notice in wp-admin.
- **Identity:**
  - Registered customers: `external_id` = WordPress user ID, plus the alias `woocommerce_customer_id`.
  - Guests: email.
  - The SDK's anonymous ID is copied to a `tappd_aid` cookie and saved on the order, so browsing before checkout merges into the buyer's profile.
- **Delivery:** server-side calls run in Action Scheduler (group `tappd-wc`). Network errors, 429 and 5xx responses are retried up to 6 times with backoff.

## Events

| Event | Source | When |
|---|---|---|
| `ecommerce.customer_created` / `customer_updated` | server | account registered / updated |
| `ecommerce.order_created` | server | first non-draft save of an order |
| `ecommerce.purchase` | server | first time the order counts as paid (`is_paid()`), once per order |
| `ecommerce.order_updated` | server | any later status change |
| `ecommerce.order_refunded` | server | refund on an order Tappd saw as a purchase |
| `ecommerce.checkout_started` | server, or browser for anonymous shoppers | checkout page, once per cart |
| `ecommerce.checkout_abandoned` | server | N minutes (default 60) after an identified checkout with no order. Includes `recoveryUrl` |
| `ecommerce.product_viewed` | browser | product page |
| `ecommerce.add_to_cart` / `remove_from_cart` | captured on the server, sent by the browser SDK | any add/remove (classic, AJAX, blocks) |

Orders created before the store was connected never send `order_created` or `purchase`, so editing an old order cannot inflate revenue in Tappd. Property names follow `apps/api/src/constants/integrationEvents.js` and `seedEventDefinitions.js`.

## Filters

| Filter | Purpose |
|---|---|
| `tappd_wc_event_name` | rename an event |
| `tappd_wc_event_properties` | edit event properties |
| `tappd_wc_order_properties` | edit order properties |
| `tappd_wc_customer_traits` | edit profile attributes |
| `tappd_wc_external_id` | use your own customer ID |
| `tappd_wc_track_order` | skip some orders |
| `tappd_wc_storefront_config` | edit the browser config |
| `tappd_wc_queued_calls` | inspect or drop outgoing API calls |

## Files

| File | Role |
|---|---|
| `tappd-for-woocommerce.php` | plugin header, HPOS and blocks compatibility, bootstrap |
| `includes/class-tappd-wc-plugin.php` | settings access, module boot |
| `includes/class-tappd-wc-integration.php` | WooCommerce → Settings → Integration → Tappd, plus connection test on save |
| `includes/class-tappd-wc-admin.php` | notices, billing and status panel, customer import button |
| `includes/class-tappd-wc-api-client.php` | HTTP client and subscription/App ID error detection |
| `includes/class-tappd-wc-queue.php` | Action Scheduler delivery and retries |
| `includes/class-tappd-wc-identity.php` | identify/track request bodies |
| `includes/class-tappd-wc-payloads.php` | order, item, product and customer property mapping |
| `includes/class-tappd-wc-order-events.php` | order lifecycle |
| `includes/class-tappd-wc-customer-events.php` | account lifecycle |
| `includes/class-tappd-wc-storefront.php` | SDK config, cart event queue, `wc-ajax=tappd_flush`, web push service worker `wc-ajax=tappd_sw` |
| `includes/class-tappd-wc-abandoned-checkout.php` | checkout capture, abandonment check, `?tappd_restore=` cart recovery |
| `includes/class-tappd-wc-customer-sync.php` | background import of existing customers |
| `includes/class-tappd-wc-privacy.php` | suggested privacy policy text |
| `assets/js/tappd-storefront.js` | SDK loader (consent-aware), identify, product view, flush, checkout email capture |

## Local testing

Spin up WordPress and WooCommerce (Docker or wp-env), mount `tappd-for-woocommerce/` into `wp-content/plugins/`, and set **API URL** in the settings to a mock server to inspect payloads. Queued jobs can be run from WooCommerce → Status → Scheduled Actions (search "tappd"), or with:

```bash
wp action-scheduler run --hooks=tappd_wc_order_event,tappd_wc_customer_event,tappd_wc_dispatch
```

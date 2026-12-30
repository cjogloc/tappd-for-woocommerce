# Publishing Tappd for WooCommerce

How to get the plugin from this repo onto merchants' stores. There are three ways to distribute it, and you will usually do all three in this order:

| Channel | Who installs it | Effort | When |
|---|---|---|---|
| **Direct zip** | Beta merchants, upload in wp-admin | Minutes | Now |
| **WordPress.org plugin directory** | Anyone, from Plugins → Add New | 1–4 weeks first review, then automated | Main channel |
| **WooCommerce Marketplace** (woocommerce.com) | Merchants browsing Woo extensions | Weeks, separate review | After WordPress.org is live |

**Billing is the same on every channel.** The plugin is free. Merchants buy a Tappd plan at app.tappd.io and Tappd bills them through Stripe. The plugin never takes payment. It only shows whether the subscription is active, using the 403 `SUBSCRIPTION_REQUIRED` / `TRIAL_EXPIRED` responses from `sdk.tappd.io`. WordPress.org allows this model: guideline 6 permits plugins that connect to a paid service.

---

## 0. Before any release

### Build and check

```bash
bin/build-zip.sh
```

This checks that the version matches in all three places, lints every PHP file and writes `dist/tappd-for-woocommerce-<version>.zip`.

Then run the same checks the reviewers run, on a test site with the latest WordPress and WooCommerce:

1. Install the **Plugin Check** plugin from WordPress.org.
2. Run Tools → Plugin Check → *Tappd for WooCommerce*, or from WP-CLI:

```bash
wp plugin check tappd-for-woocommerce
```

The result must be **no errors**. Version 1.0.0 passes on WordPress 7.1 and WooCommerce 11.3. Optionally, also run WordPress Coding Standards:

```bash
composer global require wp-coding-standards/wpcs:^3 phpcompatibility/phpcompatibility-wp
phpcs --standard=WordPress-Extra,PHPCompatibilityWP --runtime-set testVersion 7.4- --extensions=php tappd-for-woocommerce
```

### Manual test pass (about 20 minutes)

Use a staging WooCommerce site and a Tappd test workspace with an active plan.

- [ ] Paste the App ID and save. You should see "Connected to Tappd".
- [ ] Paste a wrong App ID. You should see an error.
- [ ] Use a workspace without a plan. You should see the subscription error and a red notice on the Plugins screen.
- [ ] Open a product page. `ecommerce.product_viewed` appears in Tappd → Customers → (anonymous profile) → Events.
- [ ] Add to cart three ways: the product page button, an AJAX "Add to cart" button on the shop page, and the Cart block. `ecommerce.add_to_cart` should arrive each time.
- [ ] Go to checkout and type an email, then leave. In WooCommerce → Status → Scheduled Actions, search `tappd_wc_check_abandoned`, click **Run** on the pending action, and check that `ecommerce.checkout_abandoned` arrives. Open its `recoveryUrl` in a private window: the cart is rebuilt.
- [ ] Place an order with a test gateway. `ecommerce.order_created` and `ecommerce.purchase` arrive, and the anonymous browsing events merge into the same profile.
- [ ] Complete, then refund the order. You should see `ecommerce.order_updated` and `ecommerce.order_refunded`.
- [ ] Register a customer account. You should see `ecommerce.customer_created`, keyed by external_id = the WordPress user ID.
- [ ] Click **Import customers**. Profiles appear with `wc_orders_count` and `wc_total_spent`.
- [ ] Repeat checkout with the classic `[woocommerce_checkout]` shortcode page.
- [ ] Turn on **Wait for visitor consent** with Complianz or CookieYes. Before consent, the SDK should not load (no request to cdn.tappd.io).

### Version bump (every release)

Change all three places, then add a `== Changelog ==` entry in `readme.txt`:

| File | Field |
|---|---|
| `tappd-for-woocommerce/tappd-for-woocommerce.php` | `Version:` header |
| `tappd-for-woocommerce/tappd-for-woocommerce.php` | `TAPPD_WC_VERSION` constant |
| `tappd-for-woocommerce/readme.txt` | `Stable tag:` |

Also update `Tested up to:` (WordPress) and `WC tested up to:` (WooCommerce) whenever you test on a newer release. WordPress.org hides plugins from search when `Tested up to` falls behind the current WordPress major version.

---

## 1. Direct zip (beta merchants, today)

1. Run `bin/build-zip.sh`.
2. Send `dist/tappd-for-woocommerce-1.0.0.zip` to the merchant. Alternatively, host it on a Tappd docs page or attach it to a GitHub release (the deploy workflow does this automatically).
3. The merchant goes to Plugins → Add New → Upload Plugin, chooses the zip and clicks Activate. Then they open WooCommerce → Settings → Integration → Tappd.

Zip installs do **not** auto-update. Once the plugin is on WordPress.org, those merchants get updates from there, because the slug is the same.

---

## 2. WordPress.org plugin directory

### 2.1 One-time account setup

1. Create a **company** account at https://login.wordpress.org/register, for example `tappd`, using a shared team inbox rather than a personal email. Review emails and security notices go to this address, so it must be monitored.
2. Turn on **two-factor authentication** in the profile (Account & Security). WordPress.org requires 2FA for plugin committers.
3. Under Account & Security, generate an **SVN password**. It is separate from the login password and is used for every SVN commit and in the GitHub Action.
4. Put `tappd` in the `Contributors:` line of `readme.txt`. It must be the exact WordPress.org username. It is already set to `tappd`; change it if you choose another username.

### 2.2 Make sure Tappd's public pages exist

The reviewer will open these links from the plugin, so they must work before you submit:

- https://tappd.io/integrations/woocommerce (the `Plugin URI` header): a setup guide.
- https://tappd.io/terms and https://tappd.io/privacy, linked from the "External services" section of `readme.txt`.
- https://app.tappd.io/register: the sign-up page.

### 2.3 Submit

1. Go to https://wordpress.org/plugins/developers/add/ while logged in as the company account.
2. Upload `dist/tappd-for-woocommerce-1.0.0.zip`.
3. Confirm the slug: **`tappd-for-woocommerce`**. The slug is derived from the plugin name and **cannot be changed after approval**.
   - Woo's trademark rules allow the "*for WooCommerce*" pattern.
   - A name that *starts* with "WooCommerce" or "Woo" would be rejected.
4. Wait for the review email. The first review usually takes from a few days to a few weeks. Common reasons a plugin gets sent back, and where this one stands:

| Reviewer asks about | Status in this plugin |
|---|---|
| Undocumented calls to outside services | Documented in the readme's `== External services ==` section, with data sent, when it is sent, and Terms/Privacy links |
| Tracking without opt-in | Nothing is sent until the admin pastes an App ID. Consent mode is available. |
| Features locked behind a license key | None. Everything in the plugin works for every plan, and limits are enforced by the Tappd service. |
| Unescaped output / unsanitized input | Passes Plugin Check and WPCS |
| Remote JS | The Tappd SDK comes from the service's own CDN. This is allowed for SaaS plugins and disclosed in the readme. |
| Calling `load_plugin_textdomain` / hidden files | Removed, so Plugin Check is clean |

Reply to the review email from the same thread. Do not resubmit.

### 2.4 First release via SVN (after approval)

The approval email gives you `https://plugins.svn.wordpress.org/tappd-for-woocommerce/`.

Check out the repo:

```bash
svn co https://plugins.svn.wordpress.org/tappd-for-woocommerce svn-tappd
```

Copy the plugin into `trunk/` and the listing images into `assets/`:

```bash
rsync -a --delete tappd-for-woocommerce/ svn-tappd/trunk/
```

```bash
cp .wordpress-org/* svn-tappd/assets/
```

Create the version tag from trunk:

```bash
cd svn-tappd && svn cp trunk tags/1.0.0
```

Add new files and commit with your WordPress.org username and **SVN password**:

```bash
svn add --force trunk tags assets && svn ci -m "Release 1.0.0" --username tappd
```

The listing goes live at https://wordpress.org/plugins/tappd-for-woocommerce/ within about 15 minutes.

Listing images: see [ASSETS.md](ASSETS.md) for the required icon, banner and screenshot sizes. Without an icon, the listing shows a generated pattern.

### 2.5 Every later release (automated)

`.github/workflows/deploy.yml` uses `10up/action-wordpress-plugin-deploy` to do step 2.4 for you.

1. One time only: in the `apps/woocommerce` GitHub repo, go to Settings → Secrets → Actions and add `SVN_USERNAME` (`tappd`) and `SVN_PASSWORD` (the SVN password from 2.1).
2. Bump the version (see section 0) and commit.
3. Tag and push:

```bash
git tag v1.0.1 && git push origin v1.0.1
```

The workflow then:
- checks that the tag matches `Version:` and `Stable tag:`;
- builds and lints;
- commits `trunk` and creates `tags/1.0.1` on SVN;
- syncs `.wordpress-org/` to `/assets`;
- attaches the zip to a GitHub release.

Merchants see the update in wp-admin within a few hours.

Changing only the readme or listing images (no code change) does not need a new version. Commit to `trunk/readme.txt` or `assets/` with the same `Stable tag`.

### 2.6 After launch

- **Support forum:** https://wordpress.org/support/plugin/tappd-for-woocommerce/. WordPress.org shows the percentage of threads resolved in the last two months on the listing, so answer within a few days.
- **Reviews:** ask happy merchants to leave one, for example in the Tappd dashboard after the first journey sends.
- **Security reports** arrive at the account email, and the plugins team can close a plugin that ignores them.

---

## 3. WooCommerce Marketplace (woocommerce.com), optional, later

The Marketplace lists extensions inside every store's WooCommerce → Extensions screen. It is worth it once the WordPress.org listing has some installs and reviews.

1. Apply as a vendor from https://woocommerce.com/partners/ (the "Sell on WooCommerce" or "Submit an extension" flow).
2. List it as a **free extension that needs a Tappd account**. Billing stays on Tappd Stripe, and the Marketplace takes no revenue share on free listings.
3. Expect the following:
   - Automated testing with Woo's **QIT** (Quality Insights Toolkit): activation, PHP compatibility, security, and E2E tests against the latest WooCommerce.
   - Code that is compatible with HPOS and the Cart/Checkout blocks. This plugin declares both.
   - A product page, a documentation URL and a support channel.
4. Marketplace rules and the review flow change often. Check the current requirements on woocommerce.com before applying.

---

## 4. Tappd-side follow-ups before a wide launch

These are outside the plugin, but merchants will notice them:

1. **Docs page** at `tappd.io/integrations/woocommerce`, with the setup steps from `readme.txt` → Installation and screenshots.
2. **Dashboard:** in Settings → Integrations, make the WooCommerce card say "Install the Tappd for WooCommerce plugin" and link to the WordPress.org listing. The current catalog entry (`authType: 'track_api'`) points merchants at native WooCommerce webhooks. That path runs payloads through the Shopify normalizer, so it produces no events.
3. **Add-to-cart event name:** the plugin sends `ecommerce.add_to_cart`, the name the cart-recovery journey template and the seeded event definitions use. The Shopify storefront sends `ecommerce.product_added_to_cart`. Pick one in Tappd so cross-platform workspaces segment the same way. The `tappd_wc_event_name` filter can rename it on the WordPress side.
4. **Historical orders:** `/track` stamps events with the time they arrive. The plugin therefore imports past customers as profiles with lifetime stats only, not past orders. If `/track` gains a `timestamp` field, an order-history import can be added.
5. **Web push:** versions up to 1.1.0 do not serve the service worker the SDK needs, so web push cannot register. From 1.1.1 the plugin serves it at `?wc-ajax=tappd_sw`, with scope `<store path>/tappd-push/` so it does not replace another plugin's worker.

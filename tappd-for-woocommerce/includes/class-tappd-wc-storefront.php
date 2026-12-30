<?php
/**
 * Storefront: loads the Tappd Web SDK and feeds it browsing events.
 *
 * Product views are tracked in the browser. Cart changes are captured on the
 * server (so they work for classic forms, AJAX buttons and the Cart block
 * alike), queued in the WooCommerce session, and flushed to the browser SDK
 * through a cache-safe wc-ajax endpoint, keeping the visitor's anonymous ID.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storefront integration.
 */
class Tappd_WC_Storefront {

	const SESSION_KEY    = 'tappd_pending_events';
	const PENDING_COOKIE = 'tappd_wc_pending';
	const RESET_COOKIE   = 'tappd_wc_reset';
	const NONCE_ACTION   = 'tappd_wc_storefront';
	const NONCE_FIELD    = 'tappd_nonce';
	const MAX_PENDING    = 20;
	const SW_ENDPOINT    = 'tappd_sw';
	const SW_SCOPE       = 'tappd-push/';

	/**
	 * Set while the plugin itself changes the cart (e.g. cart recovery), so those adds are not tracked.
	 *
	 * @var bool
	 */
	public static $suppress = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 20, 6 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'on_remove_cart_item' ), 20, 2 );
		add_action( 'wc_ajax_tappd_flush', array( __CLASS__, 'ajax_flush' ) );
		add_action( 'wc_ajax_tappd_nonce', array( __CLASS__, 'ajax_nonce' ) );
		add_action( 'wc_ajax_' . self::SW_ENDPOINT, array( __CLASS__, 'ajax_service_worker' ) );
		add_action( 'wp_logout', array( __CLASS__, 'on_logout' ) );

		if ( tappd_wc()->is_enabled( 'enable_sdk' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/**
	 * Enqueue the storefront script and its config.
	 */
	public static function enqueue() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		wp_enqueue_script(
			'tappd-wc-storefront',
			TAPPD_WC_URL . 'assets/js/tappd-storefront.js',
			array(),
			TAPPD_WC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_add_inline_script( 'tappd-wc-storefront', 'window.tappdWC = ' . wp_json_encode( self::config() ) . ';', 'before' );
	}

	/**
	 * Config handed to the browser.
	 *
	 * @return array
	 */
	private static function config() {
		$plugin    = tappd_wc();
		$home_path = self::home_path();
		$config    = array(
			'appId'              => $plugin->app_id(),
			'apiUrl'             => $plugin->api_url(),
			'sdkUrl'             => Tappd_WC_Plugin::SDK_CDN_URL,
			'ajaxUrl'            => WC_AJAX::get_endpoint( '%%endpoint%%' ),
			'serviceWorkerPath'  => $home_path . '?wc-ajax=' . self::SW_ENDPOINT,
			'serviceWorkerScope' => $home_path . self::SW_SCOPE,
			'nonce'              => wp_create_nonce( self::NONCE_ACTION ),
			'inAppMessages'      => $plugin->is_enabled( 'enable_in_app' ),
			'requireConsent'     => $plugin->is_enabled( 'respect_consent', 'no' ),
			'captureCheckout'    => $plugin->is_enabled( 'abandoned_checkout' ),
			'debug'              => $plugin->is_enabled( 'debug', 'no' ),
			'pendingCookie'      => self::PENDING_COOKIE,
			'resetCookie'        => self::RESET_COOKIE,
			'anonCookie'         => Tappd_WC_Identity::ANON_COOKIE,
			'page'               => self::page_type(),
			'user'               => null,
			'product'            => null,
			'addToCartEventName' => apply_filters( 'tappd_wc_event_name', 'ecommerce.add_to_cart', array() ),
			'productViewedEvent' => apply_filters( 'tappd_wc_event_name', 'ecommerce.product_viewed', array() ),
		);

		if ( is_user_logged_in() ) {
			$identity       = Tappd_WC_Identity::from_user( get_current_user_id() );
			$config['user'] = array_filter(
				array(
					'external_id' => $identity['external_id'],
					'email'       => $identity['email'],
					'name'        => $identity['name'],
					'phone'       => $identity['phone'],
				)
			);
		}

		if ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$config['product'] = Tappd_WC_Payloads::product( $product );
			}
		}

		/**
		 * Filter the config passed to the Tappd storefront script.
		 *
		 * @param array $config Config.
		 */
		return (array) apply_filters( 'tappd_wc_storefront_config', $config );
	}

	/**
	 * Path of the store's home page, with a trailing slash ('/' or '/shop/').
	 *
	 * Reads the option rather than home_url(), which translation plugins filter per
	 * language: that would register one worker, and one push subscription, per language.
	 *
	 * @return string
	 */
	private static function home_path() {
		return trailingslashit( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) );
	}

	/**
	 * Coarse page type for the script.
	 *
	 * @return string
	 */
	private static function page_type() {
		if ( is_order_received_page() ) {
			return 'thankyou';
		}
		if ( is_checkout() ) {
			return 'checkout';
		}
		if ( is_cart() ) {
			return 'cart';
		}
		if ( is_product() ) {
			return 'product';
		}
		if ( is_product_category() || is_shop() ) {
			return 'collection';
		}
		return 'other';
	}

	/**
	 * Hook: woocommerce_add_to_cart.
	 *
	 * @param string $cart_item_key  Cart item key.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity.
	 * @param int    $variation_id   Variation ID.
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Extra data.
	 */
	public static function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		$props                  = Tappd_WC_Payloads::product( $product, (int) $quantity );
		$props['cartTotal']     = WC()->cart ? (float) WC()->cart->get_cart_contents_total() : null;
		$props['cartItemCount'] = WC()->cart ? (int) WC()->cart->get_cart_contents_count() : null;

		self::queue_browser_event( 'ecommerce.add_to_cart', $props );
	}

	/**
	 * Hook: woocommerce_remove_cart_item.
	 *
	 * @param string  $cart_item_key Cart item key.
	 * @param WC_Cart $cart          Cart.
	 */
	public static function on_remove_cart_item( $cart_item_key, $cart ) {
		$item = isset( $cart->cart_contents[ $cart_item_key ] ) ? $cart->cart_contents[ $cart_item_key ] : null;
		if ( ! $item || empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
			return;
		}
		self::queue_browser_event( 'ecommerce.remove_from_cart', Tappd_WC_Payloads::product( $item['data'], (int) $item['quantity'] ) );
	}

	/**
	 * Queue an event for the browser SDK to send on its next flush.
	 *
	 * @param string $event_name Event name.
	 * @param array  $properties Properties.
	 */
	public static function queue_browser_event( $event_name, array $properties ) {
		if ( self::$suppress || ! tappd_wc()->is_enabled( 'enable_sdk' ) || ! WC()->session ) {
			return;
		}

		$properties = array_merge(
			array(
				'source'        => Tappd_WC_Plugin::SOURCE,
				'sourceAccount' => Tappd_WC_Plugin::source_account(),
			),
			$properties
		);

		$pending   = (array) WC()->session->get( self::SESSION_KEY, array() );
		$pending[] = array(
			'name'       => (string) apply_filters( 'tappd_wc_event_name', $event_name, $properties ),
			'properties' => (array) apply_filters( 'tappd_wc_event_properties', $properties, $event_name, array() ),
		);
		WC()->session->set( self::SESSION_KEY, array_slice( $pending, -self::MAX_PENDING ) );

		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( ! headers_sent() ) {
			wc_setcookie( self::PENDING_COOKIE, '1', 0, is_ssl(), false );
		}
	}

	/**
	 * wc-ajax=tappd_flush: hand queued events to the browser and clear them.
	 */
	public static function ajax_flush() {
		nocache_headers();
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'code' => 'invalid_nonce' ), 403 );
		}
		$events = array();
		if ( WC()->session ) {
			$events = (array) WC()->session->get( self::SESSION_KEY, array() );
			WC()->session->set( self::SESSION_KEY, array() );
		}
		wc_setcookie( self::PENDING_COOKIE, '', time() - YEAR_IN_SECONDS, is_ssl(), false );
		wp_send_json_success( array( 'events' => array_values( $events ) ) );
	}

	/**
	 * Tell the browser SDK to forget the identity on the next page.
	 */
	public static function on_logout() {
		wc_setcookie( self::RESET_COOKIE, '1', 0, is_ssl(), false );
	}

	/**
	 * wc-ajax=tappd_nonce: a fresh storefront nonce for the current visitor.
	 *
	 * Used when a page came from a full-page cache and its nonce has expired:
	 * the browser script fetches a new one and retries once. Read-only. Cross-site pages cannot read the response, so this does not
	 * weaken the nonce check on the endpoints that change data.
	 */
	public static function ajax_nonce() {
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::NONCE_ACTION ) ) );
	}

	/**
	 * wc-ajax=tappd_sw: the web push service worker, served from the store's own origin.
	 *
	 * Browsers only accept a same-origin worker, so this is a stub that loads the real one
	 * from the CDN. The SDK adds appId and apiUrl to the URL, and the CDN worker reads them there.
	 *
	 * The worker is registered under SW_SCOPE, not the site root: a browser keeps one worker
	 * per scope, so a root scope would replace another plugin's worker (PWA, other push tools).
	 * Push does not need the worker to control any page. Page caches skip wc-ajax requests,
	 * and the URL works with every permalink setting. Public and read-only, so no nonce.
	 */
	public static function ajax_service_worker() {
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Service-Worker-Allowed: ' . self::home_path() );
		}
		echo 'importScripts(' . wp_json_encode( Tappd_WC_Plugin::SW_CDN_URL, JSON_UNESCAPED_SLASHES ) . ");\n";
		exit;
	}
}

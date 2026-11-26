<?php
/**
 * Checkout started / abandoned checkout, with a one-click cart recovery link.
 *
 * Tappd's ingestion worker only detects abandoned checkouts for Shopify, so
 * the plugin does it itself:
 *
 *  1. On the checkout page the browser calls wc-ajax=tappd_checkout, and again
 *     when the shopper types a valid email (classic or block checkout).
 *  2. We send ecommerce.checkout_started once per cart and, once we know who
 *     the shopper is, schedule a check N minutes later (default 60).
 *  3. If no order was placed by then, we send ecommerce.checkout_abandoned
 *     with a `recoveryUrl` that rebuilds the cart. Use it in your Tappd
 *     cart-recovery journey email/SMS.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Abandoned checkout.
 */
class Tappd_WC_Abandoned_Checkout {

	const JOB_HOOK      = 'tappd_wc_check_abandoned';
	const SESSION_KEY   = 'tappd_checkout';
	const RESTORE_PARAM = 'tappd_restore';
	const RESTORE_TTL   = 7 * DAY_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wc_ajax_tappd_checkout', array( __CLASS__, 'ajax_checkout' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order_placed' ), 30 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order_placed' ), 30 );
		add_action( self::JOB_HOOK, array( __CLASS__, 'run_check' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_restore_cart' ), 30 );
	}

	/**
	 * Abandonment delay in seconds.
	 *
	 * @return int
	 */
	private static function delay() {
		$minutes = max( 15, (int) tappd_wc()->get_setting( 'abandoned_delay', 60 ) );
		return $minutes * MINUTE_IN_SECONDS;
	}

	/**
	 * wc-ajax=tappd_checkout.
	 */
	public static function ajax_checkout() {
		nocache_headers();
		if ( ! isset( $_POST[ Tappd_WC_Storefront::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ Tappd_WC_Storefront::NONCE_FIELD ] ) ), Tappd_WC_Storefront::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'code' => 'invalid_nonce' ), 403 );
		}

		if ( ! tappd_wc()->is_enabled( 'abandoned_checkout' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			wp_send_json_success( array() );
		}

		$email = isset( $_POST['email'] ) ? Tappd_WC_Identity::clean_email( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : '';

		$cart  = WC()->cart;
		$hash  = $cart->get_cart_hash();
		$state = (array) WC()->session->get( self::SESSION_KEY, array() );

		if ( empty( $state['hash'] ) || $state['hash'] !== $hash ) {
			if ( ! empty( $state['token'] ) ) {
				self::cancel( $state['token'] );
			}
			$state = array(
				'hash'    => $hash,
				'token'   => wp_generate_password( 32, false ),
				'started' => '',
				'email'   => '',
				'at'      => time(),
			);
		}

		$identity = is_user_logged_in() ? Tappd_WC_Identity::from_user( get_current_user_id() ) : array(
			'user_id'     => 0,
			'external_id' => '',
			'email'       => $email,
			'phone'       => '',
			'name'        => '',
			'anonymousId' => '',
		);
		if ( $email && empty( $identity['email'] ) ) {
			$identity['email'] = $email;
		}
		$identity['anonymousId'] = Tappd_WC_Identity::current_anonymous_id();

		$known      = Tappd_WC_Identity::has_identifier( $identity );
		$properties = self::cart_properties( $cart, $state['token'] );
		$response   = array();

		if ( '' === $state['started'] ) {
			if ( $known ) {
				Tappd_WC_Queue::identify_and_track( $identity, 'ecommerce.checkout_started', $properties );
				$state['started'] = 'server';
			} else {
				// Unknown shopper: let the browser SDK record it against the anonymous profile.
				$response['track'] = array(
					'name'       => apply_filters( 'tappd_wc_event_name', 'ecommerce.checkout_started', $properties ),
					'properties' => $properties,
				);
				$state['started']  = 'browser';
			}
		} elseif ( $known && 'browser' === $state['started'] && $identity['email'] !== $state['email'] ) {
			// Merge the anonymous browsing profile into the now-known shopper.
			Tappd_WC_Queue::push(
				array(
					array(
						'path' => '/identify',
						'body' => Tappd_WC_Identity::identify_body( $identity ),
					),
				)
			);
		}

		if ( $known && $identity['email'] !== $state['email'] ) {
			$state['email'] = (string) $identity['email'];
			self::schedule( $state['token'], $identity, $cart, $properties );
		}

		WC()->session->set( self::SESSION_KEY, $state );
		wp_send_json_success( $response );
	}

	/**
	 * Store what the check needs and schedule it.
	 *
	 * @param string  $token      Checkout token.
	 * @param array   $identity   Identity.
	 * @param WC_Cart $cart       Cart.
	 * @param array   $properties Event properties.
	 */
	private static function schedule( $token, array $identity, $cart, array $properties ) {
		$lines = array();
		foreach ( $cart->get_cart() as $item ) {
			$lines[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) $item['variation_id'],
				'quantity'     => (int) $item['quantity'],
				'variation'    => isset( $item['variation'] ) ? (array) $item['variation'] : array(),
			);
		}

		set_transient(
			'tappd_wc_ac_' . $token,
			array(
				'identity'   => $identity,
				'properties' => $properties,
				'started_at' => time(),
			),
			self::delay() + DAY_IN_SECONDS
		);
		set_transient( 'tappd_wc_cart_' . $token, $lines, self::RESTORE_TTL );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::JOB_HOOK, array( $token ), Tappd_WC_Plugin::AS_GROUP );
			as_schedule_single_action( time() + self::delay(), self::JOB_HOOK, array( $token ), Tappd_WC_Plugin::AS_GROUP );
		}
	}

	/**
	 * Cancel a pending check.
	 *
	 * @param string $token Token.
	 */
	private static function cancel( $token ) {
		delete_transient( 'tappd_wc_ac_' . $token );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::JOB_HOOK, array( $token ), Tappd_WC_Plugin::AS_GROUP );
		}
	}

	/**
	 * An order was placed from this session: the checkout converted.
	 */
	public static function on_order_placed() {
		if ( ! WC()->session ) {
			return;
		}
		$state = (array) WC()->session->get( self::SESSION_KEY, array() );
		if ( ! empty( $state['token'] ) ) {
			self::cancel( $state['token'] );
			delete_transient( 'tappd_wc_cart_' . $state['token'] );
		}
		WC()->session->set( self::SESSION_KEY, array() );
	}

	/**
	 * Background job: send checkout_abandoned if the shopper never ordered.
	 *
	 * @param string $token Token.
	 */
	public static function run_check( $token ) {
		$record = get_transient( 'tappd_wc_ac_' . $token );
		if ( ! is_array( $record ) ) {
			return;
		}
		delete_transient( 'tappd_wc_ac_' . $token );

		$identity = (array) $record['identity'];

		// Ordered in another session or device since the checkout started?
		$query = array(
			'limit'        => 1,
			'return'       => 'ids',
			'date_created' => '>=' . (int) $record['started_at'],
			'status'       => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ) ),
		);
		if ( ! empty( $identity['user_id'] ) ) {
			$query['customer_id'] = (int) $identity['user_id'];
		} elseif ( ! empty( $identity['email'] ) ) {
			$query['billing_email'] = $identity['email'];
		}
		if ( ( isset( $query['customer_id'] ) || isset( $query['billing_email'] ) ) && wc_get_orders( $query ) ) {
			return;
		}

		$properties                          = (array) $record['properties'];
		$properties['abandonedAfterMinutes'] = (int) round( self::delay() / MINUTE_IN_SECONDS );
		$properties['providerEventType']     = 'checkout.abandoned';
		$properties['providerEventId']       = 'checkout:' . $token . ':abandoned';

		Tappd_WC_Queue::identify_and_track( $identity, 'ecommerce.checkout_abandoned', $properties );
	}

	/**
	 * Properties shared by checkout_started and checkout_abandoned.
	 *
	 * @param WC_Cart $cart  Cart.
	 * @param string  $token Checkout token.
	 * @return array
	 */
	private static function cart_properties( $cart, $token ) {
		$items = Tappd_WC_Payloads::cart_items( $cart );
		return array(
			'checkoutId'        => $token,
			'total'             => (float) $cart->get_total( 'edit' ),
			'cartValue'         => (float) $cart->get_total( 'edit' ),
			'subtotal'          => (float) $cart->get_subtotal(),
			'currency'          => get_woocommerce_currency(),
			'items'             => $items,
			'itemCount'         => (int) $cart->get_cart_contents_count(),
			'coupons'           => array_values( $cart->get_applied_coupons() ),
			'checkoutUrl'       => wc_get_checkout_url(),
			'recoveryUrl'       => add_query_arg( self::RESTORE_PARAM, $token, wc_get_checkout_url() ),
			'providerObjectId'  => $token,
			'providerEventType' => 'checkout.started',
			'providerEventId'   => 'checkout:' . $token . ':started',
		);
	}

	/**
	 * ?tappd_restore=TOKEN rebuilds the abandoned cart and sends the shopper to checkout.
	 */
	public static function maybe_restore_cart() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable token is the credential; restoring only adds products to the visitor's own cart.
		if ( empty( $_GET[ self::RESTORE_PARAM ] ) || is_admin() || ! WC()->cart ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET[ self::RESTORE_PARAM ] ) ) );
		$lines = $token ? get_transient( 'tappd_wc_cart_' . $token ) : false;

		if ( is_array( $lines ) && WC()->cart->is_empty() ) {
			Tappd_WC_Storefront::$suppress = true;
			foreach ( $lines as $line ) {
				WC()->cart->add_to_cart( $line['product_id'], max( 1, $line['quantity'] ), $line['variation_id'], (array) $line['variation'] );
			}
			Tappd_WC_Storefront::$suppress = false;
		}

		wp_safe_redirect( remove_query_arg( self::RESTORE_PARAM ) );
		exit;
	}
}

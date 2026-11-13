<?php
/**
 * Order lifecycle → Tappd events.
 *
 *   order placed (non-draft)     → ecommerce.order_created
 *   any later status change      → ecommerce.order_updated
 *   first time the order is paid → ecommerce.purchase  (drives revenue, LTV, AOV)
 *   refund                       → ecommerce.order_refunded
 *
 * Hooks only enqueue a small job; the payload is built in the background from
 * the saved order, so checkout is never slowed down by Tappd.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order events.
 */
class Tappd_WC_Order_Events {

	const JOB_HOOK = 'tappd_wc_order_event';

	/**
	 * Keys already enqueued in this request (guards against duplicate hooks).
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Remember the browser's anonymous ID on the order (classic + block checkout).
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'attach_anonymous_id' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'attach_anonymous_id' ) );

		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout_processed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'maybe_created' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_payment_complete' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refunded' ), 20, 2 );

		add_action( self::JOB_HOOK, array( __CLASS__, 'run_job' ), 10, 3 );
	}

	/**
	 * Store the SDK anonymous ID on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function attach_anonymous_id( $order ) {
		$anon = Tappd_WC_Identity::current_anonymous_id();
		if ( $anon && $order instanceof WC_Order ) {
			$order->update_meta_data( '_tappd_anonymous_id', $anon );
		}
	}

	/**
	 * Hook: woocommerce_new_order.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order.
	 */
	public static function on_new_order( $order_id, $order = null ) {
		self::maybe_created( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/**
	 * Hook: woocommerce_checkout_order_processed.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Posted data.
	 * @param WC_Order $order    Order.
	 */
	public static function on_checkout_processed( $order_id, $posted = array(), $order = null ) {
		self::maybe_created( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/**
	 * Send order_created once per order, skipping drafts.
	 *
	 * @param WC_Order|false $order Order.
	 */
	public static function maybe_created( $order ) {
		if ( ! self::is_trackable( $order ) || self::predates_connection( $order ) ) {
			return;
		}
		if ( self::claim( $order, '_tappd_created_sent' ) ) {
			self::enqueue( $order->get_id(), 'order.created' );
		}
		self::maybe_purchase( $order );
	}

	/**
	 * Hook: woocommerce_order_status_changed.
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! self::is_trackable( $order ) ) {
			return;
		}

		$was_draft = in_array( $from, array( 'checkout-draft', 'auto-draft', 'draft' ), true );
		$created   = (bool) $order->get_meta( '_tappd_created_sent' );

		self::maybe_created( $order );

		if ( ! $was_draft && $created ) {
			self::enqueue(
				$order->get_id(),
				'order.updated',
				array(
					'from' => $from,
					'to'   => $to,
				)
			);
		}
	}

	/**
	 * Hook: woocommerce_payment_complete.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_payment_complete( $order_id ) {
		self::maybe_purchase( wc_get_order( $order_id ) );
	}

	/**
	 * Send ecommerce.purchase the first time an order counts as paid.
	 *
	 * @param WC_Order|false $order Order.
	 */
	public static function maybe_purchase( $order ) {
		if ( ! self::is_trackable( $order ) || ! $order->is_paid() || self::predates_connection( $order ) ) {
			return;
		}
		if ( self::claim( $order, '_tappd_purchase_sent' ) ) {
			self::enqueue( $order->get_id(), 'order.paid' );
		}
	}

	/**
	 * Hook: woocommerce_order_refunded.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function on_refunded( $order_id, $refund_id ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_trackable( $order ) || ! $order->get_meta( '_tappd_purchase_sent' ) ) {
			return; // Tappd never saw this purchase, so a refund would only distort revenue.
		}
		self::enqueue( (int) $order_id, 'order.refunded', array( 'refund_id' => (int) $refund_id ) );
	}

	/**
	 * Background job: build the payload from the saved order and send it.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event_type order.created|order.updated|order.paid|order.refunded.
	 * @param array  $extra      Extra context.
	 */
	public static function run_job( $order_id, $event_type, $extra = array() ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$identity = Tappd_WC_Identity::from_order( $order );
		$traits   = Tappd_WC_Payloads::customer_traits( (int) $order->get_customer_id(), $order );
		$extra    = (array) $extra;

		switch ( $event_type ) {
			case 'order.created':
				Tappd_WC_Queue::identify_and_track( $identity, 'ecommerce.order_created', Tappd_WC_Payloads::order( $order, $event_type ), $traits );
				break;

			case 'order.updated':
				$props = Tappd_WC_Payloads::order( $order, $event_type . ':' . ( isset( $extra['to'] ) ? $extra['to'] : '' ) );
				if ( isset( $extra['from'] ) ) {
					$props['previousStatus'] = $extra['from'];
				}
				if ( isset( $extra['to'] ) ) {
					$props['status'] = $extra['to'];
				}
				Tappd_WC_Queue::track( $identity, 'ecommerce.order_updated', $props );
				break;

			case 'order.paid':
				Tappd_WC_Queue::identify_and_track( $identity, 'ecommerce.purchase', Tappd_WC_Payloads::order( $order, $event_type ), $traits );
				break;

			case 'order.refunded':
				$refund = isset( $extra['refund_id'] ) ? wc_get_order( $extra['refund_id'] ) : null;
				Tappd_WC_Queue::track(
					$identity,
					'ecommerce.order_refunded',
					array(
						'orderId'           => (string) $order->get_id(),
						'orderNumber'       => (string) $order->get_order_number(),
						'refundId'          => $refund ? (string) $refund->get_id() : null,
						'amount'            => $refund ? (float) $refund->get_amount() : (float) $order->get_total_refunded(),
						'totalRefunded'     => (float) $order->get_total_refunded(),
						'reason'            => $refund ? $refund->get_reason() : '',
						'currency'          => $order->get_currency(),
						'financial_status'  => Tappd_WC_Payloads::financial_status( $order ),
						'providerObjectId'  => (string) $order->get_id(),
						'providerEventType' => $event_type,
						'providerEventId'   => 'refund:' . ( $refund ? $refund->get_id() : $order->get_id() ),
					)
				);
				break;
		}
	}

	/**
	 * Whether an order should produce events.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	private static function is_trackable( $order ) {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return false;
		}
		if ( in_array( $order->get_status(), array( 'checkout-draft', 'auto-draft', 'draft', 'trash' ), true ) ) {
			return false;
		}
		/**
		 * Filter whether an order is sent to Tappd.
		 *
		 * @param bool     $track Whether to track.
		 * @param WC_Order $order Order.
		 */
		return (bool) apply_filters( 'tappd_wc_track_order', true, $order );
	}

	/**
	 * Orders placed before the store was connected never produce created/purchase
	 * events, so editing an old order cannot inflate today's revenue in Tappd.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function predates_connection( $order ) {
		$connected_at = (int) get_option( 'tappd_wc_connected_at', 0 );
		$created      = $order->get_date_created();
		return $connected_at > 0 && $created && $created->getTimestamp() < $connected_at - HOUR_IN_SECONDS;
	}

	/**
	 * Atomically-enough mark a once-only event as sent. Returns true the first time.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $meta_key Meta key.
	 * @return bool
	 */
	private static function claim( $order, $meta_key ) {
		$key = $order->get_id() . $meta_key;
		if ( isset( self::$seen[ $key ] ) ) {
			return false;
		}
		self::$seen[ $key ] = true;

		// Re-read from storage: the instance passed to a hook can be stale.
		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh && $fresh->get_meta( $meta_key ) ) {
			return false;
		}

		$order->update_meta_data( $meta_key, time() );
		$order->save_meta_data();
		return true;
	}

	/**
	 * Enqueue the background job.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event_type Event type.
	 * @param array  $extra      Extra context.
	 */
	private static function enqueue( $order_id, $event_type, array $extra = array() ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::JOB_HOOK, array( (int) $order_id, $event_type, $extra ), Tappd_WC_Plugin::AS_GROUP );
		} else {
			self::run_job( $order_id, $event_type, $extra );
		}
	}
}

<?php
/**
 * Customer accounts → Tappd profiles.
 *
 *   account created → identify + ecommerce.customer_created
 *   account updated → identify + ecommerce.customer_updated
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer events.
 */
class Tappd_WC_Customer_Events {

	const JOB_HOOK = 'tappd_wc_customer_event';

	/**
	 * User IDs already queued in this request.
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_created' ), 20 );
		add_action( 'woocommerce_update_customer', array( __CLASS__, 'on_updated' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'on_updated' ), 20 );
		add_action( self::JOB_HOOK, array( __CLASS__, 'run_job' ), 10, 2 );
	}

	/**
	 * New customer account.
	 *
	 * @param int $user_id User ID.
	 */
	public static function on_created( $user_id ) {
		self::enqueue( (int) $user_id, 'created' );
	}

	/**
	 * Updated customer account.
	 *
	 * @param int $user_id User ID.
	 */
	public static function on_updated( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! in_array( 'customer', (array) $user->roles, true ) ) {
			return;
		}
		self::enqueue( (int) $user_id, 'updated' );
	}

	/**
	 * Background job.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    created|updated.
	 */
	public static function run_job( $user_id, $type ) {
		if ( ! get_userdata( (int) $user_id ) ) {
			return;
		}
		$identity = Tappd_WC_Identity::from_user( (int) $user_id );
		$traits   = Tappd_WC_Payloads::customer_traits( (int) $user_id );

		Tappd_WC_Queue::identify_and_track(
			$identity,
			'created' === $type ? 'ecommerce.customer_created' : 'ecommerce.customer_updated',
			array(
				'email'             => $identity['email'],
				'customerId'        => (string) $user_id,
				'providerObjectId'  => (string) $user_id,
				'providerEventType' => 'customer.' . $type,
			),
			$traits
		);
	}

	/**
	 * Enqueue once per user per request; "created" wins over "updated".
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    Type.
	 */
	private static function enqueue( $user_id, $type ) {
		if ( $user_id <= 0 ) {
			return;
		}
		if ( isset( self::$seen[ $user_id ] ) ) {
			if ( 'created' !== $type || 'created' === self::$seen[ $user_id ] ) {
				return;
			}
			// The account was saved (update hook) before WooCommerce announced it as new: replace the queued update.
			if ( function_exists( 'as_unschedule_action' ) ) {
				as_unschedule_action( self::JOB_HOOK, array( $user_id, 'updated' ), Tappd_WC_Plugin::AS_GROUP );
			}
		}
		self::$seen[ $user_id ] = $type;

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::JOB_HOOK, array( $user_id, $type ), Tappd_WC_Plugin::AS_GROUP );
		} else {
			self::run_job( $user_id, $type );
		}
	}
}

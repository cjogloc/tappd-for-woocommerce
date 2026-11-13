<?php
/**
 * Background delivery through Action Scheduler (bundled with WooCommerce).
 *
 * Checkout never waits on Tappd: every server-side call is queued and sent
 * from a background job, with retries on network errors, 429 and 5xx.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
class Tappd_WC_Queue {

	const HOOK         = 'tappd_wc_dispatch';
	const MAX_ATTEMPTS = 6;

	/**
	 * Register the job handler.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'handle' ), 10, 2 );
	}

	/**
	 * Queue one or more API calls, sent in order by a single job.
	 *
	 * @param array $calls List of array( 'path' => '/track', 'body' => array(...) ).
	 */
	public static function push( array $calls ) {
		$calls = array_values( array_filter( $calls ) );
		if ( empty( $calls ) || ! tappd_wc()->is_connected() ) {
			return;
		}

		/**
		 * Filter queued Tappd API calls before they are scheduled. Return an empty array to drop them.
		 *
		 * @param array $calls Calls.
		 */
		$calls = (array) apply_filters( 'tappd_wc_queued_calls', $calls );
		if ( empty( $calls ) ) {
			return;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $calls, 0 ), Tappd_WC_Plugin::AS_GROUP );
			return;
		}

		self::handle( $calls, 0 );
	}

	/**
	 * Shortcut: identify the customer, then track an event.
	 *
	 * @param array  $identity   Identity fields from Tappd_WC_Identity.
	 * @param string $event_name Event name.
	 * @param array  $properties Event properties.
	 * @param array  $traits     Optional profile fields to send with identify.
	 */
	public static function identify_and_track( array $identity, $event_name, array $properties, array $traits = array() ) {
		if ( ! Tappd_WC_Identity::has_identifier( $identity ) ) {
			return;
		}
		self::push(
			array(
				array(
					'path' => '/identify',
					'body' => Tappd_WC_Identity::identify_body( $identity, $traits ),
				),
				array(
					'path' => '/track',
					'body' => Tappd_WC_Identity::track_body( $identity, $event_name, $properties ),
				),
			)
		);
	}

	/**
	 * Shortcut: track an event for an already-identified customer.
	 *
	 * @param array  $identity   Identity fields from Tappd_WC_Identity.
	 * @param string $event_name Event name.
	 * @param array  $properties Event properties.
	 */
	public static function track( array $identity, $event_name, array $properties ) {
		if ( ! Tappd_WC_Identity::has_identifier( $identity ) ) {
			return;
		}
		self::push(
			array(
				array(
					'path' => '/track',
					'body' => Tappd_WC_Identity::track_body( $identity, $event_name, $properties ),
				),
			)
		);
	}

	/**
	 * Job handler.
	 *
	 * @param array $calls   Calls to send.
	 * @param int   $attempt Attempt number, starting at 0.
	 * @throws Exception When a call fails permanently, so Action Scheduler records it as failed.
	 */
	public static function handle( $calls, $attempt = 0 ) {
		$calls   = (array) $calls;
		$attempt = (int) $attempt;

		foreach ( $calls as $index => $call ) {
			if ( empty( $call['path'] ) || ! isset( $call['body'] ) ) {
				continue;
			}

			$result = Tappd_WC_API_Client::post( (string) $call['path'], (array) $call['body'] );
			if ( ! is_wp_error( $result ) ) {
				continue;
			}

			$data      = (array) $result->get_error_data();
			$retryable = ! isset( $data['status'] ) || ! empty( $data['retryable'] );
			$remaining = array_slice( $calls, $index );

			if ( $retryable && $attempt + 1 < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
				// Back off 1, 4, 9, 16, 25 minutes.
				$delay = MINUTE_IN_SECONDS * ( $attempt + 1 ) * ( $attempt + 1 );
				as_schedule_single_action( time() + $delay, self::HOOK, array( $remaining, $attempt + 1 ), Tappd_WC_Plugin::AS_GROUP );
				self::log( 'warning', sprintf( 'Retrying %s in %ds: %s', $call['path'], $delay, $result->get_error_message() ) );
				return;
			}

			self::log( 'error', sprintf( 'Giving up on %s: %s', $call['path'], $result->get_error_message() ) );
			throw new Exception( esc_html( 'Tappd: ' . $result->get_error_message() ) );
		}
	}

	/**
	 * Write to WooCommerce → Status → Logs (source "tappd").
	 *
	 * @param string $level   Log level.
	 * @param string $message Message.
	 */
	public static function log( $level, $message ) {
		if ( 'error' !== $level && ! tappd_wc()->is_enabled( 'debug', 'no' ) ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'tappd' ) );
		}
	}
}

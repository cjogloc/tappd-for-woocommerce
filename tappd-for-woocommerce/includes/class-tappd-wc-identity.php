<?php
/**
 * Builds the identity part of Tappd API requests.
 *
 * Registered customers: external_id = WordPress user ID (the browser SDK uses
 * the same value), plus a `woocommerce_customer_id` alias.
 * Guests: email (and phone). The browser's anonymous ID, captured in the
 * `tappd_aid` cookie, is attached so Tappd merges pre-checkout browsing
 * into the same profile.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Identity helpers.
 */
class Tappd_WC_Identity {

	const ANON_COOKIE = 'tappd_aid';
	const ALIAS_TYPE  = 'woocommerce_customer_id';

	/**
	 * External ID for a WordPress user.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function external_id( $user_id ) {
		/**
		 * Filter the Tappd external_id for a WordPress user.
		 *
		 * @param string $external_id Default: the user ID.
		 * @param int    $user_id     User ID.
		 */
		return (string) apply_filters( 'tappd_wc_external_id', (string) absint( $user_id ), absint( $user_id ) );
	}

	/**
	 * Identity from a registered user.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function from_user( $user_id ) {
		$customer = new WC_Customer( absint( $user_id ) );
		$name     = trim( $customer->get_first_name() . ' ' . $customer->get_last_name() );
		if ( '' === $name ) {
			$name = trim( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() );
		}

		return array(
			'user_id'     => absint( $user_id ),
			'external_id' => self::external_id( $user_id ),
			'email'       => self::clean_email( $customer->get_email() ? $customer->get_email() : $customer->get_billing_email() ),
			'phone'       => self::clean_phone( $customer->get_billing_phone() ),
			'name'        => $name,
			'anonymousId' => '',
		);
	}

	/**
	 * Identity from an order (registered or guest).
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function from_order( $order ) {
		$user_id = (int) $order->get_customer_id();

		return array(
			'user_id'     => $user_id,
			'external_id' => $user_id > 0 ? self::external_id( $user_id ) : '',
			'email'       => self::clean_email( $order->get_billing_email() ),
			'phone'       => self::clean_phone( $order->get_billing_phone() ),
			'name'        => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'anonymousId' => (string) $order->get_meta( '_tappd_anonymous_id' ),
		);
	}

	/**
	 * Whether the identity has something Tappd can key a profile on.
	 *
	 * @param array $identity Identity.
	 * @return bool
	 */
	public static function has_identifier( array $identity ) {
		return ! empty( $identity['external_id'] ) || ! empty( $identity['email'] ) || ! empty( $identity['phone'] );
	}

	/**
	 * Body for POST /identify.
	 *
	 * @param array $identity Identity.
	 * @param array $traits   Profile attributes.
	 * @return array
	 */
	public static function identify_body( array $identity, array $traits = array() ) {
		$body = self::base( $identity );

		if ( ! empty( $identity['name'] ) ) {
			$body['name'] = $identity['name'];
		}
		if ( ! empty( $identity['user_id'] ) ) {
			$body['alias'] = array(
				'type'  => self::ALIAS_TYPE,
				'value' => (string) $identity['user_id'],
			);
		}
		if ( ! empty( $traits ) ) {
			$body['attributes'] = $traits;
		}

		return $body;
	}

	/**
	 * Body for POST /track.
	 *
	 * @param array  $identity   Identity.
	 * @param string $event_name Event name.
	 * @param array  $properties Properties.
	 * @return array
	 */
	public static function track_body( array $identity, $event_name, array $properties ) {
		/**
		 * Filter the event name sent to Tappd.
		 *
		 * @param string $event_name Event name.
		 * @param array  $properties Properties.
		 */
		$event_name = (string) apply_filters( 'tappd_wc_event_name', $event_name, $properties );

		$properties = array_merge(
			array(
				'source'        => Tappd_WC_Plugin::SOURCE,
				'sourceAccount' => Tappd_WC_Plugin::source_account(),
			),
			$properties
		);

		/**
		 * Filter event properties sent to Tappd.
		 *
		 * @param array  $properties Properties.
		 * @param string $event_name Event name.
		 * @param array  $identity   Identity.
		 */
		$properties = (array) apply_filters( 'tappd_wc_event_properties', $properties, $event_name, $identity );

		return array_merge(
			self::base( $identity ),
			array(
				'eventName'  => $event_name,
				'properties' => $properties,
			)
		);
	}

	/**
	 * Identifier fields common to identify and track.
	 *
	 * @param array $identity Identity.
	 * @return array
	 */
	private static function base( array $identity ) {
		$body = array();
		foreach ( array( 'external_id', 'email', 'phone', 'anonymousId' ) as $key ) {
			if ( ! empty( $identity[ $key ] ) ) {
				$body[ $key ] = (string) $identity[ $key ];
			}
		}
		$tz = wp_timezone_string();
		if ( $tz && false === strpos( $tz, ':' ) ) {
			$body['timezone'] = $tz;
		}
		return $body;
	}

	/**
	 * The browser SDK anonymous ID from the current request, if any.
	 *
	 * @return string
	 */
	public static function current_anonymous_id() {
		if ( empty( $_COOKIE[ self::ANON_COOKIE ] ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( $_COOKIE[ self::ANON_COOKIE ] ) );
		return preg_match( '/^anon_[a-z0-9]{6,60}$/i', $value ) ? $value : '';
	}

	/**
	 * Normalize an email.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function clean_email( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Keep phone numbers that look usable.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	public static function clean_phone( $phone ) {
		$phone  = trim( (string) $phone );
		$digits = preg_replace( '/\D+/', '', $phone );
		return strlen( $digits ) >= 7 ? $phone : '';
	}
}

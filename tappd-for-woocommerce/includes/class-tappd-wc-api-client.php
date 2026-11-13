<?php
/**
 * HTTP client for the Tappd ingestion API (sdk.tappd.io).
 *
 * Auth is the public App ID in the X-App-Id header, the same credential the
 * browser SDK uses. Billing state comes back from the API: an organization
 * without an active Tappd (Stripe) subscription gets HTTP 403 with a
 * SUBSCRIPTION_REQUIRED / TRIAL_EXPIRED code, which we surface in wp-admin.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * API client.
 */
class Tappd_WC_API_Client {

	/** Option holding the last account-level problem (bad App ID, unpaid subscription). */
	const STATUS_OPTION = 'tappd_wc_account_status';

	/**
	 * POST JSON to an ingestion endpoint.
	 *
	 * @param string $path    Endpoint path, e.g. '/track'.
	 * @param array  $body    Request body.
	 * @param string $app_id  Optional App ID override (used by "test connection").
	 * @return array|WP_Error Decoded response body on 2xx.
	 */
	public static function post( $path, array $body, $app_id = '' ) {
		$app_id = $app_id ? $app_id : tappd_wc()->app_id();
		if ( '' === $app_id ) {
			return new WP_Error( 'tappd_not_connected', __( 'Tappd App ID is not configured.', 'tappd-for-woocommerce' ) );
		}

		$body['appId'] = $app_id;

		$response = wp_remote_post(
			tappd_wc()->api_url() . $path,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'X-App-Id'     => $app_id,
					'User-Agent'   => 'TappdWooCommerce/' . TAPPD_WC_VERSION . '; WordPress/' . get_bloginfo( 'version' ) . '; WooCommerce/' . WC()->version,
				),
				'body'        => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( $code >= 200 && $code < 300 ) {
			self::clear_account_status();
			return $decoded;
		}

		$api_code = isset( $decoded['code'] ) ? (string) $decoded['code'] : '';
		$message  = isset( $decoded['message'] ) ? (string) $decoded['message'] : ( isset( $decoded['error'] ) ? (string) $decoded['error'] : '' );

		if ( 401 === $code ) {
			self::set_account_status( 'invalid_app_id', $message );
		} elseif ( 403 === $code && in_array( $api_code, array( 'SUBSCRIPTION_REQUIRED', 'TRIAL_EXPIRED', 'SUBSCRIPTION_INACTIVE', 'PAYMENT_REQUIRED' ), true ) ) {
			self::set_account_status( 'subscription', $message, $api_code );
		}

		return new WP_Error(
			'tappd_http_' . $code,
			$message ? $message : sprintf( /* translators: %d: HTTP status code */ __( 'Tappd API returned HTTP %d.', 'tappd-for-woocommerce' ), $code ),
			array(
				'status'    => $code,
				'retryable' => 429 === $code || $code >= 500,
			)
		);
	}

	/**
	 * Check an App ID without writing any data.
	 *
	 * Uses a read-only endpoint behind the same App ID + subscription gate as
	 * /track: 401 means the App ID is wrong, 403 means the Tappd subscription
	 * is not active, and anything else means the store can send events.
	 *
	 * @param string $app_id App ID.
	 * @return array{ok:bool,type:string,message:string}
	 */
	public static function test_connection( $app_id ) {
		$response = wp_remote_get(
			tappd_wc()->api_url() . '/web-push/vapid-public-key',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Accept'   => 'application/json',
					'X-App-Id' => $app_id,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'type'    => 'network',
				'message' => $response->get_error_message(),
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$message = is_array( $decoded ) && ! empty( $decoded['message'] ) ? (string) $decoded['message'] : '';

		if ( 401 === $code ) {
			self::set_account_status( 'invalid_app_id', $message );
			return array(
				'ok'      => false,
				'type'    => 'invalid_app_id',
				'message' => $message,
			);
		}
		if ( 403 === $code ) {
			self::set_account_status( 'subscription', $message, is_array( $decoded ) && isset( $decoded['code'] ) ? (string) $decoded['code'] : '' );
			return array(
				'ok'      => false,
				'type'    => 'subscription',
				'message' => $message,
			);
		}
		if ( $code >= 500 || 0 === $code ) {
			return array(
				'ok'      => false,
				'type'    => 'network',
				'message' => sprintf( 'HTTP %d', $code ),
			);
		}

		self::clear_account_status();
		return array(
			'ok'      => true,
			'type'    => 'ok',
			'message' => '',
		);
	}

	/**
	 * Remember an account-level problem so wp-admin can show it.
	 *
	 * @param string $type     invalid_app_id|subscription.
	 * @param string $message  API message.
	 * @param string $api_code API error code.
	 */
	private static function set_account_status( $type, $message, $api_code = '' ) {
		update_option(
			self::STATUS_OPTION,
			array(
				'type'    => $type,
				'code'    => $api_code,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Clear a stored problem after a successful call.
	 */
	private static function clear_account_status() {
		if ( false !== get_option( self::STATUS_OPTION, false ) ) {
			delete_option( self::STATUS_OPTION );
		}
	}

	/**
	 * Current account problem, if any.
	 *
	 * @return array|null
	 */
	public static function account_status() {
		$status = get_option( self::STATUS_OPTION, null );
		return is_array( $status ) ? $status : null;
	}
}

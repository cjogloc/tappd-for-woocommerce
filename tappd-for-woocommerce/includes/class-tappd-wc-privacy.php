<?php
/**
 * Suggested privacy policy text (Settings → Privacy → Policy Guide).
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Privacy.
 */
class Tappd_WC_Privacy {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/**
	 * Add suggested policy text.
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'This store uses Tappd for customer messaging and analytics. Adjust this text to match your settings.', 'tappd-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'We share your name, email address, phone number, billing location, orders, and the products you view or add to your cart with Tappd (tappd.io), which processes this data on our behalf to send order updates and marketing messages by email, SMS, push and in-app messages, and to measure their performance.', 'tappd-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you enter your email address at checkout but do not complete your order, we may use it to remind you about your cart.', 'tappd-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you ask to be told when a sold-out product is back in stock, we share your email address and the product with Tappd, and email you when it is available again.', 'tappd-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Tappd stores an anonymous identifier in your browser\'s local storage and a "tappd_aid" cookie to connect your visits to your profile.', 'tappd-for-woocommerce' ) . '</p>';
		$content .= '<p>' . wp_kses_post( __( 'Tappd privacy policy: <a href="https://tappd.io/privacy">https://tappd.io/privacy</a>', 'tappd-for-woocommerce' ) ) . '</p>';

		wp_add_privacy_policy_content( 'Tappd for WooCommerce', wp_kses_post( $content ) );
	}
}

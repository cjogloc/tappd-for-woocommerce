<?php
/**
 * Plugin Name:          Tappd for WooCommerce
 * Plugin URI:           https://tappd.io/integrations/woocommerce
 * Description:          Connect your WooCommerce store to Tappd. Sync customers, orders and carts, recover abandoned checkouts, and send email, SMS, push and in-app journeys.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Tappd
 * Author URI:           https://tappd.io
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          tappd-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3.0
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

define( 'TAPPD_WC_VERSION', '1.0.0' );
define( 'TAPPD_WC_FILE', __FILE__ );
define( 'TAPPD_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'TAPPD_WC_URL', plugin_dir_url( __FILE__ ) );

// Declare compatibility with HPOS (custom order tables) and the Cart/Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Shorthand accessor.
 *
 * @return Tappd_WC_Plugin
 */
function tappd_wc() {
	return Tappd_WC_Plugin::instance();
}

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					$screen = get_current_screen();
					if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'Tappd for WooCommerce requires WooCommerce to be installed and active.', 'tappd-for-woocommerce' ) .
						'</p></div>';
				}
			);
			return;
		}

		require_once TAPPD_WC_PATH . 'includes/class-tappd-wc-plugin.php';
		Tappd_WC_Plugin::instance();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'tappd-wc' );
		}
	}
);

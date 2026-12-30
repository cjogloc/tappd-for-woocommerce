<?php
/**
 * Plugin bootstrap and settings access.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Tappd_WC_Plugin {

	/** Option key WooCommerce uses for WC_Integration settings. */
	const OPTION_KEY = 'woocommerce_tappd_settings';

	/** Default ingestion API base URL. */
	const DEFAULT_API_URL = 'https://sdk.tappd.io/api/v1/sdk';

	/** Tappd dashboard base URL. */
	const DASHBOARD_URL = 'https://app.tappd.io';

	/** Web SDK CDN URL (moving v1 alias). */
	const SDK_CDN_URL = 'https://cdn.tappd.io/web-sdk/v1/tappd-sdk.min.js';

	/** Web push service worker CDN URL (moving v1 alias). */
	const SW_CDN_URL = 'https://cdn.tappd.io/web-sdk/v1/tappd-sw.js';

	/** Action Scheduler group for every job this plugin creates. */
	const AS_GROUP = 'tappd-wc';

	/** Source label sent with every server-side event. */
	const SOURCE = 'woocommerce';

	/**
	 * Singleton.
	 *
	 * @var Tappd_WC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Get the instance.
	 *
	 * @return Tappd_WC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Load files and register core hooks.
	 */
	private function __construct() {
		$includes = array(
			'class-tappd-wc-api-client.php',
			'class-tappd-wc-queue.php',
			'class-tappd-wc-identity.php',
			'class-tappd-wc-payloads.php',
			'class-tappd-wc-order-events.php',
			'class-tappd-wc-customer-events.php',
			'class-tappd-wc-storefront.php',
			'class-tappd-wc-abandoned-checkout.php',
			'class-tappd-wc-back-in-stock.php',
			'class-tappd-wc-customer-sync.php',
			'class-tappd-wc-privacy.php',
			'class-tappd-wc-admin.php',
		);
		foreach ( $includes as $file ) {
			require_once TAPPD_WC_PATH . 'includes/' . $file;
		}

		add_filter( 'woocommerce_integrations', array( $this, 'register_integration' ) );
		add_action( 'update_option_' . self::OPTION_KEY, array( $this, 'flush_settings_cache' ) );
	}

	/**
	 * Start the modules. Runs after the singleton is stored, because modules call tappd_wc().
	 */
	private function boot() {
		Tappd_WC_Queue::init();
		Tappd_WC_Privacy::init();

		if ( is_admin() ) {
			Tappd_WC_Admin::init();
		}

		if ( ! $this->is_connected() ) {
			return;
		}

		Tappd_WC_Order_Events::init();
		Tappd_WC_Customer_Events::init();
		Tappd_WC_Storefront::init();
		Tappd_WC_Abandoned_Checkout::init();
		Tappd_WC_Back_In_Stock::init();
		Tappd_WC_Customer_Sync::init();
	}

	/**
	 * Register the settings screen under WooCommerce → Settings → Integration.
	 *
	 * @param array $integrations Registered integrations.
	 * @return array
	 */
	public function register_integration( $integrations ) {
		require_once TAPPD_WC_PATH . 'includes/class-tappd-wc-integration.php';
		$integrations[] = 'Tappd_WC_Integration';
		return $integrations;
	}

	/**
	 * Drop the settings cache after save.
	 */
	public function flush_settings_cache() {
		$this->settings = null;
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	public function get_setting( $key, $fallback = '' ) {
		if ( null === $this->settings ) {
			$this->settings = (array) get_option( self::OPTION_KEY, array() );
		}
		return isset( $this->settings[ $key ] ) && '' !== $this->settings[ $key ] ? $this->settings[ $key ] : $fallback;
	}

	/**
	 * Whether a yes/no setting is on.
	 *
	 * @param string $key     Setting key.
	 * @param string $fallback Fallback, 'yes' or 'no'.
	 * @return bool
	 */
	public function is_enabled( $key, $fallback = 'yes' ) {
		return 'yes' === $this->get_setting( $key, $fallback );
	}

	/**
	 * The public Tappd App ID.
	 *
	 * @return string
	 */
	public function app_id() {
		return trim( (string) $this->get_setting( 'app_id' ) );
	}

	/**
	 * Ingestion API base URL, without a trailing slash.
	 *
	 * @return string
	 */
	public function api_url() {
		return untrailingslashit( (string) $this->get_setting( 'api_url', self::DEFAULT_API_URL ) );
	}

	/**
	 * Whether the store has an App ID configured.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== $this->app_id();
	}

	/**
	 * Host name used as `sourceAccount` on events.
	 *
	 * @return string
	 */
	public static function source_account() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}
}

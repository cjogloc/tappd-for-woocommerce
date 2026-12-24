<?php
/**
 * Settings screen: WooCommerce → Settings → Integration → Tappd.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tappd integration settings.
 */
class Tappd_WC_Integration extends WC_Integration {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'tappd';
		$this->method_title       = __( 'Tappd', 'tappd-for-woocommerce' );
		$this->method_description = __( 'Send customers, orders, carts and checkouts to Tappd and run email, SMS, push and in-app journeys. Billing for Tappd is handled in your Tappd account, not in WordPress.', 'tappd-for-woocommerce' );

		$this->init_form_fields();
		$this->init_settings();

		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'connection_title'   => array(
				'title'       => __( 'Connection', 'tappd-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: 1: register link, 2: dashboard link */
					__( 'No Tappd account yet? <a href="%1$s" target="_blank" rel="noopener">Create one</a> and choose a plan. Then, in the <a href="%2$s" target="_blank" rel="noopener">Tappd dashboard</a>, go to <strong>Settings → Developers → Apps</strong>, create a <strong>Web</strong> app for this store and paste its App ID below.', 'tappd-for-woocommerce' ),
					esc_url( Tappd_WC_Admin::register_url() ),
					esc_url( Tappd_WC_Plugin::DASHBOARD_URL )
				),
			),
			'app_id'             => array(
				'title'             => __( 'App ID', 'tappd-for-woocommerce' ),
				'type'              => 'text',
				'description'       => __( 'The public App ID of your Tappd Web app. It is safe to expose in the browser; no secret key is needed.', 'tappd-for-woocommerce' ),
				'desc_tip'          => true,
				'default'           => '',
				'custom_attributes' => array(
					'autocomplete' => 'off',
					'spellcheck'   => 'false',
				),
			),
			'storefront_title'   => array(
				'title' => __( 'Storefront', 'tappd-for-woocommerce' ),
				'type'  => 'title',
			),
			'enable_sdk'         => array(
				'title'       => __( 'Web SDK', 'tappd-for-woocommerce' ),
				'label'       => __( 'Load the Tappd Web SDK on the storefront', 'tappd-for-woocommerce' ),
				'type'        => 'checkbox',
				'default'     => 'yes',
				'description' => __( 'Tracks page views, product views and cart changes, and identifies logged-in customers. Orders are always sent from the server.', 'tappd-for-woocommerce' ),
			),
			'enable_in_app'      => array(
				'title'   => __( 'In-app messages', 'tappd-for-woocommerce' ),
				'label'   => __( 'Show Tappd in-app messages, banners and sign-up forms', 'tappd-for-woocommerce' ),
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			'respect_consent'    => array(
				'title'       => __( 'Cookie consent', 'tappd-for-woocommerce' ),
				'label'       => __( 'Wait for visitor consent before loading the SDK', 'tappd-for-woocommerce' ),
				'type'        => 'checkbox',
				'default'     => 'no',
				'description' => __( 'Uses the WP Consent API (supported by Complianz, CookieYes, Cookiebot and others). The SDK loads only after the visitor allows "marketing" cookies.', 'tappd-for-woocommerce' ),
			),
			'recovery_title'     => array(
				'title' => __( 'Abandoned checkout', 'tappd-for-woocommerce' ),
				'type'  => 'title',
			),
			'abandoned_checkout' => array(
				'title'       => __( 'Abandoned checkout', 'tappd-for-woocommerce' ),
				'label'       => __( 'Send checkout started and checkout abandoned events', 'tappd-for-woocommerce' ),
				'type'        => 'checkbox',
				'default'     => 'yes',
				'description' => __( 'Captures the email typed at checkout so Tappd can send recovery messages. Each event includes a recoveryUrl that rebuilds the cart. Mention this in your privacy policy.', 'tappd-for-woocommerce' ),
			),
			'abandoned_delay'    => array(
				'title'             => __( 'Abandon after (minutes)', 'tappd-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '60',
				'custom_attributes' => array(
					'min'  => '15',
					'step' => '5',
				),
			),
			'back_in_stock_title' => array(
				'title'       => __( 'Back in stock', 'tappd-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Stock changes are always sent to Tappd. When a sold-out product is back, Tappd tells everyone waiting for it through your "Back in stock" journey.', 'tappd-for-woocommerce' ),
			),
			'back_in_stock_form'  => array(
				'title'       => __( 'Notify me form', 'tappd-for-woocommerce' ),
				'label'       => __( 'Show a "Notify me" form on sold-out product pages', 'tappd-for-woocommerce' ),
				'type'        => 'checkbox',
				'default'     => 'no',
				'description' => __( 'Shoppers leave their email to hear when the product is back. For themes without the standard product page hooks, place the [tappd_notify_me] shortcode instead.', 'tappd-for-woocommerce' ),
			),
			'back_in_stock_heading' => array(
				'title'       => __( 'Form heading', 'tappd-for-woocommerce' ),
				'type'        => 'text',
				'default'     => '',
				'placeholder' => __( 'Sold out', 'tappd-for-woocommerce' ),
			),
			'advanced_title'     => array(
				'title' => __( 'Advanced', 'tappd-for-woocommerce' ),
				'type'  => 'title',
			),
			'debug'              => array(
				'title'   => __( 'Debug logging', 'tappd-for-woocommerce' ),
				'label'   => __( 'Log requests to WooCommerce → Status → Logs and the browser console', 'tappd-for-woocommerce' ),
				'type'    => 'checkbox',
				'default' => 'no',
			),
			'api_url'            => array(
				'title'       => __( 'API URL', 'tappd-for-woocommerce' ),
				'type'        => 'url',
				'default'     => Tappd_WC_Plugin::DEFAULT_API_URL,
				'description' => __( 'Leave as is unless Tappd support asks you to change it.', 'tappd-for-woocommerce' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Validate the App ID field.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_app_id_field( $key, $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' !== $value && ! preg_match( '/^[A-Za-z0-9_\-]{6,128}$/', $value ) ) {
			WC_Admin_Settings::add_error( __( 'That does not look like a Tappd App ID. Copy it from Settings → Developers → Apps in Tappd.', 'tappd-for-woocommerce' ) );
			return $this->get_option( 'app_id' );
		}
		return $value;
	}

	/**
	 * Validate the API URL field.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_api_url_field( $key, $value ) {
		$value = esc_url_raw( trim( (string) $value ) );
		if ( '' === $value || 0 !== strpos( $value, 'https://' ) ) {
			return Tappd_WC_Plugin::DEFAULT_API_URL;
		}
		return untrailingslashit( $value );
	}

	/**
	 * Save, then test the connection.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		tappd_wc()->flush_settings_cache();

		$app_id = trim( (string) $this->get_option( 'app_id' ) );
		if ( '' === $app_id ) {
			return $saved;
		}

		if ( ! get_option( 'tappd_wc_connected_at' ) ) {
			update_option( 'tappd_wc_connected_at', time(), false );
		}

		$result = Tappd_WC_API_Client::test_connection( $app_id );
		if ( $result['ok'] ) {
			WC_Admin_Settings::add_message( __( 'Connected to Tappd. New orders, customers and carts will now sync.', 'tappd-for-woocommerce' ) );
		} elseif ( 'invalid_app_id' === $result['type'] ) {
			WC_Admin_Settings::add_error( __( 'Tappd did not recognize this App ID. Check it in Settings → Developers → Apps.', 'tappd-for-woocommerce' ) );
		} elseif ( 'subscription' === $result['type'] ) {
			WC_Admin_Settings::add_error( __( 'The App ID is valid, but your Tappd subscription is not active, so events will be rejected. Choose a plan under Settings → Billing in Tappd.', 'tappd-for-woocommerce' ) );
		} else {
			/* translators: %s: error message */
			WC_Admin_Settings::add_error( sprintf( __( 'Could not reach Tappd: %s', 'tappd-for-woocommerce' ), $result['message'] ) );
		}

		return $saved;
	}

	/**
	 * Add the status, billing and sync panels below the fields.
	 */
	public function admin_options() {
		parent::admin_options();
		Tappd_WC_Admin::render_panels();
	}
}

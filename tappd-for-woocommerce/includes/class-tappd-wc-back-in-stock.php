<?php
/**
 * Back in stock alerts.
 *
 * Two parts:
 * 1. Stock status changes (in stock, out of stock, on backorder) for products and variations are
 *    sent to Tappd, so it knows when a sold-out product comes back.
 * 2. An optional "Notify me" form on sold-out product pages. A shopper leaves their email and
 *    Tappd records a `back_in_stock_requested` event. When the product is back, Tappd sends
 *    `product.back_in_stock` to everyone waiting, which starts the store's "Back in stock" journey.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Back in stock alerts.
 */
class Tappd_WC_Back_In_Stock {

	const EVENT_NAME   = 'back_in_stock_requested';
	const ENDPOINT     = '/catalog/stock';
	const MAX_BATCH    = 100;
	const RATE_LIMIT   = 5;
	const RATE_WINDOW  = 600;
	const HONEYPOT     = 'tappd_website';
	const SCRIPT       = 'tappd-wc-back-in-stock';

	/**
	 * Stock changes collected during this request, keyed by product or variation ID.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private static $flush_hooked = false;

	/**
	 * Whether the shutdown flush has run.
	 *
	 * @var bool
	 */
	private static $flushed = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_stock_status' ), 20, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_stock_status' ), 20, 3 );
		add_action( 'wc_ajax_tappd_notify_me', array( __CLASS__, 'ajax_notify_me' ) );
		add_shortcode( 'tappd_notify_me', array( __CLASS__, 'shortcode' ) );

		if ( self::form_enabled() ) {
			// Classic themes: after the add to cart form.
			add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_form' ), 31 );
			// Block themes: after the Add to Cart block.
			add_filter( 'render_block', array( __CLASS__, 'after_add_to_cart_block' ), 10, 3 );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Whether the "Notify me" form is shown on product pages.
	 *
	 * @return bool
	 */
	public static function form_enabled() {
		return tappd_wc()->is_enabled( 'back_in_stock_form', 'no' );
	}

	/*
	|--------------------------------------------------------------------------
	| Stock changes
	|--------------------------------------------------------------------------
	*/

	/**
	 * Hook: woocommerce_product_set_stock_status / woocommerce_variation_set_stock_status.
	 * WooCommerce fires these when the stock status actually changes, from an admin edit, an
	 * import, the REST API, an order or a refund.
	 *
	 * @param int             $product_id   Product or variation ID.
	 * @param string          $stock_status New stock status.
	 * @param WC_Product|null $product      Product.
	 */
	public static function on_stock_status( $product_id, $stock_status, $product = null ) {
		if ( ! $product instanceof WC_Product ) {
			$product = wc_get_product( $product_id );
		}
		if ( ! $product ) {
			return;
		}

		/**
		 * Whether to send this stock change to Tappd.
		 *
		 * @param bool       $send    Send it.
		 * @param WC_Product $product Product or variation.
		 */
		if ( ! apply_filters( 'tappd_wc_send_stock_change', true, $product ) ) {
			return;
		}

		self::$pending[ (string) $product->get_id() ] = self::stock_payload( $product, (string) $stock_status );

		// A change made after the flush (another shutdown callback): send it straight away.
		if ( self::$flushed ) {
			self::flush();
			return;
		}
		if ( ! self::$flush_hooked ) {
			self::$flush_hooked = true;
			// Late, so it runs after WooCommerce's deferred parent sync (wc_deferred_product_sync),
			// which sets a variable product's own stock status on shutdown.
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 100 );
		}
	}

	/**
	 * Queue the request's stock changes, up to MAX_BATCH per API call.
	 */
	public static function flush() {
		self::$flushed = true;
		$items         = array_values( self::$pending );
		self::$pending = array();
		if ( empty( $items ) ) {
			return;
		}
		foreach ( array_chunk( $items, self::MAX_BATCH ) as $chunk ) {
			Tappd_WC_Queue::push(
				array(
					array(
						'path' => self::ENDPOINT,
						'body' => array( 'items' => $chunk ),
					),
				)
			);
		}
	}

	/**
	 * One stock change for POST /catalog/stock.
	 *
	 * @param WC_Product $product      Product or variation.
	 * @param string     $stock_status Stock status, defaults to the product's own.
	 * @return array
	 */
	public static function stock_payload( $product, $stock_status = '' ) {
		$is_variation = $product->is_type( 'variation' );
		$parent_id    = $is_variation ? $product->get_parent_id() : $product->get_id();
		$base         = Tappd_WC_Payloads::product( $product );
		$managed      = (bool) $product->managing_stock();

		$payload = array(
			'productId'     => (string) $parent_id,
			'variantId'     => $is_variation ? (string) $product->get_id() : null,
			'productType'   => $product->get_type(),
			'stockStatus'   => $stock_status ? $stock_status : $product->get_stock_status(),
			'stockQuantity' => $managed ? (int) $product->get_stock_quantity() : null,
			'manageStock'   => $managed,
			'title'         => $is_variation ? get_the_title( $parent_id ) : $product->get_name(),
			'variantTitle'  => $base['variantTitle'],
			'sku'           => $product->get_sku(),
			'url'           => $base['url'],
			'imageUrl'      => $base['imageUrl'],
			'price'         => $base['price'],
			'currency'      => $base['currency'],
			'status'        => get_post_status( $parent_id ),
			'sourceAccount' => Tappd_WC_Plugin::source_account(),
		);

		return array_filter(
			$payload,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);
	}

	/*
	|--------------------------------------------------------------------------
	| "Notify me" form
	|--------------------------------------------------------------------------
	*/

	/**
	 * Shopper-facing text. Filter `tappd_wc_notify_me_text` to change it.
	 *
	 * @return array
	 */
	private static function text() {
		$heading = trim( (string) tappd_wc()->get_setting( 'back_in_stock_heading', '' ) );
		return (array) apply_filters(
			'tappd_wc_notify_me_text',
			array(
				'heading'     => '' !== $heading ? $heading : __( 'Sold out', 'tappd-for-woocommerce' ),
				'intro'       => __( 'Get an email when it’s back in stock.', 'tappd-for-woocommerce' ),
				'email'       => __( 'Email', 'tappd-for-woocommerce' ),
				'button'      => __( 'Notify me', 'tappd-for-woocommerce' ),
				'sending'     => __( 'Saving…', 'tappd-for-woocommerce' ),
				'success'     => __( 'Thanks. We’ll email you when it’s back.', 'tappd-for-woocommerce' ),
				'in_stock'    => __( 'It’s back in stock. Refresh the page to buy it.', 'tappd-for-woocommerce' ),
				'bad_email'   => __( 'Enter a valid email address.', 'tappd-for-woocommerce' ),
				'error'       => __( 'We couldn’t save that. Try again in a moment.', 'tappd-for-woocommerce' ),
				'rate_limited' => __( 'Too many requests. Try again in a few minutes.', 'tappd-for-woocommerce' ),
			)
		);
	}

	/**
	 * Register the form script. It's enqueued only when a form is printed.
	 */
	public static function register_assets() {
		wp_register_script(
			self::SCRIPT,
			TAPPD_WC_URL . 'assets/js/tappd-back-in-stock.js',
			array(),
			TAPPD_WC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enqueue the script and its config once.
	 */
	private static function enqueue() {
		if ( wp_script_is( self::SCRIPT, 'enqueued' ) ) {
			return;
		}
		if ( ! wp_script_is( self::SCRIPT, 'registered' ) ) {
			self::register_assets();
		}
		$text = self::text();
		wp_add_inline_script(
			self::SCRIPT,
			'window.tappdWCNotify = ' . wp_json_encode(
				array(
					'ajaxUrl' => WC_AJAX::get_endpoint( '%%endpoint%%' ),
					'nonce'   => wp_create_nonce( Tappd_WC_Storefront::NONCE_ACTION ),
					'text'    => array_intersect_key( $text, array_flip( array( 'sending', 'success', 'in_stock', 'bad_email', 'error', 'rate_limited' ) ) ),
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( self::SCRIPT );
	}

	/**
	 * Hook: woocommerce_single_product_summary (after the add to cart form).
	 */
	public static function render_form() {
		global $product;
		// Block themes run this hook above the variation picker; the block filter places it instead.
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			return;
		}
		if ( $product instanceof WC_Product ) {
			echo self::form_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in form_html().
		}
	}

	/**
	 * Filter: render_block. Adds the form after the product page's Add to Cart block.
	 *
	 * @param string        $content Block HTML.
	 * @param array         $block   Parsed block.
	 * @param WP_Block|null $instance Block instance.
	 * @return string
	 */
	public static function after_add_to_cart_block( $content, $block, $instance = null ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
		if ( ! in_array( $name, array( 'woocommerce/add-to-cart-form', 'woocommerce/add-to-cart-with-options' ), true ) || ! is_product() ) {
			return $content;
		}
		$post_id = ( $instance instanceof WP_Block && ! empty( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : get_the_ID();
		$product = $post_id ? wc_get_product( $post_id ) : null;
		return $product ? $content . self::form_html( $product ) : $content;
	}

	/**
	 * [tappd_notify_me] or [tappd_notify_me product_id="123"]: the form anywhere, for themes
	 * that don't run woocommerce_single_product_summary.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'product_id' => 0 ), $atts, 'tappd_notify_me' );
		$product = $atts['product_id'] ? wc_get_product( absint( $atts['product_id'] ) ) : null;
		if ( ! $product ) {
			global $product;
		}
		return $product instanceof WC_Product ? self::form_html( $product ) : '';
	}

	/**
	 * The form for a product. Empty when it doesn't apply.
	 *
	 * A simple product that is out of stock shows it straight away. A variable product with some
	 * variations in stock prints it hidden; the script shows it when the shopper picks a sold-out
	 * variation.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function form_html( $product ) {
		static $printed = array();

		if ( ! $product || in_array( $product->get_type(), array( 'external', 'grouped' ), true ) ) {
			return '';
		}
		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( isset( $printed[ $product_id ] ) ) {
			return '';
		}

		$sold_out = ! $product->is_in_stock();
		$variable = $product->is_type( 'variable' );
		if ( ! $sold_out && ! $variable ) {
			return '';
		}

		/**
		 * Whether to show the "Notify me" form for a product.
		 *
		 * @param bool       $show    Show it.
		 * @param WC_Product $product Product.
		 */
		if ( ! apply_filters( 'tappd_wc_show_notify_me', true, $product ) ) {
			return '';
		}

		$printed[ $product_id ] = true;
		self::enqueue();

		$text  = self::text();
		$email = '';
		if ( is_user_logged_in() ) {
			$identity = Tappd_WC_Identity::from_user( get_current_user_id() );
			$email    = $identity['email'];
		}
		$field_id = 'tappd-notify-email-' . $product_id;

		ob_start();
		?>
		<div class="tappd-notify" data-product-id="<?php echo esc_attr( $product_id ); ?>" data-mode="<?php echo esc_attr( $sold_out ? 'product' : 'variation' ); ?>"<?php echo $sold_out ? '' : ' hidden'; ?>>
			<p class="tappd-notify__heading"><strong><?php echo esc_html( $text['heading'] ); ?></strong></p>
			<p class="tappd-notify__intro"><?php echo esc_html( $text['intro'] ); ?></p>
			<form class="tappd-notify__form" novalidate>
				<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>" />
				<input type="hidden" name="variation_id" value="" />
				<label class="screen-reader-text" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $text['email'] ); ?></label>
				<input type="email" id="<?php echo esc_attr( $field_id ); ?>" name="email" class="input-text" required autocomplete="email" placeholder="<?php echo esc_attr( $text['email'] ); ?>" value="<?php echo esc_attr( $email ); ?>" />
				<span class="tappd-notify__hp" aria-hidden="true"><input type="text" name="<?php echo esc_attr( self::HONEYPOT ); ?>" tabindex="-1" autocomplete="off" value="" /></span>
				<button type="submit" class="button alt wp-element-button"><?php echo esc_html( $text['button'] ); ?></button>
			</form>
			<p class="tappd-notify__message" role="status" aria-live="polite"></p>
		</div>
		<style>.tappd-notify{margin:1em 0}.tappd-notify__form{display:flex;flex-wrap:wrap;gap:.5em}.tappd-notify__form input[type=email]{flex:1 1 14em;min-width:0}.tappd-notify__hp{position:absolute!important;left:-9999px!important;width:1px;height:1px;overflow:hidden}.tappd-notify__message:empty{display:none}.tappd-notify[hidden],.tappd-notify [hidden]{display:none!important}</style>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * wc-ajax=tappd_notify_me: put the shopper on the product's waitlist in Tappd.
	 */
	public static function ajax_notify_me() {
		nocache_headers();
		$text = self::text();

		if ( ! isset( $_POST[ Tappd_WC_Storefront::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ Tappd_WC_Storefront::NONCE_FIELD ] ) ), Tappd_WC_Storefront::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'code' => 'invalid_nonce' ), 403 );
		}

		// Bots fill every field. Look like success so they move on.
		if ( ! empty( $_POST[ self::HONEYPOT ] ) ) {
			wp_send_json_success( array( 'message' => $text['success'] ) );
		}

		$product_id   = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$product      = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product || ( $variation_id && (int) $product->get_parent_id() !== $product_id ) || 'publish' !== get_post_status( $product_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_product', 'message' => $text['error'] ), 400 );
		}

		if ( $product->is_in_stock() ) {
			wp_send_json_success( array( 'inStock' => true, 'message' => $text['in_stock'] ) );
		}

		if ( is_user_logged_in() ) {
			$identity = Tappd_WC_Identity::from_user( get_current_user_id() );
		} else {
			$email = isset( $_POST['email'] ) ? Tappd_WC_Identity::clean_email( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : '';
			if ( '' === $email ) {
				wp_send_json_error( array( 'code' => 'invalid_email', 'message' => $text['bad_email'] ), 400 );
			}
			$identity = array(
				'user_id'     => 0,
				'external_id' => '',
				'email'       => $email,
				'phone'       => '',
				'name'        => '',
				'anonymousId' => Tappd_WC_Identity::current_anonymous_id(),
			);
		}
		if ( ! Tappd_WC_Identity::has_identifier( $identity ) ) {
			wp_send_json_error( array( 'code' => 'invalid_email', 'message' => $text['bad_email'] ), 400 );
		}

		if ( self::rate_limited() ) {
			wp_send_json_error( array( 'code' => 'rate_limited', 'message' => $text['rate_limited'] ), 429 );
		}

		$properties = array_merge(
			Tappd_WC_Payloads::product( $product ),
			array(
				'inStock'         => false,
				'restock_channel' => 'email',
				'request_source'  => 'woo_block',
			)
		);
		unset( $properties['quantity'] );

		$traits = is_user_logged_in()
			? Tappd_WC_Payloads::customer_traits( get_current_user_id() )
			: array( 'woocommerce_store' => Tappd_WC_Plugin::source_account() );

		Tappd_WC_Queue::identify_and_track( $identity, self::EVENT_NAME, $properties, $traits );

		wp_send_json_success( array( 'message' => $text['success'] ) );
	}

	/**
	 * At most RATE_LIMIT requests per visitor IP per RATE_WINDOW seconds.
	 *
	 * @return bool
	 */
	private static function rate_limited() {
		$ip = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : '';
		if ( '' === $ip ) {
			return false;
		}
		$key   = 'tappd_wc_notify_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return false;
	}
}

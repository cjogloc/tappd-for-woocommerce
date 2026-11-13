<?php
/**
 * Maps WooCommerce objects to Tappd event properties.
 *
 * Property names follow Tappd's standard ecommerce schema
 * (apps/api/src/constants/integrationEvents.js and seedEventDefinitions.js)
 * so revenue, LTV and AOV metrics and journey templates work unchanged.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payload builders.
 */
class Tappd_WC_Payloads {

	/**
	 * Properties for order events.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $event_type Provider event type label, e.g. "order.paid".
	 * @return array
	 */
	public static function order( $order, $event_type ) {
		$status = $order->get_status();

		$props = array(
			'orderId'            => (string) $order->get_id(),
			'orderNumber'        => (string) $order->get_order_number(),
			'orderType'          => 'online',
			'total'              => (float) $order->get_total(),
			'subtotal'           => (float) $order->get_subtotal(),
			'tax'                => (float) $order->get_total_tax(),
			'shipping'           => (float) $order->get_shipping_total(),
			'discount'           => (float) $order->get_discount_total(),
			'currency'           => $order->get_currency(),
			'status'             => $status,
			'financial_status'   => self::financial_status( $order ),
			'fulfillment_status' => 'completed' === $status ? 'fulfilled' : 'unfulfilled',
			'cancelled'          => in_array( $status, array( 'cancelled', 'failed' ), true ),
			'paymentMethod'      => $order->get_payment_method(),
			'coupons'            => array_values( $order->get_coupon_codes() ),
			'itemCount'          => (int) $order->get_item_count(),
			'items'              => self::order_items( $order ),
			'shippingCountry'    => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
			'createdAt'          => $order->get_date_created() ? $order->get_date_created()->format( DATE_ATOM ) : null,
			'orderUrl'           => $order->get_view_order_url(),
			'providerObjectId'   => (string) $order->get_id(),
			'providerEventType'  => $event_type,
			'providerEventId'    => 'order:' . $order->get_id() . ':' . $event_type,
		);

		/**
		 * Filter order properties.
		 *
		 * @param array    $props      Properties.
		 * @param WC_Order $order      Order.
		 * @param string   $event_type Event type.
		 */
		return (array) apply_filters( 'tappd_wc_order_properties', $props, $order, $event_type );
	}

	/**
	 * Map WooCommerce status to a Shopify-style financial status, which Tappd segments understand.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function financial_status( $order ) {
		$status = $order->get_status();
		if ( 'refunded' === $status ) {
			return 'refunded';
		}
		if ( (float) $order->get_total_refunded() > 0 ) {
			return 'partially_refunded';
		}
		if ( in_array( $status, array( 'cancelled', 'failed' ), true ) ) {
			return 'voided';
		}
		return $order->is_paid() ? 'paid' : 'pending';
	}

	/**
	 * Line items of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_items( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product  = $item->get_product();
			$quantity = max( 1, (int) $item->get_quantity() );
			$items[]  = self::item(
				$product,
				$item->get_name(),
				$quantity,
				(float) $item->get_total() / $quantity,
				(int) $item->get_product_id(),
				(int) $item->get_variation_id()
			);
		}
		return $items;
	}

	/**
	 * Items currently in the cart.
	 *
	 * @param WC_Cart|null $cart Cart.
	 * @return array
	 */
	public static function cart_items( $cart ) {
		$items = array();
		if ( ! $cart ) {
			return $items;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$quantity = max( 1, (int) $cart_item['quantity'] );
			$items[]  = self::item(
				$product,
				$product->get_name(),
				$quantity,
				isset( $cart_item['line_total'] ) ? (float) $cart_item['line_total'] / $quantity : (float) wc_get_price_to_display( $product ),
				(int) $cart_item['product_id'],
				(int) $cart_item['variation_id']
			);
		}
		return $items;
	}

	/**
	 * One item in Tappd's standard item shape.
	 *
	 * @param WC_Product|false|null $product      Product.
	 * @param string                $name         Line name.
	 * @param int                   $quantity     Quantity.
	 * @param float                 $unit_price   Unit price paid.
	 * @param int                   $product_id   Parent product ID.
	 * @param int                   $variation_id Variation ID.
	 * @return array
	 */
	private static function item( $product, $name, $quantity, $unit_price, $product_id, $variation_id ) {
		$parent_id = $product_id ? $product_id : ( $product ? $product->get_id() : 0 );
		$image_id  = $product ? $product->get_image_id() : 0;

		return array(
			'productId'    => (string) $parent_id,
			'variantId'    => $variation_id ? (string) $variation_id : null,
			'productName'  => $product ? $product->get_title() : $name,
			'name'         => $name,
			'variantTitle' => ( $product && $variation_id ) ? wc_get_formatted_variation( $product, true, false ) : null,
			'sku'          => $product ? $product->get_sku() : '',
			'price'        => round( $unit_price, wc_get_price_decimals() ),
			'quantity'     => $quantity,
			'categories'   => $parent_id ? self::category_names( $parent_id ) : array(),
			'imageUrl'     => $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : null,
			'url'          => $parent_id ? get_permalink( $parent_id ) : null,
		);
	}

	/**
	 * Properties for product_viewed / add_to_cart.
	 *
	 * @param WC_Product $product  Product (simple or variation).
	 * @param int        $quantity Quantity.
	 * @return array
	 */
	public static function product( $product, $quantity = 1 ) {
		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$image_id  = $product->get_image_id();
		$price     = (float) wc_get_price_to_display( $product );

		return array(
			'productId'    => (string) $parent_id,
			'variantId'    => $product->get_parent_id() ? (string) $product->get_id() : null,
			'productName'  => $product->get_title(),
			'title'        => $product->get_title(),
			'variantTitle' => $product->get_parent_id() ? wc_get_formatted_variation( $product, true, false ) : null,
			'sku'          => $product->get_sku(),
			'category'     => implode( ', ', self::category_names( $parent_id ) ),
			'price'        => $price,
			'currency'     => get_woocommerce_currency(),
			'quantity'     => (int) $quantity,
			'inStock'      => $product->is_in_stock(),
			'imageUrl'     => $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_single' ) : null,
			'url'          => get_permalink( $parent_id ),
		);
	}

	/**
	 * Category names for a product.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private static function category_names( $product_id ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		return is_array( $terms ) ? array_values( wp_list_pluck( $terms, 'name' ) ) : array();
	}

	/**
	 * Profile attributes for a customer, sent with identify.
	 *
	 * @param int           $user_id User ID (0 for guests).
	 * @param WC_Order|null $order   Order for address fields when there is no account.
	 * @return array
	 */
	public static function customer_traits( $user_id, $order = null ) {
		$traits = array( 'woocommerce_store' => Tappd_WC_Plugin::source_account() );

		if ( $user_id > 0 ) {
			$customer = new WC_Customer( $user_id );
			$last     = $customer->get_last_order();
			$traits   = array_merge(
				$traits,
				array(
					'first_name'              => $customer->get_first_name() ? $customer->get_first_name() : $customer->get_billing_first_name(),
					'last_name'               => $customer->get_last_name() ? $customer->get_last_name() : $customer->get_billing_last_name(),
					'country'                 => $customer->get_billing_country(),
					'city'                    => $customer->get_billing_city(),
					'state'                   => $customer->get_billing_state(),
					'postcode'                => $customer->get_billing_postcode(),
					'company'                 => $customer->get_billing_company(),
					'woocommerce_customer_id' => (string) $user_id,
					'wc_orders_count'         => (int) $customer->get_order_count(),
					'wc_total_spent'          => (float) $customer->get_total_spent(),
					'wc_last_order_at'        => ( $last && $last->get_date_created() ) ? $last->get_date_created()->format( DATE_ATOM ) : null,
					'wc_registered_at'        => $customer->get_date_created() ? $customer->get_date_created()->format( DATE_ATOM ) : null,
				)
			);
		} elseif ( $order ) {
			$traits = array_merge(
				$traits,
				array(
					'first_name' => $order->get_billing_first_name(),
					'last_name'  => $order->get_billing_last_name(),
					'country'    => $order->get_billing_country(),
					'city'       => $order->get_billing_city(),
					'state'      => $order->get_billing_state(),
					'postcode'   => $order->get_billing_postcode(),
					'company'    => $order->get_billing_company(),
					'wc_guest'   => true,
				)
			);
		}

		$traits = array_filter(
			$traits,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);

		/**
		 * Filter profile attributes sent to Tappd.
		 *
		 * @param array         $traits  Attributes.
		 * @param int           $user_id User ID.
		 * @param WC_Order|null $order   Order.
		 */
		return (array) apply_filters( 'tappd_wc_customer_traits', $traits, $user_id, $order );
	}
}

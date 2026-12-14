<?php
/**
 * Builds the rule context from the current WooCommerce cart and customer.
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Context {

	/**
	 * @param WC_Cart|null $cart Cart (defaults to WC()->cart).
	 * @return array|null Null when there is no cart (admin, order-pay page, REST without session).
	 */
	public static function from_cart( $cart = null ) {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$cart = $cart ? $cart : WC()->cart;
		if ( ! $cart || ! WC()->customer ) {
			return null;
		}
		$customer = WC()->customer;

		$country  = $customer->get_shipping_country() ? $customer->get_shipping_country() : $customer->get_billing_country();
		$state    = $customer->get_shipping_country() ? $customer->get_shipping_state() : $customer->get_billing_state();
		$postcode = $customer->get_shipping_postcode() ? $customer->get_shipping_postcode() : $customer->get_billing_postcode();
		$city     = $customer->get_shipping_city() ? $customer->get_shipping_city() : $customer->get_billing_city();

		$zone_id = null;
		if ( $cart->needs_shipping() && class_exists( 'WC_Shipping_Zones' ) ) {
			$packages = $cart->get_shipping_packages();
			if ( ! empty( $packages ) ) {
				$zone    = WC_Shipping_Zones::get_zone_matching_package( reset( $packages ) );
				$zone_id = $zone ? (int) $zone->get_id() : null;
			}
		}

		$rates = array();
		if ( WC()->session ) {
			foreach ( (array) WC()->session->get( 'chosen_shipping_methods', array() ) as $rate ) {
				if ( is_string( $rate ) && '' !== $rate ) {
					$rates[] = $rate;
				}
			}
		}

		$roles = array( 'guest' );
		if ( is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$roles = $user->roles ? array_values( $user->roles ) : array( 'guest' );
		}

		$items = array();
		foreach ( $cart->get_cart() as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$product_id = (int) $item['product_id'];
			$items[]    = array(
				'product_id'        => $product_id,
				'variation_id'      => (int) ( $item['variation_id'] ?? 0 ),
				'category_ids'      => array_map( 'intval', wc_get_product_term_ids( $product_id, 'product_cat' ) ),
				'shipping_class_id' => (int) $product->get_shipping_class_id(),
				'virtual'           => $product->is_virtual(),
			);
		}

		$incl_tax = 'incl' === get_option( 'woocommerce_tax_display_cart' );
		$subtotal = (float) $cart->get_cart_contents_total() + ( $incl_tax ? (float) $cart->get_cart_contents_tax() : 0 );
		$shipping = (float) $cart->get_shipping_total() + ( $incl_tax ? (float) $cart->get_shipping_tax() : 0 );

		$ctx = array(
			'country'        => (string) $country,
			'state'          => (string) $state,
			'postcode'       => (string) $postcode,
			'city'           => (string) $city,
			'zone_id'        => $zone_id,
			'rates'          => $rates,
			'roles'          => $roles,
			'items'          => $items,
			'subtotal'       => $subtotal,
			'shipping_total' => $shipping,
			'weight'         => (float) $cart->get_cart_contents_weight(),
		);

		/**
		 * Filters the context used to evaluate COD rules and fees.
		 *
		 * @param array   $ctx  Context.
		 * @param WC_Cart $cart Cart.
		 */
		return apply_filters( 'codrf_context', $ctx, $cart );
	}
}

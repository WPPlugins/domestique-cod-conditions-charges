<?php
/**
 * Imports rules and fees saved by the closed "Smart COD" plugin (wc-smart-cod) inside
 * WooCommerce's own option `woocommerce_cod_settings`. The data stays there after
 * Smart COD is removed, so shops can switch without retyping anything.
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Importer {

	const SOURCE = 'wc-smart-cod';

	/** Smart COD message keys => our reason keys. */
	const MESSAGE_MAP = array(
		'generic'              => 'generic',
		'shipping_method'      => 'method',
		'shipping_zone_method' => 'method',
		'shipping_zone'        => 'zone',
		'country'              => 'country',
		'state'                => 'state',
		'postal'               => 'postcode',
		'city'                 => 'city',
		'user_role'            => 'role',
		'category'             => 'category',
		'product'              => 'product',
		'shipping_class'       => 'shipping_class',
	);

	/**
	 * Whether the COD settings contain anything Smart COD wrote.
	 *
	 * @param mixed $cod Value of woocommerce_cod_settings.
	 * @return bool
	 */
	public static function has_smart_cod_data( $cod ) {
		if ( ! is_array( $cod ) ) {
			return false;
		}
		foreach ( array( 'restriction_settings', 'fee_settings', 'extra_fee', 'country_restrictions', 'restrict_postals', 'product_restriction', 'category_restriction', 'shipping_zone_restrictions', 'user_role_restriction', 'cod_unavailable_message' ) as $key ) {
			if ( isset( $cod[ $key ] ) && '' !== $cod[ $key ] && array() !== $cod[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Maps Smart COD settings to ours.
	 *
	 * @param array         $cod              Value of woocommerce_cod_settings.
	 * @param callable|null $resolve_instance fn( int $instance_id ): ?string returning "method_id:instance_id".
	 * @return array{settings: array, notes: string[]}
	 */
	public static function map( array $cod, $resolve_instance = null ) {
		$notes = array();
		$modes = self::json( $cod['restriction_settings'] ?? '' );
		$fees  = self::json( $cod['fee_settings'] ?? '' );
		$s     = array( 'imported_from' => self::SOURCE );

		$mode = function ( $key, $alt = null ) use ( $modes ) {
			$v = $modes[ $key ] ?? ( null !== $alt ? ( $modes[ $alt ] ?? 0 ) : 0 );
			return ( 1 === $v || '1' === $v || true === $v ) ? 'include' : 'exclude';
		};

		$lists = array(
			'country_restrictions'       => array( 'countries', 'country_mode' ),
			'shipping_zone_restrictions' => array( 'zones', 'zone_mode' ),
			'user_role_restriction'      => array( 'roles', 'role_mode' ),
		);
		foreach ( $lists as $from => $to ) {
			if ( ! empty( $cod[ $from ] ) && is_array( $cod[ $from ] ) ) {
				$s[ $to[0] ] = array_values( array_map( 'strval', $cod[ $from ] ) );
				$s[ $to[1] ] = 'user_role_restriction' === $from ? $mode( $from, 'role_restriction' ) : $mode( $from );
			}
		}

		if ( ! empty( $cod['state_restrictions'] ) && is_array( $cod['state_restrictions'] ) ) {
			$states = array();
			foreach ( $cod['state_restrictions'] as $st ) {
				$parts = explode( '_', (string) $st, 2 );
				if ( 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1] ) {
					$states[] = strtoupper( $parts[0] ) . ':' . strtoupper( $parts[1] );
				}
			}
			$s['states']     = $states;
			$s['state_mode'] = $mode( 'state_restrictions' );
		}

		if ( isset( $cod['restrict_postals'] ) && '' !== trim( (string) $cod['restrict_postals'] ) ) {
			$s['postcodes']     = implode( "\n", CODRF_Rules::split_list( $cod['restrict_postals'] ) );
			$s['postcode_mode'] = $mode( 'restrict_postals' );
		}
		if ( isset( $cod['city_restrictions'] ) && '' !== trim( (string) $cod['city_restrictions'] ) ) {
			$s['cities']    = implode( "\n", CODRF_Rules::split_list( $cod['city_restrictions'] ) );
			$s['city_mode'] = $mode( 'city_restrictions' );
		}

		$items = array(
			'product_restriction'        => array( 'products', 'product_mode', 'product_match' ),
			'category_restriction'       => array( 'categories', 'category_mode', 'category_match' ),
			'shipping_class_restriction' => array( 'shipping_classes', 'shipping_class_mode', 'shipping_class_match' ),
		);
		foreach ( $items as $from => $to ) {
			if ( ! empty( $cod[ $from ] ) && is_array( $cod[ $from ] ) ) {
				$s[ $to[0] ] = array_values( array_map( 'strval', $cod[ $from ] ) );
				$s[ $to[1] ] = $mode( $from );
				$s[ $to[2] ] = 'all_products' === ( $cod[ $from . '_mode' ] ?? '' ) ? 'all' : 'any';
			}
		}

		if ( ! empty( $cod['shipping_zone_method_restriction'] ) && is_array( $cod['shipping_zone_method_restriction'] ) ) {
			$methods = array();
			foreach ( $cod['shipping_zone_method_restriction'] as $zm ) {
				$parts    = explode( '_', (string) $zm );
				$instance = (int) end( $parts );
				$rate     = ( $instance && is_callable( $resolve_instance ) ) ? call_user_func( $resolve_instance, $instance ) : null;
				if ( $rate ) {
					$methods[] = (string) $rate;
				} else {
					/* translators: %s: shipping method key from the old plugin */
					$notes[] = sprintf( __( 'Shipping method "%s" no longer exists and was skipped.', 'domestique-cod-conditions-charges' ), $zm );
				}
			}
			if ( $methods ) {
				$s['methods']     = $methods;
				$s['method_mode'] = $mode( 'shipping_zone_method_restriction' );
			}
		}

		$messages = array();
		$raw      = $cod['cod_unavailable_message'] ?? array();
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$messages['generic'] = $raw;
		} elseif ( is_array( $raw ) ) {
			foreach ( $raw as $k => $v ) {
				if ( isset( self::MESSAGE_MAP[ $k ] ) && is_string( $v ) && '' !== trim( $v ) ) {
					$messages[ self::MESSAGE_MAP[ $k ] ] = $v;
				} elseif ( 'cart_amount' === $k && is_string( $v ) && '' !== trim( $v ) ) {
					$messages['min_total'] = $v;
					$messages['max_total'] = $v;
				}
			}
		}
		$s['messages'] = $messages;

		if ( isset( $cod['extra_fee'] ) && is_numeric( $cod['extra_fee'] ) ) {
			$s['fee_amount'] = (string) $cod['extra_fee'];
			$s['fee_type']   = 'percentage' === ( $fees['extra_fee'] ?? 'fixed' ) ? 'percent' : 'fixed';
		}
		if ( isset( $cod['extra_fee_label'] ) ) {
			$s['fee_label'] = (string) $cod['extra_fee_label'];
		}
		if ( 'percent' === ( $s['fee_type'] ?? 'fixed' ) ) {
			$s['fee_rounding'] = 'round_down' === ( $cod['percentage_rounding'] ?? 'round_up' ) ? 'down' : 'up';
		}
		$s['fee_taxable'] = 'enable' === ( $cod['extra_fee_tax'] ?? 'disable' ) ? 'yes' : 'no';

		if ( isset( $cod['method_different_charge_local_pickup'] ) && is_numeric( $cod['method_different_charge_local_pickup'] ) ) {
			$pickup_type = 'percentage' === ( $fees['method_different_charge_local_pickup'] ?? 'fixed' ) ? 'percent' : 'fixed';
			$main_type   = $s['fee_type'] ?? 'fixed';
			if ( $pickup_type === $main_type ) {
				$s['fee_overrides'] = array( 'local_pickup' => (string) $cod['method_different_charge_local_pickup'] );
			} else {
				$notes[] = __( 'The local pickup fee used a different fee type than the main fee and was skipped. Please set it again.', 'domestique-cod-conditions-charges' );
			}
		}

		if ( ! empty( $cod['enable_smart_cod_ai_data_sharing'] ) && 'yes' === $cod['enable_smart_cod_ai_data_sharing'] ) {
			$notes[] = __( 'Smart COD "COD protection" (data sharing with an external service) was not imported. This plugin does not send your data anywhere.', 'domestique-cod-conditions-charges' );
		}

		return array(
			'settings' => CODRF_Settings::sanitize( $s ),
			'notes'    => $notes,
		);
	}

	private static function json( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}

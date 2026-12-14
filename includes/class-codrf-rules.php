<?php
/**
 * Pure rule and fee logic. No WordPress calls here, so it can be unit tested.
 *
 * Context array (built by CODRF_Context from the WooCommerce cart):
 *   country, state, postcode, city   strings ('' when unknown)
 *   zone_id                          int|null
 *   rates                            chosen shipping rate ids, e.g. ['flat_rate:3']
 *   roles                            user roles, ['guest'] for guests
 *   items                            list of [product_id, variation_id, category_ids, shipping_class_id, virtual]
 *   subtotal                         items total after discounts, excl. tax
 *   shipping_total                   shipping total excl. tax
 *   weight                           cart weight in store units
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Rules {

	const REASONS = array(
		'country',
		'state',
		'postcode',
		'city',
		'zone',
		'method',
		'role',
		'product',
		'category',
		'shipping_class',
		'min_total',
		'max_total',
		'max_weight',
		'virtual',
	);

	/**
	 * Reasons added by add-ons (key => label), so they get their own message field.
	 * Add-ons return one of these keys from the "codrf_blocked_reason" filter.
	 *
	 * @return array<string,string>
	 */
	public static function extra_reasons() {
		$extra = function_exists( 'apply_filters' ) ? apply_filters( 'codrf_extra_reasons', array() ) : array();
		$out   = array();
		foreach ( (array) $extra as $key => $label ) {
			$key = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $key ) );
			if ( '' !== $key && ! in_array( $key, self::REASONS, true ) && 'generic' !== $key ) {
				$out[ $key ] = (string) $label;
			}
		}
		return $out;
	}

	/**
	 * Returns null when COD stays available, otherwise the reason key of the first rule that hides it.
	 *
	 * @param array $s   Sanitized settings.
	 * @param array $ctx Checkout context.
	 * @return string|null
	 */
	public static function blocked_reason( array $s, array $ctx ) {
		if ( 'yes' !== ( $s['enabled'] ?? 'yes' ) ) {
			return null;
		}

		$checks = array(
			'country'  => array( 'countries', 'country_mode', array( strtoupper( (string) ( $ctx['country'] ?? '' ) ) ) ),
			'state'    => array( 'states', 'state_mode', self::state_keys( $ctx ) ),
			'zone'     => array( 'zones', 'zone_mode', isset( $ctx['zone_id'] ) && null !== $ctx['zone_id'] ? array( (string) $ctx['zone_id'] ) : array() ),
			'method'   => array( 'methods', 'method_mode', self::method_keys( $ctx ) ),
			'role'     => array( 'roles', 'role_mode', array_map( 'strval', (array) ( $ctx['roles'] ?? array() ) ) ),
		);
		foreach ( $checks as $reason => $c ) {
			if ( self::list_blocks( (array) ( $s[ $c[0] ] ?? array() ), $s[ $c[1] ] ?? 'exclude', $c[2] ) ) {
				return $reason;
			}
		}

		$postcode = (string) ( $ctx['postcode'] ?? '' );
		$patterns = self::split_list( $s['postcodes'] ?? '' );
		if ( $patterns && '' !== trim( $postcode ) ) {
			$hit = self::postcode_matches( $postcode, $patterns );
			if ( self::mode_blocks( $s['postcode_mode'] ?? 'exclude', $hit ) ) {
				return 'postcode';
			}
		}

		$city   = self::normalize_text( (string) ( $ctx['city'] ?? '' ) );
		$cities = array_map( array( __CLASS__, 'normalize_text' ), self::split_list( $s['cities'] ?? '' ) );
		if ( $cities && '' !== $city ) {
			if ( self::mode_blocks( $s['city_mode'] ?? 'exclude', in_array( $city, $cities, true ) ) ) {
				return 'city';
			}
		}

		$items = (array) ( $ctx['items'] ?? array() );
		$item_checks = array(
			'product'        => array( 'products', 'product_mode', 'product_match', array( __CLASS__, 'item_product_ids' ) ),
			'category'       => array( 'categories', 'category_mode', 'category_match', array( __CLASS__, 'item_category_ids' ) ),
			'shipping_class' => array( 'shipping_classes', 'shipping_class_mode', 'shipping_class_match', array( __CLASS__, 'item_class_ids' ) ),
		);
		foreach ( $item_checks as $reason => $c ) {
			$list = array_map( 'strval', (array) ( $s[ $c[0] ] ?? array() ) );
			if ( ! $list || ! $items ) {
				continue;
			}
			$hit = self::items_match( $items, $list, $s[ $c[2] ] ?? 'any', $c[3] );
			if ( self::mode_blocks( $s[ $c[1] ] ?? 'exclude', $hit ) ) {
				return $reason;
			}
		}

		$subtotal = (float) ( $ctx['subtotal'] ?? 0 );
		if ( self::is_number( $s['min_total'] ?? '' ) && $subtotal < (float) $s['min_total'] ) {
			return 'min_total';
		}
		if ( self::is_number( $s['max_total'] ?? '' ) && $subtotal > (float) $s['max_total'] ) {
			return 'max_total';
		}
		if ( self::is_number( $s['max_weight'] ?? '' ) && (float) ( $ctx['weight'] ?? 0 ) > (float) $s['max_weight'] ) {
			return 'max_weight';
		}
		if ( 'yes' === ( $s['block_virtual'] ?? 'no' ) && $items ) {
			$all_virtual = true;
			foreach ( $items as $item ) {
				if ( empty( $item['virtual'] ) ) {
					$all_virtual = false;
					break;
				}
			}
			if ( $all_virtual ) {
				return 'virtual';
			}
		}

		return null;
	}

	/**
	 * COD fee for the current context (0 when no fee applies). Rounded to $decimals.
	 *
	 * @param array $s        Sanitized settings.
	 * @param array $ctx      Checkout context.
	 * @param int   $decimals Store price decimals.
	 * @return float
	 */
	public static function fee( array $s, array $ctx, $decimals = 2 ) {
		$amount    = $s['fee_amount'] ?? '';
		$overrides = (array) ( $s['fee_overrides'] ?? array() );
		foreach ( self::method_keys( $ctx ) as $key ) {
			if ( isset( $overrides[ $key ] ) && self::is_number( $overrides[ $key ] ) ) {
				$amount = $overrides[ $key ];
				break;
			}
		}
		if ( ! self::is_number( $amount ) || (float) $amount <= 0 ) {
			return 0.0;
		}

		$subtotal = (float) ( $ctx['subtotal'] ?? 0 );
		if ( self::is_number( $s['fee_free_above'] ?? '' ) && $subtotal >= (float) $s['fee_free_above'] ) {
			return 0.0;
		}

		if ( 'percent' === ( $s['fee_type'] ?? 'fixed' ) ) {
			$base = $subtotal;
			if ( 'subtotal_shipping' === ( $s['fee_percent_base'] ?? 'subtotal' ) ) {
				$base += (float) ( $ctx['shipping_total'] ?? 0 );
			}
			$fee = $base * (float) $amount / 100;
			if ( self::is_number( $s['fee_min'] ?? '' ) ) {
				$fee = max( $fee, (float) $s['fee_min'] );
			}
			if ( self::is_number( $s['fee_max'] ?? '' ) && (float) $s['fee_max'] > 0 ) {
				$fee = min( $fee, (float) $s['fee_max'] );
			}
			$rounding = $s['fee_rounding'] ?? 'none';
			if ( 'up' === $rounding ) {
				$fee = ceil( round( $fee, 6 ) );
			} elseif ( 'down' === $rounding ) {
				$fee = floor( round( $fee, 6 ) );
			}
		} else {
			$fee = (float) $amount;
		}

		return round( max( 0.0, $fee ), max( 0, (int) $decimals ) );
	}

	/**
	 * Postcode match: exact (case/space-insensitive), wildcard suffix "12*", numeric range "100...200".
	 *
	 * @param string   $postcode Customer postcode.
	 * @param string[] $patterns Patterns.
	 * @return bool
	 */
	public static function postcode_matches( $postcode, array $patterns ) {
		$pc = self::normalize_postcode( $postcode );
		if ( '' === $pc ) {
			return false;
		}
		foreach ( $patterns as $pattern ) {
			$pattern = trim( (string) $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( false !== strpos( $pattern, '...' ) ) {
				$parts = array_map( array( __CLASS__, 'normalize_postcode' ), explode( '...', $pattern, 2 ) );
				$digits = preg_replace( '/\D/', '', $pc );
				$lo     = preg_replace( '/\D/', '', $parts[0] );
				$hi     = preg_replace( '/\D/', '', $parts[1] );
				if ( '' !== $digits && '' !== $lo && '' !== $hi && strlen( $digits ) === strlen( $lo ) && (int) $digits >= (int) $lo && (int) $digits <= (int) $hi ) {
					return true;
				}
				continue;
			}
			$np = self::normalize_postcode( $pattern );
			if ( '' !== $np && '*' === substr( $np, -1 ) ) {
				if ( 0 === strpos( $pc, substr( $np, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $np === $pc ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Splits a textarea value by commas and new lines.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function split_list( $value ) {
		if ( is_array( $value ) ) {
			$parts = $value;
		} else {
			$parts = preg_split( '/[\r\n,]+/', (string) $value );
		}
		$out = array();
		foreach ( $parts as $p ) {
			$p = trim( (string) $p );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Whether the given mode hides COD for a match result.
	 * exclude: hide when matched. include: hide when NOT matched.
	 */
	private static function mode_blocks( $mode, $matched ) {
		return 'include' === $mode ? ! $matched : (bool) $matched;
	}

	/**
	 * List rule on scalar values. Skipped (never blocks) when the list or the customer value is empty.
	 */
	private static function list_blocks( array $list, $mode, array $values ) {
		$list   = array_map( 'strval', $list );
		$values = array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) );
		if ( ! $list || ! $values ) {
			return false;
		}
		return self::mode_blocks( $mode, (bool) array_intersect( $values, $list ) );
	}

	/**
	 * any: at least one item matches. all: every item matches.
	 */
	private static function items_match( array $items, array $list, $match, $extract ) {
		$hits = 0;
		foreach ( $items as $item ) {
			$ids = array_map( 'strval', (array) call_user_func( $extract, $item ) );
			if ( array_intersect( $ids, $list ) ) {
				++$hits;
				if ( 'all' !== $match ) {
					return true;
				}
			} elseif ( 'all' === $match ) {
				return false;
			}
		}
		return 'all' === $match ? $hits === count( $items ) : false;
	}

	private static function item_product_ids( $item ) {
		return array_filter( array( $item['product_id'] ?? 0, $item['variation_id'] ?? 0 ) );
	}

	private static function item_category_ids( $item ) {
		return (array) ( $item['category_ids'] ?? array() );
	}

	private static function item_class_ids( $item ) {
		return array( (int) ( $item['shipping_class_id'] ?? 0 ) );
	}

	private static function state_keys( array $ctx ) {
		$country = strtoupper( (string) ( $ctx['country'] ?? '' ) );
		$state   = strtoupper( (string) ( $ctx['state'] ?? '' ) );
		return ( '' !== $country && '' !== $state ) ? array( $country . ':' . $state ) : array();
	}

	/**
	 * Rate ids ("flat_rate:3") followed by bare method ids ("flat_rate"); the more specific key wins.
	 */
	public static function method_keys( array $ctx ) {
		$keys = array();
		foreach ( (array) ( $ctx['rates'] ?? array() ) as $rate ) {
			$rate = (string) $rate;
			if ( '' === $rate ) {
				continue;
			}
			$keys[] = $rate;
		}
		foreach ( (array) ( $ctx['rates'] ?? array() ) as $rate ) {
			$method = strtok( (string) $rate, ':' );
			if ( false !== $method && '' !== $method && ! in_array( $method, $keys, true ) ) {
				$keys[] = $method;
			}
		}
		return $keys;
	}

	public static function normalize_postcode( $postcode ) {
		return strtoupper( preg_replace( '/[\s\-]+/', '', (string) $postcode ) );
	}

	public static function normalize_text( $text ) {
		$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	public static function is_number( $value ) {
		return is_numeric( $value ) && is_finite( (float) $value );
	}
}

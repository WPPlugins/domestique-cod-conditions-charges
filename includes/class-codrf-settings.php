<?php
/**
 * Settings schema, defaults and sanitizing. Stored in one option, separate from WooCommerce's COD settings.
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Settings {

	const OPTION = 'codrf_settings';

	/** List rules: settings key => mode key. Values are strings. */
	const LISTS = array(
		'countries'        => 'country_mode',
		'states'           => 'state_mode',
		'zones'            => 'zone_mode',
		'methods'          => 'method_mode',
		'roles'            => 'role_mode',
		'products'         => 'product_mode',
		'categories'       => 'category_mode',
		'shipping_classes' => 'shipping_class_mode',
	);

	const MATCHES = array( 'product_match', 'category_match', 'shipping_class_match' );

	const NUMBERS = array( 'min_total', 'max_total', 'max_weight', 'fee_amount', 'fee_min', 'fee_max', 'fee_free_above' );

	public static function defaults() {
		$d = array(
			'enabled'          => 'yes',
			'postcodes'        => '',
			'postcode_mode'    => 'exclude',
			'cities'           => '',
			'city_mode'        => 'exclude',
			'block_virtual'    => 'no',
			'messages'         => array(),
			'fee_type'         => 'fixed',
			'fee_percent_base' => 'subtotal',
			'fee_rounding'     => 'none',
			'fee_label'        => '',
			'fee_taxable'      => 'no',
			'fee_tax_class'    => '',
			'fee_overrides'    => array(),
			'imported_from'    => '',
		);
		foreach ( self::LISTS as $list => $mode ) {
			$d[ $list ] = array();
			$d[ $mode ] = 'exclude';
		}
		foreach ( self::MATCHES as $m ) {
			$d[ $m ] = 'any';
		}
		foreach ( self::NUMBERS as $n ) {
			$d[ $n ] = '';
		}
		return $d;
	}

	/** @var array|null Last raw option value and its sanitized form (get() runs several times per request). */
	private static $raw = null;
	private static $clean = null;

	public static function get() {
		$saved = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$saved = is_array( $saved ) ? $saved : array();
		if ( null === self::$clean || $saved !== self::$raw ) {
			self::$raw   = $saved;
			self::$clean = self::sanitize( $saved );
		}
		return self::$clean;
	}

	/** Number of rules that can hide COD. */
	public static function active_rules( array $s ) {
		$n = 0;
		foreach ( array_keys( self::LISTS ) as $list ) {
			$n += $s[ $list ] ? 1 : 0;
		}
		foreach ( array( 'postcodes', 'cities', 'min_total', 'max_total', 'max_weight' ) as $k ) {
			$n += '' !== $s[ $k ] ? 1 : 0;
		}
		return $n + ( 'yes' === $s['block_virtual'] ? 1 : 0 );
	}

	/** True when some COD fee can be charged (main fee or a per-method override above zero). */
	public static function has_fee( array $s ) {
		if ( '' !== $s['fee_amount'] && (float) $s['fee_amount'] > 0 ) {
			return true;
		}
		foreach ( $s['fee_overrides'] as $amount ) {
			if ( (float) $amount > 0 ) {
				return true;
			}
		}
		return false;
	}

	public static function save( array $settings ) {
		return update_option( self::OPTION, self::sanitize( $settings ), true );
	}

	/**
	 * Normalizes any input (form post, import, stored value) to the schema. Unknown keys are dropped.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function sanitize( array $in ) {
		$out = self::defaults();

		$out['enabled']       = self::yes_no( $in['enabled'] ?? 'yes' );
		$out['block_virtual'] = self::yes_no( $in['block_virtual'] ?? 'no' );
		$out['fee_taxable']   = self::yes_no( $in['fee_taxable'] ?? 'no' );

		foreach ( self::LISTS as $list => $mode ) {
			$out[ $list ] = self::string_list( $in[ $list ] ?? array() );
			$out[ $mode ] = self::pick( $in[ $mode ] ?? '', array( 'exclude', 'include' ), 'exclude' );
		}
		foreach ( array( 'postcode_mode', 'city_mode' ) as $mode ) {
			$out[ $mode ] = self::pick( $in[ $mode ] ?? '', array( 'exclude', 'include' ), 'exclude' );
		}
		foreach ( self::MATCHES as $m ) {
			$out[ $m ] = self::pick( $in[ $m ] ?? '', array( 'any', 'all' ), 'any' );
		}
		foreach ( self::NUMBERS as $n ) {
			$out[ $n ] = self::number( $in[ $n ] ?? '' );
		}

		$out['postcodes'] = implode( "\n", array_map( array( __CLASS__, 'text' ), CODRF_Rules::split_list( $in['postcodes'] ?? '' ) ) );
		$out['cities']    = implode( "\n", array_map( array( __CLASS__, 'text' ), CODRF_Rules::split_list( $in['cities'] ?? '' ) ) );

		$messages = array();
		foreach ( array_merge( array( 'generic' ), CODRF_Rules::REASONS, array_keys( CODRF_Rules::extra_reasons() ) ) as $reason ) {
			if ( isset( $in['messages'][ $reason ] ) && is_scalar( $in['messages'][ $reason ] ) ) {
				$msg = self::textarea( $in['messages'][ $reason ] );
				if ( '' !== $msg ) {
					$messages[ $reason ] = $msg;
				}
			}
		}
		$out['messages'] = $messages;

		$out['fee_type']         = self::pick( $in['fee_type'] ?? '', array( 'fixed', 'percent' ), 'fixed' );
		$out['fee_percent_base'] = self::pick( $in['fee_percent_base'] ?? '', array( 'subtotal', 'subtotal_shipping' ), 'subtotal' );
		$out['fee_rounding']     = self::pick( $in['fee_rounding'] ?? '', array( 'none', 'up', 'down' ), 'none' );
		$out['fee_label']        = self::text( $in['fee_label'] ?? '' );
		$out['fee_tax_class']    = self::key( $in['fee_tax_class'] ?? '' );
		$out['imported_from']    = self::key( $in['imported_from'] ?? '' );

		$overrides = array();
		foreach ( (array) ( $in['fee_overrides'] ?? array() ) as $method => $amount ) {
			$method = self::rate_id( $method );
			$amount = self::number( $amount );
			if ( '' !== $method && '' !== $amount ) {
				$overrides[ $method ] = $amount;
			}
		}
		$out['fee_overrides'] = $overrides;

		return $out;
	}

	private static function yes_no( $v ) {
		return ( 'yes' === $v || true === $v || '1' === $v || 1 === $v ) ? 'yes' : 'no';
	}

	private static function pick( $v, array $allowed, $default ) {
		return is_string( $v ) && in_array( $v, $allowed, true ) ? $v : $default;
	}

	private static function number( $v ) {
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		$v = str_replace( ',', '.', trim( (string) $v ) );
		if ( '' === $v || ! is_numeric( $v ) || ! is_finite( (float) $v ) || (float) $v < 0 ) {
			return '';
		}
		return (string) ( 0 + $v );
	}

	private static function string_list( $v ) {
		if ( ! is_array( $v ) ) {
			$v = CODRF_Rules::split_list( is_scalar( $v ) ? (string) $v : '' );
		}
		$out = array();
		foreach ( $v as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = self::rate_id( $item );
			if ( '' !== $item && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/** Ids, slugs, roles, "CC:ST" state keys and "method:instance" rate ids. */
	private static function rate_id( $v ) {
		return preg_replace( '/[^A-Za-z0-9_:\-]/', '', (string) $v );
	}

	private static function key( $v ) {
		return is_scalar( $v ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) : '';
	}

	private static function text( $v ) {
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		return sanitize_text_field( (string) $v );
	}

	private static function textarea( $v ) {
		return trim( wp_kses_post( (string) $v ) );
	}
}

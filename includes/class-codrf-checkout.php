<?php
/**
 * Storefront integration: hides COD when a rule matches, adds the COD fee, shows the "COD unavailable" message.
 * Works with the classic checkout and the Cart/Checkout blocks (Store API).
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Checkout {

	const NS = 'domestique-cod-conditions-charges';

	/** @var string|null|false Cached reason for this request (false = not computed). */
	private static $reason = false;

	public static function init() {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ), 100 );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'add_fee' ), 20 );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'print_classic_message' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_classic' ) );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( __CLASS__, 'register_blocks_integration' ) );
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'reset_cache' ), 1 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'reset_cache' ), 1 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'capture_checkout_method' ), 10, 3 );
	}

	/** @var string|null Payment method of the order being placed through the Store API checkout. */
	private static $checkout_method = null;

	/**
	 * The fee must follow the payment method of the order itself, not the last one the browser reported:
	 * otherwise an order placed before the cart update finished would be charged without (or with) the fee.
	 *
	 * @param mixed           $response Response so far (returned unchanged).
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function capture_checkout_method( $response, $handler, $request ) {
		if ( $request instanceof WP_REST_Request && 'POST' === $request->get_method()
			&& preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', $request->get_route() ) ) {
			$method = $request->get_param( 'payment_method' );
			if ( is_string( $method ) && '' !== $method ) {
				self::$checkout_method = sanitize_key( $method );
				if ( WC()->session ) {
					WC()->session->set( 'chosen_payment_method', self::$checkout_method );
				}
				self::reset_cache();
			}
		}
		return $response;
	}

	/** @var array|null|false Cached context for this cart calculation (false = not built). */
	private static $ctx = false;

	public static function reset_cache() {
		self::$reason = false;
		self::$ctx    = false;
	}

	/** Context of the current cart, built once per cart calculation (it looks up the shipping zone). */
	private static function context( $cart = null ) {
		if ( false === self::$ctx ) {
			self::$ctx = CODRF_Context::from_cart( $cart );
		}
		return self::$ctx;
	}

	/** True when the plugin should add a COD fee (or a developer filters it in). */
	public static function fee_active() {
		$s = CODRF_Settings::get();
		return 'yes' === $s['enabled'] && ( CODRF_Settings::has_fee( $s ) || has_filter( 'codrf_fee' ) );
	}

	/**
	 * Reason COD is hidden for the current cart, or null.
	 *
	 * @return string|null
	 */
	public static function current_reason() {
		if ( false !== self::$reason ) {
			return self::$reason;
		}
		$settings = CODRF_Settings::get();
		// Nothing to check: skip building the cart context (no zone lookup, no product loops).
		if ( ( 'yes' !== $settings['enabled'] || 0 === CODRF_Settings::active_rules( $settings ) ) && ! has_filter( 'codrf_blocked_reason' ) ) {
			self::$reason = null;
			return null;
		}
		$ctx          = 'yes' === $settings['enabled'] ? self::context() : null;
		$reason       = $ctx ? CODRF_Rules::blocked_reason( $settings, $ctx ) : null;
		/**
		 * Filters why COD is hidden (null = available). Return a reason key to hide COD.
		 *
		 * @param string|null $reason Reason key.
		 * @param array|null  $ctx    Context.
		 */
		self::$reason = apply_filters( 'codrf_blocked_reason', $reason, $ctx );
		return self::$reason;
	}

	public static function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways['cod'] ) ) {
			return $gateways;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $gateways;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			return $gateways;
		}
		if ( null !== self::current_reason() ) {
			unset( $gateways['cod'] );
		}
		return $gateways;
	}

	/**
	 * @param WC_Cart $cart Cart.
	 */
	public static function add_fee( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() && ! self::is_store_api_request() ) {
			return;
		}
		if ( ! self::fee_active() || 'cod' !== self::chosen_method() ) {
			return;
		}
		$available = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : array();
		if ( ! isset( $available['cod'] ) ) {
			return;
		}
		$settings = CODRF_Settings::get();
		$ctx      = self::context( $cart );
		if ( ! $ctx ) {
			return;
		}
		$fee = CODRF_Rules::fee( $settings, $ctx, wc_get_price_decimals() );
		/**
		 * Filters the COD fee amount.
		 *
		 * @param float $fee      Fee.
		 * @param array $ctx      Context.
		 * @param array $settings Settings.
		 */
		$fee = (float) apply_filters( 'codrf_fee', $fee, $ctx, $settings );
		if ( $fee <= 0 ) {
			return;
		}
		$label = '' !== $settings['fee_label'] ? $settings['fee_label'] : __( 'Cash on delivery fee', 'domestique-cod-conditions-charges' );
		$cart->add_fee( $label, $fee, 'yes' === $settings['fee_taxable'], $settings['fee_tax_class'] );
	}

	/**
	 * Payment method the customer has selected. When COD is the only gateway, it is selected implicitly.
	 */
	private static function chosen_method() {
		if ( null !== self::$checkout_method ) {
			return self::$checkout_method;
		}
		$chosen = WC()->session ? (string) WC()->session->get( 'chosen_payment_method', '' ) : '';
		if ( '' === $chosen && WC()->payment_gateways() ) {
			$available = WC()->payment_gateways()->get_available_payment_gateways();
			if ( 1 === count( $available ) && isset( $available['cod'] ) ) {
				$chosen = 'cod';
			}
		}
		return $chosen;
	}

	private static function is_store_api_request() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}
		$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		return false !== strpos( $uri, '/wc/store/' ) || false !== strpos( $uri, 'rest_route=%2Fwc%2Fstore' ) || false !== strpos( $uri, 'rest_route=/wc/store' );
	}

	/**
	 * Message for the current reason (empty when COD is available or no message is set).
	 */
	public static function current_message() {
		$reason = self::current_reason();
		if ( null === $reason ) {
			return '';
		}
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		if ( ! isset( $gateways['cod'] ) || 'yes' !== $gateways['cod']->enabled ) {
			return '';
		}
		$messages = CODRF_Settings::get()['messages'];
		$message  = $messages[ $reason ] ?? ( $messages['generic'] ?? '' );
		return (string) apply_filters( 'codrf_unavailable_message', $message, $reason );
	}

	public static function print_classic_message() {
		$message = self::current_message();
		if ( '' !== $message ) {
			echo '<div class="woocommerce-info codrf-unavailable">' . wp_kses_post( $message ) . '</div>';
		}
	}

	public static function enqueue_classic() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		// Recalculating on every payment change costs a request; only needed when there is a fee to add or remove.
		if ( ! self::fee_active() ) {
			return;
		}
		wp_enqueue_script( 'codrf-classic', CODRF_URL . 'assets/classic.js', array( 'jquery', 'wc-checkout' ), CODRF_VERSION, true );
	}

	/**
	 * Store API: message in cart data + update callback that records the selected payment method.
	 */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::NS,
				'data_callback'   => function () {
					return array( 'unavailable_message' => wp_strip_all_tags( self::current_message() ) );
				},
				'schema_callback' => function () {
					return array(
						'unavailable_message' => array(
							'description' => 'Why cash on delivery is unavailable.',
							'type'        => 'string',
							'readonly'    => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NS,
				'callback'  => function ( $data ) {
					$method = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? sanitize_key( $data['payment_method'] ) : '';
					if ( WC()->session ) {
						WC()->session->set( 'chosen_payment_method', $method );
					}
					self::reset_cache();
				},
			)
		);
	}

	public static function register_blocks_integration( $registry ) {
		require_once CODRF_DIR . 'includes/class-codrf-blocks-integration.php';
		$registry->register( new CODRF_Blocks_Integration() );
	}
}

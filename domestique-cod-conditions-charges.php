<?php
/**
 * Plugin Name:       Domestique COD Conditions & Charges for WooCommerce
 * Plugin URI:        https://domestiqueapps.com/cod-rules-fees/
 * Description:       Cash on delivery rules and fees: hide COD by country, postcode, city, zone, shipping method, product, category, shipping class, role, order total or weight, and add a fixed or percentage COD fee. Imports Smart COD settings.
 * Version:           1.0.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Domestique
 * Author URI:        https://domestiqueapps.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       domestique-cod-conditions-charges
 * WC requires at least: 9.0
 * WC tested up to:   11.3
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

define( 'CODRF_VERSION', '1.0.0' );
define( 'CODRF_FILE', __FILE__ );
define( 'CODRF_DIR', plugin_dir_path( __FILE__ ) );
define( 'CODRF_URL', plugin_dir_url( __FILE__ ) );
define( 'CODRF_BASENAME', plugin_basename( __FILE__ ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		require_once CODRF_DIR . 'includes/class-codrf-rules.php';
		require_once CODRF_DIR . 'includes/class-codrf-settings.php';
		require_once CODRF_DIR . 'includes/class-codrf-importer.php';
		require_once CODRF_DIR . 'includes/class-codrf-context.php';
		require_once CODRF_DIR . 'includes/class-codrf-checkout.php';
		CODRF_Checkout::init();
		if ( is_admin() ) {
			require_once CODRF_DIR . 'includes/class-codrf-admin.php';
			CODRF_Admin::init();
		}
	}
);

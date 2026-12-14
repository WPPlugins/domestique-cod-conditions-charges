<?php
/**
 * Loads the Checkout block script (selected payment method -> fee update, "COD unavailable" message).
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

class CODRF_Blocks_Integration implements IntegrationInterface {

	public function get_name() {
		return 'domestique-cod-conditions-charges';
	}

	public function initialize() {
		wp_register_script(
			'codrf-blocks',
			CODRF_URL . 'assets/blocks.js',
			array( 'wc-blocks-checkout', 'wc-settings', 'wp-data', 'wp-element', 'wp-plugins' ),
			CODRF_VERSION,
			true
		);
	}

	public function get_script_handles() {
		return array( 'codrf-blocks' );
	}

	public function get_editor_script_handles() {
		return array();
	}

	public function get_script_data() {
		return array( 'feeActive' => CODRF_Checkout::fee_active() );
	}
}

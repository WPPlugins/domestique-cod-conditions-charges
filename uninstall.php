<?php
/**
 * Removes this plugin's own options. WooCommerce's COD settings (and any Smart COD data in them) are left untouched.
 *
 * @package COD_Rules_Fees
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'codrf_settings' );
delete_option( 'codrf_import_notice_dismissed' );

<?php
/**
 * Settings page (WooCommerce → COD Conditions & Charges), Smart COD import and admin notice.
 *
 * @package COD_Rules_Fees
 */

defined( 'ABSPATH' ) || exit;

class CODRF_Admin {

	const PAGE        = 'domestique-cod-conditions-charges';
	const CAP         = 'manage_woocommerce';
	const DISMISSED   = 'codrf_import_notice_dismissed';
	const NOTES_TRANS = 'codrf_import_notes';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_codrf_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_codrf_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_codrf_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'import_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . CODRF_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'COD Conditions & Charges', 'domestique-cod-conditions-charges' ),
			__( 'COD Conditions & Charges', 'domestique-cod-conditions-charges' ),
			self::CAP,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'domestique-cod-conditions-charges' ) . '</a>' );
		return $links;
	}

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'codrf-admin', CODRF_URL . 'assets/admin.css', array(), CODRF_VERSION );
		$deps = array( 'jquery' );
		if ( wp_script_is( 'jquery-tiptip', 'registered' ) ) {
			$deps[] = 'jquery-tiptip'; // WooCommerce help tips (?) need tipTip, which WC only starts on its own screens.
		}
		wp_enqueue_script( 'codrf-admin', CODRF_URL . 'assets/admin.js', $deps, CODRF_VERSION, true );
	}

	/* ---------- Smart COD import ---------- */

	private static function smart_cod_settings() {
		$cod = get_option( 'woocommerce_cod_settings', array() );
		return is_array( $cod ) ? $cod : array();
	}

	public static function resolve_instance( $instance_id ) {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return null;
		}
		$method = WC_Shipping_Zones::get_shipping_method( (int) $instance_id );
		return $method ? $method->id . ':' . (int) $instance_id : null;
	}

	public static function import_notice() {
		if ( ! current_user_can( self::CAP ) || get_option( self::DISMISSED ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE ) ) {
			return;
		}
		if ( '' !== CODRF_Settings::get()['imported_from'] || ! CODRF_Importer::has_smart_cod_data( self::smart_cod_settings() ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=codrf_dismiss' ), 'codrf_dismiss' );
		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'COD Conditions & Charges found settings from the Smart COD plugin. Import them in one click — nothing is changed until you confirm.', 'domestique-cod-conditions-charges' );
		echo ' <a class="button button-primary" href="' . esc_url( self::url() . '#codrf-import' ) . '">' . esc_html__( 'Review and import', 'domestique-cod-conditions-charges' ) . '</a>';
		echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'domestique-cod-conditions-charges' ) . '</a>';
		echo '</p></div>';
	}

	public static function handle_dismiss() {
		self::guard( 'codrf_dismiss' );
		update_option( self::DISMISSED, 1, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	public static function handle_import() {
		self::guard( 'codrf_import' );
		$result = CODRF_Importer::map( self::smart_cod_settings(), array( __CLASS__, 'resolve_instance' ) );
		CODRF_Settings::save( $result['settings'] );
		set_transient( self::NOTES_TRANS . '_' . get_current_user_id(), $result['notes'], 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'imported' => 1 ) ) );
		exit;
	}

	/* ---------- Save ---------- */

	public static function handle_save() {
		self::guard( 'codrf_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above checks capability and nonce.
		// Values are sanitized field by field in CODRF_Settings::sanitize().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = isset( $_POST['codrf'] ) && is_array( $_POST['codrf'] ) ? wp_unslash( $_POST['codrf'] ) : array();
		$old = CODRF_Settings::get();
		$raw['imported_from'] = $old['imported_from'];
		$raw['fee_overrides'] = self::collect_overrides( $raw['fee_overrides'] ?? array() );
		CODRF_Settings::save( $raw );
		/**
		 * Fires after the settings form was saved (capability and nonce already checked), so add-ons can save their fields.
		 */
		do_action( 'codrf_save_settings' );
		$tab = isset( $_POST['codrf_tab'] ) ? sanitize_key( wp_unslash( $_POST['codrf_tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$tab = in_array( $tab, array( 'rules', 'fee', 'messages' ), true ) ? '#' . $tab : '';
		wp_safe_redirect( self::url( array( 'updated' => 1 ) ) . $tab );
		exit;
	}

	private static function collect_overrides( $rows ) {
		$out = array();
		foreach ( (array) $rows as $method => $amount ) {
			if ( is_scalar( $amount ) && '' !== trim( (string) $amount ) ) {
				$out[ (string) $method ] = (string) $amount;
			}
		}
		return $out;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'domestique-cod-conditions-charges' ), 403 );
		}
		check_admin_referer( $action );
	}

	/* ---------- Option lists ---------- */

	private static function zone_list() {
		$zones = array();
		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			foreach ( WC_Shipping_Zones::get_zones() as $z ) {
				$zones[ (string) $z['id'] ] = $z['zone_name'];
			}
			$zones['0'] = __( 'Locations not covered by your other zones', 'domestique-cod-conditions-charges' );
		}
		return $zones;
	}

	/** Shipping method types ("Any …") and every method instance in every zone. Used twice per page, built once. */
	private static function method_list() {
		static $methods = null;
		if ( null !== $methods ) {
			return $methods;
		}
		$methods = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $methods;
		}
		$types  = WC()->shipping()->get_shipping_methods();
		$counts = array_count_values(
			array_map(
				function ( $m ) {
					return $m->get_method_title();
				},
				$types
			)
		);
		foreach ( $types as $id => $m ) {
			$title = $m->get_method_title();
			if ( $counts[ $title ] > 1 ) {
				// Two types can share a title (e.g. legacy "Local pickup" and the block-checkout "Local pickup").
				$title .= ' (' . $id . ')';
			}
			/* translators: %s: shipping method type, e.g. Flat rate */
			$methods[ $id ] = sprintf( __( 'Any “%s”', 'domestique-cod-conditions-charges' ), $title );
		}
		$zone_ids = array( 0 );
		foreach ( WC_Shipping_Zones::get_zones() as $z ) {
			$zone_ids[] = (int) $z['id'];
		}
		foreach ( $zone_ids as $zid ) {
			$zone = new WC_Shipping_Zone( $zid );
			$name = 0 === (int) $zid ? __( 'Other locations', 'domestique-cod-conditions-charges' ) : $zone->get_zone_name();
			foreach ( $zone->get_shipping_methods() as $instance_id => $m ) {
				$methods[ $m->id . ':' . $instance_id ] = $name . ' — ' . $m->get_title();
			}
		}
		return $methods;
	}

	private static function state_list() {
		$out       = array();
		$countries = WC()->countries->get_countries();
		$allowed   = array_keys( WC()->countries->get_shipping_countries() );
		foreach ( WC()->countries->get_states() as $cc => $states ) {
			if ( ! is_array( $states ) || ! $states || ( $allowed && ! in_array( $cc, $allowed, true ) ) ) {
				continue;
			}
			foreach ( $states as $code => $name ) {
				$out[ $cc . ':' . $code ] = ( $countries[ $cc ] ?? $cc ) . ' — ' . $name;
			}
		}
		return $out;
	}

	private static function role_list() {
		$roles          = wp_roles()->get_names();
		$roles['guest'] = __( 'Guest (not logged in)', 'domestique-cod-conditions-charges' );
		return array_map( 'translate_user_role', $roles );
	}

	private static function category_list() {
		$out   = array();
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		if ( is_array( $terms ) ) {
			foreach ( $terms as $t ) {
				$out[ (string) $t->term_id ] = $t->name;
			}
		}
		return $out;
	}

	private static function class_list() {
		$out = array();
		foreach ( WC()->shipping()->get_shipping_classes() as $c ) {
			$out[ (string) $c->term_id ] = $c->name;
		}
		return $out;
	}

	private static function tax_class_list() {
		$out = array( '' => __( 'Standard', 'domestique-cod-conditions-charges' ) );
		foreach ( WC_Tax::get_tax_classes() as $name ) {
			$out[ sanitize_title( $name ) ] = $name;
		}
		return $out;
	}

	/** Labels of the reasons that can have their own message (see CODRF_Rules::REASONS). */
	public static function reason_labels() {
		return array(
			'country'       => __( 'Country', 'domestique-cod-conditions-charges' ),
			'state'          => __( 'State / region', 'domestique-cod-conditions-charges' ),
			'postcode'       => __( 'Postcode', 'domestique-cod-conditions-charges' ),
			'city'           => __( 'City', 'domestique-cod-conditions-charges' ),
			'zone'           => __( 'Shipping zone', 'domestique-cod-conditions-charges' ),
			'method'         => __( 'Shipping method', 'domestique-cod-conditions-charges' ),
			'role'           => __( 'Customer role', 'domestique-cod-conditions-charges' ),
			'product'        => __( 'Product', 'domestique-cod-conditions-charges' ),
			'category'       => __( 'Product category', 'domestique-cod-conditions-charges' ),
			'shipping_class' => __( 'Shipping class', 'domestique-cod-conditions-charges' ),
			'min_total'      => __( 'Order total too low', 'domestique-cod-conditions-charges' ),
			'max_total'      => __( 'Order total too high', 'domestique-cod-conditions-charges' ),
			'max_weight'     => __( 'Order too heavy', 'domestique-cod-conditions-charges' ),
			'virtual'        => __( 'Only virtual products', 'domestique-cod-conditions-charges' ),
		) + CODRF_Rules::extra_reasons();
	}

	/* ---------- Rendering: helpers ---------- */

	private static function name( $key ) {
		return 'codrf[' . $key . ']';
	}

	/** Escaped HTML attributes from an array (null values are skipped). */
	private static function attrs( array $attrs ) {
		$out = '';
		foreach ( $attrs as $k => $v ) {
			if ( null !== $v ) {
				$out .= ' ' . $k . '="' . esc_attr( $v ) . '"';
			}
		}
		return $out;
	}

	private static function select( $key, array $options, $current, array $attrs = array() ) {
		echo '<select' . self::attrs( array_merge( array( 'name' => self::name( $key ) ), $attrs ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs() escapes.
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	private static function select_multi( $key, array $options, array $selected, $placeholder ) {
		echo '<select multiple class="wc-enhanced-select codrf-wide" name="' . esc_attr( self::name( $key ) ) . '[]" data-placeholder="' . esc_attr( $placeholder ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( in_array( (string) $value, $selected, true ), true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		// Keep saved values that no longer exist so they are not silently lost.
		foreach ( $selected as $value ) {
			if ( ! array_key_exists( $value, $options ) ) {
				echo '<option value="' . esc_attr( $value ) . '" selected>' . esc_html( $value ) . '</option>';
			}
		}
		echo '</select>';
	}

	/** Checkbox that always posts a value ("no" from the hidden field when unchecked). */
	private static function checkbox( $key, $value, $label ) {
		echo '<label><input type="hidden" name="' . esc_attr( self::name( $key ) ) . '" value="no">';
		echo '<input type="checkbox" name="' . esc_attr( self::name( $key ) ) . '" value="yes"' . checked( $value, 'yes', false ) . '> ' . esc_html( $label ) . '</label>';
	}

	private static function number_input( $key, $value, $placeholder = '' ) {
		echo '<input type="text" inputmode="decimal" class="codrf-num" name="' . esc_attr( self::name( $key ) ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
	}

	/** Labelled number input for one-line groups such as "Minimum [ ] Maximum [ ]". */
	private static function labelled_number( $label, $key, $value, $placeholder ) {
		echo '<label>' . esc_html( $label ) . ' ';
		self::number_input( $key, $value, $placeholder );
		echo '</label>';
	}

	/**
	 * One settings row. $field prints the control; wrap it in .codrf-inline when it is a row of controls.
	 *
	 * @param string   $label Row label.
	 * @param callable $field Prints the field.
	 * @param string   $help  Help tip text.
	 * @param string   $class Row CSS class.
	 */
	private static function row( $label, callable $field, $help = '', $class = '' ) {
		echo '<tr' . ( $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '><th scope="row">' . esc_html( $label );
		if ( $help ) {
			echo wc_help_tip( $help ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip escapes.
		}
		echo '</th><td>';
		$field();
		echo '</td></tr>';
	}

	private static function inline_row( $label, callable $field, $help = '', $class = '' ) {
		self::row(
			$label,
			function () use ( $field ) {
				echo '<div class="codrf-inline">';
				$field();
				echo '</div>';
			},
			$help,
			$class
		);
	}

	/**
	 * Rule row: "[Hide COD for ▾] [field]", plus "Applies when [any/all items]" for cart item rules.
	 *
	 * @param string   $label     Row label.
	 * @param string   $mode_key  Setting key of the exclude/include mode.
	 * @param array    $s         Settings.
	 * @param callable $field     Prints the field.
	 * @param string   $help      Help tip text.
	 * @param string   $match_key Setting key of the any/all match (cart item rules only).
	 */
	private static function rule_row( $label, $mode_key, array $s, callable $field, $help = '', $match_key = '' ) {
		self::row(
			$label,
			function () use ( $mode_key, $s, $field, $match_key ) {
				echo '<div class="codrf-rule">';
				self::select(
					$mode_key,
					array(
						'exclude' => __( 'Hide COD for', 'domestique-cod-conditions-charges' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- option value, not a query argument.
						'include' => __( 'Show COD only for', 'domestique-cod-conditions-charges' ),
					),
					$s[ $mode_key ],
					array(
						'class'      => 'codrf-mode-select',
						'aria-label' => __( 'Rule type', 'domestique-cod-conditions-charges' ),
					)
				);
				echo '<div class="codrf-rule-field">';
				$field();
				echo '</div></div>';
				if ( $match_key ) {
					echo '<label class="codrf-match">' . esc_html__( 'Applies when', 'domestique-cod-conditions-charges' ) . ' ';
					self::select(
						$match_key,
						array(
							'any' => __( 'at least one cart item matches', 'domestique-cod-conditions-charges' ),
							'all' => __( 'all cart items match', 'domestique-cod-conditions-charges' ),
						),
						$s[ $match_key ]
					);
					echo '</label>';
				}
			},
			$help
		);
	}

	/** Rule row with a multi-select list (countries, zones, categories ...). */
	private static function list_rule( $label, $list_key, array $s, array $options, $placeholder, $match_key = '' ) {
		self::rule_row(
			$label,
			CODRF_Settings::LISTS[ $list_key ],
			$s,
			function () use ( $list_key, $s, $options, $placeholder ) {
				self::select_multi( $list_key, $options, $s[ $list_key ], $placeholder );
			},
			'',
			$match_key
		);
	}

	/** Rule row with a free-text list (postcodes, cities). */
	private static function text_rule( $label, $key, $mode_key, array $s, $help, $placeholder = '' ) {
		self::rule_row(
			$label,
			$mode_key,
			$s,
			function () use ( $key, $s, $placeholder ) {
				$attrs = array(
					'class'       => 'codrf-wide',
					'rows'        => '2',
					'name'        => self::name( $key ),
					'placeholder' => '' !== $placeholder ? $placeholder : null,
				);
				echo '<textarea' . self::attrs( $attrs ) . '>' . esc_textarea( $s[ $key ] ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs() escapes.
			},
			$help
		);
	}

	private static function panel_start( $title, $description = '' ) {
		echo '<div class="codrf-panel"><h2>' . esc_html( $title ) . '</h2>';
		if ( $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
	}

	private static function panel_end() {
		echo '</tbody></table></div>';
	}

	private static function tab_start( $id ) {
		echo '<div class="codrf-tab" id="codrf-pane-' . esc_attr( $id ) . '" role="tabpanel" aria-labelledby="codrf-tab-' . esc_attr( $id ) . '" data-tab="' . esc_attr( $id ) . '">';
	}

	/* ---------- Rendering: page ---------- */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s = CODRF_Settings::get();

		echo '<div class="wrap codrf">';
		echo '<h1>' . esc_html__( 'COD Conditions & Charges', 'domestique-cod-conditions-charges' ) . '</h1>';
		self::render_notices();
		self::render_import_card( $s );

		echo '<form id="codrf-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="codrf_save">';
		wp_nonce_field( 'codrf_save' );
		echo '<div class="codrf-enable">';
		self::checkbox( 'enabled', $s['enabled'], __( 'Apply these rules and the fee to Cash on delivery', 'domestique-cod-conditions-charges' ) );
		echo '</div>';

		self::render_tabs( $s );
		self::render_rules_tab( $s );
		self::render_fee_tab( $s );
		self::render_messages_tab( $s );

		echo '<input type="hidden" name="codrf_tab" id="codrf-current-tab" value="rules">';
		submit_button( __( 'Save changes', 'domestique-cod-conditions-charges' ) );
		echo '</form></div>';
	}

	private static function render_notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags after redirect.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'domestique-cod-conditions-charges' ) . '</p></div>';
		}
		if ( isset( $_GET['imported'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Smart COD settings imported and active. Review them below.', 'domestique-cod-conditions-charges' ) . '</p>';
			$notes = get_transient( self::NOTES_TRANS . '_' . get_current_user_id() );
			if ( is_array( $notes ) && $notes ) {
				echo '<ul class="ul-disc">';
				foreach ( $notes as $n ) {
					echo '<li>' . esc_html( $n ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( ! isset( $gateways['cod'] ) || 'yes' !== $gateways['cod']->enabled ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'WooCommerce “Cash on delivery” is turned off, so these rules have no effect yet.', 'domestique-cod-conditions-charges' );
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cod' ) ) . '">' . esc_html__( 'Turn it on', 'domestique-cod-conditions-charges' ) . '</a></p></div>';
		}
	}

	private static function render_import_card( array $s ) {
		if ( ! CODRF_Importer::has_smart_cod_data( self::smart_cod_settings() ) ) {
			return;
		}
		$done = '' !== $s['imported_from'];
		echo '<div id="codrf-import" class="codrf-card' . ( $done ? ' codrf-card-slim' : '' ) . '">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="codrf_import">';
		wp_nonce_field( 'codrf_import' );
		if ( $done ) {
			echo '<p>' . esc_html__( 'Smart COD settings were imported. Importing again replaces the current settings.', 'domestique-cod-conditions-charges' ) . ' ';
			submit_button( __( 'Import again', 'domestique-cod-conditions-charges' ), 'secondary small', 'submit', false );
			echo '</p>';
		} else {
			echo '<h2>' . esc_html__( 'Import from Smart COD', 'domestique-cod-conditions-charges' ) . '</h2>';
			echo '<p>' . esc_html__( 'Your store still has restrictions and fees saved by the Smart COD plugin, which was closed on WordPress.org. Import copies them into this plugin; your old data is not changed or deleted.', 'domestique-cod-conditions-charges' ) . '</p>';
			submit_button( __( 'Import Smart COD settings', 'domestique-cod-conditions-charges' ), 'primary', 'submit', false );
		}
		echo '</form></div>';
	}

	private static function render_tabs( array $s ) {
		if ( '' === $s['fee_amount'] ) {
			$fee = __( 'none', 'domestique-cod-conditions-charges' );
		} elseif ( 'percent' === $s['fee_type'] ) {
			$fee = $s['fee_amount'] . '%';
		} else {
			$fee = html_entity_decode( wp_strip_all_tags( wc_price( (float) $s['fee_amount'] ) ), ENT_QUOTES, 'UTF-8' );
		}
		$tabs = array(
			'rules'    => array( __( 'Rules', 'domestique-cod-conditions-charges' ), (string) CODRF_Settings::active_rules( $s ) ),
			'fee'      => array( __( 'Fee', 'domestique-cod-conditions-charges' ), $fee ),
			'messages' => array( __( 'Messages', 'domestique-cod-conditions-charges' ), (string) count( $s['messages'] ) ),
		);
		echo '<nav class="nav-tab-wrapper codrf-tabs" role="tablist">';
		foreach ( $tabs as $id => $tab ) {
			echo '<a href="#' . esc_attr( $id ) . '" id="codrf-tab-' . esc_attr( $id ) . '" role="tab" aria-controls="codrf-pane-' . esc_attr( $id ) . '" class="nav-tab' . ( 'rules' === $id ? ' nav-tab-active' : '' ) . '" data-tab="' . esc_attr( $id ) . '">';
			echo esc_html( $tab[0] ) . ' <span class="codrf-badge">' . esc_html( $tab[1] ) . '</span></a>';
		}
		echo '</nav>';
	}

	private static function render_rules_tab( array $s ) {
		self::tab_start( 'rules' );

		self::panel_start( __( 'Delivery address and shipping', 'domestique-cod-conditions-charges' ), __( 'Uses the shipping address (or the billing address when shipping is not needed). Empty fields are ignored.', 'domestique-cod-conditions-charges' ) );
		self::list_rule( __( 'Countries', 'domestique-cod-conditions-charges' ), 'countries', $s, WC()->countries->get_countries(), __( 'Choose countries', 'domestique-cod-conditions-charges' ) );
		self::list_rule( __( 'States / regions', 'domestique-cod-conditions-charges' ), 'states', $s, self::state_list(), __( 'Choose states', 'domestique-cod-conditions-charges' ) );
		self::text_rule( __( 'Postcodes', 'domestique-cod-conditions-charges' ), 'postcodes', 'postcode_mode', $s, __( 'One per line or comma separated. Use * as a wildcard at the end (e.g. 00*) and ... for numeric ranges (e.g. 55400...55600).', 'domestique-cod-conditions-charges' ), __( 'e.g. 00-950, 31*, 55400...55600', 'domestique-cod-conditions-charges' ) );
		self::text_rule( __( 'Cities', 'domestique-cod-conditions-charges' ), 'cities', 'city_mode', $s, __( 'One per line or comma separated. Matching ignores letter case, but customers type the city themselves, so spelling may differ.', 'domestique-cod-conditions-charges' ) );
		self::list_rule( __( 'Shipping zones', 'domestique-cod-conditions-charges' ), 'zones', $s, self::zone_list(), __( 'Choose zones', 'domestique-cod-conditions-charges' ) );
		self::list_rule( __( 'Shipping methods', 'domestique-cod-conditions-charges' ), 'methods', $s, self::method_list(), __( 'Choose shipping methods', 'domestique-cod-conditions-charges' ) );
		self::panel_end();

		self::panel_start( __( 'Cart and customer', 'domestique-cod-conditions-charges' ) );
		self::rule_row(
			__( 'Products', 'domestique-cod-conditions-charges' ),
			'product_mode',
			$s,
			function () use ( $s ) {
				// Products are searched over AJAX (stores can have thousands), so only the saved ones are printed.
				echo '<select multiple class="wc-product-search codrf-wide" name="' . esc_attr( self::name( 'products' ) ) . '[]" data-placeholder="' . esc_attr__( 'Search for a product…', 'domestique-cod-conditions-charges' ) . '" data-action="woocommerce_json_search_products_and_variations">';
				foreach ( $s['products'] as $pid ) {
					$p = wc_get_product( (int) $pid );
					echo '<option value="' . esc_attr( $pid ) . '" selected>' . esc_html( $p ? wp_strip_all_tags( $p->get_formatted_name() ) : '#' . $pid ) . '</option>';
				}
				echo '</select>';
			},
			'',
			'product_match'
		);
		self::list_rule( __( 'Product categories', 'domestique-cod-conditions-charges' ), 'categories', $s, self::category_list(), __( 'Choose categories', 'domestique-cod-conditions-charges' ), 'category_match' );
		self::list_rule( __( 'Shipping classes', 'domestique-cod-conditions-charges' ), 'shipping_classes', $s, self::class_list(), __( 'Choose shipping classes', 'domestique-cod-conditions-charges' ), 'shipping_class_match' );
		self::list_rule( __( 'Customer roles', 'domestique-cod-conditions-charges' ), 'roles', $s, self::role_list(), __( 'Choose roles', 'domestique-cod-conditions-charges' ) );

		$currency = get_woocommerce_currency_symbol();
		self::inline_row(
			__( 'Order total', 'domestique-cod-conditions-charges' ),
			function () use ( $s, $currency ) {
				self::labelled_number( __( 'Minimum', 'domestique-cod-conditions-charges' ), 'min_total', $s['min_total'], $currency );
				self::labelled_number( __( 'Maximum', 'domestique-cod-conditions-charges' ), 'max_total', $s['max_total'], $currency );
			},
			__( 'Products after discounts, without shipping. Includes tax when your cart shows prices with tax.', 'domestique-cod-conditions-charges' )
		);
		self::inline_row(
			__( 'Maximum weight', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				self::number_input( 'max_weight', $s['max_weight'], get_option( 'woocommerce_weight_unit' ) );
			}
		);
		self::row(
			__( 'Virtual products', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				self::checkbox( 'block_virtual', $s['block_virtual'], __( 'Hide COD when the cart has only virtual products (nothing is delivered)', 'domestique-cod-conditions-charges' ) );
			}
		);
		self::panel_end();

		/**
		 * Lets add-ons print their own rules panel at the end of the Rules tab, inside the settings form.
		 * Save their fields on "codrf_save_settings".
		 *
		 * @param array $s Settings of this plugin.
		 */
		do_action( 'codrf_settings_rules_tab', $s );

		echo '</div>';
	}

	private static function render_fee_tab( array $s ) {
		$currency = get_woocommerce_currency_symbol();
		self::tab_start( 'fee' );
		self::panel_start( __( 'COD fee', 'domestique-cod-conditions-charges' ), __( 'Added to the order only when the customer chooses Cash on delivery.', 'domestique-cod-conditions-charges' ) );

		self::inline_row(
			__( 'Fee', 'domestique-cod-conditions-charges' ),
			function () use ( $s, $currency ) {
				self::number_input( 'fee_amount', $s['fee_amount'], '0' );
				self::select(
					'fee_type',
					array(
						'fixed'   => $currency . ' — ' . __( 'fixed amount', 'domestique-cod-conditions-charges' ),
						'percent' => '% — ' . __( 'of the order', 'domestique-cod-conditions-charges' ),
					),
					$s['fee_type'],
					array( 'id' => 'codrf-fee-type' )
				);
			}
		);
		// The next three rows are shown by admin.js only for a percentage fee.
		self::inline_row(
			__( 'Percentage of', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				self::select(
					'fee_percent_base',
					array(
						'subtotal'          => __( 'products', 'domestique-cod-conditions-charges' ),
						'subtotal_shipping' => __( 'products + shipping', 'domestique-cod-conditions-charges' ),
					),
					$s['fee_percent_base']
				);
			},
			'',
			'codrf-percent-only'
		);
		self::inline_row(
			__( 'Fee limits', 'domestique-cod-conditions-charges' ),
			function () use ( $s, $currency ) {
				self::labelled_number( __( 'Min', 'domestique-cod-conditions-charges' ), 'fee_min', $s['fee_min'], $currency );
				self::labelled_number( __( 'Max', 'domestique-cod-conditions-charges' ), 'fee_max', $s['fee_max'], $currency );
			},
			'',
			'codrf-percent-only'
		);
		self::inline_row(
			__( 'Rounding', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				self::select(
					'fee_rounding',
					array(
						'none' => __( 'none', 'domestique-cod-conditions-charges' ),
						'up'   => __( 'up to a whole number', 'domestique-cod-conditions-charges' ),
						'down' => __( 'down to a whole number', 'domestique-cod-conditions-charges' ),
					),
					$s['fee_rounding']
				);
			},
			'',
			'codrf-percent-only'
		);

		self::inline_row(
			__( 'No fee from', 'domestique-cod-conditions-charges' ),
			function () use ( $s, $currency ) {
				self::number_input( 'fee_free_above', $s['fee_free_above'], $currency );
			},
			__( 'Skip the fee when the order total (as above) reaches this amount.', 'domestique-cod-conditions-charges' )
		);
		self::row(
			__( 'Label', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				echo '<input type="text" class="regular-text" name="' . esc_attr( self::name( 'fee_label' ) ) . '" value="' . esc_attr( $s['fee_label'] ) . '" placeholder="' . esc_attr__( 'Cash on delivery fee', 'domestique-cod-conditions-charges' ) . '">';
			}
		);
		self::inline_row(
			__( 'Tax', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				self::checkbox( 'fee_taxable', $s['fee_taxable'], __( 'Taxable, tax class:', 'domestique-cod-conditions-charges' ) );
				self::select( 'fee_tax_class', self::tax_class_list(), $s['fee_tax_class'] );
			}
		);
		self::row(
			__( 'Different fee per shipping method', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				echo '<table class="widefat striped codrf-overrides"><tbody>';
				foreach ( self::method_list() as $key => $label ) {
					echo '<tr><td>' . esc_html( $label ) . '</td><td>';
					echo '<input type="text" inputmode="decimal" class="codrf-num" placeholder="' . esc_attr__( 'main fee', 'domestique-cod-conditions-charges' ) . '" name="' . esc_attr( 'codrf[fee_overrides][' . $key . ']' ) . '" value="' . esc_attr( $s['fee_overrides'][ $key ] ?? '' ) . '">';
					echo '</td></tr>';
				}
				echo '</tbody></table>';
			},
			__( 'Leave empty to use the main fee. Enter 0 for no fee. Uses the same type (fixed or %) as the main fee.', 'domestique-cod-conditions-charges' )
		);

		self::panel_end();
		echo '</div>';
	}

	private static function render_messages_tab( array $s ) {
		self::tab_start( 'messages' );
		self::panel_start( __( 'Message when COD is unavailable', 'domestique-cod-conditions-charges' ), __( 'Shown at checkout above the payment methods (classic checkout) or in the order summary (block checkout). Leave empty to show nothing.', 'domestique-cod-conditions-charges' ) );
		self::row(
			__( 'Message', 'domestique-cod-conditions-charges' ),
			function () use ( $s ) {
				echo '<input type="text" class="codrf-wide" name="codrf[messages][generic]" value="' . esc_attr( $s['messages']['generic'] ?? '' ) . '" placeholder="' . esc_attr__( 'e.g. Cash on delivery is not available for this order.', 'domestique-cod-conditions-charges' ) . '">';
				$labels = self::reason_labels();
				$open   = (bool) array_intersect_key( $s['messages'], $labels ); // Expanded when a per-reason message is set.
				echo '<details class="codrf-details"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Different message for a specific reason (optional)', 'domestique-cod-conditions-charges' ) . '</summary>';
				echo '<table class="widefat striped codrf-messages"><tbody>';
				foreach ( $labels as $reason => $label ) {
					echo '<tr><td>' . esc_html( $label ) . '</td><td>';
					echo '<input type="text" name="' . esc_attr( 'codrf[messages][' . $reason . ']' ) . '" value="' . esc_attr( $s['messages'][ $reason ] ?? '' ) . '" placeholder="' . esc_attr__( 'Same as the message above', 'domestique-cod-conditions-charges' ) . '">';
					echo '</td></tr>';
				}
				echo '</tbody></table></details>';
			}
		);
		self::panel_end();
		echo '</div>';
	}
}

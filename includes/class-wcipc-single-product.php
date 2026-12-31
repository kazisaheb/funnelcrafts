<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Single_Product {

	const OPTION_KEY = 'wcipc_single_product_settings';

	private const SP_SEAL = '5d0d5083c578005aa5f521b9df60235b43ca703917629436a0c7b79b72217e2a';

	private static $instance           = null;
	private static $settings_cache     = null;
	private static $active_context     = null;
	private static $checking_context   = false;
	private static $current_product_id = 0;
	private static $current_var_id     = 0;
	private static $current_qty        = 1;
	private static $is_catalog_direct  = false;
	private static $rendered_on_page   = false;

	/**
	 * @var WCIPC_License
	 */
	private $license;

	private $authorized_cache = null;

	public function __construct( WCIPC_License $license ) {
		self::$instance = $this;
		$this->license  = $license;

		// Admin handlers (strictly inside wp-admin).
		add_action( 'admin_post_wcipc_save_single_product_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_wcipc_create_sp_thankyou_page', array( $this, 'handle_create_thankyou_page' ) );
		if ( is_admin() ) {
			add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_data_tab' ) );
			add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_data_panel' ) );
			add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_data_fields' ), 20 );
		}

		// Enable WooCommerce checkout scripts & state on eligible single product pages.
		add_filter( 'woocommerce_is_checkout', array( $this, 'filter_is_checkout_on_product_page' ), 999 );

		// Pre-populate current product into WC()->cart early on `wp` (before wp_head & pixel plugins).
		add_action( 'wp', array( $this, 'bootstrap_product_page_checkout' ), 4 );

		// Blockified & classic WooCommerce Block fallbacks (WooCommerce 8.x/9.x/10.x FSE themes).
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'filter_add_to_cart_with_options_block' ), 20, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'filter_add_to_cart_with_options_block' ), 20, 2 );
		add_filter( 'render_block_woocommerce/product-details', array( $this, 'filter_after_summary_block' ), 20, 2 );
		add_filter( 'render_block_woocommerce/related-products', array( $this, 'filter_after_summary_block' ), 20, 2 );

		// Inject hidden product checkout inputs & optional compact product/qty bar inside checkout form.
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_hidden_fields_and_header' ), 4 );

		// Sync quantity / variation changes via WooCommerce's native single-request ?wc-ajax=update_order_review.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'handle_order_review_sync' ), 1 );

		// Safeguard cart sync right before order creation if customer changed qty/variation and clicked submit immediately.
		add_action( 'woocommerce_before_checkout_process', array( $this, 'sync_cart_before_checkout_process' ), 1 );

		// Body classes & scoped inline CSS for Single Product Direct Checkout.
		add_filter( 'body_class', array( $this, 'add_body_classes' ), 20 );
		add_action( 'wp', array( $this, 'ensure_gallery_zoom_theme_support' ), 5 );
		add_action( 'wp_head', array( $this, 'print_hide_add_to_cart_css' ), 999 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ), 35 );

		// SwiftSlide Product Gallery Media Slider (when Slide Product Gallery Images is ON & product has Gallery Images).
		add_filter( 'wc_get_template', array( $this, 'filter_single_product_image_template' ), 999, 5 );
		add_filter( 'render_block_woocommerce/product-gallery', array( $this, 'filter_product_gallery_block' ), 999, 2 );
		add_filter( 'render_block_woocommerce/product-image-gallery', array( $this, 'filter_product_gallery_block' ), 999, 2 );
	}

	/**
	 * Verify active license & 7th cross-module SHA-256 guard (memoized per request).
	 */
	private function is_authorized() {
		if ( null !== $this->authorized_cache ) {
			return $this->authorized_cache;
		}
		$this->authorized_cache = $this->license->verify_module_guard( 'wcipc_sp_guard', self::SP_SEAL );
		return $this->authorized_cache;
	}

	/**
	 * All standard WooCommerce Billing Information Fields (matching Funnel Offers).
	 * Core 3 fields (Full Name, Mobile Number, Full Address) are enabled by default;
	 * users can toggle any additional billing fields on/off and drag to rearrange.
	 */
	public static function get_default_billing_fields() {
		return array(
			'billing_first_name' => array(
				'title'       => __( 'First Name', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => 'আপনার সম্পূর্ণ নাম (Full Name)',
				'placeholder' => 'আপনার নাম লিখুন',
				'width'       => 'full',
				'priority'    => 10,
			),
			'billing_phone'      => array(
				'title'       => __( 'Phone Number', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => 'মোবাইল নাম্বার (Mobile Number)',
				'placeholder' => '01XXXXXXXXX',
				'width'       => 'full',
				'priority'    => 20,
			),
			'billing_address_1'  => array(
				'title'       => __( 'Street Address (Line 1)', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => 'সম্পূর্ণ ঠিকানা (Full Address)',
				'placeholder' => 'বাসা, রোড, এলাকা, থানা, জেলা',
				'width'       => 'full',
				'priority'    => 30,
			),
			'billing_last_name'  => array(
				'title'       => __( 'Last Name', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Last Name', 'funnelcrafts' ),
				'placeholder' => __( 'Enter last name', 'funnelcrafts' ),
				'width'       => 'half',
				'priority'    => 40,
			),
			'billing_address_2'  => array(
				'title'       => __( 'Address Line 2 (Apartment/Suite)', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Apartment / Suite', 'funnelcrafts' ),
				'placeholder' => __( 'Apartment, floor, landmark (optional)', 'funnelcrafts' ),
				'width'       => 'full',
				'priority'    => 50,
			),
			'billing_company'    => array(
				'title'       => __( 'Company Name', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Company Name', 'funnelcrafts' ),
				'placeholder' => __( 'Company name (optional)', 'funnelcrafts' ),
				'width'       => 'full',
				'priority'    => 60,
			),
			'billing_country'    => array(
				'title'       => __( 'Country / Region', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Country / Region', 'funnelcrafts' ),
				'placeholder' => '',
				'width'       => 'full',
				'priority'    => 70,
			),
			'billing_city'       => array(
				'title'       => __( 'Town / City', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'City / District', 'funnelcrafts' ),
				'placeholder' => __( 'Enter your city', 'funnelcrafts' ),
				'width'       => 'half',
				'priority'    => 80,
			),
			'billing_state'      => array(
				'title'       => __( 'State / District / County', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'District / State', 'funnelcrafts' ),
				'placeholder' => __( 'Select district', 'funnelcrafts' ),
				'width'       => 'half',
				'priority'    => 90,
			),
			'billing_postcode'   => array(
				'title'       => __( 'Postcode / ZIP', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Postcode / ZIP', 'funnelcrafts' ),
				'placeholder' => __( 'Enter postcode', 'funnelcrafts' ),
				'width'       => 'half',
				'priority'    => 100,
			),
			'billing_email'      => array(
				'title'       => __( 'Email Address', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Email Address', 'funnelcrafts' ),
				'placeholder' => __( 'you@example.com', 'funnelcrafts' ),
				'width'       => 'full',
				'priority'    => 110,
			),
		);
	}

	/**
	 * Default Single Product Direct Checkout settings (uses FunnelCrafts Offer Funnel Thank You Page by default!).
	 */
	public static function get_default_settings() {
		return array(
			'enabled'                 => false,
			'placement'               => 'after_add_to_cart', // 'after_add_to_cart' | 'after_summary'
			'hide_add_to_cart'        => true,
			'landing_canvas'          => false,
			'form_columns'            => '1', // '1' | '2' desktop checkout columns (mobile always 1 col)
			'show_product_bar'        => true,
			'show_qty_control'        => true,
			'simplify_order_review'   => true,
			// Customizable form heading, rearrangeable billing fields & product-specific additional fields.
			'form_heading'            => 'অর্ডার করতে নিচের ফর্মটি পূরণ করুন (Direct Order)',
			'billing_fields'          => self::get_default_billing_fields(),
			'custom_fields'           => array(),
			'product_rules'           => array(),
			// Delivery charge & order summary labels.
			'label_shipping'          => 'ডেলিভারি চার্জ নির্বাচন করুন (Delivery Charge)',
			'label_product'           => 'প্রোডাক্ট',
			'label_total'             => 'সর্বমোট',
			// Optional Cash on Delivery reassurance note.
			'show_cod_note'           => true,
			'cod_note_text'           => 'ক্যাশ অন ডেলিভারি — পণ্য হাতে পেয়ে টাকা পরিশোধ করুন।',
			// Direct Order Button & Theme Colors.
			'accent_color'            => '#ea580c',
			'button_text'             => 'অর্ডার কনফার্ম করুন (Direct Order)',
			'button_size'             => 'large',
			'button_full_width'       => true,
			'button_bg_color'         => '#ea580c',
			'button_hover_color'      => '#c2410c',
			'button_text_color'       => '#ffffff',
			'button_border_radius'    => 10,
			// FunnelCrafts Offer Funnel Thank You Page settings (enabled by default).
			'thankyou_enabled'        => true,
			'thankyou_canvas'         => true,
			'thankyou_page_id'        => 0,
			'thankyou_title'          => 'ধন্যবাদ! আপনার অর্ডার কনফার্ম হয়েছে',
			'thankyou_subtitle'       => 'Thank you! Your order has been received.',
			'thankyou_message'        => "প্রিয় {customer_name}, আপনার অর্ডার #{order_number} সফলভাবে গ্রহণ করা হয়েছে।\nআমাদের প্রতিনিধি শীঘ্রই {phone} নম্বরে যোগাযোগ করে ডেলিভারি নিশ্চিত করবেন।",
			'thankyou_buttons'        => array(),
		) + (
			class_exists( 'SwiftSlide_Sanitizer' )
				? SwiftSlide_Sanitizer::get_product_media_slider_defaults(
					array(
						'gallery_border_radius' => 12,
						'gallery_accent_color'  => '#ea580c',
					)
				)
				: array()
		);
	}

	/**
	 * Retrieve saved Single Product Direct Checkout settings merged with defaults (memoized per request).
	 * Seamlessly migrates v7.2.0 flat label keys into rearrangeable `billing_fields`.
	 */
	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}

		$defaults = self::get_default_settings();
		$saved    = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$merged          = wp_parse_args( $saved, $defaults );
		$default_billing = self::get_default_billing_fields();
		$saved_billing   = isset( $saved['billing_fields'] ) && is_array( $saved['billing_fields'] ) ? $saved['billing_fields'] : array();

		// Backwards-compatibility migration for v7.2.0 installs that saved flat label_* keys.
		if ( empty( $saved_billing ) ) {
			if ( isset( $saved['label_full_name'] ) ) {
				$saved_billing['billing_first_name']['label'] = (string) $saved['label_full_name'];
			}
			if ( isset( $saved['placeholder_full_name'] ) ) {
				$saved_billing['billing_first_name']['placeholder'] = (string) $saved['placeholder_full_name'];
			}
			if ( isset( $saved['label_phone'] ) ) {
				$saved_billing['billing_phone']['label'] = (string) $saved['label_phone'];
			}
			if ( isset( $saved['placeholder_phone'] ) ) {
				$saved_billing['billing_phone']['placeholder'] = (string) $saved['placeholder_phone'];
			}
			if ( isset( $saved['label_address'] ) ) {
				$saved_billing['billing_address_1']['label'] = (string) $saved['label_address'];
			}
			if ( isset( $saved['placeholder_address'] ) ) {
				$saved_billing['billing_address_1']['placeholder'] = (string) $saved['placeholder_address'];
			}
		}

		$merged['billing_fields'] = array();
		foreach ( $default_billing as $key => $def ) {
			$row                                         = isset( $saved_billing[ $key ] ) && is_array( $saved_billing[ $key ] ) ? $saved_billing[ $key ] : array();
			$merged['billing_fields'][ $key ]            = wp_parse_args( $row, $def );
			$merged['billing_fields'][ $key ]['title']   = $def['title'];
			$merged['billing_fields'][ $key ]['enabled'] = ! empty( $merged['billing_fields'][ $key ]['enabled'] );
		}

		if ( ! isset( $merged['custom_fields'] ) || ! is_array( $merged['custom_fields'] ) ) {
			$merged['custom_fields'] = array();
		} else {
			foreach ( $merged['custom_fields'] as $sp_i => $sp_row ) {
				if ( is_array( $sp_row ) ) {
					$merged['custom_fields'][ $sp_i ]['crm_key'] = class_exists( 'WCIPC_Checkout_Customizer' )
						? WCIPC_Checkout_Customizer::sanitize_crm_key( $sp_row['crm_key'] ?? 'auto' )
						: 'auto';
				}
			}
		}

		$merged['form_columns'] = ( isset( $merged['form_columns'] ) && '2' === strval( $merged['form_columns'] ) ) ? '2' : '1';

		// Seamless one-time migration for installs upgrading from global custom_fields to product-specific rules.
		$merged['_migrated_legacy_fields'] = false;
		if ( ! array_key_exists( 'product_rules', $saved ) ) {
			if ( ! empty( $merged['custom_fields'] ) ) {
				$merged['product_rules']           = array(
					array(
						'id'           => 'legacy_migrated',
						'label'        => __( 'Migrated Legacy Fields (Previously Global)', 'funnelcrafts' ),
						'enabled'      => true,
						'scope'        => 'all',
						'product_ids'  => array(),
						'category_ids' => array(),
						'fields'       => $merged['custom_fields'],
						'migrated'     => true,
					),
				);
				$merged['_migrated_legacy_fields'] = true;
			} else {
				$merged['product_rules'] = array();
			}
		} elseif ( ! is_array( $merged['product_rules'] ) ) {
			$merged['product_rules'] = array();
		} else {
			$clean_rules = array();
			$used_keys   = array();
			foreach ( $merged['product_rules'] as $r_idx => $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				$scope = isset( $rule['scope'] ) && in_array( $rule['scope'], array( 'specific_products', 'categories', 'all' ), true )
					? $rule['scope']
					: 'specific_products';
				$clean_rules[] = array(
					'id'           => ! empty( $rule['id'] ) ? sanitize_key( $rule['id'] ) : 'rule_' . ( $r_idx + 1 ),
					'label'        => isset( $rule['label'] ) ? (string) $rule['label'] : '',
					'enabled'      => array_key_exists( 'enabled', $rule ) ? ! empty( $rule['enabled'] ) : true,
					'scope'        => $scope,
					'product_ids'  => array_values( array_unique( array_filter( array_map( 'intval', is_array( $rule['product_ids'] ?? null ) ? $rule['product_ids'] : array() ) ) ) ),
					'category_ids' => array_values( array_unique( array_filter( array_map( 'intval', is_array( $rule['category_ids'] ?? null ) ? $rule['category_ids'] : array() ) ) ) ),
					'fields'       => self::sanitize_custom_fields_list( $rule['fields'] ?? array(), 'wcipc_sp_cf_', $used_keys ),
					'migrated'     => ! empty( $rule['migrated'] ),
				);
			}
			$merged['product_rules'] = $clean_rules;
		}

		if ( ! isset( $merged['thankyou_buttons'] ) || ! is_array( $merged['thankyou_buttons'] ) ) {
			$merged['thankyou_buttons'] = array();
		}

		self::$settings_cache = $merged;
		return self::$settings_cache;
	}

	/**
	 * Sanitize a list of custom checkout fields (shared across Product Rules and Edit Product post meta).
	 */
	public static function sanitize_custom_fields_list( $raw_fields, $key_prefix = 'wcipc_sp_cf_', array &$used_keys = array(), $priority_start = 120 ) {
		if ( ! is_array( $raw_fields ) ) {
			return array();
		}

		$clean_custom  = array();
		$allowed_types = array( 'select', 'wcipc_radio_icon', 'radio', 'text', 'textarea' );
		$cf_index      = 1;

		foreach ( $raw_fields as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = isset( $row['label'] ) ? sanitize_text_field( trim( (string) $row['label'] ) ) : '';
			if ( '' === $label ) {
				continue;
			}

			$raw_key = isset( $row['key'] ) && '' !== trim( (string) $row['key'] ) ? sanitize_key( $row['key'] ) : sanitize_key( $key_prefix . $label );
			if ( '' === $raw_key || strpos( $raw_key, $key_prefix ) !== 0 ) {
				$raw_key = $key_prefix . sanitize_key( $raw_key ?: 'field_' . $cf_index );
			}
			while ( in_array( $raw_key, $used_keys, true ) ) {
				$raw_key .= '_' . $cf_index;
				$cf_index++;
			}
			$used_keys[] = $raw_key;

			$type = isset( $row['type'] ) && in_array( $row['type'], $allowed_types, true ) ? $row['type'] : 'select';

			$clean_custom[] = array(
				'key'         => $raw_key,
				'label'       => $label,
				'type'        => $type,
				'default'     => isset( $row['default'] ) ? sanitize_text_field( trim( (string) $row['default'] ) ) : '',
				'placeholder' => isset( $row['placeholder'] ) ? sanitize_text_field( $row['placeholder'] ) : '',
				'options'     => isset( $row['options'] ) ? sanitize_textarea_field( $row['options'] ) : '',
				'required'    => ! empty( $row['required'] ),
				'width'       => ( isset( $row['width'] ) && 'half' === $row['width'] ) ? 'half' : 'full',
				'priority'    => isset( $row['priority'] ) && '' !== $row['priority'] ? intval( $row['priority'] ) : ( intval( $priority_start ) + ( $cf_index * 10 ) ),
				'crm_key'     => class_exists( 'WCIPC_Checkout_Customizer' ) ? WCIPC_Checkout_Customizer::sanitize_crm_key( $row['crm_key'] ?? 'auto' ) : 'auto',
			);
			$cf_index++;
		}

		return $clean_custom;
	}

	/**
	 * Sanitize posted Product-Specific Custom Field Rules.
	 */
	public static function sanitize_product_rules( $raw_rules ) {
		if ( ! is_array( $raw_rules ) ) {
			return array();
		}

		$clean_rules = array();
		$used_keys   = array();
		$used_ids    = array();
		$rule_idx    = 1;

		foreach ( $raw_rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$fields = self::sanitize_custom_fields_list( $rule['fields'] ?? array(), 'wcipc_sp_cf_', $used_keys );
			$label  = isset( $rule['label'] ) ? sanitize_text_field( trim( (string) $rule['label'] ) ) : '';
			$pids   = array();
			if ( ! empty( $rule['product_ids'] ) ) {
				$raw_pids = is_array( $rule['product_ids'] ) ? $rule['product_ids'] : explode( ',', (string) $rule['product_ids'] );
				foreach ( $raw_pids as $pid ) {
					$pid_int = intval( $pid );
					if ( $pid_int > 0 ) {
						$pids[] = $pid_int;
					}
				}
			}
			$pids = array_values( array_unique( $pids ) );

			$cids = array();
			if ( ! empty( $rule['category_ids'] ) ) {
				$raw_cids = is_array( $rule['category_ids'] ) ? $rule['category_ids'] : explode( ',', (string) $rule['category_ids'] );
				foreach ( $raw_cids as $cid ) {
					$cid_int = intval( $cid );
					if ( $cid_int > 0 ) {
						$cids[] = $cid_int;
					}
				}
			}
			$cids = array_values( array_unique( $cids ) );

			if ( empty( $fields ) && empty( $pids ) && empty( $cids ) && '' === $label ) {
				continue;
			}

			$scope = isset( $rule['scope'] ) && in_array( $rule['scope'], array( 'specific_products', 'categories', 'all' ), true )
				? $rule['scope']
				: 'specific_products';

			$rule_id = isset( $rule['id'] ) && '' !== trim( (string) $rule['id'] ) ? sanitize_key( $rule['id'] ) : 'rule_' . $rule_idx;
			while ( in_array( $rule_id, $used_ids, true ) ) {
				$rule_idx++;
				$rule_id = 'rule_' . $rule_idx;
			}
			$used_ids[] = $rule_id;

			if ( '' === $label ) {
				/* translators: %d: rule number */
				$label = sprintf( __( 'Product Field Rule #%d', 'funnelcrafts' ), $rule_idx );
			}

			$clean_rules[] = array(
				'id'           => $rule_id,
				'label'        => $label,
				'enabled'      => ! empty( $rule['enabled'] ),
				'scope'        => $scope,
				'product_ids'  => $pids,
				'category_ids' => $cids,
				'fields'       => $fields,
				'migrated'     => false,
			);
			$rule_idx++;
		}

		return $clean_rules;
	}

	/**
	 * Resolve all active WooCommerce Product IDs in the current Single Product or Catalog Direct Checkout context.
	 *
	 * @return int[]
	 */
	public static function get_active_product_ids() {
		$pids = array();

		if ( self::$current_product_id > 0 ) {
			$pids[] = self::$current_product_id;
		}

		if ( ! empty( $_POST['wcipc_sp_product_id'] ) && self::$instance ) {
			$raw_pid = intval( wp_unslash( $_POST['wcipc_sp_product_id'] ) );
			$raw_sig = isset( $_POST['wcipc_sp_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_sp_sig'] ) ) : '';
			$auth_id = self::$instance->resolve_authorized_sp_product_id( $raw_pid, $raw_sig );
			if ( $auth_id > 0 ) {
				$pids[] = $auth_id;
			}
		} elseif ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) && self::$instance ) {
			$posted = array();
			parse_str( wp_unslash( $_POST['post_data'] ), $posted );
			if ( ! empty( $posted['wcipc_sp_product_id'] ) ) {
				$raw_pid = intval( $posted['wcipc_sp_product_id'] );
				$raw_sig = isset( $posted['wcipc_sp_sig'] ) ? sanitize_text_field( (string) $posted['wcipc_sp_sig'] ) : '';
				$auth_id = self::$instance->resolve_authorized_sp_product_id( $raw_pid, $raw_sig );
				if ( $auth_id > 0 ) {
					$pids[] = $auth_id;
				}
			}
		}

		if ( function_exists( 'is_product' ) && is_product() && did_action( 'wp' ) ) {
			$q_id = intval( get_queried_object_id() );
			if ( $q_id > 0 ) {
				$pids[] = $q_id;
			}
		}

		if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if ( ! empty( $cart_item['product_id'] ) ) {
					$pids[] = intval( $cart_item['product_id'] );
				}
			}
		}

		if ( empty( $pids ) && function_exists( 'WC' ) && WC()->session ) {
			$sess_pid = intval( WC()->session->get( 'wcipc_sp_active_product_id', 0 ) );
			if ( $sess_pid > 0 ) {
				$pids[] = $sess_pid;
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $pids ) ) ) );
	}

	/**
	 * Fetch direct per-product custom fields stored in post meta `_wcipc_sp_custom_fields`.
	 */
	public static function get_product_own_custom_fields( $product_id ) {
		$product_id = intval( $product_id );
		if ( $product_id <= 0 ) {
			return array();
		}
		$raw = get_post_meta( $product_id, '_wcipc_sp_custom_fields', true );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return array();
		}
		$used_keys = array();
		return self::sanitize_custom_fields_list( $raw, 'wcipc_sp_cf_', $used_keys, 120 );
	}

	/**
	 * Collect applicable custom checkout fields (Size, Color & Custom Selections) for specific product IDs.
	 * Never applies fields globally unless a rule explicitly has scope === 'all'.
	 */
	public static function get_custom_fields_for_products( array $product_ids ) {
		$product_ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) );
		$sp          = self::get_settings();
		$rules       = isset( $sp['product_rules'] ) && is_array( $sp['product_rules'] ) ? $sp['product_rules'] : array();
		$collected   = array();
		$seen_keys   = array();

		// Pre-resolve product category IDs (including ancestors) once if any category rule exists.
		$product_cat_map = null;

		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) || empty( $rule['fields'] ) || ! is_array( $rule['fields'] ) ) {
				continue;
			}

			$scope   = isset( $rule['scope'] ) ? $rule['scope'] : 'specific_products';
			$matches = false;

			if ( 'all' === $scope ) {
				$matches = true;
			} elseif ( 'specific_products' === $scope && ! empty( $product_ids ) ) {
				$target_pids = isset( $rule['product_ids'] ) && is_array( $rule['product_ids'] ) ? array_map( 'intval', $rule['product_ids'] ) : array();
				$matches     = ! empty( array_intersect( $product_ids, $target_pids ) );
			} elseif ( 'categories' === $scope && ! empty( $product_ids ) ) {
				$target_cids = isset( $rule['category_ids'] ) && is_array( $rule['category_ids'] ) ? array_map( 'intval', $rule['category_ids'] ) : array();
				if ( ! empty( $target_cids ) ) {
					if ( null === $product_cat_map ) {
						$product_cat_map = array();
						foreach ( $product_ids as $pid ) {
							$term_ids = function_exists( 'wc_get_product_term_ids' ) ? wc_get_product_term_ids( $pid, 'product_cat' ) : array();
							foreach ( $term_ids as $tid ) {
								$product_cat_map[] = intval( $tid );
								foreach ( get_ancestors( intval( $tid ), 'product_cat' ) as $anc_id ) {
									$product_cat_map[] = intval( $anc_id );
								}
							}
						}
						$product_cat_map = array_values( array_unique( $product_cat_map ) );
					}
					$matches = ! empty( array_intersect( $product_cat_map, $target_cids ) );
				}
			}

			if ( ! $matches ) {
				continue;
			}

			foreach ( $rule['fields'] as $field ) {
				$fkey = isset( $field['key'] ) ? sanitize_key( $field['key'] ) : '';
				if ( '' === $fkey || isset( $seen_keys[ $fkey ] ) ) {
					continue;
				}
				$seen_keys[ $fkey ] = true;
				$collected[]        = $field;
			}
		}

		// Merge per-product Edit Product fields (`_wcipc_sp_custom_fields`) for matching products.
		foreach ( $product_ids as $pid ) {
			$own_fields = self::get_product_own_custom_fields( $pid );
			foreach ( $own_fields as $field ) {
				$fkey = isset( $field['key'] ) ? sanitize_key( $field['key'] ) : '';
				if ( '' === $fkey || isset( $seen_keys[ $fkey ] ) ) {
					continue;
				}
				$seen_keys[ $fkey ] = true;
				$collected[]        = $field;
			}
		}

		return $collected;
	}

	/**
	 * Reset in-memory settings cache after admin save.
	 */
	public static function reset_cache() {
		self::$settings_cache = null;
		self::$active_context = null;
	}

	/**
	 * Bind product state when the Single Product Direct Checkout form is rendered for a Catalog/Category direct order.
	 */
	public static function set_catalog_checkout_state( $product_id, $variation_id = 0, $qty = 1, $is_catalog = true ) {
		self::$current_product_id = max( 0, intval( $product_id ) );
		self::$current_var_id     = max( 0, intval( $variation_id ) );
		self::$current_qty        = max( 1, min( 99, intval( $qty ) ) );
		self::$is_catalog_direct  = (bool) $is_catalog;
		self::$active_context     = true;
	}

	/**
	 * Build an Offer-compatible Thank You config array so WCIPC_Thankyou renders FunnelCrafts's
	 * mobile-responsive Offer Funnel Thank You page for Single Product orders too.
	 */
	public static function get_thankyou_offer_config() {
		$sp = self::get_settings();
		return array(
			'id'                => 0,
			'name'              => __( 'Product Direct Checkout', 'funnelcrafts' ),
			'theme_color'       => sanitize_hex_color( $sp['accent_color'] ?? '#ea580c' ) ?: '#ea580c',
			'thankyou_enabled'  => ! empty( $sp['thankyou_enabled'] ),
			'thankyou_canvas'   => array_key_exists( 'thankyou_canvas', $sp ) ? ! empty( $sp['thankyou_canvas'] ) : true,
			'thankyou_page_id'  => max( 0, intval( $sp['thankyou_page_id'] ?? 0 ) ),
			'thankyou_title'    => (string) ( $sp['thankyou_title'] ?? '' ),
			'thankyou_subtitle' => (string) ( $sp['thankyou_subtitle'] ?? '' ),
			'thankyou_message'  => (string) ( $sp['thankyou_message'] ?? '' ),
			'thankyou_buttons'  => is_array( $sp['thankyou_buttons'] ?? null ) ? $sp['thankyou_buttons'] : array(),
			'checkout_form'     => self::build_customizer_settings(),
		);
	}

	/**
	 * Convert Single Product Direct Checkout settings into the exact WCIPC_Checkout_Customizer schema
	 * so rearrangeable billing fields, additional Size/Color custom fields, shipping labels, COD note,
	 * and Direct Order button styling work seamlessly with zero duplicated code.
	 */
	public static function build_customizer_settings() {
		$sp             = self::get_settings();
		$sp_billing     = $sp['billing_fields'];
		$base_billing   = WCIPC_Checkout_Customizer::get_default_billing_fields();
		$strict_billing = array();

		foreach ( $base_billing as $field_key => $def ) {
			$row             = $def;
			$row['enabled']  = false;
			$row['required'] = false;

			if ( isset( $sp_billing[ $field_key ] ) ) {
				$cfg                = $sp_billing[ $field_key ];
				$row['enabled']     = ! empty( $cfg['enabled'] );
				$row['required']    = ! empty( $cfg['enabled'] ) && ! empty( $cfg['required'] );
				$row['label']       = '' !== trim( (string) $cfg['label'] ) ? $cfg['label'] : $def['label'];
				$row['placeholder'] = (string) ( $cfg['placeholder'] ?? '' );
				$row['width']       = ( isset( $cfg['width'] ) && 'half' === $cfg['width'] ) ? 'half' : 'full';
				$row['priority']    = isset( $cfg['priority'] ) ? intval( $cfg['priority'] ) : intval( $def['priority'] );
			}

			$strict_billing[ $field_key ] = $row;
		}

		$active_pids   = self::get_active_product_ids();
		$custom_fields = self::get_custom_fields_for_products( $active_pids );

		return array(
			'enabled'                => true,
			'hide_additional_info'   => true,
			'hide_shipping_info'     => true,
			'simplify_order_review'  => ! empty( $sp['simplify_order_review'] ),
			'form_columns'           => ( isset( $sp['form_columns'] ) && '2' === strval( $sp['form_columns'] ) ) ? '2' : '1',
			'billing_fields'         => $strict_billing,
			'custom_fields'          => $custom_fields,
			'title_billing'          => (string) $sp['form_heading'],
			'title_your_order'       => '',
			'title_additional_info'  => '',
			'label_product'          => (string) $sp['label_product'],
			'label_subtotal'         => '',
			'label_shipping'         => (string) $sp['label_shipping'],
			'label_total'            => (string) $sp['label_total'],
			'cod_title'              => '',
			'cod_description'        => '',
			'show_cod_before_submit' => ! empty( $sp['show_cod_note'] ),
			'cod_before_submit_text' => (string) $sp['cod_note_text'],
			'button_text'            => (string) $sp['button_text'],
			'button_size'            => (string) $sp['button_size'],
			'button_full_width'      => ! empty( $sp['button_full_width'] ),
			'button_bg_color'        => (string) $sp['button_bg_color'],
			'button_hover_color'     => (string) $sp['button_hover_color'],
			'button_text_color'      => (string) $sp['button_text_color'],
			'button_border_radius'   => intval( $sp['button_border_radius'] ),
		);
	}

	/**
	 * Determine whether the current request (frontend product page, AJAX update_order_review, or checkout submit)
	 * is running in Single Product Direct Checkout mode.
	 */
	public static function is_active_context() {
		if ( null !== self::$active_context ) {
			return self::$active_context;
		}

		if ( self::$checking_context ) {
			return false;
		}
		self::$checking_context = true;

		// 0. Catalog & Category Page Direct Checkout shares our exact Single Product checkout form & Thank You page
		//    (works seamlessly even when single-product-page embedding is toggled OFF).
		if ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_context() ) {
			self::$checking_context = false;
			self::$active_context   = true;
			return true;
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			self::$checking_context = false;
			self::$active_context   = false;
			return false;
		}

		// 1. Checkout submission POST (?wc-ajax=checkout).
		if ( ! empty( $_POST['wcipc_sp_checkout'] ) ) {
			self::$checking_context = false;
			self::$active_context   = true;
			return true;
		}

		// 2. WooCommerce AJAX update_order_review (?wc-ajax=update_order_review).
		if ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
			if ( strpos( wp_unslash( $_POST['post_data'] ), 'wcipc_sp_checkout=1' ) !== false ) {
				self::$checking_context = false;
				self::$active_context   = true;
				return true;
			}
		}

		// 3. Frontend single WooCommerce product page (only if it does NOT already contain an Offer Funnel shortcode).
		if ( ! is_admin() && ! wp_doing_ajax() && did_action( 'wp' ) && function_exists( 'is_product' ) && is_product() ) {
			$post_id = get_queried_object_id();
			if ( $post_id > 0 ) {
				if ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::detect_page_offer_id( $post_id ) > 0 ) {
					self::$checking_context = false;
					self::$active_context   = false;
					return false;
				}

				$product = wc_get_product( $post_id );
				if ( $product && self::is_eligible_product( $product ) ) {
					self::$checking_context = false;
					self::$active_context   = true;
					return true;
				}
			}
		}

		self::$checking_context = false;
		if ( did_action( 'wp' ) || wp_doing_ajax() ) {
			self::$active_context = false;
		}
		return false;
	}

	/**
	 * Check whether a WC_Product can be directly checked out (in stock, purchasable, not external/grouped).
	 */
	private static function is_eligible_product( WC_Product $product ) {
		if ( $product->is_type( array( 'external', 'grouped' ) ) ) {
			return false;
		}
		if ( ! $product->is_in_stock() ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			return ! empty( $product->get_children() );
		}
		return $product->is_purchasable();
	}

	/**
	 * Find the best default variation ID for a variable product (default attributes -> first purchasable/in-stock child).
	 */
	private static function resolve_default_variation_id( WC_Product_Variable $product ) {
		$default_attrs = $product->get_default_attributes();
		if ( ! empty( $default_attrs ) ) {
			$match_attrs = array();
			foreach ( $default_attrs as $k => $v ) {
				$match_attrs[ 'attribute_' . sanitize_title( $k ) ] = $v;
			}
			$data_store = WC_Data_Store::load( 'product' );
			$matched_id = $data_store->find_matching_product_variation( $product, $match_attrs );
			if ( $matched_id > 0 ) {
				$var = wc_get_product( $matched_id );
				if ( $var && $var->is_purchasable() && $var->is_in_stock() ) {
					return intval( $matched_id );
				}
			}
		}

		foreach ( $product->get_children() as $child_id ) {
			$var = wc_get_product( $child_id );
			if ( $var && $var->is_purchasable() && $var->is_in_stock() ) {
				return intval( $child_id );
			}
		}

		$children = $product->get_children();
		return ! empty( $children ) ? intval( $children[0] ) : 0;
	}

	/**
	 * Tell WooCommerce that eligible product pages are active checkout pages so wc-checkout scripts load properly.
	 */
	public function filter_is_checkout_on_product_page( $is_checkout ) {
		if ( $is_checkout ) {
			return true;
		}
		if ( is_admin() || wp_doing_ajax() || ! did_action( 'wp' ) ) {
			return $is_checkout;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $is_checkout;
		}
		if ( ! $this->is_authorized() ) {
			return $is_checkout;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return $is_checkout;
		}
		if ( self::is_active_context() ) {
			return true;
		}
		return $is_checkout;
	}

	/**
	 * Early `wp` bootstrap on single product pages:
	 *  - Adds the current product (or default variation) into WC()->cart cleanly
	 *  - Clears any stale Offer Funnel session ID so confirmation uses Single Product Thank You config
	 *  - Attaches our checkout form render hook at the user's chosen placement
	 */
	public function bootstrap_product_page_checkout() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return;
		}

		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		if ( ! self::is_active_context() ) {
			return;
		}

		$post_id = get_queried_object_id();
		$product = wc_get_product( $post_id );
		if ( ! $product || ! self::is_eligible_product( $product ) ) {
			return;
		}

		$var_id = 0;
		if ( $product->is_type( 'variable' ) ) {
			$var_id = self::resolve_default_variation_id( $product );
		}

		self::$current_product_id = intval( $post_id );
		self::$current_var_id     = intval( $var_id );

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		if ( WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			if ( intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) ) > 0 ) {
				WC()->session->set( 'wcipc_current_offer_id', 0 );
			}
			WC()->session->set( 'wcipc_sp_active_product_id', self::$current_product_id );
		}

		$this->sync_single_product_cart( self::$current_product_id, self::$current_var_id, 1, true );

		$settings = self::get_settings();
		$hook     = ( 'after_summary' === ( $settings['placement'] ?? 'after_add_to_cart' ) )
			? 'woocommerce_after_single_product_summary'
			: 'woocommerce_after_add_to_cart_form';
		$priority = ( 'after_summary' === ( $settings['placement'] ?? 'after_add_to_cart' ) ) ? 5 : 20;

		add_action( $hook, array( $this, 'render_product_checkout_box' ), $priority );
	}

	/**
	 * Append the Direct Checkout form after blockified WooCommerce Add-to-Cart blocks if classic hooks did not run.
	 */
	public function filter_add_to_cart_with_options_block( $block_content, $block ) {
		if ( is_admin() || wp_doing_ajax() || self::$rendered_on_page || ! $this->is_authorized() || ! self::is_active_context() ) {
			return $block_content;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $block_content;
		}
		$settings = self::get_settings();
		if ( 'after_summary' === ( $settings['placement'] ?? 'after_add_to_cart' ) ) {
			return $block_content;
		}
		ob_start();
		$this->render_product_checkout_box();
		$checkout_markup = ob_get_clean();
		return $block_content . $checkout_markup;
	}

	/**
	 * For Block Themes using `after_summary` placement where `woocommerce_after_single_product_summary`
	 * does not fire, inject the full-width Direct Checkout form right before Product Details or Related Products.
	 */
	public function filter_after_summary_block( $block_content, $block ) {
		if ( is_admin() || wp_doing_ajax() || self::$rendered_on_page || ! $this->is_authorized() || ! self::is_active_context() ) {
			return $block_content;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $block_content;
		}
		$settings = self::get_settings();
		if ( 'after_summary' !== ( $settings['placement'] ?? 'after_add_to_cart' ) ) {
			return $block_content;
		}
		ob_start();
		$this->render_product_checkout_box();
		$checkout_markup = ob_get_clean();
		return $checkout_markup . $block_content;
	}

	/**
	 * Render the Direct Checkout form wrapper on the single product page.
	 */
	public function render_product_checkout_box() {
		if ( self::$rendered_on_page || ! $this->is_authorized() || ! self::is_active_context() ) {
			return;
		}

		self::$rendered_on_page = true;
		$settings               = self::get_settings();
		$accent                 = sanitize_hex_color( $settings['accent_color'] ?? '#ea580c' ) ?: '#ea580c';

		$col_cls     = ( isset( $settings['form_columns'] ) && '2' === strval( $settings['form_columns'] ) ) ? 'wcipc-layout-2col' : 'wcipc-layout-1col';
		$wrapper_cls = 'wcipc-sp-checkout-wrapper wcipc-custom-checkout-active wcipc-no-shipping ' . $col_cls;
		if ( ! empty( $settings['simplify_order_review'] ) ) {
			$wrapper_cls .= ' wcipc-simplified-order';
			remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_checkout_privacy_policy_text', 20 );
		}
		$hide_atc_attr = ! empty( $settings['hide_add_to_cart'] ) ? ' data-hide-atc="1"' : '';

		wp_enqueue_style( 'wcipc-frontend' );
		wp_enqueue_script( 'wc-checkout' );
		wp_enqueue_script( 'wcipc-frontend' );

		if ( did_action( 'wp_enqueue_scripts' ) && class_exists( 'WCIPC_Checkout_Customizer' ) && ! WCIPC_Checkout_Customizer::has_printed_style_for_offer( 0 ) ) {
			$cf_opts = WCIPC_Checkout_Customizer::get_settings();
			echo '<style id="wcipc-sp-btn-inline-css">' . WCIPC_Checkout_Customizer::build_button_inline_css( $cf_opts, $accent, 0 ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated sanitized CSS rules.
			WCIPC_Checkout_Customizer::mark_style_printed_for_offer( 0 );
		}

		echo '<div id="custom-direct-checkout-wrapper" class="' . esc_attr( $wrapper_cls ) . '" data-sp-checkout="1"' . $hide_atc_attr . ' style="--brand-color:' . esc_attr( $accent ) . ';">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute string.
		echo WC_Shortcodes::checkout( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core WooCommerce checkout shortcode HTML.
		echo '</div>';
	}

	/**
	 * Inject hidden tracking/sync fields and optional compact product & quantity bar inside the checkout form.
	 */
	public function render_hidden_fields_and_header() {
		if ( ! $this->is_authorized() || ! self::is_active_context() ) {
			return;
		}

		if ( self::$current_product_id <= 0 && ! self::$is_catalog_direct ) {
			return;
		}

		$settings = self::get_settings();
		$product  = null;
		if ( self::$current_product_id > 0 ) {
			$product = wc_get_product( self::$current_var_id > 0 ? self::$current_var_id : self::$current_product_id );
			if ( ! $product ) {
				$product = wc_get_product( self::$current_product_id );
			}
		}
		?>
		<div class="wcipc-sp-hidden-fields">
			<input type="hidden" name="wcipc_sp_checkout" value="1">
			<?php if ( self::$is_catalog_direct ) : ?>
				<input type="hidden" name="wcipc_cat_checkout" value="1">
			<?php endif; ?>
			<?php if ( self::$current_product_id > 0 ) : ?>
				<input type="hidden" name="wcipc_sp_product_id" id="wcipc_sp_product_id" value="<?php echo esc_attr( self::$current_product_id ); ?>">
				<input type="hidden" name="wcipc_sp_sig" value="<?php echo esc_attr( self::generate_sp_signature( self::$current_product_id ) ); ?>">
				<input type="hidden" name="wcipc_sp_variation_id" id="wcipc_sp_variation_id" value="<?php echo esc_attr( self::$current_var_id ); ?>">
				<input type="hidden" name="wcipc_sp_variation_attrs" id="wcipc_sp_variation_attrs" value="">
				<input type="hidden" name="wcipc_sp_qty" id="wcipc_sp_qty" value="<?php echo esc_attr( self::$current_qty ); ?>">
			<?php endif; ?>
		</div>
		<?php
		if ( $product && ! empty( $settings['show_product_bar'] ) ) :
			$img_id   = $product->get_image_id();
			$img_url  = $img_id ? wp_get_attachment_image_url( $img_id, 'thumbnail' ) : wc_placeholder_img_src( 'thumbnail' );
			$show_qty = ! empty( $settings['show_qty_control'] ) && ! $product->is_sold_individually();
			?>
			<div class="wcipc-sp-product-bar">
				<div class="wcipc-sp-product-left">
					<img src="<?php echo esc_url( $img_url ); ?>" alt="<?php echo esc_attr( $product->get_name() ); ?>" width="54" height="54" loading="eager" decoding="async" class="wcipc-sp-product-thumb" id="wcipc-sp-thumb">
					<div class="wcipc-sp-product-info">
						<div class="wcipc-sp-product-title" id="wcipc-sp-title"><?php echo esc_html( $product->get_name() ); ?></div>
						<div class="wcipc-sp-product-price" id="wcipc-sp-price"><?php echo wp_kses_post( $product->get_price_html() ); ?></div>
					</div>
				</div>

				<?php if ( $show_qty ) : ?>
					<div class="wcipc-sp-qty-stepper" aria-label="<?php esc_attr_e( 'Quantity', 'funnelcrafts' ); ?>">
						<button type="button" class="wcipc-sp-qty-btn wcipc-sp-qty-minus" aria-label="<?php esc_attr_e( 'Decrease quantity', 'funnelcrafts' ); ?>">&minus;</button>
						<input type="number" class="wcipc-sp-qty-display" value="<?php echo esc_attr( self::$current_qty ); ?>" min="1" max="99" inputmode="numeric" aria-label="<?php esc_attr_e( 'Quantity', 'funnelcrafts' ); ?>">
						<button type="button" class="wcipc-sp-qty-btn wcipc-sp-qty-plus" aria-label="<?php esc_attr_e( 'Increase quantity', 'funnelcrafts' ); ?>">+</button>
					</div>
				<?php endif; ?>
			</div>
			<?php
		endif;
	}

	/**
	 * Sign the authorized Single Product ID with the visitor's WooCommerce session (S1).
	 */
	public static function generate_sp_signature( $product_id ) {
		$cid = ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'get_customer_id' ) )
			? (string) WC()->session->get_customer_id()
			: ( is_user_logged_in() ? 'u_' . get_current_user_id() : 'guest' );
		return wp_hash( 'wcipc_sp_sig|' . intval( $product_id ) . '|' . $cid, 'nonce' );
	}

	/**
	 * Resolve and authorize the submitted Single Product ID against signed token or server-side session (S1).
	 */
	private function resolve_authorized_sp_product_id( $submitted_pid, $submitted_sig = '' ) {
		$submitted_pid = intval( $submitted_pid );
		$session_pid   = ( function_exists( 'WC' ) && WC()->session )
			? intval( WC()->session->get( 'wcipc_sp_active_product_id', 0 ) )
			: 0;

		if ( $submitted_pid > 0 && '' !== $submitted_sig && hash_equals( self::generate_sp_signature( $submitted_pid ), (string) $submitted_sig ) ) {
			return $submitted_pid;
		}
		if ( $session_pid > 0 ) {
			return $session_pid;
		}
		return 0;
	}

	/**
	 * Safely parse JSON-encoded variation attributes submitted by Single Product Direct Checkout.
	 *
	 * @param mixed $raw Raw posted JSON string.
	 * @return array<string,string>
	 */
	private static function parse_posted_variation_attrs( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) || strlen( $raw ) > 8192 ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$clean = array();
		foreach ( $decoded as $k => $v ) {
			if ( count( $clean ) >= 20 ) {
				break;
			}
			$key = sanitize_text_field( (string) $k );
			if ( 0 !== strpos( $key, 'attribute_' ) || ! is_scalar( $v ) ) {
				continue;
			}
			$val = sanitize_text_field( (string) $v );
			if ( '' !== $val ) {
				$clean[ $key ] = $val;
			}
		}
		return $clean;
	}

	/**
	 * Sync cart with current single product (validated parent, variation, stock, publish status & min/max qty — S1).
	 */
	public function sync_single_product_cart( $product_id, $variation_id = 0, $qty = 1, $recalculate = true, array $posted_attrs = array() ) {
		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		$product_id   = intval( $product_id );
		$variation_id = intval( $variation_id );

		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() || ! self::is_eligible_product( $product ) ) {
			return false;
		}

		$target_item = $product;
		$attributes  = array();

		if ( $product->is_type( 'variable' ) ) {
			if ( $variation_id <= 0 ) {
				$variation_id = self::resolve_default_variation_id( $product );
			}
			$var = $variation_id > 0 ? wc_get_product( $variation_id ) : false;
			// Strict parent ownership check (S1 / Audit 2 #2): reject any variation belonging to a different parent product!
			if (
				! $var ||
				! $var->is_type( 'variation' ) ||
				intval( $var->get_parent_id() ) !== $product_id ||
				'publish' !== $var->get_status() ||
				! $var->is_purchasable() ||
				! $var->is_in_stock()
			) {
				$variation_id = self::resolve_default_variation_id( $product );
				$var          = $variation_id > 0 ? wc_get_product( $variation_id ) : false;
				if ( ! $var || intval( $var->get_parent_id() ) !== $product_id || ! $var->is_purchasable() || ! $var->is_in_stock() ) {
					return false;
				}
			}
			$target_item = $var;
			$attributes  = $var->get_variation_attributes();

			// Fill wildcard ("Any...") variation attributes from validated customer selection.
			if ( ! empty( $posted_attrs ) && $product instanceof WC_Product_Variable ) {
				$parent_attrs = $product->get_variation_attributes();
				$allowed_map  = array();
				foreach ( $parent_attrs as $p_attr_name => $p_options ) {
					$prefixed_key = 'attribute_' . sanitize_title( $p_attr_name );
					if ( is_array( $p_options ) ) {
						$allowed_map[ $prefixed_key ] = $p_options;
					}
				}
				foreach ( $attributes as $attr_key => $cur_val ) {
					if ( '' !== (string) $cur_val ) {
						continue;
					}
					$lookup_key = isset( $posted_attrs[ $attr_key ] ) ? $attr_key : '';
					if ( '' === $lookup_key ) {
						continue;
					}
					$candidate = trim( (string) $posted_attrs[ $lookup_key ] );
					if ( '' === $candidate || empty( $allowed_map[ $attr_key ] ) ) {
						continue;
					}
					foreach ( $allowed_map[ $attr_key ] as $allowed_opt ) {
						if ( (string) $allowed_opt === $candidate || sanitize_title( (string) $allowed_opt ) === $candidate ) {
							$attributes[ $attr_key ] = $candidate;
							break;
						}
					}
				}
			}
		} else {
			$variation_id = 0;
		}

		// Clamp quantity strictly to WooCommerce sold_individually & min/max purchase/stock limits.
		if ( $target_item->is_sold_individually() || $product->is_sold_individually() ) {
			$qty = 1;
		} else {
			$min_qty = max( 1, intval( $target_item->get_min_purchase_quantity() ) );
			$max_qty = intval( $target_item->get_max_purchase_quantity() );
			if ( $max_qty <= 0 ) {
				$max_qty = 99;
			}
			$qty = max( $min_qty, min( $max_qty, intval( $qty ) ) );
		}

		$cart_contents = WC()->cart->get_cart();
		if ( 1 === count( $cart_contents ) ) {
			$item = reset( $cart_contents );
			$expected_attrs = $attributes;
			$current_attrs  = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array();
			ksort( $expected_attrs );
			ksort( $current_attrs );
			if (
				intval( $item['product_id'] ) === $product_id &&
				intval( $item['variation_id'] ) === $variation_id &&
				intval( $item['quantity'] ) === $qty &&
				$expected_attrs === $current_attrs
			) {
				return true;
			}
		}

		if ( WC()->customer && WC()->countries ) {
			$base_country = WC()->countries->get_base_country();
			if ( '' === (string) WC()->customer->get_billing_country() && '' !== $base_country ) {
				WC()->customer->set_billing_country( $base_country );
			}
			if ( '' === (string) WC()->customer->get_shipping_country() && '' !== $base_country ) {
				WC()->customer->set_shipping_country( $base_country );
			}
			if ( ! WC()->customer->has_calculated_shipping() ) {
				WC()->customer->set_calculated_shipping( true );
			}
		}

		WC()->cart->empty_cart( false );

		$suppressed = remove_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20 );
		WC()->cart->add_to_cart( $product_id, $qty, $variation_id, $attributes );
		if ( $suppressed ) {
			add_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20, 0 );
		}

		if ( $recalculate ) {
			WC()->cart->calculate_totals();
		}

		return true;
	}

	/**
	 * Handle variation/quantity updates inside native WooCommerce ?wc-ajax=update_order_review (authorized — S1).
	 */
	public function handle_order_review_sync( $post_data ) {
		if ( ! $this->is_authorized() || ! is_string( $post_data ) || strpos( $post_data, 'wcipc_sp_checkout=1' ) === false ) {
			return;
		}

		$posted = array();
		parse_str( $post_data, $posted );

		$raw_pid = isset( $posted['wcipc_sp_product_id'] ) ? intval( $posted['wcipc_sp_product_id'] ) : 0;
		if ( $raw_pid <= 0 ) {
			return;
		}
		$raw_sig = isset( $posted['wcipc_sp_sig'] ) ? sanitize_text_field( (string) $posted['wcipc_sp_sig'] ) : '';
		$pid     = $this->resolve_authorized_sp_product_id( $raw_pid, $raw_sig );
		$vid     = isset( $posted['wcipc_sp_variation_id'] ) ? intval( $posted['wcipc_sp_variation_id'] ) : 0;
		$qty     = isset( $posted['wcipc_sp_qty'] ) ? max( 1, intval( $posted['wcipc_sp_qty'] ) ) : 1;
		$attrs   = self::parse_posted_variation_attrs( $posted['wcipc_sp_variation_attrs'] ?? '' );

		if ( $pid > 0 ) {
			self::$current_product_id = $pid;
			self::$current_var_id     = $vid;
			self::$current_qty        = $qty;
			$this->sync_single_product_cart( $pid, $vid, $qty, false, $attrs );
		}
	}

	/**
	 * Safeguard cart sync right before order creation on checkout submission (authorized — S1).
	 */
	public function sync_cart_before_checkout_process() {
		if ( ! $this->is_authorized() || empty( $_POST['wcipc_sp_checkout'] ) ) {
			return;
		}

		$raw_pid = isset( $_POST['wcipc_sp_product_id'] ) ? intval( wp_unslash( $_POST['wcipc_sp_product_id'] ) ) : 0;
		if ( $raw_pid <= 0 ) {
			return;
		}
		$raw_sig = isset( $_POST['wcipc_sp_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_sp_sig'] ) ) : '';
		$pid     = $this->resolve_authorized_sp_product_id( $raw_pid, $raw_sig );
		$vid     = isset( $_POST['wcipc_sp_variation_id'] ) ? intval( wp_unslash( $_POST['wcipc_sp_variation_id'] ) ) : 0;
		$qty     = isset( $_POST['wcipc_sp_qty'] ) ? max( 1, intval( wp_unslash( $_POST['wcipc_sp_qty'] ) ) ) : 1;
		$attrs   = isset( $_POST['wcipc_sp_variation_attrs'] ) ? self::parse_posted_variation_attrs( wp_unslash( $_POST['wcipc_sp_variation_attrs'] ) ) : array();

		if ( $pid > 0 ) {
			self::$current_product_id = $pid;
			self::$current_var_id     = $vid;
			self::$current_qty        = $qty;
			$this->sync_single_product_cart( $pid, $vid, $qty, false, $attrs );
		}
	}

	/**
	 * Determine whether Independent Blank Canvas Mode is active for the current single product page.
	 */
	public static function is_canvas_mode_active() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['landing_canvas'] ) ) {
			return false;
		}
		return self::is_active_context();
	}

	/**
	 * Whether the Single Product Direct Checkout box has already rendered on this request.
	 */
	public static function has_rendered_on_page() {
		return self::$rendered_on_page;
	}

	/**
	 * Fallback renderer used when a theme or block template omits `woocommerce_after_add_to_cart_form`.
	 */
	public static function render_checkout_box_fallback() {
		if ( self::$rendered_on_page || null === self::$instance ) {
			return;
		}
		self::$instance->render_product_checkout_box();
	}

	/**
	 * Determine whether Hide Default "Add to Cart" Button is active on the current single product page.
	 */
	public static function is_hide_add_to_cart_active() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['hide_add_to_cart'] ) ) {
			return false;
		}
		return self::is_active_context();
	}

	/**
	 * Output high-specificity inline CSS and head-only custom scripts in <head>
	 * for Single Product Direct Checkout (Add-to-Cart hiding, Blank Canvas gallery visibility, and Header CSS/Scripts).
	 */
	public function print_hide_add_to_cart_css() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() || ! function_exists( 'is_product' ) || ! is_product() || ! self::is_active_context() ) {
			return;
		}

		if ( self::is_hide_add_to_cart_active() ) :
			?>
		<style id="wcipc-sp-hide-atc-css">
			html body .single_add_to_cart_button:not(#place_order),
			html body button.single_add_to_cart_button:not(#place_order),
			html body a.single_add_to_cart_button:not(#place_order),
			html body input.single_add_to_cart_button:not(#place_order),
			html body button[name="add-to-cart"]:not(#place_order):not(.related *):not(.upsells *):not(.cross-sells *):not(ul.products *),
			html body input[name="add-to-cart"]:not(#place_order):not(.related *):not(.upsells *):not(.cross-sells *):not(ul.products *),
			html body .summary .add_to_cart_button:not(#place_order):not(.related *):not(.upsells *):not(.cross-sells *):not(ul.products *),
			html body .entry-summary .add_to_cart_button:not(#place_order):not(.related *):not(.upsells *):not(.cross-sells *):not(ul.products *),
			html body form.variations_form .woocommerce-variation-add-to-cart,
			html body form.variations_form .variations_button,
			html body form.variations_form .single_variation_wrap button[type="submit"]:not(#place_order),
			html body form.variations_form .single_variation_wrap input[type="submit"],
			html body form.variations_form .quantity,
			html body form.cart:not(.variations_form):not(.woocommerce-checkout) .quantity,
			html body form.cart:not(.variations_form):not(.woocommerce-checkout) button[type="submit"]:not(#place_order),
			html body form.cart:not(.variations_form):not(.woocommerce-checkout) input[type="submit"],
			html body .elementor-widget-woocommerce-product-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout),
			html body .elementor-widget-woocommerce-product-add-to-cart form.cart .quantity,
			html body .elementor-widget-woocommerce-product-add-to-cart form.cart button[type="submit"]:not(#place_order),
			html body .elementor-widget-woocommerce-product-add-to-cart .add_to_cart_button:not(#place_order),
			html body .elementor-jet-single-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout),
			html body .elementor-jet-single-add-to-cart form.cart .quantity,
			html body .elementor-jet-single-add-to-cart form.cart button[type="submit"]:not(#place_order),
			html body .wp-block-add-to-cart-form form.cart:not(.variations_form):not(.woocommerce-checkout),
			html body .wp-block-add-to-cart-form form.cart .quantity,
			html body .wp-block-add-to-cart-form form.cart button[type="submit"]:not(#place_order),
			html body .wp-block-add-to-cart-form .add_to_cart_button:not(#place_order),
			html body .wp-block-woocommerce-add-to-cart-with-options .wc-block-components-product-button,
			html body .wp-block-woocommerce-add-to-cart-with-options .wc-block-add-to-cart-with-options__quantity-selector,
			html body .wp-block-woocommerce-add-to-cart-with-options .wc-block-add-to-cart-with-options__add-to-cart-button,
			html body .wp-block-woocommerce-add-to-cart-with-options form.cart .quantity,
			html body .wp-block-woocommerce-add-to-cart-with-options form.cart button[type="submit"]:not(#place_order),
			html body .et_pb_wc_add_to_cart form.cart:not(.variations_form):not(.woocommerce-checkout),
			html body .et_pb_wc_add_to_cart form.cart .quantity,
			html body .et_pb_wc_add_to_cart form.cart button[type="submit"]:not(#place_order),
			html body .brxe-woocommerce-product-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout),
			html body .brxe-woocommerce-product-add-to-cart form.cart .quantity,
			html body .brxe-woocommerce-product-add-to-cart form.cart button[type="submit"]:not(#place_order),
			html body form.cart .ct-cart-actions,
			html body .ast-sticky-add-to-cart,
			html body .astra-sticky-add-to-cart,
			html body .wd-sticky-btn,
			html body .woodmart-sticky-btn,
			html body .wd-sticky-add-to-cart,
			html body .ct-floating-bar,
			html body .storefront-sticky-add-to-cart,
			html body .owp-floating-bar,
			html body .sticky-add-to-cart,
			html body .kadence-sticky-add-to-cart,
			html body .k-sticky-add-to-cart,
			html body .flatsome-sticky-add-to-cart,
			html body .flatsome-sticky-atc {
				display: none !important;
				visibility: hidden !important;
				opacity: 0 !important;
				pointer-events: none !important;
			}
			html body form.cart:not(.variations_form):not(.woocommerce-checkout):not(.related *):not(.upsells *):not(.cross-sells *):not(ul.products *):not(:has(#custom-direct-checkout-wrapper)) {
				display: none !important;
				visibility: hidden !important;
				opacity: 0 !important;
				pointer-events: none !important;
			}
			html body #custom-direct-checkout-wrapper,
			html body #custom-direct-checkout-wrapper #payment,
			html body #custom-direct-checkout-wrapper #payment .form-row.place-order,
			html body #custom-direct-checkout-wrapper button#place_order,
			html body #custom-direct-checkout-wrapper #place_order {
				visibility: visible !important;
				opacity: 1 !important;
				pointer-events: auto !important;
			}
		</style>
			<?php
		endif;

		if ( self::is_canvas_mode_active() ) :
			?>
		<style id="wcipc-sp-canvas-css">
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery .woocommerce-product-gallery__wrapper,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery .woocommerce-product-gallery__image,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-product-image-gallery,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-product-gallery {
				opacity: 1 !important;
				visibility: visible !important;
			}
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery img:not(.zoomImg),
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-product-image-gallery img:not(.zoomImg),
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-product-gallery img:not(.zoomImg) {
				opacity: 1 !important;
				visibility: visible !important;
			}
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery__image {
				position: relative;
				overflow: hidden;
			}
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-product-gallery img.zoomImg,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-product-image-gallery img.zoomImg {
				max-width: none !important;
				max-height: none !important;
				pointer-events: none;
			}
			body.wcipc-canvas-page.wcipc-sp-canvas-page .woocommerce-breadcrumb,
			body.wcipc-canvas-page.wcipc-sp-canvas-page .wp-block-woocommerce-breadcrumbs,
			body.wcipc-canvas-page.wcipc-sp-canvas-page aside.widget-area,
			body.wcipc-canvas-page.wcipc-sp-canvas-page #secondary {
				display: none !important;
			}
		</style>
			<?php
		endif;
	}

	/**
	 * Determine whether the SwiftSlide Product Gallery Media Slider should replace the gallery for a given product.
	 *
	 * @param WC_Product|null $product Product object.
	 * @return bool
	 */
	private function is_gallery_slider_active_for_product( $product ) {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return false;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['slide_gallery_images'] ) ) {
			return false;
		}
		$queried_id = intval( get_queried_object_id() );
		if ( $queried_id > 0 && class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::detect_page_offer_id( $queried_id ) > 0 ) {
			return false;
		}
		if ( ! ( $product instanceof WC_Product ) ) {
			$product = ( $queried_id > 0 && function_exists( 'wc_get_product' ) ) ? wc_get_product( $queried_id ) : null;
		}
		if ( ! ( $product instanceof WC_Product ) ) {
			return false;
		}
		if ( $queried_id > 0 && intval( $product->get_id() ) !== $queried_id ) {
			return false;
		}
		$gallery_ids = array_values( array_filter( array_map( 'absint', (array) $product->get_gallery_image_ids() ) ) );
		return ! empty( $gallery_ids );
	}

	/**
	 * Override WooCommerce `single-product/product-image.php` with SwiftSlide Product Media Slider
	 * when "Slide Product Gallery Images" is ON and the product contains Gallery Images.
	 */
	public function filter_single_product_image_template( $located, $template_name, $args = array(), $template_path = '', $default_path = '' ) {
		if ( 'single-product/product-image.php' !== $template_name ) {
			return $located;
		}

		$prod = null;
		if ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) {
			$prod = $GLOBALS['product'];
		} elseif ( function_exists( 'wc_get_product' ) ) {
			$prod = wc_get_product( get_queried_object_id() );
		}

		if ( ! $this->is_gallery_slider_active_for_product( $prod ) ) {
			return $located;
		}

		$custom_tpl = FUNNELCRAFTS_PATH . 'templates/single-product-gallery-slider.php';
		if ( is_readable( $custom_tpl ) ) {
			return $custom_tpl;
		}
		return $located;
	}

	/**
	 * Support Block Themes (FSE) `woocommerce/product-gallery` and `woocommerce/product-image-gallery` blocks.
	 */
	public function filter_product_gallery_block( $block_content, $block ) {
		if ( false !== strpos( (string) $block_content, 'wcipc-swiftslide-product-gallery' ) ) {
			return $block_content;
		}

		$prod = null;
		if ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) {
			$prod = $GLOBALS['product'];
		} elseif ( function_exists( 'wc_get_product' ) ) {
			$prod = wc_get_product( get_queried_object_id() );
		}

		if ( ! ( $prod instanceof WC_Product ) || ! $this->is_gallery_slider_active_for_product( $prod ) || ! class_exists( 'SwiftSlide_Shortcode' ) ) {
			return $block_content;
		}

		$slider_html = SwiftSlide_Shortcode::render_product_media_slider(
			$prod,
			self::get_settings(),
			array(
				'context'               => 'single',
				'include_attachment_id' => true,
			)
		);
		if ( '' === $slider_html ) {
			return $block_content;
		}

		$block_name = ( is_array( $block ) && ! empty( $block['blockName'] ) ) ? (string) $block['blockName'] : '';
		$wrap_cls   = ( 'woocommerce/product-image-gallery' === $block_name )
			? 'wp-block-woocommerce-product-image-gallery woocommerce-product-gallery wcipc-swiftslide-product-gallery'
			: 'wp-block-woocommerce-product-gallery woocommerce-product-gallery wcipc-swiftslide-product-gallery';

		return '<div class="' . esc_attr( $wrap_cls ) . '" data-product-id="' . esc_attr( $prod->get_id() ) . '">' . $slider_html . '</div>';
	}

	/**
	 * Ensure WooCommerce zoom & lightbox theme support is declared on single product pages
	 * (including FSE Block themes & Blank Canvas mode) whenever gallery zoom is enabled.
	 */
	public function ensure_gallery_zoom_theme_support() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$settings = self::get_settings();
		if ( empty( $settings['gallery_zoom'] ) || $this->is_gallery_slider_active_for_product( null ) ) {
			return;
		}
		if ( ! current_theme_supports( 'wc-product-gallery-zoom' ) ) {
			add_theme_support( 'wc-product-gallery-zoom' );
		}
		if ( ! current_theme_supports( 'wc-product-gallery-lightbox' ) ) {
			add_theme_support( 'wc-product-gallery-lightbox' );
		}
	}

	/**
	 * Add body classes on active Single Product Direct Checkout pages.
	 */
	public function add_body_classes( $classes ) {
		if ( ! $this->is_authorized() ) {
			return $classes;
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			$settings = self::get_settings();
			if ( $this->is_gallery_slider_active_for_product( null ) ) {
				$classes[] = 'wcipc-sp-gallery-slider';
			}
			if ( ! empty( $settings['gallery_zoom'] ) ) {
				$classes[] = 'wcipc-sp-zoom-enabled';
			}
			if ( self::is_active_context() ) {
				$classes[] = 'wcipc-sp-checkout-page';
				if ( ! empty( $settings['hide_add_to_cart'] ) ) {
					$classes[] = 'wcipc-sp-hide-atc';
				}
				if ( ! empty( $settings['landing_canvas'] ) ) {
					$classes[] = 'wcipc-sp-canvas-page';
				}
			}
		} elseif ( self::is_active_context() && class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_page() ) {
			$classes[] = 'wcipc-sp-checkout-page';
			$classes[] = 'wcipc-catalog-direct-checkout';
		}
		return $classes;
	}

	/**
	 * Enqueue frontend CSS/JS & dynamic button/accent styling on active single product & catalog direct checkout pages.
	 */
	public function enqueue_assets() {
		if ( ! $this->is_authorized() ) {
			return;
		}
		$sp_settings       = self::get_settings();
		$zoom_enabled      = ! empty( $sp_settings['gallery_zoom'] );
		$is_sp_pg          = ( function_exists( 'is_product' ) && is_product() );
		$is_gallery_active = $is_sp_pg && $this->is_gallery_slider_active_for_product( null );
		$is_active_ctx     = self::is_active_context();

		if ( $is_sp_pg && ( $is_gallery_active || $zoom_enabled ) ) {
			if ( class_exists( 'SwiftSlide_Shortcode' ) ) {
				SwiftSlide_Shortcode::ensure_assets_registered();
			}
			wp_enqueue_style( 'swiftslide-frontend' );
			wp_enqueue_script( 'swiftslide-frontend' );
			if ( $zoom_enabled && ! $is_gallery_active ) {
				foreach ( array( 'photoswipe', 'photoswipe-default-skin' ) as $ps_style ) {
					if ( wp_style_is( $ps_style, 'registered' ) ) {
						wp_enqueue_style( $ps_style );
					}
				}
				foreach ( array( 'zoom', 'photoswipe-ui-default', 'wc-single-product' ) as $zoom_script ) {
					if ( wp_script_is( $zoom_script, 'registered' ) ) {
						wp_enqueue_script( $zoom_script );
					}
				}
			}
		}

		if ( ! $is_active_ctx ) {
			return;
		}

		$is_cat_pg = ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_page() );
		if ( ! $is_sp_pg && ! $is_cat_pg ) {
			return;
		}

		wp_enqueue_style( 'wcipc-frontend' );
		wp_enqueue_script( 'wc-checkout' );
		wp_enqueue_script( 'wcipc-frontend' );
		wp_dequeue_script( 'wc-cart-fragments' );

		if ( $is_sp_pg && self::is_canvas_mode_active() ) {
			$style_handles = array( 'woocommerce-general', 'woocommerce-layout' );
			if ( ! $is_gallery_active ) {
				$style_handles[] = 'photoswipe';
				$style_handles[] = 'photoswipe-default-skin';
			}
			foreach ( $style_handles as $style_handle ) {
				if ( wp_style_is( $style_handle, 'registered' ) ) {
					wp_enqueue_style( $style_handle );
				}
			}
			$script_handles = array( 'wc-single-product' );
			if ( ! $is_gallery_active ) {
				array_unshift( $script_handles, 'zoom', 'flexslider', 'photoswipe-ui-default' );
			}
			foreach ( $script_handles as $script_handle ) {
				if ( wp_script_is( $script_handle, 'registered' ) ) {
					wp_enqueue_script( $script_handle );
				}
			}
		}
	}

	/**
	 * Provide lightweight Meta Pixel payload for single product direct checkout pages.
	 */
	public static function get_pixel_payload() {
		if ( ! self::is_active_context() || self::$current_product_id <= 0 ) {
			return null;
		}

		$target_id = self::$current_var_id > 0 ? self::$current_var_id : self::$current_product_id;
		$product   = wc_get_product( $target_id );
		if ( ! $product ) {
			return null;
		}

		$price = floatval( wc_get_price_to_display( $product ) );
		if ( $price <= 0 ) {
			$price = floatval( $product->get_price() );
		}

		$currency  = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$cart_tot  = ( function_exists( 'WC' ) && WC()->cart ) ? round( floatval( WC()->cart->get_total( 'edit' ) ), 2 ) : round( $price, 2 );
		$req_token = substr( md5( wp_generate_uuid4() ), 0, 12 );

		$products_map = array(
			strval( $target_id ) => array(
				'id'    => strval( $target_id ),
				'sku'   => (string) $product->get_sku(),
				'name'  => wp_strip_all_tags( $product->get_name() ),
				'price' => round( $price, 2 ),
			),
		);

		return array(
			'mode'             => 'offer',
			'funnelType'       => 'single_product',
			'offerId'          => 0,
			'dedicatedPixelId' => '',
			'capiEnabled'      => false,
			'currency'         => $currency,
			'defaultProductId' => strval( $target_id ),
			'defaultQuantity'  => max( 1, intval( self::$current_qty ) ),
			'cartTotal'        => $cart_tot,
			'products'         => $products_map,
			'upsellProducts'   => array(),
			'eventIds'         => array(
				'viewContent'      => 'wcipc_vc_' . $target_id . '_' . $req_token,
				'addToCart'        => 'wcipc_atc_' . $target_id . '_' . $req_token,
				'initiateCheckout' => 'wcipc_ic_' . $target_id . '_' . $req_token,
				'addPaymentInfo'   => 'wcipc_api_' . $target_id . '_' . $req_token,
			),
			'integrations'     => array(
				'pys'   => defined( 'PYS_VERSION' ) || defined( 'PYS_FREE_VERSION' ) || class_exists( 'PixelYourSite\\PYS' ),
				'fb4wc' => class_exists( 'WC_Facebookcommerce' ),
			),
		);
	}

	/**
	 * One-click create a dedicated Elementor / WordPress Thank You page for Single Product Direct Checkout.
	 */
	public function handle_create_thankyou_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_create_sp_ty_page' );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$has_elementor = defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );
		$page_id       = wp_insert_post(
			array(
				'post_title'   => __( 'Order Confirmed — Thank You', 'funnelcrafts' ),
				'post_content' => '[wcipc_thankyou]',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			wp_die( esc_html__( 'Could not create Thank You page.', 'funnelcrafts' ) );
		}

		if ( $has_elementor ) {
			$el_data = array(
				array(
					'id'       => substr( md5( 'sp_ty_sec_' . $page_id . time() ), 0, 7 ),
					'elType'   => 'section',
					'settings' => array(
						'content_width' => array( 'unit' => 'px', 'size' => 860 ),
					),
					'elements' => array(
						array(
							'id'       => substr( md5( 'sp_ty_col_' . $page_id . time() ), 0, 7 ),
							'elType'   => 'column',
							'settings' => array( '_column_size' => 100 ),
							'elements' => array(
								array(
									'id'         => substr( md5( 'sp_ty_wid_' . $page_id . time() ), 0, 7 ),
									'elType'     => 'widget',
									'widgetType' => 'wcipc_thankyou_widget',
									'settings'   => array(
										'offer_id'      => '0',
										'show_header'   => 'yes',
										'show_message'  => 'yes',
										'show_summary'  => 'yes',
										'show_customer' => 'yes',
										'show_buttons'  => 'yes',
									),
									'elements'   => array(),
								),
							),
						),
					),
				),
			);

			update_post_meta( $page_id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $page_id, '_elementor_template_type', 'wp-page' );
			update_post_meta( $page_id, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
			update_post_meta( $page_id, '_elementor_data', wp_slash( wp_json_encode( $el_data ) ) );
		}

		update_post_meta( $page_id, '_wcipc_is_funnel_page', '1' );
		$settings                     = self::get_settings();
		$settings['thankyou_enabled'] = true;
		$settings['thankyou_page_id'] = intval( $page_id );
		update_option( self::OPTION_KEY, $settings, false );
		self::reset_cache();
		if ( class_exists( 'WCIPC_Offers' ) ) {
			WCIPC_Offers::flush_nav_exclude_cache();
		}

		$redirect_url = $has_elementor
			? admin_url( 'post.php?post=' . intval( $page_id ) . '&action=elementor' )
			: admin_url( 'post.php?post=' . intval( $page_id ) . '&action=edit' );

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Save Single Product Direct Checkout settings (rearrangeable billing fields, custom Size/Color fields,
	 * Direct Order button, and FunnelCrafts Offer Funnel Thank You Page).
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_save_sp_settings_nonce' );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted        = wp_unslash( $_POST );
		$allowed_sizes = array( 'small', 'medium', 'large', 'xlarge' );
		$btn_size      = isset( $posted['wcipc_sp_btn_size'] ) && in_array( $posted['wcipc_sp_btn_size'], $allowed_sizes, true )
			? sanitize_text_field( $posted['wcipc_sp_btn_size'] )
			: 'large';

		$placement = ( isset( $posted['wcipc_sp_placement'] ) && 'after_summary' === $posted['wcipc_sp_placement'] )
			? 'after_summary'
			: 'after_add_to_cart';

		// 1. Sanitize all 11 rearrangeable WooCommerce billing fields (matching Funnel Offers).
		$default_billing = self::get_default_billing_fields();
		$posted_billing  = isset( $posted['wcipc_sp_billing'] ) && is_array( $posted['wcipc_sp_billing'] ) ? $posted['wcipc_sp_billing'] : array();
		$clean_billing   = array();

		foreach ( $default_billing as $field_key => $def ) {
			$row                         = isset( $posted_billing[ $field_key ] ) && is_array( $posted_billing[ $field_key ] ) ? $posted_billing[ $field_key ] : array();
			$clean_billing[ $field_key ] = array(
				'title'       => $def['title'],
				'enabled'     => ! empty( $row['enabled'] ),
				'required'    => ! empty( $row['required'] ),
				'label'       => isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : $def['label'],
				'placeholder' => isset( $row['placeholder'] ) ? sanitize_text_field( $row['placeholder'] ) : $def['placeholder'],
				'width'       => ( isset( $row['width'] ) && 'half' === $row['width'] ) ? 'half' : 'full',
				'priority'    => isset( $row['priority'] ) && '' !== $row['priority'] ? intval( $row['priority'] ) : intval( $def['priority'] ),
			);
		}

		// 2. Sanitize product-specific custom checkout field rules (Size, Color & Custom Selections).
		$clean_custom = array();
		$clean_rules  = array();
		if ( ! empty( $posted['wcipc_sp_rules_submitted'] ) || isset( $posted['wcipc_sp_product_rules'] ) ) {
			$clean_rules = self::sanitize_product_rules( $posted['wcipc_sp_product_rules'] ?? array() );
		} else {
			$existing_sp = self::get_settings();
			$clean_rules = isset( $existing_sp['product_rules'] ) && is_array( $existing_sp['product_rules'] )
				? $existing_sp['product_rules']
				: array();
		}

		$form_columns = ( isset( $posted['wcipc_sp_form_columns'] ) && '2' === strval( $posted['wcipc_sp_form_columns'] ) ) ? '2' : '1';

		// 3. Sanitize Thank You Page action buttons.
		$clean_buttons = array();
		if ( ! empty( $posted['wcipc_sp_ty_buttons'] ) && is_array( $posted['wcipc_sp_ty_buttons'] ) ) {
			foreach ( $posted['wcipc_sp_ty_buttons'] as $btn ) {
				$label = isset( $btn['label'] ) ? sanitize_text_field( trim( (string) $btn['label'] ) ) : '';
				$url   = isset( $btn['url'] ) ? trim( (string) $btn['url'] ) : '';
				if ( '' === $label || '' === $url ) {
					continue;
				}
				$clean_url = esc_url_raw( str_replace( array( '{order_number}', '{order_total}', '{customer_name}', '{phone}' ), array( '__ON__', '__OT__', '__CN__', '__PH__' ), $url ) );
				$clean_url = str_replace( array( '__ON__', '__OT__', '__CN__', '__PH__' ), array( '{order_number}', '{order_total}', '{customer_name}', '{phone}' ), $clean_url );
				if ( '' === $clean_url ) {
					continue;
				}
				$clean_buttons[] = array(
					'label'      => $label,
					'url'        => $clean_url,
					'bg_color'   => ! empty( $btn['bg_color'] ) ? ( sanitize_hex_color( $btn['bg_color'] ) ?: '#ea580c' ) : '#ea580c',
					'text_color' => ! empty( $btn['text_color'] ) ? ( sanitize_hex_color( $btn['text_color'] ) ?: '#ffffff' ) : '#ffffff',
					'style'      => ( isset( $btn['style'] ) && 'outline' === $btn['style'] ) ? 'outline' : 'solid',
					'new_tab'    => ! empty( $btn['new_tab'] ),
				);
			}
		}

		$clean = array(
			'enabled'              => ! empty( $posted['wcipc_sp_enabled'] ),
			'placement'            => $placement,
			'hide_add_to_cart'     => ! empty( $posted['wcipc_sp_hide_atc'] ),
			'landing_canvas'       => ! empty( $posted['wcipc_sp_landing_canvas'] ),
			'form_columns'         => $form_columns,
			'show_product_bar'     => ! empty( $posted['wcipc_sp_show_product_bar'] ),
			'show_qty_control'     => ! empty( $posted['wcipc_sp_show_qty'] ),
			'simplify_order_review' => ! empty( $posted['wcipc_sp_simplify_order'] ),
			'form_heading'         => isset( $posted['wcipc_sp_form_heading'] ) ? sanitize_text_field( $posted['wcipc_sp_form_heading'] ) : '',
			'billing_fields'       => $clean_billing,
			'custom_fields'        => $clean_custom,
			'product_rules'        => $clean_rules,
			'label_shipping'       => isset( $posted['wcipc_sp_label_shipping'] ) ? sanitize_text_field( $posted['wcipc_sp_label_shipping'] ) : '',
			'label_product'        => isset( $posted['wcipc_sp_label_product'] ) ? sanitize_text_field( $posted['wcipc_sp_label_product'] ) : '',
			'label_total'          => isset( $posted['wcipc_sp_label_total'] ) ? sanitize_text_field( $posted['wcipc_sp_label_total'] ) : '',
			'show_cod_note'        => ! empty( $posted['wcipc_sp_show_cod'] ),
			'cod_note_text'        => isset( $posted['wcipc_sp_cod_text'] ) ? sanitize_text_field( $posted['wcipc_sp_cod_text'] ) : '',
			'accent_color'         => isset( $posted['wcipc_sp_accent_color'] ) ? ( sanitize_hex_color( $posted['wcipc_sp_accent_color'] ) ?: '#ea580c' ) : '#ea580c',
			'button_text'          => isset( $posted['wcipc_sp_btn_text'] ) ? sanitize_text_field( $posted['wcipc_sp_btn_text'] ) : '',
			'button_size'          => $btn_size,
			'button_full_width'    => ! empty( $posted['wcipc_sp_btn_full_width'] ),
			'button_bg_color'      => isset( $posted['wcipc_sp_btn_bg_color'] ) ? ( sanitize_hex_color( $posted['wcipc_sp_btn_bg_color'] ) ?: '#ea580c' ) : '#ea580c',
			'button_hover_color'   => isset( $posted['wcipc_sp_btn_hover_color'] ) ? ( sanitize_hex_color( $posted['wcipc_sp_btn_hover_color'] ) ?: '#c2410c' ) : '#c2410c',
			'button_text_color'    => isset( $posted['wcipc_sp_btn_text_color'] ) ? ( sanitize_hex_color( $posted['wcipc_sp_btn_text_color'] ) ?: '#ffffff' ) : '#ffffff',
			'button_border_radius' => isset( $posted['wcipc_sp_btn_radius'] ) ? max( 0, min( 50, intval( $posted['wcipc_sp_btn_radius'] ) ) ) : 10,
			'thankyou_enabled'     => ! empty( $posted['wcipc_sp_ty_enabled'] ),
			'thankyou_canvas'      => ! empty( $posted['wcipc_sp_ty_canvas'] ),
			'thankyou_page_id'     => isset( $posted['wcipc_sp_ty_page_id'] ) ? max( 0, intval( $posted['wcipc_sp_ty_page_id'] ) ) : 0,
			'thankyou_title'       => isset( $posted['wcipc_sp_ty_title'] ) ? sanitize_text_field( $posted['wcipc_sp_ty_title'] ) : '',
			'thankyou_subtitle'    => isset( $posted['wcipc_sp_ty_subtitle'] ) ? sanitize_text_field( $posted['wcipc_sp_ty_subtitle'] ) : '',
			'thankyou_message'     => isset( $posted['wcipc_sp_ty_message'] ) ? wp_kses_post( $posted['wcipc_sp_ty_message'] ) : '',
			'thankyou_buttons'     => $clean_buttons,
		);

		if ( class_exists( 'SwiftSlide_Sanitizer' ) ) {
			$clean = array_merge(
				$clean,
				SwiftSlide_Sanitizer::sanitize_product_media_slider_settings(
					$posted,
					'wcipc_sp_',
					array(
						'gallery_border_radius' => 12,
						'gallery_accent_color'  => '#ea580c',
					)
				)
			);
		}

		update_option( self::OPTION_KEY, $clean, false );
		self::reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'wc-instant-checkout',
					'view'       => 'product_checkout',
					'sp_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Register "FunnelCrafts Fields" tab inside WooCommerce Edit Product -> Product data metabox.
	 */
	public function add_product_data_tab( $tabs ) {
		if ( ! $this->is_authorized() ) {
			return $tabs;
		}
		$tabs['funnelcrafts_fields'] = array(
			'label'    => __( 'FunnelCrafts Fields', 'funnelcrafts' ),
			'target'   => 'wcipc_product_custom_fields_panel',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Render per-product Size, Color & Custom Selections editor inside WooCommerce Edit Product.
	 */
	public function render_product_data_panel() {
		global $post;
		if ( ! $post || ! $this->is_authorized() ) {
			return;
		}

		$product_id    = intval( $post->ID );
		$own_fields    = self::get_product_own_custom_fields( $product_id );
		$sp            = self::get_settings();
		$matching_rules = array();
		$term_ids      = function_exists( 'wc_get_product_term_ids' ) ? wc_get_product_term_ids( $product_id, 'product_cat' ) : array();
		$all_cat_ids   = array();
		foreach ( $term_ids as $tid ) {
			$all_cat_ids[] = intval( $tid );
			foreach ( get_ancestors( intval( $tid ), 'product_cat' ) as $anc_id ) {
				$all_cat_ids[] = intval( $anc_id );
			}
		}

		foreach ( (array) ( $sp['product_rules'] ?? array() ) as $rule ) {
			if ( empty( $rule['enabled'] ) || empty( $rule['fields'] ) ) {
				continue;
			}
			$scope = $rule['scope'] ?? 'specific_products';
			if (
				'all' === $scope ||
				( 'specific_products' === $scope && in_array( $product_id, array_map( 'intval', (array) ( $rule['product_ids'] ?? array() ) ), true ) ) ||
				( 'categories' === $scope && ! empty( array_intersect( $all_cat_ids, array_map( 'intval', (array) ( $rule['category_ids'] ?? array() ) ) ) ) )
			) {
				$matching_rules[] = $rule;
			}
		}

		$field_types = array(
			'select'           => __( 'Dropdown Select', 'funnelcrafts' ),
			'wcipc_radio_icon' => __( 'Visual Swatch Pills', 'funnelcrafts' ),
			'radio'            => __( 'Radio Buttons', 'funnelcrafts' ),
			'text'             => __( 'Single Line Text', 'funnelcrafts' ),
			'textarea'         => __( 'Multi-line Note', 'funnelcrafts' ),
		);
		$crm_options = class_exists( 'WCIPC_Checkout_Customizer' ) ? WCIPC_Checkout_Customizer::get_crm_key_options() : array();
		$studio_url  = admin_url( 'admin.php?page=wc-instant-checkout&view=product_checkout#wcipc-sp-product-rules' );
		?>
		<div id="wcipc_product_custom_fields_panel" class="panel woocommerce_options_panel hidden wcipc-wc-prod-panel">
			<?php wp_nonce_field( 'wcipc_save_product_meta_fields', 'wcipc_product_meta_nonce' ); ?>
			<div class="wcipc-wc-prod-inner">
				<div class="wcipc-wc-prod-head">
					<div>
						<strong><?php esc_html_e( 'FunnelCrafts — Additional Checkout Fields (Size, Color & Custom)', 'funnelcrafts' ); ?></strong>
						<p class="description" style="margin:3px 0 0;">
							<?php
							printf(
								/* translators: %d: product ID */
								esc_html__( 'Fields added here show ONLY on Product #%d during Product Direct Checkout (not globally on other products).', 'funnelcrafts' ),
								$product_id
							);
							?>
						</p>
					</div>
					<a href="<?php echo esc_url( $studio_url ); ?>" class="button button-small" target="_blank" rel="noopener">
						<?php esc_html_e( 'Manage Global Rules', 'funnelcrafts' ); ?>
					</a>
				</div>

				<?php if ( ! empty( $matching_rules ) ) : ?>
					<div class="wcipc-wc-prod-rule-note">
						<strong><?php esc_html_e( 'Active FunnelCrafts Rules matching this product:', 'funnelcrafts' ); ?></strong>
						<?php
						$rule_labels = array();
						foreach ( $matching_rules as $mr ) {
							$rule_labels[] = sprintf( '%s (%d %s)', $mr['label'], count( $mr['fields'] ), _n( 'field', 'fields', count( $mr['fields'] ), 'funnelcrafts' ) );
						}
						echo esc_html( implode( ' • ', $rule_labels ) );
						?>
					</div>
				<?php endif; ?>

				<div class="wcipc-wc-prod-actions">
					<button type="button" class="button wcipc-wc-add-field-btn" data-preset="size"><?php esc_html_e( '+ Add Size', 'funnelcrafts' ); ?></button>
					<button type="button" class="button wcipc-wc-add-field-btn" data-preset="color"><?php esc_html_e( '+ Add Color', 'funnelcrafts' ); ?></button>
					<button type="button" class="button wcipc-wc-add-field-btn" data-preset="blank"><?php esc_html_e( '+ Add Custom Field', 'funnelcrafts' ); ?></button>
				</div>

				<div class="wcipc-wc-prod-rows" id="wcipc-wc-prod-fields-list" data-next-idx="<?php echo esc_attr( count( $own_fields ) ); ?>">
					<?php if ( empty( $own_fields ) ) : ?>
						<p class="wcipc-wc-prod-empty"><?php esc_html_e( 'No product-only fields added yet. Click "+ Add Size", "+ Add Color", or "+ Add Custom Field" above.', 'funnelcrafts' ); ?></p>
					<?php else : ?>
						<?php foreach ( $own_fields as $idx => $cf ) : ?>
							<div class="wcipc-wc-prod-row">
								<input type="hidden" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][key]" value="<?php echo esc_attr( $cf['key'] ); ?>">
								<div class="wcipc-wc-prod-grid">
									<p>
										<label><?php esc_html_e( 'Field Label', 'funnelcrafts' ); ?></label>
										<input type="text" class="widefat" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][label]" value="<?php echo esc_attr( $cf['label'] ); ?>" placeholder="e.g. সাইজ (Size)">
									</p>
									<p>
										<label><?php esc_html_e( 'Field Type', 'funnelcrafts' ); ?></label>
										<select class="widefat" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][type]">
											<?php foreach ( $field_types as $tk => $tl ) : ?>
												<option value="<?php echo esc_attr( $tk ); ?>" <?php selected( $cf['type'], $tk ); ?>><?php echo esc_html( $tl ); ?></option>
											<?php endforeach; ?>
										</select>
									</p>
									<p>
										<label><?php esc_html_e( 'Options (comma or line)', 'funnelcrafts' ); ?></label>
										<textarea class="widefat" rows="2" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][options]" placeholder="S, M, L, XL"><?php echo esc_textarea( $cf['options'] ?? '' ); ?></textarea>
									</p>
									<p>
										<label><?php esc_html_e( 'Default / Width / CRM', 'funnelcrafts' ); ?></label>
										<span class="wcipc-wc-inline-mini">
											<input type="text" class="small-text" style="width:90px;" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][default]" value="<?php echo esc_attr( $cf['default'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Default', 'funnelcrafts' ); ?>">
											<select name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][width]">
												<option value="full" <?php selected( $cf['width'] ?? 'full', 'full' ); ?>><?php esc_html_e( 'Full', 'funnelcrafts' ); ?></option>
												<option value="half" <?php selected( $cf['width'] ?? 'full', 'half' ); ?>><?php esc_html_e( 'Half', 'funnelcrafts' ); ?></option>
											</select>
											<?php if ( ! empty( $crm_options ) ) : ?>
												<select name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][crm_key]">
													<?php foreach ( $crm_options as $ck => $cl ) : ?>
														<option value="<?php echo esc_attr( $ck ); ?>" <?php selected( $cf['crm_key'] ?? 'auto', $ck ); ?>><?php echo esc_html( $cl ); ?></option>
													<?php endforeach; ?>
												</select>
											<?php endif; ?>
										</span>
									</p>
									<p class="wcipc-wc-prod-row-end">
										<label style="display:inline-flex;align-items:center;gap:5px;margin-top:20px;">
											<input type="checkbox" name="wcipc_prod_cf[<?php echo esc_attr( $idx ); ?>][required]" value="1" <?php checked( ! empty( $cf['required'] ) ); ?>>
											<?php esc_html_e( 'Required', 'funnelcrafts' ); ?>
										</label>
										<button type="button" class="button-link-delete wcipc-wc-del-field" style="margin-top:18px;"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
									</p>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
			</div>
			<style>
				.wcipc-wc-prod-inner { padding: 14px 16px; }
				.wcipc-wc-prod-head { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; margin-bottom:12px; }
				.wcipc-wc-prod-rule-note { background:#eff6ff; border:1px solid #bfdbfe; border-radius:6px; padding:8px 12px; margin-bottom:12px; color:#1e40af; font-size:12.5px; }
				.wcipc-wc-prod-actions { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
				.wcipc-wc-prod-empty { color:#64748b; font-style:italic; margin:8px 0; }
				.wcipc-wc-prod-row { border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:10px; background:#f8fafc; }
				.wcipc-wc-prod-grid { display:grid; grid-template-columns: 1.1fr 0.9fr 1.3fr 1.2fr auto; gap:10px; align-items:start; }
				.wcipc-wc-prod-grid p { margin:0 !important; padding:0 !important; float:none !important; width:auto !important; }
				.wcipc-wc-prod-grid label { display:block !important; float:none !important; width:auto !important; margin:0 0 4px !important; font-weight:600; font-size:11.5px; }
				.wcipc-wc-inline-mini { display:flex; gap:4px; flex-wrap:wrap; }
				.wcipc-wc-prod-row-end { display:flex; flex-direction:column; align-items:flex-end; gap:4px; }
				@media (max-width: 1100px) { .wcipc-wc-prod-grid { grid-template-columns: 1fr 1fr; } }
			</style>
			<script>
			jQuery(function ($) {
				var $wrap = $('#wcipc-wc-prod-fields-list');
				if (!$wrap.length) return;
				var pid = <?php echo intval( $product_id ); ?>;
				var typeOpts = <?php echo wp_json_encode( $field_types ); ?>;
				var crmOpts  = <?php echo wp_json_encode( $crm_options ); ?>;
				var presets  = {
					size:  { label: 'সাইজ নির্বাচন করুন (Size)', type: 'wcipc_radio_icon', options: 'S, M, L, XL', required: true },
					color: { label: 'কালার নির্বাচন করুন (Color)', type: 'wcipc_radio_icon', options: 'Black, White, Navy Blue', required: true },
					blank: { label: '', type: 'select', options: '', required: false }
				};
				function buildSelect(name, map, sel) {
					var h = '<select name="' + name + '" class="widefat">';
					$.each(map, function (k, v) {
						h += '<option value="' + k + '"' + (k === sel ? ' selected' : '') + '>' + $('<div>').text(v).html() + '</option>';
					});
					return h + '</select>';
				}
				$(document).on('click', '.wcipc-wc-add-field-btn', function () {
					var preset = presets[$(this).data('preset')] || presets.blank;
					var idx = parseInt($wrap.attr('data-next-idx') || '0', 10);
					$wrap.attr('data-next-idx', idx + 1);
					$wrap.find('.wcipc-wc-prod-empty').remove();
					var uniqKey = 'wcipc_sp_cf_p' + pid + '_' + Date.now() + '_' + idx;
					var html = '<div class="wcipc-wc-prod-row">' +
						'<input type="hidden" name="wcipc_prod_cf[' + idx + '][key]" value="' + uniqKey + '">' +
						'<div class="wcipc-wc-prod-grid">' +
							'<p><label><?php echo esc_js( __( 'Field Label', 'funnelcrafts' ) ); ?></label><input type="text" class="widefat" name="wcipc_prod_cf[' + idx + '][label]" value="' + $('<div>').text(preset.label).html() + '" placeholder="e.g. সাইজ (Size)"></p>' +
							'<p><label><?php echo esc_js( __( 'Field Type', 'funnelcrafts' ) ); ?></label>' + buildSelect('wcipc_prod_cf[' + idx + '][type]', typeOpts, preset.type) + '</p>' +
							'<p><label><?php echo esc_js( __( 'Options (comma or line)', 'funnelcrafts' ) ); ?></label><textarea class="widefat" rows="2" name="wcipc_prod_cf[' + idx + '][options]" placeholder="S, M, L, XL">' + $('<div>').text(preset.options).html() + '</textarea></p>' +
							'<p><label><?php echo esc_js( __( 'Default / Width / CRM', 'funnelcrafts' ) ); ?></label><span class="wcipc-wc-inline-mini">' +
								'<input type="text" class="small-text" style="width:90px;" name="wcipc_prod_cf[' + idx + '][default]" value="" placeholder="<?php echo esc_js( __( 'Default', 'funnelcrafts' ) ); ?>">' +
								'<select name="wcipc_prod_cf[' + idx + '][width]"><option value="full"><?php echo esc_js( __( 'Full', 'funnelcrafts' ) ); ?></option><option value="half"><?php echo esc_js( __( 'Half', 'funnelcrafts' ) ); ?></option></select>' +
								($.isEmptyObject(crmOpts) ? '' : buildSelect('wcipc_prod_cf[' + idx + '][crm_key]', crmOpts, 'auto')) +
							'</span></p>' +
							'<p class="wcipc-wc-prod-row-end"><label style="display:inline-flex;align-items:center;gap:5px;margin-top:20px;"><input type="checkbox" name="wcipc_prod_cf[' + idx + '][required]" value="1"' + (preset.required ? ' checked' : '') + '> <?php echo esc_js( __( 'Required', 'funnelcrafts' ) ); ?></label><button type="button" class="button-link-delete wcipc-wc-del-field" style="margin-top:18px;"><?php echo esc_js( __( 'Remove', 'funnelcrafts' ) ); ?></button></p>' +
						'</div></div>';
					$wrap.append(html);
				});
				$(document).on('click', '.wcipc-wc-del-field', function () {
					$(this).closest('.wcipc-wc-prod-row').remove();
				});
			});
			</script>
		</div>
		<?php
	}

	/**
	 * Persist per-product FunnelCrafts Custom Fields stored on WooCommerce Edit Product screen.
	 */
	public function save_product_data_fields( $post_id ) {
		if ( ! $this->is_authorized() || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['wcipc_product_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcipc_product_meta_nonce'] ) ), 'wcipc_save_product_meta_fields' ) ) {
			return;
		}
		$raw_fields = isset( $_POST['wcipc_prod_cf'] ) && is_array( $_POST['wcipc_prod_cf'] ) ? wp_unslash( $_POST['wcipc_prod_cf'] ) : array();
		$used_keys  = array();
		$clean      = self::sanitize_custom_fields_list( $raw_fields, 'wcipc_sp_cf_', $used_keys, 120 );
		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, '_wcipc_sp_custom_fields' );
		} else {
			update_post_meta( $post_id, '_wcipc_sp_custom_fields', $clean );
		}
	}
}

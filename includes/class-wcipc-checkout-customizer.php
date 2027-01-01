<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Checkout_Customizer {

	const OPTION_KEY         = 'wcipc_checkout_form_settings';
	const SCRIPTS_OPTION_KEY = 'wcipc_wc_checkout_scripts_settings';

	// Dizara Order Sync API / SafeCommerce CRM canonical order meta keys (hardcoded by CRM).
	const CRM_META_SIZE       = '_billing__________________';
	const CRM_META_COLOR      = '_billing___________________';
	const CRM_META_COLOR_NOTE = '_billing_______________________________________________________';

	private const CUST_SEAL = 'e5474cf3d7813a020a6cee56c87577a7e44329cf7034f8ac8c5a90b973a1f0ad';

	/**
	 * O(1) lookup map of translatable WooCommerce strings so gettext skips 99.5% of calls immediately.
	 */
	private static $tracked_strings = array(
		'Billing details'              => 'title_billing',
		'Billing &amp; Shipping'       => 'title_billing',
		'Billing & Shipping'           => 'title_billing',
		'Your order'                   => 'title_your_order',
		'Additional information'       => 'title_additional_info',
		'Product'                      => 'label_product',
		'Subtotal'                     => 'label_subtotal',
		'Shipping'                     => 'label_shipping',
		'Shipment'                     => 'label_shipping',
		'Total'                        => 'label_total',
		'Cash on delivery'             => 'cod_title',
		'Pay with cash upon delivery.' => 'cod_description',
	);

	private static $global_settings_cache  = null;
	private static $active_offer_id        = null;
	private static $active_settings_cache  = null;
	private static $page_offer_id_cache    = array();
	private static $printed_style_offers   = array();
	private static $marked_free_packages   = array();
	private static $wc_scripts_cache       = null;
	private static $wc_head_before_printed = false;
	private static $wc_before_printed      = false;
	private static $wc_visual_after_printed = false;
	private static $wc_after_printed       = false;

	/**
	 * @var WCIPC_License
	 */
	private $license;

	private $is_checkout_ctx_cache = null;
	private $customer_synced       = false;
	private $locale_cache          = null;
	private $checkout_fields_cache = array();

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Address / Billing / Shipping fields customization.
		add_filter( 'woocommerce_default_address_fields', array( $this, 'filter_default_address_fields' ), 999 );
		add_filter( 'woocommerce_get_country_locale', array( $this, 'filter_country_locale' ), 999 );
		add_filter( 'woocommerce_checkout_fields', array( $this, 'filter_checkout_fields' ), 999 );
		add_filter( 'woocommerce_enable_order_notes_field', array( $this, 'filter_order_notes_enabled' ), 999 );

		// Disable Shipping Info & fix "Please enter an address to continue." error completely.
		add_filter( 'woocommerce_cart_needs_shipping_address', array( $this, 'filter_needs_shipping_address' ), 999 );
		add_filter( 'woocommerce_ship_to_different_address_checked', array( $this, 'filter_ship_to_different_checked' ), 999 );
		add_filter( 'pre_option_woocommerce_ship_to_destination', array( $this, 'filter_ship_to_destination_option' ), 999 );
		add_filter( 'pre_option_woocommerce_shipping_cost_requires_address', array( $this, 'filter_shipping_cost_requires_address' ), 999 );
		add_filter( 'default_checkout_billing_country', array( $this, 'fallback_default_country' ), 999 );
		add_filter( 'default_checkout_shipping_country', array( $this, 'fallback_default_country' ), 999 );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'sync_posted_checkout_address' ), 5 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'sync_customer_during_order_review' ), 5 );
		add_action( 'woocommerce_before_checkout_process', array( $this, 'ensure_customer_address_defaults' ), 5 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'ensure_customer_address_defaults' ), 5 );

		// Auto-hide Shipment selection row when all shipping methods in a package cost 0 (Free Shipping),
		// while keeping it visible whenever any product (main or upsell) incurs a shipping charge.
		add_action( 'woocommerce_review_order_before_shipping', array( $this, 'reset_free_shipping_marker_state' ), 5 );
		add_action( 'woocommerce_after_shipping_rate', array( $this, 'render_free_shipping_row_marker' ), 20, 2 );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'filter_order_review_free_shipping_fragment' ), 20 );

		// Editable checkout titles, Order Review labels, Shipping/Shipment package name & COD gateway texts.
		add_filter( 'woocommerce_shipping_package_name', array( $this, 'filter_shipping_package_name' ), 9999, 3 );
		add_filter( 'gettext_woocommerce', array( $this, 'filter_checkout_texts_wc' ), 9999, 2 );
		add_filter( 'gettext_with_context_woocommerce', array( $this, 'filter_checkout_texts_with_context' ), 9999, 3 );
		add_filter( 'ngettext_with_context_woocommerce', array( $this, 'filter_checkout_ntexts_with_context' ), 9999, 5 );
		add_filter( 'woocommerce_gateway_title', array( $this, 'filter_gateway_title' ), 999, 2 );
		add_filter( 'woocommerce_gateway_description', array( $this, 'filter_gateway_description' ), 999, 2 );

		// Custom radio-with-icons form field renderer & default value / location resolvers (works for guests & logged-in users).
		add_filter( 'woocommerce_form_field_wcipc_radio_icon', array( $this, 'render_radio_icon_field' ), 10, 4 );
		add_filter( 'woocommerce_checkout_get_value', array( $this, 'filter_checkout_location_value' ), 15, 2 );
		add_filter( 'woocommerce_checkout_get_value', array( $this, 'filter_custom_field_default_value' ), 20, 2 );

		// Validate, save (HPOS-compatible), and display custom checkout fields.
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_custom_fields' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_custom_fields_to_order' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'sync_crm_order_meta' ), 25, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'sync_crm_order_meta_on_store_api' ), 15, 1 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_custom_fields_in_admin' ), 20 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_custom_fields_on_thankyou' ), 20 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'display_custom_fields_in_emails' ), 20, 3 );

		// Remove Privacy Policy notice text when Simplified Order Review is active.
		add_action( 'wp', array( $this, 'maybe_strip_privacy_policy_hook' ), 20 );

		// Optional customizable Cash on Delivery notice just before Place Order button.
		add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_cod_note_before_submit' ), 15 );

		// Customize Place Order button text & dynamic checkout CSS.
		add_filter( 'woocommerce_order_button_text', array( $this, 'filter_order_button_text' ), 999 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_custom_styles' ), 30 );
		add_filter( 'body_class', array( $this, 'add_checkout_body_class' ) );

		// Standard WooCommerce Checkout Form Conditional Script Injector.
		add_action( 'admin_post_wcipc_save_wc_checkout_scripts', array( $this, 'handle_save_checkout_scripts' ) );
		if ( ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			add_action( 'wp_head', array( $this, 'print_wc_checkout_head_scripts' ), 99 );
			add_action( 'woocommerce_before_checkout_form', array( $this, 'render_wc_before_checkout_scripts' ), 5 );
			add_action( 'woocommerce_after_checkout_form', array( $this, 'render_wc_after_checkout_scripts' ), 20 );
			add_filter( 'render_block_woocommerce/checkout', array( $this, 'filter_wc_checkout_block_scripts' ), 20, 2 );
			add_action( 'wp_footer', array( $this, 'print_wc_checkout_footer_scripts' ), 99 );
		}
	}

	/**
	 * Default billing fields blueprint.
	 */
	public static function get_default_billing_fields() {
		return array(
			'billing_first_name' => array(
				'title'       => __( 'First Name', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => __( 'Full Name', 'funnelcrafts' ),
				'placeholder' => __( 'Enter your name', 'funnelcrafts' ),
				'width'       => 'full',
				'priority'    => 10,
			),
			'billing_last_name'  => array(
				'title'       => __( 'Last Name', 'funnelcrafts' ),
				'enabled'     => false,
				'required'    => false,
				'label'       => __( 'Last Name', 'funnelcrafts' ),
				'placeholder' => __( 'Enter last name', 'funnelcrafts' ),
				'width'       => 'half',
				'priority'    => 20,
			),
			'billing_phone'      => array(
				'title'       => __( 'Phone Number', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => __( 'Mobile Number', 'funnelcrafts' ),
				'placeholder' => __( '01XXXXXXXXX', 'funnelcrafts' ),
				'width'       => 'full',
				'priority'    => 30,
			),
			'billing_address_1'  => array(
				'title'       => __( 'Street Address (Line 1)', 'funnelcrafts' ),
				'enabled'     => true,
				'required'    => true,
				'label'       => __( 'Full Delivery Address', 'funnelcrafts' ),
				'placeholder' => __( 'House, Road, Area, Thana, District', 'funnelcrafts' ),
				'width'       => 'full',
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
	 * Default full checkout form configuration.
	 */
	public static function get_default_settings() {
		return array(
			'enabled'                 => true,
			'hide_additional_info'    => true,
			'hide_shipping_info'      => true,
			'simplify_order_review'   => true,
			'form_columns'            => '1',
			'billing_fields'          => self::get_default_billing_fields(),
			'custom_fields'           => array(),
			'title_billing'           => '',
			'title_your_order'        => '',
			'title_additional_info'   => '',
			'label_product'           => '',
			'label_subtotal'          => '',
			'label_shipping'          => '',
			'label_total'             => '',
			'cod_title'               => '',
			'cod_description'         => '',
			'show_cod_before_submit'  => true,
			'cod_before_submit_text'  => 'ক্যাশ অন ডেলিভারি — পণ্য হাতে পেয়ে টাকা পরিশোধ করুন।',
			'button_text'             => '',
			'button_size'             => 'large',
			'button_full_width'       => true,
			'button_align'            => 'center',
			'button_bg_color'         => '#16a34a',
			'button_hover_color'      => '#15803d',
			'button_text_color'       => '#ffffff',
			'button_border_radius'    => 10,
		);
	}

	/**
	 * Merge any raw checkout settings array cleanly with plugin defaults.
	 */
	public static function merge_with_defaults( $raw ) {
		$defaults = self::get_default_settings();
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return $defaults;
		}

		$merged                   = wp_parse_args( $raw, $defaults );
		$merged['form_columns']   = ( isset( $merged['form_columns'] ) && '2' === strval( $merged['form_columns'] ) ) ? '2' : '1';
		$default_billing          = self::get_default_billing_fields();
		$saved_billing            = isset( $raw['billing_fields'] ) && is_array( $raw['billing_fields'] ) ? $raw['billing_fields'] : array();
		$merged['billing_fields'] = array();

		foreach ( $default_billing as $key => $def ) {
			$row                                       = isset( $saved_billing[ $key ] ) && is_array( $saved_billing[ $key ] ) ? $saved_billing[ $key ] : array();
			$merged['billing_fields'][ $key ]          = wp_parse_args( $row, $def );
			$merged['billing_fields'][ $key ]['title'] = $def['title'];
		}

		if ( ! isset( $merged['custom_fields'] ) || ! is_array( $merged['custom_fields'] ) ) {
			$merged['custom_fields'] = array();
		} else {
			foreach ( $merged['custom_fields'] as $cf_i => $cf_row ) {
				if ( is_array( $cf_row ) ) {
					$merged['custom_fields'][ $cf_i ]['crm_key'] = self::sanitize_crm_key( $cf_row['crm_key'] ?? 'auto' );
				}
			}
		}

		return $merged;
	}

	/**
	 * Sanitize CRM field mapping key for custom checkout fields.
	 */
	public static function sanitize_crm_key( $raw ) {
		$val = sanitize_key( (string) $raw );
		return in_array( $val, array( 'auto', 'size', 'color', 'color_note', 'none' ), true ) ? $val : 'auto';
	}

	/**
	 * Classify a custom field or WooCommerce attribute label/key into a CRM target ('size', 'color', 'color_note', or '').
	 */
	public static function classify_crm_field_target( $label, $key = '' ) {
		$label_str = trim( (string) $label );
		$key_str   = trim( (string) $key );
		$low_label = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label_str, 'UTF-8' ) : strtolower( $label_str );
		$low_key   = strtolower( $key_str );
		$combined  = trim( $low_label . ' ' . $low_key );

		if ( '' === $combined ) {
			return '';
		}

		$norm = preg_replace( '/[_\-\/]+/', ' ', $combined );

		$has_note  = ( false !== strpos( $norm, 'note' ) || false !== strpos( $combined, 'নোট' ) );
		$has_color = (
			1 === preg_match( '/\bcolou?rs?\b|\bshades?\b/i', $norm ) ||
			false !== strpos( $combined, 'কালার' ) ||
			false !== strpos( $combined, 'রং' ) ||
			false !== strpos( $combined, 'রঙ' )
		);
		$has_size  = (
			1 === preg_match( '/\bsizes?\b|\bwaist\b|\bchest\b|\bbust\b/i', $norm ) ||
			false !== strpos( $combined, 'সাইজ' ) ||
			1 === preg_match( '/(^|[\s(\[/\-:])(মাপ|পরিমাপ)([\s)\]/\-:]|$)/u', $combined )
		);

		// 1. Color / Size Note must match before standalone Color or Size.
		if ( $has_note && ( $has_color || $has_size || false !== strpos( $norm, 'shade' ) || false !== strpos( $combined, 'শেড' ) ) ) {
			return 'color_note';
		}
		if ( in_array( trim( $norm ), array( 'color note', 'colour note', 'colornote', 'colournote', 'কালার নোট', 'রং নোট', 'রঙ নোট' ), true ) ) {
			return 'color_note';
		}

		// 2. Size (checked before Color so combined "Size & Color" maps to `size` per Dizara CRM format).
		if ( $has_size ) {
			return 'size';
		}

		// 3. Color.
		if ( $has_color ) {
			return 'color';
		}

		return '';
	}

	/**
	 * Resolve the CRM mapping target ('size', 'color', 'color_note', or '') for a custom field config row.
	 */
	public static function resolve_crm_field_target( array $cf ) {
		$explicit = self::sanitize_crm_key( $cf['crm_key'] ?? 'auto' );
		if ( 'none' === $explicit ) {
			return '';
		}
		if ( in_array( $explicit, array( 'size', 'color', 'color_note' ), true ) ) {
			return $explicit;
		}
		return self::classify_crm_field_target( $cf['label'] ?? '', $cf['key'] ?? '' );
	}

	/**
	 * Sanitize posted checkout form inputs (shared by both Per-Offer Editor and Global Defaults).
	 */
	public static function sanitize_posted_settings( array $post ) {
		$default_billing = self::get_default_billing_fields();
		$posted_billing  = isset( $post['wcipc_billing'] ) && is_array( $post['wcipc_billing'] ) ? $post['wcipc_billing'] : array();
		$clean_billing   = array();

		foreach ( $default_billing as $field_key => $def ) {
			$row                         = isset( $posted_billing[ $field_key ] ) && is_array( $posted_billing[ $field_key ] ) ? $posted_billing[ $field_key ] : array();
			$clean_billing[ $field_key ] = array(
				'enabled'     => ! empty( $row['enabled'] ),
				'required'    => ! empty( $row['required'] ),
				'label'       => isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : $def['label'],
				'placeholder' => isset( $row['placeholder'] ) ? sanitize_text_field( $row['placeholder'] ) : $def['placeholder'],
				'width'       => ( isset( $row['width'] ) && 'half' === $row['width'] ) ? 'half' : 'full',
				'priority'    => isset( $row['priority'] ) && '' !== $row['priority'] ? intval( $row['priority'] ) : intval( $def['priority'] ),
			);
		}

		$posted_custom = isset( $post['wcipc_custom_fields'] ) && is_array( $post['wcipc_custom_fields'] ) ? $post['wcipc_custom_fields'] : array();
		$clean_custom  = array();
		$allowed_types = array( 'select', 'wcipc_radio_icon', 'radio', 'text', 'textarea' );
		$used_keys     = array();
		$cf_index      = 1;

		foreach ( $posted_custom as $row ) {
			$label = isset( $row['label'] ) ? sanitize_text_field( trim( $row['label'] ) ) : '';
			if ( '' === $label ) {
				continue;
			}

			$raw_key = isset( $row['key'] ) && '' !== trim( $row['key'] ) ? sanitize_key( $row['key'] ) : sanitize_key( 'wcipc_cf_' . $label );
			if ( '' === $raw_key || strpos( $raw_key, 'wcipc_cf_' ) !== 0 ) {
				$raw_key = 'wcipc_cf_' . sanitize_key( $raw_key ?: 'field_' . $cf_index );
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
				'priority'    => isset( $row['priority'] ) && '' !== $row['priority'] ? intval( $row['priority'] ) : ( 120 + ( $cf_index * 10 ) ),
				'crm_key'     => self::sanitize_crm_key( $row['crm_key'] ?? 'auto' ),
			);
			$cf_index++;
		}

		$allowed_sizes = array( 'small', 'medium', 'large', 'xlarge' );
		$btn_size      = isset( $post['wcipc_btn_size'] ) && in_array( $post['wcipc_btn_size'], $allowed_sizes, true )
			? sanitize_text_field( $post['wcipc_btn_size'] )
			: 'large';

		$allowed_aligns = array( 'left', 'center', 'right' );
		$btn_align      = isset( $post['wcipc_btn_align'] ) && in_array( $post['wcipc_btn_align'], $allowed_aligns, true )
			? sanitize_text_field( $post['wcipc_btn_align'] )
			: 'center';

		return array(
			'enabled'                => ! empty( $post['wcipc_checkout_customizer_enabled'] ),
			'hide_additional_info'   => ! empty( $post['wcipc_hide_additional_info'] ),
			'hide_shipping_info'     => ! empty( $post['wcipc_hide_shipping_info'] ),
			'simplify_order_review'  => ! empty( $post['wcipc_simplify_order_review'] ),
			'form_columns'           => ( isset( $post['wcipc_form_columns'] ) && '2' === strval( $post['wcipc_form_columns'] ) ) ? '2' : '1',
			'billing_fields'         => $clean_billing,
			'custom_fields'          => $clean_custom,
			'title_billing'          => isset( $post['wcipc_title_billing'] ) ? sanitize_text_field( $post['wcipc_title_billing'] ) : '',
			'title_your_order'       => isset( $post['wcipc_title_your_order'] ) ? sanitize_text_field( $post['wcipc_title_your_order'] ) : '',
			'title_additional_info'  => isset( $post['wcipc_title_additional_info'] ) ? sanitize_text_field( $post['wcipc_title_additional_info'] ) : '',
			'label_product'          => isset( $post['wcipc_label_product'] ) ? sanitize_text_field( $post['wcipc_label_product'] ) : '',
			'label_subtotal'         => isset( $post['wcipc_label_subtotal'] ) ? sanitize_text_field( $post['wcipc_label_subtotal'] ) : '',
			'label_shipping'         => isset( $post['wcipc_label_shipping'] ) ? sanitize_text_field( $post['wcipc_label_shipping'] ) : '',
			'label_total'            => isset( $post['wcipc_label_total'] ) ? sanitize_text_field( $post['wcipc_label_total'] ) : '',
			'cod_title'              => isset( $post['wcipc_cod_title'] ) ? sanitize_text_field( $post['wcipc_cod_title'] ) : '',
			'cod_description'        => isset( $post['wcipc_cod_description'] ) ? sanitize_text_field( $post['wcipc_cod_description'] ) : '',
			'show_cod_before_submit' => ! empty( $post['wcipc_show_cod_before_submit'] ),
			'cod_before_submit_text' => isset( $post['wcipc_cod_before_submit_text'] ) ? sanitize_text_field( $post['wcipc_cod_before_submit_text'] ) : '',
			'button_text'            => isset( $post['wcipc_btn_text'] ) ? sanitize_text_field( $post['wcipc_btn_text'] ) : '',
			'button_size'            => $btn_size,
			'button_full_width'      => ! empty( $post['wcipc_btn_full_width'] ),
			'button_align'           => $btn_align,
			'button_bg_color'        => isset( $post['wcipc_btn_bg_color'] ) ? ( sanitize_hex_color( $post['wcipc_btn_bg_color'] ) ?: '#16a34a' ) : '#16a34a',
			'button_hover_color'     => isset( $post['wcipc_btn_hover_color'] ) ? ( sanitize_hex_color( $post['wcipc_btn_hover_color'] ) ?: '#15803d' ) : '#15803d',
			'button_text_color'      => isset( $post['wcipc_btn_text_color'] ) ? ( sanitize_hex_color( $post['wcipc_btn_text_color'] ) ?: '#ffffff' ) : '#ffffff',
			'button_border_radius'   => isset( $post['wcipc_btn_radius'] ) ? max( 0, min( 50, intval( $post['wcipc_btn_radius'] ) ) ) : 10,
		);
	}

	/**
	 * Retrieve saved Global Default checkout settings (fallback for non-offer checkout pages & new offer presets).
	 */
	public static function get_global_settings() {
		if ( null !== self::$global_settings_cache ) {
			return self::$global_settings_cache;
		}
		$saved                       = get_option( self::OPTION_KEY, array() );
		self::$global_settings_cache = self::merge_with_defaults( is_array( $saved ) ? $saved : array() );
		return self::$global_settings_cache;
	}

	/**
	 * Reset global settings cache after saving global defaults.
	 */
	public static function reset_global_cache() {
		self::$global_settings_cache = null;
		self::$active_settings_cache = null;
	}

	/**
	 * Set the active Offer ID explicitly (e.g., when render_shortcode() executes).
	 */
	public static function set_active_offer_id( $offer_id ) {
		$offer_id = max( 0, intval( $offer_id ) );
		if ( self::$active_offer_id !== $offer_id ) {
			self::$active_offer_id       = $offer_id;
			self::$active_settings_cache = null;
		}
	}

	/**
	 * Detect Offer ID early from a singular page's content or Elementor data before the_content runs.
	 */
	public static function detect_page_offer_id( $post_id = 0 ) {
		if ( $post_id <= 0 ) {
			if ( ! is_singular() ) {
				return 0;
			}
			$post_id = get_queried_object_id();
		}

		if ( $post_id <= 0 ) {
			return 0;
		}

		if ( isset( self::$page_offer_id_cache[ $post_id ] ) ) {
			return self::$page_offer_id_cache[ $post_id ];
		}

		// Fast O(1) lookup for auto-created / linked offer landing pages (P2).
		$linked_oid = intval( get_post_meta( $post_id, '_wcipc_linked_offer_id', true ) );
		if ( $linked_oid > 0 ) {
			self::$page_offer_id_cache[ $post_id ] = $linked_oid;
			return $linked_oid;
		}

		// Fast O(1) negative exit when save-time index confirmed this page has no FunnelCrafts checkout.
		$indexed_flag = get_post_meta( $post_id, '_wcipc_has_checkout', true );
		if ( '0' === (string) $indexed_flag ) {
			self::$page_offer_id_cache[ $post_id ] = 0;
			return 0;
		}

		$detected = 0;
		$post     = get_post( $post_id );

		if ( $post && strpos( (string) $post->post_content, 'custom_product_checkout' ) !== false ) {
			$detected = self::extract_offer_id_from_text( (string) $post->post_content );
		} elseif ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			$el_data = (string) get_post_meta( $post_id, '_elementor_data', true );
			if ( '' !== $el_data ) {
				if ( preg_match( '/"widgetType"\s*:\s*"wcipc_instant_checkout".*?"saved_offer_id"\s*:\s*"?(\d+)"?/s', $el_data, $m ) ) {
					$detected = intval( $m[1] );
				} elseif ( strpos( $el_data, 'custom_product_checkout' ) !== false ) {
					$detected = self::extract_offer_id_from_text( stripslashes( $el_data ) );
				} elseif ( strpos( $el_data, 'wcipc_instant_checkout' ) !== false ) {
					$def      = class_exists( 'WCIPC_Offers' ) ? WCIPC_Offers::get_default_offer() : null;
					$detected = $def ? intval( $def['id'] ) : 0;
				}
			}
		}

		if ( '' === (string) $indexed_flag ) {
			update_post_meta( $post_id, '_wcipc_has_checkout', $detected > 0 ? '1' : '0' );
			if ( $detected > 0 ) {
				update_post_meta( $post_id, '_wcipc_linked_offer_id', $detected );
			}
		}

		self::$page_offer_id_cache[ $post_id ] = $detected;
		return $detected;
	}

	/**
	 * Parse [custom_product_checkout offer="X"] or bare [custom_product_checkout] from content text.
	 */
	private static function extract_offer_id_from_text( $text ) {
		if ( preg_match( '/\[custom_product_checkout[^\]]*\b(?:offer|id)=["\']?(\d+)["\']?/i', $text, $m ) ) {
			return intval( $m[1] );
		}
		if ( preg_match( '/\[custom_product_checkout(?:\s|\])/i', $text ) ) {
			$def = class_exists( 'WCIPC_Offers' ) ? WCIPC_Offers::get_default_offer() : null;
			return $def ? intval( $def['id'] ) : 0;
		}
		return 0;
	}

	/**
	 * Resolve current customer session identifier for stateless cryptographic signing (S2).
	 */
	private static function get_session_token_id() {
		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) {
			$cid = (string) WC()->session->get_customer_id();
			if ( '' !== $cid ) {
				return $cid;
			}
		}
		return is_user_logged_in() ? 'u_' . get_current_user_id() : 'guest';
	}

	/**
	 * Sign an Offer ID with the visitor's WooCommerce session so forged `$_POST['wcipc_offer_id']` is rejected (S2).
	 */
	public static function generate_offer_signature( $offer_id ) {
		return wp_hash( 'wcipc_offer_sig|' . intval( $offer_id ) . '|' . self::get_session_token_id(), 'nonce' );
	}

	/**
	 * Verify posted Offer ID signature (S2).
	 */
	public static function verify_offer_signature( $offer_id, $signature ) {
		$offer_id  = intval( $offer_id );
		$signature = trim( (string) $signature );
		if ( $offer_id <= 0 || '' === $signature ) {
			return false;
		}
		return hash_equals( self::generate_offer_signature( $offer_id ), $signature );
	}

	/**
	 * Verify whether a posted Offer ID is trusted (valid signature OR matches WC session OR owns current cart main item).
	 */
	public static function verify_posted_offer_id( $candidate_id, $posted_sig = '' ) {
		$candidate_id = intval( $candidate_id );
		if ( $candidate_id <= 0 ) {
			return 0;
		}

		// 1. Valid cryptographic signature bound to this session.
		if ( '' !== $posted_sig && self::verify_offer_signature( $candidate_id, $posted_sig ) ) {
			return $candidate_id;
		}

		// 2. Matches the server-side WooCommerce session value set when the offer page rendered.
		if ( function_exists( 'WC' ) && WC()->session ) {
			$sess_oid = intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) );
			if ( $sess_oid > 0 && $sess_oid === $candidate_id ) {
				return $candidate_id;
			}
		}

		return 0;
	}

	/**
	 * Resolve the trusted active Offer ID across page load, AJAX update_order_review, and Checkout Submit (S2).
	 */
	public static function resolve_active_offer_id() {
		if ( null !== self::$active_offer_id ) {
			return self::$active_offer_id;
		}

		// 0. Never resolve an Offer ID during Single Product or Catalog Direct Checkout requests.
		if ( ! empty( $_POST['wcipc_sp_checkout'] ) || ! empty( $_POST['wcipc_cat_checkout'] ) ) {
			self::$active_offer_id = 0;
			return 0;
		}
		if ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
			$pd = wp_unslash( $_POST['post_data'] );
			if ( strpos( $pd, 'wcipc_sp_checkout=1' ) !== false || strpos( $pd, 'wcipc_cat_checkout=1' ) !== false ) {
				self::$active_offer_id = 0;
				return 0;
			}
		}

		// 1. Direct POST field (final checkout submission ?wc-ajax=checkout) — strictly signature/session verified!
		if ( isset( $_POST['wcipc_offer_id'] ) && '' !== trim( (string) $_POST['wcipc_offer_id'] ) ) {
			$posted_oid = intval( wp_unslash( $_POST['wcipc_offer_id'] ) );
			$posted_sig = isset( $_POST['wcipc_offer_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_offer_sig'] ) ) : '';
			$verified   = self::verify_posted_offer_id( $posted_oid, $posted_sig );
			if ( $verified > 0 ) {
				self::$active_offer_id = $verified;
				return self::$active_offer_id;
			}
		}

		// 2. Serialized form data inside WooCommerce AJAX ?wc-ajax=update_order_review — strictly verified!
		if ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
			$parsed = array();
			parse_str( wp_unslash( $_POST['post_data'] ), $parsed );
			if ( ! empty( $parsed['wcipc_offer_id'] ) ) {
				$posted_oid = intval( $parsed['wcipc_offer_id'] );
				$posted_sig = isset( $parsed['wcipc_offer_sig'] ) ? sanitize_text_field( (string) $parsed['wcipc_offer_sig'] ) : '';
				$verified   = self::verify_posted_offer_id( $posted_oid, $posted_sig );
				if ( $verified > 0 ) {
					self::$active_offer_id = $verified;
					return self::$active_offer_id;
				}
			}
		}

		// 3. Singular page early detection via save-time indexed post meta.
		if ( ! is_admin() && did_action( 'wp' ) && is_singular() ) {
			$page_oid = self::detect_page_offer_id();
			if ( $page_oid > 0 ) {
				self::$active_offer_id = $page_oid;
				return self::$active_offer_id;
			}
		}

		// 4. Fallback to server-side WC session during checkout AJAX only (never trusts browser input).
		if ( wp_doing_ajax() && function_exists( 'WC' ) && WC()->session ) {
			$sess_oid = intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) );
			if ( $sess_oid > 0 ) {
				self::$active_offer_id = $sess_oid;
				return self::$active_offer_id;
			}
		}

		return 0;
	}

	/**
	 * Return checkout settings for a specific offer array (used by Thank You page & previews).
	 */
	public static function get_settings_for_offer( $offer ) {
		if ( is_array( $offer ) && ! empty( $offer['checkout_form'] ) && is_array( $offer['checkout_form'] ) ) {
			return self::merge_with_defaults( $offer['checkout_form'] );
		}
		return self::get_global_settings();
	}

	/**
	 * Retrieve checkout settings for the currently active Offer (or Global Defaults if not an Offer).
	 */
	public static function get_settings() {
		$offer_id = self::resolve_active_offer_id();
		$is_sp    = ( 0 === $offer_id && class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() );
		if ( $is_sp ) {
			$active_pids = WCIPC_Single_Product::get_active_product_ids();
			sort( $active_pids, SORT_NUMERIC );
			$cache_k = 'sp:' . implode( ',', $active_pids );
		} else {
			$cache_k = strval( $offer_id );
		}

		if (
			null !== self::$active_settings_cache &&
			isset( self::$active_settings_cache['key'] ) &&
			self::$active_settings_cache['key'] === $cache_k
		) {
			return self::$active_settings_cache['settings'];
		}

		if ( $is_sp ) {
			$settings = WCIPC_Single_Product::build_customizer_settings();
		} else {
			$settings = self::get_global_settings();

			if ( $offer_id > 0 && class_exists( 'WCIPC_Offers' ) ) {
				$offer = WCIPC_Offers::get( $offer_id );
				if ( $offer && ! empty( $offer['checkout_form'] ) && is_array( $offer['checkout_form'] ) ) {
					$settings = self::merge_with_defaults( $offer['checkout_form'] );
				}
			}
		}

		self::$active_settings_cache = array(
			'key'      => $cache_k,
			'settings' => $settings,
		);

		return $settings;
	}

	/**
	 * Build dynamic Place Order button & brand CSS for a given offer/settings pair.
	 */
	public static function build_button_inline_css( array $settings, $brand_color = '#16a34a', $scope_offer_id = 0 ) {
		$brand  = sanitize_hex_color( $brand_color ) ?: '#16a34a';
		$bg     = sanitize_hex_color( $settings['button_bg_color'] ?? '#16a34a' ) ?: '#16a34a';
		$hover  = sanitize_hex_color( $settings['button_hover_color'] ?? '#15803d' ) ?: '#15803d';
		$color  = sanitize_hex_color( $settings['button_text_color'] ?? '#ffffff' ) ?: '#ffffff';
		$radius = max( 0, min( 50, intval( $settings['button_border_radius'] ?? 10 ) ) );
		$full   = ! empty( $settings['button_full_width'] );
		$align  = isset( $settings['button_align'] ) && in_array( $settings['button_align'], array( 'left', 'center', 'right' ), true )
			? $settings['button_align']
			: 'center';

		$size_map = array(
			'small'  => array( 'pad' => '10px 18px', 'font' => '14px' ),
			'medium' => array( 'pad' => '13px 24px', 'font' => '16px' ),
			'large'  => array( 'pad' => '16px 30px', 'font' => '18px' ),
			'xlarge' => array( 'pad' => '20px 36px', 'font' => '20px' ),
		);
		$size_key = $settings['button_size'] ?? 'large';
		$size_cfg = isset( $size_map[ $size_key ] ) ? $size_map[ $size_key ] : $size_map['large'];

		$selector_root = ( $scope_offer_id > 0 )
			? sprintf( '#custom-direct-checkout-wrapper[data-offer-id="%d"]', intval( $scope_offer_id ) )
			: '#custom-direct-checkout-wrapper';

		if ( $full ) {
			$btn_layout_css = 'width: 100% !important; display: block !important; float: none !important;';
			$wrap_layout_css = '';
		} else {
			if ( 'left' === $align ) {
				$btn_layout_css  = 'width: auto !important; display: inline-flex !important; align-items: center; justify-content: center; float: none !important; margin-left: 0 !important; margin-right: auto !important; align-self: flex-start !important;';
				$wrap_layout_css = 'display: flex !important; flex-direction: column !important; align-items: flex-start !important; text-align: left !important;';
			} elseif ( 'right' === $align ) {
				$btn_layout_css  = 'width: auto !important; display: inline-flex !important; align-items: center; justify-content: center; float: none !important; margin-left: auto !important; margin-right: 0 !important; align-self: flex-end !important;';
				$wrap_layout_css = 'display: flex !important; flex-direction: column !important; align-items: flex-end !important; text-align: right !important;';
			} else {
				$btn_layout_css  = 'width: auto !important; display: inline-flex !important; align-items: center; justify-content: center; float: none !important; margin-left: auto !important; margin-right: auto !important; align-self: center !important;';
				$wrap_layout_css = 'display: flex !important; flex-direction: column !important; align-items: center !important; text-align: center !important;';
			}
		}

		$container_css = '';
		if ( '' !== $wrap_layout_css ) {
			$container_css = sprintf(
				'body.wcipc-custom-checkout-active #payment .form-row.place-order,
				%1$s #payment .form-row.place-order {
					%2$s
				}
				body.wcipc-custom-checkout-active #payment .form-row.place-order .woocommerce-terms-and-conditions-wrapper,
				%1$s #payment .form-row.place-order .woocommerce-terms-and-conditions-wrapper {
					width: 100%%;
					text-align: left;
				}',
				$selector_root,
				$wrap_layout_css
			);
		}

		return sprintf(
			'body.wcipc-custom-checkout-active, %9$s {
				--brand-color: %8$s;
			}
			body.wcipc-custom-checkout-active button#place_order,
			%9$s button#place_order {
				background-color: %1$s !important;
				border-color: %1$s !important;
				color: %2$s !important;
				padding: %3$s !important;
				font-size: %4$s !important;
				font-weight: 700 !important;
				border-radius: %5$dpx !important;
				line-height: 1.3 !important;
				letter-spacing: 0.2px !important;
				visibility: visible !important;
				opacity: 1 !important;
				pointer-events: auto !important;
				box-shadow: 0 4px 14px rgba(0, 0, 0, 0.12) !important;
				transition: background-color 0.2s ease, transform 0.15s ease, box-shadow 0.2s ease !important;
				%6$s
			}
			body.wcipc-custom-checkout-active button#place_order:hover,
			%9$s button#place_order:hover {
				background-color: %7$s !important;
				border-color: %7$s !important;
				color: %2$s !important;
				transform: translateY(-1px);
			}
			%10$s',
			esc_attr( $bg ),
			esc_attr( $color ),
			esc_attr( $size_cfg['pad'] ),
			esc_attr( $size_cfg['font'] ),
			$radius,
			$btn_layout_css,
			esc_attr( $hover ),
			esc_attr( $brand ),
			$selector_root,
			$container_css
		);
	}

	/**
	 * Track whether inline CSS was already printed for a specific offer ID.
	 */
	public static function has_printed_style_for_offer( $offer_id ) {
		return ! empty( self::$printed_style_offers[ intval( $offer_id ) ] );
	}

	public static function mark_style_printed_for_offer( $offer_id ) {
		self::$printed_style_offers[ intval( $offer_id ) ] = true;
	}

	/**
	 * Whether checkout customization should run right now.
	 */
	private function is_customization_active() {
		if ( ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			return false;
		}

		$settings = self::get_settings();
		return ! empty( $settings['enabled'] );
	}

	/**
	 * Remove WooCommerce's checkout privacy policy paragraph hook when Simplified Order Review is enabled.
	 */
	public function maybe_strip_privacy_policy_hook() {
		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return;
		}
		$settings = self::get_settings();
		if ( ! empty( $settings['simplify_order_review'] ) ) {
			remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_checkout_privacy_policy_text', 20 );
		}
	}

	/**
	 * Whether we are currently in a frontend checkout or checkout AJAX context.
	 */
	private function is_checkout_context() {
		if ( null !== $this->is_checkout_ctx_cache ) {
			return $this->is_checkout_ctx_cache;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			$this->is_checkout_ctx_cache = false;
			return false;
		}

		if ( wp_doing_ajax() ) {
			$wc_ajax                     = isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
			$this->is_checkout_ctx_cache = in_array( $wc_ajax, array( 'update_order_review', 'checkout', 'apply_coupon', 'remove_coupon' ), true );
			return $this->is_checkout_ctx_cache;
		}

		$result = function_exists( 'is_checkout' ) && is_checkout();
		if ( did_action( 'wp' ) ) {
			$this->is_checkout_ctx_cache = $result;
		}
		return $result;
	}

	/**
	 * Disable separate shipping address form when "No Shipping Info" is enabled.
	 */
	public function filter_needs_shipping_address( $needs ) {
		if ( ! $this->is_customization_active() ) {
			return $needs;
		}
		$settings = self::get_settings();
		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			return false;
		}
		return $needs;
	}

	public function filter_ship_to_different_checked( $checked ) {
		if ( ! $this->is_customization_active() ) {
			return $checked;
		}
		$settings = self::get_settings();
		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			return false;
		}
		return $checked;
	}

	public function filter_ship_to_destination_option( $pre ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $pre;
		}
		if ( ! $this->is_customization_active() ) {
			return $pre;
		}
		$settings = self::get_settings();
		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			return 'billing_only';
		}
		return $pre;
	}

	public function filter_shipping_cost_requires_address( $pre ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $pre;
		}
		if ( ! $this->is_customization_active() ) {
			return $pre;
		}
		return 'no';
	}

	public function fallback_default_country( $country ) {
		if ( ! $this->is_customization_active() ) {
			return $country;
		}

		if ( empty( $country ) && function_exists( 'WC' ) && WC()->countries ) {
			return WC()->countries->get_base_country();
		}

		return $country;
	}

	/**
	 * Determine whether a guest session has not yet supplied contact/address details or posted this location field.
	 */
	private function is_uninitialized_guest_location( $field_key ) {
		if ( is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->customer ) {
			return false;
		}
		if ( isset( $_POST[ $field_key ] ) ) {
			return false;
		}
		if ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
			$parsed = array();
			parse_str( wp_unslash( $_POST['post_data'] ), $parsed );
			if ( isset( $parsed[ $field_key ] ) && '' !== trim( (string) $parsed[ $field_key ] ) ) {
				return false;
			}
		}
		if (
			'' !== trim( (string) WC()->customer->get_billing_first_name() ) ||
			'' !== trim( (string) WC()->customer->get_billing_phone() ) ||
			'' !== trim( (string) WC()->customer->get_billing_address_1() )
		) {
			return false;
		}
		return true;
	}

	public function ensure_customer_address_defaults() {
		if ( $this->customer_synced || ! $this->is_customization_active() ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->customer || ! WC()->countries ) {
			return;
		}

		$this->customer_synced = true;

		$base_country  = WC()->countries->get_base_country();
		$base_location = array(
			'state'    => (string) WC()->countries->get_base_state(),
			'city'     => (string) WC()->countries->get_base_city(),
			'postcode' => (string) WC()->countries->get_base_postcode(),
		);

		if ( '' === (string) WC()->customer->get_billing_country() && '' !== $base_country ) {
			WC()->customer->set_billing_country( $base_country );
		}
		if ( '' === (string) WC()->customer->get_shipping_country() && '' !== $base_country ) {
			WC()->customer->set_shipping_country( WC()->customer->get_billing_country() ?: $base_country );
		}

		$settings = self::get_settings();
		$billing  = $settings['billing_fields'];

		// Never inject the store's base state/city/postcode (e.g. "Dhaka") onto customer records,
		// and clear stale/store-default values when those fields are disabled or uninitialized for guests.
		foreach ( $base_location as $loc_key => $base_val ) {
			$billing_key  = 'billing_' . $loc_key;
			$shipping_key = 'shipping_' . $loc_key;
			$is_enabled   = ! empty( $billing[ $billing_key ]['enabled'] );
			$cur_bill     = (string) WC()->customer->{"get_{$billing_key}"}();
			$cur_ship     = (string) WC()->customer->{"get_{$shipping_key}"}();

			if ( ! $is_enabled ) {
				if ( '' !== $cur_bill ) {
					WC()->customer->{"set_{$billing_key}"}( '' );
				}
				if ( '' !== $cur_ship ) {
					WC()->customer->{"set_{$shipping_key}"}( '' );
				}
			} elseif (
				'' !== $base_val &&
				$this->is_uninitialized_guest_location( $billing_key ) &&
				$this->is_uninitialized_guest_location( $shipping_key )
			) {
				if ( $cur_bill === $base_val ) {
					WC()->customer->{"set_{$billing_key}"}( '' );
				}
				if ( $cur_ship === $base_val ) {
					WC()->customer->{"set_{$shipping_key}"}( '' );
				}
			}
		}

		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			$addr1 = (string) WC()->customer->get_billing_address_1();
			if ( '' !== $addr1 && (string) WC()->customer->get_shipping_address_1() !== $addr1 ) {
				WC()->customer->set_shipping_address_1( $addr1 );
			}
		}

		if ( ! WC()->customer->has_calculated_shipping() ) {
			WC()->customer->set_calculated_shipping( true );
		}
	}

	public function sync_customer_during_order_review( $post_data ) {
		if ( is_string( $post_data ) && '' !== $post_data ) {
			$posted = array();
			parse_str( $post_data, $posted );

			if ( ! empty( $posted['wcipc_offer_id'] ) ) {
				$verified_oid = self::verify_posted_offer_id( intval( $posted['wcipc_offer_id'] ), isset( $posted['wcipc_offer_sig'] ) ? sanitize_text_field( (string) $posted['wcipc_offer_sig'] ) : '' );
				if ( $verified_oid > 0 ) {
					self::set_active_offer_id( $verified_oid );
				}
			}
		} else {
			$posted = array();
		}

		if ( ! $this->is_customization_active() || ! function_exists( 'WC' ) || ! WC()->customer ) {
			return;
		}

		$this->customer_synced = false;
		$this->ensure_customer_address_defaults();

		if ( ! empty( $posted['billing_address_1'] ) ) {
			$addr1 = sanitize_text_field( wp_unslash( $posted['billing_address_1'] ) );
			if ( (string) WC()->customer->get_billing_address_1() !== $addr1 ) {
				WC()->customer->set_billing_address_1( $addr1 );
				WC()->customer->set_shipping_address_1( $addr1 );
			}
		}

		if ( ! WC()->customer->has_calculated_shipping() ) {
			WC()->customer->set_calculated_shipping( true );
		}
	}

	public function sync_posted_checkout_address( $data ) {
		self::resolve_active_offer_id();

		if ( ! $this->is_customization_active() || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return $data;
		}

		$settings     = self::get_settings();
		$billing      = $settings['billing_fields'];
		$base_country = WC()->countries->get_base_country();

		if ( empty( $data['billing_country'] ) && '' !== $base_country ) {
			$data['billing_country'] = $base_country;
		}

		foreach ( array( 'state', 'city', 'postcode' ) as $loc_key ) {
			$billing_key = 'billing_' . $loc_key;
			if ( empty( $billing[ $billing_key ]['enabled'] ) ) {
				$data[ $billing_key ]           = '';
				$data[ 'shipping_' . $loc_key ] = '';
			}
		}

		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			$data['ship_to_different_address'] = 0;
			$mirror_keys                       = array( 'first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode' );
			foreach ( $mirror_keys as $mk ) {
				if ( isset( $data[ 'billing_' . $mk ] ) && '' !== (string) $data[ 'billing_' . $mk ] ) {
					$data[ 'shipping_' . $mk ] = $data[ 'billing_' . $mk ];
				} elseif ( in_array( $mk, array( 'city', 'state', 'postcode' ), true ) && empty( $billing[ 'billing_' . $mk ]['enabled'] ) ) {
					$data[ 'shipping_' . $mk ] = '';
				}
			}
			if ( empty( $data['shipping_country'] ) && '' !== $base_country ) {
				$data['shipping_country'] = $base_country;
			}
		}

		if ( WC()->customer ) {
			if ( ! empty( $data['billing_country'] ) ) {
				WC()->customer->set_billing_country( $data['billing_country'] );
				WC()->customer->set_shipping_country( $data['shipping_country'] ?? $data['billing_country'] );
			}
			if ( ! empty( $data['billing_address_1'] ) ) {
				WC()->customer->set_billing_address_1( $data['billing_address_1'] );
				WC()->customer->set_shipping_address_1( $data['shipping_address_1'] ?? $data['billing_address_1'] );
			}
			foreach ( array( 'state', 'city', 'postcode' ) as $loc_key ) {
				if ( empty( $billing[ 'billing_' . $loc_key ]['enabled'] ) ) {
					WC()->customer->{"set_billing_{$loc_key}"}( '' );
					WC()->customer->{"set_shipping_{$loc_key}"}( '' );
				}
			}
			WC()->customer->set_calculated_shipping( true );
			$this->customer_synced = true;
		}

		return $data;
	}

	/**
	 * Reset per-render package marker state before WooCommerce renders shipping rows.
	 */
	public function reset_free_shipping_marker_state() {
		self::$marked_free_packages = array();
	}

	/**
	 * Check whether a WooCommerce shipping package has 0 shipping charge across ALL available rates
	 * (e.g., Free Shipping shipping class with 0 cost or free_shipping-only package).
	 * Returns false if ANY available rate in the package charges > 0 (for example, when a paid-shipping
	 * main or upsell product is combined in the cart with a free-shipping product).
	 *
	 * @param array $package WooCommerce shipping package array.
	 * @return bool
	 */
	public static function is_package_shipping_free( $package ) {
		if ( ! is_array( $package ) || empty( $package['rates'] ) || ! is_array( $package['rates'] ) ) {
			return false;
		}

		$has_any_rate = false;
		foreach ( $package['rates'] as $rate ) {
			if ( ! ( $rate instanceof WC_Shipping_Rate ) ) {
				continue;
			}
			$has_any_rate = true;
			$cost         = floatval( $rate->get_cost() );
			$taxes        = $rate->get_taxes();
			$tax_total    = is_array( $taxes ) ? array_sum( array_map( 'floatval', $taxes ) ) : 0.0;

			if ( ( $cost + $tax_total ) > 0.0001 ) {
				return false;
			}
		}

		return (bool) apply_filters( 'wcipc_is_package_shipping_free', $has_any_rate, $package );
	}

	/**
	 * Check whether ALL shipping packages in the current cart have 0 shipping charge.
	 *
	 * @return bool
	 */
	public static function is_cart_shipping_free() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->shipping() ) {
			return false;
		}
		if ( ! WC()->cart->needs_shipping() ) {
			return true;
		}

		$packages = WC()->shipping()->get_packages();
		if ( empty( $packages ) || ! is_array( $packages ) ) {
			return false;
		}

		$has_pkg = false;
		foreach ( $packages as $package ) {
			if ( empty( $package['rates'] ) || ! is_array( $package['rates'] ) ) {
				continue;
			}
			$has_pkg = true;
			if ( ! self::is_package_shipping_free( $package ) ) {
				return false;
			}
		}

		return $has_pkg;
	}

	/**
	 * Output a zero-footprint hidden marker inside the Shipment row when EVERY available shipping
	 * option for that package costs 0 (Free Shipping). Keeps WooCommerce's native shipping_method
	 * inputs intact in the form for clean order submission while hiding the UI row with zero FOUC.
	 */
	public function render_free_shipping_row_marker( $method, $index ) {
		if ( ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			return;
		}
		if ( ! $this->is_checkout_context() && empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return;
		}

		$pkg_idx = intval( $index );
		if ( isset( self::$marked_free_packages[ $pkg_idx ] ) ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
			return;
		}

		$packages = WC()->shipping()->get_packages();
		if ( empty( $packages[ $pkg_idx ] ) ) {
			return;
		}

		self::$marked_free_packages[ $pkg_idx ] = true;

		if ( self::is_package_shipping_free( $packages[ $pkg_idx ] ) ) {
			echo '<span class="wcipc-free-ship-marker" data-wcipc-free-pkg="' . esc_attr( $pkg_idx ) . '" hidden aria-hidden="true"></span>';
		}
	}

	/**
	 * Add `wcipc-free-shipping-row` class onto zero-cost Shipment `<tr>` rows inside WooCommerce's
	 * `?wc-ajax=update_order_review` HTML fragment for instant, flicker-free show/hide across all browsers
	 * (including older WebViews without CSS `:has()`) when customers switch products or toggle upsells.
	 */
	public function filter_order_review_free_shipping_fragment( $fragments ) {
		if ( ! is_array( $fragments ) || empty( $fragments['.woocommerce-checkout-review-order-table'] ) ) {
			return $fragments;
		}
		if ( ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			return $fragments;
		}

		$html         = (string) $fragments['.woocommerce-checkout-review-order-table'];
		$has_markers  = ( false !== strpos( $html, 'wcipc-free-ship-marker' ) );
		$fallback_all = ( ! $has_markers && self::is_cart_shipping_free() );

		if ( ! $has_markers && ! $fallback_all ) {
			return $fragments;
		}

		$updated = preg_replace_callback(
			'/<tr\b([^>]*class=["\'][^"\']*woocommerce-shipping-totals[^"\']*["\'][^>]*)>(.*?)<\/tr>/is',
			function ( $m ) use ( $has_markers, $fallback_all ) {
				$should_hide = $fallback_all || ( $has_markers && false !== strpos( $m[2], 'wcipc-free-ship-marker' ) );
				if ( ! $should_hide || false !== strpos( $m[1], 'wcipc-free-shipping-row' ) ) {
					return $m[0];
				}
				$attrs = preg_replace(
					'/class=(["\'])([^"\']*)\1/i',
					'class=$1$2 wcipc-free-shipping-row$1',
					$m[1],
					1
				);
				return '<tr' . $attrs . '>' . $m[2] . '</tr>';
			},
			$html
		);

		if ( is_string( $updated ) && '' !== $updated ) {
			$fragments['.woocommerce-checkout-review-order-table'] = $updated;
		}

		return $fragments;
	}

	/**
	 * Direct WooCommerce hook for the Shipping / Shipment package row label in Order Review.
	 * Fixes custom Shipping label not updating because WC uses _nx() + woocommerce_shipping_package_name.
	 */
	public function filter_shipping_package_name( $package_name, $i = 0, $package = array() ) {
		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $package_name;
		}

		$settings     = self::get_settings();
		$custom_label = isset( $settings['label_shipping'] ) ? trim( (string) $settings['label_shipping'] ) : '';

		if ( '' !== $custom_label ) {
			return ( intval( $i ) > 0 ) ? $custom_label . ' ' . ( intval( $i ) + 1 ) : $custom_label;
		}

		return $package_name;
	}

	/**
	 * Fast O(1) gettext_woocommerce override.
	 */
	public function filter_checkout_texts_wc( $translated, $text ) {
		if ( ! isset( self::$tracked_strings[ $text ] ) ) {
			return $translated;
		}

		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $translated;
		}

		$settings    = self::get_settings();
		$setting_key = self::$tracked_strings[ $text ];
		$custom_val  = isset( $settings[ $setting_key ] ) ? trim( (string) $settings[ $setting_key ] ) : '';

		return '' !== $custom_val ? $custom_val : $translated;
	}

	/**
	 * Fast O(1) gettext_with_context_woocommerce override (covers _x('Shipping', ...), _x('Shipment', ...)).
	 */
	public function filter_checkout_texts_with_context( $translated, $text, $context ) {
		if ( ! isset( self::$tracked_strings[ $text ] ) ) {
			return $translated;
		}

		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $translated;
		}

		$settings    = self::get_settings();
		$setting_key = self::$tracked_strings[ $text ];
		$custom_val  = isset( $settings[ $setting_key ] ) ? trim( (string) $settings[ $setting_key ] ) : '';

		return '' !== $custom_val ? $custom_val : $translated;
	}

	/**
	 * Fast O(1) ngettext_with_context_woocommerce override (covers _nx('Shipping', 'Shipping %d', ..., 'shipping packages')).
	 */
	public function filter_checkout_ntexts_with_context( $translated, $single, $plural, $number, $context ) {
		if ( 'Shipping' !== $single && 'Shipment' !== $single ) {
			return $translated;
		}

		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $translated;
		}

		$settings     = self::get_settings();
		$custom_label = isset( $settings['label_shipping'] ) ? trim( (string) $settings['label_shipping'] ) : '';

		if ( '' !== $custom_label ) {
			return ( intval( $number ) > 1 ) ? $custom_label . ' ' . intval( $number ) : $custom_label;
		}

		return $translated;
	}

	public function filter_gateway_title( $title, $gateway_id ) {
		if ( 'cod' !== $gateway_id || ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $title;
		}
		$settings = self::get_settings();
		if ( '' !== trim( (string) $settings['cod_title'] ) ) {
			return $settings['cod_title'];
		}
		return $title;
	}

	public function filter_gateway_description( $description, $gateway_id ) {
		if ( 'cod' !== $gateway_id || ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $description;
		}
		$settings = self::get_settings();
		if ( '' !== trim( (string) $settings['cod_description'] ) ) {
			return $settings['cod_description'];
		}
		return $description;
	}

	public function filter_default_address_fields( $address_fields ) {
		if ( ! $this->is_customization_active() ) {
			return $address_fields;
		}

		$settings = self::get_settings();
		$billing  = $settings['billing_fields'];

		$map = array(
			'first_name' => 'billing_first_name',
			'last_name'  => 'billing_last_name',
			'company'    => 'billing_company',
			'country'    => 'billing_country',
			'address_1'  => 'billing_address_1',
			'address_2'  => 'billing_address_2',
			'city'       => 'billing_city',
			'state'      => 'billing_state',
			'postcode'   => 'billing_postcode',
		);

		foreach ( $map as $short_key => $billing_key ) {
			if ( ! isset( $address_fields[ $short_key ], $billing[ $billing_key ] ) ) {
				continue;
			}

			$cfg = $billing[ $billing_key ];
			if ( empty( $cfg['enabled'] ) ) {
				$address_fields[ $short_key ]['required'] = false;
			} else {
				$address_fields[ $short_key ]['required'] = ! empty( $cfg['required'] );
				if ( '' !== trim( (string) $cfg['label'] ) ) {
					$address_fields[ $short_key ]['label'] = $cfg['label'];
				}
				if ( '' !== trim( (string) $cfg['placeholder'] ) ) {
					$address_fields[ $short_key ]['placeholder'] = $cfg['placeholder'];
				}
				$address_fields[ $short_key ]['priority'] = intval( $cfg['priority'] );
			}
		}

		return $address_fields;
	}

	public function filter_country_locale( $locales ) {
		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $locales;
		}

		$offer_id = self::resolve_active_offer_id();
		if ( null !== $this->locale_cache && isset( $this->locale_cache['offer_id'] ) && $this->locale_cache['offer_id'] === $offer_id ) {
			return $this->locale_cache['locales'];
		}

		$settings = self::get_settings();
		$billing  = $settings['billing_fields'];

		$map = array(
			'first_name' => 'billing_first_name',
			'last_name'  => 'billing_last_name',
			'company'    => 'billing_company',
			'address_1'  => 'billing_address_1',
			'address_2'  => 'billing_address_2',
			'city'       => 'billing_city',
			'state'      => 'billing_state',
			'postcode'   => 'billing_postcode',
		);

		$overrides = array();
		foreach ( $map as $short_key => $billing_key ) {
			if ( ! isset( $billing[ $billing_key ] ) ) {
				continue;
			}
			$cfg = $billing[ $billing_key ];
			if ( empty( $cfg['enabled'] ) ) {
				$overrides[ $short_key ] = array(
					'required' => false,
					'hidden'   => true,
				);
			} else {
				$rule = array(
					'required' => ! empty( $cfg['required'] ),
					'hidden'   => false,
				);
				if ( '' !== trim( (string) $cfg['label'] ) ) {
					$rule['label'] = $cfg['label'];
				}
				if ( '' !== trim( (string) $cfg['placeholder'] ) ) {
					$rule['placeholder'] = $cfg['placeholder'];
				}
				$overrides[ $short_key ] = $rule;
			}
		}

		if ( empty( $overrides ) ) {
			$this->locale_cache = array(
				'offer_id' => $offer_id,
				'locales'  => $locales,
			);
			return $locales;
		}

		foreach ( $locales as $country_code => &$rules ) {
			foreach ( $overrides as $short_key => $rule ) {
				$rules[ $short_key ] = isset( $rules[ $short_key ] ) && is_array( $rules[ $short_key ] )
					? array_merge( $rules[ $short_key ], $rule )
					: $rule;
			}
		}
		unset( $rules );

		$this->locale_cache = array(
			'offer_id' => $offer_id,
			'locales'  => $locales,
		);
		return $locales;
	}

	public function filter_order_notes_enabled( $enabled ) {
		if ( ! $this->is_customization_active() ) {
			return $enabled;
		}

		$settings = self::get_settings();
		if ( ! empty( $settings['hide_additional_info'] ) ) {
			return false;
		}

		return $enabled;
	}

	public static function parse_custom_options( $raw_options ) {
		$raw_options = str_replace( array( "\r\n", "\r" ), "\n", (string) $raw_options );
		$items       = strpos( $raw_options, "\n" ) !== false
			? explode( "\n", $raw_options )
			: explode( ',', $raw_options );

		$parsed = array();
		foreach ( $items as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}

			if ( strpos( $item, '|' ) !== false ) {
				list( $icon, $label ) = array_map( 'trim', explode( '|', $item, 2 ) );
				if ( '' === $label ) {
					$label = $icon;
					$icon  = '';
				}
			} else {
				$icon  = '';
				$label = $item;
			}

			$parsed[ $label ] = array(
				'icon'  => $icon,
				'label' => $label,
			);
		}

		return $parsed;
	}

	public function filter_checkout_fields( $fields ) {
		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return $fields;
		}

		$offer_id = self::resolve_active_offer_id();
		$is_sp    = ( 0 === $offer_id && class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() );
		$b_keys   = ( isset( $fields['billing'] ) && is_array( $fields['billing'] ) ) ? implode( ',', array_keys( $fields['billing'] ) ) : '';
		if ( $is_sp ) {
			$active_pids = WCIPC_Single_Product::get_active_product_ids();
			sort( $active_pids, SORT_NUMERIC );
			$sp_tag = 'sp:' . implode( ',', $active_pids );
		} else {
			$sp_tag = strval( $offer_id );
		}
		$cache_k = $sp_tag . '|' . md5( $b_keys );
		if ( isset( $this->checkout_fields_cache[ $cache_k ] ) ) {
			$cached              = $fields;
			$cached['billing']   = $this->checkout_fields_cache[ $cache_k ]['billing'];
			if ( $this->checkout_fields_cache[ $cache_k ]['hide_shipping'] ) {
				$cached['shipping'] = array();
			}
			if ( $this->checkout_fields_cache[ $cache_k ]['hide_order_comments'] && isset( $cached['order']['order_comments'] ) ) {
				unset( $cached['order']['order_comments'] );
			}
			return $cached;
		}

		$settings = self::get_settings();
		$billing  = $settings['billing_fields'];

		if ( ! empty( $settings['hide_shipping_info'] ) ) {
			$fields['shipping'] = array();
		}

		if ( ! empty( $settings['hide_additional_info'] ) && isset( $fields['order']['order_comments'] ) ) {
			unset( $fields['order']['order_comments'] );
		}

		foreach ( $billing as $key => $cfg ) {
			if ( ! isset( $fields['billing'][ $key ] ) ) {
				continue;
			}

			if ( empty( $cfg['enabled'] ) ) {
				unset( $fields['billing'][ $key ] );
				continue;
			}

			$fields['billing'][ $key ]['required'] = ! empty( $cfg['required'] );
			$fields['billing'][ $key ]['priority'] = intval( $cfg['priority'] );

			if ( '' !== trim( (string) $cfg['label'] ) ) {
				$fields['billing'][ $key ]['label'] = $cfg['label'];
			}

			if ( '' !== trim( (string) $cfg['placeholder'] ) ) {
				$fields['billing'][ $key ]['placeholder'] = $cfg['placeholder'];
			}

			$classes = isset( $fields['billing'][ $key ]['class'] ) && is_array( $fields['billing'][ $key ]['class'] )
				? $fields['billing'][ $key ]['class']
				: array();

			$classes = array_values( array_diff( $classes, array( 'form-row-wide', 'form-row-first', 'form-row-last', 'wcipc-width-full', 'wcipc-width-half' ) ) );

			if ( 'half' === ( $cfg['width'] ?? 'full' ) ) {
				$classes[] = 'wcipc-width-half';
			} else {
				$classes[] = 'form-row-wide';
				$classes[] = 'wcipc-width-full';
			}

			$fields['billing'][ $key ]['class'] = $classes;
		}

		$custom_priority = 120;
		foreach ( $settings['custom_fields'] as $cf ) {
			if ( empty( $cf['key'] ) || empty( $cf['label'] ) ) {
				continue;
			}

			$field_key        = sanitize_key( $cf['key'] );
			$type             = isset( $cf['type'] ) ? $cf['type'] : 'text';
			$width            = isset( $cf['width'] ) && 'half' === $cf['width'] ? 'half' : 'full';
			$required         = ! empty( $cf['required'] );
			$priority         = ! empty( $cf['priority'] ) ? intval( $cf['priority'] ) : $custom_priority;
			$custom_priority += 10;

			$classes = array( 'wcipc-custom-field' );
			if ( 'half' === $width ) {
				$classes[] = 'wcipc-width-half';
			} else {
				$classes[] = 'form-row-wide';
				$classes[] = 'wcipc-width-full';
			}

			$crm_target = self::resolve_crm_field_target( $cf );
			$field_args = array(
				'type'              => $type,
				'label'             => $cf['label'],
				'placeholder'       => isset( $cf['placeholder'] ) ? $cf['placeholder'] : '',
				'required'          => $required,
				'class'             => $classes,
				'priority'          => $priority,
				'custom_attributes' => array(
					'data-wcipc-crm-key' => '' !== $crm_target ? $crm_target : 'none',
				),
			);

			if ( in_array( $type, array( 'select', 'radio', 'wcipc_radio_icon' ), true ) ) {
				$parsed = self::parse_custom_options( isset( $cf['options'] ) ? $cf['options'] : '' );
				if ( empty( $parsed ) ) {
					continue;
				}

				$resolved_default = self::resolve_custom_field_default( $cf, $parsed );
				if ( '' !== $resolved_default ) {
					$field_args['default'] = $resolved_default;
				}

				if ( 'select' === $type ) {
					$select_options = array();
					// Only add an empty "Select an option…" item when no default value is specified.
					if ( '' === $resolved_default ) {
						$select_options[''] = ! empty( $cf['placeholder'] ) ? $cf['placeholder'] : __( 'Select an option…', 'funnelcrafts' );
					}
					foreach ( $parsed as $val => $opt ) {
						$select_options[ $val ] = ( '' !== $opt['icon'] ? $opt['icon'] . ' ' : '' ) . $opt['label'];
					}
					$field_args['options'] = $select_options;
				} elseif ( 'radio' === $type ) {
					$radio_options = array();
					foreach ( $parsed as $val => $opt ) {
						$radio_options[ $val ] = ( '' !== $opt['icon'] ? $opt['icon'] . ' ' : '' ) . $opt['label'];
					}
					$field_args['options'] = $radio_options;
					$field_args['class'][] = 'wcipc-standard-radio';
				} else {
					$field_args['options'] = $parsed;
					$field_args['class'][] = 'wcipc-radio-icon-row';
				}
			} else {
				$resolved_default = self::resolve_custom_field_default( $cf );
				if ( '' !== $resolved_default ) {
					$field_args['default'] = $resolved_default;
				}
			}

			$fields['billing'][ $field_key ] = $field_args;
		}

		if ( ! empty( $fields['billing'] ) ) {
			uasort(
				$fields['billing'],
				function ( $a, $b ) {
					$pa = isset( $a['priority'] ) ? intval( $a['priority'] ) : 50;
					$pb = isset( $b['priority'] ) ? intval( $b['priority'] ) : 50;
					return $pa <=> $pb;
				}
			);

			$half_index = 0;
			foreach ( $fields['billing'] as $k => $f ) {
				$cls = isset( $f['class'] ) && is_array( $f['class'] ) ? $f['class'] : array();
				if ( in_array( 'wcipc-width-half', $cls, true ) ) {
					$cls[] = ( 0 === $half_index % 2 ) ? 'form-row-first' : 'form-row-last';
					$half_index++;
				} else {
					$half_index = 0;
				}
				$fields['billing'][ $k ]['class'] = array_values( array_unique( $cls ) );
			}
		}

		if ( isset( $cache_k ) ) {
			$this->checkout_fields_cache[ $cache_k ] = array(
				'billing'             => isset( $fields['billing'] ) && is_array( $fields['billing'] ) ? $fields['billing'] : array(),
				'hide_shipping'       => ! empty( $settings['hide_shipping_info'] ),
				'hide_order_comments' => ! empty( $settings['hide_additional_info'] ),
			);
		}

		return $fields;
	}


	/**
	 * Match a configured custom field default value cleanly against parsed options (or return raw string for text/textarea).
	 */
	public static function resolve_custom_field_default( array $cf, array $parsed_options = array() ) {
		$raw_default = isset( $cf['default'] ) ? trim( (string) $cf['default'] ) : '';
		if ( '' === $raw_default ) {
			return '';
		}

		$type = isset( $cf['type'] ) ? $cf['type'] : 'text';
		if ( ! in_array( $type, array( 'select', 'radio', 'wcipc_radio_icon' ), true ) ) {
			return $raw_default;
		}

		if ( empty( $parsed_options ) ) {
			$parsed_options = self::parse_custom_options( isset( $cf['options'] ) ? $cf['options'] : '' );
		}

		if ( isset( $parsed_options[ $raw_default ] ) ) {
			return $raw_default;
		}

		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw_default, 'UTF-8' ) : strtolower( $raw_default );
		foreach ( $parsed_options as $opt_key => $opt_data ) {
			$cmp_key   = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $opt_key, 'UTF-8' ) : strtolower( (string) $opt_key );
			$full_text = trim( ( '' !== ( $opt_data['icon'] ?? '' ) ? $opt_data['icon'] . ' ' : '' ) . ( $opt_data['label'] ?? '' ) );
			$cmp_full  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $full_text, 'UTF-8' ) : strtolower( $full_text );
			if ( $cmp_key === $needle || $cmp_full === $needle ) {
				return (string) $opt_key;
			}
		}

		return '';
	}

	/**
	 * Prevent store base state/city/postcode (e.g. "Dhaka") from pre-filling checkout fields
	 * when disabled or before a guest has provided an address.
	 */
	public function filter_checkout_location_value( $value, $input ) {
		if ( null !== $value || isset( $_POST[ $input ] ) ) {
			return $value;
		}

		if ( ! preg_match( '/^(?:billing|shipping)_(state|city|postcode)$/', (string) $input, $m ) ) {
			return $value;
		}

		if ( ! $this->is_customization_active() ) {
			return $value;
		}

		$loc_key     = $m[1];
		$billing_key = 'billing_' . $loc_key;
		$settings    = self::get_settings();
		$billing     = $settings['billing_fields'];

		if ( empty( $billing[ $billing_key ]['enabled'] ) ) {
			return '';
		}

		if (
			function_exists( 'WC' ) &&
			WC()->customer &&
			WC()->countries &&
			$this->is_uninitialized_guest_location( 'billing_' . $loc_key ) &&
			$this->is_uninitialized_guest_location( 'shipping_' . $loc_key )
		) {
			$base_val = (string) WC()->countries->{"get_base_{$loc_key}"}();
			$cust_val = (string) WC()->customer->{"get_{$input}"}();
			if ( '' !== $base_val && $cust_val === $base_val ) {
				return '';
			}
		}

		return $value;
	}

	/**
	 * Ensure configured default values pre-select/pre-fill custom checkout fields for both guests & logged-in users.
	 */
	public function filter_custom_field_default_value( $value, $input ) {
		if ( null !== $value && '' !== (string) $value ) {
			return $value;
		}

		if ( isset( $_POST[ $input ] ) ) {
			return $value;
		}

		if ( ! $this->is_customization_active() ) {
			return $value;
		}

		$settings = self::get_settings();
		if ( empty( $settings['custom_fields'] ) || ! is_array( $settings['custom_fields'] ) ) {
			return $value;
		}

		foreach ( $settings['custom_fields'] as $cf ) {
			if ( empty( $cf['key'] ) || sanitize_key( $cf['key'] ) !== $input ) {
				continue;
			}
			$resolved = self::resolve_custom_field_default( $cf );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}

		return $value;
	}

	public function render_radio_icon_field( $field, $key, $args, $value ) {
		$required_html = ! empty( $args['required'] )
			? '&nbsp;<abbr class="required" title="' . esc_attr__( 'required', 'funnelcrafts' ) . '">*</abbr>'
			: '&nbsp;<span class="optional">(' . esc_html__( 'optional', 'funnelcrafts' ) . ')</span>';

		$container_classes = isset( $args['class'] ) && is_array( $args['class'] ) ? $args['class'] : array();
		if ( ! empty( $args['required'] ) ) {
			$container_classes[] = 'validate-required';
		}

		$options = isset( $args['options'] ) && is_array( $args['options'] ) ? $args['options'] : array();
		if ( '' === (string) $value && ! empty( $args['default'] ) && isset( $options[ $args['default'] ] ) ) {
			$value = (string) $args['default'];
		} elseif ( '' === (string) $value && ! empty( $options ) && ! empty( $args['required'] ) ) {
			$keys  = array_keys( $options );
			$value = $keys[0];
		}

		$crm_attr = isset( $args['custom_attributes']['data-wcipc-crm-key'] )
			? sanitize_key( (string) $args['custom_attributes']['data-wcipc-crm-key'] )
			: 'none';

		ob_start();
		?>
		<p class="form-row <?php echo esc_attr( implode( ' ', $container_classes ) ); ?>" id="<?php echo esc_attr( $key ); ?>_field" data-priority="<?php echo esc_attr( $args['priority'] ?? '' ); ?>" data-wcipc-crm-key="<?php echo esc_attr( $crm_attr ); ?>">
			<?php if ( ! empty( $args['label'] ) ) : ?>
				<label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $args['label'] ) . wp_kses( $required_html, array( 'abbr' => array( 'class' => true, 'title' => true ), 'span' => array( 'class' => true ) ) ); ?></label>
			<?php endif; ?>
			<span class="woocommerce-input-wrapper wcipc-radio-icon-grid">
				<?php
				$i = 0;
				foreach ( $options as $opt_val => $opt_data ) :
					$i++;
					$icon     = is_array( $opt_data ) && isset( $opt_data['icon'] ) ? $opt_data['icon'] : '';
					$label    = is_array( $opt_data ) && isset( $opt_data['label'] ) ? $opt_data['label'] : (string) $opt_data;
					$input_id = $key . '_' . $i;
					$checked  = ( (string) $value === (string) $opt_val );
					?>
					<label class="wcipc-radio-icon-card <?php echo $checked ? 'is-checked' : ''; ?>" for="<?php echo esc_attr( $input_id ); ?>">
						<input
							type="radio"
							class="input-radio wcipc-radio-icon-input"
							name="<?php echo esc_attr( $key ); ?>"
							id="<?php echo esc_attr( $input_id ); ?>"
							value="<?php echo esc_attr( $opt_val ); ?>"
							data-wcipc-crm-key="<?php echo esc_attr( $crm_attr ); ?>"
							<?php checked( $checked ); ?>
						>
						<?php if ( '' !== $icon ) : ?>
							<span class="wcipc-radio-icon-symbol" aria-hidden="true"><?php echo esc_html( $icon ); ?></span>
						<?php else : ?>
							<span class="wcipc-radio-icon-dot" aria-hidden="true"></span>
						<?php endif; ?>
						<span class="wcipc-radio-icon-label"><?php echo esc_html( $label ); ?></span>
					</label>
				<?php endforeach; ?>
			</span>
		</p>
		<?php
		return ob_get_clean();
	}

	/**
	 * Shared strict sanitizer & option-allowlist verifier for custom checkout fields (S3).
	 */
	private static function sanitize_and_validate_custom_value( array $cf, $raw ) {
		$type = isset( $cf['type'] ) ? (string) $cf['type'] : 'text';
		$val  = ( 'textarea' === $type )
			? trim( sanitize_textarea_field( (string) $raw ) )
			: trim( sanitize_text_field( (string) $raw ) );

		// Enforce strict length limits.
		$max_len = ( 'textarea' === $type ) ? 1000 : 200;
		$len     = function_exists( 'mb_strlen' ) ? mb_strlen( $val, 'UTF-8' ) : strlen( $val );
		if ( $len > $max_len ) {
			return array(
				'valid' => false,
				'error' => sprintf(
					/* translators: 1: field label, 2: max characters */
					__( '%1$s must not exceed %2$d characters.', 'funnelcrafts' ),
					'<strong>' . esc_html( $cf['label'] ) . '</strong>',
					$max_len
				),
				'value' => '',
			);
		}

		// Enforce required for EVERY field type (select, radio, wcipc_radio_icon, text, textarea).
		if ( '' === $val ) {
			if ( ! empty( $cf['required'] ) ) {
				return array(
					'valid' => false,
					'error' => sprintf(
						/* translators: %s: field label */
						__( '%s is a required field.', 'funnelcrafts' ),
						'<strong>' . esc_html( $cf['label'] ) . '</strong>'
					),
					'value' => '',
				);
			}
			return array( 'valid' => true, 'error' => '', 'value' => '' );
		}

		// For option-based fields, verify submitted value exists among the offer's defined options (S3).
		if ( in_array( $type, array( 'select', 'radio', 'wcipc_radio_icon' ), true ) ) {
			$parsed = self::parse_custom_options( isset( $cf['options'] ) ? $cf['options'] : '' );
			if ( ! isset( $parsed[ $val ] ) ) {
				return array(
					'valid' => false,
					'error' => sprintf(
						/* translators: %s: field label */
						__( 'Please select a valid option for %s.', 'funnelcrafts' ),
						'<strong>' . esc_html( $cf['label'] ) . '</strong>'
					),
					'value' => '',
				);
			}
		}

		return array( 'valid' => true, 'error' => '', 'value' => $val );
	}

	public function validate_custom_fields() {
		self::resolve_active_offer_id();

		if ( ! $this->is_customization_active() ) {
			return;
		}

		$settings = self::get_settings();
		foreach ( $settings['custom_fields'] as $cf ) {
			if ( empty( $cf['key'] ) || empty( $cf['label'] ) ) {
				continue;
			}

			$key    = sanitize_key( $cf['key'] );
			$raw    = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
			$result = self::sanitize_and_validate_custom_value( $cf, $raw );

			if ( ! $result['valid'] && '' !== $result['error'] ) {
				// Avoid duplicate notice if WooCommerce already added the exact required error for standard billing fields.
				if ( ! wc_has_notice( $result['error'], 'error' ) ) {
					wc_add_notice( $result['error'], 'error' );
				}
			}
		}
	}

	public function save_custom_fields_to_order( $order, $data ) {
		self::resolve_active_offer_id();

		if ( ! $this->is_customization_active() ) {
			return;
		}

		$settings    = self::get_settings();
		$saved_meta  = array();
		$crm_buckets = array(
			'size'       => array(),
			'color'      => array(),
			'color_note' => array(),
		);

		foreach ( $settings['custom_fields'] as $cf ) {
			if ( empty( $cf['key'] ) || empty( $cf['label'] ) ) {
				continue;
			}

			$key = sanitize_key( $cf['key'] );
			$raw = isset( $data[ $key ] ) ? $data[ $key ] : ( isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '' );
			$res = self::sanitize_and_validate_custom_value( $cf, $raw );

			if ( $res['valid'] && '' !== $res['value'] ) {
				$crm_target = self::resolve_crm_field_target( $cf );
				$order->update_meta_data( '_' . $key, $res['value'] );
				$saved_meta[] = array(
					'label'   => $cf['label'],
					'value'   => $res['value'],
					'crm_key' => $crm_target,
				);
				if ( '' !== $crm_target && isset( $crm_buckets[ $crm_target ] ) ) {
					$crm_buckets[ $crm_target ][] = $res['value'];
				}
			}
		}

		if ( ! empty( $saved_meta ) ) {
			$order->update_meta_data( '_wcipc_custom_fields_meta', $saved_meta );
		}

		$crm_meta_map = array(
			'size'       => self::CRM_META_SIZE,
			'color'      => self::CRM_META_COLOR,
			'color_note' => self::CRM_META_COLOR_NOTE,
		);
		foreach ( $crm_meta_map as $bucket_key => $meta_key ) {
			if ( empty( $crm_buckets[ $bucket_key ] ) ) {
				continue;
			}
			$existing_val = trim( (string) $order->get_meta( $meta_key, true ) );
			if ( '' === $existing_val ) {
				$joined = implode( ', ', array_values( array_unique( $crm_buckets[ $bucket_key ] ) ) );
				$order->update_meta_data( $meta_key, $joined );
			}
		}
	}

	/**
	 * Populate CRM Size / Color / Color Note order meta from line-item variation attributes when not already filled
	 * by custom checkout fields, ensuring both variable products and custom checkout fields sync cleanly to CRM.
	 */
	public function sync_crm_order_meta( $order, $data = array() ) {
		if ( ! ( $order instanceof WC_Order ) || ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			return false;
		}

		$cur_size       = trim( (string) $order->get_meta( self::CRM_META_SIZE, true ) );
		$cur_color      = trim( (string) $order->get_meta( self::CRM_META_COLOR, true ) );
		$cur_color_note = trim( (string) $order->get_meta( self::CRM_META_COLOR_NOTE, true ) );

		if ( '' !== $cur_size && '' !== $cur_color && '' !== $cur_color_note ) {
			return false;
		}

		$var_sizes       = array();
		$var_colors      = array();
		$var_color_notes = array();
		$var_others      = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! ( $item instanceof WC_Order_Item_Product ) ) {
				continue;
			}
			$var_id  = $item->get_variation_id();
			$prod_id = $item->get_product_id();
			if ( $var_id <= 0 ) {
				continue;
			}

			$parent_prod      = $prod_id > 0 ? wc_get_product( $prod_id ) : null;
			$found_item_attrs = false;

			foreach ( $item->get_meta_data() as $md ) {
				$d = $md->get_data();
				$k = isset( $d['key'] ) ? (string) $d['key'] : '';
				$v = isset( $d['value'] ) ? $d['value'] : '';
				if ( '' === $k || '_' === $k[0] || 'Size / Color' === $k || ! is_string( $v ) || '' === trim( $v ) ) {
					continue;
				}
				$found_item_attrs = true;
				$attr_label       = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $k, $parent_prod ?: '' ) : $k;
				$target           = self::classify_crm_field_target( $attr_label, $k );
				$clean_v          = sanitize_text_field( trim( $v ) );
				if ( '' === $clean_v ) {
					continue;
				}
				if ( 'color_note' === $target ) {
					$var_color_notes[] = $clean_v;
				} elseif ( 'color' === $target ) {
					$var_colors[] = $clean_v;
				} elseif ( 'size' === $target ) {
					$var_sizes[] = $clean_v;
				} else {
					$var_others[] = $clean_v;
				}
			}

			if ( ! $found_item_attrs ) {
				$var_prod = wc_get_product( $var_id );
				if ( $var_prod && $var_prod->is_type( 'variation' ) ) {
					foreach ( $var_prod->get_variation_attributes( false ) as $ak => $av ) {
						$av = trim( (string) $av );
						if ( '' === $av ) {
							continue;
						}
						$attr_label = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $ak, $parent_prod ?: '' ) : $ak;
						$target     = self::classify_crm_field_target( $attr_label, $ak );
						$clean_v    = sanitize_text_field( $av );
						if ( 'color_note' === $target ) {
							$var_color_notes[] = $clean_v;
						} elseif ( 'color' === $target ) {
							$var_colors[] = $clean_v;
						} elseif ( 'size' === $target ) {
							$var_sizes[] = $clean_v;
						} else {
							$var_others[] = $clean_v;
						}
					}
				}
			}
		}

		$var_sizes       = array_values( array_unique( $var_sizes ) );
		$var_colors      = array_values( array_unique( $var_colors ) );
		$var_color_notes = array_values( array_unique( $var_color_notes ) );
		$var_others      = array_values( array_unique( $var_others ) );

		$changed = false;
		if ( '' === $cur_size ) {
			if ( ! empty( $var_sizes ) ) {
				$order->update_meta_data( self::CRM_META_SIZE, implode( ', ', $var_sizes ) );
				$changed = true;
			} elseif ( ! empty( $var_others ) ) {
				$order->update_meta_data( self::CRM_META_SIZE, implode( ', ', $var_others ) );
				$var_others = array();
				$changed    = true;
			}
		}
		if ( '' === $cur_color && ! empty( $var_colors ) ) {
			$order->update_meta_data( self::CRM_META_COLOR, implode( ', ', $var_colors ) );
			$changed = true;
		}
		if ( '' === $cur_color_note ) {
			$note_parts = ! empty( $var_color_notes ) ? $var_color_notes : $var_others;
			if ( ! empty( $note_parts ) ) {
				$order->update_meta_data( self::CRM_META_COLOR_NOTE, implode( ', ', $note_parts ) );
				$changed = true;
			}
		}

		return $changed;
	}

	/**
	 * WooCommerce Store API / Block Checkout support for CRM Size & Color variation meta sync.
	 */
	public function sync_crm_order_meta_on_store_api( $order ) {
		if ( $order instanceof WC_Order && $this->sync_crm_order_meta( $order ) ) {
			$order->save();
		}
	}

	public function display_custom_fields_in_admin( $order ) {
		$meta        = $order->get_meta( '_wcipc_custom_fields_meta', true );
		$has_cf_meta = ( ! empty( $meta ) && is_array( $meta ) );
		$crm_synced  = ( '' !== trim( (string) $order->get_meta( '_dizara_synced_at', true ) ) );

		$crm_live = array(
			'size'       => trim( (string) $order->get_meta( self::CRM_META_SIZE, true ) ),
			'color'      => trim( (string) $order->get_meta( self::CRM_META_COLOR, true ) ),
			'color_note' => trim( (string) $order->get_meta( self::CRM_META_COLOR_NOTE, true ) ),
		);

		$rows = array();
		if ( $has_cf_meta ) {
			$seen_targets = array();
			foreach ( $meta as $row ) {
				if ( empty( $row['label'] ) ) {
					continue;
				}
				$target = ! empty( $row['crm_key'] )
					? sanitize_key( (string) $row['crm_key'] )
					: self::classify_crm_field_target( $row['label'] );
				$val    = (string) ( $row['value'] ?? '' );

				if ( $crm_synced && in_array( $target, array( 'size', 'color', 'color_note' ), true ) && '' !== $crm_live[ $target ] ) {
					$val = $crm_live[ $target ];
				}
				if ( '' !== $target ) {
					$seen_targets[ $target ] = true;
				}
				if ( '' !== $val ) {
					$rows[] = array(
						'label' => $row['label'],
						'value' => $val,
					);
				}
			}
			if ( $crm_synced ) {
				$crm_labels = array(
					'size'       => __( 'Size', 'funnelcrafts' ),
					'color'      => __( 'Color', 'funnelcrafts' ),
					'color_note' => __( 'Color Note', 'funnelcrafts' ),
				);
				foreach ( $crm_labels as $tk => $tl ) {
					if ( empty( $seen_targets[ $tk ] ) && '' !== $crm_live[ $tk ] ) {
						$rows[] = array(
							'label' => $tl,
							'value' => $crm_live[ $tk ],
						);
					}
				}
			}
		} elseif ( $crm_synced && ( '' !== $crm_live['size'] || '' !== $crm_live['color'] || '' !== $crm_live['color_note'] ) ) {
			$crm_labels = array(
				'size'       => __( 'Size', 'funnelcrafts' ),
				'color'      => __( 'Color', 'funnelcrafts' ),
				'color_note' => __( 'Color Note', 'funnelcrafts' ),
			);
			foreach ( $crm_labels as $tk => $tl ) {
				if ( '' !== $crm_live[ $tk ] ) {
					$rows[] = array(
						'label' => $tl,
						'value' => $crm_live[ $tk ],
					);
				}
			}
		}

		if ( empty( $rows ) ) {
			return;
		}

		echo '<div class="wcipc-admin-order-meta" style="margin-top:12px;">';
		echo '<h4 style="margin:0 0 6px 0;">' . esc_html__( 'Additional Checkout Details', 'funnelcrafts' ) . '</h4>';
		foreach ( $rows as $row ) {
			echo '<p style="margin:2px 0;"><strong>' . esc_html( $row['label'] ) . ':</strong> ' . nl2br( esc_html( $row['value'] ) ) . '</p>';
		}
		echo '</div>';
	}

	public function display_custom_fields_on_thankyou( $order ) {
		$meta = $order->get_meta( '_wcipc_custom_fields_meta', true );
		if ( empty( $meta ) || ! is_array( $meta ) ) {
			return;
		}

		echo '<section class="wcipc-order-custom-fields" style="margin:20px 0;">';
		echo '<h2>' . esc_html__( 'Order Details', 'funnelcrafts' ) . '</h2>';
		echo '<table class="woocommerce-table shop_table">';
		foreach ( $meta as $row ) {
			if ( empty( $row['label'] ) || '' === (string) ( $row['value'] ?? '' ) ) {
				continue;
			}
			echo '<tr><th>' . esc_html( $row['label'] ) . '</th><td>' . nl2br( esc_html( $row['value'] ) ) . '</td></tr>';
		}
		echo '</table></section>';
	}

	public function display_custom_fields_in_emails( $order, $sent_to_admin, $plain_text ) {
		$meta = $order->get_meta( '_wcipc_custom_fields_meta', true );
		if ( empty( $meta ) || ! is_array( $meta ) ) {
			return;
		}

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Additional Checkout Details', 'funnelcrafts' ) . "\n";
			foreach ( $meta as $row ) {
				if ( ! empty( $row['label'] ) && '' !== (string) ( $row['value'] ?? '' ) ) {
					echo esc_html( $row['label'] ) . ': ' . esc_html( $row['value'] ) . "\n";
				}
			}
			return;
		}

		echo '<h2>' . esc_html__( 'Additional Checkout Details', 'funnelcrafts' ) . '</h2>';
		echo '<ul style="margin:0 0 16px 0;padding-left:18px;">';
		foreach ( $meta as $row ) {
			if ( ! empty( $row['label'] ) && '' !== (string) ( $row['value'] ?? '' ) ) {
				echo '<li><strong>' . esc_html( $row['label'] ) . ':</strong> ' . nl2br( esc_html( $row['value'] ) ) . '</li>';
			}
		}
		echo '</ul>';
	}

	/**
	 * Render optional customizable Cash on Delivery note right above the Place Order button.
	 */
	public function render_cod_note_before_submit() {
		if ( ! $this->is_checkout_context() || ! $this->is_customization_active() ) {
			return;
		}

		$settings = self::get_settings();
		if ( empty( $settings['show_cod_before_submit'] ) ) {
			return;
		}

		$note_text = isset( $settings['cod_before_submit_text'] ) ? trim( (string) $settings['cod_before_submit_text'] ) : '';
		if ( '' === $note_text ) {
			return;
		}
		?>
		<div class="wcipc-cod-before-submit">
			<span class="wcipc-cod-before-icon" aria-hidden="true">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/></svg>
			</span>
			<span class="wcipc-cod-before-text"><?php echo esc_html( $note_text ); ?></span>
		</div>
		<?php
	}

	/**
	 * Customize Place Order button label per active offer.
	 */
	public function filter_order_button_text( $text ) {
		if ( ! $this->is_customization_active() ) {
			return $text;
		}

		$settings = self::get_settings();
		if ( ! empty( $settings['button_text'] ) ) {
			return $settings['button_text'];
		}

		return $text;
	}

	/**
	 * Add body classes on checkout pages based on the active offer's settings.
	 */
	public function add_checkout_body_class( $classes ) {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return $classes;
		}
		if ( $this->is_customization_active() && function_exists( 'is_checkout' ) && is_checkout() ) {
			$classes[] = 'wcipc-custom-checkout-active';
			$settings  = self::get_settings();
			if ( ! empty( $settings['hide_shipping_info'] ) ) {
				$classes[] = 'wcipc-no-shipping';
			}
			if ( ! empty( $settings['simplify_order_review'] ) ) {
				$classes[] = 'wcipc-simplified-order';
			}
			$classes[] = ( isset( $settings['form_columns'] ) && '2' === strval( $settings['form_columns'] ) ) ? 'wcipc-layout-2col' : 'wcipc-layout-1col';
		}
		return $classes;
	}

	/**
	 * Enqueue frontend checkout CSS and dynamic Place Order button + brand color CSS for the active offer.
	 */
	public function enqueue_checkout_custom_styles() {
		if ( ! $this->is_customization_active() ) {
			return;
		}

		$is_sp_ctx = ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() );
		if ( ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || ( ! ( function_exists( 'is_checkout' ) && is_checkout() ) && ! $is_sp_ctx ) ) {
			return;
		}

		wp_enqueue_style( 'wcipc-frontend' );
		wp_enqueue_script( 'wcipc-frontend' );

		$offer_id = self::resolve_active_offer_id();
		$settings = self::get_settings();
		$brand    = '#16a34a';

		if ( $offer_id > 0 && class_exists( 'WCIPC_Offers' ) ) {
			$offer = WCIPC_Offers::get( $offer_id );
			if ( $offer && ! empty( $offer['theme_color'] ) ) {
				$brand = $offer['theme_color'];
			}
		} elseif ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
			$sp_opts = WCIPC_Single_Product::get_settings();
			if ( ! empty( $sp_opts['accent_color'] ) ) {
				$brand = $sp_opts['accent_color'];
			}
		} else {
			$pkg_settings = get_option( 'wcipc_settings', array() );
			if ( ! empty( $pkg_settings['theme_color'] ) ) {
				$brand = $pkg_settings['theme_color'];
			}
		}

		$css = self::build_button_inline_css( $settings, $brand, $offer_id );
		wp_add_inline_style( 'wcipc-frontend', $css );
		self::mark_style_printed_for_offer( $offer_id );
	}

	/**
	 * Default Standard WooCommerce Checkout Form Script settings.
	 */
	public static function get_checkout_scripts_defaults() {
		return array(
			'scripts_enabled'           => true,
			'scripts_exclude_admins'    => false,
			'scripts_condition_mode'    => 'all', // 'all' | 'include' | 'exclude'
			'scripts_condition_match'   => 'all', // 'all' | 'any'
			'scripts_conditions'        => array(),
			'before_checkout_code'      => '',
			'after_checkout_code'       => '',
			'scripts_conditional_rules' => array(),
			'updated_at'                => 0,
		);
	}

	/**
	 * Retrieve saved Standard WooCommerce Checkout Form Script settings (memoized per request).
	 */
	public static function get_checkout_scripts_settings() {
		if ( null !== self::$wc_scripts_cache ) {
			return self::$wc_scripts_cache;
		}
		$saved  = get_option( self::SCRIPTS_OPTION_KEY, array() );
		$merged = wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_checkout_scripts_defaults() );

		$merged['scripts_enabled']         = ! empty( $merged['scripts_enabled'] );
		$merged['scripts_exclude_admins']  = ! empty( $merged['scripts_exclude_admins'] );
		$merged['scripts_condition_mode']  = in_array( (string) ( $merged['scripts_condition_mode'] ?? 'all' ), array( 'all', 'include', 'exclude' ), true )
			? (string) $merged['scripts_condition_mode']
			: 'all';
		$merged['scripts_condition_match'] = ( 'any' === (string) ( $merged['scripts_condition_match'] ?? 'all' ) ) ? 'any' : 'all';

		if ( class_exists( 'WCIPC_Custom_Scripts' ) ) {
			$merged['scripts_conditions']        = WCIPC_Custom_Scripts::sanitize_url_conditions_array( $merged['scripts_conditions'] ?? array() );
			$merged['scripts_conditional_rules'] = WCIPC_Custom_Scripts::sanitize_conditional_rules( $merged['scripts_conditional_rules'] ?? array(), WCIPC_Custom_Scripts::MAX_OFFER_CODE_BYTES );
		} else {
			$merged['scripts_conditions']        = is_array( $merged['scripts_conditions'] ?? null ) ? $merged['scripts_conditions'] : array();
			$merged['scripts_conditional_rules'] = is_array( $merged['scripts_conditional_rules'] ?? null ) ? $merged['scripts_conditional_rules'] : array();
		}

		self::$wc_scripts_cache = $merged;
		return self::$wc_scripts_cache;
	}

	public static function reset_checkout_scripts_cache() {
		self::$wc_scripts_cache = null;
	}

	/**
	 * Whether Standard WooCommerce Checkout Form Scripts are enabled with non-empty code or active conditional rules.
	 */
	public static function is_checkout_scripts_active_with_code() {
		$s = self::get_checkout_scripts_settings();
		if ( empty( $s['scripts_enabled'] ) ) {
			return false;
		}
		if ( '' !== trim( (string) ( $s['before_checkout_code'] ?? '' ) ) || '' !== trim( (string) ( $s['after_checkout_code'] ?? '' ) ) ) {
			return true;
		}
		return class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::has_active_conditional_rules_code( $s['scripts_conditional_rules'] ?? array() );
	}

	/**
	 * Determine whether Standard WooCommerce Checkout Form Scripts should run on the current frontend page
	 * (skips Offer Funnels, Single Product Direct Checkout, Catalog Direct Checkout, Order Received, and non-checkout pages).
	 */
	private function is_standard_checkout_script_context( $require_is_checkout = true ) {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			return false;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return false;
		}
		if ( ! empty( $GLOBALS['wcipc_selector_data'] ) || self::resolve_active_offer_id() > 0 || self::detect_page_offer_id() > 0 ) {
			return false;
		}
		if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
			return false;
		}
		if ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_page() ) {
			return false;
		}
		if ( $require_is_checkout && ! ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return false;
		}
		return (bool) apply_filters( 'wcipc_is_wc_checkout_scripts_context', true, self::get_checkout_scripts_settings() );
	}

	/**
	 * Print non-visual Before Checkout styles/scripts inside `<head>` on standard WooCommerce checkout pages.
	 */
	public function print_wc_checkout_head_scripts() {
		if ( self::$wc_head_before_printed || ! class_exists( 'WCIPC_Custom_Scripts' ) || ! $this->is_standard_checkout_script_context( true ) ) {
			return;
		}
		$settings     = self::get_checkout_scripts_settings();
		$before_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'before', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
		if ( '' !== $before_parts['head'] ) {
			self::$wc_head_before_printed = true;
			echo "\n<!-- FunnelCrafts Checkout Form Header Scripts & Custom CSS -->\n";
			echo $before_parts['head'] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
			echo "<!-- /FunnelCrafts Checkout Form Header Scripts & Custom CSS -->\n";
		}
	}

	/**
	 * Render visual Before Checkout blocks (plus fallback before scripts) directly before `<form class="checkout">`.
	 */
	public function render_wc_before_checkout_scripts() {
		if ( self::$wc_before_printed || ! class_exists( 'WCIPC_Custom_Scripts' ) || ! $this->is_standard_checkout_script_context( false ) ) {
			return;
		}
		$settings     = self::get_checkout_scripts_settings();
		$before_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'before', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
		$out          = self::$wc_head_before_printed ? $before_parts['visual'] : $before_parts['all'];
		self::$wc_before_printed = true;
		if ( '' === $out ) {
			return;
		}
		echo "\n<!-- FunnelCrafts Before Checkout Form Scripts & Custom CSS -->\n";
		echo '<div class="wcipc-offer-custom-block wcipc-wc-before-checkout">' . $out . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
		echo "\n<!-- /FunnelCrafts Before Checkout Form Scripts & Custom CSS -->\n";
	}

	/**
	 * Render After Checkout Form blocks & scripts directly after `<form class="checkout">`.
	 */
	public function render_wc_after_checkout_scripts() {
		if ( self::$wc_after_printed || self::$wc_visual_after_printed || ! class_exists( 'WCIPC_Custom_Scripts' ) || ! $this->is_standard_checkout_script_context( false ) ) {
			return;
		}
		$settings    = self::get_checkout_scripts_settings();
		$after_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'after', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
		self::$wc_visual_after_printed = true;
		self::$wc_after_printed        = true;
		if ( '' === $after_parts['all'] ) {
			return;
		}
		echo "\n<!-- FunnelCrafts After Checkout Form Scripts & Custom CSS -->\n";
		echo '<div class="wcipc-offer-custom-block wcipc-wc-after-checkout">' . $after_parts['all'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
		echo "\n<!-- /FunnelCrafts After Checkout Form Scripts & Custom CSS -->\n";
	}

	/**
	 * Wrap WooCommerce Block Checkout (`woocommerce/checkout`) when rendering standard Block Checkout.
	 */
	public function filter_wc_checkout_block_scripts( $block_content, $block ) {
		if ( ! class_exists( 'WCIPC_Custom_Scripts' ) || ! $this->is_standard_checkout_script_context( true ) ) {
			return $block_content;
		}
		$settings = self::get_checkout_scripts_settings();
		$prefix   = '';
		$suffix   = '';

		if ( ! self::$wc_before_printed ) {
			$before_parts            = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'before', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
			$before_out              = self::$wc_head_before_printed ? $before_parts['visual'] : $before_parts['all'];
			self::$wc_before_printed = true;
			if ( '' !== $before_out ) {
				$prefix = '<div class="wcipc-offer-custom-block wcipc-wc-before-checkout">' . $before_out . '</div>';
			}
		}

		if ( ! self::$wc_after_printed && ! self::$wc_visual_after_printed ) {
			$after_parts                   = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'after', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
			self::$wc_visual_after_printed = true;
			self::$wc_after_printed        = true;
			if ( '' !== $after_parts['all'] ) {
				$suffix = '<div class="wcipc-offer-custom-block wcipc-wc-after-checkout">' . $after_parts['all'] . '</div>';
			}
		}

		return $prefix . $block_content . $suffix;
	}

	/**
	 * Print non-visual After Checkout scripts before `</body>` (plus fallback for checkout pages without visual form hooks).
	 */
	public function print_wc_checkout_footer_scripts() {
		if ( self::$wc_after_printed || ! class_exists( 'WCIPC_Custom_Scripts' ) || ! $this->is_standard_checkout_script_context( true ) ) {
			return;
		}
		$settings    = self::get_checkout_scripts_settings();
		$after_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'after', 'wcipc-wc-checkout', 'before_checkout_code', 'after_checkout_code', 'wc_checkout' );
		$out         = self::$wc_visual_after_printed ? $after_parts['head'] : $after_parts['all'];
		if ( '' === $out ) {
			return;
		}
		self::$wc_after_printed = true;
		echo "\n<!-- FunnelCrafts Checkout Form Footer Scripts & Custom CSS -->\n";
		echo $out . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
		echo "<!-- /FunnelCrafts Checkout Form Footer Scripts & Custom CSS -->\n";
	}

	/**
	 * Save Standard WooCommerce Checkout Form Scripts & Conditional Rules.
	 */
	public function handle_save_checkout_scripts() {
		if ( ! class_exists( 'WCIPC_Custom_Scripts' ) || ! WCIPC_Custom_Scripts::current_user_can_edit() ) {
			wp_die( esc_html__( 'Unauthorized request. Only site Administrators with unfiltered_html capability can edit Checkout Form scripts.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_save_wc_checkout_scripts_nonce' );

		if ( ! $this->license->verify_module_guard( 'wcipc_cust_guard', self::CUST_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted         = wp_unslash( $_POST );
		$max_code_bytes = WCIPC_Custom_Scripts::MAX_OFFER_CODE_BYTES;
		$url_conds      = WCIPC_Custom_Scripts::sanitize_posted_url_conditions( $posted, 'wcipc_wc_cs_' );
		$rules          = WCIPC_Custom_Scripts::sanitize_conditional_rules( $posted['wcipc_wc_cs_rules'] ?? array(), $max_code_bytes );

		$clean = array(
			'scripts_enabled'           => ! empty( $posted['wcipc_wc_cs_enabled'] ),
			'scripts_exclude_admins'    => ! empty( $posted['wcipc_wc_cs_exclude_admins'] ),
			'scripts_condition_mode'    => $url_conds['scripts_condition_mode'],
			'scripts_condition_match'   => $url_conds['scripts_condition_match'],
			'scripts_conditions'        => $url_conds['scripts_conditions'],
			'before_checkout_code'      => isset( $posted['wcipc_wc_cs_before_code'] ) ? WCIPC_Custom_Scripts::clean_raw_code( $posted['wcipc_wc_cs_before_code'], $max_code_bytes ) : '',
			'after_checkout_code'       => isset( $posted['wcipc_wc_cs_after_code'] ) ? WCIPC_Custom_Scripts::clean_raw_code( $posted['wcipc_wc_cs_after_code'], $max_code_bytes ) : '',
			'scripts_conditional_rules' => $rules,
			'updated_at'                => time(),
		);

		update_option( self::SCRIPTS_OPTION_KEY, $clean, false );
		self::reset_checkout_scripts_cache();
		WCIPC_Custom_Scripts::reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                     => 'wc-instant-checkout',
					'view'                     => 'checkout_scripts',
					'checkout_scripts_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

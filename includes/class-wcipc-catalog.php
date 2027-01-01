<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Catalog {

	const OPTION_KEY = 'wcipc_catalog_settings';

	private const CAT_SEAL = '55fc793b187646c402ce060c37e89f5025ebf00341bfbcce7a439ffe4e94c05e';

	private static $settings_cache       = null;
	private static $direct_page_cache    = null;
	private static $direct_ctx_cache     = null;
	private static $checking_direct_page = false;
	private static $direct_markup_cache   = null;
	private static $rendering_slider      = false;
	private static $head_before_printed   = false;
	private static $visual_before_printed = false;
	private static $visual_after_printed  = false;
	private static $after_printed         = false;

	/**
	 * @var WCIPC_License
	 */
	private $license;

	private $authorized_cache          = null;
	private $in_loop_item              = false;
	private $loop_item_slider_rendered = false;
	private $swap_classic_thumb        = false;
	private $removed_loop_link_open    = false;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Admin save handler (strictly inside wp-admin).
		add_action( 'admin_post_wcipc_save_catalog_settings', array( $this, 'handle_save_settings' ) );

		// Handle instant direct-checkout link clicks (?wcipc_buy_now=PRODUCT_ID) early on `wp` (before wp_head).
		add_action( 'wp', array( $this, 'handle_buy_now_redirect' ), 2 );

		// Bootstrap Single Product Direct Checkout form on Checkout page when arriving from Catalog/Category button.
		add_action( 'wp', array( $this, 'bootstrap_direct_checkout_page' ), 5 );

		// Register clean shortcode used to render Single Product Direct Checkout on Catalog direct visits.
		add_shortcode( 'wcipc_catalog_direct_checkout', array( $this, 'render_direct_checkout_shortcode' ) );

		// Clear direct-checkout session flag cleanly once order is placed.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'clear_direct_checkout_session' ), 30 );

		// Classic WooCommerce loop columns & shortcode button filters.
		add_filter( 'loop_shop_columns', array( $this, 'filter_loop_shop_columns' ), 999 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'filter_loop_button_text' ), 999, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'filter_loop_button_url' ), 999, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_args', array( $this, 'filter_loop_button_args' ), 999, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'filter_loop_button_html' ), 999, 3 );

		// WooCommerce Block Theme Product Grid / Product Collection button & image filters.
		add_filter( 'render_block_woocommerce/product-button', array( $this, 'filter_block_product_button' ), 999, 2 );
		add_filter( 'render_block_woocommerce/product-image', array( $this, 'filter_block_product_image' ), 999, 2 );
		add_filter( 'woocommerce_blocks_product_grid_item_html', array( $this, 'filter_blocks_product_grid_item_html' ), 999, 3 );

		// SwiftSlide Catalog Gallery Sliders for classic loops & custom theme thumbnails.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_gallery_slider_assets' ), 30 );
		add_action( 'woocommerce_before_shop_loop_item', array( $this, 'mark_loop_item_start' ), 1 );
		add_action( 'woocommerce_before_shop_loop_item', array( $this, 'prepare_classic_loop_link_open' ), 9 );
		add_action( 'woocommerce_before_shop_loop_item_title', array( $this, 'render_classic_loop_thumbnail_slider' ), 11 );
		add_action( 'woocommerce_after_shop_loop_item', array( $this, 'mark_loop_item_end' ), 999 );
		add_filter( 'woocommerce_product_get_image', array( $this, 'filter_loop_product_get_image' ), 999, 5 );

		// Scoped inline CSS in `<head>` (zero FOUC, zero extra HTTP request), custom scripts & body class marker.
		add_filter( 'body_class', array( $this, 'add_body_class' ), 20 );
		add_action( 'wp_head', array( $this, 'print_catalog_inline_css' ), 30 );
		add_action( 'wp_head', array( $this, 'print_catalog_header_scripts' ), 99 );
		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'maybe_render_visual_header_html' ), 5 );
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'maybe_render_visual_footer_html' ), 25 );
		add_filter( 'render_block', array( $this, 'filter_catalog_block_visual_scripts' ), 20, 2 );
		add_action( 'wp_footer', array( $this, 'print_catalog_footer_scripts' ), 99 );
	}

	/**
	 * Verify active license & 8th cross-module SHA-256 guard (memoized per request).
	 */
	private function is_authorized() {
		if ( null !== $this->authorized_cache ) {
			return $this->authorized_cache;
		}
		$this->authorized_cache = $this->license->verify_module_guard( 'wcipc_cat_guard', self::CAT_SEAL );
		return $this->authorized_cache;
	}

	/**
	 * Default Catalog & Category Page Customizer settings.
	 */
	public static function get_default_settings() {
		return array(
			'enabled'                 => false,
			'scope'                   => 'all_grids', // 'all_grids' | 'archives_only'
			// Responsive Products Per Row Grid (0 = Theme Default).
			'grid_columns_desktop'    => 4,
			'grid_columns_mobile'     => 2,
			// Independent Blank Canvas Mode for Shop, Category & Catalog Direct Checkout pages.
			'landing_canvas'          => false,
			// Optional Header & Footer Scripts / Custom CSS for Shop, Category & Catalog Direct Checkout pages.
			'scripts_enabled'           => true,
			'scripts_exclude_admins'    => false,
			'scripts_condition_mode'    => 'all',
			'scripts_condition_match'   => 'all',
			'scripts_conditions'        => array(),
			'scripts_conditional_rules' => array(),
			'header_code'               => '',
			'footer_code'               => '',
			// Direct Checkout Button behavior.
			'convert_to_direct'        => true,
			'use_sp_checkout_thankyou' => true,
			'button_action'            => 'checkout', // 'checkout' | 'product_page'
			'replace_cart'             => true,
			'button_text'             => 'অর্ডার করুন',
			'variable_button_text'    => 'অপশন দেখুন',
			// Direct Checkout Button styling.
			'button_bg_color'         => '#ea580c',
			'button_hover_bg_color'   => '#c2410c',
			'button_text_color'       => '#ffffff',
			'button_hover_text_color' => '#ffffff',
			'button_font_size'        => 14,
			'button_font_weight'      => '700',
			'button_padding_y'        => 10,
			'button_border_radius'    => 8,
			'button_full_width'       => true,
			// Product Title styling.
			'title_color'             => '#0f172a',
			'title_hover_color'       => '#ea580c',
			'title_font_size'         => 16,
			'title_font_size_mobile'  => 14,
			'title_font_weight'       => '600',
			'title_clamp_lines'       => true,
			// Product Price styling.
			'price_color'             => '#ea580c',
			'price_old_color'         => '#94a3b8',
			'price_font_size'         => 16,
			'price_font_size_mobile'  => 14,
			'price_font_weight'       => '700',
			// Sale Badge & Card Polish.
			'sale_badge_bg'           => '#e11d48',
			'sale_badge_text'         => '#ffffff',
			'center_align_cards'      => true,
			'card_box_style'          => false,
			'card_border_radius'      => 12,
		) + (
			class_exists( 'SwiftSlide_Sanitizer' )
				? SwiftSlide_Sanitizer::get_product_media_slider_defaults(
					array(
						'gallery_border_radius' => 8,
						'gallery_accent_color'  => '#ea580c',
					)
				)
				: array()
		);
	}

	/**
	 * Return saved Catalog & Category settings merged with defaults (memoized per request).
	 */
	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}
		$saved                = get_option( self::OPTION_KEY, array() );
		self::$settings_cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_default_settings() );
		return self::$settings_cache;
	}

	public static function reset_cache() {
		self::$settings_cache    = null;
		self::$direct_page_cache = null;
		self::$direct_ctx_cache  = null;
	}

	/**
	 * Check whether the current frontend page is the WooCommerce Checkout page opened from a Catalog/Category Direct Checkout button.
	 */
	public static function is_direct_checkout_page() {
		if ( is_admin() || wp_doing_ajax() || ! did_action( 'wp' ) ) {
			return false;
		}

		if ( null !== self::$direct_page_cache ) {
			return self::$direct_page_cache;
		}

		if ( self::$checking_direct_page ) {
			return false;
		}
		self::$checking_direct_page = true;

		$result = false;
		try {
			$settings = self::get_settings();
			if ( ! empty( $settings['enabled'] ) && ! empty( $settings['convert_to_direct'] ) && ! empty( $settings['use_sp_checkout_thankyou'] ) ) {
				// Compare page ID directly against WooCommerce's Checkout page ID — NEVER call is_checkout() here
				// because is_checkout() triggers `woocommerce_is_checkout` filters and would cause infinite recursion!
				$checkout_page_id = function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'checkout' ) ) : 0;
				$post_id          = intval( get_queried_object_id() );

				if ( $checkout_page_id > 0 && $post_id === $checkout_page_id && is_page() ) {
					global $wp;
					$qvars          = ( isset( $wp ) && is_object( $wp ) && isset( $wp->query_vars ) && is_array( $wp->query_vars ) ) ? $wp->query_vars : array();
					$is_wc_endpoint = (
						isset( $qvars['order-received'] ) ||
						isset( $qvars['order-pay'] ) ||
						isset( $qvars['add-payment-method'] )
					);

					if ( ! $is_wc_endpoint ) {
						// Never collide with an Offer Funnel shortcode on the same page.
						$has_offer = ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::detect_page_offer_id( $post_id ) > 0 );
						if ( ! $has_offer ) {
							if ( ! empty( $_GET['wcipc_direct'] ) ) {
								$result = true;
							} elseif ( function_exists( 'WC' ) && WC()->session && is_object( WC()->session ) && WC()->session->get( 'wcipc_catalog_direct_checkout' ) ) {
								$result = true;
							}
						}
					}
				}
			}
		} finally {
			self::$checking_direct_page = false;
		}

		self::$direct_page_cache = $result;
		return $result;
	}

	/**
	 * Check whether the current request (frontend checkout page, AJAX update_order_review, or checkout submit)
	 * is running in Catalog/Category Direct Checkout mode (sharing the Single Product checkout form & Thank You page).
	 */
	public static function is_direct_checkout_context() {
		if ( null !== self::$direct_ctx_cache ) {
			return self::$direct_ctx_cache;
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['convert_to_direct'] ) || empty( $settings['use_sp_checkout_thankyou'] ) ) {
			self::$direct_ctx_cache = false;
			return false;
		}

		// 1. Checkout submission POST (?wc-ajax=checkout).
		if ( ! empty( $_POST['wcipc_cat_checkout'] ) ) {
			self::$direct_ctx_cache = true;
			return true;
		}

		// 2. WooCommerce AJAX update_order_review (?wc-ajax=update_order_review).
		if ( wp_doing_ajax() && ! empty( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
			if ( strpos( wp_unslash( $_POST['post_data'] ), 'wcipc_cat_checkout=1' ) !== false ) {
				self::$direct_ctx_cache = true;
				return true;
			}
		}

		// 3. Frontend Checkout page opened from Catalog/Category Direct Checkout.
		if ( self::is_direct_checkout_page() ) {
			self::$direct_ctx_cache = true;
			return true;
		}

		if ( did_action( 'wp' ) || wp_doing_ajax() ) {
			self::$direct_ctx_cache = false;
		}
		return false;
	}

	/**
	 * Bootstrap the exact Single Product Direct Checkout form on the Checkout page when arriving from Catalog/Category.
	 * Works seamlessly on BOTH Classic Checkout and WooCommerce Checkout Block pages!
	 */
	public function bootstrap_direct_checkout_page() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() || ! self::is_direct_checkout_page() ) {
			return;
		}

		// Prevent caching proxies from serving stale empty-cart HTML on direct checkout visits.
		if ( ! headers_sent() && function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		// Self-healing cart restore: if a guest session cookie was dropped across redirect/cache and `wcipc_pid` is present,
		// immediately add the clicked product into WC()->cart right here (identical to Single Product Direct Checkout!).
		$req_pid = isset( $_GET['wcipc_pid'] ) ? intval( wp_unslash( $_GET['wcipc_pid'] ) ) : 0;
		if ( WC()->cart && WC()->cart->is_empty() && $req_pid > 0 ) {
			$fallback_prod = wc_get_product( $req_pid );
			if ( $fallback_prod && 'publish' === $fallback_prod->get_status() && $fallback_prod->is_in_stock() && $fallback_prod->is_type( 'simple' ) && $fallback_prod->is_purchasable() ) {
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
				WC()->cart->add_to_cart( $req_pid, 1 );
				WC()->cart->calculate_totals();
			}
		}

		// Sync session & active product state for WCIPC_Single_Product so the compact product bar & qty stepper work identically.
		$pid = 0;
		$vid = 0;
		$qty = 1;

		$cart_items = WC()->cart ? WC()->cart->get_cart() : array();
		if ( 1 === count( $cart_items ) ) {
			$item = reset( $cart_items );
			$pid  = intval( $item['product_id'] ?? 0 );
			$vid  = intval( $item['variation_id'] ?? 0 );
			$qty  = max( 1, intval( $item['quantity'] ?? 1 ) );
		} elseif ( empty( $cart_items ) && $req_pid > 0 ) {
			$pid = $req_pid;
		}

		if ( WC()->session ) {
			if ( intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) ) > 0 ) {
				WC()->session->set( 'wcipc_current_offer_id', 0 );
			}
			WC()->session->set( 'wcipc_catalog_direct_checkout', 1 );
			if ( $pid > 0 ) {
				WC()->session->set( 'wcipc_sp_active_product_id', $pid );
			}
		}

		if ( class_exists( 'WCIPC_Single_Product' ) ) {
			WCIPC_Single_Product::set_catalog_checkout_state( $pid, $vid, $qty, true );
		}

		// Replace Checkout page content BEFORE `do_blocks` (priority 9) and `do_shortcode` (priority 11)
		// so Checkout Blocks / Classic Shortcode / wpautop never collide or blank out the page!
		add_filter( 'the_content', array( $this, 'render_direct_checkout_content' ), 5 );
		add_filter( 'elementor/frontend/the_content', array( $this, 'render_direct_checkout_elementor' ), 999 );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'filter_checkout_block_for_direct' ), 999, 2 );
	}

	/**
	 * Build (and cache per request) the Single Product Direct Checkout form markup for Catalog/Category orders.
	 * Never returns an empty string on repeat template passes, and never runs inside `wp_head`!
	 */
	private function get_direct_checkout_markup() {
		if ( doing_action( 'wp_head' ) || ! class_exists( 'WCIPC_Single_Product' ) ) {
			return '';
		}
		if ( null !== self::$direct_markup_cache ) {
			return self::$direct_markup_cache;
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			WC()->cart->calculate_totals();
		}

		$sp_settings = WCIPC_Single_Product::get_settings();
		$accent      = sanitize_hex_color( $sp_settings['accent_color'] ?? '#ea580c' ) ?: '#ea580c';

		$col_cls     = ( isset( $sp_settings['form_columns'] ) && '2' === strval( $sp_settings['form_columns'] ) ) ? 'wcipc-layout-2col' : 'wcipc-layout-1col';
		$wrapper_cls = 'wcipc-sp-checkout-wrapper wcipc-catalog-direct-wrapper wcipc-custom-checkout-active wcipc-no-shipping ' . $col_cls;
		if ( ! empty( $sp_settings['simplify_order_review'] ) ) {
			$wrapper_cls .= ' wcipc-simplified-order';
			remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_checkout_privacy_policy_text', 20 );
		}

		wp_enqueue_style( 'wcipc-frontend' );
		wp_enqueue_script( 'wc-checkout' );
		wp_enqueue_script( 'wcipc-frontend' );

		$btn_fallback_css = '';
		if ( did_action( 'wp_enqueue_scripts' ) && class_exists( 'WCIPC_Checkout_Customizer' ) && ! WCIPC_Checkout_Customizer::has_printed_style_for_offer( 0 ) ) {
			$cf_opts          = WCIPC_Checkout_Customizer::get_settings();
			$btn_fallback_css = '<style id="wcipc-cat-btn-inline-css">' . WCIPC_Checkout_Customizer::build_button_inline_css( $cf_opts, $accent, 0 ) . '</style>';
			WCIPC_Checkout_Customizer::mark_style_printed_for_offer( 0 );
		}

		$checkout_html = WC_Shortcodes::checkout( array() );
		if ( '' === trim( (string) $checkout_html ) && WC()->cart && ! WC()->cart->is_empty() ) {
			ob_start();
			wc_get_template( 'checkout/form-checkout.php', array( 'checkout' => WC()->checkout() ) );
			$checkout_html = ob_get_clean();
		}

		if ( '' === trim( (string) $checkout_html ) ) {
			return '';
		}

		$is_order_received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$before_html       = '';
		$after_html        = '';
		$cat_settings      = self::get_settings();
		if ( ! $is_order_received && ! empty( $cat_settings['enabled'] ) && class_exists( 'WCIPC_Custom_Scripts' ) ) {
			$before_parts = WCIPC_Custom_Scripts::get_section_output_parts( $cat_settings, 'before', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
			if ( ! self::$head_before_printed && ! self::$visual_before_printed ) {
				if ( '' !== $before_parts['all'] && ( did_action( 'wp_head' ) || '' !== $before_parts['visual'] ) ) {
					$before_html                 = $before_parts['all'];
					self::$head_before_printed   = true;
					self::$visual_before_printed = true;
				}
			} elseif ( ! self::$visual_before_printed && '' !== $before_parts['visual'] ) {
				$before_html                 = $before_parts['visual'];
				self::$visual_before_printed = true;
			}

			$after_parts = WCIPC_Custom_Scripts::get_section_output_parts( $cat_settings, 'after', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
			if ( '' !== $after_parts['visual'] ) {
				$after_html                 = $after_parts['visual'];
				self::$visual_after_printed = true;
				if ( '' === $after_parts['head'] ) {
					self::$after_printed = true;
				}
			}
		}

		ob_start();
		echo $btn_fallback_css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated sanitized CSS rules.
		echo '<div id="custom-direct-checkout-wrapper" class="' . esc_attr( $wrapper_cls ) . '" data-sp-checkout="1" data-catalog-checkout="1" style="--brand-color:' . esc_attr( $accent ) . ';">';
		if ( '' !== $before_html ) {
			echo "\n<!-- FunnelCrafts Catalog Direct Checkout Before Scripts & Custom CSS -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-offer-before-checkout wcipc-cat-before-checkout">' . $before_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html landing content, CSS & script injection.
			echo "\n<!-- /FunnelCrafts Catalog Direct Checkout Before Scripts & Custom CSS -->\n";
		}
		echo $checkout_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( '' !== $after_html ) {
			echo "\n<!-- FunnelCrafts Catalog Direct Checkout After Scripts & Custom CSS -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-offer-after-checkout wcipc-cat-after-checkout">' . $after_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html landing content, CSS & script injection.
			echo "\n<!-- /FunnelCrafts Catalog Direct Checkout After Scripts & Custom CSS -->\n";
		}
		echo '</div>';
		self::$direct_markup_cache = ob_get_clean();
		return self::$direct_markup_cache;
	}

	/**
	 * Shortcode handler `[wcipc_catalog_direct_checkout]` expanded cleanly by `do_shortcode` (priority 11).
	 */
	public function render_direct_checkout_shortcode() {
		if ( is_admin() || ! self::is_direct_checkout_page() ) {
			return '';
		}
		return $this->get_direct_checkout_markup();
	}

	/**
	 * Replace Checkout page `the_content` at priority 5 with `[wcipc_catalog_direct_checkout]`
	 * (before `do_blocks` at 9 and `wpautop` at 10) so both Classic and Block Checkout pages render cleanly.
	 */
	public function render_direct_checkout_content( $content ) {
		if ( is_admin() || doing_action( 'wp_head' ) || ! is_main_query() || ! in_the_loop() || ! self::is_direct_checkout_page() ) {
			return $content;
		}
		return '[wcipc_catalog_direct_checkout]';
	}

	/**
	 * Support Elementor-built Checkout pages cleanly.
	 */
	public function render_direct_checkout_elementor( $content ) {
		if ( is_admin() || doing_action( 'wp_head' ) || ! self::is_direct_checkout_page() ) {
			return $content;
		}
		$markup = $this->get_direct_checkout_markup();
		return '' !== $markup ? $markup : $content;
	}

	/**
	 * Fallback for Block Themes (FSE) rendering `woocommerce/checkout` outside `the_content`.
	 * Returns cached checkout markup instead of blanking out on repeated template passes!
	 */
	public function filter_checkout_block_for_direct( $block_content, $block ) {
		if ( is_admin() || doing_action( 'wp_head' ) || ! self::is_direct_checkout_page() ) {
			return $block_content;
		}
		$markup = $this->get_direct_checkout_markup();
		return '' !== $markup ? $markup : $block_content;
	}

	/**
	 * Clear Catalog Direct Checkout session marker after order creation completes.
	 */
	public function clear_direct_checkout_session() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'wcipc_catalog_direct_checkout', 0 );
		}
	}

	/**
	 * Determine whether the current frontend page matches the Catalog Customizer scope setting.
	 */
	private function matches_configured_scope( array $settings ) {
		if ( 'archives_only' === ( $settings['scope'] ?? 'all_grids' ) ) {
			return (
				( function_exists( 'is_shop' ) && is_shop() ) ||
				( function_exists( 'is_product_category' ) && is_product_category() ) ||
				( function_exists( 'is_product_tag' ) && is_product_tag() ) ||
				( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() )
			);
		}
		return true;
	}

	/**
	 * Determine whether catalog customization should apply on the current frontend page.
	 */
	private function should_apply_on_current_page() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return false;
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}

		return $this->matches_configured_scope( $settings );
	}

	/**
	 * Determine whether SwiftSlide Catalog Product Media Sliders should apply on the current frontend page.
	 */
	private function should_apply_gallery_slider() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return false;
		}
		if ( self::is_direct_checkout_page() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['slide_gallery_images'] ) ) {
			return false;
		}
		return $this->matches_configured_scope( $settings );
	}

	/**
	 * Enqueue SwiftSlide frontend CSS & JS early when Catalog Gallery Sliders are enabled.
	 */
	public function enqueue_gallery_slider_assets() {
		if ( ! $this->should_apply_gallery_slider() ) {
			return;
		}
		if ( class_exists( 'SwiftSlide_Shortcode' ) ) {
			SwiftSlide_Shortcode::ensure_assets_registered();
		}
		wp_enqueue_style( 'swiftslide-frontend' );
		wp_enqueue_script( 'swiftslide-frontend' );
	}

	/**
	 * Render a catalog product's SwiftSlide media slider if it contains Gallery Images.
	 */
	private function render_catalog_slider_for_product( WC_Product $product, $link = '', $extra_class = '' ) {
		if ( ! class_exists( 'SwiftSlide_Shortcode' ) ) {
			return '';
		}
		$gallery_ids = array_values( array_filter( array_map( 'absint', (array) $product->get_gallery_image_ids() ) ) );
		if ( empty( $gallery_ids ) ) {
			return '';
		}

		self::$rendering_slider = true;
		try {
			return SwiftSlide_Shortcode::render_product_media_slider(
				$product,
				self::get_settings(),
				array(
					'context'     => 'catalog',
					'link'        => $link,
					'extra_class' => $extra_class,
				)
			);
		} finally {
			self::$rendering_slider = false;
		}
	}

	public function mark_loop_item_start() {
		$this->in_loop_item              = true;
		$this->loop_item_slider_rendered = false;
		$this->swap_classic_thumb        = false;
		$this->removed_loop_link_open    = false;
	}

	public function mark_loop_item_end() {
		if ( $this->swap_classic_thumb ) {
			$this->swap_classic_thumb = false;
			add_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10 );
		}
		if ( $this->removed_loop_link_open ) {
			$this->removed_loop_link_open = false;
			add_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10 );
		}
		$this->in_loop_item              = false;
		$this->loop_item_slider_rendered = false;
	}

	/**
	 * Before `woocommerce_template_loop_product_link_open` fires at priority 10, defer the outer loop link
	 * until right after the SwiftSlide gallery slider so there are never nested <a> or button-in-anchor tags.
	 */
	public function prepare_classic_loop_link_open() {
		if ( ! $this->should_apply_gallery_slider() ) {
			return;
		}
		$prod = ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) ? $GLOBALS['product'] : null;
		if ( ! $prod ) {
			return;
		}
		$gallery_ids = array_values( array_filter( array_map( 'absint', (array) $prod->get_gallery_image_ids() ) ) );
		if ( empty( $gallery_ids ) ) {
			return;
		}
		if (
			10 === has_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open' ) &&
			10 === has_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail' )
		) {
			remove_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10 );
			remove_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10 );
			$this->removed_loop_link_open = true;
			$this->swap_classic_thumb     = true;
		}
	}

	/**
	 * Output the SwiftSlide product media slider inside classic WooCommerce shop/category loops
	 * and restore standard WooCommerce loop hooks cleanly for subsequent products.
	 */
	public function render_classic_loop_thumbnail_slider() {
		if ( ! $this->swap_classic_thumb ) {
			return;
		}
		$was_link_removed             = $this->removed_loop_link_open;
		$this->swap_classic_thumb     = false;
		$this->removed_loop_link_open = false;

		add_action( 'woocommerce_before_shop_loop_item_title', 'woocommerce_template_loop_product_thumbnail', 10 );
		if ( $was_link_removed ) {
			add_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10 );
		}

		$prod = ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) ? $GLOBALS['product'] : null;
		if ( ! $prod ) {
			if ( $was_link_removed ) {
				woocommerce_template_loop_product_link_open();
			}
			woocommerce_template_loop_product_thumbnail();
			return;
		}

		$permalink   = (string) $prod->get_permalink();
		$slider_html = $this->render_catalog_slider_for_product( $prod, $permalink );
		if ( '' === $slider_html ) {
			if ( $was_link_removed ) {
				woocommerce_template_loop_product_link_open();
			}
			woocommerce_template_loop_product_thumbnail();
			return;
		}

		$this->loop_item_slider_rendered = true;
		echo '<div class="wcipc-cat-gallery-slider-wrap">' . $slider_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped HTML from SwiftSlide_Shortcode::render_product_media_slider().
		if ( $was_link_removed ) {
			woocommerce_template_loop_product_link_open();
		}
	}

	/**
	 * Fallback for themes (Astra, Kadence, OceanWP, etc.) that call `$product->get_image()` inside custom thumbnail wrappers.
	 */
	public function filter_loop_product_get_image( $image, $product, $size = 'woocommerce_thumbnail', $attr = array(), $placeholder = true ) {
		if (
			! $this->in_loop_item ||
			$this->loop_item_slider_rendered ||
			self::$rendering_slider ||
			! ( $product instanceof WC_Product ) ||
			! $this->should_apply_gallery_slider()
		) {
			return $image;
		}

		// Render slides without inner <a> tags so we never create nested anchors inside theme thumbnail links.
		$slider_html = $this->render_catalog_slider_for_product( $product, '' );
		if ( '' === $slider_html ) {
			return $image;
		}

		$this->loop_item_slider_rendered = true;
		return '<div class="wcipc-cat-gallery-slider-wrap wcipc-cat-gallery-slider-wrap--inline">' . $slider_html . '</div>';
	}

	/**
	 * Compute the Direct Checkout URL for a given WC_Product according to the admin's chosen action mode.
	 */
	private function build_direct_url_for_product( WC_Product $product, array $settings ) {
		$action = ( isset( $settings['button_action'] ) && 'product_page' === $settings['button_action'] )
			? 'product_page'
			: 'checkout';

		$sp_enabled = class_exists( 'WCIPC_Single_Product' ) && ! empty( WCIPC_Single_Product::get_settings()['enabled'] );

		// External / grouped / out-of-stock products keep their native WooCommerce URL.
		if ( $product->is_type( array( 'external', 'grouped' ) ) || ! $product->is_in_stock() ) {
			return $product->add_to_cart_url();
		}

		// Variable products always go to the product page so shoppers can select attributes cleanly.
		if ( 'product_page' === $action || $product->is_type( 'variable' ) || ! $product->is_purchasable() ) {
			$permalink = (string) $product->get_permalink();
			if ( $sp_enabled && '' !== $permalink ) {
				return $permalink . '#custom-direct-checkout-wrapper';
			}
			return $permalink ?: $product->add_to_cart_url();
		}

		// Simple purchasable product -> Instant Buy Now directly into WooCommerce Checkout.
		// If the store has no published WooCommerce Checkout page, gracefully route to the product's Direct Checkout form.
		$checkout_page_id = function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'checkout' ) ) : 0;
		if ( $checkout_page_id <= 0 || 'publish' !== get_post_status( $checkout_page_id ) ) {
			$permalink = (string) $product->get_permalink();
			if ( $sp_enabled && '' !== $permalink ) {
				return $permalink . '#custom-direct-checkout-wrapper';
			}
			return $permalink ?: $product->add_to_cart_url();
		}

		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : get_permalink( $checkout_page_id );
		return add_query_arg(
			array(
				'wcipc_buy_now' => intval( $product->get_id() ),
			),
			$checkout_url
		);
	}

	/**
	 * Handle `?wcipc_buy_now=PRODUCT_ID` cleanly on `template_redirect`:
	 * validates product status/stock/purchasability, syncs cart, and redirects to clean Checkout URL.
	 */
	public function handle_buy_now_redirect() {
		if ( is_admin() || wp_doing_ajax() || empty( $_GET['wcipc_buy_now'] ) ) {
			return;
		}

		if ( ! $this->is_authorized() ) {
			return;
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['convert_to_direct'] ) ) {
			return;
		}

		$product_id = intval( wp_unslash( $_GET['wcipc_buy_now'] ) );
		if ( $product_id <= 0 ) {
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_in_stock() ) {
			return;
		}

		// Variable or non-simple products redirect safely to their product page.
		if ( ! $product->is_type( 'simple' ) || ! $product->is_purchasable() ) {
			wp_safe_redirect( $product->get_permalink() );
			exit;
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		if ( WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			// Clear any stale Offer Funnel session ID so standard checkout behaves cleanly.
			if ( intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) ) > 0 ) {
				WC()->session->set( 'wcipc_current_offer_id', 0 );
			}
		}

		if ( ! empty( $settings['replace_cart'] ) ) {
			WC()->cart->empty_cart( false );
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

		if ( ! headers_sent() && function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		$suppressed_calc = remove_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20 );
		try {
			WC()->cart->add_to_cart( $product_id, 1 );
		} finally {
			if ( $suppressed_calc ) {
				add_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20, 0 );
			}
		}
		WC()->cart->calculate_totals();
		if ( method_exists( WC()->cart, 'set_session' ) ) {
			WC()->cart->set_session();
		}

		$use_sp_ui = ! empty( $settings['use_sp_checkout_thankyou'] );
		if ( WC()->session ) {
			WC()->session->set( 'wcipc_catalog_direct_checkout', $use_sp_ui ? 1 : 0 );
			if ( $use_sp_ui ) {
				WC()->session->set( 'wcipc_sp_active_product_id', $product_id );
			}
			if ( method_exists( WC()->session, 'save_data' ) ) {
				WC()->session->save_data();
			}
		}

		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' );
		if ( $use_sp_ui ) {
			$checkout_url = add_query_arg(
				array(
					'wcipc_direct' => '1',
					'wcipc_pid'    => $product_id,
				),
				$checkout_url
			);
		}
		wp_safe_redirect( $checkout_url );
		exit;
	}

	/**
	 * Enforce user-selected desktop product columns on Classic WooCommerce Shop & Category archives.
	 */
	public function filter_loop_shop_columns( $cols ) {
		if ( ! $this->should_apply_on_current_page() ) {
			return $cols;
		}
		$settings = self::get_settings();
		$desktop  = intval( $settings['grid_columns_desktop'] ?? 0 );
		if ( $desktop >= 2 && $desktop <= 6 ) {
			return $desktop;
		}
		return $cols;
	}

	/**
	 * Customize catalog/category loop button label.
	 */
	public function filter_loop_button_text( $text, $product ) {
		if ( ! ( $product instanceof WC_Product ) || ! $this->should_apply_on_current_page() ) {
			return $text;
		}

		$settings = self::get_settings();
		if ( empty( $settings['convert_to_direct'] ) ) {
			return $text;
		}

		if ( ! $product->is_in_stock() || $product->is_type( array( 'external', 'grouped' ) ) ) {
			return $text;
		}

		if ( $product->is_type( 'variable' ) ) {
			$var_txt = trim( (string) ( $settings['variable_button_text'] ?? '' ) );
			if ( '' !== $var_txt ) {
				return $var_txt;
			}
		}

		$btn_txt = trim( (string) ( $settings['button_text'] ?? '' ) );
		return '' !== $btn_txt ? $btn_txt : $text;
	}

	/**
	 * Rewrite catalog/category loop button URL to Direct Checkout or Product Direct Checkout.
	 */
	public function filter_loop_button_url( $url, $product ) {
		if ( ! ( $product instanceof WC_Product ) || ! $this->should_apply_on_current_page() ) {
			return $url;
		}

		$settings = self::get_settings();
		if ( empty( $settings['convert_to_direct'] ) ) {
			return $url;
		}

		return $this->build_direct_url_for_product( $product, $settings );
	}

	/**
	 * Build lightweight per-button Meta Pixel product payload for Catalog / Category Direct Checkout buttons.
	 */
	private function get_button_pixel_attr_json( WC_Product $product ) {
		$price = floatval( wc_get_price_to_display( $product ) );
		if ( $price <= 0 ) {
			$price = floatval( $product->get_price() );
		}
		return wp_json_encode(
			array(
				'id'       => strval( $product->get_id() ),
				'name'     => wp_strip_all_tags( $product->get_name() ),
				'price'    => round( $price, 2 ),
				'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT',
				'isVar'    => $product->is_type( 'variable' ),
			)
		);
	}

	/**
	 * Whether Catalog & Shop Direct Checkout button pixel tracking should be active on this frontend page.
	 */
	public static function is_catalog_pixel_active_on_page() {
		if ( is_admin() || wp_doing_ajax() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['convert_to_direct'] ) ) {
			return false;
		}
		if ( 'archives_only' === ( $settings['scope'] ?? 'all_grids' ) ) {
			return (
				( function_exists( 'is_shop' ) && is_shop() ) ||
				( function_exists( 'is_product_category' ) && is_product_category() ) ||
				( function_exists( 'is_product_tag' ) && is_product_tag() ) ||
				( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() )
			);
		}
		return true;
	}

	/**
	 * Lightweight pixel payload for Catalog / Shop / Category pages (fires AddToCart when "Order Now" is clicked).
	 */
	public static function get_catalog_pixel_payload() {
		return array(
			'mode'             => 'catalog',
			'funnelType'       => 'catalog_grid',
			'dedicatedPixelId' => '',
			'capiEnabled'      => false,
			'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT',
			'integrations'     => array(
				'pys'   => defined( 'PYS_VERSION' ) || defined( 'PYS_FREE_VERSION' ) || class_exists( 'PixelYourSite\\PYS' ),
				'fb4wc' => class_exists( 'WC_Facebookcommerce' ),
			),
		);
	}

	/**
	 * Full Meta Pixel checkout payload for Catalog & Category Direct Checkout pages (`/checkout/?wcipc_direct=1`).
	 * Works accurately for BOTH single-item AND multi-item carts!
	 */
	public static function get_checkout_pixel_payload() {
		if ( ! self::is_direct_checkout_page() ) {
			return null;
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$cart_items = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart() : array();
		if ( empty( $cart_items ) ) {
			return null;
		}

		$currency      = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT';
		$products_map  = array();
		$cart_contents = array();
		$content_ids   = array();
		$num_items     = 0;
		$first_pid     = 0;
		$first_qty     = 1;

		foreach ( $cart_items as $item ) {
			$pid  = intval( ! empty( $item['variation_id'] ) ? $item['variation_id'] : ( $item['product_id'] ?? 0 ) );
			$qty  = max( 1, intval( $item['quantity'] ?? 1 ) );
			$prod = $pid > 0 ? wc_get_product( $pid ) : false;
			if ( ! $prod ) {
				continue;
			}
			$price = floatval( wc_get_price_to_display( $prod ) );
			if ( $price <= 0 ) {
				$price = floatval( $prod->get_price() );
			}
			$price = round( $price, 2 );

			if ( 0 === $first_pid ) {
				$first_pid = $pid;
				$first_qty = $qty;
			}

			$products_map[ strval( $pid ) ] = array(
				'id'    => strval( $pid ),
				'sku'   => (string) $prod->get_sku(),
				'name'  => wp_strip_all_tags( $prod->get_name() ),
				'price' => $price,
			);
			$content_ids[]   = strval( $pid );
			$cart_contents[] = array(
				'id'         => strval( $pid ),
				'quantity'   => $qty,
				'item_price' => $price,
			);
			$num_items += $qty;
		}

		if ( empty( $products_map ) ) {
			return null;
		}

		$cart_total = ( function_exists( 'WC' ) && WC()->cart ) ? round( floatval( WC()->cart->get_total( 'edit' ) ), 2 ) : 0;
		if ( $cart_total <= 0 ) {
			foreach ( $cart_contents as $cc ) {
				$cart_total += ( floatval( $cc['item_price'] ) * intval( $cc['quantity'] ) );
			}
			$cart_total = round( $cart_total, 2 );
		}

		$req_token = substr( md5( wp_generate_uuid4() ), 0, 12 );

		return array(
			'mode'             => 'offer',
			'funnelType'       => 'catalog_checkout',
			'offerId'          => 0,
			'dedicatedPixelId' => '',
			'capiEnabled'      => false,
			'currency'         => $currency,
			'defaultProductId' => strval( $first_pid ),
			'defaultQuantity'  => $first_qty,
			'cartTotal'        => $cart_total,
			'cartContentIds'   => array_values( array_unique( $content_ids ) ),
			'cartContents'     => $cart_contents,
			'cartNumItems'     => max( 1, $num_items ),
			'products'         => $products_map,
			'upsellProducts'   => array(),
			'eventIds'         => array(
				'viewContent'      => 'wcipc_vc_' . $first_pid . '_' . $req_token,
				'addToCart'        => 'wcipc_atc_' . $first_pid . '_' . $req_token,
				'initiateCheckout' => 'wcipc_ic_' . $first_pid . '_' . $req_token,
				'addPaymentInfo'   => 'wcipc_api_' . $first_pid . '_' . $req_token,
			),
			'integrations'     => array(
				'pys'   => defined( 'PYS_VERSION' ) || defined( 'PYS_FREE_VERSION' ) || class_exists( 'PixelYourSite\\PYS' ),
				'fb4wc' => class_exists( 'WC_Facebookcommerce' ),
			),
		);
	}

	/**
	 * Strip `ajax_add_to_cart` class and tag our button with `wcipc-catalog-direct-btn` so clicks navigate directly.
	 */
	public function filter_loop_button_args( $args, $product ) {
		if ( ! ( $product instanceof WC_Product ) || ! $this->should_apply_on_current_page() ) {
			return $args;
		}

		$settings = self::get_settings();
		if ( empty( $settings['convert_to_direct'] ) ) {
			return $args;
		}

		if ( ! $product->is_in_stock() || $product->is_type( array( 'external', 'grouped' ) ) ) {
			return $args;
		}

		$classes = isset( $args['class'] ) ? (string) $args['class'] : 'button';
		$classes = preg_replace( '/\bajax_add_to_cart\b/', '', $classes );
		$classes = trim( preg_replace( '/\s+/', ' ', $classes . ' wcipc-catalog-direct-btn' ) );

		$args['class'] = $classes;
		if ( ! isset( $args['attributes'] ) || ! is_array( $args['attributes'] ) ) {
			$args['attributes'] = array();
		}
		$args['attributes']['data-wcipc-pixel'] = $this->get_button_pixel_attr_json( $product );
		return $args;
	}

	/**
	 * Defense-in-depth HTML filter for themes that hardcode `ajax_add_to_cart` in their loop button templates.
	 */
	public function filter_loop_button_html( $html, $product, $args = array() ) {
		if ( ! ( $product instanceof WC_Product ) || ! $this->should_apply_on_current_page() ) {
			return $html;
		}

		$settings = self::get_settings();
		if ( empty( $settings['convert_to_direct'] ) ) {
			return $html;
		}

		if ( ! $product->is_in_stock() || $product->is_type( array( 'external', 'grouped' ) ) ) {
			return $html;
		}

		$html = preg_replace( '/\bajax_add_to_cart\b/', '', (string) $html );
		if ( false === strpos( $html, 'wcipc-catalog-direct-btn' ) ) {
			$html = preg_replace( '/class=(["\'])/i', 'class=$1wcipc-catalog-direct-btn ', $html, 1 );
		}
		if ( false === strpos( $html, 'data-wcipc-pixel' ) ) {
			$px_attr = esc_attr( $this->get_button_pixel_attr_json( $product ) );
			$html    = preg_replace( '/<a\b/i', '<a data-wcipc-pixel="' . $px_attr . '"', $html, 1 );
		}
		return $html;
	}

	/**
	 * Rewrite WooCommerce Block Theme `woocommerce/product-button` blocks cleanly for Direct Checkout.
	 */
	public function filter_block_product_button( $block_content, $block ) {
		if ( '' === trim( (string) $block_content ) || ! $this->should_apply_on_current_page() ) {
			return $block_content;
		}

		$settings = self::get_settings();
		if ( empty( $settings['convert_to_direct'] ) ) {
			return $block_content;
		}

		$product_id = 0;
		if ( preg_match( '/data-product_id=["\'](\d+)["\']/', $block_content, $m ) ) {
			$product_id = intval( $m[1] );
		} elseif ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) {
			$product_id = intval( $GLOBALS['product']->get_id() );
		} elseif ( get_the_ID() > 0 && 'product' === get_post_type( get_the_ID() ) ) {
			$product_id = intval( get_the_ID() );
		}

		if ( $product_id <= 0 ) {
			return $block_content;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_in_stock() || $product->is_type( array( 'external', 'grouped' ) ) ) {
			return $block_content;
		}

		$direct_url = $this->build_direct_url_for_product( $product, $settings );
		$label      = $this->filter_loop_button_text( $product->add_to_cart_text(), $product );

		$px_attr = $this->get_button_pixel_attr_json( $product );
		return sprintf(
			'<div class="wp-block-button wc-block-components-product-button wcipc-block-direct-wrap"><a href="%s" data-wcipc-pixel="%s" class="wp-block-button__link wp-element-button button wcipc-catalog-direct-btn">%s</a></div>',
			esc_url( $direct_url ),
			esc_attr( $px_attr ),
			esc_html( $label )
		);
	}

	/**
	 * Rewrite WooCommerce Block Theme `woocommerce/product-image` blocks to slide product gallery images when present.
	 */
	public function filter_block_product_image( $block_content, $block ) {
		if ( '' === trim( (string) $block_content ) || false !== strpos( (string) $block_content, 'wcipc-cat-gallery-slider-wrap' ) || ! $this->should_apply_gallery_slider() ) {
			return $block_content;
		}

		$product_id = 0;
		if ( ! empty( $GLOBALS['product'] ) && ( $GLOBALS['product'] instanceof WC_Product ) ) {
			$product_id = intval( $GLOBALS['product']->get_id() );
		} elseif ( preg_match( '/data-product[_-]id=["\'](\d+)["\']/', (string) $block_content, $m ) ) {
			$product_id = intval( $m[1] );
		} elseif ( get_the_ID() > 0 && 'product' === get_post_type( get_the_ID() ) ) {
			$product_id = intval( get_the_ID() );
		}

		if ( $product_id <= 0 ) {
			return $block_content;
		}

		$product = wc_get_product( $product_id );
		if ( ! ( $product instanceof WC_Product ) ) {
			return $block_content;
		}

		$has_link    = ( false !== stripos( (string) $block_content, '<a ' ) );
		$slider_html = $this->render_catalog_slider_for_product( $product, $has_link ? (string) $product->get_permalink() : '' );
		if ( '' === $slider_html ) {
			return $block_content;
		}

		$badge_html = '';
		if ( preg_match( '/<div[^>]*wc-block-components-product-sale-badge[^>]*>.*?<\/div>/is', (string) $block_content, $bm ) ) {
			$badge_html = $bm[0];
		} elseif ( preg_match( '/<span[^>]*wc-block-grid__product-onsale[^>]*>.*?<\/span>/is', (string) $block_content, $bm ) ) {
			$badge_html = $bm[0];
		}

		return '<div class="wc-block-components-product-image wc-block-grid__product-image wcipc-cat-gallery-slider-wrap">' . $badge_html . $slider_html . '</div>';
	}

	/**
	 * Support legacy WooCommerce Product Grid blocks (`wc-block-grid__product`) when products have Gallery Images.
	 */
	public function filter_blocks_product_grid_item_html( $html, $data, $product ) {
		if (
			'' === trim( (string) $html ) ||
			! ( $product instanceof WC_Product ) ||
			false !== strpos( (string) $html, 'wcipc-cat-gallery-slider-wrap' ) ||
			! $this->should_apply_gallery_slider()
		) {
			return $html;
		}

		$permalink   = (string) $product->get_permalink();
		$slider_html = $this->render_catalog_slider_for_product( $product, $permalink );
		if ( '' === $slider_html ) {
			return $html;
		}

		$img_div_pattern = '<div[^>]*class=["\'][^"\']*wc-block-grid__product-image[^"\']*["\'][^>]*>(?:(?!<\/?div\b).|<div\b[^>]*>.*?<\/div>)*<\/div>';
		$linked_pattern  = '/(<a\b[^>]*class=["\'][^"\']*wc-block-grid__product-link[^"\']*["\'][^>]*>)\s*' . $img_div_pattern . '/is';

		if ( preg_match( $linked_pattern, (string) $html ) ) {
			return preg_replace_callback(
				$linked_pattern,
				function ( $matches ) use ( $slider_html ) {
					return '<div class="wc-block-grid__product-image wcipc-cat-gallery-slider-wrap">' . $slider_html . '</div>' . $matches[1];
				},
				(string) $html,
				1
			);
		}

		return preg_replace_callback(
			'/' . $img_div_pattern . '/is',
			function () use ( $slider_html ) {
				return '<div class="wc-block-grid__product-image wcipc-cat-gallery-slider-wrap">' . $slider_html . '</div>';
			},
			(string) $html,
			1
		);
	}

	/**
	 * Whether Independent Blank Canvas Mode is active for Catalog/Category pages or Catalog Direct Checkout.
	 */
	public static function is_canvas_mode_active() {
		if ( is_admin() || wp_doing_ajax() ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['landing_canvas'] ) ) {
			return false;
		}
		if ( self::is_direct_checkout_page() ) {
			return true;
		}
		return (
			( function_exists( 'is_shop' ) && is_shop() ) ||
			( function_exists( 'is_product_category' ) && is_product_category() ) ||
			( function_exists( 'is_product_tag' ) && is_product_tag() ) ||
			( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() )
		);
	}

	/**
	 * Determine whether Catalog & Category Header/Footer custom scripts should run on the current page.
	 * Never bleeds onto Single Product pages, Offer Funnels, Cart, Account, or Thank You pages.
	 */
	public static function is_catalog_script_context() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! did_action( 'wp' ) ) {
			return false;
		}
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['scripts_enabled'] ) ) {
			return false;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return false;
		}
		if ( class_exists( 'WCIPC_Pixel' ) && WCIPC_Pixel::is_custom_thankyou_request() ) {
			return false;
		}
		if ( self::is_direct_checkout_page() ) {
			return true;
		}
		if ( ( function_exists( 'is_product' ) && is_product() ) || ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return false;
		}
		if ( ! empty( $GLOBALS['wcipc_selector_data'] ) || ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::detect_page_offer_id() > 0 ) ) {
			return false;
		}
		$is_archive = (
			( function_exists( 'is_shop' ) && is_shop() ) ||
			( function_exists( 'is_product_category' ) && is_product_category() ) ||
			( function_exists( 'is_product_tag' ) && is_product_tag() ) ||
			( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() )
		);
		if ( $is_archive ) {
			return (bool) apply_filters( 'wcipc_is_catalog_scripts_context', true, $settings );
		}

		$matched_grid = false;
		if ( 'archives_only' !== ( $settings['scope'] ?? 'all_grids' ) && is_singular() ) {
			$post = get_post( get_queried_object_id() );
			if ( $post ) {
				$raw_content = (string) $post->post_content;
				if ( preg_match( '/\[(?:products|product_category|recent_products|sale_products|best_selling_products|top_rated_products|featured_products)\b|<!--\s*wp:woocommerce\/(?:product-collection|all-products|product-category|handpicked-products|product-new|product-best-sellers|product-on-sale|product-top-rated)\b/i', $raw_content ) ) {
					$matched_grid = true;
				}
			}
		}

		return (bool) apply_filters( 'wcipc_is_catalog_scripts_context', $matched_grid, $settings );
	}

	/**
	 * Output non-visual Catalog Header Scripts & Custom CSS inside `<head>`.
	 */
	public function print_catalog_header_scripts() {
		if ( ! $this->is_authorized() || ! self::is_catalog_script_context() || ! class_exists( 'WCIPC_Custom_Scripts' ) ) {
			return;
		}
		$settings     = self::get_settings();
		$before_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'before', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
		if ( '' !== $before_parts['head'] ) {
			self::$head_before_printed = true;
			echo "\n<!-- FunnelCrafts Catalog & Category Header Scripts & Custom CSS -->\n";
			echo $before_parts['head'] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html head injection.
			echo "<!-- /FunnelCrafts Catalog & Category Header Scripts & Custom CSS -->\n";
		}
	}

	/**
	 * Render visual HTML header block (e.g., promo banner `<section>`) before the shop/category product loop.
	 */
	public static function maybe_render_visual_header_html() {
		if ( self::$visual_before_printed || ! self::is_catalog_script_context() || self::is_direct_checkout_page() || ! class_exists( 'WCIPC_Custom_Scripts' ) ) {
			return;
		}
		$settings     = self::get_settings();
		$before_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'before', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
		if ( '' !== $before_parts['visual'] ) {
			self::$visual_before_printed = true;
			echo "\n<!-- FunnelCrafts Catalog & Category Header Block -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-cat-before-loop">' . $before_parts['visual'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html banner/CSS/JS injection.
			echo "\n<!-- /FunnelCrafts Catalog & Category Header Block -->\n";
		}
	}

	/**
	 * Render visual HTML footer block after the shop/category product loop.
	 */
	public static function maybe_render_visual_footer_html() {
		if ( self::$after_printed || self::$visual_after_printed || ! self::is_catalog_script_context() || self::is_direct_checkout_page() || ! class_exists( 'WCIPC_Custom_Scripts' ) ) {
			return;
		}
		$settings    = self::get_settings();
		$after_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'after', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
		if ( '' !== $after_parts['visual'] ) {
			self::$visual_after_printed = true;
			echo "\n<!-- FunnelCrafts Catalog & Category Footer Block -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-cat-after-loop">' . $after_parts['visual'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html footer block/CSS/JS injection.
			echo "\n<!-- /FunnelCrafts Catalog & Category Footer Block -->\n";
		}
	}

	/**
	 * For Block Themes (FSE) rendering `woocommerce/product-collection`, `woocommerce/all-products`,
	 * or `woocommerce/legacy-template`, wrap any visual Catalog Header/Footer HTML cleanly around the grid.
	 */
	public function filter_catalog_block_visual_scripts( $block_content, $block ) {
		if ( ! is_array( $block ) || empty( $block['blockName'] ) || ! $this->is_authorized() || ! self::is_catalog_script_context() || self::is_direct_checkout_page() ) {
			return $block_content;
		}
		$target_blocks = array(
			'woocommerce/product-collection',
			'woocommerce/all-products',
			'woocommerce/legacy-template',
			'woocommerce/product-category',
		);
		if ( ! in_array( $block['blockName'], $target_blocks, true ) || ! class_exists( 'WCIPC_Custom_Scripts' ) ) {
			return $block_content;
		}
		$prefix = '';
		$suffix = '';
		if ( ! self::$head_before_printed && ! self::$visual_before_printed ) {
			ob_start();
			self::maybe_render_visual_header_html();
			$prefix = ob_get_clean();
		}
		if ( ! self::$after_printed ) {
			ob_start();
			self::maybe_render_visual_footer_html();
			$suffix = ob_get_clean();
		}
		return $prefix . $block_content . $suffix;
	}

	/**
	 * Output Catalog Footer Scripts & Custom CSS before `</body>` (or fallback if not yet printed).
	 */
	public function print_catalog_footer_scripts() {
		if ( ! $this->is_authorized() || self::$after_printed || ! self::is_catalog_script_context() || ! class_exists( 'WCIPC_Custom_Scripts' ) ) {
			return;
		}
		$settings    = self::get_settings();
		$after_parts = WCIPC_Custom_Scripts::get_section_output_parts( $settings, 'after', 'wcipc-cat', 'header_code', 'footer_code', 'catalog' );
		$footer      = self::$visual_after_printed ? $after_parts['head'] : $after_parts['all'];
		if ( '' === $footer ) {
			return;
		}
		self::$after_printed = true;
		echo "\n<!-- FunnelCrafts Catalog & Category Footer Scripts & Custom CSS -->\n";
		echo $footer . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html footer injection.
		echo "<!-- /FunnelCrafts Catalog & Category Footer Scripts & Custom CSS -->\n";
	}

	/**
	 * Add body class marker when Catalog & Category Customizer is active on this page.
	 */
	public function add_body_class( $classes ) {
		if ( $this->should_apply_on_current_page() ) {
			$classes[] = 'wcipc-catalog-active';
		}
		if ( $this->should_apply_gallery_slider() ) {
			$classes[] = 'wcipc-catalog-gallery-slider';
		}
		if ( $this->is_authorized() && self::is_canvas_mode_active() ) {
			$classes[] = 'wcipc-cat-canvas-page';
		}
		return $classes;
	}

	/**
	 * Print scoped, zero-FOUC inline CSS in `<head>` for catalog buttons, product titles, prices, badges & cards.
	 */
	public function print_catalog_inline_css() {
		if ( self::is_canvas_mode_active() ) {
			if ( wp_style_is( 'woocommerce-general', 'registered' ) ) {
				wp_enqueue_style( 'woocommerce-general' );
			}
			if ( wp_style_is( 'woocommerce-layout', 'registered' ) ) {
				wp_enqueue_style( 'woocommerce-layout' );
			}
		}

		if ( ! $this->should_apply_on_current_page() ) {
			return;
		}

		$s = self::get_settings();

		$btn_bg       = sanitize_hex_color( $s['button_bg_color'] ?? '#ea580c' ) ?: '#ea580c';
		$btn_hover_bg = sanitize_hex_color( $s['button_hover_bg_color'] ?? '#c2410c' ) ?: '#c2410c';
		$btn_txt      = sanitize_hex_color( $s['button_text_color'] ?? '#ffffff' ) ?: '#ffffff';
		$btn_h_txt    = sanitize_hex_color( $s['button_hover_text_color'] ?? '#ffffff' ) ?: '#ffffff';
		$btn_fs       = max( 11, min( 24, intval( $s['button_font_size'] ?? 14 ) ) );
		$btn_fw       = in_array( (string) ( $s['button_font_weight'] ?? '700' ), array( '400', '500', '600', '700', '800' ), true ) ? (string) $s['button_font_weight'] : '700';
		$btn_py       = max( 5, min( 26, intval( $s['button_padding_y'] ?? 10 ) ) );
		$btn_rad      = max( 0, min( 50, intval( $s['button_border_radius'] ?? 8 ) ) );
		$btn_full     = ! empty( $s['button_full_width'] );

		$t_color      = sanitize_hex_color( $s['title_color'] ?? '#0f172a' ) ?: '#0f172a';
		$t_h_color    = sanitize_hex_color( $s['title_hover_color'] ?? '#ea580c' ) ?: '#ea580c';
		$t_fs         = max( 11, min( 34, intval( $s['title_font_size'] ?? 16 ) ) );
		$t_fs_m       = max( 10, min( 28, intval( $s['title_font_size_mobile'] ?? 14 ) ) );
		$t_fw         = in_array( (string) ( $s['title_font_weight'] ?? '600' ), array( '400', '500', '600', '700', '800' ), true ) ? (string) $s['title_font_weight'] : '600';
		$t_clamp      = ! empty( $s['title_clamp_lines'] );

		$p_color      = sanitize_hex_color( $s['price_color'] ?? '#ea580c' ) ?: '#ea580c';
		$p_old_color  = sanitize_hex_color( $s['price_old_color'] ?? '#94a3b8' ) ?: '#94a3b8';
		$p_fs         = max( 11, min( 34, intval( $s['price_font_size'] ?? 16 ) ) );
		$p_fs_m       = max( 10, min( 28, intval( $s['price_font_size_mobile'] ?? 14 ) ) );
		$p_fw         = in_array( (string) ( $s['price_font_weight'] ?? '700' ), array( '400', '500', '600', '700', '800' ), true ) ? (string) $s['price_font_weight'] : '700';

		$sale_bg      = sanitize_hex_color( $s['sale_badge_bg'] ?? '#e11d48' ) ?: '#e11d48';
		$sale_txt     = sanitize_hex_color( $s['sale_badge_text'] ?? '#ffffff' ) ?: '#ffffff';
		$center_cards = ! empty( $s['center_align_cards'] );
		$card_box     = ! empty( $s['card_box_style'] );
		$card_rad     = max( 0, min( 32, intval( $s['card_border_radius'] ?? 12 ) ) );
		$cols_desktop = intval( $s['grid_columns_desktop'] ?? 0 );
		if ( $cols_desktop < 2 || $cols_desktop > 6 ) {
			$cols_desktop = 0;
		}
		$cols_mobile  = intval( $s['grid_columns_mobile'] ?? 0 );
		if ( $cols_mobile < 1 || $cols_mobile > 3 ) {
			$cols_mobile = 0;
		}

		$css = '';

		// 1. Direct Checkout / Catalog Button Styles.
		$btn_width_rule = $btn_full
			? 'width:100% !important;display:inline-flex !important;justify-content:center !important;align-items:center !important;box-sizing:border-box !important;'
			: 'width:auto !important;display:inline-flex !important;justify-content:center !important;align-items:center !important;';

		$css .= sprintf(
			'body.wcipc-catalog-active ul.products li.product a.button,
			body.wcipc-catalog-active ul.products li.product button.button,
			body.wcipc-catalog-active .wc-block-grid__product .wp-block-button__link,
			body.wcipc-catalog-active .wc-block-product .wp-block-button__link,
			body.wcipc-catalog-active a.wcipc-catalog-direct-btn{
				background-color:%1$s !important;
				border:1px solid %1$s !important;
				color:%2$s !important;
				font-size:%3$dpx !important;
				font-weight:%4$s !important;
				padding:%5$dpx 16px !important;
				border-radius:%6$dpx !important;
				line-height:1.3 !important;
				text-decoration:none !important;
				text-align:center !important;
				transition:background-color .18s ease,border-color .18s ease,color .18s ease,transform .15s ease,box-shadow .18s ease !important;
				%7$s
			}
			body.wcipc-catalog-active ul.products li.product > a.button,
			body.wcipc-catalog-active ul.products li.product > button.button,
			body.wcipc-catalog-active ul.products li.product > a.wcipc-catalog-direct-btn,
			body.wcipc-catalog-active .wcipc-block-direct-wrap,
			body.wcipc-catalog-active .wc-block-grid__product-add-to-cart{
				margin-top:10px !important;
			}
			body.wcipc-catalog-active .wcipc-block-direct-wrap{
				width:%10$s !important;
			}
			body.wcipc-catalog-active .wcipc-block-direct-wrap a.wcipc-catalog-direct-btn{
				margin-top:0 !important;
			}
			body.wcipc-catalog-active ul.products li.product a.button:hover,
			body.wcipc-catalog-active ul.products li.product button.button:hover,
			body.wcipc-catalog-active .wc-block-grid__product .wp-block-button__link:hover,
			body.wcipc-catalog-active .wc-block-product .wp-block-button__link:hover,
			body.wcipc-catalog-active a.wcipc-catalog-direct-btn:hover{
				background-color:%8$s !important;
				border-color:%8$s !important;
				color:%9$s !important;
				transform:translateY(-1px);
				box-shadow:0 6px 16px rgba(15,23,42,.12) !important;
			}',
			$btn_bg,
			$btn_txt,
			$btn_fs,
			$btn_fw,
			$btn_py,
			$btn_rad,
			$btn_width_rule,
			$btn_hover_bg,
			$btn_h_txt,
			$btn_full ? '100%' : 'auto'
		);

		// 2. Product Title Styles (Classic + Block Themes).
		$clamp_rule = $t_clamp
			? 'display:-webkit-box !important;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;'
			: '';

		$css .= sprintf(
			'body.wcipc-catalog-active ul.products li.product .woocommerce-loop-product__title,
			body.wcipc-catalog-active ul.products li.product h2.woocommerce-loop-product__title,
			body.wcipc-catalog-active ul.products li.product .woocommerce-loop-product__title a,
			body.wcipc-catalog-active .wc-block-grid__product-title,
			body.wcipc-catalog-active .wc-block-product .wp-block-post-title,
			body.wcipc-catalog-active .wc-block-product .wp-block-post-title a{
				color:%1$s !important;
				font-size:%2$dpx !important;
				font-weight:%3$s !important;
				line-height:1.35 !important;
				text-decoration:none !important;
				transition:color .16s ease;
				%4$s
			}
			body.wcipc-catalog-active ul.products li.product a:hover .woocommerce-loop-product__title,
			body.wcipc-catalog-active ul.products li.product .woocommerce-loop-product__title a:hover,
			body.wcipc-catalog-active .wc-block-grid__product a:hover .wc-block-grid__product-title,
			body.wcipc-catalog-active .wc-block-product .wp-block-post-title a:hover{
				color:%5$s !important;
			}',
			$t_color,
			$t_fs,
			$t_fw,
			$clamp_rule,
			$t_h_color
		);

		// 3. Product Price & Old Sale Price Styles.
		$css .= sprintf(
			'body.wcipc-catalog-active ul.products li.product .price,
			body.wcipc-catalog-active ul.products li.product .price ins,
			body.wcipc-catalog-active ul.products li.product .price .amount,
			body.wcipc-catalog-active .wc-block-grid__product-price,
			body.wcipc-catalog-active .wc-block-grid__product-price ins,
			body.wcipc-catalog-active .wc-block-components-product-price,
			body.wcipc-catalog-active .wc-block-components-product-price ins{
				color:%1$s !important;
				font-size:%2$dpx !important;
				font-weight:%3$s !important;
				text-decoration:none !important;
			}
			body.wcipc-catalog-active ul.products li.product .price del,
			body.wcipc-catalog-active ul.products li.product .price del .amount,
			body.wcipc-catalog-active .wc-block-grid__product-price del,
			body.wcipc-catalog-active .wc-block-components-product-price del{
				color:%4$s !important;
				font-size:%5$dpx !important;
				font-weight:500 !important;
				opacity:0.88 !important;
				text-decoration:line-through !important;
			}',
			$p_color,
			$p_fs,
			$p_fw,
			$p_old_color,
			max( 10, $p_fs - 2 )
		);

		// 4. Sale Badge Colors.
		$css .= sprintf(
			'body.wcipc-catalog-active ul.products li.product span.onsale,
			body.wcipc-catalog-active .wc-block-grid__product-onsale,
			body.wcipc-catalog-active .wc-block-components-product-sale-badge{
				background-color:%1$s !important;
				border-color:%1$s !important;
				color:%2$s !important;
			}',
			$sale_bg,
			$sale_txt
		);

		// 5. Optional Center Align & Clean Card Box Polish.
		if ( $center_cards ) {
			$css .= 'body.wcipc-catalog-active ul.products li.product,
			body.wcipc-catalog-active .wc-block-grid__product,
			body.wcipc-catalog-active .wc-block-product{
				text-align:center !important;
			}
			body.wcipc-catalog-active ul.products li.product .star-rating{
				margin-left:auto !important;
				margin-right:auto !important;
			}';
		}

		if ( $card_box ) {
			$css .= sprintf(
				'body.wcipc-catalog-active ul.products li.product,
				body.wcipc-catalog-active .wc-block-grid__product,
				body.wcipc-catalog-active .wc-block-product{
					background:#ffffff !important;
					border:1px solid #e2e8f0 !important;
					border-radius:%1$dpx !important;
					padding:12px !important;
					box-shadow:0 2px 10px rgba(15,23,42,.05) !important;
					transition:transform .18s ease,box-shadow .18s ease !important;
				}
				body.wcipc-catalog-active ul.products li.product:hover,
				body.wcipc-catalog-active .wc-block-grid__product:hover,
				body.wcipc-catalog-active .wc-block-product:hover{
					transform:translateY(-2px);
					box-shadow:0 10px 24px rgba(15,23,42,.09) !important;
				}
				body.wcipc-catalog-active ul.products li.product img:not(.swiftslide-img),
				body.wcipc-catalog-active .wc-block-grid__product img:not(.swiftslide-img){
					border-radius:%2$dpx !important;
				}',
				$card_rad,
				max( 0, $card_rad - 4 )
			);
		}

		// 6. Responsive Mobile Font Sizes.
		$css .= sprintf(
			'@media (max-width:640px){
				body.wcipc-catalog-active ul.products li.product .woocommerce-loop-product__title,
				body.wcipc-catalog-active ul.products li.product h2.woocommerce-loop-product__title,
				body.wcipc-catalog-active .wc-block-grid__product-title,
				body.wcipc-catalog-active .wc-block-product .wp-block-post-title{
					font-size:%1$dpx !important;
				}
				body.wcipc-catalog-active ul.products li.product .price,
				body.wcipc-catalog-active ul.products li.product .price ins,
				body.wcipc-catalog-active ul.products li.product .price .amount,
				body.wcipc-catalog-active .wc-block-grid__product-price,
				body.wcipc-catalog-active .wc-block-components-product-price{
					font-size:%2$dpx !important;
				}
				body.wcipc-catalog-active ul.products li.product .price del,
				body.wcipc-catalog-active ul.products li.product .price del .amount{
					font-size:%3$dpx !important;
				}
			}',
			$t_fs_m,
			$p_fs_m,
			max( 10, $p_fs_m - 2 )
		);

		// 7. Device-Based Responsive Product Grid Columns (Desktop, Tablet & Mobile).
		if ( $cols_desktop > 0 ) {
			$cols_tablet = min( $cols_desktop, 3 );
			$css .= sprintf(
				'body.wcipc-catalog-active ul.products,
				body.wcipc-catalog-active .wc-block-grid__products,
				body.wcipc-catalog-active ul.wc-block-product-template{
					display:grid !important;
					grid-template-columns:repeat(%1$d,minmax(0,1fr)) !important;
					gap:20px !important;
					margin-left:0 !important;
					margin-right:0 !important;
				}
				body.wcipc-catalog-active ul.products::before,
				body.wcipc-catalog-active ul.products::after,
				body.wcipc-catalog-active .wc-block-grid__products::before,
				body.wcipc-catalog-active .wc-block-grid__products::after{
					content:none !important;
					display:none !important;
				}
				body.wcipc-catalog-active ul.products li.product,
				body.wcipc-catalog-active .wc-block-grid__product,
				body.wcipc-catalog-active ul.wc-block-product-template > li{
					width:100%% !important;
					max-width:100%% !important;
					margin:0 !important;
					float:none !important;
					clear:none !important;
					box-sizing:border-box !important;
				}
				@media (max-width:991px) and (min-width:641px){
					body.wcipc-catalog-active ul.products,
					body.wcipc-catalog-active .wc-block-grid__products,
					body.wcipc-catalog-active ul.wc-block-product-template{
						grid-template-columns:repeat(%2$d,minmax(0,1fr)) !important;
						gap:16px !important;
					}
				}',
				$cols_desktop,
				$cols_tablet
			);
		}

		if ( $cols_mobile > 0 ) {
			$css .= sprintf(
				'@media (max-width:640px){
					body.wcipc-catalog-active ul.products,
					body.wcipc-catalog-active .wc-block-grid__products,
					body.wcipc-catalog-active ul.wc-block-product-template{
						display:grid !important;
						grid-template-columns:repeat(%1$d,minmax(0,1fr)) !important;
						gap:12px !important;
						margin-left:0 !important;
						margin-right:0 !important;
					}
					body.wcipc-catalog-active ul.products::before,
					body.wcipc-catalog-active ul.products::after{
						content:none !important;
						display:none !important;
					}
					body.wcipc-catalog-active ul.products li.product,
					body.wcipc-catalog-active .wc-block-grid__product,
					body.wcipc-catalog-active ul.wc-block-product-template > li{
						width:100%% !important;
						max-width:100%% !important;
						margin:0 !important;
						float:none !important;
						clear:none !important;
						box-sizing:border-box !important;
					}
				}',
				$cols_mobile
			);
		}

		$css = preg_replace( '/\s+/', ' ', trim( $css ) );
		echo '<style id="wcipc-catalog-custom-css">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Save Catalog & Category Customizer settings from FunnelCrafts dashboard.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_save_catalog_nonce' );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted          = wp_unslash( $_POST );
		$allowed_weights = array( '400', '500', '600', '700', '800' );

		$btn_fw = isset( $posted['wcipc_cat_btn_weight'] ) && in_array( (string) $posted['wcipc_cat_btn_weight'], $allowed_weights, true )
			? (string) $posted['wcipc_cat_btn_weight']
			: '700';
		$t_fw   = isset( $posted['wcipc_cat_title_weight'] ) && in_array( (string) $posted['wcipc_cat_title_weight'], $allowed_weights, true )
			? (string) $posted['wcipc_cat_title_weight']
			: '600';
		$p_fw   = isset( $posted['wcipc_cat_price_weight'] ) && in_array( (string) $posted['wcipc_cat_price_weight'], $allowed_weights, true )
			? (string) $posted['wcipc_cat_price_weight']
			: '700';

		$raw_desk_cols = isset( $posted['wcipc_cat_cols_desktop'] ) ? intval( $posted['wcipc_cat_cols_desktop'] ) : 4;
		$cols_desktop  = in_array( $raw_desk_cols, array( 0, 2, 3, 4, 5, 6 ), true ) ? $raw_desk_cols : 4;
		$raw_mob_cols  = isset( $posted['wcipc_cat_cols_mobile'] ) ? intval( $posted['wcipc_cat_cols_mobile'] ) : 2;
		$cols_mobile   = in_array( $raw_mob_cols, array( 0, 1, 2, 3 ), true ) ? $raw_mob_cols : 2;

		$existing         = self::get_settings();
		$can_edit_scripts = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit();
		$max_code_bytes   = class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::MAX_OFFER_CODE_BYTES : 204800;
		$url_conds        = class_exists( 'WCIPC_Custom_Scripts' )
			? WCIPC_Custom_Scripts::sanitize_posted_url_conditions( $posted, 'wcipc_cat_scripts_', $existing )
			: array(
				'scripts_condition_mode'  => (string) ( $existing['scripts_condition_mode'] ?? 'all' ),
				'scripts_condition_match' => (string) ( $existing['scripts_condition_match'] ?? 'all' ),
				'scripts_conditions'      => is_array( $existing['scripts_conditions'] ?? null ) ? $existing['scripts_conditions'] : array(),
			);

		$clean = array(
			'enabled'                 => ! empty( $posted['wcipc_cat_enabled'] ),
			'scope'                   => ( isset( $posted['wcipc_cat_scope'] ) && 'archives_only' === $posted['wcipc_cat_scope'] ) ? 'archives_only' : 'all_grids',
			'grid_columns_desktop'    => $cols_desktop,
			'grid_columns_mobile'     => $cols_mobile,
			'landing_canvas'          => ! empty( $posted['wcipc_cat_landing_canvas'] ),
			'scripts_enabled'           => $can_edit_scripts ? ! empty( $posted['wcipc_cat_scripts_enabled'] ) : ! empty( $existing['scripts_enabled'] ),
			'scripts_exclude_admins'    => $can_edit_scripts ? ! empty( $posted['wcipc_cat_scripts_exclude_admins'] ) : ! empty( $existing['scripts_exclude_admins'] ),
			'scripts_condition_mode'    => $url_conds['scripts_condition_mode'],
			'scripts_condition_match'   => $url_conds['scripts_condition_match'],
			'scripts_conditions'        => $url_conds['scripts_conditions'],
			'scripts_conditional_rules' => $can_edit_scripts && class_exists( 'WCIPC_Custom_Scripts' )
				? WCIPC_Custom_Scripts::sanitize_conditional_rules( $posted['wcipc_cat_scripts_rules'] ?? array(), $max_code_bytes )
				: ( is_array( $existing['scripts_conditional_rules'] ?? null ) ? $existing['scripts_conditional_rules'] : array() ),
			'header_code'               => $can_edit_scripts && isset( $posted['wcipc_cat_header_code'] )
				? WCIPC_Custom_Scripts::clean_raw_code( $posted['wcipc_cat_header_code'], $max_code_bytes )
				: (string) ( $existing['header_code'] ?? '' ),
			'footer_code'             => $can_edit_scripts && isset( $posted['wcipc_cat_footer_code'] )
				? WCIPC_Custom_Scripts::clean_raw_code( $posted['wcipc_cat_footer_code'], $max_code_bytes )
				: (string) ( $existing['footer_code'] ?? '' ),
			'convert_to_direct'        => ! empty( $posted['wcipc_cat_convert_direct'] ),
			'use_sp_checkout_thankyou' => ! empty( $posted['wcipc_cat_use_sp_ui'] ),
			'button_action'           => ( isset( $posted['wcipc_cat_btn_action'] ) && 'product_page' === $posted['wcipc_cat_btn_action'] ) ? 'product_page' : 'checkout',
			'replace_cart'            => ! empty( $posted['wcipc_cat_replace_cart'] ),
			'button_text'             => isset( $posted['wcipc_cat_btn_text'] ) ? sanitize_text_field( $posted['wcipc_cat_btn_text'] ) : '',
			'variable_button_text'    => isset( $posted['wcipc_cat_var_btn_text'] ) ? sanitize_text_field( $posted['wcipc_cat_var_btn_text'] ) : '',
			'button_bg_color'         => isset( $posted['wcipc_cat_btn_bg'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_btn_bg'] ) ?: '#ea580c' ) : '#ea580c',
			'button_hover_bg_color'   => isset( $posted['wcipc_cat_btn_hover_bg'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_btn_hover_bg'] ) ?: '#c2410c' ) : '#c2410c',
			'button_text_color'       => isset( $posted['wcipc_cat_btn_text_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_btn_text_color'] ) ?: '#ffffff' ) : '#ffffff',
			'button_hover_text_color' => isset( $posted['wcipc_cat_btn_hover_text_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_btn_hover_text_color'] ) ?: '#ffffff' ) : '#ffffff',
			'button_font_size'        => max( 11, min( 24, intval( $posted['wcipc_cat_btn_font_size'] ?? 14 ) ) ),
			'button_font_weight'      => $btn_fw,
			'button_padding_y'        => max( 5, min( 26, intval( $posted['wcipc_cat_btn_pad_y'] ?? 10 ) ) ),
			'button_border_radius'    => max( 0, min( 50, intval( $posted['wcipc_cat_btn_radius'] ?? 8 ) ) ),
			'button_full_width'       => ! empty( $posted['wcipc_cat_btn_full_width'] ),
			'title_color'             => isset( $posted['wcipc_cat_title_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_title_color'] ) ?: '#0f172a' ) : '#0f172a',
			'title_hover_color'       => isset( $posted['wcipc_cat_title_hover_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_title_hover_color'] ) ?: '#ea580c' ) : '#ea580c',
			'title_font_size'         => max( 11, min( 34, intval( $posted['wcipc_cat_title_size'] ?? 16 ) ) ),
			'title_font_size_mobile'  => max( 10, min( 28, intval( $posted['wcipc_cat_title_size_mobile'] ?? 14 ) ) ),
			'title_font_weight'       => $t_fw,
			'title_clamp_lines'       => ! empty( $posted['wcipc_cat_title_clamp'] ),
			'price_color'             => isset( $posted['wcipc_cat_price_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_price_color'] ) ?: '#ea580c' ) : '#ea580c',
			'price_old_color'         => isset( $posted['wcipc_cat_price_old_color'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_price_old_color'] ) ?: '#94a3b8' ) : '#94a3b8',
			'price_font_size'         => max( 11, min( 34, intval( $posted['wcipc_cat_price_size'] ?? 16 ) ) ),
			'price_font_size_mobile'  => max( 10, min( 28, intval( $posted['wcipc_cat_price_size_mobile'] ?? 14 ) ) ),
			'price_font_weight'       => $p_fw,
			'sale_badge_bg'           => isset( $posted['wcipc_cat_sale_bg'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_sale_bg'] ) ?: '#e11d48' ) : '#e11d48',
			'sale_badge_text'         => isset( $posted['wcipc_cat_sale_text'] ) ? ( sanitize_hex_color( $posted['wcipc_cat_sale_text'] ) ?: '#ffffff' ) : '#ffffff',
			'center_align_cards'      => ! empty( $posted['wcipc_cat_center_cards'] ),
			'card_box_style'          => ! empty( $posted['wcipc_cat_card_box'] ),
			'card_border_radius'      => max( 0, min( 32, intval( $posted['wcipc_cat_card_radius'] ?? 12 ) ) ),
		);

		if ( class_exists( 'SwiftSlide_Sanitizer' ) ) {
			$clean = array_merge(
				$clean,
				SwiftSlide_Sanitizer::sanitize_product_media_slider_settings(
					$posted,
					'wcipc_cat_',
					array(
						'gallery_border_radius' => 8,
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
					'page'        => 'wc-instant-checkout',
					'view'        => 'catalog',
					'cat_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

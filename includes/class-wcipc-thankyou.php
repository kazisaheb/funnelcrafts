<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Thankyou {

	private const TY_SEAL = '4e9c8539e738b4606362f900cf84f01cf672b62f2da503fa849567e18e716cd4';

	/**
	 * @var WCIPC_License
	 */
	private $license;

	/**
	 * Tracks whether the custom Thank You markup was already rendered via shortcode on the current request.
	 */
	private $shortcode_rendered = false;

	/**
	 * Track order IDs for which `woocommerce_thankyou` hooks have already been executed on this request.
	 *
	 * @var array<int,bool>
	 */
	private static $thankyou_hooks_fired = array();

	/**
	 * Tracks whether Thank You CSS was already printed inline in `<head>` (eliminates FOUC).
	 *
	 * @var bool
	 */
	private static $css_inlined         = false;
	private static $template_overridden = false;
	private static $block_ty_rendered   = false;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Save the Offer ID onto the order at checkout creation (100% HPOS compatible).
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_offer_id_to_order' ), 15, 2 );

		// Redirect to a custom WordPress page if the offer selected one.
		add_filter( 'woocommerce_get_checkout_order_received_url', array( $this, 'filter_order_received_url' ), 999, 2 );

		// Override WooCommerce's built-in checkout/thankyou.php template for offers using the built-in Thank You view.
		add_filter( 'wc_get_template', array( $this, 'override_thankyou_template' ), 999, 5 );

		// Shortcode [wcipc_thankyou] for custom WordPress / Elementor Thank You pages.
		add_shortcode( 'wcipc_thankyou', array( $this, 'render_thankyou_shortcode' ) );
		add_shortcode( 'funnelcrafts_thankyou', array( $this, 'render_thankyou_shortcode' ) );

		// Auto-render inside a selected custom WordPress page even if user forgot to place [wcipc_thankyou].
		add_filter( 'the_content', array( $this, 'maybe_auto_render_on_custom_page' ), 20 );

		// Support WooCommerce Block Themes (Order Confirmation Blocks) on `/checkout/order-received/` so
		// FunnelCrafts's Thank You page renders seamlessly on both Classic and Block Themes.
		add_filter( 'render_block', array( $this, 'filter_order_confirmation_blocks' ), 20, 2 );
		add_filter( 'the_content', array( $this, 'maybe_render_on_block_order_received' ), 999 );

		// Register stylesheet + print minified CSS early in `<head>` on Thank You pages to completely eliminate FOUC.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_thankyou_assets' ), 10 );
		add_action( 'wp_head', array( $this, 'print_inline_thankyou_css_in_head' ), 5 );
		add_filter( 'wp_headers', array( $this, 'filter_thankyou_headers' ), 20 );
		add_filter( 'wp_robots', array( $this, 'filter_thankyou_robots' ), 20 );
		add_action( 'template_redirect', array( $this, 'send_thankyou_nocache' ), 5 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'mark_thankyou_hook_fired' ), 1, 1 );
	}

	/**
	 * Send Referrer-Policy header on Thank You pages so order keys in URLs are not leaked to external referrers (S7).
	 */
	public function filter_thankyou_headers( $headers ) {
		if ( $this->is_thankyou_render_request() ) {
			$headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
		}
		return $headers;
	}

	/**
	 * Prevent search engines from indexing order confirmation / Thank You pages (S7).
	 */
	public function filter_thankyou_robots( $robots ) {
		if ( $this->is_thankyou_render_request() && is_array( $robots ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/**
	 * Prevent page caching on Thank You pages (S7).
	 */
	public function send_thankyou_nocache() {
		if ( $this->is_thankyou_render_request() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether Thank You CSS has already been printed inline in `<head>`.
	 */
	public static function is_css_inlined() {
		return self::$css_inlined;
	}

	/**
	 * Safely enqueue external `thankyou.css` only when not already inlined in `<head>`.
	 */
	public static function ensure_thankyou_style() {
		static $enqueued = false;
		if ( self::$css_inlined || $enqueued ) {
			return;
		}
		$enqueued = true;
		wp_enqueue_style( 'wcipc-thankyou' );
	}

	/**
	 * Detect early (before `wp_head` finishes) whether this request will render FunnelCrafts's Thank You UI.
	 */
	private function is_thankyou_render_request() {
		if ( is_admin() || wp_doing_ajax() ) {
			return false;
		}

		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return false;
		}

		// 1. Custom Thank You URL (?wcipc_order=...&key=...) or WooCommerce order-received endpoint.
		$order = self::resolve_verified_order_from_request();
		if ( $order instanceof WC_Order ) {
			$offer = self::get_offer_for_order( $order );
			if ( $offer && ! empty( $offer['thankyou_enabled'] ) ) {
				return true;
			}
		}

		// 2. Any singular page explicitly containing [wcipc_thankyou] or the Elementor Thank You widget.
		if ( is_singular() ) {
			$post_id = get_queried_object_id();
			if ( $post_id > 0 ) {
				$post = get_post( $post_id );
				if ( $post && strpos( (string) $post->post_content, 'wcipc_thankyou' ) !== false ) {
					return true;
				}
				if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
					$el_data = (string) get_post_meta( $post_id, '_elementor_data', true );
					if ( '' !== $el_data && ( strpos( $el_data, 'wcipc_thankyou' ) !== false ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Read and minify `assets/css/thankyou.css` (cached in transient per plugin version for zero disk overhead).
	 */
	private static function get_minified_thankyou_css() {
		$cache_key = 'wcipc_ty_css_min_' . md5( WCIPC_VERSION );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$css_file = WCIPC_PATH . 'assets/css/thankyou.css';
		if ( ! file_exists( $css_file ) || ! is_readable( $css_file ) ) {
			return '';
		}

		$css = (string) file_get_contents( $css_file );
		if ( '' === trim( $css ) ) {
			return '';
		}

		// Lightweight safe CSS minification.
		$css = preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = preg_replace( '/\s+/', ' ', $css );
		$css = preg_replace( '/\s*([{};:,>])\s*/', '$1', $css );
		$css = trim( (string) $css );

		if ( '' !== $css ) {
			set_transient( $cache_key, $css, WEEK_IN_SECONDS );
		}

		return $css;
	}

	/**
	 * Register dedicated Thank You page stylesheet (also enqueued in `<head>` inside Elementor editor/preview).
	 */
	public function register_thankyou_assets() {
		wp_register_style(
			'wcipc-thankyou',
			WCIPC_URL . 'assets/css/thankyou.css',
			array(),
			WCIPC_VERSION
		);

		$is_el_editor = class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor && \Elementor\Plugin::$instance->editor->is_edit_mode();
		if ( $is_el_editor ) {
			self::ensure_thankyou_style();
		}
	}

	/**
	 * Print minified Thank You CSS directly in `<head>` (priority 5) before any `<body>` HTML renders.
	 * Eliminates FOUC completely—even when caching plugins defer external stylesheets asynchronously.
	 */
	public function print_inline_thankyou_css_in_head() {
		if ( self::$css_inlined || ! $this->is_thankyou_render_request() ) {
			return;
		}

		$css = self::get_minified_thankyou_css();
		if ( '' === $css ) {
			return;
		}

		self::$css_inlined = true;
		echo '<style id="wcipc-thankyou-inline-css">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Save the active Offer ID to order meta during checkout.
	 */
	public function attach_offer_id_to_order( $order, $data ) {
		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return;
		}

		// Tag Single Product & Catalog Direct Checkout orders so both use FunnelCrafts's Thank You page.
		if (
			! empty( $_POST['wcipc_sp_checkout'] ) ||
			! empty( $_POST['wcipc_cat_checkout'] ) ||
			( function_exists( 'WC' ) && WC()->session && WC()->session->get( 'wcipc_catalog_direct_checkout' ) )
		) {
			$order->update_meta_data( '_wcipc_sp_order', 1 );
			return;
		}

		$offer_id = class_exists( 'WCIPC_Checkout_Customizer' )
			? WCIPC_Checkout_Customizer::resolve_active_offer_id()
			: 0;

		if ( $offer_id > 0 ) {
			$order->update_meta_data( '_wcipc_offer_id', $offer_id );
		}
	}

	/**
	 * Redirect order-received URL to the offer's custom WordPress page if one was chosen.
	 */
	public function filter_order_received_url( $url, $order ) {
		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) || ! ( $order instanceof WC_Order ) ) {
			return $url;
		}

		$offer = self::get_offer_for_order( $order );
		if ( ! $offer || empty( $offer['thankyou_enabled'] ) ) {
			return $url;
		}

		$page_id = isset( $offer['thankyou_page_id'] ) ? intval( $offer['thankyou_page_id'] ) : 0;
		if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
			$permalink = get_permalink( $page_id );
			if ( $permalink ) {
				return add_query_arg(
					array(
						'wcipc_order' => $order->get_id(),
						'key'         => $order->get_order_key(),
					),
					$permalink
				);
			}
		}

		return $url;
	}

	/**
	 * Swap WooCommerce's default checkout/thankyou.php for our responsive offer template.
	 */
	public function override_thankyou_template( $template, $template_name, $args, $template_path, $default_path ) {
		if ( 'checkout/thankyou.php' !== $template_name ) {
			return $template;
		}

		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return $template;
		}

		$order = isset( $args['order'] ) && ( $args['order'] instanceof WC_Order ) ? $args['order'] : null;
		if ( ! $order ) {
			return $template;
		}

		$offer = self::get_offer_for_order( $order );
		if ( ! $offer || empty( $offer['thankyou_enabled'] ) ) {
			return $template;
		}

		$custom_template = WCIPC_PATH . 'templates/thankyou.php';
		if ( file_exists( $custom_template ) ) {
			self::$template_overridden = true;
			self::ensure_thankyou_style();
			return $custom_template;
		}

		return $template;
	}


	/**
	 * Replace WooCommerce Block Theme Order Confirmation blocks with FunnelCrafts's responsive Thank You card.
	 */
	public function filter_order_confirmation_blocks( $block_content, $block ) {
		if ( is_admin() || ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return $block_content;
		}

		$bname = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( '' === $bname || 0 !== strpos( $bname, 'woocommerce/order-confirmation-' ) ) {
			return $block_content;
		}

		if ( self::$template_overridden || $this->shortcode_rendered || ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return $block_content;
		}

		$order = self::resolve_verified_order_from_request();
		if ( ! $order ) {
			return $block_content;
		}

		$offer = self::get_offer_for_order( $order );
		if ( ! $offer || empty( $offer['thankyou_enabled'] ) ) {
			return $block_content;
		}

		if ( ! self::$block_ty_rendered ) {
			self::$block_ty_rendered = true;
			self::ensure_thankyou_style();
			$html = self::render_card_html( $order, $offer );
			ob_start();
			self::fire_thankyou_hooks_once( $order );
			$hook_output = ob_get_clean();
			return $html . $hook_output;
		}

		// Suppress remaining default WooCommerce Order Confirmation blocks so there is zero duplicate output.
		return '';
	}

	/**
	 * Fallback for Classic Themes whose Checkout page uses the WooCommerce Checkout Block on `order-received`.
	 */
	public function maybe_render_on_block_order_received( $content ) {
		if (
			is_admin() ||
			self::$template_overridden ||
			self::$block_ty_rendered ||
			$this->shortcode_rendered ||
			! is_main_query() ||
			! in_the_loop() ||
			! function_exists( 'is_order_received_page' ) ||
			! is_order_received_page()
		) {
			return $content;
		}

		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return $content;
		}

		$order = self::resolve_verified_order_from_request();
		if ( ! $order ) {
			return $content;
		}

		$offer = self::get_offer_for_order( $order );
		if ( ! $offer || empty( $offer['thankyou_enabled'] ) ) {
			return $content;
		}

		self::$block_ty_rendered = true;
		self::ensure_thankyou_style();
		$html = self::render_card_html( $order, $offer );
		ob_start();
		self::fire_thankyou_hooks_once( $order );
		$hook_output = ob_get_clean();
		return $html . $hook_output;
	}

	/**
	 * Fire WooCommerce's `woocommerce_thankyou_{gateway}` and `woocommerce_thankyou` hooks strictly ONCE
	 * per request on both Built-in and Custom/Elementor Thank You pages so Facebook for WooCommerce,
	 * PixelYourSite, GTM4WP, and conversion trackers always receive Purchase events without duplicate tables
	 * or stray "Pay with cash upon delivery." text.
	 */
	/**
	 * Track native or custom `woocommerce_thankyou` hook executions so Purchase tracking hooks NEVER fire twice.
	 */
	public static function mark_thankyou_hook_fired( $order_id ) {
		$oid = intval( $order_id );
		if ( $oid > 0 ) {
			self::$thankyou_hooks_fired[ $oid ] = true;
		}
	}

	public static function fire_thankyou_hooks_once( WC_Order $order ) {
		$order_id = intval( $order->get_id() );
		if ( $order_id <= 0 || ! empty( self::$thankyou_hooks_fired[ $order_id ] ) || did_action( 'woocommerce_thankyou' ) > 0 ) {
			return;
		}
		self::$thankyou_hooks_fired[ $order_id ] = true;

		remove_action( 'woocommerce_thankyou', 'woocommerce_order_details_table', 10 );

		global $wp_filter;
		if ( isset( $wp_filter['woocommerce_thankyou_cod'] ) && is_object( $wp_filter['woocommerce_thankyou_cod'] ) ) {
			foreach ( $wp_filter['woocommerce_thankyou_cod']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if (
						isset( $cb['function'] ) &&
						is_array( $cb['function'] ) &&
						isset( $cb['function'][0], $cb['function'][1] ) &&
						$cb['function'][0] instanceof WC_Gateway_COD &&
						'thankyou_page' === $cb['function'][1]
					) {
						remove_action( 'woocommerce_thankyou_cod', $cb['function'], $priority );
					}
				}
			}
		}

		do_action( 'woocommerce_thankyou_' . $order->get_payment_method(), $order_id );
		do_action( 'woocommerce_thankyou', $order_id );
	}

	/**
	 * Resolve the offer array associated with an order.
	 */
	public static function get_offer_for_order( WC_Order $order ) {
		$offer_id = intval( $order->get_meta( '_wcipc_offer_id', true ) );
		if ( $offer_id > 0 ) {
			return WCIPC_Offers::get( $offer_id );
		}

		if ( $order->get_meta( '_wcipc_sp_order', true ) && class_exists( 'WCIPC_Single_Product' ) ) {
			return WCIPC_Single_Product::get_thankyou_offer_config();
		}

		return null;
	}

	/**
	 * Securely resolve an order from URL parameters (?wcipc_order=123&key=wc_order_... or WC endpoint).
	 */
	public static function resolve_verified_order_from_request() {
		$order_id  = 0;
		$order_key = '';

		if ( isset( $_GET['wcipc_order'] ) ) {
			$order_id  = intval( wp_unslash( $_GET['wcipc_order'] ) );
			$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		} elseif ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			global $wp;
			$order_id  = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
			$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		}

		if ( $order_id <= 0 || '' === $order_key ) {
			return null;
		}

		// S7: Rate-limit invalid order-key brute-force attempts (20/hour per IP).
		$ip       = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_client_ip() : '';
		$fail_key = '' !== $ip ? 'wcipc_ty_badkey_' . md5( $ip ) : '';
		if ( '' !== $fail_key && intval( get_transient( $fail_key ) ) >= 20 ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof WC_Order ) || ! $order->key_is_valid( $order_key ) ) {
			if ( '' !== $fail_key ) {
				set_transient( $fail_key, intval( get_transient( $fail_key ) ) + 1, HOUR_IN_SECONDS );
			}
			return null;
		}

		return $order;
	}

	/**
	 * Render [wcipc_thankyou] shortcode for custom WordPress / Elementor Thank You pages.
	 */
	public function render_thankyou_shortcode( $atts = array() ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return '';
		}

		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return '';
		}

		$this->shortcode_rendered = true;
		self::ensure_thankyou_style();

		$order = self::resolve_verified_order_from_request();
		if ( ! $order ) {
			if ( current_user_can( 'manage_woocommerce' ) ) {
				return '<div class="wcipc-ty-preview-notice" style="max-width:680px;margin:20px auto;padding:16px 20px;border:1px dashed #94a3b8;border-radius:12px;background:#f8fafc;color:#334155;text-align:center;"><strong>' .
					esc_html__( 'FunnelCrafts — Custom Thank You Preview:', 'funnelcrafts' ) .
					'</strong> ' .
					esc_html__( 'Place a test order from your offer page to preview the live order summary, custom message, and action buttons here.', 'funnelcrafts' ) .
					'</div>';
			}
			return '';
		}

		$atts     = shortcode_atts( array( 'offer' => 0 ), is_array( $atts ) ? $atts : array(), 'wcipc_thankyou' );
		$offer    = self::get_offer_for_order( $order );
		if ( ! $offer && intval( $atts['offer'] ) > 0 ) {
			$offer = WCIPC_Offers::get( intval( $atts['offer'] ) );
		}
		if ( ! $offer ) {
			$offer = WCIPC_Offers::get_default_offer() ?: WCIPC_Offers::get_empty_offer();
		}

		$html = self::render_card_html( $order, $offer );
		ob_start();
		self::fire_thankyou_hooks_once( $order );
		$hook_output = ob_get_clean();
		return $html . $hook_output;
	}

	/**
	 * If a user selects a custom WordPress page as an offer's Thank You page without manually adding [wcipc_thankyou],
	 * automatically render the Thank You summary when visiting with valid ?wcipc_order=&key= parameters.
	 */
	public function maybe_auto_render_on_custom_page( $content ) {
		if ( $this->shortcode_rendered || is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		if ( ! isset( $_GET['wcipc_order'], $_GET['key'] ) ) {
			return $content;
		}

		if ( ! $this->license->verify_module_guard( 'wcipc_ty_guard', self::TY_SEAL ) ) {
			return $content;
		}

		$post = get_post();
		if ( $post ) {
			if ( strpos( (string) $post->post_content, 'wcipc_thankyou' ) !== false ) {
				return $content;
			}
			$el_data = get_post_meta( $post->ID, '_elementor_data', true );
			if ( ! empty( $el_data ) && strpos( (string) $el_data, 'wcipc_thankyou' ) !== false ) {
				return $content;
			}
		}

		$order = self::resolve_verified_order_from_request();
		if ( ! $order ) {
			return $content;
		}

		$offer = self::get_offer_for_order( $order );
		if ( ! $offer || empty( $offer['thankyou_enabled'] ) ) {
			return $content;
		}

		self::ensure_thankyou_style();
		$this->shortcode_rendered = true;

		$html = self::render_card_html( $order, $offer );
		ob_start();
		self::fire_thankyou_hooks_once( $order );
		$hook_output = ob_get_clean();
		return $html . $hook_output . $content;
	}

	/**
	 * Replace dynamic placeholders inside custom Thank You messages or button URLs.
	 */
	public static function replace_placeholders( $text, WC_Order $order, $for_url = false ) {
		$customer_name = trim( $order->get_formatted_billing_full_name() );
		if ( '' === $customer_name ) {
			$customer_name = trim( (string) $order->get_billing_first_name() );
		}
		if ( '' === $customer_name ) {
			$customer_name = __( 'Customer', 'funnelcrafts' );
		}

		$order_number = $order->get_order_number();
		$order_total  = html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' );
		$phone        = (string) $order->get_billing_phone();

		$replacements = array(
			'{customer_name}' => $for_url ? rawurlencode( $customer_name ) : $customer_name,
			'{order_number}'  => $for_url ? rawurlencode( (string) $order_number ) : (string) $order_number,
			'{order_total}'   => $for_url ? rawurlencode( $order_total ) : $order_total,
			'{phone}'         => $for_url ? rawurlencode( $phone ) : $phone,
		);

		return strtr( (string) $text, $replacements );
	}

	/**
	 * Render the complete mobile-responsive Thank You card HTML.
	 */
	public static function render_card_html( WC_Order $order, array $offer, array $display = array() ) {
		$display = wp_parse_args(
			$display,
			array(
				'show_header'   => true,
				'show_message'  => true,
				'show_summary'  => true,
				'show_customer' => true,
				'show_buttons'  => true,
			)
		);
		$brand_color  = sanitize_hex_color( $offer['theme_color'] ?? '#16a34a' ) ?: '#16a34a';
		$title        = '' !== trim( (string) ( $offer['thankyou_title'] ?? '' ) )
			? self::replace_placeholders( $offer['thankyou_title'], $order )
			: __( 'Thank you! Your order has been received.', 'funnelcrafts' );
		$subtitle     = '' !== trim( (string) ( $offer['thankyou_subtitle'] ?? '' ) )
			? self::replace_placeholders( $offer['thankyou_subtitle'], $order )
			: '';
		$message      = '' !== trim( (string) ( $offer['thankyou_message'] ?? '' ) )
			? self::replace_placeholders( $offer['thankyou_message'], $order )
			: '';
		$buttons      = isset( $offer['thankyou_buttons'] ) && is_array( $offer['thankyou_buttons'] ) ? $offer['thankyou_buttons'] : array();
		$is_failed    = $order->has_status( 'failed' );
		$date_created = $order->get_date_created();
		$date_str     = $date_created ? wc_format_datetime( $date_created ) : '';

		// Respect custom checkout labels if configured in Tab 3.
		$cf_settings    = class_exists( 'WCIPC_Checkout_Customizer' ) ? WCIPC_Checkout_Customizer::get_settings_for_offer( $offer ) : array();
		$lbl_subtotal   = ! empty( $cf_settings['label_subtotal'] ) ? $cf_settings['label_subtotal'] : __( 'Subtotal', 'funnelcrafts' );
		$lbl_shipping   = ! empty( $cf_settings['label_shipping'] ) ? $cf_settings['label_shipping'] : __( 'Shipping', 'funnelcrafts' );
		$lbl_total      = ! empty( $cf_settings['label_total'] ) ? $cf_settings['label_total'] : __( 'Total', 'funnelcrafts' );
		$payment_title  = $order->get_payment_method_title();
		if ( 'cod' === $order->get_payment_method() && ! empty( $cf_settings['cod_title'] ) ) {
			$payment_title = $cf_settings['cod_title'];
		}

		// Collect customer info & custom checkout fields.
		$customer_name = trim( $order->get_formatted_billing_full_name() );
		$phone         = trim( (string) $order->get_billing_phone() );
		$email         = trim( (string) $order->get_billing_email() );
		$address_parts = array_filter(
			array(
				trim( (string) $order->get_billing_address_1() ),
				trim( (string) $order->get_billing_address_2() ),
				trim( (string) $order->get_billing_city() ),
				trim( (string) $order->get_billing_postcode() ),
			)
		);
		$address_line  = implode( ', ', $address_parts );
		$custom_meta   = $order->get_meta( '_wcipc_custom_fields_meta', true );

		ob_start();
		?>
		<div class="wcipc-ty-wrap" style="--ty-brand: <?php echo esc_attr( $brand_color ); ?>;">
			<div class="wcipc-ty-card">
				<?php if ( $is_failed ) : ?>
					<div class="wcipc-ty-header wcipc-ty-header--failed">
						<div class="wcipc-ty-icon wcipc-ty-icon--failed" aria-hidden="true">
							<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
						</div>
						<h2 class="wcipc-ty-title"><?php esc_html_e( 'Order Payment Failed', 'funnelcrafts' ); ?></h2>
						<p class="wcipc-ty-subtitle"><?php esc_html_e( 'Unfortunately your order cannot be processed as the originating bank/merchant has declined your transaction. Please attempt your purchase again.', 'funnelcrafts' ); ?></p>
						<div style="margin-top:16px;">
							<a href="<?php echo esc_url( $order->get_checkout_payment_url() ); ?>" class="wcipc-ty-btn wcipc-ty-btn--solid" style="--btn-bg:#e11d48;--btn-color:#ffffff;">
								<?php esc_html_e( 'Pay Now', 'funnelcrafts' ); ?>
							</a>
						</div>
					</div>
				<?php else : ?>
					<!-- SUCCESS HEADER -->
					<?php if ( ! empty( $display['show_header'] ) ) : ?>
					<div class="wcipc-ty-header">
						<div class="wcipc-ty-icon" aria-hidden="true">
							<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
						</div>
						<h2 class="wcipc-ty-title"><?php echo esc_html( $title ); ?></h2>
						<?php if ( '' !== $subtitle ) : ?>
							<p class="wcipc-ty-subtitle"><?php echo esc_html( $subtitle ); ?></p>
						<?php endif; ?>

						<div class="wcipc-ty-meta-pills">
							<span class="wcipc-ty-pill">
								<strong><?php esc_html_e( 'Order #', 'funnelcrafts' ); ?><?php echo esc_html( $order->get_order_number() ); ?></strong>
							</span>
							<?php if ( '' !== $date_str ) : ?>
								<span class="wcipc-ty-pill"><?php echo esc_html( $date_str ); ?></span>
							<?php endif; ?>
							<?php if ( '' !== $payment_title ) : ?>
								<span class="wcipc-ty-pill"><?php echo esc_html( $payment_title ); ?></span>
							<?php endif; ?>
						</div>
					</div>
					<?php endif; ?>

					<!-- CUSTOM MESSAGE (BEFORE ORDER SUMMARY) -->
					<?php if ( ! empty( $display['show_message'] ) && '' !== $message ) : ?>
						<div class="wcipc-ty-message-box">
							<?php echo wp_kses_post( wpautop( $message ) ); ?>
						</div>
					<?php endif; ?>

					<!-- MOBILE-RESPONSIVE ORDER SUMMARY -->
					<?php if ( ! empty( $display['show_summary'] ) ) : ?>
					<div class="wcipc-ty-section">
						<h3 class="wcipc-ty-section-title"><?php esc_html_e( 'Order Summary', 'funnelcrafts' ); ?></h3>

						<div class="wcipc-ty-items">
							<?php
							foreach ( $order->get_items() as $item_id => $item ) :
								$product   = $item->get_product();
								$thumb_url = wc_placeholder_img_src( 'thumbnail' );
								if ( $product && $product->get_image_id() ) {
									$img = wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' );
									if ( $img ) {
										$thumb_url = $img;
									}
								}
								$qty        = $item->get_quantity();
								$line_total = $order->get_formatted_line_subtotal( $item );
								?>
								<div class="wcipc-ty-item">
									<div class="wcipc-ty-item-left">
										<img src="<?php echo esc_url( $thumb_url ); ?>" alt="<?php echo esc_attr( $item->get_name() ); ?>" width="56" height="56" loading="lazy" decoding="async" class="wcipc-ty-thumb">
										<div class="wcipc-ty-item-info">
											<div class="wcipc-ty-item-name"><?php echo esc_html( $item->get_name() ); ?></div>
											<div class="wcipc-ty-item-qty">
												<?php
												/* translators: %d: item quantity */
												printf( esc_html__( 'Qty: %d', 'funnelcrafts' ), intval( $qty ) );
												?>
											</div>
										</div>
									</div>
									<div class="wcipc-ty-item-price"><?php echo wp_kses_post( $line_total ); ?></div>
								</div>
							<?php endforeach; ?>
						</div>

						<!-- TOTALS BREAKDOWN -->
						<div class="wcipc-ty-totals">
							<div class="wcipc-ty-total-row">
								<span><?php echo esc_html( $lbl_subtotal ); ?></span>
								<strong><?php echo wp_kses_post( $order->get_subtotal_to_display() ); ?></strong>
							</div>

							<?php if ( $order->get_discount_total() > 0 ) : ?>
								<div class="wcipc-ty-total-row wcipc-ty-discount-row">
									<span><?php esc_html_e( 'Discount', 'funnelcrafts' ); ?></span>
									<strong>-<?php echo wp_kses_post( wc_price( $order->get_discount_total(), array( 'currency' => $order->get_currency() ) ) ); ?></strong>
								</div>
							<?php endif; ?>

							<?php if ( $order->get_shipping_total() > 0 || '' !== (string) $order->get_shipping_method() ) : ?>
								<div class="wcipc-ty-total-row">
									<span>
										<?php echo esc_html( $lbl_shipping ); ?>
										<?php if ( '' !== (string) $order->get_shipping_method() ) : ?>
											<small class="wcipc-ty-muted">(<?php echo esc_html( $order->get_shipping_method() ); ?>)</small>
										<?php endif; ?>
									</span>
									<strong>
										<?php
										echo ( floatval( $order->get_shipping_total() ) > 0 )
											? wp_kses_post( wc_price( $order->get_shipping_total(), array( 'currency' => $order->get_currency() ) ) )
											: esc_html__( 'Free', 'funnelcrafts' );
										?>
									</strong>
								</div>
							<?php endif; ?>

							<?php foreach ( $order->get_fees() as $fee ) : ?>
								<div class="wcipc-ty-total-row">
									<span><?php echo esc_html( $fee->get_name() ); ?></span>
									<strong><?php echo wp_kses_post( wc_price( $fee->get_total(), array( 'currency' => $order->get_currency() ) ) ); ?></strong>
								</div>
							<?php endforeach; ?>

							<?php if ( wc_tax_enabled() && $order->get_total_tax() > 0 ) : ?>
								<div class="wcipc-ty-total-row">
									<span><?php esc_html_e( 'Tax', 'funnelcrafts' ); ?></span>
									<strong><?php echo wp_kses_post( wc_price( $order->get_total_tax(), array( 'currency' => $order->get_currency() ) ) ); ?></strong>
								</div>
							<?php endif; ?>

							<div class="wcipc-ty-total-row wcipc-ty-grand-total">
								<span><?php echo esc_html( $lbl_total ); ?></span>
								<strong><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></strong>
							</div>
						</div>
					</div>

					<?php endif; ?>

					<!-- CUSTOMER & DELIVERY DETAILS -->
					<?php if ( ! empty( $display['show_customer'] ) && ( '' !== $customer_name || '' !== $phone || '' !== $address_line || ( is_array( $custom_meta ) && ! empty( $custom_meta ) ) ) ) : ?>
						<div class="wcipc-ty-section wcipc-ty-customer-section">
							<h3 class="wcipc-ty-section-title"><?php esc_html_e( 'Customer & Delivery Information', 'funnelcrafts' ); ?></h3>
							<div class="wcipc-ty-info-grid">
								<?php if ( '' !== $customer_name ) : ?>
									<div class="wcipc-ty-info-cell">
										<span class="wcipc-ty-info-label"><?php esc_html_e( 'Name', 'funnelcrafts' ); ?></span>
										<span class="wcipc-ty-info-value"><?php echo esc_html( $customer_name ); ?></span>
									</div>
								<?php endif; ?>

								<?php if ( '' !== $phone ) : ?>
									<div class="wcipc-ty-info-cell">
										<span class="wcipc-ty-info-label"><?php esc_html_e( 'Phone', 'funnelcrafts' ); ?></span>
										<span class="wcipc-ty-info-value"><?php echo esc_html( $phone ); ?></span>
									</div>
								<?php endif; ?>

								<?php if ( '' !== $email ) : ?>
									<div class="wcipc-ty-info-cell">
										<span class="wcipc-ty-info-label"><?php esc_html_e( 'Email', 'funnelcrafts' ); ?></span>
										<span class="wcipc-ty-info-value"><?php echo esc_html( $email ); ?></span>
									</div>
								<?php endif; ?>

								<?php if ( '' !== $address_line ) : ?>
									<div class="wcipc-ty-info-cell wcipc-ty-info-cell--full">
										<span class="wcipc-ty-info-label"><?php esc_html_e( 'Delivery Address', 'funnelcrafts' ); ?></span>
										<span class="wcipc-ty-info-value"><?php echo esc_html( $address_line ); ?></span>
									</div>
								<?php endif; ?>

								<?php
								if ( is_array( $custom_meta ) && ! empty( $custom_meta ) ) :
									foreach ( $custom_meta as $cf_row ) :
										if ( empty( $cf_row['label'] ) || '' === (string) ( $cf_row['value'] ?? '' ) ) {
											continue;
										}
										?>
										<div class="wcipc-ty-info-cell">
											<span class="wcipc-ty-info-label"><?php echo esc_html( $cf_row['label'] ); ?></span>
											<span class="wcipc-ty-info-value"><?php echo nl2br( esc_html( $cf_row['value'] ) ); ?></span>
										</div>
										<?php
									endforeach;
								endif;
								?>
							</div>
						</div>
					<?php endif; ?>

					<!-- CUSTOM ACTION BUTTONS (AFTER ORDER SUMMARY) -->
					<?php if ( ! empty( $display['show_buttons'] ) && ! empty( $buttons ) ) : ?>
						<div class="wcipc-ty-actions">
							<?php
							foreach ( $buttons as $btn ) :
								$btn_label  = self::replace_placeholders( $btn['label'], $order );
								$btn_url    = self::replace_placeholders( $btn['url'], $order, true );
								$btn_bg     = sanitize_hex_color( $btn['bg_color'] ?? $brand_color ) ?: $brand_color;
								$btn_color  = sanitize_hex_color( $btn['text_color'] ?? '#ffffff' ) ?: '#ffffff';
								$btn_style  = ( 'outline' === ( $btn['style'] ?? 'solid' ) ) ? 'outline' : 'solid';
								$target_att = ! empty( $btn['new_tab'] ) ? ' target="_blank" rel="noopener noreferrer"' : '';
								?>
								<a
									href="<?php echo esc_url( $btn_url ); ?>"
									class="wcipc-ty-btn wcipc-ty-btn--<?php echo esc_attr( $btn_style ); ?>"
									style="--btn-bg:<?php echo esc_attr( $btn_bg ); ?>;--btn-color:<?php echo esc_attr( $btn_color ); ?>;"
									<?php echo $target_att; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								>
									<?php echo esc_html( $btn_label ); ?>
								</a>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render a realistic live preview inside Elementor / Page Builder editors when no live order URL parameter is present.
	 */
	public static function render_editor_preview_html( array $offer, array $display = array() ) {
		$display = wp_parse_args(
			$display,
			array(
				'show_header'   => true,
				'show_message'  => true,
				'show_summary'  => true,
				'show_customer' => true,
				'show_buttons'  => true,
			)
		);

		$brand_color = sanitize_hex_color( $offer['theme_color'] ?? '#16a34a' ) ?: '#16a34a';
		$sample_map  = array(
			'{customer_name}' => 'Rahim Ahmed',
			'{order_number}'  => '1048',
			'{order_total}'   => '1,020.00৳',
			'{phone}'         => '017XXXXXXXX',
		);

		$title    = strtr( (string) ( $offer['thankyou_title'] ?: 'ধন্যবাদ! আপনার অর্ডার কনফার্ম হয়েছে' ), $sample_map );
		$subtitle = strtr( (string) ( $offer['thankyou_subtitle'] ?? 'Thank you! Your order has been received.' ), $sample_map );
		$message  = strtr( (string) ( $offer['thankyou_message'] ?? '' ), $sample_map );
		$buttons  = isset( $offer['thankyou_buttons'] ) && is_array( $offer['thankyou_buttons'] ) ? $offer['thankyou_buttons'] : array();
		if ( empty( $buttons ) ) {
			$buttons = array(
				array(
					'label'      => __( 'Continue Shopping', 'funnelcrafts' ),
					'url'        => '#',
					'bg_color'   => $brand_color,
					'text_color' => '#ffffff',
					'style'      => 'solid',
				),
			);
		}

		ob_start();
		?>
		<div class="wcipc-ty-wrap" style="--ty-brand: <?php echo esc_attr( $brand_color ); ?>;">
			<div class="wcipc-ty-card">
				<?php if ( ! empty( $display['show_header'] ) ) : ?>
					<div class="wcipc-ty-header">
						<div class="wcipc-ty-icon" aria-hidden="true">
							<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
						</div>
						<h2 class="wcipc-ty-title"><?php echo esc_html( $title ); ?></h2>
						<?php if ( '' !== trim( $subtitle ) ) : ?>
							<p class="wcipc-ty-subtitle"><?php echo esc_html( $subtitle ); ?></p>
						<?php endif; ?>
						<div class="wcipc-ty-meta-pills">
							<span class="wcipc-ty-pill"><strong>Order #1048</strong></span>
							<span class="wcipc-ty-pill"><?php echo esc_html( wp_date( 'M j, Y' ) ); ?></span>
							<span class="wcipc-ty-pill"><?php esc_html_e( 'Cash on delivery', 'funnelcrafts' ); ?></span>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $display['show_message'] ) && '' !== trim( $message ) ) : ?>
					<div class="wcipc-ty-message-box">
						<?php echo wp_kses_post( wpautop( $message ) ); ?>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $display['show_summary'] ) ) : ?>
					<div class="wcipc-ty-section">
						<h3 class="wcipc-ty-section-title"><?php esc_html_e( 'Order Summary', 'funnelcrafts' ); ?></h3>
						<div class="wcipc-ty-items">
							<div class="wcipc-ty-item">
								<div class="wcipc-ty-item-left">
									<img src="<?php echo esc_url( wc_placeholder_img_src( 'thumbnail' ) ); ?>" alt="" width="56" height="56" class="wcipc-ty-thumb">
									<div class="wcipc-ty-item-info">
										<div class="wcipc-ty-item-name"><?php esc_html_e( 'Sample Offer Product Package', 'funnelcrafts' ); ?></div>
										<div class="wcipc-ty-item-qty"><?php esc_html_e( 'Qty: 1', 'funnelcrafts' ); ?></div>
									</div>
								</div>
								<div class="wcipc-ty-item-price">900.00৳</div>
							</div>
						</div>
						<div class="wcipc-ty-totals">
							<div class="wcipc-ty-total-row">
								<span><?php esc_html_e( 'Subtotal', 'funnelcrafts' ); ?></span>
								<strong>900.00৳</strong>
							</div>
							<div class="wcipc-ty-total-row">
								<span><?php esc_html_e( 'Shipping', 'funnelcrafts' ); ?></span>
								<strong>120.00৳</strong>
							</div>
							<div class="wcipc-ty-total-row wcipc-ty-grand-total">
								<span><?php esc_html_e( 'Total', 'funnelcrafts' ); ?></span>
								<strong>1,020.00৳</strong>
							</div>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $display['show_customer'] ) ) : ?>
					<div class="wcipc-ty-section wcipc-ty-customer-section">
						<h3 class="wcipc-ty-section-title"><?php esc_html_e( 'Customer & Delivery Information', 'funnelcrafts' ); ?></h3>
						<div class="wcipc-ty-info-grid">
							<div class="wcipc-ty-info-cell">
								<span class="wcipc-ty-info-label"><?php esc_html_e( 'Name', 'funnelcrafts' ); ?></span>
								<span class="wcipc-ty-info-value">Rahim Ahmed</span>
							</div>
							<div class="wcipc-ty-info-cell">
								<span class="wcipc-ty-info-label"><?php esc_html_e( 'Phone', 'funnelcrafts' ); ?></span>
								<span class="wcipc-ty-info-value">017XXXXXXXX</span>
							</div>
							<div class="wcipc-ty-info-cell wcipc-ty-info-cell--full">
								<span class="wcipc-ty-info-label"><?php esc_html_e( 'Delivery Address', 'funnelcrafts' ); ?></span>
								<span class="wcipc-ty-info-value">House 12, Road 4, Dhanmondi, Dhaka</span>
							</div>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $display['show_buttons'] ) && ! empty( $buttons ) ) : ?>
					<div class="wcipc-ty-actions">
						<?php foreach ( $buttons as $btn ) :
							$btn_bg    = sanitize_hex_color( $btn['bg_color'] ?? $brand_color ) ?: $brand_color;
							$btn_color = sanitize_hex_color( $btn['text_color'] ?? '#ffffff' ) ?: '#ffffff';
							$btn_style = ( 'outline' === ( $btn['style'] ?? 'solid' ) ) ? 'outline' : 'solid';
							?>
							<a href="#" onclick="return false;" class="wcipc-ty-btn wcipc-ty-btn--<?php echo esc_attr( $btn_style ); ?>" style="--btn-bg:<?php echo esc_attr( $btn_bg ); ?>;--btn-color:<?php echo esc_attr( $btn_color ); ?>;">
								<?php echo esc_html( strtr( (string) $btn['label'], $sample_map ) ); ?>
							</a>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}

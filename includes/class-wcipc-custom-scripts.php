<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FunnelCrafts Custom Header & Footer Script / CSS Injector.
 *
 * Allows site Administrators with `unfiltered_html` capability to inject custom
 * scripts, tracking snippets, verification meta tags, and CSS directly into
 * the site `<head>` (`wp_head`) and footer (`wp_footer`) sections with zero
 * admin/AJAX/Elementor-editor overhead.
 */
class WCIPC_Custom_Scripts {

	const OPTION_KEY           = 'wcipc_custom_scripts_settings';
	const MAX_CODE_BYTES       = 102400; // 100 KB cap per field to protect wp_options.
	const MAX_OFFER_CODE_BYTES = 204800; // 200 KB cap per offer before/after landing & script field.

	private const SCRIPTS_SEAL = 'be8f87c6d03aa268bfea6e9a5b1e7acc2b4085bf81adf3f3f7b7e6c3535539e7';

	private static $settings_cache          = null;
	private static $authorized_cache        = null;
	private static $rendered_sections_cache = array();
	private static $shortcode_depth         = 0;

	/**
	 * @var WCIPC_License
	 */
	private $license;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Admin settings save handler.
		add_action( 'admin_post_wcipc_save_custom_scripts', array( $this, 'handle_save_settings' ) );

		// Frontend head & footer injection hooks (strictly skipped in wp-admin / AJAX / REST / Cron).
		if ( ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			$head_priority   = intval( apply_filters( 'wcipc_header_scripts_priority', 99 ) );
			$footer_priority = intval( apply_filters( 'wcipc_footer_scripts_priority', 99 ) );

			add_action( 'wp_head', array( $this, 'output_header_code' ), $head_priority );
			add_action( 'wp_footer', array( $this, 'output_footer_code' ), $footer_priority );
		}
	}

	/**
	 * Verify active license & cross-module guard (outage-safe for verified storefronts).
	 */
	private function is_authorized() {
		if ( null !== self::$authorized_cache ) {
			return self::$authorized_cache;
		}
		self::$authorized_cache = $this->license->verify_module_guard( 'wcipc_scripts_guard', self::SCRIPTS_SEAL );
		return self::$authorized_cache;
	}

	/**
	 * Default Custom Header & Footer Script settings.
	 */
	public static function get_default_settings() {
		return array(
			'enabled'        => true,
			'scope'          => 'sitewide', // 'sitewide' | 'exclude_checkout' | 'funnels_only'
			'exclude_admins' => false,
			'header_code'    => '',
			'footer_code'    => '',
			'updated_at'     => 0,
		);
	}

	/**
	 * Return saved settings (memoized per request, stored with autoload = false).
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
		self::$settings_cache          = null;
		self::$rendered_sections_cache = array();
	}

	/**
	 * Whether custom header/footer injection is enabled AND has at least one non-empty snippet.
	 */
	public static function is_active_with_code() {
		$s = self::get_settings();
		if ( empty( $s['enabled'] ) ) {
			return false;
		}
		return ( '' !== trim( (string) ( $s['header_code'] ?? '' ) ) || '' !== trim( (string) ( $s['footer_code'] ?? '' ) ) );
	}

	/**
	 * Whether the current user has permission to edit raw HTML/JS/CSS injection fields.
	 */
	public static function current_user_can_edit() {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	/**
	 * Check whether current page is a FunnelCrafts funnel, direct checkout, or Thank You page.
	 */
	private static function is_funnelcrafts_or_checkout_page() {
		if ( ! empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return true;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return true;
		}
		if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
			return true;
		}
		if ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_page() ) {
			return true;
		}
		if ( class_exists( 'WCIPC_Pixel' ) && WCIPC_Pixel::is_custom_thankyou_request() ) {
			return true;
		}
		$post_id = get_queried_object_id();
		if ( $post_id > 0 && ( '1' === get_post_meta( $post_id, '_wcipc_has_checkout', true ) || '1' === get_post_meta( $post_id, '_wcipc_is_funnel_page', true ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Check whether the current request is a non-frontend, preview, or admin-excluded context.
	 *
	 * @param bool $exclude_admins Whether to skip output for logged-in administrators.
	 * @return bool True when custom code injection should be skipped.
	 */
	public static function is_blocked_execution_context( $exclude_admins = false ) {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}

		if ( is_feed() || is_robots() || is_trackback() || ( function_exists( 'is_embed' ) && is_embed() ) ) {
			return true;
		}

		// Never execute custom scripts inside Elementor editor or preview iframe.
		if ( isset( $_GET['elementor-preview'] ) ) {
			return true;
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) ) {
			$el = \Elementor\Plugin::$instance;
			if ( isset( $el->preview ) && method_exists( $el->preview, 'is_preview_mode' ) && $el->preview->is_preview_mode() ) {
				return true;
			}
			if ( isset( $el->editor ) && method_exists( $el->editor, 'is_edit_mode' ) && $el->editor->is_edit_mode() ) {
				return true;
			}
		}

		if ( ! empty( $exclude_admins ) && current_user_can( 'manage_options' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check whether global scripts should be injected on the current frontend request.
	 */
	private function should_inject( array $settings ) {
		if ( empty( $settings['enabled'] ) || ! $this->is_authorized() ) {
			return false;
		}

		if ( self::is_blocked_execution_context( ! empty( $settings['exclude_admins'] ) ) ) {
			return false;
		}

		$scope = (string) ( $settings['scope'] ?? 'sitewide' );
		if ( 'exclude_checkout' === $scope && self::is_funnelcrafts_or_checkout_page() ) {
			return false;
		}
		if ( 'funnels_only' === $scope && ! self::is_funnelcrafts_or_checkout_page() ) {
			return false;
		}

		return (bool) apply_filters( 'wcipc_should_inject_custom_scripts', true, $settings );
	}

	/**
	 * Detect whether a raw snippet contains an active WordPress shortcode outside script/style/comment blocks,
	 * or is written as standalone `[shortcode ...]` markup, so it is never miswrapped as bare JS/CSS.
	 *
	 * @param string $code Trimmed raw snippet.
	 * @return bool
	 */
	private static function contains_shortcode( $code ) {
		if ( false === strpos( $code, '[' ) ) {
			return false;
		}
		$outside = preg_replace( '#<(script|style|noscript|textarea|pre)\b[^>]*>.*?</\1>#is', '', $code );
		$outside = preg_replace( '#<!--.*?-->#s', '', (string) $outside );
		$outside = trim( (string) $outside );
		if ( '' === $outside ) {
			return false;
		}
		if ( function_exists( 'get_shortcode_regex' ) && preg_match( '/' . get_shortcode_regex() . '/', $outside ) ) {
			return true;
		}
		return (bool) preg_match( '/^\s*\[([a-zA-Z0-9_-]+)(?:\s[^\]]*)?\](?:.*?\[\/\1\])?\s*$/s', $outside );
	}

	/**
	 * Execute WordPress shortcodes safely on rendered snippet HTML while protecting inline `<script>`, `<style>`,
	 * `<noscript>`, `<textarea>`, `<pre>`, and HTML comments, and preventing self-shortcode recursion.
	 *
	 * @param string $code Prepared HTML/CSS/JS/shortcode output.
	 * @return string
	 */
	public static function render_shortcodes_safely( $code ) {
		$code = (string) $code;
		if ( '' === $code || false === strpos( $code, '[' ) || ! function_exists( 'do_shortcode' ) ) {
			return $code;
		}
		if ( self::$shortcode_depth >= 3 ) {
			return $code;
		}

		$masks        = array();
		$token_prefix = '%%WCIPC_SC_BLK_' . substr( md5( uniqid( '', true ) ), 0, 10 ) . '_';
		$mask_idx     = 0;

		$masked = preg_replace_callback(
			'#(<(script|style|noscript|textarea|pre)\b[^>]*>.*?</\2>|<!--.*?-->)#is',
			function ( $matches ) use ( &$masks, &$mask_idx, $token_prefix ) {
				$token           = $token_prefix . $mask_idx . '%%';
				$masks[ $token ] = $matches[0];
				$mask_idx++;
				return $token;
			},
			$code
		);
		if ( ! is_string( $masked ) ) {
			$masked = $code;
		}

		global $shortcode_tags;
		$guarded_tags = array(
			'custom_product_checkout',
			'wcipc_catalog_direct_checkout',
			'wcipc_thankyou',
		);
		$saved_tags   = array();

		self::$shortcode_depth++;
		try {
			if ( is_array( $shortcode_tags ) ) {
				foreach ( $guarded_tags as $tag ) {
					if ( isset( $shortcode_tags[ $tag ] ) ) {
						$saved_tags[ $tag ]     = $shortcode_tags[ $tag ];
						$shortcode_tags[ $tag ] = '__return_empty_string';
					}
				}
			}
			$rendered = do_shortcode( $masked );
		} finally {
			if ( is_array( $shortcode_tags ) && ! empty( $saved_tags ) ) {
				foreach ( $saved_tags as $tag => $callback ) {
					$shortcode_tags[ $tag ] = $callback;
				}
			}
			self::$shortcode_depth = max( 0, self::$shortcode_depth - 1 );
		}

		if ( ! empty( $masks ) ) {
			$rendered = strtr( (string) $rendered, $masks );
		}

		return trim( (string) $rendered );
	}

	/**
	 * Prepare raw HTML/CSS/JS/shortcode input for safe, valid frontend output.
	 *
	 * - Full HTML snippets (`<script>`, `<style>`, `<link>`, `<meta>`, `<noscript>`, `<section>`, etc.) and WordPress `[shortcodes]` are output directly.
	 * - Bare CSS without `<style>` tags is auto-wrapped in `<style>` for Header, Before Checkout, and After Checkout.
	 * - Bare JS without `<script>` tags is auto-wrapped in `<script>`.
	 *
	 * @param string $raw       Saved snippet.
	 * @param string $location  'header', 'footer', 'before', or 'after'.
	 * @param string $id_prefix Optional tag ID prefix for auto-wrapped blocks.
	 * @return string
	 */
	public static function prepare_output( $raw, $location, $id_prefix = 'wcipc-custom' ) {
		$code = trim( (string) $raw );
		if ( '' === $code ) {
			return '';
		}

		// If the snippet already contains HTML tags, comments, or WordPress shortcodes, output directly without wrapping it in <script>/<style>.
		if (
			preg_match( '/<(?:script|style|link|meta|noscript|iframe|div|span|img|svg|section|header|footer|main|article|aside|nav|h[1-6]|p|ul|ol|li|a|button|table|thead|tbody|tfoot|tr|th|td|figure|figcaption|video|audio|picture|source|details|summary|blockquote|strong|em|b|i|u|small|br|hr|label|input|select|textarea|form|canvas|!--)\b/i', $code ) ||
			self::contains_shortcode( $code )
		) {
			return $code;
		}

		$safe_prefix = sanitize_html_class( (string) $id_prefix );
		if ( '' === $safe_prefix ) {
			$safe_prefix = 'wcipc-custom';
		}

		// Bare code without tags: detect CSS vs JS cleanly for Header / Before / After; wrap as JS for global Footer.
		if ( in_array( $location, array( 'header', 'before', 'after' ), true ) ) {
			$looks_like_js  = (bool) preg_match( '/^\s*(?:function\b|var\b|let\b|const\b|window\.|document\.|jQuery\b|\$\(|\(|if\s*\(|for\s*\(|try\s*\{|async\b|import\b|console\.|\/\/)/i', $code );
			$looks_like_css = ( ! $looks_like_js && false !== strpos( $code, '{' ) && false !== strpos( $code, ':' ) && false !== strpos( $code, '}' ) );
			if ( $looks_like_css ) {
				return '<style id="' . esc_attr( $safe_prefix . '-' . $location . '-css' ) . "\">\n" . $code . "\n</style>";
			}
			return '<script id="' . esc_attr( $safe_prefix . '-' . $location . '-js' ) . "\">\n" . $code . "\n</script>";
		}

		return '<script id="' . esc_attr( $safe_prefix . '-footer-js' ) . "\">\n" . $code . "\n</script>";
	}

	/**
	 * Determine whether a prepared snippet contains visual HTML elements (sections, headings, containers, media, etc.)
	 * vs head/script/style-only tags (`<style>`, `<script>`, `<link>`, `<meta>`, `<noscript>`).
	 *
	 * @param string $prepared_output Prepared HTML/CSS/JS string.
	 * @return bool
	 */
	public static function has_visual_html( $prepared_output ) {
		$code = trim( (string) $prepared_output );
		if ( '' === $code ) {
			return false;
		}
		// Strip script, style, noscript, and HTML comments first so tags inside JS/CSS strings do not count.
		$stripped = preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1>#is', '', $code );
		$stripped = preg_replace( '#<!--.*?-->#s', '', (string) $stripped );
		$stripped = preg_replace( '#<(?:meta|link)\b[^>]*/?>#i', '', (string) $stripped );
		return '' !== trim( (string) $stripped );
	}

	/**
	 * Render prepared Before/After code for any FunnelCrafts settings array (Offer Funnel, Single Product, or Catalog).
	 *
	 * @param array  $settings   Settings array containing `scripts_enabled`, `scripts_exclude_admins`, and code fields.
	 * @param string $location   'before' or 'after'.
	 * @param string $id_prefix  Tag ID prefix for auto-wrapped bare CSS/JS.
	 * @param string $before_key Key name for before/header code.
	 * @param string $after_key  Key name for after/footer code.
	 * @param string $context    Filter context identifier ('offer' | 'single_product' | 'catalog').
	 * @return string Prepared HTML/CSS/JS output or empty string.
	 */
	public static function render_section_snippet( array $settings, $location, $id_prefix = 'wcipc-custom', $before_key = 'before_checkout_code', $after_key = 'after_checkout_code', $context = 'offer' ) {
		if ( empty( $settings['scripts_enabled'] ) ) {
			return '';
		}

		if ( self::is_blocked_execution_context( ! empty( $settings['scripts_exclude_admins'] ) ) ) {
			return '';
		}

		$location = ( 'after' === $location ) ? 'after' : 'before';
		if ( 'offer' === $context && ! apply_filters( 'wcipc_should_inject_offer_scripts', true, $settings, $location ) ) {
			return '';
		}
		if ( ! apply_filters( 'wcipc_should_inject_section_scripts', true, $settings, $location, $context ) ) {
			return '';
		}

		$raw = ( 'before' === $location )
			? (string) ( $settings[ $before_key ] ?? '' )
			: (string) ( $settings[ $after_key ] ?? '' );

		if ( '' === trim( $raw ) ) {
			return '';
		}

		$cache_key = md5( $context . '|' . $location . '|' . $id_prefix . '|' . $raw );
		if ( isset( self::$rendered_sections_cache[ $cache_key ] ) ) {
			return self::$rendered_sections_cache[ $cache_key ];
		}

		$output = self::prepare_output( $raw, $location, $id_prefix );
		if ( '' === $output ) {
			self::$rendered_sections_cache[ $cache_key ] = '';
			return '';
		}

		$output = self::render_shortcodes_safely( $output );
		if ( '' === $output ) {
			self::$rendered_sections_cache[ $cache_key ] = '';
			return '';
		}

		if ( 'offer' === $context ) {
			$output = (string) apply_filters( 'wcipc_offer_custom_script_output', $output, $settings, $location );
		}
		$output = (string) apply_filters( 'wcipc_section_custom_script_output', $output, $settings, $location, $context );

		self::$rendered_sections_cache[ $cache_key ] = $output;
		return $output;
	}

	/**
	 * Render prepared Before/After Checkout code for a specific Offer Funnel.
	 *
	 * @param array  $offer    Normalized offer record.
	 * @param string $location 'before' or 'after'.
	 * @return string Prepared HTML/CSS/JS output or empty string.
	 */
	public static function render_offer_snippet( array $offer, $location ) {
		$offer_id = intval( $offer['id'] ?? 0 );
		return self::render_section_snippet(
			$offer,
			$location,
			'wcipc-offer-' . $offer_id,
			'before_checkout_code',
			'after_checkout_code',
			'offer'
		);
	}

	/**
	 * Output custom scripts, verification tags, and CSS directly inside site `<head>`.
	 */
	public function output_header_code() {
		$settings = self::get_settings();
		$raw      = trim( (string) ( $settings['header_code'] ?? '' ) );
		if ( '' === $raw || ! $this->should_inject( $settings ) ) {
			return;
		}

		$output = self::prepare_output( $raw, 'header' );
		if ( '' === $output ) {
			return;
		}
		$output = self::render_shortcodes_safely( $output );
		if ( '' === $output || self::has_visual_html( $output ) ) {
			return;
		}

		echo "\n<!-- FunnelCrafts Custom Header Scripts & CSS -->\n";
		echo $output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
		echo "<!-- /FunnelCrafts Custom Header Scripts & CSS -->\n";
	}

	/**
	 * Output custom scripts directly before closing `</body>` in site footer.
	 */
	public function output_footer_code() {
		$settings = self::get_settings();
		$raw      = trim( (string) ( $settings['footer_code'] ?? '' ) );
		if ( '' === $raw || ! $this->should_inject( $settings ) ) {
			return;
		}

		$output = self::prepare_output( $raw, 'footer' );
		if ( '' === $output ) {
			return;
		}
		$output = self::render_shortcodes_safely( $output );
		if ( '' === $output ) {
			return;
		}

		echo "\n<!-- FunnelCrafts Custom Footer Scripts -->\n";
		echo $output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
		echo "<!-- /FunnelCrafts Custom Footer Scripts -->\n";
	}

	/**
	 * Clean raw code safely while preserving valid JS/CSS/HTML syntax.
	 *
	 * @param string $raw       Raw code input.
	 * @param int    $max_bytes Maximum allowed byte length.
	 * @return string
	 */
	public static function clean_raw_code( $raw, $max_bytes = self::MAX_CODE_BYTES ) {
		$max_bytes = max( 1024, intval( $max_bytes ) );
		$code      = str_replace( "\0", '', (string) $raw );
		$code      = str_replace( array( "\r\n", "\r" ), "\n", $code );
		if ( strlen( $code ) > $max_bytes ) {
			$code = substr( $code, 0, $max_bytes );
		}
		return trim( $code );
	}

	/**
	 * Save Custom Header & Footer Script settings (strictly restricted to Administrators with `unfiltered_html`).
	 */
	public function handle_save_settings() {
		if ( ! self::current_user_can_edit() ) {
			wp_die( esc_html__( 'Unauthorized request. Only site Administrators with unfiltered_html capability can edit Header & Footer scripts.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_save_custom_scripts_nonce' );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted = wp_unslash( $_POST );
		$scope  = isset( $posted['wcipc_cs_scope'] ) ? sanitize_key( (string) $posted['wcipc_cs_scope'] ) : 'sitewide';
		if ( ! in_array( $scope, array( 'sitewide', 'exclude_checkout', 'funnels_only' ), true ) ) {
			$scope = 'sitewide';
		}

		$clean = array(
			'enabled'        => ! empty( $posted['wcipc_cs_enabled'] ),
			'scope'          => $scope,
			'exclude_admins' => ! empty( $posted['wcipc_cs_exclude_admins'] ),
			'header_code'    => isset( $posted['wcipc_cs_header_code'] ) ? self::clean_raw_code( $posted['wcipc_cs_header_code'] ) : '',
			'footer_code'    => isset( $posted['wcipc_cs_footer_code'] ) ? self::clean_raw_code( $posted['wcipc_cs_footer_code'] ) : '',
			'updated_at'     => time(),
		);

		update_option( self::OPTION_KEY, $clean, false );
		self::reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => 'wc-instant-checkout',
					'view'            => 'custom_scripts',
					'scripts_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

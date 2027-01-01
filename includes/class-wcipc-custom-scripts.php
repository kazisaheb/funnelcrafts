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
	const MAX_CONDITIONS       = 20;
	const MAX_COND_RULES       = 30;

	private const SCRIPTS_SEAL = 'be8f87c6d03aa268bfea6e9a5b1e7acc2b4085bf81adf3f3f7b7e6c3535539e7';

	private static $settings_cache          = null;
	private static $authorized_cache        = null;
	private static $rendered_sections_cache = array();
	private static $request_context_cache   = null;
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
			'enabled'           => true,
			'scope'             => 'sitewide', // 'sitewide' | 'exclude_checkout' | 'funnels_only' | 'url_match' | 'url_exclude'
			'exclude_admins'    => false,
			'condition_match'   => 'all', // 'all' | 'any'
			'conditions'        => array(),
			'header_code'       => '',
			'footer_code'       => '',
			'conditional_rules' => array(),
			'updated_at'        => 0,
		);
	}

	/**
	 * Return saved settings (memoized per request, stored with autoload = false).
	 */
	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}
		$saved  = get_option( self::OPTION_KEY, array() );
		$merged = wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_default_settings() );

		$merged['condition_match']   = ( isset( $merged['condition_match'] ) && 'any' === $merged['condition_match'] ) ? 'any' : 'all';
		$merged['conditions']        = self::sanitize_url_conditions_array( $merged['conditions'] ?? array() );
		$merged['conditional_rules'] = self::sanitize_conditional_rules( $merged['conditional_rules'] ?? array() );

		self::$settings_cache = $merged;
		return self::$settings_cache;
	}

	public static function reset_cache() {
		self::$settings_cache          = null;
		self::$rendered_sections_cache = array();
		self::$request_context_cache   = null;
	}

	/**
	 * Whether custom header/footer injection is enabled AND has at least one non-empty snippet
	 * (global Header/Footer code or at least one enabled Conditional Script Rule with code).
	 */
	public static function is_active_with_code() {
		$s = self::get_settings();
		if ( empty( $s['enabled'] ) ) {
			return false;
		}
		if ( '' !== trim( (string) ( $s['header_code'] ?? '' ) ) || '' !== trim( (string) ( $s['footer_code'] ?? '' ) ) ) {
			return true;
		}
		if ( ! empty( $s['conditional_rules'] ) && is_array( $s['conditional_rules'] ) ) {
			foreach ( $s['conditional_rules'] as $rule ) {
				if ( empty( $rule['enabled'] ) ) {
					continue;
				}
				if ( '' !== trim( (string) ( $rule['header_code'] ?? '' ) ) || '' !== trim( (string) ( $rule['footer_code'] ?? '' ) ) ) {
					return true;
				}
			}
		}
		return false;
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
	 * Lowercase helper supporting UTF-8 URLs/paths safely.
	 */
	private static function strtolower_utf8( $str ) {
		$str = (string) $str;
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $str, 'UTF-8' ) : strtolower( $str );
	}

	/**
	 * Normalize a URL path for exact equality checks (leading slash preserved; trailing slash stripped except root `/`).
	 */
	private static function normalize_path_for_equality( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '/';
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$trimmed = rtrim( $path, '/' );
		return '' === $trimmed ? '/' : $trimmed;
	}

	/**
	 * Normalize a full URL for exact equality checks (scheme/host/path lowercased; trailing slash on path stripped when query is empty).
	 */
	private static function normalize_url_for_equality( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$url = self::strtolower_utf8( $url );
		if ( false === strpos( $url, '?' ) ) {
			return rtrim( $url, '/' );
		}
		return $url;
	}

	/**
	 * Supported URL / Page Path condition operators.
	 *
	 * @return array<string,string>
	 */
	public static function get_condition_operators() {
		return array(
			'contains'     => __( 'Contains', 'funnelcrafts' ),
			'not_contains' => __( 'Does Not Contain', 'funnelcrafts' ),
			'equals'       => __( 'Equals (Exact Match)', 'funnelcrafts' ),
			'not_equals'   => __( 'Does Not Equal', 'funnelcrafts' ),
			'starts_with'  => __( 'Starts With', 'funnelcrafts' ),
			'ends_with'    => __( 'Ends With', 'funnelcrafts' ),
			'wildcard'     => __( 'Matches Wildcard (*)', 'funnelcrafts' ),
		);
	}

	/**
	 * Sanitize an array of Page Path / URL conditions.
	 *
	 * @param mixed $raw_conditions Raw posted or saved condition rows.
	 * @return array<int,array{target:string,operator:string,value:string}>
	 */
	public static function sanitize_url_conditions_array( $raw_conditions ) {
		if ( ! is_array( $raw_conditions ) ) {
			return array();
		}
		$allowed_ops = array_keys( self::get_condition_operators() );
		$clean       = array();

		foreach ( $raw_conditions as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$val = isset( $row['value'] ) ? sanitize_text_field( trim( str_replace( "\0", '', (string) $row['value'] ) ) ) : '';
			if ( '' === $val ) {
				continue;
			}
			if ( strlen( $val ) > 500 ) {
				$val = substr( $val, 0, 500 );
			}
			$target   = ( isset( $row['target'] ) && 'url' === $row['target'] ) ? 'url' : 'path';
			$operator = ( isset( $row['operator'] ) && in_array( (string) $row['operator'], $allowed_ops, true ) )
				? (string) $row['operator']
				: 'contains';

			$clean[] = array(
				'target'   => $target,
				'operator' => $operator,
				'value'    => $val,
			);
			if ( count( $clean ) >= self::MAX_CONDITIONS ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Sanitize posted URL/path condition mode, match type, and rows from a flat prefix (or fallback array).
	 *
	 * @param array  $posted   Unslashed $_POST array.
	 * @param string $prefix   Input name prefix ending with `_` (e.g. `wcipc_sp_scripts_`).
	 * @param array  $fallback Fallback values when editing is not permitted.
	 * @return array{scripts_condition_mode:string,scripts_condition_match:string,scripts_conditions:array}
	 */
	public static function sanitize_posted_url_conditions( array $posted, $prefix, array $fallback = array() ) {
		if ( ! self::current_user_can_edit() ) {
			return array(
				'scripts_condition_mode'  => ( isset( $fallback['scripts_condition_mode'] ) && in_array( $fallback['scripts_condition_mode'], array( 'all', 'include', 'exclude' ), true ) ) ? $fallback['scripts_condition_mode'] : 'all',
				'scripts_condition_match' => ( isset( $fallback['scripts_condition_match'] ) && 'any' === $fallback['scripts_condition_match'] ) ? 'any' : 'all',
				'scripts_conditions'      => self::sanitize_url_conditions_array( $fallback['scripts_conditions'] ?? array() ),
			);
		}

		$mode = isset( $posted[ $prefix . 'condition_mode' ] ) ? sanitize_key( (string) $posted[ $prefix . 'condition_mode' ] ) : 'all';
		if ( ! in_array( $mode, array( 'all', 'include', 'exclude' ), true ) ) {
			$mode = 'all';
		}

		$match = ( isset( $posted[ $prefix . 'condition_match' ] ) && 'any' === $posted[ $prefix . 'condition_match' ] ) ? 'any' : 'all';
		$rows  = isset( $posted[ $prefix . 'conditions' ] ) ? self::sanitize_url_conditions_array( $posted[ $prefix . 'conditions' ] ) : array();

		return array(
			'scripts_condition_mode'  => $mode,
			'scripts_condition_match' => $match,
			'scripts_conditions'      => $rows,
		);
	}

	/**
	 * Sanitize an array of Conditional Script Rules (each with Page Path/URL conditions + Header & Footer code).
	 *
	 * @param mixed $raw_rules Raw posted or saved rules.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sanitize_conditional_rules( $raw_rules ) {
		if ( ! is_array( $raw_rules ) ) {
			return array();
		}
		$clean = array();

		foreach ( $raw_rules as $idx => $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$conditions  = self::sanitize_url_conditions_array( $rule['conditions'] ?? array() );
			$header_code = isset( $rule['header_code'] ) ? self::clean_raw_code( $rule['header_code'], self::MAX_CODE_BYTES ) : '';
			$footer_code = isset( $rule['footer_code'] ) ? self::clean_raw_code( $rule['footer_code'], self::MAX_CODE_BYTES ) : '';
			$label       = isset( $rule['label'] ) ? sanitize_text_field( trim( (string) $rule['label'] ) ) : '';

			if ( empty( $conditions ) && '' === $header_code && '' === $footer_code && '' === $label ) {
				continue;
			}

			$rule_id = ! empty( $rule['id'] ) ? sanitize_key( (string) $rule['id'] ) : 'rule_' . ( count( $clean ) + 1 );
			if ( '' === $rule_id ) {
				$rule_id = 'rule_' . ( count( $clean ) + 1 );
			}

			$clean[] = array(
				'id'          => $rule_id,
				'label'       => substr( $label, 0, 120 ),
				'enabled'     => array_key_exists( 'enabled', $rule ) ? ! empty( $rule['enabled'] ) : true,
				'match'       => ( isset( $rule['match'] ) && 'any' === $rule['match'] ) ? 'any' : 'all',
				'conditions'  => $conditions,
				'header_code' => $header_code,
				'footer_code' => $footer_code,
			);

			if ( count( $clean ) >= self::MAX_COND_RULES ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Extract normalized path and full URL details for the current HTTP request (memoized per request).
	 *
	 * @return array{path:string,path_norm:string,url:string,url_no_scheme:string,url_norm:string,url_no_scheme_norm:string}
	 */
	public static function get_current_request_context() {
		if ( null !== self::$request_context_cache ) {
			return self::$request_context_cache;
		}

		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/';
		$raw_uri = str_replace( "\0", '', $raw_uri );
		if ( '' === $raw_uri ) {
			$raw_uri = '/';
		}

		$parsed_path = wp_parse_url( $raw_uri, PHP_URL_PATH );
		if ( ! is_string( $parsed_path ) || '' === $parsed_path ) {
			$parsed_path = '/';
		}
		$decoded_path = rawurldecode( $parsed_path );
		if ( '' === $decoded_path ) {
			$decoded_path = '/';
		}
		if ( '/' !== $decoded_path[0] ) {
			$decoded_path = '/' . $decoded_path;
		}
		$parsed_path_lower = self::strtolower_utf8( $decoded_path );
		$path_norm         = self::normalize_path_for_equality( $parsed_path_lower );

		$parsed_query = wp_parse_url( $raw_uri, PHP_URL_QUERY );
		$query_str    = ( is_string( $parsed_query ) && '' !== $parsed_query ) ? rawurldecode( $parsed_query ) : '';

		$scheme = is_ssl() ? 'https' : 'http';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) : '';
		if ( '' === $host ) {
			$home_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			$host      = is_string( $home_host ) ? $home_host : '';
		}
		$host_lower = self::strtolower_utf8( trim( $host ) );

		$uri_suffix         = $parsed_path_lower . ( '' !== $query_str ? '?' . self::strtolower_utf8( $query_str ) : '' );
		$url_no_scheme      = ( '' !== $host_lower ) ? ( $host_lower . $uri_suffix ) : $uri_suffix;
		$full_url           = ( '' !== $host_lower ) ? ( $scheme . '://' . $url_no_scheme ) : $uri_suffix;
		$norm_suffix        = ( '' !== $query_str ) ? $uri_suffix : $path_norm;
		$url_no_scheme_norm = ( '' !== $host_lower ) ? ( $host_lower . $norm_suffix ) : $norm_suffix;
		$full_url_norm      = ( '' !== $host_lower ) ? ( $scheme . '://' . $url_no_scheme_norm ) : $norm_suffix;

		self::$request_context_cache = array(
			'path'               => $parsed_path_lower,
			'path_norm'          => $path_norm,
			'url'                => $full_url,
			'url_no_scheme'      => $url_no_scheme,
			'url_norm'           => $full_url_norm,
			'url_no_scheme_norm' => $url_no_scheme_norm,
		);
		return self::$request_context_cache;
	}

	/**
	 * Evaluate a single Page Path / URL condition against the current request.
	 */
	public static function evaluate_single_condition( array $cond ) {
		$raw_val = trim( (string) ( $cond['value'] ?? '' ) );
		if ( '' === $raw_val ) {
			return false;
		}

		$ctx      = self::get_current_request_context();
		$target   = ( isset( $cond['target'] ) && 'url' === $cond['target'] ) ? 'url' : 'path';
		$operator = isset( $cond['operator'] ) ? (string) $cond['operator'] : 'contains';
		$decoded  = rawurldecode( $raw_val );
		$needle   = self::strtolower_utf8( '' !== trim( $decoded ) ? trim( $decoded ) : $raw_val );

		if ( 'url' === $target ) {
			$has_scheme = (bool) preg_match( '#^https?://#i', $needle );
			$subject    = $has_scheme ? $ctx['url'] : $ctx['url_no_scheme'];
			$subj_norm  = $has_scheme ? $ctx['url_norm'] : $ctx['url_no_scheme_norm'];
			$need_norm  = self::normalize_url_for_equality( $needle );
		} else {
			$subject   = $ctx['path'];
			$subj_norm = $ctx['path_norm'];
			$need_norm = self::normalize_path_for_equality( $needle );
		}

		switch ( $operator ) {
			case 'contains':
				return false !== strpos( $subject, $needle );

			case 'not_contains':
				return false === strpos( $subject, $needle );

			case 'equals':
				return $subj_norm === $need_norm;

			case 'not_equals':
				return $subj_norm !== $need_norm;

			case 'starts_with':
				if ( 'path' === $target && '/' !== $needle[0] ) {
					$needle = '/' . $needle;
				}
				return 0 === strpos( $subject, $needle );

			case 'ends_with':
				$len = strlen( $needle );
				if ( 0 === $len ) {
					return false;
				}
				if ( strlen( $subject ) >= $len && substr( $subject, -$len ) === $needle ) {
					return true;
				}
				if ( 'path' === $target && '/' !== substr( $needle, -1 ) && strlen( $subj_norm ) >= $len && substr( $subj_norm, -$len ) === $needle ) {
					return true;
				}
				return false;

			case 'wildcard':
				if ( 'path' === $target && '/' !== $needle[0] && '*' !== $needle[0] ) {
					$needle = '/' . $needle;
				}
				$regex = '#^' . str_replace( '\*', '.*', preg_quote( $needle, '#' ) ) . '$#is';
				if ( 1 === preg_match( $regex, $subject ) ) {
					return true;
				}
				if ( 'path' === $target && 1 === preg_match( $regex, $subj_norm ) ) {
					return true;
				}
				return false;
		}

		return false;
	}

	/**
	 * Evaluate a conditional rule set (`all` | `include` | `exclude`) against the current frontend request.
	 *
	 * @param string $mode       'all' (always allow), 'include' (run only when matched), or 'exclude' (skip when matched).
	 * @param string $match_type 'all' (AND) or 'any' (OR).
	 * @param array  $conditions List of condition rows.
	 * @return bool True when scripts should run on this page.
	 */
	public static function matches_url_conditions( $mode, $match_type = 'all', array $conditions = array() ) {
		$mode = (string) $mode;
		if ( ! in_array( $mode, array( 'include', 'exclude' ), true ) ) {
			return true;
		}

		$valid = self::sanitize_url_conditions_array( $conditions );
		if ( empty( $valid ) ) {
			return ( 'exclude' === $mode );
		}

		$match_any = ( 'any' === $match_type );
		$matched   = ! $match_any;

		foreach ( $valid as $cond ) {
			$res = self::evaluate_single_condition( $cond );
			if ( $match_any && $res ) {
				$matched = true;
				break;
			}
			if ( ! $match_any && ! $res ) {
				$matched = false;
				break;
			}
		}

		return ( 'exclude' === $mode ) ? ! $matched : $matched;
	}

	/**
	 * Check whether global scripts (outside per-rule injectors) match the configured Global Scope.
	 */
	private function should_inject_global_snippet( array $settings ) {
		$scope = (string) ( $settings['scope'] ?? 'sitewide' );
		if ( 'exclude_checkout' === $scope && self::is_funnelcrafts_or_checkout_page() ) {
			return false;
		}
		if ( 'funnels_only' === $scope && ! self::is_funnelcrafts_or_checkout_page() ) {
			return false;
		}
		if ( 'url_match' === $scope ) {
			return self::matches_url_conditions(
				'include',
				(string) ( $settings['condition_match'] ?? 'all' ),
				is_array( $settings['conditions'] ?? null ) ? $settings['conditions'] : array()
			);
		}
		if ( 'url_exclude' === $scope ) {
			return self::matches_url_conditions(
				'exclude',
				(string) ( $settings['condition_match'] ?? 'all' ),
				is_array( $settings['conditions'] ?? null ) ? $settings['conditions'] : array()
			);
		}
		return true;
	}

	/**
	 * Check whether global script engine is enabled & permitted on the current frontend request.
	 */
	private function can_inject_on_request( array $settings ) {
		if ( empty( $settings['enabled'] ) || ! $this->is_authorized() ) {
			return false;
		}

		if ( self::is_blocked_execution_context( ! empty( $settings['exclude_admins'] ) ) ) {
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

		$cond_mode = isset( $settings['scripts_condition_mode'] ) ? (string) $settings['scripts_condition_mode'] : 'all';
		if ( 'all' !== $cond_mode ) {
			$cond_match = isset( $settings['scripts_condition_match'] ) ? (string) $settings['scripts_condition_match'] : 'all';
			$cond_rows  = isset( $settings['scripts_conditions'] ) && is_array( $settings['scripts_conditions'] ) ? $settings['scripts_conditions'] : array();
			if ( ! self::matches_url_conditions( $cond_mode, $cond_match, $cond_rows ) ) {
				return '';
			}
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
	 * Output custom scripts, verification tags, and CSS directly inside site `<head>` (global + matched conditional rules).
	 */
	public function output_header_code() {
		$settings = self::get_settings();
		if ( ! $this->can_inject_on_request( $settings ) ) {
			return;
		}

		$raw = trim( (string) ( $settings['header_code'] ?? '' ) );
		if ( '' !== $raw && $this->should_inject_global_snippet( $settings ) ) {
			$output = self::prepare_output( $raw, 'header' );
			if ( '' !== $output ) {
				$output = self::render_shortcodes_safely( $output );
				if ( '' !== $output && ! self::has_visual_html( $output ) ) {
					echo "\n<!-- FunnelCrafts Custom Header Scripts & CSS -->\n";
					echo $output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
					echo "<!-- /FunnelCrafts Custom Header Scripts & CSS -->\n";
				}
			}
		}

		$rules = isset( $settings['conditional_rules'] ) && is_array( $settings['conditional_rules'] ) ? $settings['conditional_rules'] : array();
		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}
			$rule_raw = trim( (string) ( $rule['header_code'] ?? '' ) );
			if ( '' === $rule_raw ) {
				continue;
			}
			if ( ! self::matches_url_conditions( 'include', (string) ( $rule['match'] ?? 'all' ), is_array( $rule['conditions'] ?? null ) ? $rule['conditions'] : array() ) ) {
				continue;
			}
			$rule_id     = sanitize_html_class( (string) ( $rule['id'] ?? 'rule' ) );
			$rule_output = self::prepare_output( $rule_raw, 'header', 'wcipc-cs-' . $rule_id );
			if ( '' === $rule_output ) {
				continue;
			}
			$rule_output = self::render_shortcodes_safely( $rule_output );
			if ( '' === $rule_output || self::has_visual_html( $rule_output ) ) {
				continue;
			}
			echo "\n<!-- FunnelCrafts Conditional Header Rule (" . esc_html( $rule_id ) . ") -->\n";
			echo $rule_output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
			echo "<!-- /FunnelCrafts Conditional Header Rule -->\n";
		}
	}

	/**
	 * Output custom scripts directly before closing `</body>` in site footer (global + matched conditional rules).
	 */
	public function output_footer_code() {
		$settings = self::get_settings();
		if ( ! $this->can_inject_on_request( $settings ) ) {
			return;
		}

		$raw = trim( (string) ( $settings['footer_code'] ?? '' ) );
		if ( '' !== $raw && $this->should_inject_global_snippet( $settings ) ) {
			$output = self::prepare_output( $raw, 'footer' );
			if ( '' !== $output ) {
				$output = self::render_shortcodes_safely( $output );
				if ( '' !== $output ) {
					echo "\n<!-- FunnelCrafts Custom Footer Scripts -->\n";
					echo $output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
					echo "<!-- /FunnelCrafts Custom Footer Scripts -->\n";
				}
			}
		}

		$rules = isset( $settings['conditional_rules'] ) && is_array( $settings['conditional_rules'] ) ? $settings['conditional_rules'] : array();
		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}
			$rule_raw = trim( (string) ( $rule['footer_code'] ?? '' ) );
			if ( '' === $rule_raw ) {
				continue;
			}
			if ( ! self::matches_url_conditions( 'include', (string) ( $rule['match'] ?? 'all' ), is_array( $rule['conditions'] ?? null ) ? $rule['conditions'] : array() ) ) {
				continue;
			}
			$rule_id     = sanitize_html_class( (string) ( $rule['id'] ?? 'rule' ) );
			$rule_output = self::prepare_output( $rule_raw, 'footer', 'wcipc-cs-' . $rule_id );
			if ( '' === $rule_output ) {
				continue;
			}
			$rule_output = self::render_shortcodes_safely( $rule_output );
			if ( '' === $rule_output ) {
				continue;
			}
			echo "\n<!-- FunnelCrafts Conditional Footer Rule (" . esc_html( $rule_id ) . ") -->\n";
			echo $rule_output . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html injection.
			echo "<!-- /FunnelCrafts Conditional Footer Rule -->\n";
		}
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
		if ( ! in_array( $scope, array( 'sitewide', 'exclude_checkout', 'funnels_only', 'url_match', 'url_exclude' ), true ) ) {
			$scope = 'sitewide';
		}

		$cond_match = ( isset( $posted['wcipc_cs_condition_match'] ) && 'any' === $posted['wcipc_cs_condition_match'] ) ? 'any' : 'all';
		$conditions = isset( $posted['wcipc_cs_conditions'] ) ? self::sanitize_url_conditions_array( $posted['wcipc_cs_conditions'] ) : array();
		$cond_rules = isset( $posted['wcipc_cs_rules'] ) ? self::sanitize_conditional_rules( $posted['wcipc_cs_rules'] ) : array();

		$clean = array(
			'enabled'           => ! empty( $posted['wcipc_cs_enabled'] ),
			'scope'             => $scope,
			'exclude_admins'    => ! empty( $posted['wcipc_cs_exclude_admins'] ),
			'condition_match'   => $cond_match,
			'conditions'        => $conditions,
			'header_code'       => isset( $posted['wcipc_cs_header_code'] ) ? self::clean_raw_code( $posted['wcipc_cs_header_code'] ) : '',
			'footer_code'       => isset( $posted['wcipc_cs_footer_code'] ) ? self::clean_raw_code( $posted['wcipc_cs_footer_code'] ) : '',
			'conditional_rules' => $cond_rules,
			'updated_at'        => time(),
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

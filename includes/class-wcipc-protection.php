<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Protection {

	const OPTION_KEY    = 'wcipc_protection_settings';
	const LOG_OPTION    = 'wcipc_protection_log';
	const COOKIE_NAME   = 'wcipc_order_lock';
	const MAX_LOG_ITEMS = 25;

	private static $settings_cache  = null;
	private static $recorded_orders = array();

	/**
	 * @var WCIPC_License
	 */
	private $license;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Admin handlers (settings save, log clear, 1-click block phone/IP).
		add_action( 'admin_post_wcipc_save_protection_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_wcipc_clear_protection_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_wcipc_quick_block_entity', array( $this, 'handle_quick_block_entity' ) );

		// 1-Click Block Phone / Block IP buttons inside WooCommerce Order Edit screen (HPOS + Legacy compatible).
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_order_quick_block_box' ), 30 );

		// Frontend honeypot & signed submit timer fields.
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_protection_fields' ), 3 );

		// Classic Checkout validation (Offer Funnels, Single Product, Catalog Direct, Standard WC & CartFlows).
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'normalize_posted_billing_phone' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout_submission' ), 5, 2 );

		// WooCommerce Block Checkout / Store API validation & recording.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout' ), 5, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'record_store_api_order_fingerprint' ), 20, 1 );

		// Classic Checkout order fingerprint & browser cookie lock (fires reliably on order creation + processed).
		add_action( 'woocommerce_checkout_order_created', array( $this, 'record_order_created_cookie' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'record_order_fingerprint' ), 20, 3 );
	}

	/**
	 * Default Bullet-Proof Fake & Duplicate Order Protection settings.
	 */
	public static function get_default_settings() {
		return array(
			// Scope & Admin Testing.
			'scope'                   => 'all_checkouts', // 'all_checkouts' | 'WocomPilot_only'
			'bypass_admins'           => false,           // OFF by default so admin testing triggers rules immediately.

			// Multi-Layer Duplicate Order Cooldowns (0 = disabled).
			'cookie_cooldown_mins'    => 1440,            // 24 hours browser cookie lock.
			'phone_cooldown_mins'     => 1440,            // 24 hours normalized last-10-digit phone DB + transient lock.
			'ip_cooldown_mins'        => 5,               // 5 minutes IP address DB + transient lock.

			// Phone Validation & Anti-Bot Guards.
			'reject_junk_phones'      => true,            // Rejects repeated digits (01777777777), < 8 digits, sequential junk.
			'validate_bd_phone'       => true,            // Strict Bangladesh mobile check (active BTRC prefixes 013-019, 11 digits + fake-pattern filter).
			'honeypot_enabled'        => true,
			'min_submit_seconds'      => 3,
			'rate_limit_enabled'      => true,
			'rate_limit_max_orders'   => 3,
			'rate_limit_window_mins'  => 30,
			'duplicate_guard_enabled' => true,
			'duplicate_window_mins'   => 10,

			// Blocklists.
			'blocked_phones'          => '',
			'blocked_ips'             => '',

			// Customizable Error Messages.
			'msg_blocked'             => 'We could not process your order at this moment. Please contact us if you need assistance.',
			'msg_cookie'              => 'You have already placed an order recently from this device. Please contact us if you need to place another order.',
			'msg_ip'                  => 'An order was just placed from your network. Please wait a few minutes before trying again.',
			'msg_phone'               => 'An order with this phone number was already placed recently. Please contact us if you need to make changes.',
			'msg_invalid_phone'       => 'সঠিক ১১ সংখ্যার বাংলাদেশি মোবাইল নম্বর দিন (যেমন: 017XXXXXXXX)। Please enter a valid 11-digit Bangladeshi mobile number.',

			// General Settings.
			'pixel_enabled'           => true,
			'delete_on_uninstall'     => false,
		);
	}

	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}
		$saved                = get_option( self::OPTION_KEY, array() );
		self::$settings_cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_default_settings() );
		return self::$settings_cache;
	}

	public static function reset_cache() {
		self::$settings_cache = null;
	}

	/**
	 * Convert Bangla (০-৯) and Arabic-Indic (٠-٩) digits into standard ASCII 0-9.
	 */
	public static function convert_localized_digits( $value ) {
		$from = array(
			'০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯',
			'٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩',
			'۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹',
		);
		$to   = array(
			'0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
			'0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
			'0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
		);
		return str_replace( $from, $to, (string) $value );
	}

	/**
	 * Normalize any phone input (supports Bangla/Arabic digits, +880, 00880, 8800, spaces & dashes).
	 */
	public static function normalize_phone( $phone ) {
		$ascii  = self::convert_localized_digits( $phone );
		$digits = preg_replace( '/\D+/', '', $ascii );
		if ( '' === $digits ) {
			return '';
		}
		// Strip international 00 prefix (e.g., 0088017... -> 88017...).
		if ( 0 === strpos( $digits, '00' ) && strlen( $digits ) > 11 ) {
			$digits = substr( $digits, 2 );
		}
		// Normalize Bangladesh prefixes: 880017... or 88017... -> 017...
		if ( 0 === strpos( $digits, '8800' ) && strlen( $digits ) >= 13 ) {
			$digits = substr( $digits, 3 );
		} elseif ( 0 === strpos( $digits, '880' ) && strlen( $digits ) >= 12 ) {
			$digits = '0' . substr( $digits, 3 );
		} elseif ( 10 === strlen( $digits ) && preg_match( '/^1[3-9]\d{8}$/', $digits ) ) {
			// Common BD 10-digit entry without leading zero (e.g., 1712345678 -> 01712345678).
			$digits = '0' . $digits;
		}
		return $digits;
	}

	/**
	 * Check whether raw phone input contains letters or unexpected non-phone symbols.
	 */
	public static function has_invalid_phone_chars( $raw_phone ) {
		$trimmed = trim( self::convert_localized_digits( $raw_phone ) );
		if ( '' === $trimmed ) {
			return false;
		}
		// Allow digits, whitespace, +, -, (, ), and dots only.
		return (bool) preg_match( '/[^0-9\s\+\-\(\)\.]/', $trimmed );
	}

	/**
	 * Detect Bangladeshi mobile operator label from a normalized phone number (original BTRC allocation).
	 */
	public static function detect_bd_operator( $phone ) {
		$norm = self::normalize_phone( $phone );
		if ( ! preg_match( '/^(01[3-9])\d{8}$/', $norm, $m ) ) {
			return '';
		}
		$map = array(
			'013' => 'GP',
			'017' => 'GP',
			'018' => 'Robi',
			'016' => 'Airtel',
			'014' => 'Banglalink',
			'019' => 'Banglalink',
			'015' => 'Teletalk',
		);
		return isset( $map[ $m[1] ] ) ? $map[ $m[1] ] : '';
	}

	/**
	 * Build a clean `tel:` href for 1-tap direct calling (adds +880 for 11-digit BD numbers).
	 */
	public static function format_tel_href( $phone ) {
		$norm = self::normalize_phone( $phone );
		if ( '' === $norm ) {
			return '';
		}
		if ( preg_match( '/^01[3-9]\d{8}$/', $norm ) ) {
			return 'tel:+88' . $norm;
		}
		return 'tel:' . $norm;
	}

	/**
	 * Build a clean WhatsApp deep link (`https://wa.me/...`) for 1-tap WhatsApp call & chat.
	 */
	public static function format_whatsapp_url( $phone, $message = '' ) {
		$norm = self::normalize_phone( $phone );
		if ( '' === $norm ) {
			return '';
		}
		$wa_digits = preg_match( '/^01[3-9]\d{8}$/', $norm ) ? ( '88' . $norm ) : $norm;
		$url       = 'https://wa.me/' . rawurlencode( $wa_digits );
		if ( '' !== trim( (string) $message ) ) {
			$url .= '?text=' . rawurlencode( trim( (string) $message ) );
		}
		return $url;
	}

	/**
	 * Return canonical last 10 digits for cross-format matching (catches 017..., +88017..., 0088017..., Bangla ০১৭...).
	 */
	public static function phone_last_10( $phone ) {
		$norm = self::normalize_phone( $phone );
		if ( strlen( $norm ) >= 10 ) {
			return substr( $norm, -10 );
		}
		return $norm;
	}

	/**
	 * Clean & normalize valid Bangladeshi mobile numbers before WooCommerce saves orders (keeps courier & CRM data clean).
	 */
	public function normalize_posted_billing_phone( $data ) {
		if ( ! is_array( $data ) || empty( $data['billing_phone'] ) || ! $this->should_protect_request() ) {
			return $data;
		}
		$raw = (string) $data['billing_phone'];
		if ( ! self::has_invalid_phone_chars( $raw ) ) {
			$norm = self::normalize_phone( $raw );
			if ( self::is_valid_bd_mobile( $norm ) ) {
				$data['billing_phone'] = $norm;
			}
		}
		return $data;
	}

	/**
	 * Check whether an IPv4/IPv6 address belongs to Cloudflare's published edge proxy ranges.
	 */
	private static function is_cloudflare_ip( $ip ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$cf_v4 = array(
				'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
				'141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
				'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
				'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
			);
			$ip_long = ip2long( $ip );
			if ( false === $ip_long ) {
				return false;
			}
			foreach ( $cf_v4 as $cidr ) {
				list( $sub, $bits ) = explode( '/', $cidr, 2 );
				$sub_long           = ip2long( $sub );
				$mask               = -1 << ( 32 - intval( $bits ) );
				if ( false !== $sub_long && ( $ip_long & $mask ) === ( $sub_long & $mask ) ) {
					return true;
				}
			}
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) && function_exists( 'inet_pton' ) ) {
			$ip_bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $ip_bin ) {
				return false;
			}
			$cf_v6 = array(
				'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
				'2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
			);
			foreach ( $cf_v6 as $cidr ) {
				list( $sub, $bits ) = explode( '/', $cidr, 2 );
				$sub_bin            = @inet_pton( $sub ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $sub_bin ) {
					continue;
				}
				$bits     = intval( $bits );
				$bytes    = intdiv( $bits, 8 );
				$rem_bits = $bits % 8;
				if ( substr( $ip_bin, 0, $bytes ) !== substr( $sub_bin, 0, $bytes ) ) {
					continue;
				}
				if ( 0 === $rem_bits ) {
					return true;
				}
				$mask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
				if ( ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $sub_bin[ $bytes ] ) & $mask ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Resolve the real visitor IP address (spoof-resistant, Cloudflare & trusted-proxy aware, validated IPv4/IPv6).
	 */
	public static function get_client_ip() {
		$remote_addr = ! empty( $_SERVER['REMOTE_ADDR'] )
			? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		// Only trust forwarded proxy headers when the direct peer is Cloudflare or a private/loopback reverse proxy.
		$is_valid_remote  = ( '' !== $remote_addr && false !== filter_var( $remote_addr, FILTER_VALIDATE_IP ) );
		$is_private_proxy = ( $is_valid_remote && false === filter_var( $remote_addr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
		$is_cloudflare    = ( $is_valid_remote && self::is_cloudflare_ip( $remote_addr ) );
		$trust_proxy      = (bool) apply_filters( 'wcipc_trust_proxy_headers', $is_private_proxy || $is_cloudflare, $remote_addr );

		$candidates = array();

		if ( ( $is_cloudflare || $trust_proxy ) && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$candidates[] = trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
		}
		if ( $trust_proxy && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$xff_parts = explode( ',', (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
			if ( ! empty( $xff_parts[0] ) ) {
				$candidates[] = trim( $xff_parts[0] );
			}
		}
		if ( $is_valid_remote ) {
			$candidates[] = $remote_addr;
		} elseif ( class_exists( 'WC_Geolocation' ) ) {
			$geo_ip = trim( (string) WC_Geolocation::get_ip_address() );
			if ( '' !== $geo_ip ) {
				$candidates[] = $geo_ip;
			}
		}

		// Prefer first valid public IP; fall back to any valid IP (e.g., localhost/LAN staging).
		foreach ( $candidates as $cand ) {
			if ( filter_var( $cand, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return sanitize_text_field( $cand );
			}
		}
		foreach ( $candidates as $cand ) {
			if ( filter_var( $cand, FILTER_VALIDATE_IP ) ) {
				return sanitize_text_field( $cand );
			}
		}
		return '0.0.0.0';
	}

	/**
	 * Check whether FunnelCrafts checkout is active on the current request.
	 */
	private function is_funnelcrafts_checkout() {
		if ( ! empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return true;
		}
		if ( ! empty( $_POST['wcipc_offer_id'] ) || ! empty( $_POST['wcipc_sp_checkout'] ) || ! empty( $_POST['wcipc_cat_checkout'] ) ) {
			return true;
		}
		if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
			return true;
		}
		if ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::resolve_active_offer_id() > 0 ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether protection should run on this checkout request (defaults to ALL WooCommerce checkouts!).
	 */
	private function should_protect_request() {
		$settings = self::get_settings();
		if ( in_array( (string) ( $settings['scope'] ?? 'all_checkouts' ), array( 'funnelcrafts_only', 'WocomPilot_only', 'funnelcraft_only' ), true ) ) {
			return $this->is_funnelcrafts_checkout();
		}
		return true;
	}

	/**
	 * Whether the current user should bypass protection (explicitly opt-in via setting).
	 */
	private function should_bypass_user() {
		$settings = self::get_settings();
		if ( ! empty( $settings['bypass_admins'] ) && current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return (bool) apply_filters( 'wcipc_protection_bypass_user', false );
	}

	private static function sign_timestamp( $ts ) {
		return hash_hmac( 'sha256', 'wcipc_ts|' . intval( $ts ), wp_salt( 'nonce' ) );
	}

	private static function sign_cookie_lock( $expires_at ) {
		$exp = intval( $expires_at );
		return $exp . '.' . hash_hmac( 'sha256', 'wcipc_lock|' . $exp, wp_salt( 'auth' ) );
	}

	private static function has_valid_cookie_lock() {
		if ( empty( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return false;
		}
		$raw   = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) );
		$parts = explode( '.', $raw, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		$exp = intval( $parts[0] );
		if ( $exp <= time() ) {
			return false;
		}
		$expected = self::sign_cookie_lock( $exp );
		return hash_equals( $expected, $raw );
	}

	/**
	 * Render hidden honeypot & signed timestamp fields on protected checkout forms.
	 */
	public function render_protection_fields() {
		if ( ! $this->should_protect_request() ) {
			return;
		}

		$settings = self::get_settings();
		if ( empty( $settings['honeypot_enabled'] ) ) {
			return;
		}

		$now = time();
		$sig = self::sign_timestamp( $now );
		?>
		<div class="wcipc-hp-wrap" style="position:absolute !important;left:-9999px !important;top:-9999px !important;width:1px !important;height:1px !important;overflow:hidden !important;opacity:0 !important;pointer-events:none !important;" aria-hidden="true">
			<label for="wcipc_hp_company"><?php esc_html_e( 'Leave this field empty', 'funnelcrafts' ); ?></label>
			<input type="text" id="wcipc_hp_company" name="wcipc_hp_company" value="" tabindex="-1" autocomplete="off">
		</div>
		<input type="hidden" name="wcipc_render_ts" value="<?php echo esc_attr( $now ); ?>">
		<input type="hidden" name="wcipc_render_sig" value="<?php echo esc_attr( $sig ); ?>">
		<?php
	}

	/**
	 * Parse newline/comma-separated blocklist entries cleanly.
	 */
	private static function parse_raw_list( $raw ) {
		$raw   = str_replace( array( "\r\n", "\r", ',', ';' ), "\n", (string) $raw );
		$lines = explode( "\n", $raw );
		$out   = array();
		foreach ( $lines as $line ) {
			$item = trim( $line );
			if ( '' !== $item ) {
				$out[] = $item;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Check whether a phone number matches any entry in the Phone Blocklist
	 * (supports Bangla/Arabic digits, +880/00880/10-digit formats, and trailing `*` wildcards like `01700*`).
	 */
	public static function is_phone_blocked( $phone, $raw_list ) {
		$norm = self::normalize_phone( $phone );
		if ( '' === $norm ) {
			return false;
		}
		$last10 = self::phone_last_10( $norm );

		foreach ( self::parse_raw_list( $raw_list ) as $entry ) {
			$ascii_entry = self::convert_localized_digits( $entry );
			// Wildcard prefix support (e.g. 01700*).
			if ( false !== strpos( $ascii_entry, '*' ) ) {
				$prefix = self::normalize_phone( str_replace( '*', '', $ascii_entry ) );
				if ( '' !== $prefix && 0 === strpos( $norm, $prefix ) ) {
					return true;
				}
				continue;
			}

			$entry_norm   = self::normalize_phone( $ascii_entry );
			$entry_last10 = self::phone_last_10( $entry_norm );

			if ( '' !== $entry_norm && $norm === $entry_norm ) {
				return true;
			}
			if ( strlen( $last10 ) === 10 && strlen( $entry_last10 ) === 10 && $last10 === $entry_last10 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether an IP address matches any entry in the IP Blocklist
	 * (supports exact IPv4/IPv6, `*` wildcards like `103.45.*`, and IPv4 CIDR like `103.45.10.0/24`).
	 */
	public static function is_ip_blocked( $ip, $raw_list ) {
		$ip = strtolower( trim( (string) $ip ) );
		if ( '' === $ip || '0.0.0.0' === $ip ) {
			return false;
		}

		foreach ( self::parse_raw_list( $raw_list ) as $entry ) {
			$e = strtolower( trim( $entry ) );
			if ( '' === $e ) {
				continue;
			}
			if ( $ip === $e ) {
				return true;
			}
			// IPv4 CIDR match (e.g. 192.0.2.0/24).
			if ( false !== strpos( $e, '/' ) && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				list( $subnet, $bits ) = array_pad( explode( '/', $e, 2 ), 2, '' );
				$bits                  = intval( $bits );
				if ( $bits >= 0 && $bits <= 32 && filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
					$ip_long  = ip2long( $ip );
					$sub_long = ip2long( $subnet );
					$mask     = ( 0 === $bits ) ? 0 : ( -1 << ( 32 - $bits ) );
					if ( false !== $ip_long && false !== $sub_long && ( $ip_long & $mask ) === ( $sub_long & $mask ) ) {
						return true;
					}
				}
				continue;
			}
			// Wildcard prefix match (e.g. 103.45.*) — guard against overly broad rules like `*` locking out the entire store.
			if ( false !== strpos( $e, '*' ) ) {
				$non_wild = str_replace( '*', '', $e );
				if ( strlen( $non_wild ) >= 3 && ( false !== strpos( $non_wild, '.' ) || false !== strpos( $non_wild, ':' ) ) ) {
					$rx = '/^' . str_replace( '\*', '.*', preg_quote( $e, '/' ) ) . '$/i';
					if ( preg_match( $rx, $ip ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Detect obvious fake / junk phone numbers (Bangladeshi & international fake subscriber patterns).
	 */
	public static function is_junk_phone( $norm_phone ) {
		$norm_phone = self::normalize_phone( $norm_phone );
		if ( '' === $norm_phone ) {
			return false; // Let WooCommerce's own required-field check handle blank phone.
		}
		if ( strlen( $norm_phone ) < 8 || strlen( $norm_phone ) > 15 ) {
			return true;
		}
		// Reject 6 or more identical consecutive digits anywhere (e.g., 01700000012, 01777777777, 01888888888).
		if ( preg_match( '/(\d)\1{5,}/', $norm_phone ) ) {
			return true;
		}
		// Reject obvious ascending/descending fake sequences.
		$bad_sequences = array(
			'01234567', '12345678', '23456789',
			'98765432', '87654321', '76543210',
			'11223344', '22334455', '44332211',
			'12341234', '12344321', '00001111', '11112222',
		);
		foreach ( $bad_sequences as $seq ) {
			if ( false !== strpos( $norm_phone, $seq ) ) {
				return true;
			}
		}

		// Deep subscriber-body checks for 11-digit Bangladeshi mobile numbers (8 digits after 01X).
		if ( preg_match( '/^01[3-9](\d{8})$/', $norm_phone, $m ) ) {
			$sub = $m[1];
			// 1. Alternating 2-digit spam pattern (e.g. 01712121212, 01701010101, 01823232323).
			if ( preg_match( '/^(\d)(\d)(\1\2){3}$/', $sub ) ) {
				return true;
			}
			// 2. Repeated 4-digit identical halves with low entropy (e.g. 00010001, 11101110).
			if ( substr( $sub, 0, 4 ) === substr( $sub, 4, 4 ) && count( array_unique( str_split( substr( $sub, 0, 4 ) ) ) ) <= 2 ) {
				return true;
			}
			// 3. Single digit dominates 7 or all 8 positions in the 8-digit subscriber body (e.g. 01700000100).
			$counts = count_chars( $sub, 1 );
			if ( ! empty( $counts ) && max( $counts ) >= 7 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate strict Bangladesh mobile format (active BTRC prefixes 013–019, exact 11 digits, non-junk).
	 */
	public static function is_valid_bd_mobile( $phone ) {
		$norm = self::normalize_phone( $phone );
		if ( ! preg_match( '/^01[3-9]\d{8}$/', $norm ) ) {
			return false;
		}
		return ! self::is_junk_phone( $norm );
	}

	/**
	 * Check whether WooCommerce HPOS (`wc_orders`) is currently enabled.
	 */
	private static function is_hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Ultra-fast single-query DB check for IP cooldown (HPOS + Legacy compatible, < 2ms).
	 */
	private static function has_recent_db_order_for_ip( $ip, $minutes ) {
		if ( '' === $ip || '0.0.0.0' === $ip || $minutes <= 0 ) {
			return false;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}

		$cutoff_gmt = gmdate( 'Y-m-d H:i:s', time() - ( intval( $minutes ) * MINUTE_IN_SECONDS ) );

		if ( self::is_hpos_enabled() ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->prefix}wc_orders
					 WHERE ip_address = %s
					   AND date_created_gmt >= %s
					   AND status IN ('wc-processing','wc-completed','wc-on-hold','wc-pending','wc-confirmed')
					 LIMIT 1",
					$ip,
					$cutoff_gmt
				)
			);
			return ! empty( $found );
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_customer_ip_address'
				 WHERE p.post_type = 'shop_order'
				   AND p.post_status IN ('wc-processing','wc-completed','wc-on-hold','wc-pending','wc-confirmed')
				   AND p.post_date_gmt >= %s
				   AND pm.meta_value = %s
				 LIMIT 1",
				$cutoff_gmt,
				$ip
			)
		);
		return ! empty( $found );
	}

	/**
	 * Build indexed phone string variants from normalized digits for fast MySQL IN (...) lookups.
	 *
	 * @param string $norm_phone Normalized phone digits.
	 * @return array<int,string>
	 */
	public static function build_phone_query_candidates( $norm_phone ) {
		$norm_phone = trim( (string) $norm_phone );
		$last10     = self::phone_last_10( $norm_phone );
		$raw_list   = array( $norm_phone, $last10 );

		if ( '' !== $last10 ) {
			$raw_list[] = '0' . $last10;
			$raw_list[] = '+880' . $last10;
			$raw_list[] = '880' . $last10;
			$raw_list[] = '+' . $last10;
			$raw_list[] = '0' . substr( $last10, 0, 4 ) . '-' . substr( $last10, 4 );
			$raw_list[] = '+880' . substr( $last10, 0, 4 ) . '-' . substr( $last10, 4 );
		}
		if ( '' !== $norm_phone ) {
			$raw_list[] = '+88' . $norm_phone;
			$raw_list[] = '88' . $norm_phone;
			$raw_list[] = '+' . ltrim( $norm_phone, '+' );
		}

		$candidates = array();
		foreach ( $raw_list as $item ) {
			$val = trim( (string) $item );
			if ( strlen( $val ) >= 8 ) {
				$candidates[ $val ] = true;
			}
		}
		return array_keys( $candidates );
	}

	/**
	 * Indexed SQL check for recent orders by normalized phone (HPOS + Legacy compatible, < 1ms).
	 * Uses indexed IN (...) equality candidates instead of full-table string transformations.
	 */
	private static function has_recent_db_order_for_phone( $norm_phone, $minutes ) {
		$last10 = self::phone_last_10( $norm_phone );
		if ( strlen( $last10 ) < 8 || $minutes <= 0 ) {
			return false;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}

		$candidates = self::build_phone_query_candidates( $norm_phone );
		if ( empty( $candidates ) ) {
			return false;
		}

		$cutoff_gmt   = gmdate( 'Y-m-d H:i:s', time() - ( intval( $minutes ) * MINUTE_IN_SECONDS ) );
		$placeholders = implode( ',', array_fill( 0, count( $candidates ), '%s' ) );

		if ( self::is_hpos_enabled() ) {
			$params = array_merge( array( $cutoff_gmt ), $candidates );
			$found  = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1
					 FROM {$wpdb->prefix}wc_orders o
					 INNER JOIN {$wpdb->prefix}wc_order_addresses a ON o.id = a.order_id AND a.address_type = 'billing'
					 WHERE o.date_created_gmt >= %s
					   AND o.status IN ('wc-processing','wc-completed','wc-on-hold','wc-pending','wc-confirmed')
					   AND a.phone IN ({$placeholders})
					 LIMIT 1",
					$params
				)
			);
			return ! empty( $found );
		}

		$params = array_merge( $candidates, array( $cutoff_gmt ) );
		$found  = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_billing_phone'
				   AND pm.meta_value IN ({$placeholders})
				   AND p.post_type = 'shop_order'
				   AND p.post_status IN ('wc-processing','wc-completed','wc-on-hold','wc-pending','wc-confirmed')
				   AND p.post_date_gmt >= %s
				 LIMIT 1",
				$params
			)
		);
		return ! empty( $found );
	}

	private static function get_cart_product_signature() {
		$ids = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$pid   = intval( ! empty( $item['variation_id'] ) ? $item['variation_id'] : ( $item['product_id'] ?? 0 ) );
				$ids[] = $pid;
			}
		}
		sort( $ids, SORT_NUMERIC );
		return implode( ',', $ids );
	}

	/**
	 * Append a blocked attempt entry to the lightweight non-autoloaded protection log (max 25 rows).
	 */
	private static function log_blocked_attempt( $reason, $phone, $ip, $source = 'checkout' ) {
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'   => time(),
				'reason' => sanitize_text_field( (string) $reason ),
				'phone'  => sanitize_text_field( (string) $phone ),
				'ip'     => sanitize_text_field( (string) $ip ),
				'source' => sanitize_text_field( (string) $source ),
			)
		);
		if ( count( $log ) > self::MAX_LOG_ITEMS ) {
			$log = array_slice( $log, 0, self::MAX_LOG_ITEMS );
		}
		update_option( self::LOG_OPTION, $log, false );
	}

	/**
	 * Return recent blocked attempts for the admin dashboard log table.
	 */
	public static function get_blocked_log() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Extract phone from Classic Checkout posted data, $_POST, or custom phone fields.
	 */
	private static function extract_submitted_phone( $data = array() ) {
		if ( is_array( $data ) && ! empty( $data['billing_phone'] ) ) {
			return (string) $data['billing_phone'];
		}
		if ( ! empty( $_POST['billing_phone'] ) ) {
			return (string) wp_unslash( $_POST['billing_phone'] );
		}
		if ( ! empty( $_POST['shipping_phone'] ) ) {
			return (string) wp_unslash( $_POST['shipping_phone'] );
		}
		return '';
	}

	/**
	 * Core unified evaluation engine used by BOTH Classic Checkout and WooCommerce Checkout Blocks (Store API).
	 *
	 * @return array|null Returns `[ 'reason' => string, 'message' => string ]` when blocked, or `null` when allowed.
	 */
	private function evaluate_submission( $raw_phone, $is_classic_post = true, $data = array(), $errors = null ) {
		if ( ! $this->should_protect_request() || $this->should_bypass_user() ) {
			return null;
		}

		$settings = self::get_settings();
		$ip       = self::get_client_ip();
		$phone    = self::normalize_phone( $raw_phone );
		$last10   = self::phone_last_10( $phone );
		$source   = $is_classic_post ? 'classic' : 'blocks';

		$msg_blocked = trim( (string) ( $settings['msg_blocked'] ?? '' ) );
		if ( '' === $msg_blocked ) {
			$msg_blocked = __( 'We could not process your order at this moment. Please contact us if you need assistance.', 'funnelcrafts' );
		}
		$msg_blocked = (string) apply_filters( 'wcipc_protection_error_message', $msg_blocked );

		// LAYER 1: Phone & IP Blocklist (ALWAYS checked first — Bangla digits, +880, 10-digit, wildcards & CIDR!).
		if ( '' !== $ip && self::is_ip_blocked( $ip, $settings['blocked_ips'] ?? '' ) ) {
			self::log_blocked_attempt( 'Blocked IP', $phone, $ip, $source );
			return array( 'reason' => 'blocked_ip', 'message' => $msg_blocked );
		}

		if ( '' !== $phone && self::is_phone_blocked( $phone, $settings['blocked_phones'] ?? '' ) ) {
			self::log_blocked_attempt( 'Blocked Phone', $phone, $ip, $source );
			return array( 'reason' => 'blocked_phone', 'message' => $msg_blocked );
		}

		// LAYER 2: Invalid Characters, Strict Bangladesh Mobile Pattern (013-019) & Fake/Junk Phone Filter.
		$trimmed_raw_phone = trim( (string) $raw_phone );
		if ( '' !== $trimmed_raw_phone ) {
			$msg_invalid = trim( (string) ( $settings['msg_invalid_phone'] ?? '' ) );
			if ( '' === $msg_invalid ) {
				$msg_invalid = __( 'সঠিক ১১ সংখ্যার বাংলাদেশি মোবাইল নম্বর দিন (যেমন: 017XXXXXXXX)। Please enter a valid 11-digit Bangladeshi mobile number.', 'funnelcrafts' );
			}

			if ( ( ! empty( $settings['validate_bd_phone'] ) || ! empty( $settings['reject_junk_phones'] ) ) && self::has_invalid_phone_chars( $trimmed_raw_phone ) ) {
				self::log_blocked_attempt( 'Invalid Phone Chars', $trimmed_raw_phone, $ip, $source );
				return array( 'reason' => 'invalid_phone_chars', 'message' => $msg_invalid );
			}

			if ( ! empty( $settings['validate_bd_phone'] ) && ! self::is_valid_bd_mobile( $phone ) ) {
				self::log_blocked_attempt( 'Invalid BD Phone', '' !== $phone ? $phone : $trimmed_raw_phone, $ip, $source );
				return array( 'reason' => 'invalid_bd_phone', 'message' => $msg_invalid );
			}

			if ( ! empty( $settings['reject_junk_phones'] ) && self::is_junk_phone( $phone ) ) {
				self::log_blocked_attempt( 'Junk / Fake Phone', $phone, $ip, $source );
				return array( 'reason' => 'junk_phone', 'message' => $msg_invalid );
			}
		}

		// LAYER 3: Honeypot Trap & Signed Minimum Submit Timer (Classic Checkout forms).
		if ( $is_classic_post && ! empty( $settings['honeypot_enabled'] ) ) {
			$hp = isset( $_POST['wcipc_hp_company'] ) ? trim( (string) wp_unslash( $_POST['wcipc_hp_company'] ) ) : '';
			if ( '' !== $hp ) {
				self::log_blocked_attempt( 'Honeypot Bot', $phone, $ip, $source );
				return array( 'reason' => 'honeypot', 'message' => $msg_blocked );
			}

			$min_sec = max( 0, min( 30, intval( $settings['min_submit_seconds'] ?? 3 ) ) );
			if ( $min_sec > 0 ) {
				$has_ts_fields = isset( $_POST['wcipc_render_ts'], $_POST['wcipc_render_sig'] );
				if ( ! $has_ts_fields && $this->is_funnelcrafts_checkout() ) {
					self::log_blocked_attempt( 'Missing Bot Token', $phone, $ip, $source );
					return array( 'reason' => 'missing_ts', 'message' => $msg_blocked );
				}
				if ( $has_ts_fields ) {
					$ts  = intval( wp_unslash( $_POST['wcipc_render_ts'] ) );
					$sig = sanitize_text_field( wp_unslash( $_POST['wcipc_render_sig'] ) );
					if ( $ts <= 0 || ! hash_equals( self::sign_timestamp( $ts ), $sig ) ) {
						self::log_blocked_attempt( 'Tampered Bot Token', $phone, $ip, $source );
						return array( 'reason' => 'invalid_ts', 'message' => $msg_blocked );
					}
					if ( ( time() - $ts ) < $min_sec ) {
						self::log_blocked_attempt( 'Too-Fast Bot Submit', $phone, $ip, $source );
						return array( 'reason' => 'fast_submit', 'message' => $msg_blocked );
					}
				}
			}
		}

		// LAYER 4: Extensible CAPTCHA Hook.
		if ( ! apply_filters( 'wcipc_verify_captcha', true, $data, $errors ) ) {
			self::log_blocked_attempt( 'CAPTCHA Failed', $phone, $ip, $source );
			return array( 'reason' => 'captcha', 'message' => $msg_blocked );
		}

		// LAYER 5: Browser Device Cookie Lock (blocks repeat orders from same browser even if phone/IP changes!).
		$cookie_mins = max( 0, intval( $settings['cookie_cooldown_mins'] ?? 1440 ) );
		if ( $cookie_mins > 0 && self::has_valid_cookie_lock() ) {
			$msg_cookie = trim( (string) ( $settings['msg_cookie'] ?? '' ) ) ?: $msg_blocked;
			self::log_blocked_attempt( 'Browser Cookie Lock', $phone, $ip, $source );
			return array( 'reason' => 'cookie_cooldown', 'message' => $msg_cookie );
		}

		// LAYER 6: Normalized Last-10-Digit Phone Cooldown (Fast Transient + Authoritative WooCommerce DB Check).
		$phone_mins = max( 0, intval( $settings['phone_cooldown_mins'] ?? 1440 ) );
		if ( $phone_mins > 0 && strlen( $last10 ) >= 8 ) {
			$msg_phone = trim( (string) ( $settings['msg_phone'] ?? '' ) ) ?: $msg_blocked;
			$p_cd_key  = 'wcipc_cd_ph_' . md5( $last10 );
			if ( get_transient( $p_cd_key ) || self::has_recent_db_order_for_phone( $phone, $phone_mins ) ) {
				self::log_blocked_attempt( 'Phone Cooldown', $phone, $ip, $source );
				return array( 'reason' => 'phone_cooldown', 'message' => $msg_phone );
			}
		}

		// LAYER 7: IP Address Cooldown (Fast Transient + Authoritative WooCommerce DB Check).
		$ip_mins = max( 0, intval( $settings['ip_cooldown_mins'] ?? 5 ) );
		if ( $ip_mins > 0 && '' !== $ip && '0.0.0.0' !== $ip ) {
			$msg_ip    = trim( (string) ( $settings['msg_ip'] ?? '' ) ) ?: $msg_blocked;
			$ip_cd_key = 'wcipc_cd_ip_' . md5( $ip );
			if ( get_transient( $ip_cd_key ) || self::has_recent_db_order_for_ip( $ip, $ip_mins ) ) {
				self::log_blocked_attempt( 'IP Cooldown', $phone, $ip, $source );
				return array( 'reason' => 'ip_cooldown', 'message' => $msg_ip );
			}
		}

		// LAYER 8: Same-Product Duplicate-Order Guard (same normalized phone + same product(s) within N minutes).
		if ( ! empty( $settings['duplicate_guard_enabled'] ) && '' !== $last10 ) {
			$cart_sig = self::get_cart_product_signature();
			if ( '' !== $cart_sig ) {
				$dup_key = 'wcipc_dup_' . md5( $last10 . '|' . $cart_sig );
				if ( get_transient( $dup_key ) ) {
					$msg_phone = trim( (string) ( $settings['msg_phone'] ?? '' ) ) ?: $msg_blocked;
					self::log_blocked_attempt( 'Duplicate Order Guard', $phone, $ip, $source );
					return array( 'reason' => 'duplicate_product', 'message' => $msg_phone );
				}
			}
		}

		// LAYER 9: Rolling Rate Limit per IP & per Normalized Phone.
		if ( ! empty( $settings['rate_limit_enabled'] ) ) {
			$limit_cfg = apply_filters(
				'wcipc_rate_limit',
				array(
					'max_orders'  => max( 1, intval( $settings['rate_limit_max_orders'] ?? 3 ) ),
					'window_secs' => max( 60, intval( $settings['rate_limit_window_mins'] ?? 30 ) * MINUTE_IN_SECONDS ),
				),
				$ip,
				$phone
			);

			$max_orders = max( 1, intval( $limit_cfg['max_orders'] ?? 3 ) );

			if ( '' !== $ip && '0.0.0.0' !== $ip ) {
				$ip_key = 'wcipc_rl_ip_' . md5( $ip );
				if ( intval( get_transient( $ip_key ) ) >= $max_orders ) {
					self::log_blocked_attempt( 'IP Rate Limit', $phone, $ip, $source );
					return array( 'reason' => 'rate_limit_ip', 'message' => $msg_blocked );
				}
			}

			if ( '' !== $last10 ) {
				$ph_key = 'wcipc_rl_ph_' . md5( $last10 );
				if ( intval( get_transient( $ph_key ) ) >= $max_orders ) {
					self::log_blocked_attempt( 'Phone Rate Limit', $phone, $ip, $source );
					return array( 'reason' => 'rate_limit_phone', 'message' => $msg_blocked );
				}
			}
		}

		return null;
	}

	/**
	 * Classic WooCommerce Checkout Validation Handler.
	 */
	public function validate_checkout_submission( $data, $errors ) {
		if ( ! ( $errors instanceof WP_Error ) ) {
			return;
		}
		$raw_phone = self::extract_submitted_phone( $data );
		$blocked   = $this->evaluate_submission( $raw_phone, true, $data, $errors );
		if ( is_array( $blocked ) && ! empty( $blocked['message'] ) ) {
			$errors->add( 'wcipc_order_blocked', esc_html( $blocked['message'] ) );
		}
	}

	/**
	 * WooCommerce Block Checkout (Store API) Validation Handler.
	 */
	public function validate_store_api_checkout( $order, $request ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}
		$raw_phone = (string) $order->get_billing_phone();
		if ( '' === $raw_phone && is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$ba = $request->get_param( 'billing_address' );
			if ( is_array( $ba ) && ! empty( $ba['phone'] ) ) {
				$raw_phone = (string) $ba['phone'];
			}
		}

		$blocked = $this->evaluate_submission( $raw_phone, false, array( 'billing_phone' => $raw_phone ), null );
		if ( is_array( $blocked ) && ! empty( $blocked['message'] ) ) {
			$plain_msg = wp_strip_all_tags( (string) $blocked['message'] );
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
					'wcipc_order_blocked',
					esc_html( $plain_msg ),
					400
				);
			}
			throw new \Exception( esc_html( $plain_msg ) );
		}
	}

	/**
	 * Set signed browser lock cookie immediately when order is created (works in Classic & Store API).
	 */
	private function set_order_lock_cookie() {
		if ( $this->should_bypass_user() || headers_sent() ) {
			return;
		}
		$settings    = self::get_settings();
		$cookie_mins = max( 0, intval( $settings['cookie_cooldown_mins'] ?? 1440 ) );
		if ( $cookie_mins <= 0 ) {
			return;
		}
		$expiry = time() + ( $cookie_mins * MINUTE_IN_SECONDS );
		$val    = self::sign_cookie_lock( $expiry );
		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		if ( PHP_VERSION_ID >= 70300 ) {
			setcookie(
				self::COOKIE_NAME,
				$val,
				array(
					'expires'  => $expiry,
					'path'     => $path,
					'domain'   => $domain,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		} else {
			setcookie( self::COOKIE_NAME, $val, $expiry, $path, $domain, is_ssl(), true );
		}
		$_COOKIE[ self::COOKIE_NAME ] = $val;
	}

	/**
	 * Record IP/Phone cooldown transients, duplicate signature, rate-limit counters & browser cookie once per order.
	 */
	private function record_fingerprint_for_order( $order_id, $order = null, $fallback_phone = '' ) {
		$order_id = intval( $order_id );
		if ( $order_id > 0 && ! empty( self::$recorded_orders[ $order_id ] ) ) {
			return;
		}
		if ( ! $this->should_protect_request() || $this->should_bypass_user() ) {
			return;
		}
		if ( $order_id > 0 ) {
			self::$recorded_orders[ $order_id ] = true;
		}

		$this->set_order_lock_cookie();

		$settings = self::get_settings();
		$ip       = self::get_client_ip();
		$raw_ph   = ( $order instanceof WC_Order ) ? (string) $order->get_billing_phone() : (string) $fallback_phone;
		$phone    = self::normalize_phone( $raw_ph );
		$last10   = self::phone_last_10( $phone );

		// 1. Phone Cooldown Transient.
		$phone_mins = max( 0, intval( $settings['phone_cooldown_mins'] ?? 1440 ) );
		if ( $phone_mins > 0 && strlen( $last10 ) >= 8 ) {
			set_transient( 'wcipc_cd_ph_' . md5( $last10 ), 1, $phone_mins * MINUTE_IN_SECONDS );
		}

		// 2. IP Cooldown Transient.
		$ip_mins = max( 0, intval( $settings['ip_cooldown_mins'] ?? 5 ) );
		if ( $ip_mins > 0 && '' !== $ip && '0.0.0.0' !== $ip ) {
			set_transient( 'wcipc_cd_ip_' . md5( $ip ), 1, $ip_mins * MINUTE_IN_SECONDS );
		}

		// 3. Rate-Limit Counters.
		if ( ! empty( $settings['rate_limit_enabled'] ) ) {
			$window_secs = max( 60, intval( $settings['rate_limit_window_mins'] ?? 30 ) * MINUTE_IN_SECONDS );

			if ( '' !== $ip && '0.0.0.0' !== $ip ) {
				$ip_key = 'wcipc_rl_ip_' . md5( $ip );
				set_transient( $ip_key, intval( get_transient( $ip_key ) ) + 1, $window_secs );
			}

			if ( '' !== $last10 ) {
				$ph_key = 'wcipc_rl_ph_' . md5( $last10 );
				set_transient( $ph_key, intval( get_transient( $ph_key ) ) + 1, $window_secs );
			}
		}

		// 4. Same-Product Duplicate Guard Transient.
		if ( ! empty( $settings['duplicate_guard_enabled'] ) && '' !== $last10 ) {
			$ids = array();
			if ( $order instanceof WC_Order ) {
				foreach ( $order->get_items() as $item ) {
					$ids[] = intval( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
				}
			}
			sort( $ids, SORT_NUMERIC );
			$sig = implode( ',', $ids );
			if ( '' !== $sig ) {
				$dup_window = max( 60, intval( $settings['duplicate_window_mins'] ?? 10 ) * MINUTE_IN_SECONDS );
				set_transient( 'wcipc_dup_' . md5( $last10 . '|' . $sig ), 1, $dup_window );
			}
		}
	}

	public function record_order_created_cookie( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->record_fingerprint_for_order( $order->get_id(), $order, $order->get_billing_phone() );
		}
	}

	public function record_order_fingerprint( $order_id, $posted_data, $order ) {
		$fallback_phone = is_array( $posted_data ) && ! empty( $posted_data['billing_phone'] ) ? $posted_data['billing_phone'] : '';
		$this->record_fingerprint_for_order( $order_id, $order, $fallback_phone );
	}

	public function record_store_api_order_fingerprint( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->record_fingerprint_for_order( $order->get_id(), $order, $order->get_billing_phone() );
		}
	}

	/**
	 * Render 1-Click "Block Phone" & "Block IP" actions directly inside the WooCommerce Order screen (HPOS + Legacy).
	 */
	public function render_order_quick_block_box( $order ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! ( $order instanceof WC_Order ) ) {
			return;
		}

		$settings   = self::get_settings();
		$raw_phone  = trim( (string) $order->get_billing_phone() );
		$norm_phone = self::normalize_phone( $raw_phone );
		$order_ip   = trim( (string) $order->get_customer_ip_address() );

		if ( '' === $norm_phone && '' === $order_ip ) {
			return;
		}

		$phone_blocked = '' !== $norm_phone && self::is_phone_blocked( $norm_phone, $settings['blocked_phones'] ?? '' );
		$ip_blocked    = '' !== $order_ip && self::is_ip_blocked( $order_ip, $settings['blocked_ips'] ?? '' );
		$redirect_back = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : admin_url( 'admin.php?page=wc-instant-checkout&view=protection' );
		?>
		<div style="margin-top:14px;padding:10px 12px;border:1px solid #fed7aa;background:#fff7ed;border-radius:8px;">
			<div style="font-size:11.5px;font-weight:700;color:#9a3412;margin-bottom:7px;text-transform:uppercase;letter-spacing:.03em;">
				<?php esc_html_e( 'FunnelCrafts Fraud Shield', 'funnelcrafts' ); ?>
			</div>
			<div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
				<?php if ( '' !== $norm_phone ) : ?>
					<?php if ( $phone_blocked ) : ?>
						<span style="display:inline-block;padding:4px 9px;border-radius:6px;background:#fee2e2;color:#b91c1c;font-size:12px;font-weight:600;">
							<?php
							/* translators: %s: normalized phone number */
							printf( esc_html__( 'Phone Blocked (%s)', 'funnelcrafts' ), esc_html( $norm_phone ) );
							?>
						</span>
					<?php else :
						$block_ph_url = wp_nonce_url(
							add_query_arg(
								array(
									'action'   => 'wcipc_quick_block_entity',
									'type'     => 'phone',
									'value'    => $norm_phone,
									'redirect' => $redirect_back,
								),
								admin_url( 'admin-post.php' )
							),
							'wcipc_quick_block_nonce'
						);
						/* translators: %s: normalized phone number */
						$confirm_ph_msg = sprintf( __( 'Block phone number %s from placing future orders?', 'funnelcrafts' ), $norm_phone );
						?>
						<a href="<?php echo esc_url( $block_ph_url ); ?>" class="button button-small" style="border-color:#dc2626;color:#dc2626;" onclick="return confirm('<?php echo esc_js( $confirm_ph_msg ); ?>');">
							<?php
							/* translators: %s: normalized phone number */
							printf( esc_html__( 'Block Phone (%s)', 'funnelcrafts' ), esc_html( $norm_phone ) );
							?>
						</a>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( '' !== $order_ip ) : ?>
					<?php if ( $ip_blocked ) : ?>
						<span style="display:inline-block;padding:4px 9px;border-radius:6px;background:#fee2e2;color:#b91c1c;font-size:12px;font-weight:600;">
							<?php
							/* translators: %s: IP address */
							printf( esc_html__( 'IP Blocked (%s)', 'funnelcrafts' ), esc_html( $order_ip ) );
							?>
						</span>
					<?php else :
						$block_ip_url = wp_nonce_url(
							add_query_arg(
								array(
									'action'   => 'wcipc_quick_block_entity',
									'type'     => 'ip',
									'value'    => $order_ip,
									'redirect' => $redirect_back,
								),
								admin_url( 'admin-post.php' )
							),
							'wcipc_quick_block_nonce'
						);
						/* translators: %s: IP address */
						$confirm_ip_msg = sprintf( __( 'Block IP address %s from placing future orders?', 'funnelcrafts' ), $order_ip );
						?>
						<a href="<?php echo esc_url( $block_ip_url ); ?>" class="button button-small" style="border-color:#b45309;color:#b45309;" onclick="return confirm('<?php echo esc_js( $confirm_ip_msg ); ?>');">
							<?php
							/* translators: %s: IP address */
							printf( esc_html__( 'Block IP (%s)', 'funnelcrafts' ), esc_html( $order_ip ) );
							?>
						</a>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle 1-Click Block Phone / Block IP from WooCommerce Order screen or Blocked Attempts Log.
	 */
	public function handle_quick_block_entity() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}
		check_admin_referer( 'wcipc_quick_block_nonce' );

		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$value = isset( $_GET['value'] ) ? sanitize_text_field( wp_unslash( $_GET['value'] ) ) : '';

		$settings = self::get_settings();
		if ( 'phone' === $type ) {
			$norm = self::normalize_phone( $value );
			if ( '' !== $norm && ! self::is_phone_blocked( $norm, $settings['blocked_phones'] ?? '' ) ) {
				$cur                        = trim( (string) ( $settings['blocked_phones'] ?? '' ) );
				$settings['blocked_phones'] = '' !== $cur ? ( $cur . "\n" . $norm ) : $norm;
				update_option( self::OPTION_KEY, $settings, false );
				self::reset_cache();
			}
		} elseif ( 'ip' === $type ) {
			$ip = trim( $value );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) && ! self::is_ip_blocked( $ip, $settings['blocked_ips'] ?? '' ) ) {
				$cur                     = trim( (string) ( $settings['blocked_ips'] ?? '' ) );
				$settings['blocked_ips'] = '' !== $cur ? ( $cur . "\n" . $ip ) : $ip;
				update_option( self::OPTION_KEY, $settings, false );
				self::reset_cache();
			}
		}

		$redirect = isset( $_GET['redirect'] ) ? esc_url_raw( wp_unslash( $_GET['redirect'] ) ) : '';
		if ( '' === $redirect ) {
			$redirect = admin_url( 'admin.php?page=wc-instant-checkout&view=protection&prot_updated=1' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Clear recent blocked attempts log.
	 */
	public function handle_clear_log() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}
		check_admin_referer( 'wcipc_clear_prot_log_nonce' );
		delete_option( self::LOG_OPTION );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-instant-checkout&view=protection&prot_log_cleared=1' ) );
		exit;
	}

	/**
	 * Save Protection & General Settings from FunnelCrafts dashboard.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_save_protection_nonce' );

		$posted = wp_unslash( $_POST );
		$defs   = self::get_default_settings();

		$clean = array(
			'scope'                   => ( isset( $posted['wcipc_prot_scope'] ) && in_array( $posted['wcipc_prot_scope'], array( 'funnelcrafts_only', 'WocomPilot_only' ), true ) ) ? 'WocomPilot_only' : 'all_checkouts',
			'bypass_admins'           => ! empty( $posted['wcipc_prot_bypass_admins'] ),
			'cookie_cooldown_mins'    => max( 0, min( 43200, intval( $posted['wcipc_prot_cookie_mins'] ?? 1440 ) ) ),
			'phone_cooldown_mins'     => max( 0, min( 43200, intval( $posted['wcipc_prot_phone_mins'] ?? 1440 ) ) ),
			'ip_cooldown_mins'        => max( 0, min( 1440, intval( $posted['wcipc_prot_ip_mins'] ?? 5 ) ) ),
			'reject_junk_phones'      => ! empty( $posted['wcipc_prot_reject_junk'] ),
			'validate_bd_phone'       => ! empty( $posted['wcipc_prot_validate_bd'] ),
			'honeypot_enabled'        => ! empty( $posted['wcipc_prot_honeypot'] ),
			'min_submit_seconds'      => max( 0, min( 30, intval( $posted['wcipc_prot_min_secs'] ?? 3 ) ) ),
			'rate_limit_enabled'      => ! empty( $posted['wcipc_prot_rate_limit'] ),
			'rate_limit_max_orders'   => max( 1, min( 50, intval( $posted['wcipc_prot_max_orders'] ?? 3 ) ) ),
			'rate_limit_window_mins'  => max( 1, min( 1440, intval( $posted['wcipc_prot_window_mins'] ?? 30 ) ) ),
			'duplicate_guard_enabled' => ! empty( $posted['wcipc_prot_dup_guard'] ),
			'duplicate_window_mins'   => max( 1, min( 1440, intval( $posted['wcipc_prot_dup_mins'] ?? 10 ) ) ),
			'blocked_phones'          => isset( $posted['wcipc_prot_blocked_phones'] ) ? sanitize_textarea_field( $posted['wcipc_prot_blocked_phones'] ) : '',
			'blocked_ips'             => isset( $posted['wcipc_prot_blocked_ips'] ) ? sanitize_textarea_field( $posted['wcipc_prot_blocked_ips'] ) : '',
			'msg_blocked'             => isset( $posted['wcipc_prot_msg_blocked'] ) ? sanitize_text_field( $posted['wcipc_prot_msg_blocked'] ) : $defs['msg_blocked'],
			'msg_cookie'              => isset( $posted['wcipc_prot_msg_cookie'] ) ? sanitize_text_field( $posted['wcipc_prot_msg_cookie'] ) : $defs['msg_cookie'],
			'msg_ip'                  => isset( $posted['wcipc_prot_msg_ip'] ) ? sanitize_text_field( $posted['wcipc_prot_msg_ip'] ) : $defs['msg_ip'],
			'msg_phone'               => isset( $posted['wcipc_prot_msg_phone'] ) ? sanitize_text_field( $posted['wcipc_prot_msg_phone'] ) : $defs['msg_phone'],
			'msg_invalid_phone'       => isset( $posted['wcipc_prot_msg_invalid_phone'] ) ? sanitize_text_field( $posted['wcipc_prot_msg_invalid_phone'] ) : $defs['msg_invalid_phone'],
			'pixel_enabled'           => ! empty( $posted['wcipc_prot_pixel_enabled'] ),
			'delete_on_uninstall'     => ! empty( $posted['wcipc_prot_delete_uninstall'] ),
		);

		update_option( self::OPTION_KEY, $clean, false );
		self::reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'wc-instant-checkout',
					'view'         => 'protection',
					'prot_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

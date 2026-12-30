<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Pixel {

	const GLOBAL_OPTION_KEY = 'wcipc_global_pixel_settings';
	const TTCLID_COOKIE     = '_wcipc_ttclid';
	const TT_SOURCE_COOKIE  = '_wcipc_tt_source';
	const TT_REF_COOKIE     = '_wcipc_tt_ref';
	const TT_ENTRY_COOKIE   = '_wcipc_tt_entry';

	private static $global_settings_cache = null;

	/**
	 * @var WCIPC_License
	 */
	private $license;

	/**
	 * Cached verified WC_Order for the current custom/built-in Thank You request.
	 *
	 * @var WC_Order|null
	 */
	private static $thankyou_order = null;

	/**
	 * Whether the current request is a custom FunnelCrafts Thank You page (?wcipc_order=&key=).
	 *
	 * @var bool
	 */
	private static $is_custom_thankyou = false;

	/**
	 * Deferred Purchase order IDs queued during `?wc-ajax=checkout` to avoid blocking order placement.
	 *
	 * @var array<int,bool>
	 */
	private static $deferred_purchase_orders = array();

	/**
	 * Whether the post-response shutdown dispatcher has been registered on this request.
	 *
	 * @var bool
	 */
	private static $shutdown_registered = false;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// 0. Global Pixel Setup (Meta + TikTok) save & 1-click live CAPI/EAPI test handlers.
		add_action( 'admin_post_wcipc_save_global_pixel', array( $this, 'handle_save_global_settings' ) );
		add_action( 'wp_ajax_wcipc_test_pixel_capi', array( $this, 'ajax_test_pixel_capi' ) );

		// 1. Capture TikTok Click ID (`ttclid`) & TikTok.com attribution cookies and attach to orders.
		add_action( 'wp', array( $this, 'capture_attribution_cookies' ), 1 );
		add_action( 'wp_head', array( $this, 'output_tiktok_attribution_head_script' ), 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_attribution_meta_to_order' ), 25, 2 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'ensure_tiktok_order_attribution_on_created_order' ), 999, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'ensure_tiktok_order_attribution_on_created_order' ), 999, 1 );

		// 2. Resolve verified custom Thank You order as early as possible (wp priority 1, BEFORE PYS / GTM4WP / wp_head).
		add_action( 'wp', array( $this, 'bootstrap_custom_thankyou_context' ), 1 );

		// 3. Make WooCommerce, PixelYourSite, Facebook for WooCommerce, and GTM4WP recognize custom Thank You pages.
		add_filter( 'woocommerce_is_order_received_page', array( $this, 'filter_is_order_received_page' ), 999 );
		add_filter( 'woocommerce_is_checkout', array( $this, 'filter_is_checkout_on_thankyou' ), 999 );
		add_filter( 'pys_woo_checkout_order_id', array( $this, 'filter_pys_order_id' ), 999 );
		add_filter( 'pys_is_order_received_page', array( $this, 'filter_is_order_received_page' ), 999 );

		// 4. Ensure woocommerce_thankyou hooks run strictly ONCE even on Elementor pages without [wcipc_thankyou].
		add_action( 'wp_footer', array( $this, 'ensure_thankyou_hooks_before_footer_pixels' ), 5 );

		// 5. Enqueue lightweight Meta + TikTok Standard Events script & localized payload.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_pixel_script' ), 10 );
		add_action( 'wp_footer', array( $this, 'output_pixel_runtime' ), 15 );

		// 6. Server-Side Meta CAPI (Graph API v27.0) + TikTok Events API (v1.3) — Purchase STRICTLY on confirmed orders!
		add_action( 'woocommerce_thankyou', array( $this, 'dispatch_purchase_server_events_on_confirmed_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'dispatch_purchase_server_events_on_confirmed_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'dispatch_purchase_server_events_on_confirmed_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'dispatch_purchase_server_events_on_confirmed_order' ), 20, 1 );

		// Pre-purchase server-side event relays (Meta CAPI + TikTok Events API).
		add_action( 'wp_ajax_wcipc_send_capi', array( $this, 'ajax_send_capi_event' ) );
		add_action( 'wp_ajax_nopriv_wcipc_send_capi', array( $this, 'ajax_send_capi_event' ) );
		add_action( 'wp_ajax_wcipc_send_tt_eapi', array( $this, 'ajax_send_tiktok_event' ) );
		add_action( 'wp_ajax_nopriv_wcipc_send_tt_eapi', array( $this, 'ajax_send_tiktok_event' ) );
	}

	/**
	 * Set a first-party cookie with SameSite=Lax (PHP 7.3+ compatible) and mirror it into $_COOKIE.
	 */
	private function set_first_party_cookie( $name, $value, $days = 30 ) {
		$value = (string) $value;
		if ( '' === $name || '' === $value || headers_sent() ) {
			return;
		}
		$expiry = time() + ( max( 1, intval( $days ) ) * DAY_IN_SECONDS );
		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		if ( PHP_VERSION_ID >= 70300 ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => $expiry,
					'path'     => $path,
					'domain'   => $domain,
					'secure'   => is_ssl(),
					'httponly' => false,
					'samesite' => 'Lax',
				)
			);
		} else {
			setcookie( $name, $value, $expiry, $path, $domain, is_ssl(), false );
		}
		$_COOKIE[ $name ] = $value;
	}

	/**
	 * Check whether a URL host belongs to TikTok.
	 */
	public static function is_tiktok_referrer( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		return (bool) preg_match( '/(?:^|\.)(tiktok\.com|tiktokv\.com)$/', $host );
	}

	/**
	 * Check whether a UTM source or attribution source identifies TikTok traffic.
	 */
	public static function is_tiktok_utm_source( $source ) {
		$src = strtolower( trim( (string) $source ) );
		if ( '' === $src ) {
			return false;
		}
		if ( in_array( $src, array( 'tiktok', 'tiktok.com', 'www.tiktok.com', 'm.tiktok.com', 'vm.tiktok.com', 'vt.tiktok.com', 'ads.tiktok.com', 'tiktok_ads', 'tiktokads', 'tiktok-ads', 'tt_ads', 'ttads', 'tt-ads', 'tt_paid', 'bytedance' ), true ) ) {
			return true;
		}
		return (bool) preg_match( '/(^|[._\-\s])tiktok([._\-\s]|$)/', $src );
	}

	/**
	 * Check whether a User-Agent string belongs to TikTok's in-app WebView browser.
	 */
	public static function is_tiktok_user_agent( $ua ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return false;
		}
		return (bool) preg_match( '/(musical_ly|bytedancewebview|bytedance|tiktok|aweme|\btrill\b|bytelocale)/i', $ua );
	}

	/**
	 * Check whether any saved Offer Funnel has a dedicated TikTok Pixel configured and enabled.
	 */
	private static function any_funnel_has_tiktok_pixel() {
		if ( ! class_exists( 'WCIPC_Offers' ) ) {
			return false;
		}
		$offers = WCIPC_Offers::get_all();
		if ( ! is_array( $offers ) ) {
			return false;
		}
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) || empty( $offer['tiktok_enabled'] ) ) {
				continue;
			}
			$pid = preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) ( $offer['tiktok_pixel_id'] ?? '' ) ) );
			if ( '' !== $pid ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether TikTok attribution tracking should run on this site (Global or any Funnel TikTok Pixel active).
	 */
	private static function is_any_tiktok_tracking_active() {
		if ( class_exists( 'WCIPC_Protection' ) ) {
			$prot = WCIPC_Protection::get_settings();
			if ( empty( $prot['pixel_enabled'] ) ) {
				return false;
			}
		}
		return ( null !== self::get_active_global_tiktok_pixel() || self::any_funnel_has_tiktok_pixel() );
	}

	/**
	 * Check whether a landing URL contains TikTok click ID or TikTok UTM source query parameters.
	 */
	private static function url_has_tiktok_signal( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return false;
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		$qargs = array();
		parse_str( $query, $qargs );
		if ( ! empty( $qargs['ttclid'] ) ) {
			return true;
		}
		if ( ! empty( $qargs['utm_source'] ) && self::is_tiktok_utm_source( $qargs['utm_source'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Extract `ttclid` from a URL query string if present.
	 */
	private static function extract_ttclid_from_url( $url ) {
		$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return '';
		}
		$qargs = array();
		parse_str( $query, $qargs );
		if ( empty( $qargs['ttclid'] ) || ! is_string( $qargs['ttclid'] ) ) {
			return '';
		}
		return sanitize_text_field( substr( trim( $qargs['ttclid'] ), 0, 255 ) );
	}

	/**
	 * Build the current frontend request URL safely.
	 */
	private static function get_current_request_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return esc_url_raw( home_url( $uri ) );
	}

	/**
	 * Capture `ttclid`, TikTok referrer, TikTok UTM source, and TikTok in-app browser signals
	 * into 30-day first-party cookies for both Global and Funnel-based setups.
	 */
	public function capture_attribution_cookies() {
		if ( is_admin() || wp_doing_ajax() || headers_sent() ) {
			return;
		}

		$ttclid      = '';
		$has_signal  = false;
		$tt_referrer = '';

		if ( ! empty( $_GET['ttclid'] ) ) {
			$ttclid = sanitize_text_field( substr( trim( (string) wp_unslash( $_GET['ttclid'] ) ), 0, 255 ) );
			if ( '' !== $ttclid ) {
				$this->set_first_party_cookie( self::TTCLID_COOKIE, $ttclid, 30 );
				$has_signal = true;
			}
		}

		$utm_source = isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '';
		if ( '' !== $utm_source && self::is_tiktok_utm_source( $utm_source ) ) {
			$has_signal = true;
		}

		$raw_ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		if ( '' !== $raw_ref && self::is_tiktok_referrer( $raw_ref ) ) {
			$tt_referrer = $raw_ref;
			$has_signal  = true;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( ! $has_signal && self::is_tiktok_user_agent( $ua ) ) {
			$has_signal = true;
		}

		if ( ! $has_signal && ! empty( $_COOKIE['ttclid'] ) ) {
			$has_signal = true;
		}

		if ( $has_signal ) {
			$this->set_first_party_cookie( self::TT_SOURCE_COOKIE, 'tiktok.com', 30 );
			if ( '' !== $tt_referrer ) {
				$this->set_first_party_cookie( self::TT_REF_COOKIE, substr( $tt_referrer, 0, 500 ), 30 );
			} elseif ( empty( $_COOKIE[ self::TT_REF_COOKIE ] ) ) {
				$this->set_first_party_cookie( self::TT_REF_COOKIE, 'https://www.tiktok.com/', 30 );
			}
			if ( ! empty( $_GET['ttclid'] ) || '' !== $utm_source || '' !== $tt_referrer || empty( $_COOKIE[ self::TT_ENTRY_COOKIE ] ) ) {
				$this->set_first_party_cookie( self::TT_ENTRY_COOKIE, substr( self::get_current_request_url(), 0, 500 ), 30 );
			}
		}
	}

	/**
	 * Lightweight early `<head>` attribution helper so full-page caches (LiteSpeed, WP Rocket, Cloudflare)
	 * never drop `?ttclid=...`, TikTok referrer, or TikTok in-app browser attribution before checkout.
	 */
	public function output_tiktok_attribution_head_script() {
		if ( is_admin() || wp_doing_ajax() || isset( $_GET['elementor-preview'] ) ) {
			return;
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->preview ) && method_exists( \Elementor\Plugin::$instance->preview, 'is_preview_mode' ) && \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
			return;
		}
		if ( ! self::is_any_tiktok_tracking_active() ) {
			return;
		}
		?>
<script id="wcipc-tt-attr-head">(function(){try{var p=new URLSearchParams(window.location.search||''),ref=document.referrer||'',ua=navigator.userAgent||'',ttclid=p.get('ttclid')||'',utm=(p.get('utm_source')||'').toLowerCase(),sec=window.location.protocol==='https:'?';Secure':'',exp=new Date(Date.now()+2592000000).toUTCString();function setC(n,v){if(!v)return;document.cookie=n+'='+encodeURIComponent(String(v).slice(0,500))+';expires='+exp+';path=/;SameSite=Lax'+sec;}function getC(n){var m=document.cookie.match(new RegExp('(?:^|; )'+n.replace(/([.$?*|{}()[\]\\/+^])/g,'\\$1')+'=([^;]*)'));return m?decodeURIComponent(m[1]):'';}function getSbPart(sb,k){var m=sb.match(new RegExp('(?:^|\\|\\|\\|)'+k+'=([^|]*)'));return m&&m[1]?m[1]:'';}var isTtRef=/^https?:\/\/([^\/]+\.)?(tiktok\.com|tiktokv\.com)(\/|$)/i.test(ref),isTtUtm=!!utm&&/(^|[._\-\s])tiktok([._\-\s]|$)|^(tt_ads|ttads|tt-ads|tt_paid|bytedance)$/.test(utm),isTtUa=/(musical_ly|bytedancewebview|bytedance|tiktok|aweme|\btrill\b|bytelocale)/i.test(ua),hit=!!(ttclid||isTtRef||isTtUtm||isTtUa||getC('ttclid'));if(ttclid)setC('_wcipc_ttclid',ttclid);if(hit){setC('_wcipc_tt_source','tiktok.com');var rUrl=isTtRef?ref:(getC('_wcipc_tt_ref')||'https://www.tiktok.com/');setC('_wcipc_tt_ref',rUrl);if(ttclid||isTtRef||isTtUtm||!getC('_wcipc_tt_entry'))setC('_wcipc_tt_entry',window.location.href);var curSb=getC('sbjs_current'),curIsDirect=!curSb||/typ=typein/.test(curSb)||/src=\(direct\)/.test(curSb)||/src=\(none\)/.test(curSb),curIsTt=/src=[^|]*tiktok/i.test(curSb);if(ttclid||isTtRef||isTtUtm||curIsDirect||curIsTt){var cmp=p.get('utm_campaign')||getSbPart(curSb,'cmp')||'(none)',cnt=p.get('utm_content')||getSbPart(curSb,'cnt')||'(none)',trm=p.get('utm_term')||getSbPart(curSb,'trm')||'(none)',uid=p.get('utm_id')||getSbPart(curSb,'id')||'(none)',sbVal='typ=referral|||src=tiktok.com|||mdm=referral|||cmp='+cmp+'|||cnt='+cnt+'|||trm='+trm+'|||id='+uid+'|||plt=(none)|||fmt=(none)|||tct=(none)';setC('sbjs_current',sbVal);var fd=new Date().toISOString().slice(0,19).replace('T',' ');setC('sbjs_current_add','fd='+fd+'|||ep='+window.location.href+'|||rf='+rUrl);if(!getC('sbjs_first'))setC('sbjs_first',sbVal);}}}catch(e){}})();</script>
		<?php
	}

	/**
	 * Detect TikTok attribution signals for an order across meta, cookies, POST fields, URLs, referrer & UA.
	 */
	private function detect_tiktok_order_attribution( WC_Order $order ) {
		$ttclid = '';
		$candidates_ttclid = array(
			(string) $order->get_meta( '_wcipc_ttclid', true ),
			isset( $_POST['wcipc_ttclid'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_ttclid'] ) ) : '',
			isset( $_COOKIE[ self::TTCLID_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::TTCLID_COOKIE ] ) ) : '',
			isset( $_COOKIE['ttclid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['ttclid'] ) ) : '',
			isset( $_GET['ttclid'] ) ? sanitize_text_field( wp_unslash( $_GET['ttclid'] ) ) : '',
		);
		foreach ( $candidates_ttclid as $c ) {
			$c = substr( trim( $c ), 0, 255 );
			if ( '' !== $c ) {
				$ttclid = $c;
				break;
			}
		}

		$cur_ref   = (string) $order->get_meta( '_wc_order_attribution_referrer', true );
		$cur_utm   = (string) $order->get_meta( '_wc_order_attribution_utm_source', true );
		$cur_entry = (string) $order->get_meta( '_wc_order_attribution_session_entry', true );
		$cur_ua    = (string) $order->get_meta( '_wc_order_attribution_user_agent', true );

		$post_ref   = isset( $_POST['wc_order_attribution_referrer'] ) ? esc_url_raw( wp_unslash( $_POST['wc_order_attribution_referrer'] ) ) : '';
		$post_utm   = isset( $_POST['wc_order_attribution_utm_source'] ) ? sanitize_text_field( wp_unslash( $_POST['wc_order_attribution_utm_source'] ) ) : '';
		$post_entry = isset( $_POST['wc_order_attribution_session_entry'] ) ? esc_url_raw( wp_unslash( $_POST['wc_order_attribution_session_entry'] ) ) : '';

		if ( '' === $ttclid ) {
			$ttclid = self::extract_ttclid_from_url( $cur_entry );
		}
		if ( '' === $ttclid ) {
			$ttclid = self::extract_ttclid_from_url( $post_entry );
		}

		$cookie_src   = isset( $_COOKIE[ self::TT_SOURCE_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::TT_SOURCE_COOKIE ] ) ) : '';
		$post_tt_src  = isset( $_POST['wcipc_tt_source'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_tt_source'] ) ) : '';
		$cookie_ref   = isset( $_COOKIE[ self::TT_REF_COOKIE ] ) ? esc_url_raw( wp_unslash( $_COOKIE[ self::TT_REF_COOKIE ] ) ) : '';
		$post_tt_ref  = isset( $_POST['wcipc_tt_ref'] ) ? esc_url_raw( wp_unslash( $_POST['wcipc_tt_ref'] ) ) : '';
		$cookie_entry = isset( $_COOKIE[ self::TT_ENTRY_COOKIE ] ) ? esc_url_raw( wp_unslash( $_COOKIE[ self::TT_ENTRY_COOKIE ] ) ) : '';
		$post_tt_ent  = isset( $_POST['wcipc_tt_entry'] ) ? esc_url_raw( wp_unslash( $_POST['wcipc_tt_entry'] ) ) : '';
		$http_ref     = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$http_ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$get_utm      = isset( $_GET['utm_source'] ) ? sanitize_text_field( wp_unslash( $_GET['utm_source'] ) ) : '';

		$is_tiktok = (
			'' !== $ttclid ||
			self::is_tiktok_utm_source( $cookie_src ) ||
			self::is_tiktok_utm_source( $post_tt_src ) ||
			self::is_tiktok_utm_source( $cur_utm ) ||
			self::is_tiktok_utm_source( $post_utm ) ||
			self::is_tiktok_utm_source( $get_utm ) ||
			self::is_tiktok_referrer( $cur_ref ) ||
			self::is_tiktok_referrer( $post_ref ) ||
			self::is_tiktok_referrer( $cookie_ref ) ||
			self::is_tiktok_referrer( $post_tt_ref ) ||
			self::is_tiktok_referrer( $http_ref ) ||
			self::url_has_tiktok_signal( $cur_entry ) ||
			self::url_has_tiktok_signal( $post_entry ) ||
			self::url_has_tiktok_signal( $cookie_entry ) ||
			self::url_has_tiktok_signal( $post_tt_ent ) ||
			self::is_tiktok_user_agent( $cur_ua ) ||
			self::is_tiktok_user_agent( $http_ua )
		);

		$referrer = 'https://www.tiktok.com/';
		foreach ( array( $cur_ref, $post_ref, $post_tt_ref, $cookie_ref, $http_ref ) as $r ) {
			if ( self::is_tiktok_referrer( $r ) ) {
				$referrer = $r;
				break;
			}
		}

		$entry = '';
		foreach ( array( $cur_entry, $post_entry, $post_tt_ent, $cookie_entry ) as $e ) {
			if ( '' !== $e ) {
				$entry = $e;
				break;
			}
		}

		return array(
			'is_tiktok' => $is_tiktok,
			'ttclid'    => $ttclid,
			'referrer'  => $referrer,
			'entry'     => $entry,
		);
	}

	/**
	 * Ensure WooCommerce Order Origin displays `Referral: Tiktok.com` for orders originating from TikTok Ads
	 * instead of falling back to `Direct` when TikTok's in-app browser or redirects strip `document.referrer`.
	 */
	private function apply_tiktok_order_attribution( WC_Order $order, $save = false ) {
		$info = $this->detect_tiktok_order_attribution( $order );
		if ( ! $info['is_tiktok'] ) {
			return false;
		}

		$dirty = false;

		if ( '' !== $info['ttclid'] && '' === (string) $order->get_meta( '_wcipc_ttclid', true ) ) {
			$order->update_meta_data( '_wcipc_ttclid', $info['ttclid'] );
			$dirty = true;
		}

		$cur_type = strtolower( trim( (string) $order->get_meta( '_wc_order_attribution_source_type', true ) ) );
		$cur_utm  = strtolower( trim( (string) $order->get_meta( '_wc_order_attribution_utm_source', true ) ) );
		$cur_ref  = (string) $order->get_meta( '_wc_order_attribution_referrer', true );

		$is_missing_or_direct = (
			in_array( $cur_type, array( '', 'typein', 'direct', '(direct)', '(none)' ), true ) ||
			in_array( $cur_utm, array( '', 'direct', '(direct)', '(none)' ), true )
		);
		$is_already_tiktok = (
			self::is_tiktok_utm_source( $cur_utm ) ||
			self::is_tiktok_referrer( $cur_ref )
		);

		if ( $is_missing_or_direct || $is_already_tiktok ) {
			if ( 'referral' !== $cur_type ) {
				$order->update_meta_data( '_wc_order_attribution_source_type', 'referral' );
				$dirty = true;
			}
			if ( 'tiktok.com' !== $cur_utm ) {
				$order->update_meta_data( '_wc_order_attribution_utm_source', 'tiktok.com' );
				$dirty = true;
			}
			$cur_mdm = strtolower( trim( (string) $order->get_meta( '_wc_order_attribution_utm_medium', true ) ) );
			if ( in_array( $cur_mdm, array( '', '(none)', 'none' ), true ) ) {
				$order->update_meta_data( '_wc_order_attribution_utm_medium', 'referral' );
				$dirty = true;
			}
			if ( '' === $cur_ref || ! self::is_tiktok_referrer( $cur_ref ) ) {
				$order->update_meta_data( '_wc_order_attribution_referrer', $info['referrer'] );
				$dirty = true;
			}
			if ( '' === (string) $order->get_meta( '_wc_order_attribution_session_entry', true ) && '' !== $info['entry'] ) {
				$order->update_meta_data( '_wc_order_attribution_session_entry', $info['entry'] );
				$dirty = true;
			}
			if ( 'tiktok.com' !== (string) $order->get_meta( '_wcipc_tt_source', true ) ) {
				$order->update_meta_data( '_wcipc_tt_source', 'tiktok.com' );
				$dirty = true;
			}
		}

		if ( $save && $dirty ) {
			$order->save_meta_data();
		}

		return $dirty;
	}

	/**
	 * Late hook (priority 999) running AFTER WooCommerce's OrderAttributionController so TikTok Ads
	 * orders are never overwritten back to `Direct`.
	 */
	public function ensure_tiktok_order_attribution_on_created_order( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( intval( $order ) );
		}
		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}
		$this->apply_tiktok_order_attribution( $order, true );
	}

	/**
	 * Save first-party Meta (`_fbp`, `_fbc`) and TikTok (`_ttp`, `ttclid`, `tiktok.com` origin) attribution onto the order at checkout.
	 */
	public function attach_attribution_meta_to_order( $order, $data = array() ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}
		$ttclid = '';
		if ( ! empty( $_POST['wcipc_ttclid'] ) ) {
			$ttclid = sanitize_text_field( substr( trim( (string) wp_unslash( $_POST['wcipc_ttclid'] ) ), 0, 255 ) );
		} elseif ( ! empty( $_COOKIE[ self::TTCLID_COOKIE ] ) ) {
			$ttclid = sanitize_text_field( wp_unslash( $_COOKIE[ self::TTCLID_COOKIE ] ) );
		} elseif ( ! empty( $_COOKIE['ttclid'] ) ) {
			$ttclid = sanitize_text_field( wp_unslash( $_COOKIE['ttclid'] ) );
		}
		if ( '' !== $ttclid ) {
			$order->update_meta_data( '_wcipc_ttclid', $ttclid );
		}
		$ttp = '';
		if ( ! empty( $_COOKIE['_ttp'] ) ) {
			$ttp = sanitize_text_field( wp_unslash( $_COOKIE['_ttp'] ) );
		} elseif ( ! empty( $_POST['wcipc_ttp'] ) ) {
			$ttp = sanitize_text_field( wp_unslash( $_POST['wcipc_ttp'] ) );
		}
		if ( '' !== $ttp ) {
			$order->update_meta_data( '_wcipc_ttp', $ttp );
		}
		if ( ! empty( $_COOKIE['_fbp'] ) ) {
			$order->update_meta_data( '_wcipc_fbp', sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) );
		}
		if ( ! empty( $_COOKIE['_fbc'] ) ) {
			$order->update_meta_data( '_wcipc_fbc', sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) );
		}
		$this->apply_tiktok_order_attribution( $order, false );
	}

	/**
	 * Strict verified-purchase check: only real confirmed orders with line items and confirmed status
	 * (`processing`, `on-hold`, `completed`) are ever allowed to trigger a Meta or TikTok Purchase event.
	 */
	public static function is_confirmed_purchase_order( $order ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return false;
		}
		if ( intval( $order->get_id() ) <= 0 ) {
			return false;
		}
		$items = $order->get_items();
		if ( empty( $items ) ) {
			return false;
		}
		$allowed_statuses = apply_filters(
			'wcipc_pixel_purchase_statuses',
			array( 'processing', 'completed', 'on-hold' )
		);
		if ( ! $order->has_status( $allowed_statuses ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Default Global Pixel Setup (Meta Pro + TikTok Pro) settings.
	 */
	public static function get_default_global_settings() {
		$all_events = array(
			'PageView'         => true,
			'ViewContent'      => true,
			'AddToCart'        => true,
			'InitiateCheckout' => true,
			'AddPaymentInfo'   => true,
			'Purchase'         => true,
		);
		return array(
			// Global Meta Pixel + Conversions API (Graph API v27.0).
			'enabled'                    => false,
			'pixel_id'                   => '',
			'capi_enabled'               => false,
			'capi_token'                 => '',
			'test_code'                  => '',
			'track_all_pages'            => true,
			'meta_adv_matching'          => true,
			'content_id_type'            => 'product_id', // 'product_id' | 'sku'
			'meta_events'                => $all_events,
			// Global TikTok Pixel + Events API (v1.3).
			'tt_enabled'                 => false,
			'tt_pixel_id'                => '',
			'tt_eapi_enabled'            => false,
			'tt_eapi_token'              => '',
			'tt_test_code'               => '',
			'tt_track_all_pages'         => true,
			'tt_adv_matching'            => true,
			'tt_legacy_complete_payment' => false,
			'tt_events'                  => $all_events,
		);
	}

	/**
	 * Retrieve saved Global Pixel Setup settings (memoized per request).
	 */
	public static function get_global_settings() {
		if ( null !== self::$global_settings_cache ) {
			return self::$global_settings_cache;
		}
		$defs  = self::get_default_global_settings();
		$saved = get_option( self::GLOBAL_OPTION_KEY, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = wp_parse_args( $saved, $defs );

		$out['meta_events'] = wp_parse_args( is_array( $out['meta_events'] ?? null ) ? $out['meta_events'] : array(), $defs['meta_events'] );
		$out['tt_events']   = wp_parse_args( is_array( $out['tt_events'] ?? null ) ? $out['tt_events'] : array(), $defs['tt_events'] );

		self::$global_settings_cache = $out;
		return self::$global_settings_cache;
	}

	public static function reset_global_cache() {
		self::$global_settings_cache = null;
	}

	/**
	 * Save Global Pixel Setup (Meta + TikTok) settings from FunnelCrafts → Pixel Setup dashboard.
	 */
	public function handle_save_global_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}
		check_admin_referer( 'wcipc_save_global_pixel_nonce' );

		if ( ! $this->license->is_active() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted     = wp_unslash( $_POST );
		$event_keys = array( 'PageView', 'ViewContent', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'Purchase' );

		$meta_events = array();
		$tt_events   = array();
		$raw_me      = isset( $posted['wcipc_gp_meta_events'] ) && is_array( $posted['wcipc_gp_meta_events'] ) ? $posted['wcipc_gp_meta_events'] : array();
		$raw_te      = isset( $posted['wcipc_gp_tt_events'] ) && is_array( $posted['wcipc_gp_tt_events'] ) ? $posted['wcipc_gp_tt_events'] : array();

		foreach ( $event_keys as $ek ) {
			$meta_events[ $ek ] = ! empty( $raw_me[ $ek ] );
			$tt_events[ $ek ]   = ! empty( $raw_te[ $ek ] );
		}

		$clean = array(
			'enabled'                    => ! empty( $posted['wcipc_gp_enabled'] ),
			'pixel_id'                   => isset( $posted['wcipc_gp_pixel_id'] ) ? preg_replace( '/\D+/', '', (string) $posted['wcipc_gp_pixel_id'] ) : '',
			'capi_enabled'               => ! empty( $posted['wcipc_gp_capi_enabled'] ),
			'capi_token'                 => isset( $posted['wcipc_gp_capi_token'] ) ? sanitize_textarea_field( trim( (string) $posted['wcipc_gp_capi_token'] ) ) : '',
			'test_code'                  => isset( $posted['wcipc_gp_test_code'] ) ? sanitize_text_field( trim( (string) $posted['wcipc_gp_test_code'] ) ) : '',
			'track_all_pages'            => ! empty( $posted['wcipc_gp_track_all_pages'] ),
			'meta_adv_matching'          => ! empty( $posted['wcipc_gp_meta_adv_matching'] ),
			'content_id_type'            => ( isset( $posted['wcipc_gp_content_id_type'] ) && 'sku' === $posted['wcipc_gp_content_id_type'] ) ? 'sku' : 'product_id',
			'meta_events'                => $meta_events,
			'tt_enabled'                 => ! empty( $posted['wcipc_gp_tt_enabled'] ),
			'tt_pixel_id'                => isset( $posted['wcipc_gp_tt_pixel_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) $posted['wcipc_gp_tt_pixel_id'] ) ) : '',
			'tt_eapi_enabled'            => ! empty( $posted['wcipc_gp_tt_eapi_enabled'] ),
			'tt_eapi_token'              => isset( $posted['wcipc_gp_tt_eapi_token'] ) ? sanitize_textarea_field( trim( (string) $posted['wcipc_gp_tt_eapi_token'] ) ) : '',
			'tt_test_code'               => isset( $posted['wcipc_gp_tt_test_code'] ) ? sanitize_text_field( trim( (string) $posted['wcipc_gp_tt_test_code'] ) ) : '',
			'tt_track_all_pages'         => ! empty( $posted['wcipc_gp_tt_track_all_pages'] ),
			'tt_adv_matching'            => ! empty( $posted['wcipc_gp_tt_adv_matching'] ),
			'tt_legacy_complete_payment' => ! empty( $posted['wcipc_gp_tt_legacy_cp'] ),
			'tt_events'                  => $tt_events,
		);

		update_option( self::GLOBAL_OPTION_KEY, $clean, false );
		self::reset_global_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'wc-instant-checkout',
					'view'       => 'meta_pixel',
					'gp_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * 1-Click Live Server-Side Test Event Handler for Meta CAPI v27.0 and TikTok Events API v1.3.
	 */
	public function ajax_test_pixel_capi() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->license->is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_test_pixel_nonce', 'nonce' );

		$platform  = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$pixel_id  = isset( $_POST['pixel_id'] ) ? sanitize_text_field( wp_unslash( $_POST['pixel_id'] ) ) : '';
		$token     = isset( $_POST['token'] ) ? sanitize_textarea_field( trim( (string) wp_unslash( $_POST['token'] ) ) ) : '';
		$test_code = isset( $_POST['test_code'] ) ? sanitize_text_field( trim( (string) wp_unslash( $_POST['test_code'] ) ) ) : '';

		if ( '' === $pixel_id || '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Please enter both Pixel ID and Access Token before sending a test event.', 'funnelcrafts' ) ), 400 );
		}

		$event_id = 'wcipc_test_' . time();

		if ( 'meta' === $platform ) {
			$pid = preg_replace( '/\D+/', '', $pixel_id );
			if ( '' === $pid ) {
				wp_send_json_error( array( 'message' => __( 'Meta Pixel ID must be numeric.', 'funnelcrafts' ) ), 400 );
			}
			$cfg = array(
				'pixel_id'     => $pid,
				'capi_enabled' => true,
				'capi_token'   => $token,
				'test_code'    => $test_code,
			);
			$res = $this->send_capi_event( $cfg, 'PageView', $event_id, array(), array( 'source_url' => home_url( '/' ) ), true );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ), 500 );
			}
			$code = wp_remote_retrieve_response_code( $res );
			$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( $code >= 200 && $code < 300 && is_array( $body ) && ! empty( $body['events_received'] ) ) {
				wp_send_json_success(
					array(
						'message' => sprintf(
							/* translators: 1: number of events received, 2: event ID */
							__( 'Meta CAPI v27.0 Connected! events_received: %1$d (Event ID: %2$s)', 'funnelcrafts' ),
							intval( $body['events_received'] ),
							$event_id
						),
					)
				);
			}
			$err_msg = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : wp_remote_retrieve_body( $res );
			wp_send_json_error( array( 'message' => 'Meta HTTP ' . $code . ': ' . $err_msg ), 400 );
		}

		if ( 'tiktok' === $platform ) {
			$tid = preg_replace( '/[^A-Za-z0-9_-]/', '', $pixel_id );
			$cfg = array(
				'pixel_id'     => $tid,
				'eapi_enabled' => true,
				'eapi_token'   => $token,
				'test_code'    => $test_code,
			);
			$res = $this->send_tiktok_event( $cfg, 'ViewContent', $event_id, array( 'value' => 100, 'currency' => 'BDT', 'content_type' => 'product' ), array( 'source_url' => home_url( '/' ) ), true );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ), 500 );
			}
			$code = wp_remote_retrieve_response_code( $res );
			$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( $code >= 200 && $code < 300 && is_array( $body ) && isset( $body['code'] ) && 0 === intval( $body['code'] ) ) {
				wp_send_json_success(
					array(
						'message' => sprintf(
							/* translators: %s: event ID */
							__( 'TikTok Events API v1.3 Connected! code: 0 (Event ID: %s)', 'funnelcrafts' ),
							$event_id
						),
					)
				);
			}
			$err_msg = isset( $body['message'] ) ? (string) $body['message'] : wp_remote_retrieve_body( $res );
			wp_send_json_error( array( 'message' => 'TikTok HTTP ' . $code . ': ' . $err_msg ), 400 );
		}

		wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'funnelcrafts' ) ), 400 );
	}

	/**
	 * Resolve optional dedicated Meta Pixel & CAPI config for a specific Offer ID ONLY.
	 */
	private function get_dedicated_funnel_pixel( $offer_id ) {
		$offer_id = intval( $offer_id );
		if ( $offer_id <= 0 || ! class_exists( 'WCIPC_Offers' ) ) {
			return null;
		}
		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer || empty( $offer['pixel_enabled'] ) ) {
			return null;
		}
		$pixel_id = preg_replace( '/\D+/', '', (string) ( $offer['pixel_id'] ?? '' ) );
		if ( '' === $pixel_id ) {
			return null;
		}
		$capi_token = trim( (string) ( $offer['capi_token'] ?? '' ) );
		return array(
			'source'       => 'funnel',
			'offer_id'     => $offer_id,
			'pixel_id'     => $pixel_id,
			'capi_enabled' => ! empty( $offer['capi_enabled'] ) && '' !== $capi_token,
			'capi_token'   => $capi_token,
			'test_code'    => trim( (string) ( $offer['pixel_test_code'] ?? '' ) ),
		);
	}

	/**
	 * Resolve optional dedicated TikTok Pixel & Events API config for a specific Offer ID ONLY.
	 */
	private function get_dedicated_funnel_tiktok_pixel( $offer_id ) {
		$offer_id = intval( $offer_id );
		if ( $offer_id <= 0 || ! class_exists( 'WCIPC_Offers' ) ) {
			return null;
		}
		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer || empty( $offer['tiktok_enabled'] ) ) {
			return null;
		}
		$pixel_id = preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) ( $offer['tiktok_pixel_id'] ?? '' ) ) );
		if ( '' === $pixel_id ) {
			return null;
		}
		$eapi_token = trim( (string) ( $offer['tiktok_eapi_token'] ?? '' ) );
		return array(
			'source'       => 'funnel',
			'offer_id'     => $offer_id,
			'pixel_id'     => $pixel_id,
			'eapi_enabled' => ! empty( $offer['tiktok_eapi_enabled'] ) && '' !== $eapi_token,
			'eapi_token'   => $eapi_token,
			'test_code'    => trim( (string) ( $offer['tiktok_test_code'] ?? '' ) ),
		);
	}

	/**
	 * Return active Global Meta Pixel & CAPI config if enabled and non-empty, else null.
	 */
	public static function get_active_global_pixel() {
		$gp = self::get_global_settings();
		if ( empty( $gp['enabled'] ) ) {
			return null;
		}
		$pixel_id = preg_replace( '/\D+/', '', (string) ( $gp['pixel_id'] ?? '' ) );
		if ( '' === $pixel_id ) {
			return null;
		}
		$capi_token = trim( (string) ( $gp['capi_token'] ?? '' ) );
		return array(
			'source'       => 'global',
			'offer_id'     => 0,
			'pixel_id'     => $pixel_id,
			'capi_enabled' => ! empty( $gp['capi_enabled'] ) && '' !== $capi_token,
			'capi_token'   => $capi_token,
			'test_code'    => trim( (string) ( $gp['test_code'] ?? '' ) ),
		);
	}

	/**
	 * Return active Global TikTok Pixel & Events API config if enabled and non-empty, else null.
	 */
	public static function get_active_global_tiktok_pixel() {
		$gp = self::get_global_settings();
		if ( empty( $gp['tt_enabled'] ) ) {
			return null;
		}
		$pixel_id = preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) ( $gp['tt_pixel_id'] ?? '' ) ) );
		if ( '' === $pixel_id ) {
			return null;
		}
		$eapi_token = trim( (string) ( $gp['tt_eapi_token'] ?? '' ) );
		return array(
			'source'       => 'global',
			'offer_id'     => 0,
			'pixel_id'     => $pixel_id,
			'eapi_enabled' => ! empty( $gp['tt_eapi_enabled'] ) && '' !== $eapi_token,
			'eapi_token'   => $eapi_token,
			'test_code'    => trim( (string) ( $gp['tt_test_code'] ?? '' ) ),
		);
	}

	/**
	 * STRICT META PIXEL RESOLUTION:
	 *  1. Funnel Meta Pixel (if offer_id > 0 & enabled & non-empty) -> Global Meta Pixel is strictly suppressed!
	 *  2. Global Meta Pixel ONLY if Funnel Meta Pixel is missing/disabled/empty.
	 */
	private function resolve_active_pixel_config( $offer_id = 0 ) {
		$offer_id = intval( $offer_id );
		if ( $offer_id > 0 ) {
			$funnel_cfg = $this->get_dedicated_funnel_pixel( $offer_id );
			if ( null !== $funnel_cfg ) {
				return $funnel_cfg;
			}
		}
		return self::get_active_global_pixel();
	}

	/**
	 * STRICT TIKTOK PIXEL RESOLUTION (independent of Meta):
	 *  1. Funnel TikTok Pixel (if offer_id > 0 & enabled & non-empty) -> Global TikTok Pixel is strictly suppressed!
	 *  2. Global TikTok Pixel ONLY if Funnel TikTok Pixel is missing/disabled/empty.
	 */
	private function resolve_active_tiktok_config( $offer_id = 0 ) {
		$offer_id = intval( $offer_id );
		if ( $offer_id > 0 ) {
			$funnel_cfg = $this->get_dedicated_funnel_tiktok_pixel( $offer_id );
			if ( null !== $funnel_cfg ) {
				return $funnel_cfg;
			}
		}
		return self::get_active_global_tiktok_pixel();
	}

	/**
	 * Check whether a standard event is enabled for Meta or TikTok in Global Pixel Setup.
	 */
	private static function is_event_enabled( $platform, $event_name ) {
		$gp  = self::get_global_settings();
		$map = ( 'tiktok' === $platform ) ? ( $gp['tt_events'] ?? array() ) : ( $gp['meta_events'] ?? array() );
		if ( ! is_array( $map ) || ! array_key_exists( $event_name, $map ) ) {
			return true;
		}
		return ! empty( $map[ $event_name ] );
	}

	/**
	 * Resolve preferred Catalog Content ID for a WC_Product (Product ID vs SKU).
	 */
	private static function resolve_product_content_id( WC_Product $product ) {
		$gp = self::get_global_settings();
		if ( 'sku' === ( $gp['content_id_type'] ?? 'product_id' ) ) {
			$sku = trim( (string) $product->get_sku() );
			if ( '' !== $sku ) {
				return $sku;
			}
		}
		return strval( $product->get_id() );
	}

	/**
	 * Attach strictly resolved Meta + TikTok pixel config (NEVER exposing server tokens) to any frontend payload.
	 */
	private function attach_resolved_pixel_to_payload( array $payload, $offer_id = 0 ) {
		$offer_id = intval( $offer_id );
		$meta_cfg = $this->resolve_active_pixel_config( $offer_id );
		$tt_cfg   = $this->resolve_active_tiktok_config( $offer_id );
		$gp       = self::get_global_settings();

		$payload['offerId']               = $offer_id;
		$payload['pixelSource']           = $meta_cfg ? $meta_cfg['source'] : 'external';
		$payload['dedicatedPixelId']      = $meta_cfg ? $meta_cfg['pixel_id'] : '';
		$payload['capiEnabled']           = $meta_cfg ? (bool) $meta_cfg['capi_enabled'] : false;
		$payload['metaEvents']            = $gp['meta_events'];
		$payload['metaAdvMatching']       = ! empty( $gp['meta_adv_matching'] );
		$payload['tiktokSource']          = $tt_cfg ? $tt_cfg['source'] : 'none';
		$payload['tiktokPixelId']         = $tt_cfg ? $tt_cfg['pixel_id'] : '';
		$payload['tiktokEapiEnabled']     = $tt_cfg ? (bool) $tt_cfg['eapi_enabled'] : false;
		$payload['tiktokEvents']          = $gp['tt_events'];
		$payload['tiktokAdvMatching']     = ! empty( $gp['tt_adv_matching'] );
		$payload['tiktokLegacyComplete']  = ! empty( $gp['tt_legacy_complete_payment'] );
		$payload['ajaxUrl']               = admin_url( 'admin-ajax.php' );
		$payload['capiNonce']             = ( ( $meta_cfg && ! empty( $meta_cfg['capi_enabled'] ) ) || ( $tt_cfg && ! empty( $tt_cfg['eapi_enabled'] ) ) )
			? wp_create_nonce( 'wcipc_capi_event' )
			: '';

		if ( empty( $payload['eventIds'] ) || ! is_array( $payload['eventIds'] ) ) {
			$payload['eventIds'] = array();
		}
		if ( empty( $payload['eventIds']['pageView'] ) ) {
			$payload['eventIds']['pageView'] = 'wcipc_pv_' . $offer_id . '_' . substr( md5( wp_generate_uuid4() ), 0, 12 );
		}

		return $payload;
	}

	/**
	 * Whether the verified Thank You order is managed by a FunnelCrafts Meta Pixel (Funnel Dedicated or Global).
	 */
	private function thankyou_order_has_dedicated_pixel() {
		if ( ! ( self::$thankyou_order instanceof WC_Order ) ) {
			return false;
		}
		$oid = intval( self::$thankyou_order->get_meta( '_wcipc_offer_id', true ) );
		return null !== $this->resolve_active_pixel_config( $oid );
	}

	/**
	 * Non-blocking (or blocking for test button) Meta Conversion API (Graph API v27.0) dispatcher with SHA-256 PII hashing.
	 */
	private function send_capi_event( array $cfg, $event_name, $event_id, array $custom_data = array(), array $user_overrides = array(), $blocking = false ) {
		if ( empty( $cfg['capi_enabled'] ) || empty( $cfg['pixel_id'] ) || empty( $cfg['capi_token'] ) ) {
			return false;
		}

		$user_data = array(
			'client_ip_address' => ! empty( $user_overrides['ip'] )
				? sanitize_text_field( (string) $user_overrides['ip'] )
				: ( class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_client_ip() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' ) ),
			'client_user_agent' => ! empty( $user_overrides['user_agent'] )
				? sanitize_text_field( (string) $user_overrides['user_agent'] )
				: ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' ),
		);

		$fbp = ! empty( $user_overrides['fbp'] ) ? (string) $user_overrides['fbp'] : ( ! empty( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '' );
		$fbc = ! empty( $user_overrides['fbc'] ) ? (string) $user_overrides['fbc'] : ( ! empty( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '' );
		if ( '' !== $fbp ) {
			$user_data['fbp'] = $fbp;
		}
		if ( '' !== $fbc ) {
			$user_data['fbc'] = $fbc;
		}

		if ( ! empty( $user_overrides['phone'] ) ) {
			$digits = class_exists( 'WCIPC_Protection' )
				? WCIPC_Protection::normalize_phone( $user_overrides['phone'] )
				: preg_replace( '/\D+/', '', (string) $user_overrides['phone'] );
			if ( '' !== $digits ) {
				if ( preg_match( '/^01[3-9]\d{8}$/', $digits ) ) {
					$digits = '88' . $digits;
				}
				$user_data['ph'] = array( hash( 'sha256', $digits ) );
			}
		}
		if ( ! empty( $user_overrides['first_name'] ) ) {
			$fn = strtolower( trim( (string) $user_overrides['first_name'] ) );
			if ( '' !== $fn ) {
				$user_data['fn'] = array( hash( 'sha256', $fn ) );
			}
		}
		if ( ! empty( $user_overrides['last_name'] ) ) {
			$ln = strtolower( trim( (string) $user_overrides['last_name'] ) );
			if ( '' !== $ln ) {
				$user_data['ln'] = array( hash( 'sha256', $ln ) );
			}
		}
		if ( ! empty( $user_overrides['email'] ) ) {
			$em = strtolower( trim( (string) $user_overrides['email'] ) );
			if ( '' !== $em ) {
				$user_data['em'] = array( hash( 'sha256', $em ) );
			}
		}
		if ( ! empty( $user_overrides['city'] ) ) {
			$ct = strtolower( preg_replace( '/\s+/', '', (string) $user_overrides['city'] ) );
			if ( '' !== $ct ) {
				$user_data['ct'] = array( hash( 'sha256', $ct ) );
			}
		}
		if ( ! empty( $user_overrides['country'] ) ) {
			$ctry = strtolower( trim( (string) $user_overrides['country'] ) );
			if ( '' !== $ctry ) {
				$user_data['country'] = array( hash( 'sha256', $ctry ) );
			}
		}
		if ( ! empty( $user_overrides['external_id'] ) ) {
			$ext_id = trim( (string) $user_overrides['external_id'] );
			if ( '' !== $ext_id ) {
				$user_data['external_id'] = array( hash( 'sha256', $ext_id ) );
			}
		}

		$source_url = ! empty( $user_overrides['source_url'] )
			? esc_url_raw( (string) $user_overrides['source_url'] )
			: home_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/' );

		$event = array(
			'event_name'       => sanitize_text_field( (string) $event_name ),
			'event_time'       => time(),
			'event_id'         => sanitize_text_field( (string) $event_id ),
			'action_source'    => 'website',
			'event_source_url' => $source_url,
			'user_data'        => $user_data,
		);

		if ( ! empty( $custom_data ) ) {
			$event['custom_data'] = $custom_data;
		}

		$body = array(
			'data'         => array( $event ),
			'access_token' => $cfg['capi_token'],
		);
		if ( ! empty( $cfg['test_code'] ) ) {
			$body['test_event_code'] = $cfg['test_code'];
		}

		$endpoint = sprintf(
			'https://graph.facebook.com/v27.0/%s/events',
			rawurlencode( $cfg['pixel_id'] )
		);

		$res = wp_remote_post(
			$endpoint,
			array(
				'timeout'   => $blocking ? 10 : 1,
				'blocking'  => (bool) $blocking,
				'sslverify' => true,
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => wp_json_encode( $body ),
			)
		);

		return $blocking ? $res : true;
	}

	/**
	 * Non-blocking (or blocking for test button) TikTok Events API v1.3 dispatcher
	 * (`POST https://business-api.tiktok.com/open_api/v1.3/event/track/`).
	 */
	private function send_tiktok_event( array $cfg, $event_name, $event_id, array $properties = array(), array $user_overrides = array(), $blocking = false ) {
		if ( empty( $cfg['eapi_enabled'] ) || empty( $cfg['pixel_id'] ) || empty( $cfg['eapi_token'] ) ) {
			return false;
		}

		$user = array(
			'ip'         => ! empty( $user_overrides['ip'] )
				? sanitize_text_field( (string) $user_overrides['ip'] )
				: ( class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_client_ip() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' ) ),
			'user_agent' => ! empty( $user_overrides['user_agent'] )
				? sanitize_text_field( (string) $user_overrides['user_agent'] )
				: ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' ),
		);

		$ttclid = ! empty( $user_overrides['ttclid'] )
			? (string) $user_overrides['ttclid']
			: ( ! empty( $_COOKIE[ self::TTCLID_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::TTCLID_COOKIE ] ) ) : ( ! empty( $_COOKIE['ttclid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['ttclid'] ) ) : '' ) );
		$ttp    = ! empty( $user_overrides['ttp'] )
			? (string) $user_overrides['ttp']
			: ( ! empty( $_COOKIE['_ttp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_ttp'] ) ) : '' );

		if ( '' !== $ttclid ) {
			$user['ttclid'] = $ttclid;
		}
		if ( '' !== $ttp ) {
			$user['ttp'] = $ttp;
		}

		if ( ! empty( $user_overrides['phone'] ) ) {
			$digits = class_exists( 'WCIPC_Protection' )
				? WCIPC_Protection::normalize_phone( $user_overrides['phone'] )
				: preg_replace( '/\D+/', '', (string) $user_overrides['phone'] );
			if ( '' !== $digits ) {
				// TikTok Events API requires E.164 WITH leading '+' before SHA-256 hashing.
				$e164 = preg_match( '/^01[3-9]\d{8}$/', $digits ) ? ( '+88' . $digits ) : ( '+' . ltrim( $digits, '+' ) );
				$user['phone'] = hash( 'sha256', $e164 );
			}
		}
		if ( ! empty( $user_overrides['email'] ) ) {
			$em = strtolower( trim( (string) $user_overrides['email'] ) );
			if ( '' !== $em ) {
				$user['email'] = hash( 'sha256', $em );
			}
		}
		if ( ! empty( $user_overrides['external_id'] ) ) {
			$ext_id = trim( (string) $user_overrides['external_id'] );
			if ( '' !== $ext_id ) {
				$user['external_id'] = hash( 'sha256', $ext_id );
			}
		}

		$source_url = ! empty( $user_overrides['source_url'] )
			? esc_url_raw( (string) $user_overrides['source_url'] )
			: home_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/' );

		$event_item = array(
			'event'      => sanitize_text_field( (string) $event_name ),
			'event_time' => time(),
			'event_id'   => sanitize_text_field( (string) $event_id ),
			'user'       => $user,
			'page'       => array( 'url' => $source_url ),
		);

		if ( ! empty( $properties ) ) {
			$event_item['properties'] = $properties;
		}

		$body = array(
			'event_source'    => 'web',
			'event_source_id' => $cfg['pixel_id'],
			'data'            => array( $event_item ),
		);
		if ( ! empty( $cfg['test_code'] ) ) {
			$body['test_event_code'] = $cfg['test_code'];
		}

		$res = wp_remote_post(
			'https://business-api.tiktok.com/open_api/v1.3/event/track/',
			array(
				'timeout'   => $blocking ? 10 : 1,
				'blocking'  => (bool) $blocking,
				'sslverify' => true,
				'headers'   => array(
					'Content-Type' => 'application/json',
					'Access-Token' => $cfg['eapi_token'],
				),
				'body'      => wp_json_encode( $body ),
			)
		);

		return $blocking ? $res : true;
	}

	/**
	 * Detect active checkout order-creation requests (?wc-ajax=checkout or Store API checkout).
	 */
	private static function is_checkout_submission_request() {
		$wc_ajax = ! empty( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		if ( 'checkout' === $wc_ajax ) {
			return true;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
			if ( false !== strpos( $req_uri, '/wc/store/' ) && false !== strpos( $req_uri, '/checkout' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WP-Cron static callback: dispatch Purchase server events asynchronously if Thank You page was closed early.
	 */
	public static function run_cron_purchase_dispatch( $order_id ) {
		if ( ! class_exists( 'WCIPC_License' ) ) {
			return;
		}
		$instance = new self( WCIPC_License::instance() );
		$order    = wc_get_order( intval( $order_id ) );
		if ( $order instanceof WC_Order ) {
			$instance->execute_purchase_server_dispatch( $order, null, null, null, null, true );
		}
	}

	/**
	 * Post-response shutdown dispatcher: flushes response on FPM/LiteSpeed so the customer redirects
	 * in 0ms before executing outbound Meta CAPI & TikTok Events API HTTP requests.
	 */
	public function flush_and_dispatch_deferred_purchases() {
		if ( empty( self::$deferred_purchase_orders ) ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			@ignore_user_abort( true );
			@fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			@ignore_user_abort( true );
			@litespeed_finish_request();
		} else {
			// Wait for woocommerce_thankyou (on redirect) or scheduled +6s WP-Cron fallback on mod_php/CGI.
			return;
		}

		$order_ids                      = array_keys( self::$deferred_purchase_orders );
		self::$deferred_purchase_orders = array();

		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( intval( $oid ) );
			if ( $order instanceof WC_Order ) {
				$this->execute_purchase_server_dispatch( $order, null, null, null, null, true );
			}
		}
	}

	/**
	 * Guaranteed server-side Meta CAPI + TikTok Events API Purchase dispatch strictly on CONFIRMED orders.
	 */
	public function dispatch_purchase_server_events_on_confirmed_order( $order_id ) {
		$order = ( $order_id instanceof WC_Order ) ? $order_id : wc_get_order( intval( $order_id ) );
		if ( ! self::is_confirmed_purchase_order( $order ) ) {
			return;
		}

		$oid      = intval( $order->get_id() );
		$offer_id = intval( $order->get_meta( '_wcipc_offer_id', true ) );
		$meta_cfg = $this->resolve_active_pixel_config( $offer_id );
		$tt_cfg   = $this->resolve_active_tiktok_config( $offer_id );

		$need_meta = ( $meta_cfg && ! empty( $meta_cfg['capi_enabled'] ) && self::is_event_enabled( 'meta', 'Purchase' ) && ! $order->get_meta( '_wcipc_capi_purchase_sent', true ) );
		$need_tt   = ( $tt_cfg && ! empty( $tt_cfg['eapi_enabled'] ) && self::is_event_enabled( 'tiktok', 'Purchase' ) && ! $order->get_meta( '_wcipc_tt_eapi_purchase_sent', true ) );

		if ( ! $need_meta && ! $need_tt ) {
			return;
		}

		// Never stall checkout JSON response on third-party CAPI/TikTok TLS roundtrips.
		if ( self::is_checkout_submission_request() && ! wp_doing_cron() ) {
			self::$deferred_purchase_orders[ $oid ] = true;
			if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( 'wcipc_async_pixel_purchase', array( $oid ) ) ) {
				wp_schedule_single_event( time() + 6, 'wcipc_async_pixel_purchase', array( $oid ) );
			}
			if ( ! self::$shutdown_registered ) {
				self::$shutdown_registered = true;
				register_shutdown_function( array( $this, 'flush_and_dispatch_deferred_purchases' ) );
			}
			return;
		}

		$this->execute_purchase_server_dispatch( $order, $meta_cfg, $tt_cfg, $need_meta, $need_tt );
	}

	/**
	 * Execute the actual Meta CAPI and TikTok Events API Purchase HTTP requests for a confirmed order.
	 */
	private function execute_purchase_server_dispatch( WC_Order $order, $meta_cfg = null, $tt_cfg = null, $need_meta = null, $need_tt = null, $blocking = false ) {
		if ( ! self::is_confirmed_purchase_order( $order ) ) {
			return;
		}

		$offer_id = intval( $order->get_meta( '_wcipc_offer_id', true ) );
		if ( null === $meta_cfg ) {
			$meta_cfg = $this->resolve_active_pixel_config( $offer_id );
		}
		if ( null === $tt_cfg ) {
			$tt_cfg = $this->resolve_active_tiktok_config( $offer_id );
		}
		if ( null === $need_meta ) {
			$need_meta = ( $meta_cfg && ! empty( $meta_cfg['capi_enabled'] ) && self::is_event_enabled( 'meta', 'Purchase' ) && ! $order->get_meta( '_wcipc_capi_purchase_sent', true ) );
		}
		if ( null === $need_tt ) {
			$need_tt = ( $tt_cfg && ! empty( $tt_cfg['eapi_enabled'] ) && self::is_event_enabled( 'tiktok', 'Purchase' ) && ! $order->get_meta( '_wcipc_tt_eapi_purchase_sent', true ) );
		}

		if ( ! $need_meta && ! $need_tt ) {
			return;
		}

		$content_ids   = array();
		$meta_items    = array();
		$tt_items      = array();
		$num_items     = 0;
		$cid_memo      = array();

		foreach ( $order->get_items() as $item ) {
			$pid = $item->get_variation_id() ? intval( $item->get_variation_id() ) : intval( $item->get_product_id() );
			if ( $pid <= 0 ) {
				continue;
			}
			if ( ! isset( $cid_memo[ $pid ] ) ) {
				$prod             = wc_get_product( $pid );
				$cid_memo[ $pid ] = $prod ? self::resolve_product_content_id( $prod ) : strval( $pid );
			}
			$cid        = $cid_memo[ $pid ];
			$qty        = max( 1, intval( $item->get_quantity() ) );
			$item_price = round( floatval( $order->get_item_total( $item, true, true ) ), 2 );

			$content_ids[] = $cid;
			$meta_items[]  = array(
				'id'         => $cid,
				'quantity'   => $qty,
				'item_price' => $item_price,
			);
			$tt_items[]    = array(
				'content_id'   => $cid,
				'content_type' => 'product',
				'content_name' => wp_strip_all_tags( (string) $item->get_name() ),
				'quantity'     => $qty,
				'price'        => $item_price,
			);
			$num_items += $qty;
		}

		$billing_country = (string) $order->get_billing_country();
		if ( '' === $billing_country && function_exists( 'WC' ) && WC()->countries ) {
			$billing_country = (string) WC()->countries->get_base_country();
		}

		$user_overrides = array(
			'phone'       => (string) $order->get_billing_phone(),
			'first_name'  => (string) $order->get_billing_first_name(),
			'last_name'   => (string) $order->get_billing_last_name(),
			'email'       => (string) $order->get_billing_email(),
			'city'        => (string) $order->get_billing_city(),
			'country'     => $billing_country,
			'external_id' => 'wcipc_order_' . $order->get_id(),
			'ip'          => (string) $order->get_customer_ip_address(),
			'user_agent'  => (string) $order->get_customer_user_agent(),
			'fbp'         => (string) $order->get_meta( '_wcipc_fbp', true ),
			'fbc'         => (string) $order->get_meta( '_wcipc_fbc', true ),
			'ttclid'      => (string) $order->get_meta( '_wcipc_ttclid', true ),
			'ttp'         => (string) $order->get_meta( '_wcipc_ttp', true ),
			'source_url'  => (string) $order->get_checkout_order_received_url(),
		);

		$event_id    = 'wcipc_purchase_' . $order->get_id();
		$order_total = round( floatval( $order->get_total() ), 2 );
		$currency    = (string) $order->get_currency();
		$dirty_meta  = false;

		if ( $need_meta ) {
			$meta_custom = array(
				'value'        => $order_total,
				'currency'     => $currency,
				'content_ids'  => array_values( array_unique( $content_ids ) ),
				'contents'     => $meta_items,
				'content_type' => 'product',
				'num_items'    => max( 1, $num_items ),
				'order_id'     => (string) $order->get_order_number(),
			);
			$capi_res = $this->send_capi_event( $meta_cfg, 'Purchase', $event_id, $meta_custom, $user_overrides, $blocking );
			$capi_ok  = $blocking
				? ( ! is_wp_error( $capi_res ) && wp_remote_retrieve_response_code( $capi_res ) >= 200 && wp_remote_retrieve_response_code( $capi_res ) < 400 )
				: (bool) $capi_res;
			if ( $capi_ok ) {
				$order->update_meta_data( '_wcipc_capi_purchase_sent', 1 );
				$dirty_meta = true;
			}
		}

		if ( $need_tt ) {
			$tt_props = array(
				'value'        => $order_total,
				'currency'     => $currency,
				'content_type' => 'product',
				'contents'     => $tt_items,
			);
			$tt_res = $this->send_tiktok_event( $tt_cfg, 'Purchase', $event_id, $tt_props, $user_overrides, $blocking );
			$tt_ok  = $blocking
				? ( ! is_wp_error( $tt_res ) && wp_remote_retrieve_response_code( $tt_res ) >= 200 && wp_remote_retrieve_response_code( $tt_res ) < 400 )
				: (bool) $tt_res;
			if ( $tt_ok ) {
				$gp = self::get_global_settings();
				if ( ! empty( $gp['tt_legacy_complete_payment'] ) ) {
					$this->send_tiktok_event( $tt_cfg, 'CompletePayment', $event_id . '_cp', $tt_props, $user_overrides, $blocking );
				}
				$order->update_meta_data( '_wcipc_tt_eapi_purchase_sent', 1 );
				$dirty_meta = true;
			}
		}

		if ( $dirty_meta ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Enforce per-IP rate limit and same-host source URL validation on public CAPI/EAPI relay endpoints.
	 */
	private static function enforce_public_relay_guard( $channel, $raw_source_url ) {
		if ( class_exists( 'WCIPC_Protection' ) ) {
			$prot = WCIPC_Protection::get_settings();
			if ( empty( $prot['pixel_enabled'] ) ) {
				wp_send_json_success( array( 'sent' => false ) );
			}
			$ip = WCIPC_Protection::get_client_ip();
			if ( '' !== $ip && '0.0.0.0' !== $ip ) {
				$rl_key = 'wcipc_px_rl_' . sanitize_key( $channel ) . '_' . md5( $ip );
				$cnt    = intval( get_transient( $rl_key ) );
				if ( $cnt >= 60 ) {
					wp_send_json_error( array( 'message' => 'Rate limit exceeded.' ), 429 );
				}
				set_transient( $rl_key, $cnt + 1, 5 * MINUTE_IN_SECONDS );
			}
		}
		$clean_url = esc_url_raw( (string) $raw_source_url );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$src_host  = strtolower( (string) wp_parse_url( $clean_url, PHP_URL_HOST ) );
		if ( '' === $clean_url || '' === $src_host || $src_host !== $site_host ) {
			$clean_url = home_url( '/' );
		}
		return $clean_url;
	}

	/**
	 * Lightweight AJAX relay for pre-purchase Meta CAPI events.
	 */
	public function ajax_send_capi_event() {
		check_ajax_referer( 'wcipc_capi_event', 'nonce' );

		$offer_id   = isset( $_POST['offer_id'] ) ? intval( wp_unslash( $_POST['offer_id'] ) ) : 0;
		$event_name = isset( $_POST['event_name'] ) ? sanitize_text_field( wp_unslash( $_POST['event_name'] ) ) : '';
		$event_id   = isset( $_POST['event_id'] ) ? sanitize_text_field( wp_unslash( $_POST['event_id'] ) ) : '';
		$source_url = self::enforce_public_relay_guard( 'meta', isset( $_POST['source_url'] ) ? wp_unslash( $_POST['source_url'] ) : '' );

		$allowed_events = array( 'PageView', 'ViewContent', 'InitiateCheckout', 'AddToCart', 'AddPaymentInfo' );
		if ( $offer_id < 0 || '' === $event_id || ! in_array( $event_name, $allowed_events, true ) ) {
			wp_send_json_error( array( 'message' => 'Invalid CAPI event payload.' ), 400 );
		}

		$cfg = $this->resolve_active_pixel_config( $offer_id );
		if ( ! $cfg || empty( $cfg['capi_enabled'] ) || ! self::is_event_enabled( 'meta', $event_name ) ) {
			wp_send_json_success( array( 'sent' => false ) );
		}

		$custom_data = array();
		if ( ! empty( $_POST['params'] ) && is_string( $_POST['params'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['params'] ), true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				if ( isset( $decoded['value'] ) ) {
					$custom_data['value'] = round( floatval( $decoded['value'] ), 2 );
				}
				if ( ! empty( $decoded['currency'] ) ) {
					$custom_data['currency'] = sanitize_text_field( (string) $decoded['currency'] );
				}
				if ( ! empty( $decoded['content_type'] ) ) {
					$custom_data['content_type'] = sanitize_text_field( (string) $decoded['content_type'] );
				}
				if ( ! empty( $decoded['content_name'] ) ) {
					$custom_data['content_name'] = sanitize_text_field( (string) $decoded['content_name'] );
				}
				if ( ! empty( $decoded['num_items'] ) ) {
					$custom_data['num_items'] = max( 1, intval( $decoded['num_items'] ) );
				}
				if ( ! empty( $decoded['content_ids'] ) && is_array( $decoded['content_ids'] ) ) {
					$custom_data['content_ids'] = array_values( array_map( 'sanitize_text_field', array_slice( $decoded['content_ids'], 0, 50 ) ) );
				}
				if ( ! empty( $decoded['contents'] ) && is_array( $decoded['contents'] ) ) {
					$clean_contents = array();
					foreach ( array_slice( $decoded['contents'], 0, 50 ) as $c_item ) {
						if ( is_array( $c_item ) && ! empty( $c_item['id'] ) ) {
							$clean_contents[] = array(
								'id'         => sanitize_text_field( (string) $c_item['id'] ),
								'quantity'   => max( 1, intval( $c_item['quantity'] ?? 1 ) ),
								'item_price' => round( floatval( $c_item['item_price'] ?? 0 ), 2 ),
							);
						}
					}
					if ( ! empty( $clean_contents ) ) {
						$custom_data['contents'] = $clean_contents;
					}
				}
			}
		}

		$user_ov = array( 'source_url' => $source_url );
		if ( ! empty( $_POST['user_phone'] ) ) {
			$user_ov['phone'] = sanitize_text_field( wp_unslash( $_POST['user_phone'] ) );
		}
		if ( ! empty( $_POST['user_email'] ) ) {
			$user_ov['email'] = sanitize_email( wp_unslash( $_POST['user_email'] ) );
		}

		$sent = $this->send_capi_event( $cfg, $event_name, $event_id, $custom_data, $user_ov );
		wp_send_json_success( array( 'sent' => (bool) $sent ) );
	}

	/**
	 * Lightweight AJAX relay for pre-purchase TikTok Events API v1.3 events.
	 */
	public function ajax_send_tiktok_event() {
		check_ajax_referer( 'wcipc_capi_event', 'nonce' );

		$offer_id   = isset( $_POST['offer_id'] ) ? intval( wp_unslash( $_POST['offer_id'] ) ) : 0;
		$event_name = isset( $_POST['event_name'] ) ? sanitize_text_field( wp_unslash( $_POST['event_name'] ) ) : '';
		$event_id   = isset( $_POST['event_id'] ) ? sanitize_text_field( wp_unslash( $_POST['event_id'] ) ) : '';
		$source_url = self::enforce_public_relay_guard( 'tt', isset( $_POST['source_url'] ) ? wp_unslash( $_POST['source_url'] ) : '' );

		$allowed_events = array( 'ViewContent', 'InitiateCheckout', 'AddToCart', 'AddPaymentInfo' );
		if ( $offer_id < 0 || '' === $event_id || ! in_array( $event_name, $allowed_events, true ) ) {
			wp_send_json_error( array( 'message' => 'Invalid TikTok event payload.' ), 400 );
		}

		$cfg = $this->resolve_active_tiktok_config( $offer_id );
		if ( ! $cfg || empty( $cfg['eapi_enabled'] ) || ! self::is_event_enabled( 'tiktok', $event_name ) ) {
			wp_send_json_success( array( 'sent' => false ) );
		}

		$properties = array();
		if ( ! empty( $_POST['params'] ) && is_string( $_POST['params'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['params'] ), true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				if ( isset( $decoded['value'] ) ) {
					$properties['value'] = round( floatval( $decoded['value'] ), 2 );
				}
				if ( ! empty( $decoded['currency'] ) ) {
					$properties['currency'] = sanitize_text_field( (string) $decoded['currency'] );
				}
				$properties['content_type'] = ! empty( $decoded['content_type'] ) ? sanitize_text_field( (string) $decoded['content_type'] ) : 'product';

				if ( ! empty( $decoded['contents'] ) && is_array( $decoded['contents'] ) ) {
					$tt_contents = array();
					foreach ( array_slice( $decoded['contents'], 0, 50 ) as $ci ) {
						if ( is_array( $ci ) && ( ! empty( $ci['content_id'] ) || ! empty( $ci['id'] ) ) ) {
							$tt_contents[] = array(
								'content_id'   => sanitize_text_field( (string) ( $ci['content_id'] ?? $ci['id'] ) ),
								'content_type' => 'product',
								'content_name' => sanitize_text_field( (string) ( $ci['content_name'] ?? ( $decoded['content_name'] ?? '' ) ) ),
								'quantity'     => max( 1, intval( $ci['quantity'] ?? 1 ) ),
								'price'        => round( floatval( $ci['price'] ?? ( $ci['item_price'] ?? 0 ) ), 2 ),
							);
						}
					}
					if ( ! empty( $tt_contents ) ) {
						$properties['contents'] = $tt_contents;
					}
				}
			}
		}

		$user_ov = array( 'source_url' => $source_url );
		if ( ! empty( $_POST['user_phone'] ) ) {
			$user_ov['phone'] = sanitize_text_field( wp_unslash( $_POST['user_phone'] ) );
		}
		if ( ! empty( $_POST['user_email'] ) ) {
			$user_ov['email'] = sanitize_email( wp_unslash( $_POST['user_email'] ) );
		}
		if ( ! empty( $_POST['ttclid'] ) ) {
			$user_ov['ttclid'] = sanitize_text_field( substr( trim( (string) wp_unslash( $_POST['ttclid'] ) ), 0, 255 ) );
		}
		if ( ! empty( $_POST['ttp'] ) ) {
			$user_ov['ttp'] = sanitize_text_field( substr( trim( (string) wp_unslash( $_POST['ttp'] ) ), 0, 255 ) );
		}

		$sent = $this->send_tiktok_event( $cfg, $event_name, $event_id, $properties, $user_ov );
		wp_send_json_success( array( 'sent' => (bool) $sent ) );
	}

	/**
	 * Check whether the current request is a verified custom Thank You page.
	 */
	public static function is_custom_thankyou_request() {
		return self::$is_custom_thankyou && ( self::$thankyou_order instanceof WC_Order );
	}

	/**
	 * Return the verified Thank You WC_Order if present on this request.
	 */
	public static function get_thankyou_order() {
		return self::$thankyou_order;
	}

	/**
	 * Early `wp` (priority 1) bootstrap:
	 * Detects `?wcipc_order=ID&key=wc_order_...` (or native WC `order-received`), validates the order key,
	 * and mirrors `$wp->query_vars['order-received']` only for confirmed non-managed-pixel orders.
	 */
	public function bootstrap_custom_thankyou_context() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		if ( ! $this->license->is_active() || ! class_exists( 'WCIPC_Thankyou' ) ) {
			return;
		}

		$order = WCIPC_Thankyou::resolve_verified_order_from_request();
		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}

		self::$thankyou_order = $order;

		if ( isset( $_GET['wcipc_order'] ) ) {
			self::$is_custom_thankyou = true;

			if ( self::is_confirmed_purchase_order( $order ) && ! $this->thankyou_order_has_dedicated_pixel() ) {
				global $wp;
				if ( isset( $wp ) && is_object( $wp ) ) {
					if ( ! is_array( $wp->query_vars ) ) {
						$wp->query_vars = array();
					}
					$wp->query_vars['order-received'] = $order->get_id();
				}
				set_query_var( 'order-received', $order->get_id() );
			}
		}
	}

	public function filter_is_order_received_page( $is_order_received ) {
		if ( $is_order_received ) {
			return true;
		}
		if ( self::is_custom_thankyou_request() && self::is_confirmed_purchase_order( self::$thankyou_order ) ) {
			if ( 'pys_is_order_received_page' === current_filter() && $this->thankyou_order_has_dedicated_pixel() ) {
				return false;
			}
			return true;
		}
		return $is_order_received;
	}

	public function filter_is_checkout_on_thankyou( $is_checkout ) {
		if ( $is_checkout ) {
			return true;
		}
		if ( self::is_custom_thankyou_request() ) {
			return true;
		}
		return $is_checkout;
	}

	public function filter_pys_order_id( $order_id ) {
		if ( $this->thankyou_order_has_dedicated_pixel() ) {
			return $order_id;
		}
		if ( intval( $order_id ) > 0 ) {
			return $order_id;
		}
		if ( self::$thankyou_order instanceof WC_Order && self::is_confirmed_purchase_order( self::$thankyou_order ) ) {
			return self::$thankyou_order->get_id();
		}
		return $order_id;
	}

	public function ensure_thankyou_hooks_before_footer_pixels() {
		if ( is_admin() || wp_doing_ajax() || ! self::is_confirmed_purchase_order( self::$thankyou_order ) ) {
			return;
		}
		if ( did_action( 'woocommerce_thankyou' ) > 0 ) {
			return;
		}
		if ( $this->thankyou_order_has_dedicated_pixel() ) {
			return;
		}
		if ( class_exists( 'WCIPC_Thankyou' ) ) {
			WCIPC_Thankyou::fire_thankyou_hooks_once( self::$thankyou_order );
		}
	}

	public function register_pixel_script() {
		wp_register_script(
			'wcipc-pixel',
			WCIPC_URL . 'assets/js/pixel.js',
			array( 'jquery' ),
			WCIPC_VERSION,
			true
		);
	}

	/**
	 * Build standard Meta + TikTok product dictionary for an Offer Funnel.
	 */
	private function build_offer_pixel_payload() {
		if ( empty( $GLOBALS['wcipc_selector_data'] ) || ! is_array( $GLOBALS['wcipc_selector_data'] ) ) {
			return null;
		}

		$data        = $GLOBALS['wcipc_selector_data'];
		$product_ids = isset( $data['product_ids'] ) && is_array( $data['product_ids'] ) ? $data['product_ids'] : array();
		$products    = isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array();
		$current_id  = isset( $data['current_id'] ) ? intval( $data['current_id'] ) : 0;

		if ( empty( $product_ids ) ) {
			return null;
		}

		$currency     = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'BDT';
		$products_map = array();

		foreach ( $product_ids as $pid ) {
			$product = isset( $products[ $pid ] ) && ( $products[ $pid ] instanceof WC_Product )
				? $products[ $pid ]
				: wc_get_product( $pid );

			if ( ! $product ) {
				continue;
			}

			$price = floatval( wc_get_price_to_display( $product ) );
			if ( $price <= 0 ) {
				$price = floatval( $product->get_price() );
			}

			$products_map[ strval( $pid ) ] = array(
				'id'        => strval( $pid ),
				'contentId' => self::resolve_product_content_id( $product ),
				'sku'       => (string) $product->get_sku(),
				'name'      => wp_strip_all_tags( $product->get_name() ),
				'price'     => round( $price, 2 ),
			);
		}

		if ( empty( $products_map ) ) {
			return null;
		}

		if ( ! isset( $products_map[ strval( $current_id ) ] ) ) {
			reset( $products_map );
			$first_key  = key( $products_map );
			$current_id = intval( $first_key );
		}

		$cart_total = ( function_exists( 'WC' ) && WC()->cart )
			? round( floatval( WC()->cart->get_total( 'edit' ) ), 2 )
			: $products_map[ strval( $current_id ) ]['price'];

		$upsell_map = array();
		if ( ! empty( $data['upsell_enabled'] ) && ! empty( $data['upsell_ids'] ) && is_array( $data['upsell_ids'] ) ) {
			$upsell_objs = isset( $data['upsell_products'] ) && is_array( $data['upsell_products'] ) ? $data['upsell_products'] : array();
			foreach ( $data['upsell_ids'] as $upid ) {
				$uprod = isset( $upsell_objs[ $upid ] ) && ( $upsell_objs[ $upid ] instanceof WC_Product )
					? $upsell_objs[ $upid ]
					: wc_get_product( $upid );
				if ( ! $uprod ) {
					continue;
				}
				$uprice = floatval( wc_get_price_to_display( $uprod ) );
				if ( $uprice <= 0 ) {
					$uprice = floatval( $uprod->get_price() );
				}
				$upsell_map[ strval( $upid ) ] = array(
					'id'        => strval( $upid ),
					'contentId' => self::resolve_product_content_id( $uprod ),
					'sku'       => (string) $uprod->get_sku(),
					'name'      => wp_strip_all_tags( $uprod->get_name() ),
					'price'     => round( $uprice, 2 ),
				);
			}
		}

		$req_token = substr( md5( wp_generate_uuid4() ), 0, 12 );
		$offer_id  = isset( $data['offer_id'] ) ? intval( $data['offer_id'] ) : 0;

		return $this->attach_resolved_pixel_to_payload(
			array(
				'mode'             => 'offer',
				'funnelType'       => 'offer_funnel',
				'currency'         => $currency,
				'defaultProductId' => strval( $current_id ),
				'cartTotal'        => $cart_total,
				'products'         => $products_map,
				'upsellProducts'   => $upsell_map,
				'eventIds'         => array(
					'pageView'         => 'wcipc_pv_' . $offer_id . '_' . $req_token,
					'viewContent'      => 'wcipc_vc_' . $current_id . '_' . $req_token,
					'addToCart'        => 'wcipc_atc_' . $current_id . '_' . $req_token,
					'initiateCheckout' => 'wcipc_ic_' . $current_id . '_' . $req_token,
					'addPaymentInfo'   => 'wcipc_api_' . $current_id . '_' . $req_token,
				),
				'integrations'     => array(
					'pys'   => defined( 'PYS_VERSION' ) || defined( 'PYS_FREE_VERSION' ) || class_exists( 'PixelYourSite\\PYS' ),
					'fb4wc' => class_exists( 'WC_Facebookcommerce' ),
				),
			),
			$offer_id
		);
	}

	/**
	 * Build standard Meta + TikTok Purchase payload strictly for a verified, confirmed Thank You order.
	 */
	private function build_purchase_pixel_payload( WC_Order $order ) {
		if ( ! self::is_confirmed_purchase_order( $order ) ) {
			return null;
		}

		$content_ids = array();
		$contents    = array();
		$tt_contents = array();
		$num_items   = 0;

		foreach ( $order->get_items() as $item ) {
			$pid = $item->get_variation_id() ? intval( $item->get_variation_id() ) : intval( $item->get_product_id() );
			if ( $pid <= 0 ) {
				continue;
			}
			$prod       = wc_get_product( $pid );
			$cid        = $prod ? self::resolve_product_content_id( $prod ) : strval( $pid );
			$qty        = max( 1, intval( $item->get_quantity() ) );
			$item_price = round( floatval( $order->get_item_total( $item, true, true ) ), 2 );

			$content_ids[] = $cid;
			$contents[]    = array(
				'id'         => $cid,
				'quantity'   => $qty,
				'item_price' => $item_price,
			);
			$tt_contents[] = array(
				'content_id'   => $cid,
				'content_type' => 'product',
				'content_name' => wp_strip_all_tags( (string) $item->get_name() ),
				'quantity'     => $qty,
				'price'        => $item_price,
			);
			$num_items    += $qty;
		}

		$offer_id = intval( $order->get_meta( '_wcipc_offer_id', true ) );

		// Pre-hashed customer match keys for browser Advanced Matching (never exposes plain PII!).
		$hashed_user = array();
		$raw_phone   = (string) $order->get_billing_phone();
		if ( '' !== trim( $raw_phone ) ) {
			$norm = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::normalize_phone( $raw_phone ) : preg_replace( '/\D+/', '', $raw_phone );
			if ( '' !== $norm ) {
				$e164_plus                = preg_match( '/^01[3-9]\d{8}$/', $norm ) ? ( '+88' . $norm ) : ( '+' . ltrim( $norm, '+' ) );
				$hashed_user['tt_phone']  = hash( 'sha256', $e164_plus );
			}
		}
		$raw_email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( '' !== $raw_email ) {
			$hashed_user['email'] = hash( 'sha256', $raw_email );
		}
		$hashed_user['external_id'] = hash( 'sha256', 'wcipc_order_' . $order->get_id() );

		return $this->attach_resolved_pixel_to_payload(
			array(
				'mode'           => 'purchase',
				'orderId'        => strval( $order->get_id() ),
				'orderNumber'    => (string) $order->get_order_number(),
				'eventId'        => 'wcipc_purchase_' . $order->get_id(),
				'value'          => round( floatval( $order->get_total() ), 2 ),
				'currency'       => (string) $order->get_currency(),
				'contentIds'     => array_values( array_unique( $content_ids ) ),
				'contents'       => $contents,
				'tiktokContents' => $tt_contents,
				'contentType'    => 'product',
				'numItems'       => max( 1, $num_items ),
				'hashedUser'     => $hashed_user,
				'integrations'   => array(
					'pys'   => defined( 'PYS_VERSION' ) || defined( 'PYS_FREE_VERSION' ) || class_exists( 'PixelYourSite\\PYS' ),
					'fb4wc' => class_exists( 'WC_Facebookcommerce' ),
				),
			),
			$offer_id
		);
	}

	/**
	 * Enqueue pixel.js & output wcipcPixelData in footer across Offer Funnels, Single Product, Catalog, Thank You & Sitewide Pages.
	 */
	public function output_pixel_runtime() {
		if ( is_admin() || wp_doing_ajax() || isset( $_GET['elementor-preview'] ) ) {
			return;
		}

		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->preview ) && method_exists( \Elementor\Plugin::$instance->preview, 'is_preview_mode' ) && \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
			return;
		}

		try {
			if ( class_exists( 'WCIPC_Protection' ) ) {
				$prot = WCIPC_Protection::get_settings();
				if ( empty( $prot['pixel_enabled'] ) ) {
					return;
				}
			}

			$has_consent = true;
			if ( function_exists( 'wp_has_consent' ) ) {
				$has_consent = (bool) wp_has_consent( 'marketing' );
			}
			if ( ! apply_filters( 'wcipc_pixel_has_consent', $has_consent ) ) {
				return;
			}

			$payload = null;

			if ( self::$thankyou_order instanceof WC_Order ) {
				$payload = $this->build_purchase_pixel_payload( self::$thankyou_order );
			} elseif ( ! empty( $GLOBALS['wcipc_selector_data'] ) ) {
				$payload = $this->build_offer_pixel_payload();
			} elseif ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_direct_checkout_page() ) {
				$payload = WCIPC_Catalog::get_checkout_pixel_payload();
				if ( is_array( $payload ) ) {
					$payload = $this->attach_resolved_pixel_to_payload( $payload, 0 );
				}
			} elseif ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
				$payload = WCIPC_Single_Product::get_pixel_payload();
				if ( is_array( $payload ) ) {
					$payload = $this->attach_resolved_pixel_to_payload( $payload, 0 );
				}
			} elseif ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_catalog_pixel_active_on_page() ) {
				$payload = WCIPC_Catalog::get_catalog_pixel_payload();
				if ( is_array( $payload ) ) {
					$payload = $this->attach_resolved_pixel_to_payload( $payload, 0 );
				}
			} else {
				$gp_opts     = self::get_global_settings();
				$meta_global = self::get_active_global_pixel();
				$tt_global   = self::get_active_global_tiktok_pixel();
				$track_meta  = ( null !== $meta_global && ! empty( $gp_opts['track_all_pages'] ) );
				$track_tt    = ( null !== $tt_global && ! empty( $gp_opts['tt_track_all_pages'] ) );
				if ( $track_meta || $track_tt ) {
					$payload = $this->attach_resolved_pixel_to_payload(
						array(
							'mode'          => 'global_page',
							'funnelType'    => 'global_sitewide',
							'trackMetaPage' => $track_meta,
							'trackTtPage'   => $track_tt,
						),
						0
					);
				}
			}

			if ( empty( $payload ) ) {
				return;
			}

			wp_enqueue_script( 'wcipc-pixel' );
			wp_add_inline_script(
				'wcipc-pixel',
				'window.wcipcPixelData = ' . wp_json_encode( $payload ) . ';',
				'before'
			);
		} catch ( \Throwable $e ) {
			// Never allow pixel runtime to interrupt page or funnel rendering.
		}
	}
}

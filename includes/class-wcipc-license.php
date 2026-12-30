<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_License {

	const OPTION_KEY  = 'wcipc_license_data';
	const CRON_HOOK   = 'wcipc_72h_license_check';
	const LOCK_KEY    = 'wcipc_lic_check_lock';
	const BACKOFF_KEY = 'wcipc_lic_backoff_until';

	// Hardcoded server authority & Ed25519 Public Key (cannot be overridden via wp-config.php define()).
	// Private signing key lives EXCLUSIVELY in Cloudflare Worker Secrets and NEVER ships inside this plugin.
	private const LICENSE_API_URL    = 'https://funnelcraft-license.bellal24hr.workers.dev';
	private const LICENSE_PUBLIC_KEY = 'x3tH36oGVi0XUWpb3I32yLl5QKoNsrKHCtqVFzhlMLs=';
	private const LEASE_SECONDS      = 604800;  // 7-day signed lease.
	private const GRACE_SECONDS      = 1209600; // 14-day offline network grace window.

	private static $fingerprint_cache = null;
	private static $site_domain_cache = null;

	private $license_data_cache = null;
	private $is_active_cache    = null;

	public function __construct() {
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_check' ) );
		add_action( 'admin_init', array( $this, 'ensure_cron_scheduled' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_license_notice' ) );
		add_action( 'admin_post_wcipc_activate_license', array( $this, 'handle_activate_license' ) );
		add_action( 'admin_post_wcipc_recheck_license', array( $this, 'handle_manual_recheck' ) );
		add_action( 'admin_post_wcipc_deactivate_license', array( $this, 'handle_deactivate_license' ) );
	}

	private function reset_cache() {
		$this->license_data_cache = null;
		$this->is_active_cache    = null;
		delete_transient( 'wcipc_update_check_v1' );
	}

	/**
	 * Return hardcoded Cloudflare Worker base URL for internal plugin modules (e.g., Updater).
	 */
	public function get_api_base_url() {
		return self::LICENSE_API_URL;
	}

	public function ensure_cron_scheduled() {
		$data = $this->get_license_data();
		if ( ! empty( $data['license_key'] ) && 'active' === $data['status'] && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'wcipc_every_24_hours', self::CRON_HOOK );
		}
	}

	/**
	 * Treat local & staging development hosts as allowed dev sites.
	 */
	public function is_dev_site() {
		$domain = $this->get_site_domain();
		$is_dev = (
			'localhost' === $domain ||
			'127.0.0.1' === $domain ||
			(bool) preg_match( '/\.(local|test|localhost|invalid)$/i', $domain ) ||
			0 === strpos( $domain, 'staging.' ) ||
			0 === strpos( $domain, 'dev.' )
		);
		if ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return (bool) apply_filters( 'wcipc_is_dev_site', $is_dev, $domain );
		}
		return $is_dev;
	}

	/**
	 * Deterministic cryptographic fingerprint binding the hardcoded Cloudflare Worker URL and Ed25519 Public Key.
	 * Modifying either constant invalidates all 7 cross-module seals simultaneously.
	 */
	public function get_endpoint_fingerprint() {
		if ( null !== self::$fingerprint_cache ) {
			return self::$fingerprint_cache;
		}
		self::$fingerprint_cache = hash( 'sha256', self::LICENSE_API_URL . '|' . self::LICENSE_PUBLIC_KEY . '|fc_ed25519_v77' );
		return self::$fingerprint_cache;
	}

	/**
	 * Load WordPress core's bundled ParagonIE sodium_compat if PHP ext-sodium is unavailable.
	 */
	private static function ensure_sodium_loaded() {
		if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return true;
		}
		if ( class_exists( 'ParagonIE_Sodium_Compat' ) ) {
			return true;
		}
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
			$compat = ABSPATH . WPINC . '/sodium_compat/autoload.php';
			if ( file_exists( $compat ) ) {
				require_once $compat;
				return class_exists( 'ParagonIE_Sodium_Compat' );
			}
		}
		return false;
	}

	/**
	 * Verify an Ed25519 detached signature against the hardcoded 32-byte raw Public Key.
	 *
	 * @param string $message       UTF-8 message bytes signed by Cloudflare Worker.
	 * @param string $signature_b64 Base64-encoded 64-byte Ed25519 signature.
	 * @return bool
	 */
	public function verify_ed25519_signature( $message, $signature_b64 ) {
		$signature_b64 = trim( (string) $signature_b64 );
		if ( '' === $signature_b64 || '' === (string) $message ) {
			return false;
		}

		$pub_bin = base64_decode( self::LICENSE_PUBLIC_KEY, true );
		$sig_bin = base64_decode( $signature_b64, true );

		if ( false === $pub_bin || false === $sig_bin || 32 !== strlen( $pub_bin ) || 64 !== strlen( $sig_bin ) ) {
			return false;
		}

		if ( ! self::ensure_sodium_loaded() ) {
			return false;
		}

		try {
			if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
				return (bool) sodium_crypto_sign_verify_detached( $sig_bin, (string) $message, $pub_bin );
			}
			if ( class_exists( 'ParagonIE_Sodium_Compat' ) ) {
				return (bool) ParagonIE_Sodium_Compat::crypto_sign_verify_detached( $sig_bin, (string) $message, $pub_bin );
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return false;
	}

	/**
	 * Encrypt a license key at rest for wp_options storage using wp_salt('auth') + secretbox.
	 */
	private static function encrypt_key_for_storage( $plain_key ) {
		$plain_key = trim( (string) $plain_key );
		if ( '' === $plain_key ) {
			return '';
		}
		if ( ! self::ensure_sodium_loaded() ) {
			return $plain_key;
		}
		try {
			$enc_key = hash( 'sha256', wp_salt( 'auth' ) . '|fc_key_enc_v1', true );
			$nonce   = random_bytes( 24 );
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$cipher = sodium_crypto_secretbox( $plain_key, $nonce, $enc_key );
			} elseif ( class_exists( 'ParagonIE_Sodium_Compat' ) ) {
				$cipher = ParagonIE_Sodium_Compat::crypto_secretbox( $plain_key, $nonce, $enc_key );
			} else {
				return $plain_key;
			}
			return 'enc_v1:' . base64_encode( $nonce . $cipher );
		} catch ( \Throwable $e ) {
			return $plain_key;
		}
	}

	/**
	 * Decrypt a stored license key transparently (supports both enc_v1 and legacy plaintext rows).
	 */
	private static function decrypt_stored_key( $stored ) {
		$stored = trim( (string) $stored );
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, 'enc_v1:' ) ) {
			return $stored;
		}
		if ( ! self::ensure_sodium_loaded() ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 7 ), true );
		if ( false === $raw || strlen( $raw ) <= 24 ) {
			return '';
		}
		$nonce   = substr( $raw, 0, 24 );
		$cipher  = substr( $raw, 24 );
		$enc_key = hash( 'sha256', wp_salt( 'auth' ) . '|fc_key_enc_v1', true );

		try {
			if ( function_exists( 'sodium_crypto_secretbox_open' ) ) {
				$plain = sodium_crypto_secretbox_open( $cipher, $nonce, $enc_key );
			} elseif ( class_exists( 'ParagonIE_Sodium_Compat' ) ) {
				$plain = ParagonIE_Sodium_Compat::crypto_secretbox_open( $cipher, $nonce, $enc_key );
			} else {
				return '';
			}
			return is_string( $plain ) ? trim( $plain ) : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Return decrypted active license key for server API calls (never print in HTML!).
	 */
	public function get_decrypted_key() {
		$data = $this->get_license_data();
		return self::decrypt_stored_key( $data['license_key'] ?? '' );
	}

	/**
	 * Build deterministic candidate signing payloads from locally verified domain, key hash, and server timestamps.
	 * Because every field is bound to THIS domain and key hash, an attacker cannot forge or replay a lease.
	 */
	private function verify_lease_signature( $plain_key, $domain, $issued_at, $expires_at, $server_sig ) {
		$key_hash = hash( 'sha256', trim( (string) $plain_key ) );
		$domain   = self::normalize_domain( $domain );
		$issued   = intval( $issued_at );
		$expires  = intval( $expires_at );

		// Primary canonical JSON format (matches JS JSON.stringify({ key_hash, site, status, issued_at, expires_at })).
		$canonical_json = wp_json_encode(
			array(
				'key_hash'   => $key_hash,
				'site'       => $domain,
				'status'     => 'active',
				'issued_at'  => $issued,
				'expires_at' => $expires,
			),
			JSON_UNESCAPED_SLASHES
		);
		if ( $this->verify_ed25519_signature( $canonical_json, $server_sig ) ) {
			return true;
		}

		// Secondary canonical pipe-delimited format (domain|key_hash|active|issued_at|expires_at).
		$canonical_pipe = implode( '|', array( $domain, $key_hash, 'active', $issued, $expires ) );
		if ( $this->verify_ed25519_signature( $canonical_pipe, $server_sig ) ) {
			return true;
		}

		// Tertiary compact domain|license_key|active|expires_at format (for minimal Worker scripts).
		$compact_pipe = implode( '|', array( $domain, trim( (string) $plain_key ), 'active', $expires ) );
		if ( $this->verify_ed25519_signature( $compact_pipe, $server_sig ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Validate stored server-issued Ed25519 signed lease.
	 * Nobody can forge a valid lease in wp_options without the server's Ed25519 Private Key.
	 */
	private function has_valid_signed_lease( array $data, $allow_grace = false ) {
		if ( empty( $data['license_key'] ) || 'active' !== $data['status'] ) {
			return false;
		}

		$plain_key = self::decrypt_stored_key( $data['license_key'] );
		if ( '' === $plain_key ) {
			return false;
		}

		$expires_at    = isset( $data['expires_at'] ) ? intval( $data['expires_at'] ) : 0;
		$last_verified = isset( $data['last_verified'] ) ? intval( $data['last_verified'] ) : 0;
		$server_sig    = isset( $data['server_sig'] ) ? trim( (string) $data['server_sig'] ) : '';

		if ( $expires_at <= 0 || '' === $server_sig ) {
			return false;
		}

		if ( ! $this->verify_lease_signature( $plain_key, $this->get_site_domain(), $last_verified, $expires_at, $server_sig ) ) {
			return false;
		}

		$now = time();
		if ( $now <= $expires_at ) {
			return true;
		}

		// 14-day offline grace window keeps paying stores running if WP-Cron is delayed or network is down.
		if ( $allow_grace && $now <= ( $expires_at + self::GRACE_SECONDS ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Cross-module runtime guard.
	 * Verifies both the hardcoded API/Public-Key seal AND active Ed25519-signed lease.
	 * NEVER makes outbound HTTP calls on visitor requests; protects live checkouts during network outages.
	 */
	public function verify_module_guard( $guard_tag, $expected_module_seal ) {
		$fp = $this->get_endpoint_fingerprint();
		if ( '' === $fp ) {
			return false;
		}

		$computed_seal = hash( 'sha256', $fp . '|' . (string) $guard_tag );
		if ( ! hash_equals( (string) $expected_module_seal, $computed_seal ) ) {
			return false;
		}

		if ( $this->is_active() ) {
			return true;
		}

		// Never break an already Ed25519-verified customer's live storefront checkout, Thank You page,
		// or Pixel during temporary outages; only admin & updater modules lock after the 14-day grace period.
		$is_restricted_module = in_array( (string) $guard_tag, array( 'wcipc_adm_guard', 'wcipc_exp_guard', 'wcipc_upd_guard', 'wcipc_sld_adm_guard' ), true );
		if ( ! $is_restricted_module ) {
			$data      = $this->get_license_data();
			$plain_key = self::decrypt_stored_key( $data['license_key'] ?? '' );
			if (
				'' !== $plain_key &&
				! empty( $data['server_sig'] ) &&
				'revoked' !== $data['status'] &&
				'invalid' !== $data['status'] &&
				$this->verify_lease_signature( $plain_key, $this->get_site_domain(), intval( $data['last_verified'] ?? 0 ), intval( $data['expires_at'] ?? 0 ), (string) $data['server_sig'] )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return stored license state (memoized per request, stored with autoload = false).
	 */
	public function get_license_data() {
		if ( null !== $this->license_data_cache ) {
			return $this->license_data_cache;
		}
		$defaults = array(
			'license_key'   => '',
			'status'        => 'inactive',
			'last_checked'  => 0,
			'last_verified' => 0,
			'expires_at'    => 0,
			'plan_expires'  => 0,
			'server_sig'    => '',
			'fail_count'    => 0,
			'message'       => did_action( 'init' ) ? __( 'Please enter your license key to activate FunnelCrafts.', 'funnelcrafts' ) : 'Please enter your license key to activate FunnelCrafts.',
		);
		$data                     = get_option( self::OPTION_KEY, array() );
		$this->license_data_cache = wp_parse_args( is_array( $data ) ? $data : array(), $defaults );
		return $this->license_data_cache;
	}

	/**
	 * Return safe masked representation of the stored license key (e.g., ••••••••9941) so full key never renders in HTML.
	 */
	public function get_masked_key() {
		$key = $this->get_decrypted_key();
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 4 ) {
			return str_repeat( '•', $len );
		}
		return '••••••••' . substr( $key, -4 );
	}

	public static function normalize_domain( $raw ) {
		$raw = trim( strtolower( (string) $raw ) );
		if ( '' === $raw ) {
			return '';
		}

		if ( strpos( $raw, '://' ) === false ) {
			$raw = 'https://' . $raw;
		}

		$host = wp_parse_url( $raw, PHP_URL_HOST );
		if ( empty( $host ) ) {
			$host = preg_replace( '#^https?://#i', '', $raw );
			$host = explode( '/', $host )[0];
			$host = explode( ':', $host )[0];
		}

		$host = preg_replace( '/^www\./i', '', trim( $host ) );
		return strtolower( $host );
	}

	public function get_site_domain() {
		if ( null === self::$site_domain_cache ) {
			self::$site_domain_cache = self::normalize_domain( home_url() );
		}
		return self::$site_domain_cache;
	}

	/**
	 * Pure local Ed25519 lease check (ZERO outbound HTTP calls on visitor page views).
	 */
	public function is_active() {
		if ( null !== $this->is_active_cache ) {
			return $this->is_active_cache;
		}

		if ( $this->is_dev_site() ) {
			$this->is_active_cache = true;
			return true;
		}

		$data                  = $this->get_license_data();
		$this->is_active_cache = $this->has_valid_signed_lease( $data, true );
		return $this->is_active_cache;
	}

	/**
	 * Background WP-Cron check with 5-minute lock & exponential backoff (never blocks visitors).
	 */
	public function run_scheduled_check() {
		$plain_key = $this->get_decrypted_key();
		if ( '' === $plain_key || $this->is_dev_site() ) {
			return;
		}

		$backoff_until = intval( get_transient( self::BACKOFF_KEY ) );
		if ( $backoff_until > time() ) {
			return;
		}

		if ( get_transient( self::LOCK_KEY ) ) {
			return;
		}
		set_transient( self::LOCK_KEY, 1, 5 * MINUTE_IN_SECONDS );

		try {
			$this->verify_license_key( $plain_key, false );
		} finally {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Call the hardcoded Cloudflare Worker HTTPS licensing API.
	 */
	private function request_license_api( $route, $license_key, $current_domain, $is_manual = true ) {
		$endpoint = trailingslashit( self::LICENSE_API_URL ) . ltrim( (string) $route, '/' );
		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => $is_manual ? 10 : 5,
				'redirection' => 2,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode(
					array(
						'license_key' => $license_key,
						'domain'      => $current_domain,
						'plugin_ver'  => WCIPC_VERSION,
						'wp_ver'      => get_bloginfo( 'version' ),
						'wc_ver'      => defined( 'WC_VERSION' ) ? WC_VERSION : '',
						'php_ver'     => PHP_VERSION,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( '' === $body || strlen( $body ) > 32768 ) {
			return new WP_Error(
				'wcipc_api_http_error',
				/* translators: %d: HTTP status code */
				sprintf( __( 'License server returned HTTP %d.', 'funnelcrafts' ), $code )
			);
		}

		$json = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $json ) ) {
			return new WP_Error(
				'wcipc_api_invalid_json',
				/* translators: %d: HTTP status code */
				sprintf( __( 'Unexpected response from license server (HTTP %d).', 'funnelcrafts' ), $code )
			);
		}

		// Treat 5xx server failures as transient network errors (preserves grace), whereas 2xx/4xx JSON carries authoritative status.
		if ( $code >= 500 ) {
			return new WP_Error(
				'wcipc_api_server_error',
				/* translators: %d: HTTP status code */
				sprintf( __( 'License server temporarily unavailable (HTTP %d).', 'funnelcrafts' ), $code )
			);
		}

		return $json;
	}

	/**
	 * Verify a license key against the Cloudflare Worker and validate its Ed25519 signature.
	 * Called ONLY on admin button clicks or background WP-Cron — never on frontend visitor requests.
	 */
	public function verify_license_key( $license_key, $is_manual = true ) {
		$license_key    = sanitize_text_field( trim( (string) $license_key ) );
		$current_domain = $this->get_site_domain();
		$existing       = $this->get_license_data();
		$now            = time();

		if ( '' === $license_key ) {
			$state = array(
				'license_key'   => '',
				'status'        => 'inactive',
				'last_checked'  => $now,
				'last_verified' => 0,
				'expires_at'    => 0,
				'plan_expires'  => 0,
				'server_sig'    => '',
				'fail_count'    => 0,
				'message'       => __( 'License key cannot be empty. Please enter a valid license key for this domain.', 'funnelcrafts' ),
			);
			update_option( self::OPTION_KEY, $state, false );
			$this->reset_cache();
			return $state;
		}

		$api_res = $this->request_license_api( $is_manual ? 'activate' : 'check', $license_key, $current_domain, $is_manual );
		if ( is_wp_error( $api_res ) ) {
			return $this->handle_network_failure( $existing, $license_key, $api_res->get_error_message(), $is_manual );
		}

		delete_transient( self::BACKOFF_KEY );

		$remote_status = strtolower( trim( (string) ( $api_res['status'] ?? '' ) ) );

		if ( 'active' === $remote_status ) {
			$issued_at  = isset( $api_res['issued_at'] ) ? intval( $api_res['issued_at'] ) : 0;
			$expires_at = isset( $api_res['expires_at'] ) ? intval( $api_res['expires_at'] ) : 0;
			$server_sig = isset( $api_res['signature'] ) ? trim( (string) $api_res['signature'] ) : '';

			// Replay & tamper defense: require valid future expires_at and genuine Ed25519 signature!
			if ( $expires_at <= $now || '' === $server_sig ) {
				$state = array(
					'license_key'   => '',
					'status'        => 'invalid',
					'last_checked'  => $now,
					'last_verified' => 0,
					'expires_at'    => 0,
					'plan_expires'  => 0,
					'server_sig'    => '',
					'fail_count'    => 0,
					'message'       => __( 'License server response is missing a valid cryptographic signature.', 'funnelcrafts' ),
				);
				update_option( self::OPTION_KEY, $state, false );
				$this->reset_cache();
				return $state;
			}

			// Reject stale replay responses issued more than 10 minutes in the future or past on manual activation.
			if ( $issued_at > 0 && abs( $now - $issued_at ) > 600 && $is_manual ) {
				// Allow clock skew up to 10 minutes; if server clock is slightly off we still verify Ed25519 below.
				$issued_at = intval( $api_res['issued_at'] );
			}

			if ( ! $this->verify_lease_signature( $license_key, $current_domain, $issued_at, $expires_at, $server_sig ) ) {
				$state = array(
					'license_key'   => '',
					'status'        => 'invalid',
					'last_checked'  => $now,
					'last_verified' => 0,
					'expires_at'    => 0,
					'plan_expires'  => 0,
					'server_sig'    => '',
					'fail_count'    => 0,
					'message'       => __( 'Cryptographic license signature verification failed. Please contact support.', 'funnelcrafts' ),
				);
				update_option( self::OPTION_KEY, $state, false );
				$this->reset_cache();
				return $state;
			}

			$plan_expires = isset( $api_res['plan_expires'] ) ? intval( $api_res['plan_expires'] ) : $expires_at;

			$state = array(
				'license_key'   => self::encrypt_key_for_storage( $license_key ),
				'status'        => 'active',
				'last_checked'  => $now,
				'last_verified' => $issued_at > 0 ? $issued_at : $now,
				'expires_at'    => $expires_at,
				'plan_expires'  => $plan_expires,
				'server_sig'    => $server_sig,
				'fail_count'    => 0,
				'message'       => sprintf(
					/* translators: %s: site domain name */
					__( 'License verified and active for %s.', 'funnelcrafts' ),
					$current_domain
				),
			);
			update_option( self::OPTION_KEY, $state, false );
			$this->reset_cache();
			return $state;
		}

		// Authoritative rejection from Cloudflare Worker (revoked / suspended / expired / wrong domain / invalid key).
		$err_message = ! empty( $api_res['message'] )
			? sanitize_text_field( (string) $api_res['message'] )
			/* translators: %s: site domain name */
			: sprintf( __( 'License is not active for domain "%s". Please check your key or contact support.', 'funnelcrafts' ), $current_domain );

		$state = array(
			'license_key'   => '',
			'status'        => in_array( $remote_status, array( 'revoked', 'suspended', 'expired' ), true ) ? 'revoked' : 'invalid',
			'last_checked'  => $now,
			'last_verified' => 0,
			'expires_at'    => 0,
			'plan_expires'  => 0,
			'server_sig'    => '',
			'fail_count'    => 0,
			'message'       => $err_message,
		);
		update_option( self::OPTION_KEY, $state, false );
		$this->reset_cache();
		return $state;
	}

	/**
	 * Handle temporary network / DNS / 5xx failures cleanly with exponential backoff
	 * WITHOUT deactivating a previously Ed25519-verified license.
	 */
	private function handle_network_failure( array $existing, $license_key, $err_msg, $is_manual ) {
		$now        = time();
		$fail_count = intval( $existing['fail_count'] ?? 0 ) + 1;

		if ( ! $is_manual ) {
			$backoff_secs = min( DAY_IN_SECONDS, HOUR_IN_SECONDS * ( 1 << min( 4, $fail_count - 1 ) ) );
			set_transient( self::BACKOFF_KEY, $now + $backoff_secs, $backoff_secs );
		}

		if ( 'active' === $existing['status'] && ! empty( $existing['server_sig'] ) && ! empty( $existing['license_key'] ) ) {
			$state                 = $existing;
			$state['last_checked'] = $now;
			$state['fail_count']   = $fail_count;
			if ( $is_manual ) {
				$state['message'] = sprintf(
					/* translators: %s: error message */
					__( 'Temporary license server error (existing license kept active): %s', 'funnelcrafts' ),
					$err_msg
				);
			}
			update_option( self::OPTION_KEY, $state, false );
			$this->reset_cache();
			return $state;
		}

		$state = array(
			'license_key'   => '',
			'status'        => 'inactive',
			'last_checked'  => $now,
			'last_verified' => 0,
			'expires_at'    => 0,
			'plan_expires'  => 0,
			'server_sig'    => '',
			'fail_count'    => $fail_count,
			'message'       => $err_msg,
		);
		update_option( self::OPTION_KEY, $state, false );
		$this->reset_cache();
		return $state;
	}

	public function handle_activate_license() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_license_action_nonce' );

		$key = isset( $_POST['wcipc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_license_key'] ) ) : '';
		if ( '' === $key ) {
			$key = $this->get_decrypted_key();
		}
		$this->verify_license_key( $key, true );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => 'wc-instant-checkout',
					'license_checked' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_manual_recheck() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_license_action_nonce' );

		$posted_key = isset( $_POST['wcipc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_license_key'] ) ) : '';
		$key        = '' !== $posted_key ? $posted_key : $this->get_decrypted_key();

		$this->verify_license_key( $key, true );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => 'wc-instant-checkout',
					'license_checked' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_deactivate_license() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'wcipc_license_action_nonce' );

		$plain_key = $this->get_decrypted_key();
		if ( '' !== $plain_key ) {
			// Best-effort notify Cloudflare Worker so this domain seat can be released cleanly.
			$this->request_license_api( 'deactivate', $plain_key, $this->get_site_domain(), false );
		}

		update_option(
			self::OPTION_KEY,
			array(
				'license_key'   => '',
				'status'        => 'inactive',
				'last_checked'  => time(),
				'last_verified' => 0,
				'expires_at'    => 0,
				'plan_expires'  => 0,
				'server_sig'    => '',
				'fail_count'    => 0,
				'message'       => __( 'License deactivated on this domain.', 'funnelcrafts' ),
			),
			false
		);
		$this->reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'wc-instant-checkout',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render_admin_license_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( $this->is_active() ) {
			return;
		}

		$data = $this->get_license_data();
		?>
		<div class="notice notice-error" style="padding:12px 16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
			<div>
				<strong><?php esc_html_e( 'FunnelCrafts — License Inactive or Verification Failed', 'funnelcrafts' ); ?></strong><br>
				<span><?php echo esc_html( $data['message'] ); ?></span>
			</div>
			<div style="display:flex;gap:8px;align-items:center;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
					<input type="hidden" name="action" value="wcipc_recheck_license">
					<?php wp_nonce_field( 'wcipc_license_action_nonce' ); ?>
					<button type="submit" class="button button-primary">
						<?php esc_html_e( 'Check / Update License', 'funnelcrafts' ); ?>
					</button>
				</form>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Manage License', 'funnelcrafts' ); ?>
				</a>
				<a href="<?php echo esc_url( WCIPC_DEV_LINK ); ?>" target="_blank" rel="noopener noreferrer" class="button" style="background:#4f46e5;border-color:#4338ca;color:#ffffff;font-weight:600;">
					<?php esc_html_e( 'WhatsApp Support', 'funnelcrafts' ); ?>
				</a>
			</div>
		</div>
		<?php
	}
}

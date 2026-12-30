<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Incomplete_Orders {

	const OPTION_KEY = 'wcipc_incomplete_orders_settings';
	const TABLE_SLUG        = 'incomplete_orders';
	const LEGACY_TABLE_SLUG = 'wcipc_incomplete_orders';
	const MIGRATED_OPT_KEY  = 'wcipc_inc_table_migrated_v717';
	const SCHEMA_VER_OPT    = 'wcipc_inc_schema_ver';
	const PENDING_CACHE_KEY = 'wcipc_inc_pending_count';

	private const INC_SEAL = 'ceac9ec4737001ad617a46c1b0bea36d14ae4123bef88ebb9fa88046533eb44c';

	private static $settings_cache   = null;
	private static $table_ready      = false;
	private static $creating_table   = false;
	private static $migrating_legacy = false;
	private static $authorized_cache = null;
	private static $cleaned_this_req = array();

	/**
	 * @var WCIPC_License
	 */
	private $license;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Admin settings save handler.
		add_action( 'admin_post_wcipc_save_incomplete_settings', array( $this, 'handle_save_settings' ) );

		// Frontend capture script on checkout pages, Offer Funnels, Single Product & Catalog Direct Checkout.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_capture_script' ), 40 );

		// Frontend capture AJAX (logged-in + guest shoppers).
		add_action( 'wp_ajax_wcipc_save_incomplete_order', array( $this, 'ajax_save_incomplete_order' ) );
		add_action( 'wp_ajax_nopriv_wcipc_save_incomplete_order', array( $this, 'ajax_save_incomplete_order' ) );

		// Admin dashboard AJAX endpoints (Administrator + Shop Manager via `manage_woocommerce`).
		add_action( 'wp_ajax_wcipc_fetch_incomplete_orders', array( $this, 'ajax_fetch_orders' ) );
		add_action( 'wp_ajax_wcipc_update_incomplete_status', array( $this, 'ajax_update_status' ) );
		add_action( 'wp_ajax_wcipc_delete_incomplete_orders', array( $this, 'ajax_delete_orders' ) );
		add_action( 'wp_ajax_wcipc_export_incomplete_orders', array( $this, 'ajax_export_orders' ) );
		add_action( 'wp_ajax_wcipc_clean_invalid_incomplete', array( $this, 'ajax_clean_invalid_orders' ) );
		add_action( 'wp_ajax_wcipc_dedupe_incomplete_orders', array( $this, 'ajax_dedupe_orders' ) );

		// Hidden session token field inside checkout forms so auto-remove also matches if shopper edits phone.
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_session_token_field' ), 2 );

		// Automatic cleanup across ALL WooCommerce checkout paths (Classic, FunnelCrafts, Blocks/Store API, New Order & Thank You).
		add_action( 'woocommerce_checkout_order_created', array( $this, 'remove_on_store_api_order' ), 15, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'remove_on_order_processed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remove_on_store_api_order' ), 20, 1 );
		add_action( 'woocommerce_new_order', array( $this, 'remove_on_new_order' ), 20, 2 );
		add_action( 'woocommerce_thankyou', array( $this, 'remove_on_thankyou' ), 10, 1 );
	}

	/**
	 * Verify active license & 9th cross-module SHA-256 guard.
	 */
	private function is_authorized() {
		if ( null !== self::$authorized_cache ) {
			return self::$authorized_cache;
		}
		self::$authorized_cache = $this->license->verify_module_guard( 'wcipc_inc_guard', self::INC_SEAL );
		return self::$authorized_cache;
	}

	/**
	 * Full prefixed database table name.
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SLUG;
	}

	/**
	 * Create or upgrade the incomplete orders custom table via dbDelta().
	 */
	public static function create_table() {
		if ( self::$creating_table ) {
			return;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}

		self::$creating_table = true;
		$prev_suppress        = $wpdb->suppress_errors( true );

		try {
			$table_name      = self::get_table_name();
			$charset_collate = $wpdb->get_charset_collate();

			$build_sql = function ( $ts_default ) use ( $table_name, $charset_collate ) {
				return "CREATE TABLE {$table_name} (
					id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
					session_token VARCHAR(64) NOT NULL DEFAULT '',
					name VARCHAR(255) NOT NULL DEFAULT '',
					address TEXT NOT NULL,
					phone VARCHAR(32) NOT NULL DEFAULT '',
					phone_normalized VARCHAR(24) NOT NULL DEFAULT '',
					custom_fields LONGTEXT NOT NULL,
					cart_items LONGTEXT NOT NULL,
					cart_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
					offer_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
					source_url VARCHAR(500) NOT NULL DEFAULT '',
					ip_address VARCHAR(64) NOT NULL DEFAULT '',
					status VARCHAR(24) NOT NULL DEFAULT 'Incomplete',
					created_at DATETIME {$ts_default},
					updated_at DATETIME {$ts_default},
					PRIMARY KEY  (id),
					KEY session_token (session_token),
					KEY phone (phone),
					KEY phone_normalized (phone_normalized),
					KEY status (status),
					KEY created_at (created_at),
					KEY offer_id (offer_id)
				) {$charset_collate};";
			};

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $build_sql( 'NOT NULL DEFAULT CURRENT_TIMESTAMP' ) );

			$table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name );
			if ( ! $table_exists ) {
				// Fallback for older MySQL/MariaDB (< 5.6.5) that reject DATETIME DEFAULT CURRENT_TIMESTAMP.
				dbDelta( $build_sql( 'NULL DEFAULT NULL' ) );
				$table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name );
			}

			if ( $table_exists ) {
				$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 );
				if ( is_array( $cols ) ) {
					$required_cols = array(
						'session_token'    => "VARCHAR(64) NOT NULL DEFAULT ''",
						'phone_normalized' => "VARCHAR(24) NOT NULL DEFAULT ''",
						'custom_fields'    => 'LONGTEXT NULL',
						'cart_items'       => 'LONGTEXT NULL',
						'cart_total'       => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
						'offer_id'         => 'BIGINT(20) UNSIGNED NOT NULL DEFAULT 0',
						'source_url'       => "VARCHAR(500) NOT NULL DEFAULT ''",
						'ip_address'       => "VARCHAR(64) NOT NULL DEFAULT ''",
						'status'           => "VARCHAR(24) NOT NULL DEFAULT 'Incomplete'",
						'updated_at'       => 'DATETIME NULL DEFAULT NULL',
					);
					foreach ( $required_cols as $col_name => $col_def ) {
						if ( ! in_array( $col_name, $cols, true ) ) {
							$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN {$col_name} {$col_def}" );
						}
					}
					$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 );
				}

				if ( is_array( $cols ) && in_array( 'phone_normalized', $cols, true ) && in_array( 'session_token', $cols, true ) ) {
					self::$table_ready = true;
					if ( defined( 'WCIPC_DB_VERSION' ) ) {
						update_option( self::SCHEMA_VER_OPT, WCIPC_DB_VERSION, false );
					}
					self::maybe_migrate_legacy_table();
				}
			}
		} finally {
			$wpdb->suppress_errors( $prev_suppress );
			self::$creating_table = false;
		}
	}

	/**
	 * One-time migration: copy any existing rows from `wcipc_incomplete_orders` into `incomplete_orders`
	 * and backfill `phone_normalized`/`updated_at` on pre-existing `incomplete_orders` rows so CRM sync is seamless.
	 */
	public static function maybe_migrate_legacy_table() {
		if ( self::$migrating_legacy || '1' === get_option( self::MIGRATED_OPT_KEY, '' ) ) {
			return;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}

		self::$migrating_legacy = true;
		$prev_suppress          = $wpdb->suppress_errors( true );

		try {
			$target_table = self::get_table_name();
			$legacy_table = $wpdb->prefix . self::LEGACY_TABLE_SLUG;

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $target_table ) ) !== $target_table ) {
				return;
			}

			$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$target_table}", 0 );
			if ( ! is_array( $cols ) || ! in_array( 'phone_normalized', $cols, true ) ) {
				return;
			}

			// Copy rows from legacy `wcipc_incomplete_orders` table if it exists.
			$legacy_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy_table ) ) === $legacy_table );
			if ( $legacy_exists ) {
				$legacy_rows = $wpdb->get_results( "SELECT * FROM {$legacy_table} ORDER BY id ASC", ARRAY_A );
				if ( is_array( $legacy_rows ) ) {
					foreach ( $legacy_rows as $lr ) {
						$ph_norm = ! empty( $lr['phone_normalized'] ) ? (string) $lr['phone_normalized'] : (string) ( $lr['phone'] ?? '' );
						$c_at    = (string) ( $lr['created_at'] ?? gmdate( 'Y-m-d H:i:s' ) );
						$exists  = intval(
							$wpdb->get_var(
								$wpdb->prepare(
									"SELECT id FROM {$target_table} WHERE phone = %s AND created_at = %s LIMIT 1",
									(string) ( $lr['phone'] ?? '' ),
									$c_at
								)
							)
						);
						if ( $exists > 0 ) {
							continue;
						}
						$wpdb->insert(
							$target_table,
							array(
								'session_token'    => (string) ( $lr['session_token'] ?? '' ),
								'name'             => (string) ( $lr['name'] ?? '' ),
								'address'          => (string) ( $lr['address'] ?? '' ),
								'phone'            => (string) ( $lr['phone'] ?? '' ),
								'phone_normalized' => $ph_norm,
								'custom_fields'    => (string) ( $lr['custom_fields'] ?? '{}' ),
								'cart_items'       => (string) ( $lr['cart_items'] ?? '[]' ),
								'cart_total'       => floatval( $lr['cart_total'] ?? 0 ),
								'offer_id'         => absint( $lr['offer_id'] ?? 0 ),
								'source_url'       => (string) ( $lr['source_url'] ?? '' ),
								'ip_address'       => (string) ( $lr['ip_address'] ?? '' ),
								'status'           => (string) ( $lr['status'] ?? 'Incomplete' ),
								'created_at'       => $c_at,
								'updated_at'       => (string) ( $lr['updated_at'] ?? $c_at ),
							),
							array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%s', '%s', '%s', '%s', '%s' )
						);
					}
				}
			}

			// Backfill empty `phone_normalized` and `updated_at` safely under MySQL NO_ZERO_DATE strict mode.
			$wpdb->query( "UPDATE {$target_table} SET phone_normalized = phone WHERE phone_normalized = '' AND phone <> ''" );
			if ( in_array( 'updated_at', $cols, true ) ) {
				$wpdb->query( "UPDATE {$target_table} SET updated_at = created_at WHERE updated_at IS NULL OR CAST(updated_at AS CHAR) LIKE '0000-00-00%'" );
			}

			update_option( self::MIGRATED_OPT_KEY, '1', false );
		} finally {
			$wpdb->suppress_errors( $prev_suppress );
			self::$migrating_legacy = false;
		}
	}

	/**
	 * Ensure table and columns exist before querying (safe lazy check).
	 */
	public static function ensure_table_exists() {
		if ( self::$table_ready ) {
			return true;
		}
		// Fast-path: skip SHOW TABLES / SHOW COLUMNS on every request once schema is verified for this DB version.
		if ( defined( 'WCIPC_DB_VERSION' ) && WCIPC_DB_VERSION === get_option( self::SCHEMA_VER_OPT, '' ) ) {
			self::$table_ready = true;
			return true;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		$table_name = self::get_table_name();
		$found      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		if ( $found !== $table_name ) {
			self::create_table();
		} else {
			$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 );
			if ( ! is_array( $cols ) || ! in_array( 'phone_normalized', $cols, true ) || ! in_array( 'session_token', $cols, true ) ) {
				self::create_table();
			} else {
				self::$table_ready = true;
				if ( defined( 'WCIPC_DB_VERSION' ) ) {
					update_option( self::SCHEMA_VER_OPT, WCIPC_DB_VERSION, false );
				}
				self::maybe_migrate_legacy_table();
			}
		}
		return self::$table_ready;
	}

	/**
	 * Clear cached pending count badge after any write/delete to incomplete orders.
	 */
	public static function flush_pending_count_cache() {
		delete_transient( self::PENDING_CACHE_KEY );
	}

	/**
	 * Inject hidden session token input into checkout forms so Auto-Remove matches by session even if phone changes.
	 */
	public function render_session_token_field() {
		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}
		echo '<input type="hidden" name="wcipc_inc_session_token" id="wcipc_inc_session_token" value="">';
	}

	/**
	 * Default Incomplete Order Capture settings.
	 */
	public static function get_default_settings() {
		return array(
			'enabled'               => true,
			'capture_delay'         => 15,    // Seconds after typing/editing before auto-saving lead.
			'expiry_seconds'        => 1800,  // 30 mins deduplication window for same phone.
			'items_per_page'        => 15,
			'auto_remove_completed' => true,
			'only_valid_bd_phone'   => true,
			'wa_message_template'   => 'আসসালামু আলাইকুম {name}, আপনি আমাদের ওয়েবসাইটে {product} অর্ডার করতে গিয়েছিলেন। অর্ডারটি কনফার্ম করতে কি সাহায্য করতে পারি?',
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
	 * Return clean UTF-8 store currency symbol with HTML entities (&nbsp;, &#2547;) decoded cleanly.
	 */
	public static function get_clean_currency_symbol() {
		$raw = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '৳';
		$dec = html_entity_decode( wp_strip_all_tags( (string) $raw ), ENT_QUOTES, 'UTF-8' );
		// Strip non-breaking spaces (\xC2\xA0) and normal whitespace.
		$dec = trim( str_replace( "\xC2\xA0", '', $dec ) );
		return '' !== $dec ? $dec : '৳';
	}

	/**
	 * Format an amount using the store's native WooCommerce currency symbol, position & separators (pure UTF-8).
	 */
	public static function format_store_money( $amount, $show_decimals = false ) {
		$val   = floatval( $amount );
		$sym   = self::get_clean_currency_symbol();
		$t_sep = function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',';
		$d_sep = function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.';
		$decs  = $show_decimals
			? ( function_exists( 'wc_get_price_decimals' ) ? max( 0, intval( wc_get_price_decimals() ) ) : 2 )
			: ( ( abs( $val - round( $val ) ) > 0.004 ) ? 2 : 0 );

		$num = number_format( $val, $decs, $d_sep, $t_sep );
		$pos = (string) get_option( 'woocommerce_currency_pos', 'left' );

		switch ( $pos ) {
			case 'right':
				return $num . $sym;
			case 'right_space':
				return $num . ' ' . $sym;
			case 'left_space':
				return $sym . ' ' . $num;
			case 'left':
			default:
				return $sym . $num;
		}
	}

	/**
	 * Convert a MySQL datetime saved in WordPress site timezone (`current_time('mysql')`) into a true UTC Unix epoch.
	 * Avoids double-shifting when WP timezone != UTC and enables accurate browser local-time display even if WP is UTC+0.
	 */
	public static function parse_local_datetime_to_utc_ts( $mysql_datetime ) {
		$mysql_datetime = trim( (string) $mysql_datetime );
		if ( '' === $mysql_datetime ) {
			return 0;
		}
		try {
			// `created_at` is stored in UTC/GMT to align 1:1 with Dizara Order Sync API / SafeCommerce CRM polling.
			$utc = new DateTimeZone( 'UTC' );
			$dt  = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $mysql_datetime, $utc );
			if ( $dt instanceof DateTimeImmutable ) {
				return $dt->getTimestamp();
			}
			$dt_fallback = new DateTimeImmutable( $mysql_datetime, $utc );
			return $dt_fallback->getTimestamp();
		} catch ( \Throwable $e ) {
			$ts = strtotime( $mysql_datetime . ' UTC' );
			return $ts ? intval( $ts ) : 0;
		}
	}

	/**
	 * Fast summary stats for KPI cards & top-nav badge.
	 */
	public static function get_dashboard_stats() {
		global $wpdb;
		$defaults = array(
			'total'                     => 0,
			'today'                     => 0,
			'incomplete'                => 0,
			'hold'                      => 0,
			'confirm'                   => 0,
			'reject'                    => 0,
			'invalid_count'             => 0,
			'duplicate_count'           => 0,
			'pending_value'             => 0.0,
			'recovered_value'           => 0.0,
			'pending_value_formatted'   => self::format_store_money( 0, false ),
			'recovered_value_formatted' => self::format_store_money( 0, false ),
		);

		if ( ! self::ensure_table_exists() ) {
			return $defaults;
		}

		$table = self::get_table_name();
		$wp_tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$today = ( new DateTimeImmutable( 'today 00:00:00', $wp_tz ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					SUM(CASE WHEN created_at >= %s THEN 1 ELSE 0 END) AS today,
					SUM(CASE WHEN status = 'Incomplete' THEN 1 ELSE 0 END) AS incomplete,
					SUM(CASE WHEN status = 'Hold' THEN 1 ELSE 0 END) AS hold,
					SUM(CASE WHEN status = 'Confirm' THEN 1 ELSE 0 END) AS confirm,
					SUM(CASE WHEN status = 'Reject' THEN 1 ELSE 0 END) AS reject,
					SUM(CASE WHEN status IN ('Incomplete','Hold') THEN cart_total ELSE 0 END) AS pending_value,
					SUM(CASE WHEN status = 'Confirm' THEN cart_total ELSE 0 END) AS recovered_value
				 FROM {$table}",
				$today
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return $defaults;
		}

		// Count invalid BD phone rows & duplicate phone rows so 1-click cleanup buttons stay accurate.
		$invalid_count   = 0;
		$duplicate_count = 0;
		$seen_last10     = array();
		$all_phones      = $wpdb->get_results( "SELECT phone, phone_normalized FROM {$table} ORDER BY id DESC", ARRAY_A );
		if ( is_array( $all_phones ) ) {
			foreach ( $all_phones as $pr ) {
				$raw_p = '' !== trim( (string) ( $pr['phone_normalized'] ?? '' ) ) ? (string) $pr['phone_normalized'] : (string) ( $pr['phone'] ?? '' );
				$norm  = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::normalize_phone( $raw_p ) : preg_replace( '/\D+/', '', $raw_p );
				if ( class_exists( 'WCIPC_Protection' ) && ! WCIPC_Protection::is_valid_bd_mobile( $norm ) ) {
					$invalid_count++;
				}
				$k10 = strlen( $norm ) >= 10 ? substr( $norm, -10 ) : $norm;
				if ( '' !== $k10 ) {
					if ( isset( $seen_last10[ $k10 ] ) ) {
						$duplicate_count++;
					} else {
						$seen_last10[ $k10 ] = true;
					}
				}
			}
		}

		return array(
			'total'                     => intval( $row['total'] ?? 0 ),
			'today'                     => intval( $row['today'] ?? 0 ),
			'incomplete'                => intval( $row['incomplete'] ?? 0 ),
			'hold'                      => intval( $row['hold'] ?? 0 ),
			'confirm'                   => intval( $row['confirm'] ?? 0 ),
			'reject'                    => intval( $row['reject'] ?? 0 ),
			'invalid_count'             => $invalid_count,
			'duplicate_count'           => $duplicate_count,
			'pending_value'             => round( floatval( $row['pending_value'] ?? 0 ), 2 ),
			'recovered_value'           => round( floatval( $row['recovered_value'] ?? 0 ), 2 ),
			'pending_value_formatted'   => self::format_store_money( floatval( $row['pending_value'] ?? 0 ), false ),
			'recovered_value_formatted' => self::format_store_money( floatval( $row['recovered_value'] ?? 0 ), false ),
		);
	}

	/**
	 * Lightweight cached count of pending Incomplete leads for the wp-admin sidebar & top navigation pill.
	 * Uses a single indexed COUNT(*) query cached for 5 minutes (avoids full-table scans on every wp-admin load).
	 */
	public static function get_pending_count() {
		$cached = get_transient( self::PENDING_CACHE_KEY );
		if ( false !== $cached ) {
			return intval( $cached );
		}
		if ( ! self::ensure_table_exists() ) {
			return 0;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return 0;
		}
		$prev_suppress = $wpdb->suppress_errors( true );
		try {
			$table = self::get_table_name();
			$count = intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'Incomplete'" ) );
			set_transient( self::PENDING_CACHE_KEY, $count, 5 * MINUTE_IN_SECONDS );
			return $count;
		} finally {
			$wpdb->suppress_errors( $prev_suppress );
		}
	}

	/**
	 * Enqueue the lightweight checkout abandonment capture script strictly on checkout / funnel / single-product direct pages.
	 */
	public function enqueue_capture_script() {
		if ( is_admin() || wp_doing_ajax() || ! $this->is_authorized() ) {
			return;
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return;
		}
		if ( class_exists( 'WCIPC_Pixel' ) && WCIPC_Pixel::is_custom_thankyou_request() ) {
			return;
		}

		$is_checkout_page = ( function_exists( 'is_checkout' ) && is_checkout() );
		$is_sp_direct     = ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() );
		$is_offer_page    = ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::resolve_active_offer_id() > 0 );

		if ( ! $is_checkout_page && ! $is_sp_direct && ! $is_offer_page ) {
			return;
		}

		wp_enqueue_script(
			'wcipc-incomplete-capture',
			WCIPC_URL . 'assets/js/incomplete-orders-capture.js',
			array( 'jquery' ),
			WCIPC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'wcipc-incomplete-capture',
			'wcipcIncompleteCapture',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'wcipc_incomplete_capture_nonce' ),
				'captureDelay'  => max( 3, min( 600, intval( $settings['capture_delay'] ?? 15 ) ) ),
				'onlyValidBd'   => ! empty( $settings['only_valid_bd_phone'] ) ? 1 : 0,
				'activeOfferId' => class_exists( 'WCIPC_Checkout_Customizer' ) ? intval( WCIPC_Checkout_Customizer::resolve_active_offer_id() ) : 0,
			)
		);
	}

	/**
	 * Frontend AJAX endpoint: capture or update an incomplete checkout lead safely.
	 */
	public function ajax_save_incomplete_order() {
		if ( ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => 'License inactive.' ), 403 );
		}

		$settings = self::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			wp_send_json_error( array( 'message' => 'Capture disabled.' ), 403 );
		}

		check_ajax_referer( 'wcipc_incomplete_capture_nonce', 'security' );

		// Per-IP rate limiting on public capture endpoint (prevents DB flooding / DoS).
		$req_ip = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_client_ip() : '';
		if ( '' !== $req_ip && '0.0.0.0' !== $req_ip ) {
			$rl_key   = 'wcipc_inc_rl_' . md5( $req_ip );
			$rl_count = intval( get_transient( $rl_key ) );
			if ( $rl_count >= 30 ) {
				wp_send_json_error( array( 'message' => 'Too many capture requests. Please try again later.' ), 429 );
			}
			set_transient( $rl_key, $rl_count + 1, 5 * MINUTE_IN_SECONDS );
		}

		if ( ! self::ensure_table_exists() ) {
			wp_send_json_error( array( 'message' => 'Database table unavailable.' ), 500 );
		}

		$raw_data = isset( $_POST['data'] ) && is_array( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : array();

		$name      = isset( $raw_data['name'] ) ? substr( sanitize_text_field( trim( (string) $raw_data['name'] ) ), 0, 250 ) : '';
		$address   = isset( $raw_data['address'] ) ? substr( sanitize_textarea_field( trim( (string) $raw_data['address'] ) ), 0, 1000 ) : '';
		$raw_phone = isset( $raw_data['phone'] ) ? substr( sanitize_text_field( trim( (string) $raw_data['phone'] ) ), 0, 40 ) : '';
		$size       = isset( $raw_data['billing_select_size'] ) ? sanitize_text_field( trim( (string) $raw_data['billing_select_size'] ) ) : '';
		$color      = isset( $raw_data['billing_color'] ) ? sanitize_text_field( trim( (string) $raw_data['billing_color'] ) ) : '';
		$color_note = isset( $raw_data['billing_color_note'] ) ? sanitize_text_field( trim( (string) $raw_data['billing_color_note'] ) ) : '';
		$offer_id  = isset( $raw_data['offer_id'] ) ? absint( $raw_data['offer_id'] ) : 0;
		$src_url   = isset( $raw_data['source_url'] ) ? esc_url_raw( substr( (string) $raw_data['source_url'], 0, 490 ) ) : '';
		$sess_tok  = isset( $raw_data['session_token'] ) ? sanitize_key( substr( (string) $raw_data['session_token'], 0, 60 ) ) : '';

		// Reject unexpected alphabetic/symbol garbage in phone input immediately.
		if ( class_exists( 'WCIPC_Protection' ) && WCIPC_Protection::has_invalid_phone_chars( $raw_phone ) ) {
			wp_send_json_error( array( 'message' => 'Invalid characters in phone number.' ), 400 );
		}

		// Normalize phone using FunnelCrafts's Bangladeshi/international normalizer.
		$phone_norm = class_exists( 'WCIPC_Protection' )
			? WCIPC_Protection::normalize_phone( $raw_phone )
			: preg_replace( '/\D+/', '', $raw_phone );

		// Strictly capture ONLY valid 11-digit Bangladeshi mobile numbers (013-019, non-junk) when enabled (default ON).
		$only_valid_bd = ! empty( $settings['only_valid_bd_phone'] );
		if ( $only_valid_bd ) {
			$bd_valid = class_exists( 'WCIPC_Protection' )
				? WCIPC_Protection::is_valid_bd_mobile( $phone_norm )
				: (bool) preg_match( '/^01[3-9]\d{8}$/', $phone_norm );
			if ( ! $bd_valid ) {
				wp_send_json_error( array( 'message' => 'Only valid 11-digit Bangladeshi mobile numbers are captured.' ), 400 );
			}
		} elseif ( strlen( $phone_norm ) < 8 || ( class_exists( 'WCIPC_Protection' ) && WCIPC_Protection::is_junk_phone( $phone_norm ) ) ) {
			wp_send_json_error( array( 'message' => 'Valid phone number is required to save incomplete lead.' ), 400 );
		}

		// Skip permanently blocklisted phone numbers so blocked spammers never clutter Incomplete Orders.
		if ( class_exists( 'WCIPC_Protection' ) ) {
			$prot_opts = WCIPC_Protection::get_settings();
			if ( WCIPC_Protection::is_phone_blocked( $phone_norm, $prot_opts['blocked_phones'] ?? '' ) ) {
				wp_send_json_error( array( 'message' => 'Phone number is blocklisted.' ), 403 );
			}
		}

		// Collect dynamic custom checkout fields (Size, Color & any FunnelCrafts custom fields), bounded to prevent DB bloat.
		$clean_custom = array();
		if ( ! empty( $raw_data['custom_fields'] ) && is_array( $raw_data['custom_fields'] ) ) {
			foreach ( $raw_data['custom_fields'] as $ck => $cv ) {
				if ( count( $clean_custom ) >= 20 ) {
					break;
				}
				$k = substr( sanitize_text_field( trim( (string) $ck ) ), 0, 80 );
				$v = substr( sanitize_text_field( trim( (string) $cv ) ), 0, 250 );
				if ( '' !== $k && '' !== $v ) {
					$clean_custom[ $k ] = $v;
				}
			}
		}
		if ( '' !== $size && empty( $clean_custom['Size'] ) ) {
			$clean_custom['Size'] = $size;
		}
		if ( '' !== $color && empty( $clean_custom['Color'] ) ) {
			$clean_custom['Color'] = $color;
		}
		if ( '' !== $color_note && empty( $clean_custom['Color Note'] ) ) {
			$clean_custom['Color Note'] = $color_note;
		}

		// Build cart items snapshot from WooCommerce cart (falls back cleanly if cart is temporarily unloaded).
		$processed_cart = array();
		$cart_total     = 0.0;

		if ( function_exists( 'WC' ) ) {
			if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
				wc_load_cart();
			}
			if ( WC()->cart ) {
				$cart_items = WC()->cart->get_cart();
				if ( is_array( $cart_items ) && ! empty( $cart_items ) ) {
					foreach ( $cart_items as $item ) {
						$pid          = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
						$vid          = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;
						$qty          = max( 1, isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 1 );
						$line_total   = isset( $item['line_total'] ) ? floatval( $item['line_total'] ) : 0.0;
						$prod         = ( $vid > 0 ? wc_get_product( $vid ) : null ) ?: ( $pid > 0 ? wc_get_product( $pid ) : null );
						$product_name = $prod ? wp_strip_all_tags( $prod->get_name() ) : 'Product #' . $pid;
						if ( $line_total <= 0 && $prod ) {
							$line_total = floatval( $prod->get_price() ) * $qty;
						}
						$thumb_url = '';
						if ( $prod ) {
							$img_id = intval( $prod->get_image_id() );
							if ( $img_id <= 0 && $prod->is_type( 'variation' ) ) {
								$parent_p = wc_get_product( $prod->get_parent_id() );
								if ( $parent_p ) {
									$img_id = intval( $parent_p->get_image_id() );
								}
							}
							if ( $img_id > 0 ) {
								$thumb_url = (string) wp_get_attachment_image_url( $img_id, 'thumbnail' );
							}
						}

						// Also pull variation attributes if present.
						$var_size  = $size;
						$var_color = $color;
						if ( ! empty( $item['variation'] ) && is_array( $item['variation'] ) ) {
							foreach ( $item['variation'] as $vk => $vv ) {
								$vv_clean = sanitize_text_field( trim( (string) $vv ) );
								if ( '' === $vv_clean ) {
									continue;
								}
								$target = class_exists( 'WCIPC_Checkout_Customizer' )
									? WCIPC_Checkout_Customizer::classify_crm_field_target( (string) $vk, (string) $vk )
									: '';
								if ( '' === $var_size && ( 'size' === $target || false !== strpos( strtolower( (string) $vk ), 'size' ) ) ) {
									$var_size = $vv_clean;
								} elseif ( '' === $var_color && ( 'color' === $target || false !== strpos( strtolower( (string) $vk ), 'color' ) || false !== strpos( strtolower( (string) $vk ), 'colour' ) ) ) {
									$var_color = $vv_clean;
								}
							}
						}

						$processed_cart[] = array(
							'product_id'      => $pid,
							'variation_id'    => $vid,
							'product_name'    => sanitize_text_field( $product_name ),
							'thumb'           => esc_url_raw( $thumb_url ),
							'quantity'        => $qty,
							'price'           => function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $line_total, 2 ) : number_format( $line_total, 2, '.', '' ),
							'variation_size'  => $var_size,
							'variation_color' => $var_color,
						);
						$cart_total += $line_total;
					}
					$wc_total = floatval( WC()->cart->get_total( 'edit' ) );
					if ( $wc_total > 0 ) {
						$cart_total = $wc_total;
					}
				}
			}
		}

		if ( empty( $processed_cart ) ) {
			wp_send_json_error( array( 'message' => 'Cart is empty.' ), 400 );
		}

		// Guard against late-arriving blur XHR or beforeunload sendBeacon AFTER customer already completed a real order!
		$last10 = strlen( $phone_norm ) >= 10 ? substr( $phone_norm, -10 ) : $phone_norm;
		if ( ! empty( $settings['auto_remove_completed'] ) ) {
			if ( '' !== $last10 && get_transient( 'wcipc_inc_done_ph_' . md5( $last10 ) ) ) {
				wp_send_json_success( array( 'message' => 'Skipped — order already completed.', 'skipped' => true ) );
			}
			if ( '' !== $sess_tok && get_transient( 'wcipc_inc_done_sess_' . md5( $sess_tok ) ) ) {
				wp_send_json_success( array( 'message' => 'Skipped — session order already completed.', 'skipped' => true ) );
			}
			if ( self::has_very_recent_real_order_for_phone( $phone_norm, 180 ) ) {
				$this->cleanup_completed_order( $phone_norm, $sess_tok );
				wp_send_json_success( array( 'message' => 'Skipped — matching order recently placed.', 'skipped' => true ) );
			}
		}

		global $wpdb;
		$table_name   = self::get_table_name();
		$expiry_secs  = max( 60, intval( $settings['expiry_seconds'] ?? 1800 ) );
		$utc_tz       = new DateTimeZone( 'UTC' );
		$now_dt       = new DateTimeImmutable( 'now', $utc_tz );
		$now_mysql    = $now_dt->format( 'Y-m-d H:i:s' );
		$cutoff_mysql = $now_dt->modify( '-' . $expiry_secs . ' seconds' )->format( 'Y-m-d H:i:s' );
		$client_ip    = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_client_ip() : '';

		$phone_candidates = class_exists( 'WCIPC_Protection' )
			? WCIPC_Protection::build_phone_query_candidates( $phone_norm )
			: array_values( array_unique( array_filter( array( $phone_norm, $raw_phone, $last10 ) ) ) );
		if ( ! empty( $raw_phone ) && ! in_array( $raw_phone, $phone_candidates, true ) ) {
			$phone_candidates[] = $raw_phone;
		}
		if ( empty( $phone_candidates ) ) {
			$phone_candidates = array( $phone_norm );
		}
		$ph_in     = implode( ',', array_fill( 0, count( $phone_candidates ), '%s' ) );
		$row_params = array_merge( $phone_candidates, $phone_candidates );
		$sess_sql   = '';
		if ( '' !== $sess_tok ) {
			$sess_sql     = ' OR session_token = %s';
			$row_params[] = $sess_tok;
		}

		// STRICT UNIQUE DATA CHECK: match ANY existing lead in `incomplete_orders` using indexed phone/session columns.
		$existing_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, name, address, phone, phone_normalized, cart_items, custom_fields, cart_total, status
				 FROM {$table_name}
				 WHERE phone_normalized IN ({$ph_in})
				    OR phone IN ({$ph_in}){$sess_sql}
				 ORDER BY id DESC
				 LIMIT 1",
				$row_params
			),
			ARRAY_A
		);

		$existing_id   = is_array( $existing_row ) ? intval( $existing_row['id'] ?? 0 ) : 0;
		$display_phone = '' !== $phone_norm ? $phone_norm : $raw_phone;
		$cart_json     = wp_json_encode( $processed_cart, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$custom_json   = wp_json_encode( $clean_custom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $existing_id > 0 ) {
			$prev_name    = trim( (string) ( $existing_row['name'] ?? '' ) );
			$prev_address = trim( (string) ( $existing_row['address'] ?? '' ) );
			$prev_cart    = (string) ( $existing_row['cart_items'] ?? '' );
			$prev_custom  = (string) ( $existing_row['custom_fields'] ?? '' );
			$prev_status  = (string) ( $existing_row['status'] ?? 'Incomplete' );

			// Preserve previously captured non-empty name/address if a subsequent capture left one empty.
			$merged_name    = '' !== $name ? $name : $prev_name;
			$merged_address = '' !== $address ? $address : $prev_address;

			// Build canonical cart comparison signature (product_id + variation_id + quantity).
			$new_cart_sig = array();
			foreach ( $processed_cart as $pc ) {
				$new_cart_sig[] = intval( $pc['product_id'] ?? 0 ) . ':' . intval( $pc['variation_id'] ?? 0 ) . ':' . intval( $pc['quantity'] ?? 1 );
			}
			sort( $new_cart_sig );

			$old_cart_arr = json_decode( $prev_cart, true );
			$old_cart_sig = array();
			if ( is_array( $old_cart_arr ) ) {
				foreach ( $old_cart_arr as $oc ) {
					$old_cart_sig[] = intval( $oc['product_id'] ?? 0 ) . ':' . intval( $oc['variation_id'] ?? 0 ) . ':' . intval( $oc['quantity'] ?? 1 );
				}
				sort( $old_cart_sig );
			}

			$same_data = (
				strtolower( $merged_name ) === strtolower( $prev_name ) &&
				strtolower( $merged_address ) === strtolower( $prev_address ) &&
				$new_cart_sig === $old_cart_sig &&
				(string) $custom_json === $prev_custom
			);

			// If identical data already exists (or lead is already handled as Confirm/Reject/Hold with same cart), skip completely!
			if ( $same_data || ( 'Incomplete' !== $prev_status && $new_cart_sig === $old_cart_sig ) ) {
				wp_send_json_success( array( 'message' => 'Duplicate incomplete lead skipped.', 'duplicate' => true ) );
			}

			// Data became richer or changed on an existing lead -> UPDATE the single existing row in place (never create a duplicate!).
			// Refresh `created_at` so `dizara-order-sync-api` (`WHERE created_at > $since AND name != '' AND address != ''`)
			// pushes the completed lead to the connected CRM on the next poll!
			$update_fields = array(
				'session_token'    => $sess_tok,
				'name'             => $merged_name,
				'address'          => $merged_address,
				'phone'            => $display_phone,
				'phone_normalized' => $phone_norm,
				'custom_fields'    => is_string( $custom_json ) ? $custom_json : '{}',
				'cart_items'       => is_string( $cart_json ) ? $cart_json : '[]',
				'cart_total'       => round( $cart_total, 2 ),
				'offer_id'         => $offer_id,
				'source_url'       => $src_url,
				'ip_address'       => $client_ip,
				'created_at'       => $now_mysql,
				'updated_at'       => $now_mysql,
			);
			$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%s', '%s', '%s', '%s' );

			$updated = $wpdb->update( $table_name, $update_fields, array( 'id' => $existing_id ), $formats, array( '%d' ) );
			if ( false === $updated ) {
				wp_send_json_error( array( 'message' => 'Failed to update incomplete order.' ), 500 );
			}
		} else {
			$inserted = $wpdb->insert(
				$table_name,
				array(
					'session_token'    => $sess_tok,
					'name'             => $name,
					'address'          => $address,
					'phone'            => $display_phone,
					'phone_normalized' => $phone_norm,
					'custom_fields'    => is_string( $custom_json ) ? $custom_json : '{}',
					'cart_items'       => is_string( $cart_json ) ? $cart_json : '[]',
					'cart_total'       => round( $cart_total, 2 ),
					'offer_id'         => $offer_id,
					'source_url'       => $src_url,
					'ip_address'       => $client_ip,
					'status'           => 'Incomplete',
					'created_at'       => $now_mysql,
					'updated_at'       => $now_mysql,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				wp_send_json_error( array( 'message' => 'Failed to save incomplete order.' ), 500 );
			}
		}

		self::flush_pending_count_cache();
		wp_send_json_success( array( 'message' => 'Incomplete order saved.' ) );
	}

	/**
	 * Remove matching incomplete order record once a real WooCommerce order is placed.
	 */
	/**
	 * Fast indexed check whether a real WooCommerce order was placed for this normalized phone within the last N seconds.
	 */
	private static function has_very_recent_real_order_for_phone( $norm_phone, $seconds = 180 ) {
		$last10 = strlen( $norm_phone ) >= 10 ? substr( $norm_phone, -10 ) : $norm_phone;
		if ( strlen( $last10 ) < 8 ) {
			return false;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}

		$candidates = class_exists( 'WCIPC_Protection' )
			? WCIPC_Protection::build_phone_query_candidates( $norm_phone )
			: array_values( array_unique( array_filter( array( $norm_phone, $last10, '0' . $last10, '+88' . $norm_phone, '88' . $norm_phone ) ) ) );
		if ( empty( $candidates ) ) {
			return false;
		}

		$cutoff_gmt   = gmdate( 'Y-m-d H:i:s', time() - max( 30, intval( $seconds ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $candidates ), '%s' ) );
		$is_hpos      = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $is_hpos ) {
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

	/**
	 * Fast indexed Auto-Remove: deletes matching Incomplete rows by indexed phone variants and checkout session token,
	 * then locks out late-arriving XHR / sendBeacon ghosts for 10 minutes.
	 */
	private function cleanup_completed_order( $raw_phone = '', $session_token = '' ) {
		$settings = self::get_settings();
		if ( empty( $settings['auto_remove_completed'] ) || ! self::ensure_table_exists() ) {
			return;
		}

		$raw_phone = trim( (string) $raw_phone );
		$sess_tok  = sanitize_key( substr( trim( (string) $session_token ), 0, 60 ) );
		if ( '' === $sess_tok && ! empty( $_POST['wcipc_inc_session_token'] ) ) {
			$sess_tok = sanitize_key( substr( (string) wp_unslash( $_POST['wcipc_inc_session_token'] ), 0, 60 ) );
		}

		$norm = '' !== $raw_phone
			? ( class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::normalize_phone( $raw_phone ) : preg_replace( '/\D+/', '', $raw_phone ) )
			: '';
		$last10 = strlen( $norm ) >= 10 ? substr( $norm, -10 ) : $norm;

		if ( strlen( $norm ) < 6 && '' === $sess_tok ) {
			return;
		}

		$req_key = $last10 . '|' . $sess_tok;
		if ( ! empty( self::$cleaned_this_req[ $req_key ] ) ) {
			return;
		}
		self::$cleaned_this_req[ $req_key ] = true;

		// Set 10-minute server-side lock so late blur XHR / beforeunload sendBeacon NEVER re-inserts this lead!
		if ( strlen( $last10 ) >= 8 ) {
			set_transient( 'wcipc_inc_done_ph_' . md5( $last10 ), 1, 10 * MINUTE_IN_SECONDS );
		}
		if ( '' !== $sess_tok ) {
			set_transient( 'wcipc_inc_done_sess_' . md5( $sess_tok ), 1, 10 * MINUTE_IN_SECONDS );
		}

		global $wpdb;
		$table_name = self::get_table_name();
		$conds      = array();
		$params     = array();

		if ( strlen( $norm ) >= 6 ) {
			$candidates = class_exists( 'WCIPC_Protection' )
				? WCIPC_Protection::build_phone_query_candidates( $norm )
				: array_values( array_unique( array_filter( array( $norm, $raw_phone, $last10 ) ) ) );
			if ( '' !== $raw_phone && ! in_array( $raw_phone, $candidates, true ) ) {
				$candidates[] = $raw_phone;
			}
			$in_ph  = implode( ',', array_fill( 0, count( $candidates ), '%s' ) );
			$conds[] = "phone_normalized IN ({$in_ph})";
			$params  = array_merge( $params, $candidates );
			$conds[] = "phone IN ({$in_ph})";
			$params  = array_merge( $params, $candidates );
		}

		if ( '' !== $sess_tok ) {
			$conds[]  = 'session_token = %s';
			$params[] = $sess_tok;
		}

		if ( empty( $conds ) ) {
			return;
		}

		$or_sql = implode( ' OR ', $conds );
		$deleted_rows = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table_name}
				 WHERE status IN ('Incomplete', '')
				   AND ({$or_sql})",
				$params
			)
		);
		if ( intval( $deleted_rows ) > 0 ) {
			self::flush_pending_count_cache();
		}
	}

	public function remove_on_order_processed( $order_id, $posted_data = array(), $order = null ) {
		if ( ! ( $order instanceof WC_Order ) && $order_id > 0 ) {
			$order = wc_get_order( intval( $order_id ) );
		}
		$phone = ( $order instanceof WC_Order ) ? $order->get_billing_phone() : ( $posted_data['billing_phone'] ?? '' );
		$sess  = isset( $_POST['wcipc_inc_session_token'] ) ? sanitize_key( wp_unslash( $_POST['wcipc_inc_session_token'] ) ) : '';
		$this->cleanup_completed_order( $phone, $sess );
	}

	public function remove_on_store_api_order( $order ) {
		if ( $order instanceof WC_Order ) {
			$sess = isset( $_POST['wcipc_inc_session_token'] ) ? sanitize_key( wp_unslash( $_POST['wcipc_inc_session_token'] ) ) : '';
			$this->cleanup_completed_order( $order->get_billing_phone(), $sess );
		}
	}

	public function remove_on_new_order( $order_id, $order = null ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return; // Do not remove leads when an admin manually creates a draft order in wp-admin.
		}
		if ( ! ( $order instanceof WC_Order ) && $order_id > 0 ) {
			$order = wc_get_order( intval( $order_id ) );
		}
		if ( $order instanceof WC_Order ) {
			$sess = isset( $_POST['wcipc_inc_session_token'] ) ? sanitize_key( wp_unslash( $_POST['wcipc_inc_session_token'] ) ) : '';
			$this->cleanup_completed_order( $order->get_billing_phone(), $sess );
		}
	}

	public function remove_on_thankyou( $order_id ) {
		if ( $order_id > 0 && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( intval( $order_id ) );
			if ( $order instanceof WC_Order ) {
				$this->cleanup_completed_order( $order->get_billing_phone(), '' );
			}
		}
	}

	/**
	 * Build personalized WhatsApp follow-up message for a captured incomplete lead.
	 */
	private static function build_wa_message( $template, $name, array $cart_items ) {
		$first_product = '';
		if ( ! empty( $cart_items[0]['product_name'] ) ) {
			$first_product = (string) $cart_items[0]['product_name'];
		}
		$customer_name = '' !== trim( (string) $name ) ? trim( (string) $name ) : __( 'Customer', 'funnelcrafts' );
		return str_replace(
			array( '{name}', '{product}' ),
			array( $customer_name, '' !== $first_product ? $first_product : __( 'your selected product', 'funnelcrafts' ) ),
			(string) $template
		);
	}

	/**
	 * Render styled cart items + custom attributes list inside the Incomplete Orders dashboard table.
	 */
	private static function render_cart_items_cell( $cart_json, $custom_json ) {
		$items  = json_decode( (string) $cart_json, true );
		$custom = json_decode( (string) $custom_json, true );
		$curr   = self::get_clean_currency_symbol();

		if ( ! is_array( $items ) || empty( $items ) ) {
			return '<span class="wcipc-inc-muted">' . esc_html__( 'No items', 'funnelcrafts' ) . '</span>';
		}

		ob_start();
		echo '<div class="wcipc-inc-items-list">';
		foreach ( $items as $it ) {
			$pname = isset( $it['product_name'] ) ? (string) $it['product_name'] : '';
			$qty   = max( 1, intval( $it['quantity'] ?? 1 ) );
			$price = isset( $it['price'] ) ? (string) $it['price'] : '0.00';
			$thumb = isset( $it['thumb'] ) ? (string) $it['thumb'] : '';
			$size  = isset( $it['variation_size'] ) ? trim( (string) $it['variation_size'] ) : '';
			$color = isset( $it['variation_color'] ) ? trim( (string) $it['variation_color'] ) : '';

			echo '<div class="wcipc-inc-item-row">';
			if ( '' !== $thumb ) {
				echo '<img src="' . esc_url( $thumb ) . '" alt="" width="34" height="34" class="wcipc-inc-item-thumb">';
			}
			echo '<div class="wcipc-inc-item-meta">';
			echo '<div class="wcipc-inc-item-title">' . esc_html( $pname ) . '</div>';
			echo '<div class="wcipc-inc-item-sub">';
			echo '<span>&times;' . esc_html( $qty ) . '</span>';
			echo '<span class="wcipc-inc-dot">&middot;</span>';
			echo '<strong>' . esc_html( self::format_store_money( floatval( $price ), true ) ) . '</strong>';
			if ( '' !== $size ) {
				echo '<span class="wcipc-inc-attr-pill">' . esc_html__( 'Size:', 'funnelcrafts' ) . ' ' . esc_html( $size ) . '</span>';
			}
			if ( '' !== $color ) {
				echo '<span class="wcipc-inc-attr-pill">' . esc_html__( 'Color:', 'funnelcrafts' ) . ' ' . esc_html( $color ) . '</span>';
			}
			echo '</div></div></div>';
		}

		if ( is_array( $custom ) && ! empty( $custom ) ) {
			$extra_pills = array();
			foreach ( $custom as $ck => $cv ) {
				$k_low = strtolower( (string) $ck );
				if ( 'size' === $k_low || 'color' === $k_low ) {
					continue;
				}
				$extra_pills[] = '<span class="wcipc-inc-attr-pill">' . esc_html( $ck ) . ': ' . esc_html( $cv ) . '</span>';
			}
			if ( ! empty( $extra_pills ) ) {
				echo '<div class="wcipc-inc-extra-attrs">' . implode( '', $extra_pills ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		echo '</div>';

		return ob_get_clean();
	}

	/**
	 * Admin AJAX: Fetch filtered & paginated Incomplete Orders HTML + live KPI stats.
	 */
	public function ajax_fetch_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}

		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		if ( ! self::ensure_table_exists() ) {
			wp_send_json_error( array( 'message' => __( 'Incomplete orders database table could not be initialized.', 'funnelcrafts' ) ), 500 );
		}

		global $wpdb;
		$table_name     = self::get_table_name();
		$settings       = self::get_settings();
		$prot_settings  = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::get_settings() : array();
		$items_per_page = max( 5, min( 100, intval( $settings['items_per_page'] ?? 15 ) ) );
		$current_page   = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;
		$offset         = ( $current_page - 1 ) * $items_per_page;

		$where  = array();
		$params = array();

		$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
		if ( '' !== $search ) {
			$norm_search = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::normalize_phone( $search ) : preg_replace( '/\D+/', '', $search );
			$like_raw    = '%' . $wpdb->esc_like( $search ) . '%';
			if ( '' !== $norm_search ) {
				$like_norm = '%' . $wpdb->esc_like( $norm_search ) . '%';
				$where[]   = '(phone LIKE %s OR phone_normalized LIKE %s OR name LIKE %s OR address LIKE %s)';
				$params[]  = $like_raw;
				$params[]  = $like_norm;
				$params[]  = $like_raw;
				$params[]  = $like_raw;
			} else {
				$where[]  = '(phone LIKE %s OR name LIKE %s OR address LIKE %s)';
				$params[] = $like_raw;
				$params[] = $like_raw;
				$params[] = $like_raw;
			}
		}

		$status_filter = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '';
		if ( in_array( $status_filter, array( 'Incomplete', 'Hold', 'Confirm', 'Reject' ), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status_filter;
		}

		$start_date = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '';
		$end_date   = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : '';
		$wp_tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			try {
				$s_utc    = ( new DateTimeImmutable( $start_date . ' 00:00:00', $wp_tz ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
				$where[]  = 'created_at >= %s';
				$params[] = $s_utc;
			} catch ( \Throwable $e ) {}
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			try {
				$e_utc    = ( new DateTimeImmutable( $end_date . ' 23:59:59', $wp_tz ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
				$where[]  = 'created_at <= %s';
				$params[] = $e_utc;
			} catch ( \Throwable $e ) {}
		}

		$where_sql = ! empty( $where ) ? ( ' WHERE ' . implode( ' AND ', $where ) ) : '';

		if ( ! empty( $params ) ) {
			$total_orders = intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table_name}{$where_sql}", $params ) ) );
		} else {
			$total_orders = intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" ) );
		}

		$q_params   = $params;
		$q_params[] = $items_per_page;
		$q_params[] = $offset;

		$orders      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table_name}{$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $q_params ) );
		$total_pages = max( 1, intval( ceil( $total_orders / $items_per_page ) ) );
		$stats       = self::get_dashboard_stats();
		$curr        = self::get_clean_currency_symbol();
		$wa_template = (string) ( $settings['wa_message_template'] ?? '' );
		$ret_url     = admin_url( 'admin.php?page=wc-instant-checkout&view=incomplete_orders' );

		ob_start();
		if ( empty( $orders ) ) :
			?>
			<div class="wcipc-empty-state" style="padding:44px 20px;">
				<div class="wcipc-empty-icon">
					<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
				</div>
				<h3><?php esc_html_e( 'No Incomplete Orders Match Your Filters', 'funnelcrafts' ); ?></h3>
				<p><?php esc_html_e( 'When shoppers enter their phone number on any FunnelCrafts or WooCommerce checkout and leave without completing the order, their details will appear here automatically for instant call & WhatsApp recovery.', 'funnelcrafts' ); ?></p>
			</div>
			<?php
		else :
			?>
			<div class="wcipc-inc-table-wrap">
				<table class="wcipc-table wcipc-inc-table">
					<thead>
						<tr>
							<th style="width:36px;text-align:center;"><input type="checkbox" id="wcipc-inc-select-all" aria-label="<?php esc_attr_e( 'Select all', 'funnelcrafts' ); ?>"></th>
							<th style="width:92px;"><?php esc_html_e( 'Lead & Time', 'funnelcrafts' ); ?></th>
							<th style="width:210px;"><?php esc_html_e( 'Customer & Address', 'funnelcrafts' ); ?></th>
							<th style="width:215px;"><?php esc_html_e( 'Phone · Direct & WhatsApp Call', 'funnelcrafts' ); ?></th>
							<th><?php esc_html_e( 'Cart Items & Value', 'funnelcrafts' ); ?></th>
							<th style="width:155px;"><?php esc_html_e( 'Status', 'funnelcrafts' ); ?></th>
							<th style="width:130px;text-align:right;"><?php esc_html_e( 'Actions', 'funnelcrafts' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $orders as $ord ) :
							$oid         = intval( $ord->id );
							$status      = (string) $ord->status;
							$row_cls     = 'wcipc-inc-row--' . strtolower( $status );
							$display_ph  = '' !== trim( (string) $ord->phone_normalized ) ? (string) $ord->phone_normalized : (string) $ord->phone;
							$cart_arr    = json_decode( (string) $ord->cart_items, true );
							$cart_arr    = is_array( $cart_arr ) ? $cart_arr : array();
							$tel_href    = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::format_tel_href( $display_ph ) : ( 'tel:' . $display_ph );
							$wa_msg      = self::build_wa_message( $wa_template, (string) $ord->name, $cart_arr );
							$wa_href     = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::format_whatsapp_url( $display_ph, $wa_msg ) : '';
							$operator    = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::detect_bd_operator( $display_ph ) : '';
							$is_valid_bd = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::is_valid_bd_mobile( $display_ph ) : true;
							$is_blocked  = class_exists( 'WCIPC_Protection' ) && WCIPC_Protection::is_phone_blocked( $display_ph, $prot_settings['blocked_phones'] ?? '' );
							$utc_ts      = self::parse_local_datetime_to_utc_ts( (string) $ord->created_at );
							/* translators: %s: human-readable time difference */
							$human_ago   = $utc_ts ? sprintf( __( '%s ago', 'funnelcrafts' ), human_time_diff( $utc_ts, time() ) ) : '';
							$offer_label = '';
							if ( intval( $ord->offer_id ) > 0 ) {
								$of_obj      = class_exists( 'WCIPC_Offers' ) ? WCIPC_Offers::get( intval( $ord->offer_id ) ) : null;
								/* translators: %d: offer ID */
								$offer_label = $of_obj ? $of_obj['name'] : sprintf( __( 'Offer #%d', 'funnelcrafts' ), intval( $ord->offer_id ) );
							}
							?>
							<tr class="wcipc-inc-row <?php echo esc_attr( $row_cls ); ?>" data-lead-id="<?php echo esc_attr( $oid ); ?>">
								<td style="text-align:center;">
									<input type="checkbox" class="wcipc-inc-checkbox" value="<?php echo esc_attr( $oid ); ?>">
								</td>
								<td>
									<div class="wcipc-inc-id-badge">#<?php echo esc_html( $oid ); ?></div>
									<div class="wcipc-inc-time">
										<?php echo esc_html( $human_ago ?: (string) $ord->created_at ); ?>
									</div>
									<?php if ( $utc_ts > 0 ) : ?>
										<time class="wcipc-inc-date-sub wcipc-inc-local-time" data-utc-ts="<?php echo esc_attr( $utc_ts ); ?>" datetime="<?php echo esc_attr( gmdate( 'c', $utc_ts ) ); ?>">
											<?php echo esc_html( wp_date( 'M j, g:i A', $utc_ts ) ); ?>
										</time>
									<?php endif; ?>
								</td>
								<td>
									<div class="wcipc-inc-cust-name"><?php echo '' !== trim( (string) $ord->name ) ? esc_html( (string) $ord->name ) : '<span class="wcipc-inc-muted">' . esc_html__( 'Unnamed Visitor', 'funnelcrafts' ) . '</span>'; ?></div>
									<?php if ( '' !== trim( (string) $ord->address ) ) : ?>
										<div class="wcipc-inc-cust-addr"><?php echo esc_html( (string) $ord->address ); ?></div>
									<?php endif; ?>
									<?php if ( '' !== $offer_label ) : ?>
										<span class="wcipc-chip wcipc-chip--slate" style="margin-top:5px;"><?php echo esc_html( $offer_label ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<div class="wcipc-inc-phone-top">
										<a href="<?php echo esc_url( $tel_href ); ?>" class="wcipc-inc-phone-link" title="<?php esc_attr_e( 'Tap to place a direct call', 'funnelcrafts' ); ?>">
											<?php echo esc_html( $display_ph ); ?>
										</a>
										<button type="button" class="wcipc-inc-copy-phone" data-phone="<?php echo esc_attr( $display_ph ); ?>" title="<?php esc_attr_e( 'Copy phone number', 'funnelcrafts' ); ?>">
											<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
										</button>
									</div>

									<div class="wcipc-inc-phone-badges">
										<?php if ( '' !== $operator ) : ?>
											<span class="wcipc-inc-op-badge wcipc-inc-op--<?php echo esc_attr( strtolower( $operator ) ); ?>"><?php echo esc_html( $operator ); ?></span>
										<?php elseif ( ! $is_valid_bd ) : ?>
											<span class="wcipc-inc-op-badge wcipc-inc-op--invalid"><?php esc_html_e( 'Invalid BD', 'funnelcrafts' ); ?></span>
										<?php endif; ?>
										<?php if ( $is_blocked ) : ?>
											<span class="wcipc-inc-op-badge wcipc-inc-op--blocked"><?php esc_html_e( 'Blocked', 'funnelcrafts' ); ?></span>
										<?php endif; ?>
									</div>

									<div class="wcipc-inc-call-actions">
										<?php if ( '' !== $tel_href ) : ?>
											<a href="<?php echo esc_url( $tel_href ); ?>" class="wcipc-inc-call-btn wcipc-inc-call-btn--tel" title="<?php esc_attr_e( 'Direct Phone Call', 'funnelcrafts' ); ?>">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
												<span><?php esc_html_e( 'Call', 'funnelcrafts' ); ?></span>
											</a>
										<?php endif; ?>
										<?php if ( '' !== $wa_href ) : ?>
											<a href="<?php echo esc_url( $wa_href ); ?>" target="_blank" rel="noopener noreferrer" class="wcipc-inc-call-btn wcipc-inc-call-btn--wa" title="<?php esc_attr_e( 'Open in WhatsApp for Call or Follow-Up Chat', 'funnelcrafts' ); ?>">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/></svg>
												<span><?php esc_html_e( 'WhatsApp', 'funnelcrafts' ); ?></span>
											</a>
										<?php endif; ?>
									</div>
								</td>
								<td>
									<?php echo self::render_cart_items_cell( $ord->cart_items, $ord->custom_fields ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<?php if ( floatval( $ord->cart_total ) > 0 ) : ?>
										<div class="wcipc-inc-total-pill">
											<?php
											printf(
												/* translators: %s: formatted cart total */
												esc_html__( 'Total: %s', 'funnelcrafts' ),
												esc_html( self::format_store_money( floatval( $ord->cart_total ), true ) )
											);
											?>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<select class="wcipc-select wcipc-inc-status-select" data-lead-id="<?php echo esc_attr( $oid ); ?>">
										<option value="Incomplete" <?php selected( $status, 'Incomplete' ); ?>><?php esc_html_e( 'Incomplete', 'funnelcrafts' ); ?></option>
										<option value="Hold" <?php selected( $status, 'Hold' ); ?>><?php esc_html_e( 'Hold', 'funnelcrafts' ); ?></option>
										<option value="Confirm" <?php selected( $status, 'Confirm' ); ?>><?php esc_html_e( 'Confirm', 'funnelcrafts' ); ?></option>
										<option value="Reject" <?php selected( $status, 'Reject' ); ?>><?php esc_html_e( 'Reject', 'funnelcrafts' ); ?></option>
									</select>
								</td>
								<td style="text-align:right;">
									<div class="wcipc-inc-row-actions">
										<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm wcipc-inc-save-status" data-lead-id="<?php echo esc_attr( $oid ); ?>">
											<?php esc_html_e( 'Save', 'funnelcrafts' ); ?>
										</button>
										<?php if ( ! $is_blocked && '' !== $display_ph ) :
											$blk_url = wp_nonce_url(
												add_query_arg(
													array(
														'action'   => 'wcipc_quick_block_entity',
														'type'     => 'phone',
														'value'    => $display_ph,
														'redirect' => $ret_url,
													),
													admin_url( 'admin-post.php' )
												),
												'wcipc_quick_block_nonce'
											);
											/* translators: %s: customer phone number */
											$blk_confirm_msg = sprintf( __( 'Permanently block %s from placing orders?', 'funnelcrafts' ), $display_ph );
											?>
											<a href="<?php echo esc_url( $blk_url ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" title="<?php esc_attr_e( 'Block this phone number in Fraud Shield', 'funnelcrafts' ); ?>" onclick="return confirm('<?php echo esc_js( $blk_confirm_msg ); ?>');">
												<?php esc_html_e( 'Block', 'funnelcrafts' ); ?>
											</a>
										<?php endif; ?>
										<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-inc-delete-single" data-lead-id="<?php echo esc_attr( $oid ); ?>" title="<?php esc_attr_e( 'Delete lead', 'funnelcrafts' ); ?>">
											&times;
										</button>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="wcipc-inc-pagination">
					<span class="wcipc-inc-page-info">
						<?php
						printf(
							/* translators: 1: current page number, 2: total pages, 3: total leads count */
							esc_html__( 'Showing page %1$d of %2$d (%3$d total leads)', 'funnelcrafts' ),
							absint( $current_page ),
							absint( $total_pages ),
							absint( $total_orders )
						);
						?>
					</span>
					<div class="wcipc-inc-page-btns">
						<?php
						$start_p = max( 1, $current_page - 2 );
						$end_p   = min( $total_pages, $current_page + 2 );
						if ( $current_page > 1 ) {
							echo '<button type="button" class="wcipc-inc-page-btn" data-page="' . esc_attr( $current_page - 1 ) . '">&larr;</button>';
						}
						for ( $p = $start_p; $p <= $end_p; $p++ ) {
							$act = ( $p === $current_page ) ? ' is-active' : '';
							echo '<button type="button" class="wcipc-inc-page-btn' . esc_attr( $act ) . '" data-page="' . esc_attr( $p ) . '">' . esc_html( $p ) . '</button>';
						}
						if ( $current_page < $total_pages ) {
							echo '<button type="button" class="wcipc-inc-page-btn" data-page="' . esc_attr( $current_page + 1 ) . '">&rarr;</button>';
						}
						?>
					</div>
				</div>
			<?php endif; ?>
			<?php
		endif;

		wp_send_json_success(
			array(
				'html'        => ob_get_clean(),
				'stats'       => $stats,
				'total_count' => $total_orders,
				'currency'    => $curr,
			)
		);
	}

	/**
	 * Admin AJAX: Update status of a single incomplete order lead.
	 */
	public function ajax_update_status() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		$lead_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '';
		$allowed = array( 'Incomplete', 'Hold', 'Confirm', 'Reject' );

		if ( $lead_id <= 0 || ! in_array( $status, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid lead ID or status.', 'funnelcrafts' ) ), 400 );
		}

		global $wpdb;
		$updated = $wpdb->update(
			self::get_table_name(),
			array(
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $lead_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			wp_send_json_error( array( 'message' => __( 'Failed to update lead status.', 'funnelcrafts' ) ), 500 );
		}

		self::flush_pending_count_cache();
		wp_send_json_success(
			array(
				/* translators: 1: lead ID, 2: lead status */
				'message' => sprintf( __( 'Lead #%1$d marked as %2$s.', 'funnelcrafts' ), $lead_id, $status ),
				'stats'   => self::get_dashboard_stats(),
			)
		);
	}

	/**
	 * Admin AJAX: Delete one or multiple selected incomplete order leads.
	 */
	public function ajax_delete_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		$ids = isset( $_POST['order_ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['order_ids'] ) ) : array();
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No leads selected.', 'funnelcrafts' ) ), 400 );
		}

		global $wpdb;
		$table        = self::get_table_name();
		$deleted = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$deleted     += intval( $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $chunk ) ) );
		}
		self::flush_pending_count_cache();

		wp_send_json_success(
			array(
				/* translators: %d: number of deleted leads */
				'message' => sprintf( __( 'Deleted %d incomplete lead(s).', 'funnelcrafts' ), intval( $deleted ) ),
				'stats'   => self::get_dashboard_stats(),
			)
		);
	}


	/**
	 * Admin AJAX: Purge all existing rows whose phone number is NOT a valid 11-digit Bangladeshi mobile number.
	 */
	public function ajax_clean_invalid_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		if ( ! self::ensure_table_exists() ) {
			wp_send_json_error( array( 'message' => __( 'Database table unavailable.', 'funnelcrafts' ) ), 500 );
		}

		global $wpdb;
		$table      = self::get_table_name();
		$rows       = $wpdb->get_results( "SELECT id, phone, phone_normalized FROM {$table}", ARRAY_A );
		$invalid_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$ph       = '' !== trim( (string) ( $r['phone_normalized'] ?? '' ) ) ? (string) $r['phone_normalized'] : (string) ( $r['phone'] ?? '' );
				$is_valid = class_exists( 'WCIPC_Protection' )
					? WCIPC_Protection::is_valid_bd_mobile( $ph )
					: (bool) preg_match( '/^01[3-9]\d{8}$/', $ph );
				if ( ! $is_valid ) {
					$invalid_ids[] = absint( $r['id'] );
				}
			}
		}

		$deleted = 0;
		if ( ! empty( $invalid_ids ) ) {
			foreach ( array_chunk( $invalid_ids, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$deleted     += intval( $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $chunk ) ) );
			}
			self::flush_pending_count_cache();
		}

		wp_send_json_success(
			array(
				'message' => $deleted > 0
					/* translators: %d: number of cleaned leads */
					? sprintf( __( 'Cleaned %d invalid BD phone lead(s).', 'funnelcrafts' ), $deleted )
					: __( 'No invalid BD phone leads found.', 'funnelcrafts' ),
				'deleted' => $deleted,
				'stats'   => self::get_dashboard_stats(),
			)
		);
	}


	/**
	 * Admin AJAX: Remove duplicate phone rows from `incomplete_orders`, preserving the newest/richest unique lead per phone.
	 */
	public function ajax_dedupe_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		if ( ! self::ensure_table_exists() ) {
			wp_send_json_error( array( 'message' => __( 'Database table unavailable.', 'funnelcrafts' ) ), 500 );
		}

		global $wpdb;
		$table   = self::get_table_name();
		$rows    = $wpdb->get_results( "SELECT id, phone, phone_normalized FROM {$table} ORDER BY id DESC", ARRAY_A );
		$seen    = array();
		$dup_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$raw_p = '' !== trim( (string) ( $r['phone_normalized'] ?? '' ) ) ? (string) $r['phone_normalized'] : (string) ( $r['phone'] ?? '' );
				$norm  = class_exists( 'WCIPC_Protection' ) ? WCIPC_Protection::normalize_phone( $raw_p ) : preg_replace( '/\D+/', '', $raw_p );
				$k10   = strlen( $norm ) >= 10 ? substr( $norm, -10 ) : $norm;
				if ( '' === $k10 ) {
					continue;
				}
				if ( isset( $seen[ $k10 ] ) ) {
					$dup_ids[] = absint( $r['id'] );
				} else {
					$seen[ $k10 ] = true;
				}
			}
		}

		$deleted = 0;
		if ( ! empty( $dup_ids ) ) {
			foreach ( array_chunk( $dup_ids, 500 ) as $chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$deleted     += intval( $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $chunk ) ) );
			}
			self::flush_pending_count_cache();
		}

		wp_send_json_success(
			array(
				'message' => $deleted > 0
					/* translators: %d: number of removed duplicate leads */
					? sprintf( __( 'Removed %d duplicate incomplete lead(s).', 'funnelcrafts' ), $deleted )
					: __( 'No duplicate leads found.', 'funnelcrafts' ),
				'deleted' => $deleted,
				'stats'   => self::get_dashboard_stats(),
			)
		);
	}

	/**
	 * Admin AJAX: Export selected incomplete orders (returns structured rows for instant CSV or JSON download).
	 */
	public function ajax_export_orders() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'funnelcrafts' ) ), 403 );
		}
		check_ajax_referer( 'wcipc_incomplete_admin_nonce', 'nonce' );

		$ids = isset( $_POST['order_ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['order_ids'] ) ) : array();
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select at least one lead to export.', 'funnelcrafts' ) ), 400 );
		}

		global $wpdb;
		$table        = self::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id IN ({$placeholders}) ORDER BY id DESC", $ids ), ARRAY_A );

		wp_send_json_success( array( 'data' => is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Save Incomplete Orders capture settings from the dedicated dashboard settings drawer.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}
		check_admin_referer( 'wcipc_save_incomplete_nonce' );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$posted = wp_unslash( $_POST );
		$defs   = self::get_default_settings();

		$clean = array(
			'enabled'               => ! empty( $posted['wcipc_inc_enabled'] ),
			'capture_delay'         => max( 3, min( 600, intval( $posted['wcipc_inc_delay'] ?? 15 ) ) ),
			'expiry_seconds'        => max( 60, min( 86400, intval( $posted['wcipc_inc_expiry'] ?? 1800 ) ) ),
			'items_per_page'        => max( 5, min( 100, intval( $posted['wcipc_inc_per_page'] ?? 15 ) ) ),
			'auto_remove_completed' => ! empty( $posted['wcipc_inc_auto_remove'] ),
			'only_valid_bd_phone'   => ! empty( $posted['wcipc_inc_only_valid_bd'] ),
			'wa_message_template'   => isset( $posted['wcipc_inc_wa_msg'] ) ? sanitize_textarea_field( $posted['wcipc_inc_wa_msg'] ) : $defs['wa_message_template'],
		);

		update_option( self::OPTION_KEY, $clean, false );
		self::reset_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'wc-instant-checkout',
					'view'        => 'incomplete_orders',
					'inc_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

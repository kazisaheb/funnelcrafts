<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Offers {

	const OPTION_KEY      = 'wcipc_offers';
	const NEXT_ID_KEY     = 'wcipc_offer_next_id';
	const MIGRATED_KEY    = 'wcipc_offers_migrated_v5';
	const MIGRATED_V6_KEY = 'wcipc_offers_migrated_v6';

	private static $offers_cache = null;

	/**
	 * Reset in-memory offers cache after write operations.
	 */
	private static $excluded_nav_cache = null;

	public static function reset_cache() {
		self::$offers_cache = null;
		wp_cache_delete( self::OPTION_KEY, 'wcipc' );
		self::flush_nav_exclude_cache();
	}

	/**
	 * Clear cached list of FunnelCrafts funnel & Thank You page IDs excluded from default theme menus.
	 */
	public static function flush_nav_exclude_cache() {
		self::$excluded_nav_cache = null;
		delete_transient( 'wcipc_excluded_nav_page_ids' );
		wp_cache_delete( 'wcipc_excluded_nav_page_ids', 'wcipc' );
	}

	/**
	 * Collect all FunnelCrafts Offer Landing Pages and Thank You Pages (including legacy/orphaned funnel pages)
	 * so auto-generated WordPress theme headers (Block `core/page-list` & Classic `wp_page_menu`) stay clean.
	 * Cached in transient + object cache for zero overhead on regular frontend page loads.
	 *
	 * @return int[]
	 */
	public static function get_excluded_nav_page_ids() {
		if ( ! apply_filters( 'wcipc_hide_funnel_pages_from_nav', true ) ) {
			return array();
		}

		if ( null !== self::$excluded_nav_cache ) {
			return self::$excluded_nav_cache;
		}

		$cached = wp_cache_get( 'wcipc_excluded_nav_page_ids', 'wcipc' );
		if ( is_array( $cached ) ) {
			self::$excluded_nav_cache = $cached;
			return self::$excluded_nav_cache;
		}

		$transient = get_transient( 'wcipc_excluded_nav_page_ids' );
		if ( is_array( $transient ) ) {
			self::$excluded_nav_cache = array_values( array_unique( array_filter( array_map( 'intval', $transient ) ) ) );
			wp_cache_set( 'wcipc_excluded_nav_page_ids', self::$excluded_nav_cache, 'wcipc', 12 * HOUR_IN_SECONDS );
			return self::$excluded_nav_cache;
		}

		$ids = array();

		// 1. All pages linked directly to active offers (Landing Page + Thank You Page).
		foreach ( self::get_all() as $offer ) {
			if ( ! empty( $offer['offer_page_id'] ) ) {
				$ids[] = intval( $offer['offer_page_id'] );
			}
			if ( ! empty( $offer['thankyou_page_id'] ) ) {
				$ids[] = intval( $offer['thankyou_page_id'] );
			}
		}

		// 2. Single Product Direct Checkout custom Thank You page if configured.
		if ( class_exists( 'WCIPC_Single_Product' ) ) {
			$sp = WCIPC_Single_Product::get_settings();
			if ( ! empty( $sp['thankyou_page_id'] ) ) {
				$ids[] = intval( $sp['thankyou_page_id'] );
			}
		}

		// 3. All pages marked by FunnelCrafts metadata or containing FunnelCrafts shortcodes / Elementor widgets
		//    (also catches previously duplicated or deleted offer landing & Thank You pages on existing sites).
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$meta_ids = $wpdb->get_col(
				"SELECT DISTINCT pm.post_id
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = 'page'
				   AND p.post_status = 'publish'
				   AND (
					   (pm.meta_key = '_wcipc_is_funnel_page' AND pm.meta_value = '1')
					   OR (pm.meta_key = '_wcipc_has_checkout' AND pm.meta_value = '1')
					   OR (pm.meta_key = '_wcipc_linked_offer_id' AND pm.meta_value <> '' AND pm.meta_value <> '0')
					   OR (pm.meta_key = '_elementor_data' AND (pm.meta_value LIKE '%wcipc_instant_checkout%' OR pm.meta_value LIKE '%wcipc_thankyou_widget%'))
				   )"
			);
			if ( is_array( $meta_ids ) ) {
				foreach ( $meta_ids as $mid ) {
					$ids[] = intval( $mid );
				}
			}

			$content_ids = $wpdb->get_col(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'page'
				  AND post_status = 'publish'
				  AND (post_content LIKE '%custom_product_checkout%' OR post_content LIKE '%wcipc_thankyou%')"
			);
			if ( is_array( $content_ids ) ) {
				foreach ( $content_ids as $cid ) {
					$ids[] = intval( $cid );
				}
			}
		}

		// Never accidentally exclude core WooCommerce Shop / Cart / Checkout / My Account or Front Page.
		$protected_ids = array_filter(
			array(
				intval( get_option( 'page_on_front', 0 ) ),
				intval( get_option( 'page_for_posts', 0 ) ),
				function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'shop' ) ) : 0,
				function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'cart' ) ) : 0,
				function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'checkout' ) ) : 0,
				function_exists( 'wc_get_page_id' ) ? intval( wc_get_page_id( 'myaccount' ) ) : 0,
			)
		);

		$ids = array_values( array_diff( array_unique( array_filter( $ids ) ), $protected_ids ) );

		self::$excluded_nav_cache = $ids;
		set_transient( 'wcipc_excluded_nav_page_ids', $ids, 12 * HOUR_IN_SECONDS );
		wp_cache_set( 'wcipc_excluded_nav_page_ids', $ids, 'wcipc', 12 * HOUR_IN_SECONDS );

		return self::$excluded_nav_cache;
	}

	/**
	 * Exclude funnel & Thank You pages from classic `wp_list_pages()`.
	 */
	public static function filter_wp_list_pages_excludes( $exclude_array ) {
		if ( is_admin() ) {
			return $exclude_array;
		}
		$excluded = self::get_excluded_nav_page_ids();
		if ( empty( $excluded ) ) {
			return $exclude_array;
		}
		return array_values( array_unique( array_merge( (array) $exclude_array, $excluded ) ) );
	}

	/**
	 * Exclude funnel & Thank You pages from classic fallback `wp_page_menu()`.
	 */
	public static function filter_wp_page_menu_args( $args ) {
		if ( is_admin() || ! is_array( $args ) ) {
			return $args;
		}
		$excluded = self::get_excluded_nav_page_ids();
		if ( empty( $excluded ) ) {
			return $args;
		}
		$existing = array();
		if ( ! empty( $args['exclude'] ) ) {
			$existing = is_array( $args['exclude'] )
				? array_map( 'intval', $args['exclude'] )
				: array_map( 'intval', explode( ',', (string) $args['exclude'] ) );
		}
		$merged          = array_values( array_unique( array_filter( array_merge( $existing, $excluded ) ) ) );
		$args['exclude'] = implode( ',', $merged );
		return $args;
	}

	/**
	 * Exclude funnel & Thank You pages from frontend `get_pages()` (used by Block Themes `core/page-list` inside `core/navigation`).
	 */
	public static function filter_frontend_get_pages( $pages, $parsed_args = array() ) {
		if ( is_admin() || empty( $pages ) || ! is_array( $pages ) ) {
			return $pages;
		}
		// Never strip pages when caller explicitly requested specific page IDs via `include`.
		if ( is_array( $parsed_args ) && ! empty( $parsed_args['include'] ) ) {
			return $pages;
		}
		$excluded = self::get_excluded_nav_page_ids();
		if ( empty( $excluded ) ) {
			return $pages;
		}
		$excluded_map = array_flip( $excluded );
		$filtered     = array();
		foreach ( $pages as $page ) {
			$pid = is_object( $page ) && isset( $page->ID ) ? intval( $page->ID ) : intval( $page );
			if ( ! isset( $excluded_map[ $pid ] ) ) {
				$filtered[] = $page;
			}
		}
		return $filtered;
	}

	/**
	 * Index `_wcipc_has_checkout` and `_wcipc_linked_offer_id` at save time so runtime page loads
	 * never scan post_content or parse large `_elementor_data` JSON documents (P2).
	 */
	public static function index_post_checkout_meta( $post_id, $post = null ) {
		$post_id = intval( $post_id );
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			$post = get_post( $post_id );
		}
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post', 'product' ), true ) ) {
			return;
		}

		$has_checkout = false;
		$offer_id     = 0;

		if ( strpos( (string) $post->post_content, 'custom_product_checkout' ) !== false ) {
			$has_checkout = true;
			if ( preg_match( '/\[custom_product_checkout[^\]]*\b(?:offer|id)=["\']?(\d+)["\']?/i', (string) $post->post_content, $m ) ) {
				$offer_id = intval( $m[1] );
			}
		}

		if ( ! $has_checkout && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			$el_data = (string) get_post_meta( $post_id, '_elementor_data', true );
			if ( '' !== $el_data ) {
				if ( preg_match( '/"widgetType"\s*:\s*"wcipc_instant_checkout".*?"saved_offer_id"\s*:\s*"?(\d+)"?/s', $el_data, $m ) ) {
					$has_checkout = true;
					$offer_id     = intval( $m[1] );
				} elseif ( strpos( $el_data, 'custom_product_checkout' ) !== false ) {
					$has_checkout = true;
					if ( preg_match( '/\[custom_product_checkout[^\]]*\b(?:offer|id)=["\']?(\d+)["\']?/i', stripslashes( $el_data ), $m ) ) {
						$offer_id = intval( $m[1] );
					}
				} elseif ( strpos( $el_data, 'wcipc_instant_checkout' ) !== false ) {
					$has_checkout = true;
				}
			}
		}

		$is_ty_page = ( strpos( (string) $post->post_content, 'wcipc_thankyou' ) !== false );
		if ( ! $is_ty_page && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			$el_raw = (string) get_post_meta( $post_id, '_elementor_data', true );
			if ( '' !== $el_raw && strpos( $el_raw, 'wcipc_thankyou' ) !== false ) {
				$is_ty_page = true;
			}
		}

		// Preserve explicit offer-to-page link so saving in Elementor never accidentally marks a linked offer page as non-checkout.
		$existing_linked = intval( get_post_meta( $post_id, '_wcipc_linked_offer_id', true ) );
		if ( ! $has_checkout && $existing_linked > 0 ) {
			$has_checkout = true;
			$offer_id     = $existing_linked;
		}

		$prev_has_checkout = (string) get_post_meta( $post_id, '_wcipc_has_checkout', true );
		$prev_is_funnel    = (string) get_post_meta( $post_id, '_wcipc_is_funnel_page', true );

		if ( $has_checkout ) {
			update_post_meta( $post_id, '_wcipc_has_checkout', '1' );
			update_post_meta( $post_id, '_wcipc_is_funnel_page', '1' );
			if ( $offer_id > 0 ) {
				update_post_meta( $post_id, '_wcipc_linked_offer_id', $offer_id );
			}
		} else {
			update_post_meta( $post_id, '_wcipc_has_checkout', '0' );
			if ( $is_ty_page ) {
				update_post_meta( $post_id, '_wcipc_is_funnel_page', '1' );
			}
		}

		// Only invalidate the nav exclusion cache when a page's funnel/checkout state actually changed (avoids DB scans on product/post saves).
		if ( 'page' === $post->post_type ) {
			$new_has_checkout = $has_checkout ? '1' : '0';
			$new_is_funnel    = ( $has_checkout || $is_ty_page ) ? '1' : $prev_is_funnel;
			if ( $prev_has_checkout !== $new_has_checkout || $prev_is_funnel !== $new_is_funnel ) {
				self::flush_nav_exclude_cache();
			}
		}
	}

	/**
	 * Migrate legacy v4/v5 settings cleanly into per-offer storage.
	 */
	public static function maybe_migrate_legacy() {
		// Step 1: v4 single-offer -> Offer #1 migration.
		if ( ! get_option( self::MIGRATED_KEY ) ) {
			$existing_offers = get_option( self::OPTION_KEY, false );
			if ( false === $existing_offers || ! is_array( $existing_offers ) ) {
				$existing_offers = array();
			}

			if ( empty( $existing_offers ) ) {
				$legacy = get_option( 'wcipc_settings', array() );
				if ( is_array( $legacy ) && ! empty( $legacy['items'] ) ) {
					$defaults           = self::get_empty_offer();
					$existing_offers[1] = array_merge(
						$defaults,
						array(
							'id'          => 1,
							'name'        => __( 'Default Offer', 'funnelcrafts' ),
							'items'       => is_array( $legacy['items'] ) ? $legacy['items'] : array(),
							'default_id'  => isset( $legacy['default_id'] ) ? intval( $legacy['default_id'] ) : 0,
							'heading'     => isset( $legacy['heading'] ) ? sanitize_text_field( $legacy['heading'] ) : $defaults['heading'],
							'theme_color' => ! empty( $legacy['theme_color'] ) ? ( sanitize_hex_color( $legacy['theme_color'] ) ?: '#16a34a' ) : '#16a34a',
							'badge_color' => ! empty( $legacy['badge_color'] ) ? ( sanitize_hex_color( $legacy['badge_color'] ) ?: '#e11d48' ) : '#e11d48',
							'updated_at'  => time(),
						)
					);
					update_option( self::OPTION_KEY, $existing_offers, false );
					update_option( self::NEXT_ID_KEY, 2, false );
					self::reset_cache();
				} else {
					update_option( self::OPTION_KEY, array(), false );
					update_option( self::NEXT_ID_KEY, 1, false );
					self::reset_cache();
				}
			}

			update_option( self::MIGRATED_KEY, 1, false );
		}

		// Step 2: v5 global checkout settings -> per-offer checkout_form migration.
		if ( ! get_option( self::MIGRATED_V6_KEY ) ) {
			$offers = self::get_all();
			if ( ! empty( $offers ) ) {
				$global_cf = class_exists( 'WCIPC_Checkout_Customizer' )
					? WCIPC_Checkout_Customizer::get_global_settings()
					: array();
				$changed   = false;

				foreach ( $offers as $oid => $offer ) {
					if ( ! is_array( $offer ) ) {
						continue;
					}
					if ( empty( $offer['checkout_form'] ) || ! is_array( $offer['checkout_form'] ) ) {
						$offers[ $oid ]['checkout_form'] = $global_cf;
						$changed                         = true;
					}
				}

				if ( $changed ) {
					update_option( self::OPTION_KEY, $offers, false );
					self::reset_cache();
				}
			}
			update_option( self::MIGRATED_V6_KEY, 1, false );
		}
	}

	/**
	 * Default blank offer structure (pre-seeded with Global Default checkout settings for fast creation).
	 */
	public static function get_empty_offer() {
		$default_cf = class_exists( 'WCIPC_Checkout_Customizer' )
			? WCIPC_Checkout_Customizer::get_global_settings()
			: array();

		return array(
			'id'                => 0,
			'name'              => '',
			'items'             => array( array( 'product_id' => 0, 'badge' => '' ) ),
			'default_id'        => 0,
			'heading'           => 'প্যাকেজ নির্বাচন করুন (Select Your Package):',
			'layout'            => 'vertical',
			'image_size'        => 56,
			'theme_color'       => '#ea580c',
			'badge_color'       => '#e11d48',
			// Optional Upsell Products Package Section (shown between Billing & Order Summary).
			'upsell_enabled'     => false,
			'upsell_heading'     => 'সাথে আরও যোগ করুন (Add Extra Products):',
			'upsell_items'       => array(),
			'upsell_layout'      => 'horizontal',
			'upsell_image_size'  => 56,
			'upsell_color'       => '#7c3aed',
			'upsell_badge_color' => '#f59e0b',
			// Auto-created / Associated Offer Landing Page (Elementor-ready).
			'offer_page_id'      => 0,
			// Independent Per-Offer Checkout Form (Tab 2: Billing & Custom Fields, Tab 3: Titles & Labels, Tab 4: Place Order Button).
			'checkout_form'     => $default_cf,
			// Independent Per-Offer Custom Thank You Page (Tab 5).
			'thankyou_enabled'  => true,
			'thankyou_canvas'   => true,
			'thankyou_page_id'  => 0,
			'thankyou_title'    => 'ধন্যবাদ! আপনার অর্ডার কনফার্ম হয়েছে',
			'thankyou_subtitle' => 'Thank you! Your order has been received.',
			'thankyou_message'  => "প্রিয় {customer_name}, আপনার অর্ডার #{order_number} সফলভাবে গ্রহণ করা হয়েছে।\nআমাদের প্রতিনিধি শীঘ্রই {phone} নম্বরে যোগাযোগ করে ডেলিভারি নিশ্চিত করবেন।",
			'thankyou_buttons'  => array(),
			// Optional Dedicated Per-Funnel Meta Pixel & TikTok Pixel + Server APIs (Tab 7).
			'pixel_enabled'       => false,
			'pixel_id'            => '',
			'capi_enabled'        => false,
			'capi_token'          => '',
			'pixel_test_code'     => '',
			'tiktok_enabled'      => false,
			'tiktok_pixel_id'     => '',
			'tiktok_eapi_enabled' => false,
			'tiktok_eapi_token'   => '',
			'tiktok_test_code'    => '',
			// Independent Landing Page Canvas & Per-Funnel Before/After Scripts, HTML & Custom CSS (Tab 8).
			'landing_canvas'         => false,
			'checkout_max_width'     => '960',
			'checkout_form_id'       => '',
			'scripts_enabled'           => true,
			'scripts_exclude_admins'    => false,
			'scripts_condition_mode'    => 'all',
			'scripts_condition_match'   => 'all',
			'scripts_conditions'        => array(),
			'scripts_conditional_rules' => array(),
			'before_checkout_code'      => '',
			'after_checkout_code'       => '',
			'updated_at'             => 0,
		);
	}

	/**
	 * Sanitize a funnel checkout form max-width setting ('680', '780', '960', '1140', 'full', or custom px 320-2400).
	 */
	public static function sanitize_checkout_max_width( $raw ) {
		$val = strtolower( trim( (string) $raw ) );
		if ( 'full' === $val || 'none' === $val || '100%' === $val ) {
			return 'full';
		}
		$num = intval( preg_replace( '/[^0-9]/', '', $val ) );
		if ( $num >= 320 && $num <= 2400 ) {
			return (string) $num;
		}
		return '960';
	}

	/**
	 * Sanitize an optional per-funnel custom checkout wrapper HTML ID (empty string if not set).
	 */
	public static function sanitize_checkout_form_id( $raw ) {
		$clean = ltrim( trim( (string) $raw ), '#' );
		$clean = preg_replace( '/[^A-Za-z0-9_-]/', '', $clean );
		if ( '' !== $clean && ! preg_match( '/^[A-Za-z_]/', $clean ) ) {
			$clean = preg_replace( '/^[^A-Za-z_]+/', '', $clean );
		}
		return substr( $clean, 0, 80 );
	}

	/**
	 * Normalize an offer record so all keys (including checkout_form & thankyou_buttons) are guaranteed valid.
	 */
	private static function normalize_offer( array $offer ) {
		$defaults = self::get_empty_offer();
		$merged   = wp_parse_args( $offer, $defaults );

		if ( ! is_array( $merged['thankyou_buttons'] ) ) {
			$merged['thankyou_buttons'] = array();
		}
		if ( ! is_array( $merged['upsell_items'] ) ) {
			$merged['upsell_items'] = array();
		}
		$merged['thankyou_canvas']        = ! empty( $merged['thankyou_canvas'] );
		$merged['landing_canvas']         = ! empty( $merged['landing_canvas'] );
		$merged['checkout_max_width']     = self::sanitize_checkout_max_width( $merged['checkout_max_width'] ?? '960' );
		$merged['checkout_form_id']       = self::sanitize_checkout_form_id( $merged['checkout_form_id'] ?? '' );
		$merged['scripts_enabled']         = ! empty( $merged['scripts_enabled'] );
		$merged['scripts_exclude_admins']  = ! empty( $merged['scripts_exclude_admins'] );
		$merged['scripts_condition_mode']  = ( isset( $merged['scripts_condition_mode'] ) && in_array( $merged['scripts_condition_mode'], array( 'all', 'include', 'exclude' ), true ) ) ? $merged['scripts_condition_mode'] : 'all';
		$merged['scripts_condition_match'] = ( isset( $merged['scripts_condition_match'] ) && 'any' === $merged['scripts_condition_match'] ) ? 'any' : 'all';
		$merged['scripts_conditions']        = class_exists( 'WCIPC_Custom_Scripts' )
			? WCIPC_Custom_Scripts::sanitize_url_conditions_array( $merged['scripts_conditions'] ?? array() )
			: ( is_array( $merged['scripts_conditions'] ?? null ) ? $merged['scripts_conditions'] : array() );
		$merged['scripts_conditional_rules'] = class_exists( 'WCIPC_Custom_Scripts' )
			? WCIPC_Custom_Scripts::sanitize_conditional_rules( $merged['scripts_conditional_rules'] ?? array(), WCIPC_Custom_Scripts::MAX_OFFER_CODE_BYTES )
			: ( is_array( $merged['scripts_conditional_rules'] ?? null ) ? $merged['scripts_conditional_rules'] : array() );
		$merged['before_checkout_code']      = (string) ( $merged['before_checkout_code'] ?? '' );
		$merged['after_checkout_code']     = (string) ( $merged['after_checkout_code'] ?? '' );

		if ( class_exists( 'WCIPC_Checkout_Customizer' ) ) {
			$raw_cf                  = isset( $offer['checkout_form'] ) && is_array( $offer['checkout_form'] ) ? $offer['checkout_form'] : array();
			$merged['checkout_form'] = WCIPC_Checkout_Customizer::merge_with_defaults( $raw_cf );
		}

		return $merged;
	}

	/**
	 * Return all saved offers keyed by integer Offer ID (memoized per request).
	 */
	public static function get_all() {
		if ( null !== self::$offers_cache ) {
			return self::$offers_cache;
		}
		$cached = wp_cache_get( self::OPTION_KEY, 'wcipc' );
		if ( is_array( $cached ) ) {
			self::$offers_cache = $cached;
			return self::$offers_cache;
		}
		$offers = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $offers ) ) {
			$offers = array();
		}
		ksort( $offers, SORT_NUMERIC );
		self::$offers_cache = $offers;
		wp_cache_set( self::OPTION_KEY, $offers, 'wcipc', HOUR_IN_SECONDS );
		return self::$offers_cache;
	}

	/**
	 * Return a single saved offer by ID, or null if not found.
	 */
	public static function get( $id ) {
		$id     = intval( $id );
		$offers = self::get_all();
		if ( $id > 0 && isset( $offers[ $id ] ) && is_array( $offers[ $id ] ) ) {
			return self::normalize_offer( $offers[ $id ] );
		}
		return null;
	}

	/**
	 * Return the first saved offer (used as fallback when [custom_product_checkout] is used without an offer ID).
	 */
	public static function get_default_offer() {
		$offers = self::get_all();
		if ( ! empty( $offers ) ) {
			$first = reset( $offers );
			if ( is_array( $first ) ) {
				return self::normalize_offer( $first );
			}
		}
		return null;
	}

	/**
	 * Create or update a saved offer (including its independent checkout_form & thankyou config) and return its ID.
	 */
	public static function save( array $data ) {
		$offers = self::get_all();
		$id     = isset( $data['id'] ) ? intval( $data['id'] ) : 0;

		if ( $id <= 0 || ! isset( $offers[ $id ] ) ) {
			$next_id = max( 1, intval( get_option( self::NEXT_ID_KEY, 1 ) ) );
			while ( isset( $offers[ $next_id ] ) ) {
				$next_id++;
			}
			$id = $next_id;
			update_option( self::NEXT_ID_KEY, $id + 1, false );
		}

		$clean_items = array();
		if ( ! empty( $data['items'] ) && is_array( $data['items'] ) ) {
			foreach ( $data['items'] as $row ) {
				$pid = isset( $row['product_id'] ) ? intval( $row['product_id'] ) : 0;
				if ( $pid > 0 ) {
					$clean_items[] = array(
						'product_id' => $pid,
						'badge'      => isset( $row['badge'] ) ? sanitize_text_field( $row['badge'] ) : '',
					);
				}
			}
		}

		$clean_upsells = array();
		if ( ! empty( $data['upsell_items'] ) && is_array( $data['upsell_items'] ) ) {
			foreach ( $data['upsell_items'] as $urow ) {
				$upid = isset( $urow['product_id'] ) ? intval( $urow['product_id'] ) : 0;
				if ( $upid > 0 ) {
					$clean_upsells[] = array(
						'product_id' => $upid,
						'badge'      => isset( $urow['badge'] ) ? sanitize_text_field( $urow['badge'] ) : '',
					);
				}
			}
		} elseif ( ! array_key_exists( 'upsell_items', $data ) && isset( $offers[ $id ]['upsell_items'] ) && is_array( $offers[ $id ]['upsell_items'] ) ) {
			$clean_upsells = $offers[ $id ]['upsell_items'];
		}

		$upsell_enabled     = array_key_exists( 'upsell_enabled', $data )
			? ! empty( $data['upsell_enabled'] )
			: ! empty( $offers[ $id ]['upsell_enabled'] );
		$upsell_heading     = array_key_exists( 'upsell_heading', $data )
			? sanitize_text_field( $data['upsell_heading'] )
			: ( isset( $offers[ $id ]['upsell_heading'] ) ? sanitize_text_field( $offers[ $id ]['upsell_heading'] ) : 'সাথে আরও যোগ করুন (Add Extra Products):' );
		$upsell_layout      = array_key_exists( 'upsell_layout', $data )
			? ( ( 'vertical' === $data['upsell_layout'] ) ? 'vertical' : 'horizontal' )
			: ( isset( $offers[ $id ]['upsell_layout'] ) && 'vertical' === $offers[ $id ]['upsell_layout'] ? 'vertical' : 'horizontal' );
		$upsell_image_size  = array_key_exists( 'upsell_image_size', $data )
			? max( 36, min( 180, intval( $data['upsell_image_size'] ) ) )
			: ( isset( $offers[ $id ]['upsell_image_size'] ) ? max( 36, min( 180, intval( $offers[ $id ]['upsell_image_size'] ) ) ) : 56 );
		$upsell_color       = array_key_exists( 'upsell_color', $data )
			? ( sanitize_hex_color( $data['upsell_color'] ) ?: '#7c3aed' )
			: ( ! empty( $offers[ $id ]['upsell_color'] ) ? ( sanitize_hex_color( $offers[ $id ]['upsell_color'] ) ?: '#7c3aed' ) : '#7c3aed' );
		$upsell_badge_color = array_key_exists( 'upsell_badge_color', $data )
			? ( sanitize_hex_color( $data['upsell_badge_color'] ) ?: '#f59e0b' )
			: ( ! empty( $offers[ $id ]['upsell_badge_color'] ) ? ( sanitize_hex_color( $offers[ $id ]['upsell_badge_color'] ) ?: '#f59e0b' ) : '#f59e0b' );

		$clean_buttons = array();
		if ( ! empty( $data['thankyou_buttons'] ) && is_array( $data['thankyou_buttons'] ) ) {
			foreach ( $data['thankyou_buttons'] as $btn ) {
				$label = isset( $btn['label'] ) ? sanitize_text_field( trim( $btn['label'] ) ) : '';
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
					'bg_color'   => ! empty( $btn['bg_color'] ) ? ( sanitize_hex_color( $btn['bg_color'] ) ?: '#16a34a' ) : '#16a34a',
					'text_color' => ! empty( $btn['text_color'] ) ? ( sanitize_hex_color( $btn['text_color'] ) ?: '#ffffff' ) : '#ffffff',
					'style'      => ( isset( $btn['style'] ) && 'outline' === $btn['style'] ) ? 'outline' : 'solid',
					'new_tab'    => ! empty( $btn['new_tab'] ),
				);
			}
		}

		$name = isset( $data['name'] ) ? sanitize_text_field( trim( $data['name'] ) ) : '';
		if ( '' === $name ) {
			/* translators: %d: offer ID */
			$name = sprintf( __( 'Offer #%d', 'funnelcrafts' ), $id );
		}

		// Preserve existing checkout_form if caller didn't supply one (e.g., 1-click Thank You page link).
		if ( isset( $data['checkout_form'] ) && is_array( $data['checkout_form'] ) ) {
			$checkout_form = class_exists( 'WCIPC_Checkout_Customizer' )
				? WCIPC_Checkout_Customizer::merge_with_defaults( $data['checkout_form'] )
				: $data['checkout_form'];
		} elseif ( isset( $offers[ $id ]['checkout_form'] ) && is_array( $offers[ $id ]['checkout_form'] ) ) {
			$checkout_form = $offers[ $id ]['checkout_form'];
		} else {
			$checkout_form = class_exists( 'WCIPC_Checkout_Customizer' )
				? WCIPC_Checkout_Customizer::get_global_settings()
				: array();
		}

		if ( array_key_exists( 'offer_page_id', $data ) ) {
			$offer_page_id = max( 0, intval( $data['offer_page_id'] ) );
		} elseif ( isset( $offers[ $id ]['offer_page_id'] ) ) {
			$offer_page_id = max( 0, intval( $offers[ $id ]['offer_page_id'] ) );
		} else {
			$offer_page_id = 0;
		}

		$layout     = ( isset( $data['layout'] ) && 'horizontal' === $data['layout'] ) ? 'horizontal' : 'vertical';
		$image_size = array_key_exists( 'image_size', $data )
			? max( 36, min( 180, intval( $data['image_size'] ) ) )
			: ( isset( $offers[ $id ]['image_size'] ) ? max( 36, min( 180, intval( $offers[ $id ]['image_size'] ) ) ) : 56 );

		$max_code_bytes         = class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::MAX_OFFER_CODE_BYTES : 204800;
		$landing_canvas         = array_key_exists( 'landing_canvas', $data )
			? ! empty( $data['landing_canvas'] )
			: ! empty( $offers[ $id ]['landing_canvas'] );
		$checkout_max_width     = array_key_exists( 'checkout_max_width', $data )
			? self::sanitize_checkout_max_width( $data['checkout_max_width'] )
			: self::sanitize_checkout_max_width( $offers[ $id ]['checkout_max_width'] ?? '960' );
		$checkout_form_id       = array_key_exists( 'checkout_form_id', $data )
			? self::sanitize_checkout_form_id( $data['checkout_form_id'] )
			: self::sanitize_checkout_form_id( $offers[ $id ]['checkout_form_id'] ?? '' );
		$scripts_enabled        = array_key_exists( 'scripts_enabled', $data )
			? ! empty( $data['scripts_enabled'] )
			: ( isset( $offers[ $id ]['scripts_enabled'] ) ? ! empty( $offers[ $id ]['scripts_enabled'] ) : true );
		$scripts_exclude_admins = array_key_exists( 'scripts_exclude_admins', $data )
			? ! empty( $data['scripts_exclude_admins'] )
			: ! empty( $offers[ $id ]['scripts_exclude_admins'] );
		$raw_cond_mode = array_key_exists( 'scripts_condition_mode', $data )
			? (string) $data['scripts_condition_mode']
			: (string) ( $offers[ $id ]['scripts_condition_mode'] ?? 'all' );
		$scripts_condition_mode = in_array( $raw_cond_mode, array( 'all', 'include', 'exclude' ), true ) ? $raw_cond_mode : 'all';
		$scripts_condition_match = ( ( array_key_exists( 'scripts_condition_match', $data ) ? (string) $data['scripts_condition_match'] : (string) ( $offers[ $id ]['scripts_condition_match'] ?? 'all' ) ) === 'any' ) ? 'any' : 'all';
		$raw_cond_rows = array_key_exists( 'scripts_conditions', $data )
			? $data['scripts_conditions']
			: ( $offers[ $id ]['scripts_conditions'] ?? array() );
		$scripts_conditions = class_exists( 'WCIPC_Custom_Scripts' )
			? WCIPC_Custom_Scripts::sanitize_url_conditions_array( $raw_cond_rows )
			: ( is_array( $raw_cond_rows ) ? $raw_cond_rows : array() );
		$raw_cond_rules = array_key_exists( 'scripts_conditional_rules', $data )
			? $data['scripts_conditional_rules']
			: ( $offers[ $id ]['scripts_conditional_rules'] ?? array() );
		$scripts_conditional_rules = class_exists( 'WCIPC_Custom_Scripts' )
			? WCIPC_Custom_Scripts::sanitize_conditional_rules( $raw_cond_rules, $max_code_bytes )
			: ( is_array( $raw_cond_rules ) ? $raw_cond_rules : array() );
		$before_checkout_code   = array_key_exists( 'before_checkout_code', $data )
			? ( class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::clean_raw_code( $data['before_checkout_code'], $max_code_bytes ) : trim( str_replace( "\0", '', (string) $data['before_checkout_code'] ) ) )
			: (string) ( $offers[ $id ]['before_checkout_code'] ?? '' );
		$after_checkout_code    = array_key_exists( 'after_checkout_code', $data )
			? ( class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::clean_raw_code( $data['after_checkout_code'], $max_code_bytes ) : trim( str_replace( "\0", '', (string) $data['after_checkout_code'] ) ) )
			: (string) ( $offers[ $id ]['after_checkout_code'] ?? '' );

		$offer = array(
			'id'                 => $id,
			'name'               => $name,
			'items'              => $clean_items,
			'default_id'         => isset( $data['default_id'] ) ? intval( $data['default_id'] ) : 0,
			'heading'            => isset( $data['heading'] ) ? sanitize_text_field( $data['heading'] ) : '',
			'layout'             => $layout,
			'image_size'         => $image_size,
			'theme_color'        => ! empty( $data['theme_color'] ) ? ( sanitize_hex_color( $data['theme_color'] ) ?: '#ea580c' ) : '#ea580c',
			'badge_color'        => ! empty( $data['badge_color'] ) ? ( sanitize_hex_color( $data['badge_color'] ) ?: '#e11d48' ) : '#e11d48',
			'upsell_enabled'     => $upsell_enabled,
			'upsell_heading'     => $upsell_heading,
			'upsell_items'       => $clean_upsells,
			'upsell_layout'      => $upsell_layout,
			'upsell_image_size'  => $upsell_image_size,
			'upsell_color'       => $upsell_color,
			'upsell_badge_color' => $upsell_badge_color,
			'offer_page_id'      => $offer_page_id,
			'checkout_form'      => $checkout_form,
			'thankyou_enabled'  => ! empty( $data['thankyou_enabled'] ),
			'thankyou_canvas'   => array_key_exists( 'thankyou_canvas', $data )
				? ! empty( $data['thankyou_canvas'] )
				: ( isset( $offers[ $id ]['thankyou_canvas'] ) ? ! empty( $offers[ $id ]['thankyou_canvas'] ) : true ),
			'thankyou_page_id'  => isset( $data['thankyou_page_id'] ) ? max( 0, intval( $data['thankyou_page_id'] ) ) : 0,
			'thankyou_title'    => isset( $data['thankyou_title'] ) ? sanitize_text_field( $data['thankyou_title'] ) : '',
			'thankyou_subtitle' => isset( $data['thankyou_subtitle'] ) ? sanitize_text_field( $data['thankyou_subtitle'] ) : '',
			'thankyou_message'  => isset( $data['thankyou_message'] ) ? wp_kses_post( $data['thankyou_message'] ) : '',
			'thankyou_buttons'  => $clean_buttons,
			'pixel_enabled'     => array_key_exists( 'pixel_enabled', $data ) ? ! empty( $data['pixel_enabled'] ) : ! empty( $offers[ $id ]['pixel_enabled'] ),
			'pixel_id'          => array_key_exists( 'pixel_id', $data ) ? preg_replace( '/\D+/', '', (string) $data['pixel_id'] ) : preg_replace( '/\D+/', '', (string) ( $offers[ $id ]['pixel_id'] ?? '' ) ),
			'capi_enabled'      => array_key_exists( 'capi_enabled', $data ) ? ! empty( $data['capi_enabled'] ) : ! empty( $offers[ $id ]['capi_enabled'] ),
			'capi_token'        => array_key_exists( 'capi_token', $data ) ? sanitize_textarea_field( trim( (string) $data['capi_token'] ) ) : trim( (string) ( $offers[ $id ]['capi_token'] ?? '' ) ),
			'pixel_test_code'   => array_key_exists( 'pixel_test_code', $data ) ? sanitize_text_field( trim( (string) $data['pixel_test_code'] ) ) : trim( (string) ( $offers[ $id ]['pixel_test_code'] ?? '' ) ),
			'tiktok_enabled'      => array_key_exists( 'tiktok_enabled', $data ) ? ! empty( $data['tiktok_enabled'] ) : ! empty( $offers[ $id ]['tiktok_enabled'] ),
			'tiktok_pixel_id'     => array_key_exists( 'tiktok_pixel_id', $data ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) $data['tiktok_pixel_id'] ) ) : preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) ( $offers[ $id ]['tiktok_pixel_id'] ?? '' ) ) ),
			'tiktok_eapi_enabled' => array_key_exists( 'tiktok_eapi_enabled', $data ) ? ! empty( $data['tiktok_eapi_enabled'] ) : ! empty( $offers[ $id ]['tiktok_eapi_enabled'] ),
			'tiktok_eapi_token'   => array_key_exists( 'tiktok_eapi_token', $data ) ? sanitize_textarea_field( trim( (string) $data['tiktok_eapi_token'] ) ) : trim( (string) ( $offers[ $id ]['tiktok_eapi_token'] ?? '' ) ),
			'tiktok_test_code'    => array_key_exists( 'tiktok_test_code', $data ) ? sanitize_text_field( trim( (string) $data['tiktok_test_code'] ) ) : trim( (string) ( $offers[ $id ]['tiktok_test_code'] ?? '' ) ),
			'landing_canvas'         => $landing_canvas,
			'checkout_max_width'     => $checkout_max_width,
			'checkout_form_id'       => $checkout_form_id,
			'scripts_enabled'           => $scripts_enabled,
			'scripts_exclude_admins'    => $scripts_exclude_admins,
			'scripts_condition_mode'    => $scripts_condition_mode,
			'scripts_condition_match'   => $scripts_condition_match,
			'scripts_conditions'        => $scripts_conditions,
			'scripts_conditional_rules' => $scripts_conditional_rules,
			'before_checkout_code'      => $before_checkout_code,
			'after_checkout_code'       => $after_checkout_code,
			'updated_at'             => time(),
		);

		$prev_offer_page_id = isset( $offers[ $id ]['offer_page_id'] ) ? intval( $offers[ $id ]['offer_page_id'] ) : 0;
		$prev_ty_page_id    = isset( $offers[ $id ]['thankyou_page_id'] ) ? intval( $offers[ $id ]['thankyou_page_id'] ) : 0;

		$offers[ $id ] = $offer;
		update_option( self::OPTION_KEY, $offers, false );
		self::reset_cache();

		// Clean up orphaned page metadata if the linked offer landing page or Thank You page was changed.
		if ( $prev_offer_page_id > 0 && $prev_offer_page_id !== $offer_page_id ) {
			$still_used = false;
			foreach ( $offers as $o_chk ) {
				if ( intval( $o_chk['offer_page_id'] ?? 0 ) === $prev_offer_page_id || intval( $o_chk['thankyou_page_id'] ?? 0 ) === $prev_offer_page_id ) {
					$still_used = true;
					break;
				}
			}
			if ( ! $still_used ) {
				delete_post_meta( $prev_offer_page_id, '_wcipc_linked_offer_id' );
				delete_post_meta( $prev_offer_page_id, '_wcipc_has_checkout' );
				delete_post_meta( $prev_offer_page_id, '_wcipc_is_funnel_page' );
			}
		}
		$new_ty_page_id = intval( $offer['thankyou_page_id'] ?? 0 );
		if ( $prev_ty_page_id > 0 && $prev_ty_page_id !== $new_ty_page_id ) {
			$still_used = false;
			foreach ( $offers as $o_chk ) {
				if ( intval( $o_chk['offer_page_id'] ?? 0 ) === $prev_ty_page_id || intval( $o_chk['thankyou_page_id'] ?? 0 ) === $prev_ty_page_id ) {
					$still_used = true;
					break;
				}
			}
			if ( ! $still_used ) {
				delete_post_meta( $prev_ty_page_id, '_wcipc_is_funnel_page' );
			}
		}

		if ( $offer_page_id > 0 && 'trash' !== get_post_status( $offer_page_id ) ) {
			update_post_meta( $offer_page_id, '_wcipc_linked_offer_id', $id );
			update_post_meta( $offer_page_id, '_wcipc_has_checkout', '1' );
			update_post_meta( $offer_page_id, '_wcipc_is_funnel_page', '1' );
		}
		if ( $new_ty_page_id > 0 && 'trash' !== get_post_status( $new_ty_page_id ) ) {
			update_post_meta( $new_ty_page_id, '_wcipc_is_funnel_page', '1' );
		}



		return $id;
	}

	/**
	 * Duplicate an existing offer (including its Billing/Custom Fields, Titles, Button & Thank You page).
	 */
	public static function duplicate( $id ) {
		$source = self::get( $id );
		if ( ! $source ) {
			return 0;
		}
		$source['id']               = 0;
		$source['name']             = $source['name'] . ' ' . __( '(Copy)', 'funnelcrafts' );
		$source['offer_page_id']    = 0;
		$source['thankyou_page_id'] = 0;
		return self::save( $source );
	}

	/**
	 * Delete an offer by ID.
	 */
	public static function delete( $id ) {
		$id     = intval( $id );
		$offers = self::get_all();
		if ( isset( $offers[ $id ] ) ) {
			unset( $offers[ $id ] );
			update_option( self::OPTION_KEY, $offers, false );
			self::reset_cache();
			return true;
		}
		return false;
	}

	/**
	 * Create a dedicated published WordPress / Elementor landing page titled with the Offer Name,
	 * pre-populated with the FunnelCrafts widget/shortcode, and associate it with the offer.
	 *
	 * @param int $offer_id Saved Offer ID.
	 * @return int Created Page ID, or 0 on failure.
	 */
	public static function create_offer_landing_page( $offer_id ) {
		$offer_id = intval( $offer_id );
		$offer    = self::get( $offer_id );
		if ( ! $offer ) {
			return 0;
		}

		$has_elementor = defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );
		$page_title    = '' !== trim( (string) $offer['name'] )
			? sanitize_text_field( $offer['name'] )
			/* translators: %d: offer ID */
			: sprintf( __( 'Offer #%d', 'funnelcrafts' ), $offer_id );

		$page_id = wp_insert_post(
			array(
				'post_title'   => $page_title,
				'post_content' => self::get_shortcode_string( $offer_id ),
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return 0;
		}

		// Store lightweight post meta for instant O(1) offer detection on page load.
		update_post_meta( $page_id, '_wcipc_linked_offer_id', $offer_id );
		update_post_meta( $page_id, '_wcipc_has_checkout', '1' );
		update_post_meta( $page_id, '_wcipc_is_funnel_page', '1' );

		// Pre-initialize Elementor canvas with our FunnelCrafts widget bound to this offer.
		if ( $has_elementor ) {
			$el_data = array(
				array(
					'id'       => substr( md5( 'wcipc_osec_' . $page_id . '_' . $offer_id ), 0, 7 ),
					'elType'   => 'section',
					'settings' => array(
						'content_width' => array( 'unit' => 'px', 'size' => 920 ),
					),
					'elements' => array(
						array(
							'id'       => substr( md5( 'wcipc_ocol_' . $page_id . '_' . $offer_id ), 0, 7 ),
							'elType'   => 'column',
							'settings' => array( '_column_size' => 100 ),
							'elements' => array(
								array(
									'id'         => substr( md5( 'wcipc_owid_' . $page_id . '_' . $offer_id ), 0, 7 ),
									'elType'     => 'widget',
									'widgetType' => 'wcipc_instant_checkout',
									'settings'   => array(
										'offer_source'   => 'saved_offer',
										'saved_offer_id' => strval( $offer_id ),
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

		// Persist association back to the offer.
		$offer['offer_page_id'] = intval( $page_id );
		self::save( $offer );

		return intval( $page_id );
	}

	/**
	 * Build clean shortcode string for an offer ID.
	 */
	public static function get_shortcode_string( $id ) {
		return sprintf( '[custom_product_checkout offer="%d"]', intval( $id ) );
	}
}

<?php
/**
 * Plugin Name:       FunnelCrafts
 * Plugin URI:        https://funnelcrafts.netlify.app/
 * Description:       All-in-one WooCommerce conversion & visual studio: high-converting one-page instant checkout funnels, optional upsells, Single Product Direct Checkout, Catalog & Shop customizer, Incomplete Orders recovery, COD fraud protection, JSON funnel export/import, Meta & TikTok Pixel + CAPI, Elementor-editable Thank You pages, and the integrated Sliders Studio responsive carousel engine.
 * Version:           1.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * WC tested up to:   9.6
 * Author:            Kazi Bella
 * Author URI:        https://wa.me/8801820701947?text=I%20need%20FunnelCrafts%20Pro%20support%20or%20license%20key.
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       funnelcrafts
 * Domain Path:       /languages
 * Update URI:        https://github.com/kazisaheb/funnelcrafts/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use YahnisElsts\PluginUpdateChecker\v6p0\PucFactory as FunnelCraftsPucFactory;
use YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api as FunnelCraftsPucVcsApi;

// Prevent fatal class/constant collisions if standalone legacy plugins are still active.
if (
	defined( 'FUNNELCRAFTS_VERSION' ) ||
	defined( 'WCIPC_VERSION' ) ||
	class_exists( 'WCIPC_License', false ) ||
	defined( 'SWIFTSLIDE_VERSION' ) ||
	class_exists( 'SwiftSlide_Plugin', false )
) {
	if ( is_admin() ) {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-warning"><p><strong>'
					. esc_html__( 'FunnelCrafts:', 'funnelcrafts' )
					. '</strong> '
					. esc_html__( 'A standalone copy of WocomPilot or SwiftSlide is currently active. FunnelCrafts already includes both engines — please deactivate the older standalone plugin(s) first.', 'funnelcrafts' )
					. '</p></div>';
			}
		);
	}
	return;
}

// FunnelCrafts unified constants.
define( 'FUNNELCRAFTS_VERSION', '1.3.0' );
define( 'FUNNELCRAFTS_FILE', __FILE__ );
define( 'FUNNELCRAFTS_PATH', plugin_dir_path( __FILE__ ) );
define( 'FUNNELCRAFTS_URL', plugin_dir_url( __FILE__ ) );

// Preserved internal constants for 100% backward compatibility across checkout & slider modules.
define( 'WCIPC_VERSION', '1.3.0' );
define( 'WCIPC_DB_VERSION', '8.4.0' );
define( 'WCIPC_PATH', FUNNELCRAFTS_PATH );
define( 'WCIPC_URL', FUNNELCRAFTS_URL );
define( 'WCIPC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WCIPC_PLUGIN_DIRNAME', dirname( WCIPC_PLUGIN_BASENAME ) );

define( 'SWIFTSLIDE_VERSION', '1.3.0' );
define( 'SWIFTSLIDE_PLUGIN_FILE', __FILE__ );
define( 'SWIFTSLIDE_PLUGIN_DIR', FUNNELCRAFTS_PATH );
define( 'SWIFTSLIDE_PLUGIN_URL', FUNNELCRAFTS_URL );
define( 'SWIFTSLIDE_CPT', 'swiftslide_slider' );

// GitHub Releases auto-update checker (YahnisElsts Plugin Update Checker v6.0).
// Loaded on plugins_loaded with conflict, PHP version, and exception guards so it never crashes wp-admin or login.
add_action(
	'plugins_loaded',
	function () {
		if ( version_compare( PHP_VERSION, '7.4.0', '<' ) ) {
			return;
		}
		if ( ! defined( 'WP_DEBUG' ) || ! defined( 'WP_PLUGIN_DIR' ) || ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			return;
		}
		if ( apply_filters( 'puc_is_slug_in_use-funnelcrafts', false ) ) {
			return;
		}
		if ( class_exists( 'Parsedown', false ) && ! method_exists( 'Parsedown', 'instance' ) ) {
			return;
		}

		$fc_puc_file = FUNNELCRAFTS_PATH . 'plugin-update-checker/plugin-update-checker.php';
		if ( ! is_readable( $fc_puc_file ) ) {
			return;
		}

		try {
			require_once $fc_puc_file;
			if ( ! class_exists( FunnelCraftsPucFactory::class ) ) {
				return;
			}
			$fc_update_checker = FunnelCraftsPucFactory::buildUpdateChecker(
				'https://github.com/kazisaheb/funnelcrafts/',
				__FILE__,
				'funnelcrafts'
			);
			if ( is_object( $fc_update_checker ) ) {
				if ( method_exists( $fc_update_checker, 'setBranch' ) ) {
					$fc_update_checker->setBranch( 'main' );
				}
				if ( method_exists( $fc_update_checker, 'getVcsApi' ) ) {
					$vcs_api = $fc_update_checker->getVcsApi();
					if ( is_object( $vcs_api ) && method_exists( $vcs_api, 'enableReleaseAssets' ) ) {
						$vcs_api->enableReleaseAssets( '/\.zip$/i', FunnelCraftsPucVcsApi::REQUIRE_RELEASE_ASSETS );
					}
				}
				if ( method_exists( $fc_update_checker, 'addResultFilter' ) ) {
					$fc_update_checker->addResultFilter(
						function ( $info ) {
							if ( is_object( $info ) && empty( $info->icons ) && is_readable( FUNNELCRAFTS_PATH . 'assets/icon.svg' ) ) {
								$svg_icon    = FUNNELCRAFTS_URL . 'assets/icon.svg';
								$info->icons = array(
									'svg'     => $svg_icon,
									'default' => $svg_icon,
								);
							}
							return $info;
						}
					);
				}
			}
			add_filter(
				'plugins_api',
				function ( $result, $action = null, $args = null ) {
					if (
						'plugin_information' === $action &&
						is_object( $result ) &&
						isset( $args->slug ) &&
						in_array( (string) $args->slug, array( 'funnelcrafts', WCIPC_PLUGIN_DIRNAME ), true ) &&
						empty( $result->icons ) &&
						is_readable( FUNNELCRAFTS_PATH . 'assets/icon.svg' )
					) {
						$svg_icon      = FUNNELCRAFTS_URL . 'assets/icon.svg';
						$result->icons = array(
							'svg'     => $svg_icon,
							'default' => $svg_icon,
						);
					}
					return $result;
				},
				25,
				3
			);
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'FunnelCrafts update checker disabled: ' . $e->getMessage() );
			}
		}
	},
	20
);

if ( ! defined( 'WCIPC_DEV_WA_MESSAGE' ) ) {
	define( 'WCIPC_DEV_WA_MESSAGE', 'I need FunnelCrafts Pro support or license key.' );
}
if ( ! defined( 'WCIPC_DEV_LINK' ) ) {
	define(
		'WCIPC_DEV_LINK',
		function_exists( 'apply_filters' )
			? apply_filters( 'wcipc_support_url', 'https://wa.me/8801820701947?text=' . rawurlencode( WCIPC_DEV_WA_MESSAGE ) )
			: 'https://wa.me/8801820701947?text=' . rawurlencode( WCIPC_DEV_WA_MESSAGE )
	);
}

// Lightweight class autoloader covering both Funnel Engine and Sliders Studio modules.
spl_autoload_register(
	function ( $class ) {
		static $map = array(
			'WCIPC_License'                         => 'includes/class-wcipc-license.php',
			'WCIPC_Offers'                          => 'includes/class-wcipc-offers.php',
			'WCIPC_Checkout_Customizer'             => 'includes/class-wcipc-checkout-customizer.php',
			'WCIPC_Single_Product'                  => 'includes/class-wcipc-single-product.php',
			'WCIPC_Catalog'                         => 'includes/class-wcipc-catalog.php',
			'WCIPC_Protection'                      => 'includes/class-wcipc-protection.php',
			'WCIPC_Incomplete_Orders'               => 'includes/class-wcipc-incomplete-orders.php',
			'WCIPC_Thankyou'                        => 'includes/class-wcipc-thankyou.php',
			'WCIPC_Pixel'                           => 'includes/class-wcipc-pixel.php',
			'WCIPC_Custom_Scripts'                  => 'includes/class-wcipc-custom-scripts.php',
			'WCIPC_Frontend'                        => 'includes/class-wcipc-frontend.php',
			'WCIPC_Exporter'                        => 'includes/class-wcipc-exporter.php',
			'WCIPC_Admin'                           => 'includes/class-wcipc-admin.php',
			'WCIPC_Elementor_Widget'                => 'includes/class-wcipc-elementor-widget.php',
			'WCIPC_Elementor_Thankyou_Widget'       => 'includes/class-wcipc-elementor-thankyou-widget.php',
			'FunnelCrafts_Elementor_Slider_Widget'  => 'includes/class-funnelcrafts-elementor-slider-widget.php',
			'SwiftSlide_Sanitizer'                  => 'includes/class-swiftslide-sanitizer.php',
			'SwiftSlide_Post_Type'                  => 'includes/class-swiftslide-post-type.php',
			'SwiftSlide_Admin'                      => 'includes/class-swiftslide-admin.php',
			'SwiftSlide_Shortcode'                  => 'includes/class-swiftslide-shortcode.php',
		);

		if ( isset( $map[ $class ] ) ) {
			$file = FUNNELCRAFTS_PATH . $map[ $class ];
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
	}
);

// Boot Sliders Studio unconditionally (works both standalone and alongside WooCommerce funnels).
SwiftSlide_Post_Type::init();
SwiftSlide_Shortcode::init();
if ( is_admin() ) {
	SwiftSlide_Admin::init();
}

// Load plugin translations on init.
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'funnelcrafts', false, dirname( WCIPC_PLUGIN_BASENAME ) . '/languages' );
	}
);

// Declare WooCommerce HPOS (compatible) and Cart/Checkout Blocks compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, false );
		}
	}
);

// Register Elementor "FunnelCrafts" widget category.
add_action(
	'elementor/elements/categories_registered',
	function ( $elements_manager ) {
		if ( is_object( $elements_manager ) && method_exists( $elements_manager, 'add_category' ) ) {
			$elements_manager->add_category(
				'funnelcrafts',
				array(
					'title' => __( 'FunnelCrafts', 'funnelcrafts' ),
					'icon'  => 'eicon-flash',
				)
			);
		}
	}
);

// FunnelCrafts Slider Elementor widget is registered inside plugins_loaded with the shared license instance.

// Register 24-hour background license verification cron schedule.
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules['wcipc_every_24_hours'] = array(
			'interval' => DAY_IN_SECONDS,
			'display'  => 'FunnelCrafts Daily Verification',
		);
		$schedules['wcipc_every_72_hours'] = array(
			'interval' => 72 * HOUR_IN_SECONDS,
			'display'  => 'FunnelCrafts Scheduled Verification',
		);
		return $schedules;
	}
);

// Context-aware plugin bootstrap for FunnelCrafts (Unified License + Sliders Studio + WooCommerce Funnel Engine).
add_action(
	'plugins_loaded',
	function () {
		// Instantiate main FunnelCrafts license controller first so BOTH Funnel Engine and Sliders Studio share one license.
		$license = new WCIPC_License();
		SwiftSlide_Shortcode::set_license( $license );
		if ( is_admin() ) {
			SwiftSlide_Admin::set_license( $license );
		}

		// Register FunnelCrafts Slider Elementor widget with the shared license instance.
		add_action(
			'elementor/widgets/register',
			function ( $widgets_manager ) use ( $license ) {
				if ( class_exists( 'FunnelCrafts_Elementor_Slider_Widget' ) ) {
					$widgets_manager->register( new FunnelCrafts_Elementor_Slider_Widget( $license ) );
				}
			},
			15
		);

		// Graceful fallback if WooCommerce is missing: Sliders Studio remains governed by the main FunnelCrafts license.
		if ( ! class_exists( 'WooCommerce' ) ) {
			$no_wc_cb = function () {
				if ( current_user_can( 'activate_plugins' ) ) {
					return '<p>' . esc_html__( 'FunnelCrafts checkout funnels require WooCommerce to be installed and active.', 'funnelcrafts' ) . '</p>';
				}
				return '';
			};
			add_shortcode( 'custom_product_checkout', $no_wc_cb );
			add_shortcode( 'funnelcrafts_checkout', $no_wc_cb );
			add_shortcode( 'wcipc_thankyou', '__return_empty_string' );
			add_shortcode( 'funnelcrafts_thankyou', '__return_empty_string' );

			if ( is_admin() ) {
				new WCIPC_Exporter( $license );
				add_action(
					'admin_menu',
					function () use ( $license ) {
						$menu_icon = FUNNELCRAFTS_URL . 'assets/images/menu-icon.svg?v=' . FUNNELCRAFTS_VERSION;
						$render_standalone_lic = function () use ( $license ) {
							$data   = $license->get_license_data();
							$active = SwiftSlide_Admin::is_authorized();
							$domain = $license->get_site_domain();
							echo '<div class="wrap" style="max-width:680px;margin:32px auto;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px 32px;box-shadow:0 4px 18px rgba(15,23,42,.06);">';
							echo '<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;">';
							echo '<img src="' . esc_url( FUNNELCRAFTS_URL . 'assets/images/logo.svg' ) . '" alt="FunnelCrafts" width="40" height="40" style="border-radius:10px;">';
							echo '<div><h1 style="margin:0;font-size:20px;line-height:1.2;">' . esc_html__( 'FunnelCrafts Pro License', 'funnelcrafts' ) . '</h1>';
							echo '<p style="margin:2px 0 0;color:#64748b;font-size:13px;">' . esc_html__( 'Activate your main FunnelCrafts license to unlock Sliders Studio and WooCommerce Conversion Funnels.', 'funnelcrafts' ) . '</p></div></div>';
							echo '<p style="margin:0 0 14px;font-size:13px;"><strong>' . esc_html__( 'Status:', 'funnelcrafts' ) . '</strong> ' . ( $active ? '<span style="color:#059669;font-weight:700;">' . esc_html__( 'Active', 'funnelcrafts' ) . '</span>' : '<span style="color:#dc2626;font-weight:700;">' . esc_html__( 'Inactive', 'funnelcrafts' ) . '</span>' ) . ' &middot; ' . esc_html__( 'Domain:', 'funnelcrafts' ) . ' <code>' . esc_html( $domain ) . '</code></p>';
							if ( ! empty( $data['message'] ) ) {
								echo '<p style="margin:0 0 16px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;">' . esc_html( $data['message'] ) . '</p>';
							}
							echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">';
							echo '<input type="hidden" name="action" value="wcipc_activate_license">';
							wp_nonce_field( 'wcipc_license_action_nonce' );
							echo '<input type="text" name="wcipc_license_key" value="' . esc_attr( $license->get_decrypted_key() ) . '" placeholder="' . esc_attr__( 'Enter your FunnelCrafts license key…', 'funnelcrafts' ) . '" style="flex:1;min-width:260px;height:38px;padding:0 12px;border-radius:8px;border:1px solid #cbd5e1;">';
							echo '<button type="submit" class="button button-primary" style="height:38px;padding:0 18px;background:#4f46e5;border-color:#4338ca;">' . esc_html__( 'Activate License', 'funnelcrafts' ) . '</button>';
							echo '</form>';
							if ( $active ) {
								echo '<p style="margin:18px 0 0;"><a href="' . esc_url( admin_url( 'edit.php?post_type=' . SWIFTSLIDE_CPT ) ) . '" class="button button-secondary">' . esc_html__( 'Open Sliders Studio →', 'funnelcrafts' ) . '</a></p>';
							}
							echo '</div>';
						};
						add_menu_page(
							__( 'FunnelCrafts', 'funnelcrafts' ),
							esc_html__( 'FunnelCrafts', 'funnelcrafts' ),
							'manage_options',
							'wc-instant-checkout',
							$render_standalone_lic,
							$menu_icon,
							'55.4'
						);
						add_submenu_page(
							'wc-instant-checkout',
							__( 'License & Status', 'funnelcrafts' ),
							__( 'License & Status', 'funnelcrafts' ),
							'manage_options',
							'wc-instant-checkout',
							$render_standalone_lic
						);
						if ( SwiftSlide_Admin::is_authorized() ) {
							add_submenu_page(
								'wc-instant-checkout',
								__( 'Sliders Studio', 'funnelcrafts' ),
								__( 'Sliders Studio', 'funnelcrafts' ),
								'edit_posts',
								'edit.php?post_type=' . SWIFTSLIDE_CPT
							);
							add_submenu_page(
								'wc-instant-checkout',
								__( 'Add New Slider', 'funnelcrafts' ),
								__( 'Add New Slider', 'funnelcrafts' ),
								'edit_posts',
								'post-new.php?post_type=' . SWIFTSLIDE_CPT
							);
						}
					}
				);

				add_action(
					'admin_notices',
					function () {
						if ( ! current_user_can( 'install_plugins' ) ) {
							return;
						}
						$install_url = wp_nonce_url(
							self_admin_url( 'update.php?action=install-plugin&plugin=woocommerce' ),
							'install-plugin_woocommerce'
						);
						echo '<div class="notice notice-info is-dismissible"><p><strong>'
							. esc_html__( 'FunnelCrafts:', 'funnelcrafts' )
							. '</strong> '
							. esc_html__( 'Sliders Studio is active! Install and activate WooCommerce to unlock Offer Funnels, Direct Checkout, Incomplete Orders, and Pixel Setup.', 'funnelcrafts' )
							. ' <a href="' . esc_url( $install_url ) . '" class="button button-small" style="margin-left:8px;">'
							. esc_html__( 'Install WooCommerce', 'funnelcrafts' )
							. '</a></p></div>';
					}
				);
			}
			return;
		}

		$is_cron  = defined( 'DOING_CRON' ) && DOING_CRON;
		$is_rest  = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$is_ajax  = wp_doing_ajax();
		$is_admin = is_admin();

		// Asynchronous Pixel Purchase dispatcher (also available during WP-Cron backup events).
		add_action( 'wcipc_async_pixel_purchase', array( 'WCIPC_Pixel', 'run_cron_purchase_dispatch' ), 10, 1 );

		if ( $is_cron ) {
			return;
		}
		if ( $is_rest ) {
			$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
			if ( strpos( $req_uri, '/wc/' ) === false && strpos( $req_uri, '/wp/v2/pages' ) === false ) {
				return;
			}
		}

		// Save-time page indexing & header nav exclusion cache invalidation hooks.
		add_action( 'save_post', array( 'WCIPC_Offers', 'index_post_checkout_meta' ), 20, 2 );
		add_action( 'trashed_post', array( 'WCIPC_Offers', 'flush_nav_exclude_cache' ) );
		add_action( 'untrashed_post', array( 'WCIPC_Offers', 'flush_nav_exclude_cache' ) );
		add_action( 'deleted_post', array( 'WCIPC_Offers', 'flush_nav_exclude_cache' ) );

		// Exclude FunnelCrafts funnel landing pages & Thank You pages from auto-generated theme header menus.
		if ( ! is_admin() ) {
			add_filter( 'wp_list_pages_excludes', array( 'WCIPC_Offers', 'filter_wp_list_pages_excludes' ), 20 );
			add_filter( 'wp_page_menu_args', array( 'WCIPC_Offers', 'filter_wp_page_menu_args' ), 20 );
			add_filter( 'get_pages', array( 'WCIPC_Offers', 'filter_frontend_get_pages' ), 20, 2 );
		}
		add_action(
			'elementor/document/after_save',
			function ( $document ) {
				if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
					$post_id = intval( $document->get_main_id() );
					if ( $post_id > 0 ) {
						WCIPC_Offers::index_post_checkout_meta( $post_id, get_post( $post_id ) );
					}
				}
			},
			20
		);

		$wc_ajax_act = ! empty( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		$is_wc_ajax  = ( '' !== $wc_ajax_act );
		$ajax_act    = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$is_el_ajax  = ( $is_ajax && 0 === strpos( $ajax_act, 'elementor' ) );

		$loaded_storefront = false;
		if ( 'update_order_review' === $wc_ajax_act ) {
			new WCIPC_Checkout_Customizer( $license );
			new WCIPC_Single_Product( $license );
			new WCIPC_Catalog( $license );
			new WCIPC_Frontend( $license );
			$loaded_storefront = true;
		} elseif ( ! $is_admin || $is_wc_ajax || $is_el_ajax ) {
			new WCIPC_Checkout_Customizer( $license );
			new WCIPC_Single_Product( $license );
			new WCIPC_Catalog( $license );
			new WCIPC_Protection( $license );
			new WCIPC_Incomplete_Orders( $license );
			new WCIPC_Thankyou( $license );
			new WCIPC_Pixel( $license );
			if ( ! $is_admin && ! $is_wc_ajax && ! $is_ajax ) {
				new WCIPC_Custom_Scripts( $license );
			}
			new WCIPC_Frontend( $license );
			$loaded_storefront = true;
		}

		if ( $is_admin && ! $is_wc_ajax ) {
			if ( ! $is_ajax ) {
				if ( ! $loaded_storefront ) {
					new WCIPC_Checkout_Customizer( $license );
					new WCIPC_Single_Product( $license );
					new WCIPC_Catalog( $license );
					new WCIPC_Protection( $license );
					new WCIPC_Incomplete_Orders( $license );
					new WCIPC_Pixel( $license );
					new WCIPC_Custom_Scripts( $license );
				}
				new WCIPC_Exporter( $license );
				new WCIPC_Admin( $license );
			} elseif ( 0 === strpos( $ajax_act, 'wcipc_' ) ) {
				new WCIPC_Single_Product( $license );
				new WCIPC_Incomplete_Orders( $license );
				new WCIPC_Pixel( $license );
				new WCIPC_Exporter( $license );
				new WCIPC_Admin( $license );
			}
		}

		// Register WooCommerce-dependent Elementor widgets.
		add_action(
			'elementor/widgets/register',
			function ( $widgets_manager ) use ( $license ) {
				$widgets_manager->register( new WCIPC_Elementor_Widget( $license ) );
				$widgets_manager->register( new WCIPC_Elementor_Thankyou_Widget( $license ) );
			}
		);
	}
);

// Single version-gated DB migration & autoload=no cleanup (runs only in admin_init on version bump).
add_action(
	'admin_init',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( WCIPC_DB_VERSION === get_option( 'wcipc_db_version', '' ) ) {
			return;
		}

		WCIPC_Offers::maybe_migrate_legacy();
		WCIPC_Incomplete_Orders::create_table();

		$non_autoload_options = array(
			'wcipc_offers',
			'wcipc_license_data',
			'wcipc_settings',
			'wcipc_checkout_form_settings',
			'wcipc_single_product_settings',
			'wcipc_catalog_settings',
			'wcipc_protection_settings',
			'wcipc_protection_log',
			'wcipc_incomplete_orders_settings',
			'wcipc_inc_table_migrated_v717',
			'wcipc_inc_schema_ver',
			'wcipc_global_pixel_settings',
			'wcipc_custom_scripts_settings',
			'wcipc_offer_next_id',
			'wcipc_offers_migrated_v5',
			'wcipc_offers_migrated_v6',
		);

		foreach ( $non_autoload_options as $opt_name ) {
			$val = get_option( $opt_name, '__WCIPC_MISSING__' );
			if ( '__WCIPC_MISSING__' === $val ) {
				continue;
			}
			if ( function_exists( 'wp_set_option_autoload' ) ) {
				wp_set_option_autoload( $opt_name, false );
			} else {
				delete_option( $opt_name );
				add_option( $opt_name, $val, '', 'no' );
			}
		}

		foreach ( WCIPC_Offers::get_all() as $oid => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			$pg_id = intval( $offer['offer_page_id'] ?? 0 );
			if ( $pg_id > 0 ) {
				update_post_meta( $pg_id, '_wcipc_linked_offer_id', intval( $oid ) );
				update_post_meta( $pg_id, '_wcipc_has_checkout', '1' );
				update_post_meta( $pg_id, '_wcipc_is_funnel_page', '1' );
			}
			$ty_id = intval( $offer['thankyou_page_id'] ?? 0 );
			if ( $ty_id > 0 ) {
				update_post_meta( $ty_id, '_wcipc_is_funnel_page', '1' );
			}
		}
		if ( class_exists( 'WCIPC_Single_Product' ) ) {
			$sp_opts  = WCIPC_Single_Product::get_settings();
			$sp_ty_id = intval( $sp_opts['thankyou_page_id'] ?? 0 );
			if ( $sp_ty_id > 0 ) {
				update_post_meta( $sp_ty_id, '_wcipc_is_funnel_page', '1' );
			}
		}
		WCIPC_Offers::flush_nav_exclude_cache();

		update_option( 'wcipc_db_version', WCIPC_DB_VERSION, false );
	},
	5
);

// Add plugin action links on Plugins screen.
add_filter(
	'plugin_action_links_' . WCIPC_PLUGIN_BASENAME,
	function ( $links ) {
		$custom_links = array();
		if ( class_exists( 'WooCommerce' ) ) {
			$custom_links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ) . '">' . esc_html__( 'Offer Funnels', 'funnelcrafts' ) . '</a>';
			$custom_links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=sliders' ) ) . '">' . esc_html__( 'Sliders Studio', 'funnelcrafts' ) . '</a>';
		} else {
			$custom_links[] = '<a href="' . esc_url( admin_url( 'edit.php?post_type=' . SWIFTSLIDE_CPT ) ) . '">' . esc_html__( 'Sliders Studio', 'funnelcrafts' ) . '</a>';
		}
		$custom_links[] = '<a href="' . esc_url( WCIPC_DEV_LINK ) . '" target="_blank" rel="noopener noreferrer" style="color:#4f46e5;font-weight:600;">' . esc_html__( 'Support', 'funnelcrafts' ) . '</a>';
		return array_merge( $custom_links, $links );
	}
);

// Unified idempotent activation hook.
register_activation_hook(
	__FILE__,
	function () {
		try {
			if ( class_exists( 'WCIPC_Incomplete_Orders' ) ) {
				WCIPC_Incomplete_Orders::create_table();
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'FunnelCrafts activation table init warning: ' . $e->getMessage() );
			}
		}
		if ( false === get_option( 'wcipc_license_data' ) ) {
			add_option(
				'wcipc_license_data',
				array(
					'license_key'   => '',
					'status'        => 'inactive',
					'last_checked'  => 0,
					'last_verified' => 0,
					'expires_at'    => 0,
					'signature'     => '',
					'message'       => __( 'License not activated yet.', 'funnelcrafts' ),
				),
				'',
				'no'
			);
		}

		if ( ! wp_next_scheduled( 'wcipc_72h_license_check' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'wcipc_every_24_hours', 'wcipc_72h_license_check' );
		}

		if ( class_exists( 'SwiftSlide_Post_Type' ) ) {
			SwiftSlide_Post_Type::register_post_type();
			flush_rewrite_rules();
		}
	}
);

// Unified clean deactivation hook.
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'wcipc_72h_license_check' );
		flush_rewrite_rules();
	}
);

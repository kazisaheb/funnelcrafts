<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Frontend {

	// Cross-file integrity seal bound to the encoded license registry endpoint.
	private const CORE_SEAL    = 'f2ec98ad1adbb57b48902b816f5c11793e7e9a350f9f0034950779e94df492d6';
	const CANVAS_TEMPLATE_SLUG = 'wcipc-canvas';

	/**
	 * @var WCIPC_License
	 */
	private $license;

	private $authorized_cache         = null;
	private $checkout_page_cache      = array();
	private $admin_bar_node_added     = false;
	private $admin_bar_styles_printed = false;
	private $upsells_rendered         = false;
	private static $using_block_tpl   = false;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		add_filter( 'woocommerce_is_checkout', array( $this, 'detect_instant_checkout_page' ) );
		add_action( 'wp', array( $this, 'prepopulate_offer_cart_on_wp' ), 4 );
		add_filter( 'woocommerce_checkout_redirect_empty_cart', array( $this, 'filter_scoped_checkout_flag' ) );
		add_filter( 'woocommerce_checkout_update_order_review_expired', array( $this, 'filter_scoped_checkout_flag' ) );

		add_shortcode( 'custom_product_checkout', array( $this, 'render_shortcode' ) );
		add_shortcode( 'funnelcrafts_checkout', array( $this, 'render_shortcode' ) );
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_selector_cards' ), 5 );
		add_action( 'woocommerce_checkout_billing', array( $this, 'render_upsell_cards' ), 99 );
		add_action( 'woocommerce_checkout_after_customer_details', array( $this, 'render_upsell_cards' ), 10 );
		add_action( 'woocommerce_before_checkout_process', array( $this, 'sync_cart_before_checkout_process' ), 1 );

		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 10 );
		add_action( 'wp_enqueue_scripts', array( $this, 'dequeue_unneeded_checkout_scripts' ), 100 );

		// Independent Landing Page Canvas template registration & per-offer / single-product activation.
		add_filter( 'theme_page_templates', array( $this, 'register_canvas_page_template' ) );
		add_filter( 'template_include', array( $this, 'maybe_load_canvas_template' ), 999 );

		// Frontend WordPress admin bar "Edit Offer Funnel" shortcut (registered here because WCIPC_Admin only loads in wp-admin).
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_edit_offer_link' ), 250 );
		add_action( 'wp_head', array( $this, 'render_admin_bar_edit_offer_styles' ), 99 );
		add_action( 'wp_after_admin_bar_render', array( $this, 'maybe_render_late_admin_bar_styles' ), 10 );

		// Single-request native wc-ajax=update_order_review product swap.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'handle_native_order_review_swap' ), 1 );
	}

	/**
	 * Resolve the associated FunnelCrafts Offer Funnel ID for the current frontend request (used by the top admin bar).
	 */
	private function resolve_frontend_offer_id_for_admin_bar() {
		if ( ! class_exists( 'WCIPC_Offers' ) ) {
			return 0;
		}

		// 1. Live rendered funnel on this request.
		if ( ! empty( $GLOBALS['wcipc_selector_data']['offer_id'] ) ) {
			$candidate = intval( $GLOBALS['wcipc_selector_data']['offer_id'] );
			if ( $candidate > 0 && WCIPC_Offers::get( $candidate ) ) {
				return $candidate;
			}
		}

		// 2. Existing page detector (handles _wcipc_linked_offer_id, [custom_product_checkout], Elementor widget).
		if ( class_exists( 'WCIPC_Checkout_Customizer' ) ) {
			$candidate = intval( WCIPC_Checkout_Customizer::detect_page_offer_id() );
			if ( $candidate > 0 && WCIPC_Offers::get( $candidate ) ) {
				return $candidate;
			}
		}

		// 3. Fallback: match saved Offer Funnel landing page or Thank You page ID directly.
		if ( is_singular() ) {
			$post_id = intval( get_queried_object_id() );
			if ( $post_id > 0 ) {
				$offers = WCIPC_Offers::get_all();
				$ty_hit = 0;
				if ( is_array( $offers ) ) {
					foreach ( $offers as $oid => $o ) {
						if ( ! is_array( $o ) ) {
							continue;
						}
						$oid_int = intval( $oid );
						if ( $oid_int <= 0 ) {
							continue;
						}
						if ( intval( $o['offer_page_id'] ?? 0 ) === $post_id ) {
							return $oid_int;
						}
						if ( 0 === $ty_hit && intval( $o['thankyou_page_id'] ?? 0 ) === $post_id ) {
							$ty_hit = $oid_int;
						}
					}
				}
				if ( $ty_hit > 0 && WCIPC_Offers::get( $ty_hit ) ) {
					return $ty_hit;
				}
			}
		}

		// 4. Fallback: verified Thank You order context (?wcipc_order=...&key=... or order-received).
		$order = null;
		if ( class_exists( 'WCIPC_Pixel' ) ) {
			$order = WCIPC_Pixel::get_thankyou_order();
		}
		if ( ! ( $order instanceof WC_Order ) && class_exists( 'WCIPC_Thankyou' ) ) {
			$order = WCIPC_Thankyou::resolve_verified_order_from_request();
		}
		if ( $order instanceof WC_Order ) {
			$candidate = intval( $order->get_meta( '_wcipc_offer_id', true ) );
			if ( $candidate > 0 && WCIPC_Offers::get( $candidate ) ) {
				return $candidate;
			}
		}

		return 0;
	}

	/**
	 * Add "Edit Offer Funnel" shortcut to the frontend WordPress admin bar (next to "Edit with Elementor")
	 * for logged-in WooCommerce managers, opening the associated funnel editor in a new browser tab.
	 */
	public function add_admin_bar_edit_offer_link( $wp_admin_bar ) {
		if ( is_admin() || wp_doing_ajax() || ! is_user_logged_in() || ! is_admin_bar_showing() ) {
			return;
		}
		if ( ! ( $wp_admin_bar instanceof WP_Admin_Bar ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->license->is_active() ) {
			return;
		}

		$offer_id = $this->resolve_frontend_offer_id_for_admin_bar();
		if ( $offer_id <= 0 ) {
			return;
		}

		$offer      = WCIPC_Offers::get( $offer_id );
		$offer_name = ( is_array( $offer ) && ! empty( $offer['name'] ) )
			? (string) $offer['name']
			/* translators: %d: offer ID */
			: sprintf( __( 'Offer #%d', 'funnelcrafts' ), $offer_id );

		$edit_url = add_query_arg(
			array(
				'page'       => 'wc-instant-checkout',
				'edit_offer' => $offer_id,
			),
			admin_url( 'admin.php' )
		);

		$wp_admin_bar->add_node(
			array(
				'id'    => 'wcipc-edit-offer-funnel',
				'title' => '<span class="wcipc-ab-icon" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'Edit Offer Funnel', 'funnelcrafts' ) . '</span>',
				'href'  => $edit_url,
				'meta'  => array(
					'target' => '_blank',
					'rel'    => 'noopener noreferrer',
					/* translators: %s: offer funnel name */
					'title'  => sprintf( __( 'Edit Offer Funnel: %s', 'funnelcrafts' ), $offer_name ),
				),
			)
		);

		$this->admin_bar_node_added = true;
	}

	/**
	 * Output lightweight inline icon styling for the "Edit Offer Funnel" admin bar node.
	 */
	private function print_admin_bar_edit_offer_styles() {
		if ( $this->admin_bar_styles_printed ) {
			return;
		}
		$this->admin_bar_styles_printed = true;
		$icon_url                       = esc_url( WCIPC_URL . 'assets/images/menu-icon.svg' );
		echo '<style id="wcipc-admin-bar-css">#wpadminbar li#wp-admin-bar-wcipc-edit-offer-funnel,li#wp-admin-bar-wcipc-edit-offer-funnel{background:#00000000!important;}#wpadminbar #wp-admin-bar-wcipc-edit-offer-funnel > .ab-item{display:inline-flex!important;align-items:center!important;gap:6px!important;}#wpadminbar #wp-admin-bar-wcipc-edit-offer-funnel .wcipc-ab-icon{width:18px;height:18px;display:inline-block;flex-shrink:0;background:url("' . $icon_url . '") center/contain no-repeat;border-radius:4px;}#wpadminbar #wp-admin-bar-wcipc-edit-offer-funnel:hover > .ab-item{color:#fb923c!important;}</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Lightweight frontend admin bar icon styling for the "Edit Offer Funnel" shortcut.
	 */
	public function render_admin_bar_edit_offer_styles() {
		if ( is_admin() || wp_doing_ajax() || ! is_user_logged_in() || ! is_admin_bar_showing() ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->license->is_active() ) {
			return;
		}
		if ( $this->resolve_frontend_offer_id_for_admin_bar() <= 0 ) {
			return;
		}
		$this->print_admin_bar_edit_offer_styles();
	}

	/**
	 * Fallback: print admin bar icon styles right after the admin bar renders if the funnel was only detected
	 * during content rendering (after wp_head already ran).
	 */
	public function maybe_render_late_admin_bar_styles() {
		if ( ! is_admin() && $this->admin_bar_node_added && ! $this->admin_bar_styles_printed ) {
			$this->print_admin_bar_edit_offer_styles();
		}
	}

	/**
	 * Verify both active license lease AND cross-file registry seal (memoized per request).
	 */
	private function is_authorized_build() {
		if ( null !== $this->authorized_cache ) {
			return $this->authorized_cache;
		}
		$this->authorized_cache = $this->license->verify_module_guard( 'wcipc_core_guard', self::CORE_SEAL );
		return $this->authorized_cache;
	}

	/**
	 * Scope empty-cart redirect & session-expired bypass strictly to FunnelCrafts checkout requests (M4).
	 */
	public function filter_scoped_checkout_flag( $flag ) {
		if ( ! empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return false;
		}
		if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() ) {
			return false;
		}
		if ( class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::resolve_active_offer_id() > 0 ) {
			return false;
		}
		if ( is_singular() && $this->detect_instant_checkout_page( false ) ) {
			return false;
		}
		return $flag;
	}

	/**
	 * Register frontend styles and scripts.
	 */
	public function register_assets() {
		wp_register_style(
			'wcipc-frontend',
			WCIPC_URL . 'assets/css/frontend.css',
			array(),
			WCIPC_VERSION
		);

		wp_register_script(
			'wcipc-frontend',
			WCIPC_URL . 'assets/js/frontend.js',
			array( 'jquery', 'wc-checkout' ),
			WCIPC_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Pre-load the offer's default product into WC()->cart early on `wp` (BEFORE `wp_enqueue_scripts` and `wp_head`).
	 * Fixes PixelYourSite / Facebook for WooCommerce seeing an empty cart during `wp_head` and skipping `InitiateCheckout`.
	 */
	public function prepopulate_offer_cart_on_wp() {
		if ( is_admin() || wp_doing_ajax() || ! is_singular() ) {
			return;
		}

		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return;
		}

		if ( class_exists( 'WCIPC_Pixel' ) && WCIPC_Pixel::is_custom_thankyou_request() ) {
			return;
		}

		if ( ! $this->is_authorized_build() || ! class_exists( 'WCIPC_Checkout_Customizer' ) || ! class_exists( 'WCIPC_Offers' ) ) {
			return;
		}

		$offer_id = WCIPC_Checkout_Customizer::detect_page_offer_id();
		if ( $offer_id <= 0 ) {
			return;
		}

		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer || empty( $offer['items'] ) || ! is_array( $offer['items'] ) ) {
			return;
		}

		$product_ids = array();
		$badges      = array();
		foreach ( $offer['items'] as $row ) {
			if ( ! empty( $row['product_id'] ) ) {
				$product_ids[] = intval( $row['product_id'] );
				$badges[]      = isset( $row['badge'] ) ? trim( (string) $row['badge'] ) : '';
			}
		}

		if ( empty( $product_ids ) ) {
			return;
		}

		$target_default_id = $product_ids[0];
		if ( ! empty( $offer['default_id'] ) && in_array( intval( $offer['default_id'] ), $product_ids, true ) ) {
			$target_default_id = intval( $offer['default_id'] );
		} else {
			foreach ( $badges as $idx => $badge_label ) {
				if ( stripos( $badge_label, 'best value' ) !== false && isset( $product_ids[ $idx ] ) ) {
					$target_default_id = $product_ids[ $idx ];
					break;
				}
			}
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		if ( WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			if ( intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) ) !== $offer_id ) {
				WC()->session->set( 'wcipc_current_offer_id', $offer_id );
			}
		}

		WCIPC_Checkout_Customizer::set_active_offer_id( $offer_id );
		$this->add_product_cleanly( $target_default_id, true );
	}

	/**
	 * Register FunnelCrafts Blank Canvas as a selectable WordPress page template.
	 *
	 * @param array $templates Existing theme page templates.
	 * @return array
	 */
	public function register_canvas_page_template( $templates ) {
		if ( ! is_array( $templates ) ) {
			$templates = array();
		}
		$templates[ self::CANVAS_TEMPLATE_SLUG ] = __( 'FunnelCrafts Blank Canvas', 'funnelcrafts' );
		return $templates;
	}

	/**
	 * Resolve whether Blank Canvas Mode should be applied for the current Thank You request or assigned Thank You page.
	 * Enabled by default unless explicitly turned OFF on the matching Offer Funnel or Single Product settings.
	 *
	 * @return array|null Context array `{ order, offer, is_order_received }` when Thank You Canvas is active, or null.
	 */
	public static function get_thankyou_canvas_state() {
		$is_order_received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$order             = null;

		if ( class_exists( 'WCIPC_Pixel' ) ) {
			$order = WCIPC_Pixel::get_thankyou_order();
		}
		if ( ! ( $order instanceof WC_Order ) && class_exists( 'WCIPC_Thankyou' ) ) {
			$order = WCIPC_Thankyou::resolve_verified_order_from_request();
		}

		if ( $order instanceof WC_Order && class_exists( 'WCIPC_Thankyou' ) ) {
			$ty_offer = WCIPC_Thankyou::get_offer_for_order( $order );
			if ( $ty_offer && ! empty( $ty_offer['thankyou_enabled'] ) ) {
				$ty_canvas = ! array_key_exists( 'thankyou_canvas', $ty_offer ) || ! empty( $ty_offer['thankyou_canvas'] );
				if ( $ty_canvas ) {
					return array(
						'order'             => $order,
						'offer'             => $ty_offer,
						'is_order_received' => $is_order_received,
					);
				}
			}
			return null;
		}

		if ( $is_order_received ) {
			return null;
		}

		$post_id = intval( get_queried_object_id() );
		if ( $post_id > 0 && is_singular( 'page' ) ) {
			if ( class_exists( 'WCIPC_Offers' ) ) {
				foreach ( WCIPC_Offers::get_all() as $offer ) {
					if ( intval( $offer['thankyou_page_id'] ?? 0 ) === $post_id && ! empty( $offer['thankyou_enabled'] ) ) {
						$ty_canvas = ! array_key_exists( 'thankyou_canvas', $offer ) || ! empty( $offer['thankyou_canvas'] );
						if ( $ty_canvas ) {
							return array(
								'order'             => null,
								'offer'             => $offer,
								'is_order_received' => false,
							);
						}
					}
				}
			}
			if ( class_exists( 'WCIPC_Single_Product' ) ) {
				$sp = WCIPC_Single_Product::get_settings();
				if ( intval( $sp['thankyou_page_id'] ?? 0 ) === $post_id && ! empty( $sp['thankyou_enabled'] ) ) {
					$ty_canvas = ! array_key_exists( 'thankyou_canvas', $sp ) || ! empty( $sp['thankyou_canvas'] );
					if ( $ty_canvas ) {
						return array(
							'order'             => null,
							'offer'             => WCIPC_Single_Product::get_thankyou_offer_config(),
							'is_order_received' => false,
						);
					}
				}
			}
		}

		return null;
	}

	/**
	 * Determine whether the current page should render inside FunnelCrafts's independent blank canvas.
	 */
	private function should_use_canvas_template() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || ( function_exists( 'is_embed' ) && is_embed() ) ) {
			return false;
		}
		if ( ! $this->is_authorized_build() ) {
			return false;
		}

		// Preserve Elementor's own editor/preview iframe wrapper.
		if ( isset( $_GET['elementor-preview'] ) ) {
			return false;
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) ) {
			$el = \Elementor\Plugin::$instance;
			if ( isset( $el->preview ) && method_exists( $el->preview, 'is_preview_mode' ) && $el->preview->is_preview_mode() ) {
				return false;
			}
			if ( isset( $el->editor ) && method_exists( $el->editor, 'is_edit_mode' ) && $el->editor->is_edit_mode() ) {
				return false;
			}
		}

		$post_id = intval( get_queried_object_id() );
		if ( $post_id <= 0 ) {
			return false;
		}

		// Thank You Page (Built-in order-received OR Custom WordPress / Elementor Thank You Page): Independent Blank Canvas Mode.
		$is_order_received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$ty_canvas_state   = self::get_thankyou_canvas_state();
		if ( $is_order_received ) {
			return ( null !== $ty_canvas_state );
		}
		if ( null !== $ty_canvas_state ) {
			return true;
		}

		// Product Page Direct Checkout: Independent Blank Canvas Mode.
		if ( function_exists( 'is_product' ) && is_product() ) {
			if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_canvas_mode_active() ) {
				return true;
			}
			return false;
		}

		// Catalog & Category Page Customizer: Independent Blank Canvas Mode (Shop, Categories, Tags, Taxonomies & Direct Checkout).
		if ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_canvas_mode_active() ) {
			return true;
		}

		if ( ! is_singular( 'page' ) ) {
			return false;
		}

		if ( self::CANVAS_TEMPLATE_SLUG === get_page_template_slug( $post_id ) ) {
			return true;
		}

		// Never override core WordPress home/blog or WooCommerce standard pages unless explicitly set above.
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
		if ( in_array( $post_id, $protected_ids, true ) ) {
			return false;
		}

		if ( class_exists( 'WCIPC_Checkout_Customizer' ) && class_exists( 'WCIPC_Offers' ) ) {
			$offer_id = intval( WCIPC_Checkout_Customizer::detect_page_offer_id( $post_id ) );
			if ( $offer_id > 0 ) {
				$offer = WCIPC_Offers::get( $offer_id );
				if ( is_array( $offer ) && ! empty( $offer['landing_canvas'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Load FunnelCrafts's independent blank canvas template when enabled for the offer landing page.
	 *
	 * @param string $template Resolved template file path.
	 * @return string
	 */
	public function maybe_load_canvas_template( $template ) {
		if ( ! $this->should_use_canvas_template() ) {
			return $template;
		}

		$canvas_file = WCIPC_PATH . 'templates/canvas.php';
		if ( is_readable( $canvas_file ) ) {
			self::$using_block_tpl = ( false !== strpos( str_replace( '\\', '/', (string) $template ), 'template-canvas.php' ) );
			if ( ! wp_style_is( 'wcipc-frontend', 'enqueued' ) && ! wp_style_is( 'wcipc-frontend', 'done' ) ) {
				wp_enqueue_style( 'wcipc-frontend' );
			}
			return $canvas_file;
		}

		return $template;
	}

	/**
	 * Determine whether a WordPress block template node represents theme chrome
	 * (header, navbar, sidebar, footer, breadcrumbs, site branding, or page title outside product loops).
	 */
	private static function is_canvas_chrome_block( array $block, $strip_page_title = false, $in_loop = false ) {
		$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		if ( '' === $name ) {
			return false;
		}

		if ( in_array( $name, array( 'core/navigation', 'woocommerce/breadcrumbs', 'core/site-logo', 'core/site-title', 'core/site-tagline' ), true ) ) {
			return true;
		}

		if ( $strip_page_title && ! $in_loop ) {
			if ( in_array( $name, array( 'core/query-title', 'core/post-title' ), true ) ) {
				return true;
			}
		}

		$tag_name = isset( $attrs['tagName'] ) ? strtolower( (string) $attrs['tagName'] ) : '';
		if ( in_array( $tag_name, array( 'header', 'footer', 'aside' ), true ) ) {
			return true;
		}

		$class_name = isset( $attrs['className'] ) ? (string) $attrs['className'] : '';
		if ( '' !== $class_name && preg_match( '/(^|\s)(site-header|site-footer|sidebar|widget-area)(\s|$)/i', $class_name ) ) {
			return true;
		}

		if ( 'core/template-part' === $name ) {
			$area = isset( $attrs['area'] ) ? strtolower( (string) $attrs['area'] ) : '';
			$slug = isset( $attrs['slug'] ) ? strtolower( (string) $attrs['slug'] ) : '';
			if ( in_array( $area, array( 'header', 'footer', 'sidebar' ), true ) ) {
				return true;
			}
			if ( '' !== $slug && preg_match( '/(^|[-_])(header|footer|sidebar|navbar|nav-bar|topbar|top-bar|masthead|announcement)([-_]|$)/i', $slug ) ) {
				return true;
			}
			if ( '' !== $slug && function_exists( 'get_block_template' ) ) {
				$candidates = array_unique( array( get_stylesheet() . '//' . $slug, get_template() . '//' . $slug ) );
				foreach ( $candidates as $tpl_id ) {
					$tp = get_block_template( $tpl_id, 'wp_template_part' );
					if ( $tp && isset( $tp->area ) && in_array( strtolower( (string) $tp->area ), array( 'header', 'footer', 'sidebar' ), true ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Recursively strip theme header/navbar/page-title/sidebar/footer blocks from a parsed block AST
	 * while keeping `innerContent` `null` placeholders cleanly synchronized with `innerBlocks`.
	 */
	private static function filter_canvas_block_node( array $block, $strip_page_title = false, $in_loop = false ) {
		if ( self::is_canvas_chrome_block( $block, $strip_page_title, $in_loop ) ) {
			return null;
		}

		$name       = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$next_loop  = $in_loop || in_array(
			$name,
			array(
				'core/query',
				'core/post-template',
				'woocommerce/product-collection',
				'woocommerce/product-template',
				'woocommerce/all-products',
				'woocommerce/handpicked-products',
				'woocommerce/product-category',
				'woocommerce/product-new',
				'woocommerce/product-best-sellers',
				'woocommerce/product-on-sale',
				'woocommerce/product-top-rated',
			),
			true
		);

		if ( empty( $block['innerBlocks'] ) || ! is_array( $block['innerBlocks'] ) ) {
			return $block;
		}

		$new_inner_blocks  = array();
		$new_inner_content = array();
		$child_cursor      = 0;
		$inner_content     = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array();

		foreach ( $inner_content as $chunk ) {
			if ( null === $chunk ) {
				if ( isset( $block['innerBlocks'][ $child_cursor ] ) && is_array( $block['innerBlocks'][ $child_cursor ] ) ) {
					$filtered_child = self::filter_canvas_block_node( $block['innerBlocks'][ $child_cursor ], $strip_page_title, $next_loop );
					if ( null !== $filtered_child ) {
						$new_inner_blocks[]  = $filtered_child;
						$new_inner_content[] = null;
					}
				}
				$child_cursor++;
			} else {
				$new_inner_content[] = $chunk;
			}
		}

		// Drop wrapper containers (e.g., empty header/sidebar groups/columns) whose entire inner block tree was stripped.
		if ( empty( $new_inner_blocks ) && '' === trim( wp_strip_all_tags( implode( '', $new_inner_content ) ) ) ) {
			return null;
		}

		$block['innerBlocks']  = $new_inner_blocks;
		$block['innerContent'] = $new_inner_content;
		return $block;
	}

	/**
	 * Secondary render_block guard while rendering an FSE canvas template so any header, footer,
	 * sidebar, navbar, or breadcrumb blocks expanded from nested `core/pattern` blocks are also removed.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block array.
	 * @return string
	 */
	public static function filter_rendered_canvas_block( $block_content, $block ) {
		if ( ! is_array( $block ) ) {
			return $block_content;
		}
		$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( '' === $name ) {
			return $block_content;
		}
		if ( in_array( $name, array( 'core/navigation', 'woocommerce/breadcrumbs', 'core/site-logo', 'core/site-title', 'core/site-tagline', 'core/query-title' ), true ) ) {
			return '';
		}
		$tag_name = isset( $attrs['tagName'] ) ? strtolower( (string) $attrs['tagName'] ) : '';
		if ( in_array( $tag_name, array( 'header', 'footer', 'aside' ), true ) ) {
			return '';
		}
		if ( self::is_canvas_chrome_block( $block, false, false ) ) {
			return '';
		}
		return $block_content;
	}

	/**
	 * For Block Themes (FSE), render the active WooCommerce template BEFORE wp_head() with header, navbar,
	 * sidebar, breadcrumbs, page title (catalog/checkout), and footer blocks removed so all block styles,
	 * product galleries, and checkout forms render natively.
	 *
	 * @param string $context 'product' | 'catalog' | 'offer'.
	 * @return string Rendered block template HTML, or empty string to use classic template fallback.
	 */
	public static function prepare_canvas_block_template_html( $context ) {
		if ( ! self::$using_block_tpl || ! in_array( $context, array( 'product', 'catalog' ), true ) ) {
			return '';
		}
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return '';
		}
		if ( ! function_exists( 'get_the_block_template_html' ) || ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
			return '';
		}
		if ( empty( $GLOBALS['_wp_current_template_content'] ) || ! is_string( $GLOBALS['_wp_current_template_content'] ) ) {
			return '';
		}

		$strip_page_title = ( 'catalog' === $context );
		$blocks           = parse_blocks( $GLOBALS['_wp_current_template_content'] );
		if ( empty( $blocks ) || ! is_array( $blocks ) ) {
			return '';
		}

		$filtered = array();
		foreach ( $blocks as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			$res = self::filter_canvas_block_node( $b, $strip_page_title, false );
			if ( null !== $res ) {
				$filtered[] = $res;
			}
		}

		$serialized = serialize_blocks( $filtered );
		if ( '' === trim( $serialized ) ) {
			return '';
		}

		$GLOBALS['_wp_current_template_content'] = $serialized;
		add_filter( 'render_block', array( __CLASS__, 'filter_rendered_canvas_block' ), 999, 2 );
		try {
			return (string) get_the_block_template_html();
		} finally {
			remove_filter( 'render_block', array( __CLASS__, 'filter_rendered_canvas_block' ), 999 );
		}
	}

	/**
	 * Prevent extra background cart-fragments AJAX call on dedicated instant-checkout landing pages.
	 */
	public function dequeue_unneeded_checkout_scripts() {
		if ( ! is_singular() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || ! $this->detect_instant_checkout_page( false ) ) {
			return;
		}
		wp_dequeue_script( 'wc-cart-fragments' );
	}

	/**
	 * Enable WooCommerce checkout scripts/state on pages containing the shortcode or Elementor widget.
	 * Memoized per post ID so repeated is_checkout() calls never re-read Elementor post meta.
	 */
	public function detect_instant_checkout_page( $is_checkout ) {
		if ( $is_checkout ) {
			return true;
		}

		if ( ! is_singular() ) {
			return false;
		}

		$post_id = get_queried_object_id();
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( isset( $this->checkout_page_cache[ $post_id ] ) ) {
			return $this->checkout_page_cache[ $post_id ];
		}

		if ( ! $this->is_authorized_build() ) {
			$this->checkout_page_cache[ $post_id ] = false;
			return false;
		}

		// Always prioritize explicit offer link first so linked landing pages are never skipped by stale `_wcipc_has_checkout = '0'`.
		if ( intval( get_post_meta( $post_id, '_wcipc_linked_offer_id', true ) ) > 0 ) {
			$this->checkout_page_cache[ $post_id ] = true;
			return true;
		}

		// Fast O(1) lookup via save-time indexed post meta (P2 — zero runtime Elementor JSON parsing!).
		$indexed = get_post_meta( $post_id, '_wcipc_has_checkout', true );
		if ( '1' === (string) $indexed ) {
			$this->checkout_page_cache[ $post_id ] = true;
			return true;
		}
		if ( '0' === (string) $indexed ) {
			$this->checkout_page_cache[ $post_id ] = false;
			return false;
		}

		$found = false;
		$post  = get_post( $post_id );

		if ( $post && strpos( (string) $post->post_content, 'custom_product_checkout' ) !== false ) {
			$found = true;
		} elseif ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			// Only read large _elementor_data JSON if page is actually built with Elementor.
			$elementor_data = get_post_meta( $post_id, '_elementor_data', true );
			if ( ! empty( $elementor_data ) && (
				strpos( $elementor_data, 'custom_product_checkout' ) !== false ||
				strpos( $elementor_data, 'wcipc_instant_checkout' ) !== false
			) ) {
				$found = true;
			}
		}

		update_post_meta( $post_id, '_wcipc_has_checkout', $found ? '1' : '0' );
		$this->checkout_page_cache[ $post_id ] = $found;
		return $found;
	}

	/**
	 * Swap product directly inside WooCommerce's native ?wc-ajax=update_order_review request.
	 * Eliminates admin-ajax.php and cuts product-switching time in half (1 request instead of 2).
	 */
	/**
	 * Build authoritative server-side allowlists for an Offer ID (S1).
	 * Includes variation IDs of any variable products configured in the offer.
	 */
	private function get_allowed_ids_for_offer( $offer_id ) {
		$result   = array(
			'main'       => array(),
			'upsell'     => array(),
			'default_id' => 0,
		);
		$offer_id = intval( $offer_id );
		if ( $offer_id <= 0 || ! class_exists( 'WCIPC_Offers' ) ) {
			return $result;
		}

		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer || ! is_array( $offer ) ) {
			return $result;
		}

		$main_ids = array();
		if ( ! empty( $offer['items'] ) && is_array( $offer['items'] ) ) {
			foreach ( $offer['items'] as $row ) {
				$pid = intval( $row['product_id'] ?? 0 );
				if ( $pid <= 0 ) {
					continue;
				}
				$main_ids[] = $pid;
				$prod       = wc_get_product( $pid );
				if ( $prod && $prod->is_type( 'variable' ) ) {
					foreach ( $prod->get_children() as $child_id ) {
						$main_ids[] = intval( $child_id );
					}
				}
			}
		}

		$result['main']       = array_values( array_unique( $main_ids ) );
		$default_id           = intval( $offer['default_id'] ?? 0 );
		$result['default_id'] = ( $default_id > 0 && in_array( $default_id, $result['main'], true ) )
			? $default_id
			: ( ! empty( $result['main'][0] ) ? intval( $result['main'][0] ) : 0 );

		if ( ! empty( $offer['upsell_enabled'] ) && ! empty( $offer['upsell_items'] ) && is_array( $offer['upsell_items'] ) ) {
			$upsell_ids = array();
			foreach ( $offer['upsell_items'] as $urow ) {
				$upid = intval( $urow['product_id'] ?? 0 );
				if ( $upid <= 0 ) {
					continue;
				}
				$upsell_ids[] = $upid;
				$uprod        = wc_get_product( $upid );
				if ( $uprod && $uprod->is_type( 'variable' ) ) {
					foreach ( $uprod->get_children() as $child_id ) {
						$upsell_ids[] = intval( $child_id );
					}
				}
			}
			$result['upsell'] = array_values( array_unique( $upsell_ids ) );
		}

		return $result;
	}

	/**
	 * Verify product exists, is published, purchasable, and in stock (S1).
	 */
	private function is_product_available_for_checkout( $product ) {
		if ( ! ( $product instanceof WC_Product ) ) {
			return false;
		}
		if ( 'publish' !== $product->get_status() ) {
			return false;
		}
		if ( ! $product->is_in_stock() ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			return ! empty( $product->get_children() );
		}
		return $product->is_purchasable();
	}

	/**
	 * Enforce offer allowlist against submitted main product & upsell product IDs (S1).
	 */
	private function enforce_offer_allowlist( $offer_id, $selected_main_id, array $requested_upsells ) {
		$offer_id = intval( $offer_id );
		if ( $offer_id <= 0 ) {
			// Inline shortcode without saved offer ID: validate against session-stored inline allowlist if available.
			$sess_main   = ( function_exists( 'WC' ) && WC()->session ) ? (array) WC()->session->get( 'wcipc_inline_allowed_main', array() ) : array();
			$sess_upsell = ( function_exists( 'WC' ) && WC()->session ) ? (array) WC()->session->get( 'wcipc_inline_allowed_upsell', array() ) : array();
			if ( empty( $sess_main ) ) {
				return array( 0, array() );
			}
			$safe_main    = in_array( intval( $selected_main_id ), array_map( 'intval', $sess_main ), true ) ? intval( $selected_main_id ) : intval( $sess_main[0] );
			$safe_upsells = array_values( array_intersect( array_map( 'intval', $requested_upsells ), array_map( 'intval', $sess_upsell ) ) );
			return array( $safe_main, $safe_upsells );
		}

		$allowed = $this->get_allowed_ids_for_offer( $offer_id );
		if ( empty( $allowed['main'] ) ) {
			return array( 0, array() );
		}

		$safe_main = in_array( intval( $selected_main_id ), $allowed['main'], true )
			? intval( $selected_main_id )
			: intval( $allowed['default_id'] );

		$safe_upsells = empty( $allowed['upsell'] )
			? array()
			: array_values( array_intersect( array_map( 'intval', $requested_upsells ), $allowed['upsell'] ) );

		return array( $safe_main, $safe_upsells );
	}

	public function handle_native_order_review_swap( $post_data ) {
		if ( ! $this->is_authorized_build() || ! is_string( $post_data ) || '' === $post_data ) {
			return;
		}

		if ( strpos( $post_data, 'direct_checkout_product=' ) === false ) {
			return;
		}

		$posted = array();
		parse_str( $post_data, $posted );

		$offer_id = 0;
		if ( class_exists( 'WCIPC_Checkout_Customizer' ) ) {
			if ( ! empty( $posted['wcipc_offer_id'] ) ) {
				$sig      = isset( $posted['wcipc_offer_sig'] ) ? sanitize_text_field( (string) $posted['wcipc_offer_sig'] ) : '';
				$offer_id = WCIPC_Checkout_Customizer::verify_posted_offer_id( intval( $posted['wcipc_offer_id'] ), $sig );
			}
			if ( $offer_id <= 0 ) {
				$offer_id = WCIPC_Checkout_Customizer::resolve_active_offer_id();
			}
			if ( $offer_id > 0 ) {
				WCIPC_Checkout_Customizer::set_active_offer_id( $offer_id );
			}
		}

		$selected_id = isset( $posted['direct_checkout_product'] ) ? intval( $posted['direct_checkout_product'] ) : 0;
		$upsell_ids  = array();
		if ( isset( $posted['wcipc_upsell_products'] ) && is_array( $posted['wcipc_upsell_products'] ) ) {
			$upsell_ids = array_values( array_unique( array_filter( array_map( 'intval', $posted['wcipc_upsell_products'] ) ) ) );
		}

		list( $safe_main, $safe_upsells ) = $this->enforce_offer_allowlist( $offer_id, $selected_id, $upsell_ids );

		if ( $safe_main > 0 ) {
			// O(1) instant skip when only delivery location / shipping method or billing input changed.
			$desired_spec  = $safe_main . '|' . implode( ',', $safe_upsells );
			$expected_cnt  = 1 + count( $safe_upsells );
			$session_spec  = ( function_exists( 'WC' ) && WC()->session ) ? (string) WC()->session->get( 'wcipc_active_cart_spec', '' ) : '';
			$cart_match_ok = (
				'' !== $session_spec &&
				$desired_spec === $session_spec &&
				function_exists( 'WC' ) &&
				WC()->cart &&
				count( WC()->cart->get_cart() ) === $expected_cnt
			);
			if ( $cart_match_ok ) {
				return;
			}
			$this->sync_offer_cart( $safe_main, $safe_upsells, false );
		}
	}

	/**
	 * Render [custom_product_checkout] shortcode.
	 */
	public function render_shortcode( $atts ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return '';
		}

		if ( ! $this->is_authorized_build() ) {
			if ( current_user_can( 'manage_woocommerce' ) ) {
				return sprintf(
					'<div style="padding:14px;border:1px solid #e11d48;background:#fff1f2;color:#881337;border-radius:6px;"><strong>%s</strong> %s <a href="%s" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin-left:8px;padding:4px 12px;border-radius:999px;background:#16a34a;color:#ffffff;font-weight:700;text-decoration:none;">%s</a></div>',
					esc_html__( 'FunnelCrafts:', 'funnelcrafts' ),
					esc_html__( 'Plugin license is inactive for this domain. Activate under FunnelCrafts.', 'funnelcrafts' ),
					esc_url( WCIPC_DEV_LINK ),
					esc_html__( 'WhatsApp Support', 'funnelcrafts' )
				);
			}
			return '';
		}

		$raw_atts = is_array( $atts ) ? $atts : array();

		$offer_id = 0;
		if ( isset( $raw_atts['offer'] ) && '' !== trim( (string) $raw_atts['offer'] ) ) {
			$offer_id = intval( $raw_atts['offer'] );
		} elseif ( isset( $raw_atts['id'] ) && '' !== trim( (string) $raw_atts['id'] ) ) {
			$offer_id = intval( $raw_atts['id'] );
		}

		$source = null;
		if ( $offer_id > 0 ) {
			$source = WCIPC_Offers::get( $offer_id );
			if ( ! $source && empty( $raw_atts['ids'] ) ) {
				if ( current_user_can( 'manage_woocommerce' ) ) {
					return '<p>' . sprintf(
						/* translators: %d: offer ID */
						esc_html__( 'FunnelCrafts Offer #%d was not found. Please check FunnelCrafts → Offer Funnels.', 'funnelcrafts' ),
						$offer_id
					) . '</p>';
				}
				return '';
			}
		} elseif ( empty( $raw_atts['ids'] ) ) {
			$source = WCIPC_Offers::get_default_offer();
			if ( $source && ! empty( $source['id'] ) ) {
				$offer_id = intval( $source['id'] );
			}
			if ( ! $source ) {
				$legacy = get_option( 'wcipc_settings', array() );
				if ( is_array( $legacy ) && ! empty( $legacy['items'] ) ) {
					$source = $legacy;
				}
			}
		}

		$default_ids    = array();
		$default_badges = array();
		if ( is_array( $source ) && ! empty( $source['items'] ) && is_array( $source['items'] ) ) {
			foreach ( $source['items'] as $row ) {
				if ( ! empty( $row['product_id'] ) ) {
					$default_ids[]    = intval( $row['product_id'] );
					$default_badges[] = isset( $row['badge'] ) ? trim( $row['badge'] ) : '';
				}
			}
		}

		$atts = shortcode_atts(
			array(
				'offer'       => '',
				'id'          => '',
				'ids'         => implode( ',', $default_ids ),
				'badges'      => implode( ',', $default_badges ),
				'default'     => is_array( $source ) && isset( $source['default_id'] ) ? strval( $source['default_id'] ) : '',
				'color'       => is_array( $source ) && ! empty( $source['theme_color'] ) ? $source['theme_color'] : '#16a34a',
				'badge_color' => is_array( $source ) && ! empty( $source['badge_color'] ) ? $source['badge_color'] : '#e11d48',
				'heading'     => is_array( $source ) && isset( $source['heading'] ) ? $source['heading'] : 'প্যাকেজ নির্বাচন করুন (Select Your Package):',
				'layout'      => is_array( $source ) && ! empty( $source['layout'] ) ? $source['layout'] : 'vertical',
				'image_size'  => is_array( $source ) && ! empty( $source['image_size'] ) ? intval( $source['image_size'] ) : 56,
			),
			$raw_atts,
			'custom_product_checkout'
		);

		$raw_ids     = array_values( array_filter( array_map( 'intval', explode( ',', $atts['ids'] ) ) ) );
		$raw_badges  = array_map( 'trim', explode( ',', $atts['badges'] ) );
		$theme_color = sanitize_hex_color( $atts['color'] ) ?: '#16a34a';
		$badge_color = sanitize_hex_color( $atts['badge_color'] ) ?: '#e11d48';
		$heading     = sanitize_text_field( $atts['heading'] );
		$layout      = ( 'horizontal' === strtolower( trim( (string) $atts['layout'] ) ) ) ? 'horizontal' : 'vertical';
		$image_size  = max( 36, min( 180, intval( $atts['image_size'] ) ) );

		if ( empty( $raw_ids ) && is_product() ) {
			$raw_ids = array( get_the_ID() );
		}

		// Collect optional Upsell product IDs from the active offer so everything primes in ONE DB batch.
		$upsell_enabled     = is_array( $source ) && ! empty( $source['upsell_enabled'] );
		$upsell_heading     = is_array( $source ) && isset( $source['upsell_heading'] ) ? sanitize_text_field( $source['upsell_heading'] ) : '';
		$upsell_layout      = is_array( $source ) && 'vertical' === ( $source['upsell_layout'] ?? 'horizontal' ) ? 'vertical' : 'horizontal';
		$upsell_image_size  = is_array( $source ) && ! empty( $source['upsell_image_size'] ) ? max( 36, min( 180, intval( $source['upsell_image_size'] ) ) ) : 56;
		$upsell_color       = is_array( $source ) && ! empty( $source['upsell_color'] ) ? ( sanitize_hex_color( $source['upsell_color'] ) ?: '#7c3aed' ) : '#7c3aed';
		$upsell_badge_color = is_array( $source ) && ! empty( $source['upsell_badge_color'] ) ? ( sanitize_hex_color( $source['upsell_badge_color'] ) ?: '#f59e0b' ) : '#f59e0b';
		$raw_upsell_rows    = ( $upsell_enabled && is_array( $source['upsell_items'] ?? null ) ) ? $source['upsell_items'] : array();
		$raw_upsell_ids     = array();
		foreach ( $raw_upsell_rows as $ur ) {
			if ( ! empty( $ur['product_id'] ) ) {
				$raw_upsell_ids[] = intval( $ur['product_id'] );
			}
		}

		$all_prime_ids = array_values( array_unique( array_merge( $raw_ids, $raw_upsell_ids ) ) );
		if ( ! empty( $all_prime_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $all_prime_ids, false, true );
		}

		$product_ids = array();
		$products    = array();
		$badges      = array();
		$thumb_ids   = array();

		foreach ( $raw_ids as $idx => $pid ) {
			$product = wc_get_product( $pid );
			if ( $product ) {
				$product_ids[]    = $pid;
				$products[ $pid ] = $product;
				$badges[]         = isset( $raw_badges[ $idx ] ) ? $raw_badges[ $idx ] : '';
				$img_id           = $product->get_image_id();
				if ( $img_id ) {
					$thumb_ids[] = intval( $img_id );
				}
			}
		}

		if ( empty( $product_ids ) ) {
			return '<p>' . esc_html__( 'Please create an offer in FunnelCrafts or pass valid product IDs in the shortcode.', 'funnelcrafts' ) . '</p>';
		}

		$upsell_ids      = array();
		$upsell_products = array();
		$upsell_badges   = array();
		foreach ( $raw_upsell_rows as $ur ) {
			$upid = isset( $ur['product_id'] ) ? intval( $ur['product_id'] ) : 0;
			if ( $upid <= 0 ) {
				continue;
			}
			$uprod = isset( $products[ $upid ] ) ? $products[ $upid ] : wc_get_product( $upid );
			if ( $uprod ) {
				$upsell_ids[]             = $upid;
				$upsell_products[ $upid ] = $uprod;
				$upsell_badges[]          = isset( $ur['badge'] ) ? trim( (string) $ur['badge'] ) : '';
				$uimg_id                  = $uprod->get_image_id();
				if ( $uimg_id ) {
					$thumb_ids[] = intval( $uimg_id );
				}
			}
		}

		// Batch-prime all main + upsell thumbnail attachment caches in a single DB query.
		if ( ! empty( $thumb_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( $thumb_ids ), false, true );
		}

		$target_default_id = $product_ids[0];
		if ( ! empty( $atts['default'] ) ) {
			$default_val = intval( $atts['default'] );
			if ( in_array( $default_val, $product_ids, true ) ) {
				$target_default_id = $default_val;
			} else {
				$index             = max( 0, $default_val - 1 );
				$target_default_id = isset( $product_ids[ $index ] ) ? $product_ids[ $index ] : $product_ids[0];
			}
		} else {
			foreach ( $badges as $idx => $badge_label ) {
				if ( stripos( $badge_label, 'best value' ) !== false && isset( $product_ids[ $idx ] ) ) {
					$target_default_id = $product_ids[ $idx ];
					break;
				}
			}
		}

		wp_enqueue_style( 'wcipc-frontend' );
		wp_enqueue_script( 'wc-checkout' );
		wp_enqueue_script( 'wcipc-frontend' );

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		if ( ! wp_doing_ajax() ) {
			if ( WC()->session ) {
				if ( ! WC()->session->has_session() ) {
					WC()->session->set_customer_session_cookie( true );
				}
				if ( $offer_id > 0 ) {
					if ( intval( WC()->session->get( 'wcipc_current_offer_id', 0 ) ) !== $offer_id ) {
						WC()->session->set( 'wcipc_current_offer_id', $offer_id );
					}
				} else {
					WC()->session->set( 'wcipc_inline_allowed_main', $product_ids );
					WC()->session->set( 'wcipc_inline_allowed_upsell', $upsell_ids );
				}
			}
			// Pass pre-loaded WC_Product object and skip rebuild if already in cart.
			$this->add_product_cleanly( $target_default_id, true, $products[ $target_default_id ] ?? null );
		}

		$GLOBALS['wcipc_selector_data'] = array(
			'offer_id'           => $offer_id,
			'product_ids'        => $product_ids,
			'products'           => $products,
			'badges'             => $badges,
			'current_id'         => $target_default_id,
			'theme_color'        => $theme_color,
			'badge_color'        => $badge_color,
			'heading'            => $heading,
			'layout'             => $layout,
			'image_size'         => $image_size,
			'upsell_enabled'     => $upsell_enabled && ! empty( $upsell_ids ),
			'upsell_heading'     => $upsell_heading,
			'upsell_ids'         => $upsell_ids,
			'upsell_products'    => $upsell_products,
			'upsell_badges'      => $upsell_badges,
			'upsell_layout'      => $upsell_layout,
			'upsell_image_size'  => $upsell_image_size,
			'upsell_color'       => $upsell_color,
			'upsell_badge_color' => $upsell_badge_color,
		);

		// Activate this specific offer's independent Checkout Form, Titles & Button settings before rendering checkout!
		if ( class_exists( 'WCIPC_Checkout_Customizer' ) ) {
			WCIPC_Checkout_Customizer::set_active_offer_id( $offer_id );
			$cf_opts = WCIPC_Checkout_Customizer::get_settings();
		} else {
			$cf_opts = array();
		}

		$this->upsells_rendered = false;
		$wrapper_cls            = 'wcipc-offer-wrapper';
		if ( ! empty( $cf_opts['enabled'] ) ) {
			$wrapper_cls .= ' wcipc-custom-checkout-active';
			if ( ! empty( $cf_opts['hide_shipping_info'] ) ) {
				$wrapper_cls .= ' wcipc-no-shipping';
			}
			if ( ! empty( $cf_opts['simplify_order_review'] ) ) {
				$wrapper_cls .= ' wcipc-simplified-order';
				remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_checkout_privacy_policy_text', 20 );
			}
			$wrapper_cls .= ( isset( $cf_opts['form_columns'] ) && '2' === strval( $cf_opts['form_columns'] ) ) ? ' wcipc-layout-2col' : ' wcipc-layout-1col';
		}

		ob_start();
		// Guarantee `frontend.css` is enqueued even if `<head>` detection missed an embedded/popup/template shortcode.
		if ( ! wp_style_is( 'wcipc-frontend', 'enqueued' ) && ! wp_style_is( 'wcipc-frontend', 'done' ) ) {
			wp_enqueue_style( 'wcipc-frontend' );
		}
		// Ensure per-offer Place Order button CSS is always output even if embedded via popup/template.
		if ( ! empty( $cf_opts['enabled'] ) && class_exists( 'WCIPC_Checkout_Customizer' ) && ! WCIPC_Checkout_Customizer::has_printed_style_for_offer( $offer_id ) ) {
			echo '<style>' . WCIPC_Checkout_Customizer::build_button_inline_css( $cf_opts, $theme_color, $offer_id ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			WCIPC_Checkout_Customizer::mark_style_printed_for_offer( $offer_id );
		}
		$is_order_received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$before_html       = '';
		$after_html        = '';

		if ( ! $is_order_received && $offer_id > 0 && is_array( $source ) && class_exists( 'WCIPC_Custom_Scripts' ) ) {
			$before_html = WCIPC_Custom_Scripts::render_offer_snippet( $source, 'before' );
			$after_html  = WCIPC_Custom_Scripts::render_offer_snippet( $source, 'after' );
		}

		echo '<div id="custom-direct-checkout-wrapper" class="' . esc_attr( $wrapper_cls ) . '" data-offer-id="' . esc_attr( $offer_id ) . '" style="--brand-color:' . esc_attr( $theme_color ) . ';--badge-color:' . esc_attr( $badge_color ) . ';">';
		if ( '' !== $before_html ) {
			echo "\n<!-- FunnelCrafts Offer #" . intval( $offer_id ) . " Before Checkout Scripts & Custom CSS -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-offer-before-checkout">' . $before_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html landing content, CSS & script injection.
			echo "\n<!-- /FunnelCrafts Offer #" . intval( $offer_id ) . " Before Checkout Scripts & Custom CSS -->\n";
		}

		$form_max_width = ( $offer_id > 0 && is_array( $source ) && ! empty( $source['checkout_max_width'] ) )
			? WCIPC_Offers::sanitize_checkout_max_width( $source['checkout_max_width'] )
			: '960';
		$custom_form_id = ( $offer_id > 0 && is_array( $source ) && isset( $source['checkout_form_id'] ) )
			? WCIPC_Offers::sanitize_checkout_form_id( $source['checkout_form_id'] )
			: '';

		$anchor_style   = ( 'full' === $form_max_width )
			? 'max-width:none;width:100%;'
			: 'max-width:' . intval( $form_max_width ) . 'px;width:100%;';
		$anchor_id_attr = ( '' !== $custom_form_id ) ? ' id="' . esc_attr( $custom_form_id ) . '"' : '';

		echo '<div' . $anchor_id_attr . ' class="wcipc-checkout-form-anchor" style="' . esc_attr( $anchor_style ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $anchor_id_attr attribute value is sanitized and escaped with esc_attr().
		echo WC_Shortcodes::checkout( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core WooCommerce checkout shortcode HTML.
		echo '</div>';

		if ( '' !== $after_html ) {
			echo "\n<!-- FunnelCrafts Offer #" . intval( $offer_id ) . " After Checkout Scripts & Custom CSS -->\n";
			echo '<div class="wcipc-offer-custom-block wcipc-offer-after-checkout">' . $after_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentionally raw admin-only unfiltered_html landing content, CSS & script injection.
			echo "\n<!-- /FunnelCrafts Offer #" . intval( $offer_id ) . " After Checkout Scripts & Custom CSS -->\n";
		}
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Render product selection radio cards inside the WooCommerce checkout form (reusing pre-loaded WC_Product objects).
	 */
	public function render_selector_cards() {
		$this->upsells_rendered = false;
		if ( ! $this->is_authorized_build() || empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return;
		}

		$data        = $GLOBALS['wcipc_selector_data'];
		$offer_id    = isset( $data['offer_id'] ) ? intval( $data['offer_id'] ) : 0;
		$product_ids = $data['product_ids'];
		$products    = isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array();
		$badges      = $data['badges'];
		$current_id  = $data['current_id'];
		$heading     = $data['heading'];
		$layout      = ( isset( $data['layout'] ) && 'horizontal' === $data['layout'] ) ? 'horizontal' : 'vertical';
		$image_size  = isset( $data['image_size'] ) ? max( 36, min( 180, intval( $data['image_size'] ) ) ) : 56;
		$wp_img_key  = ( $image_size > 90 ) ? 'woocommerce_thumbnail' : 'thumbnail';
		$size_class  = ( $image_size >= 88 ) ? ' is-large-thumb' : '';
		?>
		<div class="custom-product-selector<?php echo esc_attr( $size_class ); ?>" style="--prod-img-size:<?php echo esc_attr( $image_size ); ?>px;">
			<?php if ( $offer_id > 0 ) : ?>
				<input type="hidden" name="wcipc_offer_id" value="<?php echo esc_attr( $offer_id ); ?>">
				<input type="hidden" name="wcipc_offer_sig" value="<?php echo esc_attr( WCIPC_Checkout_Customizer::generate_offer_signature( $offer_id ) ); ?>">
			<?php endif; ?>
			<?php if ( ! empty( $heading ) ) : ?>
				<h3 class="custom-product-selector-heading"><?php echo esc_html( $heading ); ?></h3>
			<?php endif; ?>

			<div class="product-options-list is-layout-<?php echo esc_attr( $layout ); ?>">
				<?php
				foreach ( $product_ids as $index => $id ) :
					$product = isset( $products[ $id ] ) ? $products[ $id ] : wc_get_product( $id );
					if ( ! $product ) {
						continue;
					}

					$is_checked = ( $id === $current_id );
					$badge_text = isset( $badges[ $index ] ) ? $badges[ $index ] : '';
					$image_id   = $product->get_image_id();
					$image_url  = $image_id ? wp_get_attachment_image_url( $image_id, $wp_img_key ) : wc_placeholder_img_src( $wp_img_key );
					$price_num  = wc_get_price_to_display( $product );
					?>
					<label class="product-option-card <?php echo $is_checked ? 'is-selected' : ''; ?>" data-price-num="<?php echo esc_attr( '' !== (string) $price_num ? floatval( $price_num ) : 0 ); ?>">
						<?php if ( ! empty( $badge_text ) ) : ?>
							<span class="product-option-badge"><?php echo esc_html( $badge_text ); ?></span>
						<?php endif; ?>

						<span class="product-option-left">
							<input
								type="radio"
								class="product-option-radio"
								name="direct_checkout_product"
								value="<?php echo esc_attr( $id ); ?>"
								autocomplete="off"
								<?php checked( $is_checked ); ?>
							>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $product->get_name() ); ?>" width="<?php echo esc_attr( $image_size ); ?>" height="<?php echo esc_attr( $image_size ); ?>" loading="eager" decoding="async" class="product-option-thumb">
							<span class="product-option-title"><?php echo esc_html( $product->get_name() ); ?></span>
						</span>

						<span class="product-option-price">
							<?php echo wp_kses_post( $product->get_price_html() ); ?>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render optional Upsell Package Section right between Billing Details and Order Review.
	 * Shoppers can select 1 or more additional products using checkboxes; Subtotal & Total update automatically.
	 */
	public function render_upsell_cards() {
		if ( $this->upsells_rendered || ! $this->is_authorized_build() || empty( $GLOBALS['wcipc_selector_data'] ) ) {
			return;
		}

		$cf_opts = class_exists( 'WCIPC_Checkout_Customizer' ) ? WCIPC_Checkout_Customizer::get_settings() : array();
		$is_2col = ! empty( $cf_opts['enabled'] ) && isset( $cf_opts['form_columns'] ) && '2' === strval( $cf_opts['form_columns'] );

		if ( doing_action( 'woocommerce_checkout_billing' ) && ! $is_2col ) {
			return;
		}

		$this->upsells_rendered = true;

		$data = $GLOBALS['wcipc_selector_data'];
		if ( empty( $data['upsell_enabled'] ) || empty( $data['upsell_ids'] ) || ! is_array( $data['upsell_ids'] ) ) {
			return;
		}

		$upsell_ids         = $data['upsell_ids'];
		$upsell_products    = isset( $data['upsell_products'] ) && is_array( $data['upsell_products'] ) ? $data['upsell_products'] : array();
		$upsell_badges      = isset( $data['upsell_badges'] ) && is_array( $data['upsell_badges'] ) ? $data['upsell_badges'] : array();
		$upsell_heading     = isset( $data['upsell_heading'] ) ? $data['upsell_heading'] : '';
		$upsell_layout      = ( isset( $data['upsell_layout'] ) && 'vertical' === $data['upsell_layout'] ) ? 'vertical' : 'horizontal';
		$upsell_image_size  = isset( $data['upsell_image_size'] ) ? max( 36, min( 180, intval( $data['upsell_image_size'] ) ) ) : 56;
		$upsell_wp_img_key  = ( $upsell_image_size > 90 ) ? 'woocommerce_thumbnail' : 'thumbnail';
		$upsell_size_class  = ( $upsell_image_size >= 88 ) ? ' is-large-thumb' : '';
		$upsell_color       = sanitize_hex_color( $data['upsell_color'] ?? '#7c3aed' ) ?: '#7c3aed';
		$upsell_badge_color = sanitize_hex_color( $data['upsell_badge_color'] ?? '#f59e0b' ) ?: '#f59e0b';
		?>
		<div class="custom-product-selector wcipc-upsell-selector<?php echo esc_attr( $upsell_size_class ); ?>" style="--brand-color:<?php echo esc_attr( $upsell_color ); ?>;--badge-color:<?php echo esc_attr( $upsell_badge_color ); ?>;--upsell-accent:<?php echo esc_attr( $upsell_color ); ?>;--prod-img-size:<?php echo esc_attr( $upsell_image_size ); ?>px;">
			<?php if ( ! empty( $upsell_heading ) ) : ?>
				<h3 class="custom-product-selector-heading wcipc-upsell-heading"><?php echo esc_html( $upsell_heading ); ?></h3>
			<?php endif; ?>

			<div class="product-options-list wcipc-upsell-list is-layout-<?php echo esc_attr( $upsell_layout ); ?>">
				<?php
				foreach ( $upsell_ids as $index => $uid ) :
					$product = isset( $upsell_products[ $uid ] ) ? $upsell_products[ $uid ] : wc_get_product( $uid );
					if ( ! $product ) {
						continue;
					}

					$badge_text = isset( $upsell_badges[ $index ] ) ? $upsell_badges[ $index ] : '';
					$image_id   = $product->get_image_id();
					$image_url  = $image_id ? wp_get_attachment_image_url( $image_id, $upsell_wp_img_key ) : wc_placeholder_img_src( $upsell_wp_img_key );
					$price_num  = wc_get_price_to_display( $product );
					?>
					<label class="product-option-card wcipc-upsell-card" data-price-num="<?php echo esc_attr( '' !== (string) $price_num ? floatval( $price_num ) : 0 ); ?>">
						<?php if ( ! empty( $badge_text ) ) : ?>
							<span class="product-option-badge"><?php echo esc_html( $badge_text ); ?></span>
						<?php endif; ?>

						<span class="product-option-left">
							<input
								type="checkbox"
								class="product-option-radio wcipc-upsell-checkbox"
								name="wcipc_upsell_products[]"
								value="<?php echo esc_attr( $uid ); ?>"
								autocomplete="off"
							>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $product->get_name() ); ?>" width="<?php echo esc_attr( $upsell_image_size ); ?>" height="<?php echo esc_attr( $upsell_image_size ); ?>" loading="lazy" decoding="async" class="product-option-thumb">
							<span class="product-option-title"><?php echo esc_html( $product->get_name() ); ?></span>
						</span>

						<span class="product-option-price">
							<?php echo wp_kses_post( $product->get_price_html() ); ?>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Safeguard before final checkout submission: if shopper checked an upsell and clicked Place Order
	 * immediately, ensure the cart matches the submitted main + upsell product selection.
	 */
	public function sync_cart_before_checkout_process() {
		if ( ! $this->is_authorized_build() || empty( $_POST['direct_checkout_product'] ) ) {
			return;
		}

		$offer_id = class_exists( 'WCIPC_Checkout_Customizer' )
			? WCIPC_Checkout_Customizer::resolve_active_offer_id()
			: 0;

		$main_id    = intval( wp_unslash( $_POST['direct_checkout_product'] ) );
		$upsell_ids = array();
		if ( isset( $_POST['wcipc_upsell_products'] ) && is_array( $_POST['wcipc_upsell_products'] ) ) {
			$upsell_ids = array_values( array_unique( array_filter( array_map( 'intval', wp_unslash( $_POST['wcipc_upsell_products'] ) ) ) ) );
		}

		list( $safe_main, $safe_upsells ) = $this->enforce_offer_allowlist( $offer_id, $main_id, $upsell_ids );

		if ( $safe_main > 0 ) {
			$this->sync_offer_cart( $safe_main, $safe_upsells, false );
		}
	}

	/**
	 * Resolve any published, purchasable Simple, Variation, or Variable (first in-stock variation) ID into cart target tuple (S1).
	 */
	private function resolve_cart_item_tuple( $id, $preloaded_product = null ) {
		$product = ( $preloaded_product instanceof WC_Product ) ? $preloaded_product : wc_get_product( $id );
		if ( ! $this->is_product_available_for_checkout( $product ) ) {
			return null;
		}

		$target_product_id   = intval( $id );
		$target_variation_id = 0;
		$target_attributes   = array();

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent || 'publish' !== $parent->get_status() ) {
				return null;
			}
			$target_product_id   = intval( $product->get_parent_id() );
			$target_variation_id = intval( $id );
			$target_attributes   = $product->get_variation_attributes();
		} elseif ( $product->is_type( 'variable' ) ) {
			$children        = $product->get_children();
			$first_variation = null;
			foreach ( $children as $child_id ) {
				$candidate = wc_get_product( $child_id );
				if ( $candidate && $candidate->is_purchasable() && $candidate->is_in_stock() ) {
					$first_variation = $candidate;
					break;
				}
			}
			if ( ! $first_variation ) {
				return null;
			}
			$target_product_id   = intval( $id );
			$target_variation_id = intval( $first_variation->get_id() );
			$target_attributes   = $first_variation->get_variation_attributes();
		}

		return array(
			'product_id'   => $target_product_id,
			'variation_id' => $target_variation_id,
			'attributes'   => $target_attributes,
		);
	}

	private function is_cart_matching_tuples( array $tuples ) {
		$cart_contents = WC()->cart ? WC()->cart->get_cart() : array();
		if ( count( $cart_contents ) !== count( $tuples ) ) {
			return false;
		}

		$expected_sigs = array();
		foreach ( $tuples as $t ) {
			$expected_sigs[] = $t['product_id'] . ':' . $t['variation_id'] . ':1';
		}

		$actual_sigs = array();
		foreach ( $cart_contents as $item ) {
			$actual_sigs[] = intval( $item['product_id'] ) . ':' . intval( $item['variation_id'] ) . ':' . intval( $item['quantity'] );
		}

		sort( $expected_sigs );
		sort( $actual_sigs );
		return $expected_sigs === $actual_sigs;
	}

	public function sync_offer_cart( $main_id, array $upsell_ids = array(), $recalculate = true, $main_product = null ) {
		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		// Prime all target product posts + meta in ONE query before tuple resolution.
		$clean_upsell_ids = array_values( array_unique( array_filter( array_map( 'intval', $upsell_ids ) ) ) );
		$prime_ids        = array_values( array_unique( array_filter( array_merge( array( intval( $main_id ) ), $clean_upsell_ids ) ) ) );
		if ( ! empty( $prime_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $prime_ids, false, true );
		}

		$main_tuple = $this->resolve_cart_item_tuple( $main_id, $main_product );
		if ( ! $main_tuple ) {
			return false;
		}

		$tuples        = array( $main_tuple );
		$main_sig      = $main_tuple['product_id'] . ':' . $main_tuple['variation_id'];
		$seen_keys     = array( $main_sig => true );
		$upsell_tuples = array();

		foreach ( $clean_upsell_ids as $uid ) {
			if ( $uid <= 0 ) {
				continue;
			}
			$u_tuple = $this->resolve_cart_item_tuple( $uid );
			if ( ! $u_tuple ) {
				continue;
			}
			$sig = $u_tuple['product_id'] . ':' . $u_tuple['variation_id'];
			if ( isset( $seen_keys[ $sig ] ) ) {
				continue;
			}
			$seen_keys[ $sig ]     = true;
			$upsell_tuples[ $sig ] = $u_tuple;
			$tuples[]              = $u_tuple;
		}

		$cart_spec = intval( $main_id ) . '|' . implode( ',', $clean_upsell_ids );

		if ( $this->is_cart_matching_tuples( $tuples ) ) {
			if ( WC()->session ) {
				WC()->session->set( 'wcipc_active_cart_spec', $cart_spec );
			}
			return true;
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

		// Suppress intermediate total recalculations & repeated session writes during multi-item cart swap.
		$suppressed_calc   = remove_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20 );
		$suppressed_sess   = remove_action( 'woocommerce_add_to_cart', array( WC()->cart, 'maybe_set_cart_cookies' ), 10 );
		$suppressed_rmcalc = remove_action( 'woocommerce_cart_item_removed', array( WC()->cart, 'calculate_totals' ), 20 );

		// Incremental delta sync when the main product stays identical (fast upsell add/remove without tearing down cart).
		$cur_cart       = WC()->cart->get_cart();
		$first_item     = ! empty( $cur_cart ) ? reset( $cur_cart ) : null;
		$main_in_place  = (
			is_array( $first_item ) &&
			intval( $first_item['product_id'] ?? 0 ) === intval( $main_tuple['product_id'] ) &&
			intval( $first_item['variation_id'] ?? 0 ) === intval( $main_tuple['variation_id'] ) &&
			1 === intval( $first_item['quantity'] ?? 0 )
		);

		if ( $main_in_place ) {
			$first_key     = key( $cur_cart );
			$kept_upsells  = array();
			foreach ( $cur_cart as $c_key => $c_item ) {
				if ( $c_key === $first_key ) {
					continue;
				}
				$c_sig = intval( $c_item['product_id'] ?? 0 ) . ':' . intval( $c_item['variation_id'] ?? 0 );
				if ( isset( $upsell_tuples[ $c_sig ] ) && 1 === intval( $c_item['quantity'] ?? 0 ) && ! isset( $kept_upsells[ $c_sig ] ) ) {
					$kept_upsells[ $c_sig ] = true;
				} else {
					WC()->cart->remove_cart_item( $c_key );
				}
			}
			foreach ( $upsell_tuples as $u_sig => $u_tuple ) {
				if ( ! isset( $kept_upsells[ $u_sig ] ) ) {
					WC()->cart->add_to_cart( $u_tuple['product_id'], 1, $u_tuple['variation_id'], $u_tuple['attributes'] );
				}
			}
		} else {
			WC()->cart->empty_cart( false );
			foreach ( $tuples as $t ) {
				WC()->cart->add_to_cart( $t['product_id'], 1, $t['variation_id'], $t['attributes'] );
			}
		}

		if ( $suppressed_calc ) {
			add_action( 'woocommerce_add_to_cart', array( WC()->cart, 'calculate_totals' ), 20, 0 );
		}
		if ( $suppressed_sess ) {
			add_action( 'woocommerce_add_to_cart', array( WC()->cart, 'maybe_set_cart_cookies' ), 10, 0 );
		}
		if ( $suppressed_rmcalc ) {
			add_action( 'woocommerce_cart_item_removed', array( WC()->cart, 'calculate_totals' ), 20, 0 );
		}

		if ( WC()->session ) {
			WC()->session->set( 'wcipc_active_cart_spec', $cart_spec );
		}

		if ( $recalculate ) {
			WC()->cart->calculate_totals();
		} elseif ( method_exists( WC()->cart, 'set_session' ) ) {
			WC()->cart->set_session();
		}

		return true;
	}

	public function add_product_cleanly( $id, $recalculate = true, $product = null ) {
		return $this->sync_offer_cart( $id, array(), $recalculate, $product );
	}
}

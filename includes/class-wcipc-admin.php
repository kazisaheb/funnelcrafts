<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Admin {

	private const ADM_SEAL = '05d52a79a3a06440655eedb146128284e9213be39bd742aa172d552be2c694e4';

	/**
	 * @var WCIPC_License
	 */
	private $license;

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		add_action( 'admin_menu', array( $this, 'add_submenu_page' ) );
		add_filter( 'submenu_file', array( $this, 'filter_active_submenu_file' ), 20, 2 );
		add_action( 'admin_head', array( $this, 'render_sidebar_icon_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		add_action( 'admin_post_wcipc_save_offer', array( $this, 'save_offer' ) );
		add_action( 'admin_post_wcipc_delete_offer', array( $this, 'delete_offer' ) );
		add_action( 'admin_post_wcipc_duplicate_offer', array( $this, 'duplicate_offer' ) );
		add_action( 'admin_post_wcipc_create_offer_page', array( $this, 'create_and_edit_offer_page' ) );
		add_action( 'admin_post_wcipc_create_thankyou_page', array( $this, 'create_and_edit_thankyou_page' ) );
		add_action( 'wp_ajax_wcipc_get_product_thumb', array( $this, 'ajax_get_product_thumb' ) );
		add_action( 'wp_ajax_wcipc_resolve_product_ids', array( $this, 'ajax_resolve_product_ids' ) );
	}

	/**
	 * Build a submenu label with a colorful icon badge and optional live count pill.
	 */
	private static function format_submenu_label( $icon_modifier, $label, $badge_count = 0, $badge_modifier = '' ) {
		$html = sprintf(
			'<span class="wcipc-sub-row"><span class="wcipc-sub-ico wcipc-sub-ico--%s" aria-hidden="true"></span><span class="wcipc-sub-lbl">%s</span>',
			esc_attr( $icon_modifier ),
			esc_html( $label )
		);
		if ( intval( $badge_count ) > 0 ) {
			$badge_cls = 'wcipc-sub-badge' . ( '' !== $badge_modifier ? ' wcipc-sub-badge--' . esc_attr( $badge_modifier ) : '' );
			$html     .= sprintf( '<span class="%s">%d</span>', $badge_cls, intval( $badge_count ) );
		}
		$html .= '</span>';
		return $html;
	}

	/**
	 * Ensure the exact active FunnelCrafts view highlights cleanly in the WordPress left sidebar submenu.
	 */
	public function filter_active_submenu_file( $submenu_file, $parent_file ) {
		if ( 'wc-instant-checkout' !== $parent_file ) {
			return $submenu_file;
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( in_array( $view, array( 'sliders', 'product_checkout', 'catalog', 'incomplete_orders', 'meta_pixel', 'checkout_scripts', 'custom_scripts', 'protection' ), true ) ) {
			return 'wc-instant-checkout&view=' . $view;
		}
		return 'wc-instant-checkout';
	}

	public function add_submenu_page() {
		// Pass direct SVG file URL (not data:image/svg+xml;base64) so WP's svg-painter.js
		// does not repaint the multicolor Deep Orange icon into a blank monochrome square.
		$menu_icon   = WCIPC_URL . 'assets/images/menu-icon.svg?v=' . WCIPC_VERSION;
		$offer_count  = class_exists( 'WCIPC_Offers' ) ? count( WCIPC_Offers::get_all() ) : 0;
		$slider_obj   = function_exists( 'wp_count_posts' ) && defined( 'SWIFTSLIDE_CPT' ) ? wp_count_posts( SWIFTSLIDE_CPT ) : null;
		$slider_count = $slider_obj ? ( intval( $slider_obj->publish ?? 0 ) + intval( $slider_obj->draft ?? 0 ) ) : 0;
		$inc_pending = class_exists( 'WCIPC_Incomplete_Orders' ) ? WCIPC_Incomplete_Orders::get_pending_count() : 0;
		$menu_title = esc_html__( 'FunnelCrafts', 'funnelcrafts' );

		// Register top-level menu directly BEFORE WooCommerce (WooCommerce sits at position 55.5).
		add_menu_page(
			__( 'FunnelCrafts Pro', 'funnelcrafts' ),
			$menu_title,
			'manage_woocommerce',
			'wc-instant-checkout',
			array( $this, 'render_settings_page' ),
			$menu_icon,
			'55.4'
		);

		// Mirror all top-menubar destinations in the left sidebar submenu with colorful icons & live counts.
		add_submenu_page(
			'wc-instant-checkout',
			__( 'Offer Funnels', 'funnelcrafts' ),
			self::format_submenu_label( 'offers', __( 'Offer Funnels', 'funnelcrafts' ), $offer_count, 'offers' ),
			'manage_woocommerce',
			'wc-instant-checkout',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Sliders Studio', 'funnelcrafts' ),
			self::format_submenu_label( 'sliders', __( 'Sliders Studio', 'funnelcrafts' ), $slider_count, 'sliders' ),
			'manage_woocommerce',
			'wc-instant-checkout&view=sliders',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Product Checkout', 'funnelcrafts' ),
			self::format_submenu_label( 'product', __( 'Product Checkout', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=product_checkout',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Catalog & Shop', 'funnelcrafts' ),
			self::format_submenu_label( 'catalog', __( 'Catalog & Shop', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=catalog',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Incomplete Orders', 'funnelcrafts' ),
			self::format_submenu_label( 'incomplete', __( 'Incomplete Orders', 'funnelcrafts' ), $inc_pending ),
			'manage_woocommerce',
			'wc-instant-checkout&view=incomplete_orders',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Pixel Setup (Meta & TikTok)', 'funnelcrafts' ),
			self::format_submenu_label( 'pixel', __( 'Pixel Setup', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=meta_pixel',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Checkout Form Scripts', 'funnelcrafts' ),
			self::format_submenu_label( 'checkout_scripts', __( 'Checkout Scripts', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=checkout_scripts',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Header & Footer Scripts', 'funnelcrafts' ),
			self::format_submenu_label( 'scripts', __( 'Header & Footer', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=custom_scripts',
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			'wc-instant-checkout',
			__( 'Protection & Settings', 'funnelcrafts' ),
			self::format_submenu_label( 'protection', __( 'Protection', 'funnelcrafts' ) ),
			'manage_woocommerce',
			'wc-instant-checkout&view=protection',
			array( $this, 'render_settings_page' )
		);
	}

	public function render_sidebar_icon_styles() {
		echo '<style>'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wp-menu-image{display:flex;align-items:center;justify-content:center;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wp-menu-image img{width:20px !important;height:20px !important;padding:0 !important;margin:0 !important;opacity:1 !important;filter:none !important;transition:transform .2s ease;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout:hover .wp-menu-image img{transform:scale(1.08);}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-menu-count{box-sizing:border-box !important;display:inline-flex !important;align-items:center;justify-content:center;min-width:16px !important;height:16px !important;padding:0 4px !important;margin-left:5px !important;border-radius:999px !important;background:linear-gradient(135deg,#ea580c,#f97316) !important;color:#ffffff !important;font-size:10px !important;font-weight:700 !important;line-height:1 !important;vertical-align:middle !important;box-shadow:0 1px 3px rgba(234,88,12,.35);}'
			. '#adminmenu #toplevel_page_wc-instant-checkout.current .wcipc-menu-count,#adminmenu #toplevel_page_wc-instant-checkout.wp-has-current-submenu .wcipc-menu-count{background:#ffffff !important;color:#c2410c !important;box-shadow:none !important;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wp-submenu li a{padding:6px 10px !important;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-row{display:flex;align-items:center;gap:8px;line-height:1.25;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-lbl{flex:1 1 auto;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico{width:19px;height:19px;min-width:19px;border-radius:5px;display:inline-block;background-repeat:no-repeat;background-position:center;background-size:12px 12px;transition:transform .16s ease,box-shadow .16s ease;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wp-submenu li a:hover .wcipc-sub-ico,#adminmenu #toplevel_page_wc-instant-checkout .wp-submenu li.current a .wcipc-sub-ico{transform:scale(1.08);}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--offers{background-color:rgba(249,115,22,.22);box-shadow:inset 0 0 0 1px rgba(251,146,60,.35);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22%23fb923c%22%20stroke%3D%22%23fdba74%22%20stroke-width%3D%221.6%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Cpolygon%20points%3D%2213%202%203%2014%2012%2014%2011%2022%2021%2010%2012%2010%2013%202%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--product{background-color:rgba(16,185,129,.22);box-shadow:inset 0 0 0 1px rgba(52,211,153,.35);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22none%22%20stroke%3D%22%2334d399%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Cpath%20d%3D%22M6%202L3%206v14a2%202%200%200%200%202%202h14a2%202%200%200%200%202-2V6l-3-4z%22%20fill%3D%22rgba%2852%2C211%2C153%2C0.18%29%22%2F%3E%3Cline%20x1%3D%223%22%20y1%3D%226%22%20x2%3D%2221%22%20y2%3D%226%22%2F%3E%3Cpath%20d%3D%22M16%2010a4%204%200%200%201-8%200%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--catalog{background-color:rgba(14,165,233,.22);box-shadow:inset 0 0 0 1px rgba(56,189,248,.35);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22rgba%2856%2C189%2C248%2C0.22%29%22%20stroke%3D%22%2338bdf8%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Crect%20x%3D%223%22%20y%3D%223%22%20width%3D%227%22%20height%3D%227%22%20rx%3D%221.5%22%2F%3E%3Crect%20x%3D%2214%22%20y%3D%223%22%20width%3D%227%22%20height%3D%227%22%20rx%3D%221.5%22%2F%3E%3Crect%20x%3D%2214%22%20y%3D%2214%22%20width%3D%227%22%20height%3D%227%22%20rx%3D%221.5%22%2F%3E%3Crect%20x%3D%223%22%20y%3D%2214%22%20width%3D%227%22%20height%3D%227%22%20rx%3D%221.5%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--incomplete{background-color:rgba(244,63,94,.22);box-shadow:inset 0 0 0 1px rgba(251,113,133,.35);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22none%22%20stroke%3D%22%23fb7185%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Ccircle%20cx%3D%229%22%20cy%3D%2220%22%20r%3D%221.4%22%20fill%3D%22%23fb7185%22%2F%3E%3Ccircle%20cx%3D%2219%22%20cy%3D%2220%22%20r%3D%221.4%22%20fill%3D%22%23fb7185%22%2F%3E%3Cpath%20d%3D%22M1%202h3.5l2.4%2011.8a2%202%200%200%200%202%201.6h8.9a2%202%200%200%200%202-1.5L22%206H6%22%20fill%3D%22rgba%28251%2C113%2C133%2C0.16%29%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--pixel{background-color:rgba(24,119,242,.22);box-shadow:inset 0 0 0 1px rgba(96,165,250,.40);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22none%22%20stroke%3D%22%2360a5fa%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Cpath%20d%3D%22M18.178%208c5.096%200%205.096%208%200%208-5.095%200-7.133-8-12.739-8-4.585%200-4.585%208%200%208%205.606%200%207.644-8%2012.74-8z%22%20fill%3D%22rgba%2896%2C165%2C250%2C0.22%29%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--scripts{background-color:rgba(20,184,166,.22);box-shadow:inset 0 0 0 1px rgba(45,212,191,.38);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22none%22%20stroke%3D%22%232dd4bf%22%20stroke-width%3D%222.3%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Cpolyline%20points%3D%2216%2018%2022%2012%2016%206%22%2F%3E%3Cpolyline%20points%3D%228%206%202%2012%208%2018%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--checkout_scripts{background-color:rgba(37,99,235,.22);box-shadow:inset 0 0 0 1px rgba(96,165,250,.4);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22none%22%20stroke%3D%22%2360a5fa%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Crect%20x%3D%223%22%20y%3D%224%22%20width%3D%2218%22%20height%3D%2216%22%20rx%3D%222%22%2F%3E%3Cpolyline%20points%3D%229%2010%207%2012%209%2014%22%2F%3E%3Cpolyline%20points%3D%2215%2010%2017%2012%2015%2014%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--protection{background-color:rgba(139,92,246,.22);box-shadow:inset 0 0 0 1px rgba(167,139,250,.35);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22rgba%28167%2C139%2C250%2C0.22%29%22%20stroke%3D%22%23a78bfa%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Cpath%20d%3D%22M12%2022s8-4%208-10V5l-8-3-8%203v7c0%206%208%2010%208%2010z%22%2F%3E%3Cpolyline%20points%3D%229%2012%2011.2%2014.2%2015.5%209.8%22%20stroke%3D%22%23ddd6fe%22%20stroke-width%3D%222.2%22%20fill%3D%22none%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-badge{display:inline-flex;align-items:center;justify-content:center;min-width:16px;height:16px;padding:0 5px;border-radius:999px;background:rgba(244,63,94,.88);color:#ffffff;font-size:10px;font-weight:700;line-height:1;flex-shrink:0;}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-ico--sliders{background-color:rgba(99,102,241,.24);box-shadow:inset 0 0 0 1px rgba(129,140,248,.42);background-image:url("data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%2024%2024%22%20fill%3D%22rgba%28129%2C140%2C248%2C0.22%29%22%20stroke%3D%22%23818cf8%22%20stroke-width%3D%222.2%22%20stroke-linecap%3D%22round%22%20stroke-linejoin%3D%22round%22%3E%3Crect%20x%3D%222%22%20y%3D%224%22%20width%3D%2220%22%20height%3D%2216%22%20rx%3D%223%22%2F%3E%3Cpolyline%20points%3D%229%2010%207%2012%209%2014%22%2F%3E%3Cpolyline%20points%3D%2215%2010%2017%2012%2015%2014%22%2F%3E%3C%2Fsvg%3E");}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-badge--offers{background:linear-gradient(135deg,#4f46e5,#7c3aed);box-shadow:0 1px 3px rgba(79,70,229,.35);}'
			. '#adminmenu #toplevel_page_wc-instant-checkout .wcipc-sub-badge--sliders{background:linear-gradient(135deg,#0ea5e9,#6366f1);box-shadow:0 1px 3px rgba(99,102,241,.32);}'
			. '</style>';
	}

	public function enqueue_admin_assets( $hook ) {
		if ( ! in_array( $hook, array( 'toplevel_page_wc-instant-checkout', 'woocommerce_page_wc-instant-checkout' ), true ) ) {
			return;
		}

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style(
			'wcipc-admin-ui',
			WCIPC_URL . 'assets/css/admin.css',
			array( 'wp-color-picker' ),
			WCIPC_VERSION
		);

		wp_enqueue_script( 'jquery-ui-sortable' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_enqueue_script( 'wc-enhanced-select' );

		// Enqueue built-in WordPress CodeMirror syntax highlighter on Header & Footer Scripts, Product Checkout, Catalog Customizer, and Offer Funnel Editor.
		$code_editor_settings = false;
		$cur_view             = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$is_offer_editor_req  = ( '' === $cur_view && ( isset( $_GET['edit_offer'] ) || isset( $_GET['new_offer'] ) ) );
		if ( ( in_array( $cur_view, array( 'custom_scripts', 'checkout_scripts', 'product_checkout', 'catalog' ), true ) || $is_offer_editor_req ) && function_exists( 'wp_enqueue_code_editor' ) ) {
			$code_editor_settings = wp_enqueue_code_editor(
				array(
					'type'       => 'text/html',
					'codemirror' => array(
						'indentUnit'        => 2,
						'tabSize'           => 2,
						'indentWithTabs'    => false,
						'lineNumbers'       => true,
						'lineWrapping'      => true,
						'styleActiveLine'   => true,
						'matchBrackets'     => true,
						'autoCloseBrackets' => true,
						'autoCloseTags'     => true,
						'matchTags'         => array( 'bothTags' => true ),
						'autoRefresh'       => true,
						'lint'              => false,
						'foldGutter'        => false,
						'gutters'           => array( 'CodeMirror-linenumbers', 'wcipc-foldgutter' ),
					),
				)
			);
		}

		$is_slider_preview_view = in_array( $cur_view, array( 'product_checkout', 'catalog' ), true );
		if ( $is_slider_preview_view ) {
			wp_enqueue_style(
				'swiftslide-frontend',
				WCIPC_URL . 'assets/css/swiftslide-frontend.css',
				array(),
				SWIFTSLIDE_VERSION
			);
			wp_enqueue_script(
				'swiftslide-frontend',
				WCIPC_URL . 'assets/js/swiftslide-frontend.js',
				array(),
				SWIFTSLIDE_VERSION,
				true
			);
		}

		$admin_js_deps = array( 'jquery', 'jquery-ui-sortable', 'wp-color-picker', 'wc-enhanced-select' );
		if ( false !== $code_editor_settings ) {
			$admin_js_deps[] = 'code-editor';
		}
		if ( $is_slider_preview_view ) {
			$admin_js_deps[] = 'swiftslide-frontend';
		}

		wp_enqueue_script(
			'wcipc-admin-ui',
			WCIPC_URL . 'assets/js/admin.js',
			$admin_js_deps,
			WCIPC_VERSION,
			true
		);

		wp_localize_script(
			'wcipc-admin-ui',
			'wcipcAdminI18n',
			array(
				'searchProduct'     => __( 'Search for a product or variation…', 'funnelcrafts' ),
				'badgePlaceholder'  => __( 'e.g. Best Value, Most Popular', 'funnelcrafts' ),
				'remove'            => __( 'Remove', 'funnelcrafts' ),
				'copied'            => __( 'Copied!', 'funnelcrafts' ),
				'copiedToast'       => __( 'Copied shortcode:', 'funnelcrafts' ),
				'btnLabelPh'        => __( 'e.g. Back to Shop', 'funnelcrafts' ),
				'solid'             => __( 'Solid', 'funnelcrafts' ),
				'outline'           => __( 'Outline', 'funnelcrafts' ),
				'cfLabelPh'         => __( 'e.g. Select Size', 'funnelcrafts' ),
				'typeRadioIcon'     => __( 'Radio (with Icons)', 'funnelcrafts' ),
				'typeSelect'        => __( 'Select Dropdown', 'funnelcrafts' ),
				'typeRadio'         => __( 'Standard Radio', 'funnelcrafts' ),
				'typeText'          => __( 'Text Input', 'funnelcrafts' ),
				'typeTextarea'      => __( 'Textarea', 'funnelcrafts' ),
				'defaultValueOpt'   => __( 'Default Value (optional, e.g. 36)', 'funnelcrafts' ),
				'dragToReorder'     => __( 'Drag to reorder', 'funnelcrafts' ),
				'reorderedToast'    => __( 'Order updated — remember to save changes.', 'funnelcrafts' ),
				'fullWidth'         => __( 'Full Width', 'funnelcrafts' ),
				'halfWidth'         => __( 'Half Width', 'funnelcrafts' ),
				'defaultPlaceOrder' => __( 'Place order', 'funnelcrafts' ),
				'showKey'           => __( 'Show license key', 'funnelcrafts' ),
				'hideKey'           => __( 'Hide license key', 'funnelcrafts' ),
				'unsavedTitle'      => __( 'Unsaved Changes', 'funnelcrafts' ),
				'unsavedDesc'       => __( 'You have unsaved changes on this page. Leaving now will discard your recent edits.', 'funnelcrafts' ),
				'stayEditing'       => __( 'Stay & Keep Editing', 'funnelcrafts' ),
				'discardLeave'      => __( 'Discard & Leave', 'funnelcrafts' ),
				'saveNow'           => __( 'Save Changes', 'funnelcrafts' ),
				'deleteTitle'       => __( 'Delete Funnel?', 'funnelcrafts' ),
				'deleteDescPrefix'  => __( 'Are you sure you want to permanently delete', 'funnelcrafts' ),
				'deleteDescSuffix'  => __( 'Pages using its shortcode will stop rendering this offer. This action cannot be undone.', 'funnelcrafts' ),
				'deleteConfirm'     => __( 'Yes, Delete Funnel', 'funnelcrafts' ),
				'dupTitle'          => __( 'Duplicate Funnel?', 'funnelcrafts' ),
				'dupDescPrefix'     => __( 'Create a complete copy of', 'funnelcrafts' ),
				'dupDescSuffix'     => __( 'including all products, billing fields, custom titles, button styling, Thank You settings, and a new dedicated landing page?', 'funnelcrafts' ),
				'dupConfirm'        => __( 'Yes, Duplicate Funnel', 'funnelcrafts' ),
				'exportTitle'       => __( 'Export Funnel as JSON?', 'funnelcrafts' ),
				'exportDescPrefix'  => __( 'Download a complete portable JSON export of', 'funnelcrafts' ),
				'exportDescSuffix'  => __( 'including all offer settings, products, associated Sliders Studio sliders, images, Elementor landing page, and Thank You page?', 'funnelcrafts' ),
				'exportConfirm'     => __( 'Yes, Export JSON', 'funnelcrafts' ),
				'exportingToast'    => __( 'Preparing funnel JSON download…', 'funnelcrafts' ),
				'cancel'            => __( 'Cancel', 'funnelcrafts' ),
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'thumbNonce'        => wp_create_nonce( 'wcipc_prod_thumb_nonce' ),
				'prodResolveNonce'  => wp_create_nonce( 'wcipc_resolve_product_ids_nonce' ),
				'incNonce'          => wp_create_nonce( 'wcipc_incomplete_admin_nonce' ),
				'testPixelNonce'    => wp_create_nonce( 'wcipc_test_pixel_nonce' ),
				'placeholderImg'    => function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'thumbnail' ) : '',
				'invalidJsonFile'   => __( 'Please select a valid FunnelCrafts .json funnel file.', 'funnelcrafts' ),
				'importingLabel'    => __( 'Importing Funnel & Media…', 'funnelcrafts' ),
				'productsLabel'     => __( 'Products', 'funnelcrafts' ),
				'slidersLabel'      => __( 'Sliders', 'funnelcrafts' ),
				'slidesLabel'       => __( 'slides', 'funnelcrafts' ),
				'upsellsLabel'      => __( 'Upsells', 'funnelcrafts' ),
				'landingPageLabel'  => __( 'Landing Page', 'funnelcrafts' ),
				'thankyouPageLabel' => __( 'Thank You Page', 'funnelcrafts' ),
				'includedLabel'     => __( 'Included', 'funnelcrafts' ),
				'autoCreateLabel'   => __( 'Auto-create', 'funnelcrafts' ),
				'builtInLabel'      => __( 'Built-in', 'funnelcrafts' ),
				'codeEditor'        => $code_editor_settings,
			)
		);
	}

	/**
	 * Save (create or update) a complete Offer Shortcode including its independent 5 tabs.
	 */
	/**
	 * Return thumbnail URL for a selected WooCommerce product/variation in the Offer Editor.
	 */
	public function ajax_get_product_thumb() {
		check_ajax_referer( 'wcipc_prod_thumb_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'url' => '' ), 403 );
		}
		$pid     = isset( $_POST['product_id'] ) ? intval( wp_unslash( $_POST['product_id'] ) ) : 0;
		$url     = function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'thumbnail' ) : '';
		$product = $pid > 0 ? wc_get_product( $pid ) : false;
		if ( $product ) {
			$img_id = intval( $product->get_image_id() );
			if ( $img_id <= 0 && $product->is_type( 'variation' ) ) {
				$parent = wc_get_product( $product->get_parent_id() );
				if ( $parent ) {
					$img_id = intval( $parent->get_image_id() );
				}
			}
			if ( $img_id > 0 ) {
				$found = wp_get_attachment_image_url( $img_id, 'thumbnail' );
				if ( $found ) {
					$url = $found;
				}
			}
		}
		wp_send_json_success( array( 'url' => esc_url_raw( $url ) ) );
	}

	/**
	 * Resolve comma/space-separated Product IDs for quick Product-Specific Rule assignment.
	 */
	public function ajax_resolve_product_ids() {
		check_ajax_referer( 'wcipc_resolve_product_ids_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
		}

		$raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
		$tokens  = preg_split( '/[\s,;]+/', trim( $raw_ids ) );
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', (array) $tokens ) ) ) );

		$found   = array();
		$missing = array();

		foreach ( array_slice( $ids, 0, 50 ) as $pid ) {
			$prod = wc_get_product( $pid );
			if ( $prod && 'trash' !== $prod->get_status() ) {
				$found[] = array(
					'id'    => $pid,
					'label' => wp_strip_all_tags( $prod->get_formatted_name() ),
				);
			} else {
				$missing[] = $pid;
			}
		}

		wp_send_json_success(
			array(
				'products' => $found,
				'missing'  => $missing,
			)
		);
	}

	public function save_offer() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ) );
		}

		check_admin_referer( 'wcipc_save_offer_nonce' );

		if ( ! $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid license key first.', 'funnelcrafts' ) );
		}

		$posted        = wp_unslash( $_POST );
		$incoming_id   = isset( $posted['wcipc_offer_id'] ) ? intval( $posted['wcipc_offer_id'] ) : 0;
		$is_new_offer  = ( $incoming_id <= 0 );
		$raw_items     = isset( $posted['wcipc_items'] ) && is_array( $posted['wcipc_items'] ) ? $posted['wcipc_items'] : array();
		$raw_upsells   = isset( $posted['wcipc_upsell_items'] ) && is_array( $posted['wcipc_upsell_items'] ) ? $posted['wcipc_upsell_items'] : array();
		$raw_buttons   = isset( $posted['wcipc_ty_buttons'] ) && is_array( $posted['wcipc_ty_buttons'] ) ? $posted['wcipc_ty_buttons'] : array();
		$checkout_form = WCIPC_Checkout_Customizer::sanitize_posted_settings( $posted );
		$offer_page_id = isset( $posted['wcipc_offer_page_id'] ) ? intval( $posted['wcipc_offer_page_id'] ) : 0;

		$save_payload = array(
			'id'                  => $incoming_id,
			'name'                => isset( $posted['wcipc_offer_name'] ) ? sanitize_text_field( $posted['wcipc_offer_name'] ) : '',
			'items'               => $raw_items,
			'default_id'          => isset( $posted['wcipc_default_id'] ) ? intval( $posted['wcipc_default_id'] ) : 0,
			'heading'             => isset( $posted['wcipc_heading'] ) ? sanitize_text_field( $posted['wcipc_heading'] ) : '',
			'layout'              => ( isset( $posted['wcipc_layout'] ) && 'horizontal' === $posted['wcipc_layout'] ) ? 'horizontal' : 'vertical',
			'image_size'          => isset( $posted['wcipc_image_size'] ) ? max( 36, min( 180, intval( $posted['wcipc_image_size'] ) ) ) : 56,
			'theme_color'         => isset( $posted['wcipc_theme_color'] ) ? sanitize_text_field( $posted['wcipc_theme_color'] ) : '#ea580c',
			'badge_color'         => isset( $posted['wcipc_badge_color'] ) ? sanitize_text_field( $posted['wcipc_badge_color'] ) : '#e11d48',
			'upsell_enabled'      => ! empty( $posted['wcipc_upsell_enabled'] ),
			'upsell_heading'      => isset( $posted['wcipc_upsell_heading'] ) ? sanitize_text_field( $posted['wcipc_upsell_heading'] ) : '',
			'upsell_items'        => $raw_upsells,
			'upsell_layout'       => ( isset( $posted['wcipc_upsell_layout'] ) && 'vertical' === $posted['wcipc_upsell_layout'] ) ? 'vertical' : 'horizontal',
			'upsell_image_size'   => isset( $posted['wcipc_upsell_image_size'] ) ? max( 36, min( 180, intval( $posted['wcipc_upsell_image_size'] ) ) ) : 56,
			'upsell_color'        => isset( $posted['wcipc_upsell_color'] ) ? sanitize_text_field( $posted['wcipc_upsell_color'] ) : '#7c3aed',
			'upsell_badge_color'  => isset( $posted['wcipc_upsell_badge_color'] ) ? sanitize_text_field( $posted['wcipc_upsell_badge_color'] ) : '#f59e0b',
			'offer_page_id'       => $offer_page_id,
			'checkout_form'       => $checkout_form,
			'thankyou_enabled'    => ! empty( $posted['wcipc_ty_enabled'] ),
			'thankyou_canvas'     => ! empty( $posted['wcipc_ty_canvas'] ),
			'thankyou_page_id'    => isset( $posted['wcipc_ty_page_id'] ) ? intval( $posted['wcipc_ty_page_id'] ) : 0,
			'thankyou_title'      => isset( $posted['wcipc_ty_title'] ) ? sanitize_text_field( $posted['wcipc_ty_title'] ) : '',
			'thankyou_subtitle'   => isset( $posted['wcipc_ty_subtitle'] ) ? sanitize_text_field( $posted['wcipc_ty_subtitle'] ) : '',
			'thankyou_message'    => isset( $posted['wcipc_ty_message'] ) ? wp_kses_post( $posted['wcipc_ty_message'] ) : '',
			'thankyou_buttons'    => $raw_buttons,
			'pixel_enabled'       => ! empty( $posted['wcipc_pixel_enabled'] ),
			'pixel_id'            => isset( $posted['wcipc_pixel_id'] ) ? preg_replace( '/\D+/', '', (string) $posted['wcipc_pixel_id'] ) : '',
			'capi_enabled'        => ! empty( $posted['wcipc_capi_enabled'] ),
			'capi_token'          => isset( $posted['wcipc_capi_token'] ) ? sanitize_textarea_field( trim( (string) $posted['wcipc_capi_token'] ) ) : '',
			'pixel_test_code'     => isset( $posted['wcipc_pixel_test_code'] ) ? sanitize_text_field( trim( (string) $posted['wcipc_pixel_test_code'] ) ) : '',
			'tiktok_enabled'      => ! empty( $posted['wcipc_tiktok_enabled'] ),
			'tiktok_pixel_id'     => isset( $posted['wcipc_tiktok_pixel_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', trim( (string) $posted['wcipc_tiktok_pixel_id'] ) ) : '',
			'tiktok_eapi_enabled' => ! empty( $posted['wcipc_tiktok_eapi_enabled'] ),
			'tiktok_eapi_token'   => isset( $posted['wcipc_tiktok_eapi_token'] ) ? sanitize_textarea_field( trim( (string) $posted['wcipc_tiktok_eapi_token'] ) ) : '',
			'tiktok_test_code'    => isset( $posted['wcipc_tiktok_test_code'] ) ? sanitize_text_field( trim( (string) $posted['wcipc_tiktok_test_code'] ) ) : '',
			'landing_canvas'      => ! empty( $posted['wcipc_landing_canvas'] ),
		);

		$raw_mw_preset = isset( $posted['wcipc_checkout_max_width_preset'] ) ? sanitize_text_field( (string) $posted['wcipc_checkout_max_width_preset'] ) : '960';
		$raw_mw_val    = ( 'custom' === $raw_mw_preset && isset( $posted['wcipc_checkout_max_width_custom'] ) )
			? (string) $posted['wcipc_checkout_max_width_custom']
			: $raw_mw_preset;
		$save_payload['checkout_max_width'] = WCIPC_Offers::sanitize_checkout_max_width( $raw_mw_val );
		$save_payload['checkout_form_id']   = WCIPC_Offers::sanitize_checkout_form_id( $posted['wcipc_checkout_form_id'] ?? '' );

		if ( class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit() ) {
			$save_payload['scripts_enabled']           = ! empty( $posted['wcipc_offer_scripts_enabled'] );
			$save_payload['scripts_exclude_admins']    = ! empty( $posted['wcipc_offer_scripts_exclude_admins'] );
			$offer_url_conds                            = WCIPC_Custom_Scripts::sanitize_posted_url_conditions( $posted, 'wcipc_offer_scripts_' );
			$save_payload['scripts_condition_mode']     = $offer_url_conds['scripts_condition_mode'];
			$save_payload['scripts_condition_match']    = $offer_url_conds['scripts_condition_match'];
			$save_payload['scripts_conditions']         = $offer_url_conds['scripts_conditions'];
			$save_payload['scripts_conditional_rules']  = isset( $posted['wcipc_offer_scripts_rules'] ) && is_array( $posted['wcipc_offer_scripts_rules'] )
				? $posted['wcipc_offer_scripts_rules']
				: array();
			$save_payload['before_checkout_code']       = isset( $posted['wcipc_before_checkout_code'] ) ? (string) $posted['wcipc_before_checkout_code'] : '';
			$save_payload['after_checkout_code']        = isset( $posted['wcipc_after_checkout_code'] ) ? (string) $posted['wcipc_after_checkout_code'] : '';
		}

		$saved_id = WCIPC_Offers::save( $save_payload );

		// Auto-create a dedicated Elementor-ready page with the offer name when creating a new offer.
		if ( $is_new_offer && $offer_page_id <= 0 && current_user_can( 'publish_pages' ) ) {
			WCIPC_Offers::create_offer_landing_page( $saved_id );
		}

		$subtab = isset( $posted['wcipc_offer_subtab'] ) ? sanitize_key( $posted['wcipc_offer_subtab'] ) : 'products';
		if ( ! in_array( $subtab, array( 'products', 'upsell', 'billing_fields', 'titles_labels', 'button_style', 'thankyou', 'meta_pixel', 'custom_scripts' ), true ) ) {
			$subtab = 'products';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'wc-instant-checkout',
					'edit_offer'  => $saved_id,
					'subtab'      => $subtab,
					'offer_saved' => $saved_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function duplicate_offer() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ) );
		}

		$offer_id = isset( $_GET['offer_id'] ) ? intval( $_GET['offer_id'] ) : 0;
		check_admin_referer( 'wcipc_duplicate_offer_' . $offer_id );

		if ( ! $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid license key first.', 'funnelcrafts' ) );
		}

		$new_id = WCIPC_Offers::duplicate( $offer_id );
		if ( $new_id > 0 && current_user_can( 'publish_pages' ) ) {
			WCIPC_Offers::create_offer_landing_page( $new_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'wc-instant-checkout',
					'offer_duplicated' => $new_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function delete_offer() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ) );
		}

		$offer_id = isset( $_GET['offer_id'] ) ? intval( $_GET['offer_id'] ) : 0;
		check_admin_referer( 'wcipc_delete_offer_' . $offer_id );

		if ( ! $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid license key first.', 'funnelcrafts' ) );
		}

		WCIPC_Offers::delete( $offer_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'wc-instant-checkout',
					'offer_deleted' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function create_and_edit_offer_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ) );
		}

		$offer_id = isset( $_GET['offer_id'] ) ? intval( $_GET['offer_id'] ) : 0;
		check_admin_referer( 'wcipc_create_offer_page_' . $offer_id );

		if ( ! $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid license key first.', 'funnelcrafts' ) );
		}

		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer ) {
			wp_die( esc_html__( 'Offer not found. Please save the offer first.', 'funnelcrafts' ) );
		}

		$page_id = intval( $offer['offer_page_id'] ?? 0 );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			$page_id = WCIPC_Offers::create_offer_landing_page( $offer_id );
		}

		if ( $page_id <= 0 ) {
			wp_die( esc_html__( 'Could not create Offer landing page.', 'funnelcrafts' ) );
		}

		$has_elementor = defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );
		$redirect_url  = $has_elementor
			? admin_url( 'post.php?post=' . intval( $page_id ) . '&action=elementor' )
			: admin_url( 'post.php?post=' . intval( $page_id ) . '&action=edit' );

		wp_safe_redirect( $redirect_url );
		exit;
	}

	public function create_and_edit_thankyou_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ) );
		}

		$offer_id = isset( $_GET['offer_id'] ) ? intval( $_GET['offer_id'] ) : 0;
		check_admin_referer( 'wcipc_create_ty_page_' . $offer_id );

		if ( ! $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL ) ) {
			wp_die( esc_html__( 'Please activate a valid license key first.', 'funnelcrafts' ) );
		}

		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer ) {
			wp_die( esc_html__( 'Offer not found. Please save the offer first.', 'funnelcrafts' ) );
		}

		$has_elementor = defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );
		/* translators: %s: offer name */
		$page_title    = sprintf( __( 'Thank You — %s', 'funnelcrafts' ), $offer['name'] );

		$page_id = wp_insert_post(
			array(
				'post_title'   => $page_title,
				'post_content' => '[wcipc_thankyou offer="' . intval( $offer_id ) . '"]',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			wp_die( esc_html__( 'Could not create Thank You page.', 'funnelcrafts' ) );
		}

		if ( $has_elementor ) {
			$el_data = array(
				array(
					'id'       => substr( md5( 'sec_' . $page_id . time() ), 0, 7 ),
					'elType'   => 'section',
					'settings' => array(
						'content_width' => array( 'unit' => 'px', 'size' => 860 ),
					),
					'elements' => array(
						array(
							'id'       => substr( md5( 'col_' . $page_id . time() ), 0, 7 ),
							'elType'   => 'column',
							'settings' => array( '_column_size' => 100 ),
							'elements' => array(
								array(
									'id'         => substr( md5( 'wid_' . $page_id . time() ), 0, 7 ),
									'elType'     => 'widget',
									'widgetType' => 'wcipc_thankyou_widget',
									'settings'   => array(
										'offer_id'      => strval( $offer_id ),
										'show_header'   => 'yes',
										'show_message'  => 'yes',
										'show_summary'  => 'yes',
										'show_customer' => 'yes',
										'show_buttons'  => 'yes',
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

		update_post_meta( $page_id, '_wcipc_is_funnel_page', '1' );
		$offer['thankyou_enabled'] = true;
		$offer['thankyou_page_id'] = intval( $page_id );
		WCIPC_Offers::save( $offer );

		$redirect_url = $has_elementor
			? admin_url( 'post.php?post=' . intval( $page_id ) . '&action=elementor' )
			: admin_url( 'post.php?post=' . intval( $page_id ) . '&action=edit' );

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Render CRM key-pair mapping dropdown shared across Offer Funnel and Single Product custom fields.
	 */
	private function render_crm_key_select( $input_name, $selected_key = 'auto', $extra_cls = '' ) {
		$selected_key = class_exists( 'WCIPC_Checkout_Customizer' )
			? WCIPC_Checkout_Customizer::sanitize_crm_key( $selected_key )
			: 'auto';
		$select_cls   = trim( 'wcipc-select ' . $extra_cls );
		?>
		<div class="wcipc-cf-crm-map-row" style="margin-top:6px;display:flex;align-items:center;gap:6px;">
			<span style="font-size:11px;font-weight:600;color:#64748b;white-space:nowrap;"><?php esc_html_e( 'CRM Key:', 'funnelcrafts' ); ?></span>
			<select class="<?php echo esc_attr( $select_cls ); ?>" name="<?php echo esc_attr( $input_name ); ?>" style="height:30px !important;min-height:30px !important;font-size:12px !important;flex:1;">
				<option value="auto" <?php selected( $selected_key, 'auto' ); ?>><?php esc_html_e( 'Auto-detect (Size / Color / Note)', 'funnelcrafts' ); ?></option>
				<option value="size" <?php selected( $selected_key, 'size' ); ?>><?php esc_html_e( 'Size (CRM: size)', 'funnelcrafts' ); ?></option>
				<option value="color" <?php selected( $selected_key, 'color' ); ?>><?php esc_html_e( 'Color (CRM: color)', 'funnelcrafts' ); ?></option>
				<option value="color_note" <?php selected( $selected_key, 'color_note' ); ?>><?php esc_html_e( 'Color Note (CRM: color_note)', 'funnelcrafts' ); ?></option>
				<option value="none" <?php selected( $selected_key, 'none' ); ?>><?php esc_html_e( 'None (Order Dashboard Only)', 'funnelcrafts' ); ?></option>
			</select>
		</div>
		<?php
	}

	/**
	 * Reusable 6-dot drag handle SVG.
	 */
	private function render_drag_handle() {
		?>
		<span class="wcipc-drag-handle" title="<?php esc_attr_e( 'Drag to reorder', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Drag to reorder', 'funnelcrafts' ); ?>">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="5" r="1.8"/><circle cx="15" cy="5" r="1.8"/><circle cx="9" cy="12" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="9" cy="19" r="1.8"/><circle cx="15" cy="19" r="1.8"/></svg>
		</span>
		<?php
	}

	/**
	 * Render a VS Code One Dark Pro IDE code editor window shared by Global Header & Footer and Per-Offer Before & After Checkout.
	 *
	 * @param array $args Editor window configuration.
	 */
	private function render_ide_editor_window( array $args ) {
		$id          = sanitize_html_class( (string) ( $args['id'] ?? 'wcipc_code_editor' ) );
		$name        = (string) ( $args['name'] ?? $id );
		$value       = (string) ( $args['value'] ?? '' );
		$filename    = (string) ( $args['filename'] ?? 'scripts.html' );
		$hook_pill   = (string) ( $args['hook_pill'] ?? 'HTML' );
		$status_hook = (string) ( $args['status_hook'] ?? 'frontend' );
		$lang_label  = (string) ( $args['lang_label'] ?? 'HTML / CSS / JS' );
		$max_kb      = max( 1, intval( $args['max_kb'] ?? 100 ) );
		$max_bytes   = $max_kb * 1024;
		$snippets    = isset( $args['snippets'] ) && is_array( $args['snippets'] ) ? $args['snippets'] : array();
		$placeholder = (string) ( $args['placeholder'] ?? '' );
		$can_edit    = ! empty( $args['can_edit'] );

		$snippet_labels = array(
			'style'    => array( 'label' => '+ <style>', 'title' => __( 'Insert <style> CSS block', 'funnelcrafts' ) ),
			'script'   => array( 'label' => '+ <script>', 'title' => __( 'Insert <script> JS block', 'funnelcrafts' ) ),
			'meta'     => array( 'label' => '+ <meta>', 'title' => __( 'Insert <meta> verification tag', 'funnelcrafts' ) ),
			'section'  => array( 'label' => '+ <section>', 'title' => __( 'Insert responsive HTML landing <section> block', 'funnelcrafts' ) ),
			'noscript' => array( 'label' => '+ <noscript>', 'title' => __( 'Insert <noscript> fallback block', 'funnelcrafts' ) ),
		);
		?>
		<div class="wcipc-ide-window" data-editor-id="<?php echo esc_attr( $id ); ?>" data-max-bytes="<?php echo esc_attr( $max_bytes ); ?>" data-max-kb="<?php echo esc_attr( $max_kb ); ?>">
			<div class="wcipc-ide-header">
				<div class="wcipc-ide-title-group">
					<button type="button" class="wcipc-ide-btn wcipc-ide-topleft-expand wcipc-cs-fullscreen-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Toggle Fullscreen Editor (Esc to exit)', 'funnelcrafts' ); ?>">
						<svg class="wcipc-expand-icon--enter" width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
						<svg class="wcipc-expand-icon--exit" width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="14" y1="10" x2="21" y2="3"/><line x1="10" y1="14" x2="3" y2="21"/></svg>
						<span><?php esc_html_e( 'Expand', 'funnelcrafts' ); ?></span>
					</button>
					<span class="wcipc-ide-tab">
						<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
						<span><?php echo esc_html( $filename ); ?></span>
						<span class="wcipc-ide-hook-pill"><?php echo esc_html( $hook_pill ); ?></span>
					</span>
				</div>
				<div class="wcipc-ide-actions">
					<?php if ( $can_edit && ! empty( $snippets ) ) : ?>
						<?php foreach ( $snippets as $snip_key ) :
							if ( ! isset( $snippet_labels[ $snip_key ] ) ) {
								continue;
							}
							?>
							<button type="button" class="wcipc-ide-btn wcipc-ide-btn--tag wcipc-cs-insert-btn" data-target="<?php echo esc_attr( $id ); ?>" data-snippet="<?php echo esc_attr( $snip_key ); ?>" title="<?php echo esc_attr( $snippet_labels[ $snip_key ]['title'] ); ?>"><?php echo esc_html( $snippet_labels[ $snip_key ]['label'] ); ?></button>
						<?php endforeach; ?>
						<span class="wcipc-ide-sep" aria-hidden="true"></span>
					<?php endif; ?>
					<span class="wcipc-ide-font-group" role="group" aria-label="<?php esc_attr_e( 'Code editor font size', 'funnelcrafts' ); ?>">
						<button type="button" class="wcipc-ide-btn wcipc-ide-btn--font wcipc-cs-font-dec" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Decrease font size', 'funnelcrafts' ); ?>">A-</button>
						<button type="button" class="wcipc-ide-btn wcipc-ide-btn--font-val wcipc-cs-font-reset" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Reset font size to 13px', 'funnelcrafts' ); ?>">13px</button>
						<button type="button" class="wcipc-ide-btn wcipc-ide-btn--font wcipc-cs-font-inc" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Increase font size', 'funnelcrafts' ); ?>">A+</button>
					</span>
					<button type="button" class="wcipc-ide-btn wcipc-cs-theme-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Switch Light / Dark code editor theme', 'funnelcrafts' ); ?>">
						<svg class="wcipc-theme-icon wcipc-theme-icon--sun" width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="4"/><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="4.93" y1="4.93" x2="7.05" y2="7.05"/><line x1="16.95" y1="16.95" x2="19.07" y2="19.07"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/><line x1="4.93" y1="19.07" x2="7.05" y2="16.95"/><line x1="16.95" y1="7.05" x2="19.07" y2="4.93"/></svg>
						<svg class="wcipc-theme-icon wcipc-theme-icon--moon" width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
						<span><?php esc_html_e( 'Light', 'funnelcrafts' ); ?></span>
					</button>
					<button type="button" class="wcipc-ide-btn wcipc-cs-find-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Find & Replace code (Ctrl+F / Ctrl+H)', 'funnelcrafts' ); ?>">
						<svg width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
						<span><?php esc_html_e( 'Find', 'funnelcrafts' ); ?></span>
					</button>
					<button type="button" class="wcipc-ide-btn wcipc-cs-fold-all-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Collapse or expand all <></> blocks', 'funnelcrafts' ); ?>">
						<svg width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
						<span><?php esc_html_e( 'Fold', 'funnelcrafts' ); ?></span>
					</button>
					<button type="button" class="wcipc-ide-btn is-active wcipc-cs-wrap-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Toggle Word Wrap', 'funnelcrafts' ); ?>"><?php esc_html_e( 'Wrap', 'funnelcrafts' ); ?></button>
					<button type="button" class="wcipc-ide-btn wcipc-cs-copy-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Copy all code', 'funnelcrafts' ); ?>">
						<svg width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
						<span><?php esc_html_e( 'Copy', 'funnelcrafts' ); ?></span>
					</button>
					<?php if ( $can_edit ) : ?>
						<button type="button" class="wcipc-ide-btn wcipc-ide-btn--danger wcipc-cs-clear-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Clear editor code', 'funnelcrafts' ); ?>"><?php esc_html_e( 'Clear', 'funnelcrafts' ); ?></button>
						<button type="button" class="wcipc-ide-btn wcipc-ide-btn--save wcipc-cs-save-btn" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Save code and auto-collapse blocks (Ctrl+S)', 'funnelcrafts' ); ?>">
							<svg width="12.5" height="12.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
							<span><?php esc_html_e( 'Save', 'funnelcrafts' ); ?></span>
						</button>
					<?php endif; ?>
				</div>
			</div>
			<div class="wcipc-ide-findbar" data-findbar-for="<?php echo esc_attr( $id ); ?>" hidden>
				<button type="button" class="wcipc-find-toggle-replace" data-target="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Toggle Replace controls (Ctrl+H)', 'funnelcrafts' ); ?>" aria-expanded="false">
					<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
				</button>
				<div class="wcipc-find-rows">
					<div class="wcipc-find-row wcipc-find-row--search">
						<div class="wcipc-find-input-wrap">
							<input type="text" class="wcipc-find-input" placeholder="<?php esc_attr_e( 'Find in code...', 'funnelcrafts' ); ?>" autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Find in code', 'funnelcrafts' ); ?>" />
							<button type="button" class="wcipc-find-opt wcipc-find-opt-case" title="<?php esc_attr_e( 'Match Case', 'funnelcrafts' ); ?>">Aa</button>
							<button type="button" class="wcipc-find-opt wcipc-find-opt-regex" title="<?php esc_attr_e( 'Use Regular Expression', 'funnelcrafts' ); ?>">.*</button>
						</div>
						<span class="wcipc-find-count">0 matches</span>
						<div class="wcipc-find-nav">
							<button type="button" class="wcipc-ide-btn wcipc-find-prev" title="<?php esc_attr_e( 'Previous match (Shift+Enter)', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Previous match', 'funnelcrafts' ); ?>">&#8593;</button>
							<button type="button" class="wcipc-ide-btn wcipc-find-next" title="<?php esc_attr_e( 'Next match (Enter)', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Next match', 'funnelcrafts' ); ?>">&#8595;</button>
							<button type="button" class="wcipc-ide-btn wcipc-find-close" title="<?php esc_attr_e( 'Close Find (Esc)', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Close Find bar', 'funnelcrafts' ); ?>">&#10005;</button>
						</div>
					</div>
					<?php if ( $can_edit ) : ?>
						<div class="wcipc-find-row wcipc-find-row--replace" hidden>
							<div class="wcipc-find-input-wrap">
								<input type="text" class="wcipc-replace-input" placeholder="<?php esc_attr_e( 'Replace with...', 'funnelcrafts' ); ?>" autocomplete="off" spellcheck="false" aria-label="<?php esc_attr_e( 'Replace with', 'funnelcrafts' ); ?>" />
							</div>
							<div class="wcipc-replace-actions">
								<button type="button" class="wcipc-ide-btn wcipc-replace-one"><?php esc_html_e( 'Replace', 'funnelcrafts' ); ?></button>
								<button type="button" class="wcipc-ide-btn wcipc-ide-btn--tag wcipc-replace-all"><?php esc_html_e( 'Replace All', 'funnelcrafts' ); ?></button>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<div class="wcipc-ide-body">
				<div class="wcipc-ide-main">
					<textarea
						id="<?php echo esc_attr( $id ); ?>"
						name="<?php echo esc_attr( $name ); ?>"
						class="wcipc-code-editor"
						rows="13"
						spellcheck="false"
						placeholder="<?php echo esc_attr( $placeholder ); ?>"
						<?php echo $can_edit ? '' : 'readonly'; ?>
					><?php echo esc_textarea( $value ); ?></textarea>
				</div>
				<div class="wcipc-ide-minimap" data-minimap-for="<?php echo esc_attr( $id ); ?>" title="<?php esc_attr_e( 'Code preview minimap — click or drag to scroll', 'funnelcrafts' ); ?>" aria-hidden="true">
					<canvas class="wcipc-ide-minimap-canvas"></canvas>
					<div class="wcipc-ide-minimap-viewport"></div>
				</div>
			</div>
			<div class="wcipc-ide-statusbar">
				<div class="wcipc-ide-status-left">
					<span class="wcipc-ide-lang-badge"><span class="wcipc-ide-status-dot"></span><?php echo esc_html( $lang_label ); ?></span>
					<span class="wcipc-ide-status-muted"><?php echo esc_html( $status_hook ); ?></span>
					<span class="wcipc-ide-stat-sep">&middot;</span>
					<span class="wcipc-ide-status-muted"><?php esc_html_e( 'Ctrl+Space · Auto-suggest', 'funnelcrafts' ); ?></span>
				</div>
				<div class="wcipc-ide-status-right">
					<span class="wcipc-ide-cursor" data-status-cursor="<?php echo esc_attr( $id ); ?>">Ln 1, Col 1</span>
					<span class="wcipc-ide-stat-sep">&middot;</span>
					<span class="wcipc-ide-lines" data-status-lines="<?php echo esc_attr( $id ); ?>">1 line</span>
					<span class="wcipc-ide-stat-sep">&middot;</span>
					<span class="wcipc-ide-size" data-status-size="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( sprintf( '0.0 KB / %d KB', $max_kb ) ); ?></span>
					<span class="wcipc-ide-stat-sep">&middot;</span>
					<span class="wcipc-ide-status-muted">UTF-8 &middot; Spaces: 2</span>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a collapsible card wrapping an IDE script/CSS editor, collapsed by default.
	 *
	 * @param array $args Card + editor arguments (`title`, `hook_badge`, `description`, `tip`, plus `render_ide_editor_window()` keys).
	 */
	private function render_collapsible_script_card( array $args ) {
		$id          = isset( $args['id'] ) ? (string) $args['id'] : 'wcipc_cs_editor';
		$title       = isset( $args['title'] ) ? (string) $args['title'] : '';
		$hook_badge  = isset( $args['hook_badge'] ) ? (string) $args['hook_badge'] : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$tip         = isset( $args['tip'] ) ? (string) $args['tip'] : '';
		$raw_value   = (string) ( $args['value'] ?? '' );
		$has_code    = ( '' !== trim( $raw_value ) );
		$bytes       = strlen( $raw_value );
		$kb_label    = number_format_i18n( $bytes / 1024, 1 );
		$status_txt  = $has_code
			? sprintf(
				/* translators: %s: formatted code size in kilobytes */
				__( 'Code Added · %s KB', 'funnelcrafts' ),
				$kb_label
			)
			: __( 'Empty', 'funnelcrafts' );
		$body_id     = $id . '_collapse_body';
		?>
		<div class="wcipc-settings-card wcipc-collapsible-card is-collapsed" data-collapsible-field="<?php echo esc_attr( $id ); ?>">
			<div class="wcipc-settings-card-head wcipc-collapsible-head">
				<div>
					<h3>
						<?php echo esc_html( $title ); ?>
						<?php if ( '' !== $hook_badge ) : ?>
							<span class="wcipc-cs-hook-badge"><?php echo esc_html( $hook_badge ); ?></span>
						<?php endif; ?>
					</h3>
					<?php if ( '' !== $description ) : ?>
						<p><?php echo esc_html( $description ); ?></p>
					<?php endif; ?>
				</div>
				<div class="wcipc-collapsible-head-meta">
					<span class="wcipc-collapsible-status<?php echo $has_code ? ' is-has-code' : ''; ?>" data-collapse-status="<?php echo esc_attr( $id ); ?>">
						<?php echo esc_html( $status_txt ); ?>
					</span>
					<button
						type="button"
						class="wcipc-collapsible-toggle"
						aria-expanded="false"
						aria-controls="<?php echo esc_attr( $body_id ); ?>"
					>
						<span class="wcipc-collapsible-toggle-text"><?php esc_html_e( 'Expand', 'funnelcrafts' ); ?></span>
						<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
				</div>
			</div>
			<div id="<?php echo esc_attr( $body_id ); ?>" class="wcipc-settings-card-body wcipc-collapsible-body" style="display:none;">
				<?php $this->render_ide_editor_window( $args ); ?>
				<?php if ( '' !== $tip ) : ?>
					<p class="wcipc-help" style="margin-top:10px;"><?php echo esc_html( $tip ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a single Page Path / URL condition row (used across builders and the global JS template).
	 */
	private function render_url_condition_row( $rows_name, $idx, array $cond, $can_edit = true ) {
		$target    = ( isset( $cond['target'] ) && 'url' === $cond['target'] ) ? 'url' : 'path';
		$operator  = isset( $cond['operator'] ) ? (string) $cond['operator'] : 'contains';
		$value     = isset( $cond['value'] ) ? (string) $cond['value'] : '';
		$operators = class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::get_condition_operators() : array(
			'contains'     => __( 'Contains', 'funnelcrafts' ),
			'not_contains' => __( 'Does Not Contain', 'funnelcrafts' ),
			'equals'       => __( 'Equals (Exact Match)', 'funnelcrafts' ),
			'not_equals'   => __( 'Does Not Equal', 'funnelcrafts' ),
			'starts_with'  => __( 'Starts With', 'funnelcrafts' ),
			'ends_with'    => __( 'Ends With', 'funnelcrafts' ),
			'wildcard'     => __( 'Matches Wildcard (*)', 'funnelcrafts' ),
		);
		$ph = ( 'url' === $target )
			? __( 'e.g. https://yoursite.com/promo/?utm_source=fb', 'funnelcrafts' )
			: __( 'e.g. /checkout/ or /product/item/', 'funnelcrafts' );
		?>
		<div class="wcipc-url-cond-row">
			<select class="wcipc-select wcipc-url-cond-target" name="<?php echo esc_attr( $rows_name . '[' . $idx . '][target]' ); ?>" <?php disabled( ! $can_edit ); ?>>
				<option value="path" <?php selected( $target, 'path' ); ?>><?php esc_html_e( 'Page Path', 'funnelcrafts' ); ?></option>
				<option value="url" <?php selected( $target, 'url' ); ?>><?php esc_html_e( 'Full URL', 'funnelcrafts' ); ?></option>
			</select>
			<select class="wcipc-select wcipc-url-cond-operator" name="<?php echo esc_attr( $rows_name . '[' . $idx . '][operator]' ); ?>" <?php disabled( ! $can_edit ); ?>>
				<?php foreach ( $operators as $op_key => $op_label ) : ?>
					<option value="<?php echo esc_attr( $op_key ); ?>" <?php selected( $operator, $op_key ); ?>><?php echo esc_html( $op_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<input type="text" class="wcipc-input wcipc-url-cond-value" name="<?php echo esc_attr( $rows_name . '[' . $idx . '][value]' ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $ph ); ?>" <?php echo $can_edit ? '' : 'readonly'; ?>>
			<?php if ( $can_edit ) : ?>
				<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-url-cond-remove" title="<?php esc_attr_e( 'Remove condition', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Remove condition', 'funnelcrafts' ); ?>">&times;</button>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render reusable Page Path / URL conditional injection builder.
	 *
	 * @param array $args Builder configuration (`mode_name`, `match_name`, `rows_name`, `mode`, `match`, `conditions`, `show_mode`, `always_open`, `can_edit`).
	 */
	private function render_url_condition_builder( array $args ) {
		static $emitted_global_row_tpl = false;

		$mode_name   = (string) ( $args['mode_name'] ?? '' );
		$match_name  = (string) ( $args['match_name'] ?? 'wcipc_conditions_match' );
		$rows_name   = (string) ( $args['rows_name'] ?? 'wcipc_conditions' );
		$mode        = (string) ( $args['mode'] ?? 'all' );
		$match       = ( 'any' === ( $args['match'] ?? 'all' ) ) ? 'any' : 'all';
		$conditions  = isset( $args['conditions'] ) && is_array( $args['conditions'] ) ? $args['conditions'] : array();
		$show_mode   = ! empty( $args['show_mode'] );
		$always_open = ! empty( $args['always_open'] );
		$can_edit    = array_key_exists( 'can_edit', $args ) ? ! empty( $args['can_edit'] ) : true;
		$title       = (string) ( $args['title'] ?? __( 'Conditional Page Path / URL Targeting', 'funnelcrafts' ) );
		$all_label   = (string) ( $args['all_label'] ?? __( 'All Eligible Pages (No URL/Path Filter)', 'funnelcrafts' ) );
		$inc_label   = (string) ( $args['inc_label'] ?? __( 'Only When Page Path / URL Matches Conditions', 'funnelcrafts' ) );
		$exc_label   = (string) ( $args['exc_label'] ?? __( 'All Pages EXCEPT When Page Path / URL Matches', 'funnelcrafts' ) );
		$is_visible  = $always_open || in_array( $mode, array( 'include', 'exclude', 'url_match', 'url_exclude' ), true );

		if ( empty( $conditions ) && $is_visible ) {
			$conditions = array(
				array(
					'target'   => 'path',
					'operator' => 'contains',
					'value'    => '',
				),
			);
		}
		?>
		<div class="wcipc-url-cond-wrap" data-rows-name="<?php echo esc_attr( $rows_name ); ?>">
			<?php if ( $show_mode && '' !== $mode_name ) : ?>
				<div class="wcipc-field wcipc-field--full" style="margin-top:14px;">
					<label><?php echo esc_html( $title ); ?></label>
					<select class="wcipc-select wcipc-url-cond-mode-select" name="<?php echo esc_attr( $mode_name ); ?>" <?php disabled( ! $can_edit ); ?>>
						<option value="all" <?php selected( $mode, 'all' ); ?>><?php echo esc_html( $all_label ); ?></option>
						<option value="include" <?php selected( $mode, 'include' ); ?>><?php echo esc_html( $inc_label ); ?></option>
						<option value="exclude" <?php selected( $mode, 'exclude' ); ?>><?php echo esc_html( $exc_label ); ?></option>
					</select>
				</div>
			<?php endif; ?>

			<div class="wcipc-url-cond-box" style="<?php echo $is_visible ? '' : 'display:none;'; ?>">
				<div class="wcipc-url-cond-topbar">
					<div class="wcipc-url-cond-match-group">
						<span class="wcipc-url-cond-match-label"><?php esc_html_e( 'Match Logic:', 'funnelcrafts' ); ?></span>
						<select class="wcipc-select wcipc-url-cond-match" name="<?php echo esc_attr( $match_name ); ?>" <?php disabled( ! $can_edit ); ?>>
							<option value="all" <?php selected( $match, 'all' ); ?>><?php esc_html_e( 'ALL conditions match (AND)', 'funnelcrafts' ); ?></option>
							<option value="any" <?php selected( $match, 'any' ); ?>><?php esc_html_e( 'ANY condition matches (OR)', 'funnelcrafts' ); ?></option>
						</select>
					</div>
					<?php if ( $can_edit ) : ?>
						<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-url-cond-add">
							<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
							<span><?php esc_html_e( 'Add Condition', 'funnelcrafts' ); ?></span>
						</button>
					<?php endif; ?>
				</div>

				<div class="wcipc-url-cond-rows" data-next-idx="<?php echo esc_attr( count( $conditions ) ); ?>">
					<?php foreach ( $conditions as $c_idx => $cond_row ) : ?>
						<?php $this->render_url_condition_row( $rows_name, $c_idx, is_array( $cond_row ) ? $cond_row : array(), $can_edit ); ?>
					<?php endforeach; ?>
				</div>

				<p class="wcipc-help" style="margin:6px 0 0;">
					<?php esc_html_e( 'Examples: Page Path Equals /ramadan-offer/ · Page Path Contains /product-category/ · Full URL Contains utm_source=fb · Wildcard /product/*', 'funnelcrafts' ); ?>
				</p>
			</div>
		</div>
		<?php
		if ( ! $emitted_global_row_tpl && $can_edit ) :
			$emitted_global_row_tpl = true;
			?>
			<template id="wcipc-url-cond-row-global-tpl">
				<?php $this->render_url_condition_row( '__ROWS_NAME__', '__COND_IDX__', array(), true ); ?>
			</template>
			<?php
		endif;
	}

	/**
	 * Render a collapsible Conditional Page Path / URL Script Rule card for any Checkout Form injector.
	 *
	 * @param string|int $rule_idx    Numeric index or `'__RULE_IDX__'` template token.
	 * @param array      $rule        Saved rule payload.
	 * @param array      $opts        Context options (`rules_name`, `id_prefix`, `can_edit`, labels, placeholders).
	 * @param bool       $is_template Whether rendering inside `<template>`.
	 */
	private function render_checkout_conditional_rule_card( $rule_idx, array $rule, array $opts, $is_template = false ) {
		$rules_name  = (string) ( $opts['rules_name'] ?? 'wcipc_cond_rules' );
		$id_prefix   = sanitize_html_class( (string) ( $opts['id_prefix'] ?? 'wcipc_cond_rule' ) );
		$can_edit    = array_key_exists( 'can_edit', $opts ) ? ! empty( $opts['can_edit'] ) : true;
		$max_kb      = max( 1, intval( $opts['max_kb'] ?? 200 ) );
		$lang_label  = (string) ( $opts['lang_label'] ?? 'HTML / Shortcode / CSS / JS' );
		$rule_uid    = $is_template ? '__RULE_UID__' : sanitize_html_class( (string) ( $rule['id'] ?? ( 'rule_' . ( intval( $rule_idx ) + 1 ) ) ) . '_' . intval( $rule_idx ) );
		$rule_id     = $is_template ? 'rule___RULE_UID__' : (string) ( $rule['id'] ?? ( 'rule_' . ( intval( $rule_idx ) + 1 ) ) );
		$prefix      = $rules_name . '[' . $rule_idx . ']';
		$label       = isset( $rule['label'] ) ? (string) $rule['label'] : '';
		$enabled     = array_key_exists( 'enabled', $rule ) ? ! empty( $rule['enabled'] ) : true;
		$match       = ( isset( $rule['match'] ) && 'any' === $rule['match'] ) ? 'any' : 'all';
		$conditions  = isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ? $rule['conditions'] : array();
		$before_code = (string) ( $rule['before_code'] ?? $rule['header_code'] ?? '' );
		$after_code  = (string) ( $rule['after_code'] ?? $rule['footer_code'] ?? '' );

		$cond_count = 0;
		$first_cond = null;
		foreach ( $conditions as $c ) {
			if ( is_array( $c ) && '' !== trim( (string) ( $c['value'] ?? '' ) ) ) {
				$cond_count++;
				if ( null === $first_cond ) {
					$first_cond = $c;
				}
			}
		}

		$op_labels = class_exists( 'WCIPC_Custom_Scripts' ) ? WCIPC_Custom_Scripts::get_condition_operators() : array();
		$is_ph     = false;
		if ( '' !== trim( $label ) ) {
			$display_title = $label;
		} elseif ( null !== $first_cond ) {
			$t_lbl         = ( 'url' === ( $first_cond['target'] ?? 'path' ) ) ? __( 'Full URL', 'funnelcrafts' ) : __( 'Page Path', 'funnelcrafts' );
			$o_lbl         = $op_labels[ $first_cond['operator'] ?? 'contains' ] ?? __( 'Contains', 'funnelcrafts' );
			$display_title = $t_lbl . ' ' . strtolower( $o_lbl ) . ' "' . $first_cond['value'] . '"';
			if ( $cond_count > 1 ) {
				$display_title .= ' (+' . ( $cond_count - 1 ) . ')';
			}
		} else {
			$display_title = __( 'New Conditional Rule — Add Page Path / URL Condition', 'funnelcrafts' );
			$is_ph         = true;
		}

		$has_before = ( '' !== trim( $before_code ) );
		$has_after  = ( '' !== trim( $after_code ) );
		$code_parts = array();
		if ( $has_before ) {
			$code_parts[] = __( 'Before Checkout', 'funnelcrafts' );
		}
		if ( $has_after ) {
			$code_parts[] = __( 'After Checkout', 'funnelcrafts' );
		}
		$cond_label = sprintf(
			/* translators: %d: number of URL/path conditions */
			_n( '%d condition', '%d conditions', $cond_count, 'funnelcrafts' ),
			$cond_count
		);
		$status_txt = $cond_label . ' · ' . ( ! empty( $code_parts ) ? implode( ' + ', $code_parts ) : __( 'Empty', 'funnelcrafts' ) );
		$body_id    = $id_prefix . '_body_' . $rule_uid;

		$before_heading     = (string) ( $opts['before_heading'] ?? __( '2. Before Checkout Form — Scripts & Custom CSS', 'funnelcrafts' ) );
		$before_hook_pill   = (string) ( $opts['before_hook_pill'] ?? __( 'Before Form', 'funnelcrafts' ) );
		$before_status_hook = (string) ( $opts['before_status_hook'] ?? 'before_checkout (conditional)' );
		$before_snippets    = isset( $opts['before_snippets'] ) && is_array( $opts['before_snippets'] ) ? $opts['before_snippets'] : array( 'style', 'script', 'section' );
		$before_placeholder = (string) ( $opts['before_placeholder'] ?? "<!-- Runs before the checkout form only when this rule's Page Path / URL conditions match -->" );

		$after_heading     = (string) ( $opts['after_heading'] ?? __( '3. After Checkout Form — Scripts & Custom CSS', 'funnelcrafts' ) );
		$after_hook_pill   = (string) ( $opts['after_hook_pill'] ?? __( 'After Form', 'funnelcrafts' ) );
		$after_status_hook = (string) ( $opts['after_status_hook'] ?? 'after_checkout (conditional)' );
		$after_snippets    = isset( $opts['after_snippets'] ) && is_array( $opts['after_snippets'] ) ? $opts['after_snippets'] : array( 'script', 'style', 'section', 'noscript' );
		$after_placeholder = (string) ( $opts['after_placeholder'] ?? "<!-- Runs after the checkout form only when this rule's Page Path / URL conditions match -->" );
		?>
		<div class="wcipc-cs-rule-card wcipc-collapsible-card<?php echo $is_template ? '' : ' is-collapsed'; ?>" data-rule-idx="<?php echo esc_attr( $rule_idx ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $prefix . '[id]' ); ?>" value="<?php echo esc_attr( $rule_id ); ?>">
			<div class="wcipc-cs-rule-head wcipc-collapsible-head">
				<div class="wcipc-cs-rule-title-wrap">
					<?php if ( $can_edit ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $prefix . '[enabled]' ); ?>" value="0">
					<?php endif; ?>
					<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Conditional Rule', 'funnelcrafts' ); ?>">
						<input type="checkbox" class="wcipc-cs-rule-enabled" name="<?php echo esc_attr( $prefix . '[enabled]' ); ?>" value="1" <?php checked( $enabled ); ?> <?php disabled( ! $can_edit ); ?>>
						<span class="wcipc-switch-slider"></span>
					</label>
					<span class="wcipc-cs-rule-display-title<?php echo $is_ph ? ' is-placeholder' : ''; ?>">
						<?php echo esc_html( $display_title ); ?>
					</span>
				</div>
				<div class="wcipc-collapsible-head-meta">
					<span class="wcipc-collapsible-status wcipc-cs-rule-status<?php echo ( $has_before || $has_after ) ? ' is-has-code' : ''; ?>">
						<?php echo esc_html( $status_txt ); ?>
					</span>
					<button type="button" class="wcipc-collapsible-toggle" aria-expanded="<?php echo $is_template ? 'true' : 'false'; ?>" aria-controls="<?php echo esc_attr( $body_id ); ?>">
						<span class="wcipc-collapsible-toggle-text"><?php echo $is_template ? esc_html__( 'Collapse', 'funnelcrafts' ) : esc_html__( 'Expand', 'funnelcrafts' ); ?></span>
						<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
				</div>
			</div>

			<div id="<?php echo esc_attr( $body_id ); ?>" class="wcipc-cs-rule-body wcipc-collapsible-body" style="<?php echo $is_template ? '' : 'display:none;'; ?>">
				<div class="wcipc-cs-rule-top-row">
					<div class="wcipc-field" style="flex:1;min-width:220px;">
						<label><?php esc_html_e( 'Rule Name (Optional)', 'funnelcrafts' ); ?></label>
						<input type="text" class="wcipc-input wcipc-cs-rule-label" name="<?php echo esc_attr( $prefix . '[label]' ); ?>" value="<?php echo esc_attr( $label ); ?>" placeholder="<?php esc_attr_e( 'e.g. Facebook UTM / Specific Product Page Rule', 'funnelcrafts' ); ?>" <?php echo $can_edit ? '' : 'readonly'; ?>>
					</div>
					<?php if ( $can_edit ) : ?>
						<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-cs-remove-rule" style="align-self:flex-end;">
							<?php esc_html_e( 'Remove Rule', 'funnelcrafts' ); ?>
						</button>
					<?php endif; ?>
				</div>

				<div class="wcipc-cs-rule-section">
					<h4 class="wcipc-cat-subhead"><?php esc_html_e( '1. Page Path / URL Conditions', 'funnelcrafts' ); ?></h4>
					<?php
					$this->render_url_condition_builder(
						array(
							'show_mode'   => false,
							'always_open' => true,
							'match_name'  => $prefix . '[match]',
							'rows_name'   => $prefix . '[conditions]',
							'match'       => $match,
							'conditions'  => $conditions,
							'can_edit'    => $can_edit,
						)
					);
					?>
				</div>

				<div class="wcipc-cs-rule-section">
					<h4 class="wcipc-cat-subhead"><?php echo esc_html( $before_heading ); ?></h4>
					<?php
					$this->render_ide_editor_window(
						array(
							'id'          => $id_prefix . '_before_' . $rule_uid,
							'name'        => $prefix . '[before_code]',
							'value'       => $before_code,
							'filename'    => 'rule-before-checkout.html',
							'hook_pill'   => $before_hook_pill,
							'status_hook' => $before_status_hook,
							'lang_label'  => $lang_label,
							'max_kb'      => $max_kb,
							'snippets'    => $before_snippets,
							'placeholder' => $before_placeholder,
							'can_edit'    => $can_edit,
						)
					);
					?>
				</div>

				<div class="wcipc-cs-rule-section">
					<h4 class="wcipc-cat-subhead"><?php echo esc_html( $after_heading ); ?></h4>
					<?php
					$this->render_ide_editor_window(
						array(
							'id'          => $id_prefix . '_after_' . $rule_uid,
							'name'        => $prefix . '[after_code]',
							'value'       => $after_code,
							'filename'    => 'rule-after-checkout.html',
							'hook_pill'   => $after_hook_pill,
							'status_hook' => $after_status_hook,
							'lang_label'  => $lang_label,
							'max_kb'      => $max_kb,
							'snippets'    => $after_snippets,
							'placeholder' => $after_placeholder,
							'can_edit'    => $can_edit,
						)
					);
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a full Conditional Page Path / URL Script Rules card (container + button + saved rules + template).
	 *
	 * @param array $args Section options (`card_id`, `title`, `description`, `rules`, `can_edit`, `rules_name`, `id_prefix`, `empty_text`, etc.).
	 */
	private function render_checkout_conditional_rules_section( array $args ) {
		$rules      = isset( $args['rules'] ) && is_array( $args['rules'] ) ? $args['rules'] : array();
		$can_edit   = array_key_exists( 'can_edit', $args ) ? ! empty( $args['can_edit'] ) : true;
		$card_id    = sanitize_html_class( (string) ( $args['card_id'] ?? 'wcipc_cond_rules_card' ) );
		$title      = (string) ( $args['title'] ?? __( 'Conditional Page Path / URL Script Rules', 'funnelcrafts' ) );
		$desc       = (string) ( $args['description'] ?? __( 'Create targeted rules to inject custom Before & After Checkout scripts/CSS only when the page path or full URL matches conditions like Contains, Equals, Starts With, Ends With, or Wildcard (*).', 'funnelcrafts' ) );
		$empty_text = (string) ( $args['empty_text'] ?? __( 'No conditional Page Path / URL script rules added yet. Click "+ Add Conditional Script Rule" above to target specific URLs or page paths.', 'funnelcrafts' ) );
		$btn_label  = (string) ( $args['btn_label'] ?? __( 'Add Conditional Script Rule', 'funnelcrafts' ) );
		?>
		<div class="wcipc-settings-card wcipc-cond-rules-card" id="<?php echo esc_attr( $card_id ); ?>">
			<div class="wcipc-settings-card-head">
				<div>
					<h3><?php echo esc_html( $title ); ?></h3>
					<p><?php echo esc_html( $desc ); ?></p>
				</div>
				<?php if ( $can_edit ) : ?>
					<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm wcipc-cond-add-rule-btn">
						<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
						<span><?php echo esc_html( $btn_label ); ?></span>
					</button>
				<?php endif; ?>
			</div>
			<div class="wcipc-settings-card-body">
				<div class="wcipc-cs-rules-container wcipc-cond-rules-container" data-next-rule-idx="<?php echo esc_attr( count( $rules ) ); ?>">
					<?php if ( empty( $rules ) ) : ?>
						<div class="wcipc-sp-rules-empty wcipc-cs-rules-empty">
							<p><?php echo esc_html( $empty_text ); ?></p>
						</div>
					<?php else : ?>
						<?php foreach ( $rules as $cr_idx => $c_rule ) : ?>
							<?php $this->render_checkout_conditional_rule_card( $cr_idx, is_array( $c_rule ) ? $c_rule : array(), $args, false ); ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>

				<?php if ( $can_edit ) : ?>
					<template class="wcipc-cond-rule-template">
						<?php
						$this->render_checkout_conditional_rule_card(
							'__RULE_IDX__',
							array(
								'enabled'    => true,
								'match'      => 'all',
								'conditions' => array(
									array(
										'target'   => 'path',
										'operator' => 'contains',
										'value'    => '',
									),
								),
							),
							$args,
							true
						);
						?>
					</template>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Reusable modular settings cards for Billing & Custom Fields, Titles & Labels, and Place Order Button.
	 */
	private function render_checkout_customizer_panels( array $cf_settings, $active_subtab ) {
		$billing_fields = $cf_settings['billing_fields'];
		$custom_fields  = $cf_settings['custom_fields'];

		uasort(
			$billing_fields,
			function ( $a, $b ) {
				return intval( $a['priority'] ?? 50 ) <=> intval( $b['priority'] ?? 50 );
			}
		);

		usort(
			$custom_fields,
			function ( $a, $b ) {
				return intval( $a['priority'] ?? 120 ) <=> intval( $b['priority'] ?? 120 );
			}
		);
		?>
		<!-- SUB-TAB: BILLING & CUSTOM FIELDS -->
		<div class="wcipc-sub-panel" data-subpanel="billing_fields" style="<?php echo 'billing_fields' === $active_subtab ? '' : 'display:none;'; ?>">
			<div class="wcipc-stack">
				<!-- Card 1: Checkout Layout Toggles -->
				<div class="wcipc-settings-card">
					<div class="wcipc-settings-card-head">
						<div>
							<h3><?php esc_html_e( 'Checkout Experience & Conversion Controls', 'funnelcrafts' ); ?></h3>
							<p><?php esc_html_e( 'Remove friction fields so mobile shoppers complete orders faster.', 'funnelcrafts' ); ?></p>
						</div>
					</div>
					<div class="wcipc-settings-card-body">
						<div class="wcipc-toggles-grid">
							<label class="wcipc-toggle-tile">
								<span>
									<span class="wcipc-toggle-title"><?php esc_html_e( 'Custom Checkout Form & Styling', 'funnelcrafts' ); ?></span>
									<span class="wcipc-toggle-sub"><?php esc_html_e( 'Enable tailored fields, titles, and button styling', 'funnelcrafts' ); ?></span>
								</span>
								<span class="wcipc-switch">
									<input type="checkbox" name="wcipc_checkout_customizer_enabled" value="1" <?php checked( ! empty( $cf_settings['enabled'] ) ); ?>>
									<span class="wcipc-switch-slider"></span>
								</span>
							</label>

							<label class="wcipc-toggle-tile">
								<span>
									<span class="wcipc-toggle-title"><?php esc_html_e( 'No Shipping Address Section', 'funnelcrafts' ); ?></span>
									<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide separate shipping address fields cleanly', 'funnelcrafts' ); ?></span>
								</span>
								<span class="wcipc-switch">
									<input type="checkbox" name="wcipc_hide_shipping_info" value="1" <?php checked( ! empty( $cf_settings['hide_shipping_info'] ) ); ?>>
									<span class="wcipc-switch-slider"></span>
								</span>
							</label>

							<label class="wcipc-toggle-tile">
								<span>
									<span class="wcipc-toggle-title"><?php esc_html_e( 'Hide Additional Information', 'funnelcrafts' ); ?></span>
									<span class="wcipc-toggle-sub"><?php esc_html_e( 'Remove Order Notes box from checkout', 'funnelcrafts' ); ?></span>
								</span>
								<span class="wcipc-switch">
									<input type="checkbox" name="wcipc_hide_additional_info" value="1" <?php checked( ! empty( $cf_settings['hide_additional_info'] ) ); ?>>
									<span class="wcipc-switch-slider"></span>
								</span>
							</label>

							<label class="wcipc-toggle-tile">
								<span>
									<span class="wcipc-toggle-title"><?php esc_html_e( 'Simplify Order Review Box', 'funnelcrafts' ); ?></span>
									<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide "Your order", Subtotal row, COD box & privacy text', 'funnelcrafts' ); ?></span>
								</span>
								<span class="wcipc-switch">
									<input type="checkbox" name="wcipc_simplify_order_review" value="1" <?php checked( ! empty( $cf_settings['simplify_order_review'] ) ); ?>>
									<span class="wcipc-switch-slider"></span>
								</span>
							</label>
						</div>

						<?php $cf_form_cols = ( isset( $cf_settings['form_columns'] ) && '2' === strval( $cf_settings['form_columns'] ) ) ? '2' : '1'; ?>
						<div class="wcipc-field" style="margin-top:16px;">
							<label><?php esc_html_e( 'Desktop Form Column View (Mobile is always 1 column)', 'funnelcrafts' ); ?></label>
							<div class="wcipc-layout-picker wcipc-cols-picker">
								<label class="wcipc-layout-opt<?php echo '1' === $cf_form_cols ? ' is-active' : ''; ?>">
									<input type="radio" name="wcipc_form_columns" value="1" <?php checked( $cf_form_cols, '1' ); ?>>
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><line x1="8" y1="10" x2="16" y2="10"/><line x1="8" y1="14" x2="16" y2="14"/></svg>
									<span><?php esc_html_e( '1 Column (Stacked)', 'funnelcrafts' ); ?></span>
								</label>
								<label class="wcipc-layout-opt<?php echo '2' === $cf_form_cols ? ' is-active' : ''; ?>">
									<input type="radio" name="wcipc_form_columns" value="2" <?php checked( $cf_form_cols, '2' ); ?>>
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="8" height="16" rx="1.5"/><rect x="13" y="4" width="8" height="16" rx="1.5"/></svg>
									<span><?php esc_html_e( '2 Columns (Upsells in Left Column)', 'funnelcrafts' ); ?></span>
								</label>
							</div>
							<p class="wcipc-help"><?php esc_html_e( 'In 2 Columns desktop view, Billing Details + any Upsell products render in the Left Column and Order Summary + Button render in the Right Column. Mobile screens always stack into 1 column.', 'funnelcrafts' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Card 2: Drag-and-Drop Billing Fields -->
				<div class="wcipc-settings-card">
					<div class="wcipc-settings-card-head">
						<div>
							<h3><?php esc_html_e( 'Billing Information Fields', 'funnelcrafts' ); ?></h3>
							<p><?php esc_html_e( 'Drag rows up or down to arrange order. Toggle visibility, required state, width, labels, and placeholders.', 'funnelcrafts' ); ?></p>
						</div>
					</div>
					<div class="wcipc-settings-card-body">
						<div class="wcipc-inner-table-box" style="margin-bottom:0;">
							<table class="wcipc-table wcipc-table-sm" id="wcipc-billing-fields-table">
								<thead>
									<tr>
										<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
										<th style="width:66px;text-align:center;"><?php esc_html_e( 'Keep', 'funnelcrafts' ); ?></th>
										<th style="width:165px;"><?php esc_html_e( 'Field', 'funnelcrafts' ); ?></th>
										<th><?php esc_html_e( 'Custom Label', 'funnelcrafts' ); ?></th>
										<th><?php esc_html_e( 'Placeholder', 'funnelcrafts' ); ?></th>
										<th style="width:76px;text-align:center;"><?php esc_html_e( 'Required', 'funnelcrafts' ); ?></th>
										<th style="width:120px;"><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></th>
										<th style="width:76px;"><?php esc_html_e( 'Order', 'funnelcrafts' ); ?></th>
									</tr>
								</thead>
								<tbody class="wcipc-sortable-tbody" data-sort-type="billing">
									<?php foreach ( $billing_fields as $field_key => $cfg ) : ?>
										<tr class="wcipc-billing-row">
											<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
											<td style="text-align:center;">
												<label class="wcipc-switch">
													<input type="checkbox" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][enabled]" value="1" <?php checked( ! empty( $cfg['enabled'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</label>
											</td>
											<td>
												<strong style="font-size:13px;color:var(--fk-text);"><?php echo esc_html( $cfg['title'] ); ?></strong><br>
												<code style="font-size:10.5px;color:#6b7280;background:#f3f4f6;padding:1px 5px;border-radius:4px;"><?php echo esc_html( $field_key ); ?></code>
											</td>
											<td>
												<input type="text" class="wcipc-input" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][label]" value="<?php echo esc_attr( $cfg['label'] ); ?>">
											</td>
											<td>
												<input type="text" class="wcipc-input" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][placeholder]" value="<?php echo esc_attr( $cfg['placeholder'] ); ?>">
											</td>
											<td style="text-align:center;">
												<label class="wcipc-switch">
													<input type="checkbox" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][required]" value="1" <?php checked( ! empty( $cfg['required'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</label>
											</td>
											<td>
												<select class="wcipc-select" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][width]">
													<option value="full" <?php selected( $cfg['width'], 'full' ); ?>><?php esc_html_e( 'Full Width', 'funnelcrafts' ); ?></option>
													<option value="half" <?php selected( $cfg['width'], 'half' ); ?>><?php esc_html_e( 'Half Width', 'funnelcrafts' ); ?></option>
												</select>
											</td>
											<td>
												<input type="number" class="wcipc-input wcipc-priority-input" name="wcipc_billing[<?php echo esc_attr( $field_key ); ?>][priority]" value="<?php echo esc_attr( intval( $cfg['priority'] ) ); ?>">
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
						<p class="wcipc-help" style="margin-top:10px;">
							<?php esc_html_e( 'CRM Sync: Size, Color, and Color Note fields automatically save to the WooCommerce order meta keys used by Dizara Order Sync API / SafeCommerce CRM alongside the WooCommerce Order Dashboard.', 'funnelcrafts' ); ?>
						</p>
					</div>
				</div>

				<!-- Card 3: Drag-and-Drop Custom Checkout Fields (with Default Value) -->
				<div class="wcipc-settings-card">
					<div class="wcipc-settings-card-head">
						<div>
							<h3><?php esc_html_e( 'Custom Checkout Fields', 'funnelcrafts' ); ?></h3>
							<p>
								<?php esc_html_e( 'Drag rows to reorder. Add Select, Radio (with Icons), Standard Radio, Text, or Textarea fields with optional Default Values. Icon syntax:', 'funnelcrafts' ); ?>
								<code>🚚 | Inside Dhaka</code>
							</p>
						</div>
						<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
							<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" id="wcipc-cf-quick-size">
								+ <?php esc_html_e( 'Add Size Field', 'funnelcrafts' ); ?>
							</button>
							<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" id="wcipc-cf-quick-color">
								+ <?php esc_html_e( 'Add Color Field', 'funnelcrafts' ); ?>
							</button>
							<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" id="wcipc-cf-quick-color-note">
								+ <?php esc_html_e( 'Add Color Note', 'funnelcrafts' ); ?>
							</button>
							<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm" id="wcipc-add-cf-row">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
								<span><?php esc_html_e( 'Add Custom Field', 'funnelcrafts' ); ?></span>
							</button>
						</div>
					</div>
					<div class="wcipc-settings-card-body">
						<div class="wcipc-inner-table-box" style="margin-bottom:0;">
							<table class="wcipc-table wcipc-table-sm" id="wcipc-custom-fields-table">
								<thead>
									<tr>
										<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
										<th style="width:170px;"><?php esc_html_e( 'Label', 'funnelcrafts' ); ?></th>
										<th style="width:165px;"><?php esc_html_e( 'Field Type', 'funnelcrafts' ); ?></th>
										<th><?php esc_html_e( 'Options / Default Value / CRM Key', 'funnelcrafts' ); ?></th>
										<th style="width:76px;text-align:center;"><?php esc_html_e( 'Required', 'funnelcrafts' ); ?></th>
										<th style="width:118px;"><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></th>
										<th style="width:74px;"><?php esc_html_e( 'Order', 'funnelcrafts' ); ?></th>
										<th style="width:84px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
									</tr>
								</thead>
								<tbody class="wcipc-sortable-tbody" data-sort-type="custom_fields">
									<?php foreach ( $custom_fields as $cf_idx => $cf ) : ?>
										<tr class="wcipc-cf-row">
											<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
											<td>
												<input type="hidden" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][key]" value="<?php echo esc_attr( $cf['key'] ); ?>">
												<input type="text" class="wcipc-input" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][label]" value="<?php echo esc_attr( $cf['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Select Size', 'funnelcrafts' ); ?>">
											</td>
											<td>
												<select class="wcipc-select" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][type]">
													<option value="wcipc_radio_icon" <?php selected( $cf['type'], 'wcipc_radio_icon' ); ?>><?php esc_html_e( 'Radio (with Icons)', 'funnelcrafts' ); ?></option>
													<option value="select" <?php selected( $cf['type'], 'select' ); ?>><?php esc_html_e( 'Select Dropdown', 'funnelcrafts' ); ?></option>
													<option value="radio" <?php selected( $cf['type'], 'radio' ); ?>><?php esc_html_e( 'Standard Radio', 'funnelcrafts' ); ?></option>
													<option value="text" <?php selected( $cf['type'], 'text' ); ?>><?php esc_html_e( 'Text Input', 'funnelcrafts' ); ?></option>
													<option value="textarea" <?php selected( $cf['type'], 'textarea' ); ?>><?php esc_html_e( 'Textarea', 'funnelcrafts' ); ?></option>
												</select>
											</td>
											<td>
												<textarea rows="2" class="wcipc-textarea" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][options]" placeholder="<?php esc_attr_e( "🚚 | Inside Dhaka\n✈️ | Outside Dhaka", 'funnelcrafts' ); ?>"><?php echo esc_textarea( $cf['options'] ); ?></textarea>
												<input type="text" class="wcipc-input" style="margin-top:6px;" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][default]" value="<?php echo esc_attr( $cf['default'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Default Value (optional, e.g. 36)', 'funnelcrafts' ); ?>">
												<?php $this->render_crm_key_select( 'wcipc_custom_fields[' . esc_attr( $cf_idx ) . '][crm_key]', $cf['crm_key'] ?? 'auto' ); ?>
											</td>
											<td style="text-align:center;">
												<label class="wcipc-switch">
													<input type="checkbox" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][required]" value="1" <?php checked( ! empty( $cf['required'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</label>
											</td>
											<td>
												<select class="wcipc-select" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][width]">
													<option value="full" <?php selected( $cf['width'], 'full' ); ?>><?php esc_html_e( 'Full Width', 'funnelcrafts' ); ?></option>
													<option value="half" <?php selected( $cf['width'], 'half' ); ?>><?php esc_html_e( 'Half Width', 'funnelcrafts' ); ?></option>
												</select>
											</td>
											<td>
												<input type="number" class="wcipc-input wcipc-cf-priority-input" style="width:68px;" name="wcipc_custom_fields[<?php echo esc_attr( $cf_idx ); ?>][priority]" value="<?php echo esc_attr( intval( $cf['priority'] ) ); ?>">
											</td>
											<td>
												<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-cf-row"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
						<p class="wcipc-help" style="margin-top:10px;">
							<?php esc_html_e( 'CRM Sync: Size, Color, and Color Note fields automatically save to the WooCommerce order meta keys used by Dizara Order Sync API / SafeCommerce CRM alongside the WooCommerce Order Dashboard.', 'funnelcrafts' ); ?>
						</p>
					</div>
				</div>
			</div>
		</div>

		<!-- SUB-TAB: EDITABLE TITLES & LABELS -->
		<div class="wcipc-sub-panel" data-subpanel="titles_labels" style="<?php echo 'titles_labels' === $active_subtab ? '' : 'display:none;'; ?>">
			<div class="wcipc-stack">
				<div class="wcipc-settings-card">
					<div class="wcipc-settings-card-head">
						<div>
							<h3><?php esc_html_e( 'Checkout Headings & Payment Copy', 'funnelcrafts' ); ?></h3>
							<p><?php esc_html_e( 'Localize section headings and Cash on Delivery text in English, Bengali, or any language. Leave blank for WooCommerce defaults.', 'funnelcrafts' ); ?></p>
						</div>
					</div>
					<div class="wcipc-settings-card-body">
						<div class="wcipc-form-grid">
							<div class="wcipc-field">
								<label for="wcipc_title_billing"><?php esc_html_e( 'Billing Details Title', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_title_billing" name="wcipc_title_billing" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['title_billing'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Billing details (e.g. আপনার তথ্য দিন)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_title_your_order"><?php esc_html_e( '"Your order" Title', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_title_your_order" name="wcipc_title_your_order" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['title_your_order'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Your order (e.g. আপনার অর্ডার)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_cod_title"><?php esc_html_e( 'Cash on Delivery Title', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_cod_title" name="wcipc_cod_title" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['cod_title'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Cash on delivery (e.g. ক্যাশ অন ডেলিভারি)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_title_additional_info"><?php esc_html_e( 'Additional Information Title', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_title_additional_info" name="wcipc_title_additional_info" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['title_additional_info'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Additional information', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field wcipc-field--full">
								<label for="wcipc_cod_description"><?php esc_html_e( 'Cash on Delivery Description', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_cod_description" name="wcipc_cod_description" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['cod_description'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Pay with cash upon delivery.', 'funnelcrafts' ); ?>">
							</div>
						</div>
					</div>
				</div>

				<div class="wcipc-settings-card">
					<div class="wcipc-settings-card-head">
						<div>
							<h3><?php esc_html_e( 'Order Summary Table Labels', 'funnelcrafts' ); ?></h3>
							<p><?php esc_html_e( 'Applies to both the checkout Order Summary and this offer’s Thank You page.', 'funnelcrafts' ); ?></p>
						</div>
					</div>
					<div class="wcipc-settings-card-body">
						<div class="wcipc-form-grid">
							<div class="wcipc-field">
								<label for="wcipc_label_product"><?php esc_html_e( '"Product" Column Label', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_label_product" name="wcipc_label_product" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['label_product'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Product (e.g. প্রোডাক্ট)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_label_subtotal"><?php esc_html_e( '"Subtotal" Label', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_label_subtotal" name="wcipc_label_subtotal" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['label_subtotal'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Subtotal (e.g. মূল্য)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_label_shipping"><?php esc_html_e( '"Shipping / Shipment" Label', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_label_shipping" name="wcipc_label_shipping" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['label_shipping'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Shipping / Shipment (e.g. ডেলিভারি চার্জ)', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_label_total"><?php esc_html_e( '"Total" Label', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_label_total" name="wcipc_label_total" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['label_total'] ); ?>" placeholder="<?php esc_attr_e( 'Default: Total (e.g. সর্বমোট)', 'funnelcrafts' ); ?>">
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>

		<!-- SUB-TAB: PLACE ORDER BUTTON & COD NOTE -->
		<div class="wcipc-sub-panel" data-subpanel="button_style" style="<?php echo 'button_style' === $active_subtab ? '' : 'display:none;'; ?>">
			<div class="wcipc-settings-card">
				<div class="wcipc-settings-card-head">
					<div>
						<h3><?php esc_html_e( 'Place Order Button & Cash on Delivery Notice', 'funnelcrafts' ); ?></h3>
						<p><?php esc_html_e( 'Customize your primary conversion CTA and optional COD reassurance banner with real-time preview.', 'funnelcrafts' ); ?></p>
					</div>
				</div>
				<div class="wcipc-settings-card-body">
					<div class="wcipc-btn-split">
						<div class="wcipc-form-grid">
							<div class="wcipc-field wcipc-field--full">
								<label class="wcipc-toggle-tile" style="margin-bottom:4px;">
									<span>
										<span class="wcipc-toggle-title"><?php esc_html_e( 'Cash on Delivery Note Above Button', 'funnelcrafts' ); ?></span>
										<span class="wcipc-toggle-sub"><?php esc_html_e( 'Show optional customizable COD text right above Place Order', 'funnelcrafts' ); ?></span>
									</span>
									<span class="wcipc-switch">
										<input type="checkbox" id="wcipc_show_cod_before_submit" name="wcipc_show_cod_before_submit" value="1" <?php checked( ! empty( $cf_settings['show_cod_before_submit'] ) ); ?>>
										<span class="wcipc-switch-slider"></span>
									</span>
								</label>
								<input type="text" id="wcipc_cod_before_submit_text" name="wcipc_cod_before_submit_text" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['cod_before_submit_text'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. ক্যাশ অন ডেলিভারি — পণ্য হাতে পেয়ে টাকা পরিশোধ করুন।', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field wcipc-field--full">
								<label for="wcipc_btn_text"><?php esc_html_e( 'Button Label Text', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_btn_text" name="wcipc_btn_text" class="wcipc-input" value="<?php echo esc_attr( $cf_settings['button_text'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. অর্ডার কনফার্ম করুন / Confirm Order', 'funnelcrafts' ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_btn_size"><?php esc_html_e( 'Button Size', 'funnelcrafts' ); ?></label>
								<select id="wcipc_btn_size" name="wcipc_btn_size" class="wcipc-select">
									<option value="small" <?php selected( $cf_settings['button_size'], 'small' ); ?>><?php esc_html_e( 'Small (14px)', 'funnelcrafts' ); ?></option>
									<option value="medium" <?php selected( $cf_settings['button_size'], 'medium' ); ?>><?php esc_html_e( 'Medium (16px)', 'funnelcrafts' ); ?></option>
									<option value="large" <?php selected( $cf_settings['button_size'], 'large' ); ?>><?php esc_html_e( 'Large (18px)', 'funnelcrafts' ); ?></option>
									<option value="xlarge" <?php selected( $cf_settings['button_size'], 'xlarge' ); ?>><?php esc_html_e( 'Extra Large (20px)', 'funnelcrafts' ); ?></option>
								</select>
							</div>

							<div class="wcipc-field">
								<label for="wcipc_btn_radius"><?php esc_html_e( 'Border Radius (px)', 'funnelcrafts' ); ?></label>
								<input type="number" id="wcipc_btn_radius" name="wcipc_btn_radius" class="wcipc-input" min="0" max="50" value="<?php echo esc_attr( intval( $cf_settings['button_border_radius'] ) ); ?>">
							</div>

							<div class="wcipc-field wcipc-field--full">
								<label class="wcipc-toggle-tile">
									<span>
										<span class="wcipc-toggle-title"><?php esc_html_e( 'Full Width Button (100%)', 'funnelcrafts' ); ?></span>
										<span class="wcipc-toggle-sub"><?php esc_html_e( 'Best for mobile checkout conversions', 'funnelcrafts' ); ?></span>
									</span>
									<span class="wcipc-switch">
										<input type="checkbox" id="wcipc_btn_full_width" name="wcipc_btn_full_width" value="1" <?php checked( ! empty( $cf_settings['button_full_width'] ) ); ?>>
										<span class="wcipc-switch-slider"></span>
									</span>
								</label>
							</div>

							<?php
							$btn_align = isset( $cf_settings['button_align'] ) && in_array( $cf_settings['button_align'], array( 'left', 'center', 'right' ), true )
								? $cf_settings['button_align']
								: 'center';
							?>
							<div class="wcipc-field wcipc-field--full" id="wcipc_btn_align_field" style="<?php echo ! empty( $cf_settings['button_full_width'] ) ? 'display:none;' : ''; ?>">
								<label><?php esc_html_e( 'Order Button Alignment', 'funnelcrafts' ); ?></label>
								<div class="wcipc-align-picker">
									<label class="wcipc-layout-opt wcipc-btn-align-opt <?php echo 'left' === $btn_align ? 'is-active' : ''; ?>">
										<input type="radio" name="wcipc_btn_align" value="left" <?php checked( $btn_align, 'left' ); ?>>
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><line x1="3" y1="18" x2="18" y2="18"/></svg>
										<span><?php esc_html_e( 'Left', 'funnelcrafts' ); ?></span>
									</label>
									<label class="wcipc-layout-opt wcipc-btn-align-opt <?php echo 'center' === $btn_align ? 'is-active' : ''; ?>">
										<input type="radio" name="wcipc_btn_align" value="center" <?php checked( $btn_align, 'center' ); ?>>
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="6" y1="12" x2="18" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/></svg>
										<span><?php esc_html_e( 'Center', 'funnelcrafts' ); ?></span>
									</label>
									<label class="wcipc-layout-opt wcipc-btn-align-opt <?php echo 'right' === $btn_align ? 'is-active' : ''; ?>">
										<input type="radio" name="wcipc_btn_align" value="right" <?php checked( $btn_align, 'right' ); ?>>
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="9" y1="12" x2="21" y2="12"/><line x1="6" y1="18" x2="21" y2="18"/></svg>
										<span><?php esc_html_e( 'Right', 'funnelcrafts' ); ?></span>
									</label>
								</div>
							</div>

							<div class="wcipc-field">
								<label for="wcipc_btn_bg_color"><?php esc_html_e( 'Background Color', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_btn_bg_color" name="wcipc_btn_bg_color" class="wcipc-btn-color-field" value="<?php echo esc_attr( $cf_settings['button_bg_color'] ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_btn_hover_color"><?php esc_html_e( 'Hover Color', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_btn_hover_color" name="wcipc_btn_hover_color" class="wcipc-btn-color-field" value="<?php echo esc_attr( $cf_settings['button_hover_color'] ); ?>">
							</div>

							<div class="wcipc-field">
								<label for="wcipc_btn_text_color"><?php esc_html_e( 'Text Color', 'funnelcrafts' ); ?></label>
								<input type="text" id="wcipc_btn_text_color" name="wcipc_btn_text_color" class="wcipc-btn-color-field" value="<?php echo esc_attr( $cf_settings['button_text_color'] ); ?>">
							</div>
						</div>

						<!-- Live Mobile Checkout Preview -->
						<div class="wcipc-preview-device">
							<div class="wcipc-preview-eyebrow">
								<span><?php esc_html_e( 'Live Checkout Preview', 'funnelcrafts' ); ?></span>
								<span style="color:var(--fk-primary);">&#9679; <?php esc_html_e( 'Interactive', 'funnelcrafts' ); ?></span>
							</div>
							<div class="wcipc-preview-card">
								<div class="wcipc-preview-line">
									<span><?php esc_html_e( 'Offer Package × 1', 'funnelcrafts' ); ?></span>
									<strong style="color:var(--fk-text);">900.00৳</strong>
								</div>
								<div class="wcipc-preview-total">
									<span><?php esc_html_e( 'Total', 'funnelcrafts' ); ?></span>
									<span>1,020.00৳</span>
								</div>
								<div id="wcipc-cod-live-preview" class="wcipc-preview-cod" style="<?php echo ( ! empty( $cf_settings['show_cod_before_submit'] ) && '' !== trim( (string) $cf_settings['cod_before_submit_text'] ) ) ? '' : 'display:none;'; ?>">
									<?php echo esc_html( $cf_settings['cod_before_submit_text'] ); ?>
								</div>
								<div id="wcipc-btn-preview-wrap" style="text-align:<?php echo esc_attr( ! empty( $cf_settings['button_full_width'] ) ? 'center' : ( $cf_settings['button_align'] ?? 'center' ) ); ?>;">
									<button type="button" id="wcipc-btn-live-preview" style="border:none;cursor:pointer;font-weight:700;box-shadow:0 4px 14px rgba(0,0,0,0.12);">
										<?php echo esc_html( $cf_settings['button_text'] ?: __( 'Place order', 'funnelcrafts' ) ); ?>
									</button>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render reusable SwiftSlide Product Media Slider settings & live preview card
	 * shared cleanly by Product Page Direct Checkout and Catalog & Category Page Customizer.
	 */
	private function render_gallery_slider_settings_card( array $args ) {
		$prefix          = (string) ( $args['prefix'] ?? 'wcipc_sp_' );
		$context         = (string) ( $args['context'] ?? 'product' );
		$settings        = is_array( $args['settings'] ?? null ) ? $args['settings'] : array();
		$defaults        = class_exists( 'SwiftSlide_Sanitizer' )
			? SwiftSlide_Sanitizer::get_product_media_slider_defaults(
				array(
					'gallery_border_radius' => ( 'catalog' === $context ) ? 8 : 12,
					'gallery_accent_color'  => '#ea580c',
				)
			)
			: array();
		$s               = wp_parse_args( $settings, $defaults );
		$presets         = class_exists( 'SwiftSlide_Sanitizer' ) ? SwiftSlide_Sanitizer::get_aspect_ratio_presets() : array( '1:1' => '1:1 Square', '4:5' => '4:5 Portrait', 'custom' => 'Custom Ratio' );
		$is_on           = ! empty( $s['slide_gallery_images'] );
		$slides_to_show  = max( 1, min( 2, intval( $s['gallery_slides_to_show'] ?? 1 ) ) );
		$gap             = max( 0, min( 32, intval( $s['gallery_gap'] ?? 10 ) ) );
		$ratio           = (string) ( $s['gallery_aspect_ratio'] ?? '1:1' );
		$ratio_w         = max( 1, min( 100, intval( $s['gallery_custom_ratio_w'] ?? 1 ) ) );
		$ratio_h         = max( 1, min( 100, intval( $s['gallery_custom_ratio_h'] ?? 1 ) ) );
		$speed           = max( 500, min( 20000, intval( $s['gallery_speed'] ?? 3000 ) ) );
		$trans_speed     = max( 150, min( 2000, intval( $s['gallery_transition_speed'] ?? 450 ) ) );
		$arrows_mode     = (string) ( $s['gallery_arrows_mode'] ?? 'hover' );
		$image_fit       = (string) ( $s['gallery_image_fit'] ?? 'cover' );
		$radius          = max( 0, min( 48, intval( $s['gallery_border_radius'] ?? 12 ) ) );
		$max_width       = max( 0, min( 2400, intval( $s['gallery_max_width'] ?? 0 ) ) );
		$accent          = sanitize_hex_color( (string) ( $s['gallery_accent_color'] ?? '#ea580c' ) ) ?: '#ea580c';
		$allow_max_width = ! empty( $args['allow_max_width'] );
		$title           = (string) ( $args['title'] ?? __( 'Slide Product Gallery Images', 'funnelcrafts' ) );
		$desc            = (string) ( $args['description'] ?? '' );
		$preview_title   = (string) ( $args['preview_title'] ?? __( 'Live Product Media Slider Preview', 'funnelcrafts' ) );
		?>
		<div class="wcipc-settings-card wcipc-gallery-slider-card" data-gallery-slider-card="1" data-gs-prefix="<?php echo esc_attr( $prefix ); ?>" data-gs-context="<?php echo esc_attr( $context ); ?>">
			<div class="wcipc-settings-card-head">
				<div>
					<h3 style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
						<span><?php echo esc_html( $title ); ?></span>
						<span class="wcipc-gs-badge"><?php esc_html_e( 'SwiftSlide Mobile View', 'funnelcrafts' ); ?></span>
					</h3>
					<p><?php echo esc_html( $desc ); ?></p>
				</div>
				<label class="wcipc-switch" title="<?php esc_attr_e( 'Slide Product Gallery Images', 'funnelcrafts' ); ?>">
					<input type="checkbox" class="wcipc-gs-master-toggle" id="<?php echo esc_attr( $prefix . 'slide_gallery_images' ); ?>" name="<?php echo esc_attr( $prefix . 'slide_gallery_images' ); ?>" value="1" <?php checked( $is_on ); ?>>
					<span class="wcipc-switch-slider"></span>
				</label>
			</div>

			<div class="wcipc-gs-body" id="<?php echo esc_attr( $prefix . 'gallery_slider_body' ); ?>" style="<?php echo $is_on ? '' : 'display:none;'; ?>">
				<div class="wcipc-settings-card-body">
					<div class="wcipc-btn-split">
						<div class="wcipc-stack" style="gap:18px;">
							<!-- Section 1: SwiftSlide Mobile-View Layout & Timing -->
							<div>
								<h4 class="wcipc-cat-subhead"><?php esc_html_e( '1. SwiftSlide Mobile-View Layout & Speed', 'funnelcrafts' ); ?></h4>
								<div class="wcipc-form-grid">
									<div class="wcipc-field wcipc-field--full">
										<div class="wcipc-gs-field-head">
											<label><?php esc_html_e( 'Images Displayed at Once', 'funnelcrafts' ); ?></label>
											<span class="wcipc-gs-pill" data-gs-display="slides_to_show"><?php echo esc_html( $slides_to_show ); ?></span>
										</div>
										<div class="wcipc-gs-count-selector" role="radiogroup">
											<?php for ( $i = 1; $i <= 2; $i++ ) : ?>
												<label class="wcipc-gs-count-opt <?php echo $slides_to_show === $i ? 'is-selected' : ''; ?>">
													<input type="radio" name="<?php echo esc_attr( $prefix . 'gallery_slides_to_show' ); ?>" value="<?php echo esc_attr( $i ); ?>" data-gs-setting="slides_to_show" <?php checked( $slides_to_show, $i ); ?>>
													<span><?php echo esc_html( sprintf( _n( '%d Image', '%d Images', $i, 'funnelcrafts' ), $i ) ); ?></span>
												</label>
											<?php endfor; ?>
										</div>
									</div>

									<div class="wcipc-field wcipc-field--full wcipc-gs-gap-field" style="<?php echo ( 2 === $slides_to_show ) ? '' : 'display:none;'; ?>">
										<div class="wcipc-gs-field-head">
											<label for="<?php echo esc_attr( $prefix . 'gallery_gap' ); ?>"><?php esc_html_e( 'Slide Spacing (Gap)', 'funnelcrafts' ); ?></label>
											<span class="wcipc-gs-pill"><span data-gs-display="gap"><?php echo esc_html( $gap ); ?></span> px</span>
										</div>
										<input type="range" class="wcipc-gs-range" id="<?php echo esc_attr( $prefix . 'gallery_gap' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_gap' ); ?>" min="0" max="32" step="2" value="<?php echo esc_attr( $gap ); ?>" data-gs-setting="gap">
									</div>

									<div class="wcipc-field wcipc-field--full">
										<label><?php esc_html_e( 'Product Media Aspect Ratio', 'funnelcrafts' ); ?></label>
										<div class="wcipc-gs-ratio-grid">
											<?php foreach ( $presets as $r_key => $r_label ) : ?>
												<label class="wcipc-gs-ratio-chip <?php echo $ratio === $r_key ? 'is-selected' : ''; ?>">
													<input type="radio" name="<?php echo esc_attr( $prefix . 'gallery_aspect_ratio' ); ?>" value="<?php echo esc_attr( $r_key ); ?>" data-gs-setting="aspect_ratio" <?php checked( $ratio, $r_key ); ?>>
													<span><?php echo 'custom' === $r_key ? esc_html__( 'Custom', 'funnelcrafts' ) : esc_html( $r_key ); ?></span>
												</label>
											<?php endforeach; ?>
										</div>
										<div class="wcipc-gs-custom-ratio-row" style="<?php echo 'custom' === $ratio ? '' : 'display:none;'; ?>">
											<div class="wcipc-gs-inline-input">
												<span><?php esc_html_e( 'W', 'funnelcrafts' ); ?></span>
												<input type="number" class="wcipc-input" min="1" max="100" name="<?php echo esc_attr( $prefix . 'gallery_custom_ratio_w' ); ?>" value="<?php echo esc_attr( $ratio_w ); ?>" data-gs-setting="custom_ratio_w">
											</div>
											<span class="wcipc-gs-ratio-colon">:</span>
											<div class="wcipc-gs-inline-input">
												<span><?php esc_html_e( 'H', 'funnelcrafts' ); ?></span>
												<input type="number" class="wcipc-input" min="1" max="100" name="<?php echo esc_attr( $prefix . 'gallery_custom_ratio_h' ); ?>" value="<?php echo esc_attr( $ratio_h ); ?>" data-gs-setting="custom_ratio_h">
											</div>
										</div>
									</div>

									<div class="wcipc-field">
										<div class="wcipc-gs-field-head">
											<label for="<?php echo esc_attr( $prefix . 'gallery_speed' ); ?>"><?php esc_html_e( 'Autoplay Speed', 'funnelcrafts' ); ?></label>
											<span class="wcipc-gs-pill"><span data-gs-display="speed"><?php echo esc_html( $speed ); ?></span> ms</span>
										</div>
										<input type="range" class="wcipc-gs-range" id="<?php echo esc_attr( $prefix . 'gallery_speed' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_speed' ); ?>" min="500" max="15000" step="100" value="<?php echo esc_attr( $speed ); ?>" data-gs-setting="speed">
									</div>

									<div class="wcipc-field">
										<div class="wcipc-gs-field-head">
											<label for="<?php echo esc_attr( $prefix . 'gallery_transition_speed' ); ?>"><?php esc_html_e( 'Transition Speed', 'funnelcrafts' ); ?></label>
											<span class="wcipc-gs-pill"><span data-gs-display="transition_speed"><?php echo esc_html( $trans_speed ); ?></span> ms</span>
										</div>
										<input type="range" class="wcipc-gs-range" id="<?php echo esc_attr( $prefix . 'gallery_transition_speed' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_transition_speed' ); ?>" min="150" max="2000" step="50" value="<?php echo esc_attr( $trans_speed ); ?>" data-gs-setting="transition_speed">
									</div>
								</div>
							</div>

							<hr style="border:none;border-top:1px solid #f1f5f9;margin:2px 0;">

							<!-- Section 2: Controls & Interaction -->
							<div>
								<h4 class="wcipc-cat-subhead"><?php esc_html_e( '2. Controls & Interaction (Global Product Sliders)', 'funnelcrafts' ); ?></h4>
								<div class="wcipc-toggles-grid" style="margin-bottom:14px;">
									<?php
									$gs_toggles = array(
										'autoplay'       => array( __( 'Autoplay Slides', 'funnelcrafts' ), __( 'Automatically slide product gallery photos', 'funnelcrafts' ) ),
										'loop'           => array( __( 'Infinite Seamless Loop', 'funnelcrafts' ), __( 'Continuously loop images without jumping back', 'funnelcrafts' ) ),
										'touch_drag'     => array( __( 'Touch Swipe Gesture', 'funnelcrafts' ), __( 'Swipe images smoothly with fingers on mobile', 'funnelcrafts' ) ),
										'mouse_drag'     => array( __( 'Mouse Click & Drag', 'funnelcrafts' ), __( 'Grab and drag images with mouse on desktop', 'funnelcrafts' ) ),
										'pause_on_hover' => array( __( 'Pause Autoplay on Hover', 'funnelcrafts' ), __( 'Pause sliding when hovering over the product image', 'funnelcrafts' ) ),
										'hover_move'     => array( __( 'Hover-Edge Glide Move', 'funnelcrafts' ), __( 'Gently glide slides when hovering left or right edge', 'funnelcrafts' ) ),
										'show_dots'      => array( __( 'Pagination Dots', 'funnelcrafts' ), __( 'Show clickable indicator dots below slider', 'funnelcrafts' ) ),
										'keyboard_nav'   => array( __( 'Keyboard Arrow Keys', 'funnelcrafts' ), __( 'Allow navigating slides with Left / Right keys', 'funnelcrafts' ) ),
									);
									if ( 'product' === $context ) {
										$gs_toggles = array(
											'zoom' => array( __( 'Zoom In / Out on Product Gallery & Slider', 'funnelcrafts' ), __( 'Hover-follow zoom + floating Zoom In/Out lightbox (works on slider & standard galleries)', 'funnelcrafts' ) ),
										) + $gs_toggles;
									}
									foreach ( $gs_toggles as $t_key => $t_copy ) :
										$opt_key = 'gallery_' . $t_key;
										?>
										<label class="wcipc-toggle-tile">
											<span>
												<span class="wcipc-toggle-title"><?php echo esc_html( $t_copy[0] ); ?></span>
												<span class="wcipc-toggle-sub"><?php echo esc_html( $t_copy[1] ); ?></span>
											</span>
											<span class="wcipc-switch">
												<input type="checkbox" name="<?php echo esc_attr( $prefix . $opt_key ); ?>" value="1" data-gs-setting="<?php echo esc_attr( $t_key ); ?>" <?php checked( ! empty( $s[ $opt_key ] ) ); ?>>
												<span class="wcipc-switch-slider"></span>
											</span>
										</label>
									<?php endforeach; ?>
								</div>

								<div class="wcipc-form-grid">
									<div class="wcipc-field wcipc-field--full">
										<label for="<?php echo esc_attr( $prefix . 'gallery_arrows_mode' ); ?>"><?php esc_html_e( 'Navigation Arrows Visibility', 'funnelcrafts' ); ?></label>
										<select id="<?php echo esc_attr( $prefix . 'gallery_arrows_mode' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_arrows_mode' ); ?>" class="wcipc-select" data-gs-setting="arrows_mode">
											<option value="hover" <?php selected( $arrows_mode, 'hover' ); ?>><?php esc_html_e( 'Reveal on Hover (Recommended)', 'funnelcrafts' ); ?></option>
											<option value="always" <?php selected( $arrows_mode, 'always' ); ?>><?php esc_html_e( 'Always Visible', 'funnelcrafts' ); ?></option>
											<option value="none" <?php selected( $arrows_mode, 'none' ); ?>><?php esc_html_e( 'Hidden', 'funnelcrafts' ); ?></option>
										</select>
									</div>
								</div>
							</div>

							<hr style="border:none;border-top:1px solid #f1f5f9;margin:2px 0;">

							<!-- Section 3: Style & Presentation -->
							<div>
								<h4 class="wcipc-cat-subhead"><?php esc_html_e( '3. Style & Appearance', 'funnelcrafts' ); ?></h4>
								<div class="wcipc-form-grid">
									<div class="wcipc-field">
										<label for="<?php echo esc_attr( $prefix . 'gallery_image_fit' ); ?>"><?php esc_html_e( 'Image Auto-Resize Mode', 'funnelcrafts' ); ?></label>
										<select id="<?php echo esc_attr( $prefix . 'gallery_image_fit' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_image_fit' ); ?>" class="wcipc-select" data-gs-setting="image_fit">
											<option value="cover" <?php selected( $image_fit, 'cover' ); ?>><?php esc_html_e( 'Auto-Crop & Fill Ratio (Cover)', 'funnelcrafts' ); ?></option>
											<option value="contain" <?php selected( $image_fit, 'contain' ); ?>><?php esc_html_e( 'Fit Whole Image Inside Ratio (Contain)', 'funnelcrafts' ); ?></option>
										</select>
									</div>

									<div class="wcipc-field">
										<div class="wcipc-gs-field-head">
											<label for="<?php echo esc_attr( $prefix . 'gallery_border_radius' ); ?>"><?php esc_html_e( 'Image Corner Radius', 'funnelcrafts' ); ?></label>
											<span class="wcipc-gs-pill"><span data-gs-display="border_radius"><?php echo esc_html( $radius ); ?></span> px</span>
										</div>
										<input type="range" class="wcipc-gs-range" id="<?php echo esc_attr( $prefix . 'gallery_border_radius' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_border_radius' ); ?>" min="0" max="48" step="2" value="<?php echo esc_attr( $radius ); ?>" data-gs-setting="border_radius">
									</div>

									<?php if ( $allow_max_width ) : ?>
										<div class="wcipc-field wcipc-field--full">
											<div class="wcipc-gs-field-head">
												<label for="<?php echo esc_attr( $prefix . 'gallery_max_width' ); ?>"><?php esc_html_e( 'Max Slider Width (0 = Full Container Width)', 'funnelcrafts' ); ?></label>
												<span class="wcipc-gs-pill"><span data-gs-display="max_width"><?php echo esc_html( $max_width ); ?></span> px</span>
											</div>
											<input type="range" class="wcipc-gs-range" id="<?php echo esc_attr( $prefix . 'gallery_max_width' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_max_width' ); ?>" min="0" max="1600" step="20" value="<?php echo esc_attr( $max_width ); ?>" data-gs-setting="max_width">
										</div>
									<?php endif; ?>

									<div class="wcipc-field wcipc-field--full">
										<label for="<?php echo esc_attr( $prefix . 'gallery_accent_color' ); ?>"><?php esc_html_e( 'Accent Color (Active Dots & Arrows)', 'funnelcrafts' ); ?></label>
										<div class="wcipc-gs-color-row">
											<input type="text" id="<?php echo esc_attr( $prefix . 'gallery_accent_color' ); ?>" name="<?php echo esc_attr( $prefix . 'gallery_accent_color' ); ?>" class="wcipc-gs-color-field" data-gs-setting="accent_color" value="<?php echo esc_attr( $accent ); ?>">
											<div class="wcipc-gs-swatches">
												<?php foreach ( array( '#ea580c', '#4f46e5', '#0ea5e9', '#10b981', '#e11d48', '#111827' ) as $sw ) : ?>
													<button type="button" class="wcipc-gs-swatch" data-gs-swatch="<?php echo esc_attr( $sw ); ?>" style="background:<?php echo esc_attr( $sw ); ?>;" aria-label="<?php echo esc_attr( $sw ); ?>"></button>
												<?php endforeach; ?>
											</div>
										</div>
									</div>
								</div>
							</div>
						</div>

						<!-- Live Interactive SwiftSlide Preview -->
						<div class="wcipc-preview-device wcipc-gs-preview-device">
							<div class="wcipc-preview-eyebrow">
								<span><?php echo esc_html( $preview_title ); ?></span>
								<div style="display:flex;align-items:center;gap:6px;">
									<span class="wcipc-gs-meta-pill"></span>
									<button type="button" class="wcipc-gs-restart-btn" title="<?php esc_attr_e( 'Restart preview', 'funnelcrafts' ); ?>" aria-label="<?php esc_attr_e( 'Restart preview', 'funnelcrafts' ); ?>">
										<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
									</button>
								</div>
							</div>
							<div class="wcipc-gs-preview-stage <?php echo 'catalog' === $context ? 'is-catalog-stage' : 'is-product-stage'; ?>">
								<div class="wcipc-gs-preview-mount"></div>
							</div>
							<p class="wcipc-help" style="margin-top:10px;text-align:center;">
								<?php esc_html_e( 'Applies automatically to products containing Gallery Images (Main Image + Gallery Images). Products without gallery images remain unchanged.', 'funnelcrafts' ); ?>
							</p>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render collapsible license drawer (shared cleanly across views).
	 */
	private function render_license_drawer( array $license_data, $is_active, $current_domain, $license_expanded ) {
		?>
		<section id="wcipc-license-drawer" class="wcipc-lic-drawer" style="<?php echo $license_expanded ? '' : 'display:none;'; ?>">
			<div class="wcipc-lic-drawer-head">
				<div class="wcipc-lic-drawer-title">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
					<span><?php esc_html_e( 'Premium License Management', 'funnelcrafts' ); ?></span>
					<span class="wcipc-domain-badge"><?php echo esc_html( $current_domain ); ?></span>
					<?php if ( $is_active && ! empty( $license_data['plan_expires'] ) && intval( $license_data['plan_expires'] ) > 0 ) : ?>
						<span class="wcipc-chip wcipc-chip--green">
							<?php
							printf(
								/* translators: %s: formatted expiration date */
								esc_html__( 'Valid until %s', 'funnelcrafts' ),
								esc_html( wp_date( 'M j, Y', intval( $license_data['plan_expires'] ) ) )
							);
							?>
						</span>
					<?php elseif ( $this->license->is_dev_site() ) : ?>
						<span class="wcipc-chip wcipc-chip--blue"><?php esc_html_e( 'Dev / Staging Site', 'funnelcrafts' ); ?></span>
					<?php endif; ?>
				</div>
				<div style="display:flex;align-items:center;gap:8px;">
					<a href="<?php echo esc_url( WCIPC_DEV_LINK ); ?>" target="_blank" rel="noopener noreferrer" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
						<?php esc_html_e( 'Get License on WhatsApp', 'funnelcrafts' ); ?>
					</a>
					<?php if ( $is_active ) : ?>
						<button type="button" id="wcipc-license-drawer-close" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
							<?php esc_html_e( 'Close', 'funnelcrafts' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>
			<div class="wcipc-lic-drawer-body">
				<?php if ( ! empty( $license_data['message'] ) ) : ?>
					<div class="wcipc-banner <?php echo $is_active ? 'wcipc-banner--success' : 'wcipc-banner--error'; ?>" style="margin-bottom:14px;">
						<div class="wcipc-banner-left">
							<span><?php echo esc_html( $license_data['message'] ); ?></span>
						</div>
					</div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcipc-lic-form">
					<?php wp_nonce_field( 'wcipc_license_action_nonce' ); ?>
					<div class="wcipc-key-wrap">
						<?php
						$masked_key      = $this->license->get_masked_key();
						/* translators: %s: masked active license key */
						$key_placeholder = '' !== $masked_key ? sprintf( __( 'Active key: %s (enter new key to replace)', 'funnelcrafts' ), $masked_key ) : __( 'Enter your domain license key…', 'funnelcrafts' );
						?>
						<input
							type="password"
							id="wcipc_license_key_input"
							name="wcipc_license_key"
							autocomplete="new-password"
							value=""
							placeholder="<?php echo esc_attr( $key_placeholder ); ?>"
						>
						<button type="button" id="wcipc-toggle-key-vis" class="wcipc-eye-btn" aria-label="<?php esc_attr_e( 'Show license key', 'funnelcrafts' ); ?>">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
						</button>
					</div>

					<button type="submit" name="action" value="wcipc_activate_license" class="wcipc-btn wcipc-btn--primary">
						<?php esc_html_e( 'Activate License', 'funnelcrafts' ); ?>
					</button>
					<button type="submit" name="action" value="wcipc_recheck_license" class="wcipc-btn wcipc-btn--secondary">
						<?php esc_html_e( 'Check / Update License', 'funnelcrafts' ); ?>
					</button>
					<?php if ( $is_active ) : ?>
						<button type="submit" name="action" value="wcipc_deactivate_license" class="wcipc-btn wcipc-btn--danger-ghost">
							<?php esc_html_e( 'Deactivate', 'funnelcrafts' ); ?>
						</button>
					<?php endif; ?>
				</form>
			</div>
		</section>
		<?php
	}

	public function render_settings_page() {
		$license_data   = $this->license->get_license_data();
		$is_active      = $this->license->verify_module_guard( 'wcipc_adm_guard', self::ADM_SEAL );
		$current_domain = $this->license->get_site_domain();
		$has_elementor  = defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );
		$logo_url       = WCIPC_URL . 'assets/images/logo.svg';

		$all_offers    = WCIPC_Offers::get_all();
		$total_offers  = count( $all_offers );
		$edit_offer_id = isset( $_GET['edit_offer'] ) ? intval( $_GET['edit_offer'] ) : 0;
		$is_new_mode   = isset( $_GET['new_offer'] );
		$is_editing    = ( $edit_offer_id > 0 && isset( $all_offers[ $edit_offer_id ] ) );
		$req_view        = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$is_sliders_view = ( 'sliders' === $req_view );
		$is_sp_view      = ( 'product_checkout' === $req_view );
		$is_cat_view     = ( 'catalog' === $req_view );
		$is_inc_view     = ( 'incomplete_orders' === $req_view );
		$is_px_view      = ( 'meta_pixel' === $req_view );
		$is_wcs_view     = ( 'checkout_scripts' === $req_view );
		$is_cs_view      = ( 'custom_scripts' === $req_view );
		$is_pr_view      = ( 'protection' === $req_view );

		$fc_slider_posts = get_posts(
			array(
				'post_type'      => defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 200,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		$total_sliders = is_array( $fc_slider_posts ) ? count( $fc_slider_posts ) : 0;

		// Determine isolated view mode: all modules (including Sliders Studio) are governed by the main FunnelCrafts license.
		if ( ! $is_active ) {
			$mode = 'locked';
		} elseif ( $is_sliders_view ) {
			$mode = 'sliders';
		} elseif ( $is_sp_view ) {
			$mode = 'product_checkout';
		} elseif ( $is_cat_view ) {
			$mode = 'catalog';
		} elseif ( $is_inc_view ) {
			$mode = 'incomplete_orders';
		} elseif ( $is_px_view ) {
			$mode = 'meta_pixel';
		} elseif ( $is_wcs_view ) {
			$mode = 'checkout_scripts';
		} elseif ( $is_cs_view ) {
			$mode = 'custom_scripts';
		} elseif ( $is_pr_view ) {
			$mode = 'protection';
		} elseif ( $is_editing || $is_new_mode ) {
			$mode = 'editor';
		} else {
			$mode = 'list';
		}

		$license_expanded = ( ! $is_active || isset( $_GET['license_checked'] ) );
		?>
		<div class="wcipc-studio">

			<?php if ( 'editor' === $mode ) :
				// ================================================================
				// VIEW 2: DEDICATED SINGLE-OFFER FUNNEL STUDIO (OTHER OFFERS HIDDEN!)
				// ================================================================
				$current_offer = $is_editing ? WCIPC_Offers::get( $edit_offer_id ) : WCIPC_Offers::get_empty_offer();
				$offer_items   = ! empty( $current_offer['items'] ) ? $current_offer['items'] : array( array( 'product_id' => 0, 'badge' => '' ) );
				$upsell_items  = ! empty( $current_offer['upsell_items'] ) && is_array( $current_offer['upsell_items'] ) ? $current_offer['upsell_items'] : array( array( 'product_id' => 0, 'badge' => '' ) );
				$ty_buttons    = ! empty( $current_offer['thankyou_buttons'] ) && is_array( $current_offer['thankyou_buttons'] ) ? $current_offer['thankyou_buttons'] : array();
				$wp_pages      = get_posts(
					array(
						'post_type'              => 'page',
						'post_status'            => array( 'publish', 'draft', 'private' ),
						'posts_per_page'         => 500,
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'orderby'                => 'title',
						'order'                  => 'ASC',
					)
				);
				// Always ensure currently linked offer & Thank You pages appear in the dropdown so saving never unlinks them.
				$listed_pg_ids = wp_list_pluck( $wp_pages, 'ID' );
				foreach ( array( intval( $current_offer['offer_page_id'] ?? 0 ), intval( $current_offer['thankyou_page_id'] ?? 0 ) ) as $must_pid ) {
					if ( $must_pid > 0 && ! in_array( $must_pid, $listed_pg_ids, true ) ) {
						$must_post = get_post( $must_pid );
						if ( $must_post && 'trash' !== $must_post->post_status ) {
							$wp_pages[]      = $must_post;
							$listed_pg_ids[] = $must_pid;
						}
					}
				}
				$offer_cf      = WCIPC_Checkout_Customizer::get_settings_for_offer( $current_offer );

				$offer_subtab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : 'products';
				if ( ! in_array( $offer_subtab, array( 'products', 'upsell', 'billing_fields', 'titles_labels', 'button_style', 'thankyou', 'meta_pixel', 'custom_scripts' ), true ) ) {
					$offer_subtab = 'products';
				}

				$linked_offer_pg  = intval( $current_offer['offer_page_id'] ?? 0 );
				$offer_pg_ok      = ( $linked_offer_pg > 0 && in_array( get_post_status( $linked_offer_pg ), array( 'publish', 'draft', 'private' ), true ) );
				$offer_el_url     = $offer_pg_ok
					? ( $has_elementor ? admin_url( 'post.php?post=' . $linked_offer_pg . '&action=elementor' ) : admin_url( 'post.php?post=' . $linked_offer_pg . '&action=edit' ) )
					: '';
				$offer_live_url   = $offer_pg_ok ? get_permalink( $linked_offer_pg ) : '';

				$linked_ty_id     = intval( $current_offer['thankyou_page_id'] ?? 0 );
				$ty_pg_ok         = ( $linked_ty_id > 0 && in_array( get_post_status( $linked_ty_id ), array( 'publish', 'draft', 'private' ), true ) );
				$ty_el_url        = $ty_pg_ok
					? ( $has_elementor ? admin_url( 'post.php?post=' . $linked_ty_id . '&action=elementor' ) : admin_url( 'post.php?post=' . $linked_ty_id . '&action=edit' ) )
					: '';
				$offer_sc         = $is_editing ? WCIPC_Offers::get_shortcode_string( $current_offer['id'] ) : '';
				$valid_prod_count = 0;
				foreach ( $offer_items as $oi ) {
					if ( ! empty( $oi['product_id'] ) ) {
						$valid_prod_count++;
					}
				}
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-offer-form">
					<input type="hidden" name="action" value="wcipc_save_offer">
					<input type="hidden" name="wcipc_offer_id" value="<?php echo esc_attr( intval( $current_offer['id'] ) ); ?>">
					<input type="hidden" name="wcipc_offer_subtab" id="wcipc_subtab_field" value="<?php echo esc_attr( $offer_subtab ); ?>">
					<?php wp_nonce_field( 'wcipc_save_offer_nonce' ); ?>

					<!-- DISTRACTION-FREE STICKY FUNNEL EDITOR TOP BAR -->
					<header class="wcipc-editor-bar">
						<div class="wcipc-editor-bar-left">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ); ?>" class="wcipc-back-link">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
								<span><?php esc_html_e( 'Offers', 'funnelcrafts' ); ?></span>
							</a>
							<span class="wcipc-bar-divider"></span>
							<span class="wcipc-id-tag <?php echo $is_editing ? '' : 'wcipc-id-tag--new'; ?>">
								<?php echo $is_editing ? esc_html( '#' . intval( $current_offer['id'] ) ) : esc_html__( 'NEW OFFER', 'funnelcrafts' ); ?>
							</span>
							<div class="wcipc-inline-title-wrap">
								<input
									type="text"
									id="wcipc_offer_name"
									name="wcipc_offer_name"
									class="wcipc-inline-title-input"
									required
									value="<?php echo esc_attr( $current_offer['name'] ); ?>"
									placeholder="<?php esc_attr_e( 'Enter Offer Name (e.g. Posture Bra Bundle)…', 'funnelcrafts' ); ?>"
								>
								<svg class="wcipc-inline-title-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
							</div>
						</div>

						<div class="wcipc-editor-bar-right">
							<span id="wcipc-dirty-pill" class="wcipc-dirty-pill">
								<span>&#9679;</span>
								<span><?php esc_html_e( 'Unsaved changes', 'funnelcrafts' ); ?></span>
							</span>

							<?php if ( $is_editing ) : ?>
								<div class="wcipc-editor-sc-pill">
									<code class="wcipc-editor-sc-code" title="<?php echo esc_attr( $offer_sc ); ?>"><?php echo esc_html( $offer_sc ); ?></code>
									<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-copy-inline-sc" data-shortcode="<?php echo esc_attr( $offer_sc ); ?>">
										<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
										<span><?php esc_html_e( 'Copy Shortcode', 'funnelcrafts' ); ?></span>
									</button>
								</div>
								<?php
								$editor_export_url = wp_nonce_url(
									add_query_arg(
										array(
											'action'   => 'wcipc_export_offer',
											'offer_id' => intval( $current_offer['id'] ),
										),
										admin_url( 'admin-post.php' )
									),
									'wcipc_export_offer_' . intval( $current_offer['id'] )
								);
								?>
								<a href="<?php echo esc_url( $editor_export_url ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-confirm-export" data-offer-id="<?php echo esc_attr( intval( $current_offer['id'] ) ); ?>" data-offer-name="<?php echo esc_attr( $current_offer['name'] ); ?>" title="<?php esc_attr_e( 'Export complete funnel as JSON', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
									<span><?php esc_html_e( 'Export', 'funnelcrafts' ); ?></span>
								</a>
							<?php endif; ?>

							<?php if ( $offer_pg_ok ) : ?>
								<a href="<?php echo esc_url( $offer_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple-soft">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
									<span><?php echo $has_elementor ? esc_html__( 'Edit in Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Page ↗', 'funnelcrafts' ); ?></span>
								</a>
							<?php endif; ?>

							<button type="submit" class="wcipc-btn wcipc-btn--primary">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
								<span><?php echo $is_editing ? esc_html__( 'Save Changes', 'funnelcrafts' ) : esc_html__( 'Create Offer', 'funnelcrafts' ); ?></span>
							</button>
						</div>
					</header>

					<div class="wcipc-shell">
						<!-- SAVE CONFIRMATION BANNER -->
						<?php if ( isset( $_GET['offer_saved'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Offer saved! All 8 tabs and your associated offer page are synced.', 'funnelcrafts' ); ?></span>
									<?php if ( '' !== $offer_sc ) : ?>
										<code><?php echo esc_html( $offer_sc ); ?></code>
									<?php endif; ?>
								</div>
								<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
									<?php if ( $offer_pg_ok ) : ?>
										<a href="<?php echo esc_url( $offer_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( 'Edit Offer with Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Offer Page ↗', 'funnelcrafts' ); ?>
										</a>
									<?php endif; ?>
									<?php if ( '' !== $offer_live_url ) : ?>
										<a href="<?php echo esc_url( $offer_live_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
											<?php esc_html_e( 'View Live ↗', 'funnelcrafts' ); ?>
										</a>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>

						<!-- VISUAL 2-STEP FUNNEL FLOW STRIP (FUNNELKIT / CARTFLOWS CANVAS) -->
						<div class="wcipc-flow-strip">
							<!-- Step 1: FunnelCrafts Checkout Page -->
							<div class="wcipc-flow-card <?php echo 'thankyou' !== $offer_subtab ? 'is-step-active' : ''; ?>" data-flow-step="checkout">
								<div class="wcipc-flow-left">
									<div class="wcipc-flow-step-icon wcipc-flow-step-icon--checkout">
										<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
									</div>
									<div>
										<div class="wcipc-flow-eyebrow"><?php esc_html_e( 'Step 01 · Checkout', 'funnelcrafts' ); ?></div>
										<div class="wcipc-flow-title"><?php esc_html_e( 'FunnelCrafts Checkout Page', 'funnelcrafts' ); ?></div>
										<div class="wcipc-flow-meta">
											<?php
											$layout_label = ( 'horizontal' === ( $current_offer['layout'] ?? 'vertical' ) )
												? __( 'Horizontal Cards', 'funnelcrafts' )
												: __( 'Vertical Cards', 'funnelcrafts' );
											$valid_upsell_count = 0;
											if ( ! empty( $current_offer['upsell_enabled'] ) && ! empty( $current_offer['upsell_items'] ) ) {
												foreach ( $current_offer['upsell_items'] as $ui ) {
													if ( ! empty( $ui['product_id'] ) ) {
														$valid_upsell_count++;
													}
												}
											}
											printf(
												/* translators: 1: number of products, 2: card layout name */
												esc_html__( '%1$d Product(s) · %2$s', 'funnelcrafts' ),
												absint( $valid_prod_count ),
												esc_html( $layout_label )
											);
											if ( $valid_upsell_count > 0 ) {
												/* translators: %d: number of upsell products */
												printf( esc_html__( ' · +%d Upsell', 'funnelcrafts' ), absint( $valid_upsell_count ) );
											}
											?>
										</div>
									</div>
								</div>
								<div class="wcipc-flow-actions">
									<?php if ( $offer_pg_ok ) : ?>
										<a href="<?php echo esc_url( $offer_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple-soft wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( 'Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit ↗', 'funnelcrafts' ); ?>
										</a>
										<?php if ( '' !== $offer_live_url ) : ?>
											<a href="<?php echo esc_url( $offer_live_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
												<?php esc_html_e( 'View', 'funnelcrafts' ); ?>
											</a>
										<?php endif; ?>
									<?php elseif ( $is_editing ) :
										$create_offer_url = wp_nonce_url(
											add_query_arg(
												array(
													'action'   => 'wcipc_create_offer_page',
													'offer_id' => intval( $current_offer['id'] ),
												),
												admin_url( 'admin-post.php' )
											),
											'wcipc_create_offer_page_' . intval( $current_offer['id'] )
										);
										?>
										<a href="<?php echo esc_url( $create_offer_url ); ?>" class="wcipc-btn wcipc-btn--purple-soft wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( '+ Create Page', 'funnelcrafts' ) : esc_html__( '+ Create Page', 'funnelcrafts' ); ?>
										</a>
									<?php else : ?>
										<span class="wcipc-chip wcipc-chip--green"><?php esc_html_e( 'Auto-creates on save', 'funnelcrafts' ); ?></span>
									<?php endif; ?>
								</div>
							</div>

							<!-- Connector Arrow -->
							<div class="wcipc-flow-connector" aria-hidden="true">
								<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" y1="12" x2="19" y2="12"/><polyline points="14 7 19 12 14 17"/></svg>
							</div>

							<!-- Step 2: Thank You Page -->
							<div class="wcipc-flow-card <?php echo 'thankyou' === $offer_subtab ? 'is-step-active' : ''; ?>" data-flow-step="thankyou">
								<div class="wcipc-flow-left">
									<div class="wcipc-flow-step-icon wcipc-flow-step-icon--thankyou">
										<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
									</div>
									<div>
										<div class="wcipc-flow-eyebrow"><?php esc_html_e( 'Step 02 · Confirmation', 'funnelcrafts' ); ?></div>
										<div class="wcipc-flow-title"><?php esc_html_e( 'Custom Thank You Page', 'funnelcrafts' ); ?></div>
										<div class="wcipc-flow-meta">
											<?php
											if ( empty( $current_offer['thankyou_enabled'] ) ) {
												esc_html_e( 'WooCommerce Default', 'funnelcrafts' );
											} elseif ( $ty_pg_ok ) {
												esc_html_e( 'Custom Elementor / WP Page', 'funnelcrafts' );
											} else {
												esc_html_e( 'Built-in Responsive Summary', 'funnelcrafts' );
											}
											?>
										</div>
									</div>
								</div>
								<div class="wcipc-flow-actions">
									<?php if ( $ty_pg_ok ) : ?>
										<a href="<?php echo esc_url( $ty_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple-soft wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( 'Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit ↗', 'funnelcrafts' ); ?>
										</a>
									<?php elseif ( $is_editing ) :
										$create_ty_url = wp_nonce_url(
											add_query_arg(
												array(
													'action'   => 'wcipc_create_thankyou_page',
													'offer_id' => intval( $current_offer['id'] ),
												),
												admin_url( 'admin-post.php' )
											),
											'wcipc_create_ty_page_' . intval( $current_offer['id'] )
										);
										?>
										<a href="<?php echo esc_url( $create_ty_url ); ?>" class="wcipc-btn wcipc-btn--purple-soft wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( '+ Elementor Page', 'funnelcrafts' ) : esc_html__( '+ Create Page', 'funnelcrafts' ); ?>
										</a>
									<?php else : ?>
										<span class="wcipc-chip wcipc-chip--green"><?php esc_html_e( 'Ready', 'funnelcrafts' ); ?></span>
									<?php endif; ?>
								</div>
							</div>
						</div>

						<!-- LEFT-SIDE VERTICAL PANEL + EDITOR CONTENT SHELL -->
						<div class="wcipc-editor-shell">
							<aside class="wcipc-editor-sidebar" aria-label="<?php esc_attr_e( 'Funnel Editor Sections', 'funnelcrafts' ); ?>">
								<div class="wcipc-tabs-bar wcipc-tabs-bar--vertical" role="tablist">
							<button type="button" class="wcipc-tab-btn <?php echo 'products' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="products">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
								<span><?php esc_html_e( '1. Products & Offer', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'upsell' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="upsell">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
								<span><?php esc_html_e( '2. Upsell Products', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'billing_fields' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="billing_fields">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
								<span><?php esc_html_e( '3. Billing & Custom Fields', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'titles_labels' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="titles_labels">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="4 7 4 4 20 4 20 7"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="4" x2="12" y2="20"/></svg>
								<span><?php esc_html_e( '4. Titles & Labels', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'button_style' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="button_style">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="6" width="18" height="12" rx="4"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
								<span><?php esc_html_e( '5. Order Button', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'thankyou' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="thankyou">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
								<span><?php esc_html_e( '6. Thank You Page', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'meta_pixel' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="meta_pixel">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
								<span><?php esc_html_e( '7. Pixel Setup', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="wcipc-tab-btn <?php echo 'custom_scripts' === $offer_subtab ? 'is-active' : ''; ?>" data-subtab="custom_scripts">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
								<span><?php esc_html_e( '8. Scripts & Custom CSS', 'funnelcrafts' ); ?></span>
							</button>
								</div>
								<?php if ( ! empty( $fc_slider_posts ) ) : ?>
									<div class="fc-sidebar-sliders-box">
										<div class="fc-sidebar-sliders-head">
											<span><?php esc_html_e( 'Quick Sliders', 'funnelcrafts' ); ?></span>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=sliders' ) ); ?>"><?php esc_html_e( 'Manage ↗', 'funnelcrafts' ); ?></a>
										</div>
										<div class="fc-sidebar-sliders-list">
											<?php foreach ( array_slice( $fc_slider_posts, 0, 5 ) as $qs_post ) :
												$qs_title = '' !== trim( (string) $qs_post->post_title ) ? $qs_post->post_title : sprintf( __( 'Slider #%d', 'funnelcrafts' ), $qs_post->ID );
												$qs_sc    = sprintf( '[funnelcrafts_slider id="%d"]', (int) $qs_post->ID );
												?>
												<div class="fc-sidebar-slider-row">
													<span class="fc-sidebar-slider-name" title="<?php echo esc_attr( $qs_title ); ?>"><?php echo esc_html( $qs_title ); ?></span>
													<button type="button" class="fc-copy-slider-sc fc-sidebar-copy-btn" data-shortcode="<?php echo esc_attr( $qs_sc ); ?>" title="<?php echo esc_attr( $qs_sc ); ?>">
														<span class="fc-copy-lbl"><?php esc_html_e( 'Copy', 'funnelcrafts' ); ?></span>
													</button>
												</div>
											<?php endforeach; ?>
										</div>
									</div>
								<?php endif; ?>
							</aside>
							<div class="wcipc-editor-main">

						<!-- SUB-TAB 1: PRODUCTS, BADGES, LAYOUT & OFFER PAGE -->
						<div class="wcipc-sub-panel" data-subpanel="products" style="<?php echo 'products' === $offer_subtab ? '' : 'display:none;'; ?>">
							<div class="wcipc-stack">
								<!-- Card 1A: Offer Products (Drag-and-Drop) -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Offer Products & Package Badges', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Drag rows up or down to arrange display order, mark the pre-selected default, and add badges like "Best Value".', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-inner-table-box" style="margin-bottom:0;">
											<table class="wcipc-table wcipc-table-sm" id="wcipc-items-table">
												<thead>
													<tr>
														<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
														<th style="width:64px;text-align:center;"><?php esc_html_e( 'Default', 'funnelcrafts' ); ?></th>
														<th><?php esc_html_e( 'Product / Variation', 'funnelcrafts' ); ?></th>
														<th style="width:240px;"><?php esc_html_e( 'Custom Badge (Optional)', 'funnelcrafts' ); ?></th>
														<th style="width:86px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
													</tr>
												</thead>
												<tbody class="wcipc-sortable-tbody" data-sort-type="products">
													<?php
													$ph_thumb = function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'thumbnail' ) : '';
													foreach ( $offer_items as $index => $row ) :
														$pid     = intval( $row['product_id'] );
														$badge   = isset( $row['badge'] ) ? $row['badge'] : '';
														$product = $pid ? wc_get_product( $pid ) : false;
														$img_url = $ph_thumb;
														if ( $product ) {
															$img_id = intval( $product->get_image_id() );
															if ( $img_id <= 0 && $product->is_type( 'variation' ) ) {
																$p_obj = wc_get_product( $product->get_parent_id() );
																if ( $p_obj ) {
																	$img_id = intval( $p_obj->get_image_id() );
																}
															}
															if ( $img_id > 0 ) {
																$u = wp_get_attachment_image_url( $img_id, 'thumbnail' );
																if ( $u ) {
																	$img_url = $u;
																}
															}
														}
														?>
														<tr class="wcipc-item-row">
															<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
															<td style="text-align:center;">
																<input type="radio" name="wcipc_default_id" class="wcipc-default-radio" value="<?php echo esc_attr( $pid ); ?>" <?php checked( intval( $current_offer['default_id'] ), $pid ); ?>>
															</td>
															<td>
																<div class="wcipc-prod-picker-wrap">
																	<img src="<?php echo esc_url( $img_url ); ?>" alt="" width="38" height="38" class="wcipc-row-prod-thumb">
																	<div style="flex:1;min-width:0;">
																		<select
																			class="wc-product-search wcipc-product-select"
																			style="width:100%;"
																			name="wcipc_items[<?php echo esc_attr( $index ); ?>][product_id]"
																			data-placeholder="<?php esc_attr_e( 'Search for a product or variation…', 'funnelcrafts' ); ?>"
																			data-action="woocommerce_json_search_products_and_variations"
																		>
																			<?php if ( $product ) : ?>
																				<option value="<?php echo esc_attr( $pid ); ?>" selected="selected">
																					<?php echo esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ); ?>
																				</option>
																			<?php endif; ?>
																		</select>
																	</div>
																</div>
															</td>
															<td>
																<input
																	type="text"
																	class="wcipc-input wcipc-badge-input"
																	name="wcipc_items[<?php echo esc_attr( $index ); ?>][badge]"
																	value="<?php echo esc_attr( $badge ); ?>"
																	placeholder="<?php esc_attr_e( 'e.g. Best Value, Most Popular', 'funnelcrafts' ); ?>"
																>
															</td>
															<td>
																<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-row"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
															</td>
														</tr>
													<?php endforeach; ?>
												</tbody>
											</table>
										</div>
										<div class="wcipc-table-add-footer">
											<button type="button" class="wcipc-btn wcipc-btn--secondary" id="wcipc-add-row">
												<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
												<span><?php esc_html_e( 'Add Product Option', 'funnelcrafts' ); ?></span>
											</button>
										</div>
									</div>
								</div>

								<!-- Card 1B: Package Card Layout & Colors -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Package Card Display & Styling', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Choose vertical or horizontal card layout, section heading, and highlight colors.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_heading"><?php esc_html_e( 'Package Section Heading', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_heading" name="wcipc_heading" class="wcipc-input" value="<?php echo esc_attr( $current_offer['heading'] ); ?>">
											</div>

											<div class="wcipc-field">
												<label><?php esc_html_e( 'Product Options Display Layout', 'funnelcrafts' ); ?></label>
												<?php $offer_layout = ( isset( $current_offer['layout'] ) && 'horizontal' === $current_offer['layout'] ) ? 'horizontal' : 'vertical'; ?>
												<div class="wcipc-layout-picker">
													<label class="wcipc-layout-opt <?php echo 'vertical' === $offer_layout ? 'is-active' : ''; ?>">
														<input type="radio" name="wcipc_layout" value="vertical" <?php checked( $offer_layout, 'vertical' ); ?>>
														<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="4" y="4" width="16" height="6" rx="2"/><rect x="4" y="14" width="16" height="6" rx="2"/></svg>
														<span><?php esc_html_e( 'Vertical (Stacked)', 'funnelcrafts' ); ?></span>
													</label>
													<label class="wcipc-layout-opt <?php echo 'horizontal' === $offer_layout ? 'is-active' : ''; ?>">
														<input type="radio" name="wcipc_layout" value="horizontal" <?php checked( $offer_layout, 'horizontal' ); ?>>
														<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="5" width="8" height="14" rx="2"/><rect x="13" y="5" width="8" height="14" rx="2"/></svg>
														<span><?php esc_html_e( 'Horizontal (Side-by-Side)', 'funnelcrafts' ); ?></span>
													</label>
												</div>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_image_size"><?php esc_html_e( 'Product Image Size (px)', 'funnelcrafts' ); ?></label>
												<?php $reg_img_size = max( 36, min( 180, intval( $current_offer['image_size'] ?? 56 ) ) ); ?>
												<div class="wcipc-size-control">
													<div class="wcipc-size-input-group">
														<input type="number" id="wcipc_image_size" name="wcipc_image_size" class="wcipc-input wcipc-size-input" min="36" max="180" step="2" value="<?php echo esc_attr( $reg_img_size ); ?>">
														<span class="wcipc-size-unit">px</span>
													</div>
													<div class="wcipc-size-presets" data-target="#wcipc_image_size">
														<?php foreach ( array( 48 => 'S · 48', 56 => 'M · 56', 76 => 'L · 76', 96 => 'XL · 96', 120 => '2XL · 120' ) as $sz => $sz_lbl ) : ?>
															<button type="button" class="wcipc-size-chip <?php echo $reg_img_size === $sz ? 'is-active' : ''; ?>" data-size="<?php echo esc_attr( $sz ); ?>"><?php echo esc_html( $sz_lbl ); ?></button>
														<?php endforeach; ?>
													</div>
												</div>
												<p class="wcipc-help"><?php esc_html_e( 'Adjust thumbnail width & height (36px – 180px). Card spacing and high-resolution thumbnails scale automatically.', 'funnelcrafts' ); ?></p>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_theme_color"><?php esc_html_e( 'Active Card & Accent Color', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_theme_color" name="wcipc_theme_color" class="wcipc-color-field" value="<?php echo esc_attr( $current_offer['theme_color'] ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_badge_color"><?php esc_html_e( 'Badge Background Color', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_badge_color" name="wcipc_badge_color" class="wcipc-color-field" value="<?php echo esc_attr( $current_offer['badge_color'] ); ?>">
											</div>

											<?php
											$saved_max_w   = WCIPC_Offers::sanitize_checkout_max_width( $current_offer['checkout_max_width'] ?? '960' );
											$preset_widths = array( '680', '780', '960', '1140', 'full' );
											$is_custom_w   = ! in_array( $saved_max_w, $preset_widths, true );
											$selected_mw   = $is_custom_w ? 'custom' : $saved_max_w;
											$custom_mw_num = $is_custom_w ? max( 320, min( 2400, intval( $saved_max_w ) ) ) : 880;
											$saved_form_id = WCIPC_Offers::sanitize_checkout_form_id( $current_offer['checkout_form_id'] ?? '' );
											?>
											<div class="wcipc-field">
												<label for="wcipc_checkout_max_width_preset"><?php esc_html_e( 'Checkout Form Max-Width (Per Funnel)', 'funnelcrafts' ); ?></label>
												<div class="wcipc-size-control">
													<select id="wcipc_checkout_max_width_preset" name="wcipc_checkout_max_width_preset" class="wcipc-select" style="flex:1;min-width:190px;">
														<option value="680" <?php selected( $selected_mw, '680' ); ?>><?php esc_html_e( 'Compact (680px)', 'funnelcrafts' ); ?></option>
														<option value="780" <?php selected( $selected_mw, '780' ); ?>><?php esc_html_e( 'Focused (780px)', 'funnelcrafts' ); ?></option>
														<option value="960" <?php selected( $selected_mw, '960' ); ?>><?php esc_html_e( 'Standard (960px — Default)', 'funnelcrafts' ); ?></option>
														<option value="1140" <?php selected( $selected_mw, '1140' ); ?>><?php esc_html_e( 'Wide (1140px)', 'funnelcrafts' ); ?></option>
														<option value="full" <?php selected( $selected_mw, 'full' ); ?>><?php esc_html_e( 'Full Width (100%)', 'funnelcrafts' ); ?></option>
														<option value="custom" <?php selected( $selected_mw, 'custom' ); ?>><?php esc_html_e( 'Custom (px)', 'funnelcrafts' ); ?></option>
													</select>
													<div id="wcipc_checkout_max_width_custom_wrap" class="wcipc-size-input-group" style="<?php echo $is_custom_w ? '' : 'display:none;'; ?>">
														<input type="number" id="wcipc_checkout_max_width_custom" name="wcipc_checkout_max_width_custom" class="wcipc-input wcipc-size-input" min="320" max="2400" step="10" value="<?php echo esc_attr( $custom_mw_num ); ?>">
														<span class="wcipc-size-unit">px</span>
													</div>
												</div>
												<p class="wcipc-help"><?php esc_html_e( 'Sets the independent centered max-width of this funnel’s checkout form while Before/After landing blocks stay 100% full width.', 'funnelcrafts' ); ?></p>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_checkout_form_id"><?php esc_html_e( 'Custom Checkout Form ID (Optional)', 'funnelcrafts' ); ?></label>
												<div class="wcipc-prefix-input-group">
													<span class="wcipc-prefix-badge" aria-hidden="true">#</span>
													<input type="text" id="wcipc_checkout_form_id" name="wcipc_checkout_form_id" class="wcipc-input" value="<?php echo esc_attr( $saved_form_id ); ?>" placeholder="<?php esc_attr_e( 'e.g. order-form or checkout-box', 'funnelcrafts' ); ?>" maxlength="80" autocomplete="off" spellcheck="false">
												</div>
												<p class="wcipc-help">
													<?php esc_html_e( 'Optional anchor ID applied to this funnel’s checkout form wrapper.', 'funnelcrafts' ); ?>
													<span id="wcipc-form-id-preview-wrap" style="<?php echo '' !== $saved_form_id ? '' : 'display:none;'; ?>">
														<?php esc_html_e( 'Jump link:', 'funnelcrafts' ); ?> <code id="wcipc-form-id-hash-preview">#<?php echo esc_html( $saved_form_id ); ?></code>
													</span>
												</p>
											</div>
										</div>
									</div>
								</div>

								<!-- Card 1C: Associated Offer Landing Page (Elementor) -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Offer Landing Page (Elementor)', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'New offers automatically create a dedicated page with the offer name so you can design the landing page in Elementor.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-field">
											<label for="wcipc_offer_page_id"><?php esc_html_e( 'Associated WordPress / Elementor Page', 'funnelcrafts' ); ?></label>
											<div class="wcipc-page-selector-row">
												<select id="wcipc_offer_page_id" name="wcipc_offer_page_id" class="wcipc-select wcipc-page-select">
													<option value="0" <?php selected( $linked_offer_pg, 0 ); ?>>
														<?php echo $is_editing ? esc_html__( '— None Linked (Click button to create) —', 'funnelcrafts' ) : esc_html__( 'Auto-Create Page with Offer Name on Save (Recommended)', 'funnelcrafts' ); ?>
													</option>
													<?php foreach ( $wp_pages as $pg ) : ?>
														<option value="<?php echo esc_attr( $pg->ID ); ?>" <?php selected( $linked_offer_pg, intval( $pg->ID ) ); ?>>
															<?php echo esc_html( $pg->post_title ); ?> (ID: <?php echo esc_html( $pg->ID ); ?><?php echo 'draft' === $pg->post_status ? ' · ' . esc_html__( 'Draft', 'funnelcrafts' ) : ''; ?>)
														</option>
													<?php endforeach; ?>
												</select>

												<?php if ( $offer_pg_ok ) : ?>
													<a href="<?php echo esc_url( $offer_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple">
														<?php echo $has_elementor ? esc_html__( 'Edit Offer with Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Offer Page ↗', 'funnelcrafts' ); ?>
													</a>
													<?php if ( '' !== $offer_live_url ) : ?>
														<a href="<?php echo esc_url( $offer_live_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--secondary">
															<?php esc_html_e( 'View Page ↗', 'funnelcrafts' ); ?>
														</a>
													<?php endif; ?>
												<?php elseif ( $is_editing ) :
													$create_offer_url = wp_nonce_url(
														add_query_arg(
															array(
																'action'   => 'wcipc_create_offer_page',
																'offer_id' => intval( $current_offer['id'] ),
															),
															admin_url( 'admin-post.php' )
														),
														'wcipc_create_offer_page_' . intval( $current_offer['id'] )
													);
													?>
													<a href="<?php echo esc_url( $create_offer_url ); ?>" class="wcipc-btn wcipc-btn--purple">
														<?php echo $has_elementor ? esc_html__( 'Create & Edit with Elementor', 'funnelcrafts' ) : esc_html__( 'Create Offer Page', 'funnelcrafts' ); ?>
													</a>
												<?php endif; ?>
											</div>
										</div>
									</div>
								</div>
							</div>
						</div>


						<!-- SUB-TAB 2: DEDICATED OPTIONAL UPSELL PRODUCTS SECTION -->
						<div class="wcipc-sub-panel" data-subpanel="upsell" style="<?php echo 'upsell' === $offer_subtab ? '' : 'display:none;'; ?>">
							<div class="wcipc-stack">
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Optional Upsell Package Section (Between Billing & Order Summary)', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Let shoppers optionally tick one or more extra products right below Billing Details. Selected upsells are added to the order as regular products and update Subtotal & Total instantly.', 'funnelcrafts' ); ?></p>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Upsell Products Section', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_upsell_enabled" name="wcipc_upsell_enabled" value="1" <?php checked( ! empty( $current_offer['upsell_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div id="wcipc-upsell-settings-body" style="<?php echo ! empty( $current_offer['upsell_enabled'] ) ? '' : 'display:none;'; ?>">
										<div class="wcipc-settings-card-head" style="border-top:1px solid #f1f5f9;">
											<div>
												<h3><?php esc_html_e( 'Select Upsell Products & Badges', 'funnelcrafts' ); ?></h3>
												<p><?php esc_html_e( 'Drag rows to rearrange upsell order. Shoppers can choose any combination using checkboxes.', 'funnelcrafts' ); ?></p>
											</div>
										</div>

										<div class="wcipc-settings-card-body">
											<div class="wcipc-inner-table-box" style="margin-bottom:0;">
												<table class="wcipc-table wcipc-table-sm" id="wcipc-upsell-items-table">
													<thead>
														<tr>
															<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
															<th><?php esc_html_e( 'Upsell Product / Variation', 'funnelcrafts' ); ?></th>
															<th style="width:260px;"><?php esc_html_e( 'Custom Badge (Optional)', 'funnelcrafts' ); ?></th>
															<th style="width:90px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
														</tr>
													</thead>
													<tbody class="wcipc-sortable-tbody" data-sort-type="upsells">
														<?php
														foreach ( $upsell_items as $u_idx => $urow ) :
															$upid     = intval( $urow['product_id'] ?? 0 );
															$ubadge   = isset( $urow['badge'] ) ? $urow['badge'] : '';
															$uproduct = $upid ? wc_get_product( $upid ) : false;
															?>
															<tr class="wcipc-upsell-item-row">
																<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
																<td>
																	<select
																		class="wc-product-search wcipc-upsell-select"
																		style="width:100%;"
																		name="wcipc_upsell_items[<?php echo esc_attr( $u_idx ); ?>][product_id]"
																		data-placeholder="<?php esc_attr_e( 'Search for an upsell product or variation…', 'funnelcrafts' ); ?>"
																		data-action="woocommerce_json_search_products_and_variations"
																	>
																		<?php if ( $uproduct ) : ?>
																			<option value="<?php echo esc_attr( $upid ); ?>" selected="selected">
																				<?php echo esc_html( wp_strip_all_tags( $uproduct->get_formatted_name() ) ); ?>
																			</option>
																		<?php endif; ?>
																	</select>
																</td>
																<td>
																	<input
																		type="text"
																		class="wcipc-input wcipc-upsell-badge-input"
																		name="wcipc_upsell_items[<?php echo esc_attr( $u_idx ); ?>][badge]"
																		value="<?php echo esc_attr( $ubadge ); ?>"
																		placeholder="<?php esc_attr_e( 'e.g. Special Add-On, Save 30%', 'funnelcrafts' ); ?>"
																	>
																</td>
																<td>
																	<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-upsell-row"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
																</td>
															</tr>
														<?php endforeach; ?>
													</tbody>
												</table>
											</div>
											<div class="wcipc-table-add-footer">
												<button type="button" class="wcipc-btn wcipc-btn--secondary" id="wcipc-add-upsell-row">
													<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
													<span><?php esc_html_e( 'Add Upsell Product', 'funnelcrafts' ); ?></span>
												</button>
											</div>
										</div>

										<div class="wcipc-settings-card-head" style="border-top:1px solid #f1f5f9;">
											<div>
												<h3><?php esc_html_e( 'Upsell Section Styling & Accent Colors', 'funnelcrafts' ); ?></h3>
												<p><?php esc_html_e( 'Use a distinct accent color and layout to visually separate your upsell add-ons from the main package selector.', 'funnelcrafts' ); ?></p>
											</div>
										</div>

										<div class="wcipc-settings-card-body">
											<div class="wcipc-form-grid">
												<div class="wcipc-field">
													<label for="wcipc_upsell_heading"><?php esc_html_e( 'Upsell Section Heading', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_upsell_heading" name="wcipc_upsell_heading" class="wcipc-input" value="<?php echo esc_attr( $current_offer['upsell_heading'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. সাথে আরও যোগ করুন (Add Extra Products):', 'funnelcrafts' ); ?>">
												</div>

												<div class="wcipc-field">
													<label><?php esc_html_e( 'Upsell Options Display Layout', 'funnelcrafts' ); ?></label>
													<?php $u_layout = ( isset( $current_offer['upsell_layout'] ) && 'vertical' === $current_offer['upsell_layout'] ) ? 'vertical' : 'horizontal'; ?>
													<div class="wcipc-layout-picker">
														<label class="wcipc-layout-opt <?php echo 'vertical' === $u_layout ? 'is-active' : ''; ?>">
															<input type="radio" name="wcipc_upsell_layout" value="vertical" <?php checked( $u_layout, 'vertical' ); ?>>
															<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="4" y="4" width="16" height="6" rx="2"/><rect x="4" y="14" width="16" height="6" rx="2"/></svg>
															<span><?php esc_html_e( 'Vertical (Stacked)', 'funnelcrafts' ); ?></span>
														</label>
														<label class="wcipc-layout-opt <?php echo 'horizontal' === $u_layout ? 'is-active' : ''; ?>">
															<input type="radio" name="wcipc_upsell_layout" value="horizontal" <?php checked( $u_layout, 'horizontal' ); ?>>
															<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="5" width="8" height="14" rx="2"/><rect x="13" y="5" width="8" height="14" rx="2"/></svg>
															<span><?php esc_html_e( 'Horizontal (Side-by-Side)', 'funnelcrafts' ); ?></span>
														</label>
													</div>
												</div>

												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_upsell_image_size"><?php esc_html_e( 'Upsell Product Image Size (px)', 'funnelcrafts' ); ?></label>
													<?php $up_img_size = max( 36, min( 180, intval( $current_offer['upsell_image_size'] ?? 56 ) ) ); ?>
													<div class="wcipc-size-control">
														<div class="wcipc-size-input-group">
															<input type="number" id="wcipc_upsell_image_size" name="wcipc_upsell_image_size" class="wcipc-input wcipc-size-input" min="36" max="180" step="2" value="<?php echo esc_attr( $up_img_size ); ?>">
															<span class="wcipc-size-unit">px</span>
														</div>
														<div class="wcipc-size-presets" data-target="#wcipc_upsell_image_size">
															<?php foreach ( array( 48 => 'S · 48', 56 => 'M · 56', 76 => 'L · 76', 96 => 'XL · 96', 120 => '2XL · 120' ) as $sz => $sz_lbl ) : ?>
																<button type="button" class="wcipc-size-chip <?php echo $up_img_size === $sz ? 'is-active' : ''; ?>" data-size="<?php echo esc_attr( $sz ); ?>"><?php echo esc_html( $sz_lbl ); ?></button>
															<?php endforeach; ?>
														</div>
													</div>
													<p class="wcipc-help"><?php esc_html_e( 'Choose an independent thumbnail size (36px – 180px) for upsell product cards.', 'funnelcrafts' ); ?></p>
												</div>

												<div class="wcipc-field">
													<label for="wcipc_upsell_color"><?php esc_html_e( 'Upsell Accent & Border Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_upsell_color" name="wcipc_upsell_color" class="wcipc-color-field" value="<?php echo esc_attr( $current_offer['upsell_color'] ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_upsell_badge_color"><?php esc_html_e( 'Upsell Badge Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_upsell_badge_color" name="wcipc_upsell_badge_color" class="wcipc-color-field" value="<?php echo esc_attr( $current_offer['upsell_badge_color'] ); ?>">
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>
						</div>

						<!-- SUB-TABS 2, 3, 4: INDEPENDENT PER-OFFER BILLING, TITLES & ORDER BUTTON -->
						<?php $this->render_checkout_customizer_panels( $offer_cf, $offer_subtab ); ?>

						<!-- SUB-TAB 5: PER-OFFER CUSTOM THANK YOU PAGE -->
						<div class="wcipc-sub-panel" data-subpanel="thankyou" style="<?php echo 'thankyou' === $offer_subtab ? '' : 'display:none;'; ?>">
							<div class="wcipc-stack">
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Custom Mobile-Responsive Thank You Page', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Show a custom confirmation message before the Order Summary and action buttons after it—or design it visually in Elementor.', 'funnelcrafts' ); ?></p>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Custom Thank You Page', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_ty_enabled" name="wcipc_ty_enabled" value="1" <?php checked( ! empty( $current_offer['thankyou_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div id="wcipc-ty-settings-body" style="<?php echo ! empty( $current_offer['thankyou_enabled'] ) ? '' : 'display:none;'; ?>">
										<div class="wcipc-settings-card-body">
											<div style="margin-bottom:16px;">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Independent Blank Canvas Mode (Thank You Page)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'ON by default — hides your theme’s header, navbar, sidebar & footer on the Thank You confirmation page while keeping Pixel tracking active.', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_ty_canvas" name="wcipc_ty_canvas" value="1" <?php checked( ! array_key_exists( 'thankyou_canvas', $current_offer ) || ! empty( $current_offer['thankyou_canvas'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-form-grid">
												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_ty_page_id"><?php esc_html_e( 'Thank You Page Destination', 'funnelcrafts' ); ?></label>
													<div class="wcipc-page-selector-row">
														<select id="wcipc_ty_page_id" name="wcipc_ty_page_id" class="wcipc-select wcipc-page-select">
															<option value="0" <?php selected( $linked_ty_id, 0 ); ?>>
																<?php esc_html_e( 'Built-in Responsive Thank You Page (Recommended — Pixel Friendly)', 'funnelcrafts' ); ?>
															</option>
															<?php foreach ( $wp_pages as $pg ) : ?>
																<option value="<?php echo esc_attr( $pg->ID ); ?>" <?php selected( $linked_ty_id, intval( $pg->ID ) ); ?>>
																	<?php echo esc_html( $pg->post_title ); ?> (ID: <?php echo esc_html( $pg->ID ); ?><?php echo 'draft' === $pg->post_status ? ' · ' . esc_html__( 'Draft', 'funnelcrafts' ) : ''; ?>)
																</option>
															<?php endforeach; ?>
														</select>

														<?php if ( $ty_pg_ok ) : ?>
															<a href="<?php echo esc_url( $ty_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple">
																<?php echo $has_elementor ? esc_html__( 'Edit with Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Thank You Page ↗', 'funnelcrafts' ); ?>
															</a>
														<?php elseif ( $is_editing ) :
															$create_ty_url = wp_nonce_url(
																add_query_arg(
																	array(
																		'action'   => 'wcipc_create_thankyou_page',
																		'offer_id' => intval( $current_offer['id'] ),
																	),
																	admin_url( 'admin-post.php' )
																),
																'wcipc_create_ty_page_' . intval( $current_offer['id'] )
															);
															?>
															<a href="<?php echo esc_url( $create_ty_url ); ?>" class="wcipc-btn wcipc-btn--purple">
																<?php echo $has_elementor ? esc_html__( 'Create & Edit with Elementor', 'funnelcrafts' ) : esc_html__( 'Create Custom Thank You Page', 'funnelcrafts' ); ?>
															</a>
														<?php endif; ?>
													</div>
													<p class="wcipc-help"><?php esc_html_e( 'Or drop the "FunnelCrafts Thank You" Elementor widget or [wcipc_thankyou] shortcode onto any custom page.', 'funnelcrafts' ); ?></p>
												</div>

												<div class="wcipc-field">
													<label for="wcipc_ty_title"><?php esc_html_e( 'Thank You Heading', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_ty_title" name="wcipc_ty_title" class="wcipc-input" value="<?php echo esc_attr( $current_offer['thankyou_title'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. ধন্যবাদ! আপনার অর্ডার কনফার্ম হয়েছে', 'funnelcrafts' ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_ty_subtitle"><?php esc_html_e( 'Subtitle (Optional)', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_ty_subtitle" name="wcipc_ty_subtitle" class="wcipc-input" value="<?php echo esc_attr( $current_offer['thankyou_subtitle'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Thank you! Your order has been received.', 'funnelcrafts' ); ?>">
												</div>

												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_ty_message"><?php esc_html_e( 'Custom Message (Before Order Summary)', 'funnelcrafts' ); ?></label>
													<textarea id="wcipc_ty_message" name="wcipc_ty_message" rows="4" class="wcipc-textarea" placeholder="<?php esc_attr_e( 'Write delivery timeline, confirmation instructions, or support note…', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $current_offer['thankyou_message'] ); ?></textarea>
													<p class="wcipc-help">
														<?php esc_html_e( 'Dynamic placeholders:', 'funnelcrafts' ); ?>
														<code>{customer_name}</code>, <code>{order_number}</code>, <code>{order_total}</code>, <code>{phone}</code>
													</p>
												</div>
											</div>
										</div>

										<div class="wcipc-settings-card-head" style="border-top:1px solid #f1f5f9;">
											<div>
												<h3><?php esc_html_e( 'Custom Action Buttons (After Order Summary)', 'funnelcrafts' ); ?></h3>
												<p><?php esc_html_e( 'Add buttons like "Back to Shop", "Chat on WhatsApp", or an Upsell link. Supports {order_number} & {order_total} inside URLs.', 'funnelcrafts' ); ?></p>
											</div>
											<button type="button" class="wcipc-btn wcipc-btn--secondary" id="wcipc-add-ty-btn">
												<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
												<span><?php esc_html_e( 'Add Thank You Button', 'funnelcrafts' ); ?></span>
											</button>
										</div>

										<div class="wcipc-settings-card-body">
											<div class="wcipc-inner-table-box" style="margin-bottom:0;">
												<table class="wcipc-table wcipc-table-sm" id="wcipc-ty-buttons-table">
													<thead>
														<tr>
															<th style="width:185px;"><?php esc_html_e( 'Button Text', 'funnelcrafts' ); ?></th>
															<th><?php esc_html_e( 'Button URL / Link', 'funnelcrafts' ); ?></th>
															<th style="width:110px;"><?php esc_html_e( 'Style', 'funnelcrafts' ); ?></th>
															<th style="width:90px;"><?php esc_html_e( 'Button Color', 'funnelcrafts' ); ?></th>
															<th style="width:90px;"><?php esc_html_e( 'Text Color', 'funnelcrafts' ); ?></th>
															<th style="width:78px;text-align:center;"><?php esc_html_e( 'New Tab', 'funnelcrafts' ); ?></th>
															<th style="width:86px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
														</tr>
													</thead>
													<tbody>
														<?php foreach ( $ty_buttons as $b_idx => $btn ) : ?>
															<tr class="wcipc-ty-btn-row">
																<td>
																	<input type="text" class="wcipc-input" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][label]" value="<?php echo esc_attr( $btn['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Back to Shop', 'funnelcrafts' ); ?>">
																</td>
																<td>
																	<input type="text" class="wcipc-input" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][url]" value="<?php echo esc_attr( $btn['url'] ); ?>" placeholder="https://…">
																</td>
																<td>
																	<select class="wcipc-select" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][style]">
																		<option value="solid" <?php selected( $btn['style'] ?? 'solid', 'solid' ); ?>><?php esc_html_e( 'Solid', 'funnelcrafts' ); ?></option>
																		<option value="outline" <?php selected( $btn['style'] ?? 'solid', 'outline' ); ?>><?php esc_html_e( 'Outline', 'funnelcrafts' ); ?></option>
																	</select>
																</td>
																<td>
																	<input type="color" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][bg_color]" value="<?php echo esc_attr( $btn['bg_color'] ?? '#16a34a' ); ?>" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;">
																</td>
																<td>
																	<input type="color" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][text_color]" value="<?php echo esc_attr( $btn['text_color'] ?? '#ffffff' ); ?>" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;">
																</td>
																<td style="text-align:center;">
																	<label class="wcipc-switch">
																		<input type="checkbox" name="wcipc_ty_buttons[<?php echo esc_attr( $b_idx ); ?>][new_tab]" value="1" <?php checked( ! empty( $btn['new_tab'] ) ); ?>>
																		<span class="wcipc-switch-slider"></span>
																	</label>
																</td>
																<td>
																	<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-ty-btn"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
																</td>
															</tr>
														<?php endforeach; ?>
													</tbody>
												</table>
											</div>
										</div>
									</div>
								</div>
							</div>
						</div>


						<!-- SUB-TAB 7: DEDICATED PER-FUNNEL PIXEL SETUP (META + TIKTOK PRO) -->
						<div class="wcipc-sub-panel" data-subpanel="meta_pixel" style="<?php echo 'meta_pixel' === $offer_subtab ? '' : 'display:none;'; ?>">
							<?php
							$gp_meta_fb = class_exists( 'WCIPC_Pixel' ) ? WCIPC_Pixel::get_active_global_pixel() : null;
							$gp_tt_fb   = class_exists( 'WCIPC_Pixel' ) ? WCIPC_Pixel::get_active_global_tiktok_pixel() : null;
							?>
							<div class="wcipc-stack">
								<!-- Card 7A: Dedicated Funnel Meta Pixel & Conversions API -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div style="display:flex;align-items:center;gap:11px;">
											<div class="wcipc-gp-meta-badge" aria-hidden="true">
												<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M18.178 8c5.096 0 5.096 8 0 8-5.095 0-7.133-8-12.739-8-4.585 0-4.585 8 0 8 5.606 0 7.644-8 12.74-8z"/></svg>
											</div>
											<div>
												<h3>
													<?php esc_html_e( 'Funnel Meta Pixel & Conversions API (Optional)', 'funnelcrafts' ); ?>
													<?php if ( ! empty( $current_offer['pixel_enabled'] ) && ! empty( $current_offer['pixel_id'] ) ) : ?>
														<span class="wcipc-px-active-pill"><?php esc_html_e( 'Active', 'funnelcrafts' ); ?></span>
													<?php endif; ?>
												</h3>
												<p><?php esc_html_e( 'When enabled with a Pixel ID, ONLY this Meta Pixel fires on this funnel (Global Meta Pixel is strictly suppressed). Leave OFF or blank to use your Global Meta Pixel.', 'funnelcrafts' ); ?></p>
											</div>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Dedicated Meta Pixel for This Funnel', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_pixel_enabled" name="wcipc_pixel_enabled" value="1" <?php checked( ! empty( $current_offer['pixel_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_pixel_id"><?php esc_html_e( 'Meta Pixel ID', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_pixel_id" name="wcipc_pixel_id" class="wcipc-input" value="<?php echo esc_attr( $current_offer['pixel_id'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. 1694966338940949', 'funnelcrafts' ); ?>" inputmode="numeric">
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Meta Token-Based Conversion API (Graph API v27.0)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Sends deduplicated server-side events with SHA-256 E.164 phone/name/email/country hashing & matching event_id', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_capi_enabled" name="wcipc_capi_enabled" value="1" <?php checked( ! empty( $current_offer['capi_enabled'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_capi_token"><?php esc_html_e( 'Meta Conversion API Access Token', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_capi_token" name="wcipc_capi_token" rows="2" class="wcipc-textarea" placeholder="<?php esc_attr_e( 'EAAB...', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $current_offer['capi_token'] ?? '' ); ?></textarea>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_pixel_test_code"><?php esc_html_e( 'Meta Test Event Code (Optional)', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_pixel_test_code" name="wcipc_pixel_test_code" class="wcipc-input" value="<?php echo esc_attr( $current_offer['pixel_test_code'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. TEST12345', 'funnelcrafts' ); ?>">
											</div>
											<div class="wcipc-field" style="display:flex;align-items:flex-end;">
												<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-test-pixel-btn" data-platform="meta" data-pixel-input="#wcipc_pixel_id" data-token-input="#wcipc_capi_token" data-code-input="#wcipc_pixel_test_code" data-result="#wcipc-fn-meta-test-res">
													<?php esc_html_e( 'Send Meta CAPI Test Event', 'funnelcrafts' ); ?>
												</button>
											</div>
										</div>
										<div id="wcipc-fn-meta-test-res" class="wcipc-px-test-result" style="display:none;"></div>

										<div class="wcipc-banner wcipc-banner--success" style="margin-top:14px;margin-bottom:0;">
											<div class="wcipc-banner-left">
												<span>
													<strong><?php esc_html_e( 'Global Meta Fallback:', 'funnelcrafts' ); ?></strong>
													<?php if ( $gp_meta_fb ) : ?>
														<?php
														/* translators: %s: Global Meta Pixel ID */
														printf( esc_html__( 'If OFF/empty above, Global Meta Pixel (%s) will be used automatically.', 'funnelcrafts' ), '<code>' . esc_html( $gp_meta_fb['pixel_id'] ) . '</code>' );
														?>
													<?php else : ?>
														<?php esc_html_e( 'Global Meta Pixel is currently OFF. Configure it under Pixel Setup.', 'funnelcrafts' ); ?>
													<?php endif; ?>
												</span>
											</div>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=meta_pixel' ) ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm"><?php esc_html_e( 'Global Pixel Setup →', 'funnelcrafts' ); ?></a>
										</div>
									</div>
								</div>

								<!-- Card 7B: Dedicated Funnel TikTok Pixel & Events API v1.3 -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div style="display:flex;align-items:center;gap:11px;">
											<div class="wcipc-gp-tt-badge" aria-hidden="true">
												<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M19.59 6.69a4.83 4.83 0 0 1-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 0 1-2.88 2.5 2.89 2.89 0 0 1-2.89-2.89 2.89 2.89 0 0 1 2.89-2.89c.28 0 .54.04.79.1V9.01a6.33 6.33 0 0 0-.79-.05 6.34 6.34 0 0 0-6.34 6.34 6.34 6.34 0 0 0 6.34 6.34 6.34 6.34 0 0 0 6.33-6.34V8.69a8.18 8.18 0 0 0 4.78 1.52V6.76a4.85 4.85 0 0 1-1.01-.07z"/></svg>
											</div>
											<div>
												<h3>
													<?php esc_html_e( 'Funnel TikTok Pixel & Events API v1.3 (Optional)', 'funnelcrafts' ); ?>
													<?php if ( ! empty( $current_offer['tiktok_enabled'] ) && ! empty( $current_offer['tiktok_pixel_id'] ) ) : ?>
														<span class="wcipc-px-active-pill"><?php esc_html_e( 'Active', 'funnelcrafts' ); ?></span>
													<?php endif; ?>
												</h3>
												<p><?php esc_html_e( 'Assign a dedicated TikTok Pixel ID & Events API Token for this funnel only. When active, Global TikTok Pixel is strictly bypassed on this funnel.', 'funnelcrafts' ); ?></p>
											</div>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Dedicated TikTok Pixel for This Funnel', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_tiktok_enabled" name="wcipc_tiktok_enabled" value="1" <?php checked( ! empty( $current_offer['tiktok_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_tiktok_pixel_id"><?php esc_html_e( 'TikTok Pixel ID', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_tiktok_pixel_id" name="wcipc_tiktok_pixel_id" class="wcipc-input" value="<?php echo esc_attr( $current_offer['tiktok_pixel_id'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Ex. D8TNIAJC77U677EP45JG', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'TikTok Events API (Server-Side v1.3)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Sends deduplicated server events with ttclid, _ttp cookie, SHA-256 E.164 phone/email & matching event_id', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_tiktok_eapi_enabled" name="wcipc_tiktok_eapi_enabled" value="1" <?php checked( ! empty( $current_offer['tiktok_eapi_enabled'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_tiktok_eapi_token"><?php esc_html_e( 'TikTok Events API Access Token', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_tiktok_eapi_token" name="wcipc_tiktok_eapi_token" rows="2" class="wcipc-textarea" placeholder="<?php esc_attr_e( 'Paste your TikTok Events API Token', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $current_offer['tiktok_eapi_token'] ?? '' ); ?></textarea>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_tiktok_test_code"><?php esc_html_e( 'TikTok Test Event Code (Optional)', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_tiktok_test_code" name="wcipc_tiktok_test_code" class="wcipc-input" value="<?php echo esc_attr( $current_offer['tiktok_test_code'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. TEST12345', 'funnelcrafts' ); ?>">
											</div>
											<div class="wcipc-field" style="display:flex;align-items:flex-end;">
												<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-test-pixel-btn" data-platform="tiktok" data-pixel-input="#wcipc_tiktok_pixel_id" data-token-input="#wcipc_tiktok_eapi_token" data-code-input="#wcipc_tiktok_test_code" data-result="#wcipc-fn-tt-test-res">
													<?php esc_html_e( 'Send TikTok Test Event', 'funnelcrafts' ); ?>
												</button>
											</div>
										</div>
										<div id="wcipc-fn-tt-test-res" class="wcipc-px-test-result" style="display:none;"></div>

										<div class="wcipc-banner wcipc-banner--success" style="margin-top:14px;margin-bottom:0;">
											<div class="wcipc-banner-left">
												<span>
													<strong><?php esc_html_e( 'Global TikTok Fallback:', 'funnelcrafts' ); ?></strong>
													<?php if ( $gp_tt_fb ) : ?>
														<?php
														/* translators: %s: Global TikTok Pixel ID */
														printf( esc_html__( 'If OFF/empty above, Global TikTok Pixel (%s) will be used automatically.', 'funnelcrafts' ), '<code>' . esc_html( $gp_tt_fb['pixel_id'] ) . '</code>' );
														?>
													<?php else : ?>
														<?php esc_html_e( 'Global TikTok Pixel is currently OFF. Configure it under Pixel Setup.', 'funnelcrafts' ); ?>
													<?php endif; ?>
												</span>
											</div>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=meta_pixel' ) ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm"><?php esc_html_e( 'Global Pixel Setup →', 'funnelcrafts' ); ?></a>
										</div>
									</div>
								</div>
							</div>
						</div>

						<!-- SUB-TAB 8: INDEPENDENT LANDING PAGE CANVAS + BEFORE & AFTER CHECKOUT SCRIPTS / CUSTOM CSS -->
						<?php $can_edit_offer_cs = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit(); ?>
						<div class="wcipc-sub-panel" data-subpanel="custom_scripts" style="<?php echo 'custom_scripts' === $offer_subtab ? '' : 'display:none;'; ?>">
							<div class="wcipc-stack">
								<?php if ( ! $can_edit_offer_cs ) : ?>
									<div class="wcipc-banner wcipc-banner--warning">
										<div class="wcipc-banner-left">
											<span>
												<strong><?php esc_html_e( 'Read-Only Script Mode:', 'funnelcrafts' ); ?></strong>
												<?php esc_html_e( 'For WordPress security, only site Administrators with unfiltered_html capability can edit or save custom HTML/CSS/JS code.', 'funnelcrafts' ); ?>
											</span>
										</div>
									</div>
								<?php endif; ?>

								<!-- Card 8A: Independent Landing Page Canvas & Script Controls -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Independent Landing Page & Script Controls', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Build a complete standalone landing page right around this offer’s checkout form (no Elementor required), or enhance an Elementor/Theme page with funnel-specific CSS & scripts.', 'funnelcrafts' ); ?></p>
										</div>
										<?php if ( '' !== $offer_live_url ) : ?>
											<a href="<?php echo esc_url( $offer_live_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
												<?php esc_html_e( 'View Live Landing Page ↗', 'funnelcrafts' ); ?>
											</a>
										<?php endif; ?>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Independent Blank Canvas Mode', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide your theme’s header, navbar, page title, sidebar & footer on this offer’s landing page for a clean full-width funnel experience.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_landing_canvas" name="wcipc_landing_canvas" value="1" <?php checked( ! empty( $current_offer['landing_canvas'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Enable Before & After Scripts / Custom CSS', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Turn OFF to pause this funnel’s Before & After Checkout code temporarily without deleting your snippets.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_offer_scripts_enabled" name="wcipc_offer_scripts_enabled" value="1" <?php checked( ! empty( $current_offer['scripts_enabled'] ) ); ?> <?php disabled( ! $can_edit_offer_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Skip Custom Code for Logged-in Administrators', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can preview your landing blocks, CSS & scripts immediately.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_offer_scripts_exclude_admins" name="wcipc_offer_scripts_exclude_admins" value="1" <?php checked( ! empty( $current_offer['scripts_exclude_admins'] ) ); ?> <?php disabled( ! $can_edit_offer_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<?php
										$this->render_url_condition_builder(
											array(
												'show_mode'  => true,
												'mode_name'  => 'wcipc_offer_scripts_condition_mode',
												'match_name' => 'wcipc_offer_scripts_condition_match',
												'rows_name'  => 'wcipc_offer_scripts_conditions',
												'mode'       => (string) ( $current_offer['scripts_condition_mode'] ?? 'all' ),
												'match'      => (string) ( $current_offer['scripts_condition_match'] ?? 'all' ),
												'conditions' => is_array( $current_offer['scripts_conditions'] ?? null ) ? $current_offer['scripts_conditions'] : array(),
												'can_edit'   => $can_edit_offer_cs,
												'all_label'  => __( 'All Views of This Offer Funnel (Default)', 'funnelcrafts' ),
											)
										);
										?>
									</div>
								</div>

								<!-- Card 8B: Before Checkout (Top of Checkout Form) -->
								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_offer_before_code',
										'name'        => 'wcipc_before_checkout_code',
										'value'       => (string) ( $current_offer['before_checkout_code'] ?? '' ),
										'title'       => __( 'Before Checkout — Header Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( 'Top of Checkout Form', 'funnelcrafts' ),
										'description' => __( 'Renders directly at the top of this offer funnel’s checkout form. Paste landing page Hero HTML (<section>, <div>), WordPress [shortcodes] (e.g., slider or gallery shortcodes), <style> CSS, <script>, or bare CSS/JS. Set a Custom Checkout Form ID in 1. Products & Offer to link CTA buttons directly with #your-id.', 'funnelcrafts' ),
										'filename'    => 'before-checkout.html',
										'hook_pill'   => __( 'Top of Form', 'funnelcrafts' ),
										'status_hook' => 'before_checkout',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'style', 'script', 'section' ),
										'placeholder' => "<!-- Example: Top-of-Form Slider Shortcode, Landing Hero, CSS or Scripts -->\n[swiftslide id=\"49\"]\n<style>\n  /* Styles this offer landing page & checkout form */\n</style>",
										'tip'         => __( 'Tip: Supports WordPress [shortcodes] (like sliders/templates), HTML blocks, and <style>/<script> tags together. Wrap styles in <style>...</style> and scripts in <script>...</script> when mixing tags with HTML/shortcodes.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_offer_cs,
									)
								);
								?>

								<!-- Card 8C: After Checkout (Bottom of Checkout Form) -->
								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_offer_after_code',
										'name'        => 'wcipc_after_checkout_code',
										'value'       => (string) ( $current_offer['after_checkout_code'] ?? '' ),
										'title'       => __( 'After Checkout — Footer Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( 'Bottom of Checkout Form', 'funnelcrafts' ),
										'description' => __( 'Renders directly at the bottom of this offer funnel’s checkout form. Ideal for customer reviews, FAQ/guarantee sections, WordPress [shortcodes], landing page footer, custom CSS, and deferred JavaScript.', 'funnelcrafts' ),
										'filename'    => 'after-checkout.html',
										'hook_pill'   => __( 'Bottom of Form', 'funnelcrafts' ),
										'status_hook' => 'after_checkout',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'style', 'script', 'section', 'noscript' ),
										'placeholder' => "<!-- Example: Bottom-of-Form Reviews, Shortcodes, FAQ, Custom CSS or Scripts -->\n<section class=\"wcipc-lp-reviews\">\n  <!-- Customer testimonials / guarantee / footer HTML -->\n</section>\n<script>\n  // Your bottom-of-form script here\n</script>",
										'tip'         => __( 'Tip: Supports WordPress [shortcodes] as well as HTML/CSS/JS. Bare CSS without <style> tags or bare JS without <script> tags is auto-wrapped cleanly for this funnel only.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_offer_cs,
									)
								);

								// Card 8D: Conditional Page Path / URL Rules for This Offer's Checkout Form
								$this->render_checkout_conditional_rules_section(
									array(
										'card_id'            => 'wcipc_offer_cond_rules_card',
										'title'              => __( 'Conditional Page Path / URL Rules — Checkout Form', 'funnelcrafts' ),
										'description'        => __( 'Add targeted Before & After Checkout script/CSS rules that fire only when the Page Path or Full URL matches conditions (e.g. Contains, Equals, Starts With, Ends With, Wildcard).', 'funnelcrafts' ),
										'empty_text'         => __( 'No conditional Page Path / URL rules added for this offer yet. Click "+ Add Conditional Script Rule" above to inject scripts conditionally on this checkout form.', 'funnelcrafts' ),
										'rules'              => isset( $current_offer['scripts_conditional_rules'] ) && is_array( $current_offer['scripts_conditional_rules'] ) ? $current_offer['scripts_conditional_rules'] : array(),
										'rules_name'         => 'wcipc_offer_scripts_rules',
										'id_prefix'          => 'wcipc_offer_cond_rule',
										'can_edit'           => $can_edit_offer_cs,
										'max_kb'             => 200,
										'before_heading'     => __( '2. Before Checkout Form — Header / Top Scripts & CSS', 'funnelcrafts' ),
										'before_hook_pill'   => __( 'Top of Form', 'funnelcrafts' ),
										'before_status_hook' => 'before_checkout (conditional)',
										'before_snippets'    => array( 'style', 'script', 'section' ),
										'after_heading'      => __( '3. After Checkout Form — Footer / Bottom Scripts & CSS', 'funnelcrafts' ),
										'after_hook_pill'    => __( 'Bottom of Form', 'funnelcrafts' ),
										'after_status_hook'  => 'after_checkout (conditional)',
										'after_snippets'     => array( 'script', 'style', 'section', 'noscript' ),
									)
								);
								?>
							</div>
						</div>

							</div><!-- /.wcipc-editor-main -->
						</div><!-- /.wcipc-editor-shell -->

						<!-- STICKY BOTTOM SAVE ACTION BAR -->
						<div class="wcipc-bottom-bar">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ); ?>" class="wcipc-btn wcipc-btn--secondary">
								&larr; <?php esc_html_e( 'Back to All Offers', 'funnelcrafts' ); ?>
							</a>
							<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
								<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'All 8 tabs save together for this offer.', 'funnelcrafts' ); ?></span>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php echo $is_editing ? esc_html__( 'Save All Changes to This Offer', 'funnelcrafts' ) : esc_html__( 'Save Offer & Generate Page', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</div>
					</div>
				</form>

			<?php else : ?>
				<!-- ================================================================ -->
				<!-- GLOBAL TOP BAR (FOR OFFERS LIST, GLOBAL PRESET & LOCKED VIEWS)   -->
				<!-- ================================================================ -->
				<header class="wcipc-nav">
					<div class="wcipc-nav-left">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ); ?>" class="wcipc-brand">
							<img src="<?php echo esc_url( $logo_url ); ?>" alt="FunnelCrafts" class="wcipc-brand-logo" width="32" height="32">
							<span class="wcipc-brand-name"><?php esc_html_e( 'FunnelCrafts', 'funnelcrafts' ); ?></span>
							<span class="wcipc-pro-tag">PRO</span>
						</a>

						<?php if ( $is_active ) : ?>
							<span class="wcipc-nav-divider" aria-hidden="true"></span>
							<?php
							$sp_nav_opts     = class_exists( 'WCIPC_Single_Product' ) ? WCIPC_Single_Product::get_settings() : array();
							$sp_nav_enabled  = ! empty( $sp_nav_opts['enabled'] ) || ! empty( $sp_nav_opts['slide_gallery_images'] );
							$cat_nav_opts    = class_exists( 'WCIPC_Catalog' ) ? WCIPC_Catalog::get_settings() : array();
							$cat_nav_enabled = ! empty( $cat_nav_opts['enabled'] ) || ! empty( $cat_nav_opts['slide_gallery_images'] );
							$inc_pending_nav = class_exists( 'WCIPC_Incomplete_Orders' ) ? WCIPC_Incomplete_Orders::get_pending_count() : 0;
							$gp_nav_active   = class_exists( 'WCIPC_Pixel' ) && ( null !== WCIPC_Pixel::get_active_global_pixel() || null !== WCIPC_Pixel::get_active_global_tiktok_pixel() );
							$wcs_nav_active  = class_exists( 'WCIPC_Checkout_Customizer' ) && WCIPC_Checkout_Customizer::is_checkout_scripts_active_with_code();
							$cs_nav_active   = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::is_active_with_code();
							?>
							<nav class="wcipc-nav-links" aria-label="<?php esc_attr_e( 'Primary Navigation', 'funnelcrafts' ); ?>">
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--offers <?php echo 'list' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Offer Funnels', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
									<span><?php esc_html_e( 'Offers', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-count"><?php echo esc_html( $total_offers ); ?></span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=sliders' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--sliders <?php echo 'sliders' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Sliders Studio — Responsive Carousel Builder', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="2" y="4" width="20" height="16" rx="3"/><polyline points="9 10 7 12 9 14"/><polyline points="15 10 17 12 15 14"/></svg>
									<span><?php esc_html_e( 'Sliders', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-count"><?php echo esc_html( $total_sliders ); ?></span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=product_checkout' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--product <?php echo 'product_checkout' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Single Product Direct Checkout', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
									<span><?php esc_html_e( 'Product Checkout', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-status-pill <?php echo $sp_nav_enabled ? 'is-on' : 'is-off'; ?>">
										<?php echo $sp_nav_enabled ? esc_html__( 'ON', 'funnelcrafts' ) : esc_html__( 'OFF', 'funnelcrafts' ); ?>
									</span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=catalog' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--catalog <?php echo 'catalog' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Catalog & Category Page Customizer', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
									<span><?php esc_html_e( 'Catalog & Shop', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-status-pill <?php echo $cat_nav_enabled ? 'is-on' : 'is-off'; ?>">
										<?php echo $cat_nav_enabled ? esc_html__( 'ON', 'funnelcrafts' ) : esc_html__( 'OFF', 'funnelcrafts' ); ?>
									</span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=incomplete_orders' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--incomplete <?php echo 'incomplete_orders' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Incomplete Orders Recovery Studio', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
									<span><?php esc_html_e( 'Incomplete', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-count <?php echo $inc_pending_nav > 0 ? 'is-alert' : ''; ?>" id="wcipc-nav-inc-count"><?php echo esc_html( $inc_pending_nav ); ?></span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=meta_pixel' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--pixel <?php echo 'meta_pixel' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Global Pixel Setup (Meta & TikTok)', 'funnelcrafts' ); ?>">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M18.178 8c5.096 0 5.096 8 0 8-5.095 0-7.133-8-12.739-8-4.585 0-4.585 8 0 8 5.606 0 7.644-8 12.74-8z"/></svg>
									<span><?php esc_html_e( 'Pixel Setup', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-status-pill <?php echo $gp_nav_active ? 'is-on' : 'is-off'; ?>">
										<?php echo $gp_nav_active ? esc_html__( 'ON', 'funnelcrafts' ) : esc_html__( 'OFF', 'funnelcrafts' ); ?>
									</span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=checkout_scripts' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--checkout-scripts <?php echo 'checkout_scripts' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Standard WooCommerce Checkout Form Conditional Scripts', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="4" width="18" height="16" rx="2"/><polyline points="9 10 7 12 9 14"/><polyline points="15 10 17 12 15 14"/></svg>
									<span><?php esc_html_e( 'Checkout Scripts', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-status-pill <?php echo $wcs_nav_active ? 'is-on' : 'is-off'; ?>">
										<?php echo $wcs_nav_active ? esc_html__( 'ON', 'funnelcrafts' ) : esc_html__( 'OFF', 'funnelcrafts' ); ?>
									</span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=custom_scripts' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--scripts <?php echo 'custom_scripts' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Custom Header & Footer Scripts / CSS', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
									<span><?php esc_html_e( 'Header & Footer', 'funnelcrafts' ); ?></span>
									<span class="wcipc-nav-status-pill <?php echo $cs_nav_active ? 'is-on' : 'is-off'; ?>">
										<?php echo $cs_nav_active ? esc_html__( 'ON', 'funnelcrafts' ) : esc_html__( 'OFF', 'funnelcrafts' ); ?>
									</span>
								</a>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=protection' ) ); ?>" class="wcipc-nav-link wcipc-nav-link--protection <?php echo 'protection' === $mode ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Protection & General Settings', 'funnelcrafts' ); ?>">
									<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
									<span><?php esc_html_e( 'Protection', 'funnelcrafts' ); ?></span>
								</a>
							</nav>
						<?php endif; ?>
					</div>

					<div class="wcipc-nav-right">
						<span id="wcipc-global-dirty-pill" class="wcipc-dirty-pill wcipc-dirty-pill--topbar" aria-live="polite">
							<span class="wcipc-dirty-dot"></span>
							<span><?php esc_html_e( 'Unsaved', 'funnelcrafts' ); ?></span>
						</span>

						<div class="wcipc-topbar-more-wrap">
							<button
								type="button"
								id="wcipc-topbar-more-toggle"
								class="wcipc-topbar-more-btn <?php echo $is_active ? 'is-lic-active' : 'is-lic-inactive'; ?>"
								aria-haspopup="true"
								aria-expanded="false"
								aria-controls="wcipc-topbar-dropdown"
								title="<?php echo $is_active ? esc_attr__( 'License Active & Support', 'funnelcrafts' ) : esc_attr__( 'Activate License & Support', 'funnelcrafts' ); ?>"
							>
								<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
									<circle cx="12" cy="5" r="2"/>
									<circle cx="12" cy="12" r="2"/>
									<circle cx="12" cy="19" r="2"/>
								</svg>
								<span class="wcipc-more-status-dot" aria-hidden="true"></span>
							</button>

							<div id="wcipc-topbar-dropdown" class="wcipc-topbar-dropdown" role="menu" aria-hidden="true">
								<button type="button" id="wcipc-license-pill-toggle" class="wcipc-topbar-dd-item wcipc-topbar-dd-item--lic <?php echo $is_active ? 'is-active' : 'is-inactive'; ?>" role="menuitem" aria-expanded="<?php echo $license_expanded ? 'true' : 'false'; ?>">
									<span class="wcipc-dot"></span>
									<span class="wcipc-topbar-dd-text">
										<strong><?php echo $is_active ? esc_html__( 'License Active', 'funnelcrafts' ) : esc_html__( 'Activate License', 'funnelcrafts' ); ?></strong>
										<small><?php esc_html_e( 'Manage license key & domain', 'funnelcrafts' ); ?></small>
									</span>
								</button>

								<div class="wcipc-topbar-dd-sep" role="separator"></div>

								<a href="<?php echo esc_url( WCIPC_DEV_LINK ); ?>" target="_blank" rel="noopener noreferrer" class="wcipc-topbar-dd-item wcipc-topbar-dd-item--support" role="menuitem">
									<span class="wcipc-topbar-dd-wa-ico" aria-hidden="true">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/></svg>
									</span>
									<span class="wcipc-topbar-dd-text">
										<strong><?php esc_html_e( 'Support', 'funnelcrafts' ); ?></strong>
										<small><?php esc_html_e( 'WhatsApp priority support', 'funnelcrafts' ); ?></small>
									</span>
								</a>
							</div>
						</div>
					</div>
				</header>

				<div class="wcipc-shell">
					<?php $this->render_license_drawer( $license_data, $is_active, $current_domain, $license_expanded ); ?>

					<?php if ( 'sliders' === $mode ) :
						// ========================================================
						// VIEW: INTEGRATED SLIDERS STUDIO DIRECTORY (LICENSE-PROTECTED)
						// ========================================================
						$fc_published_sliders = 0;
						$fc_total_slides      = 0;
						$fc_slider_cards      = array();

						foreach ( $fc_slider_posts as $spost ) {
							$sid      = (int) $spost->ID;
							$slides   = class_exists( 'SwiftSlide_Sanitizer' ) ? SwiftSlide_Sanitizer::get_slider_slides( $sid ) : array();
							$settings = class_exists( 'SwiftSlide_Sanitizer' ) ? SwiftSlide_Sanitizer::get_slider_settings( $sid ) : array();
							$is_pub   = ( 'publish' === $spost->post_status );
							if ( $is_pub ) {
								$fc_published_sliders++;
							}
							$fc_total_slides += count( $slides );

							$d_ratio = ( 'custom' === ( $settings['desktop_aspect_ratio'] ?? '16:9' ) )
								? ( intval( $settings['desktop_custom_ratio_w'] ?? 16 ) . ':' . intval( $settings['desktop_custom_ratio_h'] ?? 9 ) )
								: (string) ( $settings['desktop_aspect_ratio'] ?? '16:9' );
							$m_ratio = ( 'custom' === ( $settings['mobile_aspect_ratio'] ?? '4:5' ) )
								? ( intval( $settings['mobile_custom_ratio_w'] ?? 4 ) . ':' . intval( $settings['mobile_custom_ratio_h'] ?? 5 ) )
								: (string) ( $settings['mobile_aspect_ratio'] ?? '4:5' );

							$fc_slider_cards[] = array(
								'id'            => $sid,
								'title'         => '' !== trim( (string) $spost->post_title ) ? $spost->post_title : sprintf( __( 'Untitled Slider #%d', 'funnelcrafts' ), $sid ),
								'status'        => $spost->post_status,
								'is_pub'        => $is_pub,
								'slides'        => $slides,
								'slide_count'   => count( $slides ),
								'd_cols'        => intval( $settings['desktop_slides_to_show'] ?? 3 ),
								'd_ratio'       => $d_ratio,
								'd_speed'       => intval( $settings['desktop_speed'] ?? 3500 ),
								'm_cols'        => max( 1, min( 2, intval( $settings['mobile_slides_to_show'] ?? 1 ) ) ),
								'm_ratio'       => $m_ratio,
								'm_speed'       => intval( $settings['mobile_speed'] ?? 3000 ),
								'shortcode'     => sprintf( '[funnelcrafts_slider id="%d"]', $sid ),
								'legacy_sc'     => sprintf( '[swiftslide id="%d"]', $sid ),
								'edit_url'      => admin_url( 'post.php?action=edit&post=' . $sid ),
								'export_url'    => wp_nonce_url(
									add_query_arg(
										array(
											'action'    => 'wcipc_export_slider',
											'slider_id' => $sid,
										),
										admin_url( 'admin-post.php' )
									),
									'wcipc_export_slider_' . $sid
								),
								'duplicate_url' => wp_nonce_url( admin_url( 'admin.php?action=swiftslide_duplicate&post=' . $sid ), 'swiftslide_duplicate_' . $sid ),
								'trash_url'     => get_delete_post_link( $sid ),
								'modified'      => get_the_modified_date( 'M j, Y', $spost ),
							);
						}
						$fc_new_slider_url = admin_url( 'post-new.php?post_type=' . SWIFTSLIDE_CPT );
						$fc_classic_url    = admin_url( 'edit.php?post_type=' . SWIFTSLIDE_CPT );
						?>
						<section class="fc-sliders-studio-dir">
							<?php if ( isset( $_GET['slider_imported'] ) ) : ?>
								<?php
								$imp_sid       = absint( $_GET['slider_imported'] );
								$imp_sl_slides = isset( $_GET['imported_slides'] ) ? absint( $_GET['imported_slides'] ) : 0;
								$imp_sl_imgs   = isset( $_GET['imported_images'] ) ? absint( $_GET['imported_images'] ) : 0;
								$imp_sl_sc     = $imp_sid > 0 ? sprintf( '[funnelcrafts_slider id="%d"]', $imp_sid ) : '';
								$imp_sl_edit   = $imp_sid > 0 ? admin_url( 'post.php?action=edit&post=' . $imp_sid ) : '';
								?>
								<div class="wcipc-banner wcipc-banner--success">
									<div class="wcipc-banner-left">
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
										<span>
											<?php
											printf(
												/* translators: 1: slider ID, 2: slides count, 3: synced images count */
												esc_html__( 'Slider #%1$d imported successfully! (%2$d slide(s) & %3$d image(s) synced with all Desktop & Mobile settings)', 'funnelcrafts' ),
												$imp_sid,
												$imp_sl_slides,
												$imp_sl_imgs
											);
											?>
										</span>
										<?php if ( '' !== $imp_sl_sc ) : ?>
											<code><?php echo esc_html( $imp_sl_sc ); ?></code>
										<?php endif; ?>
									</div>
									<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
										<?php if ( '' !== $imp_sl_edit ) : ?>
											<a href="<?php echo esc_url( $imp_sl_edit ); ?>" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm">
												<?php esc_html_e( 'Open Slider Studio', 'funnelcrafts' ); ?>
											</a>
										<?php endif; ?>
										<?php if ( '' !== $imp_sl_sc ) : ?>
											<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm fc-copy-slider-sc" data-shortcode="<?php echo esc_attr( $imp_sl_sc ); ?>">
												<span class="fc-copy-lbl"><?php esc_html_e( 'Copy Shortcode', 'funnelcrafts' ); ?></span>
											</button>
										<?php endif; ?>
									</div>
								</div>
							<?php endif; ?>

							<?php if ( isset( $_GET['slider_import_error'] ) ) : ?>
								<?php
								$sl_imp_err = (string) get_transient( 'fc_slider_import_error_' . get_current_user_id() );
								delete_transient( 'fc_slider_import_error_' . get_current_user_id() );
								?>
								<div class="wcipc-banner wcipc-banner--error">
									<div class="wcipc-banner-left">
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
										<span><?php echo esc_html( '' !== $sl_imp_err ? $sl_imp_err : __( 'Slider import failed. Please verify the JSON file and try again.', 'funnelcrafts' ) ); ?></span>
									</div>
								</div>
							<?php endif; ?>

							<div class="wcipc-page-header fc-sliders-page-header">
								<div>
									<div class="fc-eyebrow-badge">
										<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><rect x="2" y="4" width="20" height="16" rx="3"/><polyline points="9 10 7 12 9 14"/><polyline points="15 10 17 12 15 14"/></svg>
										<span><?php esc_html_e( 'Visual Carousel Engine', 'funnelcrafts' ); ?></span>
									</div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Sliders Studio', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Create ultra-smooth, center-aligned desktop & mobile sliders with independent aspect ratios, live visual previews, touch/hover controls, and Elementor widget support.', 'funnelcrafts' ); ?></p>
								</div>
								<div class="fc-sliders-head-actions">
									<button type="button" id="fc-open-slider-import-modal" class="wcipc-btn wcipc-btn--secondary fc-open-slider-import-trigger">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
										<span><?php esc_html_e( 'Import Slider', 'funnelcrafts' ); ?></span>
									</button>
									<a href="<?php echo esc_url( $fc_classic_url ); ?>" class="wcipc-btn wcipc-btn--secondary">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
										<span><?php esc_html_e( 'WP Table View', 'funnelcrafts' ); ?></span>
									</a>
									<a href="<?php echo esc_url( $fc_new_slider_url ); ?>" class="wcipc-btn wcipc-btn--primary">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
										<span><?php esc_html_e( 'Create New Slider', 'funnelcrafts' ); ?></span>
									</a>
								</div>
							</div>

							<!-- KPI Summary Strip -->
							<div class="fc-kpi-grid">
								<div class="fc-kpi-card">
									<span class="fc-kpi-label"><?php esc_html_e( 'Total Sliders', 'funnelcrafts' ); ?></span>
									<strong class="fc-kpi-val"><?php echo esc_html( $total_sliders ); ?></strong>
								</div>
								<div class="fc-kpi-card">
									<span class="fc-kpi-label"><?php esc_html_e( 'Published & Live', 'funnelcrafts' ); ?></span>
									<strong class="fc-kpi-val fc-kpi-val--emerald"><?php echo esc_html( $fc_published_sliders ); ?></strong>
								</div>
								<div class="fc-kpi-card">
									<span class="fc-kpi-label"><?php esc_html_e( 'Total Slides Managed', 'funnelcrafts' ); ?></span>
									<strong class="fc-kpi-val fc-kpi-val--indigo"><?php echo esc_html( $fc_total_slides ); ?></strong>
								</div>
								<div class="fc-kpi-card">
									<span class="fc-kpi-label"><?php esc_html_e( 'Embed Methods', 'funnelcrafts' ); ?></span>
									<strong class="fc-kpi-val fc-kpi-val--sm"><?php esc_html_e( 'Shortcode & Elementor', 'funnelcrafts' ); ?></strong>
								</div>
							</div>

							<?php if ( empty( $fc_slider_cards ) ) : ?>
								<div class="fc-sliders-empty-state">
									<div class="fc-sliders-empty-icon">
										<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="4" width="20" height="16" rx="3"/><circle cx="8.5" cy="10.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
									</div>
									<h2><?php esc_html_e( 'Build Your First High-Converting Product Slider', 'funnelcrafts' ); ?></h2>
									<p><?php esc_html_e( 'Showcase product angles, customer reviews, or before/after proofs inside any Offer Funnel landing page with frame-accurate right-to-left transitions and crisp mobile rendering.', 'funnelcrafts' ); ?></p>
									<div style="display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap;">
										<a href="<?php echo esc_url( $fc_new_slider_url ); ?>" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
											<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
											<span><?php esc_html_e( 'Launch Visual Slider Studio', 'funnelcrafts' ); ?></span>
										</a>
										<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--lg fc-open-slider-import-trigger">
											<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
											<span><?php esc_html_e( 'Import Slider (.json)', 'funnelcrafts' ); ?></span>
										</button>
									</div>
								</div>
							<?php else : ?>
								<div class="fc-sliders-toolbar">
									<div class="fc-search-wrap">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
										<input type="search" id="fc-sliders-search" class="fc-search-input" placeholder="<?php esc_attr_e( 'Filter sliders by name, ID, or aspect ratio…', 'funnelcrafts' ); ?>">
									</div>
									<span class="fc-compat-hint">
										<?php esc_html_e( 'Tip: Both [funnelcrafts_slider id="X"] and legacy [swiftslide id="X"] shortcodes work everywhere.', 'funnelcrafts' ); ?>
									</span>
								</div>

								<div class="fc-sliders-grid">
									<?php foreach ( $fc_slider_cards as $scard ) :
										$search_hay = $scard['title'] . ' #' . $scard['id'] . ' ' . $scard['d_ratio'] . ' ' . $scard['m_ratio'];
										?>
										<article class="fc-slider-card" data-search="<?php echo esc_attr( $search_hay ); ?>">
											<div class="fc-slider-card-media">
												<?php if ( ! empty( $scard['slides'] ) ) : ?>
													<div class="fc-slider-filmstrip">
														<?php foreach ( array_slice( $scard['slides'], 0, 4 ) as $sl ) : ?>
															<div class="fc-slider-thumb">
																<img src="<?php echo esc_url( $sl['thumb_url'] ); ?>" alt="<?php echo esc_attr( $sl['alt'] ); ?>" loading="lazy">
															</div>
														<?php endforeach; ?>
													</div>
												<?php else : ?>
													<div class="fc-slider-no-media">
														<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
														<span><?php esc_html_e( 'No slides added yet', 'funnelcrafts' ); ?></span>
													</div>
												<?php endif; ?>
												<span class="fc-slider-status-badge <?php echo $scard['is_pub'] ? 'is-live' : 'is-draft'; ?>">
													<?php echo $scard['is_pub'] ? esc_html__( 'Live', 'funnelcrafts' ) : esc_html( ucfirst( $scard['status'] ) ); ?>
												</span>
												<span class="fc-slider-count-chip">
													<?php
													printf(
														/* translators: %d: slide count */
														esc_html( _n( '%d slide', '%d slides', $scard['slide_count'], 'funnelcrafts' ) ),
														intval( $scard['slide_count'] )
													);
													?>
												</span>
											</div>

											<div class="fc-slider-card-body">
												<div class="fc-slider-card-top">
													<h3 class="fc-slider-card-title">
														<a href="<?php echo esc_url( $scard['edit_url'] ); ?>"><?php echo esc_html( $scard['title'] ); ?></a>
													</h3>
													<span class="fc-slider-id-pill">#<?php echo esc_html( $scard['id'] ); ?></span>
												</div>

												<div class="fc-slider-specs">
													<div class="fc-spec-pill">
														<span class="fc-spec-k"><?php esc_html_e( 'Desktop', 'funnelcrafts' ); ?></span>
														<span class="fc-spec-v"><?php echo esc_html( $scard['d_cols'] . ' up · ' . $scard['d_ratio'] . ' · ' . $scard['d_speed'] . 'ms' ); ?></span>
													</div>
													<div class="fc-spec-pill">
														<span class="fc-spec-k"><?php esc_html_e( 'Mobile', 'funnelcrafts' ); ?></span>
														<span class="fc-spec-v"><?php echo esc_html( $scard['m_cols'] . ' up · ' . $scard['m_ratio'] . ' · ' . $scard['m_speed'] . 'ms' ); ?></span>
													</div>
												</div>

												<div class="fc-slider-sc-row">
													<code class="fc-slider-sc-code" title="<?php echo esc_attr( $scard['shortcode'] ); ?>"><?php echo esc_html( $scard['shortcode'] ); ?></code>
													<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm fc-copy-slider-sc" data-shortcode="<?php echo esc_attr( $scard['shortcode'] ); ?>">
														<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
														<span class="fc-copy-lbl"><?php esc_html_e( 'Copy', 'funnelcrafts' ); ?></span>
													</button>
												</div>
											</div>

											<div class="fc-slider-card-footer">
												<a href="<?php echo esc_url( $scard['edit_url'] ); ?>" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm fc-slider-open-btn">
													<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
													<span><?php esc_html_e( 'Open Studio', 'funnelcrafts' ); ?></span>
												</a>
												<div class="fc-slider-foot-right">
													<a href="<?php echo esc_url( $scard['export_url'] ); ?>" class="fc-icon-action fc-export-slider-btn" data-slider-name="<?php echo esc_attr( $scard['title'] ); ?>" title="<?php esc_attr_e( 'Export Slider as JSON', 'funnelcrafts' ); ?>">
														<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
													</a>
													<a href="<?php echo esc_url( $scard['duplicate_url'] ); ?>" class="fc-icon-action" title="<?php esc_attr_e( 'Duplicate Slider', 'funnelcrafts' ); ?>">
														<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
													</a>
													<?php if ( ! empty( $scard['trash_url'] ) ) : ?>
														<a href="<?php echo esc_url( $scard['trash_url'] ); ?>" class="fc-icon-action fc-icon-action--danger" title="<?php esc_attr_e( 'Move to Trash', 'funnelcrafts' ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Move this slider to Trash?', 'funnelcrafts' ) ); ?>');">
															<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
														</a>
													<?php endif; ?>
												</div>
											</div>
										</article>
									<?php endforeach; ?>
								</div>
								<div id="fc-sliders-no-match" class="fc-sliders-no-match" style="display:none;">
									<?php esc_html_e( 'No sliders match your filter. Try a different keyword.', 'funnelcrafts' ); ?>
								</div>
							<?php endif; ?>
						</section>

					<?php elseif ( 'locked' === $mode ) : ?>
						<section class="wcipc-locked-card">
							<img src="<?php echo esc_url( $logo_url ); ?>" alt="FunnelCrafts">
							<h2><?php esc_html_e( 'Activate FunnelCrafts Pro', 'funnelcrafts' ); ?></h2>
							<p>
								<?php
								printf(
									/* translators: %s: store domain name */
									esc_html__( 'Send your store domain (%s) to receive your domain-paired license key and unlock unlimited Offer Funnels, Sliders Studio, Billing Builder, and Elementor Thank You Pages.', 'funnelcrafts' ),
									'<code>' . esc_html( $current_domain ) . '</code>'
								);
								?>
							</p>
							<a href="<?php echo esc_url( WCIPC_DEV_LINK ); ?>" target="_blank" rel="noopener noreferrer" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
								<?php esc_html_e( 'Get License Key on WhatsApp', 'funnelcrafts' ); ?>
							</a>
						</section>

					<?php elseif ( 'product_checkout' === $mode ) :
						// ========================================================
						// VIEW 3: PRODUCT PAGE DIRECT CHECKOUT SETTINGS STUDIO
						// ========================================================
						$sp             = WCIPC_Single_Product::get_settings();
						$sp_billing     = $sp['billing_fields'];
						$sp_rules       = isset( $sp['product_rules'] ) && is_array( $sp['product_rules'] ) ? $sp['product_rules'] : array();
						$sp_migrated    = ! empty( $sp['_migrated_legacy_fields'] );
						$sp_form_cols   = ( isset( $sp['form_columns'] ) && '2' === strval( $sp['form_columns'] ) ) ? '2' : '1';
						$sp_prod_cats   = get_terms(
							array(
								'taxonomy'   => 'product_cat',
								'hide_empty' => false,
							)
						);
						if ( is_wp_error( $sp_prod_cats ) || ! is_array( $sp_prod_cats ) ) {
							$sp_prod_cats = array();
						}
						$sp_ty_buttons  = $sp['thankyou_buttons'];
						$sp_wp_pages    = get_posts(
							array(
								'post_type'              => 'page',
								'post_status'            => array( 'publish', 'draft', 'private' ),
								'posts_per_page'         => 500,
								'no_found_rows'          => true,
								'update_post_meta_cache' => false,
								'update_post_term_cache' => false,
								'orderby'                => 'title',
								'order'                  => 'ASC',
							)
						);
						$sp_linked_ty   = intval( $sp['thankyou_page_id'] ?? 0 );
						$sp_ty_pg_ok    = ( $sp_linked_ty > 0 && 'publish' === get_post_status( $sp_linked_ty ) );
						$sp_ty_el_url   = $sp_ty_pg_ok
							? ( $has_elementor ? admin_url( 'post.php?post=' . $sp_linked_ty . '&action=elementor' ) : admin_url( 'post.php?post=' . $sp_linked_ty . '&action=edit' ) )
							: '';
						$sp_create_ty   = wp_nonce_url(
							add_query_arg( array( 'action' => 'wcipc_create_sp_thankyou_page' ), admin_url( 'admin-post.php' ) ),
							'wcipc_create_sp_ty_page'
						);

						uasort(
							$sp_billing,
							function ( $a, $b ) {
								return intval( $a['priority'] ?? 10 ) <=> intval( $b['priority'] ?? 10 );
							}
						);
						?>
						<?php if ( isset( $_GET['sp_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Product Page Direct Checkout settings saved! Visit any WooCommerce product page to see it live.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-sp-settings-form">
							<input type="hidden" name="action" value="wcipc_save_single_product_settings">
							<?php wp_nonce_field( 'wcipc_save_sp_settings_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Product Page Direct Checkout', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Convert every WooCommerce product page into an instant direct checkout page with rearrangeable fields, optional Size/Color selectors, Delivery Charge cards, and FunnelCrafts’s mobile-responsive Thank You page.', 'funnelcrafts' ); ?></p>
								</div>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>

							<div class="wcipc-stack">
								<!-- Card 1: Master Activation & Placement -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Activation & Product Page Display', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Automatically adds the current product to cart when visitors open any product page and renders the direct order form.', 'funnelcrafts' ); ?></p>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Direct Checkout on Product Pages', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_sp_enabled" name="wcipc_sp_enabled" value="1" <?php checked( ! empty( $sp['enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid" style="margin-bottom:18px;">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Hide Default "Add to Cart" Button', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Keeps variation dropdowns visible for variable products', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_sp_hide_atc" value="1" <?php checked( ! empty( $sp['hide_add_to_cart'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Show Compact Product & Price Bar', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Displays product thumbnail & live price at top of form', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_sp_show_product_bar" value="1" <?php checked( ! empty( $sp['show_product_bar'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Show Quantity Stepper (− / +)', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Lets shoppers change quantity live inside checkout box', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_sp_show_qty" value="1" <?php checked( ! empty( $sp['show_qty_control'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Simplify Order Review Box', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide "Your order", Subtotal row, COD box & privacy text', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_sp_simplify_order" value="1" <?php checked( ! empty( $sp['simplify_order_review'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile wcipc-toggle-tile--full">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Independent Blank Canvas Mode', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide your theme’s header, navbar, breadcrumbs, sidebar & footer on single product pages while preserving product media & direct checkout for a clean full-width funnel experience.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_sp_landing_canvas" name="wcipc_sp_landing_canvas" value="1" <?php checked( ! empty( $sp['landing_canvas'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_sp_placement"><?php esc_html_e( 'Checkout Form Placement on Product Page', 'funnelcrafts' ); ?></label>
												<select id="wcipc_sp_placement" name="wcipc_sp_placement" class="wcipc-select">
													<option value="after_add_to_cart" <?php selected( $sp['placement'], 'after_add_to_cart' ); ?>><?php esc_html_e( 'Inside Product Summary (Right Below Price / Variations)', 'funnelcrafts' ); ?></option>
													<option value="after_summary" <?php selected( $sp['placement'], 'after_summary' ); ?>><?php esc_html_e( 'Full Width Below Product Gallery & Summary', 'funnelcrafts' ); ?></option>
												</select>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_sp_form_heading"><?php esc_html_e( 'Checkout Form Heading', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_sp_form_heading" name="wcipc_sp_form_heading" class="wcipc-input wcipc-sp-live-input" value="<?php echo esc_attr( $sp['form_heading'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. অর্ডার করতে নিচের ফর্মটি পূরণ করুন', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label><?php esc_html_e( 'Desktop Form Column View (Mobile is always 1 column)', 'funnelcrafts' ); ?></label>
												<div class="wcipc-layout-picker wcipc-cols-picker">
													<label class="wcipc-layout-opt<?php echo '1' === $sp_form_cols ? ' is-active' : ''; ?>">
														<input type="radio" name="wcipc_sp_form_columns" value="1" <?php checked( $sp_form_cols, '1' ); ?>>
														<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="2"/><line x1="8" y1="10" x2="16" y2="10"/><line x1="8" y1="14" x2="16" y2="14"/></svg>
														<span><?php esc_html_e( '1 Column (Stacked)', 'funnelcrafts' ); ?></span>
													</label>
													<label class="wcipc-layout-opt<?php echo '2' === $sp_form_cols ? ' is-active' : ''; ?>">
														<input type="radio" name="wcipc_sp_form_columns" value="2" <?php checked( $sp_form_cols, '2' ); ?>>
														<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="8" height="16" rx="1.5"/><rect x="13" y="4" width="8" height="16" rx="1.5"/></svg>
														<span><?php esc_html_e( '2 Columns (Side-by-Side)', 'funnelcrafts' ); ?></span>
													</label>
												</div>
												<p class="wcipc-help"><?php esc_html_e( 'Selects whether desktop shoppers see a single stacked form or 2 columns (Billing Details on left, Order Summary & Button on right). Mobile view is always 1 column.', 'funnelcrafts' ); ?></p>
											</div>
										</div>
									</div>
								</div>

								<!-- Card 1B: SwiftSlide Product Gallery Media Slider -->
								<?php
								$this->render_gallery_slider_settings_card(
									array(
										'prefix'          => 'wcipc_sp_',
										'context'         => 'product',
										'settings'        => $sp,
										'title'           => __( 'Slide Product Gallery Images', 'funnelcrafts' ),
										'description'     => __( 'When ON and the product contains Gallery Images, applies SwiftSlide mobile-view functionality to slide all Gallery Images as global product media sliders.', 'funnelcrafts' ),
										'preview_title'   => __( 'Product Media Slider Preview', 'funnelcrafts' ),
										'allow_max_width' => true,
									)
								);
								?>

								<!-- Card 2: Rearrangeable Billing Information Fields + Delivery Charge Labels -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Billing Information Fields (Drag & Drop to Rearrange) & Delivery Labels', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Toggle "Keep" to enable or hide any standard WooCommerce billing field (Last Name, Email, City, District, Country, Address Line 2, etc.), drag rows to arrange order, and customize labels & widths.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-inner-table-box" style="margin-bottom:20px;">
											<table class="wcipc-table wcipc-table-sm" id="wcipc-sp-billing-table">
												<thead>
													<tr>
														<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
														<th style="width:66px;text-align:center;"><?php esc_html_e( 'Keep', 'funnelcrafts' ); ?></th>
														<th style="width:165px;"><?php esc_html_e( 'Billing Field', 'funnelcrafts' ); ?></th>
														<th><?php esc_html_e( 'Custom Label', 'funnelcrafts' ); ?></th>
														<th><?php esc_html_e( 'Placeholder', 'funnelcrafts' ); ?></th>
														<th style="width:76px;text-align:center;"><?php esc_html_e( 'Required', 'funnelcrafts' ); ?></th>
														<th style="width:120px;"><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></th>
														<th style="width:76px;"><?php esc_html_e( 'Order', 'funnelcrafts' ); ?></th>
													</tr>
												</thead>
												<tbody class="wcipc-sortable-tbody" data-sort-type="sp_billing">
													<?php foreach ( $sp_billing as $b_key => $b_cfg ) : ?>
														<tr class="wcipc-sp-billing-row" data-field-key="<?php echo esc_attr( $b_key ); ?>">
															<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
															<td style="text-align:center;">
																<label class="wcipc-switch">
																	<input type="checkbox" class="wcipc-sp-live-input wcipc-sp-b-enabled" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][enabled]" value="1" <?php checked( ! empty( $b_cfg['enabled'] ) ); ?>>
																	<span class="wcipc-switch-slider"></span>
																</label>
															</td>
															<td>
																<strong style="font-size:13px;color:var(--fk-text);"><?php echo esc_html( $b_cfg['title'] ); ?></strong><br>
																<code style="font-size:10.5px;color:#6b7280;background:#f3f4f6;padding:1px 5px;border-radius:4px;"><?php echo esc_html( $b_key ); ?></code>
															</td>
															<td>
																<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-b-label" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][label]" value="<?php echo esc_attr( $b_cfg['label'] ); ?>">
															</td>
															<td>
																<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-b-ph" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][placeholder]" value="<?php echo esc_attr( $b_cfg['placeholder'] ); ?>">
															</td>
															<td style="text-align:center;">
																<label class="wcipc-switch">
																	<input type="checkbox" class="wcipc-sp-live-input wcipc-sp-b-req" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][required]" value="1" <?php checked( ! empty( $b_cfg['required'] ) ); ?>>
																	<span class="wcipc-switch-slider"></span>
																</label>
															</td>
															<td>
																<select class="wcipc-select wcipc-sp-live-input wcipc-sp-b-width" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][width]">
																	<option value="full" <?php selected( $b_cfg['width'], 'full' ); ?>><?php esc_html_e( 'Full Width', 'funnelcrafts' ); ?></option>
																	<option value="half" <?php selected( $b_cfg['width'], 'half' ); ?>><?php esc_html_e( 'Half Width', 'funnelcrafts' ); ?></option>
																</select>
															</td>
															<td>
																<input type="number" class="wcipc-input wcipc-sp-live-input wcipc-sp-b-prio" name="wcipc_sp_billing[<?php echo esc_attr( $b_key ); ?>][priority]" value="<?php echo esc_attr( intval( $b_cfg['priority'] ) ); ?>">
															</td>
														</tr>
													<?php endforeach; ?>
												</tbody>
											</table>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_sp_label_shipping"><?php esc_html_e( 'Delivery Charge Selector Label', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_sp_label_shipping" name="wcipc_sp_label_shipping" class="wcipc-input wcipc-sp-live-input" value="<?php echo esc_attr( $sp['label_shipping'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. ডেলিভারি চার্জ নির্বাচন করুন', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_sp_label_product"><?php esc_html_e( 'Order Summary "Product" Label', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_sp_label_product" name="wcipc_sp_label_product" class="wcipc-input" value="<?php echo esc_attr( $sp['label_product'] ); ?>">
											</div>
											<div class="wcipc-field">
												<label for="wcipc_sp_label_total"><?php esc_html_e( 'Order Summary "Total" Label', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_sp_label_total" name="wcipc_sp_label_total" class="wcipc-input wcipc-sp-live-input" value="<?php echo esc_attr( $sp['label_total'] ); ?>">
											</div>
										</div>
									</div>
								</div>

								<!-- Card 3: Product-Specific Additional Fields Rules (Size, Color & Custom Selections) -->
								<div class="wcipc-settings-card" id="wcipc-sp-product-rules">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Additional Fields (Size, Color & Custom Selections — Product-Specific)', 'funnelcrafts' ); ?></h3>
											<p>
												<?php esc_html_e( 'Assign Size, Color, or Custom Selection fields ONLY to specific products (by searching Name/SKU, entering Product IDs, or picking Categories) — never globally across your store.', 'funnelcrafts' ); ?>
											</p>
										</div>
										<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
											<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm" id="wcipc-sp-add-rule-btn">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
												<span><?php esc_html_e( 'Add Product Field Rule', 'funnelcrafts' ); ?></span>
											</button>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<input type="hidden" name="wcipc_sp_rules_submitted" value="1">
										<template id="wcipc-sp-cat-options-tpl">
											<?php foreach ( $sp_prod_cats as $pcat ) : ?>
												<option value="<?php echo esc_attr( $pcat->term_id ); ?>"><?php echo esc_html( $pcat->name ); ?> (<?php echo intval( $pcat->count ); ?>)</option>
											<?php endforeach; ?>
										</template>
										<?php if ( $sp_migrated ) : ?>
											<div class="wcipc-banner wcipc-banner--warn" style="margin-bottom:14px;">
												<div class="wcipc-banner-left">
													<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
													<span><?php esc_html_e( 'Your previous global fields were migrated safely below. Switch their target from "All Products" to "Specific Product(s)" and save to restrict them to exact products.', 'funnelcrafts' ); ?></span>
												</div>
											</div>
										<?php endif; ?>

										<div id="wcipc-sp-rules-container" class="wcipc-sp-rules-container" data-next-rule-idx="<?php echo esc_attr( count( $sp_rules ) ); ?>">
											<?php if ( empty( $sp_rules ) ) : ?>
												<div class="wcipc-sp-rules-empty">
													<p><?php esc_html_e( 'No product-specific Size, Color, or Custom Selection rules added yet. Click "+ Add Product Field Rule" above to attach custom fields to specific product IDs or categories.', 'funnelcrafts' ); ?></p>
												</div>
											<?php else : ?>
												<?php foreach ( $sp_rules as $rule_idx => $rule ) : ?>
													<?php $this->render_sp_product_rule_card( $rule_idx, $rule, $sp_prod_cats ); ?>
												<?php endforeach; ?>
											<?php endif; ?>
										</div>

										<p class="wcipc-help" style="margin-top:12px;">
											<?php esc_html_e( 'Tip: Set both Size and Color to "Half Width" so they appear side-by-side cleanly on desktop, and enter comma-separated options like S, M, L, XL or ব্ল্যাক, স্কিন, ব্রাউন. Size, Color, and Color Note fields automatically sync to Dizara Order Sync API / SafeCommerce CRM.', 'funnelcrafts' ); ?>
										</p>
									</div>
								</div>

								<!-- Card 4: Direct Order Button, Colors & Live Mobile Preview -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Direct Order Button & Theme Colors', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Style the Direct Order button, accent colors, and optional Cash on Delivery note with live preview of your rearranged fields.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-btn-split">
											<div class="wcipc-form-grid">
												<div class="wcipc-field wcipc-field--full">
													<label class="wcipc-toggle-tile" style="margin-bottom:4px;">
														<span>
															<span class="wcipc-toggle-title"><?php esc_html_e( 'Cash on Delivery Note Above Button', 'funnelcrafts' ); ?></span>
															<span class="wcipc-toggle-sub"><?php esc_html_e( 'Optional trust message right above Direct Order button', 'funnelcrafts' ); ?></span>
														</span>
														<span class="wcipc-switch">
															<input type="checkbox" id="wcipc_sp_show_cod" name="wcipc_sp_show_cod" value="1" <?php checked( ! empty( $sp['show_cod_note'] ) ); ?>>
															<span class="wcipc-switch-slider"></span>
														</span>
													</label>
													<input type="text" id="wcipc_sp_cod_text" name="wcipc_sp_cod_text" class="wcipc-input wcipc-sp-live-input" value="<?php echo esc_attr( $sp['cod_note_text'] ); ?>">
												</div>

												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_sp_btn_text"><?php esc_html_e( 'Direct Order Button Text', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_btn_text" name="wcipc_sp_btn_text" class="wcipc-input wcipc-sp-live-input" value="<?php echo esc_attr( $sp['button_text'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. অর্ডার কনফার্ম করুন', 'funnelcrafts' ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_btn_size"><?php esc_html_e( 'Button Size', 'funnelcrafts' ); ?></label>
													<select id="wcipc_sp_btn_size" name="wcipc_sp_btn_size" class="wcipc-select wcipc-sp-live-input">
														<option value="small" <?php selected( $sp['button_size'], 'small' ); ?>><?php esc_html_e( 'Small (14px)', 'funnelcrafts' ); ?></option>
														<option value="medium" <?php selected( $sp['button_size'], 'medium' ); ?>><?php esc_html_e( 'Medium (16px)', 'funnelcrafts' ); ?></option>
														<option value="large" <?php selected( $sp['button_size'], 'large' ); ?>><?php esc_html_e( 'Large (18px)', 'funnelcrafts' ); ?></option>
														<option value="xlarge" <?php selected( $sp['button_size'], 'xlarge' ); ?>><?php esc_html_e( 'Extra Large (20px)', 'funnelcrafts' ); ?></option>
													</select>
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_btn_radius"><?php esc_html_e( 'Border Radius (px)', 'funnelcrafts' ); ?></label>
													<input type="number" id="wcipc_sp_btn_radius" name="wcipc_sp_btn_radius" class="wcipc-input wcipc-sp-live-input" min="0" max="50" value="<?php echo esc_attr( intval( $sp['button_border_radius'] ) ); ?>">
												</div>

												<div class="wcipc-field wcipc-field--full">
													<label class="wcipc-toggle-tile">
														<span>
															<span class="wcipc-toggle-title"><?php esc_html_e( 'Full Width Direct Order Button (100%)', 'funnelcrafts' ); ?></span>
															<span class="wcipc-toggle-sub"><?php esc_html_e( 'Recommended for mobile conversions', 'funnelcrafts' ); ?></span>
														</span>
														<span class="wcipc-switch">
															<input type="checkbox" id="wcipc_sp_btn_full_width" name="wcipc_sp_btn_full_width" value="1" <?php checked( ! empty( $sp['button_full_width'] ) ); ?>>
															<span class="wcipc-switch-slider"></span>
														</span>
													</label>
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_accent_color"><?php esc_html_e( 'Form & Delivery Card Accent Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_accent_color" name="wcipc_sp_accent_color" class="wcipc-sp-color-field" value="<?php echo esc_attr( $sp['accent_color'] ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_btn_bg_color"><?php esc_html_e( 'Button Background Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_btn_bg_color" name="wcipc_sp_btn_bg_color" class="wcipc-sp-color-field" value="<?php echo esc_attr( $sp['button_bg_color'] ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_btn_hover_color"><?php esc_html_e( 'Button Hover Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_btn_hover_color" name="wcipc_sp_btn_hover_color" class="wcipc-sp-color-field" value="<?php echo esc_attr( $sp['button_hover_color'] ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_btn_text_color"><?php esc_html_e( 'Button Text Color', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_btn_text_color" name="wcipc_sp_btn_text_color" class="wcipc-sp-color-field" value="<?php echo esc_attr( $sp['button_text_color'] ); ?>">
												</div>
											</div>

											<!-- Live Mobile Direct Checkout Preview (Dynamically Reflects Drag Order + Selected Product Rule!) -->
											<div class="wcipc-preview-device">
												<div class="wcipc-preview-eyebrow">
													<span><?php esc_html_e( 'Live Product Page Form Preview', 'funnelcrafts' ); ?></span>
													<span style="color:var(--fk-primary);">&#9679; <?php esc_html_e( 'Live Order', 'funnelcrafts' ); ?></span>
												</div>
												<div id="wcipc-sp-prev-rule-wrap" style="margin-bottom:8px;display:none;">
													<select id="wcipc-sp-prev-rule-select" class="wcipc-select" style="font-size:12px;height:32px;padding:4px 8px;"></select>
												</div>
												<div class="wcipc-preview-card">
													<div id="wcipc-sp-prev-heading" style="font-size:15px;font-weight:800;color:#0f172a;margin-bottom:12px;padding-bottom:8px;border-bottom:1px solid #f1f5f9;">
														<?php echo esc_html( $sp['form_heading'] ); ?>
													</div>

													<div id="wcipc-sp-prev-fields" class="wcipc-sp-prev-fields-grid"></div>

													<div style="margin:12px 0;">
														<div id="wcipc-sp-prev-lbl-ship" style="font-size:12.5px;font-weight:700;color:#334155;margin-bottom:7px;"><?php echo esc_html( $sp['label_shipping'] ); ?></div>
														<div class="wcipc-sp-prev-ship-card is-active" id="wcipc-sp-prev-ship-active" style="border-color:<?php echo esc_attr( $sp['accent_color'] ); ?>;">
															<span>&#9673; <?php esc_html_e( 'Inside Dhaka', 'funnelcrafts' ); ?></span>
															<strong>70.00৳</strong>
														</div>
														<div class="wcipc-sp-prev-ship-card">
															<span>&#9675; <?php esc_html_e( 'Outside Dhaka', 'funnelcrafts' ); ?></span>
															<strong>120.00৳</strong>
														</div>
													</div>

													<div class="wcipc-preview-total">
														<span id="wcipc-sp-prev-lbl-total"><?php echo esc_html( $sp['label_total'] ?: __( 'Total', 'funnelcrafts' ) ); ?></span>
														<span>620.00৳</span>
													</div>

													<div id="wcipc-sp-prev-cod" class="wcipc-preview-cod" style="<?php echo ( ! empty( $sp['show_cod_note'] ) && '' !== trim( (string) $sp['cod_note_text'] ) ) ? '' : 'display:none;'; ?>">
														<?php echo esc_html( $sp['cod_note_text'] ); ?>
													</div>

													<div style="text-align:center;">
														<button type="button" id="wcipc-sp-prev-btn" style="border:none;cursor:pointer;font-weight:700;box-shadow:0 4px 14px rgba(0,0,0,0.12);">
															<?php echo esc_html( $sp['button_text'] ?: __( 'Direct Order', 'funnelcrafts' ) ); ?>
														</button>
													</div>
												</div>
											</div>
										</div>
									</div>
								</div>

								<!-- Card 5: FunnelCrafts Offer Funnel Thank You Page for Single Product Orders -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Thank You Page (FunnelCrafts Offer Funnel Design)', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Replaces WordPress/WooCommerce’s plain default Thank You page with FunnelCrafts’s mobile-responsive Offer Funnel Thank You page—or link any custom Elementor Thank You page.', 'funnelcrafts' ); ?></p>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Use FunnelCrafts Custom Thank You Page', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_sp_ty_enabled" name="wcipc_sp_ty_enabled" value="1" <?php checked( ! empty( $sp['thankyou_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div id="wcipc-sp-ty-body" style="<?php echo ! empty( $sp['thankyou_enabled'] ) ? '' : 'display:none;'; ?>">
										<div class="wcipc-settings-card-body">
											<div style="margin-bottom:16px;">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Independent Blank Canvas Mode (Thank You Page)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'ON by default — hides your theme’s header, navbar, sidebar & footer on Product & Catalog Thank You pages while keeping Pixel tracking active.', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_sp_ty_canvas" name="wcipc_sp_ty_canvas" value="1" <?php checked( ! array_key_exists( 'thankyou_canvas', $sp ) || ! empty( $sp['thankyou_canvas'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-form-grid">
												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_sp_ty_page_id"><?php esc_html_e( 'Thank You Page Destination', 'funnelcrafts' ); ?></label>
													<div class="wcipc-page-selector-row">
														<select id="wcipc_sp_ty_page_id" name="wcipc_sp_ty_page_id" class="wcipc-select wcipc-page-select">
															<option value="0" <?php selected( $sp_linked_ty, 0 ); ?>>
																<?php esc_html_e( 'Built-in Responsive FunnelCrafts Thank You Page (Default — Same as Offer Funnels)', 'funnelcrafts' ); ?>
															</option>
															<?php foreach ( $sp_wp_pages as $pg ) : ?>
																<option value="<?php echo esc_attr( $pg->ID ); ?>" <?php selected( $sp_linked_ty, intval( $pg->ID ) ); ?>>
																	<?php echo esc_html( $pg->post_title ); ?> (ID: <?php echo esc_html( $pg->ID ); ?><?php echo 'draft' === $pg->post_status ? ' · ' . esc_html__( 'Draft', 'funnelcrafts' ) : ''; ?>)
																</option>
															<?php endforeach; ?>
														</select>

														<?php if ( $sp_ty_pg_ok ) : ?>
															<a href="<?php echo esc_url( $sp_ty_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple">
																<?php echo $has_elementor ? esc_html__( 'Edit with Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Thank You Page ↗', 'funnelcrafts' ); ?>
															</a>
														<?php else : ?>
															<a href="<?php echo esc_url( $sp_create_ty ); ?>" class="wcipc-btn wcipc-btn--purple">
																<?php echo $has_elementor ? esc_html__( 'Create & Edit with Elementor', 'funnelcrafts' ) : esc_html__( 'Create Custom Thank You Page', 'funnelcrafts' ); ?>
															</a>
														<?php endif; ?>
													</div>
													<p class="wcipc-help"><?php esc_html_e( 'Built-in mode displays our Offer Funnel Thank You card automatically on WooCommerce’s order-received URL while keeping Meta Pixel Purchase tracking intact.', 'funnelcrafts' ); ?></p>
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_ty_title"><?php esc_html_e( 'Thank You Heading', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_ty_title" name="wcipc_sp_ty_title" class="wcipc-input" value="<?php echo esc_attr( $sp['thankyou_title'] ); ?>">
												</div>

												<div class="wcipc-field">
													<label for="wcipc_sp_ty_subtitle"><?php esc_html_e( 'Subtitle (Optional)', 'funnelcrafts' ); ?></label>
													<input type="text" id="wcipc_sp_ty_subtitle" name="wcipc_sp_ty_subtitle" class="wcipc-input" value="<?php echo esc_attr( $sp['thankyou_subtitle'] ); ?>">
												</div>

												<div class="wcipc-field wcipc-field--full">
													<label for="wcipc_sp_ty_message"><?php esc_html_e( 'Custom Message (Before Order Summary)', 'funnelcrafts' ); ?></label>
													<textarea id="wcipc_sp_ty_message" name="wcipc_sp_ty_message" rows="3" class="wcipc-textarea"><?php echo esc_textarea( $sp['thankyou_message'] ); ?></textarea>
													<p class="wcipc-help">
														<?php esc_html_e( 'Dynamic placeholders:', 'funnelcrafts' ); ?>
														<code>{customer_name}</code>, <code>{order_number}</code>, <code>{order_total}</code>, <code>{phone}</code>
													</p>
												</div>
											</div>
										</div>

										<div class="wcipc-settings-card-head" style="border-top:1px solid #f1f5f9;">
											<div>
												<h3><?php esc_html_e( 'Custom Action Buttons (After Order Summary)', 'funnelcrafts' ); ?></h3>
												<p><?php esc_html_e( 'Add buttons like "Continue Shopping" or "WhatsApp Support" below the Order Summary.', 'funnelcrafts' ); ?></p>
											</div>
											<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" id="wcipc-sp-add-ty-btn">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
												<span><?php esc_html_e( 'Add Thank You Button', 'funnelcrafts' ); ?></span>
											</button>
										</div>

										<div class="wcipc-settings-card-body">
											<div class="wcipc-inner-table-box" style="margin-bottom:0;">
												<table class="wcipc-table wcipc-table-sm" id="wcipc-sp-ty-buttons-table">
													<thead>
														<tr>
															<th style="width:185px;"><?php esc_html_e( 'Button Text', 'funnelcrafts' ); ?></th>
															<th><?php esc_html_e( 'Button URL / Link', 'funnelcrafts' ); ?></th>
															<th style="width:110px;"><?php esc_html_e( 'Style', 'funnelcrafts' ); ?></th>
															<th style="width:90px;"><?php esc_html_e( 'Button Color', 'funnelcrafts' ); ?></th>
															<th style="width:90px;"><?php esc_html_e( 'Text Color', 'funnelcrafts' ); ?></th>
															<th style="width:78px;text-align:center;"><?php esc_html_e( 'New Tab', 'funnelcrafts' ); ?></th>
															<th style="width:86px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
														</tr>
													</thead>
													<tbody>
														<?php foreach ( $sp_ty_buttons as $sb_idx => $sbtn ) : ?>
															<tr class="wcipc-sp-ty-btn-row">
																<td><input type="text" class="wcipc-input" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][label]" value="<?php echo esc_attr( $sbtn['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Back to Shop', 'funnelcrafts' ); ?>"></td>
																<td><input type="text" class="wcipc-input" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][url]" value="<?php echo esc_attr( $sbtn['url'] ); ?>" placeholder="https://…"></td>
																<td>
																	<select class="wcipc-select" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][style]">
																		<option value="solid" <?php selected( $sbtn['style'] ?? 'solid', 'solid' ); ?>><?php esc_html_e( 'Solid', 'funnelcrafts' ); ?></option>
																		<option value="outline" <?php selected( $sbtn['style'] ?? 'solid', 'outline' ); ?>><?php esc_html_e( 'Outline', 'funnelcrafts' ); ?></option>
																	</select>
																</td>
																<td><input type="color" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][bg_color]" value="<?php echo esc_attr( $sbtn['bg_color'] ?? '#ea580c' ); ?>" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>
																<td><input type="color" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][text_color]" value="<?php echo esc_attr( $sbtn['text_color'] ?? '#ffffff' ); ?>" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>
																<td style="text-align:center;">
																	<label class="wcipc-switch">
																		<input type="checkbox" name="wcipc_sp_ty_buttons[<?php echo esc_attr( $sb_idx ); ?>][new_tab]" value="1" <?php checked( ! empty( $sbtn['new_tab'] ) ); ?>>
																		<span class="wcipc-switch-slider"></span>
																	</label>
																</td>
																<td><button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-ty-btn"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button></td>
															</tr>
														<?php endforeach; ?>
													</tbody>
												</table>
											</div>
										</div>
									</div>
								</div>

								<?php $can_edit_sp_cs = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit(); ?>
								<?php if ( ! $can_edit_sp_cs ) : ?>
									<div class="wcipc-banner wcipc-banner--warn">
										<div class="wcipc-banner-left">
											<span>
												<strong><?php esc_html_e( 'Read-Only Script Mode:', 'funnelcrafts' ); ?></strong>
												<?php esc_html_e( 'For WordPress security, only site Administrators with unfiltered_html capability can edit or save custom HTML/CSS/JS code.', 'funnelcrafts' ); ?>
											</span>
										</div>
									</div>
								<?php endif; ?>

								<!-- Card 6: Product Page Header, Footer & Before/After Script Controls -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Custom Header, Footer & Before/After Checkout Scripts', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Inject custom CSS, landing sections, tracking snippets, or scripts strictly on WooCommerce Single Product pages.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Enable Single Product Scripts & Custom CSS', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Turn OFF to pause single product scripts/CSS temporarily without deleting your snippets.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_sp_scripts_enabled" name="wcipc_sp_scripts_enabled" value="1" <?php checked( ! empty( $sp['scripts_enabled'] ) ); ?> <?php disabled( ! $can_edit_sp_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Skip Custom Code for Logged-in Administrators', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can preview your custom product scripts & CSS immediately.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_sp_scripts_exclude_admins" name="wcipc_sp_scripts_exclude_admins" value="1" <?php checked( ! empty( $sp['scripts_exclude_admins'] ) ); ?> <?php disabled( ! $can_edit_sp_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<?php
										$this->render_url_condition_builder(
											array(
												'show_mode'  => true,
												'mode_name'  => 'wcipc_sp_scripts_condition_mode',
												'match_name' => 'wcipc_sp_scripts_condition_match',
												'rows_name'  => 'wcipc_sp_scripts_conditions',
												'mode'       => (string) ( $sp['scripts_condition_mode'] ?? 'all' ),
												'match'      => (string) ( $sp['scripts_condition_match'] ?? 'all' ),
												'conditions' => is_array( $sp['scripts_conditions'] ?? null ) ? $sp['scripts_conditions'] : array(),
												'can_edit'   => $can_edit_sp_cs,
												'all_label'  => __( 'All Eligible Single Product Pages (Default)', 'funnelcrafts' ),
											)
										);
										?>
									</div>
								</div>

								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_sp_before_checkout_code',
										'name'        => 'wcipc_sp_before_checkout_code',
										'value'       => (string) ( $sp['before_checkout_code'] ?? '' ),
										'title'       => __( 'Header & Before Checkout — Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( '<head> & Top of Checkout', 'funnelcrafts' ),
										'description' => __( 'Pure <style>, <meta>, <link>, or <script> tags inject cleanly inside <head>. Visual HTML blocks (<section>, <div>) and WordPress [shortcodes] render directly above the product Direct Checkout form.', 'funnelcrafts' ),
										'filename'    => 'sp-before-checkout.html',
										'hook_pill'   => '<head> / Top of Form',
										'status_hook' => 'wp_head / before_checkout',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'placeholder' => "<!-- Example: Product Page Header Scripts / Custom CSS, Slider Shortcode or Top-of-Form Banner -->\n<style>\n  /* Styles for single product direct checkout pages */\n</style>\n<script>\n  // Your single product header script here\n</script>",
										'tip'         => __( 'Tip: Wrap styles in <style>...</style> and scripts in <script>...</script> when mixing tags with HTML or [shortcodes]. Bare CSS, JS, or standalone [shortcodes] are detected safely.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_sp_cs,
									)
								);

								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_sp_after_checkout_code',
										'name'        => 'wcipc_sp_after_checkout_code',
										'value'       => (string) ( $sp['after_checkout_code'] ?? '' ),
										'title'       => __( 'Footer & After Checkout — Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( '</body> & Bottom of Checkout', 'funnelcrafts' ),
										'description' => __( 'Scripts inject cleanly before </body> on single product pages, or render directly at the bottom of the product Direct Checkout form when paired with WordPress [shortcodes] or reviews/trust HTML.', 'funnelcrafts' ),
										'filename'    => 'sp-after-checkout.html',
										'hook_pill'   => '</body> / Bottom of Form',
										'status_hook' => 'wp_footer / after_checkout',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'script', 'style', 'section', 'noscript' ),
										'placeholder' => "<!-- Example: Product Page Footer Scripts or Bottom-of-Form Trust/FAQ Block -->\n<script>\n  document.addEventListener('DOMContentLoaded', function() {\n    // Runs on single product pages\n  });\n</script>",
										'tip'         => __( 'Tip: Bare JS without <script> tags or bare CSS without <style> tags is auto-wrapped safely for single product pages only.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_sp_cs,
									)
								);

								$this->render_checkout_conditional_rules_section(
									array(
										'card_id'            => 'wcipc_sp_cond_rules_card',
										'title'              => __( 'Conditional Page Path / URL Rules — Product Direct Checkout Form', 'funnelcrafts' ),
										'description'        => __( 'Create targeted rules to inject Header / Before Checkout and Footer / After Checkout scripts only on matching product page paths or URLs.', 'funnelcrafts' ),
										'empty_text'         => __( 'No conditional Page Path / URL script rules added yet. Click "+ Add Conditional Script Rule" above to target specific product URLs or query parameters.', 'funnelcrafts' ),
										'rules'              => isset( $sp['scripts_conditional_rules'] ) && is_array( $sp['scripts_conditional_rules'] ) ? $sp['scripts_conditional_rules'] : array(),
										'rules_name'         => 'wcipc_sp_scripts_rules',
										'id_prefix'          => 'wcipc_sp_cond_rule',
										'can_edit'           => $can_edit_sp_cs,
										'max_kb'             => 200,
										'before_heading'     => __( '2. Header & Before Checkout — Scripts & Custom CSS', 'funnelcrafts' ),
										'before_hook_pill'   => '<head> / Top of Form',
										'before_status_hook' => 'wp_head / before_checkout (conditional)',
										'before_snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'after_heading'      => __( '3. Footer & After Checkout — Scripts & Custom CSS', 'funnelcrafts' ),
										'after_hook_pill'    => '</body> / Bottom of Form',
										'after_status_hook'  => 'wp_footer / after_checkout (conditional)',
										'after_snippets'     => array( 'script', 'style', 'section', 'noscript' ),
									)
								);
								?>
							</div>

							<div class="wcipc-bottom-bar">
								<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Orders placed from product pages will automatically display your FunnelCrafts Thank You page with full Order Summary.', 'funnelcrafts' ); ?></span>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Product Checkout Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</form>

					<?php elseif ( 'protection' === $mode ) :
						// ========================================================
						// VIEW 4: BULLET-PROOF FAKE & DUPLICATE ORDER SHIELD
						// ========================================================
						$prot      = WCIPC_Protection::get_settings();
						$prot_logs = WCIPC_Protection::get_blocked_log();
						$clear_log_url = wp_nonce_url(
							admin_url( 'admin-post.php?action=wcipc_clear_protection_log' ),
							'wcipc_clear_prot_log_nonce'
						);
						?>
						<?php if ( isset( $_GET['prot_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Protection & general settings saved successfully.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php elseif ( isset( $_GET['prot_log_cleared'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Blocked attempts log cleared.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-protection-form">
							<input type="hidden" name="action" value="wcipc_save_protection_settings">
							<?php wp_nonce_field( 'wcipc_save_protection_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Protection & General Settings', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Multi-layer fake & duplicate COD order shield using signed browser cookies, database-backed 10-digit phone & IP cooldowns, Bangla/international phone normalization, and instant blocklists.', 'funnelcrafts' ); ?></p>
								</div>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Protection Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>

							<div class="wcipc-stack">
								<!-- Card 1: Protection Scope & Bullet-Proof Duplicate Order Cooldowns -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Duplicate Order Blocker (Browser Cookie + Phone DB + IP DB)', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Set cooldown times in minutes (enter 0 to disable a check). Reference: 60 = 1 hour, 1440 = 24 hours. Backed by both real WooCommerce order records and transients so cache flushes never bypass protection.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid" style="margin-bottom:18px;">
											<div class="wcipc-field">
												<label for="wcipc_prot_scope"><?php esc_html_e( 'Protection Coverage Scope', 'funnelcrafts' ); ?></label>
												<select id="wcipc_prot_scope" name="wcipc_prot_scope" class="wcipc-select">
													<option value="all_checkouts" <?php selected( $prot['scope'], 'all_checkouts' ); ?>><?php esc_html_e( 'All WooCommerce Checkouts Sitewide (Funnels, Product Checkout, Catalog, Standard & Blocks — Recommended)', 'funnelcrafts' ); ?></option>
													<option value="funnelcrafts_only" <?php selected( in_array( $prot['scope'], array( 'funnelcrafts_only', 'WocomPilot_only', 'funnelcraft_only' ), true ), true ); ?>><?php esc_html_e( 'FunnelCrafts Checkouts Only (Offer Funnels, Single Product & Catalog Direct)', 'funnelcrafts' ); ?></option>
												</select>
											</div>

											<div class="wcipc-field">
												<label class="wcipc-toggle-tile" style="height:100%;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Admin / Shop Manager Testing Bypass', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can test blocks immediately. Enable if you place test orders while logged in.', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_prot_bypass_admins" value="1" <?php checked( ! empty( $prot['bypass_admins'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_prot_cookie_mins"><?php esc_html_e( 'Browser Device Cookie Cooldown (Minutes)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_cookie_mins" name="wcipc_prot_cookie_mins" class="wcipc-input" min="0" max="43200" value="<?php echo esc_attr( intval( $prot['cookie_cooldown_mins'] ) ); ?>">
												<p class="wcipc-help"><?php esc_html_e( 'Default: 1440 (24 hrs). Signed HttpOnly cookie blocks repeat fake orders from the same browser even if phone number & IP change.', 'funnelcrafts' ); ?></p>
											</div>
											<div class="wcipc-field">
												<label for="wcipc_prot_msg_cookie"><?php esc_html_e( 'Browser Cookie Error Message', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_prot_msg_cookie" name="wcipc_prot_msg_cookie" class="wcipc-input" value="<?php echo esc_attr( $prot['msg_cookie'] ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_phone_mins"><?php esc_html_e( 'Phone Number Cooldown — Last 10 Digits (Minutes)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_phone_mins" name="wcipc_prot_phone_mins" class="wcipc-input" min="0" max="43200" value="<?php echo esc_attr( intval( $prot['phone_cooldown_mins'] ) ); ?>">
												<p class="wcipc-help"><?php esc_html_e( 'Default: 1440 (24 hrs). Matches normalized last 10 digits across real WooCommerce orders (catches 017..., +88017..., 17..., and Bangla ০১৭...).', 'funnelcrafts' ); ?></p>
											</div>
											<div class="wcipc-field">
												<label for="wcipc_prot_msg_phone"><?php esc_html_e( 'Phone Number Cooldown Error Message', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_prot_msg_phone" name="wcipc_prot_msg_phone" class="wcipc-input" value="<?php echo esc_attr( $prot['msg_phone'] ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_ip_mins"><?php esc_html_e( 'IP Address Cooldown (Minutes)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_ip_mins" name="wcipc_prot_ip_mins" class="wcipc-input" min="0" max="1440" value="<?php echo esc_attr( intval( $prot['ip_cooldown_mins'] ) ); ?>">
												<p class="wcipc-help"><?php esc_html_e( 'Default: 5 mins. Keep short (5–10 mins) so shoppers sharing mobile carrier IPs do not block each other.', 'funnelcrafts' ); ?></p>
											</div>
											<div class="wcipc-field">
												<label for="wcipc_prot_msg_ip"><?php esc_html_e( 'IP Address Cooldown Error Message', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_prot_msg_ip" name="wcipc_prot_msg_ip" class="wcipc-input" value="<?php echo esc_attr( $prot['msg_ip'] ); ?>">
											</div>
										</div>
									</div>
								</div>

								<!-- Card 2: Phone & IP Permanent Blocklists -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Permanent Phone Number & IP Blocklist', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Enter one entry per line (or comma-separated). Supports +880, 017..., Bangla digits (০১৭...), phone prefixes (01700*), IP wildcards (103.45.*), and IPv4 CIDR (192.0.2.0/24). You can also block with 1 click inside any WooCommerce Order.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_prot_blocked_phones"><?php esc_html_e( 'Blocked Mobile Numbers', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_prot_blocked_phones" name="wcipc_prot_blocked_phones" rows="5" class="wcipc-textarea" placeholder="017XXXXXXXX&#10;+88018XXXXXXXX&#10;01700*"><?php echo esc_textarea( $prot['blocked_phones'] ); ?></textarea>
											</div>
											<div class="wcipc-field">
												<label for="wcipc_prot_blocked_ips"><?php esc_html_e( 'Blocked IP Addresses', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_prot_blocked_ips" name="wcipc_prot_blocked_ips" rows="5" class="wcipc-textarea" placeholder="192.0.2.10&#10;198.51.100.*&#10;203.0.113.0/24"><?php echo esc_textarea( $prot['blocked_ips'] ); ?></textarea>
											</div>
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_prot_msg_blocked"><?php esc_html_e( 'Blocked Phone / IP / Bot Rejection Message', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_prot_msg_blocked" name="wcipc_prot_msg_blocked" class="wcipc-input" value="<?php echo esc_attr( $prot['msg_blocked'] ); ?>">
											</div>
										</div>
									</div>
								</div>

								<!-- Card 3: Anti-Bot, Fake Phone Validation, Rate Limit & Meta Pixel -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Phone Validation, Bot Traps, Rate Limiting & Pixel Tracking', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Additional anti-fraud layers to stop fake numbers, automated bot floods, and control Meta Pixel events.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid" style="margin-bottom:20px;">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Reject Fake / Junk Phone Numbers', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Blocks numbers under 8 digits, repeated digits (01700000000), and 12345678', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_reject_junk" value="1" <?php checked( ! empty( $prot['reject_junk_phones'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Strict Bangladesh Mobile Format (013–019)', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Active BTRC prefixes (013–019), exact 11 digits, auto-normalizes +880 & Bangla (০-৯), rejects 010/011/012 & spam patterns (01712121212, 01777777777)', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_validate_bd" value="1" <?php checked( ! empty( $prot['validate_bd_phone'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Honeypot & Submission Timer', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hidden trap field + signed timestamp rejecting instant bot submits', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_honeypot" value="1" <?php checked( ! empty( $prot['honeypot_enabled'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'IP & Phone Rolling Rate Limit', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Cap rapid repeat orders from the same IP or mobile number', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_rate_limit" value="1" <?php checked( ! empty( $prot['rate_limit_enabled'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Same-Product Duplicate Guard', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Extra guard blocking accidental double-clicks on the same product', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_dup_guard" value="1" <?php checked( ! empty( $prot['duplicate_guard_enabled'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Meta Pixel Standard Events', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Zero-duplicate ViewContent, InitiateCheckout, AddToCart, AddPaymentInfo & Purchase (respects WP Consent API)', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_prot_pixel_enabled" value="1" <?php checked( ! empty( $prot['pixel_enabled'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_prot_msg_invalid_phone"><?php esc_html_e( 'Invalid / Junk Phone Error Message', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_prot_msg_invalid_phone" name="wcipc_prot_msg_invalid_phone" class="wcipc-input" value="<?php echo esc_attr( $prot['msg_invalid_phone'] ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_min_secs"><?php esc_html_e( 'Minimum Submit Delay (Seconds)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_min_secs" name="wcipc_prot_min_secs" class="wcipc-input" min="0" max="30" value="<?php echo esc_attr( intval( $prot['min_submit_seconds'] ) ); ?>">
												<p class="wcipc-help"><?php esc_html_e( 'Default: 3 seconds. Submissions faster than this are rejected as bots.', 'funnelcrafts' ); ?></p>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_dup_mins"><?php esc_html_e( 'Same-Product Duplicate Window (Minutes)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_dup_mins" name="wcipc_prot_dup_mins" class="wcipc-input" min="1" max="1440" value="<?php echo esc_attr( intval( $prot['duplicate_window_mins'] ) ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_max_orders"><?php esc_html_e( 'Max Orders per IP / Phone', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_max_orders" name="wcipc_prot_max_orders" class="wcipc-input" min="1" max="50" value="<?php echo esc_attr( intval( $prot['rate_limit_max_orders'] ) ); ?>">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_prot_window_mins"><?php esc_html_e( 'Rate-Limit Window (Minutes)', 'funnelcrafts' ); ?></label>
												<input type="number" id="wcipc_prot_window_mins" name="wcipc_prot_window_mins" class="wcipc-input" min="1" max="1440" value="<?php echo esc_attr( intval( $prot['rate_limit_window_mins'] ) ); ?>">
											</div>
										</div>
									</div>
								</div>

								<!-- Card 4: Live Recent Blocked Attempts Log -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Recent Blocked Attempts Log', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Shows the latest 25 fake or duplicate checkout attempts stopped by FunnelCrafts Fraud Shield.', 'funnelcrafts' ); ?></p>
										</div>
										<?php if ( ! empty( $prot_logs ) ) : ?>
											<a href="<?php echo esc_url( $clear_log_url ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
												<?php esc_html_e( 'Clear Log', 'funnelcrafts' ); ?>
											</a>
										<?php endif; ?>
									</div>
									<div class="wcipc-settings-card-body">
										<?php if ( empty( $prot_logs ) ) : ?>
											<p class="wcipc-help" style="margin:0;"><?php esc_html_e( 'No blocked attempts recorded yet. When a fake, duplicate, or blocklisted order is stopped, it will appear here in real time.', 'funnelcrafts' ); ?></p>
										<?php else : ?>
											<div class="wcipc-inner-table-box" style="margin-bottom:0;">
												<table class="wcipc-table wcipc-table-sm">
													<thead>
														<tr>
															<th style="width:155px;"><?php esc_html_e( 'Time', 'funnelcrafts' ); ?></th>
															<th style="width:165px;"><?php esc_html_e( 'Rule Triggered', 'funnelcrafts' ); ?></th>
															<th><?php esc_html_e( 'Normalized Phone', 'funnelcrafts' ); ?></th>
															<th><?php esc_html_e( 'IP Address', 'funnelcrafts' ); ?></th>
															<th style="width:185px;"><?php esc_html_e( 'Quick Action', 'funnelcrafts' ); ?></th>
														</tr>
													</thead>
													<tbody>
														<?php foreach ( $prot_logs as $lg ) :
															$lg_ph   = (string) ( $lg['phone'] ?? '' );
															$lg_ip   = (string) ( $lg['ip'] ?? '' );
															$ph_blk  = '' !== $lg_ph && WCIPC_Protection::is_phone_blocked( $lg_ph, $prot['blocked_phones'] ?? '' );
															$ip_blk  = '' !== $lg_ip && WCIPC_Protection::is_ip_blocked( $lg_ip, $prot['blocked_ips'] ?? '' );
															$ret_url = admin_url( 'admin.php?page=wc-instant-checkout&view=protection&prot_updated=1' );
															?>
															<tr>
																<td><time class="wcipc-inc-local-time" data-utc-ts="<?php echo esc_attr( intval( $lg['time'] ?? 0 ) ); ?>"><?php echo esc_html( wp_date( 'M j, g:i A', intval( $lg['time'] ?? 0 ) ) ); ?></time></td>
																<td><span class="wcipc-chip wcipc-chip--amber"><?php echo esc_html( (string) ( $lg['reason'] ?? '' ) ); ?></span></td>
																<td><code><?php echo '' !== $lg_ph ? esc_html( $lg_ph ) : '—'; ?></code></td>
																<td><code><?php echo '' !== $lg_ip ? esc_html( $lg_ip ) : '—'; ?></code></td>
																<td>
																	<div style="display:flex;gap:6px;flex-wrap:wrap;">
																		<?php if ( '' !== $lg_ph && ! $ph_blk ) :
																			$q_ph = wp_nonce_url( add_query_arg( array( 'action' => 'wcipc_quick_block_entity', 'type' => 'phone', 'value' => $lg_ph, 'redirect' => $ret_url ), admin_url( 'admin-post.php' ) ), 'wcipc_quick_block_nonce' );
																			?>
																			<a href="<?php echo esc_url( $q_ph ); ?>" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm"><?php esc_html_e( 'Block Phone', 'funnelcrafts' ); ?></a>
																		<?php elseif ( $ph_blk ) : ?>
																			<span class="wcipc-chip wcipc-chip--slate"><?php esc_html_e( 'Phone Blocked', 'funnelcrafts' ); ?></span>
																		<?php endif; ?>
																		<?php if ( '' !== $lg_ip && '0.0.0.0' !== $lg_ip && ! $ip_blk ) :
																			$q_ip = wp_nonce_url( add_query_arg( array( 'action' => 'wcipc_quick_block_entity', 'type' => 'ip', 'value' => $lg_ip, 'redirect' => $ret_url ), admin_url( 'admin-post.php' ) ), 'wcipc_quick_block_nonce' );
																			?>
																			<a href="<?php echo esc_url( $q_ip ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm"><?php esc_html_e( 'Block IP', 'funnelcrafts' ); ?></a>
																		<?php elseif ( $ip_blk ) : ?>
																			<span class="wcipc-chip wcipc-chip--slate"><?php esc_html_e( 'IP Blocked', 'funnelcrafts' ); ?></span>
																		<?php endif; ?>
																	</div>
																</td>
															</tr>
														<?php endforeach; ?>
													</tbody>
												</table>
											</div>
										<?php endif; ?>
									</div>
								</div>

								<!-- Card 5: Data Governance & Security Hardening Tip -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Uninstall Data Cleanup & WordPress Security', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Control how FunnelCrafts cleans up its options if deleted from your site.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<label class="wcipc-toggle-tile" style="margin-bottom:14px;">
											<span>
												<span class="wcipc-toggle-title"><?php esc_html_e( 'Delete All FunnelCrafts Data on Uninstall', 'funnelcrafts' ); ?></span>
												<span class="wcipc-toggle-sub"><?php esc_html_e( 'Off by default. When enabled, deleting FunnelCrafts removes plugin options, transients, and FunnelCrafts metadata (never deletes WooCommerce orders, products, or pages).', 'funnelcrafts' ); ?></span>
											</span>
											<span class="wcipc-switch">
												<input type="checkbox" name="wcipc_prot_delete_uninstall" value="1" <?php checked( ! empty( $prot['delete_on_uninstall'] ) ); ?>>
												<span class="wcipc-switch-slider"></span>
											</span>
										</label>

										<div class="wcipc-banner wcipc-banner--warning" style="margin-bottom:0;">
											<div class="wcipc-banner-left">
												<span>
													<strong><?php esc_html_e( 'WordPress Security Tip:', 'funnelcrafts' ); ?></strong>
													<?php esc_html_e( 'To protect all installed plugins and themes from dashboard edits, add', 'funnelcrafts' ); ?>
													<code>define( 'DISALLOW_FILE_EDIT', true );</code>
													<?php esc_html_e( 'to your site’s wp-config.php file. Developers can also hook CAPTCHA verification via the', 'funnelcrafts' ); ?>
													<code>wcipc_verify_captcha</code>
													<?php esc_html_e( 'filter.', 'funnelcrafts' ); ?>
												</span>
											</div>
										</div>
									</div>
								</div>
							</div>

							<div class="wcipc-bottom-bar">
								<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Protection rules cover Offer Funnels, Single Product, Catalog Direct, Standard Checkout, and WooCommerce Checkout Blocks.', 'funnelcrafts' ); ?></span>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Protection Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</form>

					<?php elseif ( 'checkout_scripts' === $mode ) :
						// ========================================================
						// VIEW: STANDARD WOOCOMMERCE CHECKOUT FORM CONDITIONAL SCRIPTS
						// ========================================================
						$wcs          = WCIPC_Checkout_Customizer::get_checkout_scripts_settings();
						$can_edit_wcs = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit();
						?>
						<?php if ( isset( $_GET['checkout_scripts_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Checkout Form conditional scripts and rules saved cleanly.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( ! $can_edit_wcs ) : ?>
							<div class="wcipc-banner wcipc-banner--warning">
								<div class="wcipc-banner-left">
									<span>
										<strong><?php esc_html_e( 'Read-Only Script Mode:', 'funnelcrafts' ); ?></strong>
										<?php esc_html_e( 'For WordPress security, only site Administrators with unfiltered_html capability can edit or save Checkout Form scripts.', 'funnelcrafts' ); ?>
									</span>
								</div>
							</div>
						<?php endif; ?>

						<div class="wcipc-banner wcipc-banner--info" style="margin-bottom:16px;">
							<div class="wcipc-banner-left">
								<span>
									<strong><?php esc_html_e( 'All Checkout Forms Covered:', 'funnelcrafts' ); ?></strong>
									<?php esc_html_e( 'This page controls scripts for your Standard WooCommerce Checkout form (/checkout/, [woocommerce_checkout], and Checkout Block). Offer Funnels (Tab 8), Product Checkout, and Catalog & Shop each have their own Conditional Page Path / URL script rules inside their settings too.', 'funnelcrafts' ); ?>
								</span>
							</div>
						</div>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-checkout-scripts-form">
							<input type="hidden" name="action" value="wcipc_save_wc_checkout_scripts">
							<?php wp_nonce_field( 'wcipc_save_wc_checkout_scripts_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Checkout Form Scripts & Conditional Rules', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Inject custom scripts, HTML blocks, shortcodes, and CSS before or after the Standard WooCommerce Checkout form — either across all checkout visits or conditionally by Page Path / Full URL.', 'funnelcrafts' ); ?></p>
								</div>
								<?php if ( $can_edit_wcs ) : ?>
									<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
										<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
										<span><?php esc_html_e( 'Save Checkout Scripts', 'funnelcrafts' ); ?></span>
									</button>
								<?php endif; ?>
							</div>

							<div class="wcipc-stack">
								<!-- Card 1: Checkout Form Script Controls & URL Filter -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Checkout Form Script Controls & URL Filter', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Runs cleanly on WooCommerce Checkout pages & forms (supports Classic Checkout shortcode and Checkout Block). Offer Funnels, Single Product Checkout, and Catalog Direct Checkout manage their own scripts independently.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid" style="margin-bottom:16px;">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Enable Standard Checkout Form Scripts', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Turn OFF to pause all WooCommerce Checkout Form snippets & conditional rules temporarily.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_wc_cs_enabled" value="1" <?php checked( ! empty( $wcs['scripts_enabled'] ) ); ?> <?php disabled( ! $can_edit_wcs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Skip for Logged-in Administrators', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can verify your scripts immediately on /checkout/.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_wc_cs_exclude_admins" value="1" <?php checked( ! empty( $wcs['scripts_exclude_admins'] ) ); ?> <?php disabled( ! $can_edit_wcs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<?php
										$this->render_url_condition_builder(
											array(
												'show_mode'  => true,
												'title'      => __( 'Primary Checkout Scripts — Page Path / URL Filter', 'funnelcrafts' ),
												'mode_name'  => 'wcipc_wc_cs_condition_mode',
												'match_name' => 'wcipc_wc_cs_condition_match',
												'rows_name'  => 'wcipc_wc_cs_conditions',
												'mode'       => (string) ( $wcs['scripts_condition_mode'] ?? 'all' ),
												'match'      => (string) ( $wcs['scripts_condition_match'] ?? 'all' ),
												'conditions' => is_array( $wcs['scripts_conditions'] ?? null ) ? $wcs['scripts_conditions'] : array(),
												'can_edit'   => $can_edit_wcs,
												'all_label'  => __( 'All WooCommerce Checkout Form Visits (Default)', 'funnelcrafts' ),
											)
										);
										?>
									</div>
								</div>

								<!-- Card 2: Before Checkout Form -->
								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_wc_cs_before_code',
										'name'        => 'wcipc_wc_cs_before_code',
										'value'       => (string) ( $wcs['before_checkout_code'] ?? '' ),
										'title'       => __( 'Before Checkout Form — Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( '<head> / Before Form', 'funnelcrafts' ),
										'description' => __( 'Pure <style>, <meta>, <link>, or <script> tags inject cleanly inside <head>. Visual HTML blocks (<section>, <div>) and WordPress [shortcodes] render directly above the WooCommerce Checkout form.', 'funnelcrafts' ),
										'filename'    => 'checkout-before-form.html',
										'hook_pill'   => __( 'Before Form', 'funnelcrafts' ),
										'status_hook' => 'woocommerce_before_checkout_form',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'placeholder' => "<!-- Example: Trust Banner, Slider Shortcode or Scripts before Checkout Form -->\n<style>\n  /* Checkout form custom styles */\n</style>\n<script>\n  // Runs on WooCommerce checkout page\n</script>",
										'tip'         => __( 'Tip: Wrap styles in <style>...</style> and scripts in <script>...</script> when mixing tags with HTML or [shortcodes]. Bare CSS or JS is auto-wrapped cleanly.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_wcs,
									)
								);

								// Card 3: After Checkout Form
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_wc_cs_after_code',
										'name'        => 'wcipc_wc_cs_after_code',
										'value'       => (string) ( $wcs['after_checkout_code'] ?? '' ),
										'title'       => __( 'After Checkout Form — Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( 'After Form / </body>', 'funnelcrafts' ),
										'description' => __( 'Scripts inject cleanly before closing </body> on checkout pages, or render visual HTML blocks & WordPress [shortcodes] directly below the WooCommerce Checkout form.', 'funnelcrafts' ),
										'filename'    => 'checkout-after-form.html',
										'hook_pill'   => __( 'After Form', 'funnelcrafts' ),
										'status_hook' => 'woocommerce_after_checkout_form',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'script', 'style', 'section', 'noscript' ),
										'placeholder' => "<!-- Example: Post-form Scripts, Trust Badges or FAQ Block -->\n<script>\n  document.addEventListener('DOMContentLoaded', function() {\n    // Checkout form DOM script\n  });\n</script>",
										'tip'         => __( 'Tip: Supports Classic Checkout ([woocommerce_checkout]) and WooCommerce Block Checkout.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_wcs,
									)
								);

								// Card 4: Conditional Page Path / URL Rules — Checkout Form
								$this->render_checkout_conditional_rules_section(
									array(
										'card_id'            => 'wcipc_wc_cs_cond_rules_card',
										'title'              => __( 'Conditional Page Path / URL Rules — Checkout Form', 'funnelcrafts' ),
										'description'        => __( 'Add targeted rules to inject scripts/CSS into the WooCommerce Checkout form only when Page Path or Full URL matches conditions like Contains, Equals, Starts With, Ends With, or Wildcard (*).', 'funnelcrafts' ),
										'empty_text'         => __( 'No conditional checkout script rules added yet. Click "+ Add Conditional Script Rule" above to target specific checkout paths or URL query parameters.', 'funnelcrafts' ),
										'rules'              => isset( $wcs['scripts_conditional_rules'] ) && is_array( $wcs['scripts_conditional_rules'] ) ? $wcs['scripts_conditional_rules'] : array(),
										'rules_name'         => 'wcipc_wc_cs_rules',
										'id_prefix'          => 'wcipc_wc_cond_rule',
										'can_edit'           => $can_edit_wcs,
										'max_kb'             => 200,
										'before_heading'     => __( '2. Before Checkout Form — Header / Top Scripts & CSS', 'funnelcrafts' ),
										'before_hook_pill'   => '<head> / Before Form',
										'before_status_hook' => 'woocommerce_before_checkout_form',
										'before_snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'after_heading'      => __( '3. After Checkout Form — Footer / Bottom Scripts & CSS', 'funnelcrafts' ),
										'after_hook_pill'    => 'After Form / </body>',
										'after_status_hook'  => 'woocommerce_after_checkout_form',
										'after_snippets'     => array( 'script', 'style', 'section', 'noscript' ),
									)
								);
								?>
							</div>

							<?php if ( $can_edit_wcs ) : ?>
								<div class="wcipc-bottom-bar">
									<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Stored securely with autoload=no and executed only on WooCommerce Checkout forms.', 'funnelcrafts' ); ?></span>
									<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
										<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
										<span><?php esc_html_e( 'Save Checkout Scripts', 'funnelcrafts' ); ?></span>
									</button>
								</div>
							<?php endif; ?>
						</form>

					<?php elseif ( 'custom_scripts' === $mode ) :
						// ========================================================
						// VIEW 7: CUSTOM HEADER & FOOTER SCRIPTS / CSS INJECTION
						// ========================================================
						$cs          = WCIPC_Custom_Scripts::get_settings();
						$can_edit_cs = WCIPC_Custom_Scripts::current_user_can_edit();
						?>
						<?php if ( isset( $_GET['scripts_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Custom Header & Footer scripts saved and applied to your site.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( ! $can_edit_cs ) : ?>
							<div class="wcipc-banner wcipc-banner--warning">
								<div class="wcipc-banner-left">
									<span>
										<strong><?php esc_html_e( 'Read-Only Mode:', 'funnelcrafts' ); ?></strong>
										<?php esc_html_e( 'For WordPress security, only site Administrators with unfiltered_html capability can edit or save custom Header & Footer scripts.', 'funnelcrafts' ); ?>
									</span>
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-custom-scripts-form">
							<input type="hidden" name="action" value="wcipc_save_custom_scripts">
							<?php wp_nonce_field( 'wcipc_save_custom_scripts_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Header & Footer Scripts / CSS', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Inject custom JavaScript, tracking pixels, verification meta tags, and CSS directly into your site <head> and footer before </body> without editing theme files.', 'funnelcrafts' ); ?></p>
								</div>
								<?php if ( $can_edit_cs ) : ?>
									<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
										<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
										<span><?php esc_html_e( 'Save Header & Footer Code', 'funnelcrafts' ); ?></span>
									</button>
								<?php endif; ?>
							</div>

							<div class="wcipc-stack">
								<!-- Card 1: Injection Controls -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Injection Controls & Scope', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Control when and where your Header & Footer code runs. Automatically skipped inside wp-admin, AJAX, REST API, and Elementor editor/preview.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggle-grid" style="margin-bottom:16px;">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Enable Header & Footer Injection', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Turn OFF to pause all injected Header & Footer code temporarily without deleting your snippets.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_cs_enabled" value="1" <?php checked( ! empty( $cs['enabled'] ) ); ?> <?php disabled( ! $can_edit_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Skip for Logged-in Administrators', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can verify your scripts and CSS immediately. Enable to hide third-party trackers for admins.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_cs_exclude_admins" value="1" <?php checked( ! empty( $cs['exclude_admins'] ) ); ?> <?php disabled( ! $can_edit_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_cs_scope"><?php esc_html_e( 'Where to Run Injected Code', 'funnelcrafts' ); ?></label>
												<select id="wcipc_cs_scope" name="wcipc_cs_scope" class="wcipc-select" <?php disabled( ! $can_edit_cs ); ?>>
													<option value="sitewide" <?php selected( $cs['scope'], 'sitewide' ); ?>><?php esc_html_e( 'All Frontend Pages — Sitewide (Recommended)', 'funnelcrafts' ); ?></option>
													<option value="exclude_checkout" <?php selected( $cs['scope'], 'exclude_checkout' ); ?>><?php esc_html_e( 'All Pages EXCEPT Checkout & Thank You Pages', 'funnelcrafts' ); ?></option>
													<option value="funnels_only" <?php selected( $cs['scope'], 'funnels_only' ); ?>><?php esc_html_e( 'Only FunnelCrafts Funnel, Direct Checkout & Thank You Pages', 'funnelcrafts' ); ?></option>
												</select>
											</div>
										</div>
									</div>
								</div>

								<!-- Card 2: Header Scripts & CSS (<head>) -->
								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_cs_header_code',
										'name'        => 'wcipc_cs_header_code',
										'value'       => (string) ( $cs['header_code'] ?? '' ),
										'title'       => __( 'Header Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => '<head> · wp_head',
										'description' => __( 'Runs directly inside your site <head> section. Paste <script>, <style>, <link>, or <meta> tags (e.g., Google Tag Manager, Microsoft Clarity, Search Console verification, or custom CSS).', 'funnelcrafts' ),
										'filename'    => 'header-scripts.html',
										'hook_pill'   => '<head>',
										'status_hook' => 'wp_head',
										'lang_label'  => 'HTML / CSS / JS',
										'max_kb'      => 100,
										'snippets'    => array( 'style', 'script', 'meta' ),
										'placeholder' => "<!-- Example: Custom CSS or Head Script -->\n<style>\n  .my-custom-class { color: #ea580c; }\n</style>\n<script>\n  // Your header script here\n</script>",
										'tip'         => __( 'Tip: Wrap styles in <style>...</style> and scripts in <script>...</script> when mixing tags. If you paste bare CSS or bare JS without tags, FunnelCrafts automatically wraps it safely.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_cs,
									)
								);
								?>

								<!-- Card 3: Footer Scripts (before </body>) -->
								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_cs_footer_code',
										'name'        => 'wcipc_cs_footer_code',
										'value'       => (string) ( $cs['footer_code'] ?? '' ),
										'title'       => __( 'Footer Scripts', 'funnelcrafts' ),
										'hook_badge'  => '</body> · wp_footer',
										'description' => __( 'Runs directly in your site footer right before closing </body>. Ideal for live chat widgets (WhatsApp/Crisp/Tawk.to), deferred analytics, and DOM-ready JavaScript.', 'funnelcrafts' ),
										'filename'    => 'footer-scripts.html',
										'hook_pill'   => '</body>',
										'status_hook' => 'wp_footer',
										'lang_label'  => 'HTML / JS',
										'max_kb'      => 100,
										'snippets'    => array( 'script', 'noscript' ),
										'placeholder' => "<!-- Example: Footer Script or Chat Widget -->\n<script>\n  document.addEventListener('DOMContentLoaded', function() {\n    // Your footer script here\n  });\n</script>",
										'tip'         => __( 'Tip: Footer scripts load after page content for better Core Web Vitals & LCP speed. Bare JS without <script> tags is auto-wrapped safely.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_cs,
									)
								);
								?>
							</div>

							<?php if ( $can_edit_cs ) : ?>
								<div class="wcipc-bottom-bar">
									<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Stored securely with autoload=no and executed only on frontend pages (never inside wp-admin or Elementor editor).', 'funnelcrafts' ); ?></span>
									<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
										<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
										<span><?php esc_html_e( 'Save Header & Footer Code', 'funnelcrafts' ); ?></span>
									</button>
								</div>
							<?php endif; ?>
						</form>

					<?php elseif ( 'catalog' === $mode ) :
						// ========================================================
						// VIEW 5: PRODUCT CATALOG & CATEGORY PAGE CUSTOMIZER STUDIO
						// ========================================================
						$cat = WCIPC_Catalog::get_settings();
						?>
						<?php if ( isset( $_GET['cat_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Catalog & Category Page settings saved! Visit your Shop or Category page to view your live styling.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-catalog-form">
							<input type="hidden" name="action" value="wcipc_save_catalog_settings">
							<?php wp_nonce_field( 'wcipc_save_catalog_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Catalog & Category Page Customizer', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Convert Shop & Category "Add to Cart" buttons into Direct Checkout buttons and customize button text, colors, product title & price font sizes, and card appearance.', 'funnelcrafts' ); ?></p>
								</div>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Catalog Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>

							<div class="wcipc-stack">
								<!-- Card 1: Activation, Scope & Direct Checkout Behavior -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Activation & Direct Checkout Behavior', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Turn on to style WooCommerce Shop, Category, and product grid cards and convert Add to Cart into instant Direct Checkout.', 'funnelcrafts' ); ?></p>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Catalog & Category Customizer', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_cat_enabled" name="wcipc_cat_enabled" value="1" <?php checked( ! empty( $cat['enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid" style="margin-bottom:18px;">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Convert "Add to Cart" to Direct Checkout', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Replaces AJAX Add to Cart with instant direct order navigation', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_convert_direct" name="wcipc_cat_convert_direct" value="1" <?php checked( ! empty( $cat['convert_to_direct'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Use Single Product Checkout Form & Thank You Page', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Shows your exact FunnelCrafts Single Product checkout form & Thank You page for Catalog orders', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_use_sp_ui" name="wcipc_cat_use_sp_ui" value="1" <?php checked( ! empty( $cat['use_sp_checkout_thankyou'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Replace Existing Cart Items on Direct Click', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Recommended for single-product COD orders (keeps cart clean)', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_cat_replace_cart" value="1" <?php checked( ! empty( $cat['replace_cart'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Center Align Title, Price & Button', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Creates a clean, symmetrical mobile & desktop product grid', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_center_cards" class="wcipc-cat-live-input" name="wcipc_cat_center_cards" value="1" <?php checked( ! empty( $cat['center_align_cards'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Add Clean Card Border & Hover Shadow', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Wraps each catalog product in a crisp white bordered card', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_card_box" class="wcipc-cat-live-input" name="wcipc_cat_card_box" value="1" <?php checked( ! empty( $cat['card_box_style'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Independent Blank Canvas Mode', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hide your theme’s header, navbar, page title, sidebar & footer on Shop, Category & Catalog Direct Checkout pages for a clean full-width funnel experience.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_landing_canvas" name="wcipc_cat_landing_canvas" value="1" <?php checked( ! empty( $cat['landing_canvas'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_cat_btn_action"><?php esc_html_e( 'Direct Checkout Destination', 'funnelcrafts' ); ?></label>
												<select id="wcipc_cat_btn_action" name="wcipc_cat_btn_action" class="wcipc-select">
													<option value="checkout" <?php selected( $cat['button_action'], 'checkout' ); ?>><?php esc_html_e( 'Add Product & Redirect Straight to Checkout Page (Instant Buy Now)', 'funnelcrafts' ); ?></option>
													<option value="product_page" <?php selected( $cat['button_action'], 'product_page' ); ?>><?php esc_html_e( 'Go Directly to Product Page Direct Checkout Form', 'funnelcrafts' ); ?></option>
												</select>
												<p class="wcipc-help"><?php esc_html_e( 'Variable products always open the product page so shoppers can select size/color cleanly.', 'funnelcrafts' ); ?></p>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_cat_scope"><?php esc_html_e( 'Apply Customization On', 'funnelcrafts' ); ?></label>
												<select id="wcipc_cat_scope" name="wcipc_cat_scope" class="wcipc-select">
													<option value="all_grids" <?php selected( $cat['scope'], 'all_grids' ); ?>><?php esc_html_e( 'All Catalog Pages & Product Grids (Shop, Categories, Tags, Homepage Grids)', 'funnelcrafts' ); ?></option>
													<option value="archives_only" <?php selected( $cat['scope'], 'archives_only' ); ?>><?php esc_html_e( 'Shop, Category & Tag Archive Pages Only', 'funnelcrafts' ); ?></option>
												</select>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_cat_cols_desktop"><?php esc_html_e( 'Products Per Row — Desktop Grid', 'funnelcrafts' ); ?></label>
												<select id="wcipc_cat_cols_desktop" name="wcipc_cat_cols_desktop" class="wcipc-select wcipc-cat-live-input">
													<option value="0" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 0 ); ?>><?php esc_html_e( 'Theme Default (Auto)', 'funnelcrafts' ); ?></option>
													<option value="2" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 2 ); ?>><?php esc_html_e( '2 Products Per Row', 'funnelcrafts' ); ?></option>
													<option value="3" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 3 ); ?>><?php esc_html_e( '3 Products Per Row', 'funnelcrafts' ); ?></option>
													<option value="4" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 4 ); ?>><?php esc_html_e( '4 Products Per Row (Recommended)', 'funnelcrafts' ); ?></option>
													<option value="5" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 5 ); ?>><?php esc_html_e( '5 Products Per Row', 'funnelcrafts' ); ?></option>
													<option value="6" <?php selected( intval( $cat['grid_columns_desktop'] ?? 4 ), 6 ); ?>><?php esc_html_e( '6 Products Per Row', 'funnelcrafts' ); ?></option>
												</select>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_cat_cols_mobile"><?php esc_html_e( 'Products Per Row — Mobile Grid', 'funnelcrafts' ); ?></label>
												<select id="wcipc_cat_cols_mobile" name="wcipc_cat_cols_mobile" class="wcipc-select wcipc-cat-live-input">
													<option value="0" <?php selected( intval( $cat['grid_columns_mobile'] ?? 2 ), 0 ); ?>><?php esc_html_e( 'Theme Default (Auto)', 'funnelcrafts' ); ?></option>
													<option value="1" <?php selected( intval( $cat['grid_columns_mobile'] ?? 2 ), 1 ); ?>><?php esc_html_e( '1 Product Per Row', 'funnelcrafts' ); ?></option>
													<option value="2" <?php selected( intval( $cat['grid_columns_mobile'] ?? 2 ), 2 ); ?>><?php esc_html_e( '2 Products Per Row (Recommended)', 'funnelcrafts' ); ?></option>
													<option value="3" <?php selected( intval( $cat['grid_columns_mobile'] ?? 2 ), 3 ); ?>><?php esc_html_e( '3 Products Per Row', 'funnelcrafts' ); ?></option>
												</select>
											</div>
										</div>

										<div class="wcipc-banner wcipc-banner--success" style="margin-top:16px;margin-bottom:0;">
											<div class="wcipc-banner-left">
												<span>
													<strong><?php esc_html_e( 'Unified Checkout & Thank You Design:', 'funnelcrafts' ); ?></strong>
													<?php esc_html_e( 'Catalog & Category Direct Checkout automatically uses your Single Product billing fields, Size/Color selectors, Delivery Charge cards, Direct Order button, and FunnelCrafts Thank You page (works on both Classic & Block Checkout pages).', 'funnelcrafts' ); ?>
												</span>
											</div>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&view=product_checkout' ) ); ?>" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm">
												<?php esc_html_e( 'Customize Checkout & Thank You →', 'funnelcrafts' ); ?>
											</a>
										</div>
									</div>
								</div>

								<!-- Card 1B: SwiftSlide Catalog Product Gallery Media Slider -->
								<?php
								$this->render_gallery_slider_settings_card(
									array(
										'prefix'          => 'wcipc_cat_',
										'context'         => 'catalog',
										'settings'        => $cat,
										'title'           => __( 'Slide Product Gallery Images', 'funnelcrafts' ),
										'description'     => __( 'Turn ON to slide product Gallery Images inside Catalog, Shop, Category, and Product Grid cards using SwiftSlide mobile-view functionality.', 'funnelcrafts' ),
										'preview_title'   => __( 'Catalog Card Media Slider Preview', 'funnelcrafts' ),
										'allow_max_width' => false,
									)
								);
								?>

								<!-- Card 2: Direct Checkout Button, Title, Price & Live Shop Card Preview -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Button, Product Title, Price & Badge Design', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Customize button text, colors, typography, and desktop/mobile font sizes with real-time shop card preview.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-btn-split">
											<div class="wcipc-stack" style="gap:18px;">
												<!-- Section A: Direct Checkout Button -->
												<div>
													<h4 class="wcipc-cat-subhead"><?php esc_html_e( '1. Direct Checkout Button', 'funnelcrafts' ); ?></h4>
													<div class="wcipc-form-grid">
														<div class="wcipc-field">
															<label for="wcipc_cat_btn_text"><?php esc_html_e( 'Direct Button Text (Simple Products)', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_btn_text" name="wcipc_cat_btn_text" class="wcipc-input wcipc-cat-live-input" value="<?php echo esc_attr( $cat['button_text'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. অর্ডার করুন / Order Now', 'funnelcrafts' ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_var_btn_text"><?php esc_html_e( 'Button Text (Variable Products)', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_var_btn_text" name="wcipc_cat_var_btn_text" class="wcipc-input wcipc-cat-live-input" value="<?php echo esc_attr( $cat['variable_button_text'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. অপশন দেখুন / Select Options', 'funnelcrafts' ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_btn_bg"><?php esc_html_e( 'Button Background Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_btn_bg" name="wcipc_cat_btn_bg" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['button_bg_color'] ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_btn_hover_bg"><?php esc_html_e( 'Button Hover Background', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_btn_hover_bg" name="wcipc_cat_btn_hover_bg" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['button_hover_bg_color'] ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_btn_text_color"><?php esc_html_e( 'Button Text Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_btn_text_color" name="wcipc_cat_btn_text_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['button_text_color'] ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_btn_hover_text_color"><?php esc_html_e( 'Button Hover Text Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_btn_hover_text_color" name="wcipc_cat_btn_hover_text_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['button_hover_text_color'] ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_btn_font_size"><?php esc_html_e( 'Button Font Size (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_btn_font_size" name="wcipc_cat_btn_font_size" class="wcipc-input wcipc-cat-live-input" min="11" max="24" value="<?php echo esc_attr( intval( $cat['button_font_size'] ) ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_btn_weight"><?php esc_html_e( 'Button Font Weight', 'funnelcrafts' ); ?></label>
															<select id="wcipc_cat_btn_weight" name="wcipc_cat_btn_weight" class="wcipc-select wcipc-cat-live-input">
																<option value="500" <?php selected( $cat['button_font_weight'], '500' ); ?>><?php esc_html_e( 'Medium (500)', 'funnelcrafts' ); ?></option>
																<option value="600" <?php selected( $cat['button_font_weight'], '600' ); ?>><?php esc_html_e( 'Semi-Bold (600)', 'funnelcrafts' ); ?></option>
																<option value="700" <?php selected( $cat['button_font_weight'], '700' ); ?>><?php esc_html_e( 'Bold (700)', 'funnelcrafts' ); ?></option>
																<option value="800" <?php selected( $cat['button_font_weight'], '800' ); ?>><?php esc_html_e( 'Extra Bold (800)', 'funnelcrafts' ); ?></option>
															</select>
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_btn_pad_y"><?php esc_html_e( 'Button Vertical Padding (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_btn_pad_y" name="wcipc_cat_btn_pad_y" class="wcipc-input wcipc-cat-live-input" min="5" max="26" value="<?php echo esc_attr( intval( $cat['button_padding_y'] ) ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_btn_radius"><?php esc_html_e( 'Button Border Radius (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_btn_radius" name="wcipc_cat_btn_radius" class="wcipc-input wcipc-cat-live-input" min="0" max="50" value="<?php echo esc_attr( intval( $cat['button_border_radius'] ) ); ?>">
														</div>

														<div class="wcipc-field wcipc-field--full">
															<label class="wcipc-toggle-tile">
																<span>
																	<span class="wcipc-toggle-title"><?php esc_html_e( 'Full Width Button (100%)', 'funnelcrafts' ); ?></span>
																	<span class="wcipc-toggle-sub"><?php esc_html_e( 'Spans the full card width for higher mobile tap conversions', 'funnelcrafts' ); ?></span>
																</span>
																<span class="wcipc-switch">
																	<input type="checkbox" id="wcipc_cat_btn_full_width" class="wcipc-cat-live-input" name="wcipc_cat_btn_full_width" value="1" <?php checked( ! empty( $cat['button_full_width'] ) ); ?>>
																	<span class="wcipc-switch-slider"></span>
																</span>
															</label>
														</div>
													</div>
												</div>

												<hr style="border:none;border-top:1px solid #f1f5f9;margin:2px 0;">

												<!-- Section B: Product Title Typography & Colors -->
												<div>
													<h4 class="wcipc-cat-subhead"><?php esc_html_e( '2. Product Title Typography & Colors', 'funnelcrafts' ); ?></h4>
													<div class="wcipc-form-grid">
														<div class="wcipc-field">
															<label for="wcipc_cat_title_color"><?php esc_html_e( 'Title Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_title_color" name="wcipc_cat_title_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['title_color'] ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_title_hover_color"><?php esc_html_e( 'Title Hover Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_title_hover_color" name="wcipc_cat_title_hover_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['title_hover_color'] ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_title_size"><?php esc_html_e( 'Title Font Size — Desktop (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_title_size" name="wcipc_cat_title_size" class="wcipc-input wcipc-cat-live-input" min="11" max="34" value="<?php echo esc_attr( intval( $cat['title_font_size'] ) ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_title_size_mobile"><?php esc_html_e( 'Title Font Size — Mobile (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_title_size_mobile" name="wcipc_cat_title_size_mobile" class="wcipc-input wcipc-cat-live-input" min="10" max="28" value="<?php echo esc_attr( intval( $cat['title_font_size_mobile'] ) ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_title_weight"><?php esc_html_e( 'Title Font Weight', 'funnelcrafts' ); ?></label>
															<select id="wcipc_cat_title_weight" name="wcipc_cat_title_weight" class="wcipc-select wcipc-cat-live-input">
																<option value="400" <?php selected( $cat['title_font_weight'], '400' ); ?>><?php esc_html_e( 'Regular (400)', 'funnelcrafts' ); ?></option>
																<option value="500" <?php selected( $cat['title_font_weight'], '500' ); ?>><?php esc_html_e( 'Medium (500)', 'funnelcrafts' ); ?></option>
																<option value="600" <?php selected( $cat['title_font_weight'], '600' ); ?>><?php esc_html_e( 'Semi-Bold (600)', 'funnelcrafts' ); ?></option>
																<option value="700" <?php selected( $cat['title_font_weight'], '700' ); ?>><?php esc_html_e( 'Bold (700)', 'funnelcrafts' ); ?></option>
																<option value="800" <?php selected( $cat['title_font_weight'], '800' ); ?>><?php esc_html_e( 'Extra Bold (800)', 'funnelcrafts' ); ?></option>
															</select>
														</div>
														<div class="wcipc-field">
															<label class="wcipc-toggle-tile" style="height:100%;">
																<span>
																	<span class="wcipc-toggle-title"><?php esc_html_e( 'Clamp Title to 2 Lines', 'funnelcrafts' ); ?></span>
																	<span class="wcipc-toggle-sub"><?php esc_html_e( 'Keeps grid rows aligned evenly', 'funnelcrafts' ); ?></span>
																</span>
																<span class="wcipc-switch">
																	<input type="checkbox" id="wcipc_cat_title_clamp" class="wcipc-cat-live-input" name="wcipc_cat_title_clamp" value="1" <?php checked( ! empty( $cat['title_clamp_lines'] ) ); ?>>
																	<span class="wcipc-switch-slider"></span>
																</span>
															</label>
														</div>
													</div>
												</div>

												<hr style="border:none;border-top:1px solid #f1f5f9;margin:2px 0;">

												<!-- Section C: Product Price & Sale Badge -->
												<div>
													<h4 class="wcipc-cat-subhead"><?php esc_html_e( '3. Product Price, Sale Badge & Card Radius', 'funnelcrafts' ); ?></h4>
													<div class="wcipc-form-grid">
														<div class="wcipc-field">
															<label for="wcipc_cat_price_color"><?php esc_html_e( 'Price Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_price_color" name="wcipc_cat_price_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['price_color'] ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_price_old_color"><?php esc_html_e( 'Strikethrough Old Price Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_price_old_color" name="wcipc_cat_price_old_color" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['price_old_color'] ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_price_size"><?php esc_html_e( 'Price Font Size — Desktop (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_price_size" name="wcipc_cat_price_size" class="wcipc-input wcipc-cat-live-input" min="11" max="34" value="<?php echo esc_attr( intval( $cat['price_font_size'] ) ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_price_size_mobile"><?php esc_html_e( 'Price Font Size — Mobile (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_price_size_mobile" name="wcipc_cat_price_size_mobile" class="wcipc-input wcipc-cat-live-input" min="10" max="28" value="<?php echo esc_attr( intval( $cat['price_font_size_mobile'] ) ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_price_weight"><?php esc_html_e( 'Price Font Weight', 'funnelcrafts' ); ?></label>
															<select id="wcipc_cat_price_weight" name="wcipc_cat_price_weight" class="wcipc-select wcipc-cat-live-input">
																<option value="400" <?php selected( $cat['price_font_weight'], '400' ); ?>><?php esc_html_e( 'Regular (400)', 'funnelcrafts' ); ?></option>
																<option value="500" <?php selected( $cat['price_font_weight'], '500' ); ?>><?php esc_html_e( 'Medium (500)', 'funnelcrafts' ); ?></option>
																<option value="600" <?php selected( $cat['price_font_weight'], '600' ); ?>><?php esc_html_e( 'Semi-Bold (600)', 'funnelcrafts' ); ?></option>
																<option value="700" <?php selected( $cat['price_font_weight'], '700' ); ?>><?php esc_html_e( 'Bold (700)', 'funnelcrafts' ); ?></option>
																<option value="800" <?php selected( $cat['price_font_weight'], '800' ); ?>><?php esc_html_e( 'Extra Bold (800)', 'funnelcrafts' ); ?></option>
															</select>
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_card_radius"><?php esc_html_e( 'Card Border Radius (px)', 'funnelcrafts' ); ?></label>
															<input type="number" id="wcipc_cat_card_radius" name="wcipc_cat_card_radius" class="wcipc-input wcipc-cat-live-input" min="0" max="32" value="<?php echo esc_attr( intval( $cat['card_border_radius'] ) ); ?>">
														</div>

														<div class="wcipc-field">
															<label for="wcipc_cat_sale_bg"><?php esc_html_e( 'Sale Badge Background', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_sale_bg" name="wcipc_cat_sale_bg" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['sale_badge_bg'] ); ?>">
														</div>
														<div class="wcipc-field">
															<label for="wcipc_cat_sale_text"><?php esc_html_e( 'Sale Badge Text Color', 'funnelcrafts' ); ?></label>
															<input type="text" id="wcipc_cat_sale_text" name="wcipc_cat_sale_text" class="wcipc-cat-color-field" value="<?php echo esc_attr( $cat['sale_badge_text'] ); ?>">
														</div>
													</div>
												</div>
											</div>

											<!-- Live Shop & Category Grid Preview (Interactive Desktop & Mobile Per-Row Selector) -->
											<div class="wcipc-preview-device wcipc-cat-preview-device" id="wcipc-cat-preview-device">
												<div class="wcipc-preview-eyebrow">
													<span><?php esc_html_e( 'Live Catalog Card Preview', 'funnelcrafts' ); ?></span>
													<div class="wcipc-cat-prev-viewport-toggle">
														<button type="button" class="wcipc-cat-vp-btn is-active" data-vp="desktop"><?php esc_html_e( 'Desktop', 'funnelcrafts' ); ?></button>
														<button type="button" class="wcipc-cat-vp-btn" data-vp="mobile"><?php esc_html_e( 'Mobile', 'funnelcrafts' ); ?></button>
													</div>
												</div>

												<!-- Synced Device Grid Columns Bar -->
												<div class="wcipc-cat-grid-bar">
													<span class="wcipc-cat-grid-bar-label" id="wcipc-cat-grid-bar-label"><?php esc_html_e( 'Desktop Per Row:', 'funnelcrafts' ); ?></span>
													<div class="wcipc-cat-cols-pills" id="wcipc-cat-cols-pills-desktop">
														<button type="button" class="wcipc-cat-col-pill" data-device="desktop" data-cols="2">2</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="desktop" data-cols="3">3</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="desktop" data-cols="4">4</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="desktop" data-cols="5">5</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="desktop" data-cols="6">6</button>
													</div>
													<div class="wcipc-cat-cols-pills" id="wcipc-cat-cols-pills-mobile" style="display:none;">
														<button type="button" class="wcipc-cat-col-pill" data-device="mobile" data-cols="1">1</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="mobile" data-cols="2">2</button>
														<button type="button" class="wcipc-cat-col-pill" data-device="mobile" data-cols="3">3</button>
													</div>
												</div>

												<div class="wcipc-cat-prev-stage" id="wcipc-cat-prev-stage">
													<div class="wcipc-cat-prev-grid" id="wcipc-cat-prev-grid">
														<?php
														$preview_items = array(
															array( 'title' => __( 'Back Posture Bra — 2pc Combo', 'funnelcrafts' ), 'old' => '1,650৳', 'price' => '1,399৳', 'sale' => true, 'var' => false ),
															array( 'title' => __( 'Premium Cotton T-Shirt', 'funnelcrafts' ), 'old' => '', 'price' => '790৳', 'sale' => false, 'var' => true ),
															array( 'title' => __( 'Slimming Waist Trainer Belt', 'funnelcrafts' ), 'old' => '1,200৳', 'price' => '950৳', 'sale' => true, 'var' => false ),
															array( 'title' => __( 'Herbal Detox Foot Pad Pack', 'funnelcrafts' ), 'old' => '690৳', 'price' => '550৳', 'sale' => true, 'var' => false ),
															array( 'title' => __( 'Seamless Lift Sports Bra', 'funnelcrafts' ), 'old' => '', 'price' => '850৳', 'sale' => false, 'var' => true ),
															array( 'title' => __( 'Interactive Smart Toy Ball', 'funnelcrafts' ), 'old' => '750৳', 'price' => '590৳', 'sale' => true, 'var' => false ),
														);
														foreach ( $preview_items as $pi_idx => $pi ) :
															?>
															<div class="wcipc-cat-prev-card" data-card-index="<?php echo esc_attr( $pi_idx ); ?>">
																<div class="wcipc-cat-prev-img">
																	<?php if ( $pi['sale'] ) : ?>
																		<span class="wcipc-cat-prev-sale"><?php esc_html_e( 'Sale!', 'funnelcrafts' ); ?></span>
																	<?php endif; ?>
																	<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
																</div>
																<div class="wcipc-cat-prev-title"><?php echo esc_html( $pi['title'] ); ?></div>
																<div class="wcipc-cat-prev-price">
																	<?php if ( '' !== $pi['old'] ) : ?>
																		<del class="wcipc-cat-prev-del"><?php echo esc_html( $pi['old'] ); ?></del>
																	<?php endif; ?>
																	<span class="wcipc-cat-prev-ins"><?php echo esc_html( $pi['price'] ); ?></span>
																</div>
																<div class="wcipc-cat-prev-btn-wrap">
																	<button type="button" class="wcipc-cat-prev-btn <?php echo $pi['var'] ? 'wcipc-cat-prev-btn--var' : 'wcipc-cat-prev-btn--simple'; ?>">
																		<?php echo esc_html( $pi['var'] ? ( $cat['variable_button_text'] ?: ( $cat['button_text'] ?: 'Select Options' ) ) : ( $cat['button_text'] ?: 'Order Now' ) ); ?>
																	</button>
																</div>
															</div>
														<?php endforeach; ?>
													</div>
												</div>
												<p class="wcipc-help" style="margin-top:10px;text-align:center;">
													<?php esc_html_e( 'Select products per row for Desktop & Mobile above—changes apply live to both preview and storefront.', 'funnelcrafts' ); ?>
												</p>
											</div>
										</div>
									</div>
								</div>

								<?php $can_edit_cat_cs = class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::current_user_can_edit(); ?>
								<?php if ( ! $can_edit_cat_cs ) : ?>
									<div class="wcipc-banner wcipc-banner--warn">
										<div class="wcipc-banner-left">
											<span>
												<strong><?php esc_html_e( 'Read-Only Script Mode:', 'funnelcrafts' ); ?></strong>
												<?php esc_html_e( 'For WordPress security, only site Administrators with unfiltered_html capability can edit or save custom HTML/CSS/JS code.', 'funnelcrafts' ); ?>
											</span>
										</div>
									</div>
								<?php endif; ?>

								<!-- Card 3: Catalog & Category Header / Footer Script Controls -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div>
											<h3><?php esc_html_e( 'Catalog & Category Header / Footer Scripts / CSS', 'funnelcrafts' ); ?></h3>
											<p><?php esc_html_e( 'Inject custom CSS, promotional banners, tracking snippets, or scripts strictly on Shop, Category & Tag archive pages and Catalog Direct Checkout.', 'funnelcrafts' ); ?></p>
										</div>
									</div>
									<div class="wcipc-settings-card-body">
										<div class="wcipc-toggles-grid">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Enable Catalog & Category Scripts / Custom CSS', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Turn OFF to pause Shop & Category scripts/CSS temporarily without deleting your snippets.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_scripts_enabled" name="wcipc_cat_scripts_enabled" value="1" <?php checked( ! empty( $cat['scripts_enabled'] ) ); ?> <?php disabled( ! $can_edit_cat_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Skip Custom Code for Logged-in Administrators', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'OFF by default so you can verify your catalog CSS, banners & scripts immediately.', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" id="wcipc_cat_scripts_exclude_admins" name="wcipc_cat_scripts_exclude_admins" value="1" <?php checked( ! empty( $cat['scripts_exclude_admins'] ) ); ?> <?php disabled( ! $can_edit_cat_cs ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>

										<?php
										$this->render_url_condition_builder(
											array(
												'show_mode'  => true,
												'mode_name'  => 'wcipc_cat_scripts_condition_mode',
												'match_name' => 'wcipc_cat_scripts_condition_match',
												'rows_name'  => 'wcipc_cat_scripts_conditions',
												'mode'       => (string) ( $cat['scripts_condition_mode'] ?? 'all' ),
												'match'      => (string) ( $cat['scripts_condition_match'] ?? 'all' ),
												'conditions' => is_array( $cat['scripts_conditions'] ?? null ) ? $cat['scripts_conditions'] : array(),
												'can_edit'   => $can_edit_cat_cs,
												'all_label'  => __( 'All Active Catalog & Category Pages (Default)', 'funnelcrafts' ),
											)
										);
										?>
									</div>
								</div>

								<?php
								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_cat_header_code',
										'name'        => 'wcipc_cat_header_code',
										'value'       => (string) ( $cat['header_code'] ?? '' ),
										'title'       => __( 'Catalog Header Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( '<head> · Before Catalog', 'funnelcrafts' ),
										'description' => __( 'Pure <style>, <meta>, <link>, or <script> tags inject cleanly inside <head>. Visual HTML blocks (<section>, <div>) and WordPress [shortcodes] render above the product grid or Catalog Direct Checkout box.', 'funnelcrafts' ),
										'filename'    => 'catalog-header-scripts.html',
										'hook_pill'   => '<head> / Before Catalog',
										'status_hook' => 'wp_head / before_catalog',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'placeholder' => "<!-- Example: Shop / Category Page Header Script, Slider Shortcode or Custom Grid CSS -->\n<style>\n  /* Styles for Shop, Category & Catalog Direct Checkout */\n</style>\n<script>\n  // Your catalog header script here\n</script>",
										'tip'         => __( 'Tip: Wrap styles in <style>...</style> and scripts in <script>...</script> when mixing tags with HTML or [shortcodes]. Bare CSS, JS, or standalone [shortcodes] are handled safely.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_cat_cs,
									)
								);

								$this->render_collapsible_script_card(
									array(
										'id'          => 'wcipc_cat_footer_code',
										'name'        => 'wcipc_cat_footer_code',
										'value'       => (string) ( $cat['footer_code'] ?? '' ),
										'title'       => __( 'Catalog Footer Scripts & Custom CSS', 'funnelcrafts' ),
										'hook_badge'  => __( '</body> · After Catalog', 'funnelcrafts' ),
										'description' => __( 'Scripts inject cleanly before closing </body> on Shop/Category & Catalog Direct Checkout pages, or after the catalog grid/checkout box when paired with WordPress [shortcodes] or visual HTML.', 'funnelcrafts' ),
										'filename'    => 'catalog-footer-scripts.html',
										'hook_pill'   => '</body> / After Catalog',
										'status_hook' => 'wp_footer / after_catalog',
										'lang_label'  => 'HTML / Shortcode / CSS / JS',
										'max_kb'      => 200,
										'snippets'    => array( 'script', 'style', 'section', 'noscript' ),
										'placeholder' => "<!-- Example: Shop / Category Footer Script or Bottom Promo Banner -->\n<script>\n  document.addEventListener('DOMContentLoaded', function() {\n    // Runs on Shop, Category & Tag pages\n  });\n</script>",
										'tip'         => __( 'Tip: Bare JS without <script> tags or bare CSS without <style> tags is auto-wrapped cleanly for catalog & category pages only.', 'funnelcrafts' ),
										'can_edit'    => $can_edit_cat_cs,
									)
								);

								$this->render_checkout_conditional_rules_section(
									array(
										'card_id'            => 'wcipc_cat_cond_rules_card',
										'title'              => __( 'Conditional Page Path / URL Rules — Catalog & Direct Checkout', 'funnelcrafts' ),
										'description'        => __( 'Create targeted rules to inject Catalog / Archive / Direct Checkout Header & Footer scripts only when Page Path or Full URL matches conditions.', 'funnelcrafts' ),
										'empty_text'         => __( 'No conditional Page Path / URL script rules added for Catalog & Shop yet. Click "+ Add Conditional Script Rule" above to target specific categories or URLs.', 'funnelcrafts' ),
										'rules'              => isset( $cat['scripts_conditional_rules'] ) && is_array( $cat['scripts_conditional_rules'] ) ? $cat['scripts_conditional_rules'] : array(),
										'rules_name'         => 'wcipc_cat_scripts_rules',
										'id_prefix'          => 'wcipc_cat_cond_rule',
										'can_edit'           => $can_edit_cat_cs,
										'max_kb'             => 200,
										'before_heading'     => __( '2. Catalog Header / Before Direct Checkout — Scripts & CSS', 'funnelcrafts' ),
										'before_hook_pill'   => '<head> / Before Checkout',
										'before_status_hook' => 'wp_head / before_catalog (conditional)',
										'before_snippets'    => array( 'style', 'script', 'section', 'meta' ),
										'after_heading'      => __( '3. Catalog Footer / After Direct Checkout — Scripts & CSS', 'funnelcrafts' ),
										'after_hook_pill'    => '</body> / After Checkout',
										'after_status_hook'  => 'wp_footer / after_catalog (conditional)',
										'after_snippets'     => array( 'script', 'style', 'section', 'noscript' ),
									)
								);
								?>
							</div>

							<div class="wcipc-bottom-bar">
								<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Works with classic WooCommerce Shop/Category pages, Elementor grids, and WooCommerce Product Collection blocks.', 'funnelcrafts' ); ?></span>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Catalog Settings', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</form>

					<?php elseif ( 'incomplete_orders' === $mode ) :
						// ========================================================
						// VIEW 6: DEDICATED INCOMPLETE ORDERS RECOVERY STUDIO
						// ========================================================
						$inc_opts  = WCIPC_Incomplete_Orders::get_settings();
						$inc_stats = WCIPC_Incomplete_Orders::get_dashboard_stats();
						$inc_curr  = WCIPC_Incomplete_Orders::get_clean_currency_symbol();
						?>
						<?php if ( isset( $_GET['inc_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Incomplete order capture settings saved successfully.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<div class="wcipc-list-header">
							<div>
								<h1 class="wcipc-page-heading"><?php esc_html_e( 'Incomplete Orders Recovery Studio', 'funnelcrafts' ); ?></h1>
								<p class="wcipc-page-sub"><?php esc_html_e( 'Automatically capture partial checkouts in real time and recover lost sales with 1-tap Direct Call & WhatsApp Call buttons.', 'funnelcrafts' ); ?></p>
							</div>
							<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
								<button type="button" id="wcipc-inc-toggle-settings" class="wcipc-btn wcipc-btn--secondary">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
									<span><?php esc_html_e( 'Capture Settings', 'funnelcrafts' ); ?></span>
								</button>
								<button type="button" id="wcipc-inc-refresh" class="wcipc-btn wcipc-btn--primary">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
									<span><?php esc_html_e( 'Refresh Leads', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</div>

						<!-- Collapsible Capture Settings Panel -->
						<div id="wcipc-inc-settings-drawer" class="wcipc-settings-card" style="display:none;margin-bottom:18px;">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-inc-settings-form">
								<input type="hidden" name="action" value="wcipc_save_incomplete_settings">
								<?php wp_nonce_field( 'wcipc_save_incomplete_nonce' ); ?>
								<div class="wcipc-settings-card-head">
									<div>
										<h3><?php esc_html_e( 'Incomplete Order Capture & WhatsApp Recovery Settings', 'funnelcrafts' ); ?></h3>
										<p><?php esc_html_e( 'Control timer interval, deduplication window, pagination, auto-cleanup on order completion, and your default WhatsApp follow-up message.', 'funnelcrafts' ); ?></p>
									</div>
									<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Incomplete Order Capture', 'funnelcrafts' ); ?>">
										<input type="checkbox" name="wcipc_inc_enabled" value="1" <?php checked( ! empty( $inc_opts['enabled'] ) ); ?>>
										<span class="wcipc-switch-slider"></span>
									</label>
								</div>
								<div class="wcipc-settings-card-body">
									<div class="wcipc-form-grid">
										<div class="wcipc-field">
											<label for="wcipc_inc_delay"><?php esc_html_e( 'Auto-Capture Timer (Seconds)', 'funnelcrafts' ); ?></label>
											<input type="number" id="wcipc_inc_delay" name="wcipc_inc_delay" class="wcipc-input" min="3" max="600" value="<?php echo esc_attr( intval( $inc_opts['capture_delay'] ) ); ?>">
											<p class="wcipc-help"><?php esc_html_e( 'Default: 15s. Also captures immediately on phone blur or page exit.', 'funnelcrafts' ); ?></p>
										</div>
										<div class="wcipc-field">
											<label for="wcipc_inc_expiry"><?php esc_html_e( 'Same-Phone Deduplication Window (Seconds)', 'funnelcrafts' ); ?></label>
											<input type="number" id="wcipc_inc_expiry" name="wcipc_inc_expiry" class="wcipc-input" min="60" max="86400" value="<?php echo esc_attr( intval( $inc_opts['expiry_seconds'] ) ); ?>">
											<p class="wcipc-help"><?php esc_html_e( 'Default: 1800s (30 mins). Updates existing row instead of duplicating.', 'funnelcrafts' ); ?></p>
										</div>
										<div class="wcipc-field">
											<label for="wcipc_inc_per_page"><?php esc_html_e( 'Leads Per Page', 'funnelcrafts' ); ?></label>
											<input type="number" id="wcipc_inc_per_page" name="wcipc_inc_per_page" class="wcipc-input" min="5" max="100" value="<?php echo esc_attr( intval( $inc_opts['items_per_page'] ) ); ?>">
										</div>
										<div class="wcipc-field">
											<label class="wcipc-toggle-tile" style="height:100%;">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Auto-Remove When Order Completes', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Removes incomplete lead automatically once customer places real order', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_inc_auto_remove" value="1" <?php checked( ! empty( $inc_opts['auto_remove_completed'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>
										<div class="wcipc-field wcipc-field--full">
											<label class="wcipc-toggle-tile">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Capture Valid BD Mobile Numbers Only (013–019, 11 Digits)', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Ignores invalid lengths, wrong prefixes (010/011/012), fake spam patterns, and blocklisted numbers—keeps your lead list 100% callable', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_inc_only_valid_bd" value="1" <?php checked( ! empty( $inc_opts['only_valid_bd_phone'] ) ); ?>>
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>
										<div class="wcipc-field wcipc-field--full">
											<?php
											$dos_active   = function_exists( 'dos_get_incomplete_orders' ) || '1' === get_option( 'dos_sync_started', '' );
											$dos_running  = ( '1' === get_option( 'dos_sync_started', '0' ) );
											$shared_table = WCIPC_Incomplete_Orders::get_table_name();
											?>
											<div class="wcipc-banner <?php echo $dos_running ? 'wcipc-banner--success' : 'wcipc-banner--warning'; ?>" style="margin:0;">
												<div class="wcipc-banner-left">
													<span>
														<strong><?php esc_html_e( 'Connected CRM Sync Architecture:', 'funnelcrafts' ); ?></strong>
														<?php
														printf(
															/* translators: 1: database table name, 2: integration name, 3: sync status */
															esc_html__( 'Stores unique leads directly in %1$s (UTC timestamps) for %2$s. Status: %3$s.', 'funnelcrafts' ),
															'<code>' . esc_html( $shared_table ) . '</code>',
															'<code>/wp-json/dizara/v1/incomplete-orders</code>',
															$dos_running ? esc_html__( 'CRM Sync Running', 'funnelcrafts' ) : ( $dos_active ? esc_html__( 'CRM Plugin Installed (Click Start Order Sync in Order Sync API)', 'funnelcrafts' ) : esc_html__( 'Table Ready for CRM Connection', 'funnelcrafts' ) )
														);
														?>
													</span>
												</div>
											</div>
										</div>
										<div class="wcipc-field wcipc-field--full">
											<label for="wcipc_inc_wa_msg"><?php esc_html_e( 'WhatsApp Pre-Filled Follow-Up Message', 'funnelcrafts' ); ?></label>
											<textarea id="wcipc_inc_wa_msg" name="wcipc_inc_wa_msg" rows="2" class="wcipc-textarea"><?php echo esc_textarea( $inc_opts['wa_message_template'] ); ?></textarea>
											<p class="wcipc-help"><?php esc_html_e( 'Placeholders:', 'funnelcrafts' ); ?> <code>{name}</code>, <code>{product}</code></p>
										</div>
									</div>
									<div style="margin-top:14px;display:flex;justify-content:flex-end;">
										<button type="submit" class="wcipc-btn wcipc-btn--primary">
											<span><?php esc_html_e( 'Save Capture Settings', 'funnelcrafts' ); ?></span>
										</button>
									</div>
								</div>
							</form>
						</div>

						<!-- KPI Summary Strip (4 Live Cards) -->
						<div class="wcipc-inc-kpi-grid">
							<div class="wcipc-inc-kpi-card">
								<div class="wcipc-inc-kpi-icon wcipc-inc-kpi-icon--slate">
									<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
								</div>
								<div>
									<div class="wcipc-inc-kpi-label"><?php esc_html_e( 'Total Captured Leads', 'funnelcrafts' ); ?></div>
									<div class="wcipc-inc-kpi-value" id="wcipc-kpi-total"><?php echo esc_html( $inc_stats['total'] ); ?></div>
									<div class="wcipc-inc-kpi-sub"><span id="wcipc-kpi-today"><?php echo esc_html( $inc_stats['today'] ); ?></span> <?php esc_html_e( 'captured today', 'funnelcrafts' ); ?></div>
								</div>
							</div>

							<div class="wcipc-inc-kpi-card">
								<div class="wcipc-inc-kpi-icon wcipc-inc-kpi-icon--orange">
									<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
								</div>
								<div>
									<div class="wcipc-inc-kpi-label"><?php esc_html_e( 'Pending Follow-Up', 'funnelcrafts' ); ?></div>
									<div class="wcipc-inc-kpi-value" id="wcipc-kpi-incomplete"><?php echo esc_html( $inc_stats['incomplete'] ); ?></div>
									<div class="wcipc-inc-kpi-sub"><span id="wcipc-kpi-hold"><?php echo esc_html( $inc_stats['hold'] ); ?></span> <?php esc_html_e( 'on hold', 'funnelcrafts' ); ?></div>
								</div>
							</div>

							<div class="wcipc-inc-kpi-card">
								<div class="wcipc-inc-kpi-icon wcipc-inc-kpi-icon--green">
									<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
								</div>
								<div>
									<div class="wcipc-inc-kpi-label"><?php esc_html_e( 'Confirmed / Recovered', 'funnelcrafts' ); ?></div>
									<div class="wcipc-inc-kpi-value" id="wcipc-kpi-confirm"><?php echo esc_html( $inc_stats['confirm'] ); ?></div>
									<div class="wcipc-inc-kpi-sub" id="wcipc-kpi-recovered-val"><?php echo esc_html( $inc_stats['recovered_value_formatted'] ); ?> <?php esc_html_e( 'recovered', 'funnelcrafts' ); ?></div>
								</div>
							</div>

							<div class="wcipc-inc-kpi-card">
								<div class="wcipc-inc-kpi-icon wcipc-inc-kpi-icon--purple">
									<?php
									$inc_curr_len = function_exists( 'mb_strlen' ) ? mb_strlen( $inc_curr, 'UTF-8' ) : strlen( $inc_curr );
									if ( $inc_curr_len <= 2 ) :
										?>
										<span class="wcipc-inc-kpi-curr-glyph" aria-hidden="true"><?php echo esc_html( $inc_curr ); ?></span>
									<?php else : ?>
										<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/></svg>
									<?php endif; ?>
								</div>
								<div>
									<div class="wcipc-inc-kpi-label"><?php esc_html_e( 'Revenue Ready to Recover', 'funnelcrafts' ); ?></div>
									<div class="wcipc-inc-kpi-value wcipc-inc-kpi-value--money" id="wcipc-kpi-pending-val"><?php echo esc_html( $inc_stats['pending_value_formatted'] ); ?></div>
									<div class="wcipc-inc-kpi-sub"><?php esc_html_e( 'Active Incomplete + Hold carts', 'funnelcrafts' ); ?></div>
								</div>
							</div>
						</div>

						<!-- Main Leads Card with Filters, Status Tabs & Bulk Actions -->
						<div class="wcipc-settings-card" id="wcipc-inc-studio-card">
							<div class="wcipc-inc-toolbar">
								<!-- Status Quick-Filter Pills -->
								<div class="wcipc-inc-status-pills" role="tablist">
									<button type="button" class="wcipc-inc-status-pill is-active" data-status=""><?php esc_html_e( 'All', 'funnelcrafts' ); ?></button>
									<button type="button" class="wcipc-inc-status-pill" data-status="Incomplete"><?php esc_html_e( 'Incomplete', 'funnelcrafts' ); ?></button>
									<button type="button" class="wcipc-inc-status-pill" data-status="Hold"><?php esc_html_e( 'Hold', 'funnelcrafts' ); ?></button>
									<button type="button" class="wcipc-inc-status-pill" data-status="Confirm"><?php esc_html_e( 'Confirm', 'funnelcrafts' ); ?></button>
									<button type="button" class="wcipc-inc-status-pill" data-status="Reject"><?php esc_html_e( 'Reject', 'funnelcrafts' ); ?></button>
								</div>

								<!-- Search, Date Range & Bulk Export/Delete Controls -->
								<form id="wcipc-inc-filter-form" class="wcipc-inc-filter-row">
									<div class="wcipc-search-box" style="min-width:210px;flex:1;">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
										<input type="text" id="wcipc-inc-search" placeholder="<?php esc_attr_e( 'Search phone, name or address…', 'funnelcrafts' ); ?>">
									</div>
									<div class="wcipc-drp" id="wcipc-inc-drp">
										<input type="hidden" id="wcipc-inc-start-date" name="start_date" value="">
										<input type="hidden" id="wcipc-inc-end-date" name="end_date" value="">
										<button type="button" id="wcipc-inc-drp-trigger" class="wcipc-input wcipc-drp-trigger" aria-haspopup="dialog" aria-expanded="false" aria-label="<?php esc_attr_e( 'Select date range', 'funnelcrafts' ); ?>">
											<svg class="wcipc-drp-cal-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
											<span id="wcipc-inc-drp-label" class="wcipc-drp-label is-placeholder"><?php esc_html_e( 'Select date range', 'funnelcrafts' ); ?></span>
											<span id="wcipc-inc-drp-clear-inline" class="wcipc-drp-clear-inline" role="button" tabindex="0" aria-label="<?php esc_attr_e( 'Clear date range', 'funnelcrafts' ); ?>" style="display:none;">&times;</span>
										</button>
										<div id="wcipc-inc-drp-popover" class="wcipc-drp-popover" role="dialog" aria-label="<?php esc_attr_e( 'Date range calendar', 'funnelcrafts' ); ?>" style="display:none;">
											<div class="wcipc-drp-body">
												<div class="wcipc-drp-presets" aria-label="<?php esc_attr_e( 'Quick date presets', 'funnelcrafts' ); ?>">
													<button type="button" class="wcipc-drp-preset" data-preset="today"><?php esc_html_e( 'Today', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-drp-preset" data-preset="yesterday"><?php esc_html_e( 'Yesterday', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-drp-preset" data-preset="last7"><?php esc_html_e( 'Last 7 Days', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-drp-preset" data-preset="last30"><?php esc_html_e( 'Last 30 Days', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-drp-preset" data-preset="this_month"><?php esc_html_e( 'This Month', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-drp-preset" data-preset="last_month"><?php esc_html_e( 'Last Month', 'funnelcrafts' ); ?></button>
												</div>
												<div class="wcipc-drp-calendar">
													<div class="wcipc-drp-header">
														<button type="button" class="wcipc-drp-nav" id="wcipc-inc-drp-prev" aria-label="<?php esc_attr_e( 'Previous month', 'funnelcrafts' ); ?>">&lsaquo;</button>
														<span class="wcipc-drp-month-label" id="wcipc-inc-drp-month-label"></span>
														<button type="button" class="wcipc-drp-nav" id="wcipc-inc-drp-next" aria-label="<?php esc_attr_e( 'Next month', 'funnelcrafts' ); ?>">&rsaquo;</button>
													</div>
													<div class="wcipc-drp-weekdays" aria-hidden="true">
														<span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
													</div>
													<div class="wcipc-drp-days" id="wcipc-inc-drp-days"></div>
												</div>
											</div>
											<div class="wcipc-drp-footer">
												<span class="wcipc-drp-preview" id="wcipc-inc-drp-preview"><?php esc_html_e( 'Pick a start and end date', 'funnelcrafts' ); ?></span>
												<div class="wcipc-drp-actions">
													<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" id="wcipc-inc-drp-clear"><?php esc_html_e( 'Clear', 'funnelcrafts' ); ?></button>
													<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm" id="wcipc-inc-drp-apply"><?php esc_html_e( 'Apply', 'funnelcrafts' ); ?></button>
												</div>
											</div>
										</div>
									</div>
									<button type="submit" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm"><?php esc_html_e( 'Filter', 'funnelcrafts' ); ?></button>
									<button type="button" id="wcipc-inc-reset-filter" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm"><?php esc_html_e( 'Reset', 'funnelcrafts' ); ?></button>
								</form>

								<div class="wcipc-inc-bulk-bar">
									<span class="wcipc-inc-selected-count" id="wcipc-inc-selected-count"><?php esc_html_e( '0 selected', 'funnelcrafts' ); ?></span>
									<div style="display:flex;gap:8px;flex-wrap:wrap;">
										<button type="button" id="wcipc-inc-export-csv" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" disabled="disabled">
											<?php esc_html_e( 'Export CSV', 'funnelcrafts' ); ?>
										</button>
										<button type="button" id="wcipc-inc-export-json" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" disabled="disabled">
											<?php esc_html_e( 'Export JSON', 'funnelcrafts' ); ?>
										</button>
										<button type="button" id="wcipc-inc-clean-invalid" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm" style="<?php echo intval( $inc_stats['invalid_count'] ?? 0 ) > 0 ? '' : 'display:none;'; ?>">
											<?php
											/* translators: %d: count of invalid BD phone leads */
											printf( esc_html__( 'Clean Invalid BD (%d)', 'funnelcrafts' ), intval( $inc_stats['invalid_count'] ?? 0 ) );
											?>
										</button>
										<button type="button" id="wcipc-inc-dedupe" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm" style="<?php echo intval( $inc_stats['duplicate_count'] ?? 0 ) > 0 ? '' : 'display:none;'; ?>">
											<?php
											/* translators: %d: count of duplicate phone leads */
											printf( esc_html__( 'Remove Duplicates (%d)', 'funnelcrafts' ), intval( $inc_stats['duplicate_count'] ?? 0 ) );
											?>
										</button>
										<button type="button" id="wcipc-inc-delete-selected" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm" disabled="disabled">
											<?php esc_html_e( 'Delete Selected', 'funnelcrafts' ); ?>
										</button>
									</div>
								</div>
							</div>

							<div id="wcipc-inc-table-container">
								<div style="padding:40px;text-align:center;color:var(--fk-muted);"><?php esc_html_e( 'Loading incomplete orders…', 'funnelcrafts' ); ?></div>
							</div>
						</div>

					<?php elseif ( 'meta_pixel' === $mode ) :
						// ========================================================
						// VIEW 7: GLOBAL PIXEL SETUP STUDIO (META PRO + TIKTOK PRO)
						// ========================================================
						$gp           = class_exists( 'WCIPC_Pixel' ) ? WCIPC_Pixel::get_global_settings() : array();
						$meta_events  = is_array( $gp['meta_events'] ?? null ) ? $gp['meta_events'] : array();
						$tt_events    = is_array( $gp['tt_events'] ?? null ) ? $gp['tt_events'] : array();
						$std_ev_list  = array(
							'PageView'         => __( 'PageView', 'funnelcrafts' ),
							'ViewContent'      => __( 'ViewContent', 'funnelcrafts' ),
							'AddToCart'        => __( 'AddToCart', 'funnelcrafts' ),
							'InitiateCheckout' => __( 'InitiateCheckout', 'funnelcrafts' ),
							'AddPaymentInfo'   => __( 'AddPaymentInfo', 'funnelcrafts' ),
							'Purchase'         => __( 'Purchase (Confirmed Only)', 'funnelcrafts' ),
						);
						$meta_live_on = ! empty( $gp['enabled'] ) && ! empty( $gp['pixel_id'] );
						$tt_live_on   = ! empty( $gp['tt_enabled'] ) && ! empty( $gp['tt_pixel_id'] );
						?>
						<?php if ( isset( $_GET['gp_updated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Global Pixel Setup (Meta & TikTok) saved successfully.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcipc-global-pixel-form">
							<input type="hidden" name="action" value="wcipc_save_global_pixel">
							<?php wp_nonce_field( 'wcipc_save_global_pixel_nonce' ); ?>

							<div class="wcipc-list-header">
								<div>
									<h1 class="wcipc-page-heading"><?php esc_html_e( 'Pixel Setup — Meta & TikTok Pro', 'funnelcrafts' ); ?></h1>
									<p class="wcipc-page-sub"><?php esc_html_e( 'Full-funnel Browser + Server-Side tracking for both Meta (Graph API v27.0 CAPI) and TikTok (Events API v1.3) with automatic deduplication, Advanced Matching, and strict funnel-level override.', 'funnelcrafts' ); ?></p>
								</div>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Pixel Setup', 'funnelcrafts' ); ?></span>
								</button>
							</div>

							<div class="wcipc-stack">
								<!-- Strict Priority Architecture Strip -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-body" style="padding:15px 20px;">
										<div class="wcipc-gp-priority-strip">
											<div class="wcipc-gp-step">
												<span class="wcipc-gp-step-num">1</span>
												<div>
													<strong><?php esc_html_e( 'Funnel-Based Pixel (Strict Priority — Meta & TikTok Independently)', 'funnelcrafts' ); ?></strong>
													<div class="wcipc-help" style="margin:2px 0 0;"><?php esc_html_e( 'When an Offer Funnel has its own Meta or TikTok Pixel enabled in Tab 7, ONLY that funnel pixel fires — the Global Pixel for that platform is strictly suppressed.', 'funnelcrafts' ); ?></div>
												</div>
											</div>
											<div class="wcipc-gp-step">
												<span class="wcipc-gp-step-num wcipc-gp-step-num--blue">2</span>
												<div>
													<strong><?php esc_html_e( 'Global Pixel Fallback (Strict Conditional Mode)', 'funnelcrafts' ); ?></strong>
													<div class="wcipc-help" style="margin:2px 0 0;"><?php esc_html_e( 'Global Meta & TikTok Pixels fire ONLY when a funnel pixel is OFF/empty, plus across Single Product Checkout, Catalog & Shop, and storefront pages.', 'funnelcrafts' ); ?></div>
												</div>
											</div>
										</div>
									</div>
								</div>

								<!-- CARD 1: GLOBAL META PIXEL & CONVERSIONS API PRO -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
											<div class="wcipc-gp-meta-badge" aria-hidden="true">
												<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M18.178 8c5.096 0 5.096 8 0 8-5.095 0-7.133-8-12.739-8-4.585 0-4.585 8 0 8 5.606 0 7.644-8 12.74-8z"/></svg>
											</div>
											<div>
												<h3 style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
													<span><?php esc_html_e( 'Meta Pixel & Conversions API', 'funnelcrafts' ); ?></span>
													<span class="wcipc-px-pro-badge">PRO</span>
													<?php if ( $meta_live_on ) : ?>
														<span class="wcipc-px-active-pill">&bull; <?php esc_html_e( 'Active', 'funnelcrafts' ); ?></span>
														<span class="wcipc-px-id-pill"><?php echo esc_html( $gp['pixel_id'] ); ?></span>
													<?php endif; ?>
												</h3>
												<p><?php esc_html_e( 'Browser Pixel + Graph API v27.0 Server-Side CAPI with AutoConfig disabled, EMQ Advanced Matching & 48-hour event_id deduplication.', 'funnelcrafts' ); ?></p>
											</div>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Global Meta Pixel', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_gp_enabled" name="wcipc_gp_enabled" value="1" <?php checked( ! empty( $gp['enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field">
												<label for="wcipc_gp_pixel_id"><?php esc_html_e( 'Global Meta Pixel ID', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_gp_pixel_id" name="wcipc_gp_pixel_id" class="wcipc-input" value="<?php echo esc_attr( $gp['pixel_id'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Ex. 1694966338940949', 'funnelcrafts' ); ?>" inputmode="numeric">
											</div>

											<div class="wcipc-field">
												<label for="wcipc_gp_content_id_type"><?php esc_html_e( 'Catalog Content ID Format (Meta & TikTok)', 'funnelcrafts' ); ?></label>
												<select id="wcipc_gp_content_id_type" name="wcipc_gp_content_id_type" class="wcipc-select">
													<option value="product_id" <?php selected( $gp['content_id_type'] ?? 'product_id', 'product_id' ); ?>><?php esc_html_e( 'WooCommerce Product / Variation ID (Default)', 'funnelcrafts' ); ?></option>
													<option value="sku" <?php selected( $gp['content_id_type'] ?? 'product_id', 'sku' ); ?>><?php esc_html_e( 'Product SKU (Falls back to ID if empty)', 'funnelcrafts' ); ?></option>
												</select>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Meta Conversion API (Server-Side — Graph API v27.0)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Non-blocking server-side delivery with _fbp/_fbc cookies & SHA-256 E.164 phone/name/email/city/country hashing', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_gp_capi_enabled" name="wcipc_gp_capi_enabled" value="1" <?php checked( ! empty( $gp['capi_enabled'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_gp_capi_token"><?php esc_html_e( 'Meta Conversion API Access Token', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_gp_capi_token" name="wcipc_gp_capi_token" rows="2" class="wcipc-textarea" placeholder="<?php esc_attr_e( 'Paste your Meta Conversion API Access Token (EAAB...)', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $gp['capi_token'] ?? '' ); ?></textarea>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_gp_test_code"><?php esc_html_e( 'Meta Test Event Code (Optional)', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_gp_test_code" name="wcipc_gp_test_code" class="wcipc-input" value="<?php echo esc_attr( $gp['test_code'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. TEST12345 (clear after testing)', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field" style="display:flex;align-items:flex-end;">
												<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-test-pixel-btn" data-platform="meta" data-pixel-input="#wcipc_gp_pixel_id" data-token-input="#wcipc_gp_capi_token" data-code-input="#wcipc_gp_test_code" data-result="#wcipc-gp-meta-test-res">
													<?php esc_html_e( 'Send Live Meta CAPI Test Event', 'funnelcrafts' ); ?>
												</button>
											</div>

											<div class="wcipc-field">
												<label class="wcipc-toggle-tile" style="height:100%;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Meta Advanced Matching (EMQ Boost)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Hashes phone, name, email, city, country & external_id', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_gp_meta_adv_matching" value="1" <?php checked( ! empty( $gp['meta_adv_matching'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field">
												<label class="wcipc-toggle-tile" style="height:100%;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Track Meta PageView Sitewide', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Homepage, Shop, Categories & Pages (skipped on dedicated funnels)', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_gp_track_all_pages" value="1" <?php checked( ! empty( $gp['track_all_pages'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label><?php esc_html_e( 'Meta Standard Events to Track', 'funnelcrafts' ); ?></label>
												<div class="wcipc-px-events-grid">
													<?php foreach ( $std_ev_list as $ev_key => $ev_lbl ) : ?>
														<label class="wcipc-px-ev-chip">
															<input type="checkbox" name="wcipc_gp_meta_events[<?php echo esc_attr( $ev_key ); ?>]" value="1" <?php checked( ! empty( $meta_events[ $ev_key ] ) ); ?>>
															<span><?php echo esc_html( $ev_lbl ); ?></span>
														</label>
													<?php endforeach; ?>
												</div>
											</div>
										</div>
										<div id="wcipc-gp-meta-test-res" class="wcipc-px-test-result" style="display:none;"></div>
									</div>
								</div>

								<!-- CARD 2: GLOBAL TIKTOK PIXEL & EVENTS API v1.3 PRO -->
								<div class="wcipc-settings-card">
									<div class="wcipc-settings-card-head">
										<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
											<div class="wcipc-gp-tt-badge" aria-hidden="true">
												<svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor"><path d="M19.59 6.69a4.83 4.83 0 0 1-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 0 1-2.88 2.5 2.89 2.89 0 0 1-2.89-2.89 2.89 2.89 0 0 1 2.89-2.89c.28 0 .54.04.79.1V9.01a6.33 6.33 0 0 0-.79-.05 6.34 6.34 0 0 0-6.34 6.34 6.34 6.34 0 0 0 6.34 6.34 6.34 6.34 0 0 0 6.33-6.34V8.69a8.18 8.18 0 0 0 4.78 1.52V6.76a4.85 4.85 0 0 1-1.01-.07z"/></svg>
											</div>
											<div>
												<h3 style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
													<span><?php esc_html_e( 'TikTok Pixel & Events API', 'funnelcrafts' ); ?></span>
													<span class="wcipc-px-pro-badge wcipc-px-pro-badge--tt">PRO</span>
													<?php if ( $tt_live_on ) : ?>
														<span class="wcipc-px-active-pill">&bull; <?php esc_html_e( 'Active', 'funnelcrafts' ); ?></span>
														<span class="wcipc-px-id-pill"><?php echo esc_html( $gp['tt_pixel_id'] ); ?></span>
													<?php endif; ?>
												</h3>
												<p><?php esc_html_e( 'Isolated TikTok Pixel (ttq.instance) + Events API v1.3 with automatic 30-day ttclid click capture, _ttp cookie forwarding, E.164 SHA-256 Advanced Matching & 48-hour deduplication.', 'funnelcrafts' ); ?></p>
											</div>
										</div>
										<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Global TikTok Pixel', 'funnelcrafts' ); ?>">
											<input type="checkbox" id="wcipc_gp_tt_enabled" name="wcipc_gp_tt_enabled" value="1" <?php checked( ! empty( $gp['tt_enabled'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</div>

									<div class="wcipc-settings-card-body">
										<div class="wcipc-form-grid">
											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_gp_tt_pixel_id"><?php esc_html_e( 'Global TikTok Pixel ID', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_gp_tt_pixel_id" name="wcipc_gp_tt_pixel_id" class="wcipc-input" value="<?php echo esc_attr( $gp['tt_pixel_id'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Ex. D8TNIAJC77U677EP45JG or CBEE743C77U5BM7P378G', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'TikTok Events API (Server-Side v1.3)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Send events directly from your server to TikTok (/open_api/v1.3/event/track/) with ttclid, _ttp, IP, User-Agent & SHA-256 phone/email', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" id="wcipc_gp_tt_eapi_enabled" name="wcipc_gp_tt_eapi_enabled" value="1" <?php checked( ! empty( $gp['tt_eapi_enabled'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label for="wcipc_gp_tt_eapi_token"><?php esc_html_e( 'TikTok Events API Token', 'funnelcrafts' ); ?></label>
												<textarea id="wcipc_gp_tt_eapi_token" name="wcipc_gp_tt_eapi_token" rows="2" class="wcipc-textarea" placeholder="<?php esc_attr_e( 'Paste your TikTok Events API Access Token', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $gp['tt_eapi_token'] ?? '' ); ?></textarea>
											</div>

											<div class="wcipc-field">
												<label for="wcipc_gp_tt_test_code"><?php esc_html_e( 'TikTok Test Event Code (Optional)', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_gp_tt_test_code" name="wcipc_gp_tt_test_code" class="wcipc-input" value="<?php echo esc_attr( $gp['tt_test_code'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. TEST12345 (clear after testing)', 'funnelcrafts' ); ?>">
											</div>

											<div class="wcipc-field" style="display:flex;align-items:flex-end;">
												<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-test-pixel-btn" data-platform="tiktok" data-pixel-input="#wcipc_gp_tt_pixel_id" data-token-input="#wcipc_gp_tt_eapi_token" data-code-input="#wcipc_gp_tt_test_code" data-result="#wcipc-gp-tt-test-res">
													<?php esc_html_e( 'Send Live TikTok Test Event', 'funnelcrafts' ); ?>
												</button>
											</div>

											<div class="wcipc-field">
												<label class="wcipc-toggle-tile" style="height:100%;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'TikTok Advanced Matching (ttq.identify + SHA-256)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Auto-captures ttclid & _ttp and hashes E.164 phone/email/external_id', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_gp_tt_adv_matching" value="1" <?php checked( ! empty( $gp['tt_adv_matching'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field">
												<label class="wcipc-toggle-tile" style="height:100%;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Track TikTok PageView Sitewide', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Homepage, Shop, Categories & Pages (skipped on dedicated funnels)', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_gp_tt_track_all_pages" value="1" <?php checked( ! empty( $gp['tt_track_all_pages'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label class="wcipc-toggle-tile">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Also Fire Legacy "CompletePayment" Alongside "Purchase" (Optional)', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'TikTok 2026 standard uses "Purchase". Enable only if an older ad group specifically optimizes for legacy CompletePayment.', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_gp_tt_legacy_cp" value="1" <?php checked( ! empty( $gp['tt_legacy_complete_payment'] ) ); ?>>
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											</div>

											<div class="wcipc-field wcipc-field--full">
												<label><?php esc_html_e( 'TikTok Standard Events to Track', 'funnelcrafts' ); ?></label>
												<div class="wcipc-px-events-grid">
													<?php foreach ( $std_ev_list as $ev_key => $ev_lbl ) : ?>
														<label class="wcipc-px-ev-chip">
															<input type="checkbox" name="wcipc_gp_tt_events[<?php echo esc_attr( $ev_key ); ?>]" value="1" <?php checked( ! empty( $tt_events[ $ev_key ] ) ); ?>>
															<span><?php echo esc_html( $ev_lbl ); ?></span>
														</label>
													<?php endforeach; ?>
												</div>
											</div>
										</div>
										<div id="wcipc-gp-tt-test-res" class="wcipc-px-test-result" style="display:none;"></div>
									</div>
								</div>
							</div>

							<div class="wcipc-bottom-bar">
								<span style="font-size:12.5px;color:var(--fk-muted);"><?php esc_html_e( 'Global Meta & TikTok Pixels are strictly bypassed on any Offer Funnel that defines its own dedicated pixel in Tab 7.', 'funnelcrafts' ); ?></span>
								<button type="submit" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
									<span><?php esc_html_e( 'Save Pixel Setup', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</form>

					<?php else :
						// ========================================================
						// VIEW 1: CLEAN FUNNELS / OFFERS DIRECTORY (NO EDITOR CLUTTER)
						// ========================================================
						?>
						<?php if ( isset( $_GET['offer_imported'] ) ) : ?>
							<?php
							$imp_oid      = intval( $_GET['offer_imported'] );
							$imp_prods    = isset( $_GET['imported_products'] ) ? intval( $_GET['imported_products'] ) : 0;
							$imp_sliders  = isset( $_GET['imported_sliders'] ) ? intval( $_GET['imported_sliders'] ) : 0;
							$imp_imgs     = isset( $_GET['imported_images'] ) ? intval( $_GET['imported_images'] ) : 0;
							$imp_sc       = WCIPC_Offers::get_shortcode_string( $imp_oid );
							$imp_offer    = WCIPC_Offers::get( $imp_oid );
							$imp_edit_url = add_query_arg( array( 'page' => 'wc-instant-checkout', 'edit_offer' => $imp_oid ), admin_url( 'admin.php' ) );
							$imp_pg_id    = $imp_offer ? intval( $imp_offer['offer_page_id'] ?? 0 ) : 0;
							$imp_pg_ok    = ( $imp_pg_id > 0 && in_array( get_post_status( $imp_pg_id ), array( 'publish', 'draft', 'private' ), true ) );
							$imp_el_url   = $imp_pg_ok
								? ( $has_elementor ? admin_url( 'post.php?post=' . $imp_pg_id . '&action=elementor' ) : admin_url( 'post.php?post=' . $imp_pg_id . '&action=edit' ) )
								: '';
							?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span>
										<?php
										if ( $imp_sliders > 0 ) {
											printf(
												/* translators: 1: funnel ID, 2: imported products count, 3: imported sliders count, 4: imported images count */
												esc_html__( 'Funnel #%1$d imported successfully! (%2$d product(s), %3$d slider(s) & %4$d image(s) synced)', 'funnelcrafts' ),
												absint( $imp_oid ),
												absint( $imp_prods ),
												absint( $imp_sliders ),
												absint( $imp_imgs )
											);
										} else {
											printf(
												/* translators: 1: funnel ID, 2: imported products count, 3: imported images count */
												esc_html__( 'Funnel #%1$d imported successfully! (%2$d product(s) & %3$d image(s) synced)', 'funnelcrafts' ),
												absint( $imp_oid ),
												absint( $imp_prods ),
												absint( $imp_imgs )
											);
										}
										?>
									</span>
									<code><?php echo esc_html( $imp_sc ); ?></code>
								</div>
								<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
									<a href="<?php echo esc_url( $imp_edit_url ); ?>" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm">
										<?php esc_html_e( 'Edit Funnel', 'funnelcrafts' ); ?>
									</a>
									<?php if ( $imp_pg_ok ) : ?>
										<a href="<?php echo esc_url( $imp_el_url ); ?>" target="_blank" class="wcipc-btn wcipc-btn--purple wcipc-btn--sm">
											<?php echo $has_elementor ? esc_html__( 'Edit in Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Page ↗', 'funnelcrafts' ); ?>
										</a>
									<?php endif; ?>
									<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-copy-inline-sc" data-shortcode="<?php echo esc_attr( $imp_sc ); ?>">
										<?php esc_html_e( 'Copy Shortcode', 'funnelcrafts' ); ?>
									</button>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( isset( $_GET['import_error'] ) ) : ?>
							<?php
							$imp_err_key = 'wcipc_import_error_' . get_current_user_id();
							$imp_err_msg = get_transient( $imp_err_key );
							delete_transient( $imp_err_key );
							?>
							<div class="wcipc-banner wcipc-banner--error">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
									<span><?php echo esc_html( $imp_err_msg ?: __( 'Funnel import failed. Please check your JSON file and try again.', 'funnelcrafts' ) ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( isset( $_GET['offer_duplicated'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--success">
								<div class="wcipc-banner-left">
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
									<span><?php esc_html_e( 'Offer duplicated successfully along with its own dedicated landing page.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( isset( $_GET['offer_deleted'] ) ) : ?>
							<div class="wcipc-banner wcipc-banner--warning">
								<div class="wcipc-banner-left">
									<span><?php esc_html_e( 'Offer shortcode deleted.', 'funnelcrafts' ); ?></span>
								</div>
							</div>
						<?php endif; ?>

						<div class="wcipc-list-header">
							<div>
								<h1 class="wcipc-page-heading"><?php esc_html_e( 'Offer Funnels', 'funnelcrafts' ); ?></h1>
								<p class="wcipc-page-sub"><?php esc_html_e( 'Manage high-converting single-page product offers, Elementor landing pages, and custom Thank You steps.', 'funnelcrafts' ); ?></p>
							</div>

							<div class="wcipc-list-controls">
								<?php if ( ! empty( $all_offers ) ) : ?>
									<div class="wcipc-search-field">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
										<input type="search" id="wcipc-offer-search" placeholder="<?php esc_attr_e( 'Search offers or ID…', 'funnelcrafts' ); ?>">
									</div>
								<?php endif; ?>

								<button type="button" id="wcipc-open-import-modal" class="wcipc-btn wcipc-btn--secondary">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
									<span><?php esc_html_e( 'Import Funnel', 'funnelcrafts' ); ?></span>
								</button>

								<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&new_offer=1' ) ); ?>" class="wcipc-btn wcipc-btn--primary">
									<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
									<span><?php esc_html_e( 'Add New Offer', 'funnelcrafts' ); ?></span>
								</a>
							</div>
						</div>

						<section class="wcipc-surface-card">
							<?php if ( ! empty( $all_offers ) ) : ?>
								<div class="wcipc-table-scroll">
									<table class="wcipc-table" id="wcipc-offers-table">
										<thead>
											<tr>
												<th style="width:36%;min-width:290px;"><?php esc_html_e( 'Offer & Funnel Steps', 'funnelcrafts' ); ?></th>
												<th style="width:30%;"><?php esc_html_e( 'Products & Badges', 'funnelcrafts' ); ?></th>
												<th style="width:182px;"><?php esc_html_e( 'Shortcode', 'funnelcrafts' ); ?></th>
												<th style="width:166px;text-align:right;"><?php esc_html_e( 'Actions', 'funnelcrafts' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php
											$sorted_offers = $all_offers;
											krsort( $sorted_offers, SORT_NUMERIC );
											foreach ( $sorted_offers as $oid => $offer ) :
												$offer_norm      = WCIPC_Offers::get( $oid );
												$sc              = WCIPC_Offers::get_shortcode_string( $oid );
												$edit_url        = add_query_arg( array( 'page' => 'wc-instant-checkout', 'edit_offer' => $oid ), admin_url( 'admin.php' ) );
												$dup_url         = wp_nonce_url( add_query_arg( array( 'action' => 'wcipc_duplicate_offer', 'offer_id' => $oid ), admin_url( 'admin-post.php' ) ), 'wcipc_duplicate_offer_' . $oid );
												$del_url         = wp_nonce_url( add_query_arg( array( 'action' => 'wcipc_delete_offer', 'offer_id' => $oid ), admin_url( 'admin-post.php' ) ), 'wcipc_delete_offer_' . $oid );
												$exp_url         = wp_nonce_url( add_query_arg( array( 'action' => 'wcipc_export_offer', 'offer_id' => $oid ), admin_url( 'admin-post.php' ) ), 'wcipc_export_offer_' . $oid );
												$row_cf          = WCIPC_Checkout_Customizer::get_settings_for_offer( $offer_norm );
												$cf_count        = ( isset( $row_cf['custom_fields'] ) && is_array( $row_cf['custom_fields'] ) ) ? count( $row_cf['custom_fields'] ) : 0;
												$offer_pg_id     = intval( $offer_norm['offer_page_id'] ?? 0 );
												$offer_pg_active = ( $offer_pg_id > 0 && in_array( get_post_status( $offer_pg_id ), array( 'publish', 'draft', 'private' ), true ) );
												$ty_pg_id        = intval( $offer_norm['thankyou_page_id'] ?? 0 );
												$ty_pg_active    = ( $ty_pg_id > 0 && in_array( get_post_status( $ty_pg_id ), array( 'publish', 'draft', 'private' ), true ) );
												?>
												<tr>
													<td>
														<div class="wcipc-offer-cell-main">
															<div class="wcipc-offer-avatar" style="background:<?php echo esc_attr( $offer_norm['theme_color'] ); ?>;">
																#<?php echo esc_html( $oid ); ?>
															</div>
															<div style="min-width:0;flex:1;">
																<a href="<?php echo esc_url( $edit_url ); ?>" class="wcipc-offer-title-link">
																	<?php echo esc_html( $offer_norm['name'] ); ?>
																</a>
																<div class="wcipc-funnel-steps-inline">
																	<!-- Row 1: Checkout Page -->
																	<div class="wcipc-step-chip-row">
																		<span class="wcipc-chip wcipc-chip--slate"><?php esc_html_e( 'Offer Page', 'funnelcrafts' ); ?></span>
																		<?php if ( $offer_pg_active ) :
																			$offer_el_link   = $has_elementor
																				? admin_url( 'post.php?post=' . $offer_pg_id . '&action=elementor' )
																				: admin_url( 'post.php?post=' . $offer_pg_id . '&action=edit' );
																			$offer_view_link = get_permalink( $offer_pg_id );
																			?>
																			<a href="<?php echo esc_url( $offer_el_link ); ?>" target="_blank" class="wcipc-chip wcipc-chip--purple">
																				<?php echo $has_elementor ? esc_html__( 'Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Page ↗', 'funnelcrafts' ); ?>
																			</a>
																			<?php if ( $offer_view_link ) : ?>
																				<a href="<?php echo esc_url( $offer_view_link ); ?>" target="_blank" class="wcipc-chip wcipc-chip--outline">
																					<?php esc_html_e( 'View ↗', 'funnelcrafts' ); ?>
																				</a>
																			<?php endif; ?>
																		<?php else :
																			$create_offer_pg_url = wp_nonce_url(
																				add_query_arg(
																					array(
																						'action'   => 'wcipc_create_offer_page',
																						'offer_id' => $oid,
																					),
																					admin_url( 'admin-post.php' )
																				),
																				'wcipc_create_offer_page_' . $oid
																			);
																			?>
																			<a href="<?php echo esc_url( $create_offer_pg_url ); ?>" class="wcipc-chip wcipc-chip--purple">
																				<?php echo $has_elementor ? esc_html__( '+ Create & Elementor', 'funnelcrafts' ) : esc_html__( '+ Create Page', 'funnelcrafts' ); ?>
																			</a>
																		<?php endif; ?>
																	</div>

																	<!-- Row 2: Thank You & Custom Fields -->
																	<div class="wcipc-step-chip-row">
																		<?php if ( ! empty( $offer_norm['thankyou_enabled'] ) ) : ?>
																			<span class="wcipc-chip wcipc-chip--green"><?php esc_html_e( 'Thank You', 'funnelcrafts' ); ?></span>
																			<?php if ( $ty_pg_active ) :
																				$ty_edit_link = $has_elementor
																					? admin_url( 'post.php?post=' . $ty_pg_id . '&action=elementor' )
																					: admin_url( 'post.php?post=' . $ty_pg_id . '&action=edit' );
																				?>
																				<a href="<?php echo esc_url( $ty_edit_link ); ?>" target="_blank" class="wcipc-chip wcipc-chip--purple">
																					<?php echo $has_elementor ? esc_html__( 'Elementor ↗', 'funnelcrafts' ) : esc_html__( 'Edit Page ↗', 'funnelcrafts' ); ?>
																				</a>
																			<?php endif; ?>
																		<?php endif; ?>
																		<?php if ( $cf_count > 0 ) : ?>
																			<span class="wcipc-chip wcipc-chip--blue"><?php
																			/* translators: %d: number of custom checkout fields */
																			printf( esc_html__( '%d Custom Field(s)', 'funnelcrafts' ), absint( $cf_count ) );
																			?></span>
																		<?php endif; ?>
																		<?php
																		$row_upsell_count = 0;
																		if ( ! empty( $offer_norm['upsell_enabled'] ) && ! empty( $offer_norm['upsell_items'] ) ) {
																			foreach ( $offer_norm['upsell_items'] as $rui ) {
																				if ( ! empty( $rui['product_id'] ) ) {
																					$row_upsell_count++;
																				}
																			}
																		}
																		if ( $row_upsell_count > 0 ) :
																			?>
																			<span class="wcipc-chip wcipc-chip--amber"><?php
																			/* translators: %d: number of upsell products */
																			printf( esc_html__( '+%d Upsell', 'funnelcrafts' ), absint( $row_upsell_count ) );
																			?></span>
																		<?php endif; ?>
																		<?php if ( ! empty( $offer_norm['pixel_enabled'] ) && ! empty( $offer_norm['pixel_id'] ) ) :
																			/* translators: %s: Meta Pixel ID */
																			$meta_px_title = sprintf( __( 'Dedicated Meta Pixel: %s', 'funnelcrafts' ), $offer_norm['pixel_id'] );
																			?>
																			<span class="wcipc-chip wcipc-chip--purple" title="<?php echo esc_attr( $meta_px_title ); ?>">
																				<?php echo ! empty( $offer_norm['capi_enabled'] ) && ! empty( $offer_norm['capi_token'] ) ? esc_html__( 'Meta + CAPI', 'funnelcrafts' ) : esc_html__( 'Meta Pixel', 'funnelcrafts' ); ?>
																			</span>
																		<?php endif; ?>
																		<?php if ( ! empty( $offer_norm['tiktok_enabled'] ) && ! empty( $offer_norm['tiktok_pixel_id'] ) ) :
																			/* translators: %s: TikTok Pixel ID */
																			$tt_px_title = sprintf( __( 'Dedicated TikTok Pixel: %s', 'funnelcrafts' ), $offer_norm['tiktok_pixel_id'] );
																			?>
																			<span class="wcipc-chip wcipc-chip--slate" title="<?php echo esc_attr( $tt_px_title ); ?>">
																				<?php echo ! empty( $offer_norm['tiktok_eapi_enabled'] ) && ! empty( $offer_norm['tiktok_eapi_token'] ) ? esc_html__( 'TikTok + EAPI', 'funnelcrafts' ) : esc_html__( 'TikTok Pixel', 'funnelcrafts' ); ?>
																			</span>
																		<?php endif; ?>
																		<?php if ( ! empty( $offer_norm['landing_canvas'] ) ) : ?>
																			<span class="wcipc-chip wcipc-chip--green" title="<?php esc_attr_e( 'Independent Blank Canvas Mode active', 'funnelcrafts' ); ?>"><?php esc_html_e( 'Canvas', 'funnelcrafts' ); ?></span>
																		<?php endif; ?>
																		<?php
																		$has_offer_custom_code = (
																			! empty( $offer_norm['scripts_enabled'] ) &&
																			(
																				'' !== trim( (string) ( $offer_norm['before_checkout_code'] ?? '' ) ) ||
																				'' !== trim( (string) ( $offer_norm['after_checkout_code'] ?? '' ) ) ||
																				( class_exists( 'WCIPC_Custom_Scripts' ) && WCIPC_Custom_Scripts::has_active_conditional_rules_code( $offer_norm['scripts_conditional_rules'] ?? array() ) )
																			)
																		);
																		if ( $has_offer_custom_code ) :
																			?>
																			<span class="wcipc-chip wcipc-chip--blue" title="<?php esc_attr_e( 'Before/After Checkout Scripts & Custom CSS active', 'funnelcrafts' ); ?>"><?php esc_html_e( 'Scripts & CSS', 'funnelcrafts' ); ?></span>
																		<?php endif; ?>
																	</div>
																</div>
															</div>
														</div>
													</td>
													<td>
														<?php
														if ( ! empty( $offer_norm['items'] ) ) {
															foreach ( $offer_norm['items'] as $it ) {
																$p     = wc_get_product( intval( $it['product_id'] ) );
																/* translators: %d: WooCommerce product ID */
																$title = $p ? $p->get_name() : sprintf( __( 'Product #%d', 'funnelcrafts' ), intval( $it['product_id'] ) );
																echo '<div class="wcipc-prod-item"><span>&bull; ' . esc_html( $title ) . '</span>';
																if ( ! empty( $it['badge'] ) ) {
																	echo '<span class="wcipc-prod-badge" style="background:' . esc_attr( $offer_norm['badge_color'] ) . ';">' . esc_html( $it['badge'] ) . '</span>';
																}
																echo '</div>';
															}
														} else {
															echo '<span style="color:#9ca3af;">' . esc_html__( 'No products added', 'funnelcrafts' ) . '</span>';
														}
														?>
													</td>
													<td>
														<div class="wcipc-sc-pill wcipc-sc-pill--compact" title="<?php echo esc_attr( $sc ); ?>">
															<input type="text" readonly value="<?php echo esc_attr( $sc ); ?>" aria-label="<?php esc_attr_e( 'Offer shortcode', 'funnelcrafts' ); ?>">
															<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-copy-inline-sc" data-shortcode="<?php echo esc_attr( $sc ); ?>">
																<?php esc_html_e( 'Copy', 'funnelcrafts' ); ?>
															</button>
														</div>
													</td>
													<td style="text-align:right;">
														<div class="wcipc-row-actions-inline">
															<a href="<?php echo esc_url( $edit_url ); ?>" class="wcipc-edit-funnel-btn" title="<?php esc_attr_e( 'Edit this Offer Funnel', 'funnelcrafts' ); ?>">
																<svg width="13.5" height="13.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
																<span><?php esc_html_e( 'Edit Funnel', 'funnelcrafts' ); ?></span>
															</a>

															<div class="wcipc-kebab-wrap">
																<button
																	type="button"
																	class="wcipc-kebab-btn"
																	aria-haspopup="true"
																	aria-expanded="false"
																	aria-label="<?php esc_attr_e( 'More offer actions', 'funnelcrafts' ); ?>"
																	title="<?php esc_attr_e( 'More Actions', 'funnelcrafts' ); ?>"
																>
																	<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>
																</button>

																<div class="wcipc-row-menu" role="menu">
																<a href="<?php echo esc_url( $exp_url ); ?>" class="wcipc-row-menu-item wcipc-confirm-export" role="menuitem" data-offer-id="<?php echo esc_attr( $oid ); ?>" data-offer-name="<?php echo esc_attr( $offer_norm['name'] ); ?>">
																	<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
																	<span><?php esc_html_e( 'Export (.json)', 'funnelcrafts' ); ?></span>
																</a>
																<a href="<?php echo esc_url( $dup_url ); ?>" class="wcipc-row-menu-item wcipc-confirm-duplicate" role="menuitem" data-offer-id="<?php echo esc_attr( $oid ); ?>" data-offer-name="<?php echo esc_attr( $offer_norm['name'] ); ?>">
																	<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
																	<span><?php esc_html_e( 'Duplicate', 'funnelcrafts' ); ?></span>
																</a>
																<div class="wcipc-row-menu-divider" role="separator"></div>
																<a href="<?php echo esc_url( $del_url ); ?>" class="wcipc-row-menu-item wcipc-row-menu-item--danger wcipc-confirm-delete" role="menuitem" data-offer-id="<?php echo esc_attr( $oid ); ?>" data-offer-name="<?php echo esc_attr( $offer_norm['name'] ); ?>">
																	<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
																	<span><?php esc_html_e( 'Delete', 'funnelcrafts' ); ?></span>
																</a>
																</div>
															</div>
														</div>
													</td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								</div>
							<?php else : ?>
								<div class="wcipc-empty">
									<div class="wcipc-empty-badge">
										<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
									</div>
									<h3><?php esc_html_e( 'Build Your First Offer Funnel', 'funnelcrafts' ); ?></h3>
									<p><?php esc_html_e( 'Create an instant checkout offer with product bundles, drag-and-drop billing fields, an auto-created Elementor page, and a custom mobile Thank You page.', 'funnelcrafts' ); ?></p>
									<div style="display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap;">
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-instant-checkout&new_offer=1' ) ); ?>" class="wcipc-btn wcipc-btn--primary wcipc-btn--lg">
											+ <?php esc_html_e( 'Add New Offer', 'funnelcrafts' ); ?>
										</a>
										<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--lg wcipc-open-import-trigger">
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
											<span><?php esc_html_e( 'Import Funnel (.json)', 'funnelcrafts' ); ?></span>
										</button>
									</div>
								</div>
							<?php endif; ?>
						</section>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<!-- PROFESSIONAL CONFIRMATION MODAL (UNSAVED CHANGES / DELETE / DUPLICATE) -->
			<div id="wcipc-modal-backdrop" class="wcipc-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="wcipc-modal-title" aria-describedby="wcipc-modal-desc" aria-hidden="true">
				<div class="wcipc-modal">
					<button type="button" class="wcipc-modal-close" id="wcipc-modal-close-x" aria-label="<?php esc_attr_e( 'Close dialog', 'funnelcrafts' ); ?>">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
					</button>
					<div class="wcipc-modal-body">
						<div id="wcipc-modal-icon" class="wcipc-modal-icon"></div>
						<div class="wcipc-modal-content">
							<h3 id="wcipc-modal-title" class="wcipc-modal-title"></h3>
							<p id="wcipc-modal-desc" class="wcipc-modal-desc"></p>
						</div>
					</div>
					<div class="wcipc-modal-footer">
						<button type="button" id="wcipc-modal-cancel" class="wcipc-btn wcipc-btn--secondary"></button>
						<button type="button" id="wcipc-modal-extra" class="wcipc-btn wcipc-btn--danger-ghost" style="display:none;"></button>
						<button type="button" id="wcipc-modal-confirm" class="wcipc-btn wcipc-btn--primary"></button>
					</div>
				</div>
			</div>

			<!-- PROFESSIONAL IMPORT FUNNEL MODAL (.JSON) -->
			<div id="wcipc-import-modal-backdrop" class="wcipc-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="wcipc-import-modal-title" aria-hidden="true">
				<div class="wcipc-modal wcipc-modal--import">
					<button type="button" class="wcipc-modal-close" id="wcipc-import-close-x" aria-label="<?php esc_attr_e( 'Close dialog', 'funnelcrafts' ); ?>">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
					</button>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" id="wcipc-import-form">
						<input type="hidden" name="action" value="wcipc_import_offer">
						<?php wp_nonce_field( 'wcipc_import_offer_nonce' ); ?>

						<div class="wcipc-modal-body" style="flex-direction:column;gap:16px;">
							<div style="display:flex;align-items:center;gap:14px;">
								<div class="wcipc-modal-icon wcipc-modal-icon--info">
									<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
								</div>
								<div class="wcipc-modal-content">
									<h3 id="wcipc-import-modal-title" class="wcipc-modal-title"><?php esc_html_e( 'Import Complete Offer Funnel', 'funnelcrafts' ); ?></h3>
									<p class="wcipc-modal-desc"><?php esc_html_e( 'Upload a FunnelCrafts .json export to recreate the offer, products, associated Sliders Studio sliders & their images/settings, Elementor landing page, and Thank You page automatically.', 'funnelcrafts' ); ?></p>
								</div>
							</div>

							<!-- Drag & Drop JSON Upload Zone -->
							<label for="wcipc_import_file" id="wcipc-import-dropzone" class="wcipc-import-dropzone">
								<input type="file" id="wcipc_import_file" name="wcipc_import_file" accept=".json,application/json" required>
								<div class="wcipc-dropzone-icon">
									<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><polyline points="9 15 12 12 15 15"/></svg>
								</div>
								<div id="wcipc-dropzone-text" class="wcipc-dropzone-title"><?php esc_html_e( 'Click to choose or drag & drop .json file', 'funnelcrafts' ); ?></div>
								<div id="wcipc-dropzone-sub" class="wcipc-dropzone-sub"><?php esc_html_e( 'Supports FunnelCrafts funnel exports up to 20 MB', 'funnelcrafts' ); ?></div>
							</label>

							<!-- Instant Client-Side Pre-Import Preview -->
							<div id="wcipc-import-preview" class="wcipc-import-preview" style="display:none;"></div>
							<div id="wcipc-import-error-inline" class="wcipc-banner wcipc-banner--error" style="display:none;margin:0;padding:10px 14px;font-size:12.5px;"></div>
							<!-- Live Chunked Import Progress Bar (Zero Timeouts!) -->
							<div id="wcipc-import-progress" class="wcipc-import-progress" style="display:none;">
								<div class="wcipc-import-progress-row">
									<span id="wcipc-import-progress-label"><?php esc_html_e( 'Starting funnel import…', 'funnelcrafts' ); ?></span>
									<strong id="wcipc-import-progress-pct">0%</strong>
								</div>
								<div class="wcipc-import-progress-track">
									<div id="wcipc-import-progress-fill" class="wcipc-import-progress-fill" style="width:0%;"></div>
								</div>
							</div>

							<!-- Import Options -->
							<div class="wcipc-import-options">
								<div class="wcipc-import-collapsible">
									<button type="button" id="wcipc-toggle-import-name" class="wcipc-import-collapse-btn" aria-expanded="false" aria-controls="wcipc-import-name-wrap">
										<span><?php esc_html_e( 'Import Options (Optional)', 'funnelcrafts' ); ?></span>
										<svg class="wcipc-collapse-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"/></svg>
									</button>
									<div id="wcipc-import-name-wrap" class="wcipc-import-collapse-body" style="display:none;">
										<div class="wcipc-import-collapse-inner">
											<div class="wcipc-import-name-field">
												<label for="wcipc_import_name" class="wcipc-import-name-label"><?php esc_html_e( 'Custom Funnel Name', 'funnelcrafts' ); ?></label>
												<input type="text" id="wcipc_import_name" name="wcipc_import_name" class="wcipc-input" placeholder="<?php esc_attr_e( 'Leave blank to keep original offer name', 'funnelcrafts' ); ?>">
											</div>

											<label class="wcipc-toggle-tile" style="padding:11px 14px;">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Download & Import Product, Slider & Elementor Images', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Sideloads remote images to this site’s Media Library automatically', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_import_images" value="1" checked="checked">
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile" style="padding:11px 14px;">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Reuse Existing Products if SKU Matches', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Links matching SKUs instead of creating duplicate products', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="wcipc_match_sku" value="1" checked="checked">
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<?php if ( current_user_can( 'publish_pages' ) && current_user_can( 'unfiltered_html' ) ) : ?>
												<label class="wcipc-toggle-tile" style="padding:11px 14px;">
													<span>
														<span class="wcipc-toggle-title"><?php esc_html_e( 'Publish Imported Landing & Thank You Pages', 'funnelcrafts' ); ?></span>
														<span class="wcipc-toggle-sub"><?php esc_html_e( 'Make imported Elementor pages live immediately (uncheck to save as Draft)', 'funnelcrafts' ); ?></span>
													</span>
													<span class="wcipc-switch">
														<input type="checkbox" name="wcipc_publish_pages" value="1" checked="checked">
														<span class="wcipc-switch-slider"></span>
													</span>
												</label>
											<?php endif; ?>
										</div>
									</div>
								</div>
							</div>
						</div>

						<div class="wcipc-modal-footer">
							<button type="button" id="wcipc-import-cancel" class="wcipc-btn wcipc-btn--secondary"><?php esc_html_e( 'Cancel', 'funnelcrafts' ); ?></button>
							<button type="submit" id="wcipc-import-submit" class="wcipc-btn wcipc-btn--primary" disabled="disabled">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
								<span><?php esc_html_e( 'Import Complete Funnel', 'funnelcrafts' ); ?></span>
							</button>
						</div>
					</form>
				</div>
			</div>

			<!-- PROFESSIONAL IMPORT SLIDER MODAL (.JSON) -->
			<div id="fc-slider-import-modal-backdrop" class="wcipc-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="fc-slider-import-modal-title" aria-hidden="true">
				<div class="wcipc-modal wcipc-modal--import">
					<button type="button" class="wcipc-modal-close" id="fc-slider-import-close-x" aria-label="<?php esc_attr_e( 'Close dialog', 'funnelcrafts' ); ?>">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
					</button>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" id="fc-slider-import-form">
						<input type="hidden" name="action" value="wcipc_import_slider">
						<?php wp_nonce_field( 'wcipc_import_slider_nonce' ); ?>

						<div class="wcipc-modal-body" style="flex-direction:column;gap:16px;">
							<div style="display:flex;align-items:center;gap:14px;">
								<div class="wcipc-modal-icon wcipc-modal-icon--info">
									<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="2" y="4" width="20" height="16" rx="3"/><polyline points="9 10 7 12 9 14"/><polyline points="15 10 17 12 15 14"/></svg>
								</div>
								<div class="wcipc-modal-content">
									<h3 id="fc-slider-import-modal-title" class="wcipc-modal-title"><?php esc_html_e( 'Import FunnelCrafts Slider', 'funnelcrafts' ); ?></h3>
									<p class="wcipc-modal-desc"><?php esc_html_e( 'Upload a FunnelCrafts slider .json export from another store to recreate the slider with all slide images, captions, click URLs, and Desktop/Mobile settings.', 'funnelcrafts' ); ?></p>
								</div>
							</div>

							<!-- Drag & Drop JSON Upload Zone -->
							<label for="fc_slider_import_file" id="fc-slider-import-dropzone" class="wcipc-import-dropzone">
								<input type="file" id="fc_slider_import_file" name="fc_slider_import_file" accept=".json,application/json" required>
								<div class="wcipc-dropzone-icon">
									<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><polyline points="9 15 12 12 15 15"/></svg>
								</div>
								<div id="fc-slider-dropzone-text" class="wcipc-dropzone-title"><?php esc_html_e( 'Click to choose or drag & drop slider .json file', 'funnelcrafts' ); ?></div>
								<div id="fc-slider-dropzone-sub" class="wcipc-dropzone-sub"><?php esc_html_e( 'Supports FunnelCrafts slider exports (and funnel exports containing sliders) up to 20 MB', 'funnelcrafts' ); ?></div>
							</label>

							<!-- Instant Client-Side Pre-Import Preview -->
							<div id="fc-slider-import-preview" class="wcipc-import-preview" style="display:none;"></div>
							<div id="fc-slider-import-error-inline" class="wcipc-banner wcipc-banner--error" style="display:none;margin:0;padding:10px 14px;font-size:12.5px;"></div>

							<!-- Live Chunked Import Progress Bar -->
							<div id="fc-slider-import-progress" class="wcipc-import-progress" style="display:none;">
								<div class="wcipc-import-progress-row">
									<span id="fc-slider-import-progress-label"><?php esc_html_e( 'Starting slider import…', 'funnelcrafts' ); ?></span>
									<strong id="fc-slider-import-progress-pct">0%</strong>
								</div>
								<div class="wcipc-import-progress-track">
									<div id="fc-slider-import-progress-fill" class="wcipc-import-progress-fill" style="width:0%;"></div>
								</div>
							</div>

							<!-- Collapsible Import Options -->
							<div class="wcipc-import-options-wrap">
								<div class="wcipc-import-collapse">
									<button type="button" id="fc-toggle-slider-import-opts" class="wcipc-import-collapse-btn" aria-expanded="false" aria-controls="fc-slider-import-opts-wrap">
										<span><?php esc_html_e( 'Customize Slider Name & Import Options', 'funnelcrafts' ); ?></span>
										<svg class="wcipc-collapse-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"/></svg>
									</button>
									<div id="fc-slider-import-opts-wrap" class="wcipc-import-collapse-body" style="display:none;">
										<div class="wcipc-import-collapse-inner">
											<div class="wcipc-import-name-field">
												<label for="fc_slider_import_name" class="wcipc-import-name-label"><?php esc_html_e( 'Custom Slider Name', 'funnelcrafts' ); ?></label>
												<input type="text" id="fc_slider_import_name" name="fc_slider_import_name" class="wcipc-input" placeholder="<?php esc_attr_e( 'Leave blank to keep original slider name', 'funnelcrafts' ); ?>">
											</div>

											<label class="wcipc-toggle-tile" style="padding:11px 14px;">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Download & Import Full-Quality Slide Images', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Sideloads original slide images into this store’s Media Library automatically', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="fc_slider_import_images" value="1" checked="checked">
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>

											<label class="wcipc-toggle-tile" style="padding:11px 14px;">
												<span>
													<span class="wcipc-toggle-title"><?php esc_html_e( 'Publish Slider Immediately', 'funnelcrafts' ); ?></span>
													<span class="wcipc-toggle-sub"><?php esc_html_e( 'Make imported slider ready for shortcodes & Elementor right away (uncheck to save as Draft)', 'funnelcrafts' ); ?></span>
												</span>
												<span class="wcipc-switch">
													<input type="checkbox" name="fc_slider_publish" value="1" checked="checked">
													<span class="wcipc-switch-slider"></span>
												</span>
											</label>
										</div>
									</div>
								</div>
							</div>
						</div>

						<div class="wcipc-modal-footer">
							<button type="button" id="fc-slider-import-cancel" class="wcipc-btn wcipc-btn--secondary"><?php esc_html_e( 'Cancel', 'funnelcrafts' ); ?></button>
							<button type="submit" id="fc-slider-import-submit" class="wcipc-btn wcipc-btn--primary" disabled="disabled">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
								<span><?php esc_html_e( 'Import Slider', 'funnelcrafts' ); ?></span>
							</button>
						</div>
					</form>
				</div>
			</div>

			<!-- FLOATING TOAST -->
			<div id="wcipc-toast" role="status" aria-live="polite">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#818cf8" stroke-width="2.8"><polyline points="20 6 9 17 4 12"/></svg>
				<span class="wcipc-toast-msg"></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Build display title and status metadata for a Product-Specific Custom Fields Rule Card.
	 */
	private function resolve_sp_rule_summary( $rule_scope, array $selected_prod_names, array $selected_cat_names ) {
		if ( 'all' === $rule_scope ) {
			return array(
				'title'      => __( 'All Products (Global Override)', 'funnelcrafts' ),
				'has_target' => true,
				'badge_cls'  => 'wcipc-pill--amber',
				'badge_text' => __( 'Global', 'funnelcrafts' ),
			);
		}
		if ( 'categories' === $rule_scope ) {
			$cnt = count( $selected_cat_names );
			if ( 0 === $cnt ) {
				return array(
					'title'      => __( 'Select Product Categories First', 'funnelcrafts' ),
					'has_target' => false,
					'badge_cls'  => 'wcipc-pill--amber',
					'badge_text' => __( 'No category selected', 'funnelcrafts' ),
				);
			}
			$title = ( 1 === $cnt )
				? $selected_cat_names[0]
				: sprintf( '%1$s (+%2$d %3$s)', $selected_cat_names[0], $cnt - 1, _n( 'category', 'categories', $cnt - 1, 'funnelcrafts' ) );
			return array(
				'title'      => $title,
				'has_target' => true,
				'badge_cls'  => '',
				'badge_text' => '',
			);
		}

		$cnt = count( $selected_prod_names );
		if ( 0 === $cnt ) {
			return array(
				'title'      => __( 'Search & Select Product(s) First', 'funnelcrafts' ),
				'has_target' => false,
				'badge_cls'  => 'wcipc-pill--amber',
				'badge_text' => __( 'No product selected', 'funnelcrafts' ),
			);
		}
		$title = ( 1 === $cnt )
			? $selected_prod_names[0]
			: sprintf( '%1$s (+%2$d %3$s)', $selected_prod_names[0], $cnt - 1, __( 'more', 'funnelcrafts' ) );
		return array(
			'title'      => $title,
			'has_target' => true,
			'badge_cls'  => '',
			'badge_text' => '',
		);
	}

	/**
	 * Render a single collapsible Product-Specific Custom Fields Rule Card (collapsed by default with product name title).
	 */
	private function render_sp_product_rule_card( $rule_idx, array $rule, array $product_cats ) {
		$rule_idx    = intval( $rule_idx );
		$rule_id     = ! empty( $rule['id'] ) ? sanitize_key( $rule['id'] ) : 'rule_' . ( $rule_idx + 1 );
		$rule_label  = isset( $rule['label'] ) ? (string) $rule['label'] : '';
		$rule_en     = array_key_exists( 'enabled', $rule ) ? ! empty( $rule['enabled'] ) : true;
		$rule_scope  = isset( $rule['scope'] ) && in_array( $rule['scope'], array( 'specific_products', 'categories', 'all' ), true )
			? $rule['scope']
			: 'specific_products';
		$product_ids = isset( $rule['product_ids'] ) && is_array( $rule['product_ids'] ) ? array_map( 'intval', $rule['product_ids'] ) : array();
		$cat_ids     = isset( $rule['category_ids'] ) && is_array( $rule['category_ids'] ) ? array_map( 'intval', $rule['category_ids'] ) : array();
		$fields      = isset( $rule['fields'] ) && is_array( $rule['fields'] ) ? $rule['fields'] : array();
		$prefix      = 'wcipc_sp_product_rules[' . $rule_idx . ']';

		$selected_prods      = array();
		$selected_prod_names = array();
		foreach ( $product_ids as $pid ) {
			$prod = wc_get_product( $pid );
			if ( ! $prod ) {
				continue;
			}
			$pname                   = wp_strip_all_tags( $prod->get_formatted_name() );
			$selected_prods[ $pid ]  = $pname;
			$selected_prod_names[]   = $pname;
		}

		$selected_cat_names = array();
		foreach ( $product_cats as $pcat ) {
			if ( in_array( intval( $pcat->term_id ), $cat_ids, true ) ) {
				$selected_cat_names[] = $pcat->name;
			}
		}

		$summary   = $this->resolve_sp_rule_summary( $rule_scope, $selected_prod_names, $selected_cat_names );
		$body_id   = 'wcipc_sp_rule_body_' . $rule_idx;
		$field_cnt = count( $fields );
		?>
		<div class="wcipc-sp-rule-card wcipc-collapsible-card is-collapsed" data-rule-idx="<?php echo esc_attr( $rule_idx ); ?>">
			<input type="hidden" class="wcipc-sp-rule-id" name="<?php echo esc_attr( $prefix ); ?>[id]" value="<?php echo esc_attr( $rule_id ); ?>">
			<div class="wcipc-sp-rule-head wcipc-collapsible-head">
				<div class="wcipc-sp-rule-title-wrap">
					<label class="wcipc-switch" title="<?php esc_attr_e( 'Enable Rule', 'funnelcrafts' ); ?>">
						<input type="checkbox" class="wcipc-sp-live-input wcipc-sp-rule-enabled" name="<?php echo esc_attr( $prefix ); ?>[enabled]" value="1" <?php checked( $rule_en ); ?>>
						<span class="wcipc-switch-slider"></span>
					</label>
					<span class="wcipc-sp-rule-display-title<?php echo $summary['has_target'] ? '' : ' is-placeholder'; ?>">
						<?php echo esc_html( $summary['title'] ); ?>
					</span>
					<?php if ( '' !== $summary['badge_text'] ) : ?>
						<span class="wcipc-pill wcipc-sp-rule-status-pill <?php echo esc_attr( $summary['badge_cls'] ); ?>"><?php echo esc_html( $summary['badge_text'] ); ?></span>
					<?php else : ?>
						<span class="wcipc-pill wcipc-sp-rule-status-pill" style="display:none;"></span>
					<?php endif; ?>
				</div>
				<div class="wcipc-collapsible-head-meta">
					<span class="wcipc-collapsible-status wcipc-sp-rule-field-count<?php echo $field_cnt > 0 ? ' is-has-code' : ''; ?>">
						<?php
						printf(
							/* translators: %d: field count */
							esc_html( _n( '%d field', '%d fields', $field_cnt, 'funnelcrafts' ) ),
							$field_cnt
						);
						?>
					</span>
					<button type="button" class="wcipc-collapsible-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $body_id ); ?>">
						<span class="wcipc-collapsible-toggle-text"><?php esc_html_e( 'Expand', 'funnelcrafts' ); ?></span>
						<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
				</div>
			</div>

			<div id="<?php echo esc_attr( $body_id ); ?>" class="wcipc-sp-rule-body wcipc-collapsible-body" style="display:none;">
				<div class="wcipc-sp-search-first-notice" style="<?php echo $summary['has_target'] ? 'display:none;' : ''; ?>">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
					<span><?php esc_html_e( 'Step 1: Search for a target product (by Name, SKU, or ID) or paste Product ID(s) first before adding fields below.', 'funnelcrafts' ); ?></span>
				</div>

				<div class="wcipc-sp-rule-target-bar">
					<div class="wcipc-sp-rule-scope-col">
						<label><?php esc_html_e( 'Apply Fields To', 'funnelcrafts' ); ?></label>
						<select class="wcipc-select wcipc-sp-rule-scope" name="<?php echo esc_attr( $prefix ); ?>[scope]">
							<option value="specific_products" <?php selected( $rule_scope, 'specific_products' ); ?>><?php esc_html_e( 'Specific Product(s) (Recommended)', 'funnelcrafts' ); ?></option>
							<option value="categories" <?php selected( $rule_scope, 'categories' ); ?>><?php esc_html_e( 'Specific Product Categories', 'funnelcrafts' ); ?></option>
							<option value="all" <?php selected( $rule_scope, 'all' ); ?>><?php esc_html_e( 'All Products (Global Override)', 'funnelcrafts' ); ?></option>
						</select>
						<div style="margin-top:10px;">
							<label><?php esc_html_e( 'Optional Note / Group Name', 'funnelcrafts' ); ?></label>
							<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-rule-label" name="<?php echo esc_attr( $prefix ); ?>[label]" value="<?php echo esc_attr( $rule_label ); ?>" placeholder="<?php esc_attr_e( 'e.g. Summer Drop / Trouser', 'funnelcrafts' ); ?>">
						</div>
					</div>

					<div class="wcipc-sp-rule-target-panel" data-scope-panel="specific_products" style="<?php echo 'specific_products' === $rule_scope ? '' : 'display:none;'; ?>">
						<label><?php esc_html_e( 'Search Target Product(s) First (Name, SKU, or Product ID)', 'funnelcrafts' ); ?></label>
						<select
							class="wc-product-search wcipc-sp-rule-products"
							multiple="multiple"
							style="width:100%;"
							name="<?php echo esc_attr( $prefix ); ?>[product_ids][]"
							data-placeholder="<?php esc_attr_e( 'Search for a product first by name, SKU, or ID…', 'funnelcrafts' ); ?>"
							data-action="woocommerce_json_search_products"
						>
							<?php foreach ( $selected_prods as $pid => $pname ) : ?>
								<option value="<?php echo esc_attr( $pid ); ?>" selected="selected"><?php echo esc_html( $pname ); ?></option>
							<?php endforeach; ?>
						</select>
						<div class="wcipc-sp-id-quick-row">
							<input type="text" class="wcipc-input wcipc-sp-id-quick-input" placeholder="<?php esc_attr_e( 'Or quickly paste Product IDs (e.g. 101, 205, 310)', 'funnelcrafts' ); ?>">
							<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-id-quick-add"><?php esc_html_e( 'Add IDs', 'funnelcrafts' ); ?></button>
						</div>
					</div>

					<div class="wcipc-sp-rule-target-panel" data-scope-panel="categories" style="<?php echo 'categories' === $rule_scope ? '' : 'display:none;'; ?>">
						<label><?php esc_html_e( 'Select Product Categories First', 'funnelcrafts' ); ?></label>
						<select
							class="wc-enhanced-select wcipc-sp-rule-cats"
							multiple="multiple"
							style="width:100%;"
							name="<?php echo esc_attr( $prefix ); ?>[category_ids][]"
							data-placeholder="<?php esc_attr_e( 'Select categories…', 'funnelcrafts' ); ?>"
						>
							<?php foreach ( $product_cats as $pcat ) : ?>
								<option value="<?php echo esc_attr( $pcat->term_id ); ?>" <?php echo in_array( intval( $pcat->term_id ), $cat_ids, true ) ? 'selected="selected"' : ''; ?>>
									<?php echo esc_html( $pcat->name ); ?> (<?php echo intval( $pcat->count ); ?>)
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="wcipc-sp-rule-target-panel" data-scope-panel="all" style="<?php echo 'all' === $rule_scope ? '' : 'display:none;'; ?>">
						<p class="wcipc-help" style="margin:6px 0 0;color:#b45309;">
							<?php esc_html_e( 'This rule currently applies to ALL WooCommerce products. Switch "Apply Fields To" above to Specific Product(s) or Categories to target only chosen items.', 'funnelcrafts' ); ?>
						</p>
					</div>
				</div>

				<div class="wcipc-sp-rule-fields-toolbar">
					<strong><?php esc_html_e( 'Step 2: Configure Size, Color & Custom Fields', 'funnelcrafts' ); ?></strong>
					<div class="wcipc-sp-rule-head-actions">
						<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="size">+ <?php esc_html_e( 'Size', 'funnelcrafts' ); ?></button>
						<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="color">+ <?php esc_html_e( 'Color', 'funnelcrafts' ); ?></button>
						<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="color_note">+ <?php esc_html_e( 'Color Note', 'funnelcrafts' ); ?></button>
						<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="blank">+ <?php esc_html_e( 'Field', 'funnelcrafts' ); ?></button>
						<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-rule" title="<?php esc_attr_e( 'Delete Rule', 'funnelcrafts' ); ?>"><?php esc_html_e( 'Remove Rule', 'funnelcrafts' ); ?></button>
					</div>
				</div>

				<div class="wcipc-inner-table-box" style="margin-bottom:0;">
					<table class="wcipc-table wcipc-table-sm wcipc-sp-rule-fields-table">
						<thead>
							<tr>
								<th style="width:36px;text-align:center;" aria-label="<?php esc_attr_e( 'Reorder', 'funnelcrafts' ); ?>"></th>
								<th style="width:165px;"><?php esc_html_e( 'Label', 'funnelcrafts' ); ?></th>
								<th style="width:160px;"><?php esc_html_e( 'Field Type', 'funnelcrafts' ); ?></th>
								<th><?php esc_html_e( 'Options / Default Value / CRM Key', 'funnelcrafts' ); ?></th>
								<th style="width:76px;text-align:center;"><?php esc_html_e( 'Required', 'funnelcrafts' ); ?></th>
								<th style="width:116px;"><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></th>
								<th style="width:74px;"><?php esc_html_e( 'Order', 'funnelcrafts' ); ?></th>
								<th style="width:84px;"><?php esc_html_e( 'Action', 'funnelcrafts' ); ?></th>
							</tr>
						</thead>
						<tbody class="wcipc-sortable-tbody" data-sort-type="sp_rule_fields">
							<?php foreach ( $fields as $cf_idx => $sp_cf ) : ?>
								<tr class="wcipc-sp-cf-row">
									<td style="text-align:center;"><?php $this->render_drag_handle(); ?></td>
									<td>
										<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][key]" value="<?php echo esc_attr( $sp_cf['key'] ); ?>">
										<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-label" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][label]" value="<?php echo esc_attr( $sp_cf['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. সাইজ / Size', 'funnelcrafts' ); ?>">
									</td>
									<td>
										<select class="wcipc-select wcipc-sp-live-input wcipc-sp-cf-type" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][type]">
											<option value="select" <?php selected( $sp_cf['type'], 'select' ); ?>><?php esc_html_e( 'Select Dropdown', 'funnelcrafts' ); ?></option>
											<option value="wcipc_radio_icon" <?php selected( $sp_cf['type'], 'wcipc_radio_icon' ); ?>><?php esc_html_e( 'Radio (with Icons)', 'funnelcrafts' ); ?></option>
											<option value="radio" <?php selected( $sp_cf['type'], 'radio' ); ?>><?php esc_html_e( 'Standard Radio', 'funnelcrafts' ); ?></option>
											<option value="text" <?php selected( $sp_cf['type'], 'text' ); ?>><?php esc_html_e( 'Text Input', 'funnelcrafts' ); ?></option>
											<option value="textarea" <?php selected( $sp_cf['type'], 'textarea' ); ?>><?php esc_html_e( 'Textarea', 'funnelcrafts' ); ?></option>
										</select>
									</td>
									<td>
										<textarea rows="2" class="wcipc-textarea wcipc-sp-live-input wcipc-sp-cf-options" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][options]" placeholder="<?php esc_attr_e( 'e.g. 32, 34, 36, 38, 40', 'funnelcrafts' ); ?>"><?php echo esc_textarea( $sp_cf['options'] ?? '' ); ?></textarea>
										<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-default" style="margin-top:6px;" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][default]" value="<?php echo esc_attr( $sp_cf['default'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Default Value (optional, e.g. 36)', 'funnelcrafts' ); ?>">
										<?php $this->render_crm_key_select( $prefix . '[fields][' . esc_attr( $cf_idx ) . '][crm_key]', $sp_cf['crm_key'] ?? 'auto' ); ?>
									</td>
									<td style="text-align:center;">
										<label class="wcipc-switch">
											<input type="checkbox" class="wcipc-sp-live-input wcipc-sp-cf-req" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][required]" value="1" <?php checked( ! empty( $sp_cf['required'] ) ); ?>>
											<span class="wcipc-switch-slider"></span>
										</label>
									</td>
									<td>
										<select class="wcipc-select wcipc-sp-live-input wcipc-sp-cf-width" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][width]">
											<option value="full" <?php selected( $sp_cf['width'] ?? 'full', 'full' ); ?>><?php esc_html_e( 'Full Width', 'funnelcrafts' ); ?></option>
											<option value="half" <?php selected( $sp_cf['width'] ?? 'full', 'half' ); ?>><?php esc_html_e( 'Half Width', 'funnelcrafts' ); ?></option>
										</select>
									</td>
									<td>
										<input type="number" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-prio" style="width:68px;" name="<?php echo esc_attr( $prefix ); ?>[fields][<?php echo esc_attr( $cf_idx ); ?>][priority]" value="<?php echo esc_attr( intval( $sp_cf['priority'] ?? 120 ) ); ?>">
									</td>
									<td>
										<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-cf-row"><?php esc_html_e( 'Remove', 'funnelcrafts' ); ?></button>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}
}

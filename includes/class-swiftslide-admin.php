<?php
/**
 * Professional Studio Dashboard & Meta Persistence for SwiftSlide.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SwiftSlide_Admin {

	private const SLD_ADM_SEAL = 'c401148be304707fd7932ab7a8065c8814cb21c4fa270807ebe7dc96f7ed50fa';

	/**
	 * Shared FunnelCrafts license controller.
	 *
	 * @var WCIPC_License|null
	 */
	private static $license = null;

	/**
	 * Bind the main FunnelCrafts license instance.
	 *
	 * @param WCIPC_License $license License instance.
	 */
	public static function set_license( WCIPC_License $license ) {
		self::$license = $license;
	}

	/**
	 * Check whether Sliders Studio admin features are unlocked under the main FunnelCrafts license.
	 *
	 * @return bool
	 */
	public static function is_authorized() {
		if ( ! ( self::$license instanceof WCIPC_License ) ) {
			return false;
		}
		return self::$license->verify_module_guard( 'wcipc_sld_adm_guard', self::SLD_ADM_SEAL );
	}

	/**
	 * Initialize admin hooks.
	 */
	public static function init() {
		add_action( 'load-edit.php', array( __CLASS__, 'enforce_license_on_cpt_screens' ) );
		add_action( 'load-post.php', array( __CLASS__, 'enforce_license_on_cpt_screens' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'enforce_license_on_cpt_screens' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'edit_form_after_title', array( __CLASS__, 'render_studio' ) );
		add_action( 'save_post_' . SWIFTSLIDE_CPT, array( __CLASS__, 'save_slider' ), 10, 2 );
		add_filter( 'get_user_option_screen_layout_' . SWIFTSLIDE_CPT, array( __CLASS__, 'force_single_column' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_placeholder' ), 10, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'cleanup_meta_boxes' ), 99 );
		add_filter( 'parent_file', array( __CLASS__, 'highlight_parent_menu' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_submenu' ) );
	}

	/**
	 * Force single-column full-width layout on the SwiftSlide editor screen.
	 *
	 * @return int
	 */
	
	/**
	 * Keep the FunnelCrafts top-level menu expanded when editing or listing sliders.
	 */
	
	/**
	 * Redirect unlicensed direct access to Sliders Studio CPT screens back to the FunnelCrafts License Activation gate.
	 */
	public static function enforce_license_on_cpt_screens() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || SWIFTSLIDE_CPT !== $screen->post_type ) {
			return;
		}
		if ( self::is_authorized() ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=wc-instant-checkout' ) );
		exit;
	}

	public static function highlight_parent_menu( $parent_file ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return $parent_file;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && SWIFTSLIDE_CPT === $screen->post_type ) {
			return 'wc-instant-checkout';
		}
		return $parent_file;
	}

	/**
	 * Highlight FunnelCrafts -> Sliders Studio in the left sidebar when editing sliders.
	 */
	public static function highlight_submenu( $submenu_file ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return $submenu_file;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && SWIFTSLIDE_CPT === $screen->post_type ) {
			return 'wc-instant-checkout&view=sliders';
		}
		return $submenu_file;
	}

	public static function force_single_column() {
		return 1;
	}

	/**
	 * Remove noisy third-party or unused meta boxes on the slider studio screen.
	 */
	public static function cleanup_meta_boxes() {
		remove_meta_box( 'slugdiv', SWIFTSLIDE_CPT, 'normal' );
	}

	/**
	 * Custom title input placeholder.
	 *
	 * @param string  $placeholder Default placeholder.
	 * @param WP_Post $post        Current post.
	 * @return string
	 */
	public static function title_placeholder( $placeholder, $post ) {
		if ( $post && SWIFTSLIDE_CPT === $post->post_type ) {
			return __( 'Enter slider name (e.g., Homepage Hero Gallery)…', 'funnelcrafts' );
		}
		return $placeholder;
	}

	/**
	 * Enqueue Studio CSS/JS and WordPress Media Library on SwiftSlide edit screens.
	 *
	 * @param string $hook Current admin hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || SWIFTSLIDE_CPT !== $screen->post_type ) {
			return;
		}

		global $post;
		$post_id  = $post ? (int) $post->ID : 0;
		$slides   = $post_id ? SwiftSlide_Sanitizer::get_slider_slides( $post_id ) : array();
		$settings = $post_id ? SwiftSlide_Sanitizer::get_slider_settings( $post_id ) : SwiftSlide_Sanitizer::get_default_settings();

		wp_enqueue_media();
		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_enqueue_style(
			'swiftslide-frontend',
			SWIFTSLIDE_PLUGIN_URL . 'assets/css/swiftslide-frontend.css',
			array(),
			SWIFTSLIDE_VERSION
		);

		wp_enqueue_script(
			'swiftslide-frontend',
			SWIFTSLIDE_PLUGIN_URL . 'assets/js/swiftslide-frontend.js',
			array(),
			SWIFTSLIDE_VERSION,
			true
		);

		wp_enqueue_style(
			'swiftslide-admin',
			SWIFTSLIDE_PLUGIN_URL . 'assets/css/swiftslide-admin.css',
			array( 'swiftslide-frontend' ),
			SWIFTSLIDE_VERSION
		);

		wp_enqueue_script(
			'swiftslide-admin',
			SWIFTSLIDE_PLUGIN_URL . 'assets/js/swiftslide-admin.js',
			array( 'jquery', 'jquery-ui-sortable', 'swiftslide-frontend' ),
			SWIFTSLIDE_VERSION,
			true
		);

		wp_localize_script(
			'swiftslide-admin',
			'SwiftSlideAdminData',
			array(
				'postId'   => $post_id,
				'slides'   => $slides,
				'settings' => $settings,
				'i18n'     => array(
					'mediaTitle'      => __( 'Select or Upload Slider Images', 'funnelcrafts' ),
					'mediaButton'     => __( 'Add to FunnelCrafts Slider', 'funnelcrafts' ),
					'copied'          => __( 'Copied!', 'funnelcrafts' ),
					'copyShortcode'   => __( 'Copy Shortcode', 'funnelcrafts' ),
					'confirmClear'    => __( 'Remove all images from this slider?', 'funnelcrafts' ),
					'slideLabel'      => __( 'Slide', 'funnelcrafts' ),
					'editDetails'     => __( 'Edit slide details', 'funnelcrafts' ),
					'duplicateSlide'  => __( 'Duplicate slide', 'funnelcrafts' ),
					'removeSlide'     => __( 'Remove slide', 'funnelcrafts' ),
					'dragToReorder'   => __( 'Drag to reorder', 'funnelcrafts' ),
					'desktopSummary'  => __( 'Desktop Preview', 'funnelcrafts' ),
					'mobileSummary'   => __( 'Mobile Preview', 'funnelcrafts' ),
					'saving'          => __( 'Saving…', 'funnelcrafts' ),
				),
			)
		);
	}

	/**
	 * Render the SwiftSlide Studio Dashboard inside the CPT editor.
	 *
	 * @param WP_Post $post Current slider post object.
	 */
	public static function render_studio( $post ) {
		if ( ! $post || SWIFTSLIDE_CPT !== $post->post_type ) {
			return;
		}

		if ( ! self::is_authorized() ) {
			echo '<div class="notice notice-error" style="padding:18px 20px;margin:16px 0;border-radius:10px;">'
				. '<p style="margin:0 0 10px;font-size:14px;"><strong>'
				. esc_html__( 'FunnelCrafts Pro License Required:', 'funnelcrafts' )
				. '</strong> '
				. esc_html__( 'Sliders Studio is included under the main FunnelCrafts license. Please activate your license key to create or edit sliders.', 'funnelcrafts' )
				. '</p>'
				. '<a href="' . esc_url( admin_url( 'admin.php?page=wc-instant-checkout' ) ) . '" class="button button-primary">'
				. esc_html__( 'Activate FunnelCrafts License', 'funnelcrafts' )
				. '</a></div>';
			return;
		}

		$post_id      = (int) $post->ID;
		$slides       = SwiftSlide_Sanitizer::get_slider_slides( $post_id );
		$settings     = SwiftSlide_Sanitizer::get_slider_settings( $post_id );
		$presets      = SwiftSlide_Sanitizer::get_aspect_ratio_presets();
		$shortcode    = sprintf( '[funnelcrafts_slider id="%d"]', $post_id );
		$is_published = ( 'publish' === $post->post_status );

		wp_nonce_field( 'swiftslide_save_slider', 'swiftslide_meta_nonce' );
		?>
		<input type="hidden" id="swiftslide-slides-json" name="swiftslide_slides_json" value="<?php echo esc_attr( wp_json_encode( $slides ) ); ?>" />

		<div id="swiftslide-studio" class="ss-studio">
			<!-- Top Studio Bar -->
			<header class="ss-studio-header">
				<div class="ss-brand">
					<a href="<?php echo esc_url( class_exists( 'WooCommerce' ) ? admin_url( 'admin.php?page=wc-instant-checkout&view=sliders' ) : admin_url( 'edit.php?post_type=' . SWIFTSLIDE_CPT ) ); ?>" class="ss-back-pill" title="<?php esc_attr_e( 'Back to FunnelCrafts Sliders Studio', 'funnelcrafts' ); ?>">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
						<span><?php esc_html_e( 'All Sliders', 'funnelcrafts' ); ?></span>
					</a>
					<div class="ss-brand-icon" aria-hidden="true">
						<img src="<?php echo esc_url( FUNNELCRAFTS_URL . 'assets/images/logo.svg' ); ?>" alt="FunnelCrafts" width="38" height="38" style="display:block;width:38px;height:38px;border-radius:10px;" />
					</div>
					<div>
						<div class="ss-brand-title">
							<span>FunnelCrafts</span>
							<span class="ss-module-chip"><?php esc_html_e( 'Sliders Studio', 'funnelcrafts' ); ?></span>
							<span class="ss-badge <?php echo $is_published ? 'ss-badge-live' : 'ss-badge-draft'; ?>">
								<?php echo $is_published ? esc_html__( 'Published', 'funnelcrafts' ) : esc_html__( 'Unsaved Draft', 'funnelcrafts' ); ?>
							</span>
						</div>
						<p class="ss-brand-sub"><?php esc_html_e( 'Visual Responsive Slider Studio — Center-Aligned Desktop & Mobile Engine', 'funnelcrafts' ); ?></p>
					</div>
				</div>

				<div class="ss-header-actions">
					<div class="ss-shortcode-box" title="<?php esc_attr_e( 'Paste this shortcode into any page, post, or widget', 'funnelcrafts' ); ?>">
						<span class="ss-shortcode-label"><?php esc_html_e( 'Shortcode', 'funnelcrafts' ); ?></span>
						<code id="ss-shortcode-text"><?php echo esc_html( $shortcode ); ?></code>
						<button type="button" id="ss-copy-shortcode" class="ss-btn ss-btn-ghost ss-btn-sm" data-copy="<?php echo esc_attr( $shortcode ); ?>">
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
							<span><?php esc_html_e( 'Copy', 'funnelcrafts' ); ?></span>
						</button>
					</div>

					<?php if ( $post_id > 0 && 'auto-draft' !== $post->post_status ) :
						$ss_export_url = wp_nonce_url(
							add_query_arg(
								array(
									'action'    => 'wcipc_export_slider',
									'slider_id' => $post_id,
								),
								admin_url( 'admin-post.php' )
							),
							'wcipc_export_slider_' . $post_id
						);
						?>
						<a href="<?php echo esc_url( $ss_export_url ); ?>" class="ss-btn ss-btn-ghost" title="<?php esc_attr_e( 'Export this slider as a portable JSON file for another FunnelCrafts store', 'funnelcrafts' ); ?>">
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
							<span><?php esc_html_e( 'Export JSON', 'funnelcrafts' ); ?></span>
						</a>
					<?php endif; ?>

					<button type="button" id="ss-save-trigger" class="ss-btn ss-btn-primary">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
						<span><?php echo $is_published ? esc_html__( 'Update Slider', 'funnelcrafts' ) : esc_html__( 'Publish Slider', 'funnelcrafts' ); ?></span>
					</button>
				</div>
			</header>

			<!-- Two-Column Studio Workspace -->
			<div class="ss-workspace">
				<!-- LEFT: Live Preview + Slide Manager -->
				<div class="ss-main-column">
					<!-- Live Interactive Preview Card -->
					<section class="ss-card ss-preview-card">
						<div class="ss-card-header ss-preview-header">
							<div class="ss-card-title-group">
								<span class="ss-live-dot" aria-hidden="true"></span>
								<h2><?php esc_html_e( 'Live Interactive Preview', 'funnelcrafts' ); ?></h2>
								<span id="ss-preview-meta-pill" class="ss-meta-pill"></span>
							</div>

							<div class="ss-preview-controls">
								<div class="ss-segmented" role="tablist" aria-label="<?php esc_attr_e( 'Preview Viewport', 'funnelcrafts' ); ?>">
									<button type="button" class="ss-seg-btn is-active" data-viewport="desktop" role="tab" aria-selected="true">
										<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
										<span><?php esc_html_e( 'Desktop', 'funnelcrafts' ); ?></span>
									</button>
									<button type="button" class="ss-seg-btn" data-viewport="mobile" role="tab" aria-selected="false">
										<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
										<span><?php esc_html_e( 'Mobile', 'funnelcrafts' ); ?></span>
									</button>
								</div>

								<button type="button" id="ss-preview-refresh" class="ss-icon-btn" title="<?php esc_attr_e( 'Restart preview animation', 'funnelcrafts' ); ?>">
									<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
								</button>
							</div>
						</div>

						<div class="ss-preview-canvas is-desktop-mode" id="ss-preview-canvas">
							<div class="ss-device-frame" id="ss-device-frame">
								<div class="ss-device-notch" aria-hidden="true"></div>
								<div id="ss-live-preview-mount" class="ss-live-preview-mount"></div>
								<div id="ss-preview-empty" class="ss-empty-stage">
									<div class="ss-empty-icon">
										<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
									</div>
									<h3><?php esc_html_e( 'Your Live Slider Preview Appears Here', 'funnelcrafts' ); ?></h3>
									<p><?php esc_html_e( 'Upload or pick images from your Media Library to preview desktop & mobile aspect ratios, drag/touch gestures, and speeds in real time.', 'funnelcrafts' ); ?></p>
									<button type="button" class="ss-btn ss-btn-primary ss-add-images-trigger">
										<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
										<span><?php esc_html_e( 'Select or Upload Images', 'funnelcrafts' ); ?></span>
									</button>
								</div>
							</div>
							<div class="ss-preview-hint">
								<span><?php esc_html_e( 'Interactive preview: try clicking & dragging, hovering arrows, or switching between Desktop and Mobile views above.', 'funnelcrafts' ); ?></span>
							</div>
						</div>
					</section>

					<!-- Slides Media Manager Card -->
					<section class="ss-card ss-media-card">
						<div class="ss-card-header">
							<div class="ss-card-title-group">
								<h2><?php esc_html_e( 'Slider Images', 'funnelcrafts' ); ?></h2>
								<span id="ss-slides-count-badge" class="ss-count-badge">0</span>
								<span class="ss-subtle-tip"><?php esc_html_e( 'Drag cards to rearrange slide order', 'funnelcrafts' ); ?></span>
							</div>

							<div class="ss-media-actions">
								<button type="button" id="ss-clear-slides" class="ss-btn ss-btn-danger-ghost ss-btn-sm" style="display:none;">
									<?php esc_html_e( 'Clear All', 'funnelcrafts' ); ?>
								</button>
								<button type="button" class="ss-btn ss-btn-primary ss-btn-sm ss-add-images-trigger">
									<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
									<span><?php esc_html_e( 'Add / Upload Images', 'funnelcrafts' ); ?></span>
								</button>
							</div>
						</div>

						<div class="ss-media-body">
							<div id="ss-slides-grid" class="ss-slides-grid"></div>
							<div id="ss-slides-empty-note" class="ss-slides-empty-note">
								<p><?php esc_html_e( 'No images added yet. Click "Add / Upload Images" to pick multiple photos at once.', 'funnelcrafts' ); ?></p>
							</div>
						</div>
					</section>
				</div>

				<!-- RIGHT: Tabbed Settings Inspector -->
				<aside class="ss-settings-column">
					<div class="ss-card ss-inspector-card">
						<div class="ss-tabs-nav" role="tablist">
							<button type="button" class="ss-tab-btn is-active" data-tab="desktop" role="tab" aria-selected="true">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
								<span><?php esc_html_e( 'Desktop', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="ss-tab-btn" data-tab="mobile" role="tab" aria-selected="false">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
								<span><?php esc_html_e( 'Mobile', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="ss-tab-btn" data-tab="controls" role="tab" aria-selected="false">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
								<span><?php esc_html_e( 'Controls', 'funnelcrafts' ); ?></span>
							</button>
							<button type="button" class="ss-tab-btn" data-tab="style" role="tab" aria-selected="false">
								<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/></svg>
								<span><?php esc_html_e( 'Style', 'funnelcrafts' ); ?></span>
							</button>
						</div>

						<div class="ss-tabs-body">
							<!-- TAB 1: DESKTOP SETTINGS -->
							<div class="ss-tab-panel is-active" data-tab-panel="desktop">
								<div class="ss-field">
									<div class="ss-field-head">
										<label><?php esc_html_e( 'Images Displayed at Once (Desktop)', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill" data-display-for="desktop_slides_to_show"><?php echo esc_html( (int) $settings['desktop_slides_to_show'] ); ?></span>
									</div>
									<div class="ss-count-selector" role="radiogroup">
										<?php for ( $i = 1; $i <= 6; $i++ ) : ?>
											<label class="ss-count-option <?php echo (int) $settings['desktop_slides_to_show'] === $i ? 'is-selected' : ''; ?>">
												<input
													type="radio"
													name="swiftslide_settings[desktop_slides_to_show]"
													value="<?php echo esc_attr( $i ); ?>"
													data-setting="desktop_slides_to_show"
													<?php checked( (int) $settings['desktop_slides_to_show'], $i ); ?>
												/>
												<span><?php echo esc_html( $i ); ?></span>
											</label>
										<?php endfor; ?>
									</div>
									<p class="ss-help"><?php esc_html_e( 'Choose 1 to 6 slides visible simultaneously on desktop screens.', 'funnelcrafts' ); ?></p>
								</div>

								<div class="ss-field">
									<label for="ss-desktop-ratio"><?php esc_html_e( 'Desktop Image Aspect Ratio', 'funnelcrafts' ); ?></label>
									<div class="ss-ratio-grid" data-ratio-group="desktop_aspect_ratio">
										<?php foreach ( $presets as $key => $label ) : ?>
											<label class="ss-ratio-chip <?php echo $settings['desktop_aspect_ratio'] === $key ? 'is-selected' : ''; ?>">
												<input
													type="radio"
													name="swiftslide_settings[desktop_aspect_ratio]"
													value="<?php echo esc_attr( $key ); ?>"
													data-setting="desktop_aspect_ratio"
													<?php checked( $settings['desktop_aspect_ratio'], $key ); ?>
												/>
												<span class="ss-ratio-code"><?php echo 'custom' === $key ? esc_html__( 'Custom', 'funnelcrafts' ) : esc_html( $key ); ?></span>
											</label>
										<?php endforeach; ?>
									</div>

									<div class="ss-custom-ratio-row" id="ss-desktop-custom-ratio" style="<?php echo 'custom' === $settings['desktop_aspect_ratio'] ? '' : 'display:none;'; ?>">
										<div class="ss-inline-input">
											<span><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></span>
											<input type="number" min="1" max="100" name="swiftslide_settings[desktop_custom_ratio_w]" data-setting="desktop_custom_ratio_w" value="<?php echo esc_attr( (int) $settings['desktop_custom_ratio_w'] ); ?>" />
										</div>
										<span class="ss-ratio-colon">:</span>
										<div class="ss-inline-input">
											<span><?php esc_html_e( 'Height', 'funnelcrafts' ); ?></span>
											<input type="number" min="1" max="100" name="swiftslide_settings[desktop_custom_ratio_h]" data-setting="desktop_custom_ratio_h" value="<?php echo esc_attr( (int) $settings['desktop_custom_ratio_h'] ); ?>" />
										</div>
									</div>
									<p class="ss-help"><?php esc_html_e( 'All desktop images automatically resize and center-align to this ratio.', 'funnelcrafts' ); ?></p>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-desktop-speed"><?php esc_html_e( 'Desktop Autoplay Speed', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="desktop_speed"><?php echo esc_html( (int) $settings['desktop_speed'] ); ?></span> ms</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-desktop-speed" min="500" max="15000" step="100" name="swiftslide_settings[desktop_speed]" data-setting="desktop_speed" value="<?php echo esc_attr( (int) $settings['desktop_speed'] ); ?>" />
									</div>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-desktop-transition"><?php esc_html_e( 'Desktop Transition Speed', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="desktop_transition_speed"><?php echo esc_html( (int) $settings['desktop_transition_speed'] ); ?></span> ms</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-desktop-transition" min="150" max="2000" step="50" name="swiftslide_settings[desktop_transition_speed]" data-setting="desktop_transition_speed" value="<?php echo esc_attr( (int) $settings['desktop_transition_speed'] ); ?>" />
									</div>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-desktop-gap"><?php esc_html_e( 'Desktop Slide Spacing (Gap)', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="desktop_gap"><?php echo esc_html( (int) $settings['desktop_gap'] ); ?></span> px</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-desktop-gap" min="0" max="48" step="2" name="swiftslide_settings[desktop_gap]" data-setting="desktop_gap" value="<?php echo esc_attr( (int) $settings['desktop_gap'] ); ?>" />
									</div>
								</div>
							</div>

							<!-- TAB 2: MOBILE SETTINGS -->
							<div class="ss-tab-panel" data-tab-panel="mobile">
								<?php
								$mobile_cols = max( 1, min( 2, (int) ( $settings['mobile_slides_to_show'] ?? 1 ) ) );
								$mobile_gap  = isset( $settings['mobile_gap'] ) ? (int) $settings['mobile_gap'] : 10;
								?>
								<div class="ss-field">
									<div class="ss-field-head">
										<label><?php esc_html_e( 'Images Displayed at Once (Mobile)', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill" data-display-for="mobile_slides_to_show"><?php echo esc_html( $mobile_cols ); ?></span>
									</div>
									<div class="ss-count-selector" role="radiogroup">
										<?php for ( $m = 1; $m <= 2; $m++ ) : ?>
											<label class="ss-count-option <?php echo $mobile_cols === $m ? 'is-selected' : ''; ?>">
												<input
													type="radio"
													name="swiftslide_settings[mobile_slides_to_show]"
													value="<?php echo esc_attr( $m ); ?>"
													data-setting="mobile_slides_to_show"
													<?php checked( $mobile_cols, $m ); ?>
												/>
												<span><?php echo esc_html( $m ); ?></span>
											</label>
										<?php endfor; ?>
									</div>
									<p class="ss-help"><?php esc_html_e( 'Choose 1 or 2 images visible simultaneously on mobile screens.', 'funnelcrafts' ); ?></p>
								</div>

								<div class="ss-field" id="ss-mobile-gap-field" style="<?php echo ( 2 === $mobile_cols ) ? '' : 'display:none;'; ?>">
									<div class="ss-field-head">
										<label for="ss-mobile-gap"><?php esc_html_e( 'Mobile Slide Spacing (Gap)', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="mobile_gap"><?php echo esc_html( $mobile_gap ); ?></span> px</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-mobile-gap" min="0" max="32" step="2" name="swiftslide_settings[mobile_gap]" data-setting="mobile_gap" value="<?php echo esc_attr( $mobile_gap ); ?>" />
									</div>
									<p class="ss-help"><?php esc_html_e( 'Spacing in pixels between the 2 side-by-side images on mobile.', 'funnelcrafts' ); ?></p>
								</div>

								<div class="ss-field">
									<label><?php esc_html_e( 'Mobile Image Aspect Ratio', 'funnelcrafts' ); ?></label>
									<div class="ss-ratio-grid" data-ratio-group="mobile_aspect_ratio">
										<?php foreach ( $presets as $key => $label ) : ?>
											<label class="ss-ratio-chip <?php echo $settings['mobile_aspect_ratio'] === $key ? 'is-selected' : ''; ?>">
												<input
													type="radio"
													name="swiftslide_settings[mobile_aspect_ratio]"
													value="<?php echo esc_attr( $key ); ?>"
													data-setting="mobile_aspect_ratio"
													<?php checked( $settings['mobile_aspect_ratio'], $key ); ?>
												/>
												<span class="ss-ratio-code"><?php echo 'custom' === $key ? esc_html__( 'Custom', 'funnelcrafts' ) : esc_html( $key ); ?></span>
											</label>
										<?php endforeach; ?>
									</div>

									<div class="ss-custom-ratio-row" id="ss-mobile-custom-ratio" style="<?php echo 'custom' === $settings['mobile_aspect_ratio'] ? '' : 'display:none;'; ?>">
										<div class="ss-inline-input">
											<span><?php esc_html_e( 'Width', 'funnelcrafts' ); ?></span>
											<input type="number" min="1" max="100" name="swiftslide_settings[mobile_custom_ratio_w]" data-setting="mobile_custom_ratio_w" value="<?php echo esc_attr( (int) $settings['mobile_custom_ratio_w'] ); ?>" />
										</div>
										<span class="ss-ratio-colon">:</span>
										<div class="ss-inline-input">
											<span><?php esc_html_e( 'Height', 'funnelcrafts' ); ?></span>
											<input type="number" min="1" max="100" name="swiftslide_settings[mobile_custom_ratio_h]" data-setting="mobile_custom_ratio_h" value="<?php echo esc_attr( (int) $settings['mobile_custom_ratio_h'] ); ?>" />
										</div>
									</div>
									<p class="ss-help"><?php esc_html_e( 'Independent mobile ratio — e.g. use 4:5 or 1:1 on phones while keeping 16:9 on desktop.', 'funnelcrafts' ); ?></p>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-mobile-speed"><?php esc_html_e( 'Mobile Autoplay Speed', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="mobile_speed"><?php echo esc_html( (int) $settings['mobile_speed'] ); ?></span> ms</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-mobile-speed" min="500" max="15000" step="100" name="swiftslide_settings[mobile_speed]" data-setting="mobile_speed" value="<?php echo esc_attr( (int) $settings['mobile_speed'] ); ?>" />
									</div>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-mobile-transition"><?php esc_html_e( 'Mobile Transition Speed', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="mobile_transition_speed"><?php echo esc_html( (int) $settings['mobile_transition_speed'] ); ?></span> ms</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-mobile-transition" min="150" max="2000" step="50" name="swiftslide_settings[mobile_transition_speed]" data-setting="mobile_transition_speed" value="<?php echo esc_attr( (int) $settings['mobile_transition_speed'] ); ?>" />
									</div>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-mobile-breakpoint"><?php esc_html_e( 'Mobile Breakpoint', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="mobile_breakpoint"><?php echo esc_html( (int) $settings['mobile_breakpoint'] ); ?></span> px</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-mobile-breakpoint" min="480" max="1024" step="8" name="swiftslide_settings[mobile_breakpoint]" data-setting="mobile_breakpoint" value="<?php echo esc_attr( (int) $settings['mobile_breakpoint'] ); ?>" />
									</div>
									<p class="ss-help"><?php esc_html_e( 'Screens at or below this width switch automatically to mobile settings.', 'funnelcrafts' ); ?></p>
								</div>
							</div>

							<!-- TAB 3: CONTROLS & INTERACTION -->
							<div class="ss-tab-panel" data-tab-panel="controls">
								<?php
								$toggles = array(
									'autoplay'       => array(
										__( 'Autoplay Slides', 'funnelcrafts' ),
										__( 'Automatically advance slides using your Desktop & Mobile speed settings.', 'funnelcrafts' ),
									),
									'loop'           => array(
										__( 'Infinite Seamless Loop', 'funnelcrafts' ),
										__( 'Continuously loop slides without jumping back to the start.', 'funnelcrafts' ),
									),
									'touch_drag'     => array(
										__( 'Touch Swipe Gesture', 'funnelcrafts' ),
										__( 'Move slides naturally by swiping with fingers on touch devices.', 'funnelcrafts' ),
									),
									'mouse_drag'     => array(
										__( 'Mouse Click & Drag', 'funnelcrafts' ),
										__( 'Click and grab slides with the mouse cursor to slide smoothly.', 'funnelcrafts' ),
									),
									'pause_on_hover' => array(
										__( 'Pause Autoplay on Hover', 'funnelcrafts' ),
										__( 'Pause automatic sliding while the pointer hovers over an image.', 'funnelcrafts' ),
									),
									'hover_move'     => array(
										__( 'Hover-Edge Glide Move', 'funnelcrafts' ),
										__( 'Hovering over the left or right edge gently glides through slides automatically.', 'funnelcrafts' ),
									),
									'show_dots'      => array(
										__( 'Pagination Dots', 'funnelcrafts' ),
										__( 'Show centered clickable indicator dots underneath the slider.', 'funnelcrafts' ),
									),
									'keyboard_nav'   => array(
										__( 'Keyboard Arrow Keys', 'funnelcrafts' ),
										__( 'Allow navigating left and right using keyboard arrow keys.', 'funnelcrafts' ),
									),
								);

								foreach ( $toggles as $key => $copy ) :
									?>
									<label class="ss-toggle-row">
										<div class="ss-toggle-text">
											<strong><?php echo esc_html( $copy[0] ); ?></strong>
											<span><?php echo esc_html( $copy[1] ); ?></span>
										</div>
										<div class="ss-switch">
											<input
												type="checkbox"
												name="swiftslide_settings[<?php echo esc_attr( $key ); ?>]"
												value="1"
												data-setting="<?php echo esc_attr( $key ); ?>"
												<?php checked( ! empty( $settings[ $key ] ) ); ?>
											/>
											<span class="ss-switch-track"></span>
										</div>
									</label>
								<?php endforeach; ?>

								<div class="ss-field ss-field-divider">
									<label for="ss-arrows-mode"><?php esc_html_e( 'Navigation Arrows Visibility', 'funnelcrafts' ); ?></label>
									<select id="ss-arrows-mode" name="swiftslide_settings[arrows_mode]" data-setting="arrows_mode" class="ss-select">
										<option value="hover" <?php selected( $settings['arrows_mode'], 'hover' ); ?>><?php esc_html_e( 'Reveal on Hover (Recommended)', 'funnelcrafts' ); ?></option>
										<option value="always" <?php selected( $settings['arrows_mode'], 'always' ); ?>><?php esc_html_e( 'Always Visible', 'funnelcrafts' ); ?></option>
										<option value="none" <?php selected( $settings['arrows_mode'], 'none' ); ?>><?php esc_html_e( 'Hidden', 'funnelcrafts' ); ?></option>
									</select>
								</div>
							</div>

							<!-- TAB 4: STYLE & APPEARANCE -->
							<div class="ss-tab-panel" data-tab-panel="style">
								<div class="ss-info-banner ss-info-banner-neutral">
									<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="10" x2="6" y2="10"/><line x1="21" y1="6" x2="3" y2="6"/><line x1="21" y1="14" x2="3" y2="14"/><line x1="18" y1="18" x2="6" y2="18"/></svg>
									<div>
										<strong><?php esc_html_e( 'Image Alignment: Always Centered', 'funnelcrafts' ); ?></strong>
										<span><?php esc_html_e( 'Both the slider stage and every slide image remain horizontally & vertically centered across all screen widths.', 'funnelcrafts' ); ?></span>
									</div>
								</div>

								<div class="ss-field">
									<label for="ss-image-fit"><?php esc_html_e( 'Image Auto-Resize Mode', 'funnelcrafts' ); ?></label>
									<select id="ss-image-fit" name="swiftslide_settings[image_fit]" data-setting="image_fit" class="ss-select">
										<option value="cover" <?php selected( $settings['image_fit'], 'cover' ); ?>><?php esc_html_e( 'Auto-Crop & Fill Ratio Centered (Cover)', 'funnelcrafts' ); ?></option>
										<option value="contain" <?php selected( $settings['image_fit'], 'contain' ); ?>><?php esc_html_e( 'Fit Whole Image Inside Ratio Centered (Contain)', 'funnelcrafts' ); ?></option>
									</select>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-border-radius"><?php esc_html_e( 'Image Corner Radius', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="border_radius"><?php echo esc_html( (int) $settings['border_radius'] ); ?></span> px</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-border-radius" min="0" max="48" step="2" name="swiftslide_settings[border_radius]" data-setting="border_radius" value="<?php echo esc_attr( (int) $settings['border_radius'] ); ?>" />
									</div>
								</div>

								<div class="ss-field">
									<div class="ss-field-head">
										<label for="ss-max-width"><?php esc_html_e( 'Max Slider Width (0 = Full Width)', 'funnelcrafts' ); ?></label>
										<span class="ss-value-pill"><span data-display-for="max_width"><?php echo esc_html( (int) $settings['max_width'] ); ?></span> px</span>
									</div>
									<div class="ss-range-row">
										<input type="range" id="ss-max-width" min="0" max="2000" step="20" name="swiftslide_settings[max_width]" data-setting="max_width" value="<?php echo esc_attr( (int) $settings['max_width'] ); ?>" />
									</div>
								</div>

								<label class="ss-toggle-row">
									<div class="ss-toggle-text">
										<strong><?php esc_html_e( 'Display Slide Captions', 'funnelcrafts' ); ?></strong>
										<span><?php esc_html_e( 'Show subtle centered caption bar on slides that have caption text.', 'funnelcrafts' ); ?></span>
									</div>
									<div class="ss-switch">
										<input
											type="checkbox"
											name="swiftslide_settings[show_captions]"
											value="1"
											data-setting="show_captions"
											<?php checked( ! empty( $settings['show_captions'] ) ); ?>
										/>
										<span class="ss-switch-track"></span>
									</div>
								</label>

								<div class="ss-field ss-field-divider">
									<label for="ss-accent-color"><?php esc_html_e( 'Accent Color (Active Dots & Arrows)', 'funnelcrafts' ); ?></label>
									<div class="ss-color-row">
										<input type="color" id="ss-accent-color" name="swiftslide_settings[accent_color]" data-setting="accent_color" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" />
										<div class="ss-swatches">
											<?php foreach ( array( '#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#e11d48', '#111827' ) as $swatch ) : ?>
												<button type="button" class="ss-swatch" data-swatch="<?php echo esc_attr( $swatch ); ?>" style="background:<?php echo esc_attr( $swatch ); ?>;" aria-label="<?php echo esc_attr( $swatch ); ?>"></button>
											<?php endforeach; ?>
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>
				</aside>
			</div>

			<!-- Slide Metadata Edit Modal -->
			<div id="ss-slide-modal" class="ss-modal" aria-hidden="true">
				<div class="ss-modal-backdrop"></div>
				<div class="ss-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="ss-modal-title">
					<div class="ss-modal-header">
						<h3 id="ss-modal-title"><?php esc_html_e( 'Edit Slide Details', 'funnelcrafts' ); ?></h3>
						<button type="button" class="ss-modal-close" aria-label="<?php esc_attr_e( 'Close', 'funnelcrafts' ); ?>">&times;</button>
					</div>
					<div class="ss-modal-body">
						<div class="ss-modal-thumb-wrap">
							<img id="ss-modal-thumb" src="" alt="" />
						</div>
						<div class="ss-field">
							<label for="ss-modal-alt"><?php esc_html_e( 'Alt Text (Accessibility & SEO)', 'funnelcrafts' ); ?></label>
							<input type="text" id="ss-modal-alt" class="ss-input" placeholder="<?php esc_attr_e( 'Describe this image…', 'funnelcrafts' ); ?>" />
						</div>
						<div class="ss-field">
							<label for="ss-modal-caption"><?php esc_html_e( 'Caption Overlay (Optional)', 'funnelcrafts' ); ?></label>
							<input type="text" id="ss-modal-caption" class="ss-input" placeholder="<?php esc_attr_e( 'Short caption text…', 'funnelcrafts' ); ?>" />
						</div>
						<div class="ss-field">
							<label for="ss-modal-link"><?php esc_html_e( 'Click Link URL (Optional)', 'funnelcrafts' ); ?></label>
							<input type="url" id="ss-modal-link" class="ss-input" placeholder="https://example.com" />
						</div>
						<label class="ss-checkbox-inline">
							<input type="checkbox" id="ss-modal-target" />
							<span><?php esc_html_e( 'Open link in a new tab', 'funnelcrafts' ); ?></span>
						</label>
					</div>
					<div class="ss-modal-footer">
						<button type="button" class="ss-btn ss-btn-ghost ss-modal-close"><?php esc_html_e( 'Cancel', 'funnelcrafts' ); ?></button>
						<button type="button" id="ss-modal-save" class="ss-btn ss-btn-primary"><?php esc_html_e( 'Apply Changes', 'funnelcrafts' ); ?></button>
					</div>
				</div>
			</div>

			<!-- Toast Feedback -->
			<div id="ss-toast" class="ss-toast" role="status" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Persist slider images and configuration safely on post save.
	 *
	 * @param int     $post_id Slider post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function save_slider( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['swiftslide_meta_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['swiftslide_meta_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'swiftslide_save_slider' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! self::is_authorized() ) {
			return;
		}

		// Save slides JSON.
		if ( isset( $_POST['swiftslide_slides_json'] ) ) {
			$raw_json = wp_unslash( $_POST['swiftslide_slides_json'] );
			$decoded  = json_decode( $raw_json, true );
			$slides   = SwiftSlide_Sanitizer::sanitize_slides( $decoded );
			update_post_meta( $post_id, '_swiftslide_slides', $slides );
		}

		// Save settings array.
		$raw_settings = isset( $_POST['swiftslide_settings'] ) && is_array( $_POST['swiftslide_settings'] )
			? wp_unslash( $_POST['swiftslide_settings'] )
			: array();

		$clean_settings = SwiftSlide_Sanitizer::sanitize_settings( $raw_settings );
		update_post_meta( $post_id, '_swiftslide_settings', $clean_settings );
	}
}

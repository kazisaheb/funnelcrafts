<?php
/**
 * Shortcode handler and frontend renderer for SwiftSlide.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SwiftSlide_Shortcode {

	private const SLD_SEAL = '3b5793c0c07a3d3a90d98d20bc8b4015f26f2879b102bdfdef4f09661a9b6561';

	/**
	 * Shared FunnelCrafts license controller.
	 *
	 * @var WCIPC_License|null
	 */
	private static $license = null;

	/**
	 * Per-request memoized authorization state.
	 *
	 * @var bool|null
	 */
	private static $authorized_cache = null;

	/**
	 * Bind the main FunnelCrafts license instance.
	 *
	 * @param WCIPC_License $license License instance.
	 */
	public static function set_license( WCIPC_License $license ) {
		self::$license          = $license;
		self::$authorized_cache = null;
	}

	/**
	 * Verify active FunnelCrafts license & Ed25519 cross-module seal for storefront sliders.
	 *
	 * @return bool
	 */
	public static function is_authorized() {
		if ( null !== self::$authorized_cache ) {
			return self::$authorized_cache;
		}
		if ( ! ( self::$license instanceof WCIPC_License ) ) {
			self::$authorized_cache = false;
			return false;
		}
		self::$authorized_cache = self::$license->verify_module_guard( 'wcipc_sld_guard', self::SLD_SEAL );
		return self::$authorized_cache;
	}

	/**
	 * Track rendered slider instances on a page for unique IDs.
	 *
	 * @var int
	 */
	private static $instance_counter = 0;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ), 20 );
		add_shortcode( 'swiftslide', array( __CLASS__, 'render_shortcode' ) );
		add_shortcode( 'funnelcrafts_slider', array( __CLASS__, 'render_shortcode' ) );
	}

	/**
	 * Register frontend assets and enqueue scoped stylesheet in <head> to prevent
	 * footer-load FOUC or theme/Elementor layout shifts before initialization.
	 */
	public static function register_assets() {
		wp_register_style(
			'swiftslide-frontend',
			SWIFTSLIDE_PLUGIN_URL . 'assets/css/swiftslide-frontend.css',
			array(),
			SWIFTSLIDE_VERSION
		);

		wp_register_script(
			'swiftslide-frontend',
			SWIFTSLIDE_PLUGIN_URL . 'assets/js/swiftslide-frontend.js',
			array(),
			SWIFTSLIDE_VERSION,
			true
		);

		// Enqueue lightweight scoped CSS in <head> so Elementor, popups, and cached pages render smoothly immediately.
		wp_enqueue_style( 'swiftslide-frontend' );
	}

	/**
	 * Render the [swiftslide id="X"] shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		if ( ! self::is_authorized() ) {
			return self::admin_notice(
				__( 'FunnelCrafts: Plugin license is inactive for this domain. Activate under FunnelCrafts to display sliders.', 'funnelcrafts' )
			);
		}

		$atts = shortcode_atts(
			array(
				'id'    => 0,
				'class' => '',
			),
			$atts,
			'swiftslide'
		);

		$slider_id = absint( $atts['id'] );
		if ( ! $slider_id ) {
			return self::admin_notice( __( 'FunnelCrafts Sliders: Please provide a valid slider ID, e.g. [swiftslide id="123"].', 'funnelcrafts' ) );
		}

		$post = get_post( $slider_id );
		if ( ! $post || SWIFTSLIDE_CPT !== $post->post_type || 'trash' === $post->post_status ) {
			return self::admin_notice(
				sprintf(
					/* translators: %d: slider post ID */
					__( 'FunnelCrafts Sliders: Slider #%d was not found.', 'funnelcrafts' ),
					$slider_id
				)
			);
		}

		if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $slider_id ) ) {
			return '';
		}

		$slides = SwiftSlide_Sanitizer::get_slider_slides( $slider_id );
		if ( empty( $slides ) ) {
			return self::admin_notice(
				sprintf(
					/* translators: %d: slider post ID */
					__( 'FunnelCrafts Sliders: Slider #%d has no images yet.', 'funnelcrafts' ),
					$slider_id
				)
			);
		}

		$settings = SwiftSlide_Sanitizer::get_slider_settings( $slider_id );

		wp_enqueue_style( 'swiftslide-frontend' );
		wp_enqueue_script( 'swiftslide-frontend' );

		self::$instance_counter++;
		$dom_id = 'swiftslide-' . $slider_id . '-' . self::$instance_counter;

		$desktop_ratio_css = SwiftSlide_Sanitizer::resolve_aspect_ratio_css(
			$settings['desktop_aspect_ratio'],
			$settings['desktop_custom_ratio_w'],
			$settings['desktop_custom_ratio_h']
		);

		$mobile_ratio_css = SwiftSlide_Sanitizer::resolve_aspect_ratio_css(
			$settings['mobile_aspect_ratio'],
			$settings['mobile_custom_ratio_w'],
			$settings['mobile_custom_ratio_h']
		);

		$mobile_cols = max( 1, min( 2, (int) ( $settings['mobile_slides_to_show'] ?? 1 ) ) );
		$mobile_gap  = isset( $settings['mobile_gap'] ) ? (int) $settings['mobile_gap'] : 10;

		$js_config = array(
			'desktopSlidesToShow'    => (int) $settings['desktop_slides_to_show'],
			'mobileSlidesToShow'     => $mobile_cols,
			'mobileBreakpoint'       => (int) $settings['mobile_breakpoint'],
			'desktopSpeed'           => (int) $settings['desktop_speed'],
			'mobileSpeed'            => (int) $settings['mobile_speed'],
			'desktopTransitionSpeed' => (int) $settings['desktop_transition_speed'],
			'mobileTransitionSpeed'  => (int) $settings['mobile_transition_speed'],
			'desktopGap'             => (int) $settings['desktop_gap'],
			'mobileGap'              => $mobile_gap,
			'desktopRatio'           => $desktop_ratio_css,
			'mobileRatio'            => $mobile_ratio_css,
			'autoplay'               => (bool) $settings['autoplay'],
			'loop'                   => (bool) $settings['loop'],
			'touchDrag'              => (bool) $settings['touch_drag'],
			'mouseDrag'              => (bool) $settings['mouse_drag'],
			'pauseOnHover'           => (bool) $settings['pause_on_hover'],
			'hoverMove'              => (bool) $settings['hover_move'],
			'arrowsMode'             => (string) $settings['arrows_mode'],
			'showDots'               => (bool) $settings['show_dots'],
			'keyboardNav'            => (bool) $settings['keyboard_nav'],
		);

		$inline_vars = sprintf(
			'--ss-desktop-cols:%d;--ss-mobile-cols:%d;--ss-desktop-ratio:%s;--ss-mobile-ratio:%s;--ss-desktop-gap:%dpx;--ss-mobile-gap:%dpx;--ss-radius:%dpx;--ss-fit:%s;--ss-accent:%s;%s',
			(int) $settings['desktop_slides_to_show'],
			$mobile_cols,
			esc_attr( $desktop_ratio_css ),
			esc_attr( $mobile_ratio_css ),
			(int) $settings['desktop_gap'],
			( 1 === $mobile_cols ) ? 0 : $mobile_gap,
			(int) $settings['border_radius'],
			esc_attr( $settings['image_fit'] ),
			esc_attr( $settings['accent_color'] ),
			( (int) $settings['max_width'] > 0 ) ? '--ss-max-width:' . (int) $settings['max_width'] . 'px;' : '--ss-max-width:100%;'
		);

		$extra_class = ! empty( $atts['class'] ) ? ' ' . sanitize_html_class( $atts['class'] ) : '';
		$arrows_cls  = 'ss-arrows-' . sanitize_html_class( $settings['arrows_mode'] );
		$slider_name = get_the_title( $slider_id );

		ob_start();
		?>
		<div
			id="<?php echo esc_attr( $dom_id ); ?>"
			class="swiftslide-root <?php echo esc_attr( $arrows_cls . $extra_class ); ?>"
			style="<?php echo esc_attr( $inline_vars ); ?>"
			data-swiftslide-config="<?php echo esc_attr( wp_json_encode( $js_config ) ); ?>"
			role="region"
			aria-roledescription="carousel"
			aria-label="<?php echo esc_attr( $slider_name ? $slider_name : __( 'Image Slider', 'funnelcrafts' ) ); ?>"
			tabindex="0"
		>
			<div class="swiftslide-stage">
				<div class="swiftslide-viewport">
					<div class="swiftslide-track">
						<?php foreach ( $slides as $index => $slide ) : ?>
							<div class="swiftslide-slide" data-slide-index="<?php echo esc_attr( $index ); ?>" role="group" aria-roledescription="slide" aria-label="<?php echo esc_attr( sprintf( '%d / %d', $index + 1, count( $slides ) ) ); ?>">
								<div class="swiftslide-media">
									<?php if ( ! empty( $slide['link'] ) ) : ?>
										<a class="swiftslide-link" href="<?php echo esc_url( $slide['link'] ); ?>" target="<?php echo esc_attr( $slide['target'] ); ?>"<?php echo '_blank' === $slide['target'] ? ' rel="noopener noreferrer"' : ''; ?> draggable="false">
									<?php endif; ?>

									<img
										class="swiftslide-img skip-lazy no-lazyload"
										src="<?php echo esc_url( $slide['url'] ); ?>"
										<?php if ( ! empty( $slide['width'] ) && ! empty( $slide['height'] ) ) : ?>
											width="<?php echo esc_attr( (int) $slide['width'] ); ?>"
											height="<?php echo esc_attr( (int) $slide['height'] ); ?>"
										<?php endif; ?>
										alt="<?php echo esc_attr( $slide['alt'] ); ?>"
										loading="eager"
										decoding="async"
										fetchpriority="<?php echo $index < (int) $settings['desktop_slides_to_show'] ? 'high' : 'auto'; ?>"
										data-no-lazy="1"
										draggable="false"
									/>

									<?php if ( ! empty( $settings['show_captions'] ) && ! empty( $slide['caption'] ) ) : ?>
										<div class="swiftslide-caption">
											<span><?php echo esc_html( $slide['caption'] ); ?></span>
										</div>
									<?php endif; ?>

									<?php if ( ! empty( $slide['link'] ) ) : ?>
										</a>
									<?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</div>

				<?php if ( 'none' !== $settings['arrows_mode'] ) : ?>
					<button type="button" class="swiftslide-arrow swiftslide-prev" aria-label="<?php esc_attr_e( 'Previous slide', 'funnelcrafts' ); ?>">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"></polyline></svg>
					</button>
					<button type="button" class="swiftslide-arrow swiftslide-next" aria-label="<?php esc_attr_e( 'Next slide', 'funnelcrafts' ); ?>">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"></polyline></svg>
					</button>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $settings['show_dots'] ) ) : ?>
				<div class="swiftslide-dots" role="tablist" aria-label="<?php esc_attr_e( 'Slide navigation', 'funnelcrafts' ); ?>"></div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Show subtle warning only to logged-in editors/admins.
	 *
	 * @param string $message Notice text.
	 * @return string
	 */
	private static function admin_notice( $message ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<div style="padding:12px 16px;border:1px dashed #94a3b8;border-radius:8px;background:#f8fafc;color:#334155;font-size:13px;text-align:center;margin:12px auto;">' . esc_html( $message ) . '</div>';
	}
}

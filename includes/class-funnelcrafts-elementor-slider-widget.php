<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FunnelCrafts Sliders Studio — Native Elementor Widget (governed by main FunnelCrafts license).
 */
class FunnelCrafts_Elementor_Slider_Widget extends \Elementor\Widget_Base {

	/**
	 * @var WCIPC_License|null
	 */
	private $license;

	public function __construct( $data = array(), $args = null ) {
		if ( $data instanceof WCIPC_License ) {
			$this->license = $data;
			parent::__construct( array(), $args );
		} else {
			parent::__construct( $data, $args );
		}
	}

	public function get_name() {
		return 'funnelcrafts_slider_widget';
	}

	public function get_title() {
		return __( 'FunnelCrafts Slider', 'funnelcrafts' );
	}

	public function get_icon() {
		return 'eicon-slides';
	}

	public function get_categories() {
		return array( 'funnelcrafts', 'general' );
	}

	public function get_keywords() {
		return array( 'slider', 'carousel', 'gallery', 'swiftslide', 'funnelcrafts', 'images' );
	}

	public function get_style_depends() {
		return array( 'swiftslide-frontend' );
	}

	public function get_script_depends() {
		return array( 'swiftslide-frontend' );
	}

	private function get_slider_options() {
		$options = array( '' => __( '— Select a FunnelCrafts Slider —', 'funnelcrafts' ) );
		$posts   = get_posts(
			array(
				'post_type'      => defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);

		foreach ( $posts as $p ) {
			$title                      = '' !== trim( (string) $p->post_title ) ? $p->post_title : sprintf( __( 'Slider #%d', 'funnelcrafts' ), $p->ID );
			$options[ (string) $p->ID ] = sprintf( '#%d — %s', $p->ID, $title );
		}

		return $options;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_slider',
			array(
				'label' => __( 'FunnelCrafts Slider', 'funnelcrafts' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'slider_id',
			array(
				'label'       => __( 'Choose Slider', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => '',
				'options'     => $this->get_slider_options(),
				'description' => __( 'Manage and live-preview sliders inside FunnelCrafts → Sliders Studio. Sliders used here are automatically bundled when exporting/importing this funnel.', 'funnelcrafts' ),
			)
		);

		$this->add_control(
			'extra_class',
			array(
				'label'       => __( 'Additional CSS Class', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'placeholder' => __( 'e.g. hero-slider-wrap', 'funnelcrafts' ),
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		$is_editor = class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor && \Elementor\Plugin::$instance->editor->is_edit_mode();

		if ( class_exists( 'SwiftSlide_Shortcode' ) && ! SwiftSlide_Shortcode::is_authorized() ) {
			if ( $is_editor ) {
				echo '<div style="padding:20px;border:1.5px dashed #ef4444;border-radius:12px;background:#fef2f2;color:#991b1b;text-align:center;font-family:sans-serif;font-size:13.5px;">'
					. '<strong>' . esc_html__( 'FunnelCrafts License Inactive', 'funnelcrafts' ) . '</strong><br>'
					. esc_html__( 'Activate your FunnelCrafts license key to display Sliders Studio widgets on your site.', 'funnelcrafts' )
					. '</div>';
			}
			return;
		}

		$settings  = $this->get_settings_for_display();
		$slider_id = isset( $settings['slider_id'] ) ? absint( $settings['slider_id'] ) : 0;
		$extra_cls = isset( $settings['extra_class'] ) ? sanitize_text_field( (string) $settings['extra_class'] ) : '';

		if ( ! $slider_id ) {
			if ( $is_editor ) {
				echo '<div style="padding:24px;border:1.5px dashed #818cf8;border-radius:12px;background:#eef2ff;color:#312e81;text-align:center;font-family:sans-serif;font-size:13.5px;">'
					. '<strong>' . esc_html__( 'FunnelCrafts Slider', 'funnelcrafts' ) . '</strong><br>'
					. esc_html__( 'Select a saved slider from the left Elementor panel to render it here.', 'funnelcrafts' )
					. '</div>';
			}
			return;
		}

		if ( class_exists( 'SwiftSlide_Shortcode' ) ) {
			echo SwiftSlide_Shortcode::render_shortcode(
				array(
					'id'    => $slider_id,
					'class' => $extra_cls,
				)
			);
		}
	}
}

<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Elementor_Widget extends \Elementor\Widget_Base {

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
		return 'wcipc_instant_checkout';
	}

	public function get_title() {
		return __( 'FunnelCrafts Offer Checkout', 'funnelcrafts' );
	}

	public function get_icon() {
		return 'eicon-checkout';
	}

	public function get_categories() {
		return array( 'funnelcrafts', 'general' );
	}

	public function get_style_depends() {
		return array( 'wcipc-frontend' );
	}

	private function get_saved_offer_options() {
		$options = array( '' => __( '— Select a Saved Offer —', 'funnelcrafts' ) );
		if ( class_exists( 'WCIPC_Offers' ) ) {
			foreach ( WCIPC_Offers::get_all() as $oid => $offer ) {
				$options[ strval( $oid ) ] = sprintf( '#%d — %s', $oid, $offer['name'] );
			}
		}
		return $options;
	}

	private function get_product_options() {
		// Performance guard: NEVER query 200 products during normal frontend page loads!
		$is_editor = is_admin() || ( class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor && \Elementor\Plugin::$instance->editor->is_edit_mode() );
		if ( ! $is_editor ) {
			return array();
		}

		$options  = array();
		$products = wc_get_products(
			array(
				'limit'  => 200,
				'status' => 'publish',
				'type'   => array( 'simple', 'variable', 'variation' ),
			)
		);

		foreach ( $products as $product ) {
			$options[ $product->get_id() ] = wp_strip_all_tags( $product->get_formatted_name() );
		}

		return $options;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_products',
			array(
				'label' => __( 'Offer & Products', 'funnelcrafts' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'offer_source',
			array(
				'label'   => __( 'Checkout Source', 'funnelcrafts' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'saved_offer',
				'options' => array(
					'saved_offer' => __( 'Use Saved Offer Shortcode', 'funnelcrafts' ),
					'custom'      => __( 'Custom Inline Products', 'funnelcrafts' ),
				),
			)
		);

		$this->add_control(
			'saved_offer_id',
			array(
				'label'     => __( 'Select Saved Offer', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'options'   => $this->get_saved_offer_options(),
				'default'   => '',
				'condition' => array(
					'offer_source' => 'saved_offer',
				),
			)
		);

		$repeater = new \Elementor\Repeater();

		$repeater->add_control(
			'product_id',
			array(
				'label'       => __( 'Select Product / Variation', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'options'     => $this->get_product_options(),
				'label_block' => true,
			)
		);

		$repeater->add_control(
			'badge_text',
			array(
				'label'       => __( 'Custom Badge Text', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'placeholder' => __( 'e.g. Best Value', 'funnelcrafts' ),
				'label_block' => true,
			)
		);

		$repeater->add_control(
			'is_default',
			array(
				'label'        => __( 'Selected by Default', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'funnelcrafts' ),
				'label_off'    => __( 'No', 'funnelcrafts' ),
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$this->add_control(
			'package_list',
			array(
				'label'       => __( 'Package Options', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::REPEATER,
				'fields'      => $repeater->get_controls(),
				'title_field' => '{{{ badge_text || "Package Option" }}}',
				'condition'   => array(
					'offer_source' => 'custom',
				),
			)
		);

		$this->end_controls_section();

		$this->start_controls_section(
			'section_style',
			array(
				'label'     => __( 'Appearance & Labels', 'funnelcrafts' ),
				'tab'       => \Elementor\Controls_Manager::TAB_STYLE,
				'condition' => array(
					'offer_source' => 'custom',
				),
			)
		);

		$this->add_control(
			'heading_text',
			array(
				'label'       => __( 'Section Heading', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => 'প্যাকেজ নির্বাচন করুন (Select Your Package):',
				'label_block' => true,
			)
		);

		$this->add_control(
			'layout',
			array(
				'label'   => __( 'Products Display Layout', 'funnelcrafts' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'vertical',
				'options' => array(
					'vertical'   => __( 'Vertical (Stacked)', 'funnelcrafts' ),
					'horizontal' => __( 'Horizontal (Side-by-Side)', 'funnelcrafts' ),
				),
			)
		);

		$this->add_control(
			'image_size',
			array(
				'label'   => __( 'Product Image Size (px)', 'funnelcrafts' ),
				'type'    => \Elementor\Controls_Manager::NUMBER,
				'min'     => 36,
				'max'     => 180,
				'step'    => 2,
				'default' => 56,
			)
		);

		$this->add_control(
			'theme_color',
			array(
				'label'   => __( 'Accent & Border Color', 'funnelcrafts' ),
				'type'    => \Elementor\Controls_Manager::COLOR,
				'default' => '#16a34a',
			)
		);

		$this->add_control(
			'badge_color',
			array(
				'label'   => __( 'Badge Color', 'funnelcrafts' ),
				'type'    => \Elementor\Controls_Manager::COLOR,
				'default' => '#e11d48',
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();

		if ( 'saved_offer' === ( $settings['offer_source'] ?? 'saved_offer' ) ) {
			$offer_id = ! empty( $settings['saved_offer_id'] ) ? intval( $settings['saved_offer_id'] ) : 0;
			if ( $offer_id > 0 ) {
				echo do_shortcode( sprintf( '[custom_product_checkout offer="%d"]', $offer_id ) );
			} else {
				echo do_shortcode( '[custom_product_checkout]' );
			}
			return;
		}

		$list       = ! empty( $settings['package_list'] ) ? $settings['package_list'] : array();
		$ids        = array();
		$badges     = array();
		$default_id = '';

		foreach ( $list as $item ) {
			if ( ! empty( $item['product_id'] ) ) {
				$pid      = intval( $item['product_id'] );
				$ids[]    = $pid;
				$badges[] = isset( $item['badge_text'] ) ? trim( $item['badge_text'] ) : '';

				if ( 'yes' === ( $item['is_default'] ?? '' ) && empty( $default_id ) ) {
					$default_id = $pid;
				}
			}
		}

		$shortcode = sprintf(
			'[custom_product_checkout ids="%s" badges="%s" default="%s" color="%s" badge_color="%s" heading="%s" layout="%s" image_size="%d"]',
			esc_attr( implode( ',', $ids ) ),
			esc_attr( implode( ',', $badges ) ),
			esc_attr( $default_id ),
			esc_attr( $settings['theme_color'] ?: '#ea580c' ),
			esc_attr( $settings['badge_color'] ?: '#e11d48' ),
			esc_attr( $settings['heading_text'] ?? '' ),
			esc_attr( ( 'horizontal' === ( $settings['layout'] ?? 'vertical' ) ) ? 'horizontal' : 'vertical' ),
			max( 36, min( 180, intval( $settings['image_size'] ?? 56 ) ) )
		);

		echo do_shortcode( $shortcode );
	}
}

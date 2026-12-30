<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Elementor_Thankyou_Widget extends \Elementor\Widget_Base {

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
		return 'wcipc_thankyou_widget';
	}

	public function get_title() {
		return __( 'FunnelCrafts Thank You', 'funnelcrafts' );
	}

	public function get_icon() {
		return 'eicon-check-circle';
	}

	public function get_categories() {
		return array( 'funnelcrafts', 'general' );
	}

	public function get_style_depends() {
		return array( 'wcipc-thankyou' );
	}

	private function get_saved_offer_options() {
		$options = array( '0' => __( 'Auto-Detect from Customer Order', 'funnelcrafts' ) );
		$is_editor = is_admin() || ( class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor && \Elementor\Plugin::$instance->editor->is_edit_mode() );
		if ( $is_editor && class_exists( 'WCIPC_Offers' ) ) {
			foreach ( WCIPC_Offers::get_all() as $oid => $offer ) {
				$options[ strval( $oid ) ] = sprintf( '#%d — %s', $oid, $offer['name'] );
			}
		}
		return $options;
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_content',
			array(
				'label' => __( 'Thank You Content & Sections', 'funnelcrafts' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'offer_id',
			array(
				'label'       => __( 'Offer Configuration', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::SELECT,
				'default'     => '0',
				'options'     => $this->get_saved_offer_options(),
				'description' => __( 'Auto-detects the offer from the order on live checkout, or select an offer here to preview its message & buttons.', 'funnelcrafts' ),
			)
		);

		$this->add_control(
			'show_header',
			array(
				'label'        => __( 'Show Success Header & Order Badge', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'show_message',
			array(
				'label'        => __( 'Show Custom Message (Before Summary)', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'show_summary',
			array(
				'label'        => __( 'Show Order Summary', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'show_customer',
			array(
				'label'        => __( 'Show Customer & Delivery Details', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'show_buttons',
			array(
				'label'        => __( 'Show Action Buttons (After Summary)', 'funnelcrafts' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$this->add_control(
			'override_title',
			array(
				'label'       => __( 'Override Heading (Optional)', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'placeholder' => __( 'Leave blank to use the offer heading', 'funnelcrafts' ),
				'label_block' => true,
			)
		);

		$this->add_control(
			'override_message',
			array(
				'label'       => __( 'Override Custom Message (Optional)', 'funnelcrafts' ),
				'type'        => \Elementor\Controls_Manager::TEXTAREA,
				'placeholder' => __( 'Leave blank to use the offer custom message. Supports {customer_name}, {order_number}, {order_total}, {phone}', 'funnelcrafts' ),
				'rows'        => 3,
			)
		);

		$this->end_controls_section();

		// Style controls for full visual customization inside Elementor.
		$this->start_controls_section(
			'section_style_card',
			array(
				'label' => __( 'Card & Colors', 'funnelcrafts' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			)
		);

		$this->add_control(
			'accent_color',
			array(
				'label'     => __( 'Accent / Checkmark Color', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .wcipc-ty-wrap' => '--ty-brand: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'card_bg',
			array(
				'label'     => __( 'Card Background', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .wcipc-ty-card' => 'background-color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'card_radius',
			array(
				'label'      => __( 'Card Border Radius (px)', 'funnelcrafts' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 36 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .wcipc-ty-card' => 'border-radius: {{SIZE}}{{UNIT}};',
				),
			)
		);

		$this->add_control(
			'title_color',
			array(
				'label'     => __( 'Heading Color', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .wcipc-ty-title' => 'color: {{VALUE}};',
				),
			)
		);

		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => 'title_typography',
				'label'    => __( 'Heading Typography', 'funnelcrafts' ),
				'selector' => '{{WRAPPER}} .wcipc-ty-title',
			)
		);

		$this->add_control(
			'msg_bg',
			array(
				'label'     => __( 'Message Box Background', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .wcipc-ty-message-box' => 'background-color: {{VALUE}};',
				),
			)
		);

		$this->add_control(
			'msg_color',
			array(
				'label'     => __( 'Message Box Text Color', 'funnelcrafts' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .wcipc-ty-message-box' => 'color: {{VALUE}};',
				),
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		if ( class_exists( 'WCIPC_Thankyou' ) ) {
			WCIPC_Thankyou::ensure_thankyou_style();
		} else {
			wp_enqueue_style( 'wcipc-thankyou' );
		}

		$settings = $this->get_settings_for_display();
		$display  = array(
			'show_header'   => ( 'yes' === ( $settings['show_header'] ?? 'yes' ) ),
			'show_message'  => ( 'yes' === ( $settings['show_message'] ?? 'yes' ) ),
			'show_summary'  => ( 'yes' === ( $settings['show_summary'] ?? 'yes' ) ),
			'show_customer' => ( 'yes' === ( $settings['show_customer'] ?? 'yes' ) ),
			'show_buttons'  => ( 'yes' === ( $settings['show_buttons'] ?? 'yes' ) ),
		);

		$selected_offer_id = intval( $settings['offer_id'] ?? 0 );
		$is_editor         = class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor && \Elementor\Plugin::$instance->editor->is_edit_mode();

		$order = WCIPC_Thankyou::resolve_verified_order_from_request();

		if ( $order ) {
			$offer = WCIPC_Thankyou::get_offer_for_order( $order );
			if ( ! $offer && $selected_offer_id > 0 ) {
				$offer = WCIPC_Offers::get( $selected_offer_id );
			}
			if ( ! $offer ) {
				$offer = WCIPC_Offers::get_default_offer() ?: WCIPC_Offers::get_empty_offer();
			}

			if ( ! empty( $settings['override_title'] ) ) {
				$offer['thankyou_title'] = $settings['override_title'];
			}
			if ( ! empty( $settings['override_message'] ) ) {
				$offer['thankyou_message'] = $settings['override_message'];
			}

			echo WCIPC_Thankyou::render_card_html( $order, $offer, $display ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			WCIPC_Thankyou::fire_thankyou_hooks_once( $order );
			return;
		}

		// Inside Elementor editor (or for admins previewing the page), show a live styled preview!
		if ( $is_editor || current_user_can( 'manage_woocommerce' ) ) {
			$offer = $selected_offer_id > 0 ? WCIPC_Offers::get( $selected_offer_id ) : WCIPC_Offers::get_default_offer();
			if ( ! $offer ) {
				$offer = WCIPC_Offers::get_empty_offer();
			}
			if ( ! empty( $settings['override_title'] ) ) {
				$offer['thankyou_title'] = $settings['override_title'];
			}
			if ( ! empty( $settings['override_message'] ) ) {
				$offer['thankyou_message'] = $settings['override_message'];
			}
			echo WCIPC_Thankyou::render_editor_preview_html( $offer, $display ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
}

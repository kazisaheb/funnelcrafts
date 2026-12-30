<?php
/**
 * Settings schema, defaults, and strict sanitization for SwiftSlide.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SwiftSlide_Sanitizer {

	/**
	 * Allowed aspect ratio presets.
	 *
	 * @return array
	 */
	public static function get_aspect_ratio_presets() {
		return array(
			'16:9'   => __( '16:9 Widescreen', 'funnelcrafts' ),
			'4:3'    => __( '4:3 Classic', 'funnelcrafts' ),
			'3:2'    => __( '3:2 Photography', 'funnelcrafts' ),
			'1:1'    => __( '1:1 Square', 'funnelcrafts' ),
			'4:5'    => __( '4:5 Portrait', 'funnelcrafts' ),
			'3:4'    => __( '3:4 Vertical', 'funnelcrafts' ),
			'9:16'   => __( '9:16 Story / Reel', 'funnelcrafts' ),
			'21:9'   => __( '21:9 Ultrawide', 'funnelcrafts' ),
			'custom' => __( 'Custom Ratio', 'funnelcrafts' ),
		);
	}

	/**
	 * Default slider settings.
	 *
	 * @return array
	 */
	public static function get_default_settings() {
		return array(
			// Desktop Settings
			'desktop_slides_to_show'   => 3,
			'desktop_aspect_ratio'     => '16:9',
			'desktop_custom_ratio_w'   => 16,
			'desktop_custom_ratio_h'   => 9,
			'desktop_speed'            => 3500,
			'desktop_transition_speed' => 600,
			'desktop_gap'              => 16,

			// Mobile Settings (1 or 2 images)
			'mobile_slides_to_show'    => 1,
			'mobile_breakpoint'        => 768,
			'mobile_aspect_ratio'      => '4:5',
			'mobile_custom_ratio_w'    => 4,
			'mobile_custom_ratio_h'    => 5,
			'mobile_speed'             => 3000,
			'mobile_transition_speed'  => 450,
			'mobile_gap'               => 10,

			// Controls & Interaction
			'autoplay'                 => true,
			'loop'                     => true,
			'touch_drag'               => true,
			'mouse_drag'               => true,
			'pause_on_hover'           => false,
			'hover_move'               => false,
			'arrows_mode'              => 'hover',
			'show_dots'                => true,
			'keyboard_nav'             => true,

			// Styling & Presentation
			'image_fit'                => 'cover',
			'border_radius'            => 12,
			'max_width'                => 0,
			'show_captions'            => false,
			'accent_color'             => '#4f46e5',
		);
	}

	/**
	 * Resolve the highest-quality original URL for an attachment (never downscaled).
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	public static function get_full_quality_image_url( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id <= 0 ) {
			return '';
		}

		// Prefer the untouched original uploaded file (bypasses WP's -scaled 2560px compression).
		if ( function_exists( 'wp_get_original_image_url' ) ) {
			$original_url = wp_get_original_image_url( $attachment_id );
			if ( ! empty( $original_url ) ) {
				return $original_url;
			}
		}

		// Fallback to full size, then raw attachment URL.
		$full_url = wp_get_attachment_image_url( $attachment_id, 'full' );
		if ( ! empty( $full_url ) ) {
			return $full_url;
		}

		$raw_url = wp_get_attachment_url( $attachment_id );
		return $raw_url ? (string) $raw_url : '';
	}

	/**
	 * Merge stored settings with defaults.
	 *
	 * @param int $post_id Slider post ID.
	 * @return array
	 */
	public static function get_slider_settings( $post_id ) {
		$saved = get_post_meta( (int) $post_id, '_swiftslide_settings', true );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_default_settings() );
	}

	/**
	 * Retrieve sanitized slide items for a slider at full original quality.
	 *
	 * @param int $post_id Slider post ID.
	 * @return array
	 */
	public static function get_slider_slides( $post_id ) {
		$slides = get_post_meta( (int) $post_id, '_swiftslide_slides', true );
		if ( ! is_array( $slides ) ) {
			return array();
		}

		$hydrated = array();
		foreach ( $slides as $slide ) {
			if ( ! is_array( $slide ) ) {
				continue;
			}
			$attachment_id = isset( $slide['id'] ) ? absint( $slide['id'] ) : 0;
			$fallback_url  = isset( $slide['url'] ) ? esc_url_raw( $slide['url'] ) : '';

			$full_url  = '';
			$thumb_url = '';
			$width     = 0;
			$height    = 0;

			if ( $attachment_id > 0 ) {
				$full_url  = self::get_full_quality_image_url( $attachment_id );
				$thumb_url = wp_get_attachment_image_url( $attachment_id, 'medium' );
				$meta      = wp_get_attachment_metadata( $attachment_id );
				if ( is_array( $meta ) ) {
					$width  = isset( $meta['width'] ) ? absint( $meta['width'] ) : 0;
					$height = isset( $meta['height'] ) ? absint( $meta['height'] ) : 0;
				}
			}

			if ( empty( $full_url ) ) {
				$full_url = $fallback_url;
			}
			if ( empty( $thumb_url ) ) {
				$thumb_url = $full_url;
			}
			if ( empty( $full_url ) ) {
				continue;
			}

			$default_alt = $attachment_id ? get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) : '';
			$alt         = isset( $slide['alt'] ) && '' !== trim( (string) $slide['alt'] )
				? sanitize_text_field( $slide['alt'] )
				: sanitize_text_field( (string) $default_alt );

			$hydrated[] = array(
				'id'        => $attachment_id,
				'url'       => $full_url,
				'thumb_url' => $thumb_url,
				'width'     => $width,
				'height'    => $height,
				'alt'       => $alt,
				'caption'   => isset( $slide['caption'] ) ? sanitize_text_field( $slide['caption'] ) : '',
				'link'      => isset( $slide['link'] ) ? esc_url_raw( $slide['link'] ) : '',
				'target'    => ( isset( $slide['target'] ) && '_blank' === $slide['target'] ) ? '_blank' : '_self',
			);
		}

		return $hydrated;
	}

	/**
	 * Sanitize settings submitted from the admin form.
	 *
	 * @param array $raw Raw POST data array.
	 * @return array
	 */
	public static function sanitize_settings( $raw ) {
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$defaults       = self::get_default_settings();
		$allowed_ratios = array_keys( self::get_aspect_ratio_presets() );
		$allowed_arrows = array( 'hover', 'always', 'none' );
		$allowed_fits   = array( 'cover', 'contain' );

		$desktop_ratio = isset( $raw['desktop_aspect_ratio'] ) && in_array( $raw['desktop_aspect_ratio'], $allowed_ratios, true )
			? $raw['desktop_aspect_ratio']
			: $defaults['desktop_aspect_ratio'];

		$mobile_ratio = isset( $raw['mobile_aspect_ratio'] ) && in_array( $raw['mobile_aspect_ratio'], $allowed_ratios, true )
			? $raw['mobile_aspect_ratio']
			: $defaults['mobile_aspect_ratio'];

		$arrows_mode = isset( $raw['arrows_mode'] ) && in_array( $raw['arrows_mode'], $allowed_arrows, true )
			? $raw['arrows_mode']
			: $defaults['arrows_mode'];

		$image_fit = isset( $raw['image_fit'] ) && in_array( $raw['image_fit'], $allowed_fits, true )
			? $raw['image_fit']
			: $defaults['image_fit'];

		$accent = isset( $raw['accent_color'] ) ? sanitize_hex_color( $raw['accent_color'] ) : '';
		if ( empty( $accent ) ) {
			$accent = $defaults['accent_color'];
		}

		return array(
			// Desktop
			'desktop_slides_to_show'   => self::clamp_int( isset( $raw['desktop_slides_to_show'] ) ? $raw['desktop_slides_to_show'] : $defaults['desktop_slides_to_show'], 1, 6 ),
			'desktop_aspect_ratio'     => $desktop_ratio,
			'desktop_custom_ratio_w'   => self::clamp_int( isset( $raw['desktop_custom_ratio_w'] ) ? $raw['desktop_custom_ratio_w'] : $defaults['desktop_custom_ratio_w'], 1, 100 ),
			'desktop_custom_ratio_h'   => self::clamp_int( isset( $raw['desktop_custom_ratio_h'] ) ? $raw['desktop_custom_ratio_h'] : $defaults['desktop_custom_ratio_h'], 1, 100 ),
			'desktop_speed'            => self::clamp_int( isset( $raw['desktop_speed'] ) ? $raw['desktop_speed'] : $defaults['desktop_speed'], 500, 20000 ),
			'desktop_transition_speed' => self::clamp_int( isset( $raw['desktop_transition_speed'] ) ? $raw['desktop_transition_speed'] : $defaults['desktop_transition_speed'], 150, 2000 ),
			'desktop_gap'              => self::clamp_int( isset( $raw['desktop_gap'] ) ? $raw['desktop_gap'] : $defaults['desktop_gap'], 0, 48 ),

			// Mobile
			'mobile_slides_to_show'    => self::clamp_int( isset( $raw['mobile_slides_to_show'] ) ? $raw['mobile_slides_to_show'] : $defaults['mobile_slides_to_show'], 1, 2 ),
			'mobile_breakpoint'        => self::clamp_int( isset( $raw['mobile_breakpoint'] ) ? $raw['mobile_breakpoint'] : $defaults['mobile_breakpoint'], 480, 1024 ),
			'mobile_aspect_ratio'      => $mobile_ratio,
			'mobile_custom_ratio_w'    => self::clamp_int( isset( $raw['mobile_custom_ratio_w'] ) ? $raw['mobile_custom_ratio_w'] : $defaults['mobile_custom_ratio_w'], 1, 100 ),
			'mobile_custom_ratio_h'    => self::clamp_int( isset( $raw['mobile_custom_ratio_h'] ) ? $raw['mobile_custom_ratio_h'] : $defaults['mobile_custom_ratio_h'], 1, 100 ),
			'mobile_speed'             => self::clamp_int( isset( $raw['mobile_speed'] ) ? $raw['mobile_speed'] : $defaults['mobile_speed'], 500, 20000 ),
			'mobile_transition_speed'  => self::clamp_int( isset( $raw['mobile_transition_speed'] ) ? $raw['mobile_transition_speed'] : $defaults['mobile_transition_speed'], 150, 2000 ),
			'mobile_gap'               => self::clamp_int( isset( $raw['mobile_gap'] ) ? $raw['mobile_gap'] : $defaults['mobile_gap'], 0, 32 ),

			// Interaction (checkboxes)
			'autoplay'                 => ! empty( $raw['autoplay'] ),
			'loop'                     => ! empty( $raw['loop'] ),
			'touch_drag'               => ! empty( $raw['touch_drag'] ),
			'mouse_drag'               => ! empty( $raw['mouse_drag'] ),
			'pause_on_hover'           => ! empty( $raw['pause_on_hover'] ),
			'hover_move'               => ! empty( $raw['hover_move'] ),
			'arrows_mode'              => $arrows_mode,
			'show_dots'                => ! empty( $raw['show_dots'] ),
			'keyboard_nav'             => ! empty( $raw['keyboard_nav'] ),

			// Appearance
			'image_fit'                => $image_fit,
			'border_radius'            => self::clamp_int( isset( $raw['border_radius'] ) ? $raw['border_radius'] : $defaults['border_radius'], 0, 48 ),
			'max_width'                => self::clamp_int( isset( $raw['max_width'] ) ? $raw['max_width'] : $defaults['max_width'], 0, 2400 ),
			'show_captions'            => ! empty( $raw['show_captions'] ),
			'accent_color'             => $accent,
		);
	}

	/**
	 * Sanitize slides array decoded from JSON.
	 *
	 * @param mixed $slides Raw decoded array.
	 * @return array
	 */
	public static function sanitize_slides( $slides ) {
		if ( ! is_array( $slides ) ) {
			return array();
		}

		$clean = array();
		foreach ( $slides as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id  = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			$url = isset( $item['url'] ) ? esc_url_raw( $item['url'] ) : '';

			if ( $id <= 0 && empty( $url ) ) {
				continue;
			}

			$clean[] = array(
				'id'      => $id,
				'url'     => $url,
				'alt'     => isset( $item['alt'] ) ? sanitize_text_field( $item['alt'] ) : '',
				'caption' => isset( $item['caption'] ) ? sanitize_text_field( $item['caption'] ) : '',
				'link'    => isset( $item['link'] ) ? esc_url_raw( $item['link'] ) : '',
				'target'  => ( isset( $item['target'] ) && '_blank' === $item['target'] ) ? '_blank' : '_self',
			);
		}

		return $clean;
	}

	/**
	 * Convert ratio preset or custom W:H into valid CSS aspect-ratio string (e.g. "16 / 9").
	 *
	 * @param string $preset   Ratio preset key.
	 * @param int    $custom_w Custom width.
	 * @param int    $custom_h Custom height.
	 * @return string
	 */
	public static function resolve_aspect_ratio_css( $preset, $custom_w = 16, $custom_h = 9 ) {
		if ( 'custom' === $preset ) {
			$w = self::clamp_int( $custom_w, 1, 100 );
			$h = self::clamp_int( $custom_h, 1, 100 );
			return $w . ' / ' . $h;
		}

		$parts = explode( ':', (string) $preset );
		if ( 2 === count( $parts ) ) {
			$w = self::clamp_int( $parts[0], 1, 100 );
			$h = self::clamp_int( $parts[1], 1, 100 );
			return $w . ' / ' . $h;
		}

		return '16 / 9';
	}

	/**
	 * Clamp integer within bounds.
	 *
	 * @param mixed $val Value.
	 * @param int   $min Minimum.
	 * @param int   $max Maximum.
	 * @return int
	 */
	private static function clamp_int( $val, $min, $max ) {
		$int = (int) $val;
		if ( $int < $min ) {
			return $min;
		}
		if ( $int > $max ) {
			return $max;
		}
		return $int;
	}
}

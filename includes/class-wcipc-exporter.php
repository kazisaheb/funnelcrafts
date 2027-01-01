<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCIPC_Exporter {

	private const EXP_SEAL            = 'd33651240307c0725fd29bd0653011d7422710fd921de5ede966cb03ae81995f';
	private const SCHEMA_ID           = 'funnelcrafts-funnel-v1';
	private const SLIDER_SCHEMA_ID    = 'funnelcrafts-slider-v1';
	private const LEGACY_SCHEMA_ID    = 'instakarta-funnel-v1';
	private const MAX_FILE_SIZE       = 20971520;  // 20 MB max JSON upload.
	private const MAX_PRODUCTS        = 100;
	private const MAX_SLIDERS         = 30;
	private const MAX_IMAGES          = 250;
	private const MAX_JSON_DEPTH      = 128;
	private const MAX_IMAGE_BYTES     = 8388608;   // 8 MB per remote image.
	private const MAX_TOTAL_IMG_BYTES = 104857600; // 100 MB total media budget per import.
	private const JOB_OPTION_PREFIX   = 'wcipc_impjob_';

	/**
	 * @var WCIPC_License
	 */
	private $license;

	/**
	 * Per-request remote media URL -> [ 'id' => int, 'url' => string ] cache to avoid duplicate downloads.
	 *
	 * @var array
	 */
	private $media_cache = array();

	/**
	 * Count of newly sideloaded media files during the current import.
	 *
	 * @var int
	 */
	private $images_imported = 0;

	/**
	 * Total bytes downloaded during the current import.
	 *
	 * @var int
	 */
	private $downloaded_bytes = 0;

	/**
	 * Optional Unix timestamp deadline for synchronous fallback media downloads (0 = no deadline).
	 *
	 * @var int
	 */
	private $media_deadline = 0;

	/**
	 * When true, rewrite/remap only uses pre-populated `$this->media_cache` and never triggers network calls.
	 *
	 * @var bool
	 */
	private $cache_only_media = false;

	/**
	 * Allowed image extensions for safe remote media sideloading.
	 *
	 * @var string[]
	 */
	private static $allowed_image_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp' );

	public function __construct( WCIPC_License $license ) {
		$this->license = $license;

		// Standard export & non-JS fallback import handlers.
		add_action( 'admin_post_wcipc_export_offer', array( $this, 'handle_export_offer' ) );
		add_action( 'admin_post_wcipc_import_offer', array( $this, 'handle_import_offer' ) );

		// Chunked AJAX import endpoints (eliminates PHP timeouts & memory crashes on image-heavy Elementor funnels).
		add_action( 'wp_ajax_wcipc_import_init', array( $this, 'ajax_import_init' ) );
		add_action( 'wp_ajax_wcipc_import_media_batch', array( $this, 'ajax_import_media_batch' ) );
		add_action( 'wp_ajax_wcipc_import_products_batch', array( $this, 'ajax_import_products_batch' ) );
		add_action( 'wp_ajax_wcipc_import_finalize', array( $this, 'ajax_import_finalize' ) );

		// Individual Slider Export & Chunked AJAX Import handlers (portable across FunnelCrafts stores).
		add_action( 'admin_post_wcipc_export_slider', array( $this, 'handle_export_slider' ) );
		add_action( 'admin_post_wcipc_import_slider', array( $this, 'handle_import_slider' ) );
		add_action( 'wp_ajax_wcipc_import_slider_init', array( $this, 'ajax_import_slider_init' ) );
		add_action( 'wp_ajax_wcipc_import_slider_media_batch', array( $this, 'ajax_import_slider_media_batch' ) );
		add_action( 'wp_ajax_wcipc_import_slider_finalize', array( $this, 'ajax_import_slider_finalize' ) );
	}

	/**
	 * Check whether the current user can export/import Sliders Studio sliders.
	 */
	private function can_manage_sliders() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_posts' );
	}

	/**
	 * Verify active license & exporter module SHA-256 guard.
	 */
	private function is_authorized() {
		return $this->license->verify_module_guard( 'wcipc_exp_guard', self::EXP_SEAL );
	}

	// =========================================================================
	// EXPORT HANDLER (Single Offer Funnel -> Complete Portable .json)
	// =========================================================================

	public function handle_export_offer() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		$offer_id = isset( $_GET['offer_id'] ) ? intval( $_GET['offer_id'] ) : 0;
		check_admin_referer( 'wcipc_export_offer_' . $offer_id );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$offer = WCIPC_Offers::get( $offer_id );
		if ( ! $offer ) {
			wp_die( esc_html__( 'Offer funnel not found.', 'funnelcrafts' ), 404 );
		}

		$payload = $this->build_export_payload( $offer );

		$slug     = sanitize_title( $offer['name'] ?: 'offer-' . $offer_id );
		$filename = sprintf( 'FunnelCrafts-funnel-%s-%d.json', $slug, $offer_id );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$json_flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		if ( defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ) {
			$json_flags |= JSON_INVALID_UTF8_SUBSTITUTE;
		}
		$encoded = wp_json_encode( $payload, $json_flags );
		if ( false === $encoded ) {
			wp_die( esc_html__( 'Failed to encode funnel JSON payload.', 'funnelcrafts' ), 500 );
		}
		echo $encoded; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function build_export_payload( array $offer ) {
		$offer_id = intval( $offer['id'] );

		$referenced_ids = array();
		if ( ! empty( $offer['items'] ) && is_array( $offer['items'] ) ) {
			foreach ( $offer['items'] as $row ) {
				if ( ! empty( $row['product_id'] ) ) {
					$referenced_ids[] = intval( $row['product_id'] );
				}
			}
		}
		if ( ! empty( $offer['upsell_items'] ) && is_array( $offer['upsell_items'] ) ) {
			foreach ( $offer['upsell_items'] as $urow ) {
				if ( ! empty( $urow['product_id'] ) ) {
					$referenced_ids[] = intval( $urow['product_id'] );
				}
			}
		}
		if ( ! empty( $offer['default_id'] ) ) {
			$referenced_ids[] = intval( $offer['default_id'] );
		}

		$products = $this->export_products( array_values( array_unique( array_filter( $referenced_ids ) ) ) );

		$landing_page  = null;
		$thankyou_page = null;

		$offer_page_id = $this->resolve_export_landing_page_id( $offer );
		if ( $offer_page_id > 0 ) {
			$landing_page = $this->export_page( $offer_page_id );
		}

		$ty_page_id = $this->resolve_export_thankyou_page_id( $offer );
		if ( $ty_page_id > 0 ) {
			$thankyou_page = $this->export_page( $ty_page_id );
		}

		$offer_export = $offer;
		unset( $offer_export['updated_at'] );

		// Automatically detect and bundle every Sliders Studio slider used in this funnel
		// (Landing Page, Thank You Page, Elementor widgets, shortcodes, and Before/After custom code).
		$slider_ids = $this->detect_associated_slider_ids( $offer_export, $landing_page, $thankyou_page );
		$sliders    = $this->export_sliders( $slider_ids );

		return array(
			'schema'          => self::SCHEMA_ID,
			'plugin'          => 'FunnelCrafts',
			'plugin_version'  => WCIPC_VERSION,
			'exported_at'     => gmdate( 'c' ),
			'source_site'     => home_url( '/' ),
			'source_offer_id' => $offer_id,
			'offer'           => $offer_export,
			'products'        => $products,
			'sliders'         => $sliders,
			'landing_page'    => $landing_page,
			'thankyou_page'   => $thankyou_page,
		);
	}

	private function export_attachment( $attachment_id ) {
		$attachment_id = intval( $attachment_id );
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$url = wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return null;
		}

		$file = get_attached_file( $attachment_id );
		return array(
			'original_id' => $attachment_id,
			'url'         => $url,
			'filename'    => $file ? basename( $file ) : basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'       => get_the_title( $attachment_id ),
		);
	}


	/**
	 * Recursively detect all FunnelCrafts / SwiftSlide slider IDs used anywhere in this funnel:
	 * - Native Elementor widget (`funnelcrafts_slider_widget` -> `settings.slider_id`)
	 * - Shortcodes (`[funnelcrafts_slider id="X"]` and `[swiftslide id="X"]`) in Elementor data,
	 *   page content, page settings, extra layout meta, or offer Before/After checkout code.
	 *
	 * @param array      $offer         Exported offer settings array.
	 * @param array|null $landing_page  Exported landing page payload.
	 * @param array|null $thankyou_page Exported thank-you page payload.
	 * @return int[] Deduplicated valid slider post IDs.
	 */
	private function detect_associated_slider_ids( array $offer, $landing_page, $thankyou_page ) {
		$found = array();

		$scan = function ( $node ) use ( &$scan, &$found ) {
			if ( is_string( $node ) ) {
				if ( '' !== $node && ( stripos( $node, 'funnelcrafts_slider' ) !== false || stripos( $node, 'swiftslide' ) !== false ) ) {
					if ( preg_match_all( '/\[(?:funnelcrafts_slider|swiftslide)\b[^\]]*?\bid\s*=\s*["\']?(\d+)["\']?[^\]]*\]/i', $node, $matches ) && ! empty( $matches[1] ) ) {
						foreach ( $matches[1] as $raw_id ) {
							$sid = absint( $raw_id );
							if ( $sid > 0 ) {
								$found[ $sid ] = $sid;
							}
						}
					}
				}
				return;
			}

			if ( ! is_array( $node ) ) {
				return;
			}

			if ( isset( $node['widgetType'] ) && 'funnelcrafts_slider_widget' === (string) $node['widgetType'] && isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
				$sid = absint( $node['settings']['slider_id'] ?? 0 );
				if ( $sid > 0 ) {
					$found[ $sid ] = $sid;
				}
			}

			foreach ( $node as $val ) {
				$scan( $val );
			}
		};

		$scan( $offer );

		foreach ( array( $landing_page, $thankyou_page ) as $pg ) {
			if ( ! is_array( $pg ) ) {
				continue;
			}
			if ( ! empty( $pg['post_content'] ) ) {
				$scan( (string) $pg['post_content'] );
			}
			$el_data = $pg['elementor_data'] ?? null;
			if ( is_string( $el_data ) && '' !== trim( $el_data ) ) {
				$dec = json_decode( $el_data, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $dec ) ) {
					$el_data = $dec;
				}
			}
			$scan( $el_data );
			if ( ! empty( $pg['elementor_page_settings'] ) ) {
				$scan( $pg['elementor_page_settings'] );
			}
			if ( ! empty( $pg['extra_meta'] ) ) {
				$scan( $pg['extra_meta'] );
			}
		}

		if ( empty( $found ) ) {
			return array();
		}

		$cpt       = defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider';
		$valid_ids = array();
		foreach ( array_values( $found ) as $sid ) {
			if ( count( $valid_ids ) >= self::MAX_SLIDERS ) {
				break;
			}
			$post = get_post( $sid );
			if ( $post && $cpt === $post->post_type && 'trash' !== $post->post_status ) {
				$valid_ids[] = $sid;
			}
		}

		return $valid_ids;
	}

	/**
	 * Export complete Slider records (title, status, Desktop & Mobile settings, and full-quality slide image files).
	 *
	 * @param int[] $slider_ids Valid slider post IDs.
	 * @return array
	 */
	private function export_sliders( array $slider_ids ) {
		if ( empty( $slider_ids ) || ! class_exists( 'SwiftSlide_Sanitizer' ) ) {
			return array();
		}

		$exported = array();
		$cpt      = defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider';

		foreach ( $slider_ids as $sid ) {
			$sid  = absint( $sid );
			$post = get_post( $sid );
			if ( ! $post || $cpt !== $post->post_type || 'trash' === $post->post_status ) {
				continue;
			}

			$settings   = SwiftSlide_Sanitizer::get_slider_settings( $sid );
			$raw_slides = SwiftSlide_Sanitizer::get_slider_slides( $sid );
			$slides_out = array();

			foreach ( $raw_slides as $slide ) {
				if ( ! is_array( $slide ) ) {
					continue;
				}
				$att_id   = isset( $slide['id'] ) ? absint( $slide['id'] ) : 0;
				$full_url = $att_id > 0 ? SwiftSlide_Sanitizer::get_full_quality_image_url( $att_id ) : '';
				if ( '' === $full_url && ! empty( $slide['url'] ) ) {
					$full_url = (string) $slide['url'];
				}
				if ( '' === $full_url ) {
					continue;
				}

				$img_meta = null;
				if ( $att_id > 0 ) {
					$img_meta = $this->export_attachment( $att_id );
					if ( is_array( $img_meta ) ) {
						// Always prefer untouched original image file URL over WP -scaled derivative.
						$img_meta['url'] = $full_url;
					}
				}
				if ( ! is_array( $img_meta ) ) {
					$img_meta = array(
						'original_id' => $att_id,
						'url'         => $full_url,
						'filename'    => basename( (string) wp_parse_url( $full_url, PHP_URL_PATH ) ),
						'alt'         => isset( $slide['alt'] ) ? (string) $slide['alt'] : '',
						'title'       => '',
					);
				}

				$slides_out[] = array(
					'image'       => $img_meta,
					'url'         => $full_url,
					'alt'         => isset( $slide['alt'] ) ? (string) $slide['alt'] : '',
					'caption'     => isset( $slide['caption'] ) ? (string) $slide['caption'] : '',
					'link'        => isset( $slide['link'] ) ? (string) $slide['link'] : '',
					'link_target' => ! empty( $slide['link_target'] ),
					'width'       => isset( $slide['width'] ) ? absint( $slide['width'] ) : 0,
					'height'      => isset( $slide['height'] ) ? absint( $slide['height'] ) : 0,
				);
			}

			$exported[] = array(
				'original_id' => $sid,
				'title'       => (string) $post->post_title,
				'post_status' => (string) $post->post_status,
				'settings'    => $settings,
				'slides'      => $slides_out,
			);
		}

		return $exported;
	}

	private function export_products( array $seed_ids ) {
		$expanded_ids = array();

		foreach ( $seed_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}

			if ( $product->is_type( 'variation' ) ) {
				$parent_id = intval( $product->get_parent_id() );
				if ( $parent_id > 0 ) {
					$expanded_ids[ $parent_id ] = $parent_id;
					$parent                     = wc_get_product( $parent_id );
					if ( $parent && $parent->is_type( 'variable' ) ) {
						foreach ( $parent->get_children() as $child_id ) {
							$expanded_ids[ intval( $child_id ) ] = intval( $child_id );
						}
					}
				}
				$expanded_ids[ $pid ] = $pid;
			} elseif ( $product->is_type( 'variable' ) ) {
				$expanded_ids[ $pid ] = $pid;
				foreach ( $product->get_children() as $child_id ) {
					$expanded_ids[ intval( $child_id ) ] = intval( $child_id );
				}
			} else {
				$expanded_ids[ $pid ] = $pid;
			}
		}

		$parents_and_simples = array();
		$variations          = array();

		foreach ( $expanded_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}

			$serialized = $this->serialize_single_product( $product );
			if ( 'variation' === $serialized['type'] ) {
				$variations[] = $serialized;
			} else {
				$parents_and_simples[] = $serialized;
			}
		}

		return array_merge( $parents_and_simples, $variations );
	}

	private function serialize_single_product( WC_Product $product ) {
		$pid  = intval( $product->get_id() );
		$type = $product->get_type();

		$categories = array();
		$tags       = array();
		if ( 'variation' !== $type ) {
			$cat_terms = get_the_terms( $pid, 'product_cat' );
			if ( is_array( $cat_terms ) ) {
				foreach ( $cat_terms as $term ) {
					$categories[] = array( 'name' => $term->name, 'slug' => $term->slug );
				}
			}

			$tag_terms = get_the_terms( $pid, 'product_tag' );
			if ( is_array( $tag_terms ) ) {
				foreach ( $tag_terms as $term ) {
					$tags[] = array( 'name' => $term->name, 'slug' => $term->slug );
				}
			}
		}

		$shipping_class    = null;
		$shipping_class_id = intval( $product->get_shipping_class_id() );
		if ( $shipping_class_id > 0 ) {
			$sc_term = get_term( $shipping_class_id, 'product_shipping_class' );
			if ( $sc_term && ! is_wp_error( $sc_term ) ) {
				$shipping_class = array( 'name' => $sc_term->name, 'slug' => $sc_term->slug );
			}
		}

		$attributes           = array();
		$variation_attributes = array();

		if ( 'variation' === $type ) {
			$raw_var_attrs = $product->get_attributes();
			if ( is_array( $raw_var_attrs ) ) {
				foreach ( $raw_var_attrs as $attr_key => $attr_val ) {
					$label = $attr_key;
					$val   = (string) $attr_val;
					if ( taxonomy_exists( $attr_key ) ) {
						$tax_obj = get_taxonomy( $attr_key );
						if ( $tax_obj && ! empty( $tax_obj->labels->singular_name ) ) {
							$label = $tax_obj->labels->singular_name;
						}
						$term_obj = get_term_by( 'slug', $val, $attr_key );
						if ( $term_obj && ! is_wp_error( $term_obj ) ) {
							$val = $term_obj->name;
						}
					}
					$variation_attributes[] = array( 'key' => $attr_key, 'label' => $label, 'value' => $val );
				}
			}
		} else {
			foreach ( $product->get_attributes() as $attr ) {
				if ( ! ( $attr instanceof WC_Product_Attribute ) ) {
					continue;
				}
				$attr_name = $attr->get_name();
				$options   = array();
				if ( $attr->is_taxonomy() ) {
					$tax_obj = get_taxonomy( $attr_name );
					$label   = ( $tax_obj && ! empty( $tax_obj->labels->singular_name ) ) ? $tax_obj->labels->singular_name : wc_attribute_label( $attr_name );
					$terms   = $attr->get_terms();
					if ( is_array( $terms ) ) {
						foreach ( $terms as $t ) {
							$options[] = $t->name;
						}
					}
				} else {
					$label   = $attr_name;
					$options = array_values( array_map( 'strval', (array) $attr->get_options() ) );
				}
				$attributes[] = array(
					'name'       => $label,
					'source_key' => $attr_name,
					'options'    => $options,
					'position'   => intval( $attr->get_position() ),
					'visible'    => (bool) $attr->get_visible(),
					'variation'  => (bool) $attr->get_variation(),
				);
			}
		}

		$featured_image = $this->export_attachment( $product->get_image_id() );
		$gallery_images = array();
		foreach ( $product->get_gallery_image_ids() as $gid ) {
			$g_img = $this->export_attachment( $gid );
			if ( $g_img ) {
				$gallery_images[] = $g_img;
			}
		}

		$sale_from = $product->get_date_on_sale_from();
		$sale_to   = $product->get_date_on_sale_to();

		return array(
			'original_id'          => $pid,
			'parent_original_id'   => 'variation' === $type ? intval( $product->get_parent_id() ) : 0,
			'type'                 => $type,
			'name'                 => $product->get_name(),
			'slug'                 => $product->get_slug(),
			'status'               => $product->get_status(),
			'sku'                  => $product->get_sku(),
			'description'          => $product->get_description(),
			'short_description'    => $product->get_short_description(),
			'regular_price'        => $product->get_regular_price(),
			'sale_price'           => $product->get_sale_price(),
			'date_on_sale_from'    => $sale_from ? $sale_from->date( 'Y-m-d H:i:s' ) : '',
			'date_on_sale_to'      => $sale_to ? $sale_to->date( 'Y-m-d H:i:s' ) : '',
			'manage_stock'         => (bool) $product->get_manage_stock(),
			'stock_quantity'       => $product->get_stock_quantity(),
			'stock_status'         => $product->get_stock_status(),
			'backorders'           => $product->get_backorders(),
			'sold_individually'    => (bool) $product->get_sold_individually(),
			'weight'               => $product->get_weight(),
			'length'               => $product->get_length(),
			'width'                => $product->get_width(),
			'height'               => $product->get_height(),
			'virtual'              => (bool) $product->is_virtual(),
			'downloadable'         => (bool) $product->is_downloadable(),
			'tax_status'           => $product->get_tax_status(),
			'tax_class'            => $product->get_tax_class(),
			'catalog_visibility'   => $product->get_catalog_visibility(),
			'purchase_note'        => $product->get_purchase_note(),
			'menu_order'           => intval( $product->get_menu_order() ),
			'categories'           => $categories,
			'tags'                 => $tags,
			'shipping_class'       => $shipping_class,
			'attributes'           => $attributes,
			'variation_attributes' => $variation_attributes,
			'featured_image'       => $featured_image,
			'gallery_images'       => $gallery_images,
		);
	}

	private function is_exportable_page( $page_id ) {
		$page_id = intval( $page_id );
		if ( $page_id <= 0 ) {
			return false;
		}
		$status = get_post_status( $page_id );
		return is_string( $status ) && ! in_array( $status, array( 'trash', 'auto-draft', 'inherit' ), true );
	}

	private function resolve_export_landing_page_id( array $offer ) {
		$explicit_id = intval( $offer['offer_page_id'] ?? 0 );
		if ( $this->is_exportable_page( $explicit_id ) ) {
			return $explicit_id;
		}

		$offer_id = intval( $offer['id'] ?? 0 );
		if ( $offer_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return 0;
		}

		$by_meta = intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					 WHERE pm.meta_key = '_wcipc_linked_offer_id'
					   AND pm.meta_value = %s
					   AND p.post_type IN ('page','post')
					   AND p.post_status IN ('publish','draft','private')
					 ORDER BY FIELD(p.post_status,'publish','draft','private'), p.ID DESC
					 LIMIT 1",
					strval( $offer_id )
				)
			)
		);
		if ( $by_meta > 0 ) {
			return $by_meta;
		}

		$like_widget_str = '%"saved_offer_id":"' . $wpdb->esc_like( strval( $offer_id ) ) . '"%';
		$like_widget_num = '%"saved_offer_id":' . $wpdb->esc_like( strval( $offer_id ) ) . '%';
		$like_sc_double  = '%[custom_product_checkout%offer="' . $wpdb->esc_like( strval( $offer_id ) ) . '"%';
		$like_sc_single  = "%[custom_product_checkout%offer='" . $wpdb->esc_like( strval( $offer_id ) ) . "'%";
		$like_sc_plain   = '%[custom_product_checkout%offer=' . $wpdb->esc_like( strval( $offer_id ) ) . ']%';

		$by_elementor = intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					 WHERE pm.meta_key = '_elementor_data'
					   AND p.post_type IN ('page','post')
					   AND p.post_status IN ('publish','draft','private')
					   AND (
							pm.meta_value LIKE %s
							OR pm.meta_value LIKE %s
							OR pm.meta_value LIKE %s
							OR pm.meta_value LIKE %s
							OR pm.meta_value LIKE %s
					   )
					 ORDER BY FIELD(p.post_status,'publish','draft','private'), p.ID DESC
					 LIMIT 1",
					$like_widget_str,
					$like_widget_num,
					$like_sc_double,
					$like_sc_single,
					$like_sc_plain
				)
			)
		);
		if ( $by_elementor > 0 ) {
			return $by_elementor;
		}

		$by_content = intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type IN ('page','post')
					   AND post_status IN ('publish','draft','private')
					   AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)
					 ORDER BY FIELD(post_status,'publish','draft','private'), ID DESC
					 LIMIT 1",
					$like_sc_double,
					$like_sc_single,
					$like_sc_plain
				)
			)
		);
		if ( $by_content > 0 ) {
			return $by_content;
		}

		$offer_name = trim( (string) ( $offer['name'] ?? '' ) );
		if ( '' !== $offer_name ) {
			$by_title = intval(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p
						 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
						 WHERE p.post_title = %s
						   AND p.post_type = 'page'
						   AND p.post_status IN ('publish','draft','private')
						   AND pm.meta_key = '_elementor_edit_mode'
						   AND pm.meta_value = 'builder'
						 ORDER BY FIELD(p.post_status,'publish','draft','private'), p.ID DESC
						 LIMIT 1",
						$offer_name
					)
				)
			);
			if ( $by_title > 0 ) {
				return $by_title;
			}
		}

		return 0;
	}

	private function resolve_export_thankyou_page_id( array $offer ) {
		$explicit_id = intval( $offer['thankyou_page_id'] ?? 0 );
		if ( $this->is_exportable_page( $explicit_id ) ) {
			return $explicit_id;
		}

		$offer_id = intval( $offer['id'] ?? 0 );
		if ( $offer_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return 0;
		}

		$like_ty_widget = '%"wcipc_thankyou_widget"%"offer_id":"' . $wpdb->esc_like( strval( $offer_id ) ) . '"%';
		$like_ty_sc     = '%[wcipc_thankyou%offer="' . $wpdb->esc_like( strval( $offer_id ) ) . '"%';

		$by_el = intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					 WHERE pm.meta_key = '_elementor_data'
					   AND p.post_type = 'page'
					   AND p.post_status IN ('publish','draft','private')
					   AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)
					 ORDER BY FIELD(p.post_status,'publish','draft','private'), p.ID DESC
					 LIMIT 1",
					$like_ty_widget,
					$like_ty_sc
				)
			)
		);
		if ( $by_el > 0 ) {
			return $by_el;
		}

		return intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type = 'page'
					   AND post_status IN ('publish','draft','private')
					   AND post_content LIKE %s
					 ORDER BY FIELD(post_status,'publish','draft','private'), ID DESC
					 LIMIT 1",
					$like_ty_sc
				)
			)
		);
	}

	private static function is_safe_layout_meta_key( $meta_key ) {
		$exact = array(
			'_elementor_custom_css',
			'site-post-title',
			'site-sidebar-layout',
			'site-content-layout',
			'ast-main-header-display',
			'ast-hfb-above-header-display',
			'ast-hfb-below-header-display',
			'ast-hfb-mobile-header-display',
			'footer-sml-layout',
			'theme-transparent-header-meta',
			'blocksy_post_meta_options',
		);
		if ( in_array( $meta_key, $exact, true ) ) {
			return true;
		}
		foreach ( array( '_generate-', '_kad_post_', 'ocean_', 'neve_meta_' ) as $prefix ) {
			if ( 0 === strpos( $meta_key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private function export_page( $page_id ) {
		$post = get_post( $page_id );
		if ( ! $post ) {
			return null;
		}

		$el_data     = null;
		$raw_el_data = get_post_meta( $page_id, '_elementor_data', true );

		if ( is_array( $raw_el_data ) && ! empty( $raw_el_data ) ) {
			$el_data = $raw_el_data;
		} elseif ( is_string( $raw_el_data ) && '' !== trim( $raw_el_data ) ) {
			$decoded = json_decode( $raw_el_data, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				$el_data = $decoded;
			} else {
				$decoded_unslashed = json_decode( wp_unslash( $raw_el_data ), true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded_unslashed ) ) {
					$el_data = $decoded_unslashed;
				} else {
					$el_data = $raw_el_data;
				}
			}
		}

		if ( empty( $el_data ) && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
			try {
				$doc = \Elementor\Plugin::$instance->documents->get( $page_id );
				if ( $doc && method_exists( $doc, 'get_elements_data' ) ) {
					$doc_elements = $doc->get_elements_data();
					if ( is_array( $doc_elements ) && ! empty( $doc_elements ) ) {
						$el_data = $doc_elements;
					}
				}
			} catch ( \Throwable $e ) {
				// Ignore Document API fallback error.
			}
		}

		$el_page_settings = get_post_meta( $page_id, '_elementor_page_settings', true );
		if ( ! is_array( $el_page_settings ) ) {
			$el_page_settings = array();
		}

		$el_edit_mode = (string) get_post_meta( $page_id, '_elementor_edit_mode', true );
		if ( '' === $el_edit_mode && ! empty( $el_data ) ) {
			$el_edit_mode = 'builder';
		}

		$extra_meta = array();
		$all_meta   = get_post_meta( $page_id );
		if ( is_array( $all_meta ) ) {
			foreach ( $all_meta as $mk => $mvals ) {
				if ( self::is_safe_layout_meta_key( $mk ) && isset( $mvals[0] ) ) {
					$extra_meta[ $mk ] = maybe_unserialize( $mvals[0] );
				}
			}
		}

		return array(
			'original_id'              => intval( $page_id ),
			'original_permalink'       => (string) get_permalink( $page_id ),
			'post_title'               => $post->post_title,
			'post_name'                => $post->post_name,
			'post_content'             => $post->post_content,
			'post_excerpt'             => $post->post_excerpt,
			'post_status'              => 'publish' === $post->post_status ? 'publish' : $post->post_status,
			'page_template'            => (string) get_post_meta( $page_id, '_wp_page_template', true ),
			'featured_image'           => $this->export_attachment( get_post_thumbnail_id( $page_id ) ),
			'elementor_edit_mode'      => $el_edit_mode,
			'elementor_template_type'  => (string) get_post_meta( $page_id, '_elementor_template_type', true ),
			'elementor_version'        => (string) get_post_meta( $page_id, '_elementor_version', true ),
			'elementor_pro_version'    => (string) get_post_meta( $page_id, '_elementor_pro_version', true ),
			'elementor_data'           => $el_data,
			'elementor_page_settings'  => $el_page_settings,
			'elementor_controls_usage' => get_post_meta( $page_id, '_elementor_controls_usage', true ),
			'extra_meta'               => $extra_meta,
		);
	}

	// =========================================================================
	// SHARED UPLOAD VALIDATOR & IMAGE QUEUE COLLECTOR
	// =========================================================================

	/**
	 * Validate uploaded funnel JSON file and return decoded payload array or WP_Error.
	 */
	private function parse_and_validate_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) || ! current_user_can( 'edit_products' ) ) {
			return new WP_Error( 'wcipc_forbidden', __( 'You do not have permission to import offer funnels, pages, and products.', 'funnelcrafts' ) );
		}

		if ( ! $this->is_authorized() ) {
			return new WP_Error( 'wcipc_license', __( 'Please activate a valid FunnelCrafts license key before importing.', 'funnelcrafts' ) );
		}

		if ( empty( $_FILES['wcipc_import_file'] ) || ! is_array( $_FILES['wcipc_import_file'] ) ) {
			return new WP_Error( 'wcipc_no_file', __( 'No funnel JSON file was uploaded.', 'funnelcrafts' ) );
		}

		$file = $_FILES['wcipc_import_file'];
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'wcipc_upload_err', __( 'File upload failed. Please try again.', 'funnelcrafts' ) );
		}

		if ( intval( $file['size'] ) <= 0 || intval( $file['size'] ) > self::MAX_FILE_SIZE ) {
			return new WP_Error( 'wcipc_size', __( 'Invalid file size. Funnel JSON must be under 20 MB.', 'funnelcrafts' ) );
		}

		$ext = strtolower( pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( 'json' !== $ext ) {
			return new WP_Error( 'wcipc_ext', __( 'Invalid file type. Please upload a valid .json FunnelCrafts funnel export.', 'funnelcrafts' ) );
		}

		$raw_json = file_get_contents( $file['tmp_name'] );
		if ( false === $raw_json || '' === trim( $raw_json ) ) {
			return new WP_Error( 'wcipc_empty', __( 'The uploaded JSON file is empty.', 'funnelcrafts' ) );
		}

		$raw_json = preg_replace( '/^\xEF\xBB\xBF/', '', $raw_json );
		$payload  = json_decode( $raw_json, true, self::MAX_JSON_DEPTH );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) ) {
			return new WP_Error( 'wcipc_json', __( 'Could not parse JSON file (malformed or excessively nested JSON).', 'funnelcrafts' ) );
		}

		if ( ! in_array( (string) ( $payload['schema'] ?? '' ), array( 'funnelcrafts-funnel-v1', 'FunnelCrafts-funnel-v1', 'wocompilot-funnel-v1', 'WocomPilot-funnel-v1', 'woomaster-funnel-v1', 'funnelcraft-funnel-v1', self::SCHEMA_ID, self::LEGACY_SCHEMA_ID ), true ) || empty( $payload['offer'] ) || ! is_array( $payload['offer'] ) ) {
			return new WP_Error( 'wcipc_schema', __( 'This JSON file is not a valid FunnelCrafts funnel export.', 'funnelcrafts' ) );
		}

		$products = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : array();
		if ( count( $products ) > self::MAX_PRODUCTS ) {
			return new WP_Error(
				'wcipc_max_products',
				/* translators: %d: maximum number of products allowed */
				sprintf( __( 'Import aborted: file exceeds maximum allowed limit of %d products per funnel.', 'funnelcrafts' ), self::MAX_PRODUCTS )
			);
		}
		foreach ( $products as $chk_p ) {
			if ( ! is_array( $chk_p ) ) {
				return new WP_Error( 'wcipc_bad_product', __( 'Import aborted: invalid product record in JSON.', 'funnelcrafts' ) );
			}
			$chk_type = sanitize_key( (string) ( $chk_p['type'] ?? 'simple' ) );
			if ( ! in_array( $chk_type, array( 'simple', 'variable', 'variation' ), true ) ) {
				return new WP_Error( 'wcipc_bad_type', __( 'Import aborted: unsupported product type in JSON.', 'funnelcrafts' ) );
			}
		}

		if ( isset( $payload['sliders'] ) ) {
			if ( ! is_array( $payload['sliders'] ) ) {
				return new WP_Error( 'wcipc_bad_sliders', __( 'Import aborted: invalid sliders payload in JSON.', 'funnelcrafts' ) );
			}
			if ( count( $payload['sliders'] ) > self::MAX_SLIDERS ) {
				return new WP_Error(
					'wcipc_too_many_sliders',
					sprintf(
						/* translators: %d: max slider limit */
						__( 'Import aborted: file exceeds maximum allowed limit of %d sliders per funnel.', 'funnelcrafts' ),
						self::MAX_SLIDERS
					)
				);
			}
		}

		return $payload;
	}

	/**
	 * Scan payload recursively to build a deduplicated queue of remote image URLs for chunked sideloading.
	 */
	private function collect_media_queue( array $payload, $source_site ) {
		$queue = array();

		$add_item = function ( $url, $alt = '', $filename = '', $is_product_img = false ) use ( &$queue ) {
			$url = trim( (string) $url );
			if ( '' === $url || isset( $queue[ $url ] ) ) {
				return;
			}
			if ( count( $queue ) >= self::MAX_IMAGES ) {
				return;
			}
			$validated = wp_http_validate_url( $url );
			if ( ! $validated ) {
				return;
			}
			$path = (string) wp_parse_url( $validated, PHP_URL_PATH );
			$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( '' === $ext && '' !== $filename ) {
				$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
			}
			if ( ! in_array( $ext, self::$allowed_image_exts, true ) ) {
				return;
			}
			$queue[ $url ] = array(
				'url'        => $url,
				'alt'        => (string) $alt,
				'filename'   => (string) $filename,
				'is_product' => (bool) $is_product_img,
			);
		};

		// 1. Product featured & gallery images (prioritized first so products always get full thumbnails).
		if ( ! empty( $payload['products'] ) && is_array( $payload['products'] ) ) {
			foreach ( $payload['products'] as $p ) {
				if ( ! empty( $p['featured_image']['url'] ) ) {
					$add_item( $p['featured_image']['url'], $p['featured_image']['alt'] ?? '', $p['featured_image']['filename'] ?? '', true );
				}
				if ( ! empty( $p['gallery_images'] ) && is_array( $p['gallery_images'] ) ) {
					foreach ( $p['gallery_images'] as $g ) {
						if ( ! empty( $g['url'] ) ) {
							$add_item( $g['url'], $g['alt'] ?? '', $g['filename'] ?? '', true );
						}
					}
				}
			}
		}

		// 1b. Bundled FunnelCrafts Sliders Studio slide images (sideloaded into Media Library in chunked batches).
		if ( ! empty( $payload['sliders'] ) && is_array( $payload['sliders'] ) ) {
			foreach ( $payload['sliders'] as $sl_item ) {
				if ( empty( $sl_item['slides'] ) || ! is_array( $sl_item['slides'] ) ) {
					continue;
				}
				foreach ( $sl_item['slides'] as $slide ) {
					if ( ! is_array( $slide ) ) {
						continue;
					}
					$s_url   = ! empty( $slide['image']['url'] ) ? (string) $slide['image']['url'] : (string) ( $slide['url'] ?? '' );
					$s_alt   = ! empty( $slide['alt'] ) ? (string) $slide['alt'] : (string) ( $slide['image']['alt'] ?? '' );
					$s_fname = (string) ( $slide['image']['filename'] ?? '' );
					if ( '' !== $s_url ) {
						$add_item( $s_url, $s_alt, $s_fname, false );
					}
				}
			}
		}

		// 2. Helper to scan page featured image, Elementor nodes & inline source-site upload URLs.
		$host_rx = '';
		if ( '' !== $source_site ) {
			$src_host = (string) wp_parse_url( $source_site, PHP_URL_HOST );
			$bare     = preg_replace( '/^www\./i', '', strtolower( $src_host ) );
			if ( '' !== $bare ) {
				$host_rx = '#(https?://(?:www\.)?' . preg_quote( $bare, '#' ) . '/wp-content/uploads/[^"\'\s<>\)\?]+?\.(?:jpg|jpeg|png|gif|webp|avif|bmp)(?:\?[^"\'\s<>\)]*)?)#i';
			}
		}

		$scan_node = function ( $node ) use ( &$scan_node, $add_item, $host_rx ) {
			if ( is_string( $node ) ) {
				if ( '' !== $host_rx && stripos( $node, 'wp-content/uploads/' ) !== false ) {
					if ( preg_match_all( $host_rx, $node, $matches ) && ! empty( $matches[1] ) ) {
						foreach ( $matches[1] as $murl ) {
							$add_item( $murl, '', '', false );
						}
					}
				}
				return;
			}
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['url'] ) && is_string( $node['url'] ) && '' !== trim( $node['url'] ) && ( array_key_exists( 'id', $node ) || isset( $node['source'] ) ) ) {
				$add_item( $node['url'], isset( $node['alt'] ) ? (string) $node['alt'] : '', '', false );
			}
			foreach ( $node as $v ) {
				$scan_node( $v );
			}
		};

		foreach ( array( 'landing_page', 'thankyou_page' ) as $page_key ) {
			if ( empty( $payload[ $page_key ] ) || ! is_array( $payload[ $page_key ] ) ) {
				continue;
			}
			$pg = $payload[ $page_key ];
			if ( ! empty( $pg['featured_image']['url'] ) ) {
				$add_item( $pg['featured_image']['url'], $pg['featured_image']['alt'] ?? '', $pg['featured_image']['filename'] ?? '', false );
			}
			$el_data = $pg['elementor_data'] ?? null;
			if ( is_string( $el_data ) && '' !== trim( $el_data ) ) {
				$dec = json_decode( $el_data, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $dec ) ) {
					$el_data = $dec;
				}
			}
			$scan_node( $el_data );
			if ( ! empty( $pg['elementor_page_settings'] ) ) {
				$scan_node( $pg['elementor_page_settings'] );
			}
			if ( ! empty( $pg['extra_meta'] ) ) {
				$scan_node( $pg['extra_meta'] );
			}
			if ( ! empty( $pg['post_content'] ) ) {
				$scan_node( (string) $pg['post_content'] );
			}
		}

		if ( ! empty( $payload['offer']['before_checkout_code'] ) ) {
			$scan_node( (string) $payload['offer']['before_checkout_code'] );
		}
		if ( ! empty( $payload['offer']['after_checkout_code'] ) ) {
			$scan_node( (string) $payload['offer']['after_checkout_code'] );
		}
		if ( ! empty( $payload['offer']['scripts_conditional_rules'] ) && is_array( $payload['offer']['scripts_conditional_rules'] ) ) {
			foreach ( $payload['offer']['scripts_conditional_rules'] as $c_rule ) {
				if ( ! is_array( $c_rule ) ) {
					continue;
				}
				if ( ! empty( $c_rule['before_code'] ) ) {
					$scan_node( (string) $c_rule['before_code'] );
				}
				if ( ! empty( $c_rule['after_code'] ) ) {
					$scan_node( (string) $c_rule['after_code'] );
				}
			}
		}

		return array_values( $queue );
	}

	// =========================================================================
	// CHUNKED AJAX IMPORT PIPELINE (Zero Timeouts, Zero Memory Crashes!)
	// =========================================================================

	/**
	 * Return (and harden) private temp directory inside uploads for chunked import staging.
	 * Avoids MySQL utf8mb3 emoji rejection, max_allowed_packet limits, and Redis/Memcached stale object caches.
	 */
	private function get_import_tmp_dir() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'wcipc-import-tmp';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! wp_is_writable( $dir ) ) {
			return '';
		}
		// Lock down directory against direct web access.
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $dir;
	}

	/**
	 * Prune abandoned temporary import job files older than 2 hours.
	 */
	private function cleanup_stale_import_files( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( $dir . '/job-*.json' );
		if ( ! is_array( $files ) ) {
			return;
		}
		$cutoff = time() - ( 2 * HOUR_IN_SECONDS );
		foreach ( $files as $f ) {
			if ( is_file( $f ) && intval( @filemtime( $f ) ) < $cutoff ) {
				wp_delete_file( $f );
			}
		}
	}

	private function get_job_file_path( $job_id ) {
		$dir = $this->get_import_tmp_dir();
		if ( '' === $dir ) {
			return '';
		}
		return $dir . '/job-' . $job_id . '.json';
	}

	/**
	 * Load staged chunked import job (checks private temp file first, then pure-ASCII base64 DB fallback
	 * with explicit object-cache invalidation).
	 */
	private function load_ajax_job( $job_id ) {
		$job_id = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $job_id );
		if ( '' === $job_id ) {
			return null;
		}

		$job = null;

		// 1. Primary: private temp JSON file (immune to MySQL utf8mb3 & Redis/Memcached object-cache.php).
		$file = $this->get_job_file_path( $job_id );
		if ( '' !== $file && is_readable( $file ) ) {
			$raw = file_get_contents( $file );
			if ( is_string( $raw ) && '' !== $raw ) {
				$decoded = json_decode( $raw, true, self::MAX_JSON_DEPTH );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$job = $decoded;
				}
			}
		}

		// 2. Fallback: non-autoloaded DB option (bypassing stale object-cache `notoptions`).
		if ( ! is_array( $job ) ) {
			$opt_name = self::JOB_OPTION_PREFIX . $job_id;
			wp_cache_delete( $opt_name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$raw_opt = get_option( $opt_name, null );
			if ( is_string( $raw_opt ) && 0 === strpos( $raw_opt, 'b64:' ) ) {
				$json_str = base64_decode( substr( $raw_opt, 4 ), true );
				if ( is_string( $json_str ) && '' !== $json_str ) {
					$decoded = json_decode( $json_str, true, self::MAX_JSON_DEPTH );
					if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
						$job = $decoded;
					}
				}
			} elseif ( is_array( $raw_opt ) ) {
				$job = $raw_opt;
			}
		}

		if ( ! is_array( $job ) || intval( $job['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}
		return $job;
	}

	/**
	 * Persist staged chunked import job and return true only if storage succeeded.
	 */
	private function save_ajax_job( $job_id, array $job ) {
		$job_id = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $job_id );
		if ( '' === $job_id ) {
			return false;
		}

		$json_flags = JSON_UNESCAPED_SLASHES;
		if ( defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ) {
			$json_flags |= JSON_INVALID_UTF8_SUBSTITUTE;
		}
		$encoded = wp_json_encode( $job, $json_flags );
		if ( false === $encoded || '' === $encoded ) {
			return false;
		}

		// 1. Primary: atomic write to private temp JSON file inside wp-content/uploads/wcipc-import-tmp/.
		$file = $this->get_job_file_path( $job_id );
		if ( '' !== $file ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( WP_Filesystem() ) {
				global $wp_filesystem;
				if ( is_object( $wp_filesystem ) ) {
					$tmp = $file . '.tmp';
					if ( $wp_filesystem->put_contents( $tmp, $encoded, FS_CHMOD_FILE ) && $wp_filesystem->move( $tmp, $file, true ) ) {
						return true;
					}
					if ( $wp_filesystem->exists( $tmp ) ) {
						wp_delete_file( $tmp );
					}
				}
			}
		}

		// 2. Fallback: pure-ASCII base64 string in wp_options (never rejected by utf8/utf8mb3 MySQL tables).
		$opt_name = self::JOB_OPTION_PREFIX . $job_id;
		$ascii    = 'b64:' . base64_encode( $encoded );
		wp_cache_delete( $opt_name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( false === get_option( $opt_name, false ) ) {
			$saved = add_option( $opt_name, $ascii, '', 'no' );
		} else {
			$saved = update_option( $opt_name, $ascii, false );
		}

		// Verify read-back in case update_option returned false on identical payload.
		if ( ! $saved ) {
			wp_cache_delete( $opt_name, 'options' );
			$saved = ( get_option( $opt_name, '' ) === $ascii );
		}

		return (bool) $saved;
	}

	private function delete_ajax_job( $job_id ) {
		$job_id = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $job_id );
		if ( '' === $job_id ) {
			return;
		}
		$file = $this->get_job_file_path( $job_id );
		if ( '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		$opt_name = self::JOB_OPTION_PREFIX . $job_id;
		delete_option( $opt_name );
		wp_cache_delete( $opt_name, 'options' );
	}

	/**
	 * Step 1: Validate uploaded JSON, build media & product queues, and stage job in non-autoloaded option.
	 */
	public function ajax_import_init() {
		try {
			check_ajax_referer( 'wcipc_import_offer_nonce', '_wpnonce' );

			$payload = $this->parse_and_validate_upload();
			if ( is_wp_error( $payload ) ) {
				wp_send_json_error( array( 'message' => $payload->get_error_message() ), 400 );
			}

			$import_images = ! empty( $_POST['wcipc_import_images'] );
			$match_by_sku  = ! empty( $_POST['wcipc_match_sku'] );
			$publish_pages = ! empty( $_POST['wcipc_publish_pages'] ) && current_user_can( 'publish_pages' ) && current_user_can( 'unfiltered_html' );
			$custom_name   = isset( $_POST['wcipc_import_name'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_import_name'] ) ) : '';
			$source_site   = isset( $payload['source_site'] ) ? untrailingslashit( (string) $payload['source_site'] ) : '';

			$products = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : array();
			usort(
				$products,
				function ( $a, $b ) {
					$a_is_var = ( 'variation' === ( $a['type'] ?? '' ) ) ? 1 : 0;
					$b_is_var = ( 'variation' === ( $b['type'] ?? '' ) ) ? 1 : 0;
					return $a_is_var <=> $b_is_var;
				}
			);
			$payload['products'] = $products;

			$media_queue = $import_images ? $this->collect_media_queue( $payload, $source_site ) : array();
			$job_id      = substr( md5( wp_generate_uuid4() . '|' . get_current_user_id() . '|' . microtime( true ) ), 0, 20 );

			$job = array(
				'user_id'           => get_current_user_id(),
				'created_at'        => time(),
				'payload'           => $payload,
				'import_images'     => $import_images,
				'match_by_sku'      => $match_by_sku,
				'publish_pages'     => $publish_pages,
				'custom_name'       => $custom_name,
				'source_site'       => $source_site,
				'media_queue'       => $media_queue,
				'media_offset'      => 0,
				'media_map'         => array(),
				'images_imported'   => 0,
				'downloaded_bytes'  => 0,
				'product_offset'    => 0,
				'product_id_map'    => array(),
				'products_imported' => 0,
			);

			$this->cleanup_stale_import_files( $this->get_import_tmp_dir() );

			if ( ! $this->save_ajax_job( $job_id, $job ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Could not stage the import job on this server (uploads folder not writable and wp_options write failed). Check disk quota and wp-content/uploads permissions.', 'funnelcrafts' ),
					),
					500
				);
			}

			wp_send_json_success(
				array(
					'job_id'         => $job_id,
					'total_images'   => count( $media_queue ),
					'total_products' => count( $products ),
					'total_sliders'  => ( isset( $payload['sliders'] ) && is_array( $payload['sliders'] ) ) ? count( $payload['sliders'] ) : 0,
					'offer_name'     => '' !== $custom_name ? $custom_name : (string) ( $payload['offer']['name'] ?? 'Funnel' ),
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Import staging error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Step 2: Sideload 2 remote images per lightweight AJAX request (strict 12s per-call cap).
	 */
	public function ajax_import_media_batch() {
		try {
			check_ajax_referer( 'wcipc_import_offer_nonce', '_wpnonce' );

			if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_authorized() ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
			}

			$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
			$job    = $this->load_ajax_job( $job_id );
			if ( ! $job ) {
				wp_send_json_error( array( 'message' => __( 'Import session expired. Please upload the JSON file again.', 'funnelcrafts' ) ), 400 );
			}

			$this->media_cache      = is_array( $job['media_map'] ) ? $job['media_map'] : array();
			$this->images_imported  = intval( $job['images_imported'] );
			$this->downloaded_bytes = intval( $job['downloaded_bytes'] );
			$this->cache_only_media = false;
			$this->media_deadline   = time() + 12;

			$queue      = is_array( $job['media_queue'] ) ? $job['media_queue'] : array();
			$total      = count( $queue );
			$offset     = intval( $job['media_offset'] );
			$batch_size = 2;
			$processed  = 0;

			while ( $offset < $total && $processed < $batch_size ) {
				if ( $processed > 0 && time() >= $this->media_deadline ) {
					break;
				}
				$item = $queue[ $offset ];
				$offset++;
				$processed++;

				if ( empty( $item['url'] ) ) {
					continue;
				}

				try {
					$this->sideload_remote_image(
						$item['url'],
						$item['alt'] ?? '',
						$item['filename'] ?? '',
						! empty( $item['is_product'] )
					);
				} catch ( \Throwable $e ) {
					// Skip single failing remote image gracefully without aborting the funnel import.
				}
			}

			$job['media_offset']     = $offset;
			$job['media_map']        = $this->media_cache;
			$job['images_imported']  = $this->images_imported;
			$job['downloaded_bytes'] = $this->downloaded_bytes;
			$this->cleanup_stale_import_files( $this->get_import_tmp_dir() );

			if ( ! $this->save_ajax_job( $job_id, $job ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Could not stage the import job on this server (uploads folder not writable and wp_options write failed). Check disk quota and wp-content/uploads permissions.', 'funnelcrafts' ),
					),
					500
				);
			}

			wp_send_json_success(
				array(
					'done'            => ( $offset >= $total ),
					'processed'       => $offset,
					'total'           => $total,
					'images_imported' => $this->images_imported,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Media sync error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Step 3: Create up to 5 WooCommerce products/variations per lightweight AJAX request (uses pre-loaded media_map).
	 */
	public function ajax_import_products_batch() {
		try {
			check_ajax_referer( 'wcipc_import_offer_nonce', '_wpnonce' );

			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) || ! $this->is_authorized() ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
			}

			$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
			$job    = $this->load_ajax_job( $job_id );
			if ( ! $job ) {
				wp_send_json_error( array( 'message' => __( 'Import session expired. Please upload the JSON file again.', 'funnelcrafts' ) ), 400 );
			}

			$this->media_cache      = is_array( $job['media_map'] ) ? $job['media_map'] : array();
			$this->cache_only_media = true;

			$products   = isset( $job['payload']['products'] ) && is_array( $job['payload']['products'] ) ? $job['payload']['products'] : array();
			$total      = count( $products );
			$offset     = intval( $job['product_offset'] );
			$id_map     = is_array( $job['product_id_map'] ) ? $job['product_id_map'] : array();
			$created    = intval( $job['products_imported'] );
			$batch_size = 5;
			$slice      = array_slice( $products, $offset, $batch_size );

			foreach ( $slice as $p_data ) {
				$offset++;
				try {
					list( $id_map, $was_created ) = $this->import_single_product_record(
						$p_data,
						$id_map,
						! empty( $job['import_images'] ),
						! empty( $job['match_by_sku'] )
					);
					if ( $was_created ) {
						$created++;
					}
				} catch ( \Throwable $e ) {
					// Skip malformed product without breaking the rest of the funnel.
				}
			}

			$job['product_offset']    = $offset;
			$job['product_id_map']    = $id_map;
			$job['products_imported'] = $created;
			$this->cleanup_stale_import_files( $this->get_import_tmp_dir() );

			if ( ! $this->save_ajax_job( $job_id, $job ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Could not stage the import job on this server (uploads folder not writable and wp_options write failed). Check disk quota and wp-content/uploads permissions.', 'funnelcrafts' ),
					),
					500
				);
			}

			wp_send_json_success(
				array(
					'done'              => ( $offset >= $total ),
					'processed'         => $offset,
					'total'             => $total,
					'products_imported' => $created,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Product import error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Step 4: Atomically create Offer, Elementor Landing Page, and Thank You Page (< 1s, zero network calls!).
	 */
	public function ajax_import_finalize() {
		try {
			check_ajax_referer( 'wcipc_import_offer_nonce', '_wpnonce' );

			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) || ! $this->is_authorized() ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
			}

			$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
			$job    = $this->load_ajax_job( $job_id );
			if ( ! $job ) {
				wp_send_json_error( array( 'message' => __( 'Import session expired. Please upload the JSON file again.', 'funnelcrafts' ) ), 400 );
			}

			$this->media_cache      = is_array( $job['media_map'] ) ? $job['media_map'] : array();
			$this->images_imported  = intval( $job['images_imported'] );
			$this->cache_only_media = true;

			$result = $this->finalize_imported_funnel(
				$job['payload'],
				is_array( $job['product_id_map'] ) ? $job['product_id_map'] : array(),
				! empty( $job['import_images'] ),
				! empty( $job['publish_pages'] ),
				(string) ( $job['custom_name'] ?? '' ),
				(string) ( $job['source_site'] ?? '' )
			);

			$this->delete_ajax_job( $job_id );

			$redirect_url = add_query_arg(
				array(
					'page'              => 'wc-instant-checkout',
					'offer_imported'    => $result['offer_id'],
					'imported_products' => intval( $job['products_imported'] ),
					'imported_sliders'  => intval( $result['sliders_imported'] ?? 0 ),
					'imported_images'   => $this->images_imported,
				),
				admin_url( 'admin.php' )
			);

			wp_send_json_success(
				array(
					'offer_id'     => $result['offer_id'],
					'redirect_url' => $redirect_url,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Finalization error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Shared atomic funnel finalizer: creates Offer, imports Thank You & Landing pages, writes _elementor_data,
	 * associates pages with the Offer, and clears Elementor caches cleanly.
	 */
	private function finalize_imported_funnel( array $payload, array $product_id_map, $import_images, $publish_pages, $custom_name, $source_site ) {
		$old_offer_id     = intval( $payload['source_offer_id'] ?? ( $payload['offer']['id'] ?? 0 ) );
		$offer_data       = $payload['offer'];
		$offer_data['id'] = 0;

		if ( '' !== $custom_name ) {
			$offer_data['name'] = $custom_name;
		}

		$remapped_items = array();
		if ( ! empty( $offer_data['items'] ) && is_array( $offer_data['items'] ) ) {
			foreach ( $offer_data['items'] as $row ) {
				$old_pid = intval( $row['product_id'] ?? 0 );
				$new_pid = isset( $product_id_map[ $old_pid ] ) ? intval( $product_id_map[ $old_pid ] ) : 0;
				if ( $new_pid > 0 ) {
					$remapped_items[] = array(
						'product_id' => $new_pid,
						'badge'      => isset( $row['badge'] ) ? sanitize_text_field( $row['badge'] ) : '',
					);
				}
			}
		}
		$offer_data['items'] = $remapped_items;

		$old_def = intval( $offer_data['default_id'] ?? 0 );
		if ( $old_def > 0 && isset( $product_id_map[ $old_def ] ) ) {
			$offer_data['default_id'] = intval( $product_id_map[ $old_def ] );
		} else {
			$offer_data['default_id'] = ! empty( $remapped_items[0]['product_id'] ) ? intval( $remapped_items[0]['product_id'] ) : 0;
		}

		$remapped_upsells = array();
		if ( ! empty( $offer_data['upsell_items'] ) && is_array( $offer_data['upsell_items'] ) ) {
			foreach ( $offer_data['upsell_items'] as $urow ) {
				$old_upid = intval( $urow['product_id'] ?? 0 );
				$new_upid = isset( $product_id_map[ $old_upid ] ) ? intval( $product_id_map[ $old_upid ] ) : 0;
				if ( $new_upid > 0 ) {
					$remapped_upsells[] = array(
						'product_id' => $new_upid,
						'badge'      => isset( $urow['badge'] ) ? sanitize_text_field( $urow['badge'] ) : '',
					);
				}
			}
		}
		$offer_data['upsell_items']     = $remapped_upsells;
		$offer_data['offer_page_id']    = 0;
		$offer_data['thankyou_page_id'] = 0;

		$new_offer_id      = WCIPC_Offers::save( $offer_data );
		$new_ty_page_id    = 0;
		$new_offer_page_id = 0;
		$url_remap         = array();

		// Automatically recreate all bundled Sliders Studio sliders (with sideloaded images & settings)
		// BEFORE importing pages so every Elementor widget & shortcode ID remaps cleanly.
		$slider_id_map    = array();
		$sliders_imported = 0;
		if ( ! empty( $payload['sliders'] ) && is_array( $payload['sliders'] ) ) {
			list( $slider_id_map, $sliders_imported ) = $this->import_sliders(
				$payload['sliders'],
				$import_images,
				$publish_pages,
				$source_site,
				$url_remap,
				$new_offer_id
			);
		}

		if ( ! empty( $payload['thankyou_page'] ) && is_array( $payload['thankyou_page'] ) ) {
			$new_ty_page_id = $this->import_page(
				$payload['thankyou_page'],
				$new_offer_id,
				$old_offer_id,
				$product_id_map,
				$import_images,
				$source_site,
				$url_remap,
				/* translators: %s: funnel name */
				'' !== $custom_name ? sprintf( __( 'Thank You — %s', 'funnelcrafts' ), $custom_name ) : '',
				$publish_pages,
				$slider_id_map
			);

			if ( $new_ty_page_id > 0 && ! empty( $payload['thankyou_page']['original_permalink'] ) ) {
				$new_ty_url = (string) get_permalink( $new_ty_page_id );
				if ( '' !== $new_ty_url ) {
					$url_remap[ untrailingslashit( (string) $payload['thankyou_page']['original_permalink'] ) ] = untrailingslashit( $new_ty_url );
				}
			}
		}

		if ( ! empty( $payload['landing_page'] ) && is_array( $payload['landing_page'] ) ) {
			$new_offer_page_id = $this->import_page(
				$payload['landing_page'],
				$new_offer_id,
				$old_offer_id,
				$product_id_map,
				$import_images,
				$source_site,
				$url_remap,
				$custom_name,
				$publish_pages,
				$slider_id_map
			);

			if ( $new_offer_page_id > 0 ) {
				update_post_meta( $new_offer_page_id, '_wcipc_linked_offer_id', $new_offer_id );
				update_post_meta( $new_offer_page_id, '_wcipc_has_checkout', '1' );
				update_post_meta( $new_offer_page_id, '_wcipc_is_funnel_page', '1' );
			}
		} else {
			$new_offer_page_id = WCIPC_Offers::create_offer_landing_page( $new_offer_id );
		}

		// Link imported pages back onto the newly created offer atomically and remap any media/URLs/sliders in before/after code.
		$saved_offer = WCIPC_Offers::get( $new_offer_id );
		if ( $saved_offer ) {
			$saved_offer['offer_page_id']    = $new_offer_page_id;
			$saved_offer['thankyou_page_id'] = $new_ty_page_id;

			foreach ( array( 'before_checkout_code', 'after_checkout_code' ) as $code_key ) {
				if ( '' !== (string) ( $saved_offer[ $code_key ] ?? '' ) ) {
					$rewritten = $this->rewrite_text_references( (string) $saved_offer[ $code_key ], $new_offer_id, $old_offer_id, $import_images, $source_site, $url_remap, $slider_id_map );
					if ( ! current_user_can( 'unfiltered_html' ) ) {
						$rewritten = self::strip_unsafe_html( $rewritten );
					}
					$saved_offer[ $code_key ] = $rewritten;
				}
			}

			if ( ! empty( $saved_offer['scripts_conditional_rules'] ) && is_array( $saved_offer['scripts_conditional_rules'] ) ) {
				foreach ( $saved_offer['scripts_conditional_rules'] as $r_i => $c_rule ) {
					if ( ! is_array( $c_rule ) ) {
						continue;
					}
					foreach ( array( 'before_code', 'after_code' ) as $rk ) {
						if ( '' !== (string) ( $c_rule[ $rk ] ?? '' ) ) {
							$rewritten = $this->rewrite_text_references( (string) $c_rule[ $rk ], $new_offer_id, $old_offer_id, $import_images, $source_site, $url_remap, $slider_id_map );
							if ( ! current_user_can( 'unfiltered_html' ) ) {
								$rewritten = self::strip_unsafe_html( $rewritten );
							}
							$saved_offer['scripts_conditional_rules'][ $r_i ][ $rk ] = $rewritten;
						}
					}
				}
			}

			WCIPC_Offers::save( $saved_offer );
		}

		// Wipe stale Elementor caches cleanly inside try/catch so Elementor compiles authentic complete CSS on first view.
		foreach ( array_filter( array( $new_offer_page_id, $new_ty_page_id ) ) as $el_pid ) {
			delete_post_meta( $el_pid, '_elementor_css' );
			delete_post_meta( $el_pid, '_elementor_element_cache' );
			delete_post_meta( $el_pid, '_elementor_page_assets' );
			clean_post_cache( $el_pid );

			try {
				if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
					\Elementor\Plugin::$instance->documents->get( $el_pid, false );
				}
			} catch ( \Throwable $e ) {
				// Non-fatal.
			}
		}

		try {
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
		} catch ( \Throwable $e ) {
			// Non-fatal.
		}

		WCIPC_Offers::reset_cache();
		WCIPC_Offers::flush_nav_exclude_cache();

		return array(
			'offer_id'         => $new_offer_id,
			'offer_page_id'    => $new_offer_page_id,
			'thankyou_page_id' => $new_ty_page_id,
			'sliders_imported' => $sliders_imported,
		);
	}

	// =========================================================================
	// SYNCHRONOUS FALLBACK IMPORT HANDLER (Hardened with 16s Media Time Budget)
	// =========================================================================

	public function handle_import_offer() {
		try {
			check_admin_referer( 'wcipc_import_offer_nonce' );

			$payload = $this->parse_and_validate_upload();
			if ( is_wp_error( $payload ) ) {
				$this->redirect_with_error( $payload->get_error_message() );
			}

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$import_images = ! empty( $_POST['wcipc_import_images'] );
			$match_by_sku  = ! empty( $_POST['wcipc_match_sku'] );
			$publish_pages = ! empty( $_POST['wcipc_publish_pages'] ) && current_user_can( 'publish_pages' ) && current_user_can( 'unfiltered_html' );
			$custom_name   = isset( $_POST['wcipc_import_name'] ) ? sanitize_text_field( wp_unslash( $_POST['wcipc_import_name'] ) ) : '';
			$source_site   = isset( $payload['source_site'] ) ? untrailingslashit( (string) $payload['source_site'] ) : '';

			$this->media_cache      = array();
			$this->images_imported  = 0;
			$this->downloaded_bytes = 0;
			$this->cache_only_media = false;
			$this->media_deadline   = time() + 16;

			// Sideload as many images as fit inside the safe 16-second budget so PHP never hits a 30s timeout.
			if ( $import_images ) {
				$media_queue = $this->collect_media_queue( $payload, $source_site );
				foreach ( $media_queue as $item ) {
					if ( time() >= $this->media_deadline ) {
						break;
					}
					try {
						$this->sideload_remote_image( $item['url'], $item['alt'], $item['filename'], ! empty( $item['is_product'] ) );
					} catch ( \Throwable $e ) {
						// Continue safely.
					}
				}
			}

			// Switch to cache-only media mode for product + page finalization (guaranteed fast & zero timeouts).
			$this->cache_only_media = true;

			$product_id_map    = array();
			$products_imported = 0;
			$exported_products = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : array();
			if ( ! empty( $exported_products ) ) {
				list( $product_id_map, $products_imported ) = $this->import_products( $exported_products, $import_images, $match_by_sku );
			}

			$result = $this->finalize_imported_funnel( $payload, $product_id_map, $import_images, $publish_pages, $custom_name, $source_site );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'              => 'wc-instant-checkout',
						'offer_imported'    => $result['offer_id'],
						'imported_products' => $products_imported,
						'imported_sliders'  => intval( $result['sliders_imported'] ?? 0 ),
						'imported_images'   => $this->images_imported,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			$this->redirect_with_error( sprintf( __( 'Funnel import failed: %s', 'funnelcrafts' ), $e->getMessage() ) );
		}
	}

	private function redirect_with_error( $message ) {
		set_transient( 'wcipc_import_error_' . get_current_user_id(), (string) $message, 60 );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'wc-instant-checkout',
					'import_error' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Safely sideload a remote image URL into the Media Library (cached per import, SSRF-hardened).
	 * For non-product Elementor images, limits intermediate thumbnail generation to save 80%+ RAM & CPU.
	 */
	private function sideload_remote_image( $url, $alt = '', $filename = '', $is_product_img = false ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return null;
		}

		if ( isset( $this->media_cache[ $url ] ) ) {
			return $this->media_cache[ $url ];
		}

		// In cache-only finalize mode, never make outbound network calls.
		if ( $this->cache_only_media ) {
			return null;
		}

		if ( $this->media_deadline > 0 && time() >= $this->media_deadline ) {
			return null;
		}

		$validated_url = wp_http_validate_url( $url );
		if ( ! $validated_url ) {
			return null;
		}

		$url_path = (string) wp_parse_url( $validated_url, PHP_URL_PATH );
		$ext      = strtolower( pathinfo( $url_path, PATHINFO_EXTENSION ) );
		if ( '' === $ext && '' !== $filename ) {
			$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		}
		if ( ! in_array( $ext, self::$allowed_image_exts, true ) ) {
			return null;
		}

		$local_id = attachment_url_to_postid( $validated_url );
		if ( $local_id > 0 ) {
			$local_url = (string) wp_get_attachment_url( $local_id );
			if ( '' !== $local_url ) {
				$result                    = array( 'id' => intval( $local_id ), 'url' => $local_url );
				$this->media_cache[ $url ] = $result;
				return $result;
			}
		}

		if ( $this->images_imported >= self::MAX_IMAGES || $this->downloaded_bytes >= self::MAX_TOTAL_IMG_BYTES ) {
			return null;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp_file = wp_tempnam( $validated_url );
		if ( ! $tmp_file ) {
			return null;
		}

		$http_res = wp_safe_remote_get(
			$validated_url,
			array(
				'timeout'             => 8,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $tmp_file,
				'limit_response_size' => self::MAX_IMAGE_BYTES,
			)
		);

		if ( is_wp_error( $http_res ) || 200 !== intval( wp_remote_retrieve_response_code( $http_res ) ) ) {
			wp_delete_file( $tmp_file );
			return null;
		}

		$file_bytes = file_exists( $tmp_file ) ? intval( filesize( $tmp_file ) ) : 0;
		if ( $file_bytes <= 0 || $file_bytes > self::MAX_IMAGE_BYTES || ( $this->downloaded_bytes + $file_bytes ) > self::MAX_TOTAL_IMG_BYTES ) {
			wp_delete_file( $tmp_file );
			return null;
		}
		$this->downloaded_bytes += $file_bytes;

		$safe_name = sanitize_file_name( '' !== $filename ? $filename : basename( $url_path ) );
		if ( '' === $safe_name || false === strpos( $safe_name, '.' ) ) {
			$safe_name = 'FunnelCrafts-media-' . substr( md5( $validated_url ), 0, 10 ) . '.' . $ext;
		}

		$checked   = wp_check_filetype_and_ext( $tmp_file, $safe_name );
		$mime_type = isset( $checked['type'] ) ? (string) $checked['type'] : '';
		$valid_img = ( '' !== $mime_type && 0 === strpos( $mime_type, 'image/' ) );

		if ( $valid_img ) {
			if ( in_array( $ext, array( 'webp', 'avif' ), true ) ) {
				$hdr = (string) file_get_contents( $tmp_file, false, null, 0, 16 );
				if ( 'webp' === $ext ) {
					$valid_img = ( strlen( $hdr ) >= 12 && 'RIFF' === substr( $hdr, 0, 4 ) && 'WEBP' === substr( $hdr, 8, 4 ) );
				} else {
					$valid_img = ( strlen( $hdr ) >= 12 && 'ftyp' === substr( $hdr, 4, 4 ) );
				}
			} else {
				$valid_img = ( false !== @getimagesize( $tmp_file ) );
			}
		}

		if ( ! $valid_img ) {
			wp_delete_file( $tmp_file );
			return null;
		}

		$file_array = array(
			'name'     => $safe_name,
			'tmp_name' => $tmp_file,
		);

		// For Elementor landing-page images, skip 10+ unneeded WooCommerce/theme intermediate crop sizes to prevent RAM exhaustion.
		$trim_sizes_cb = null;
		if ( ! $is_product_img ) {
			$trim_sizes_cb = function ( $sizes ) {
				return array_intersect_key( (array) $sizes, array( 'thumbnail' => true, 'medium' => true ) );
			};
			add_filter( 'intermediate_image_sizes_advanced', $trim_sizes_cb, 999 );
		}

		try {
			$attach_id = media_handle_sideload( $file_array, 0 );
		} finally {
			if ( null !== $trim_sizes_cb ) {
				remove_filter( 'intermediate_image_sizes_advanced', $trim_sizes_cb, 999 );
			}
		}

		if ( is_wp_error( $attach_id ) ) {
			wp_delete_file( $tmp_file );
			return null;
		}

		if ( '' !== trim( (string) $alt ) ) {
			update_post_meta( $attach_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}

		$local_url = (string) wp_get_attachment_url( $attach_id );
		$result    = array(
			'id'  => intval( $attach_id ),
			'url' => $local_url,
		);

		$this->media_cache[ $url ] = $result;
		$this->images_imported++;
		return $result;
	}

	/**
	 * Import all exported products (used by synchronous fallback).
	 */
	private function import_products( array $exported_products, $import_images, $match_by_sku ) {
		$id_map        = array();
		$created_count = 0;

		usort(
			$exported_products,
			function ( $a, $b ) {
				$a_is_var = ( 'variation' === ( $a['type'] ?? '' ) ) ? 1 : 0;
				$b_is_var = ( 'variation' === ( $b['type'] ?? '' ) ) ? 1 : 0;
				return $a_is_var <=> $b_is_var;
			}
		);

		foreach ( $exported_products as $p_data ) {
			try {
				list( $id_map, $was_created ) = $this->import_single_product_record( $p_data, $id_map, $import_images, $match_by_sku );
				if ( $was_created ) {
					$created_count++;
				}
			} catch ( \Throwable $e ) {
				// Continue safely.
			}
		}

		return array( $id_map, $created_count );
	}

	/**
	 * Import or match a single WooCommerce product / variation record safely (all WC setters guarded).
	 */
	private function import_single_product_record( $p_data, array $id_map, $import_images, $match_by_sku ) {
		if ( ! is_array( $p_data ) || empty( $p_data['original_id'] ) ) {
			return array( $id_map, false );
		}

		$old_id = intval( $p_data['original_id'] );
		$type   = isset( $p_data['type'] ) ? sanitize_key( $p_data['type'] ) : 'simple';
		$sku    = isset( $p_data['sku'] ) ? sanitize_text_field( trim( (string) $p_data['sku'] ) ) : '';

		if ( $match_by_sku && '' !== $sku ) {
			$existing_id = wc_get_product_id_by_sku( $sku );
			if ( $existing_id > 0 ) {
				$id_map[ $old_id ] = intval( $existing_id );
				return array( $id_map, false );
			}
		}

		if ( 'variation' === $type ) {
			$old_parent = intval( $p_data['parent_original_id'] ?? 0 );
			$new_parent = isset( $id_map[ $old_parent ] ) ? intval( $id_map[ $old_parent ] ) : 0;
			if ( $new_parent <= 0 ) {
				return array( $id_map, false );
			}
			$product = new WC_Product_Variation();
			$product->set_parent_id( $new_parent );
		} elseif ( 'variable' === $type ) {
			$product = new WC_Product_Variable();
		} else {
			$product = new WC_Product_Simple();
		}

		$product->set_name( sanitize_text_field( (string) ( $p_data['name'] ?? __( 'Imported Product', 'funnelcrafts' ) ) ) );
		$p_status = sanitize_key( (string) ( $p_data['status'] ?? 'publish' ) );
		$product->set_status( in_array( $p_status, array( 'publish', 'draft', 'private' ), true ) ? $p_status : 'publish' );
		$product->set_description( wp_kses_post( (string) ( $p_data['description'] ?? '' ) ) );

		if ( 'variation' !== $type ) {
			$product->set_short_description( wp_kses_post( (string) ( $p_data['short_description'] ?? '' ) ) );
			try {
				$vis = sanitize_key( (string) ( $p_data['catalog_visibility'] ?? 'visible' ) );
				if ( in_array( $vis, array( 'visible', 'catalog', 'search', 'hidden' ), true ) ) {
					$product->set_catalog_visibility( $vis );
				}
			} catch ( \Throwable $e ) {
				// Ignore invalid visibility.
			}
			$product->set_purchase_note( wp_kses_post( (string) ( $p_data['purchase_note'] ?? '' ) ) );
		}

		if ( '' !== $sku ) {
			$candidate_sku = $sku;
			$suffix        = 2;
			while ( wc_get_product_id_by_sku( $candidate_sku ) > 0 ) {
				$candidate_sku = $sku . '-' . $suffix;
				$suffix++;
			}
			try {
				$product->set_sku( $candidate_sku );
			} catch ( \Throwable $e ) {
				// Ignore SKU collision.
			}
		}

		try {
			if ( '' !== (string) ( $p_data['regular_price'] ?? '' ) ) {
				$product->set_regular_price( wc_clean( (string) $p_data['regular_price'] ) );
			}
			if ( '' !== (string) ( $p_data['sale_price'] ?? '' ) ) {
				$product->set_sale_price( wc_clean( (string) $p_data['sale_price'] ) );
			}
			if ( ! empty( $p_data['date_on_sale_from'] ) ) {
				$product->set_date_on_sale_from( sanitize_text_field( (string) $p_data['date_on_sale_from'] ) );
			}
			if ( ! empty( $p_data['date_on_sale_to'] ) ) {
				$product->set_date_on_sale_to( sanitize_text_field( (string) $p_data['date_on_sale_to'] ) );
			}
		} catch ( \Throwable $e ) {
			// Ignore malformed sale dates/prices.
		}

		try {
			$product->set_manage_stock( ! empty( $p_data['manage_stock'] ) );
			if ( ! empty( $p_data['manage_stock'] ) && null !== ( $p_data['stock_quantity'] ?? null ) ) {
				$product->set_stock_quantity( intval( $p_data['stock_quantity'] ) );
			}
			$stock_st = sanitize_key( (string) ( $p_data['stock_status'] ?? 'instock' ) );
			if ( in_array( $stock_st, array( 'instock', 'outofstock', 'onbackorder' ), true ) ) {
				$product->set_stock_status( $stock_st );
			}
			$backord = sanitize_key( (string) ( $p_data['backorders'] ?? 'no' ) );
			if ( in_array( $backord, array( 'no', 'notify', 'yes' ), true ) ) {
				$product->set_backorders( $backord );
			}
		} catch ( \Throwable $e ) {
			// Ignore stock setter error.
		}

		$product->set_sold_individually( ! empty( $p_data['sold_individually'] ) );
		$product->set_virtual( ! empty( $p_data['virtual'] ) );
		$product->set_downloadable( ! empty( $p_data['downloadable'] ) );

		if ( '' !== (string) ( $p_data['weight'] ?? '' ) ) {
			$product->set_weight( wc_clean( (string) $p_data['weight'] ) );
		}
		if ( '' !== (string) ( $p_data['length'] ?? '' ) ) {
			$product->set_length( wc_clean( (string) $p_data['length'] ) );
		}
		if ( '' !== (string) ( $p_data['width'] ?? '' ) ) {
			$product->set_width( wc_clean( (string) $p_data['width'] ) );
		}
		if ( '' !== (string) ( $p_data['height'] ?? '' ) ) {
			$product->set_height( wc_clean( (string) $p_data['height'] ) );
		}

		try {
			$tax_st = sanitize_key( (string) ( $p_data['tax_status'] ?? 'taxable' ) );
			if ( in_array( $tax_st, array( 'taxable', 'shipping', 'none' ), true ) ) {
				$product->set_tax_status( $tax_st );
			}
			if ( isset( $p_data['tax_class'] ) ) {
				$product->set_tax_class( sanitize_text_field( (string) $p_data['tax_class'] ) );
			}
		} catch ( \Throwable $e ) {
			// Ignore tax setter error.
		}

		$product->set_menu_order( intval( $p_data['menu_order'] ?? 0 ) );

		if ( ! empty( $p_data['shipping_class']['name'] ) ) {
			$sc_id = $this->ensure_term( $p_data['shipping_class']['name'], 'product_shipping_class', $p_data['shipping_class']['slug'] ?? '' );
			if ( $sc_id > 0 ) {
				$product->set_shipping_class_id( $sc_id );
			}
		}

		if ( 'variation' !== $type ) {
			$cat_ids = array();
			if ( ! empty( $p_data['categories'] ) && is_array( $p_data['categories'] ) ) {
				foreach ( $p_data['categories'] as $cat ) {
					if ( ! empty( $cat['name'] ) ) {
						$tid = $this->ensure_term( $cat['name'], 'product_cat', $cat['slug'] ?? '' );
						if ( $tid > 0 ) {
							$cat_ids[] = $tid;
						}
					}
				}
			}
			if ( ! empty( $cat_ids ) ) {
				$product->set_category_ids( $cat_ids );
			}

			$tag_ids = array();
			if ( ! empty( $p_data['tags'] ) && is_array( $p_data['tags'] ) ) {
				foreach ( $p_data['tags'] as $tg ) {
					if ( ! empty( $tg['name'] ) ) {
						$tid = $this->ensure_term( $tg['name'], 'product_tag', $tg['slug'] ?? '' );
						if ( $tid > 0 ) {
							$tag_ids[] = $tid;
						}
					}
				}
			}
			if ( ! empty( $tag_ids ) ) {
				$product->set_tag_ids( $tag_ids );
			}
		}

		if ( 'variation' === $type ) {
			$var_attrs = array();
			if ( ! empty( $p_data['variation_attributes'] ) && is_array( $p_data['variation_attributes'] ) ) {
				foreach ( $p_data['variation_attributes'] as $va ) {
					$label = isset( $va['label'] ) ? sanitize_text_field( $va['label'] ) : sanitize_text_field( (string) ( $va['key'] ?? '' ) );
					$val   = isset( $va['value'] ) ? sanitize_text_field( (string) $va['value'] ) : '';
					if ( '' !== $label ) {
						$var_attrs[ sanitize_title( $label ) ] = $val;
					}
				}
			}
			$product->set_attributes( $var_attrs );
		} elseif ( ! empty( $p_data['attributes'] ) && is_array( $p_data['attributes'] ) ) {
			$wc_attrs = array();
			foreach ( $p_data['attributes'] as $idx => $a_row ) {
				$a_name = isset( $a_row['name'] ) ? sanitize_text_field( $a_row['name'] ) : '';
				$a_opts = isset( $a_row['options'] ) && is_array( $a_row['options'] ) ? array_map( 'sanitize_text_field', $a_row['options'] ) : array();
				if ( '' === $a_name ) {
					continue;
				}
				$attr_obj = new WC_Product_Attribute();
				$attr_obj->set_id( 0 );
				$attr_obj->set_name( $a_name );
				$attr_obj->set_options( $a_opts );
				$attr_obj->set_position( isset( $a_row['position'] ) ? intval( $a_row['position'] ) : $idx );
				$attr_obj->set_visible( ! empty( $a_row['visible'] ) );
				$attr_obj->set_variation( ! empty( $a_row['variation'] ) );
				$wc_attrs[] = $attr_obj;
			}
			if ( ! empty( $wc_attrs ) ) {
				$product->set_attributes( $wc_attrs );
			}
		}

		if ( $import_images ) {
			if ( ! empty( $p_data['featured_image']['url'] ) ) {
				$media = $this->sideload_remote_image(
					$p_data['featured_image']['url'],
					$p_data['featured_image']['alt'] ?? '',
					$p_data['featured_image']['filename'] ?? '',
					true
				);
				if ( $media && ! empty( $media['id'] ) ) {
					$product->set_image_id( $media['id'] );
				}
			}

			if ( 'variation' !== $type && ! empty( $p_data['gallery_images'] ) && is_array( $p_data['gallery_images'] ) ) {
				$gallery_ids = array();
				foreach ( $p_data['gallery_images'] as $g_item ) {
					if ( empty( $g_item['url'] ) ) {
						continue;
					}
					$g_media = $this->sideload_remote_image(
						$g_item['url'],
						$g_item['alt'] ?? '',
						$g_item['filename'] ?? '',
						true
					);
					if ( $g_media && ! empty( $g_media['id'] ) ) {
						$gallery_ids[] = $g_media['id'];
					}
				}
				if ( ! empty( $gallery_ids ) ) {
					$product->set_gallery_image_ids( $gallery_ids );
				}
			}
		}

		$new_id = $product->save();
		if ( $new_id > 0 ) {
			$id_map[ $old_id ] = intval( $new_id );
			if ( 'variation' === $type ) {
				$parent_id = intval( $product->get_parent_id() );
				if ( $parent_id > 0 ) {
					WC_Product_Variable::sync( $parent_id );
				}
			}
			return array( $id_map, true );
		}

		return array( $id_map, false );
	}

	private function ensure_term( $name, $taxonomy, $slug = '' ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return 0;
		}

		$name = sanitize_text_field( trim( (string) $name ) );
		if ( '' === $name ) {
			return 0;
		}

		if ( '' !== $slug ) {
			$found = get_term_by( 'slug', sanitize_title( $slug ), $taxonomy );
			if ( $found && ! is_wp_error( $found ) ) {
				return intval( $found->term_id );
			}
		}

		$found = get_term_by( 'name', $name, $taxonomy );
		if ( $found && ! is_wp_error( $found ) ) {
			return intval( $found->term_id );
		}

		$inserted = wp_insert_term( $name, $taxonomy, '' !== $slug ? array( 'slug' => sanitize_title( $slug ) ) : array() );
		if ( is_wp_error( $inserted ) ) {
			return 0;
		}

		return intval( $inserted['term_id'] ?? 0 );
	}

	/**
	 * Import a WordPress / Elementor page and remap all shortcodes, Elementor widget offer IDs, and pre-cached media.
	 */

	/**
	 * Recreate all exported FunnelCrafts Sliders Studio sliders with sideloaded Media Library images and settings.
	 * Runs strictly against `$this->media_cache` during finalize (zero network calls, instant execution).
	 *
	 * @param array  $exported_sliders Exported slider payloads from JSON.
	 * @param bool   $import_images    Whether remote media sideloading was enabled.
	 * @param bool   $publish_pages    Whether imported entities should publish immediately.
	 * @param string $source_site      Source site base URL.
	 * @param array  $url_remap        URL remap table.
	 * @param int    $new_offer_id     Newly created Offer Funnel ID.
	 * @return array{0: array<int,int>, 1: int} [ slider_id_map, sliders_imported_count ]
	 */
	private function import_sliders( array $exported_sliders, $import_images, $publish_pages, $source_site, array $url_remap, $new_offer_id = 0 ) {
		$slider_id_map    = array();
		$sliders_imported = 0;

		if ( empty( $exported_sliders ) || ! class_exists( 'SwiftSlide_Sanitizer' ) ) {
			return array( $slider_id_map, $sliders_imported );
		}

		$cpt = defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider';

		// Pause SwiftSlide_Admin::save_slider while programmatically inserting slider posts.
		$had_ss_save = remove_action( 'save_post_' . $cpt, array( 'SwiftSlide_Admin', 'save_slider' ), 10 );

		try {
			foreach ( $exported_sliders as $sl_data ) {
				if ( ! is_array( $sl_data ) ) {
					continue;
				}
				if ( $sliders_imported >= self::MAX_SLIDERS ) {
					break;
				}

				$old_sid = absint( $sl_data['original_id'] ?? 0 );
				$title   = sanitize_text_field( (string) ( $sl_data['title'] ?? '' ) );
				if ( '' === $title ) {
					/* translators: %d: offer ID */
					$title = sprintf( __( 'Funnel #%d Slider', 'funnelcrafts' ), intval( $new_offer_id ) );
				}

				$raw_status = sanitize_key( (string) ( $sl_data['post_status'] ?? 'publish' ) );
				$status     = ( $publish_pages && in_array( $raw_status, array( 'publish', 'private' ), true ) ) ? $raw_status : ( $publish_pages ? 'publish' : 'draft' );

				$new_sid = wp_insert_post(
					array(
						'post_title'  => $title,
						'post_type'   => $cpt,
						'post_status' => $status,
					),
					true
				);

				if ( is_wp_error( $new_sid ) || ! $new_sid ) {
					continue;
				}
				$new_sid = intval( $new_sid );

				// Rehydrate slides with newly sideloaded local Media Library attachment IDs & full-quality local URLs.
				$rebuilt_slides = array();
				$raw_slides     = isset( $sl_data['slides'] ) && is_array( $sl_data['slides'] ) ? $sl_data['slides'] : array();
				foreach ( $raw_slides as $slide ) {
					if ( ! is_array( $slide ) ) {
						continue;
					}
					$src_url  = ! empty( $slide['image']['url'] ) ? (string) $slide['image']['url'] : (string) ( $slide['url'] ?? '' );
					$src_alt  = isset( $slide['alt'] ) ? (string) $slide['alt'] : (string) ( $slide['image']['alt'] ?? '' );
					$src_file = (string) ( $slide['image']['filename'] ?? '' );

					$new_att_id = 0;
					$final_url  = $src_url;
					$thumb_url  = $src_url;
					$width      = isset( $slide['width'] ) ? absint( $slide['width'] ) : 0;
					$height     = isset( $slide['height'] ) ? absint( $slide['height'] ) : 0;

					if ( $import_images && '' !== $src_url ) {
						$media = $this->sideload_remote_image( $src_url, $src_alt, $src_file, false );
						if ( $media && ! empty( $media['id'] ) ) {
							$new_att_id = absint( $media['id'] );
							$fq_url     = SwiftSlide_Sanitizer::get_full_quality_image_url( $new_att_id );
							$final_url  = '' !== $fq_url ? $fq_url : (string) $media['url'];
							$med_url    = wp_get_attachment_image_url( $new_att_id, 'medium' );
							$thumb_url  = $med_url ? (string) $med_url : $final_url;
							$meta       = wp_get_attachment_metadata( $new_att_id );
							if ( is_array( $meta ) ) {
								if ( ! empty( $meta['width'] ) ) {
									$width = absint( $meta['width'] );
								}
								if ( ! empty( $meta['height'] ) ) {
									$height = absint( $meta['height'] );
								}
							}
						}
					}

					if ( '' === $final_url ) {
						continue;
					}

					$slide_link = isset( $slide['link'] ) ? (string) $slide['link'] : '';
					if ( '' !== $slide_link && ! empty( $url_remap ) ) {
						foreach ( $url_remap as $old_u => $new_u ) {
							if ( '' !== $old_u && '' !== $new_u ) {
								$slide_link = str_replace( $old_u, $new_u, $slide_link );
							}
						}
					}

					$rebuilt_slides[] = array(
						'id'          => $new_att_id,
						'url'         => $final_url,
						'thumb_url'   => $thumb_url,
						'alt'         => $src_alt,
						'caption'     => isset( $slide['caption'] ) ? (string) $slide['caption'] : '',
						'link'        => $slide_link,
						'link_target' => ! empty( $slide['link_target'] ),
						'width'       => $width,
						'height'      => $height,
					);
				}

				$clean_slides   = SwiftSlide_Sanitizer::sanitize_slides( $rebuilt_slides );
				$raw_settings   = isset( $sl_data['settings'] ) && is_array( $sl_data['settings'] ) ? $sl_data['settings'] : array();
				$clean_settings = SwiftSlide_Sanitizer::sanitize_settings( $raw_settings );

				update_post_meta( $new_sid, '_swiftslide_slides', $clean_slides );
				update_post_meta( $new_sid, '_swiftslide_settings', $clean_settings );
				if ( $new_offer_id > 0 ) {
					update_post_meta( $new_sid, '_fc_imported_offer_id', intval( $new_offer_id ) );
				}

				if ( $old_sid > 0 ) {
					$slider_id_map[ $old_sid ] = $new_sid;
				}
				$sliders_imported++;
			}
		} finally {
			if ( $had_ss_save ) {
				add_action( 'save_post_' . $cpt, array( 'SwiftSlide_Admin', 'save_slider' ), 10, 2 );
			}
		}

		return array( $slider_id_map, $sliders_imported );
	}

	private function import_page( array $page_data, $new_offer_id, $old_offer_id, array $product_id_map, $import_images, $source_site, array $url_remap, $override_title = '', $publish_immediately = false, array $slider_id_map = array() ) {
		$title   = '' !== trim( (string) $override_title )
			? sanitize_text_field( $override_title )
			/* translators: %d: offer ID */
			: sanitize_text_field( (string) ( $page_data['post_title'] ?? sprintf( __( 'Offer #%d', 'funnelcrafts' ), $new_offer_id ) ) );
		$content = $this->rewrite_text_references( (string) ( $page_data['post_content'] ?? '' ), $new_offer_id, $old_offer_id, $import_images, $source_site, $url_remap, $slider_id_map );
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$content = self::strip_unsafe_html( $content );
		}
		$excerpt = wp_kses_post( (string) ( $page_data['post_excerpt'] ?? '' ) );
		$status  = ( $publish_immediately && current_user_can( 'publish_pages' ) && current_user_can( 'unfiltered_html' ) ) ? 'publish' : 'draft';

		// Pause save_post checkout indexer until Elementor data & linked offer meta are fully written.
		$had_indexer = remove_action( 'save_post', array( 'WCIPC_Offers', 'index_post_checkout_meta' ), 20 );

		$page_id = wp_insert_post(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_excerpt' => $excerpt,
				'post_status'  => $status ?: 'publish',
				'post_type'    => 'page',
			),
			true
		);

		if ( $had_indexer ) {
			add_action( 'save_post', array( 'WCIPC_Offers', 'index_post_checkout_meta' ), 20, 2 );
		}

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return 0;
		}
		update_post_meta( $page_id, '_wcipc_is_funnel_page', '1' );

		if ( ! empty( $page_data['page_template'] ) ) {
			update_post_meta( $page_id, '_wp_page_template', sanitize_text_field( $page_data['page_template'] ) );
		}

		if ( $import_images && ! empty( $page_data['featured_image']['url'] ) ) {
			$feat = $this->sideload_remote_image(
				$page_data['featured_image']['url'],
				$page_data['featured_image']['alt'] ?? '',
				$page_data['featured_image']['filename'] ?? '',
				false
			);
			if ( $feat && ! empty( $feat['id'] ) ) {
				set_post_thumbnail( $page_id, $feat['id'] );
			}
		}

		$is_elementor = ( 'builder' === ( $page_data['elementor_edit_mode'] ?? '' ) ) || ! empty( $page_data['elementor_data'] );
		if ( $is_elementor ) {
			update_post_meta( $page_id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $page_id, '_elementor_template_type', sanitize_text_field( (string) ( $page_data['elementor_template_type'] ?: 'wp-page' ) ) );

			$el_ver = ! empty( $page_data['elementor_version'] )
				? sanitize_text_field( $page_data['elementor_version'] )
				: ( defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
			update_post_meta( $page_id, '_elementor_version', $el_ver );

			if ( ! empty( $page_data['elementor_pro_version'] ) ) {
				update_post_meta( $page_id, '_elementor_pro_version', sanitize_text_field( $page_data['elementor_pro_version'] ) );
			}

			if ( ! empty( $page_data['elementor_page_settings'] ) && is_array( $page_data['elementor_page_settings'] ) ) {
				$remapped_page_settings = $this->remap_elementor_node(
					$page_data['elementor_page_settings'],
					$new_offer_id,
					$old_offer_id,
					$product_id_map,
					$import_images,
					$source_site,
					$url_remap,
					$slider_id_map
				);
				update_post_meta( $page_id, '_elementor_page_settings', $remapped_page_settings );
			}

			$el_data = $page_data['elementor_data'] ?? null;
			if ( is_string( $el_data ) && '' !== trim( $el_data ) ) {
				$decoded = json_decode( $el_data, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$el_data = $decoded;
				}
			}

			if ( is_array( $el_data ) ) {
				$remapped_el_data = $this->remap_elementor_node(
					$el_data,
					$new_offer_id,
					$old_offer_id,
					$product_id_map,
					$import_images,
					$source_site,
					$url_remap,
					$slider_id_map
				);
				$remapped_el_data = self::normalize_elementor_objects( $remapped_el_data );

				// Use raw Unicode only when wp_postmeta supports utf8mb4; on utf8/utf8mb3 tables, let JSON escape
				// 4-byte emojis as standard \uXXXX ASCII sequences so MySQL never silently rejects `_elementor_data`.
				global $wpdb;
				$pm_charset   = ( isset( $wpdb ) && method_exists( $wpdb, 'get_col_charset' ) )
					? (string) $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' )
					: 'utf8mb4';
				$encode_flags = ( 'utf8mb4' === $pm_charset )
					? ( JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
					: JSON_UNESCAPED_SLASHES;
				if ( defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ) {
					$encode_flags |= JSON_INVALID_UTF8_SUBSTITUTE;
				}
				$encoded_el_data = wp_json_encode( $remapped_el_data, $encode_flags );
				if ( false === $encoded_el_data ) {
					$encoded_el_data = wp_json_encode( $remapped_el_data );
				}
				if ( is_string( $encoded_el_data ) && '' !== $encoded_el_data ) {
					update_post_meta( $page_id, '_elementor_data', wp_slash( $encoded_el_data ) );
				}
			}

			if ( ! empty( $page_data['elementor_controls_usage'] ) && is_array( $page_data['elementor_controls_usage'] ) ) {
				update_post_meta( $page_id, '_elementor_controls_usage', $page_data['elementor_controls_usage'] );
			}

			delete_post_meta( $page_id, '_elementor_css' );
			delete_post_meta( $page_id, '_elementor_element_cache' );
			delete_post_meta( $page_id, '_elementor_page_assets' );
		}

		if ( ! empty( $page_data['extra_meta'] ) && is_array( $page_data['extra_meta'] ) ) {
			foreach ( $page_data['extra_meta'] as $mk => $mv ) {
				if ( ! self::is_safe_layout_meta_key( (string) $mk ) ) {
					continue;
				}
				if ( is_string( $mv ) ) {
					$mv = $this->rewrite_text_references( $mv, $new_offer_id, $old_offer_id, $import_images, $source_site, $url_remap, $slider_id_map );
					if ( ! current_user_can( 'unfiltered_html' ) ) {
						$mv = self::strip_unsafe_html( $mv );
					}
				}
				update_post_meta( $page_id, sanitize_key( (string) $mk ), $mv );
			}
		}

		return intval( $page_id );
	}

	private static function normalize_elementor_objects( $node ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		foreach ( $node as $k => $v ) {
			if ( 'settings' === $k && is_array( $v ) && empty( $v ) ) {
				$node[ $k ] = new stdClass();
			} elseif ( is_array( $v ) ) {
				$node[ $k ] = self::normalize_elementor_objects( $v );
			}
		}
		return $node;
	}

	private static function strip_unsafe_html( $str ) {
		$str = (string) $str;
		if ( '' === $str ) {
			return '';
		}
		if ( false !== strpos( $str, '<' ) || false !== stripos( $str, 'javascript:' ) ) {
			$str = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $str );
			$str = preg_replace( '#\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $str );
			$str = preg_replace( '#javascript\s*:#i', '', $str );

			if ( false !== strpos( $str, '<' ) ) {
				$style_blocks = array();
				$tok_salt     = function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false, false ) : bin2hex( random_bytes( 6 ) );
				$str          = preg_replace_callback(
					'#<style\b[^>]*>(.*?)</style>#is',
					function ( $m ) use ( &$style_blocks, $tok_salt ) {
						$css = (string) $m[1];
						$css = preg_replace( '#</?(?:script|style)\b[^>]*>#i', '', $css );
						$css = preg_replace( '#expression\s*\(#i', '', $css );
						$css = preg_replace( '#behavior\s*:#i', '', $css );
						$css = preg_replace( '#@import\b[^;]*;?#i', '', $css );
						$css = preg_replace( '#(?:javascript|vbscript)\s*:#i', '', $css );
						$css = preg_replace( '#url\s*\(\s*[\'\"]?\s*(?:javascript|vbscript|data):[^)]*\)#i', 'none', $css );
						$tok = '__WCIPC_STYLE_' . $tok_salt . '_' . count( $style_blocks ) . '__';
						$style_blocks[ $tok ] = '<style>' . $css . '</style>';
						return $tok;
					},
					$str
				);

				$str = wp_kses_post( $str );

				if ( ! empty( $style_blocks ) ) {
					$str = strtr( $str, $style_blocks );
				}
			}
		}
		return $str;
	}

	private function remap_elementor_node( $node, $new_offer_id, $old_offer_id, array $product_id_map, $import_images, $source_site, array $url_remap, array $slider_id_map = array() ) {
		if ( is_string( $node ) ) {
			$rewritten = $this->rewrite_text_references( $node, $new_offer_id, $old_offer_id, $import_images, $source_site, $url_remap, $slider_id_map );
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				$rewritten = self::strip_unsafe_html( $rewritten );
			}
			return $rewritten;
		}

		if ( ! is_array( $node ) ) {
			return $node;
		}

		if ( $import_images && isset( $node['url'] ) && is_string( $node['url'] ) && '' !== trim( $node['url'] ) && ( array_key_exists( 'id', $node ) || isset( $node['source'] ) ) ) {
			$candidate_url = trim( $node['url'] );
			$ext           = strtolower( pathinfo( (string) wp_parse_url( $candidate_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::$allowed_image_exts, true ) ) {
				$media = $this->sideload_remote_image( $candidate_url, isset( $node['alt'] ) ? (string) $node['alt'] : '', '', false );
				if ( $media ) {
					$node['id']  = $media['id'];
					$node['url'] = $media['url'];
				}
				return $node;
			}
		}

		$widget_type = isset( $node['widgetType'] ) ? (string) $node['widgetType'] : '';
		if ( 'wcipc_instant_checkout' === $widget_type && isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
			$source_mode = $node['settings']['offer_source'] ?? 'saved_offer';
			if ( 'saved_offer' === $source_mode ) {
				$node['settings']['saved_offer_id'] = strval( $new_offer_id );
			} elseif ( ! empty( $node['settings']['package_list'] ) && is_array( $node['settings']['package_list'] ) ) {
				foreach ( $node['settings']['package_list'] as $idx => $pkg ) {
					$old_pid = intval( $pkg['product_id'] ?? 0 );
					if ( $old_pid > 0 && isset( $product_id_map[ $old_pid ] ) ) {
						$node['settings']['package_list'][ $idx ]['product_id'] = strval( $product_id_map[ $old_pid ] );
					}
				}
			}
		} elseif ( 'wcipc_thankyou_widget' === $widget_type && isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
			$node['settings']['offer_id'] = strval( $new_offer_id );
		} elseif ( 'funnelcrafts_slider_widget' === $widget_type && isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
			$old_sid = absint( $node['settings']['slider_id'] ?? 0 );
			if ( $old_sid > 0 && isset( $slider_id_map[ $old_sid ] ) ) {
				$node['settings']['slider_id'] = strval( $slider_id_map[ $old_sid ] );
			}
		}

		foreach ( $node as $k => $v ) {
			$node[ $k ] = $this->remap_elementor_node( $v, $new_offer_id, $old_offer_id, $product_id_map, $import_images, $source_site, $url_remap, $slider_id_map );
		}

		return $node;
	}

	private function rewrite_text_references( $text, $new_offer_id, $old_offer_id, $import_images, $source_site, array $url_remap, array $slider_id_map = array() ) {
		if ( '' === $text ) {
			return $text;
		}

		if ( strpos( $text, 'custom_product_checkout' ) !== false || strpos( $text, 'funnelcrafts_checkout' ) !== false ) {
			$text = preg_replace_callback(
				'/\[(custom_product_checkout|funnelcrafts_checkout)([^\]]*)\]/i',
				function ( $m ) use ( $new_offer_id ) {
					$tag   = $m[1];
					$attrs = $m[2];
					if ( preg_match( '/\b(offer|id)=["\']?\d+["\']?/i', $attrs ) ) {
						$attrs = preg_replace( '/\b(offer|id)=["\']?\d+["\']?/i', '$1="' . intval( $new_offer_id ) . '"', $attrs );
						return '[' . $tag . $attrs . ']';
					}
					if ( '' === trim( $attrs ) ) {
						return '[' . $tag . ' offer="' . intval( $new_offer_id ) . '"]';
					}
					return $m[0];
				},
				$text
			);
		}

		if ( strpos( $text, 'wcipc_thankyou' ) !== false || strpos( $text, 'funnelcrafts_thankyou' ) !== false ) {
			$text = preg_replace(
				'/\[(wcipc_thankyou|funnelcrafts_thankyou)([^\]]*)\boffer=["\']?\d+["\']?/i',
				'[$1$2offer="' . intval( $new_offer_id ) . '"',
				$text
			);
		}

		if ( ! empty( $slider_id_map ) && ( stripos( $text, 'funnelcrafts_slider' ) !== false || stripos( $text, 'swiftslide' ) !== false ) ) {
			$text = preg_replace_callback(
				'/(\[(?:funnelcrafts_slider|swiftslide)\b[^\]]*?\bid\s*=\s*)(["\']?)(\d+)\2/i',
				function ( $m ) use ( $slider_id_map ) {
					$old_sid = absint( $m[3] );
					if ( $old_sid > 0 && isset( $slider_id_map[ $old_sid ] ) ) {
						return $m[1] . '"' . intval( $slider_id_map[ $old_sid ] ) . '"';
					}
					return $m[0];
				},
				$text
			);
		}

		if ( ! empty( $url_remap ) ) {
			foreach ( $url_remap as $old_url => $new_url ) {
				if ( '' !== $old_url && '' !== $new_url ) {
					$text = str_replace( $old_url, $new_url, $text );
				}
			}
		}

		if ( $import_images && '' !== $source_site && stripos( $text, 'wp-content/uploads/' ) !== false ) {
			$src_host = (string) wp_parse_url( $source_site, PHP_URL_HOST );
			$bare     = preg_replace( '/^www\./i', '', strtolower( $src_host ) );
			if ( '' !== $bare ) {
				$host_rx = 'https?://(?:www\.)?' . preg_quote( $bare, '#' );
				$text    = preg_replace_callback(
					'#(' . $host_rx . '/wp-content/uploads/[^"\'\s<>\)\?]+?\.(?:jpg|jpeg|png|gif|webp|avif|bmp)(?:\?[^"\'\s<>\)]*)?)#i',
					function ( $m ) {
						$media = $this->sideload_remote_image( $m[1], '', '', false );
						return ( $media && ! empty( $media['url'] ) ) ? $media['url'] : $m[1];
					},
					$text
				);
			}
		}

		return $text;
	}


	// =========================================================================
	// INDIVIDUAL SLIDER EXPORT & IMPORT (Portable Across FunnelCrafts Stores)
	// =========================================================================

	/**
	 * Export a single FunnelCrafts Sliders Studio slider (title, Desktop & Mobile settings,
	 * and all full-quality slide image files + metadata) as a portable .json file.
	 */
	public function handle_export_slider() {
		if ( ! $this->can_manage_sliders() ) {
			wp_die( esc_html__( 'Unauthorized request.', 'funnelcrafts' ), 403 );
		}

		$slider_id = isset( $_GET['slider_id'] ) ? absint( $_GET['slider_id'] ) : 0;
		check_admin_referer( 'wcipc_export_slider_' . $slider_id );

		if ( ! $this->is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key first.', 'funnelcrafts' ), 403 );
		}

		$cpt  = defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider';
		$post = $slider_id > 0 ? get_post( $slider_id ) : null;
		if ( ! $post || $cpt !== $post->post_type || 'trash' === $post->post_status ) {
			wp_die( esc_html__( 'Slider not found.', 'funnelcrafts' ), 404 );
		}

		$exported_list = $this->export_sliders( array( $slider_id ) );
		if ( empty( $exported_list[0] ) ) {
			wp_die( esc_html__( 'Could not serialize slider data.', 'funnelcrafts' ), 500 );
		}

		$payload = array(
			'schema'         => self::SLIDER_SCHEMA_ID,
			'plugin'         => 'FunnelCrafts',
			'plugin_version' => WCIPC_VERSION,
			'exported_at'    => gmdate( 'c' ),
			'source_site'    => home_url( '/' ),
			'slider'         => $exported_list[0],
		);

		$slug     = sanitize_title( $post->post_title ?: 'slider-' . $slider_id );
		$filename = sprintf( 'FunnelCrafts-slider-%s-%d.json', $slug, $slider_id );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$json_flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		if ( defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ) {
			$json_flags |= JSON_INVALID_UTF8_SUBSTITUTE;
		}
		$encoded = wp_json_encode( $payload, $json_flags );
		if ( false === $encoded ) {
			wp_die( esc_html__( 'Failed to encode slider JSON payload.', 'funnelcrafts' ), 500 );
		}
		echo $encoded; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Validate an uploaded FunnelCrafts slider .json file.
	 * Accepts individual `funnelcrafts-slider-v1` exports (and also extracts sliders from a funnel JSON if uploaded).
	 *
	 * @return array|WP_Error Normalized array with `source_site` and `sliders` list.
	 */
	private function parse_and_validate_slider_upload() {
		if ( ! $this->can_manage_sliders() ) {
			return new WP_Error( 'fc_slider_forbidden', __( 'You do not have permission to import sliders.', 'funnelcrafts' ) );
		}
		if ( ! $this->is_authorized() ) {
			return new WP_Error( 'fc_slider_license', __( 'Please activate a valid FunnelCrafts license key before importing sliders.', 'funnelcrafts' ) );
		}
		if ( empty( $_FILES['fc_slider_import_file'] ) || ! is_array( $_FILES['fc_slider_import_file'] ) ) {
			return new WP_Error( 'fc_slider_no_file', __( 'No slider JSON file was uploaded.', 'funnelcrafts' ) );
		}

		$file = $_FILES['fc_slider_import_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'fc_slider_upload_err', __( 'File upload failed. Please try again.', 'funnelcrafts' ) );
		}

		$size = intval( $file['size'] ?? 0 );
		if ( $size <= 0 || $size > self::MAX_FILE_SIZE ) {
			return new WP_Error( 'fc_slider_size', __( 'Invalid file size. Slider JSON must be under 20 MB.', 'funnelcrafts' ) );
		}

		$orig_name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		if ( strtolower( pathinfo( $orig_name, PATHINFO_EXTENSION ) ) !== 'json' ) {
			return new WP_Error( 'fc_slider_ext', __( 'Invalid file type. Please upload a valid .json FunnelCrafts slider export.', 'funnelcrafts' ) );
		}

		$raw = file_get_contents( $file['tmp_name'] );
		if ( false === $raw || '' === trim( $raw ) ) {
			return new WP_Error( 'fc_slider_empty', __( 'The uploaded JSON file is empty.', 'funnelcrafts' ) );
		}

		$raw     = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		$payload = json_decode( $raw, true, self::MAX_JSON_DEPTH );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) ) {
			return new WP_Error( 'fc_slider_json', __( 'Could not parse JSON file (malformed or excessively nested JSON).', 'funnelcrafts' ) );
		}

		$schema  = (string) ( $payload['schema'] ?? '' );
		$sliders = array();

		if ( in_array( $schema, array( self::SLIDER_SCHEMA_ID, 'FunnelCrafts-slider-v1' ), true ) && ! empty( $payload['slider'] ) && is_array( $payload['slider'] ) ) {
			$sliders = array( $payload['slider'] );
		} elseif ( ! empty( $payload['sliders'] ) && is_array( $payload['sliders'] ) ) {
			$sliders = array_values( array_filter( $payload['sliders'], 'is_array' ) );
		}

		if ( empty( $sliders ) ) {
			return new WP_Error( 'fc_slider_schema', __( 'This JSON file is not a valid FunnelCrafts slider export (no slider data found).', 'funnelcrafts' ) );
		}

		if ( count( $sliders ) > self::MAX_SLIDERS ) {
			return new WP_Error(
				'fc_slider_limit',
				sprintf(
					/* translators: %d: maximum sliders allowed */
					__( 'Import aborted: file exceeds maximum allowed limit of %d sliders.', 'funnelcrafts' ),
					self::MAX_SLIDERS
				)
			);
		}

		return array(
			'source_site' => isset( $payload['source_site'] ) ? untrailingslashit( (string) $payload['source_site'] ) : '',
			'sliders'     => $sliders,
		);
	}

	/**
	 * Step 1 (AJAX): Validate uploaded slider JSON, build media queue, and stage chunked import job.
	 */
	public function ajax_import_slider_init() {
		try {
			check_ajax_referer( 'wcipc_import_slider_nonce', '_wpnonce' );

			$parsed = $this->parse_and_validate_slider_upload();
			if ( is_wp_error( $parsed ) ) {
				wp_send_json_error( array( 'message' => $parsed->get_error_message() ), 400 );
			}

			$import_images  = ! empty( $_POST['fc_slider_import_images'] );
			$publish_slider = ! empty( $_POST['fc_slider_publish'] );
			$custom_name    = isset( $_POST['fc_slider_import_name'] ) ? sanitize_text_field( wp_unslash( $_POST['fc_slider_import_name'] ) ) : '';
			$source_site    = $parsed['source_site'];
			$sliders        = $parsed['sliders'];

			$media_queue = $import_images
				? $this->collect_media_queue( array( 'sliders' => $sliders ), $source_site )
				: array();

			$job_id = 'sl_' . substr( md5( wp_generate_uuid4() . '|' . get_current_user_id() . '|' . microtime( true ) ), 0, 17 );

			$job = array(
				'type'             => 'slider',
				'user_id'          => get_current_user_id(),
				'created_at'       => time(),
				'sliders'          => $sliders,
				'import_images'    => $import_images,
				'publish_slider'   => $publish_slider,
				'custom_name'      => $custom_name,
				'source_site'      => $source_site,
				'media_queue'      => $media_queue,
				'media_offset'     => 0,
				'media_map'        => array(),
				'images_imported'  => 0,
				'downloaded_bytes' => 0,
			);

			$this->cleanup_stale_import_files( $this->get_import_tmp_dir() );

			if ( ! $this->save_ajax_job( $job_id, $job ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Could not stage the slider import job on this server. Check disk quota and wp-content/uploads permissions.', 'funnelcrafts' ),
					),
					500
				);
			}

			$first_title = '' !== $custom_name
				? $custom_name
				: (string) ( $sliders[0]['title'] ?? __( 'Imported Slider', 'funnelcrafts' ) );

			wp_send_json_success(
				array(
					'job_id'        => $job_id,
					'total_images'  => count( $media_queue ),
					'total_sliders' => count( $sliders ),
					'slider_name'   => $first_title,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Slider import staging error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Step 2 (AJAX): Sideload 2 slider images per lightweight AJAX batch (strict 12s per-call cap).
	 */
	public function ajax_import_slider_media_batch() {
		try {
			check_ajax_referer( 'wcipc_import_slider_nonce', '_wpnonce' );

			if ( ! $this->can_manage_sliders() || ! $this->is_authorized() ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
			}

			$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
			$job    = $this->load_ajax_job( $job_id );
			if ( ! $job || 'slider' !== ( $job['type'] ?? '' ) ) {
				wp_send_json_error( array( 'message' => __( 'Slider import session expired. Please upload the JSON file again.', 'funnelcrafts' ) ), 400 );
			}

			$this->media_cache      = is_array( $job['media_map'] ) ? $job['media_map'] : array();
			$this->images_imported  = intval( $job['images_imported'] );
			$this->downloaded_bytes = intval( $job['downloaded_bytes'] );
			$this->cache_only_media = false;
			$this->media_deadline   = time() + 12;

			$queue      = is_array( $job['media_queue'] ) ? $job['media_queue'] : array();
			$total      = count( $queue );
			$offset     = intval( $job['media_offset'] );
			$batch_size = 2;
			$processed  = 0;

			while ( $offset < $total && $processed < $batch_size ) {
				if ( $processed > 0 && time() >= $this->media_deadline ) {
					break;
				}
				$item = $queue[ $offset ];
				$offset++;
				$processed++;

				if ( empty( $item['url'] ) ) {
					continue;
				}

				try {
					$this->sideload_remote_image(
						$item['url'],
						$item['alt'] ?? '',
						$item['filename'] ?? '',
						false
					);
				} catch ( \Throwable $e ) {
					// Skip single failing remote image gracefully without aborting slider import.
				}
			}

			$job['media_offset']     = $offset;
			$job['media_map']        = $this->media_cache;
			$job['images_imported']  = $this->images_imported;
			$job['downloaded_bytes'] = $this->downloaded_bytes;
			$this->cleanup_stale_import_files( $this->get_import_tmp_dir() );

			if ( ! $this->save_ajax_job( $job_id, $job ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Could not update the slider import session. Check server permissions.', 'funnelcrafts' ),
					),
					500
				);
			}

			wp_send_json_success(
				array(
					'done'            => ( $offset >= $total ),
					'processed'       => $offset,
					'total'           => $total,
					'images_imported' => $this->images_imported,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Slider media sync error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Step 3 (AJAX): Recreate the imported slider post with sideloaded Media Library images & settings.
	 */
	public function ajax_import_slider_finalize() {
		try {
			check_ajax_referer( 'wcipc_import_slider_nonce', '_wpnonce' );

			if ( ! $this->can_manage_sliders() || ! $this->is_authorized() ) {
				wp_send_json_error( array( 'message' => __( 'Unauthorized request.', 'funnelcrafts' ) ), 403 );
			}

			$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
			$job    = $this->load_ajax_job( $job_id );
			if ( ! $job || 'slider' !== ( $job['type'] ?? '' ) ) {
				wp_send_json_error( array( 'message' => __( 'Slider import session expired. Please upload the JSON file again.', 'funnelcrafts' ) ), 400 );
			}

			$this->media_cache      = is_array( $job['media_map'] ) ? $job['media_map'] : array();
			$this->images_imported  = intval( $job['images_imported'] );
			$this->cache_only_media = true;

			$sliders = is_array( $job['sliders'] ) ? $job['sliders'] : array();
			$custom  = trim( (string) ( $job['custom_name'] ?? '' ) );
			if ( '' !== $custom && ! empty( $sliders[0] ) && is_array( $sliders[0] ) ) {
				$sliders[0]['title'] = $custom;
			}

			list( $slider_id_map, $sliders_imported ) = $this->import_sliders(
				$sliders,
				! empty( $job['import_images'] ),
				! empty( $job['publish_slider'] ),
				(string) ( $job['source_site'] ?? '' ),
				array(),
				0
			);

			$this->delete_ajax_job( $job_id );

			$new_slider_ids = array_values( $slider_id_map );
			$first_new_id   = ! empty( $new_slider_ids[0] ) ? intval( $new_slider_ids[0] ) : 0;

			// Fallback: if original_id was 0 in custom JSON, fetch the most recently inserted slider.
			if ( $first_new_id <= 0 && $sliders_imported > 0 ) {
				$recent = get_posts(
					array(
						'post_type'      => defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider',
						'post_status'    => array( 'publish', 'draft', 'private' ),
						'posts_per_page' => 1,
						'orderby'        => 'ID',
						'order'          => 'DESC',
						'fields'         => 'ids',
					)
				);
				if ( ! empty( $recent[0] ) ) {
					$first_new_id = intval( $recent[0] );
				}
			}

			$slides_count = ( $first_new_id > 0 && class_exists( 'SwiftSlide_Sanitizer' ) )
				? count( SwiftSlide_Sanitizer::get_slider_slides( $first_new_id ) )
				: 0;

			$redirect_url = class_exists( 'WooCommerce' )
				? add_query_arg(
					array(
						'page'            => 'wc-instant-checkout',
						'view'            => 'sliders',
						'slider_imported' => $first_new_id,
						'imported_slides' => $slides_count,
						'imported_images' => $this->images_imported,
					),
					admin_url( 'admin.php' )
				)
				: ( $first_new_id > 0
					? admin_url( 'post.php?action=edit&post=' . $first_new_id )
					: admin_url( 'edit.php?post_type=' . ( defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider' ) )
				);

			wp_send_json_success(
				array(
					'slider_id'        => $first_new_id,
					'sliders_imported' => $sliders_imported,
					'slides_imported'  => $slides_count,
					'redirect_url'     => $redirect_url,
				)
			);
		} catch ( \Throwable $e ) {
			wp_send_json_error(
				/* translators: %s: error message */
				array( 'message' => sprintf( __( 'Slider finalization error: %s', 'funnelcrafts' ), $e->getMessage() ) ),
				500
			);
		}
	}

	/**
	 * Synchronous non-JS fallback handler for individual Slider JSON import.
	 */
	public function handle_import_slider() {
		try {
			check_admin_referer( 'wcipc_import_slider_nonce' );

			$parsed = $this->parse_and_validate_slider_upload();
			if ( is_wp_error( $parsed ) ) {
				$this->redirect_slider_error( $parsed->get_error_message() );
			}

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$import_images  = ! empty( $_POST['fc_slider_import_images'] );
			$publish_slider = ! empty( $_POST['fc_slider_publish'] );
			$custom_name    = isset( $_POST['fc_slider_import_name'] ) ? sanitize_text_field( wp_unslash( $_POST['fc_slider_import_name'] ) ) : '';
			$source_site    = $parsed['source_site'];
			$sliders        = $parsed['sliders'];

			if ( '' !== trim( $custom_name ) && ! empty( $sliders[0] ) && is_array( $sliders[0] ) ) {
				$sliders[0]['title'] = $custom_name;
			}

			$this->media_cache      = array();
			$this->images_imported  = 0;
			$this->downloaded_bytes = 0;
			$this->cache_only_media = false;
			$this->media_deadline   = time() + 16;

			if ( $import_images ) {
				$media_queue = $this->collect_media_queue( array( 'sliders' => $sliders ), $source_site );
				foreach ( $media_queue as $item ) {
					if ( time() >= $this->media_deadline ) {
						break;
					}
					try {
						$this->sideload_remote_image( $item['url'], $item['alt'], $item['filename'], false );
					} catch ( \Throwable $e ) {
						// Continue safely.
					}
				}
			}

			$this->cache_only_media = true;

			list( $slider_id_map, $sliders_imported ) = $this->import_sliders(
				$sliders,
				$import_images,
				$publish_slider,
				$source_site,
				array(),
				0
			);

			$new_slider_ids = array_values( $slider_id_map );
			$first_new_id   = ! empty( $new_slider_ids[0] ) ? intval( $new_slider_ids[0] ) : 0;
			$slides_count   = ( $first_new_id > 0 && class_exists( 'SwiftSlide_Sanitizer' ) )
				? count( SwiftSlide_Sanitizer::get_slider_slides( $first_new_id ) )
				: 0;

			$redirect_url = class_exists( 'WooCommerce' )
				? add_query_arg(
					array(
						'page'            => 'wc-instant-checkout',
						'view'            => 'sliders',
						'slider_imported' => $first_new_id,
						'imported_slides' => $slides_count,
						'imported_images' => $this->images_imported,
					),
					admin_url( 'admin.php' )
				)
				: ( $first_new_id > 0
					? admin_url( 'post.php?action=edit&post=' . $first_new_id )
					: admin_url( 'edit.php?post_type=' . ( defined( 'SWIFTSLIDE_CPT' ) ? SWIFTSLIDE_CPT : 'swiftslide_slider' ) )
				);

			wp_safe_redirect( $redirect_url );
			exit;
		} catch ( \Throwable $e ) {
			/* translators: %s: error message */
			$this->redirect_slider_error( sprintf( __( 'Slider import failed: %s', 'funnelcrafts' ), $e->getMessage() ) );
		}
	}

	private function redirect_slider_error( $message ) {
		set_transient( 'fc_slider_import_error_' . get_current_user_id(), (string) $message, 60 );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                => 'wc-instant-checkout',
					'view'                => 'sliders',
					'slider_import_error' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}

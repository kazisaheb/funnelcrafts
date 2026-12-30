<?php
/**
 * Custom Post Type and List Table enhancements for SwiftSlide.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SwiftSlide_Post_Type {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_filter( 'manage_' . SWIFTSLIDE_CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . SWIFTSLIDE_CPT . '_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_action_swiftslide_duplicate', array( __CLASS__, 'handle_duplicate' ) );
		add_filter( 'post_updated_messages', array( __CLASS__, 'updated_messages' ) );
		add_action( 'admin_footer-edit.php', array( __CLASS__, 'list_table_scripts' ) );
	}

	/**
	 * Register the SwiftSlide custom post type.
	 */
	public static function register_post_type() {
		$labels = array(
			'name'                  => _x( 'FunnelCrafts Sliders', 'Post type general name', 'funnelcrafts' ),
			'singular_name'         => _x( 'Slider', 'Post type singular name', 'funnelcrafts' ),
			'menu_name'             => _x( 'Sliders Studio', 'Admin Menu text', 'funnelcrafts' ),
			'name_admin_bar'        => _x( 'FunnelCrafts Slider', 'Add New on Toolbar', 'funnelcrafts' ),
			'add_new'               => __( 'Add New Slider', 'funnelcrafts' ),
			'add_new_item'          => __( 'Add New FunnelCrafts Slider', 'funnelcrafts' ),
			'new_item'              => __( 'New Slider', 'funnelcrafts' ),
			'edit_item'             => __( 'Edit Slider', 'funnelcrafts' ),
			'view_item'             => __( 'View Slider', 'funnelcrafts' ),
			'all_items'             => __( 'All Sliders', 'funnelcrafts' ),
			'search_items'          => __( 'Search Sliders', 'funnelcrafts' ),
			'not_found'             => __( 'No sliders found. Create your first slider!', 'funnelcrafts' ),
			'not_found_in_trash'    => __( 'No sliders found in Trash.', 'funnelcrafts' ),
		);

		$svg_icon = 'data:image/svg+xml;base64,' . base64_encode(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="M9 12l2-2-2-2"/><path d="M15 12l-2-2 2-2"/><circle cx="8" cy="17" r="1" fill="#a7aaad"/><circle cx="12" cy="17" r="1" fill="#a7aaad"/><circle cx="16" cy="17" r="1" fill="#a7aaad"/></svg>'
		);

		$args = array(
			'labels'              => $labels,
			'public'              => false,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'show_in_menu'        => false,
			'query_var'           => false,
			'rewrite'             => false,
			'capability_type'     => 'post',
			'has_archive'         => false,
			'hierarchical'        => false,
			'menu_position'       => 26,
			'menu_icon'           => $svg_icon,
			'supports'            => array( 'title' ),
			'show_in_rest'        => false,
		);

		register_post_type( SWIFTSLIDE_CPT, $args );
	}

	/**
	 * Customize admin list columns.
	 *
	 * @param array $columns Default columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		return array(
			'cb'                   => isset( $columns['cb'] ) ? $columns['cb'] : '<input type="checkbox" />',
			'swiftslide_preview'   => __( 'Preview', 'funnelcrafts' ),
			'title'                => __( 'Slider Name', 'funnelcrafts' ),
			'swiftslide_shortcode' => __( 'Shortcode', 'funnelcrafts' ),
			'swiftslide_config'    => __( 'Desktop & Mobile Setup', 'funnelcrafts' ),
			'swiftslide_slides'    => __( 'Slides', 'funnelcrafts' ),
			'date'                 => __( 'Date', 'funnelcrafts' ),
		);
	}

	/**
	 * Render custom list table column cells.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Slider post ID.
	 */
	public static function render_column( $column, $post_id ) {
		switch ( $column ) {
			case 'swiftslide_preview':
				$slides = SwiftSlide_Sanitizer::get_slider_slides( $post_id );
				if ( empty( $slides ) ) {
					echo '<span class="ss-list-empty-thumb">' . esc_html__( 'No images', 'funnelcrafts' ) . '</span>';
				} else {
					echo '<div class="ss-list-thumbs">';
					$slice = array_slice( $slides, 0, 3 );
					foreach ( $slice as $slide ) {
						echo '<img src="' . esc_url( $slide['thumb_url'] ) . '" alt="' . esc_attr( $slide['alt'] ) . '" />';
					}
					if ( count( $slides ) > 3 ) {
						echo '<span class="ss-list-more">+' . esc_html( count( $slides ) - 3 ) . '</span>';
					}
					echo '</div>';
				}
				break;

			case 'swiftslide_shortcode':
				$shortcode = sprintf( '[funnelcrafts_slider id="%d"]', (int) $post_id );
				echo '<div class="ss-list-shortcode-wrap">';
				echo '<code class="ss-list-shortcode">' . esc_html( $shortcode ) . '</code>';
				echo '<button type="button" class="button button-small ss-copy-btn" data-copy="' . esc_attr( $shortcode ) . '">' . esc_html__( 'Copy', 'funnelcrafts' ) . '</button>';
				echo '</div>';
				break;

			case 'swiftslide_config':
				$s       = SwiftSlide_Sanitizer::get_slider_settings( $post_id );
				$d_ratio = 'custom' === $s['desktop_aspect_ratio']
					? $s['desktop_custom_ratio_w'] . ':' . $s['desktop_custom_ratio_h']
					: $s['desktop_aspect_ratio'];
				$m_ratio = 'custom' === $s['mobile_aspect_ratio']
					? $s['mobile_custom_ratio_w'] . ':' . $s['mobile_custom_ratio_h']
					: $s['mobile_aspect_ratio'];

				echo '<div class="ss-list-meta-lines">';
				echo '<div><strong>' . esc_html__( 'Desktop:', 'funnelcrafts' ) . '</strong> '
					. esc_html(
						sprintf(
							/* translators: 1: slide count, 2: ratio, 3: speed in ms */
							__( '%1$d slides · %2$s · %3$dms', 'funnelcrafts' ),
							(int) $s['desktop_slides_to_show'],
							$d_ratio,
							(int) $s['desktop_speed']
						)
					)
					. '</div>';
				$m_cols = max( 1, min( 2, (int) ( $s['mobile_slides_to_show'] ?? 1 ) ) );
				echo '<div><strong>' . esc_html__( 'Mobile:', 'funnelcrafts' ) . '</strong> '
					. esc_html(
						sprintf(
							/* translators: 1: slide count, 2: ratio, 3: speed in ms */
							_n( '%1$d slide · %2$s · %3$dms', '%1$d slides · %2$s · %3$dms', $m_cols, 'funnelcrafts' ),
							$m_cols,
							$m_ratio,
							(int) $s['mobile_speed']
						)
					)
					. '</div>';
				echo '</div>';
				break;

			case 'swiftslide_slides':
				$slides = SwiftSlide_Sanitizer::get_slider_slides( $post_id );
				echo '<span class="ss-list-count-pill">' . esc_html( count( $slides ) ) . '</span>';
				break;
		}
	}

	/**
	 * Add Duplicate action to slider rows.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_Post $post    Current post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( SWIFTSLIDE_CPT !== $post->post_type || ! current_user_can( 'edit_posts' ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			admin_url( 'admin.php?action=swiftslide_duplicate&post=' . (int) $post->ID ),
			'swiftslide_duplicate_' . (int) $post->ID
		);

		$export_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'    => 'wcipc_export_slider',
					'slider_id' => (int) $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'wcipc_export_slider_' . (int) $post->ID
		);
		$actions['fc_export_slider']     = '<a href="' . esc_url( $export_url ) . '">' . esc_html__( 'Export JSON', 'funnelcrafts' ) . '</a>';
		$actions['swiftslide_duplicate'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Duplicate', 'funnelcrafts' ) . '</a>';
		unset( $actions['inline hide-if-no-js'] );

		return $actions;
	}

	/**
	 * Handle duplicating a slider along with slides and settings.
	 */
	public static function handle_duplicate() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_posts' ) || ! class_exists( 'SwiftSlide_Admin' ) || ! SwiftSlide_Admin::is_authorized() ) {
			wp_die( esc_html__( 'Please activate a valid FunnelCrafts license key to duplicate sliders.', 'funnelcrafts' ), 403 );
		}

		check_admin_referer( 'swiftslide_duplicate_' . $post_id );

		$source = get_post( $post_id );
		if ( ! $source || SWIFTSLIDE_CPT !== $source->post_type ) {
			wp_die( esc_html__( 'Slider not found.', 'funnelcrafts' ) );
		}

		$new_id = wp_insert_post(
			array(
				'post_title'  => $source->post_title . ' ' . __( '(Copy)', 'funnelcrafts' ),
				'post_type'   => SWIFTSLIDE_CPT,
				'post_status' => 'publish',
			)
		);

		if ( $new_id && ! is_wp_error( $new_id ) ) {
			$slides   = get_post_meta( $post_id, '_swiftslide_slides', true );
			$settings = get_post_meta( $post_id, '_swiftslide_settings', true );
			if ( is_array( $slides ) ) {
				update_post_meta( $new_id, '_swiftslide_slides', $slides );
			}
			if ( is_array( $settings ) ) {
				update_post_meta( $new_id, '_swiftslide_settings', $settings );
			}
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . (int) $new_id ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . SWIFTSLIDE_CPT ) );
		exit;
	}

	/**
	 * Custom status messages for SwiftSlide posts.
	 *
	 * @param array $messages Post updated messages.
	 * @return array
	 */
	public static function updated_messages( $messages ) {
		global $post;
		$shortcode = $post ? sprintf( '[funnelcrafts_slider id="%d"]', (int) $post->ID ) : '';

		$messages[ SWIFTSLIDE_CPT ] = array(
			0  => '',
			1  => sprintf( __( 'Slider updated. Shortcode: %s', 'funnelcrafts' ), $shortcode ),
			4  => __( 'Slider updated.', 'funnelcrafts' ),
			6  => sprintf( __( 'Slider published! Embed it anywhere using %s', 'funnelcrafts' ), $shortcode ),
			7  => __( 'Slider saved.', 'funnelcrafts' ),
			10 => __( 'Slider draft updated.', 'funnelcrafts' ),
		);

		return $messages;
	}

	/**
	 * Lightweight inline script & CSS for the All Sliders list table copy button.
	 */
	public static function list_table_scripts() {
		$screen = get_current_screen();
		if ( ! $screen || SWIFTSLIDE_CPT !== $screen->post_type ) {
			return;
		}
		?>
		<style>
			.column-swiftslide_preview { width: 136px; }
			.column-swiftslide_slides { width: 72px; text-align: center; }
			.ss-list-thumbs { display: flex; align-items: center; gap: 4px; }
			.ss-list-thumbs img { width: 34px; height: 34px; object-fit: cover; border-radius: 6px; border: 1px solid #e2e8f0; }
			.ss-list-more { font-size: 11px; font-weight: 600; color: #475569; background: #f1f5f9; padding: 3px 6px; border-radius: 6px; }
			.ss-list-empty-thumb { font-size: 12px; color: #94a3b8; font-style: italic; }
			.ss-list-shortcode-wrap { display: inline-flex; align-items: center; gap: 6px; }
			.ss-list-shortcode { background: #f1f5f9; color: #1e293b; padding: 4px 8px; border-radius: 6px; font-size: 12px; border: 1px solid #e2e8f0; }
			.ss-list-count-pill { display: inline-flex; align-items: center; justify-content: center; min-width: 28px; height: 24px; padding: 0 8px; border-radius: 999px; background: #eef2ff; color: #4338ca; font-weight: 600; font-size: 12px; }
			.ss-list-meta-lines { font-size: 12px; line-height: 1.55; color: #475569; }
		</style>
		<script>
			document.addEventListener('click', function (e) {
				var btn = e.target.closest('.ss-copy-btn');
				if (!btn) return;
				var text = btn.getAttribute('data-copy');
				if (!text) return;
				function done() {
					var orig = btn.textContent;
					btn.textContent = '<?php echo esc_js( __( 'Copied!', 'funnelcrafts' ) ); ?>';
					setTimeout(function () { btn.textContent = orig; }, 1400);
				}
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(text).then(done).catch(function () {
						var ta = document.createElement('textarea');
						ta.value = text;
						document.body.appendChild(ta);
						ta.select();
						document.execCommand('copy');
						document.body.removeChild(ta);
						done();
					});
				} else {
					var ta = document.createElement('textarea');
					ta.value = text;
					document.body.appendChild(ta);
					ta.select();
					document.execCommand('copy');
					document.body.removeChild(ta);
					done();
				}
			});
		</script>
		<?php
	}
}

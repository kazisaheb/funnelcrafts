<?php
/**
 * FunnelCrafts Independent Landing Page Canvas Template.
 *
 * Renders a standalone, full-width HTML5 landing page without theme header,
 * navbar, sidebar, page title, or theme footer while keeping wp_head(),
 * wp_footer(), WooCommerce checkout scripts, Pixels, and Custom Scripts active.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wcipc_canvas_context = 'offer';
$wcipc_ty_canvas      = class_exists( 'WCIPC_Frontend' ) ? WCIPC_Frontend::get_thankyou_canvas_state() : null;
if ( null !== $wcipc_ty_canvas ) {
	$wcipc_canvas_context = 'thankyou';
} elseif ( function_exists( 'is_product' ) && is_product() ) {
	$wcipc_canvas_context = 'product';
} elseif ( class_exists( 'WCIPC_Catalog' ) && WCIPC_Catalog::is_canvas_mode_active() ) {
	$wcipc_canvas_context = 'catalog';
}

$wcipc_block_html = '';
if ( in_array( $wcipc_canvas_context, array( 'product', 'catalog' ), true ) && class_exists( 'WCIPC_Frontend' ) ) {
	// Render filtered FSE Block Template BEFORE wp_head() so block/gallery/catalog/checkout styles enqueue cleanly.
	$wcipc_block_html = WCIPC_Frontend::prepare_canvas_block_template_html( $wcipc_canvas_context );
}

$wcipc_body_cls = 'wcipc-canvas-page' . ( '' !== $wcipc_block_html ? ' wcipc-block-canvas' : '' );
if ( 'thankyou' === $wcipc_canvas_context ) {
	$wcipc_body_cls .= ' wcipc-ty-canvas-page';
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?php wp_head(); ?>
</head>
<body <?php body_class( $wcipc_body_cls ); ?>>
<?php
if ( function_exists( 'wp_body_open' ) ) {
	wp_body_open();
}
?>
<?php if ( '' !== $wcipc_block_html ) : ?>
	<div id="wcipc-canvas-main" class="wcipc-canvas-main">
		<?php echo $wcipc_block_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress block template output from get_the_block_template_html(). ?>
		<?php if ( 'product' === $wcipc_canvas_context && class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() && ! WCIPC_Single_Product::has_rendered_on_page() ) : ?>
			<div class="woocommerce wcipc-sp-canvas-container wcipc-sp-canvas-fallback">
				<?php WCIPC_Single_Product::render_checkout_box_fallback(); ?>
			</div>
		<?php endif; ?>
	</div>
<?php else : ?>
	<main id="wcipc-canvas-main" class="wcipc-canvas-main">
		<?php
		if ( 'product' === $wcipc_canvas_context ) :
			$wcipc_el_rendered = ( function_exists( 'elementor_theme_do_location' ) && elementor_theme_do_location( 'single' ) );
			if ( ! $wcipc_el_rendered ) :
				?>
				<div class="woocommerce wcipc-sp-canvas-container">
					<?php
					if ( function_exists( 'woocommerce_output_all_notices' ) ) {
						woocommerce_output_all_notices();
					}
					while ( have_posts() ) :
						the_post();
						if ( function_exists( 'wc_setup_product_data' ) && ( empty( $GLOBALS['product'] ) || ! ( $GLOBALS['product'] instanceof WC_Product ) ) ) {
							wc_setup_product_data( get_post() );
						}
						if ( function_exists( 'wc_get_template_part' ) ) {
							wc_get_template_part( 'content', 'single-product' );
						} else {
							the_content();
						}
					endwhile;
					if ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() && ! WCIPC_Single_Product::has_rendered_on_page() ) {
						WCIPC_Single_Product::render_checkout_box_fallback();
					}
					?>
				</div>
				<?php
			elseif ( class_exists( 'WCIPC_Single_Product' ) && WCIPC_Single_Product::is_active_context() && ! WCIPC_Single_Product::has_rendered_on_page() ) :
				?>
				<div class="woocommerce wcipc-sp-canvas-container wcipc-sp-canvas-fallback">
					<?php WCIPC_Single_Product::render_checkout_box_fallback(); ?>
				</div>
				<?php
			endif;
		elseif ( 'catalog' === $wcipc_canvas_context && class_exists( 'WCIPC_Catalog' ) && ! WCIPC_Catalog::is_direct_checkout_page() ) :
			if ( ! function_exists( 'elementor_theme_do_location' ) || ! elementor_theme_do_location( 'archive' ) ) :
				?>
				<div class="woocommerce wcipc-cat-canvas-container">
					<?php
					if ( class_exists( 'WCIPC_Catalog' ) ) {
						WCIPC_Catalog::maybe_render_visual_header_html();
					}
					if ( function_exists( 'woocommerce_output_all_notices' ) ) {
						woocommerce_output_all_notices();
					}
					if ( function_exists( 'woocommerce_product_loop' ) && woocommerce_product_loop() ) {
						do_action( 'woocommerce_before_shop_loop' );
						woocommerce_product_loop_start();
						if ( function_exists( 'wc_get_loop_prop' ) && wc_get_loop_prop( 'total' ) ) {
							while ( have_posts() ) {
								the_post();
								do_action( 'woocommerce_shop_loop' );
								wc_get_template_part( 'content', 'product' );
							}
						}
						woocommerce_product_loop_end();
						do_action( 'woocommerce_after_shop_loop' );
					} else {
						do_action( 'woocommerce_no_products_found' );
					}
					if ( class_exists( 'WCIPC_Catalog' ) ) {
						WCIPC_Catalog::maybe_render_visual_footer_html();
					}
					?>
				</div>
				<?php
			endif;
		else :
			if ( 'thankyou' === $wcipc_canvas_context && is_array( $wcipc_ty_canvas ) && ! empty( $wcipc_ty_canvas['is_order_received'] ) && ( $wcipc_ty_canvas['order'] instanceof WC_Order ) && class_exists( 'WCIPC_Thankyou' ) ) :
				WCIPC_Thankyou::ensure_thankyou_style();
				?>
				<div class="woocommerce wcipc-ty-canvas-container">
					<?php
					echo WCIPC_Thankyou::render_card_html( $wcipc_ty_canvas['order'], $wcipc_ty_canvas['offer'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped HTML markup generated by WCIPC_Thankyou.
					WCIPC_Thankyou::fire_thankyou_hooks_once( $wcipc_ty_canvas['order'] );
					?>
				</div>
				<?php
			else :
				while ( have_posts() ) :
					the_post();
					the_content();
				endwhile;
			endif;
		endif;
		?>
	</main>
<?php endif; ?>
<?php wp_footer(); ?>
</body>
</html>

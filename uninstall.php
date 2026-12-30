<?php
/**
 * FunnelCrafts Unified Uninstall Handler
 * Removes FunnelCrafts-owned options, transients, cron hooks, slider posts, and metadata
 * ONLY when the administrator explicitly enabled "Delete all plugin data on uninstall".
 * Never deletes WooCommerce orders, products, customers, or landing pages.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! current_user_can( 'delete_plugins' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'wcipc_72h_license_check' );

$protection = get_option( 'wcipc_protection_settings', array() );
if ( ! is_array( $protection ) || empty( $protection['delete_on_uninstall'] ) ) {
	return;
}

$options = array(
	'wcipc_offers',
	'wcipc_offer_next_id',
	'wcipc_offers_migrated_v5',
	'wcipc_offers_migrated_v6',
	'wcipc_settings',
	'wcipc_checkout_form_settings',
	'wcipc_single_product_settings',
	'wcipc_catalog_settings',
	'wcipc_protection_settings',
	'wcipc_protection_log',
	'wcipc_incomplete_orders_settings',
	'wcipc_inc_table_migrated_v717',
	'wcipc_inc_schema_ver',
	'wcipc_global_pixel_settings',
	'wcipc_custom_scripts_settings',
	'wcipc_license_data',
	'wcipc_db_version',
);

foreach ( $options as $opt ) {
	delete_option( $opt );
}

$slider_ids = get_posts(
	array(
		'post_type'      => 'swiftslide_slider',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
if ( ! empty( $slider_ids ) && is_array( $slider_ids ) ) {
	foreach ( $slider_ids as $slider_id ) {
		wp_delete_post( (int) $slider_id, true );
	}
}

global $wpdb;
if ( isset( $wpdb ) ) {
	$inc_table = $wpdb->prefix . 'wcipc_incomplete_orders';
	$wpdb->query( "DROP TABLE IF EXISTS `{$inc_table}`" );
	if ( apply_filters( 'wcipc_drop_shared_incomplete_orders_table', false ) ) {
		$shared_inc_table = $wpdb->prefix . 'incomplete_orders';
		$wpdb->query( "DROP TABLE IF EXISTS `{$shared_inc_table}`" );
	}
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_wcipc_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_wcipc_' ) . '%'
		)
	);

	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s, %s, %s, %s)",
			'_wcipc_linked_offer_id',
			'_wcipc_has_checkout',
			'_wcipc_is_funnel_page',
			'_wcipc_sp_scripts_enabled',
			'_wcipc_sp_scripts_exclude_admins',
			'_wcipc_sp_before_checkout_code',
			'_wcipc_sp_after_checkout_code'
		)
	);
}

if ( function_exists( 'wp_unschedule_hook' ) ) {
	wp_unschedule_hook( 'wcipc_async_pixel_purchase' );
}

if ( function_exists( 'wc_get_orders' ) ) {
	$order_ids = wc_get_orders(
		array(
			'limit'      => 250,
			'return'     => 'ids',
			'meta_query' => array(
				'relation' => 'OR',
				array( 'key' => '_wcipc_offer_id', 'compare' => 'EXISTS' ),
				array( 'key' => '_wcipc_sp_order', 'compare' => 'EXISTS' ),
			),
		)
	);

	if ( is_array( $order_ids ) ) {
		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( $oid );
			if ( $order instanceof WC_Order ) {
				$order->delete_meta_data( '_wcipc_offer_id' );
				$order->delete_meta_data( '_wcipc_sp_order' );
				$order->save_meta_data();
			}
		}
	}
}

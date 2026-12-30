<?php
/**
 * Custom Mobile-Responsive Thank You Template for FunnelCrafts.
 *
 * @var WC_Order|false $order
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! ( $order instanceof WC_Order ) ) {
	return;
}

$offer = WCIPC_Thankyou::get_offer_for_order( $order );
if ( ! $offer ) {
	$offer = WCIPC_Offers::get_default_offer() ?: WCIPC_Offers::get_empty_offer();
}

echo WCIPC_Thankyou::render_card_html( $order, $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

WCIPC_Thankyou::fire_thankyou_hooks_once( $order );

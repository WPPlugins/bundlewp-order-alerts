<?php
/**
 * BundleWP Order Alerts uninstall: remove the plugin's options, its scheduled
 * daily summary and cart follow-up events, its carts table and its
 * stock-alert transients.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ordernotify_settings' );
delete_option( 'ordernotify_license' );
delete_option( 'ordernotify_license_notices' );
delete_option( 'ordernotify_license_dismissed' );
delete_transient( 'ordernotify_needs_woocommerce' );

// Clear the daily license re-verification cron event.
$ordernotify_license_timestamp = wp_next_scheduled( 'ordernotify_license_check' );
if ( $ordernotify_license_timestamp ) {
	wp_unschedule_event( $ordernotify_license_timestamp, 'ordernotify_license_check' );
}
wp_clear_scheduled_hook( 'ordernotify_license_check' );

// Clear the daily sales summary cron event.
$ordernotify_timestamp = wp_next_scheduled( 'ordernotify_daily_summary' );
if ( $ordernotify_timestamp ) {
	wp_unschedule_event( $ordernotify_timestamp, 'ordernotify_daily_summary' );
}
wp_clear_scheduled_hook( 'ordernotify_daily_summary' );

// Clear the abandoned-cart follow-up cron event.
$ordernotify_cart_timestamp = wp_next_scheduled( 'ordernotify_cart_followups' );
if ( $ordernotify_cart_timestamp ) {
	wp_unschedule_event( $ordernotify_cart_timestamp, 'ordernotify_cart_followups' );
}
wp_clear_scheduled_hook( 'ordernotify_cart_followups' );

// Remove the 12-hour stock-alert guard transients
// (stored as _transient_ordernotify_stock_<type>_<product_id> options).
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of this plugin's own transients; no other way to delete them by prefix.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_ordernotify_stock_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_ordernotify_stock_' ) . '%'
	)
);

// Drop the abandoned-cart follow-ups table.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup of this plugin's own table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}orderping_carts" );

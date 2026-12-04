<?php
/**
 * Plugin Name:       BundleWP Order Alerts for WooCommerce
 * Description:       Get instant WooCommerce order alerts by email, Telegram and WhatsApp — for the admin and for customers — plus abandoned cart follow-ups and free built-in SMTP settings so WordPress email sends through your own mail account.
 * Version:           1.5.1
 * Author:            BundleWP
 * Author URI:        https://bundlewp.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bundlewp-order-alerts
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 *
 * BundleWP Order Alerts is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * BundleWP Order Alerts is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ORDERNOTIFY_VERSION', '1.5.1' );
define( 'ORDERNOTIFY_PLUGIN_FILE', __FILE__ );
define( 'ORDERNOTIFY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Whether WooCommerce is active.
 *
 * @return bool
 */
function ordernotify_woocommerce_active() {
	return class_exists( 'WooCommerce' );
}

/**
 * Show an admin notice when WooCommerce is not active.
 * The plugin never fatals in that case; it simply stays idle.
 */
function ordernotify_woocommerce_missing_notice() {
	if ( ordernotify_woocommerce_active() ) {
		return;
	}
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( 'BundleWP Order Alerts needs WooCommerce to be installed and active. Please activate WooCommerce to receive order alerts.', 'bundlewp-order-alerts' )
	);
}
add_action( 'admin_notices', 'ordernotify_woocommerce_missing_notice' );

/**
 * Compute the next run timestamp for the daily sales summary, based on
 * the configured send time (HH:MM in the site timezone, default 21:00).
 * Reads the raw option so it also works during activation, before the
 * settings class is loaded.
 *
 * @param array|null $settings Optional settings array to read the time from.
 * @return int Unix timestamp.
 */
function ordernotify_next_summary_timestamp( $settings = null ) {
	if ( null === $settings ) {
		$settings = get_option( 'ordernotify_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
	}
	$time = isset( $settings['summary_time'] ) ? (string) $settings['summary_time'] : '21:00';
	if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $matches ) ) {
		$matches = array( null, '21', '00' );
	}
	try {
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$next = $now->setTime( (int) $matches[1], (int) $matches[2], 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	} catch ( Exception $e ) {
		// Fall back to "this time tomorrow" if anything goes wrong.
		return time() + DAY_IN_SECONDS;
	}
}

/**
 * Activation hook: flag the missing-WooCommerce state so the notice above
 * is shown after activation, schedule the daily sales summary event and
 * the hourly abandoned-cart follow-up event, and create the carts table.
 * Nothing here fatals when WooCommerce is off.
 */
function ordernotify_activate() {
	if ( ! ordernotify_woocommerce_active() ) {
		set_transient( 'ordernotify_needs_woocommerce', 1, MINUTE_IN_SECONDS * 5 );
	}
	if ( ! wp_next_scheduled( 'ordernotify_daily_summary' ) ) {
		wp_schedule_event( ordernotify_next_summary_timestamp(), 'daily', 'ordernotify_daily_summary' );
	}
	if ( ! wp_next_scheduled( 'ordernotify_cart_followups' ) ) {
		wp_schedule_event( time(), 'hourly', 'ordernotify_cart_followups' );
	}
	if ( ! wp_next_scheduled( 'ordernotify_license_check' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ordernotify_license_check' );
	}
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-cart.php';
	OrderPing_Cart_Followups::create_table();
}
register_activation_hook( __FILE__, 'ordernotify_activate' );

/**
 * Deactivation hook: clear the daily sales summary event and the
 * abandoned-cart follow-up event.
 */
function ordernotify_deactivate() {
	$timestamp = wp_next_scheduled( 'ordernotify_daily_summary' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'ordernotify_daily_summary' );
	}
	wp_clear_scheduled_hook( 'ordernotify_daily_summary' );

	$cart_timestamp = wp_next_scheduled( 'ordernotify_cart_followups' );
	if ( $cart_timestamp ) {
		wp_unschedule_event( $cart_timestamp, 'ordernotify_cart_followups' );
	}
	wp_clear_scheduled_hook( 'ordernotify_cart_followups' );

	$license_timestamp = wp_next_scheduled( 'ordernotify_license_check' );
	if ( $license_timestamp ) {
		wp_unschedule_event( $license_timestamp, 'ordernotify_license_check' );
	}
	wp_clear_scheduled_hook( 'ordernotify_license_check' );
}
register_deactivation_hook( __FILE__, 'ordernotify_deactivate' );

/**
 * Boot the plugin once all plugins are loaded.
 */
function ordernotify_init() {
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-license.php';
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-growth.php';
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-settings.php';
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-smtp.php';
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-notifier.php';
	require_once ORDERNOTIFY_PLUGIN_DIR . 'includes/class-ordernotify-cart.php';

	// License state, daily re-verification cron and license notices.
	OrderNotify_License::init();

	// Tracked offer links, dismissible bundle notice, opt-in subscribe box.
	OrderNotify_Growth::init();

	// Settings page + Settings API + test-message AJAX handlers.
	OrderPing_Settings::instance();

	// SMTP applies to all WordPress mail, with or without WooCommerce.
	OrderPing_SMTP::instance();

	// Order event notifications and cart follow-ups need WooCommerce.
	if ( ordernotify_woocommerce_active() ) {
		OrderPing_Notifier::instance();
		OrderPing_Cart_Followups::instance();
	}
}
add_action( 'plugins_loaded', 'ordernotify_init', 20 );

/**
 * Get the plugin settings merged with defaults.
 *
 * @return array
 */
function ordernotify_get_settings() {
	$defaults = OrderPing_Settings::defaults();
	$saved    = get_option( 'ordernotify_settings', array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return array_merge( $defaults, $saved );
}

/**
 * Log a failure, but only when WP_DEBUG is on.
 *
 * @param string $message Message to log.
 */
function ordernotify_log( $message ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only failure logging, as intended.
		error_log( '[BundleWP Order Alerts] ' . $message );
	}
}

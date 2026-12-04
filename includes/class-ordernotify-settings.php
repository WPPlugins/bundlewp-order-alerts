<?php
/**
 * BundleWP Order Alerts settings: admin menu and tabbed settings
 * page, Settings API registration, sanitization, the Pending Carts
 * list, and the "send test" AJAX handlers.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings handler class.
 */
class OrderPing_Settings {

	/**
	 * Single instance.
	 *
	 * @var OrderPing_Settings|null
	 */
	private static $instance = null;

	/**
	 * Option name (all plugin options use the ordernotify_ prefix).
	 */
	const OPTION_NAME = 'ordernotify_settings';

	/**
	 * Get the singleton instance.
	 *
	 * @return OrderPing_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: wire up admin hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp_ajax_ordernotify_test_email', array( $this, 'ajax_test_email' ) );
		add_action( 'wp_ajax_ordernotify_test_telegram', array( $this, 'ajax_test_telegram' ) );
		add_action( 'wp_ajax_ordernotify_test_whatsapp', array( $this, 'ajax_test_whatsapp' ) );
		add_action( 'wp_ajax_ordernotify_license_activate', array( $this, 'ajax_license_activate' ) );
		add_action( 'wp_ajax_ordernotify_license_deactivate', array( $this, 'ajax_license_deactivate' ) );
	}

	/**
	 * The default message template (used by every channel).
	 *
	 * @return string
	 */
	public static function default_template() {
		return implode(
			"\n",
			array(
				'New order alert — {site_name}',
				'Order #{order_id} is now {status}',
				'Total: {currency} {total}',
				'Customer: {customer_name} ({customer_email})',
				'Items:',
				'{items}',
				'Date: {order_date}',
				'Pay link: {pay_link}',
			)
		);
	}

	/**
	 * The default customer message template.
	 *
	 * @return string
	 */
	public static function default_customer_template() {
		return implode(
			"\n",
			array(
				'Hi {customer_name}, this is {site_name}.',
				'Your order #{order_id} is now {status}.',
				'Total: {currency} {total}',
				'Items:',
				'{items}',
				'Pay securely here: {pay_link}',
				'Thank you for shopping with us!',
			)
		);
	}

	/**
	 * The default abandoned-cart reminder template.
	 *
	 * @return string
	 */
	public static function default_cart_reminder_template() {
		return 'Hi {customer_name}, you left something in your cart at {site_name}: {items} — Total: {cart_total}. Complete your order here: {checkout_link}';
	}

	/**
	 * The default cart price-drop template.
	 *
	 * @return string
	 */
	public static function default_cart_price_template() {
		return 'Good news, {customer_name}! The price of {product_name} in your cart at {site_name} dropped from {old_price} to {new_price}. Grab it before it goes back up: {checkout_link}';
	}

	/**
	 * The default cart low-stock template.
	 *
	 * @return string
	 */
	public static function default_cart_stock_template() {
		return 'Hurry, {customer_name}! {product_name} in your cart at {site_name} is almost out of stock — only {stock_left} left. Buy it before someone else does: {checkout_link}';
	}

	/**
	 * All default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Email channel.
			'email_enabled'         => 1,
			'email_extra_recipient' => '',

			// SMTP.
			'smtp_enabled'          => 0,
			'smtp_host'             => '',
			'smtp_port'             => 587,
			'smtp_encryption'       => 'tls',
			'smtp_username'         => '',
			'smtp_password'         => '',
			'smtp_from_email'       => '',
			'smtp_from_name'        => '',

			// Telegram.
			'telegram_enabled'      => 0,
			'telegram_bot_token'    => '',
			'telegram_chat_id'      => '',

			// WhatsApp (Meta Cloud API).
			'whatsapp_enabled'           => 0,
			'whatsapp_phone_number_id'   => '',
			'whatsapp_access_token'      => '',
			'whatsapp_recipient'         => '',

			// Events (admin alerts).
			'event_new'             => 1,
			'event_pending'         => 1,
			'event_onhold'          => 1,
			'event_failed'          => 1,
			'event_cancelled'       => 1,
			'event_completed'       => 1,
			'event_refunded'        => 1,
			'event_review'          => 1,
			'event_low_stock'       => 1,
			'event_no_stock'        => 1,

			// High-value orders.
			'event_high_value'             => 0,
			'high_value_threshold'         => 0,
			'high_value_telegram_chat_id'  => '',
			'high_value_whatsapp_recipient' => '',

			// Daily sales summary.
			'summary_enabled'       => 0,
			'summary_time'          => '21:00',

			// Customer alerts.
			'customer_enabled'          => 0,
			'customer_email_enabled'    => 1,
			'customer_whatsapp_enabled' => 0,
			'customer_event_new'        => 1,
			'customer_event_pending'    => 1,
			'customer_event_onhold'     => 1,
			'customer_event_completed'  => 1,
			'customer_event_refunded'   => 1,
			'customer_event_failed'     => 1,
			'customer_event_cancelled'  => 1,
			'customer_template'         => self::default_customer_template(),
			'default_country_code'      => '',

			// Abandoned cart follow-ups.
			'cart_enabled'             => 1,
			'cart_delay_hours'         => 2,
			'cart_price_drop_enabled'  => 1,
			'cart_low_stock_enabled'   => 1,
			'cart_low_stock_threshold' => 3,
			'cart_template_reminder'   => self::default_cart_reminder_template(),
			'cart_template_price'      => self::default_cart_price_template(),
			'cart_template_stock'      => self::default_cart_stock_template(),

			// Message template.
			'template'              => self::default_template(),
		);
	}

	/**
	 * The settings page tabs: key => label, icon and the Settings API
	 * page id whose sections render inside that tab.
	 *
	 * @return array
	 */
	private function settings_tabs() {
		return array(
			'smtp'      => array(
				'label' => __( 'Email & SMTP', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-email',
				'page'  => 'ordernotify_tab_smtp',
			),
			'telegram'  => array(
				'label' => __( 'Telegram', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-format-chat',
				'page'  => 'ordernotify_tab_telegram',
			),
			'whatsapp'  => array(
				'label' => __( 'WhatsApp', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-phone',
				'page'  => 'ordernotify_tab_whatsapp',
			),
			'license'   => array(
				'label' => __( 'License', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-awards',
				'page'  => 'ordernotify_tab_license',
			),
			'admin'     => array(
				'label' => __( 'Admin Alerts', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-admin-users',
				'page'  => 'ordernotify_tab_admin',
			),
			'customer'  => array(
				'label' => __( 'Customer Alerts', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-groups',
				'page'  => 'ordernotify_tab_customer',
			),
			'cart'      => array(
				'label' => __( 'Cart Follow-ups', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-cart',
				'page'  => 'ordernotify_tab_cart',
			),
			'templates' => array(
				'label' => __( 'Templates', 'bundlewp-order-alerts' ),
				'icon'  => 'dashicons-edit',
				'page'  => 'ordernotify_tab_templates',
			),
		);
	}

	/**
	 * Add the top-level "Order Alerts" menu with its Settings and
	 * Pending Carts submenus. The menu slug stays 'ordernotify' so
	 * existing links (admin.php?page=ordernotify) keep working.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Order Alerts', 'bundlewp-order-alerts' ),
			__( 'Order Alerts', 'bundlewp-order-alerts' ),
			'manage_woocommerce',
			'ordernotify',
			array( $this, 'render_page' ),
			'dashicons-bell',
			56
		);
		add_submenu_page(
			'ordernotify',
			__( 'Settings', 'bundlewp-order-alerts' ),
			__( 'Settings', 'bundlewp-order-alerts' ),
			'manage_woocommerce',
			'ordernotify',
			array( $this, 'render_page' )
		);
		add_submenu_page(
			'ordernotify',
			__( 'Pending Carts', 'bundlewp-order-alerts' ),
			__( 'Pending Carts', 'bundlewp-order-alerts' ),
			'manage_woocommerce',
			'ordernotify-carts',
			array( $this, 'render_carts_page' )
		);
	}

	/**
	 * Register the setting, sections and fields with the Settings API.
	 * Sections are registered under per-tab page ids so the settings
	 * page can render one tab's sections at a time while a single
	 * form still saves every field.
	 */
	public function register_settings() {
		register_setting(
			'ordernotify_settings_group',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		// --- Email / SMTP section (tab: Email & SMTP) -------------------------
		add_settings_section(
			'ordernotify_section_smtp',
			__( 'Email & SMTP', 'bundlewp-order-alerts' ),
			array( $this, 'section_smtp_intro' ),
			'ordernotify_tab_smtp'
		);
		add_settings_field( 'email_enabled', __( 'Email notifications', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'email_enabled', 'label' => __( 'Send order alerts by email to the store admin', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'email_extra_recipient', __( 'Extra recipient email', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'email_extra_recipient', 'type' => 'email', 'placeholder' => 'manager@example.com', 'description' => __( 'Optional. Alerts always go to the WordPress admin email; add one more recipient here.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'smtp_enabled', __( 'Use SMTP for all WordPress email', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_enabled', 'label' => __( 'Send all WordPress email through my own SMTP account (free)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'smtp_host', __( 'SMTP host', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_host', 'placeholder' => 'smtp.gmail.com' ) );
		add_settings_field( 'smtp_port', __( 'SMTP port', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_port', 'type' => 'number', 'placeholder' => '587' ) );
		add_settings_field( 'smtp_encryption', __( 'Encryption', 'bundlewp-order-alerts' ), array( $this, 'field_encryption' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_encryption' ) );
		add_settings_field( 'smtp_username', __( 'SMTP username', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_username', 'autocomplete' => 'off' ) );
		add_settings_field( 'smtp_password', __( 'SMTP password', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_password', 'type' => 'password', 'autocomplete' => 'new-password' ) );
		add_settings_field( 'smtp_from_email', __( 'From email', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_from_email', 'type' => 'email', 'placeholder' => 'store@example.com' ) );
		add_settings_field( 'smtp_from_name', __( 'From name', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'key' => 'smtp_from_name', 'placeholder' => 'My Store' ) );
		add_settings_field( 'ordernotify_test_email', __( 'Test email', 'bundlewp-order-alerts' ), array( $this, 'field_test_button' ), 'ordernotify_tab_smtp', 'ordernotify_section_smtp', array( 'action' => 'email', 'label' => __( 'Send test email', 'bundlewp-order-alerts' ) ) );

		// --- Telegram section (tab: Telegram) ---------------------------------
		// With an active license this tab holds the credential form.
		// Without one it shows a locked panel with the license key
		// field instead — Telegram is built into this plugin and is
		// unlocked by the key, no separate download.
		if ( OrderNotify_License::is_active() ) {
			add_settings_section(
				'ordernotify_section_telegram',
				__( 'Telegram', 'bundlewp-order-alerts' ),
				array( $this, 'section_telegram_intro' ),
				'ordernotify_tab_telegram'
			);
			add_settings_field( 'telegram_enabled', __( 'Telegram notifications', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_telegram', 'ordernotify_section_telegram', array( 'key' => 'telegram_enabled', 'label' => __( 'Send order alerts to Telegram', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'telegram_bot_token', __( 'Bot Token', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_telegram', 'ordernotify_section_telegram', array( 'key' => 'telegram_bot_token', 'autocomplete' => 'off', 'description' => __( 'Create a free bot with @BotFather in Telegram and paste its token here.', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'telegram_chat_id', __( 'Chat ID', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_telegram', 'ordernotify_section_telegram', array( 'key' => 'telegram_chat_id', 'autocomplete' => 'off', 'description' => __( 'Your personal chat ID or a group chat ID. Message your bot once, then read the ID from the Telegram getUpdates API page.', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'ordernotify_test_telegram', __( 'Test Telegram', 'bundlewp-order-alerts' ), array( $this, 'field_test_button' ), 'ordernotify_tab_telegram', 'ordernotify_section_telegram', array( 'action' => 'telegram', 'label' => __( 'Send test message', 'bundlewp-order-alerts' ) ) );
		} else {
			add_settings_section(
				'ordernotify_section_telegram',
				__( 'Telegram — license required', 'bundlewp-order-alerts' ),
				array( $this, 'section_locked_telegram' ),
				'ordernotify_tab_telegram'
			);
		}

		// --- WhatsApp section (tab: WhatsApp) -----------------------------------
		// Same treatment as Telegram: credential form with a license,
		// locked panel without one.
		if ( OrderNotify_License::is_active() ) {
			add_settings_section(
				'ordernotify_section_whatsapp',
				__( 'WhatsApp (Meta Cloud API)', 'bundlewp-order-alerts' ),
				array( $this, 'section_whatsapp_intro' ),
				'ordernotify_tab_whatsapp'
			);
			add_settings_field( 'whatsapp_enabled', __( 'WhatsApp notifications', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_whatsapp', 'ordernotify_section_whatsapp', array( 'key' => 'whatsapp_enabled', 'label' => __( 'Send order alerts to WhatsApp', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'whatsapp_phone_number_id', __( 'Phone Number ID', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_whatsapp', 'ordernotify_section_whatsapp', array( 'key' => 'whatsapp_phone_number_id', 'autocomplete' => 'off', 'description' => __( 'From your Meta WhatsApp app: WhatsApp → API Setup → Phone Number ID.', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'whatsapp_access_token', __( 'Access Token', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_whatsapp', 'ordernotify_section_whatsapp', array( 'key' => 'whatsapp_access_token', 'type' => 'password', 'autocomplete' => 'off' ) );
			add_settings_field( 'whatsapp_recipient', __( 'Recipient phone number', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_whatsapp', 'ordernotify_section_whatsapp', array( 'key' => 'whatsapp_recipient', 'placeholder' => '919999999999', 'description' => __( 'The store owner number that receives alerts, with country code, digits only (no + or spaces).', 'bundlewp-order-alerts' ) ) );
			add_settings_field( 'ordernotify_test_whatsapp', __( 'Test WhatsApp', 'bundlewp-order-alerts' ), array( $this, 'field_test_button' ), 'ordernotify_tab_whatsapp', 'ordernotify_section_whatsapp', array( 'action' => 'whatsapp', 'label' => __( 'Send test message', 'bundlewp-order-alerts' ) ) );
		} else {
			add_settings_section(
				'ordernotify_section_whatsapp',
				__( 'WhatsApp — license required', 'bundlewp-order-alerts' ),
				array( $this, 'section_locked_whatsapp' ),
				'ordernotify_tab_whatsapp'
			);
		}

		// --- License section (tab: License) --------------------------------------
		// Rendered entirely by the section callback: it is a status +
		// activate/deactivate panel driven by AJAX, not a Settings API
		// form, so the license key never passes through sanitize().
		add_settings_section(
			'ordernotify_section_license',
			__( 'License', 'bundlewp-order-alerts' ),
			array( $this, 'section_license_panel' ),
			'ordernotify_tab_license'
		);

		// --- Events section (tab: Admin Alerts) ---------------------------------
		add_settings_section(
			'ordernotify_section_events',
			__( 'Order events to notify', 'bundlewp-order-alerts' ),
			array( $this, 'section_events_intro' ),
			'ordernotify_tab_admin'
		);
		add_settings_field( 'event_new', __( 'New order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_new', 'label' => __( 'New order created (processing)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_pending', __( 'Pending payment order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_pending', 'label' => __( 'Order created in pending payment status — the message always includes the customer pay link', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_onhold', __( 'On-hold order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_onhold', 'label' => __( 'Order moved to on-hold (for example bank transfer or cheque payments)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_failed', __( 'Failed order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_failed', 'label' => __( 'Order failed — the message always includes the customer pay link so you can follow up', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_cancelled', __( 'Cancelled order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_cancelled', 'label' => __( 'Order cancelled', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_completed', __( 'Completed order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_completed', 'label' => __( 'Order completed', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_refunded', __( 'Refunds', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_refunded', 'label' => __( 'Order refunded (full or partial) — includes the refund amount and reason', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_review', __( 'New product review', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_review', 'label' => __( 'A customer review on a product is approved', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_low_stock', __( 'Low stock', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_low_stock', 'label' => __( 'A product reaches its low-stock threshold (at most one alert per product every 12 hours)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_no_stock', __( 'Out of stock', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_no_stock', 'label' => __( 'A product goes out of stock (at most one alert per product every 12 hours)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'event_high_value', __( 'High-value order', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'event_high_value', 'label' => __( 'Send a special alert when an order total reaches the threshold below', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'high_value_threshold', __( 'High-value threshold', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'high_value_threshold', 'type' => 'number', 'placeholder' => '500', 'description' => __( 'Order total (in your store currency) at or above which the high-value alert fires. Leave at 0 to disable.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'high_value_telegram_chat_id', __( 'High-value Telegram Chat ID (extra)', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'high_value_telegram_chat_id', 'autocomplete' => 'off', 'description' => __( 'Optional. A second Telegram chat that also receives ONLY high-value alerts.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'high_value_whatsapp_recipient', __( 'High-value WhatsApp number (extra)', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_admin', 'ordernotify_section_events', array( 'key' => 'high_value_whatsapp_recipient', 'placeholder' => '919999999999', 'description' => __( 'Optional. A second WhatsApp number that also receives ONLY high-value alerts, with country code, digits only.', 'bundlewp-order-alerts' ) ) );

		// --- Daily sales summary section (tab: Admin Alerts) ---------------------
		add_settings_section(
			'ordernotify_section_summary',
			__( 'Daily sales summary', 'bundlewp-order-alerts' ),
			array( $this, 'section_summary_intro' ),
			'ordernotify_tab_admin'
		);
		add_settings_field( 'summary_enabled', __( 'Daily summary', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_admin', 'ordernotify_section_summary', array( 'key' => 'summary_enabled', 'label' => __( 'Send one sales summary message every day', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'summary_time', __( 'Send time', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_admin', 'ordernotify_section_summary', array( 'key' => 'summary_time', 'placeholder' => '21:00', 'description' => __( 'Time of day in 24-hour HH:MM format, in your site timezone (Settings → General). Default 21:00.', 'bundlewp-order-alerts' ) ) );

		// --- Customer alerts section (tab: Customer Alerts) ----------------------
		add_settings_section(
			'ordernotify_section_customer',
			__( 'Customer alerts', 'bundlewp-order-alerts' ),
			array( $this, 'section_customer_intro' ),
			'ordernotify_tab_customer'
		);
		add_settings_field( 'customer_enabled', __( 'Customer alerts', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_enabled', 'label' => __( 'Also send alerts to the customer who placed the order', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_email_enabled', __( 'Customer email', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_email_enabled', 'label' => __( 'Send customer alerts by email to the order billing email (uses your SMTP settings when enabled)', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_whatsapp_enabled', __( 'Customer WhatsApp', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_whatsapp_enabled', 'label' => __( 'Send customer alerts by WhatsApp to the order billing phone', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'default_country_code', __( 'Default country code', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'default_country_code', 'placeholder' => '91', 'description' => __( 'Used for customer WhatsApp numbers that were entered without a country code, for example 91 for India. Digits only.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_new', __( 'Order confirmed', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_new', 'label' => __( 'Tell the customer when their order is confirmed', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_pending', __( 'Pending payment', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_pending', 'label' => __( 'Tell the customer when their order is waiting for payment — the message always includes their pay link so they can complete it', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_onhold', __( 'Order on hold', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_onhold', 'label' => __( 'Tell the customer when their order is placed on hold', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_completed', __( 'Order completed', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_completed', 'label' => __( 'Tell the customer when their order is completed', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_refunded', __( 'Refund processed', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_refunded', 'label' => __( 'Tell the customer when a refund is processed', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_failed', __( 'Failed payment', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_failed', 'label' => __( 'Tell the customer when their payment fails — the message always includes their pay link so they can try again', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_event_cancelled', __( 'Order cancelled', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_event_cancelled', 'label' => __( 'Tell the customer when their order is cancelled', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'customer_template', __( 'Customer template', 'bundlewp-order-alerts' ), array( $this, 'field_customer_template' ), 'ordernotify_tab_customer', 'ordernotify_section_customer', array( 'key' => 'customer_template' ) );

		// --- Cart follow-ups section (tab: Cart Follow-ups) -----------------------
		add_settings_section(
			'ordernotify_section_cart',
			__( 'Abandoned cart follow-ups', 'bundlewp-order-alerts' ),
			array( $this, 'section_cart_intro' ),
			'ordernotify_tab_cart'
		);
		add_settings_field( 'cart_enabled', __( 'Cart follow-ups', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_enabled', 'label' => __( 'Message customers who filled a cart but did not check out', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_delay_hours', __( 'Wait before following up', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_delay_hours', 'type' => 'number', 'placeholder' => '2', 'description' => __( 'Hours a cart must sit unchanged before follow-ups start. Minimum 1, default 2.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_price_drop_enabled', __( 'Price-drop alerts', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_price_drop_enabled', 'label' => __( 'Tell the customer when the price of an item in their cart drops', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_low_stock_enabled', __( 'Low-stock alerts', 'bundlewp-order-alerts' ), array( $this, 'field_checkbox' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_low_stock_enabled', 'label' => __( 'Tell the customer when an item in their cart is almost out of stock', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_low_stock_threshold', __( 'Low-stock threshold', 'bundlewp-order-alerts' ), array( $this, 'field_text' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_low_stock_threshold', 'type' => 'number', 'placeholder' => '3', 'description' => __( 'Send the low-stock alert when a cart item has this many or fewer left in stock. Default 3.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_template_reminder', __( 'Reminder message', 'bundlewp-order-alerts' ), array( $this, 'field_textarea' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_template_reminder', 'description' => __( 'Placeholders: {site_name} {customer_name} {items} {cart_total} {checkout_link}.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_template_price', __( 'Price-drop message', 'bundlewp-order-alerts' ), array( $this, 'field_textarea' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_template_price', 'description' => __( 'Placeholders: {site_name} {customer_name} {items} {cart_total} {checkout_link} {product_name} {old_price} {new_price}.', 'bundlewp-order-alerts' ) ) );
		add_settings_field( 'cart_template_stock', __( 'Low-stock message', 'bundlewp-order-alerts' ), array( $this, 'field_textarea' ), 'ordernotify_tab_cart', 'ordernotify_section_cart', array( 'key' => 'cart_template_stock', 'description' => __( 'Placeholders: {site_name} {customer_name} {items} {cart_total} {checkout_link} {product_name} {stock_left}.', 'bundlewp-order-alerts' ) ) );

		// --- Template section (tab: Templates) -----------------------------------
		add_settings_section(
			'ordernotify_section_template',
			__( 'Message template', 'bundlewp-order-alerts' ),
			array( $this, 'section_template_intro' ),
			'ordernotify_tab_templates'
		);
		add_settings_field( 'template', __( 'Template', 'bundlewp-order-alerts' ), array( $this, 'field_template' ), 'ordernotify_tab_templates', 'ordernotify_section_template', array( 'key' => 'template' ) );
	}

	/**
	 * Sanitize all settings on save.
	 *
	 * @param mixed $input Raw input from the settings form.
	 * @return array Sanitized settings.
	 */
	public function sanitize( $input ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return ordernotify_get_settings();
		}
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$clean = self::defaults();

		// Checkboxes.
		foreach ( array( 'email_enabled', 'smtp_enabled', 'telegram_enabled', 'whatsapp_enabled', 'event_new', 'event_pending', 'event_onhold', 'event_failed', 'event_cancelled', 'event_completed', 'event_refunded', 'event_review', 'event_low_stock', 'event_no_stock', 'event_high_value', 'summary_enabled', 'customer_enabled', 'customer_email_enabled', 'customer_whatsapp_enabled', 'customer_event_new', 'customer_event_pending', 'customer_event_onhold', 'customer_event_completed', 'customer_event_refunded', 'customer_event_failed', 'customer_event_cancelled', 'cart_enabled', 'cart_price_drop_enabled', 'cart_low_stock_enabled' ) as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] ) ? 1 : 0;
		}

		// Plain text fields.
		foreach ( array( 'smtp_host', 'smtp_username', 'telegram_bot_token', 'telegram_chat_id', 'whatsapp_phone_number_id', 'high_value_telegram_chat_id' ) as $key ) {
			$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( wp_unslash( $input[ $key ] ) ) : '';
		}

		// High-value threshold: a non-negative amount in the store currency.
		$threshold                    = isset( $input['high_value_threshold'] ) ? (float) sanitize_text_field( wp_unslash( $input['high_value_threshold'] ) ) : 0;
		$clean['high_value_threshold'] = $threshold > 0 ? $threshold : 0;

		// Extra high-value WhatsApp recipient and the default country code: digits only.
		$clean['high_value_whatsapp_recipient'] = isset( $input['high_value_whatsapp_recipient'] ) ? preg_replace( '/\D+/', '', (string) wp_unslash( $input['high_value_whatsapp_recipient'] ) ) : '';
		$clean['default_country_code']          = isset( $input['default_country_code'] ) ? preg_replace( '/\D+/', '', (string) wp_unslash( $input['default_country_code'] ) ) : '';

		// Daily summary send time: strict HH:MM (24-hour), default 21:00.
		$summary_time           = isset( $input['summary_time'] ) ? sanitize_text_field( wp_unslash( $input['summary_time'] ) ) : '21:00';
		$clean['summary_time']  = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $summary_time ) ? $summary_time : '21:00';

		// Cart follow-up delay: whole hours, minimum 1, default 2.
		$cart_delay                    = isset( $input['cart_delay_hours'] ) ? absint( $input['cart_delay_hours'] ) : 2;
		$clean['cart_delay_hours']     = max( 1, $cart_delay );

		// Cart low-stock threshold: a whole number, default 3.
		$clean['cart_low_stock_threshold'] = isset( $input['cart_low_stock_threshold'] ) ? absint( $input['cart_low_stock_threshold'] ) : 3;

		// Passwords / tokens: strip tags and surrounding whitespace, keep the rest intact.
		foreach ( array( 'smtp_password', 'whatsapp_access_token' ) as $key ) {
			$clean[ $key ] = isset( $input[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $input[ $key ] ) ) ) : '';
		}

		// Emails.
		$clean['email_extra_recipient'] = isset( $input['email_extra_recipient'] ) ? sanitize_email( wp_unslash( $input['email_extra_recipient'] ) ) : '';
		$clean['smtp_from_email']       = isset( $input['smtp_from_email'] ) ? sanitize_email( wp_unslash( $input['smtp_from_email'] ) ) : '';
		$clean['smtp_from_name']        = isset( $input['smtp_from_name'] ) ? sanitize_text_field( wp_unslash( $input['smtp_from_name'] ) ) : '';

		// Port.
		$port                = isset( $input['smtp_port'] ) ? absint( $input['smtp_port'] ) : 587;
		$clean['smtp_port']  = ( $port > 0 && $port <= 65535 ) ? $port : 587;

		// Encryption whitelist.
		$encryption               = isset( $input['smtp_encryption'] ) ? sanitize_text_field( wp_unslash( $input['smtp_encryption'] ) ) : 'tls';
		$clean['smtp_encryption'] = in_array( $encryption, array( 'none', 'ssl', 'tls' ), true ) ? $encryption : 'tls';

		// WhatsApp recipient: digits only (country code + number, as the Meta API expects).
		$clean['whatsapp_recipient'] = isset( $input['whatsapp_recipient'] ) ? preg_replace( '/\D+/', '', (string) wp_unslash( $input['whatsapp_recipient'] ) ) : '';

		// Template: allow line breaks, strip tags.
		$clean['template'] = isset( $input['template'] ) ? sanitize_textarea_field( wp_unslash( $input['template'] ) ) : self::default_template();
		if ( '' === trim( (string) $clean['template'] ) ) {
			$clean['template'] = self::default_template();
		}

		// Customer template: same handling, customer default.
		$clean['customer_template'] = isset( $input['customer_template'] ) ? sanitize_textarea_field( wp_unslash( $input['customer_template'] ) ) : self::default_customer_template();
		if ( '' === trim( (string) $clean['customer_template'] ) ) {
			$clean['customer_template'] = self::default_customer_template();
		}

		// Cart follow-up templates: same handling, per-type defaults.
		$clean['cart_template_reminder'] = isset( $input['cart_template_reminder'] ) ? sanitize_textarea_field( wp_unslash( $input['cart_template_reminder'] ) ) : self::default_cart_reminder_template();
		if ( '' === trim( (string) $clean['cart_template_reminder'] ) ) {
			$clean['cart_template_reminder'] = self::default_cart_reminder_template();
		}
		$clean['cart_template_price'] = isset( $input['cart_template_price'] ) ? sanitize_textarea_field( wp_unslash( $input['cart_template_price'] ) ) : self::default_cart_price_template();
		if ( '' === trim( (string) $clean['cart_template_price'] ) ) {
			$clean['cart_template_price'] = self::default_cart_price_template();
		}
		$clean['cart_template_stock'] = isset( $input['cart_template_stock'] ) ? sanitize_textarea_field( wp_unslash( $input['cart_template_stock'] ) ) : self::default_cart_stock_template();
		if ( '' === trim( (string) $clean['cart_template_stock'] ) ) {
			$clean['cart_template_stock'] = self::default_cart_stock_template();
		}

		// While no license is active, the Telegram and WhatsApp tabs
		// show a locked panel instead of their credential fields, so
		// those keys never reach this form. Carry the previously saved
		// values over instead of resetting them — activating a license
		// later must find the setup exactly as it was left.
		if ( class_exists( 'OrderNotify_License' ) && ! OrderNotify_License::is_active() ) {
			$existing = get_option( self::OPTION_NAME, array() );
			if ( is_array( $existing ) ) {
				foreach ( array( 'telegram_enabled', 'telegram_bot_token', 'telegram_chat_id', 'whatsapp_enabled', 'whatsapp_phone_number_id', 'whatsapp_access_token', 'whatsapp_recipient' ) as $locked_key ) {
					if ( array_key_exists( $locked_key, $existing ) ) {
						$clean[ $locked_key ] = $existing[ $locked_key ];
					}
				}
			}
		}

		return $clean;
	}

	// ---------------------------------------------------------------------
	// Section intros
	// ---------------------------------------------------------------------

	/**
	 * SMTP section intro.
	 */
	public function section_smtp_intro() {
		echo '<p>' . esc_html__( 'Order alerts are emailed to the store admin. Turn on SMTP to send all WordPress email through your own mail account (Gmail, your hosting mail, etc.) instead of the server default — free and much more reliable.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Telegram section intro.
	 */
	public function section_telegram_intro() {
		echo '<p>' . esc_html__( 'The Telegram Bot API is free. Create a bot with @BotFather, paste its token, and get order alerts in Telegram instantly.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * WhatsApp section intro.
	 */
	public function section_whatsapp_intro() {
		echo '<p>' . esc_html__( 'Uses your own free Meta WhatsApp Cloud API app — no middleman service and no per-message markup from this plugin. Note: outside the 24-hour customer service window, WhatsApp may require an approved template message; free-form text works inside the window and for test sends to your own number.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Events section intro.
	 */
	public function section_events_intro() {
		echo '<p>' . esc_html__( 'Choose which order events send an alert. Each enabled channel above receives the selected events.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Daily summary section intro.
	 */
	public function section_summary_intro() {
		echo '<p>' . esc_html__( 'One message per day with the day\'s order count, total sales and refunds, sent to every enabled admin channel above (email, Telegram, WhatsApp). Uses WP-Cron; times follow your site timezone.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Customer alerts section intro.
	 */
	public function section_customer_intro() {
		echo '<p>' . esc_html__( 'Admin alerts go to you; customer alerts go to the person who placed the order — by email to their billing email and/or by WhatsApp to their billing phone. Telegram is admin-only and is not used for customer alerts. Failed-payment and pending-payment alerts always include the customer\'s pay link.', 'bundlewp-order-alerts' ) . '</p>';
		echo '<p>' . esc_html__( 'WhatsApp note: business-initiated WhatsApp messages sent outside 24 hours of the customer\'s last message need an approved template message in Meta. Plain text works inside the 24-hour window and for testing.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Cart follow-ups section intro.
	 */
	public function section_cart_intro() {
		echo '<p>' . esc_html__( 'When a customer fills a cart but does not check out, these messages follow up on the customer channels chosen under Customer Alerts (email and/or WhatsApp). Telegram is admin-only and is never sent to customers. Each cart receives at most one reminder, one price-drop alert and one low-stock alert, and follow-ups stop the moment the customer orders. Tracked carts are listed under Order Alerts → Pending Carts.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Template section intro.
	 */
	public function section_template_intro() {
		echo '<p>' . esc_html__( 'One template is used by email, Telegram and WhatsApp. Placeholders: {site_name} {order_id} {status} {total} {currency} {customer_name} {customer_email} {items} {pay_link} {order_date}. Refund alerts add the refund amount and reason at the end.', 'bundlewp-order-alerts' ) . '</p>';
	}

	// ---------------------------------------------------------------------
	// License panels
	// ---------------------------------------------------------------------

	/**
	 * The license key input + Activate button, shared by the License
	 * tab and the locked Telegram / WhatsApp panels. The input has no
	 * name attribute on purpose: the key is sent by AJAX only and is
	 * stored in its own option, never inside ordernotify_settings.
	 */
	private function render_license_box() {
		echo '<div class="ordernotify-license-box">';
		echo '<input type="text" class="regular-text ordernotify-license-key" placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" /> ';
		echo '<button type="button" class="button button-primary ordernotify-license-activate">' . esc_html__( 'Activate license', 'bundlewp-order-alerts' ) . '</button> ';
		echo '<span class="ordernotify-license-result" aria-live="polite"></span>';
		echo '</div>';
	}

	/**
	 * What a license unlocks (list shared by the locked panels).
	 */
	private function render_license_benefits() {
		echo '<ul style="list-style: disc; margin-left: 20px;">';
		echo '<li>' . esc_html__( 'Telegram alerts for the store admin (new, pending, failed, cancelled, completed and refunded orders, high-value orders, reviews, stock alerts and the daily sales summary)', 'bundlewp-order-alerts' ) . '</li>';
		echo '<li>' . esc_html__( 'WhatsApp alerts for the store admin, through your own Meta WhatsApp Cloud API account', 'bundlewp-order-alerts' ) . '</li>';
		echo '<li>' . esc_html__( 'WhatsApp alerts to customers for their own orders', 'bundlewp-order-alerts' ) . '</li>';
		echo '<li>' . esc_html__( 'Abandoned cart follow-ups by WhatsApp (reminder, price-drop and low-stock messages)', 'bundlewp-order-alerts' ) . '</li>';
		echo '<li>' . esc_html__( 'Extra high-value alert recipients on Telegram and WhatsApp', 'bundlewp-order-alerts' ) . '</li>';
		echo '</ul>';
	}

	/**
	 * The locked panel shown on the Telegram / WhatsApp tabs while no
	 * license is active: explanation, benefits, the license key field
	 * with Activate, and the buy button.
	 *
	 * @param string $channel 'Telegram' or 'WhatsApp'.
	 */
	private function render_locked_panel( $channel ) {
		echo '<div class="notice notice-info inline" style="margin: 10px 0; padding: 12px;">';
		echo '<p><span class="dashicons dashicons-lock" style="vertical-align: text-bottom;"></span> <strong>';
		/* translators: %s: channel name (Telegram or WhatsApp). */
		printf( esc_html__( '%s alerts are locked.', 'bundlewp-order-alerts' ), esc_html( $channel ) );
		echo '</strong></p>';
		echo '<p>' . esc_html__( 'Telegram and WhatsApp are already built into this plugin — there is nothing extra to download. They unlock instantly with a one-time license key. Email alerts stay free forever, with or without a key. A license unlocks:', 'bundlewp-order-alerts' ) . '</p>';
		$this->render_license_benefits();
		$this->render_license_box();
		echo '<p style="margin-top: 10px;"><a href="' . esc_url( OrderNotify_License::buy_url() ) . '" target="_blank" rel="noopener" class="button">' . esc_html__( "Don't have a key? Buy one — $19", 'bundlewp-order-alerts' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'You can also manage your license any time under the License tab.', 'bundlewp-order-alerts' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Telegram tab while unlicensed: locked panel.
	 */
	public function section_locked_telegram() {
		$this->render_locked_panel( 'Telegram' );
	}

	/**
	 * WhatsApp tab while unlicensed: locked panel.
	 */
	public function section_locked_whatsapp() {
		$this->render_locked_panel( 'WhatsApp' );
	}

	/**
	 * The License tab: current status plus activate / deactivate.
	 * Rendered by the section callback; actions run over AJAX.
	 */
	public function section_license_panel() {
		$state = OrderNotify_License::get_state();
		if ( OrderNotify_License::is_active() ) {
			echo '<div class="notice notice-success inline" style="margin: 10px 0; padding: 12px;">';
			echo '<p><span class="dashicons dashicons-yes-alt" style="vertical-align: text-bottom;"></span> <strong>' . esc_html__( 'License active', 'bundlewp-order-alerts' ) . '</strong></p>';
			echo '<p>';
			/* translators: %s: masked license key (only the last 4 characters are shown). */
			printf( esc_html__( 'Key: %s', 'bundlewp-order-alerts' ), esc_html( OrderNotify_License::masked_key() ) );
			if ( ! empty( $state['activated_at'] ) ) {
				echo '<br />';
				/* translators: %s: date and time the license was activated. */
				printf( esc_html__( 'Activated: %s', 'bundlewp-order-alerts' ), esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['activated_at'] ) ) );
			}
			if ( ! empty( $state['last_verified'] ) ) {
				echo '<br />';
				/* translators: %s: date and time of the last successful license check. */
				printf( esc_html__( 'Last verified: %s', 'bundlewp-order-alerts' ), esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['last_verified'] ) ) );
			}
			echo '</p>';
			echo '<p>' . esc_html__( 'Telegram and WhatsApp alerts are unlocked. The key is re-checked about once a day; if the license server cannot be reached, the channels keep working on the last known status.', 'bundlewp-order-alerts' ) . '</p>';
			echo '<div class="ordernotify-license-box">';
			echo '<button type="button" class="button ordernotify-license-deactivate">' . esc_html__( 'Deactivate license', 'bundlewp-order-alerts' ) . '</button> ';
			echo '<span class="ordernotify-license-result" aria-live="polite"></span>';
			echo '</div>';
			echo '<p class="description">' . esc_html__( 'Deactivating frees this key for another site and locks Telegram and WhatsApp on this one. Email alerts are not affected.', 'bundlewp-order-alerts' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<p>' . esc_html__( 'Email alerts are completely free and need no key. Telegram and WhatsApp are built into this plugin and unlock with a one-time license key — enter yours below.', 'bundlewp-order-alerts' ) . '</p>';
		$this->render_license_benefits();
		$this->render_license_box();
		echo '<p style="margin-top: 10px;"><a href="' . esc_url( OrderNotify_License::buy_url() ) . '" target="_blank" rel="noopener" class="button button-primary">' . esc_html__( "Don't have a key? Buy one — $19", 'bundlewp-order-alerts' ) . '</a></p>';
	}

	// ---------------------------------------------------------------------
	// Field renderers
	// ---------------------------------------------------------------------

	/**
	 * Current value of a setting key.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	private function value( $key ) {
		$settings = ordernotify_get_settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : '';
	}

	/**
	 * Render a checkbox field.
	 *
	 * @param array $args Field args with key + label.
	 */
	public function field_checkbox( $args ) {
		$key = $args['key'];
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s /> %4$s</label>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $key ),
			checked( 1, (int) $this->value( $key ), false ),
			esc_html( $args['label'] )
		);
	}

	/**
	 * Render a text-like field.
	 *
	 * @param array $args Field args.
	 */
	public function field_text( $args ) {
		$key  = $args['key'];
		$type = isset( $args['type'] ) ? $args['type'] : 'text';
		printf(
			'<input type="%1$s" name="%2$s[%3$s]" value="%4$s" class="regular-text" placeholder="%5$s" autocomplete="%6$s" />',
			esc_attr( $type ),
			esc_attr( self::OPTION_NAME ),
			esc_attr( $key ),
			esc_attr( (string) $this->value( $key ) ),
			isset( $args['placeholder'] ) ? esc_attr( $args['placeholder'] ) : '',
			isset( $args['autocomplete'] ) ? esc_attr( $args['autocomplete'] ) : 'off'
		);
		if ( ! empty( $args['description'] ) ) {
			echo '<p class="description">' . esc_html( $args['description'] ) . '</p>';
		}
	}

	/**
	 * Render a textarea field (used for the cart follow-up templates).
	 *
	 * @param array $args Field args.
	 */
	public function field_textarea( $args ) {
		$key = $args['key'];
		printf(
			'<textarea name="%1$s[%2$s]" rows="4" class="large-text">%3$s</textarea>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $key ),
			esc_textarea( (string) $this->value( $key ) )
		);
		if ( ! empty( $args['description'] ) ) {
			echo '<p class="description">' . esc_html( $args['description'] ) . '</p>';
		}
	}

	/**
	 * Render the encryption select field.
	 *
	 * @param array $args Field args.
	 */
	public function field_encryption( $args ) {
		$key     = $args['key'];
		$current = (string) $this->value( $key );
		$options = array(
			'none' => __( 'None', 'bundlewp-order-alerts' ),
			'ssl'  => __( 'SSL', 'bundlewp-order-alerts' ),
			'tls'  => __( 'TLS', 'bundlewp-order-alerts' ),
		);
		printf( '<select name="%1$s[%2$s]">', esc_attr( self::OPTION_NAME ), esc_attr( $key ) );
		foreach ( $options as $val => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $val ), selected( $current, $val, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'TLS with port 587 and SSL with port 465 are the common choices.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Render a "send test" button field.
	 *
	 * @param array $args Field args with action + label.
	 */
	public function field_test_button( $args ) {
		printf(
			'<button type="button" class="button ordernotify-test-button" data-action="%1$s">%2$s</button> <span class="ordernotify-test-result" aria-live="polite"></span>',
			esc_attr( $args['action'] ),
			esc_html( $args['label'] )
		);
		echo '<p class="description">' . esc_html__( 'Save your settings first, then send a test.', 'bundlewp-order-alerts' ) . '</p>';
	}

	/**
	 * Render the template textarea plus a restore-default button.
	 *
	 * @param array $args Field args.
	 */
	public function field_template( $args ) {
		$key = $args['key'];
		printf(
			'<textarea name="%1$s[%2$s]" id="ordernotify-template" rows="10" class="large-text code">%3$s</textarea>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $key ),
			esc_textarea( (string) $this->value( $key ) )
		);
		echo '<p><button type="button" class="button" id="ordernotify-restore-template">' . esc_html__( 'Restore default template', 'bundlewp-order-alerts' ) . '</button></p>';
	}

	/**
	 * Render the customer template textarea plus a restore-default button.
	 *
	 * @param array $args Field args.
	 */
	public function field_customer_template( $args ) {
		$key = $args['key'];
		printf(
			'<textarea name="%1$s[%2$s]" id="ordernotify-customer-template" rows="10" class="large-text code">%3$s</textarea>',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $key ),
			esc_textarea( (string) $this->value( $key ) )
		);
		echo '<p class="description">' . esc_html__( 'Used for customer alerts on email and WhatsApp. Same placeholders as the admin template: {site_name} {order_id} {status} {total} {currency} {customer_name} {customer_email} {items} {pay_link} {order_date}.', 'bundlewp-order-alerts' ) . '</p>';
		echo '<p><button type="button" class="button" id="ordernotify-restore-customer-template">' . esc_html__( 'Restore default customer template', 'bundlewp-order-alerts' ) . '</button></p>';
	}

	// ---------------------------------------------------------------------
	// Pages + scripts
	// ---------------------------------------------------------------------

	/**
	 * Render the tabbed settings page. One single form wraps every
	 * tab panel, so fields on hidden tabs (including checkboxes)
	 * still save correctly through the Settings API; only the active
	 * tab's panel is visible.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bundlewp-order-alerts' ) );
		}
		$tabs = $this->settings_tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab selection only chooses which panel is visible; saving still goes through the Settings API nonce in options.php.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'smtp';
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'smtp';
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'BundleWP Order Alerts', 'bundlewp-order-alerts' ); ?></h1>
			<p><?php echo esc_html__( 'Instant WooCommerce order alerts on channels you control: email (free, with your own SMTP), plus Telegram and WhatsApp unlocked with a one-time license key. No paid middleman service.', 'bundlewp-order-alerts' ); ?></p>
			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $tab_key => $tab ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=ordernotify&tab=' . $tab_key ) ); ?>" class="nav-tab<?php echo $tab_key === $active_tab ? ' nav-tab-active' : ''; ?>"><span class="dashicons <?php echo esc_attr( $tab['icon'] ); ?>" style="vertical-align: text-bottom;"></span> <?php echo esc_html( $tab['label'] ); ?></a>
				<?php endforeach; ?>
			</h2>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'ordernotify_settings_group' );
				foreach ( $tabs as $tab_key => $tab ) {
					printf(
						'<div class="ordernotify-tab-panel" id="ordernotify-tab-%s"%s>',
						esc_attr( $tab_key ),
						$tab_key === $active_tab ? '' : ' style="display:none"'
					);
					do_settings_sections( $tab['page'] );
					echo '</div>';
				}
				submit_button();
				?>
			</form>
			<?php OrderNotify_Growth::render_subscribe_box(); ?>
		</div>
		<?php
	}

	/**
	 * Render the read-only Pending Carts page: the tracked carts and
	 * which follow-up alerts each one has already received.
	 */
	public function render_carts_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bundlewp-order-alerts' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'orderping_carts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for this plugin's own carts table.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		$rows   = array();
		if ( $exists === $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This plugin's own carts table; no user input in the query.
			$found = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY updated_at DESC LIMIT 100" );
			if ( is_array( $found ) ) {
				$rows = $found;
			}
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Pending Carts', 'bundlewp-order-alerts' ); ?></h1>
			<p><?php echo esc_html__( 'Carts that were filled but not checked out yet, and which follow-up messages each one has received. This list is read-only.', 'bundlewp-order-alerts' ); ?></p>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php echo esc_html__( 'No carts recorded yet.', 'bundlewp-order-alerts' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Email', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Items', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Total', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Last updated', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Reminder sent', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Price alert sent', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Stock alert sent', 'bundlewp-order-alerts' ); ?></th>
							<th><?php echo esc_html__( 'Status', 'bundlewp-order-alerts' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $rows as $row ) :
							$cart_items  = json_decode( (string) $row->items, true );
							$items_count = is_array( $cart_items ) ? count( $cart_items ) : 0;
							$symbol      = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol( $row->currency ) : '';
							$total_text  = trim( $symbol . ' ' . number_format_i18n( (float) $row->cart_total, 2 ) );
							?>
							<tr>
								<td><?php echo esc_html( $row->email ); ?></td>
								<td><?php echo esc_html( (string) $items_count ); ?></td>
								<td><?php echo esc_html( $total_text ); ?></td>
								<td><?php echo esc_html( $row->updated_at ); ?></td>
								<td><?php echo esc_html( ! empty( $row->reminded_at ) ? $row->reminded_at : '—' ); ?></td>
								<td><?php echo esc_html( ! empty( $row->price_alert_at ) ? $row->price_alert_at : '—' ); ?></td>
								<td><?php echo esc_html( ! empty( $row->stock_alert_at ) ? $row->stock_alert_at : '—' ); ?></td>
								<td><?php echo esc_html( $row->status ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Enqueue the small inline admin script (test buttons + restore default)
	 * only on the Order Alerts settings page. No external assets are used.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_scripts( $hook_suffix ) {
		if ( 'toplevel_page_ordernotify' !== $hook_suffix ) {
			return;
		}
		wp_register_script( 'ordernotify-admin', false, array( 'jquery' ), ORDERNOTIFY_VERSION, true );
		wp_enqueue_script( 'ordernotify-admin' );
		wp_localize_script(
			'ordernotify-admin',
			'ordernotifyAdmin',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'ordernotify_test_nonce' ),
				'licenseNonce'   => wp_create_nonce( 'ordernotify_license_nonce' ),
				'activating'     => __( 'Activating…', 'bundlewp-order-alerts' ),
				'deactivating'   => __( 'Deactivating…', 'bundlewp-order-alerts' ),
				'defaultTemplate' => self::default_template(),
				'defaultCustomerTemplate' => self::default_customer_template(),
				'sending'        => __( 'Sending…', 'bundlewp-order-alerts' ),
			)
		);
		$js = <<<'JS'
jQuery(function ($) {
	$('.ordernotify-test-button').on('click', function () {
		var $btn = $(this), $result = $btn.siblings('.ordernotify-test-result');
		var channel = $btn.data('action');
		$result.text(ordernotifyAdmin.sending);
		$.post(ordernotifyAdmin.ajaxUrl, {
			action: 'ordernotify_test_' + channel,
			_ajax_nonce: ordernotifyAdmin.nonce
		}).done(function (resp) {
			$result.text(resp && resp.data ? resp.data : 'Done.');
		}).fail(function (xhr) {
			var msg = 'Request failed.';
			if (xhr.responseJSON && xhr.responseJSON.data) { msg = xhr.responseJSON.data; }
			$result.text(msg);
		});
	});
	$('#ordernotify-restore-template').on('click', function () {
		$('#ordernotify-template').val(ordernotifyAdmin.defaultTemplate);
	});
	$('#ordernotify-restore-customer-template').on('click', function () {
		$('#ordernotify-customer-template').val(ordernotifyAdmin.defaultCustomerTemplate);
	});
	$('.ordernotify-license-activate').on('click', function () {
		var $box = $(this).closest('.ordernotify-license-box');
		var $result = $box.find('.ordernotify-license-result');
		var key = $.trim($box.find('.ordernotify-license-key').val() || '');
		$result.text(ordernotifyAdmin.activating);
		$.post(ordernotifyAdmin.ajaxUrl, {
			action: 'ordernotify_license_activate',
			_ajax_nonce: ordernotifyAdmin.licenseNonce,
			license_key: key
		}).done(function (resp) {
			if (resp && resp.success) {
				$result.text(resp.data || 'Done.');
				setTimeout(function () { window.location.reload(); }, 900);
			} else {
				$result.text(resp && resp.data ? resp.data : 'Activation failed.');
			}
		}).fail(function (xhr) {
			var msg = 'Request failed.';
			if (xhr.responseJSON && xhr.responseJSON.data) { msg = xhr.responseJSON.data; }
			$result.text(msg);
		});
	});
	$('.ordernotify-license-key').on('keydown', function (e) {
		if (e.key === 'Enter') {
			e.preventDefault();
			$(this).closest('.ordernotify-license-box').find('.ordernotify-license-activate').trigger('click');
		}
	});
	$('.ordernotify-license-deactivate').on('click', function () {
		var $box = $(this).closest('.ordernotify-license-box');
		var $result = $box.find('.ordernotify-license-result');
		$result.text(ordernotifyAdmin.deactivating);
		$.post(ordernotifyAdmin.ajaxUrl, {
			action: 'ordernotify_license_deactivate',
			_ajax_nonce: ordernotifyAdmin.licenseNonce
		}).done(function (resp) {
			if (resp && resp.success) {
				$result.text(resp.data || 'Done.');
				setTimeout(function () { window.location.reload(); }, 900);
			} else {
				$result.text(resp && resp.data ? resp.data : 'Deactivation failed.');
			}
		}).fail(function (xhr) {
			var msg = 'Request failed.';
			if (xhr.responseJSON && xhr.responseJSON.data) { msg = xhr.responseJSON.data; }
			$result.text(msg);
		});
	});
});
JS;
		wp_add_inline_script( 'ordernotify-admin', $js );
	}

	// ---------------------------------------------------------------------
	// AJAX test handlers
	// ---------------------------------------------------------------------

	/**
	 * Shared guard for the AJAX test handlers.
	 */
	private function ajax_guard() {
		check_ajax_referer( 'ordernotify_test_nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'bundlewp-order-alerts' ), 403 );
		}
	}

	/**
	 * AJAX: send a test email to the admin email.
	 */
	public function ajax_test_email() {
		$this->ajax_guard();
		$to = get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			wp_send_json_error( __( 'The WordPress admin email is not valid.', 'bundlewp-order-alerts' ) );
		}
		$sent = wp_mail(
			$to,
			/* translators: %s: site name. */
			sprintf( __( '[%s] BundleWP Order Alerts test email', 'bundlewp-order-alerts' ), get_bloginfo( 'name' ) ),
			__( 'This is a test email from BundleWP Order Alerts. If you received it, your WordPress email (and SMTP settings, if enabled) work correctly.', 'bundlewp-order-alerts' )
		);
		if ( $sent ) {
			/* translators: %s: admin email address. */
			wp_send_json_success( sprintf( __( 'Test email sent to %s.', 'bundlewp-order-alerts' ), $to ) );
		}
		wp_send_json_error( __( 'WordPress could not send the test email. Check your SMTP settings.', 'bundlewp-order-alerts' ) );
	}

	/**
	 * AJAX: send a test Telegram message using the saved settings.
	 */
	public function ajax_test_telegram() {
		$this->ajax_guard();
		$notifier = new OrderPing_Notifier();
		$result   = $notifier->send_telegram( __( 'BundleWP Order Alerts test message: your Telegram order alerts are connected correctly.', 'bundlewp-order-alerts' ) );
		if ( true === $result ) {
			wp_send_json_success( __( 'Test message sent to Telegram.', 'bundlewp-order-alerts' ) );
		}
		wp_send_json_error( is_string( $result ) ? $result : __( 'Telegram test failed. Check the Bot Token and Chat ID.', 'bundlewp-order-alerts' ) );
	}

	/**
	 * AJAX: send a test WhatsApp message using the saved settings.
	 */
	public function ajax_test_whatsapp() {
		$this->ajax_guard();
		$notifier = new OrderPing_Notifier();
		$result   = $notifier->send_whatsapp( __( 'BundleWP Order Alerts test message: your WhatsApp order alerts are connected correctly.', 'bundlewp-order-alerts' ) );
		if ( true === $result ) {
			wp_send_json_success( __( 'Test message sent to WhatsApp.', 'bundlewp-order-alerts' ) );
		}
		wp_send_json_error( is_string( $result ) ? $result : __( 'WhatsApp test failed. Check the Phone Number ID, Access Token and recipient number.', 'bundlewp-order-alerts' ) );
	}

	/**
	 * Shared guard for the license AJAX handlers.
	 */
	private function license_ajax_guard() {
		check_ajax_referer( 'ordernotify_license_nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'bundlewp-order-alerts' ), 403 );
		}
	}

	/**
	 * AJAX: activate the license key sent from the License tab or a
	 * locked channel panel. On success the page reloads, which swaps
	 * the locked panels for the credential forms.
	 */
	public function ajax_license_activate() {
		$this->license_ajax_guard();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on the next line.
		$key    = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		$result = OrderNotify_License::activate_key( $key );
		if ( $result['success'] ) {
			wp_send_json_success( $result['message'] );
		}
		wp_send_json_error( $result['message'] );
	}

	/**
	 * AJAX: deactivate the stored license key and lock the channels.
	 */
	public function ajax_license_deactivate() {
		$this->license_ajax_guard();
		OrderNotify_License::deactivate_key();
		wp_send_json_success( __( 'License deactivated. Telegram and WhatsApp are locked again; email alerts keep working.', 'bundlewp-order-alerts' ) );
	}
}

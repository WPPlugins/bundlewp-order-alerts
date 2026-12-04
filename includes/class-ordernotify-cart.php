<?php
/**
 * BundleWP Order Alerts cart follow-ups: remember carts that were
 * filled but never checked out, then message the customer — a
 * reminder after a delay, a price-drop alert when an item in the
 * cart gets cheaper, and a low-stock alert when an item is about
 * to run out.
 *
 * Every step is defensive: failures are checked, wrapped in
 * try/catch, and only logged (when WP_DEBUG is on) — a failed
 * follow-up can never break checkout or cron.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abandoned cart follow-ups handler class.
 */
class OrderPing_Cart_Followups {

	/**
	 * Single instance.
	 *
	 * @var OrderPing_Cart_Followups|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return OrderPing_Cart_Followups
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: hook cart capture, order completion and the
	 * hourly follow-up cron event.
	 */
	private function __construct() {
		add_action( 'woocommerce_cart_updated', array( $this, 'capture_cart' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'capture_cart' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_guest_cart' ) );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'mark_ordered_from_checkout' ), 10, 1 );
		add_action( 'woocommerce_new_order', array( $this, 'mark_ordered_from_new_order' ), 10, 2 );
		add_action( 'ordernotify_cart_followups', array( $this, 'run_followups' ) );
	}

	/**
	 * The carts table name (kept as orderping_carts so data written
	 * by earlier versions under the old plugin name stays in place).
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'orderping_carts';
	}

	/**
	 * Create the carts table (called on plugin activation).
	 * dbDelta keeps this safe to run again on updates.
	 */
	public static function create_table() {
		global $wpdb;
		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			email VARCHAR(190) NOT NULL,
			phone VARCHAR(40) NOT NULL DEFAULT '',
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			items LONGTEXT NOT NULL,
			cart_total DECIMAL(19,4) NOT NULL DEFAULT 0,
			currency VARCHAR(10) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			reminded_at DATETIME NULL DEFAULT NULL,
			price_alert_at DATETIME NULL DEFAULT NULL,
			stock_alert_at DATETIME NULL DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			PRIMARY KEY  (id),
			UNIQUE KEY email (email)
		) {$charset_collate};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	// ---------------------------------------------------------------------
	// Cart capture
	// ---------------------------------------------------------------------

	/**
	 * Capture the current cart for the logged-in customer whenever
	 * the cart changes (woocommerce_cart_updated / woocommerce_add_to_cart).
	 */
	public function capture_cart() {
		try {
			if ( ! is_user_logged_in() ) {
				return;
			}
			$user = wp_get_current_user();
			if ( ! $user || ! is_email( $user->user_email ) ) {
				return;
			}
			$phone = (string) get_user_meta( $user->ID, 'billing_phone', true );
			$this->capture_current_cart( $user->user_email, $phone, (int) $user->ID );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Cart capture failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Capture a guest cart when the checkout form reports the
	 * customer's email (woocommerce_checkout_update_order_review
	 * receives the serialized checkout fields).
	 *
	 * @param string $posted_data Serialized checkout form data.
	 */
	public function capture_guest_cart( $posted_data ) {
		try {
			if ( ! is_string( $posted_data ) || '' === $posted_data ) {
				return;
			}
			$data  = array();
			parse_str( $posted_data, $data );
			$email = isset( $data['billing_email'] ) ? sanitize_email( wp_unslash( $data['billing_email'] ) ) : '';
			if ( ! is_email( $email ) ) {
				return;
			}
			$phone = isset( $data['billing_phone'] ) ? sanitize_text_field( wp_unslash( $data['billing_phone'] ) ) : '';
			$this->capture_current_cart( $email, $phone, 0 );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Guest cart capture failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Upsert the current WooCommerce cart as a row keyed by email.
	 * An emptied cart marks the row 'cleared'; a cart that comes
	 * back after an order or a clear becomes 'active' again and its
	 * one-time alert timestamps reset, so the new cart can be
	 * followed up like any other.
	 *
	 * @param string $email   Customer email (row key).
	 * @param string $phone   Customer phone, if known.
	 * @param int    $user_id WordPress user ID, 0 for guests.
	 */
	private function capture_current_cart( $email, $phone, $user_id ) {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return;
		}
		$cart = WC()->cart;

		global $wpdb;
		$table = self::table_name();
		$now   = current_time( 'mysql' );

		if ( $cart->is_empty() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->update(
				$table,
				array(
					'status'     => 'cleared',
					'updated_at' => $now,
				),
				array( 'email' => $email ),
				array( '%s', '%s' ),
				array( '%s' )
			);
			return;
		}

		$items = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}
			$product = $cart_item['data'];
			$items[] = array(
				'product_id' => $product->get_id(),
				'name'       => wp_strip_all_tags( $product->get_name() ),
				'qty'        => isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1,
				'price'      => (float) $product->get_price(),
			);
		}
		if ( empty( $items ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is this plugin's own prefixed table.
				"SELECT id, status FROM {$table} WHERE email = %s",
				$email
			)
		);

		$data = array(
			'phone'      => $phone,
			'user_id'    => $user_id,
			'items'      => wp_json_encode( $items ),
			'cart_total' => (float) $cart->get_total( 'edit' ),
			'currency'   => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'updated_at' => $now,
			'status'     => 'active',
		);

		if ( $existing ) {
			// A brand-new cart after an order or a clear restarts the
			// follow-up cycle for this customer.
			if ( in_array( $existing->status, array( 'ordered', 'cleared' ), true ) ) {
				$data['reminded_at']    = null;
				$data['price_alert_at'] = null;
				$data['stock_alert_at'] = null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->update( $table, $data, array( 'email' => $email ) );
		} else {
			$data['email']      = $email;
			$data['created_at'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->insert( $table, $data );
		}
	}

	// ---------------------------------------------------------------------
	// Order completion — stop following up
	// ---------------------------------------------------------------------

	/**
	 * An order was created at checkout: stop following up the cart
	 * with the same billing email.
	 *
	 * @param WC_Order $order The created order.
	 */
	public function mark_ordered_from_checkout( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->mark_ordered( $order->get_billing_email() );
		}
	}

	/**
	 * Any new order (woocommerce_new_order): same stop rule.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order object (may be null on older hooks).
	 */
	public function mark_ordered_from_new_order( $order_id, $order = null ) {
		if ( ! $order instanceof WC_Order && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $order_id ) );
		}
		if ( $order instanceof WC_Order ) {
			$this->mark_ordered( $order->get_billing_email() );
		}
	}

	/**
	 * Mark the cart row for an email as ordered.
	 *
	 * @param string $email Billing email of the new order.
	 */
	private function mark_ordered( $email ) {
		try {
			if ( ! is_email( $email ) ) {
				return;
			}
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->update(
				self::table_name(),
				array(
					'status'     => 'ordered',
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'email' => $email ),
				array( '%s', '%s' ),
				array( '%s' )
			);
		} catch ( Throwable $e ) {
			ordernotify_log( 'Cart ordered marking failed: ' . $e->getMessage() );
		}
	}

	// ---------------------------------------------------------------------
	// Cron — send the follow-ups
	// ---------------------------------------------------------------------

	/**
	 * WP-Cron callback (ordernotify_cart_followups, hourly): for
	 * every cart that has been sitting unchanged past the configured
	 * delay, send at most one message per run — a price-drop alert
	 * first, then a low-stock alert, then the plain reminder. Each
	 * alert type is sent at most once per cart.
	 */
	public function run_followups() {
		try {
			$settings = ordernotify_get_settings();
			if ( empty( $settings['cart_enabled'] ) ) {
				return;
			}

			$delay_hours = isset( $settings['cart_delay_hours'] ) ? (int) $settings['cart_delay_hours'] : 2;
			if ( $delay_hours < 1 ) {
				$delay_hours = 1;
			}
			$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $delay_hours * HOUR_IN_SECONDS ) );

			global $wpdb;
			$table = self::table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is this plugin's own prefixed table.
					"SELECT * FROM {$table} WHERE status = 'active' AND updated_at <= %s ORDER BY updated_at ASC",
					$cutoff
				)
			);
			if ( ! is_array( $rows ) ) {
				return;
			}

			foreach ( $rows as $row ) {
				try {
					$this->process_row( $row, $settings );
				} catch ( Throwable $e ) {
					ordernotify_log( 'Cart follow-up failed for one cart: ' . $e->getMessage() );
				}
			}
		} catch ( Throwable $e ) {
			ordernotify_log( 'Cart follow-ups failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Process one cart row: order check, then price drop, low stock
	 * and reminder — at most one message per row per run.
	 *
	 * @param object $row      Carts table row.
	 * @param array  $settings Plugin settings.
	 */
	private function process_row( $row, $settings ) {
		global $wpdb;
		$table = self::table_name();
		$now   = current_time( 'mysql' );

		// A completed checkout after the cart was saved stops everything.
		if ( $this->has_order_since( $row->email, $row->updated_at ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->update( $table, array( 'status' => 'ordered' ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) );
			return;
		}

		$items = json_decode( (string) $row->items, true );
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		// 1) Price drop — once per cart.
		if ( ! empty( $settings['cart_price_drop_enabled'] ) && empty( $row->price_alert_at ) ) {
			foreach ( $items as $item ) {
				$product = $this->get_product( $item );
				if ( ! $product ) {
					continue;
				}
				$saved_price   = isset( $item['price'] ) ? (float) $item['price'] : 0;
				$current_price = (float) $product->get_price();
				if ( $saved_price > 0 && $current_price < $saved_price ) {
					$this->send_cart_message(
						$row,
						'price',
						isset( $settings['cart_template_price'] ) ? (string) $settings['cart_template_price'] : '',
						array(
							'{product_name}' => wp_strip_all_tags( $product->get_name() ),
							'{old_price}'    => $this->format_price( $saved_price, $row->currency ),
							'{new_price}'    => $this->format_price( $current_price, $row->currency ),
						),
						$settings
					);
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
					$wpdb->update( $table, array( 'price_alert_at' => $now ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) );
					return;
				}
			}
		}

		// 2) Low stock — once per cart.
		if ( ! empty( $settings['cart_low_stock_enabled'] ) && empty( $row->stock_alert_at ) ) {
			$threshold = isset( $settings['cart_low_stock_threshold'] ) ? (int) $settings['cart_low_stock_threshold'] : 3;
			foreach ( $items as $item ) {
				$product = $this->get_product( $item );
				if ( ! $product || ! $product->get_manage_stock() ) {
					continue;
				}
				$qty = $product->get_stock_quantity();
				if ( null === $qty ) {
					continue;
				}
				$qty = (int) $qty;
				if ( $qty > 0 && $qty <= $threshold ) {
					$this->send_cart_message(
						$row,
						'stock',
						isset( $settings['cart_template_stock'] ) ? (string) $settings['cart_template_stock'] : '',
						array(
							'{product_name}' => wp_strip_all_tags( $product->get_name() ),
							'{stock_left}'   => (string) $qty,
						),
						$settings
					);
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
					$wpdb->update( $table, array( 'stock_alert_at' => $now ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) );
					return;
				}
			}
		}

		// 3) Plain reminder — once per cart.
		if ( empty( $row->reminded_at ) ) {
			$this->send_cart_message(
				$row,
				'reminder',
				isset( $settings['cart_template_reminder'] ) ? (string) $settings['cart_template_reminder'] : '',
				array(),
				$settings
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's own carts table.
			$wpdb->update( $table, array( 'reminded_at' => $now ), array( 'id' => $row->id ), array( '%s' ), array( '%d' ) );
		}
	}

	/**
	 * Whether a WooCommerce order exists for this email that was
	 * created after the cart row was last updated.
	 *
	 * @param string $email      Customer email.
	 * @param string $updated_at Row updated_at (site local time).
	 * @return bool
	 */
	private function has_order_since( $email, $updated_at ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'date_after'    => $updated_at,
				'limit'         => 1,
				'status'        => array( 'pending', 'processing', 'on-hold', 'completed', 'failed', 'cancelled', 'refunded' ),
			)
		);
		return is_array( $orders ) && ! empty( $orders );
	}

	/**
	 * Resolve a saved cart item back to its product.
	 *
	 * @param array $item Saved cart item.
	 * @return WC_Product|false
	 */
	private function get_product( $item ) {
		if ( ! isset( $item['product_id'] ) || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}
		$product = wc_get_product( absint( $item['product_id'] ) );
		return $product instanceof WC_Product ? $product : false;
	}

	/**
	 * Format an amount with the cart's currency symbol, plain text.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code stored on the row.
	 * @return string
	 */
	private function format_price( $amount, $currency ) {
		$symbol = '';
		if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
			$symbol = get_woocommerce_currency_symbol( $currency );
		}
		if ( '' === $symbol ) {
			$symbol = (string) $currency;
		}
		$formatted = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $amount, 2 ) : number_format( $amount, 2 );
		return trim( $symbol . ' ' . $formatted );
	}

	// ---------------------------------------------------------------------
	// Sending — mirrors the notifier's customer channels
	// ---------------------------------------------------------------------

	/**
	 * Send one cart follow-up message to the customer, by email
	 * and/or WhatsApp, honouring the same customer channel settings
	 * as the order customer alerts. Telegram stays admin-only and is
	 * never used here.
	 *
	 * @param object $row       Carts table row.
	 * @param string $type      'reminder' | 'price' | 'stock'.
	 * @param string $template  Message template (falls back to the type default when empty).
	 * @param array  $extra     Extra placeholders for this message type.
	 * @param array  $settings  Plugin settings.
	 */
	private function send_cart_message( $row, $type, $template, $extra, $settings ) {
		try {
			if ( '' === trim( $template ) ) {
				if ( 'price' === $type ) {
					$template = OrderPing_Settings::default_cart_price_template();
				} elseif ( 'stock' === $type ) {
					$template = OrderPing_Settings::default_cart_stock_template();
				} else {
					$template = OrderPing_Settings::default_cart_reminder_template();
				}
			}

			$items = json_decode( (string) $row->items, true );
			if ( ! is_array( $items ) ) {
				$items = array();
			}
			$item_lines = array();
			foreach ( $items as $item ) {
				$item_lines[] = sprintf(
					'%s × %d',
					isset( $item['name'] ) ? $item['name'] : '',
					isset( $item['qty'] ) ? (int) $item['qty'] : 1
				);
			}

			// The customer's display name is not stored with the cart;
			// use the friendly part of their email address.
			$email_parts    = explode( '@', (string) $row->email );
			$customer_name  = '' !== $email_parts[0] ? $email_parts[0] : 'there';
			$checkout_link  = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );

			$replacements = array_merge(
				array(
					'{site_name}'     => get_bloginfo( 'name' ),
					'{customer_name}' => $customer_name,
					'{items}'         => implode( "\n", $item_lines ),
					'{cart_total}'    => $this->format_price( (float) $row->cart_total, $row->currency ),
					'{checkout_link}' => $checkout_link,
				),
				$extra
			);
			$message = strtr( $template, $replacements );

			// Email — wp_mail, so the plugin's SMTP settings apply.
			if ( ! empty( $settings['customer_email_enabled'] ) && is_email( $row->email ) ) {
				if ( 'price' === $type ) {
					/* translators: %s: site name. */
					$subject = sprintf( __( '[%s] Price drop on an item in your cart', 'bundlewp-order-alerts' ), get_bloginfo( 'name' ) );
				} elseif ( 'stock' === $type ) {
					/* translators: %s: site name. */
					$subject = sprintf( __( '[%s] An item in your cart is almost out of stock', 'bundlewp-order-alerts' ), get_bloginfo( 'name' ) );
				} else {
					/* translators: %s: site name. */
					$subject = sprintf( __( '[%s] You left something in your cart', 'bundlewp-order-alerts' ), get_bloginfo( 'name' ) );
				}
				$sent = wp_mail( $row->email, $subject, $message );
				if ( ! $sent ) {
					ordernotify_log( 'Cart follow-up email failed: wp_mail returned false.' );
				}
			}

			// WhatsApp — through the notifier's sender, which uses the
			// same Meta Cloud API call as the customer order alerts.
			if ( ! empty( $settings['customer_whatsapp_enabled'] ) && ! empty( $row->phone ) ) {
				$phone_id     = isset( $settings['whatsapp_phone_number_id'] ) ? trim( (string) $settings['whatsapp_phone_number_id'] ) : '';
				$access_token = isset( $settings['whatsapp_access_token'] ) ? trim( (string) $settings['whatsapp_access_token'] ) : '';
				if ( '' !== $phone_id && '' !== $access_token ) {
					$phone = $this->normalize_phone( $row->phone, $settings );
					if ( '' !== $phone ) {
						$notifier = new OrderPing_Notifier();
						$notifier->send_whatsapp( $message, $phone );
					} else {
						ordernotify_log( 'Cart follow-up WhatsApp skipped: no usable phone.' );
					}
				}
			}
		} catch ( Throwable $e ) {
			ordernotify_log( 'Cart follow-up send failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Normalize a phone number to the digits-only international
	 * format the Meta API expects (same rules as the notifier's
	 * customer phone normalization).
	 *
	 * @param string $raw      Raw phone number.
	 * @param array  $settings Plugin settings.
	 * @return string Digits-only number, or '' when unusable.
	 */
	private function normalize_phone( $raw, $settings ) {
		$digits = preg_replace( '/\D+/', '', (string) $raw );
		if ( '' === $digits ) {
			return '';
		}
		$country_code = isset( $settings['default_country_code'] ) ? preg_replace( '/\D+/', '', (string) $settings['default_country_code'] ) : '';
		if ( '' !== $country_code && 0 !== strpos( $digits, $country_code ) ) {
			if ( 0 === strpos( $digits, '0' ) ) {
				$digits = substr( $digits, 1 );
			}
			$digits = $country_code . $digits;
		}
		return $digits;
	}
}

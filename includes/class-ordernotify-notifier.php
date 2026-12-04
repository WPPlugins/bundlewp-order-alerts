<?php
/**
 * BundleWP Order Alerts notifier: WooCommerce event handlers plus the
 * email, Telegram and WhatsApp senders.
 *
 * Every send is defensive: HTTP failures are checked with
 * is_wp_error(), wrapped in try/catch, and only logged (when
 * WP_DEBUG is on) — a failed notification can never break checkout.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifier class.
 */
class OrderPing_Notifier {

	/**
	 * Single instance.
	 *
	 * @var OrderPing_Notifier|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return OrderPing_Notifier
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: hook the WooCommerce order events, the stock and
	 * review events, the daily summary cron, and keep the summary
	 * schedule in sync with the settings.
	 */
	public function __construct() {
		add_action( 'woocommerce_new_order', array( $this, 'handle_new_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_refund' ), 10, 2 );
		add_action( 'woocommerce_low_stock', array( $this, 'handle_low_stock' ), 10, 1 );
		add_action( 'woocommerce_no_stock', array( $this, 'handle_no_stock' ), 10, 1 );
		add_action( 'comment_post', array( $this, 'handle_comment_post' ), 10, 3 );
		add_action( 'transition_comment_status', array( $this, 'handle_comment_status_transition' ), 10, 3 );
		add_action( 'ordernotify_daily_summary', array( $this, 'handle_daily_summary' ) );
		$this->maybe_schedule_summary();
	}

	// ---------------------------------------------------------------------
	// Event handlers — orders
	// ---------------------------------------------------------------------

	/**
	 * New order created. WooCommerce fires this for orders created in
	 * pending, processing or on-hold status; each status now maps to
	 * its own event (pending → pending, on-hold → onhold,
	 * processing → new), so an order never gets two alerts for one step.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order object (may be null on older hooks).
	 */
	public function handle_new_order( $order_id, $order = null ) {
		$order = $this->get_order( $order_id, $order );
		if ( ! $order ) {
			return;
		}
		$status = $order->get_status();
		if ( 'pending' === $status ) {
			$this->notify( 'pending', $order );
			$this->notify_customer( 'pending', $order );
		} elseif ( 'on-hold' === $status ) {
			$this->notify( 'onhold', $order );
			$this->notify_customer( 'new', $order );
		} elseif ( 'processing' === $status ) {
			$this->notify( 'new', $order );
			$this->notify_customer( 'new', $order );
		}
		if ( in_array( $status, array( 'processing', 'on-hold' ), true ) ) {
			$this->maybe_notify_high_value( $order );
		}
	}

	/**
	 * Order status changed: map the new status to a notification event.
	 *
	 * @param int      $order_id    Order ID.
	 * @param string   $old_status  Previous status.
	 * @param string   $new_status  New status.
	 * @param WC_Order $order       Order object.
	 */
	public function handle_status_changed( $order_id, $old_status, $new_status, $order = null ) {
		if ( $old_status === $new_status ) {
			return;
		}
		$map = array(
			'pending'    => 'pending',
			'on-hold'    => 'onhold',
			'processing' => 'new',
			'failed'     => 'failed',
			'cancelled'  => 'cancelled',
			'completed'  => 'completed',
		);
		if ( ! isset( $map[ $new_status ] ) ) {
			return;
		}
		$order = $this->get_order( $order_id, $order );
		if ( ! $order ) {
			return;
		}
		$this->notify( $map[ $new_status ], $order );

		// Customer-facing equivalents of the same transition. The
		// on-hold transition uses its own 'onhold' event here: an order
		// CREATED on-hold already sent the customer a 'new' alert from
		// handle_new_order(), and the per-event duplicate guard keys by
		// event name, so a later move to on-hold is a different moment
		// and never double-sends.
		$customer_map = array(
			'pending'    => 'pending',
			'processing' => 'new',
			'on-hold'    => 'onhold',
			'completed'  => 'completed',
			'failed'     => 'failed',
			'cancelled'  => 'cancelled',
		);
		if ( isset( $customer_map[ $new_status ] ) ) {
			$this->notify_customer( $customer_map[ $new_status ], $order );
		}

		if ( in_array( $new_status, array( 'processing', 'on-hold', 'completed' ), true ) ) {
			$this->maybe_notify_high_value( $order );
		}
	}

	/**
	 * Order refunded (full or partial). Includes the refund amount
	 * and reason in the message when available.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public function handle_refund( $order_id, $refund_id ) {
		$order = $this->get_order( $order_id, null );
		if ( ! $order ) {
			return;
		}
		$refund = null;
		if ( function_exists( 'wc_get_order' ) ) {
			$refund = wc_get_order( $refund_id );
		}
		// A separate flag per refund, so two partial refunds both notify.
		$flag = 'refunded_' . absint( $refund_id );
		$this->notify( 'refunded', $order, $refund, $flag );
		$this->notify_customer( 'refunded', $order, $refund, $flag );
	}

	/**
	 * Resolve an order object from an ID / passed object.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Possibly an order object already.
	 * @return WC_Order|false
	 */
	private function get_order( $order_id, $order ) {
		if ( $order instanceof WC_Order ) {
			return $order;
		}
		if ( function_exists( 'wc_get_order' ) ) {
			$found = wc_get_order( absint( $order_id ) );
			if ( $found instanceof WC_Order ) {
				return $found;
			}
		}
		return false;
	}

	// ---------------------------------------------------------------------
	// Event handlers — reviews and stock
	// ---------------------------------------------------------------------

	/**
	 * A comment was posted; alert when it is an already-approved
	 * product review.
	 *
	 * @param int   $comment_id      Comment ID.
	 * @param mixed $comment_approved 1 if approved, 0 if held, 'spam' if spam.
	 * @param array $commentdata     Comment data (unused).
	 */
	public function handle_comment_post( $comment_id, $comment_approved, $commentdata = array() ) {
		if ( 1 !== (int) $comment_approved ) {
			return;
		}
		$this->maybe_notify_review( $comment_id );
	}

	/**
	 * A comment changed status; alert when a product review becomes
	 * approved (for example after manual moderation).
	 *
	 * @param string     $new_status New comment status.
	 * @param string     $old_status Old comment status.
	 * @param WP_Comment $comment    Comment object.
	 */
	public function handle_comment_status_transition( $new_status, $old_status, $comment ) {
		if ( 'approved' !== $new_status || 'approved' === $old_status ) {
			return;
		}
		if ( $comment instanceof WP_Comment ) {
			$this->maybe_notify_review( (int) $comment->comment_ID );
		}
	}

	/**
	 * Send the new-review alert if this comment is a product review.
	 * Duplicate-guarded per comment via comment meta.
	 *
	 * @param int $comment_id Comment ID.
	 */
	private function maybe_notify_review( $comment_id ) {
		try {
			$settings = ordernotify_get_settings();
			if ( empty( $settings['event_review'] ) ) {
				return;
			}
			$comment = get_comment( $comment_id );
			if ( ! $comment ) {
				return;
			}
			$post = get_post( $comment->comment_post_ID );
			if ( ! $post || 'product' !== $post->post_type ) {
				return;
			}
			// A review is a comment of type 'review', or any product
			// comment carrying a star rating.
			$rating = get_comment_meta( $comment_id, 'rating', true );
			if ( 'review' !== $comment->comment_type && '' === $rating ) {
				return;
			}
			if ( get_comment_meta( $comment_id, '_ordernotify_review_sent', true ) ) {
				return;
			}
			update_comment_meta( $comment_id, '_ordernotify_review_sent', current_time( 'mysql' ) );

			$rating_text = '' !== $rating
				? sprintf( '%d/5', (int) $rating )
				: __( 'No rating', 'bundlewp-order-alerts' );
			$excerpt     = wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 30, '…' );

			$message = implode(
				"\n",
				array(
					sprintf(
						/* translators: %s: site name. */
						__( '⭐ New product review — %s', 'bundlewp-order-alerts' ),
						get_bloginfo( 'name' )
					),
					sprintf(
						/* translators: %s: product name. */
						__( 'Product: %s', 'bundlewp-order-alerts' ),
						wp_strip_all_tags( $post->post_title )
					),
					sprintf(
						/* translators: %s: star rating, e.g. 5/5. */
						__( 'Rating: %s', 'bundlewp-order-alerts' ),
						$rating_text
					),
					sprintf(
						/* translators: %s: reviewer name. */
						__( 'Reviewer: %s', 'bundlewp-order-alerts' ),
						wp_strip_all_tags( $comment->comment_author )
					),
					sprintf(
						/* translators: %s: review text excerpt. */
						__( 'Review: “%s”', 'bundlewp-order-alerts' ),
						$excerpt
					),
				)
			);

			$subject = sprintf(
				/* translators: 1: site name, 2: product name. */
				__( '[%1$s] New review on %2$s', 'bundlewp-order-alerts' ),
				get_bloginfo( 'name' ),
				wp_strip_all_tags( $post->post_title )
			);
			$this->dispatch_admin( $message, $subject, $settings );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Review notification failed: ' . $e->getMessage() );
		}
	}

	/**
	 * A product hit its low-stock threshold (woocommerce_low_stock).
	 *
	 * @param WC_Product $product Product object passed by WooCommerce.
	 */
	public function handle_low_stock( $product ) {
		$this->notify_stock( 'low_stock', $product );
	}

	/**
	 * A product went out of stock (woocommerce_no_stock).
	 *
	 * @param WC_Product $product Product object passed by WooCommerce.
	 */
	public function handle_no_stock( $product ) {
		$this->notify_stock( 'no_stock', $product );
	}

	/**
	 * Shared stock alert sender. Duplicate-guarded with a 12-hour
	 * transient per product and alert type, so restock/sell cycles
	 * cannot spam the admin.
	 *
	 * @param string     $type    'low_stock' or 'no_stock'.
	 * @param WC_Product $product Product object.
	 */
	private function notify_stock( $type, $product ) {
		try {
			if ( ! $product instanceof WC_Product ) {
				return;
			}
			$settings = ordernotify_get_settings();
			if ( empty( $settings[ 'event_' . $type ] ) ) {
				return;
			}
			$transient_key = 'ordernotify_stock_' . $type . '_' . $product->get_id();
			if ( get_transient( $transient_key ) ) {
				return;
			}
			set_transient( $transient_key, 1, 12 * HOUR_IN_SECONDS );

			$sku = $product->get_sku();
			if ( '' === $sku ) {
				$sku = '—';
			}
			$qty = $product->get_stock_quantity();
			if ( null === $qty ) {
				$qty = '—';
			}

			$heading = 'low_stock' === $type
				? __( '⚠️ Low stock alert', 'bundlewp-order-alerts' )
				: __( '❌ Out of stock alert', 'bundlewp-order-alerts' );

			$message = implode(
				"\n",
				array(
					sprintf( '%s — %s', $heading, get_bloginfo( 'name' ) ),
					sprintf(
						/* translators: %s: product name. */
						__( 'Product: %s', 'bundlewp-order-alerts' ),
						wp_strip_all_tags( $product->get_name() )
					),
					sprintf(
						/* translators: %s: product SKU. */
						__( 'SKU: %s', 'bundlewp-order-alerts' ),
						$sku
					),
					sprintf(
						/* translators: %s: remaining stock quantity. */
						__( 'Stock left: %s', 'bundlewp-order-alerts' ),
						$qty
					),
					sprintf(
						/* translators: %s: product edit URL. */
						__( 'Edit product: %s', 'bundlewp-order-alerts' ),
						admin_url( 'post.php?post=' . $product->get_id() . '&action=edit' )
					),
				)
			);

			$subject = sprintf(
				/* translators: 1: site name, 2: alert heading, 3: product name. */
				__( '[%1$s] %2$s: %3$s', 'bundlewp-order-alerts' ),
				get_bloginfo( 'name' ),
				'low_stock' === $type ? __( 'Low stock', 'bundlewp-order-alerts' ) : __( 'Out of stock', 'bundlewp-order-alerts' ),
				wp_strip_all_tags( $product->get_name() )
			);
			$this->dispatch_admin( $message, $subject, $settings );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Stock notification failed: ' . $e->getMessage() );
		}
	}

	// ---------------------------------------------------------------------
	// Event handler — daily sales summary
	// ---------------------------------------------------------------------

	/**
	 * Keep the daily summary event scheduled at the configured time
	 * while the summary is enabled, and unscheduled while it is not.
	 * Runs on every request the notifier is constructed; cheap checks
	 * only, and WP-Cron functions are idempotent here.
	 */
	private function maybe_schedule_summary() {
		try {
			$settings  = ordernotify_get_settings();
			$scheduled = wp_next_scheduled( 'ordernotify_daily_summary' );
			if ( empty( $settings['summary_enabled'] ) ) {
				if ( $scheduled ) {
					wp_unschedule_event( $scheduled, 'ordernotify_daily_summary' );
				}
				return;
			}
			if ( ! $scheduled ) {
				wp_schedule_event( ordernotify_next_summary_timestamp( $settings ), 'daily', 'ordernotify_daily_summary' );
				return;
			}
			// Reschedule if the configured send time has changed.
			$time = isset( $settings['summary_time'] ) ? (string) $settings['summary_time'] : '21:00';
			if ( wp_date( 'H:i', $scheduled ) !== $time ) {
				wp_unschedule_event( $scheduled, 'ordernotify_daily_summary' );
				wp_schedule_event( ordernotify_next_summary_timestamp( $settings ), 'daily', 'ordernotify_daily_summary' );
			}
		} catch ( Throwable $e ) {
			ordernotify_log( 'Summary scheduling failed: ' . $e->getMessage() );
		}
	}

	/**
	 * WP-Cron callback (ordernotify_daily_summary): build today's
	 * sales figures with HPOS-safe WooCommerce APIs and send them to
	 * every enabled admin channel.
	 */
	public function handle_daily_summary() {
		try {
			$settings = ordernotify_get_settings();
			if ( empty( $settings['summary_enabled'] ) || ! function_exists( 'wc_get_orders' ) ) {
				return;
			}

			$today = new DateTimeImmutable( 'now', wp_timezone() );
			$range = $today->setTime( 0, 0, 0 )->getTimestamp() . '...' . $today->setTime( 23, 59, 59 )->getTimestamp();

			$orders = wc_get_orders(
				array(
					'status'       => array( 'processing', 'completed', 'on-hold' ),
					'date_created' => $range,
					'limit'        => -1,
				)
			);
			$orders       = is_array( $orders ) ? $orders : array();
			$sales_total  = 0.0;
			foreach ( $orders as $summary_order ) {
				if ( $summary_order instanceof WC_Order ) {
					$sales_total += (float) $summary_order->get_total();
				}
			}

			$refunds       = wc_get_orders(
				array(
					'type'         => 'shop_order_refund',
					'date_created' => $range,
					'limit'        => -1,
				)
			);
			$refunds       = is_array( $refunds ) ? $refunds : array();
			$refund_total  = 0.0;
			foreach ( $refunds as $summary_refund ) {
				if ( $summary_refund instanceof WC_Order_Refund ) {
					$refund_total += abs( (float) $summary_refund->get_amount() );
				}
			}

			$currency = get_woocommerce_currency_symbol();
			if ( '' === $currency ) {
				$currency = get_woocommerce_currency();
			}

			$message = implode(
				"\n",
				array(
					sprintf(
						/* translators: %s: site name. */
						__( '📊 Daily sales summary — %s', 'bundlewp-order-alerts' ),
						get_bloginfo( 'name' )
					),
					sprintf(
						/* translators: %s: date. */
						__( 'Date: %s', 'bundlewp-order-alerts' ),
						date_i18n( get_option( 'date_format' ), $today->getTimestamp() )
					),
					sprintf(
						/* translators: %d: number of paid orders today. */
						__( 'Orders today: %d', 'bundlewp-order-alerts' ),
						count( $orders )
					),
					sprintf(
						/* translators: 1: currency symbol, 2: total sales amount. */
						__( 'Total sales: %1$s %2$s', 'bundlewp-order-alerts' ),
						$currency,
						wc_format_decimal( $sales_total, 2 )
					),
					sprintf(
						/* translators: 1: number of refunds today, 2: currency symbol, 3: refund total. */
						__( 'Refunds today: %1$d (%2$s %3$s)', 'bundlewp-order-alerts' ),
						count( $refunds ),
						$currency,
						wc_format_decimal( $refund_total, 2 )
					),
				)
			);

			$subject = sprintf(
				/* translators: %s: site name. */
				__( '[%s] Daily sales summary', 'bundlewp-order-alerts' ),
				get_bloginfo( 'name' )
			);
			$this->dispatch_admin( $message, $subject, $settings );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Daily summary failed: ' . $e->getMessage() );
		}
	}

	// ---------------------------------------------------------------------
	// Dispatch — admin alerts
	// ---------------------------------------------------------------------

	/**
	 * Send an order alert for one event to every enabled admin channel.
	 *
	 * @param string               $event     Event key: new|pending|onhold|failed|cancelled|completed|refunded.
	 * @param WC_Order             $order     Order.
	 * @param WC_Order_Refund|null $refund    Refund object for refund events.
	 * @param string               $flag_key  Duplicate-guard key suffix (defaults to the event).
	 */
	public function notify( $event, $order, $refund = null, $flag_key = '' ) {
		try {
			$settings = ordernotify_get_settings();

			// Event enabled?
			if ( empty( $settings[ 'event_' . $event ] ) ) {
				return;
			}

			// Duplicate guard: one alert per order + event, stored in order meta.
			if ( '' === $flag_key ) {
				$flag_key = $event;
			}
			$meta_key = '_ordernotify_sent_' . $flag_key;
			if ( $order->get_meta( $meta_key ) ) {
				return;
			}
			$order->update_meta_data( $meta_key, current_time( 'mysql' ) );
			$order->save_meta_data();

			$message = $this->build_message( $settings, $order, $refund );

			$subject = sprintf(
				/* translators: 1: site name, 2: order number, 3: order status. */
				__( '[%1$s] Order #%2$s — %3$s', 'bundlewp-order-alerts' ),
				get_bloginfo( 'name' ),
				$order->get_order_number(),
				wc_get_order_status_name( $order->get_status() )
			);
			$this->dispatch_admin( $message, $subject, $settings );
		} catch ( Throwable $e ) {
			ordernotify_log( 'Notification failed: ' . $e->getMessage() );
		}
	}

	/**
	 * High-value order alert: fires once per order when the order
	 * total reaches the configured threshold. Goes to every enabled
	 * admin channel, plus the optional extra Telegram chat and
	 * WhatsApp number that receive ONLY high-value alerts.
	 *
	 * @param WC_Order $order Order.
	 */
	private function maybe_notify_high_value( $order ) {
		try {
			$settings = ordernotify_get_settings();
			if ( empty( $settings['event_high_value'] ) ) {
				return;
			}
			$threshold = isset( $settings['high_value_threshold'] ) ? (float) $settings['high_value_threshold'] : 0;
			if ( $threshold <= 0 || (float) $order->get_total() < $threshold ) {
				return;
			}
			$meta_key = '_ordernotify_sent_highvalue';
			if ( $order->get_meta( $meta_key ) ) {
				return;
			}
			$order->update_meta_data( $meta_key, current_time( 'mysql' ) );
			$order->save_meta_data();

			$message = __( '🔥 HIGH-VALUE ORDER', 'bundlewp-order-alerts' ) . "\n" . $this->build_message( $settings, $order );
			$subject = sprintf(
				/* translators: 1: site name, 2: order number. */
				__( '[%1$s] High-value order #%2$s', 'bundlewp-order-alerts' ),
				get_bloginfo( 'name' ),
				$order->get_order_number()
			);
			$this->dispatch_admin( $message, $subject, $settings );

			// Extra recipients that receive only high-value alerts.
			if ( ! empty( $settings['telegram_enabled'] ) && ! empty( $settings['high_value_telegram_chat_id'] ) ) {
				$this->send_telegram( $message, (string) $settings['high_value_telegram_chat_id'] );
			}
			if ( ! empty( $settings['whatsapp_enabled'] ) && ! empty( $settings['high_value_whatsapp_recipient'] ) ) {
				$this->send_whatsapp( $message, (string) $settings['high_value_whatsapp_recipient'] );
			}
		} catch ( Throwable $e ) {
			ordernotify_log( 'High-value notification failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Send one message to every enabled admin channel.
	 *
	 * @param string $message  Message text.
	 * @param string $subject  Email subject.
	 * @param array  $settings Plugin settings.
	 */
	private function dispatch_admin( $message, $subject, $settings ) {
		if ( ! empty( $settings['email_enabled'] ) ) {
			$this->send_email( $subject, $message, $settings );
		}
		if ( ! empty( $settings['telegram_enabled'] ) ) {
			$this->send_telegram( $message );
		}
		if ( ! empty( $settings['whatsapp_enabled'] ) ) {
			$this->send_whatsapp( $message );
		}
	}

	// ---------------------------------------------------------------------
	// Dispatch — customer alerts
	// ---------------------------------------------------------------------

	/**
	 * Send an alert to the customer who placed the order, by email
	 * and/or WhatsApp (Telegram is admin-only). Duplicate-guarded
	 * per order + event in order meta; never breaks checkout.
	 *
	 * @param string               $event     Customer event key: new|pending|onhold|failed|cancelled|completed|refunded.
	 * @param WC_Order             $order     Order.
	 * @param WC_Order_Refund|null $refund    Refund object for refund events.
	 * @param string               $flag_key  Duplicate-guard key suffix (defaults to the event).
	 */
	public function notify_customer( $event, $order, $refund = null, $flag_key = '' ) {
		try {
			$settings = ordernotify_get_settings();
			if ( empty( $settings['customer_enabled'] ) ) {
				return;
			}
			if ( empty( $settings[ 'customer_event_' . $event ] ) ) {
				return;
			}

			if ( '' === $flag_key ) {
				$flag_key = $event;
			}
			$meta_key = '_ordernotify_customer_sent_' . $flag_key;
			if ( $order->get_meta( $meta_key ) ) {
				return;
			}
			$order->update_meta_data( $meta_key, current_time( 'mysql' ) );
			$order->save_meta_data();

			$message = $this->build_message( $settings, $order, $refund, true );

			// Email to the order's billing email. wp_mail is used, so
			// the plugin's SMTP settings apply when enabled.
			if ( ! empty( $settings['customer_email_enabled'] ) ) {
				$email = $order->get_billing_email();
				if ( is_email( $email ) ) {
					$subject = sprintf(
						/* translators: 1: order number, 2: order status. */
						__( 'Your order #%1$s — %2$s', 'bundlewp-order-alerts' ),
						$order->get_order_number(),
						wc_get_order_status_name( $order->get_status() )
					);
					$sent = wp_mail( $email, $subject, $message );
					if ( ! $sent ) {
						ordernotify_log( 'Customer email alert failed: wp_mail returned false.' );
					}
				}
			}

			// WhatsApp to the order's billing phone.
			if ( ! empty( $settings['customer_whatsapp_enabled'] ) ) {
				$phone = $this->normalize_customer_phone( $order->get_billing_phone(), $settings );
				if ( '' !== $phone ) {
					$this->send_whatsapp( $message, $phone );
				} else {
					ordernotify_log( 'Customer WhatsApp alert skipped: no usable billing phone.' );
				}
			}
		} catch ( Throwable $e ) {
			ordernotify_log( 'Customer notification failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Normalize a customer phone number to the digits-only
	 * international format the Meta API expects. When the number
	 * does not already start with the configured default country
	 * code, a single leading 0 is dropped and the code is prefixed.
	 *
	 * @param string $raw      Raw billing phone.
	 * @param array  $settings Plugin settings.
	 * @return string Digits-only number, or '' when unusable.
	 */
	private function normalize_customer_phone( $raw, $settings ) {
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

	// ---------------------------------------------------------------------
	// Message building
	// ---------------------------------------------------------------------

	/**
	 * Build the alert text from a template and the order's data.
	 *
	 * @param array                $settings            Plugin settings.
	 * @param WC_Order             $order               Order.
	 * @param WC_Order_Refund|null $refund              Refund object, if any.
	 * @param bool                 $customer_template   Use the customer template instead of the admin one.
	 * @return string
	 */
	public function build_message( $settings, $order, $refund = null, $customer_template = false ) {
		$items_lines = array();
		foreach ( $order->get_items() as $item ) {
			$items_lines[] = sprintf( '- %s x %d', wp_strip_all_tags( $item->get_name() ), $item->get_quantity() );
		}

		$customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $customer_name ) {
			$customer_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		}
		if ( '' === $customer_name ) {
			$customer_name = __( 'Guest', 'bundlewp-order-alerts' );
		}

		$date_created = $order->get_date_created();
		$order_date   = $date_created ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date_created->getTimestamp() ) : '';

		$currency = get_woocommerce_currency_symbol( $order->get_currency() );
		if ( '' === $currency ) {
			$currency = $order->get_currency();
		}

		$replacements = array(
			'{site_name}'     => get_bloginfo( 'name' ),
			'{order_id}'      => $order->get_order_number(),
			'{status}'        => wc_get_order_status_name( $order->get_status() ),
			'{total}'         => wc_format_decimal( $order->get_total(), 2 ),
			'{currency}'      => $currency,
			'{customer_name}' => $customer_name,
			'{customer_email}' => $order->get_billing_email(),
			'{items}'         => implode( "\n", $items_lines ),
			// For failed orders this is the link the customer uses to pay —
			// the most useful line in the whole alert.
			'{pay_link}'      => $order->get_checkout_payment_url(),
			'{order_date}'    => $order_date,
		);

		if ( $customer_template ) {
			$template = isset( $settings['customer_template'] ) && '' !== trim( (string) $settings['customer_template'] )
				? (string) $settings['customer_template']
				: OrderPing_Settings::default_customer_template();
		} else {
			$template = isset( $settings['template'] ) && '' !== trim( (string) $settings['template'] )
				? (string) $settings['template']
				: OrderPing_Settings::default_template();
		}

		$message = strtr( $template, $replacements );

		// Failed and pending-payment alerts must ALWAYS carry the pay
		// link — even if the {pay_link} placeholder was removed from
		// the template — so the sale can still be recovered. This
		// applies to the admin template and the customer template
		// alike (customer 'pending' and 'failed' events included).
		if ( in_array( $order->get_status(), array( 'failed', 'pending' ), true ) ) {
			$pay_link = (string) $replacements['{pay_link}'];
			if ( '' !== $pay_link && false === strpos( $message, $pay_link ) ) {
				$message .= "\n" . sprintf(
					/* translators: %s: order payment URL. */
					__( 'Pay link: %s', 'bundlewp-order-alerts' ),
					$pay_link
				);
			}
		}

		// Refund alerts add the refund amount and reason at the end.
		if ( $refund instanceof WC_Order_Refund ) {
			$message .= "\n" . sprintf(
				/* translators: 1: currency symbol, 2: refund amount. */
				__( 'Refund amount: %1$s %2$s', 'bundlewp-order-alerts' ),
				$currency,
				wc_format_decimal( $refund->get_amount(), 2 )
			);
			$reason = $refund->get_reason();
			if ( $reason ) {
				$message .= "\n" . sprintf(
					/* translators: %s: refund reason. */
					__( 'Refund reason: %s', 'bundlewp-order-alerts' ),
					$reason
				);
			}
		}

		return $message;
	}

	// ---------------------------------------------------------------------
	// Channel senders (also used by the settings page test buttons)
	// ---------------------------------------------------------------------

	/**
	 * Send an email alert to the admin email plus the optional extra recipient.
	 *
	 * @param string $subject  Email subject.
	 * @param string $message  Email body (plain text).
	 * @param array  $settings Plugin settings.
	 * @return bool
	 */
	public function send_email( $subject, $message, $settings ) {
		try {
			$recipients = array();
			$admin      = get_option( 'admin_email' );
			if ( is_email( $admin ) ) {
				$recipients[] = $admin;
			}
			if ( ! empty( $settings['email_extra_recipient'] ) && is_email( $settings['email_extra_recipient'] ) ) {
				$recipients[] = $settings['email_extra_recipient'];
			}
			$recipients = array_unique( $recipients );
			if ( empty( $recipients ) ) {
				ordernotify_log( 'Email alert skipped: no valid recipient.' );
				return false;
			}
			$sent = wp_mail( $recipients, $subject, $message );
			if ( ! $sent ) {
				ordernotify_log( 'Email alert failed: wp_mail returned false.' );
			}
			return (bool) $sent;
		} catch ( Throwable $e ) {
			ordernotify_log( 'Email alert failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Send a Telegram message via the free Bot API.
	 *
	 * @param string $message Message text.
	 * @param string $chat_id Optional chat ID override (defaults to the saved admin Chat ID).
	 * @return true|string True on success, error message on failure.
	 */
	public function send_telegram( $message, $chat_id = '' ) {
		try {
			// License gate: Telegram is a licensed channel. Every
			// Telegram send (admin alerts, high-value extras and the
			// settings test button) goes through this method, so this
			// one check covers them all. Email is never gated.
			if ( ! OrderNotify_License::is_active() ) {
				ordernotify_log( 'Telegram send skipped: no active license.' );
				return __( 'Telegram alerts are locked. Activate your license key under Order Alerts → License to use this channel.', 'bundlewp-order-alerts' );
			}
			$settings = ordernotify_get_settings();
			$token    = isset( $settings['telegram_bot_token'] ) ? trim( (string) $settings['telegram_bot_token'] ) : '';
			if ( '' === $chat_id ) {
				$chat_id = isset( $settings['telegram_chat_id'] ) ? trim( (string) $settings['telegram_chat_id'] ) : '';
			} else {
				$chat_id = trim( $chat_id );
			}
			if ( '' === $token || '' === $chat_id ) {
				return __( 'Telegram Bot Token or Chat ID is missing.', 'bundlewp-order-alerts' );
			}

			$response = wp_remote_post(
				'https://api.telegram.org/bot' . $token . '/sendMessage',
				array(
					'timeout' => 15,
					'body'    => array(
						'chat_id'                  => $chat_id,
						'text'                     => $message,
						'disable_web_page_preview' => 'true',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				ordernotify_log( 'Telegram send failed: ' . $response->get_error_message() );
				return $response->get_error_message();
			}
			$code = wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 !== $code || empty( $body['ok'] ) ) {
				$detail = isset( $body['description'] ) ? $body['description'] : 'HTTP ' . $code;
				ordernotify_log( 'Telegram send failed: ' . $detail );
				/* translators: %s: Telegram API error description. */
				return sprintf( __( 'Telegram API error: %s', 'bundlewp-order-alerts' ), $detail );
			}
			return true;
		} catch ( Throwable $e ) {
			ordernotify_log( 'Telegram send failed: ' . $e->getMessage() );
			return $e->getMessage();
		}
	}

	/**
	 * Send a WhatsApp message via the user's own Meta WhatsApp Cloud API app.
	 *
	 * @param string $message   Message text.
	 * @param string $recipient Optional recipient override, digits with country code
	 *                          (defaults to the saved admin recipient number).
	 * @return true|string True on success, error message on failure.
	 */
	public function send_whatsapp( $message, $recipient = '' ) {
		try {
			// License gate: WhatsApp is a licensed channel. Every
			// WhatsApp send (admin alerts, customer alerts, cart
			// follow-ups, high-value extras and the settings test
			// button) goes through this method, so this one check
			// covers them all. Email is never gated.
			if ( ! OrderNotify_License::is_active() ) {
				ordernotify_log( 'WhatsApp send skipped: no active license.' );
				return __( 'WhatsApp alerts are locked. Activate your license key under Order Alerts → License to use this channel.', 'bundlewp-order-alerts' );
			}
			$settings      = ordernotify_get_settings();
			$phone_id      = isset( $settings['whatsapp_phone_number_id'] ) ? trim( (string) $settings['whatsapp_phone_number_id'] ) : '';
			$access_token  = isset( $settings['whatsapp_access_token'] ) ? trim( (string) $settings['whatsapp_access_token'] ) : '';
			if ( '' === $recipient ) {
				$recipient = isset( $settings['whatsapp_recipient'] ) ? (string) $settings['whatsapp_recipient'] : '';
			}
			$recipient = preg_replace( '/\D+/', '', (string) $recipient );
			if ( '' === $phone_id || '' === $access_token || '' === $recipient ) {
				return __( 'WhatsApp Phone Number ID, Access Token or recipient number is missing.', 'bundlewp-order-alerts' );
			}

			$response = wp_remote_post(
				'https://graph.facebook.com/v21.0/' . rawurlencode( $phone_id ) . '/messages',
				array(
					'timeout' => 15,
					'headers' => array(
						'Authorization' => 'Bearer ' . $access_token,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode(
						array(
							'messaging_product' => 'whatsapp',
							'recipient_type'    => 'individual',
							'to'                => $recipient,
							'type'              => 'text',
							'text'              => array(
								'preview_url' => false,
								'body'        => $message,
							),
						)
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				ordernotify_log( 'WhatsApp send failed: ' . $response->get_error_message() );
				return $response->get_error_message();
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				$body   = json_decode( wp_remote_retrieve_body( $response ), true );
				$detail = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
				ordernotify_log( 'WhatsApp send failed: ' . $detail );
				/* translators: %s: Meta API error message. */
				return sprintf( __( 'WhatsApp API error: %s', 'bundlewp-order-alerts' ), $detail );
			}
			return true;
		} catch ( Throwable $e ) {
			ordernotify_log( 'WhatsApp send failed: ' . $e->getMessage() );
			return $e->getMessage();
		}
	}
}

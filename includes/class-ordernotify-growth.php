<?php
/**
 * BundleWP growth features for Order Alerts: tracked offer links,
 * a one-time dismissible bundle offer notice, and a strictly opt-in
 * mailing-list subscribe box on the settings page.
 *
 * Nothing in this class sends data anywhere automatically. The only
 * outbound request happens when an admin explicitly submits the
 * subscribe form.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Growth features handler.
 */
class OrderNotify_Growth {

	const SLUG = 'bundlewp-order-alerts';

	/**
	 * Wire up hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'bundle_notice' ) );
		add_action( 'admin_post_ordernotify_dismiss_bundle_notice', array( __CLASS__, 'dismiss_bundle_notice' ) );
		add_action( 'admin_post_ordernotify_bw_subscribe', array( __CLASS__, 'handle_subscribe' ) );
	}

	/**
	 * Click-recorder URL for a BundleWP offer link. The link passes
	 * through bundlewp.com, which counts the click and then redirects
	 * to the offer page. This site's URL is included in the link and
	 * reaches bundlewp.com only when a user actually clicks the link —
	 * nothing is ever sent automatically.
	 *
	 * @param string $target    Target key (bundle or a product slug).
	 * @param string $placement box|notice|settings.
	 * @return string
	 */
	public static function go_url( $target, $placement ) {
		return 'https://bundlewp.com/?bw_go=1&p=' . self::SLUG . '&c=' . $placement . '&s=' . urlencode( home_url( '/' ) ) . '&t=' . $target;
	}

	/**
	 * Tracked bundle page URL.
	 *
	 * @param string $placement box|notice|settings.
	 * @return string
	 */
	public static function bundle_url( $placement ) {
		return self::go_url( 'bundle', $placement );
	}

	/**
	 * Tracked product page URL.
	 *
	 * @param string $key       Product slug key.
	 * @param string $placement box|notice|settings.
	 * @return string
	 */
	public static function product_url( $key, $placement = 'box' ) {
		return self::go_url( $key, $placement );
	}

	/**
	 * One-time dismissible admin notice with the bundle offer.
	 */
	public static function bundle_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $pagenow;
		if ( in_array( $pagenow, array( 'update.php', 'plugin-install.php' ), true ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'ordernotify_bundle_notice_dismissed', true ) ) {
			return;
		}
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=ordernotify_dismiss_bundle_notice' ), 'ordernotify_dismiss_bundle_notice' );
		?>
		<div class="notice notice-info is-dismissible">
			<p>
				<?php esc_html_e( '🎁 BundleWP Special Sale — all 12 BundleWP products for $129 (worth $1,029).', 'bundlewp-order-alerts' ); ?>
				<strong><a href="<?php echo esc_url( self::bundle_url( 'notice' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get the bundle →', 'bundlewp-order-alerts' ); ?></a></strong>
				<?php esc_html_e( '· or save 70% on individual products with code SAVE70', 'bundlewp-order-alerts' ); ?>
				· <a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'bundlewp-order-alerts' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Server-side dismissal handler (works even if the JS X is never used).
	 */
	public static function dismiss_bundle_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bundlewp-order-alerts' ) );
		}
		check_admin_referer( 'ordernotify_dismiss_bundle_notice' );
		update_user_meta( get_current_user_id(), 'ordernotify_bundle_notice_dismissed', 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Render the opt-in subscribe box (shown on the settings page).
	 */
	public static function render_subscribe_box() {
		?>
		<div class="card" style="max-width: 640px; margin-top: 20px; padding: 4px 20px 16px;">
			<h2><?php esc_html_e( 'Get BundleWP offers in your inbox', 'bundlewp-order-alerts' ); ?></h2>
			<?php if ( get_option( 'ordernotify_bw_subscribed' ) ) : ?>
				<p>✅ <?php echo esc_html( sprintf( __( 'Subscribed — offers will be sent to %s.', 'bundlewp-order-alerts' ), get_option( 'ordernotify_bw_subscribed_email', '' ) ) ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Join the BundleWP mailing list for product offers and subscriber discounts. Your email is sent to bundlewp.com ONLY if you submit this form — this plugin never collects or sends any data automatically.', 'bundlewp-order-alerts' ); ?></p>
				<?php if ( isset( $_GET['bw_subscribe_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Status flag only. ?>
					<p style="color: #b32d2e;"><?php esc_html_e( 'Could not subscribe right now — please try again later.', 'bundlewp-order-alerts' ); ?></p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ordernotify_bw_subscribe" />
					<?php wp_nonce_field( 'ordernotify_bw_subscribe' ); ?>
					<input type="email" name="bw_email" required placeholder="you@example.com" class="regular-text" />
					<?php submit_button( __( 'Subscribe', 'bundlewp-order-alerts' ), 'primary', 'submit', false ); ?>
				</form>
				<p><a href="<?php echo esc_url( self::bundle_url( 'settings' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See the $129 bundle offer →', 'bundlewp-order-alerts' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle the opt-in subscribe form. This is the ONLY place this
	 * plugin contacts bundlewp.com, and only on explicit form submit.
	 */
	public static function handle_subscribe() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bundlewp-order-alerts' ) );
		}
		check_admin_referer( 'ordernotify_bw_subscribe' );
		$back  = admin_url( 'admin.php?page=ordernotify' );
		$email = isset( $_POST['bw_email'] ) ? sanitize_email( wp_unslash( $_POST['bw_email'] ) ) : '';
		if ( ! $email || ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'bw_subscribe_error', '1', $back ) );
			exit;
		}
		$response = wp_remote_post(
			'https://bundlewp.com/wp-json/bundlewp-leads/v1/subscribe',
			array(
				'timeout' => 10,
				'body'    => array(
					'email'    => $email,
					'site'     => home_url( '/' ),
					'plugin'   => self::SLUG,
					'website2' => '',
				),
			)
		);
		$ok = false;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$ok   = is_array( $data ) && ! empty( $data['ok'] );
		}
		if ( $ok ) {
			update_option( 'ordernotify_bw_subscribed', 1 );
			update_option( 'ordernotify_bw_subscribed_email', $email );
			wp_safe_redirect( add_query_arg( 'bw_subscribed', '1', $back ) );
		} else {
			wp_safe_redirect( add_query_arg( 'bw_subscribe_error', '1', $back ) );
		}
		exit;
	}
}

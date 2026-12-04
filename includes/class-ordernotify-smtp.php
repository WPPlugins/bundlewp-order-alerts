<?php
/**
 * BundleWP Order Alerts SMTP: route all WordPress email through the store's
 * own SMTP account using the saved settings. Free — it uses the
 * mail account the store already has.
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SMTP handler class.
 */
class OrderPing_SMTP {

	/**
	 * Single instance.
	 *
	 * @var OrderPing_SMTP|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return OrderPing_SMTP
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: hook PHPMailer configuration and the From filters.
	 */
	private function __construct() {
		add_action( 'phpmailer_init', array( $this, 'configure_phpmailer' ) );
		add_filter( 'wp_mail_from', array( $this, 'filter_from_email' ) );
		add_filter( 'wp_mail_from_name', array( $this, 'filter_from_name' ) );
	}

	/**
	 * Whether SMTP is enabled and minimally configured.
	 *
	 * @param array $settings Plugin settings.
	 * @return bool
	 */
	private function smtp_ready( $settings ) {
		return ! empty( $settings['smtp_enabled'] ) && ! empty( $settings['smtp_host'] );
	}

	/**
	 * Configure PHPMailer to use the saved SMTP account.
	 * Runs for every wp_mail() call while SMTP is enabled.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 */
	public function configure_phpmailer( $phpmailer ) {
		$settings = ordernotify_get_settings();
		if ( ! $this->smtp_ready( $settings ) ) {
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host = $settings['smtp_host']; // Already sanitized on save.
		$phpmailer->Port = absint( $settings['smtp_port'] );

		$encryption = isset( $settings['smtp_encryption'] ) ? $settings['smtp_encryption'] : 'tls';
		if ( 'ssl' === $encryption ) {
			$phpmailer->SMTPSecure = 'ssl';
		} elseif ( 'tls' === $encryption ) {
			$phpmailer->SMTPSecure = 'tls';
		} else {
			$phpmailer->SMTPSecure = '';
		}

		// Authenticate only when a username was provided; many local
		// relays accept mail without authentication.
		if ( ! empty( $settings['smtp_username'] ) ) {
			$phpmailer->SMTPAuth   = true;
			$phpmailer->Username   = $settings['smtp_username'];
			$phpmailer->Password   = isset( $settings['smtp_password'] ) ? $settings['smtp_password'] : '';
		} else {
			$phpmailer->SMTPAuth = false;
		}

		if ( ! empty( $settings['smtp_from_email'] ) && is_email( $settings['smtp_from_email'] ) ) {
			$phpmailer->From = $settings['smtp_from_email'];
		}
		if ( ! empty( $settings['smtp_from_name'] ) ) {
			$phpmailer->FromName = $settings['smtp_from_name'];
		}

		$phpmailer->Timeout = 15; // Seconds; never hang a checkout or page load on mail.
	}

	/**
	 * Use the configured From email for all WordPress mail while SMTP is on.
	 *
	 * @param string $from_email Default From email.
	 * @return string
	 */
	public function filter_from_email( $from_email ) {
		$settings = ordernotify_get_settings();
		if ( $this->smtp_ready( $settings ) && ! empty( $settings['smtp_from_email'] ) && is_email( $settings['smtp_from_email'] ) ) {
			return $settings['smtp_from_email'];
		}
		return $from_email;
	}

	/**
	 * Use the configured From name for all WordPress mail while SMTP is on.
	 *
	 * @param string $from_name Default From name.
	 * @return string
	 */
	public function filter_from_name( $from_name ) {
		$settings = ordernotify_get_settings();
		if ( $this->smtp_ready( $settings ) && ! empty( $settings['smtp_from_name'] ) ) {
			return $settings['smtp_from_name'];
		}
		return $from_name;
	}
}

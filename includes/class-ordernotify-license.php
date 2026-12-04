<?php
/**
 * BundleWP Order Alerts license: the Doffl license API client plus the
 * plugin-side license state (activation, daily re-verification and the
 * Telegram / WhatsApp channel gate).
 *
 * Email alerts are always free. Telegram and WhatsApp sending is
 * unlocked by a license key bought at bundlewp.com; the key is checked
 * against the Doffl license service (https://doffl.com).
 *
 * @package BundleWPOrderAlerts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Doffl license API client.
 *
 * Adapted from the integration code supplied by BundleWP: same API
 * base URL, same product credentials, same endpoints and the same
 * payload fields (apiKey, productId, licenseKey, domain, deviceId).
 * Transport uses wp_remote_post(); a request that cannot be completed
 * (network error, non-JSON answer) returns null so callers can tell
 * "server unreachable" apart from "server said no".
 */
class OrderNotify_License_Manager {

	/**
	 * Doffl API base URL.
	 *
	 * @var string
	 */
	private $api_url = 'https://doffl.com';

	/**
	 * Doffl API key for this product.
	 *
	 * @var string
	 */
	private $api_key = '3RtQBuPECpRfco4cBX5oBmE7G6b2';

	/**
	 * Doffl product ID for BundleWP Order Alerts.
	 *
	 * @var string
	 */
	private $product_id = 'lqyvy7FHtNoWDPSfC684';

	/**
	 * The payload every endpoint shares.
	 *
	 * @param string $license_key License key (may be empty for key-less calls).
	 * @return array
	 */
	private function base_payload( $license_key = '' ) {
		$domain = '';
		if ( ! empty( $_SERVER['HTTP_HOST'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Host header is forwarded to the license API as the site identifier, exactly as in the supplied integration code.
			$domain = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
		} elseif ( function_exists( 'home_url' ) ) {
			$domain = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( '' === $domain ) {
			$domain = php_uname( 'n' );
		}
		return array(
			'apiKey'     => $this->api_key,
			'productId'  => $this->product_id,
			'licenseKey' => $license_key,
			'domain'     => $domain,
			'deviceId'   => php_uname( 'n' ),
		);
	}

	/**
	 * POST to a Doffl endpoint.
	 *
	 * @param string $endpoint Endpoint path, e.g. '/api/license/verify'.
	 * @param array  $payload  Request payload.
	 * @param array  $headers  Header lines in "Name: value" form.
	 * @return array|null Decoded JSON response, or null when the request
	 *                    could not be completed at all.
	 */
	private function request( $endpoint, $payload, $headers = array( 'Content-Type: application/json' ) ) {
		$is_json = in_array( 'Content-Type: application/json', $headers, true );

		$wp_headers = array();
		foreach ( $headers as $header_line ) {
			$parts = explode( ':', $header_line, 2 );
			if ( 2 === count( $parts ) ) {
				$wp_headers[ trim( $parts[0] ) ] = trim( $parts[1] );
			}
		}

		$response = wp_remote_post(
			$this->api_url . $endpoint,
			array(
				'timeout' => 20,
				'headers' => $wp_headers,
				'body'    => $is_json ? wp_json_encode( $payload ) : $payload,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Multipart POST used only when a proof file is attached to an
	 * activation request (mirrors the supplied integration code, which
	 * switches to cURL for file uploads). Returns null when cURL is
	 * unavailable or the request fails.
	 *
	 * @param string $endpoint Endpoint path.
	 * @param array  $payload  Payload including a CURLFile in 'proofFile'.
	 * @return array|null
	 */
	private function request_multipart( $endpoint, $payload ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- File-upload requests cannot be built with the WordPress HTTP API; used only for the optional proof-file activation path, as in the supplied integration code.
		$ch = curl_init( $this->api_url . $endpoint );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $payload );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
		$response = curl_exec( $ch );
		curl_close( $ch );
		if ( false === $response ) {
			return null;
		}
		$decoded = json_decode( $response, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Activate a license key for this site.
	 *
	 * Generated Doffl keys do not need proof, but can still send proof
	 * text or a proof file and it will be stored on the license.
	 * External invoice or transaction codes must send a proof file;
	 * proof text stays optional.
	 *
	 * @param string $license_key   License key or invoice/transaction code.
	 * @param string $name          Customer name.
	 * @param string $email         Customer email.
	 * @param string $phone         Customer phone number.
	 * @param string $proof_text    Optional proof text.
	 * @param string $proof_file    Optional path to a proof file.
	 * @param string $request_notes Optional notes for the request.
	 * @return array|null
	 */
	public function activate( $license_key, $name = '', $email = '', $phone = '', $proof_text = '', $proof_file = '', $request_notes = '' ) {
		$payload = array_merge(
			$this->base_payload( $license_key ),
			array(
				'customerName'  => $name,
				'customerEmail' => $email,
				'phoneNumber'   => $phone,
				'proofText'     => $proof_text,
				'requestNotes'  => $request_notes,
			)
		);

		if ( $proof_file ) {
			$payload = array_filter(
				$payload,
				static function ( $value ) {
					return '' !== $value && null !== $value;
				}
			);
			if ( function_exists( 'curl_file_create' ) ) {
				$payload['proofFile'] = curl_file_create( $proof_file );
			}
			return $this->request_multipart( '/api/license/activate', $payload );
		}

		return $this->request( '/api/license/activate', $payload );
	}

	/**
	 * Verify a license key's current status.
	 *
	 * @param string $license_key License key.
	 * @return array|null
	 */
	public function verify( $license_key ) {
		return $this->request( '/api/license/verify', $this->base_payload( $license_key ) );
	}

	/**
	 * Deactivate a license key for this site.
	 *
	 * @param string $license_key License key.
	 * @return array|null
	 */
	public function deactivate( $license_key ) {
		return $this->request( '/api/license/deactivate', $this->base_payload( $license_key ) );
	}

	/**
	 * Fetch the notifications attached to a license.
	 *
	 * @param string $license_key License key (may be empty).
	 * @return array|null
	 */
	public function notifications( $license_key = '' ) {
		return $this->request( '/api/license/notifications', $this->base_payload( $license_key ) );
	}

	/**
	 * Ask the license service for the latest plugin update.
	 *
	 * @param string $license_key     License key (may be empty).
	 * @param string $current_version Currently installed version.
	 * @return array|null
	 */
	public function latest_update( $license_key = '', $current_version = '1.0.0' ) {
		$payload = array_merge(
			$this->base_payload( $license_key ),
			array( 'currentVersion' => $current_version )
		);
		return $this->request( '/api/license/update', $payload );
	}
}

/**
 * Plugin-side license state: storage, activation flow, daily
 * re-verification and the channel gate used by the notifier.
 *
 * State lives in its own option (ordernotify_license) so the Settings
 * API sanitization of ordernotify_settings can never wipe it.
 */
class OrderNotify_License {

	/**
	 * Option holding the license state.
	 */
	const OPTION = 'ordernotify_license';

	/**
	 * Option caching the license notifications.
	 */
	const NOTICES_OPTION = 'ordernotify_license_notices';

	/**
	 * Option holding the dismissed notification IDs.
	 */
	const DISMISSED_OPTION = 'ordernotify_license_dismissed';

	/**
	 * Where license keys are sold. Routed through the bundlewp.com
	 * click recorder so the store owner can count offer clicks; the
	 * link is only followed when a user clicks it.
	 *
	 * @return string
	 */
	public static function buy_url() {
		return OrderNotify_Growth::product_url( 'bundlewp-order-alerts-for-woocommerce', 'settings' );
	}

	/**
	 * Daily cron hook for re-verification.
	 */
	const CRON_HOOK = 'ordernotify_license_check';

	/**
	 * Wire up hooks. Called once from the plugin bootstrap.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'reverify' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_reverify_on_settings_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_notice_dismissal' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notifications' ) );
		self::ensure_cron();
	}

	/**
	 * Make sure the daily re-verification event exists. Runs on every
	 * bootstrap because plugin updates do not re-fire the activation
	 * hook; the check itself is one cheap wp_next_scheduled() call.
	 */
	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Current license state, merged over defaults.
	 *
	 * @return array
	 */
	public static function get_state() {
		$defaults = array(
			'key'           => '',
			'status'        => 'inactive',
			'activated_at'  => 0,
			'last_verified' => 0,
			'last_attempt'  => 0,
		);
		$saved    = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( $defaults, $saved );
	}

	/**
	 * Save the license state.
	 *
	 * @param array $state State array.
	 */
	private static function save_state( $state ) {
		update_option( self::OPTION, $state );
	}

	/**
	 * Whether Telegram / WhatsApp sending is currently unlocked.
	 * Reads the stored state only — never makes an HTTP call, so it is
	 * safe to call from checkout-time send paths.
	 *
	 * @return bool
	 */
	public static function is_active() {
		$state = self::get_state();
		return 'active' === $state['status'] && '' !== (string) $state['key'];
	}

	/**
	 * The stored key masked for display (last 4 characters visible).
	 *
	 * @return string
	 */
	public static function masked_key() {
		$key = (string) self::get_state()['key'];
		if ( '' === $key ) {
			return '';
		}
		if ( strlen( $key ) <= 4 ) {
			return '••••';
		}
		return '••••••••' . substr( $key, -4 );
	}

	/**
	 * Activation flow: call activate(), then verify(); only a positive
	 * verify marks the license active.
	 *
	 * @param string $license_key Key entered by the admin.
	 * @return array{success: bool, message: string}
	 */
	public static function activate_key( $license_key ) {
		$license_key = trim( (string) $license_key );
		if ( '' === $license_key ) {
			return array(
				'success' => false,
				'message' => __( 'Please enter your license key.', 'bundlewp-order-alerts' ),
			);
		}

		$manager    = new OrderNotify_License_Manager();
		$activation = $manager->activate( $license_key );
		if ( null === $activation ) {
			return array(
				'success' => false,
				'message' => __( 'Could not reach the license server. Please check your connection and try again.', 'bundlewp-order-alerts' ),
			);
		}

		$verification = $manager->verify( $license_key );
		if ( null === $verification ) {
			return array(
				'success' => false,
				'message' => __( 'Could not reach the license server to verify the key. Please try again in a moment.', 'bundlewp-order-alerts' ),
			);
		}

		if ( self::response_is_positive( $verification ) ) {
			$now = time();
			self::save_state(
				array(
					'key'           => $license_key,
					'status'        => 'active',
					'activated_at'  => $now,
					'last_verified' => $now,
					'last_attempt'  => $now,
				)
			);
			$message = self::extract_message( $verification );
			if ( '' === $message ) {
				$message = __( 'License activated. Telegram and WhatsApp alerts are now unlocked.', 'bundlewp-order-alerts' );
			}
			return array(
				'success' => true,
				'message' => $message,
			);
		}

		$message = self::extract_message( $verification );
		if ( '' === $message ) {
			$message = self::extract_message( $activation );
		}
		if ( '' === $message ) {
			$message = __( 'That license key was not accepted. Please check the key and try again.', 'bundlewp-order-alerts' );
		}
		return array(
			'success' => false,
			'message' => $message,
		);
	}

	/**
	 * Deactivate the stored key on the license server (best effort)
	 * and clear the local state either way.
	 */
	public static function deactivate_key() {
		$state = self::get_state();
		if ( '' !== (string) $state['key'] ) {
			$manager = new OrderNotify_License_Manager();
			$manager->deactivate( (string) $state['key'] );
		}
		self::save_state(
			array(
				'key'           => '',
				'status'        => 'inactive',
				'activated_at'  => 0,
				'last_verified' => 0,
				'last_attempt'  => 0,
			)
		);
	}

	/**
	 * Re-verify the stored key against the license service, at most
	 * once per day. A definitive "invalid / inactive" answer locks the
	 * channels; an unreachable server keeps the last known status so
	 * users are never punished for downtime.
	 */
	public static function reverify() {
		$state = self::get_state();
		if ( '' === (string) $state['key'] ) {
			return;
		}
		$now = time();
		if ( $now - (int) $state['last_verified'] < DAY_IN_SECONDS ) {
			return;
		}
		if ( $now - (int) $state['last_attempt'] < HOUR_IN_SECONDS ) {
			return;
		}
		$state['last_attempt'] = $now;

		$manager      = new OrderNotify_License_Manager();
		$verification = $manager->verify( (string) $state['key'] );
		if ( null === $verification ) {
			// Server unreachable: keep the last known status and let
			// the next scheduled check retry.
			self::save_state( $state );
			return;
		}

		$state['last_verified'] = $now;
		if ( self::response_is_positive( $verification ) ) {
			$state['status'] = 'active';
		} elseif ( self::response_is_negative( $verification ) ) {
			$state['status'] = 'inactive';
		}
		// An ambiguous answer changes nothing: the last known status
		// stands, but the check still counts as done for today.
		self::save_state( $state );
	}

	/**
	 * Settings-page check: when the store admin opens the Order
	 * Alerts settings, run the (24-hour throttled) re-verification so
	 * a revoked key locks promptly without waiting for cron.
	 */
	public static function maybe_reverify_on_settings_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check; no state is changed by the request itself.
		if ( ! isset( $_GET['page'] ) || 'ordernotify' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::reverify();
	}

	// ---------------------------------------------------------------------
	// Response interpretation
	// ---------------------------------------------------------------------

	/**
	 * Candidate sub-arrays of an API response that may carry the
	 * license status (top level, data, license, data.license).
	 *
	 * @param array $response Decoded API response.
	 * @return array
	 */
	private static function response_candidates( $response ) {
		$candidates = array( $response );
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$candidates[] = $response['data'];
			if ( isset( $response['data']['license'] ) && is_array( $response['data']['license'] ) ) {
				$candidates[] = $response['data']['license'];
			}
		}
		if ( isset( $response['license'] ) && is_array( $response['license'] ) ) {
			$candidates[] = $response['license'];
		}
		return $candidates;
	}

	/**
	 * Whether an API response clearly says the license is good.
	 *
	 * @param array $response Decoded API response.
	 * @return bool
	 */
	public static function response_is_positive( $response ) {
		if ( ! is_array( $response ) ) {
			return false;
		}
		foreach ( self::response_candidates( $response ) as $candidate ) {
			foreach ( array( 'success', 'ok', 'valid', 'active', 'is_active' ) as $flag ) {
				if ( isset( $candidate[ $flag ] ) && ( true === $candidate[ $flag ] || 1 === $candidate[ $flag ] || '1' === $candidate[ $flag ] ) ) {
					return true;
				}
			}
			if ( isset( $candidate['status'] ) && is_string( $candidate['status'] ) ) {
				if ( in_array( strtolower( $candidate['status'] ), array( 'active', 'valid', 'activated' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether an API response clearly says the license is NOT good
	 * (invalid, expired, revoked, ...). Only an explicit signal counts;
	 * silence never locks a channel.
	 *
	 * @param array $response Decoded API response.
	 * @return bool
	 */
	public static function response_is_negative( $response ) {
		if ( ! is_array( $response ) ) {
			return false;
		}
		foreach ( self::response_candidates( $response ) as $candidate ) {
			foreach ( array( 'success', 'valid', 'active', 'is_active' ) as $flag ) {
				if ( isset( $candidate[ $flag ] ) && ( false === $candidate[ $flag ] || 0 === $candidate[ $flag ] || '0' === $candidate[ $flag ] ) ) {
					return true;
				}
			}
			if ( isset( $candidate['status'] ) && is_string( $candidate['status'] ) ) {
				if ( in_array( strtolower( $candidate['status'] ), array( 'invalid', 'inactive', 'expired', 'revoked', 'suspended', 'not_found', 'disabled', 'cancelled', 'canceled', 'banned' ), true ) ) {
					return true;
				}
			}
			if ( ! empty( $candidate['error'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pull a human-readable message out of an API response, if any.
	 *
	 * @param array $response Decoded API response.
	 * @return string
	 */
	public static function extract_message( $response ) {
		if ( ! is_array( $response ) ) {
			return '';
		}
		foreach ( self::response_candidates( $response ) as $candidate ) {
			foreach ( array( 'message', 'error' ) as $field ) {
				if ( ! isset( $candidate[ $field ] ) ) {
					continue;
				}
				if ( is_string( $candidate[ $field ] ) && '' !== trim( $candidate[ $field ] ) ) {
					return trim( $candidate[ $field ] );
				}
				if ( is_array( $candidate[ $field ] ) && ! empty( $candidate[ $field ]['message'] ) && is_string( $candidate[ $field ]['message'] ) ) {
					return trim( $candidate[ $field ]['message'] );
				}
			}
		}
		return '';
	}

	// ---------------------------------------------------------------------
	// License notifications (dismissible admin notices)
	// ---------------------------------------------------------------------

	/**
	 * Fetch the license notifications from the API, cached for six
	 * hours so admin page loads stay fast.
	 *
	 * @return array List of items: array( id, title, body ).
	 */
	private static function get_notifications() {
		$cache = get_option( self::NOTICES_OPTION, array() );
		if ( ! is_array( $cache ) ) {
			$cache = array();
		}
		$fetched_at = isset( $cache['fetched_at'] ) ? (int) $cache['fetched_at'] : 0;
		$items      = isset( $cache['items'] ) && is_array( $cache['items'] ) ? $cache['items'] : array();

		$state = self::get_state();
		if ( '' === (string) $state['key'] ) {
			return array();
		}
		if ( time() - $fetched_at < 6 * HOUR_IN_SECONDS ) {
			return $items;
		}

		$manager  = new OrderNotify_License_Manager();
		$response = $manager->notifications( (string) $state['key'] );
		if ( null !== $response ) {
			$items = self::normalize_notifications( $response );
			update_option(
				self::NOTICES_OPTION,
				array(
					'fetched_at' => time(),
					'items'      => $items,
				)
			);
		}
		return $items;
	}

	/**
	 * Normalize whatever list shape the notifications endpoint returns
	 * into simple title/body items with stable IDs.
	 *
	 * @param array $response Decoded API response.
	 * @return array
	 */
	private static function normalize_notifications( $response ) {
		$list = array();
		if ( isset( $response['notifications'] ) && is_array( $response['notifications'] ) ) {
			$list = $response['notifications'];
		} elseif ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			if ( isset( $response['data']['notifications'] ) && is_array( $response['data']['notifications'] ) ) {
				$list = $response['data']['notifications'];
			} elseif ( array_values( $response['data'] ) === $response['data'] ) {
				$list = $response['data'];
			}
		}

		$items = array();
		foreach ( $list as $entry ) {
			$title = '';
			$body  = '';
			if ( is_string( $entry ) ) {
				$body = $entry;
			} elseif ( is_array( $entry ) ) {
				foreach ( array( 'title', 'subject' ) as $field ) {
					if ( ! empty( $entry[ $field ] ) && is_string( $entry[ $field ] ) ) {
						$title = $entry[ $field ];
						break;
					}
				}
				foreach ( array( 'message', 'body', 'text', 'content' ) as $field ) {
					if ( ! empty( $entry[ $field ] ) && is_string( $entry[ $field ] ) ) {
						$body = $entry[ $field ];
						break;
					}
				}
			}
			$title = trim( wp_strip_all_tags( $title ) );
			$body  = trim( wp_strip_all_tags( $body ) );
			if ( '' === $title && '' === $body ) {
				continue;
			}
			$items[] = array(
				'id'    => md5( $title . '|' . $body ),
				'title' => $title,
				'body'  => $body,
			);
		}
		return $items;
	}

	/**
	 * admin_notices callback: show undismissed license notifications.
	 */
	public static function render_notifications() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$dismissed = get_option( self::DISMISSED_OPTION, array() );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}
		foreach ( self::get_notifications() as $item ) {
			if ( in_array( $item['id'], $dismissed, true ) ) {
				continue;
			}
			$dismiss_url = wp_nonce_url(
				admin_url( 'index.php?ordernotify_dismiss_notice=' . $item['id'] ),
				'ordernotify_dismiss_notice_' . $item['id']
			);
			echo '<div class="notice notice-info"><p>';
			if ( '' !== $item['title'] ) {
				echo '<strong>' . esc_html( $item['title'] ) . '</strong> ';
			}
			echo esc_html( $item['body'] );
			echo ' <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'bundlewp-order-alerts' ) . '</a>';
			echo '</p></div>';
		}
	}

	/**
	 * admin_init callback: record a notification dismissal and bounce
	 * back to where the admin was.
	 */
	public static function handle_notice_dismissal() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified explicitly on the next line.
		if ( ! isset( $_GET['ordernotify_dismiss_notice'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitized here; the nonce itself is checked with check_admin_referer() below.
		$id = sanitize_text_field( wp_unslash( $_GET['ordernotify_dismiss_notice'] ) );
		if ( ! check_admin_referer( 'ordernotify_dismiss_notice_' . $id ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$dismissed = get_option( self::DISMISSED_OPTION, array() );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}
		if ( ! in_array( $id, $dismissed, true ) ) {
			$dismissed[] = $id;
			update_option( self::DISMISSED_OPTION, $dismissed );
		}
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}
}

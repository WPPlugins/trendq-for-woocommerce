<?php
/**
 * WooCommerce REST API "application authentication" (/wc-auth/v1/authorize)
 * connect/disconnect flow.
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Auth {

	const DISCONNECT_CLEANUP_OPTION = 'trendq_disconnect_cleanup';
	const DISCONNECT_CLEANUP_LOCK   = 'trendq_disconnect_cleanup_lock';
	const DISCONNECT_RETRY_ACTION   = 'trendq_retry_disconnect_cleanup';
	const DISCONNECT_RETRY_GROUP    = 'trendq-woocommerce';
	const CONNECT_MARKER_OPTION     = 'trendq_connect_initiated';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'backfill_connect_marker' ), 5 );
		add_action( 'admin_post_trendq_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_trendq_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'wp_ajax_trendq_check_connection', array( __CLASS__, 'ajax_check_connection' ) );
		add_action( self::DISCONNECT_RETRY_ACTION, array( __CLASS__, 'retry_disconnect_cleanup' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_disconnect_cleanup' ) );
	}

	/** This site's host, as seen by TrendQ (e.g. `mystore.com`). */
	public static function get_shop_domain() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Record, until uninstall, that an administrator started a connection.
	 *
	 * No request reaches TrendQ before this marker exists. It deliberately
	 * survives disconnect so a later uninstall can still ask TrendQ to delete
	 * the data of a store that was connected at some point.
	 */
	public static function mark_connect_initiated() {
		if ( ! get_option( self::CONNECT_MARKER_OPTION ) ) {
			update_option( self::CONNECT_MARKER_OPTION, time(), false );
		}
	}

	/** Whether an administrator has ever started a TrendQ connection here. */
	public static function has_connect_marker() {
		return (bool) get_option( self::CONNECT_MARKER_OPTION );
	}

	/** Backfill the marker for stores that connected before it was introduced. */
	public static function backfill_connect_marker() {
		if ( self::has_connect_marker() ) {
			return;
		}
		if ( get_option( 'trendq_connected' ) || get_option( 'trendq_wc_key_id' ) || is_array( get_option( self::DISCONNECT_CLEANUP_OPTION ) ) ) {
			self::mark_connect_initiated();
		}
	}

	/**
	 * Accept a service-provided wc-auth callback only on the TrendQ API host.
	 *
	 * @param mixed  $value    Callback URL returned by the TrendQ service.
	 * @param string $api_base Configured TrendQ API base URL.
	 * @return string Validated HTTPS URL, or an empty string when rejected.
	 */
	public static function validate_callback_url( $value, $api_base ) {
		$expected = wp_parse_url( (string) $api_base );
		$parts    = is_string( $value ) ? wp_parse_url( $value ) : false;
		if (
			! is_array( $expected ) || ! is_array( $parts ) ||
			! isset( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) ||
			! isset( $expected['host'], $parts['host'] ) ||
			! hash_equals( strtolower( $expected['host'] ), strtolower( $parts['host'] ) ) ||
			isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] )
		) {
			return '';
		}

		return esc_url_raw( $value, array( 'https' ) );
	}

	/**
	 * Kick off the Connect flow: register a pending state with the TrendQ
	 * backend, then redirect the merchant to their own store's WooCommerce
	 * REST API authorize screen.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'trendq-for-woocommerce' ) );
		}
		check_admin_referer( 'trendq_connect' );

		// A previous disconnect must finish before a new wc-auth round trip can
		// begin. This prevents a delayed cleanup request from closing a freshly
		// reconnected store.
		$cleanup = self::finish_pending_disconnect_cleanup();
		if ( is_wp_error( $cleanup ) ) {
			TrendQ_Admin::stash_error( $cleanup->get_error_message() );
			wp_safe_redirect(
				add_query_arg(
					array( 'trendq_error' => '1' ),
					TrendQ_Admin::settings_page_url()
				)
			);
			exit;
		}

		$authorize_url = self::build_authorize_url();

		if ( is_wp_error( $authorize_url ) ) {
			TrendQ_Admin::stash_error( $authorize_url->get_error_message() );
			wp_safe_redirect(
				add_query_arg(
					array( 'trendq_error' => '1' ),
					TrendQ_Admin::settings_page_url()
				)
			);
			exit;
		}

		wp_safe_redirect( $authorize_url );
		exit;
	}

	/**
	 * Build the full `/wc-auth/v1/authorize` URL (served by WooCommerce on
	 * this same site) after registering the pending OAuth state with TrendQ.
	 *
	 * @return string|WP_Error
	 */
	public static function build_authorize_url() {
		$allow_local_http = 'local' === wp_get_environment_type()
			&& defined( 'TRENDQ_ALLOW_INSECURE_LOCAL' )
			&& TRENDQ_ALLOW_INSECURE_LOCAL;
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) && ! $allow_local_http ) {
			return new WP_Error(
				'trendq_https_required',
				__( 'TrendQ requires a public HTTPS WordPress site before it can connect.', 'trendq-for-woocommerce' )
			);
		}

		$api_base = TrendQ_Admin::get_api_base();
		if ( empty( $api_base ) ) {
			return new WP_Error( 'trendq_no_api_base', __( 'TrendQ API base URL is not configured.', 'trendq-for-woocommerce' ) );
		}

		$shop  = self::get_shop_domain();
		$nonce = wp_generate_password( 24, false, false );
		$state = self::sign_state( $shop, $nonce );

		// The prepare request below is the first data this site sends to TrendQ.
		self::mark_connect_initiated();

		$prepared = self::call_prepare( $shop, $state, $api_base );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$callback_url = isset( $prepared['callback_url'] )
			? self::validate_callback_url( $prepared['callback_url'], $api_base )
			: '';
		if ( '' === $callback_url ) {
			$callback_url = trailingslashit( $api_base ) . 'woocommerce-connect/callback?' . http_build_query(
				array(
					'shop'  => $shop,
					'state' => $state,
				)
			);
		}

		$return_url = add_query_arg( array( 'trendq_connected' => '1' ), TrendQ_Admin::dashboard_page_url() );

		$args = array(
			'app_name'     => 'TrendQ',
			'scope'        => 'read',
			'user_id'      => get_current_user_id(),
			'return_url'   => $return_url,
			'callback_url' => $callback_url,
		);

		return trailingslashit( home_url() ) . 'wc-auth/v1/authorize?' . http_build_query( $args );
	}

	/**
	 * Register the pending connect state with TrendQ before redirecting so
	 * `woocommerce-connect/callback` can validate the round trip and knows
	 * which `embed_site_token` to bind to the resulting store record.
	 *
	 * @return array|WP_Error Decoded JSON body on success.
	 */
	private static function call_prepare( $shop, $state, $api_base ) {
		$response = wp_remote_post(
			trailingslashit( $api_base ) . 'woocommerce-connect/prepare',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'shop'              => $shop,
						'state'             => $state,
						'site_token'        => get_option( 'trendq_site_token' ),
						'relay_secret'      => get_option( 'trendq_relay_secret' ),
						'site_url'          => untrailingslashit( home_url() ),
						'admin_url'         => untrailingslashit( admin_url() ),
						'rest_api_base_url' => untrailingslashit( rest_url( 'wc/v3' ) ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = ( is_array( $body ) && isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) && '' !== $body['error']['message'] )
				? sanitize_text_field( $body['error']['message'] )
				: __( 'Failed to start the TrendQ connection. Please try again.', 'trendq-for-woocommerce' );
			return new WP_Error( 'trendq_prepare_failed', $message );
		}

		return is_array( $body ) ? $body : array();
	}

	/**
	 * Sign the wc-auth `state` param as `base64url(nonce).base64url(hmac)`.
	 * The HMAC ties the state to this site's own secret; the backend does
	 * not need to re-verify the signature, only that the (shop, state) pair
	 * matches a row it stored during `call_prepare()`.
	 */
	public static function sign_state( $shop, $nonce ) {
		$secret    = (string) get_option( 'trendq_connect_secret' );
		$signature = hash_hmac( 'sha256', $shop . ':' . $nonce, $secret, true );

		return self::base64url_encode( $nonce ) . '.' . self::base64url_encode( $signature );
	}

	private static function base64url_encode( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'trendq-for-woocommerce' ) );
		}
		check_admin_referer( 'trendq_disconnect' );

		$pending = array(
			'version'        => 1,
			'shop'           => self::get_shop_domain(),
			'site_url'       => untrailingslashit( home_url() ),
			'site_token'     => (string) get_option( 'trendq_site_token' ),
			'key_id'         => absint( get_option( 'trendq_wc_key_id' ) ),
			'remote_pending' => true,
			'attempts'       => 0,
			'created_at'     => time(),
		);

		// Snapshot the lifecycle credential before local invalidation so backend
		// cleanup can retry without reopening a merchant session. The main option
		// is intentionally retained for a later authenticated uninstall.
		update_option( self::DISCONNECT_CLEANUP_OPTION, $pending, false );
		$pending = self::invalidate_local_connection( $pending );
		update_option( self::DISCONNECT_CLEANUP_OPTION, $pending, false );

		$cleanup       = self::finish_pending_disconnect_cleanup();
		$redirect_args = array( 'trendq_disconnected' => '1' );
		if ( is_wp_error( $cleanup ) ) {
			TrendQ_Admin::stash_error( $cleanup->get_error_message() );
			$redirect_args['trendq_error'] = '1';
		}

		wp_safe_redirect(
			add_query_arg( $redirect_args, TrendQ_Admin::settings_page_url() )
		);
		exit;
	}

	/**
	 * Immediately close every local access path for the current connection.
	 *
	 * @param array $pending Staged cleanup record containing the exact key ID.
	 * @return array Updated cleanup record.
	 */
	private static function invalidate_local_connection( $pending ) {
		$key_id = isset( $pending['key_id'] ) ? absint( $pending['key_id'] ) : 0;
		if ( $key_id && self::revoke_local_key( $key_id ) ) {
			$pending['key_id'] = 0;
		}

		delete_option( 'trendq_wc_key_id' );
		delete_option( 'trendq_connected' );
		delete_option( 'trendq_connected_at' );

		// The lifecycle site token remains available only to server-side code so
		// a later uninstall can authenticate after a successful disconnect. The
		// connected flag above closes local session minting immediately, while a
		// successful backend disconnect increments session_version and clears the
		// stored Woo credentials. Relay/state secrets can be safely rotated now.
		update_option( 'trendq_relay_secret', wp_generate_password( 64, false, false ), false );
		update_option( 'trendq_connect_secret', wp_generate_password( 64, true, true ), false );

		return $pending;
	}

	/** Delete only the exact WooCommerce key ID recorded for this connection. */
	private static function revoke_local_key( $key_id ) {
		$key_id = absint( $key_id );
		if ( ! $key_id ) {
			return true;
		}

		global $wpdb;
		$deleted = $wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// Zero rows means the exact key was already absent, which is also safe.
		return false !== $deleted;
	}

	/**
	 * Authenticated plugin-to-backend connection lifecycle operation.
	 *
	 * A staged auth record is accepted only by the private disconnect cleanup
	 * path. All normal operations use the current per-site option.
	 *
	 * @param string     $operation Lifecycle operation.
	 * @param array|null $site_auth Optional staged site identity.
	 * @return array|WP_Error
	 */
	public static function call_connection_operation( $operation, $site_auth = null ) {
		$operation = sanitize_key( $operation );
		if ( 'status' === $operation && is_array( get_option( self::DISCONNECT_CLEANUP_OPTION ) ) ) {
			return new WP_Error(
				'trendq_disconnect_cleanup_pending',
				__( 'TrendQ is still finishing the previous disconnect.', 'trendq-for-woocommerce' ),
				array(
					'status'    => 409,
					'retryable' => true,
				)
			);
		}

		$payload = array(
			'shop'       => self::get_shop_domain(),
			'site_url'   => untrailingslashit( home_url() ),
			'site_token' => get_option( 'trendq_site_token' ),
		);
		if ( is_array( $site_auth ) ) {
			$payload = array(
				'shop'       => isset( $site_auth['shop'] ) ? (string) $site_auth['shop'] : '',
				'site_url'   => isset( $site_auth['site_url'] ) ? (string) $site_auth['site_url'] : '',
				'site_token' => isset( $site_auth['site_token'] ) ? (string) $site_auth['site_token'] : '',
			);
		}

		$response = wp_remote_post(
			trailingslashit( TrendQ_Admin::get_api_base() ) . 'woocommerce-connect/' . $operation,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			$response->add_data(
				array(
					'status'    => 0,
					'retryable' => true,
				),
				$response->get_error_code()
			);
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$message = ! empty( $body['error']['message'] ) ? $body['error']['message'] : __( 'TrendQ could not update the connection.', 'trendq-for-woocommerce' );
			return new WP_Error(
				'trendq_connection_operation_failed',
				sanitize_text_field( $message ),
				array(
					'status'    => absint( $code ),
					'retryable' => ! in_array( absint( $code ), array( 401, 404, 410 ), true ),
				)
			);
		}
		return is_array( $body ) ? $body : array();
	}

	/** Ensure a saved retry remains scheduled across ordinary page loads. */
	public static function maybe_schedule_disconnect_cleanup() {
		if ( is_array( get_option( self::DISCONNECT_CLEANUP_OPTION ) ) ) {
			self::schedule_disconnect_cleanup_retry();
		}
	}

	/** Action Scheduler/WP-Cron entry point for retryable backend cleanup. */
	public static function retry_disconnect_cleanup() {
		$cleanup = self::finish_pending_disconnect_cleanup();
		if ( is_wp_error( $cleanup ) ) {
			self::schedule_disconnect_cleanup_retry( true );
		}
	}

	/**
	 * Revoke any remaining exact local key and close the staged backend record.
	 *
	 * @return true|WP_Error
	 */
	private static function finish_pending_disconnect_cleanup() {
		$pending = get_option( self::DISCONNECT_CLEANUP_OPTION );
		if ( ! is_array( $pending ) ) {
			return true;
		}
		if ( ! self::acquire_disconnect_cleanup_lock() ) {
			return new WP_Error(
				'trendq_disconnect_cleanup_busy',
				__( 'TrendQ is still finishing the previous disconnect. Please retry in a moment.', 'trendq-for-woocommerce' ),
				array( 'retryable' => true )
			);
		}

		$last_error = null;
		$key_id     = isset( $pending['key_id'] ) ? absint( $pending['key_id'] ) : 0;
		if ( $key_id && self::revoke_local_key( $key_id ) ) {
			$pending['key_id'] = 0;
			$key_id            = 0;
		}

		if ( ! empty( $pending['remote_pending'] ) ) {
			$response = self::call_connection_operation( 'disconnect', $pending );
			if ( is_wp_error( $response ) ) {
				$error_data = $response->get_error_data();
				$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? absint( $error_data['status'] ) : 0;
				if ( in_array( $status, array( 401, 404, 410 ), true ) ) {
					// The staged token can no longer address a live connection.
					$pending['remote_pending'] = false;
				} else {
					$last_error = $response;
				}
			} else {
				$pending['remote_pending'] = false;
				if ( ! $key_id && ! empty( $response['revoke_key_id'] ) ) {
					$fallback_key_id = absint( $response['revoke_key_id'] );
					if ( $fallback_key_id && ! self::revoke_local_key( $fallback_key_id ) ) {
						$pending['key_id'] = $fallback_key_id;
					}
				}
			}
		}

		$pending['attempts']     = isset( $pending['attempts'] ) ? absint( $pending['attempts'] ) + 1 : 1;
		$pending['last_attempt'] = time();
		$pending['last_error']   = $last_error ? sanitize_text_field( $last_error->get_error_code() ) : '';
		$key_pending             = ! empty( $pending['key_id'] );
		$remote_pending          = ! empty( $pending['remote_pending'] );

		if ( ! $key_pending && ! $remote_pending ) {
			delete_option( self::DISCONNECT_CLEANUP_OPTION );
			self::release_disconnect_cleanup_lock();
			self::clear_disconnect_cleanup_schedule();
			return true;
		}

		update_option( self::DISCONNECT_CLEANUP_OPTION, $pending, false );
		self::release_disconnect_cleanup_lock();
		self::schedule_disconnect_cleanup_retry();

		if ( $key_pending ) {
			$message = __( 'TrendQ disconnected, but removal of its exact local WooCommerce API key is still retrying automatically.', 'trendq-for-woocommerce' );
		} else {
			$message = __( 'TrendQ access was revoked locally. Backend disconnect cleanup is pending and will retry automatically.', 'trendq-for-woocommerce' );
		}
		return new WP_Error(
			'trendq_disconnect_cleanup_pending',
			$message,
			array(
				'retryable'      => true,
				'key_pending'    => $key_pending,
				'remote_pending' => $remote_pending,
			)
		);
	}

	/** Serialize cleanup against reconnect so a stale request cannot win a race. */
	private static function acquire_disconnect_cleanup_lock() {
		$now = time();
		if ( add_option( self::DISCONNECT_CLEANUP_LOCK, $now, '', 'no' ) ) {
			return true;
		}

		$locked_at = absint( get_option( self::DISCONNECT_CLEANUP_LOCK ) );
		if ( $locked_at && ( $now - $locked_at ) < 2 * MINUTE_IN_SECONDS ) {
			return false;
		}

		delete_option( self::DISCONNECT_CLEANUP_LOCK );
		return add_option( self::DISCONNECT_CLEANUP_LOCK, $now, '', 'no' );
	}

	private static function release_disconnect_cleanup_lock() {
		delete_option( self::DISCONNECT_CLEANUP_LOCK );
	}

	/**
	 * Schedule one exponentially backed-off retry.
	 *
	 * @param bool $replace_running Whether to queue a successor to a running retry.
	 */
	private static function schedule_disconnect_cleanup_retry( $replace_running = false ) {
		$pending = get_option( self::DISCONNECT_CLEANUP_OPTION );
		if ( ! is_array( $pending ) ) {
			return;
		}

		$attempt = isset( $pending['attempts'] ) ? min( 10, absint( $pending['attempts'] ) ) : 0;
		$delay   = min( DAY_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** $attempt ) );
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( $replace_running || ! as_has_scheduled_action( self::DISCONNECT_RETRY_ACTION, array(), self::DISCONNECT_RETRY_GROUP ) ) {
				// A running action counts as scheduled, so its successor must bypass
				// that deduplication check. Other callers remain deduplicated.
				as_schedule_single_action( time() + $delay, self::DISCONNECT_RETRY_ACTION, array(), self::DISCONNECT_RETRY_GROUP, ! $replace_running );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::DISCONNECT_RETRY_ACTION ) ) {
			wp_schedule_single_event( time() + $delay, self::DISCONNECT_RETRY_ACTION );
		}
	}

	/** Remove any obsolete scheduled retry once cleanup is complete. */
	private static function clear_disconnect_cleanup_schedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DISCONNECT_RETRY_ACTION, array(), self::DISCONNECT_RETRY_GROUP );
		}
		wp_clear_scheduled_hook( self::DISCONNECT_RETRY_ACTION );
	}

	/**
	 * "Check Connection" button: independently confirms the TrendQ backend
	 * actually holds a store record for this site (not just that the local
	 * `return_url` redirect happened) by attempting to mint a session token.
	 */
	public static function ajax_check_connection() {
		check_ajax_referer( 'trendq_admin', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'trendq-for-woocommerce' ) ), 403 );
		}

		$api_base = TrendQ_Admin::get_api_base();
		if ( empty( $api_base ) ) {
			wp_send_json_error( array( 'message' => __( 'TrendQ API base URL is not configured.', 'trendq-for-woocommerce' ) ), 500 );
		}

		// A store that never started a connection has nothing to verify, so it
		// must not contact TrendQ at all.
		if ( ! self::has_connect_marker() ) {
			wp_send_json_success(
				array(
					'connected'         => false,
					'connection_status' => '',
				)
			);
		}

		$status    = self::call_connection_operation( 'status' );
		$connected = ! is_wp_error( $status ) && ! empty( $status['connected'] );

		if ( $connected ) {
			self::mark_connect_initiated();
			update_option( 'trendq_connected', 1 );
			update_option( 'trendq_connected_at', time() );
			if ( ! empty( $status['key_id'] ) ) {
				update_option( 'trendq_wc_key_id', absint( $status['key_id'] ), false );
			}
		} else {
			delete_option( 'trendq_connected' );
			delete_option( 'trendq_connected_at' );
		}

		if ( is_wp_error( $status ) ) {
			wp_send_json_error(
				array(
					'message'   => $status->get_error_message(),
					'connected' => false,
				)
			);
		}
		wp_send_json_success(
			array(
				'connected'         => $connected,
				'connection_status' => isset( $status['connection_status'] ) && is_scalar( $status['connection_status'] ) ? sanitize_key( $status['connection_status'] ) : '',
			)
		);
	}
}

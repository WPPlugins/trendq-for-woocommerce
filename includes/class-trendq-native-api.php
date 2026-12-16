<?php
/**
 * Capability-checked same-origin API gateway for the native TrendQ admin UI.
 *
 * Browser requests are restricted to an explicit merchant API allowlist. The
 * gateway mints the short-lived service token server-side, forwards only
 * validated fields, and never exposes WooCommerce or TrendQ credentials.
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Native_API {

	/** Register the authenticated WordPress Ajax endpoint. */
	public static function init() {
		add_action( 'wp_ajax_trendq_native_api', array( __CLASS__, 'ajax_request' ) );
	}

	/**
	 * Merchant API actions intentionally exposed to the native admin.
	 *
	 * @return string[]
	 */
	public static function allowed_actions() {
		return array(
			'get_store',
			'get_profile',
			'get_dashboard',
			'get_recommendations',
			'get_trends',
			'get_reports',
			'get_report',
			'get_sync_status',
			'get_billing',
			'start_scan',
			'update_settings',
			'update_recommendation_status',
			'export_store_data',
			'list_privacy_exports',
			'download_privacy_export',
			'delete_analysis_data',
			'stripe_create_checkout',
			'stripe_create_portal',
		);
	}

	/**
	 * Validate and forward a native admin API request.
	 */
	public static function ajax_request() {
		check_ajax_referer( 'trendq_admin', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'trendq-for-woocommerce' ) ), 403 );
		}

		$action = isset( $_POST['merchant_action'] ) && is_string( $_POST['merchant_action'] )
			? sanitize_key( wp_unslash( $_POST['merchant_action'] ) )
			: '';
		if ( ! in_array( $action, self::allowed_actions(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'This TrendQ operation is not available.', 'trendq-for-woocommerce' ) ), 400 );
		}

		// The JSON container cannot be text-sanitized without corrupting its
		// structure. It is decoded here, then every allowed field is sanitized by
		// sanitize_payload() before any value is used or forwarded.
		$raw_payload = isset( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '{}'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! is_string( $raw_payload ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid TrendQ request.', 'trendq-for-woocommerce' ) ), 400 );
		}
		$payload = json_decode( $raw_payload, true );
		if ( ! is_array( $payload ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid TrendQ request.', 'trendq-for-woocommerce' ) ), 400 );
		}

		$payload = self::sanitize_payload( $action, $payload );
		if ( is_wp_error( $payload ) ) {
			wp_send_json_error( array( 'message' => $payload->get_error_message() ), 400 );
		}

		$session = TrendQ_Session::request_token();
		if ( is_wp_error( $session ) ) {
			$status = self::error_status( $session, 502 );
			wp_send_json_error( array( 'message' => $session->get_error_message() ), $status );
		}

		$stripe_actions = self::stripe_billing_actions();
		$is_stripe      = isset( $stripe_actions[ $action ] );
		$endpoint       = $is_stripe ? 'stripe-billing' : 'merchant-app-api';
		$api_action     = $is_stripe ? $stripe_actions[ $action ] : $action;

		$request_body           = $payload;
		$request_body['action'] = $api_action;
		$body                   = self::backend_request( $endpoint, $session['token'], $request_body );
		if ( is_wp_error( $body ) ) {
			self::send_error( $body );
		}

		if ( $is_stripe ) {
			$billing_url = self::validate_stripe_billing_url(
				isset( $body['url'] ) ? $body['url'] : '',
				$api_action
			);
			if ( is_wp_error( $billing_url ) ) {
				self::send_error( $billing_url );
			}
			$body['url'] = $billing_url;
		} elseif ( 'download_privacy_export' === $action ) {
			$download_url = self::validate_privacy_download_url(
				isset( $body['download_url'] ) ? $body['download_url'] : ''
			);
			if ( is_wp_error( $download_url ) ) {
				self::send_error( $download_url );
			}
			$body['download_url'] = $download_url;
		}

		wp_send_json_success( $body );
	}

	/**
	 * Sanitize the payload for one allowlisted action.
	 *
	 * @param string $action  Merchant API action.
	 * @param array  $payload Untrusted browser payload.
	 * @return array|WP_Error
	 */
	public static function sanitize_payload( $action, $payload ) {
		switch ( $action ) {
			case 'get_store':
			case 'get_profile':
			case 'get_dashboard':
			case 'get_reports':
			case 'get_billing':
			case 'start_scan':
			case 'export_store_data':
			case 'list_privacy_exports':
				return array();

			case 'download_privacy_export':
				$export_id = self::uuid( isset( $payload['export_id'] ) ? $payload['export_id'] : '' );
				if ( ! $export_id ) {
					return new WP_Error( 'trendq_invalid_export', __( 'A valid privacy export is required.', 'trendq-for-woocommerce' ) );
				}
				return array( 'export_id' => $export_id );

			case 'delete_analysis_data':
				// The browser cannot weaken or alter the backend confirmation value.
				return array( 'confirm' => true );

			case 'stripe_create_checkout':
				return self::sanitize_stripe_checkout( $payload );

			case 'stripe_create_portal':
				return self::sanitize_stripe_portal( $payload );

			case 'get_report':
				$report_id = self::uuid( isset( $payload['report_id'] ) ? $payload['report_id'] : '' );
				if ( ! $report_id ) {
					return new WP_Error( 'trendq_invalid_report', __( 'A valid report is required.', 'trendq-for-woocommerce' ) );
				}
				return array( 'report_id' => $report_id );

			case 'get_sync_status':
				$clean = array();
				if ( ! empty( $payload['run_id'] ) ) {
					$run_id = self::uuid( $payload['run_id'] );
					if ( ! $run_id ) {
						return new WP_Error( 'trendq_invalid_run', __( 'A valid sync run is required.', 'trendq-for-woocommerce' ) );
					}
					$clean['run_id'] = $run_id;
				}
				return $clean;

			case 'get_recommendations':
				return self::sanitize_recommendation_query( $payload );

			case 'get_trends':
				$clean = array(
					'limit' => self::bounded_int( isset( $payload['limit'] ) ? $payload['limit'] : 25, 1, 50 ),
				);
				if ( ! empty( $payload['category'] ) && is_scalar( $payload['category'] ) ) {
					$clean['category'] = substr( sanitize_text_field( $payload['category'] ), 0, 80 );
				}
				return $clean;

			case 'update_recommendation_status':
				$recommendation_id = self::uuid( isset( $payload['recommendation_id'] ) ? $payload['recommendation_id'] : '' );
				$status            = isset( $payload['status'] ) && is_scalar( $payload['status'] ) ? sanitize_key( $payload['status'] ) : '';
				if ( ! $recommendation_id || ! in_array( $status, array( 'new', 'viewed', 'saved', 'actioned', 'dismissed' ), true ) ) {
					return new WP_Error( 'trendq_invalid_recommendation', __( 'The recommendation update is invalid.', 'trendq-for-woocommerce' ) );
				}
				return array(
					'recommendation_id' => $recommendation_id,
					'status'            => $status,
				);

			case 'update_settings':
				return self::sanitize_settings( $payload );
		}

		return new WP_Error( 'trendq_unknown_action', __( 'This TrendQ operation is not available.', 'trendq-for-woocommerce' ) );
	}

	/** Sanitize recommendation-list filters. */
	private static function sanitize_recommendation_query( $payload ) {
		$clean = array(
			'limit' => self::bounded_int( isset( $payload['limit'] ) ? $payload['limit'] : 50, 1, 50 ),
		);
		foreach ( array( 'open_only', 'preview_only' ) as $boolean_key ) {
			if ( array_key_exists( $boolean_key, $payload ) ) {
				$clean[ $boolean_key ] = true === $payload[ $boolean_key ];
			}
		}
		if ( ! empty( $payload['report_id'] ) ) {
			$report_id = self::uuid( $payload['report_id'] );
			if ( ! $report_id ) {
				return new WP_Error( 'trendq_invalid_report', __( 'A valid report is required.', 'trendq-for-woocommerce' ) );
			}
			$clean['report_id'] = $report_id;
		}
		foreach ( array( 'type', 'priority', 'status' ) as $key ) {
			if ( ! empty( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) ) {
				$clean[ $key ] = substr( sanitize_key( $payload[ $key ] ), 0, 40 );
			}
		}
		return $clean;
	}

	/** Sanitize the merchant-owned settings accepted by merchant-app-api. */
	private static function sanitize_settings( $payload ) {
		$clean      = array();
		$list_keys  = array( 'target_age_brackets', 'target_lifestyles', 'primary_market' );
		$text_keys  = array( 'target_customer', 'confirmed_customer' );
		$categories = array( 'top', 'bottom', 'dress', 'outerwear', 'shoe', 'bag', 'accessory' );

		foreach ( $list_keys as $key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$clean[ $key ] = self::text_list( $payload[ $key ] );
			}
		}
		if ( array_key_exists( 'main_categories', $payload ) ) {
			$clean['main_categories'] = array_values(
				array_intersect( self::slug_list( $payload['main_categories'] ), $categories )
			);
			if ( empty( $clean['main_categories'] ) ) {
				return new WP_Error( 'trendq_invalid_categories', __( 'Select at least one product category.', 'trendq-for-woocommerce' ) );
			}
		}
		foreach ( $text_keys as $key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$clean[ $key ] = is_scalar( $payload[ $key ] )
					? substr( sanitize_textarea_field( $payload[ $key ] ), 0, 1000 )
					: '';
			}
		}
		if ( array_key_exists( 'target_gender', $payload ) ) {
			$clean['target_gender'] = is_scalar( $payload['target_gender'] )
				? substr( sanitize_key( $payload['target_gender'] ), 0, 40 )
				: '';
		}
		if ( array_key_exists( 'lead_time_weeks', $payload ) ) {
			if ( null === $payload['lead_time_weeks'] || '' === $payload['lead_time_weeks'] ) {
				$clean['lead_time_weeks'] = null;
			} else {
				$lead_time = filter_var( $payload['lead_time_weeks'], FILTER_VALIDATE_INT );
				if ( false === $lead_time || $lead_time < 1 || $lead_time > 52 ) {
					return new WP_Error( 'trendq_invalid_lead_time', __( 'Lead time must be a whole number from 1 to 52.', 'trendq-for-woocommerce' ) );
				}
				$clean['lead_time_weeks'] = $lead_time;
			}
		}
		if ( array_key_exists( 'assume_no_incoming_inventory', $payload ) ) {
			$clean['assume_no_incoming_inventory'] = true === $payload['assume_no_incoming_inventory'];
		}

		return $clean;
	}

	/** Map local action names to the dedicated TrendQ Stripe router. */
	private static function stripe_billing_actions() {
		return array(
			'stripe_create_checkout' => 'create_checkout',
			'stripe_create_portal'   => 'create_portal',
		);
	}

	/** Validate the exact catalog plan and interval sent to Stripe Checkout. */
	private static function sanitize_stripe_checkout( $payload ) {
		$plan     = isset( $payload['plan'] ) && is_scalar( $payload['plan'] ) ? sanitize_key( $payload['plan'] ) : '';
		$interval = isset( $payload['interval'] ) && is_scalar( $payload['interval'] ) ? sanitize_key( $payload['interval'] ) : '';
		if ( ! in_array( $plan, array( 'starter', 'growth', 'scale', 'custom' ), true ) ) {
			return new WP_Error( 'trendq_invalid_stripe_plan', __( 'Select a valid TrendQ billing plan.', 'trendq-for-woocommerce' ) );
		}
		if ( ! in_array( $interval, array( 'month', 'year' ), true ) ) {
			return new WP_Error( 'trendq_invalid_stripe_interval', __( 'Select monthly or annual billing.', 'trendq-for-woocommerce' ) );
		}

		return array(
			'plan'     => $plan,
			'interval' => $interval,
		);
	}

	/** Validate an optional target plan for the Stripe Billing Portal. */
	private static function sanitize_stripe_portal( $payload ) {
		if ( empty( $payload['plan'] ) ) {
			return array();
		}
		$plan = is_scalar( $payload['plan'] ) ? sanitize_key( $payload['plan'] ) : '';
		if ( ! in_array( $plan, array( 'starter', 'growth', 'scale', 'custom' ), true ) ) {
			return new WP_Error( 'trendq_invalid_stripe_plan', __( 'Select a valid TrendQ billing plan.', 'trendq-for-woocommerce' ) );
		}
		return array( 'plan' => $plan );
	}

	/** Make one authenticated request to a fixed TrendQ Edge Function. */
	private static function backend_request( $endpoint, $token, $request_body, $extra_headers = array() ) {
		$headers  = array_merge(
			array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
			$extra_headers
		);
		$response = wp_remote_post(
			trailingslashit( TrendQ_Admin::get_api_base() ) . $endpoint,
			array(
				'timeout'             => 30,
				'limit_response_size' => 5 * MB_IN_BYTES,
				'headers'             => $headers,
				'body'                => wp_json_encode( $request_body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'trendq_backend_unavailable', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'trendq_invalid_backend_response',
				__( 'TrendQ returned an invalid response.', 'trendq-for-woocommerce' ),
				array( 'status' => 502 )
			);
		}
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'trendq_backend_error',
				self::remote_error_message( $body ),
				array(
					'status'      => $status >= 400 && $status <= 599 ? $status : 502,
					'remote_code' => isset( $body['code'] ) && is_scalar( $body['code'] ) ? sanitize_key( $body['code'] ) : '',
				)
			);
		}

		return $body;
	}

	/** Require HTTPS and Stripe's exact hosted billing domain. */
	private static function validate_stripe_billing_url( $value, $action ) {
		$expected_hosts = array(
			'create_checkout' => 'checkout.stripe.com',
			'create_portal'   => 'billing.stripe.com',
		);
		if ( ! is_string( $value ) || ! isset( $expected_hosts[ $action ] ) ) {
			return new WP_Error( 'trendq_invalid_stripe_url', __( 'TrendQ returned an invalid Stripe billing link.', 'trendq-for-woocommerce' ), array( 'status' => 502 ) );
		}
		$parts = wp_parse_url( $value );
		if (
			! is_array( $parts ) ||
			'https' !== ( isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '' ) ||
			! hash_equals( $expected_hosts[ $action ], isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '' ) ||
			isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] )
		) {
			return new WP_Error( 'trendq_invalid_stripe_url', __( 'TrendQ returned a billing link outside Stripe.', 'trendq-for-woocommerce' ), array( 'status' => 502 ) );
		}
		return esc_url_raw( $value, array( 'https' ) );
	}

	/** Validate a signed privacy artifact URL against the configured Supabase origin. */
	private static function validate_privacy_download_url( $value ) {
		$expected = wp_parse_url( TrendQ_Admin::get_api_base() );
		$parts    = is_string( $value ) ? wp_parse_url( $value ) : false;
		$path     = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '';
		if (
			! is_array( $expected ) || ! is_array( $parts ) ||
			'https' !== ( isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '' ) ||
			! isset( $expected['host'], $parts['host'] ) ||
			strtolower( $expected['host'] ) !== strtolower( $parts['host'] ) ||
			isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ||
			0 !== strpos( $path, '/storage/v1/object/sign/merchant-privacy-exports/' )
		) {
			return new WP_Error( 'trendq_invalid_export_url', __( 'TrendQ returned an invalid privacy export link.', 'trendq-for-woocommerce' ), array( 'status' => 502 ) );
		}
		return esc_url_raw( $value, array( 'https' ) );
	}

	/** Send a consistent WordPress JSON error while preserving safe status data. */
	private static function send_error( $error ) {
		$data = $error->get_error_data();
		wp_send_json_error(
			array(
				'message' => $error->get_error_message(),
				'code'    => is_array( $data ) && ! empty( $data['remote_code'] ) ? $data['remote_code'] : '',
			),
			self::error_status( $error, 502 )
		);
	}

	/** Return a unique, capped list of cleaned user-facing values. */
	private static function text_list( $values ) {
		if ( ! is_array( $values ) ) {
			return array();
		}
		$clean = array();
		foreach ( array_slice( $values, 0, 20 ) as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = substr( sanitize_text_field( $value ), 0, 80 );
			if ( '' !== $value ) {
				$clean[] = $value;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/** Return a unique, capped list of slugs. */
	private static function slug_list( $values ) {
		if ( ! is_array( $values ) ) {
			return array();
		}
		$clean = array();
		foreach ( array_slice( $values, 0, 20 ) as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = substr( sanitize_key( $value ), 0, 40 );
			if ( '' !== $value ) {
				$clean[] = $value;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/** Return a UUID, or an empty string when the value is not a UUID. */
	private static function uuid( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = strtolower( sanitize_text_field( $value ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $value )
			? $value
			: '';
	}

	/** Clamp an integer to a known API range. */
	private static function bounded_int( $value, $minimum, $maximum ) {
		$value = is_scalar( $value ) ? absint( $value ) : $minimum;
		return min( max( $value, $minimum ), $maximum );
	}

	/** Resolve a safe status code from WP_Error data. */
	private static function error_status( $error, $fallback ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? absint( $data['status'] ) : $fallback;
		return $status >= 400 && $status <= 599 ? $status : $fallback;
	}

	/** Extract a human-readable message without reflecting arbitrary markup. */
	private static function remote_error_message( $body ) {
		if ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
			return sanitize_text_field( $body['error'] );
		}
		if ( isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ) {
			return sanitize_text_field( $body['error']['message'] );
		}
		return __( 'TrendQ could not complete this request.', 'trendq-for-woocommerce' );
	}
}

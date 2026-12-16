<?php
/**
 * Server-side TrendQ merchant-session client.
 *
 * The short-lived merchant JWT is returned only to trusted plugin PHP. Native
 * admin JavaScript talks to WordPress through a nonce-protected same-origin
 * endpoint and never receives the JWT or the WooCommerce REST credentials.
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Session {

	/**
	 * Mint a short-lived TrendQ merchant token for this exact connected site.
	 *
	 * @return array{token:string,expires_in:int,commerce_admin_url:string}|WP_Error
	 */
	public static function request_token() {
		if ( ! get_option( 'trendq_connected' ) ) {
			return new WP_Error(
				'trendq_store_disconnected',
				__( 'This store is disconnected. Reconnect TrendQ before continuing.', 'trendq-for-woocommerce' ),
				array( 'status' => 409 )
			);
		}

		$api_base = TrendQ_Admin::get_api_base();
		if ( empty( $api_base ) ) {
			return new WP_Error(
				'trendq_no_api_base',
				__( 'TrendQ API base URL is not configured.', 'trendq-for-woocommerce' )
			);
		}

		$response = wp_remote_post(
			trailingslashit( $api_base ) . 'woocommerce-session',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'shop'        => TrendQ_Auth::get_shop_domain(),
						'site_url'    => untrailingslashit( home_url() ),
						// This per-site secret is never the WooCommerce consumer key.
						'store_token' => get_option( 'trendq_site_token' ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['token'] ) ) {
			$message = is_array( $body ) && ! empty( $body['error']['message'] ) && is_string( $body['error']['message'] )
				? sanitize_text_field( $body['error']['message'] )
				: __( 'Failed to create a TrendQ merchant session.', 'trendq-for-woocommerce' );
			return new WP_Error( 'trendq_session_failed', $message, array( 'status' => $code ? $code : 502 ) );
		}

		return array(
			'token'              => (string) $body['token'],
			'expires_in'         => isset( $body['expires_in'] ) ? absint( $body['expires_in'] ) : 300,
			'commerce_admin_url' => isset( $body['commerce_admin_url'] ) ? esc_url_raw( $body['commerce_admin_url'] ) : '',
		);
	}
}

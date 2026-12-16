<?php
/**
 * Fires when the plugin is deleted (not merely deactivated) via the WP
 * admin. Cleans up all options this plugin created; it never stores any
 * WooCommerce customer data, so there is nothing else to remove.
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Cancel only TrendQ's exact Action Scheduler hook/group. Do not cancel any
// work queued by WooCommerce or another extension.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'trendq_deliver_woo_event', array(), 'trendq-woocommerce' );
	as_unschedule_all_actions( 'trendq_retry_disconnect_cleanup', array(), 'trendq-woocommerce' );
}
wp_clear_scheduled_hook( 'trendq_retry_disconnect_cleanup' );

$trendq_api_base = defined( 'TRENDQ_API_BASE' )
	? TRENDQ_API_BASE
	: 'https://vibwaentmvjvfvozmjsi.supabase.co/functions/v1';

// Contact TrendQ only when an administrator previously started a connection.
// A store that never connected sent nothing to TrendQ, so there is nothing to
// delete remotely and no request is made.
$trendq_contacted = get_option( 'trendq_connect_initiated' )
	|| get_option( 'trendq_connected' )
	|| absint( get_option( 'trendq_wc_key_id' ) ) > 0
	|| is_array( get_option( 'trendq_disconnect_cleanup' ) );

if ( $trendq_contacted ) {
	$trendq_uninstall_response = wp_remote_post(
		trailingslashit( $trendq_api_base ) . 'woocommerce-connect/uninstall',
		array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'shop'       => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'site_url'   => untrailingslashit( home_url() ),
					'site_token' => get_option( 'trendq_site_token' ),
				)
			),
		)
	);
}

// Always revoke the exact local read-only key and erase local secrets, even if
// the remote deletion request is unavailable. Plugin deletion cannot offer a
// later retry, and leaving the Woo key active would preserve remote access.
$trendq_wc_key_id = absint( get_option( 'trendq_wc_key_id' ) );
if ( $trendq_wc_key_id > 0 ) {
	global $wpdb;
	$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact WooCommerce API key cleanup during uninstall; no cacheable query result exists.
		$wpdb->prefix . 'woocommerce_api_keys',
		array( 'key_id' => $trendq_wc_key_id ),
		array( '%d' )
	);
}

$trendq_options = array(
	'trendq_app_url',
	'trendq_api_base',
	'trendq_connect_initiated',
	'trendq_connect_secret',
	'trendq_site_token',
	'trendq_connected',
	'trendq_connected_at',
	'trendq_disconnect_cleanup',
	'trendq_disconnect_cleanup_lock',
	'trendq_relay_secret',
	'trendq_wc_key_id',
);

foreach ( $trendq_options as $trendq_option ) {
	delete_option( $trendq_option );
}

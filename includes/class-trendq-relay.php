<?php
/** Metadata-only WooCommerce event relay. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Relay {
	const ACTION = 'trendq_deliver_woo_event';
	const GROUP  = 'trendq-woocommerce';

	public static function init() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'product_created' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product_updated' ) );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'variation_created' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'variation_updated' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'product_trashed' ) );
		add_action( 'untrash_post', array( __CLASS__, 'product_restored' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'product_deleted' ) );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'order_created' ) );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'order_updated' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ) );
		add_action( 'woocommerce_refund_created', array( __CLASS__, 'order_refunded' ), 10, 2 );
		add_action( self::ACTION, array( __CLASS__, 'deliver' ), 10, 2 );
	}

	public static function product_created( $id ) {
		self::enqueue( 'product.created', $id ); }
	public static function product_updated( $id ) {
		self::enqueue( 'product.updated', $id ); }
	public static function variation_created( $id ) {
		self::variation_event( 'product.created', $id ); }
	public static function variation_updated( $id ) {
		self::variation_event( 'product.updated', $id ); }
	public static function order_created( $id ) {
		self::enqueue( 'order.created', $id ); }
	public static function order_updated( $id ) {
		self::enqueue( 'order.updated', $id ); }
	public static function order_status_changed( $id ) {
		self::enqueue( 'order.status', $id ); }
	public static function order_refunded( $refund_id, $args ) {
		$order_id = isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0;
		self::enqueue( 'order.refunded', $order_id );
	}

	private static function product_event( $topic, $id ) {
		$post_type = get_post_type( $id );
		if ( 'product' === $post_type ) {
			self::enqueue( $topic, $id );
		} elseif ( 'product_variation' === $post_type ) {
			self::variation_event( $topic, $id );
		}
	}
	private static function variation_event( $topic, $id ) {
		$parent_id = wp_get_post_parent_id( $id );
		if ( $parent_id > 0 ) {
			self::enqueue( $topic, $parent_id );
		}
	}
	public static function product_trashed( $id ) {
		self::product_event( 'product.trashed', $id ); }
	public static function product_restored( $id ) {
		self::product_event( 'product.restored', $id ); }
	public static function product_deleted( $id ) {
		self::product_event( 'product.deleted', $id ); }

	private static function enqueue( $topic, $resource_id ) {
		if ( ! get_option( 'trendq_connected' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$event = array(
			'event_id'    => wp_generate_uuid4(),
			'topic'       => (string) $topic,
			'resource_id' => absint( $resource_id ),
			'occurred_at' => gmdate( 'c' ),
		);
		as_enqueue_async_action( self::ACTION, array( $event, 0 ), self::GROUP, false );
	}

	public static function deliver( $event, $attempt = 0 ) {
		$secret = (string) get_option( 'trendq_relay_secret' );
		if ( ! $secret || ! get_option( 'trendq_connected' ) ) {
			return;
		}
		$body      = wp_json_encode( $event );
		$signature = base64_encode( hash_hmac( 'sha256', $body, $secret, true ) );
		$response  = wp_remote_post(
			trailingslashit( TrendQ_Admin::get_api_base() ) . 'woocommerce-webhooks',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'       => 'application/json',
					'X-TrendQ-Site-URL'  => untrailingslashit( home_url() ),
					'X-TrendQ-Signature' => $signature,
				),
				'body'    => $body,
			)
		);
		$code      = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return;
		}
		if ( $attempt < 5 && function_exists( 'as_schedule_single_action' ) ) {
			$delay = min( HOUR_IN_SECONDS, 30 * ( 2 ** $attempt ) );
			as_schedule_single_action( time() + $delay, self::ACTION, array( $event, $attempt + 1 ), self::GROUP, false );
		}
	}
}

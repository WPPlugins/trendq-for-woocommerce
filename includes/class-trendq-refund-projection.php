<?php
/** Privacy-minimized WooCommerce refund response projection. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes only the original order-line ID and refunded quantity needed for
 * demand reconciliation. Woo stores that relationship in private line-item
 * metadata; keeping the lookup inside WordPress prevents arbitrary metadata
 * from crossing the REST boundary.
 */
class TrendQ_Refund_Projection {
	const FIELD = 'trendq_line_items';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
	}

	public static function register_field() {
		register_rest_field(
			'shop_order_refund',
			self::FIELD,
			array(
				'get_callback' => array( __CLASS__, 'get_line_items' ),
				'schema'       => array(
					'description' => __( 'Privacy-minimized line allocations for TrendQ demand reconciliation.', 'trendq-for-woocommerce' ),
					'type'        => 'array',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'original_item_id' => array(
								'type'     => 'integer',
								'readonly' => true,
							),
							'quantity'         => array(
								'type'     => 'integer',
								'readonly' => true,
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Build the projection for an already-authorized Woo refund response.
	 *
	 * @param array $response_data Prepared refund response.
	 * @return array<int, array{original_item_id:int, quantity:int}>
	 */
	public static function get_line_items( $response_data ) {
		$refund_id = isset( $response_data['id'] ) ? absint( $response_data['id'] ) : 0;
		$refund    = $refund_id ? wc_get_order( $refund_id ) : false;
		if ( ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
			return array();
		}

		$projected = array();
		foreach ( $refund->get_items( 'line_item' ) as $item ) {
			$original_item_id = absint( $item->get_meta( '_refunded_item_id', true ) );
			$quantity         = absint( $item->get_quantity() );
			if ( ! $original_item_id || ! $quantity ) {
				continue;
			}
			$projected[] = array(
				'original_item_id' => $original_item_id,
				'quantity'         => $quantity,
			);
		}

		return $projected;
	}
}

<?php
/** Privacy-minimized WooCommerce order analytics response projection. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes only the order-line and refund identifiers required for TrendQ's
 * demand analytics. WooCommerce 11 only prepares core `line_items` when the
 * exact top-level field is requested, which would also expose arbitrary line
 * metadata. This plugin-owned field keeps that data inside WordPress.
 */
class TrendQ_Order_Projection {
	const FIELD = 'trendq_order_analytics';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
	}

	public static function register_field() {
		register_rest_field(
			'shop_order',
			self::FIELD,
			array(
				'get_callback' => array( __CLASS__, 'get_order_analytics' ),
				'schema'       => array(
					'description'          => __(
						'Privacy-minimized order analytics for TrendQ demand reconciliation.',
						'trendq-for-woocommerce'
					),
					'type'                 => 'object',
					'context'              => array( 'view', 'edit' ),
					'readonly'             => true,
					'additionalProperties' => false,
					'properties'           => array(
						'line_items' => array(
							'type'     => 'array',
							'readonly' => true,
							'items'    => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'id'           => array(
										'type'     => 'integer',
										'readonly' => true,
									),
									'product_id'   => array(
										'type'     => 'integer',
										'readonly' => true,
									),
									'variation_id' => array(
										'type'     => 'integer',
										'readonly' => true,
									),
									'quantity'     => array(
										'type'     => 'integer',
										'readonly' => true,
									),
									'price'        => array(
										'type'     => 'string',
										'readonly' => true,
									),
									'total'        => array(
										'type'     => 'string',
										'readonly' => true,
									),
								),
							),
						),
						'refund_ids' => array(
							'type'     => 'array',
							'readonly' => true,
							'items'    => array(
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
	 * Build the projection for an already-authorized Woo order response.
	 *
	 * @param array           $response_data Prepared order response.
	 * @param string          $field_name    Registered REST field name.
	 * @param WP_REST_Request $request       Current REST request.
	 * @return array{
	 *     line_items:array<int, array{
	 *         id:int, product_id:int, variation_id:int, quantity:int, price:string, total:string
	 *     }>,
	 *     refund_ids:array<int, int>
	 * }
	 */
	public static function get_order_analytics( $response_data, $field_name = '', $request = null ) {
		if ( $field_name && self::FIELD !== $field_name ) {
			return array(
				'line_items' => array(),
				'refund_ids' => array(),
			);
		}
		$order_id = isset( $response_data['id'] ) ? absint( $response_data['id'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
			return array(
				'line_items' => array(),
				'refund_ids' => array(),
			);
		}

		$decimals = wc_get_price_decimals();
		if ( $request instanceof WP_REST_Request && null !== $request->get_param( 'dp' ) ) {
			$decimals = absint( $request->get_param( 'dp' ) );
		}

		$line_items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity     = (int) $item->get_quantity();
			$subtotal     = $item->get_subtotal();
			$total        = wc_format_decimal( $item->get_total(), $decimals );
			$price        = $quantity
				? wc_format_decimal( (float) $subtotal / $quantity, $decimals )
				: wc_format_decimal( 0, $decimals );
			$line_items[] = array(
				'id'           => absint( $item->get_id() ),
				'product_id'   => absint( $item->get_product_id() ),
				'variation_id' => absint( $item->get_variation_id() ),
				'quantity'     => $quantity,
				'price'        => $price,
				'total'        => $total,
			);
		}

		$refund_ids = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refund_id = absint( $refund->get_id() );
			if ( $refund_id ) {
				$refund_ids[] = $refund_id;
			}
		}

		return array(
			'line_items' => $line_items,
			'refund_ids' => $refund_ids,
		);
	}
}

<?php
/**
 * WordPress core privacy tools integration (Export/Erase Personal Data).
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
	}

	/** Offer suggested privacy-policy text under Settings > Privacy. */
	public static function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'TrendQ for WooCommerce does not send customer names, postal addresses, email addresses, or payment details to TrendQ. If your store is connected to TrendQ, consider adding the text below to your privacy policy.', 'trendq-for-woocommerce' ) . '</p>';
		$content .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'trendq-for-woocommerce' ) . '</strong> ' . esc_html__( 'We use TrendQ, a merchandising analytics service operated by CognaLabs Studio and hosted on Supabase. TrendQ receives our product catalog and inventory data, and order information limited to order IDs, status, currency, totals, dates, and the products, quantities, and prices on each order line. TrendQ privacy policy: https://trendq.app/privacy', 'trendq-for-woocommerce' ) . '</p>';

		wp_add_privacy_policy_content( __( 'TrendQ for WooCommerce', 'trendq-for-woocommerce' ), wp_kses_post( $content ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['trendq-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'TrendQ for WooCommerce', 'trendq-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['trendq-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'TrendQ for WooCommerce', 'trendq-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * TrendQ never stores raw WooCommerce customer PII on this site — the
	 * plugin only holds a site-level connect secret and site token. Order
	 * and catalog data mirrored into the TrendQ backend for trend analysis
	 * is keyed by product/SKU, not customer identity. This exporter reports
	 * "nothing found" locally. It does not transmit the requester's email.
	 *
	 * @param string $email_address
	 * @param int    $page
	 * @return array{data: array, done: bool}
	 */
	public static function export_personal_data( $email_address, $page = 1 ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	/**
	 * See export_personal_data() — TrendQ retains no local customer PII to
	 * erase for this site, so this always reports "done" with an explanatory
	 * message rather than silently no-op'ing.
	 *
	 * @param string $email_address
	 * @param int    $page
	 * @return array
	 */
	public static function erase_personal_data( $email_address, $page = 1 ) {
		return array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(
				__( 'TrendQ for WooCommerce does not store customer personal data on this site. No local action was necessary.', 'trendq-for-woocommerce' ),
			),
			'done'           => true,
		);
	}
}

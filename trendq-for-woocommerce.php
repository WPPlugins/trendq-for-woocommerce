<?php
/**
 * Plugin Name:       TrendQ for WooCommerce
 * Description:       Connect your WooCommerce store to TrendQ for AI-powered trend intelligence, demand forecasting, and merchandising recommendations.
 * Version:           1.4.3
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            CognaLabs Studio
 * Author URI:        https://trendq.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trendq-for-woocommerce
 * WC requires at least: 10.8
 * WC tested up to:      11.3
 * Requires Plugins:  woocommerce
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Disallow direct access.
}

define( 'TRENDQ_WC_VERSION', '1.4.3' );
define( 'TRENDQ_WC_PLUGIN_FILE', __FILE__ );
define( 'TRENDQ_WC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRENDQ_WC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TRENDQ_WC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Baked-in API endpoint for merchants. Override only for local development.
if ( ! defined( 'TRENDQ_API_BASE' ) ) {
	define( 'TRENDQ_API_BASE', 'https://vibwaentmvjvfvozmjsi.supabase.co/functions/v1' );
}

/**
 * True when WooCommerce is active on this site (single site or network-activated).
 *
 * @return bool
 */
function trendq_wc_is_woocommerce_active() {
	$active_plugins = get_option( 'active_plugins', array() );

	if ( in_array( 'woocommerce/woocommerce.php', $active_plugins, true ) ) {
		return true;
	}

	if ( is_multisite() ) {
		$network_plugins = get_site_option( 'active_sitewide_plugins', array() );
		if ( array_key_exists( 'woocommerce/woocommerce.php', $network_plugins ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Activation hook: require WooCommerce, then provision the per-site secrets
 * used to sign the wc-auth `state` param and to authenticate the admin-ajax
 * session bridge without ever exposing the WooCommerce REST consumer key.
 */
function trendq_wc_activate() {
	if ( is_multisite() ) {
		deactivate_plugins( TRENDQ_WC_PLUGIN_BASENAME );
		wp_die( esc_html__( 'TrendQ does not support WordPress multisite or network activation.', 'trendq-for-woocommerce' ) );
	}
	if ( ! trendq_wc_is_woocommerce_active() ) {
		deactivate_plugins( TRENDQ_WC_PLUGIN_BASENAME );
		wp_die(
			esc_html__( 'TrendQ for WooCommerce requires WooCommerce to be installed and active. Please install/activate WooCommerce first, then reactivate this plugin.', 'trendq-for-woocommerce' ),
			esc_html__( 'Plugin dependency check', 'trendq-for-woocommerce' ),
			array( 'back_link' => true )
		);
	}
	if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '10.8', '<' ) ) {
		deactivate_plugins( TRENDQ_WC_PLUGIN_BASENAME );
		wp_die(
			esc_html__( 'TrendQ requires WooCommerce 10.8 or newer. Update WooCommerce, then reactivate TrendQ.', 'trendq-for-woocommerce' ),
			esc_html__( 'WooCommerce version check', 'trendq-for-woocommerce' ),
			array( 'back_link' => true )
		);
	}

	trendq_wc_ensure_runtime_secrets();
}
register_activation_hook( __FILE__, 'trendq_wc_activate' );

/**
 * Stop only TrendQ's queued relay and disconnect-retry work on deactivation.
 *
 * Action Scheduler is provided by WooCommerce. Passing both the exact hook and
 * group prevents this cleanup from cancelling work owned by other extensions.
 */
function trendq_wc_deactivate() {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'trendq_deliver_woo_event', array(), 'trendq-woocommerce' );
		as_unschedule_all_actions( 'trendq_retry_disconnect_cleanup', array(), 'trendq-woocommerce' );
	}
	wp_clear_scheduled_hook( 'trendq_retry_disconnect_cleanup' );
}
register_deactivation_hook( __FILE__, 'trendq_wc_deactivate' );

/** Provision secrets added by upgrades as well as by first activation. */
function trendq_wc_ensure_runtime_secrets() {
	if ( ! get_option( 'trendq_connect_secret' ) ) {
		update_option( 'trendq_connect_secret', wp_generate_password( 64, true, true ), false );
	}
	if ( ! get_option( 'trendq_site_token' ) ) {
		update_option( 'trendq_site_token', wp_generate_password( 48, false, false ), false );
	}
	if ( ! get_option( 'trendq_relay_secret' ) ) {
		update_option( 'trendq_relay_secret', wp_generate_password( 64, false, false ), false );
	}
}

/**
 * Admin notice shown when WooCommerce is missing/deactivated after our
 * plugin was already active (e.g. WooCommerce got deactivated separately).
 */
function trendq_wc_missing_woocommerce_notice() {
	$screen = get_current_screen();
	if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id || trendq_wc_is_woocommerce_active() ) {
		return;
	}

	echo '<div class="notice notice-error"><p>' .
		esc_html__( 'TrendQ for WooCommerce requires WooCommerce. Install and activate WooCommerce, or deactivate TrendQ if you no longer need it.', 'trendq-for-woocommerce' ) .
		'</p></div>';
}

/**
 * Bootstrap the plugin once all plugins are loaded, so WooCommerce (and its
 * capabilities/constants) are guaranteed to be available.
 */
function trendq_wc_init() {
	trendq_wc_ensure_runtime_secrets();
	if ( ! trendq_wc_is_woocommerce_active() ) {
		add_action( 'admin_notices', 'trendq_wc_missing_woocommerce_notice' );
		return;
	}

	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-admin.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-auth.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-session.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-native-api.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-privacy.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-relay.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-order-projection.php';
	require_once TRENDQ_WC_PLUGIN_DIR . 'includes/class-trendq-refund-projection.php';

	TrendQ_Admin::init();
	TrendQ_Auth::init();
	TrendQ_Native_API::init();
	TrendQ_Privacy::init();
	TrendQ_Relay::init();
	TrendQ_Order_Projection::init();
	TrendQ_Refund_Projection::init();
}
add_action( 'plugins_loaded', 'trendq_wc_init' );

/**
 * Declare High-Performance Order Storage (HPOS) compatibility. TrendQ never
 * reads/writes WooCommerce order data directly through legacy post meta, so
 * it is compatible regardless of which order storage backend is active.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				TRENDQ_WC_PLUGIN_FILE,
				true
			);
		}
	}
);

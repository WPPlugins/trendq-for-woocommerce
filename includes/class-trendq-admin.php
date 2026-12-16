<?php
/**
 * Native WordPress and WooCommerce admin pages for TrendQ.
 *
 * TrendQ exposes one WooCommerce submenu and groups its working areas in
 * local tabs. Page data is loaded through the authenticated native API
 * gateway; no remote code or framed admin application is rendered.
 *
 * @package TrendQ_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrendQ_Admin {

	const MENU_PARENT     = 'woocommerce';
	const MENU_SLUG       = 'trendq-for-woocommerce';
	const HIDDEN_PARENT   = 'admin.php';
	const CONNECTION_SLUG = 'trendq-for-woocommerce-connection';
	/** @deprecated Use CONNECTION_SLUG. Kept so old bookmarks land on Connection. */
	const SETTINGS_SLUG = 'trendq-for-woocommerce-settings';

	/**
	 * Native page definitions, kept behind one WooCommerce submenu.
	 *
	 * @return array<string, array{label:string,path:string,title:string}>
	 */
	public static function admin_pages() {
		return array(
			self::MENU_SLUG                  => array(
				'label' => __( 'Home', 'trendq-for-woocommerce' ),
				'path'  => 'dashboard',
				'title' => __( 'Home', 'trendq-for-woocommerce' ),
			),
			'trendq-for-woocommerce-plan'    => array(
				'label' => __( 'Plan', 'trendq-for-woocommerce' ),
				'path'  => 'plan',
				'title' => __( 'Plan', 'trendq-for-woocommerce' ),
			),
			'trendq-for-woocommerce-trends'  => array(
				'label' => __( 'Trends', 'trendq-for-woocommerce' ),
				'path'  => 'trends',
				'title' => __( 'Trends', 'trendq-for-woocommerce' ),
			),
			'trendq-for-woocommerce-history' => array(
				'label' => __( 'History', 'trendq-for-woocommerce' ),
				'path'  => 'history',
				'title' => __( 'History', 'trendq-for-woocommerce' ),
			),
			'trendq-for-woocommerce-app'     => array(
				'label' => __( 'Settings', 'trendq-for-woocommerce' ),
				'path'  => 'settings',
				'title' => __( 'Settings', 'trendq-for-woocommerce' ),
			),
			'trendq-for-woocommerce-plans'   => array(
				'label' => __( 'Plans & pricing', 'trendq-for-woocommerce' ),
				'path'  => 'plans',
				'title' => __( 'Plans & pricing', 'trendq-for-woocommerce' ),
			),
		);
	}

	/** Register plugin hooks. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_mark_connected' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_legacy_settings_slug' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'admin_body_class' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
	}

	/** Add a scoped body class for the local admin layout. */
	public static function admin_body_class( $classes ) {
		return self::is_trendq_admin_page( self::current_page_slug() )
			? $classes . ' trendq-native-admin'
			: $classes;
	}

	/** Register one visible WooCommerce entry and capability-checked deep links. */
	public static function register_menu() {
		$hooks = array();

		$hooks[ self::MENU_SLUG ] = add_submenu_page(
			self::MENU_PARENT,
			__( 'TrendQ', 'trendq-for-woocommerce' ),
			__( 'TrendQ', 'trendq-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( __CLASS__, 'render_native_page' )
		);

		foreach ( self::admin_pages() as $slug => $page ) {
			if ( self::MENU_SLUG === $slug ) {
				continue;
			}
			$hooks[ $slug ] = add_submenu_page(
				self::HIDDEN_PARENT,
				$page['title'],
				$page['label'],
				'manage_woocommerce',
				$slug,
				array( __CLASS__, 'render_native_page' )
			);
		}

		$hooks[ self::CONNECTION_SLUG ] = add_submenu_page(
			self::HIDDEN_PARENT,
			__( 'Connection', 'trendq-for-woocommerce' ),
			__( 'Connection', 'trendq-for-woocommerce' ),
			'manage_woocommerce',
			self::CONNECTION_SLUG,
			array( __CLASS__, 'render_connection_page' )
		);

		// Let WordPress complete its capability check before redirecting a legacy
		// Settings bookmark to the native Connection tab.
		$hooks[ self::SETTINGS_SLUG ] = add_submenu_page(
			self::HIDDEN_PARENT,
			__( 'Connection', 'trendq-for-woocommerce' ),
			__( 'Connection', 'trendq-for-woocommerce' ),
			'manage_woocommerce',
			self::SETTINGS_SLUG,
			array( __CLASS__, 'render_connection_page' )
		);

		self::connect_pages_to_woo_admin( $hooks );
	}

	/**
	 * Attach native PHP screens to WooCommerce Admin's public PageController.
	 *
	 * @param array<string, string|false> $hooks Page hook suffixes.
	 */
	private static function connect_pages_to_woo_admin( $hooks ) {
		if ( ! function_exists( 'wc_admin_connect_page' ) ) {
			return;
		}

		foreach ( self::admin_pages() as $slug => $page ) {
			if ( empty( $hooks[ $slug ] ) ) {
				continue;
			}
			wc_admin_connect_page(
				array(
					'id'        => 'trendq-' . $page['path'],
					'screen_id' => $hooks[ $slug ],
					'title'     => array( __( 'TrendQ', 'trendq-for-woocommerce' ), $page['title'] ),
					'path'      => add_query_arg( 'page', $slug, 'admin.php' ),
				)
			);
		}

		if ( ! empty( $hooks[ self::CONNECTION_SLUG ] ) ) {
			wc_admin_connect_page(
				array(
					'id'        => 'trendq-connection',
					'screen_id' => $hooks[ self::CONNECTION_SLUG ],
					'title'     => array( __( 'TrendQ', 'trendq-for-woocommerce' ), __( 'Connection', 'trendq-for-woocommerce' ) ),
					'path'      => add_query_arg( 'page', self::CONNECTION_SLUG, 'admin.php' ),
				)
			);
		}
	}

	/** Resolve the TrendQ backend functions base URL. */
	public static function get_api_base() {
		return untrailingslashit( apply_filters( 'trendq_api_base_url', TRENDQ_API_BASE ) );
	}

	/** Return the native Connection URL. */
	public static function settings_page_url() {
		return admin_url( 'admin.php?page=' . self::CONNECTION_SLUG );
	}

	/** Return the native Home URL. */
	public static function dashboard_page_url() {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG );
	}

	/** Read the current plugin page slug. */
	public static function current_page_slug() {
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** Redirect the removed legacy Settings page to Connection. */
	public static function redirect_legacy_settings_slug() {
		if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( self::SETTINGS_SLUG !== self::current_page_slug() ) {
			return;
		}
		wp_safe_redirect( self::settings_page_url() );
		exit;
	}

	/**
	 * Verify the server-side Woo connection after wc-auth returns.
	 *
	 * The return query is only a prompt. Backend status remains the source of
	 * truth, so a forged query parameter cannot mark a store connected.
	 */
	public static function maybe_mark_connected() {
		if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) || empty( $_GET['trendq_connected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! self::is_trendq_admin_page( self::current_page_slug() ) ) {
			return;
		}
		// A store that never started a connection must not contact TrendQ, even
		// when the return query parameter is present.
		if ( ! TrendQ_Auth::has_connect_marker() ) {
			return;
		}

		$status = TrendQ_Auth::call_connection_operation( 'status' );
		if ( is_wp_error( $status ) || empty( $status['connected'] ) ) {
			delete_option( 'trendq_connected' );
			delete_option( 'trendq_connected_at' );
			return;
		}
		TrendQ_Auth::mark_connect_initiated();
		update_option( 'trendq_connected', 1 );
		update_option( 'trendq_connected_at', time() );
		if ( ! empty( $status['key_id'] ) ) {
			update_option( 'trendq_wc_key_id', absint( $status['key_id'] ), false );
		}
	}

	/** Return whether a slug belongs to a capability-checked TrendQ page. */
	public static function is_trendq_admin_page( $slug ) {
		if ( self::CONNECTION_SLUG === $slug || self::SETTINGS_SLUG === $slug ) {
			return true;
		}
		return isset( self::admin_pages()[ $slug ] );
	}

	/** Render connection lifecycle notices only inside TrendQ screens. */
	public static function render_notices() {
		if ( ! self::is_trendq_admin_page( self::current_page_slug() ) ) {
			return;
		}

		if ( ! empty( $_GET['trendq_connected'] ) && get_option( 'trendq_connected' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' .
				esc_html__( 'TrendQ connected successfully.', 'trendq-for-woocommerce' ) .
				'</p></div>';
		}
		if ( ! empty( $_GET['trendq_disconnected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-warning is-dismissible"><p>' .
				esc_html__( 'TrendQ disconnected.', 'trendq-for-woocommerce' ) .
				'</p></div>';
		}
		if ( ! empty( $_GET['trendq_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			// The query parameter is only a flag. The text comes from a short-lived
			// record stored for this administrator, never from the URL.
			$transient = self::error_transient_key();
			$message   = get_transient( $transient );
			delete_transient( $transient );
			if ( ! is_string( $message ) || '' === $message ) {
				$message = __( 'TrendQ could not complete the connection request. Please try again.', 'trendq-for-woocommerce' );
			}
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/** Per-administrator key for the pending lifecycle error message. */
	private static function error_transient_key() {
		return 'trendq_admin_error_' . get_current_user_id();
	}

	/**
	 * Hold one lifecycle error for this administrator's next TrendQ screen.
	 *
	 * @param mixed $message Error text produced locally or by the TrendQ service.
	 */
	public static function stash_error( $message ) {
		$message = is_string( $message ) ? mb_substr( sanitize_text_field( $message ), 0, 300 ) : '';
		if ( '' !== $message ) {
			set_transient( self::error_transient_key(), $message, 5 * MINUTE_IN_SECONDS );
		}
	}

	/** Enqueue only local assets and a non-secret same-origin API configuration. */
	public static function enqueue_assets() {
		$slug = self::current_page_slug();
		if ( ! self::is_trendq_admin_page( $slug ) ) {
			return;
		}

		wp_enqueue_style( 'trendq-admin', TRENDQ_WC_PLUGIN_URL . 'assets/admin.css', array(), TRENDQ_WC_VERSION );
		wp_enqueue_script( 'trendq-admin', TRENDQ_WC_PLUGIN_URL . 'assets/admin.js', array(), TRENDQ_WC_VERSION, true );

		$pages        = array();
		$current_view = 'connection';
		foreach ( self::admin_pages() as $page_slug => $page ) {
			$pages[ $page['path'] ] = admin_url( 'admin.php?page=' . $page_slug );
			if ( $slug === $page_slug ) {
				$current_view = $page['path'];
			}
		}
		$pages['connection'] = self::settings_page_url();
		$api_parts           = wp_parse_url( self::get_api_base() );
		$api_origin          = is_array( $api_parts ) && isset( $api_parts['scheme'], $api_parts['host'] )
			? strtolower( $api_parts['scheme'] ) . '://' . strtolower( $api_parts['host'] )
			: '';

		wp_localize_script(
			'trendq-admin',
			'TrendQAdmin',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'trendq_admin' ),
				'connected'      => (bool) get_option( 'trendq_connected' ),
				'currentView'    => $current_view,
				'pages'          => $pages,
				'editProductUrl' => admin_url( 'post.php' ),
				'pluginsUrl'     => admin_url( 'plugins.php' ),
				'apiOrigin'      => $api_origin,
			)
		);
	}

	/** Render the shared native tabs. */
	private static function render_tabs( $active_slug ) {
		?>
		<nav class="nav-tab-wrapper trendq-tabs" aria-label="<?php esc_attr_e( 'TrendQ sections', 'trendq-for-woocommerce' ); ?>">
			<?php foreach ( self::admin_pages() as $slug => $page ) : ?>
				<a
					class="nav-tab <?php echo $active_slug === $slug ? 'nav-tab-active' : ''; ?>"
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"
					<?php echo $active_slug === $slug ? 'aria-current="page"' : ''; ?>
				>
					<?php echo esc_html( $page['label'] ); ?>
				</a>
			<?php endforeach; ?>
			<a
				class="nav-tab <?php echo self::CONNECTION_SLUG === $active_slug ? 'nav-tab-active' : ''; ?>"
				href="<?php echo esc_url( self::settings_page_url() ); ?>"
				<?php echo self::CONNECTION_SLUG === $active_slug ? 'aria-current="page"' : ''; ?>
			>
				<?php esc_html_e( 'Connection', 'trendq-for-woocommerce' ); ?>
			</a>
		</nav>
		<?php
	}

	/** Render a native API-backed working area. */
	public static function render_native_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$slug  = self::current_page_slug();
		$pages = self::admin_pages();
		$page  = isset( $pages[ $slug ] ) ? $pages[ $slug ] : $pages[ self::MENU_SLUG ];
		?>
		<div class="wrap trendq-wrap">
			<header class="trendq-page-header">
				<div>
					<h1><?php esc_html_e( 'TrendQ', 'trendq-for-woocommerce' ); ?></h1>
					<p><?php echo esc_html( $page['title'] ); ?></p>
				</div>
				<span class="trendq-readonly-badge"><?php esc_html_e( 'Read-only WooCommerce access', 'trendq-for-woocommerce' ); ?></span>
			</header>

			<?php self::render_tabs( $slug ); ?>

			<?php if ( ! get_option( 'trendq_connected' ) ) : ?>
				<div class="trendq-panel trendq-connect-card">
					<h2><?php esc_html_e( 'Connect your store', 'trendq-for-woocommerce' ); ?></h2>
					<p>
						<?php esc_html_e( 'Approve read-only access so TrendQ can analyze products, inventory, and order-line demand without changing your store.', 'trendq-for-woocommerce' ); ?>
					</p>
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=trendq_connect' ), 'trendq_connect' ) ); ?>">
						<?php esc_html_e( 'Connect to TrendQ', 'trendq-for-woocommerce' ); ?>
					</a>
				</div>
			<?php else : ?>
				<div
					id="trendq-native-app"
					class="trendq-native-app"
					data-view="<?php echo esc_attr( $page['path'] ); ?>"
					aria-live="polite"
				>
					<div class="trendq-loading" role="status">
						<span class="spinner is-active" aria-hidden="true"></span>
						<?php esc_html_e( 'Loading TrendQ…', 'trendq-for-woocommerce' ); ?>
					</div>
				</div>
				<noscript>
					<div class="notice notice-error inline"><p><?php esc_html_e( 'TrendQ requires JavaScript in WordPress Admin.', 'trendq-for-woocommerce' ); ?></p></div>
				</noscript>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Render native connection lifecycle controls. */
	public static function render_connection_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$connected = (bool) get_option( 'trendq_connected' );
		?>
		<div class="wrap trendq-wrap">
			<header class="trendq-page-header">
				<div>
					<h1><?php esc_html_e( 'TrendQ', 'trendq-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Connection', 'trendq-for-woocommerce' ); ?></p>
				</div>
				<span class="trendq-readonly-badge"><?php esc_html_e( 'Read-only WooCommerce access', 'trendq-for-woocommerce' ); ?></span>
			</header>

			<?php self::render_tabs( self::CONNECTION_SLUG ); ?>

			<section class="trendq-panel trendq-connection-panel" aria-labelledby="trendq-connection-heading">
				<h2 id="trendq-connection-heading"><?php esc_html_e( 'Store connection', 'trendq-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Connect once so TrendQ can read your catalog and order-line demand. No API keys or backend URLs need to be pasted into WordPress.', 'trendq-for-woocommerce' ); ?></p>
				<p>
					<strong><?php esc_html_e( 'Status:', 'trendq-for-woocommerce' ); ?></strong>
					<?php if ( $connected ) : ?>
						<span class="trendq-status trendq-status--connected"><?php esc_html_e( 'Connected', 'trendq-for-woocommerce' ); ?></span>
					<?php else : ?>
						<span class="trendq-status trendq-status--disconnected"><?php esc_html_e( 'Not connected', 'trendq-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</p>

				<div class="trendq-actions">
					<?php if ( $connected ) : ?>
						<a
							class="button"
							href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=trendq_disconnect' ), 'trendq_disconnect' ) ); ?>"
							data-trendq-confirm="<?php echo esc_attr__( 'Disconnect TrendQ? Syncs will stop and the exact read-only WooCommerce API key will be revoked.', 'trendq-for-woocommerce' ); ?>"
						>
							<?php esc_html_e( 'Disconnect', 'trendq-for-woocommerce' ); ?>
						</a>
					<?php else : ?>
						<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=trendq_connect' ), 'trendq_connect' ) ); ?>">
							<?php esc_html_e( 'Connect to TrendQ', 'trendq-for-woocommerce' ); ?>
						</a>
					<?php endif; ?>
					<button type="button" class="button" id="trendq-check-connection">
						<?php esc_html_e( 'Check Connection', 'trendq-for-woocommerce' ); ?>
					</button>
				</div>

				<p class="description">
					<?php esc_html_e( 'Disconnecting revokes TrendQ access and stops future syncs. Existing analysis and billing records remain until separately deleted or cancelled.', 'trendq-for-woocommerce' ); ?>
				</p>
			</section>

			<section class="trendq-panel" aria-labelledby="trendq-external-services-heading">
				<h2 id="trendq-external-services-heading"><?php esc_html_e( 'External services and privacy', 'trendq-for-woocommerce' ); ?></h2>
				<p>
					<?php
					esc_html_e(
						'Connecting authorizes TrendQ and its Supabase-hosted backend to process limited store, catalog, inventory, and order-line demand data. The plugin does not send customer names, addresses, email addresses, or payment data.',
						'trendq-for-woocommerce'
					);
					?>
				</p>
				<p>
					<?php
					esc_html_e(
						'TrendQ is a hosted subscription service. When you choose a plan, the plugin requests a secure Stripe Checkout or Billing Portal link from TrendQ. Payment details are entered directly on Stripe and are not sent through or stored by this WordPress plugin.',
						'trendq-for-woocommerce'
					);
					?>
				</p>
				<ul>
					<li>
						<a href="<?php echo esc_url( 'https://trendq.app/privacy' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'TrendQ privacy policy', 'trendq-for-woocommerce' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( 'https://trendq.app/terms' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'TrendQ terms', 'trendq-for-woocommerce' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( 'https://trendq.app/support' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'TrendQ support', 'trendq-for-woocommerce' ); ?></a>
					</li>
					<li>
						<a href="<?php echo esc_url( 'https://supabase.com/privacy' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Supabase privacy policy', 'trendq-for-woocommerce' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( 'https://supabase.com/terms' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Supabase terms', 'trendq-for-woocommerce' ); ?></a>
					</li>
					<li>
						<a href="<?php echo esc_url( 'https://stripe.com/privacy' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Stripe privacy policy', 'trendq-for-woocommerce' ); ?></a>
						&middot;
						<a href="<?php echo esc_url( 'https://stripe.com/legal/consumer' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Stripe terms', 'trendq-for-woocommerce' ); ?></a>
					</li>
				</ul>
			</section>
		</div>
		<?php
	}
}

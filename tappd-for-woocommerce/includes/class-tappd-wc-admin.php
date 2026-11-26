<?php
/**
 * wp-admin: notices, plugin links, status/billing panels, customer import.
 *
 * Billing: WooCommerce merchants pay Tappd directly through Tappd's Stripe
 * checkout at app.tappd.io. The plugin never takes payments; it only reflects
 * the subscription state the API reports and links to the Tappd billing page.
 *
 * @package Tappd_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Tappd_WC_Admin {

	const SYNC_ACTION    = 'tappd_wc_sync_customers';
	const DISMISS_ACTION = 'tappd_wc_dismiss_connect';
	const DISMISS_META   = 'tappd_wc_dismissed_connect';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'plugin_action_links_' . plugin_basename( TAPPD_WC_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_' . self::SYNC_ACTION, array( __CLASS__, 'handle_sync' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Settings URL.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=integration&section=tappd' );
	}

	/**
	 * Tappd sign-up URL.
	 *
	 * @return string
	 */
	public static function register_url() {
		return add_query_arg(
			array(
				'utm_source'   => 'woocommerce',
				'utm_medium'   => 'plugin',
				'utm_campaign' => 'connect',
			),
			Tappd_WC_Plugin::DASHBOARD_URL . '/register'
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::settings_url() ), esc_html__( 'Settings', 'tappd-for-woocommerce' ) )
		);
		return $links;
	}

	/**
	 * Whether we are on our own settings screen.
	 *
	 * @return bool
	 */
	private static function on_settings_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		return isset( $_GET['page'], $_GET['section'] ) && 'wc-settings' === $_GET['page'] && 'tappd' === $_GET['section'];
	}

	/**
	 * Admin notices, shown only on the Plugins screen and on our own settings screen.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen     = get_current_screen();
		$on_plugins = $screen && 'plugins' === $screen->id;
		$on_ours    = self::on_settings_screen();
		if ( ! $on_plugins && ! $on_ours ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect.
		$sync_flag = isset( $_GET['tappd_sync'] ) ? sanitize_key( wp_unslash( $_GET['tappd_sync'] ) ) : '';
		if ( $on_ours && 'started' === $sync_flag ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Customer import started. It runs in the background; refresh this page to see progress.', 'tappd-for-woocommerce' ) . '</p></div>';
		} elseif ( $on_ours && 'failed' === $sync_flag ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Could not start the customer import. Check that the App ID is saved.', 'tappd-for-woocommerce' ) . '</p></div>';
		}

		if ( ! tappd_wc()->is_connected() ) {
			// One setup reminder on the Plugins screen, until the user dismisses it.
			if ( ! $on_plugins || get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
				return;
			}
			printf(
				'<div class="notice notice-info"><p><strong>%s</strong> %s <a href="%s">%s</a> &nbsp;|&nbsp; <a href="%s">%s</a></p></div>',
				esc_html__( 'Tappd for WooCommerce:', 'tappd-for-woocommerce' ),
				esc_html__( 'add your Tappd App ID to start syncing customers and orders.', 'tappd-for-woocommerce' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Connect Tappd', 'tappd-for-woocommerce' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION ) ),
				esc_html__( 'Dismiss', 'tappd-for-woocommerce' )
			);
			return;
		}

		$status = Tappd_WC_API_Client::account_status();
		if ( ! $status ) {
			return;
		}

		if ( 'subscription' === $status['type'] ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s %s <a href="%s" target="_blank" rel="noopener">%s</a></p></div>',
				esc_html__( 'Tappd:', 'tappd-for-woocommerce' ),
				esc_html__( 'your Tappd subscription is not active, so store events are being rejected.', 'tappd-for-woocommerce' ),
				esc_html( 'TRIAL_EXPIRED' === $status['code'] ? __( 'Your trial has ended.', 'tappd-for-woocommerce' ) : '' ),
				esc_url( Tappd_WC_Plugin::DASHBOARD_URL ),
				esc_html__( 'Manage billing in Tappd', 'tappd-for-woocommerce' )
			);
		} elseif ( 'invalid_app_id' === $status['type'] ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'Tappd:', 'tappd-for-woocommerce' ),
				esc_html__( 'the App ID was rejected. The app may have been deleted in Tappd.', 'tappd-for-woocommerce' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Update App ID', 'tappd-for-woocommerce' )
			);
		}
	}

	/**
	 * Panels under the settings form.
	 */
	public static function render_panels() {
		$connected = tappd_wc()->is_connected();
		$status    = Tappd_WC_API_Client::account_status();
		$sync      = Tappd_WC_Customer_Sync::state();
		?>
		<h2><?php esc_html_e( 'Status', 'tappd-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Connection', 'tappd-for-woocommerce' ); ?></th>
				<td>
					<?php
					if ( ! $connected ) {
						echo '<span style="color:#996800">&#9679;</span> ' . esc_html__( 'Not connected', 'tappd-for-woocommerce' );
					} elseif ( $status && 'subscription' === $status['type'] ) {
						echo '<span style="color:#d63638">&#9679;</span> ' . esc_html__( 'Connected, but the Tappd subscription is inactive', 'tappd-for-woocommerce' );
					} elseif ( $status && 'invalid_app_id' === $status['type'] ) {
						echo '<span style="color:#d63638">&#9679;</span> ' . esc_html__( 'App ID rejected', 'tappd-for-woocommerce' );
					} else {
						echo '<span style="color:#00a32a">&#9679;</span> ' . esc_html__( 'Connected', 'tappd-for-woocommerce' );
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Billing', 'tappd-for-woocommerce' ); ?></th>
				<td>
					<p><?php esc_html_e( 'Your Tappd plan is billed by Tappd through Stripe. Plans, invoices and payment methods are managed in Tappd under Settings → Billing. Nothing is charged through WordPress or WooCommerce.', 'tappd-for-woocommerce' ); ?></p>
					<p>
						<a class="button" href="<?php echo esc_url( Tappd_WC_Plugin::DASHBOARD_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage plan and billing', 'tappd-for-woocommerce' ); ?></a>
						<?php if ( ! $connected ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( self::register_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a Tappd account', 'tappd-for-woocommerce' ); ?></a>
						<?php endif; ?>
					</p>
				</td>
			</tr>
			<?php if ( $connected ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Import existing customers', 'tappd-for-woocommerce' ); ?></th>
				<td>
					<p><?php esc_html_e( 'Creates Tappd profiles for every registered customer, with order count, total spent and last order date. Past orders are not replayed as events.', 'tappd-for-woocommerce' ); ?></p>
					<?php if ( ! empty( $sync['status'] ) ) : ?>
						<p><em>
						<?php
						printf(
							/* translators: 1: status, 2: processed, 3: total */
							esc_html__( 'Last import: %1$s (%2$d of %3$d customers).', 'tappd-for-woocommerce' ),
							esc_html( 'done' === $sync['status'] ? __( 'finished', 'tappd-for-woocommerce' ) : __( 'running', 'tappd-for-woocommerce' ) ),
							(int) $sync['processed'],
							(int) $sync['total']
						);
						?>
						</em></p>
					<?php endif; ?>
					<p>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SYNC_ACTION ), self::SYNC_ACTION ) ); ?>">
							<?php esc_html_e( 'Import customers', 'tappd-for-woocommerce' ); ?>
						</a>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Troubleshooting', 'tappd-for-woocommerce' ); ?></th>
				<td>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=tappd' ) ); ?>"><?php esc_html_e( 'Queued and failed deliveries', 'tappd-for-woocommerce' ); ?></a>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=tappd' ) ); ?>"><?php esc_html_e( 'Logs', 'tappd-for-woocommerce' ); ?></a>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * admin-post handler: start the customer import.
	 */
	public static function handle_sync() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tappd-for-woocommerce' ), 403 );
		}
		check_admin_referer( self::SYNC_ACTION );

		$started = tappd_wc()->is_connected() && Tappd_WC_Customer_Sync::start();
		wp_safe_redirect( add_query_arg( 'tappd_sync', $started ? 'started' : 'failed', self::settings_url() ) );
		exit;
	}

	/**
	 * admin-post handler: hide the setup reminder for this user.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tappd-for-woocommerce' ), 403 );
		}
		check_admin_referer( self::DISMISS_ACTION );

		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}
}

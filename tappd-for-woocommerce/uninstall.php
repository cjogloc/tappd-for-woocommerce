<?php
/**
 * Remove plugin data on uninstall. Data already sent to Tappd stays in your Tappd workspace.
 *
 * @package Tappd_WC
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_tappd_settings' );
delete_option( 'tappd_wc_account_status' );
delete_option( 'tappd_wc_sync_state' );
delete_option( 'tappd_wc_connected_at' );
delete_metadata( 'user', 0, 'tappd_wc_dismissed_connect', '', true );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'tappd-wc' );
}

global $wpdb;
// Abandoned-checkout and cart-recovery transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_tappd_wc_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_tappd_wc_' ) . '%',
		$wpdb->esc_like( '_site_transient_tappd_wc_' ) . '%',
		$wpdb->esc_like( '_site_transient_timeout_tappd_wc_' ) . '%'
	)
);

// Order meta (_tappd_*) is kept on purpose: it is tiny, and it stops a reinstall from re-sending old orders.

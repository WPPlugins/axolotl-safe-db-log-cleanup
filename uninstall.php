<?php
/**
 * Uninstall: remove this plugin's own options, transients and cron event.
 *
 * Nothing in the tables of other plugins is touched here.
 *
 * @package axolotl-safe-db-log-cleanup
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes options, transients and the scheduled event.
 */
function axsdlc_uninstall_cleanup() {
	global $wpdb;

	delete_option( 'axsdlc_settings' );
	delete_option( 'axsdlc_results' );
	delete_transient( 'axsdlc_results' );
	wp_clear_scheduled_hook( 'axsdlc_cron' );

	// Preview results are stored per user (axsdlc_preview_{user ID}).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE '\_transient\_axsdlc\_preview\_%'
		    OR option_name LIKE '\_transient\_timeout\_axsdlc\_preview\_%'"
	);
}

axsdlc_uninstall_cleanup();

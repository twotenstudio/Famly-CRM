<?php
/**
 * Runs when the plugin is deleted. Enquiries are only removed when the
 * "delete all data" setting is ticked, so deleting the plugin by mistake
 * does not lose them.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$fcrm_settings = (array) get_option( 'fcrm_settings', array() );

if ( ! empty( $fcrm_settings['delete_on_remove'] ) ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fcrm_enquiries" ); // phpcs:ignore WordPress.DB
	delete_option( 'fcrm_settings' );
	delete_option( 'fcrm_db_version' );
	delete_option( 'fcrm_google_key' );
	delete_option( 'fcrm_google_accounts' );
	delete_transient( 'fcrm_google_token' );
	delete_transient( 'fcrm_tour_busy' );
	delete_site_transient( 'fcrm_remote_version' );
}

<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @link       http://eux.com.au
 * @since      1.0.0
 *
 * @package    Atria_Connector
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$atria_connector_options = array(
	'atria_connector_supabase_url',
	'atria_connector_supabase_publishable_key',
	'atria_connector_refresh_token',
	'atria_connector_access_token',
	'atria_connector_account_email',
	'atria_connector_rewrite_version',
	'atria_connector_account_settings',
	'atria_connector_sync_queue_db_version',
	'atria_connector_loyalty_logs_db_version',
	// Saved by an early 2.1.0 build.
	'atria_connector_api_token',
	'atria_connector_api_token_hash',
	'atria_connector_api_token_details',
);

foreach ( $atria_connector_options as $atria_connector_option ) {
	delete_option( $atria_connector_option );
}

delete_transient( 'atria_connector_account_settings_retry_wait' );

// The sync queue and loyalty log tables.
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}atria_connector_sync_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}atria_connector_loyalty_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'atria_connector_sync_queue_sweep', array(), 'atria-connector' );
}

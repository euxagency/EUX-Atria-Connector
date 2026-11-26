<?php
/**
 * Fired during plugin activation
 *
 * @link       http://eux.com.au
 * @since      1.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Fired during plugin activation.
 *
 * @since      1.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Activator {

	/**
	 * On activation.
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		update_option( Atria_Connector_Supabase::URL_OPTION, ATRIA_CONNECTOR_SUPABASE_URL );
		update_option( Atria_Connector_Supabase::KEY_OPTION, ATRIA_CONNECTOR_SUPABASE_PUBLISHABLE_KEY );

		// The sync queue table (activation runs before the plugin's classes are loaded).
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-sync-queue.php';
		Atria_Connector_Sync_Queue_DB_Store::install();

		// The loyalty log table.
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-loyalty-log.php';
		Atria_Connector_Loyalty_Log_DB_Store::install();

		// Resume scheduler if the site was connected before deactivated.
		if ( Atria_Connector_Supabase::is_connected() ) {
			Atria_Connector_Supabase::schedule_refresh();
		}
	}

	/**
	 * On deactivation.
	 *
	 * @since    1.0.0
	 */
	public static function deactivate() {
		Atria_Connector_Supabase::unschedule_refresh();

		// Rows stay in the table and are retried once the plugin is active again.
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-sync-queue.php';
		Atria_Connector_Sync_Queue::unschedule_sweep();
	}
}

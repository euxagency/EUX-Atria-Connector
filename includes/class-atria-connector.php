<?php
/**
 * The core plugin class
 *
 * @link       http://eux.com.au
 * @since      1.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Loads the plugin's dependencies and registers its hooks.
 *
 * @since      1.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector {

	/**
	 * Load the dependencies.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-logger.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-supabase.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-meta.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-sync-queue.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-loyalty-members.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-loyalty-log.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-orders.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-public.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-redeem.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-checkout.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-warmup.php';
		require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'admin/class-atria-connector-admin.php';
	}

	/**
	 * Register the hooks.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Scheduled token refresh every 55 minutes once connected.
		add_action( Atria_Connector_Supabase::REFRESH_HOOK, array( 'Atria_Connector_Supabase', 'refresh_session' ) );

		// Sync queue: orders and sign-ups that failed to send, retried every few minutes.
		// The table is created on activation, and updated here after a plugin update.
		add_action( 'admin_init', array( 'Atria_Connector_Sync_Queue_DB_Store', 'maybe_install' ) );
		Atria_Connector_Sync_Queue::register_hooks();

		// Loyalty log: the points history on the Loyalty page, and the REST API that adds to it.
		// The table is created on activation, and updated here after a plugin update.
		add_action( 'admin_init', array( 'Atria_Connector_Loyalty_Log_DB_Store', 'maybe_install' ) );
		Atria_Connector_Loyalty_Log::register_hooks();

		// Order status changes queue the customer sync.
		$orders = new Atria_Connector_Orders();
		$orders->register_hooks();

		// Loyalty form: My Account tab and shortcode.
		$loyalty = new Atria_Connector_Loyalty_Public();
		$loyalty->register_hooks();

		// "Join our loyalty program" checkbox at checkout (classic and block).
		$checkout = new Atria_Connector_Loyalty_Checkout( $loyalty );
		$checkout->register_hooks();

		// Loyalty credit at checkout (classic and block).
		$redeem = new Atria_Connector_Loyalty_Redeem();
		$redeem->register_hooks();

		// Background lookup of logged-in members, so checkout and the Loyalty page don't wait for Atria.
		$warmup = new Atria_Connector_Loyalty_Warmup();
		$warmup->register_hooks();

		// Not limited to is_admin(): the settings app calls REST routes.
		$admin = new Atria_Connector_Admin();
		$admin->register_hooks();
	}

	/**
	 * Load the plugin text domain for translation.
	 *
	 * @since    1.0.0
	 */
	public function load_textdomain() {
		$languages_dir = dirname( plugin_basename( ATRIA_CONNECTOR_PLUGIN_DIR . 'atria-connector.php' ) ) . '/languages/';
		load_plugin_textdomain( 'atria-connector', false, $languages_dir );
	}
}

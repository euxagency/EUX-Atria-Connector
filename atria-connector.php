<?php
/**
 * The plugin bootstrap file
 *
 * @link              http://eux.com.au
 * @since             1.0.0
 * @package           Atria_Connector
 *
 * @wordpress-plugin
 * Plugin Name:       Atria Connector
 * Plugin URI:        http://eux.com.au
 * Description:       Connects this WooCommerce store to Atria.
 * Version:           2.0.14
 * Author:            EUX
 * Author URI:        http://eux.com.au
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       atria-connector
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'ATRIA_CONNECTOR_VERSION', '2.0.14' );
define( 'ATRIA_CONNECTOR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ATRIA_CONNECTOR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ATRIA_CONNECTOR_OPTION_PREFIX', 'atria_connector_' );

/**
 * Supabase information.
 */
define( 'ATRIA_CONNECTOR_SUPABASE_URL', 'https://kjokcnffobgvwxvqolbm.supabase.co' );
define( 'ATRIA_CONNECTOR_SUPABASE_PUBLISHABLE_KEY', 'sb_publishable_tnCkaO0x7RXWMGjCpGQ7vw_BZTs8aKY' );

require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-activator.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector.php';

register_activation_hook( __FILE__, array( 'Atria_Connector_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Atria_Connector_Activator', 'deactivate' ) );

/**
 * Begins execution of the plugin.
 *
 * @since    1.0.0
 */
function run_atria_connector() {
	$plugin = new Atria_Connector();
	$plugin->run();
}
run_atria_connector();

<?php
/**
 * Plugin Name:       Axolotl Safe DB Log Cleanup
 * Description:       Safely clean up the log, session and temporary tables of other plugins (Solid Security, Action Scheduler, Rank Math, Post SMTP, Borlabs Cookie and more) – with a preview, a switch per table and a fixed catalogue of tables.
 * Version:           2.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            medienvirus
 * Author URI:        https://medienvirus.de/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       axolotl-safe-db-log-cleanup
 *
 * Part of the Axolotl Plugin Suite.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AXSDLC_VERSION', '2.0.2' );
define( 'AXSDLC_FILE', __FILE__ );
define( 'AXSDLC_DIR', plugin_dir_path( __FILE__ ) );
define( 'AXSDLC_URL', plugin_dir_url( __FILE__ ) );

require_once AXSDLC_DIR . 'includes/class-axsdlc-cleanup.php';

/**
 * Page of the optional premium add-on. Linked only on this plugin's own admin page,
 * hidden while the add-on is active. No tracking parameters.
 *
 * @return string
 */
function axsdlc_premium_url() {
	/**
	 * Filters the URL of the premium add-on page.
	 *
	 * @param string $url URL.
	 */
	return (string) apply_filters( 'axsdlc_premium_url', 'https://medienvirus.de/axolotl-safe-db-log-cleanup-premium/' );
}

register_activation_hook( AXSDLC_FILE, array( 'Axolotl_SDLC_Cleanup', 'activate' ) );
register_deactivation_hook( AXSDLC_FILE, array( 'Axolotl_SDLC_Cleanup', 'deactivate' ) );

Axolotl_SDLC_Cleanup::instance();

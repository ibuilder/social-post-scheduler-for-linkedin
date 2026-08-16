<?php
/**
 * Plugin Name:       Social Post Scheduler for LinkedIn
 * Description:       Automatically publishes scheduled WordPress posts to a LinkedIn organization page using the LinkedIn Posts API, with a durable retry queue, logging and diagnostics.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Matthew M. Emma
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       social-post-scheduler-for-linkedin
 * Domain Path:       /languages
 *
 * @package WPLS
 */

namespace WPLS;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';

/**
 * Minimum PHP version required to run this plugin.
 *
 * Kept in sync with the "Requires PHP" plugin header.
 */
const MIN_PHP = '7.4';

define( 'WPLS_VERSION', VERSION );
define( 'WPLS_PLUGIN_FILE', __FILE__ );
define( 'WPLS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPLS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPLS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Renders an admin notice when the host PHP version is too old.
 *
 * The plugin bails out before loading any of its own classes in that case, so
 * this deliberately uses no plugin infrastructure.
 *
 * @since 1.0.0
 *
 * @return void
 */
function render_php_version_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: 1: required PHP version, 2: current PHP version. */
				__( 'Social Post Scheduler for LinkedIn requires PHP %1$s or newer. This site is running PHP %2$s, so the plugin has not been loaded.', 'social-post-scheduler-for-linkedin' ),
				MIN_PHP,
				PHP_VERSION
			)
		)
	);
}

if ( version_compare( PHP_VERSION, MIN_PHP, '<' ) ) {
	add_action( 'admin_notices', __NAMESPACE__ . '\\render_php_version_notice' );

	return;
}

require_once WPLS_PLUGIN_DIR . 'src/Autoloader.php';

Autoloader::register();

register_activation_hook( __FILE__, array( Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Installer::class, 'deactivate' ) );

/**
 * Returns the shared plugin instance.
 *
 * @since 1.0.0
 *
 * @return Plugin The booted plugin container.
 */
function plugin(): Plugin {
	static $instance = null;

	if ( null === $instance ) {
		$instance = new Plugin();
	}

	return $instance;
}

plugin()->boot();

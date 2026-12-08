<?php
/**
 * Plugin Name:       WP Booking
 * Plugin URI:        https://example.com/wp-booking
 * Description:       Appointment and booking management for businesses: custom admin panel, availability calendar, booking CRUD, own REST API and automatic notifications.
 * Version:           0.2.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            WP Booking
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-booking
 * Domain Path:       /languages
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

define( 'WPB_VERSION', '0.2.0' );
define( 'WPB_FILE', __FILE__ );
define( 'WPB_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPB_URL', plugin_dir_url( __FILE__ ) );
define( 'WPB_BASENAME', plugin_basename( __FILE__ ) );
define( 'WPB_MIN_PHP', '7.4' );
define( 'WPB_MIN_WP', '6.5' );

/**
 * Abort with an admin notice when the host does not meet the runtime requirements.
 *
 * Runs before any plugin class is loaded, so it must not depend on the autoloader.
 *
 * @return bool True when the environment is supported.
 */
function wpb_check_requirements() {
	$errors = array();

	if ( version_compare( PHP_VERSION, WPB_MIN_PHP, '<' ) ) {
		$errors[] = sprintf(
			/* translators: 1: required PHP version, 2: current PHP version. */
			esc_html__( 'WP Booking requires PHP %1$s or higher. This server runs PHP %2$s.', 'wp-booking' ),
			esc_html( WPB_MIN_PHP ),
			esc_html( PHP_VERSION )
		);
	}

	if ( version_compare( get_bloginfo( 'version' ), WPB_MIN_WP, '<' ) ) {
		$errors[] = sprintf(
			/* translators: 1: required WordPress version, 2: current WordPress version. */
			esc_html__( 'WP Booking requires WordPress %1$s or higher. This site runs WordPress %2$s.', 'wp-booking' ),
			esc_html( WPB_MIN_WP ),
			esc_html( get_bloginfo( 'version' ) )
		);
	}

	if ( ! $errors ) {
		return true;
	}

	add_action(
		'admin_notices',
		static function () use ( $errors ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( implode( ' ', $errors ) ) );
		}
	);

	return false;
}

/**
 * Plugin bootstrap.
 *
 * Requirements are checked on activation only. A site that was working keeps working even if
 * the host is later downgraded, instead of failing in the middle of a request.
 */
if ( wpb_check_requirements() ) {
	require_once WPB_PATH . 'includes/class-wpb-autoloader.php';
	WPB_Autoloader::register();

	register_activation_hook( __FILE__, array( 'WPB_Activator', 'activate' ) );
	register_deactivation_hook( __FILE__, array( 'WPB_Activator', 'deactivate' ) );

	WPB_Plugin::instance()->boot();
}

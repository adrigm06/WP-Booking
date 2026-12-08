<?php
/**
 * Class autoloader.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps WPB_* class names to WordPress-style file names.
 *
 * WPB_Booking_Repository becomes includes/class-wpb-booking-repository.php, searched
 * inside the plugin's known source directories. Keeping the mapping explicit (instead
 * of a Composer PSR-4 tree) keeps the plugin installable as a plain folder with no
 * build step, which is a hard requirement for a plugin distributed as a ZIP.
 */
final class WPB_Autoloader {

	/**
	 * Directories searched, relative to the plugin root, in priority order.
	 *
	 * @var string[]
	 */
	private static $directories = array(
		'includes/',
		'includes/domain/',
		'includes/admin/',
		'includes/rest/',
	);

	/**
	 * Register the autoloader.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load one class file when it exists.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, 'WPB_' ) ) {
			return;
		}

		$filename = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

		foreach ( self::$directories as $directory ) {
			$path = WPB_PATH . $directory . $filename;

			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
}

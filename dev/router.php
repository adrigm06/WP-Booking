<?php
/**
 * Router for PHP's built-in server.
 *
 * Usage: php -S 127.0.0.1:8080 -t wp dev/router.php
 *
 * Existing files and directories are served by the built-in server itself (so the
 * WordPress admin keeps its real SCRIPT_NAME). Everything else is a pretty permalink
 * and is handed to WordPress's front controller.
 *
 * The plugin lives outside the WordPress folder and is linked into wp-content/plugins
 * with a Windows directory junction. realpath() resolves through the junction, so the
 * containment check has to accept both the WordPress root and the plugin source root;
 * otherwise every plugin asset (CSS, JS, images) is answered by WordPress as a 404.
 *
 * @package WP_Booking_Dev
 */

$wp_root     = realpath( dirname( __DIR__ ) . '/wp' );
$plugin_root = realpath( dirname( __DIR__ ) . '/plugin' );
$path        = parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH );
$path        = '/' . ltrim( urldecode( (string) $path ), '/' );

if ( '/' !== $path ) {
	$target = realpath( $wp_root . $path );

	$allowed = array_filter( array( $wp_root, $plugin_root ) );

	foreach ( $allowed as $root ) {
		if ( false !== $target && 0 === strpos( $target, $root ) && file_exists( $target ) ) {
			return false;
		}
	}
}

require $wp_root . '/index.php';
return true;

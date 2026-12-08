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
 * @package WP_Booking_Dev
 */

$wp_root = realpath( dirname( __DIR__ ) . '/wp' );
$path    = parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH );
$path    = '/' . ltrim( urldecode( (string) $path ), '/' );

if ( '/' !== $path ) {
	$target = realpath( $wp_root . $path );

	// Only serve paths that stay inside the WordPress root.
	if ( false !== $target && 0 === strpos( $target, $wp_root ) && file_exists( $target ) ) {
		return false;
	}
}

require $wp_root . '/index.php';
return true;

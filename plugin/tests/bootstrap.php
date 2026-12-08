<?php
/**
 * PHPUnit bootstrap for the WP Booking plugin.
 *
 * The suite runs against the real local WordPress install (same database, same active plugin)
 * instead of a WordPress test library: this project deliberately has no Composer install and no
 * separate test database, so loading `wp-load.php` is the only way to exercise the plugin as it
 * is actually wired.
 *
 * PHPUnit 11 derives the test class name from the file name (`test-datetime.php` would have to
 * contain a class named `test-datetime`), and the quality gate mandates `test-*.php` names, which
 * cannot be valid PHP class names. The per-file test methods therefore live in traits, and
 * TestCase.php composes them into the single class PHPUnit discovers.
 *
 * @package WP_Booking
 */

$wpb_tests_repo_root = dirname( dirname( __DIR__ ) );
$wpb_tests_wp_load  = $wpb_tests_repo_root . '/wp/wp-load.php';

if ( ! is_readable( $wpb_tests_wp_load ) ) {
	fwrite(
		STDERR,
		sprintf(
			"WP Booking test bootstrap: WordPress was not found at %s.\n" .
			"Run `dev/start.cmd` first, or copy the plugin tests into a repository that has the wp/ install.\n",
			$wpb_tests_wp_load
		)
	);
	exit( 1 );
}

// WP_DEBUG on: a notice or deprecation raised by the plugin is a test failure, not noise.
// WP_DEBUG_DISPLAY is left to wp-config.php: defining it here as well makes WordPress warn
// about a constant that is already defined, before any test has even run.
if ( ! defined( 'WP_DEBUG' ) ) {
	define( 'WP_DEBUG', true );
}

require_once $wpb_tests_wp_load;

if ( ! class_exists( 'WPB_Booking_Service' ) ) {
	fwrite(
		STDERR,
		"WP Booking test bootstrap: the wp-booking plugin is not loaded.\n" .
		"Activate it first: ./dev/wp.sh plugin activate wp-booking\n"
	);
	exit( 1 );
}

// The base class requires the trait files and declares the class PHPUnit runs.
require_once __DIR__ . '/TestCase.php';

/*
 * The suite is pinned to the site timezone the DST rules are defined for. This is also the
 * configured timezone of the dev site, so the run changes nothing in practice; the previous
 * value is restored on shutdown even if a test aborts.
 */
$GLOBALS['wpb_tests_timezone_backup'] = get_option( 'timezone_string', null );

update_option( 'timezone_string', 'Europe/Madrid' );

/*
 * Notifications are switched off for the duration of the suite and restored on shutdown.
 *
 * A booking write fires the notifier, which queues emails and immediately tries to send them.
 * In a test process there is no mail transport, so every booking would add `email_failed` audit
 * events and queue rows next to the domain events. The audit-trail rule counts domain events,
 * and the suite must not depend on the machine's mail configuration. Restoring the option on
 * shutdown keeps the dev site as it was even when a test aborts mid-run.
 */
$GLOBALS['wpb_tests_settings_backup'] = get_option( 'wpb_general_settings', null );

$wpb_tests_settings = get_option( 'wpb_general_settings', array() );

if ( ! is_array( $wpb_tests_settings ) ) {
	$wpb_tests_settings = array();
}

$wpb_tests_settings['notify_admin']     = 0;
$wpb_tests_settings['notify_customer']  = 0;
$wpb_tests_settings['reminder_enabled'] = 0;

update_option( 'wpb_general_settings', $wpb_tests_settings );

register_shutdown_function(
	static function () {
		$settings = $GLOBALS['wpb_tests_settings_backup'];

		if ( null === $settings ) {
			delete_option( 'wpb_general_settings' );
		} else {
			update_option( 'wpb_general_settings', $settings );
		}

		$timezone = $GLOBALS['wpb_tests_timezone_backup'];

		if ( null === $timezone ) {
			delete_option( 'timezone_string' );
		} else {
			update_option( 'timezone_string', $timezone );
		}
	}
);

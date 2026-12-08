<?php
/**
 * Uninstall routine.
 *
 * Runs only when the user deletes the plugin from the Plugins screen. Everything the plugin
 * created must disappear here: without this file, deleting a plugin silently leaves its tables,
 * options and scheduled events behind forever.
 *
 * @package WP_Booking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Options and transient created by this plugin.
$options = array(
	'wpb_general_settings',
	'wpb_db_version',
);

foreach ( $options as $option_name ) {
	delete_option( $option_name );
}

// Bookings, services and resources live in custom tables (created from 0.2.0 onwards).
// Dropping them here is deliberate: the user asked to delete the plugin, not to keep a copy.
$tables = array(
	'wpb_bookings',
	'wpb_services',
	'wpb_resources',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
}

// Scheduled events.
wp_clear_scheduled_hook( 'wpb_send_reminders' );

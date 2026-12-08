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
	'wpb_rewrite_version',
	'wpb_slot_lock_error',
	'wpb_webhook_url',
	'wpb_webhook_last_error',
);

foreach ( $options as $option_name ) {
	delete_option( $option_name );
}

// Bookings, services, resources, the audit trail, the opening hours, the date exceptions, the
// notification queue and the slot locks live in custom tables (created from 0.2.0 onwards).
// Dropping them here is deliberate: the user asked to delete the plugin, not to keep a copy.
$tables = array(
	'wpb_bookings',
	'wpb_services',
	'wpb_resources',
	'wpb_booking_events',
	'wpb_schedules',
	'wpb_exceptions',
	'wpb_notifications',
	'wpb_slot_locks',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
}

// Scheduled events.
wp_clear_scheduled_hook( 'wpb_send_reminders' );

/*
 * Capability. The plugin main file is not loaded during uninstall, so the class is not
 * autoloaded here: the removal is done inline on purpose.
 */
foreach ( wp_roles()->roles as $wpb_role_name => $wpb_role_data ) {
	$wpb_role = get_role( $wpb_role_name );

	if ( $wpb_role && $wpb_role->has_cap( 'manage_wpb_bookings' ) ) {
		$wpb_role->remove_cap( 'manage_wpb_bookings' );
	}
}

unset( $wpb_role_name, $wpb_role_data, $wpb_role );

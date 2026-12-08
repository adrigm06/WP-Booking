<?php
/**
 * Activation and deactivation routines.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the one-time setup a fresh install needs.
 *
 * Activation must be idempotent: a plugin activated, deactivated and activated again has to
 * land in the same state without duplicating rows, options or scheduled events.
 */
final class WPB_Activator {

	/**
	 * Activation hook callback.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$defaults = array(
			'wpb_general_settings' => array(
				'business_name'         => get_bloginfo( 'name' ),
				'admin_notification'    => 1,
				'customer_notification' => 1,
			),
		);

		foreach ( $defaults as $option_name => $value ) {
			if ( false === get_option( $option_name, false ) ) {
				add_option( $option_name, $value );
			}
		}

		WPB_Schema::install();
		WPB_Capabilities::grant();

		/*
		 * No rewrite flush here: at activation the init hook has already fired, so the rules this
		 * plugin adds on init are not registered yet and flushing would store a rule set without
		 * them. WPB_Plugin flushes once on wp_loaded instead.
		 */
		delete_option( 'wpb_rewrite_version' );
	}

	/**
	 * Deactivation hook callback.
	 *
	 * Only removes what the plugin itself schedules; stored data is kept because
	 * deactivation is not a decision to delete bookings.
	 *
	 * @return void
	 */
	public static function deactivate() {
		delete_option( 'wpb_rewrite_version' );
		flush_rewrite_rules();
	}
}

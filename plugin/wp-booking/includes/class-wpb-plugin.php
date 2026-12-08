<?php
/**
 * Plugin orchestrator.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin services into the WordPress hook system.
 *
 * Every subsystem (admin, REST, availability, notifications) is registered from here, so the
 * main plugin file stays a thin bootstrap and each feature has exactly one entry point.
 */
final class WPB_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var WPB_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the shared instance.
	 *
	 * @return WPB_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register hooks. Called once, on every request.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'plugins_loaded', array( 'WPB_Schema', 'maybe_upgrade' ) );
		add_action( 'rest_api_init', array( 'WPB_REST', 'register' ) );

		if ( is_admin() ) {
			( new WPB_Admin() )->register();
			( new WPB_Admin_Actions() )->register();
		}

		( new WPB_Notifier() )->register();
		( new WPB_Reminders() )->register();
		( new WPB_Portal() )->register();
		( new WPB_Stripe() )->register();
		( new WPB_iCal() )->register();
		( new WPB_Webhook() )->register();
	}

	/**
	 * Load the plugin translations.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'wp-booking', false, dirname( WPB_BASENAME ) . '/languages' );
	}
}

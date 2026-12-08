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
		add_action( 'wp_loaded', array( $this, 'maybe_flush_rewrites' ) );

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

	/**
	 * Flush the rewrite rules once, after the rules themselves are registered.
	 *
	 * Flushing inside the activation hook looks right and is wrong: at that moment `init` has
	 * already fired in the current request, so the portal and iCal rules this plugin adds on `init`
	 * are still missing from the list, and the flush stores a rule set without them. The site then
	 * answers 404 for /wpb-portal/<token>/ until something else triggers a flush.
	 *
	 * Running on `wp_loaded` (after `init`) and only when the stored marker differs fixes it, and
	 * the soft flush leaves .htaccess untouched.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrites() {
		if ( WPB_VERSION === get_option( 'wpb_rewrite_version' ) ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( 'wpb_rewrite_version', WPB_VERSION );
	}
}

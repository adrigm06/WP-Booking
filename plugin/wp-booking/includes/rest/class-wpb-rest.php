<?php
/**
 * REST API bootstrap.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Entry point of the plugin's REST API.
 *
 * Every controller is created here instead of in the bootstrap, so the namespace is declared
 * once and adding an endpoint later means adding one line to one array.
 */
final class WPB_REST {

	/**
	 * Namespace shared by every route of the plugin.
	 */
	const NAMESPACE = 'wp-booking/v1';

	/**
	 * Instantiate and register every controller.
	 *
	 * Must run on `rest_api_init`: WordPress refuses route registration on any other hook, so
	 * the bootstrap wires this method to that action.
	 *
	 * @return void
	 */
	public static function register() {
		$controllers = array(
			new WPB_REST_Services(),
			new WPB_REST_Resources(),
			new WPB_REST_Availability(),
			new WPB_REST_Bookings(),
			new WPB_REST_Calendar(),
		);

		foreach ( $controllers as $controller ) {
			$controller->register_routes();
		}
	}
}

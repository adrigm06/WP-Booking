<?php
/**
 * Calendar assets.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads FullCalendar and the calendar script on the calendar screen.
 *
 * Only the calendar screen gets the bundle: it is a 280 KB script, and enqueueing it on the
 * Bookings screen would make every list view slower for no reason.
 *
 * FullCalendar 6 ships its stylesheet inside the JavaScript bundle, so this class intentionally
 * enqueues no CSS file. Registering a stylesheet path that does not exist would produce a 404 on
 * every calendar page and still leave the calendar unstyled.
 */
final class WPB_Calendar {

	/**
	 * Slug fragment of the calendar screen.
	 */
	const SCREEN = 'wpb-calendar';

	/**
	 * Enqueue the calendar scripts when the current admin screen is the calendar.
	 *
	 * The screen is matched with strpos instead of an equality test because the calendar is a
	 * submenu page: WordPress builds its id as "wpb-bookings_page_wpb-calendar", and the slug is
	 * the only part of it that does not change with the parent menu.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		$id     = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';

		if ( false === strpos( $id, self::SCREEN ) ) {
			return;
		}

		wp_enqueue_script(
			'wpb-fullcalendar',
			WPB_URL . 'assets/vendor/fullcalendar/index.global.min.js',
			array(),
			WPB_VERSION,
			true
		);

		/*
		 * wp-api-fetch is a dependency even though calendar.js calls fetch() directly: it is
		 * always present in the admin, keeps the registration honest about what the script needs
		 * from WordPress, and gives a future version a ready nonce-refresh path.
		 */
		wp_enqueue_script(
			'wpb-calendar',
			WPB_URL . 'assets/calendar.js',
			array( 'wpb-fullcalendar', 'wp-api-fetch' ),
			WPB_VERSION,
			true
		);

		wp_localize_script(
			'wpb-calendar',
			'wpbCalendar',
			array(
				'restUrl'  => esc_url_raw( rest_url( 'wp-booking/v1/calendar' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'locale'   => substr( get_locale(), 0, 2 ),
				'timezone' => wp_timezone_string(),
				'currency' => WPB_Settings::get( 'currency_symbol', '€' ),
				'strings'  => array(
					'today' => __( 'Today', 'wp-booking' ),
					'month' => __( 'Month', 'wp-booking' ),
					'week'  => __( 'Week', 'wp-booking' ),
					'day'   => __( 'Day', 'wp-booking' ),
					'error' => __( 'The calendar could not load the appointments.', 'wp-booking' ),
				),
			)
		);
	}
}

<?php
/**
 * Availability REST controller.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Answers "when can this resource take this service?" over HTTP.
 *
 * Public by design: the booking form needs to know which slots are free before the customer has
 * an account. Nothing here reveals who booked; a slot is free or it is not.
 */
final class WPB_REST_Availability extends WPB_REST_Controller {

	/**
	 * Base of this controller's routes.
	 *
	 * @var string
	 */
	protected $rest_base = 'availability';

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $this->public_permission(),
					'args'                => array_merge( $this->pair_args(), $this->date_args() ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/month',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_month' ),
					'permission_callback' => $this->public_permission(),
					'args'                => array_merge( $this->pair_args(), $this->month_args() ),
				),
			)
		);
	}

	/**
	 * Opening hours and free slots of one day.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$date = $this->requested_date( $request );

		if ( is_wp_error( $date ) ) {
			return $this->error_from( $date );
		}

		$resource_id = absint( $request->get_param( 'resource_id' ) );
		$service_id  = absint( $request->get_param( 'service_id' ) );
		$engine      = new WPB_Availability();

		return $this->respond(
			array(
				'date'  => $date,
				'hours' => $engine->hours_for( $resource_id, $date ),
				'slots' => $engine->slots( $resource_id, $service_id, $date ),
			)
		);
	}

	/**
	 * Number of free slots for every day of a month.
	 *
	 * The month view of a booking form needs the count per day before the customer picks a day,
	 * so closed days come back as 0 instead of being absent: a gap in the array would force every
	 * client to rebuild the calendar itself.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_month( $request ) {
		$month = $this->requested_month( $request );

		if ( is_wp_error( $month ) ) {
			return $this->error_from( $month );
		}

		$resource_id = absint( $request->get_param( 'resource_id' ) );
		$service_id  = absint( $request->get_param( 'service_id' ) );
		$engine      = new WPB_Availability();
		$days        = (int) gmdate( 't', (int) strtotime( $month . '-01 12:00:00 UTC' ) );
		$calendar    = array();

		for ( $day = 1; $day <= $days; $day++ ) {
			$date = sprintf( '%s-%02d', $month, $day );

			/*
			 * A day with no opening intervals has no slots by definition; generating them would
			 * cost one query per interval for an answer that is already known to be zero.
			 */
			$free = $engine->hours_for( $resource_id, $date )
				? count( $engine->slots( $resource_id, $service_id, $date ) )
				: 0;

			$calendar[] = array(
				'date'  => $date,
				'slots' => $free,
			);
		}

		return $this->respond(
			array(
				'month' => $month,
				'days'  => $calendar,
			)
		);
	}

	/**
	 * Validated local date of the request, defaulting to today.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error
	 */
	private function requested_date( $request ) {
		$date = trim( (string) $request->get_param( 'date' ) );

		if ( '' === $date ) {
			return WPB_Datetime::local_date( WPB_Datetime::now_utc() );
		}

		if ( ! $this->is_valid_date( $date ) ) {
			return new WP_Error(
				'wpb_invalid_date',
				__( 'The date must be a real calendar date in YYYY-MM-DD format.', 'wp-booking' ),
				array(
					'status' => 400,
					'param'  => 'date',
				)
			);
		}

		return $date;
	}

	/**
	 * Validated month of the request, defaulting to the current one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error
	 */
	private function requested_month( $request ) {
		$month = trim( (string) $request->get_param( 'month' ) );

		if ( '' === $month ) {
			return WPB_Datetime::to_local( WPB_Datetime::now_utc(), 'Y-m' );
		}

		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $month ) ) {
			return new WP_Error(
				'wpb_invalid_month',
				__( 'The month must use the YYYY-MM format.', 'wp-booking' ),
				array(
					'status' => 400,
					'param'  => 'month',
				)
			);
		}

		return $month;
	}

	/**
	 * Whether a string is a real Y-m-d date.
	 *
	 * The pattern alone accepts 2026-02-31; checkdate rejects it instead of answering with an
	 * empty schedule that looks like a fully booked day.
	 *
	 * @param string $date Candidate date.
	 * @return bool
	 */
	private function is_valid_date( $date ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $matches ) ) {
			return false;
		}

		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Arguments identifying the resource and the service.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function pair_args() {
		return array(
			'service_id'  => array(
				'description'       => 'Service whose duration and buffers shape the slot.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'resource_id' => array(
				'description'       => 'Resource whose schedule is read.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Arguments of the daily route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function date_args() {
		return array(
			'date' => array(
				'description'       => 'Local date in YYYY-MM-DD format. Defaults to today.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Arguments of the monthly route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function month_args() {
		return array(
			'month' => array(
				'description'       => 'Month in YYYY-MM format. Defaults to the current month.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}

<?php
/**
 * Calendar REST controller.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * FullCalendar feed of bookings.
 *
 * Manager-only on purpose: an event title carries the customer name and the appointment time,
 * which is customer data that must not be readable by anyone who guesses the URL. The admin
 * calendar sends the same nonce the rest of the admin uses, so it works without changes.
 */
final class WPB_REST_Calendar extends WPB_REST_Controller {

	/**
	 * Base of this controller's routes.
	 *
	 * @var string
	 */
	protected $rest_base = 'calendar';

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
					'permission_callback' => $this->can_manage_permission(),
					'args'                => $this->collection_args(),
				),
			)
		);
	}

	/**
	 * Bookings inside a window as FullCalendar events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$from = $this->boundary_to_utc( (string) $request->get_param( 'start' ), 'start' );

		if ( is_wp_error( $from ) ) {
			return $this->error_from( $from );
		}

		if ( null === $from ) {
			$from = WPB_Datetime::to_utc( WPB_Datetime::local_date( WPB_Datetime::now_utc() ) . ' 00:00' );
		}

		$to = $this->boundary_to_utc( (string) $request->get_param( 'end' ), 'end' );

		if ( is_wp_error( $to ) ) {
			return $this->error_from( $to );
		}

		// No window means "the next month": an unbounded query is not an option for a calendar.
		if ( null === $to ) {
			$to = WPB_Datetime::add_minutes( (string) $from, 31 * 24 * 60 );
		}

		$bookings = ( new WPB_Booking_Repository() )->in_range(
			(string) $from,
			(string) $to,
			absint( $request->get_param( 'resource_id' ) )
		);
		$events   = array();

		foreach ( (array) $bookings as $booking ) {
			$events[] = array(
				'id'     => 'booking-' . (int) $booking['id'],
				'title'  => sprintf(
					'%1$s — %2$s',
					(string) $booking['customer_name'],
					isset( $booking['service_name'] ) ? (string) $booking['service_name'] : ''
				),
				'start'  => $this->iso8601( $booking['start_at'] ),
				/*
				 * FullCalendar treats an event end as exclusive, so a 09:00-09:45 appointment is
				 * sent as 09:00-09:44: the last minute of the booking is 09:44, and sending 09:45
				 * would draw the block one minute long and make it look like it collides with the
				 * next slot.
				 */
				'end'    => $this->iso8601( WPB_Datetime::add_minutes( $booking['end_at'], -1 ) ),
				'status' => (string) $booking['status'],
				'url'    => add_query_arg(
					array(
						'page' => WPB_Admin::SLUG_BOOKINGS,
						'view' => (int) $booking['id'],
					),
					admin_url( 'admin.php' )
				),
			);
		}

		return $this->respond( $events );
	}

	/**
	 * Convert a request boundary to the UTC format the repository compares against.
	 *
	 * @param string $local Boundary as sent by the client.
	 * @param string $param Parameter name, used in the error.
	 * @return string|null|WP_Error Null when the client did not send the boundary.
	 */
	private function boundary_to_utc( $local, $param ) {
		if ( '' === $local ) {
			return null;
		}

		$utc = WPB_Datetime::to_utc( $local );

		if ( ! $utc ) {
			return new WP_Error(
				'wpb_invalid_range',
				/* translators: %s: name of the request parameter. */
				sprintf( __( 'The %s boundary is not a valid date and time.', 'wp-booking' ), $param ),
				array(
					'status' => 400,
					'param'  => $param,
				)
			);
		}

		return $utc;
	}

	/**
	 * ISO 8601 UTC representation of a stored UTC value.
	 *
	 * The column already holds UTC in `Y-m-d H:i:s`, so replacing the space with a T and
	 * appending Z is the whole conversion. Passing the value through DateTime() would be exactly
	 * the mistake this plugin avoids everywhere else: it would interpret it in the site timezone
	 * and shift every event by the UTC offset.
	 *
	 * @param string $utc Stored UTC value.
	 * @return string
	 */
	private function iso8601( $utc ) {
		$utc = (string) $utc;

		if ( '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return '';
		}

		return str_replace( ' ', 'T', $utc ) . 'Z';
	}

	/**
	 * Arguments of the calendar route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function collection_args() {
		return array(
			'start'       => array(
				'description'       => 'Inclusive start boundary. Defaults to today at 00:00 site time.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'end'         => array(
				'description'       => 'Inclusive end boundary. Defaults to 31 days after start.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'resource_id' => array(
				'description'       => 'Only events of this resource. 0 or omitted means every resource.',
				'type'              => 'integer',
				'required'          => false,
				'minimum'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}

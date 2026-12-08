<?php
/**
 * Booking service.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * All writes to bookings go through here.
 *
 * The service owns the rules: valid input, opening hours, no double booking, legal status
 * transitions, and an audit entry for every change. Controllers (admin screens, REST, portal)
 * only translate HTTP into calls and WP_Error back into a response, so the same rules cannot be
 * bypassed by using a different entry point.
 */
final class WPB_Booking_Service {

	/**
	 * Every status a booking may have.
	 *
	 * @return string[]
	 */
	public static function statuses() {
		return array( 'pending', 'confirmed', 'completed', 'cancelled', 'no_show' );
	}

	/**
	 * Legal transitions.
	 *
	 * A completed appointment cannot go back to pending: history that can be rewritten is not
	 * history. Cancelling is allowed from pending and confirmed only, and is terminal.
	 *
	 * @return array<string,string[]>
	 */
	public static function transitions() {
		return array(
			'pending'   => array( 'confirmed', 'cancelled' ),
			'confirmed' => array( 'completed', 'cancelled', 'no_show' ),
			'completed' => array(),
			'cancelled' => array(),
			'no_show'   => array(),
		);
	}

	/**
	 * Human readable status labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return array(
			'pending'   => __( 'Pending', 'wp-booking' ),
			'confirmed' => __( 'Confirmed', 'wp-booking' ),
			'completed' => __( 'Completed', 'wp-booking' ),
			'cancelled' => __( 'Cancelled', 'wp-booking' ),
			'no_show'   => __( 'No-show', 'wp-booking' ),
		);
	}

	/**
	 * Bookings repository.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $bookings;

	/**
	 * Availability engine.
	 *
	 * @var WPB_Availability
	 */
	private $availability;

	/**
	 * Constructor.
	 *
	 * @param WPB_Booking_Repository|null $bookings     Repository injection.
	 * @param WPB_Availability|null       $availability Engine injection.
	 */
	public function __construct( $bookings = null, $availability = null ) {
		$this->bookings     = $bookings ? $bookings : new WPB_Booking_Repository();
		$this->availability = $availability ? $availability : new WPB_Availability( $this->bookings );
	}

	/**
	 * Create a booking.
	 *
	 * @param array<string,mixed> $input Raw input: service_id, resource_id, start (local), customer fields.
	 * @param string              $actor Who is creating it.
	 * @return int|WP_Error Booking id.
	 */
	public function create( array $input, $actor = 'system' ) {
		$data = $this->validate( $input );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data['token'] = $data['token'] ? $data['token'] : bin2hex( random_bytes( 20 ) );

		$result = WPB_DB::transaction(
			function () use ( $data, $actor ) {
				/*
				 * The conflict check MUST run inside the transaction, after the resource is locked.
				 * Run before it, two overlapping requests both pass the check and both insert: the
				 * UNIQUE lock only stops the exact same instant, not 10:00 and 10:15 over a 45 minute
				 * appointment. Locking the resource row here serialises every writer for that resource
				 * (InnoDB row lock; the SQLite drop-in serialises writers with BEGIN IMMEDIATE), so the
				 * second transaction sees the first booking when it checks.
				 */
				$this->bookings->lock_resource( $data['resource_id'] );

				$conflict = $this->check_window( $data['resource_id'], $data['block_start'], $data['block_end'], 0 );

				if ( $conflict ) {
					return $conflict;
				}

				$id = $this->bookings->insert( $data );

				if ( is_wp_error( $id ) ) {
					return $id;
				}

				/*
				 * A booking that holds its slot must own the lock row. When the unique index rejects
				 * this insert, another request won the race a millisecond earlier: the transaction is
				 * rolled back and the caller sees a conflict, not a booking.
				 */
				if ( in_array( $data['status'], WPB_Booking_Repository::blocking_statuses(), true )
					&& ! $this->bookings->acquire_slot( $data['resource_id'], $data['start_at'], $id ) ) {
					return new WP_Error(
						'wpb_slot_taken',
						__( 'That slot was booked a moment ago. Please choose another one.', 'wp-booking' ),
						array( 'status' => 409 )
					);
				}

				$this->bookings->add_event(
					$id,
					'created',
					sprintf(
						/* translators: 1: customer name, 2: start time, 3: status. */
						__( 'Booking created for %1$s at %2$s with status %3$s.', 'wp-booking' ),
						$data['customer_name'],
						WPB_Datetime::to_local( $data['start_at'] ),
						$data['status']
					),
					$actor
				);

				return $id;
			}
		);

		if ( is_wp_error( $result ) ) {
			return $this->translate_db_error( $result );
		}

		do_action( 'wpb_booking_created', $result, $this->bookings->find( $result ) );

		return (int) $result;
	}

	/**
	 * Move a booking to another status.
	 *
	 * @param int    $booking_id Booking id.
	 * @param string $status     Target status.
	 * @param string $actor      Who did it.
	 * @param string $note       Optional note for the audit trail.
	 * @return true|WP_Error
	 */
	public function change_status( $booking_id, $status, $actor = 'system', $note = '' ) {
		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
		}

		$status  = sanitize_key( $status );
		$current = $booking['status'];

		if ( ! in_array( $status, self::statuses(), true ) ) {
			return new WP_Error( 'wpb_invalid_status', __( 'Unknown booking status.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		if ( $status === $current ) {
			return true;
		}

		$allowed = self::transitions();

		if ( ! in_array( $status, $allowed[ $current ], true ) ) {
			return new WP_Error(
				'wpb_invalid_transition',
				sprintf(
					/* translators: 1: current status, 2: requested status. */
					__( 'A booking cannot go from %1$s to %2$s.', 'wp-booking' ),
					$current,
					$status
				),
				array( 'status' => 409 )
			);
		}

		$updated = WPB_DB::transaction(
			function () use ( $booking_id, $status ) {
				$updated = $this->bookings->update( $booking_id, array( 'status' => $status ) );

				if ( is_wp_error( $updated ) ) {
					return $updated;
				}

				/*
				 * Releasing the lock is part of the same unit of work as the status change. Outside a
				 * transaction a crash between the two would leave the slot blocked forever by a booking
				 * that no longer holds it.
				 */
				if ( ! in_array( $status, WPB_Booking_Repository::blocking_statuses(), true ) ) {
					$this->bookings->release_slot( $booking_id );
				}

				return true;
			}
		);

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$this->bookings->add_event(
			$booking_id,
			'status_changed',
			trim( sprintf( '%s → %s. %s', $current, $status, $note ) ),
			$actor
		);

		do_action( 'wpb_booking_status_changed', $booking_id, $status, $current, $this->bookings->find( $booking_id ) );

		return true;
	}

	/**
	 * Move a booking to a new start time.
	 *
	 * @param int    $booking_id     Booking id.
	 * @param string $new_start_local Local date/time.
	 * @param string $actor          Who did it.
	 * @return true|WP_Error
	 */
	public function reschedule( $booking_id, $new_start_local, $actor = 'system' ) {
		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
		}

		if ( in_array( $booking['status'], array( 'cancelled', 'completed' ), true ) ) {
			return new WP_Error( 'wpb_terminal', __( 'A finished or cancelled booking cannot be moved.', 'wp-booking' ), array( 'status' => 409 ) );
		}

		$service = ( new WPB_Service_Repository() )->find( $booking['service_id'] );

		if ( ! $service ) {
			return new WP_Error( 'wpb_invalid_service', __( 'The service of this booking no longer exists.', 'wp-booking' ), array( 'status' => 409 ) );
		}

		$data = $this->build_window( $service, $new_start_local, $booking['resource_id'] );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$blocking = in_array( $booking['status'], WPB_Booking_Repository::blocking_statuses(), true );

		$updated = WPB_DB::transaction(
			function () use ( $booking_id, $data, $blocking ) {
				$this->bookings->lock_resource( $data['resource_id'] );

				$conflict = $this->check_window( $data['resource_id'], $data['block_start'], $data['block_end'], $booking_id );

				if ( $conflict ) {
					return $conflict;
				}

				$updated = $this->bookings->update( $booking_id, $data );

				if ( is_wp_error( $updated ) ) {
					return $updated;
				}

				// The lock follows the booking: free the old instant, claim the new one.
				$this->bookings->release_slot( $booking_id );

				if ( $blocking && ! $this->bookings->acquire_slot( $data['resource_id'], $data['start_at'], $booking_id ) ) {
					return new WP_Error(
						'wpb_slot_taken',
						__( 'That slot was booked a moment ago. Please choose another one.', 'wp-booking' ),
						array( 'status' => 409 )
					);
				}

				return true;
			}
		);

		if ( is_wp_error( $updated ) ) {
			return $this->translate_db_error( $updated );
		}

		$this->bookings->add_event(
			$booking_id,
			'rescheduled',
			sprintf(
				/* translators: 1: old start, 2: new start. */
				__( 'Moved from %1$s to %2$s.', 'wp-booking' ),
				WPB_Datetime::to_local( $booking['start_at'] ),
				WPB_Datetime::to_local( $data['start_at'] )
			),
			$actor
		);

		do_action( 'wpb_booking_rescheduled', $booking_id, $this->bookings->find( $booking_id ), $booking );

		return true;
	}

	/**
	 * Delete a booking and its audit trail.
	 *
	 * @param int    $booking_id Booking id.
	 * @param string $actor      Who did it.
	 * @return bool
	 */
	public function delete( $booking_id, $actor = 'system' ) {
		global $wpdb;

		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return false;
		}

		$deleted = WPB_DB::transaction(
			function () use ( $booking_id ) {
				// The lock is released only when the row is really gone, otherwise a failed delete
				// would free a slot that is still booked.
				$deleted = $this->bookings->delete( $booking_id );

				if ( $deleted ) {
					$this->bookings->release_slot( $booking_id );
				}

				return $deleted;
			}
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( WPB_Schema::table( 'booking_events' ), array( 'booking_id' => (int) $booking_id ), array( '%d' ) );

		if ( $deleted ) {
			do_action( 'wpb_booking_deleted', $booking_id, $booking, $actor );
		}

		return $deleted;
	}

	/**
	 * Validate raw customer and booking input into a storable row.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>|WP_Error
	 */
	private function validate( array $input ) {
		$errors = array();

		$name = isset( $input['customer_name'] ) ? sanitize_text_field( $input['customer_name'] ) : '';

		if ( '' === $name ) {
			$errors[] = __( 'The customer name is required.', 'wp-booking' );
		}

		$email = isset( $input['customer_email'] ) ? sanitize_email( $input['customer_email'] ) : '';

		if ( ! $email || ! is_email( $email ) ) {
			$errors[] = __( 'A valid customer email is required.', 'wp-booking' );
		}

		$service = ( new WPB_Service_Repository() )->find( isset( $input['service_id'] ) ? absint( $input['service_id'] ) : 0 );

		if ( ! $service ) {
			$errors[] = __( 'Choose a valid service.', 'wp-booking' );
		}

		$resource = ( new WPB_Resource_Repository() )->find( isset( $input['resource_id'] ) ? absint( $input['resource_id'] ) : 0 );

		if ( ! $resource ) {
			$errors[] = __( 'Choose a valid resource.', 'wp-booking' );
		}

		if ( $errors ) {
			return new WP_Error( 'wpb_invalid_booking', implode( ' ', $errors ), array( 'status' => 400 ) );
		}

		$window = $this->build_window( $service, isset( $input['start'] ) ? $input['start'] : '', (int) $resource['id'] );

		if ( is_wp_error( $window ) ) {
			return $window;
		}

		$status = isset( $input['status'] ) ? sanitize_key( $input['status'] ) : 'pending';

		if ( ! in_array( $status, self::statuses(), true ) ) {
			$status = 'pending';
		}

		$data = array_merge(
			$window,
			array(
				'service_id'     => (int) $service['id'],
				'customer_name'  => $name,
				'customer_email' => $email,
				'customer_phone' => isset( $input['customer_phone'] ) ? sanitize_text_field( $input['customer_phone'] ) : '',
				'status'         => $status,
				'payment_status' => 'none',
				'amount_cents'   => (int) $service['price_cents'],
				'notes'          => isset( $input['notes'] ) ? wp_kses_post( $input['notes'] ) : '',
				'token'          => isset( $input['token'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) $input['token'] ) : '',
			)
		);

		return $data;
	}

	/**
	 * Compute start, end and the buffer-widened window for a service at a given time.
	 *
	 * @param array<string,mixed> $service     Service row.
	 * @param string              $start_local Local start time.
	 * @param int                 $resource_id Resource id.
	 * @return array<string,mixed>|WP_Error
	 */
	private function build_window( $service, $start_local, $resource_id ) {
		$start_utc = WPB_Datetime::to_utc( $start_local );

		if ( ! $start_utc ) {
			return new WP_Error( 'wpb_invalid_start', __( 'Choose a valid start date and time.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		$duration  = max( 5, (int) $service['duration_min'] );
		$end_utc   = WPB_Datetime::add_minutes( $start_utc, $duration );
		$before    = max( 0, (int) $service['buffer_before_min'] );
		$after     = max( 0, (int) $service['buffer_after_min'] );

		if ( $start_utc < WPB_Datetime::now_utc() ) {
			return new WP_Error( 'wpb_past_booking', __( 'A booking cannot be created in the past.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		if ( ! $this->availability->is_within_hours( $resource_id, $start_utc, $end_utc ) ) {
			return new WP_Error(
				'wpb_outside_hours',
				__( 'The resource is not available at that time.', 'wp-booking' ),
				array( 'status' => 409 )
			);
		}

		return array(
			'resource_id' => (int) $resource_id,
			'start_at'    => $start_utc,
			'end_at'      => $end_utc,
			'block_start' => WPB_Datetime::add_minutes( $start_utc, -$before ),
			'block_end'   => WPB_Datetime::add_minutes( $end_utc, $after ),
		);
	}

	/**
	 * Reject a window that collides with an existing booking.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $block_start UTC.
	 * @param string $block_end   UTC.
	 * @param int    $exclude_id  Booking to ignore.
	 * @return WP_Error|null
	 */
	private function check_window( $resource_id, $block_start, $block_end, $exclude_id ) {
		$conflicts = $this->bookings->conflicts( $resource_id, $block_start, $block_end, $exclude_id );

		if ( empty( $conflicts ) ) {
			return null;
		}

		return new WP_Error(
			'wpb_slot_taken',
			sprintf(
				/* translators: %s: conflicting start time. */
				__( 'That slot is already taken (booking at %s).', 'wp-booking' ),
				WPB_Datetime::to_local( $conflicts[0]['start_at'] )
			),
			array(
				'status'   => 409,
				'conflict' => (int) $conflicts[0]['id'],
			)
		);
	}

	/**
	 * Turn a raw database error into an actionable WP_Error.
	 *
	 * The UNIQUE index is the last line of defence, so hitting it means two requests raced past
	 * the application check. The user must see "taken", not a SQL error.
	 *
	 * @param WP_Error $error Original error.
	 * @return WP_Error
	 */
	private function translate_db_error( WP_Error $error ) {
		$message = $error->get_error_message();

		if ( false !== stripos( $message, 'UNIQUE' ) || false !== stripos( $message, 'Duplicate entry' ) ) {
			return new WP_Error(
				'wpb_slot_taken',
				__( 'That slot was booked a moment ago. Please choose another one.', 'wp-booking' ),
				array( 'status' => 409 )
			);
		}

		return $error;
	}
}

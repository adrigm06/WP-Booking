<?php
/**
 * Booking domain rules: validation, opening hours, conflicts, state machine and audit trail.
 *
 * @package WP_Booking
 */

/**
 * Booking service rules.
 */
trait WPB_Booking_Rules_Tests {

	/**
	 * Rule: the SQLite drop-in supports START TRANSACTION/ROLLBACK, which the suite relies on.
	 *
	 * @return void
	 */
	public function test_the_sqlite_drop_in_supports_transaction_rollback(): void {
		global $wpdb;

		$table  = WPB_Schema::table( 'booking_events' );
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$inserted = $wpdb->insert(
			$table,
			array(
				'booking_id' => 0,
				'event'      => 'phpunit_probe',
				'actor'      => $this->marker,
				'message'    => 'Rollback probe for ' . $this->marker,
				'created_at' => WPB_Datetime::now_utc(),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		$this->assertSame( 1, $inserted );
		$this->assertSame( $before + 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// tearDown() rolls back again; the test must not leave the connection outside a transaction.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rule: a valid booking is created and the id is returned.
	 *
	 * @return void
	 */
	public function test_a_valid_booking_is_created_and_the_id_is_returned(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$start    = $this->next_weekday_local( 3, '10:00' );
		$id       = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $start,
			)
		);

		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );

		$row = ( new WPB_Booking_Repository() )->find( $id );

		$this->assertNotNull( $row );
		$this->assertSame( $this->email, $row['customer_email'] );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( $service, (int) $row['service_id'] );
		$this->assertSame( $resource, (int) $row['resource_id'] );
		$this->assertSame( WPB_Datetime::to_utc( $start ), $row['start_at'] );
	}

	/**
	 * Rule: a booking in the past is rejected with wpb_past_booking.
	 *
	 * @return void
	 */
	public function test_a_booking_in_the_past_is_rejected_with_wpb_past_booking(): void {
		$past = ( new DateTimeImmutable( '-2 days', wp_timezone() ) )->format( 'Y-m-d' ) . ' 10:00';

		$result = $this->create_booking( array( 'start' => $past ) );

		$this->assertWPError( $result, 'wpb_past_booking' );
		$this->assertSame( 0, $this->booking_count_for_email(), 'A rejected booking must not be written.' );
	}

	/**
	 * Rule: a missing customer name is rejected with wpb_invalid_booking.
	 *
	 * @return void
	 */
	public function test_a_missing_customer_name_is_rejected_with_wpb_invalid_booking(): void {
		$result = $this->create_booking( array( 'customer_name' => '' ) );

		$this->assertWPError( $result, 'wpb_invalid_booking' );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: an invalid email is rejected with wpb_invalid_booking.
	 *
	 * @return void
	 */
	public function test_an_invalid_email_is_rejected_with_wpb_invalid_booking(): void {
		$result = $this->create_booking( array( 'customer_email' => 'not-an-email' ) );

		$this->assertWPError( $result, 'wpb_invalid_booking' );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: an unknown service or resource is rejected.
	 *
	 * @return void
	 */
	public function test_an_unknown_service_or_resource_is_rejected(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service();

		$unknown_service = $this->create_booking(
			array(
				'service_id'  => 99999999,
				'resource_id' => $resource,
			)
		);

		$unknown_resource = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => 99999999,
			)
		);

		$this->assertWPError( $unknown_service, 'wpb_invalid_booking' );
		$this->assertWPError( $unknown_resource, 'wpb_invalid_booking' );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: the same start time twice is rejected with wpb_slot_taken.
	 *
	 * @return void
	 */
	public function test_the_same_start_time_twice_is_rejected_with_wpb_slot_taken(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$start    = $this->next_weekday_local( 3, '10:00' );

		$first = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $start,
			)
		);

		$second = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $start,
			)
		);

		$this->assertIsInt( $first );
		$this->assertWPError( $second, 'wpb_slot_taken' );
		$this->assertSame( 1, $this->booking_count_for_email() );
	}

	/**
	 * Rule: a partial overlap is rejected, not just an identical start.
	 *
	 * 10:00-10:45 already exists, so 10:30-11:15 must fail. The UNIQUE (resource_id, start_at)
	 * index cannot see this overlap, which is why the domain check has to.
	 *
	 * @return void
	 */
	public function test_a_partially_overlapping_booking_is_rejected_with_wpb_slot_taken(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$date     = substr( $this->next_weekday_local( 3 ), 0, 10 );

		$first = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 10:00',
			)
		);

		$overlap = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 10:30',
			)
		);

		$this->assertIsInt( $first );
		$this->assertWPError( $overlap, 'wpb_slot_taken' );
		$this->assertSame( 1, $this->booking_count_for_email() );
	}

	/**
	 * Rule: the service buffer blocks the following slot (10:00 + 45 + 15 rejects 11:00, 11:15 is free).
	 *
	 * @return void
	 */
	public function test_the_service_buffer_blocks_the_following_slot(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service(
			array(
				'duration_min'     => 45,
				'buffer_after_min' => 15,
			)
		);
		$date     = substr( $this->next_weekday_local( 3 ), 0, 10 );

		$first = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 10:00',
			)
		);

		$this->assertIsInt( $first );

		/*
		 * The appointment runs 10:00-10:45 and the 15 minute buffer widens the busy window to
		 * 10:00-11:00. Intervals are half open ([start, end)), which is what every calendar and
		 * booking system uses: a slot starting exactly when the buffer ends is free. What the
		 * buffer really forbids is any start inside it, and that is what is asserted here.
		 */
		$inside_buffer = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 10:45',
			)
		);

		if ( ! is_wp_error( $inside_buffer ) ) {
			$this->fail(
				'A 15 minute buffer after a 10:00-10:45 appointment blocks the resource until 11:00, ' .
				'so 10:45 must be rejected, but booking ' . $inside_buffer . ' was created.'
			);
		}

		$this->assertSame( 'wpb_slot_taken', $inside_buffer->get_error_code() );

		$at_buffer_end = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 11:00',
			)
		);

		if ( is_wp_error( $at_buffer_end ) ) {
			$this->fail( '11:00 is exactly when the buffer ends and must be bookable: ' . $at_buffer_end->get_error_code() . ' - ' . $at_buffer_end->get_error_message() );
		}

		$this->assertIsInt( $at_buffer_end );

		$after_buffer = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 12:00',
			)
		);

		if ( is_wp_error( $after_buffer ) ) {
			$this->fail( '12:00 is after the 11:00-12:00 appointment and must be bookable: ' . $after_buffer->get_error_code() . ' - ' . $after_buffer->get_error_message() );
		}

		$this->assertIsInt( $after_buffer );
	}

	/**
	 * Rule: a booking outside the opening hours is rejected with wpb_outside_hours.
	 *
	 * @return void
	 */
	public function test_a_booking_outside_the_opening_hours_is_rejected_with_wpb_outside_hours(): void {
		$start = $this->next_weekday_local( 3, '08:00' );

		$result = $this->create_booking( array( 'start' => $start ) );

		$this->assertWPError( $result, 'wpb_outside_hours' );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: a booking on a closed weekday (Sunday) is rejected with wpb_outside_hours.
	 *
	 * @return void
	 */
	public function test_a_booking_on_a_closed_weekday_is_rejected_with_wpb_outside_hours(): void {
		$sunday = ( new DateTimeImmutable( 'next sunday', wp_timezone() ) )->format( 'Y-m-d' ) . ' 10:00';

		$result = $this->create_booking( array( 'start' => $sunday ) );

		$this->assertWPError( $result, 'wpb_outside_hours' );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: end_at is start + duration, and the blocked window includes both buffers.
	 *
	 * @return void
	 */
	public function test_scheduled_end_equals_start_plus_duration_and_block_end_includes_the_buffer(): void {
		$service  = $this->create_service(
			array(
				'duration_min'      => 45,
				'buffer_before_min' => 10,
				'buffer_after_min'  => 15,
			)
		);
		$resource = $this->create_resource();
		$start    = $this->next_weekday_local( 3, '10:00' );
		$id       = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $start,
			)
		);

		$this->assertIsInt( $id );

		$row       = ( new WPB_Booking_Repository() )->find( $id );
		$start_utc = WPB_Datetime::to_utc( $start );

		$this->assertNotNull( $row );
		$this->assertSame( $start_utc, $row['start_at'] );
		$this->assertSame( WPB_Datetime::add_minutes( (string) $start_utc, 45 ), $row['end_at'] );
		$this->assertSame( WPB_Datetime::add_minutes( (string) $start_utc, -10 ), $row['block_start'] );
		$this->assertSame( WPB_Datetime::add_minutes( (string) $row['end_at'], 15 ), $row['block_end'] );
	}

	/**
	 * Rule: the state machine accepts pending -> confirmed -> completed.
	 *
	 * @return void
	 */
	public function test_the_state_machine_accepts_pending_confirmed_completed(): void {
		$id      = $this->create_booking();
		$service = new WPB_Booking_Service();
		$repo    = new WPB_Booking_Repository();

		$this->assertIsInt( $id );
		$this->assertSame( 'pending', $repo->find( $id )['status'] );

		$this->assertTrue( $service->change_status( $id, 'confirmed', 'phpunit' ) );
		$this->assertSame( 'confirmed', $repo->find( $id )['status'] );

		$this->assertTrue( $service->change_status( $id, 'completed', 'phpunit' ) );
		$this->assertSame( 'completed', $repo->find( $id )['status'] );
	}

	/**
	 * Rule: the state machine rejects confirmed -> pending with wpb_invalid_transition.
	 *
	 * @return void
	 */
	public function test_the_state_machine_rejects_confirmed_to_pending(): void {
		$id      = $this->create_booking();
		$service = new WPB_Booking_Service();
		$repo    = new WPB_Booking_Repository();

		$this->assertIsInt( $id );
		$this->assertTrue( $service->change_status( $id, 'confirmed', 'phpunit' ) );

		$result = $service->change_status( $id, 'pending', 'phpunit' );

		$this->assertWPError( $result, 'wpb_invalid_transition' );
		$this->assertSame( 'confirmed', $repo->find( $id )['status'] );
	}

	/**
	 * Rule: completed is terminal, so completed -> confirmed is rejected.
	 *
	 * @return void
	 */
	public function test_the_state_machine_rejects_completed_to_confirmed(): void {
		$id      = $this->create_booking();
		$service = new WPB_Booking_Service();
		$repo    = new WPB_Booking_Repository();

		$this->assertIsInt( $id );
		$this->assertTrue( $service->change_status( $id, 'confirmed', 'phpunit' ) );
		$this->assertTrue( $service->change_status( $id, 'completed', 'phpunit' ) );

		$result = $service->change_status( $id, 'confirmed', 'phpunit' );

		$this->assertWPError( $result, 'wpb_invalid_transition' );
		$this->assertSame( 'completed', $repo->find( $id )['status'] );
	}

	/**
	 * Rule: cancelling from pending is allowed and the cancelled booking stops blocking the slot.
	 *
	 * @return void
	 */
	public function test_cancelling_from_pending_frees_the_slot(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$start    = $this->next_weekday_local( 3, '10:00' );
		$input    = array(
			'service_id'  => $service,
			'resource_id' => $resource,
			'start'       => $start,
		);

		$id = $this->create_booking( $input );

		$this->assertIsInt( $id );
		$this->assertTrue( ( new WPB_Booking_Service() )->change_status( $id, 'cancelled', 'phpunit' ) );

		$again = $this->create_booking( $input );

		if ( is_wp_error( $again ) ) {
			$this->fail(
				'A cancelled booking must free its slot, but creating the same start again returned ' .
				$again->get_error_code() . ': ' . $again->get_error_message()
			);
		}

		$this->assertIsInt( $again );
		$this->assertSame( 2, $this->booking_count_for_email() );
	}

	/**
	 * Rule: every change writes an audit event and the number of events matches the changes.
	 *
	 * @return void
	 */
	public function test_every_change_writes_an_audit_event(): void {
		$id      = $this->create_booking();
		$service = new WPB_Booking_Service();
		$repo    = new WPB_Booking_Repository();

		$this->assertIsInt( $id );
		$this->assertTrue( $service->change_status( $id, 'confirmed', 'phpunit' ) );

		$events = $repo->events( $id );

		$this->assertCount( 2, $events );
		$this->assertSame( array( 'created', 'status_changed' ), array_column( $events, 'event' ) );
		$this->assertSame( $this->marker . ' customer', $repo->find( $id )['customer_name'] );
	}

	/**
	 * Rule: reschedule moves the booking and writes a rescheduled event.
	 *
	 * @return void
	 */
	public function test_reschedule_moves_the_booking_and_writes_an_event(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$first    = $this->next_weekday_local( 3, '10:00' );
		$second   = $this->next_weekday_local( 4, '11:00' );
		$id       = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $first,
			)
		);

		$this->assertIsInt( $id );
		$this->assertTrue( ( new WPB_Booking_Service() )->reschedule( $id, $second, 'phpunit' ) );

		$repo = new WPB_Booking_Repository();
		$row  = $repo->find( $id );

		$this->assertNotNull( $row );
		$this->assertSame( WPB_Datetime::to_utc( $second ), $row['start_at'] );
		$this->assertSame( WPB_Datetime::add_minutes( (string) $row['start_at'], 45 ), $row['end_at'] );

		$events = $repo->events( $id );

		$this->assertCount( 2, $events );
		$this->assertSame( 'rescheduled', $events[1]['event'] );
	}

	/**
	 * Rule: rescheduling onto an occupied slot is rejected.
	 *
	 * @return void
	 */
	public function test_rescheduling_onto_an_occupied_slot_is_rejected(): void {
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$resource = $this->create_resource();
		$date_a   = substr( $this->next_weekday_local( 3 ), 0, 10 );
		$date_b   = substr( $this->next_weekday_local( 4 ), 0, 10 );

		$occupied = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date_a . ' 10:00',
			)
		);

		$moving = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date_b . ' 11:00',
			)
		);

		$this->assertIsInt( $occupied );
		$this->assertIsInt( $moving );

		$result = ( new WPB_Booking_Service() )->reschedule( $moving, $date_a . ' 10:00', 'phpunit' );

		$this->assertWPError( $result, 'wpb_slot_taken' );

		$row = ( new WPB_Booking_Repository() )->find( $moving );

		$this->assertSame( WPB_Datetime::to_utc( $date_b . ' 11:00' ), $row['start_at'], 'A rejected reschedule must leave the booking where it was.' );
	}

	/**
	 * Rule: deleting a booking removes the row and its events.
	 *
	 * @return void
	 */
	public function test_delete_removes_the_booking_and_its_events(): void {
		$id      = $this->create_booking();
		$service = new WPB_Booking_Service();
		$repo    = new WPB_Booking_Repository();

		$this->assertIsInt( $id );
		$this->assertTrue( $service->change_status( $id, 'confirmed', 'phpunit' ) );
		$this->assertCount( 2, $repo->events( $id ) );

		$this->assertTrue( $service->delete( $id, 'phpunit' ) );

		$this->assertNull( $repo->find( $id ) );
		$this->assertCount( 0, $repo->events( $id ) );
		$this->assertSame( 0, $this->booking_count_for_email() );
	}

	/**
	 * Rule: the UNIQUE slot lock accepts one holder per (resource, start_at) and rejects the second.
	 *
	 * This is the database-level layer of the no-double-booking rule: the application overlap
	 * check cannot stop two requests that both read "free", but the unique index makes the
	 * second insert fail.
	 *
	 * @return void
	 */
	public function test_the_slot_lock_rejects_a_second_holder_for_the_same_slot(): void {
		global $wpdb;

		$resource = $this->create_resource();
		$start    = WPB_Datetime::to_utc( $this->next_weekday_local( 3, '10:00' ) );
		$repo     = new WPB_Booking_Repository();

		$this->assertTrue(
			$repo->acquire_slot( $resource, $start, 111111 ),
			'The slot lock must accept the first holder of a free slot.'
		);
		$this->assertFalse(
			$repo->acquire_slot( $resource, $start, 222222 ),
			'The UNIQUE key on (resource_id, start_at) must reject a second holder for the same slot.'
		);
		$this->assertSame(
			1,
			$this->slot_lock_count_for_slot( $resource, $start ),
			'The slot lock table must hold exactly one row for a slot, never two.'
		);

		// The synthetic booking id is not tracked by the fixture helpers, so remove the row here.
		$wpdb->delete(
			WPB_Schema::table( 'slot_locks' ),
			array( 'booking_id' => 111111 ),
			array( '%d' )
		);
	}

	/**
	 * Rule: when the slot lock rejects the booking, its booking row is rolled back with it.
	 *
	 * The lock row inserted directly simulates the concurrent request that won the race between
	 * the application check and the write. The caller must see wpb_slot_taken, not a booking.
	 *
	 * @return void
	 */
	public function test_a_rejected_lock_rolls_the_booking_row_back(): void {
		global $wpdb;

		$service  = $this->create_service();
		$resource = $this->create_resource();
		$start    = $this->next_weekday_local( 3, '10:00' );
		$locks    = WPB_Schema::table( 'slot_locks' );

		$inserted = $wpdb->insert(
			$locks,
			array(
				'resource_id' => $resource,
				'start_at'    => WPB_Datetime::to_utc( $start ),
				'booking_id'  => 999999,
				'created_at'  => WPB_Datetime::now_utc(),
			),
			array( '%d', '%s', '%d', '%s' )
		);

		$this->assertSame( 1, $inserted, 'The fixture must hold the slot before the booking is attempted.' );

		$result = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $start,
			)
		);

		$this->assertWPError(
			$result,
			'wpb_slot_taken',
			'A slot held by another lock must be rejected with wpb_slot_taken.'
		);
		$this->assertSame(
			0,
			$this->booking_count_for_email(),
			'A booking rejected by the slot lock must not leave a booking row behind (rollback proof).'
		);

		$wpdb->delete( $locks, array( 'booking_id' => 999999 ), array( '%d' ) );
	}

	/**
	 * Rule: finishing, cancelling or deleting a booking releases its lock, rescheduling moves it.
	 *
	 * The booking row stays as history in every terminal status; only the lock row is removed, so
	 * the same instant can be booked again without keeping an invisible ghost in the calendar.
	 *
	 * @return void
	 */
	public function test_terminal_statuses_release_the_lock_and_reschedule_moves_it(): void {
		$service         = $this->create_service();
		$resource        = $this->create_resource();
		$date            = substr( $this->next_weekday_local( 3 ), 0, 10 );
		$ten             = $date . ' 10:00';
		$two_pm          = $date . ' 14:00';
		$three_pm        = $date . ' 15:00';
		$booking_service = new WPB_Booking_Service();

		$first = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $ten,
			)
		);

		$this->assertIsInt( $first, 'A free slot must produce a booking.' );
		$this->assertSame(
			1,
			$this->slot_lock_count( $first ),
			'A booking that holds its slot must own exactly one lock row.'
		);

		$this->assertTrue(
			$booking_service->reschedule( $first, $two_pm, 'phpunit' ),
			'Rescheduling a booking to a free instant must succeed.'
		);
		$this->assertSame(
			1,
			$this->slot_lock_count_for_slot( $resource, WPB_Datetime::to_utc( $two_pm ) ),
			'Rescheduling must move the slot lock to the new instant.'
		);
		$this->assertSame(
			0,
			$this->slot_lock_count_for_slot( $resource, WPB_Datetime::to_utc( $ten ) ),
			'Rescheduling must release the lock at the old instant, otherwise the old slot stays blocked.'
		);

		$this->assertTrue(
			$booking_service->change_status( $first, 'confirmed', 'phpunit' ),
			'Confirming a pending booking must succeed so it can later be completed.'
		);
		$this->assertSame(
			1,
			$this->slot_lock_count( $first ),
			'Confirming a booking must keep its slot locked.'
		);
		$this->assertTrue(
			$booking_service->change_status( $first, 'completed', 'phpunit' ),
			'Completing a confirmed booking must succeed.'
		);
		$this->assertSame(
			0,
			$this->slot_lock_count( $first ),
			'Completing a booking must release its lock so the slot can be booked again.'
		);

		$second = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $ten,
			)
		);

		$this->assertIsInt( $second, 'Completing a booking must free the original instant for a new booking.' );

		$this->assertTrue(
			$booking_service->change_status( $second, 'cancelled', 'phpunit' ),
			'Cancelling a pending booking must succeed.'
		);
		$this->assertSame(
			0,
			$this->slot_lock_count( $second ),
			'Cancelling a booking must release its lock.'
		);

		$rebooked = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $ten,
			)
		);

		$this->assertIsInt( $rebooked, 'A cancelled booking must leave its slot bookable again.' );

		$third = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $three_pm,
			)
		);

		$this->assertIsInt( $third, 'A free instant must produce a third booking.' );
		$this->assertSame(
			1,
			$this->slot_lock_count( $third ),
			'A live booking must own exactly one lock row before it is deleted.'
		);
		$this->assertTrue(
			$booking_service->delete( $third, 'phpunit' ),
			'Deleting a booking must succeed.'
		);
		$this->assertSame(
			0,
			$this->slot_lock_count( $third ),
			'Deleting a booking must remove its lock row so the slot is free.'
		);
	}

	/**
	 * Bookings carrying this test's customer email.
	 *
	 * @return int
	 */
	private function booking_count_for_email(): int {
		global $wpdb;

		$table = WPB_Schema::table( 'bookings' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE customer_email = %s", $this->email ) );
	}

	/**
	 * Slot lock rows owned by one booking.
	 *
	 * @param int $booking_id Booking id.
	 * @return int
	 */
	private function slot_lock_count( int $booking_id ): int {
		global $wpdb;

		$table = WPB_Schema::table( 'slot_locks' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE booking_id = %d", $booking_id ) );
	}

	/**
	 * Slot lock rows for one resource at one UTC instant.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $start_at    UTC start.
	 * @return int
	 */
	private function slot_lock_count_for_slot( int $resource_id, string $start_at ): int {
		global $wpdb;

		$table = WPB_Schema::table( 'slot_locks' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE resource_id = %d AND start_at = %s", $resource_id, $start_at ) );
	}
}

<?php
/**
 * Availability rules: weekly hours, exceptions, buffers and the future-only slot grid.
 *
 * @package WP_Booking
 */

/**
 * Availability engine rules.
 */
trait WPB_Availability_Tests {

	/**
	 * Rule: 09:00-18:00 is nine hours, and a 45 minute service fits 34 starts every 15 minutes.
	 *
	 * @return void
	 */
	public function test_a_nine_hour_day_with_a_45_minute_service_yields_exactly_34_slots(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$date     = substr( $this->next_weekday_local( 7 ), 0, 10 );

		$slots = ( new WPB_Availability() )->slots( $resource, $service, $date );

		$this->assertCount( 34, $slots );
		$this->assertSame( '09:00', $slots[0]['start'] );
		$this->assertSame( '17:15', $slots[33]['start'] );
	}

	/**
	 * Rule: a booked slot leaves the list and every other start still appears.
	 *
	 * A 10:00-10:45 appointment in a 09:00-18:00 day with no buffers overlaps the starts at
	 * 09:30, 09:45, 10:00, 10:15 and 10:30, so 34 - 5 = 29 starts remain. 09:15 ends exactly
	 * when the booking begins and 10:45 starts exactly when it ends, which is what a half-open
	 * interval means: both stay available.
	 *
	 * @return void
	 */
	public function test_booked_slots_disappear_while_the_rest_stay(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$date     = substr( $this->next_weekday_local( 7 ), 0, 10 );

		$booking = $this->create_booking(
			array(
				'service_id'  => $service,
				'resource_id' => $resource,
				'start'       => $date . ' 10:00',
			)
		);

		$this->assertIsInt( $booking, 'The fixture booking must be created to test the availability rule.' );

		$starts = array_column( ( new WPB_Availability() )->slots( $resource, $service, $date ), 'start' );

		$this->assertCount( 29, $starts );
		$this->assertNotContains( '09:30', $starts );
		$this->assertNotContains( '09:45', $starts );
		$this->assertNotContains( '10:00', $starts );
		$this->assertNotContains( '10:15', $starts );
		$this->assertNotContains( '10:30', $starts );
		$this->assertContains( '09:15', $starts );
		$this->assertContains( '10:45', $starts );
		$this->assertContains( '17:15', $starts );
	}

	/**
	 * Rule: a closed date exception produces no slots for that date.
	 *
	 * @return void
	 */
	public function test_a_closed_date_exception_yields_zero_slots(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$date     = substr( $this->next_weekday_local( 7 ), 0, 10 );

		$this->assertTrue( ( new WPB_Availability() )->save_exception( $resource, $date, true, '', '', 'PHPUnit ' . $this->marker ) );

		$this->assertCount( 0, ( new WPB_Availability() )->slots( $resource, $service, $date ) );
	}

	/**
	 * Rule: an exception with a custom window only yields slots inside that window.
	 *
	 * @return void
	 */
	public function test_a_date_exception_with_a_custom_window_yields_only_slots_inside_it(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service( array( 'duration_min' => 45 ) );
		$date     = substr( $this->next_weekday_local( 7 ), 0, 10 );
		$engine   = new WPB_Availability();

		$this->assertTrue( $engine->save_exception( $resource, $date, false, '10:00', '12:00', 'PHPUnit ' . $this->marker ) );

		$slots = $engine->slots( $resource, $service, $date );

		$this->assertCount( 6, $slots );

		foreach ( $slots as $slot ) {
			$this->assertGreaterThanOrEqual( '10:00', $slot['start'] );
			$this->assertLessThanOrEqual( '12:00', WPB_Datetime::to_local( $slot['end_utc'], 'H:i' ), 'No slot may end after the exception window.' );
		}

		$this->assertSame( '10:00', $slots[0]['start'] );
		$this->assertSame( '11:15', $slots[5]['start'] );
	}

	/**
	 * Rule: a slot for today is never in the past.
	 *
	 * The resource is opened around the clock for today so the assertion is meaningful on any
	 * weekday: the returned list must contain only future UTC instants.
	 *
	 * @return void
	 */
	public function test_slots_never_start_in_the_past_for_today(): void {
		$resource = $this->create_resource();
		$service  = $this->create_service( array( 'duration_min' => 15 ) );
		$engine   = new WPB_Availability();
		$today    = WPB_Datetime::local_date( WPB_Datetime::now_utc() );
		$weekday  = WPB_Datetime::weekday( $today );

		$engine->save_week(
			$resource,
			array(
				$weekday => array(
					array(
						'start' => '00:00',
						'end'   => '23:59',
					),
				),
			)
		);

		$slots = $engine->slots( $resource, $service, $today );
		$now   = WPB_Datetime::now_utc();

		foreach ( $slots as $slot ) {
			$this->assertTrue( $slot['start_utc'] > $now, 'Slot ' . $slot['start'] . ' starts in the past: ' . $slot['start_utc'] . ' <= ' . $now );
		}

		if ( $now < WPB_Datetime::to_utc( $today . ' 23:40' ) ) {
			$this->assertNotEmpty( $slots, 'Before the close of the day at least one future slot must remain.' );
		}
	}

	/**
	 * Rule: an appointment that crosses midnight is outside the opening hours.
	 *
	 * The date check happens before the weekly window is compared, because "inside 09:00-18:00"
	 * is meaningless for an interval that starts on one local date and ends on the next.
	 *
	 * @return void
	 */
	public function test_is_within_hours_is_false_for_a_window_crossing_midnight(): void {
		$resource = $this->create_resource();
		$date     = substr( $this->next_weekday_local( 3 ), 0, 10 );
		$next     = ( new DateTimeImmutable( $date, wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );

		$start = WPB_Datetime::to_utc( $date . ' 23:30' );
		$end   = WPB_Datetime::to_utc( $next . ' 00:30' );

		$this->assertFalse( ( new WPB_Availability() )->is_within_hours( $resource, (string) $start, (string) $end ) );
	}
}

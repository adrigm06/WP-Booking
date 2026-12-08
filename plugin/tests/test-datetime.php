<?php
/**
 * Timezone rules: local wall clock in, UTC in the database, and back.
 *
 * The site timezone is pinned to Europe/Madrid by bootstrap.php, which is where the DST rules
 * are defined, so the assertions prove the conversion instead of whatever timezone the machine
 * happens to run in. The methods live in a trait because PHPUnit 11 requires a test class name
 * to match its file name and the suite mandates `test-datetime.php`.
 *
 * @package WP_Booking
 */

/**
 * DST and timezone conversion rules.
 */
trait WPB_Datetime_Tests {

	/**
	 * Rule: a local winter time is UTC+1 and a local summer time is UTC+2 in Europe/Madrid.
	 *
	 * @return void
	 */
	public function test_to_utc_converts_winter_and_summer_local_times(): void {
		$this->assertSame( '2026-01-15 09:00:00', WPB_Datetime::to_utc( '2026-01-15 10:00' ), 'Winter time must be one hour behind UTC.' );
		$this->assertSame( '2026-07-15 08:00:00', WPB_Datetime::to_utc( '2026-07-15 10:00' ), 'Summer time must be two hours behind UTC.' );
	}

	/**
	 * Rule: the helper accepts an HTML datetime-local value and an ISO string with an offset.
	 *
	 * @return void
	 */
	public function test_to_utc_accepts_html_input_and_iso_string_with_offset(): void {
		$this->assertSame( '2026-01-15 09:00:00', WPB_Datetime::to_utc( '2026-01-15T10:00' ), 'The value of an <input type="datetime-local"> is site-local time.' );
		$this->assertSame( '2026-01-15 09:00:00', WPB_Datetime::to_utc( '2026-01-15T10:00:00+01:00' ), 'An explicit +01:00 offset must be honoured.' );
		$this->assertSame( '2026-07-15 08:00:00', WPB_Datetime::to_utc( '2026-07-15T10:00:00+02:00' ), 'An explicit +02:00 offset must be honoured.' );
	}

	/**
	 * Rule: to_local() returns the same wall clock time the booking was made for.
	 *
	 * @return void
	 */
	public function test_to_local_round_trips_to_the_same_wall_clock_time(): void {
		$winter = WPB_Datetime::to_utc( '2026-01-15 10:00' );
		$summer = WPB_Datetime::to_utc( '2026-07-15 10:00' );

		$this->assertSame( '2026-01-15 10:00', WPB_Datetime::to_local( (string) $winter ) );
		$this->assertSame( '2026-07-15 10:00', WPB_Datetime::to_local( (string) $summer ) );
	}

	/**
	 * Rule: add_minutes/diff_minutes stay exact across the 2026-03-29 02:00 -> 03:00 jump.
	 *
	 * @return void
	 */
	public function test_add_minutes_and_diff_minutes_are_exact_across_dst_change(): void {
		$before = '2026-03-29 00:59:00';
		$after  = WPB_Datetime::add_minutes( $before, 1 );

		$this->assertSame( '2026-03-29 01:00:00', $after, 'One UTC minute later must be exactly one minute later, regardless of the local clock.' );
		$this->assertSame( 1, WPB_Datetime::diff_minutes( $before, $after ) );
		$this->assertSame( '2026-03-29 01:59', WPB_Datetime::to_local( $before ) );
		$this->assertSame( '2026-03-29 03:00', WPB_Datetime::to_local( $after ), 'The local clock skips 02:00 when it jumps forward.' );

		$this->assertSame( '2026-03-29 02:30:00', WPB_Datetime::add_minutes( '2026-03-29 01:30:00', 60 ) );
		$this->assertSame( 180, WPB_Datetime::diff_minutes( '2026-03-28 23:00:00', '2026-03-29 02:00:00' ) );
	}

	/**
	 * Rule: an unparseable input returns null instead of a bogus timestamp.
	 *
	 * @return void
	 */
	public function test_to_utc_returns_null_for_an_unparseable_input(): void {
		$this->assertNull( WPB_Datetime::to_utc( 'not a date' ) );
		$this->assertNull( WPB_Datetime::to_utc( '' ) );
	}
}

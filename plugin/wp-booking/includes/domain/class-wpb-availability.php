<?php
/**
 * Availability engine.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Answers one question: when can this resource take this service?
 *
 * The engine is deliberately pure computation over three inputs (weekly hours, date exceptions,
 * existing bookings) so the same logic serves the admin calendar, the public form and the REST
 * API. One implementation means the three can never disagree about what is free.
 */
final class WPB_Availability {

	/**
	 * Granularity of the generated slots, in minutes.
	 */
	const STEP_MINUTES = 15;

	/**
	 * Booking repository, used for conflict lookups.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $bookings;

	/**
	 * Constructor.
	 *
	 * @param WPB_Booking_Repository|null $bookings Repository injection.
	 */
	public function __construct( $bookings = null ) {
		$this->bookings = $bookings ? $bookings : new WPB_Booking_Repository();
	}

	/**
	 * Weekly hours grouped by weekday.
	 *
	 * @param int $resource_id Resource id.
	 * @return array<int,array<int,array{start:string,end:string}>>
	 */
	public function week( $resource_id ) {
		global $wpdb;

		$table = WPB_Schema::table( 'schedules' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE resource_id = %d ORDER BY weekday ASC, start_time ASC", (int) $resource_id ),
			ARRAY_A
		);

		$week = array_fill( 0, 7, array() );

		foreach ( (array) $rows as $row ) {
			$day                 = (int) $row['weekday'];
			$week[ $day ][]      = array(
				'start' => substr( $row['start_time'], 0, 5 ),
				'end'   => substr( $row['end_time'], 0, 5 ),
			);
		}

		return $week;
	}

	/**
	 * Replace the weekly hours of a resource.
	 *
	 * @param int                                $resource_id Resource id.
	 * @param array<int,array<int,array<string,string>>> $week Weekday => intervals.
	 * @return void
	 */
	public function save_week( $resource_id, array $week ) {
		global $wpdb;

		$table = WPB_Schema::table( 'schedules' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $table, array( 'resource_id' => (int) $resource_id ), array( '%d' ) );

		for ( $day = 0; $day <= 6; $day++ ) {
			if ( empty( $week[ $day ] ) || ! is_array( $week[ $day ] ) ) {
				continue;
			}

			foreach ( $week[ $day ] as $interval ) {
				$start = $this->sanitize_time( isset( $interval['start'] ) ? $interval['start'] : '' );
				$end   = $this->sanitize_time( isset( $interval['end'] ) ? $interval['end'] : '' );

				if ( ! $start || ! $end || $end <= $start ) {
					continue;
				}

				$wpdb->insert(
					$table,
					array(
						'resource_id' => (int) $resource_id,
						'weekday'     => $day,
						'start_time'  => $start . ':00',
						'end_time'    => $end . ':00',
					),
					array( '%d', '%d', '%s', '%s' )
				);
			}
		}
	}

	/**
	 * Give a new resource a sensible week so it is bookable immediately.
	 *
	 * @param int $resource_id Resource id.
	 * @return void
	 */
	public function seed_default_week( $resource_id ) {
		$week = array();

		for ( $day = 1; $day <= 5; $day++ ) {
			$week[ $day ] = array(
				array(
					'start' => '09:00',
					'end'   => '18:00',
				),
			);
		}

		$this->save_week( $resource_id, $week );
	}

	/**
	 * Exception configured for a date, if any.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $local_date  Y-m-d.
	 * @return array<string,mixed>|null
	 */
	public function exception_for( $resource_id, $local_date ) {
		global $wpdb;

		$table = WPB_Schema::table( 'exceptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE resource_id = %d AND exception_date = %s", (int) $resource_id, $local_date ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * All date exceptions of a resource, soonest first.
	 *
	 * @param int $resource_id Resource id.
	 * @return array<int,array<string,mixed>>
	 */
	public function exceptions( $resource_id ) {
		global $wpdb;

		$table = WPB_Schema::table( 'exceptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE resource_id = %d ORDER BY exception_date ASC", (int) $resource_id ),
			ARRAY_A
		);
	}

	/**
	 * Create, update or remove a date exception.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $local_date  Y-m-d.
	 * @param bool   $closed      Whole day closed.
	 * @param string $start       H:i when not closed.
	 * @param string $end         H:i when not closed.
	 * @param string $note        Free text.
	 * @return true|WP_Error
	 */
	public function save_exception( $resource_id, $local_date, $closed, $start = '', $end = '', $note = '' ) {
		global $wpdb;

		$table = WPB_Schema::table( 'exceptions' );
		$date  = $this->sanitize_date( $local_date );

		if ( ! $date ) {
			return new WP_Error( 'wpb_invalid_date', __( 'That date is not valid.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		$this->delete_exception( $resource_id, $date );

		if ( $closed ) {
			$data = array(
				'resource_id'    => (int) $resource_id,
				'exception_date' => $date,
				'closed'         => 1,
				'start_time'     => null,
				'end_time'       => null,
				'note'           => sanitize_text_field( $note ),
			);

			$wpdb->insert( $table, $data, array( '%d', '%s', '%d', '%s', '%s', '%s' ) );

			return true;
		}

		$start = $this->sanitize_time( $start );
		$end   = $this->sanitize_time( $end );

		if ( ! $start || ! $end || $end <= $start ) {
			return new WP_Error( 'wpb_invalid_hours', __( 'The opening window is not valid.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		$wpdb->insert(
			$table,
			array(
				'resource_id'    => (int) $resource_id,
				'exception_date' => $date,
				'closed'         => 0,
				'start_time'     => $start . ':00',
				'end_time'       => $end . ':00',
				'note'           => sanitize_text_field( $note ),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		return true;
	}

	/**
	 * Remove a date exception.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $local_date  Y-m-d.
	 * @return void
	 */
	public function delete_exception( $resource_id, $local_date ) {
		global $wpdb;

		$table = WPB_Schema::table( 'exceptions' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$table,
			array(
				'resource_id'    => (int) $resource_id,
				'exception_date' => $local_date,
			),
			array( '%d', '%s' )
		);
	}

	/**
	 * Opening intervals for one local date, after applying exceptions.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $local_date  Y-m-d.
	 * @return array<int,array{start:string,end:string}>
	 */
	public function hours_for( $resource_id, $local_date ) {
		$exception = $this->exception_for( $resource_id, $local_date );

		if ( $exception ) {
			if ( (int) $exception['closed'] ) {
				return array();
			}

			return array(
				array(
					'start' => substr( (string) $exception['start_time'], 0, 5 ),
					'end'   => substr( (string) $exception['end_time'], 0, 5 ),
				),
			);
		}

		$week  = $this->week( $resource_id );
		$today = WPB_Datetime::weekday( $local_date );

		return isset( $week[ $today ] ) ? $week[ $today ] : array();
	}

	/**
	 * Free slots for a resource and service on a local date.
	 *
	 * @param int    $resource_id Resource id.
	 * @param int    $service_id  Service id.
	 * @param string $local_date  Y-m-d.
	 * @return array<int,array{start:string,start_utc:string,end_utc:string}>
	 */
	public function slots( $resource_id, $service_id, $local_date ) {
		$service = ( new WPB_Service_Repository() )->find( $service_id );

		if ( ! $service || 'active' !== $service['status'] ) {
			return array();
		}

		$date = $this->sanitize_date( $local_date );

		if ( ! $date ) {
			return array();
		}

		$duration = max( 5, (int) $service['duration_min'] );
		$before   = max( 0, (int) $service['buffer_before_min'] );
		$after    = max( 0, (int) $service['buffer_after_min'] );
		$now_utc  = WPB_Datetime::now_utc();
		$slots    = array();

		foreach ( $this->hours_for( $resource_id, $date ) as $window ) {
			$cursor      = $this->minutes( $window['start'] );
			$window_end  = $this->minutes( $window['end'] );

			while ( ( $cursor + $duration ) <= $window_end ) {
				$start_local = $date . ' ' . $this->format_minutes( $cursor );
				$end_local   = $date . ' ' . $this->format_minutes( $cursor + $duration );

				$start_utc = WPB_Datetime::to_utc( $start_local );
				$end_utc   = WPB_Datetime::to_utc( $end_local );

				if ( $start_utc && $end_utc && $start_utc > $now_utc ) {
					$block_start = WPB_Datetime::add_minutes( $start_utc, -$before );
					$block_end   = WPB_Datetime::add_minutes( $end_utc, $after );

					if ( empty( $this->bookings->conflicts( $resource_id, $block_start, $block_end ) ) ) {
						$slots[] = array(
							'start'     => $this->format_minutes( $cursor, 'H:i' ),
							'start_utc' => $start_utc,
							'end_utc'   => $end_utc,
						);
					}
				}

				$cursor += self::STEP_MINUTES;
			}
		}

		return $slots;
	}

	/**
	 * Whether a UTC window fits the opening hours of its local date.
	 *
	 * Returns true when the resource has no schedule at all, so a resource created outside the
	 * admin (seed data, import) stays bookable instead of silently refusing every request.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $start_utc   UTC start.
	 * @param string $end_utc     UTC end.
	 * @return bool
	 */
	public function is_within_hours( $resource_id, $start_utc, $end_utc ) {
		$date = WPB_Datetime::local_date( $start_utc );

		if ( $date !== WPB_Datetime::local_date( $end_utc ) ) {
			return false; // Appointments must start and end on the same local day.
		}

		$week = $this->week( $resource_id );
		$has_any = false;

		foreach ( $week as $intervals ) {
			if ( ! empty( $intervals ) ) {
				$has_any = true;
				break;
			}
		}

		if ( ! $has_any && ! $this->exception_for( $resource_id, $date ) ) {
			return true;
		}

		$start = substr( WPB_Datetime::to_local( $start_utc, 'H:i' ), 0, 5 );
		$end   = substr( WPB_Datetime::to_local( $end_utc, 'H:i' ), 0, 5 );

		foreach ( $this->hours_for( $resource_id, $date ) as $window ) {
			if ( $start >= $window['start'] && $end <= $window['end'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate an H:i or H:i:s time.
	 *
	 * @param string $time Raw time.
	 * @return string Empty string when invalid.
	 */
	private function sanitize_time( $time ) {
		$time = substr( trim( (string) $time ), 0, 5 );

		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			return '';
		}

		return $time;
	}

	/**
	 * Validate a Y-m-d date.
	 *
	 * @param string $date Raw date.
	 * @return string Empty string when invalid.
	 */
	private function sanitize_date( $date ) {
		$date = trim( (string) $date );
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d', $date );

		if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return '';
		}

		return $date;
	}

	/**
	 * Minutes since midnight for an H:i value.
	 *
	 * @param string $time H:i.
	 * @return int
	 */
	private function minutes( $time ) {
		list( $hours, $minutes ) = array_pad( explode( ':', (string) $time ), 2, '0' );

		return ( (int) $hours * 60 ) + (int) $minutes;
	}

	/**
	 * Format minutes since midnight.
	 *
	 * @param int    $minutes Minutes.
	 * @param string $format  Output format.
	 * @return string
	 */
	private function format_minutes( $minutes, $format = 'H:i:s' ) {
		$minutes = max( 0, (int) $minutes );
		$hours   = intdiv( $minutes, 60 );
		$mins    = $minutes % 60;

		return ( 'H:i' === $format )
			? sprintf( '%02d:%02d', $hours, $mins )
			: sprintf( '%02d:%02d:00', $hours, $mins );
	}
}

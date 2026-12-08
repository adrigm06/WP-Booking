<?php
/**
 * Metrics.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Aggregated numbers behind the admin metrics screen.
 *
 * The screen must not contain SQL, and two screens asking the same question must get the same
 * answer, so every aggregate lives here and returns presentation-ready values.
 *
 * Durations are summed in PHP with WPB_Datetime::diff_minutes() instead of a database date
 * function: the plugin has to behave identically on MySQL and on the SQLite drop-in used for
 * local development, and date arithmetic is the one place where the two disagree. Counts and
 * money are still aggregated by the database, where they are cheap and portable.
 *
 * Every method normalises the range before using it, so a value that came from a request is only
 * ever compared after it has been proven to be a real UTC date.
 */
final class WPB_Metrics {

	/**
	 * Upper bound of upcoming(), so a caller cannot ask for the whole table by accident.
	 */
	const MAX_UPCOMING = 50;

	/**
	 * Minutes in one week.
	 */
	const WEEK_MINUTES = 10080;

	/**
	 * SQL expression that counts a row as revenue.
	 *
	 * A booking is revenue when the money actually arrived (payment_status "paid") and the
	 * appointment was delivered or is still going to be (confirmed or completed). A paid
	 * booking that was later cancelled or marked as a no-show is not income.
	 */
	const REVENUE_CASE = "CASE WHEN b.payment_status = 'paid' AND b.status IN ('confirmed', 'completed') THEN b.amount_cents ELSE 0 END";

	/**
	 * Counts, money and rates for one period.
	 *
	 * @param string $from_utc Inclusive start, UTC "Y-m-d H:i:s".
	 * @param string $to_utc   Inclusive end, UTC "Y-m-d H:i:s".
	 * @return array<string,int|float> Summary values.
	 */
	public function summary( $from_utc, $to_utc ) {
		global $wpdb;

		list( $from, $to ) = $this->range( $from_utc, $to_utc );

		$table = WPB_Schema::table( 'bookings' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$sql = $wpdb->prepare(
			"SELECT status, COUNT(*) AS total FROM {$table} WHERE start_at >= %s AND start_at <= %s GROUP BY status",
			$from,
			$to
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$counts = array(
			'pending'   => 0,
			'confirmed' => 0,
			'completed' => 0,
			'cancelled' => 0,
			'no_show'   => 0,
		);

		$total = 0;

		foreach ( (array) $rows as $row ) {
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';
			$count  = isset( $row['total'] ) ? (int) $row['total'] : 0;

			$total += $count;

			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] = $count;
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$sql = $wpdb->prepare(
			"SELECT COALESCE(SUM(amount_cents), 0) FROM {$table} WHERE start_at >= %s AND start_at <= %s AND payment_status = 'paid' AND status IN ('confirmed', 'completed')",
			$from,
			$to
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$revenue = (int) $wpdb->get_var( $sql );

		return array(
			'bookings_total'    => $total,
			'confirmed'         => $counts['confirmed'],
			'completed'         => $counts['completed'],
			'cancelled'         => $counts['cancelled'],
			'no_show'           => $counts['no_show'],
			'pending'           => $counts['pending'],
			'revenue_cents'     => $revenue,
			'no_show_rate'      => $this->rate( $counts['no_show'], $total ),
			'cancellation_rate' => $this->rate( $counts['cancelled'], $total ),
		);
	}

	/**
	 * Bookings, booked time, revenue and no-shows per resource.
	 *
	 * @param string $from_utc Inclusive start, UTC "Y-m-d H:i:s".
	 * @param string $to_utc   Inclusive end, UTC "Y-m-d H:i:s".
	 * @return array<int,array<string,int|string>> One row per resource with bookings in the range.
	 */
	public function by_resource( $from_utc, $to_utc ) {
		global $wpdb;

		list( $from, $to ) = $this->range( $from_utc, $to_utc );

		$bookings  = WPB_Schema::table( 'bookings' );
		$resources = WPB_Schema::table( 'resources' );
		$revenue   = self::REVENUE_CASE;

		/*
		 * LEFT JOIN, not INNER: a booking whose resource was deleted still counts as a booking,
		 * and hiding it would make the per-resource table disagree with the summary above it.
		 */
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables and the revenue expression are code.
		$sql = $wpdb->prepare(
			"SELECT b.resource_id,
				r.name AS resource_name,
				COUNT(*) AS bookings,
				SUM(CASE WHEN b.status = 'no_show' THEN 1 ELSE 0 END) AS no_shows,
				SUM( {$revenue} ) AS revenue_cents
			FROM {$bookings} b
			LEFT JOIN {$resources} r ON r.id = b.resource_id
			WHERE b.start_at >= %s AND b.start_at <= %s
			GROUP BY b.resource_id, r.name
			ORDER BY bookings DESC, r.name ASC",
			$from,
			$to
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$minutes = $this->durations( $from, $to );
		$result  = array();

		foreach ( (array) $rows as $row ) {
			$resource_id = isset( $row['resource_id'] ) ? (int) $row['resource_id'] : 0;

			$result[] = array(
				'resource_name' => isset( $row['resource_name'] ) && null !== $row['resource_name'] ? (string) $row['resource_name'] : '',
				'bookings'      => isset( $row['bookings'] ) ? (int) $row['bookings'] : 0,
				'minutes'       => isset( $minutes[ $resource_id ] ) ? (int) $minutes[ $resource_id ] : 0,
				'revenue_cents' => isset( $row['revenue_cents'] ) ? (int) $row['revenue_cents'] : 0,
				'no_shows'      => isset( $row['no_shows'] ) ? (int) $row['no_shows'] : 0,
			);
		}

		return $result;
	}

	/**
	 * Bookings and revenue per service.
	 *
	 * @param string $from_utc Inclusive start, UTC "Y-m-d H:i:s".
	 * @param string $to_utc   Inclusive end, UTC "Y-m-d H:i:s".
	 * @return array<int,array<string,int|string>> One row per service with bookings in the range.
	 */
	public function by_service( $from_utc, $to_utc ) {
		global $wpdb;

		list( $from, $to ) = $this->range( $from_utc, $to_utc );

		$bookings = WPB_Schema::table( 'bookings' );
		$services = WPB_Schema::table( 'services' );
		$revenue  = self::REVENUE_CASE;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tables and the revenue expression are code.
		$sql = $wpdb->prepare(
			"SELECT b.service_id,
				s.name AS service_name,
				COUNT(*) AS bookings,
				SUM( {$revenue} ) AS revenue_cents
			FROM {$bookings} b
			LEFT JOIN {$services} s ON s.id = b.service_id
			WHERE b.start_at >= %s AND b.start_at <= %s
			GROUP BY b.service_id, s.name
			ORDER BY bookings DESC, s.name ASC",
			$from,
			$to
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows   = $wpdb->get_results( $sql, ARRAY_A );
		$result = array();

		foreach ( (array) $rows as $row ) {
			$result[] = array(
				'service_name'  => isset( $row['service_name'] ) && null !== $row['service_name'] ? (string) $row['service_name'] : '',
				'bookings'      => isset( $row['bookings'] ) ? (int) $row['bookings'] : 0,
				'revenue_cents' => isset( $row['revenue_cents'] ) ? (int) $row['revenue_cents'] : 0,
			);
		}

		return $result;
	}

	/**
	 * Booked minutes against the opening hours of the period.
	 *
	 * Open minutes are the weekly schedule summed over every resource that has one, multiplied by
	 * the whole weeks in the range. That is an approximation by design: date exceptions and
	 * holidays are not subtracted, so the percentage is a lower bound on demand, not an exact
	 * capacity figure. A partial week still counts as one week, otherwise a one-day range would
	 * report an infinite occupancy.
	 *
	 * @param string $from_utc Inclusive start, UTC "Y-m-d H:i:s".
	 * @param string $to_utc   Inclusive end, UTC "Y-m-d H:i:s".
	 * @return array<string,int|float> booked_minutes, open_minutes and percentage.
	 */
	public function occupancy( $from_utc, $to_utc ) {
		global $wpdb;

		list( $from, $to ) = $this->range( $from_utc, $to_utc );

		$booked_minutes = array_sum( $this->durations( $from, $to ) );

		$schedules = WPB_Schema::table( 'schedules' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$rows = $wpdb->get_results( "SELECT resource_id, start_time, end_time FROM {$schedules} ORDER BY resource_id ASC", ARRAY_A );

		$weekly = array();

		foreach ( (array) $rows as $row ) {
			$resource_id = isset( $row['resource_id'] ) ? (int) $row['resource_id'] : 0;
			$start       = $this->time_to_minutes( isset( $row['start_time'] ) ? $row['start_time'] : '' );
			$end         = $this->time_to_minutes( isset( $row['end_time'] ) ? $row['end_time'] : '' );

			if ( $resource_id <= 0 || null === $start || null === $end || $end <= $start ) {
				continue;
			}

			/*
			 * The key exists as soon as the resource has one usable interval, which is what
			 * "resources that have at least one schedule" means: a resource without rows adds
			 * nothing to the opening hours of the business.
			 */
			if ( ! isset( $weekly[ $resource_id ] ) ) {
				$weekly[ $resource_id ] = 0;
			}

			$weekly[ $resource_id ] += ( $end - $start );
		}

		$weekly_minutes = (int) array_sum( $weekly );
		$span_minutes   = max( 0, WPB_Datetime::diff_minutes( $from, $to ) );
		$weeks          = max( 1, (int) floor( $span_minutes / self::WEEK_MINUTES ) );
		$open_minutes   = $weekly_minutes * $weeks;

		return array(
			'booked_minutes' => (int) $booked_minutes,
			'open_minutes'   => (int) $open_minutes,
			'percentage'     => $open_minutes > 0 ? round( ( $booked_minutes / $open_minutes ) * 100, 1 ) : 0.0,
		);
	}

	/**
	 * The next appointments that still hold their slot.
	 *
	 * @param int $limit How many to return, 5 by default.
	 * @return array<int,array<string,mixed>> Bookings ordered by start.
	 */
	public function upcoming( $limit = 5 ) {
		global $wpdb;

		$limit = (int) $limit;
		$limit = ( $limit > 0 ) ? min( $limit, self::MAX_UPCOMING ) : 5;

		$bookings  = WPB_Schema::table( 'bookings' );
		$services  = WPB_Schema::table( 'services' );
		$resources = WPB_Schema::table( 'resources' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are code.
		$sql = $wpdb->prepare(
			"SELECT b.id, b.customer_name, b.start_at, b.end_at, b.status,
				s.name AS service_name,
				r.name AS resource_name
			FROM {$bookings} b
			LEFT JOIN {$services} s ON s.id = b.service_id
			LEFT JOIN {$resources} r ON r.id = b.resource_id
			WHERE b.start_at >= %s AND b.status IN ('pending', 'confirmed')
			ORDER BY b.start_at ASC
			LIMIT %d",
			WPB_Datetime::now_utc(),
			$limit
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Minutes booked per resource, cancelled appointments excluded.
	 *
	 * Only the three columns needed are selected: summing in SQL would need TIMESTAMPDIFF(),
	 * which the SQLite drop-in does not implement, and fetching every column of every booking
	 * just to subtract two of them wastes memory on a busy site.
	 *
	 * @param string $from UTC start, already normalised.
	 * @param string $to   UTC end, already normalised.
	 * @return array<int,int> Minutes keyed by resource id.
	 */
	private function durations( $from, $to ) {
		global $wpdb;

		$table = WPB_Schema::table( 'bookings' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$sql = $wpdb->prepare(
			"SELECT b.resource_id, b.start_at, b.end_at FROM {$table} b WHERE b.start_at >= %s AND b.start_at <= %s AND b.status <> 'cancelled'",
			$from,
			$to
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$minutes = array();

		foreach ( (array) $rows as $row ) {
			$resource_id = isset( $row['resource_id'] ) ? (int) $row['resource_id'] : 0;

			if ( ! isset( $minutes[ $resource_id ] ) ) {
				$minutes[ $resource_id ] = 0;
			}

			$duration = WPB_Datetime::diff_minutes( $row['start_at'], $row['end_at'] );

			if ( $duration > 0 ) {
				$minutes[ $resource_id ] += $duration;
			}
		}

		return $minutes;
	}

	/**
	 * Percentage of a part with one decimal, never a division by zero.
	 *
	 * @param int $part  Rows of the status being measured.
	 * @param int $total Rows in the period.
	 * @return float Percentage between 0 and 100.
	 */
	private function rate( $part, $total ) {
		$total = (int) $total;

		if ( $total <= 0 ) {
			return 0.0;
		}

		return round( ( (int) $part / $total ) * 100, 1 );
	}

	/**
	 * Normalise a requested range.
	 *
	 * A value that is not a real UTC datetime is replaced by the current month, and a reversed
	 * range is swapped instead of producing an empty period: the endpoint of the whole chain is a
	 * human typing dates into two inputs, and "the days I asked for, in the order I asked for"
	 * is always more useful than an empty page.
	 *
	 * @param string $from_utc Requested start.
	 * @param string $to_utc   Requested end.
	 * @return array{0:string,1:string} UTC start and end in database format.
	 */
	private function range( $from_utc, $to_utc ) {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		$default_from = $now->modify( 'first day of this month' )->format( WPB_Datetime::DB_FORMAT );
		$default_to   = $now->modify( 'last day of this month' )->format( 'Y-m-d 23:59:59' );

		$from = $this->boundary( $from_utc, $default_from );
		$to   = $this->boundary( $to_utc, $default_to );

		// Both values are "Y-m-d H:i:s", so a string comparison is a chronological comparison.
		if ( $from > $to ) {
			return array( $to, $from );
		}

		return array( $from, $to );
	}

	/**
	 * One validated UTC boundary.
	 *
	 * The format round-trip is the important part: createFromFormat() happily turns 2026-02-31
	 * into March, so a value is only accepted when formatting it back gives the same string.
	 *
	 * @param string $value    Requested value.
	 * @param string $fallback Value to use when it is not a valid UTC datetime.
	 * @return string Valid UTC datetime.
	 */
	private function boundary( $value, $fallback ) {
		$value = is_string( $value ) ? trim( $value ) : '';

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return $fallback;
		}

		$date = DateTimeImmutable::createFromFormat( WPB_Datetime::DB_FORMAT, $value, new DateTimeZone( 'UTC' ) );

		if ( ! $date || $date->format( WPB_Datetime::DB_FORMAT ) !== $value ) {
			return $fallback;
		}

		return $value;
	}

	/**
	 * Minutes since midnight of a stored time value.
	 *
	 * @param string $time Time as stored by the schedules table, "HH:MM:SS".
	 * @return int|null Minutes, or null when the value is not a valid time.
	 */
	private function time_to_minutes( $time ) {
		$time = trim( (string) $time );

		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $time, $matches ) ) {
			return null;
		}

		return ( (int) $matches[1] * 60 ) + (int) $matches[2];
	}
}

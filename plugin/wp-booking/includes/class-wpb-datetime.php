<?php
/**
 * Date and time helpers.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts between the site timezone and the UTC stored in the database.
 *
 * Every timezone bug in a booking plugin comes from the same mistake: storing a local wall clock
 * and comparing it with another local wall clock. The database only ever holds UTC; local time
 * exists at the edges (forms, emails, calendar) and only for as long as it takes to convert.
 */
final class WPB_Datetime {

	/**
	 * Database format.
	 */
	const DB_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Current time in UTC, ready for the database.
	 *
	 * @return string
	 */
	public static function now_utc() {
		return gmdate( self::DB_FORMAT );
	}

	/**
	 * Convert a local input string to UTC.
	 *
	 * Accepts what an HTML form sends (`2026-05-01T09:00`), what a human types (`2026-05-01 09:00`)
	 * and a full ISO string with offset. Anything ambiguous is interpreted in the site timezone,
	 * which is what an admin typing a time means.
	 *
	 * @param string $input Local date/time string.
	 * @return string|null UTC in database format, or null when unparseable.
	 */
	public static function to_utc( $input ) {
		$input = trim( (string) $input );

		if ( '' === $input ) {
			return null;
		}

		$input = str_replace( 'T', ' ', $input );
		$input = preg_replace( '/\s+/', ' ', $input );

		try {
			if ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $input ) ) {
				// The string already carries an offset: honour it instead of the site timezone.
				$date = new DateTimeImmutable( $input );
			} else {
				$date = new DateTimeImmutable( $input, wp_timezone() );
			}

			return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DB_FORMAT );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * UTC timestamp as shown to a human, in the site timezone.
	 *
	 * @param string $utc    UTC database value.
	 * @param string $format Output format.
	 * @return string
	 */
	public static function to_local( $utc, $format = 'Y-m-d H:i' ) {
		if ( empty( $utc ) || '0000-00-00 00:00:00' === $utc ) {
			return '';
		}

		try {
			$date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );

			return $date->setTimezone( wp_timezone() )->format( $format );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * Value for an <input type="datetime-local">.
	 *
	 * @param string $utc UTC database value.
	 * @return string
	 */
	public static function to_input( $utc ) {
		return self::to_local( $utc, 'Y-m-d\TH:i' );
	}

	/**
	 * Site-local calendar date of a UTC instant.
	 *
	 * @param string $utc UTC database value.
	 * @return string Y-m-d
	 */
	public static function local_date( $utc ) {
		return self::to_local( $utc, 'Y-m-d' );
	}

	/**
	 * Add minutes to a UTC value.
	 *
	 * @param string $utc     UTC database value.
	 * @param int    $minutes Minutes to add, may be negative.
	 * @return string
	 */
	public static function add_minutes( $utc, $minutes ) {
		$date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );

		return $date->modify( sprintf( '%+d minutes', (int) $minutes ) )->format( self::DB_FORMAT );
	}

	/**
	 * Minutes between two UTC values.
	 *
	 * @param string $from UTC database value.
	 * @param string $to   UTC database value.
	 * @return int
	 */
	public static function diff_minutes( $from, $to ) {
		$start = new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) );
		$end   = new DateTimeImmutable( $to, new DateTimeZone( 'UTC' ) );

		return (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
	}

	/**
	 * Day of week (0 = Sunday) for a site-local date.
	 *
	 * @param string $local_date Y-m-d in site time.
	 * @return int
	 */
	public static function weekday( $local_date ) {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d', $local_date, wp_timezone() );

		return $date ? (int) $date->format( 'w' ) : 0;
	}

	/**
	 * Combine a site-local date and a H:i:s time into a local datetime string.
	 *
	 * @param string $local_date Y-m-d.
	 * @param string $time       H:i or H:i:s.
	 * @return string
	 */
	public static function local_combine( $local_date, $time ) {
		$time = substr( (string) $time, 0, 5 );

		return $local_date . ' ' . $time;
	}

	/**
	 * Weekday names starting at the configured first day of the week.
	 *
	 * @return array<int,string> Keyed by 0-6 with Sunday = 0.
	 */
	public static function weekday_names() {
		return array(
			0 => __( 'Sunday', 'wp-booking' ),
			1 => __( 'Monday', 'wp-booking' ),
			2 => __( 'Tuesday', 'wp-booking' ),
			3 => __( 'Wednesday', 'wp-booking' ),
			4 => __( 'Thursday', 'wp-booking' ),
			5 => __( 'Friday', 'wp-booking' ),
			6 => __( 'Saturday', 'wp-booking' ),
		);
	}
}

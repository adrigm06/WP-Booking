<?php
/**
 * iCalendar feeds.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-resource iCalendar subscription feed.
 *
 * The feed exists so staff can subscribe to their own calendar in Outlook, Google Calendar or
 * Apple Calendar and see the bookings without opening wp-admin. It is deliberately read-only and
 * covers a fixed window (30 days back, 180 forward) instead of the whole table: a calendar client
 * re-downloads the feed on every refresh, so its size is the site's problem.
 *
 * The only credential is a signed key in the URL. It keeps the feed usable from a calendar client,
 * which cannot log in, while an address somebody made up from the resource id gets a 404. Even with
 * the key, the feed publishes appointment times and the service name only: no customer name, no
 * contact details and no portal token.
 */
final class WPB_iCal {

	/**
	 * Query var carrying the resource id.
	 */
	const QUERY_VAR = 'wpb_ical_resource';

	/**
	 * Query parameter carrying the signed key.
	 */
	const KEY_PARAM = 'key';

	/**
	 * Days before today included in the feed.
	 */
	const PAST_DAYS = 30;

	/**
	 * Days after today included in the feed.
	 */
	const FUTURE_DAYS = 180;

	/**
	 * Bookings repository.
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
	 * Register the rewrite rule, the query var and the responder.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		/*
		 * Before redirect_canonical (priority 10): the feed is served from a virtual path that has
		 * no page behind it, and a canonical redirect would answer with the home page instead.
		 */
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 1 );
	}

	/**
	 * Rewrite /wpb-ical/<resource>/ onto the query var.
	 *
	 * @return void
	 */
	public function add_rewrite_rule() {
		add_rewrite_rule(
			'^wpb-ical/(\d+)/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	/**
	 * Make the resource id readable with get_query_var().
	 *
	 * @param string[] $vars Public query vars.
	 * @return string[]
	 */
	public function add_query_var( $vars ) {
		if ( ! is_array( $vars ) ) {
			$vars = array();
		}

		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Stream the feed when the current request carries a resource id.
	 *
	 * @return void
	 */
	public function maybe_serve() {
		$raw = get_query_var( self::QUERY_VAR );

		if ( ! is_scalar( $raw ) ) {
			return;
		}

		$raw = trim( (string) $raw );

		if ( '' === $raw ) {
			return;
		}

		$resource_id = absint( $raw );

		/*
		 * A missing or wrong key is answered exactly like a resource nobody owns: the caller learns
		 * nothing, so the signature cannot be discovered by asking for feed after feed.
		 */
		if ( ! $resource_id || ! $this->has_valid_key( $resource_id ) ) {
			$this->not_found();
		}

		$resource = ( new WPB_Resource_Repository() )->find( $resource_id );

		if ( ! $resource ) {
			$this->not_found();
		}

		$calendar = $this->build_feed( $resource_id, $resource );

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="' . $this->file_name( $resource_id ) . '"' );
		header( 'X-Robots-Tag: noindex, nofollow', true );

		echo $calendar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar body, escaped per RFC 5545.
		exit;
	}

	/**
	 * Public URL of a resource feed.
	 *
	 * The URL carries the signature that authorises it, so the address cannot be derived from the
	 * resource id alone. Falls back to the query var form on sites that keep plain permalinks, so a
	 * subscription keeps working whatever the permalink setting is.
	 *
	 * @param int $resource_id Resource id.
	 * @return string Empty string when the id is not a positive integer.
	 */
	public static function feed_url( $resource_id ) {
		$resource_id = absint( $resource_id );

		if ( ! $resource_id ) {
			return '';
		}

		$key = self::signature( $resource_id );

		if ( get_option( 'permalink_structure' ) ) {
			return add_query_arg( self::KEY_PARAM, $key, home_url( user_trailingslashit( 'wpb-ical/' . $resource_id ) ) );
		}

		return add_query_arg(
			array(
				self::QUERY_VAR => $resource_id,
				self::KEY_PARAM => $key,
			),
			home_url( '/' )
		);
	}

	/**
	 * Signature that authorises a resource feed.
	 *
	 * Keyed with the site's auth salt, so it cannot be recomputed without the database and changes
	 * when the salt does. Only the first 32 hex characters are kept: enough to make guessing
	 * hopeless, short enough to stay readable when somebody types the URL into a calendar client.
	 *
	 * @param int $resource_id Resource id.
	 * @return string
	 */
	private static function signature( $resource_id ) {
		return substr( hash_hmac( 'sha256', 'wpb-ical-' . $resource_id, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Whether the current request carries the signature of this resource.
	 *
	 * hash_equals() compares in constant time, so a wrong key cannot be narrowed down by timing a
	 * series of guesses.
	 *
	 * @param int $resource_id Resource id.
	 * @return bool
	 */
	private function has_valid_key( $resource_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signed key is the credential, not a nonce.
		$key = isset( $_GET[ self::KEY_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::KEY_PARAM ] ) ) : '';

		if ( '' === $key ) {
			return false;
		}

		return hash_equals( self::signature( $resource_id ), $key );
	}

	/**
	 * Build the calendar body.
	 *
	 * Only statuses that hold the slot are exported: a cancelled appointment must not sit in
	 * someone's calendar as if it still occupied the time. DTSTART and DTEND are written straight
	 * from the stored UTC columns, with no timezone conversion, because the database already
	 * holds the absolute instant.
	 *
	 * @param int                 $resource_id Resource id.
	 * @param array<string,mixed> $resource    Resource row.
	 * @return string
	 */
	private function build_feed( $resource_id, array $resource ) {
		$now  = WPB_Datetime::now_utc();
		$rows = $this->bookings->in_range(
			WPB_Datetime::add_minutes( $now, -1 * self::PAST_DAYS * 24 * 60 ),
			WPB_Datetime::add_minutes( $now, self::FUTURE_DAYS * 24 * 60 ),
			$resource_id
		);

		$host  = $this->site_host();
		$stamp = gmdate( 'Ymd\THis\Z' );

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//WP Booking//NONSGML WP Booking//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
		);

		$resource_name = isset( $resource['name'] ) ? trim( (string) $resource['name'] ) : '';

		if ( '' !== $resource_name ) {
			$lines[] = 'X-WR-CALNAME:' . self::escape_text( $resource_name );
		}

		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$status = isset( $row['status'] ) ? (string) $row['status'] : '';

			if ( ! in_array( $status, WPB_Booking_Repository::blocking_statuses(), true ) ) {
				continue;
			}

			$start = self::utc_basic( isset( $row['start_at'] ) ? $row['start_at'] : '' );
			$end   = self::utc_basic( isset( $row['end_at'] ) ? $row['end_at'] : '' );

			if ( '' === $start || '' === $end ) {
				continue;
			}

			$booking_id   = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$service_name = isset( $row['service_name'] ) ? trim( (string) $row['service_name'] ) : '';

			/*
			 * The customer name is deliberately left out: the feed is reachable by anyone holding the
			 * URL, so who the appointment belongs to is not the subscriber's business.
			 */
			$summary = $service_name;

			if ( '' === $summary ) {
				$summary = __( 'Appointment', 'wp-booking' );
			}

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . sprintf( 'wpb-booking-%d@%s', $booking_id, $host );
			$lines[] = 'DTSTAMP:' . $stamp;
			$lines[] = 'DTSTART:' . $start;
			$lines[] = 'DTEND:' . $end;
			$lines[] = 'SUMMARY:' . self::escape_text( $summary );
			$lines[] = 'DESCRIPTION:' . self::escape_text(
				sprintf(
					/* translators: %s: booking status. */
					__( 'Status: %s', 'wp-booking' ),
					$status
				)
			);
			$lines[] = 'LOCATION:';
			$lines[] = 'STATUS:CONFIRMED';
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Filename advertised in the Content-Disposition header.
	 *
	 * @param int $resource_id Resource id.
	 * @return string
	 */
	private function file_name( $resource_id ) {
		return sprintf( 'wp-booking-%d.ics', absint( $resource_id ) );
	}

	/**
	 * Host used to make the UID unique across sites.
	 *
	 * Two installations that both export booking 42 must not be read as the same event by a
	 * calendar client.
	 *
	 * @return string
	 */
	private function site_host() {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return 'site';
		}

		$host = preg_replace( '/[^A-Za-z0-9.\-]/', '', $host );

		return ( is_string( $host ) && '' !== $host ) ? $host : 'site';
	}

	/**
	 * Answer 404 for a feed nobody owns and stop the request.
	 *
	 * @return void
	 */
	private function not_found() {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );

		echo esc_html__( 'This calendar does not exist.', 'wp-booking' );
		exit;
	}

	/**
	 * UTC MySQL value as an iCalendar date-time.
	 *
	 * `2026-05-01 09:00:00` becomes `20260501T090000Z`. The value is already UTC, so nothing is
	 * converted; anything that is not a full date-time is dropped instead of producing a broken
	 * event that makes the whole feed unreadable.
	 *
	 * @param mixed $utc UTC MySQL value.
	 * @return string Empty string when the value cannot be read.
	 */
	private static function utc_basic( $utc ) {
		if ( ! is_scalar( $utc ) ) {
			return '';
		}

		$digits = preg_replace( '/[^0-9]/', '', (string) $utc );

		if ( ! is_string( $digits ) || 14 !== strlen( $digits ) ) {
			return '';
		}

		return $digits . 'Z';
	}

	/**
	 * Escape an iCalendar text value per RFC 5545.
	 *
	 * Backslashes are doubled first, otherwise the escape sequences added afterwards would be
	 * escaped again.
	 *
	 * @param mixed $value Raw text.
	 * @return string
	 */
	private static function escape_text( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = (string) $value;
		$value = str_replace( "\r\n", "\n", $value );
		$value = str_replace( "\r", "\n", $value );
		$value = str_replace( '\\', '\\\\', $value );
		$value = str_replace( ';', '\\;', $value );
		$value = str_replace( ',', '\\,', $value );
		$value = str_replace( "\n", '\\n', $value );

		return $value;
	}
}

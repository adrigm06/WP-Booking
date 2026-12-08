<?php
/**
 * Booking repository.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes bookings and their audit trail.
 */
final class WPB_Booking_Repository extends WPB_Repository {

	/**
	 * Statuses that still hold the slot.
	 *
	 * A cancelled or completed booking stays in the table for history, but must not block new
	 * appointments, otherwise the calendar fills with invisible ghosts.
	 *
	 * @return string[]
	 */
	public static function blocking_statuses() {
		return array( 'pending', 'confirmed' );
	}

	/**
	 * Logical table name.
	 *
	 * @return string
	 */
	public function table_name() {
		return 'bookings';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string,string>
	 */
	protected function columns() {
		return array(
			'resource_id'     => '%d',
			'service_id'      => '%d',
			'customer_name'   => '%s',
			'customer_email'  => '%s',
			'customer_phone'  => '%s',
			'start_at'        => '%s',
			'end_at'          => '%s',
			'block_start'     => '%s',
			'block_end'       => '%s',
			'status'          => '%s',
			'payment_status'  => '%s',
			'amount_cents'    => '%d',
			'token'           => '%s',
			'notes'           => '%s',
			'created_at'      => '%s',
			'updated_at'      => '%s',
		);
	}

	/**
	 * Conflicting bookings for a resource, ignoring terminal statuses.
	 *
	 * Two ranges overlap when each starts before the other ends. Comparing ids is not enough,
	 * and comparing only the start is exactly the bug that the UNIQUE index cannot catch.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $block_start Widened window start, UTC MySQL format.
	 * @param string $block_end   Widened window end, UTC MySQL format.
	 * @param int    $exclude_id  Booking to ignore, used when rescheduling.
	 * @return array<int,array<string,mixed>>
	 */
	public function conflicts( $resource_id, $block_start, $block_end, $exclude_id = 0 ) {
		global $wpdb;

		$table    = $this->table();
		$statuses = self::blocking_statuses();
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		/*
		 * Overlap test: the stored window starts before the new one ends, AND ends after the new
		 * one starts. The arguments therefore go in the opposite order to the parameters in the
		 * method signature: $block_end is compared against block_start and vice versa. Getting
		 * this order wrong still looks plausible (it becomes a containment test) and the UNIQUE
		 * index hides it for identical start times, so it is pinned by a test.
		 */
		$args = array_merge(
			array( (int) $resource_id ),
			$statuses,
			array( $block_end, $block_start )
		);

		$sql = "SELECT * FROM {$table}
			WHERE resource_id = %d
			AND status IN ({$in})
			AND block_start < %s
			AND block_end > %s";

		if ( $exclude_id ) {
			$sql   .= ' AND id <> %d';
			$args[] = (int) $exclude_id;
		}

		$sql .= ' ORDER BY block_start ASC';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table and IN list are code.
		$sql = $wpdb->prepare( $sql, $args );

		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Paginated list for the admin table.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function paginate( array $args = array() ) {
		global $wpdb;

		$table    = $this->table();
		$services = WPB_Schema::table( 'services' );
		$resources = WPB_Schema::table( 'resources' );

		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = ( $page - 1 ) * $per_page;
		$status   = isset( $args['status'] ) ? sanitize_key( $args['status'] ) : '';
		$search   = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $status ) {
			$where[]  = 'b.status = %s';
			$params[] = $status;
		}

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(b.customer_name LIKE %s OR b.customer_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} b WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$list_sql = "SELECT b.*, s.name AS service_name, r.name AS resource_name
			FROM {$table} b
			LEFT JOIN {$services} s ON s.id = b.service_id
			LEFT JOIN {$resources} r ON r.id = b.resource_id
			WHERE {$where_sql}
			ORDER BY b.start_at DESC
			LIMIT %d OFFSET %d";

		$list_params   = $params;
		$list_params[] = $per_page;
		$list_params[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Bookings inside a UTC window, for the calendar.
	 *
	 * @param string $from        UTC start.
	 * @param string $to          UTC end.
	 * @param int    $resource_id Optional resource filter.
	 * @return array<int,array<string,mixed>>
	 */
	public function in_range( $from, $to, $resource_id = 0 ) {
		global $wpdb;

		$table    = $this->table();
		$services = WPB_Schema::table( 'services' );
		$resources = WPB_Schema::table( 'resources' );

		$sql    = "SELECT b.*, s.name AS service_name, r.name AS resource_name
			FROM {$table} b
			LEFT JOIN {$services} s ON s.id = b.service_id
			LEFT JOIN {$resources} r ON r.id = b.resource_id
			WHERE b.start_at >= %s AND b.start_at <= %s";
		$params = array( $from, $to );

		if ( $resource_id ) {
			$sql     .= ' AND b.resource_id = %d';
			$params[] = (int) $resource_id;
		}

		$sql .= ' ORDER BY b.start_at ASC';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
	}

	/**
	 * Find a booking by its public portal token.
	 *
	 * @param string $token Token.
	 * @return array<string,mixed>|null
	 */
	public function find_by_token( $token ) {
		global $wpdb;

		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32,64}$/', $token ) ) {
			return null;
		}

		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * Counts per status, for the dashboard.
	 *
	 * @return array<string,int>
	 */
	public function status_counts() {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );

		$counts = array(
			'pending'   => 0,
			'confirmed' => 0,
			'completed' => 0,
			'cancelled' => 0,
			'no_show'   => 0,
		);

		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Append an audit entry.
	 *
	 * @param int    $booking_id Booking id.
	 * @param string $event      Event key.
	 * @param string $message    Human readable detail.
	 * @param string $actor      Who did it: user login, email or "system".
	 * @return void
	 */
	public function add_event( $booking_id, $event, $message = '', $actor = 'system' ) {
		global $wpdb;

		$wpdb->insert(
			WPB_Schema::table( 'booking_events' ),
			array(
				'booking_id' => (int) $booking_id,
				'event'      => sanitize_key( $event ),
				'actor'      => sanitize_text_field( $actor ),
				'message'    => wp_kses_post( $message ),
				'created_at' => $this->now(),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Audit trail for one booking.
	 *
	 * @param int $booking_id Booking id.
	 * @return array<int,array<string,mixed>>
	 */
	public function events( $booking_id ) {
		global $wpdb;

		$table = WPB_Schema::table( 'booking_events' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d ORDER BY id ASC", (int) $booking_id ), ARRAY_A );
	}
}

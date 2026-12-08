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

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- table and IN list are code; $sql is prepared here.
		$sql = $wpdb->prepare( $sql, $args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is prepared on the call above.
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
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table is code; prepare() runs when filters exist, no placeholders otherwise.
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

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

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names are code; $list_sql is prepared here.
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

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names are code; $sql is prepared here.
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
	 * Serialise writers for one resource.
	 *
	 * The overlap check is a read followed by a write. Without a lock between them, two requests
	 * can both read "free" and both write, which is the classic time-of-check/time-of-use race.
	 * Taking the resource row FOR UPDATE makes the second transaction wait until the first commits
	 * and then re-read the bookings table, so it sees the booking it would have duplicated.
	 *
	 * On SQLite the statement is skipped: the driver opens every transaction with BEGIN IMMEDIATE,
	 * which already excludes concurrent writers, and "FOR UPDATE" is not part of its grammar.
	 *
	 * @param int $resource_id Resource id.
	 * @return bool True when the resource is locked or the engine serialises by itself.
	 */
	public function lock_resource( $resource_id ) {
		global $wpdb;

		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return true;
		}

		$resources = WPB_Schema::table( 'resources' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$locked = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$resources} WHERE id = %d FOR UPDATE", (int) $resource_id ) );

		// A missing row means the resource was deleted under us; the caller's insert will fail.
		return null !== $locked;
	}

	/**
	 * Take the database-level lock for a slot.
	 *
	 * Returns false when the unique index rejects the insert, which means another request took the
	 * slot between our application check and this write. That is the race the check cannot win.
	 *
	 * @param int    $resource_id Resource id.
	 * @param string $start_at    UTC start.
	 * @param int    $booking_id  Booking that owns the lock.
	 * @return bool
	 */
	public function acquire_slot( $resource_id, $start_at, $booking_id ) {
		global $wpdb;

		$table = WPB_Schema::table( 'slot_locks' );

		$inserted = $wpdb->insert(
			$table,
			array(
				'resource_id' => (int) $resource_id,
				'start_at'    => $start_at,
				'booking_id'  => (int) $booking_id,
				'created_at'  => $this->now(),
			),
			array( '%d', '%s', '%d', '%s' )
		);

		return (bool) $inserted;
	}

	/**
	 * Release the lock held by a booking.
	 *
	 * Called whenever a booking stops holding its slot (cancel, complete, no-show, delete), which is
	 * what lets the same time be booked again later.
	 *
	 * @param int $booking_id Booking id.
	 * @return void
	 */
	public function release_slot( $booking_id ) {
		global $wpdb;

		$wpdb->delete(
			WPB_Schema::table( 'slot_locks' ),
			array( 'booking_id' => (int) $booking_id ),
			array( '%d' )
		);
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

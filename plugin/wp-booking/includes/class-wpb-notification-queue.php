<?php
/**
 * Notification queue.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores every outgoing message as a row before it becomes an email.
 *
 * A queue is what makes delivery observable and retryable. Sending inside the booking request
 * would tie the success of a database write to an SMTP connection; recording the intent first
 * means the booking always survives, a failed message is visible, and a retry is a database
 * update instead of a lost notification. This class owns every SQL statement for the table, so
 * the rest of the plugin only moves rows between the four states.
 */
final class WPB_Notification_Queue {

	/**
	 * Waiting to be sent.
	 */
	const STATUS_PENDING = 'pending';

	/**
	 * Handed to the mailer successfully.
	 */
	const STATUS_SENT = 'sent';

	/**
	 * Retries exhausted.
	 */
	const STATUS_FAILED = 'failed';

	/**
	 * No longer relevant: the booking was deleted or cancelled before the message went out.
	 */
	const STATUS_SKIPPED = 'skipped';

	/**
	 * Attempts after which a row stops being retried.
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Minutes added per attempt when a send fails.
	 */
	const RETRY_MINUTES = 15;

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		return WPB_Schema::table( 'notifications' );
	}

	/**
	 * Record a message that must be sent.
	 *
	 * @param int    $booking_id    Booking id.
	 * @param string $type          Notification type, for example customer-created.
	 * @param string $recipient     Email address.
	 * @param int    $delay_minutes Minutes from now until the message is due.
	 * @return int|WP_Error Queue row id.
	 */
	public function enqueue( $booking_id, $type, $recipient, $delay_minutes = 0 ) {
		global $wpdb;

		$booking_id = absint( $booking_id );
		$type       = sanitize_key( $type );
		$recipient  = sanitize_email( $recipient );

		if ( ! $booking_id || '' === $type ) {
			return new WP_Error(
				'wpb_invalid_notification',
				__( 'A notification needs a booking and a type.', 'wp-booking' ),
				array( 'status' => 400 )
			);
		}

		if ( ! is_email( $recipient ) ) {
			return new WP_Error(
				'wpb_invalid_recipient',
				__( 'A notification needs a valid recipient address.', 'wp-booking' ),
				array( 'status' => 400 )
			);
		}

		$table = self::table();
		$now   = WPB_Datetime::now_utc();
		$when  = WPB_Datetime::add_minutes( $now, max( 0, (int) $delay_minutes ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (booking_id, type, recipient, status, attempts, scheduled_at, created_at) VALUES (%d, %s, %s, %s, %d, %s, %s)",
				$booking_id,
				$type,
				$recipient,
				self::STATUS_PENDING,
				0,
				$when,
				$now
			)
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'wpb_queue_failed',
				$wpdb->last_error ? $wpdb->last_error : __( 'The notification could not be queued.', 'wp-booking' )
			);
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Pending rows whose scheduled time has arrived.
	 *
	 * @param int $limit Maximum rows returned.
	 * @return array<int,array<string,mixed>>
	 */
	public function due( $limit = 20 ) {
		global $wpdb;

		$table = self::table();
		$limit = max( 1, (int) $limit );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND scheduled_at <= %s ORDER BY scheduled_at ASC, id ASC LIMIT %d",
				self::STATUS_PENDING,
				WPB_Datetime::now_utc(),
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * One queue row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function find( $id ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * Mark a row as delivered.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public function mark_sent( $id ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, sent_at = %s, last_error = NULL WHERE id = %d",
				self::STATUS_SENT,
				WPB_Datetime::now_utc(),
				(int) $id
			)
		);

		return false !== $updated;
	}

	/**
	 * Record a failed attempt.
	 *
	 * Only pending rows are touched: a row that already reached the mailer must never be sent
	 * twice because a later step threw an exception. Every attempt is counted, and the next
	 * attempt waits longer than the previous one, up to MAX_ATTEMPTS.
	 *
	 * @param int    $id    Row id.
	 * @param string $error Why it failed.
	 * @return bool True when the row was updated.
	 */
	public function mark_failed( $id, $error ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, attempts, status FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );

		if ( ! $row || self::STATUS_PENDING !== $row['status'] ) {
			return false;
		}

		$attempts = (int) $row['attempts'] + 1;
		$failed   = $attempts >= self::MAX_ATTEMPTS;
		$message  = sanitize_textarea_field( (string) $error );

		if ( $failed ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, attempts = %d, last_error = %s WHERE id = %d",
					self::STATUS_FAILED,
					$attempts,
					$message,
					(int) $id
				)
			);

			return false !== $updated;
		}

		$next = WPB_Datetime::add_minutes( WPB_Datetime::now_utc(), $attempts * self::RETRY_MINUTES );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, attempts = %d, last_error = %s, scheduled_at = %s WHERE id = %d",
				self::STATUS_PENDING,
				$attempts,
				$message,
				$next,
				(int) $id
			)
		);

		return false !== $updated;
	}

	/**
	 * Mark a single row as no longer relevant.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public function mark_skipped( $id ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE id = %d AND status = %s",
				self::STATUS_SKIPPED,
				(int) $id,
				self::STATUS_PENDING
			)
		);

		return false !== $updated;
	}

	/**
	 * Skip every pending message of a booking.
	 *
	 * @param int    $booking_id Booking id.
	 * @param string $type       Optional type to restrict the cancellation to.
	 * @return int|false Rows skipped.
	 */
	public function cancel_for_booking( $booking_id, $type = '' ) {
		global $wpdb;

		$table = self::table();
		$type  = sanitize_key( $type );
		$args  = array( self::STATUS_SKIPPED, self::STATUS_PENDING, absint( $booking_id ) );
		$sql   = "UPDATE {$table} SET status = %s WHERE status = %s AND booking_id = %d";

		if ( '' !== $type ) {
			$sql   .= ' AND type = %s';
			$args[] = $type;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is code; $sql is prepared here.
		return $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Row counts per status, for the dashboard and for diagnostics.
	 *
	 * @return array<string,int>
	 */
	public function counts() {
		global $wpdb;

		$table = self::table();
		$counts = array(
			self::STATUS_PENDING => 0,
			self::STATUS_SENT    => 0,
			self::STATUS_FAILED  => 0,
			self::STATUS_SKIPPED => 0,
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is code, aggregate has no parameters.
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}
}

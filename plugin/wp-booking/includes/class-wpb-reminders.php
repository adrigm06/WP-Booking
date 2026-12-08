<?php
/**
 * Reminders and queue processing.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedules reminders and delivers whatever the notification queue says is due.
 *
 * WP-Cron is only a trigger: the work is a database query for due rows plus one email per row,
 * so a missed cron run delays a message instead of losing it. The five minute interval keeps
 * reminders close to their scheduled time while the volume of queries stays trivial.
 */
final class WPB_Reminders {

	/**
	 * Cron hook that processes the queue.
	 */
	const CRON_HOOK = 'wpb_process_notifications';

	/**
	 * Cron interval name.
	 */
	const INTERVAL = 'wpb_five_minutes';

	/**
	 * Rows processed per run.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Notification queue.
	 *
	 * @var WPB_Notification_Queue
	 */
	private $queue;

	/**
	 * Mailer.
	 *
	 * @var WPB_Mailer
	 */
	private $mailer;

	/**
	 * Bookings repository, also used for the audit trail.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $bookings;

	/**
	 * Constructor.
	 *
	 * @param WPB_Notification_Queue|null $queue    Queue injection.
	 * @param WPB_Mailer|null             $mailer   Mailer injection.
	 * @param WPB_Booking_Repository|null $bookings Repository injection.
	 */
	public function __construct( $queue = null, $mailer = null, $bookings = null ) {
		$this->queue    = $queue ? $queue : new WPB_Notification_Queue();
		$this->mailer   = $mailer ? $mailer : new WPB_Mailer();
		$this->bookings = $bookings ? $bookings : new WPB_Booking_Repository();
	}

	/**
	 * Register the cron interval and the worker.
	 *
	 * The recurring event is scheduled here instead of only on activation, so a site whose cron
	 * entry was removed (or that upgraded from a version without it) heals on the next request.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_interval' ) );
		add_action( self::CRON_HOOK, array( $this, 'process' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::CRON_HOOK );
		}
	}

	/**
	 * Add the five minute interval to the cron schedules.
	 *
	 * @param array<string,array<string,mixed>> $schedules Existing schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public function add_interval( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}

		if ( ! isset( $schedules[ self::INTERVAL ] ) ) {
			$schedules[ self::INTERVAL ] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every five minutes (WP Booking)', 'wp-booking' ),
			);
		}

		return $schedules;
	}

	/**
	 * Send every due message, up to the batch size.
	 *
	 * One broken row must not stop the run: each message is isolated, and a row that throws is
	 * failed instead of aborting the remaining queue.
	 *
	 * @return int Rows processed.
	 */
	public function process() {
		$rows      = $this->queue->due( self::BATCH_SIZE );
		$processed = 0;

		foreach ( (array) $rows as $row ) {
			try {
				$this->send_row( $row );
			} catch ( Throwable $e ) {
				$this->queue->mark_failed( (int) $row['id'], $e->getMessage() );
			}

			++$processed;
		}

		return $processed;
	}

	/**
	 * Render, send and record one queue row.
	 *
	 * This is the only place where a message actually leaves the site, for cron runs and for
	 * the immediate attempt after a booking write alike. It therefore owns the delivery outcome:
	 * the queue row is marked, and the booking audit trail records sent or failed.
	 *
	 * @param array<string,mixed> $row Queue row.
	 * @return bool True when the message was handed to the mailer.
	 */
	public function send_row( array $row ) {
		$id         = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$booking_id = isset( $row['booking_id'] ) ? (int) $row['booking_id'] : 0;
		$type       = isset( $row['type'] ) ? sanitize_key( $row['type'] ) : '';
		$recipient  = isset( $row['recipient'] ) ? sanitize_email( $row['recipient'] ) : '';
		$booking    = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			$this->queue->mark_skipped( $id );

			return false;
		}

		/*
		 * A cancelled booking no longer produces messages, except the cancellation notice itself:
		 * that one is queued after the status already changed, and a failed attempt must still be
		 * retried like any other message.
		 */
		if ( 'cancelled' === $booking['status'] && 'customer-cancelled' !== $type ) {
			$this->queue->mark_skipped( $id );

			return false;
		}

		/*
		 * A reminder for an appointment that is no longer active, or that has already started,
		 * is noise: skip it instead of retrying.
		 */
		if ( 'customer-reminder' === $type ) {
			$active = in_array( $booking['status'], WPB_Booking_Repository::blocking_statuses(), true );
			$future = strtotime( $booking['start_at'] . ' UTC' ) > time();

			if ( ! $active || ! $future ) {
				$this->queue->mark_skipped( $id );

				return false;
			}
		}

		$message = $this->build( $type, $booking );

		if ( ! $message ) {
			$this->queue->mark_skipped( $id );

			return false;
		}

		if ( '' === $message['body'] ) {
			$this->queue->mark_failed( $id, __( 'The email template produced an empty message.', 'wp-booking' ) );
			$this->record_failure( $booking_id, $row, $message['label'], $recipient );

			return false;
		}

		if ( ! $this->mailer->send( $recipient, $message['subject'], $message['body'] ) ) {
			$this->queue->mark_failed( $id, __( 'wp_mail() could not send the message.', 'wp-booking' ) );
			$this->record_failure( $booking_id, $row, $message['label'], $recipient );

			return false;
		}

		$this->queue->mark_sent( $id );

		$this->bookings->add_event(
			$booking_id,
			'email_sent',
			sprintf(
				/* translators: 1: message label, 2: email address. */
				__( '%1$s sent to %2$s.', 'wp-booking' ),
				$message['label'],
				$recipient
			),
			'system'
		);

		return true;
	}

	/**
	 * Record a failed delivery in the booking audit trail.
	 *
	 * The label names the message and the body is never stored: the audit trail is history, not
	 * a copy of the mailbox.
	 *
	 * @param int                 $booking_id Booking id.
	 * @param array<string,mixed> $row        Queue row.
	 * @param string              $label      Human readable message label.
	 * @param string              $recipient  Email address.
	 * @return void
	 */
	private function record_failure( $booking_id, array $row, $label, $recipient ) {
		$this->bookings->add_event(
			$booking_id,
			'email_failed',
			sprintf(
				/* translators: 1: message label, 2: email address, 3: attempt number, 4: maximum attempts. */
				__( '%1$s to %2$s failed (attempt %3$d of %4$d).', 'wp-booking' ),
				$label,
				$recipient,
				min( (int) ( isset( $row['attempts'] ) ? $row['attempts'] : 0 ) + 1, WPB_Notification_Queue::MAX_ATTEMPTS ),
				WPB_Notification_Queue::MAX_ATTEMPTS
			),
			'system'
		);
	}

	/**
	 * Queue the customer reminder for a booking.
	 *
	 * Any previous pending reminder is cancelled first, so rescheduling moves one reminder
	 * instead of multiplying them. Nothing is queued when reminders are disabled, the customer
	 * has no address, the booking is not active, or the reminder time already passed.
	 *
	 * @param int $booking_id Booking id.
	 * @return bool True when a reminder was queued.
	 */
	public function schedule_for_booking( $booking_id ) {
		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return false;
		}

		$this->queue->cancel_for_booking( (int) $booking['id'], 'customer-reminder' );

		if ( ! WPB_Settings::get( 'reminder_enabled' ) ) {
			return false;
		}

		if ( ! in_array( $booking['status'], WPB_Booking_Repository::blocking_statuses(), true ) ) {
			return false;
		}

		$email = sanitize_email( (string) $booking['customer_email'] );

		if ( ! is_email( $email ) ) {
			return false;
		}

		$hours    = max( 1, (int) WPB_Settings::get( 'reminder_hours' ) );
		$when_utc = WPB_Datetime::add_minutes( $booking['start_at'], -1 * $hours * 60 );
		$now_utc  = WPB_Datetime::now_utc();

		if ( $when_utc <= $now_utc ) {
			return false;
		}

		$delay = max( 0, WPB_Datetime::diff_minutes( $now_utc, $when_utc ) );

		return ! is_wp_error( $this->queue->enqueue( (int) $booking['id'], 'customer-reminder', $email, $delay ) );
	}

	/**
	 * Subject and body for one notification type.
	 *
	 * @param string              $type    Notification type.
	 * @param array<string,mixed> $booking Booking row.
	 * @return array{subject:string,body:string,label:string}|null Null for an unknown type.
	 */
	private function build( $type, array $booking ) {
		$type   = sanitize_key( $type );
		$title  = WPB_Mailer::title( $type );
		$labels = array(
			'customer-created'     => __( 'Booking confirmation email', 'wp-booking' ),
			'admin-created'        => __( 'New booking alert', 'wp-booking' ),
			'customer-confirmed'   => __( 'Booking confirmed email', 'wp-booking' ),
			'customer-cancelled'   => __( 'Booking cancelled email', 'wp-booking' ),
			'customer-rescheduled' => __( 'Booking rescheduled email', 'wp-booking' ),
			'customer-reminder'    => __( 'Appointment reminder email', 'wp-booking' ),
		);

		if ( '' === $title || ! isset( $labels[ $type ] ) ) {
			return null;
		}

		$service  = ( new WPB_Service_Repository() )->find( $booking['service_id'] );
		$resource = ( new WPB_Resource_Repository() )->find( $booking['resource_id'] );
		$business = (string) WPB_Settings::get( 'business_name' );

		if ( '' === $business ) {
			$business = get_bloginfo( 'name' );
		}

		$data = array(
			'title'         => $title,
			'booking'       => $booking,
			'service_name'  => $service ? $service['name'] : '',
			'resource_name' => $resource ? $resource['name'] : '',
			'portal_url'    => $this->portal_url( $booking ),
			'admin_url'     => admin_url( 'admin.php?page=' . WPB_Admin::SLUG_BOOKINGS ),
			'business_name' => $business,
			'local_start'   => $this->mailer->local_label( $booking['start_at'] ),
		);

		return array(
			/* translators: 1: business name, 2: message title. */
			'subject' => sprintf( __( '[%1$s] %2$s', 'wp-booking' ), $business, $title ),
			'body'    => $this->mailer->render( $type, $data ),
			'label'   => $labels[ $type ],
		);
	}

	/**
	 * Portal URL for a booking, when it has a token.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return string
	 */
	private function portal_url( array $booking ) {
		if ( empty( $booking['token'] ) ) {
			return '';
		}

		return WPB_Portal::url( $booking['token'] );
	}
}

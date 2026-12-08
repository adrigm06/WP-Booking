<?php
/**
 * Booking notifications.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns booking lifecycle events into queued emails.
 *
 * The notifier listens to the actions the booking service already fires, so no domain class
 * knows that email exists. It queues first and sends second: a message that cannot be delivered
 * stays in the queue as a row, and nothing here can undo a booking that was already committed.
 */
final class WPB_Notifier {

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
	 * Queue processor, used for the immediate attempt after a booking write.
	 *
	 * @var WPB_Reminders
	 */
	private $reminders;

	/**
	 * Queue row currently being attempted, so an unexpected failure can be recorded on it.
	 *
	 * @var int
	 */
	private $active_row = 0;

	/**
	 * Constructor.
	 *
	 * @param WPB_Notification_Queue|null $queue     Queue injection.
	 * @param WPB_Mailer|null             $mailer    Mailer injection.
	 * @param WPB_Booking_Repository|null $bookings  Repository injection.
	 * @param WPB_Reminders|null          $reminders Processor injection.
	 */
	public function __construct( $queue = null, $mailer = null, $bookings = null, $reminders = null ) {
		$this->queue     = $queue ? $queue : new WPB_Notification_Queue();
		$this->mailer    = $mailer ? $mailer : new WPB_Mailer();
		$this->bookings  = $bookings ? $bookings : new WPB_Booking_Repository();
		$this->reminders = $reminders ? $reminders : new WPB_Reminders( $this->queue, $this->mailer, $this->bookings );
	}

	/**
	 * Register the domain hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wpb_booking_created', array( $this, 'on_created' ), 10, 2 );
		add_action( 'wpb_booking_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( 'wpb_booking_rescheduled', array( $this, 'on_rescheduled' ), 10, 3 );
		add_action( 'wpb_booking_deleted', array( $this, 'on_deleted' ), 10, 3 );
	}

	/**
	 * A booking was created: welcome both sides and schedule the reminder.
	 *
	 * @param int                     $booking_id Booking id.
	 * @param array<string,mixed>|null $booking   Booking row.
	 * @return void
	 */
	public function on_created( $booking_id, $booking ) {
		$this->guard(
			(int) $booking_id,
			function () use ( $booking_id, $booking ) {
				$booking = $this->resolve_booking( $booking_id, $booking );

				if ( ! $booking ) {
					return;
				}

				if ( WPB_Settings::get( 'notify_customer' ) ) {
					$this->queue_and_send( $booking, 'customer-created' );
				}

				if ( WPB_Settings::get( 'notify_admin' ) ) {
					$this->queue_and_send( $booking, 'admin-created' );
				}

				$this->reminders->schedule_for_booking( (int) $booking['id'] );
			}
		);
	}

	/**
	 * A booking changed status: confirm or cancel on the customer's side.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param string                   $status     New status.
	 * @param string                   $old_status Previous status.
	 * @param array<string,mixed>|null $booking    Booking row.
	 * @return void
	 */
	public function on_status_changed( $booking_id, $status, $old_status, $booking ) {
		$this->guard(
			(int) $booking_id,
			function () use ( $booking_id, $status, $booking ) {
				$booking = $this->resolve_booking( $booking_id, $booking );

				if ( ! $booking ) {
					return;
				}

				$status = sanitize_key( $status );

				if ( 'confirmed' === $status ) {
					if ( WPB_Settings::get( 'notify_customer' ) ) {
						$this->queue_and_send( $booking, 'customer-confirmed' );
					}

					return;
				}

				if ( 'cancelled' === $status ) {
					$this->queue->cancel_for_booking( (int) $booking['id'], 'customer-reminder' );

					if ( WPB_Settings::get( 'notify_customer' ) ) {
						$this->queue_and_send( $booking, 'customer-cancelled' );
					}
				}
			}
		);
	}

	/**
	 * A booking moved: tell the customer and move the reminder with it.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param array<string,mixed>|null $booking    New booking row.
	 * @param array<string,mixed>|null $old        Previous booking row.
	 * @return void
	 */
	public function on_rescheduled( $booking_id, $booking, $old ) {
		$this->guard(
			(int) $booking_id,
			function () use ( $booking_id, $booking ) {
				$booking = $this->resolve_booking( $booking_id, $booking );

				if ( ! $booking ) {
					return;
				}

				if ( WPB_Settings::get( 'notify_customer' ) ) {
					$this->queue_and_send( $booking, 'customer-rescheduled' );
				}

				$this->reminders->schedule_for_booking( (int) $booking['id'] );
			}
		);
	}

	/**
	 * A booking was deleted: no queued message may talk about it any more.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param array<string,mixed>|null $booking    Deleted booking row.
	 * @param string                   $actor      Who deleted it.
	 * @return void
	 */
	public function on_deleted( $booking_id, $booking, $actor ) {
		$this->guard(
			(int) $booking_id,
			function () use ( $booking_id ) {
				$this->queue->cancel_for_booking( (int) $booking_id );
			}
		);
	}

	/**
	 * Queue one message and try it once, right now.
	 *
	 * A site without a cron runner still sends its first confirmation, because the row is
	 * handed to the queue processor immediately after being written. The processor owns the
	 * delivery outcome and records it in the booking audit trail.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @param string              $type    Notification type.
	 * @return void
	 */
	private function queue_and_send( array $booking, $type ) {
		$recipient = $this->recipient( $type, $booking );

		if ( '' === $recipient ) {
			return;
		}

		$row_id = $this->queue->enqueue( (int) $booking['id'], $type, $recipient );

		if ( is_wp_error( $row_id ) ) {
			$this->bookings->add_event(
				(int) $booking['id'],
				'email_failed',
				__( 'A notification could not be queued.', 'wp-booking' ),
				'system'
			);

			return;
		}

		$this->active_row = (int) $row_id;
		$row              = $this->queue->find( $row_id );

		if ( $row ) {
			$this->reminders->send_row( $row );
		}

		$this->active_row = 0;
	}

	/**
	 * Address a notification type is sent to.
	 *
	 * @param string              $type    Notification type.
	 * @param array<string,mixed> $booking Booking row.
	 * @return string Empty when there is no usable address.
	 */
	private function recipient( $type, array $booking ) {
		if ( 'admin-created' === $type ) {
			$email = sanitize_email( (string) WPB_Settings::get( 'admin_email' ) );

			if ( ! is_email( $email ) ) {
				$email = sanitize_email( (string) get_option( 'admin_email' ) );
			}

			return is_email( $email ) ? $email : '';
		}

		$email = sanitize_email( isset( $booking['customer_email'] ) ? $booking['customer_email'] : '' );

		return is_email( $email ) ? $email : '';
	}

	/**
	 * Booking row from the hook payload, falling back to a fresh read.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param array<string,mixed>|null $booking    Payload.
	 * @return array<string,mixed>|null
	 */
	private function resolve_booking( $booking_id, $booking ) {
		if ( is_array( $booking ) && ! empty( $booking['id'] ) ) {
			return $booking;
		}

		return $this->bookings->find( $booking_id );
	}

	/**
	 * Run a hook callback without letting an email problem reach the booking write.
	 *
	 * The booking service fires these actions after the transaction commits, so an exception
	 * would surface as a failed request for a booking that was already saved. It is swallowed
	 * here instead: the queue row is marked failed when one is in flight, the failure is
	 * recorded in the audit trail, and the caller sees nothing.
	 *
	 * @param int      $booking_id Booking id, for the audit trail.
	 * @param callable $callback   Hook work.
	 * @return void
	 */
	private function guard( $booking_id, $callback ) {
		try {
			$callback();
		} catch ( Throwable $e ) {
			$row              = (int) $this->active_row;
			$this->active_row = 0;

			try {
				if ( $row ) {
					$this->queue->mark_failed( $row, $e->getMessage() );
				}

				$this->bookings->add_event(
					(int) $booking_id,
					'email_failed',
					__( 'A notification could not be sent.', 'wp-booking' ),
					'system'
				);
			} catch ( Throwable $ignored ) {
				// Nothing left to do: the booking is already stored.
			}
		}
	}
}

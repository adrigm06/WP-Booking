<?php
/**
 * Outgoing webhooks.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Posts booking lifecycle events to an external URL.
 *
 * The integration is one option and one HTTP request: the site owner pastes a URL, and every
 * create, status change, reschedule and delete is announced there as JSON. Nothing in the
 * booking flow may depend on it, so a slow or broken endpoint can only cost a log line, never a
 * booking: the request is non-blocking, failures are swallowed, and the last one is remembered
 * in an option so the admin can see something is wrong.
 *
 * The booking token is never sent. It is the credential to the customer portal, and a webhook
 * consumer has no business holding an unbounded login into a customer's booking.
 */
final class WPB_Webhook {

	/**
	 * Option holding the destination URL.
	 */
	const OPTION_URL = 'wpb_webhook_url';

	/**
	 * Option holding the last delivery failure.
	 */
	const OPTION_LAST_ERROR = 'wpb_webhook_last_error';

	/**
	 * Request timeout in seconds. Only the connection handshake blocks the caller.
	 */
	const TIMEOUT = 10;

	/**
	 * Maximum characters of a failure message kept in the option.
	 */
	const ERROR_LENGTH = 300;

	/**
	 * Bookings repository, used only when a listener was called without the row.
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
	 * Listen to the booking lifecycle actions.
	 *
	 * Priority 20: the notifier and any other core listener act first on the same events, so the
	 * outgoing payload is built from a fully processed booking.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wpb_booking_created', array( $this, 'on_created' ), 20, 2 );
		add_action( 'wpb_booking_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_action( 'wpb_booking_rescheduled', array( $this, 'on_rescheduled' ), 20, 3 );
		add_action( 'wpb_booking_deleted', array( $this, 'on_deleted' ), 20, 3 );
	}

	/**
	 * A booking was created.
	 *
	 * @param int                     $booking_id Booking id.
	 * @param array<string,mixed>|null $booking   Booking row.
	 * @return void
	 */
	public function on_created( $booking_id, $booking ) {
		$this->notify( 'booking.created', $booking_id, $booking );
	}

	/**
	 * A booking changed status.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param string                   $status     New status.
	 * @param string                   $old_status Previous status.
	 * @param array<string,mixed>|null $booking    Booking row.
	 * @return void
	 */
	public function on_status_changed( $booking_id, $status, $old_status, $booking ) {
		$this->notify(
			'booking.status_changed',
			$booking_id,
			$booking,
			array(
				'previous_status' => is_scalar( $old_status ) ? (string) $old_status : '',
				'new_status'      => is_scalar( $status ) ? (string) $status : '',
			)
		);
	}

	/**
	 * A booking was moved to another time.
	 *
	 * @param int                      $booking_id  Booking id.
	 * @param array<string,mixed>|null $booking     Booking row after the move.
	 * @param array<string,mixed>|null $old_booking Booking row before the move.
	 * @return void
	 */
	public function on_rescheduled( $booking_id, $booking, $old_booking ) {
		$extra = array();

		if ( is_array( $old_booking ) ) {
			$extra['previous_start_at'] = isset( $old_booking['start_at'] ) ? (string) $old_booking['start_at'] : '';
			$extra['previous_end_at']   = isset( $old_booking['end_at'] ) ? (string) $old_booking['end_at'] : '';
		}

		$this->notify( 'booking.rescheduled', $booking_id, $booking, $extra );
	}

	/**
	 * A booking was deleted.
	 *
	 * The row is already gone from the table, so the payload is built from the snapshot the
	 * domain hands over.
	 *
	 * @param int                      $booking_id Booking id.
	 * @param array<string,mixed>|null $booking    Booking row before deletion.
	 * @param string                   $actor      Who deleted it.
	 * @return void
	 */
	public function on_deleted( $booking_id, $booking, $actor = 'system' ) {
		$this->notify(
			'booking.deleted',
			$booking_id,
			$booking,
			array( 'actor' => is_scalar( $actor ) ? (string) $actor : 'system' )
		);
	}

	/**
	 * Post one event to the configured endpoint.
	 *
	 * Never throws and never blocks: the request that created the booking must not fail, or wait,
	 * because an external service is down. Transport errors are the only failures observable with
	 * a non-blocking request, so they are the ones remembered.
	 *
	 * @param string              $event   Event name.
	 * @param array<string,mixed> $booking Booking row.
	 * @param array<string,mixed> $extra   Extra fields merged under "meta".
	 * @return void
	 */
	public function dispatch( $event, array $booking, array $extra = array() ): void {
		try {
			$url = $this->endpoint();

			if ( '' === $url ) {
				return;
			}

			$event = sanitize_text_field( (string) $event );

			$body = wp_json_encode(
				array(
					'event'     => $event,
					'site_url'  => home_url( '/' ),
					'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'booking'   => $this->booking_subset( $booking ),
					'meta'      => $extra,
				)
			);

			if ( ! is_string( $body ) || '' === $body ) {
				$this->remember_failure( $event, __( 'The event could not be encoded as JSON.', 'wp-booking' ) );

				return;
			}

			$response = wp_remote_post(
				$url,
				array(
					'timeout'  => self::TIMEOUT,
					'blocking' => false,
					'headers'  => array(
						'Content-Type'       => 'application/json',
						'X-WP-Booking-Event' => $event,
					),
					'body'     => $body,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->remember_failure( $event, $response->get_error_message() );

				return;
			}

			// A non-blocking request cannot report a remote failure, so it counts as a success.
			$this->forget_failure();
		} catch ( Throwable $error ) {
			$this->remember_failure( (string) $event, $error->getMessage() );
		}
	}

	/**
	 * Resolve a listener argument into a row and dispatch it.
	 *
	 * Listeners are wired with the arguments the domain broadcasts. Anything missing or of the
	 * wrong type is resolved from the repository rather than trusted, and a booking that cannot
	 * be read at all produces no request.
	 *
	 * @param string                   $event      Event name.
	 * @param int                      $booking_id Booking id.
	 * @param array<string,mixed>|null $booking    Booking row or null.
	 * @param array<string,mixed>      $extra      Extra fields merged under "meta".
	 * @return void
	 */
	private function notify( $event, $booking_id, $booking, array $extra = array() ) {
		try {
			$row = is_array( $booking ) ? $booking : null;

			if ( null === $row ) {
				$booking_id = absint( $booking_id );
				$row        = $booking_id ? $this->bookings->find( $booking_id ) : null;
			}

			if ( ! is_array( $row ) ) {
				return;
			}

			$this->dispatch( $event, $row, $extra );
		} catch ( Throwable $error ) {
			$this->remember_failure( (string) $event, $error->getMessage() );
		}
	}

	/**
	 * Configured destination, validated.
	 *
	 * The option is written by an administrator, so the check is about shape, not ownership: an
	 * empty or non-HTTP value means webhooks are off, and nothing is attempted.
	 *
	 * @return string Empty string when no usable URL is stored.
	 */
	private function endpoint() {
		$raw = get_option( self::OPTION_URL, '' );

		if ( ! is_string( $raw ) ) {
			return '';
		}

		$raw = trim( $raw );

		if ( '' === $raw ) {
			return '';
		}

		$scheme = wp_parse_url( $raw, PHP_URL_SCHEME );

		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return '';
		}

		$url = esc_url_raw( $raw, array( 'http', 'https' ) );

		if ( ! is_string( $url ) || '' === $url || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * The part of a booking an external system may know.
	 *
	 * An explicit whitelist instead of the whole row: the token, the notes and the phone number
	 * stay on this site, and a later column cannot leak by being added to the table.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return array<string,mixed>
	 */
	private function booking_subset( array $booking ) {
		return array(
			'id'             => isset( $booking['id'] ) ? (int) $booking['id'] : 0,
			'status'         => isset( $booking['status'] ) && is_scalar( $booking['status'] ) ? (string) $booking['status'] : '',
			'payment_status' => isset( $booking['payment_status'] ) && is_scalar( $booking['payment_status'] ) ? (string) $booking['payment_status'] : '',
			'start_at'       => isset( $booking['start_at'] ) && is_scalar( $booking['start_at'] ) ? (string) $booking['start_at'] : '',
			'end_at'         => isset( $booking['end_at'] ) && is_scalar( $booking['end_at'] ) ? (string) $booking['end_at'] : '',
			'service_id'     => isset( $booking['service_id'] ) ? (int) $booking['service_id'] : 0,
			'resource_id'    => isset( $booking['resource_id'] ) ? (int) $booking['resource_id'] : 0,
			'customer_name'  => isset( $booking['customer_name'] ) && is_scalar( $booking['customer_name'] ) ? sanitize_text_field( (string) $booking['customer_name'] ) : '',
			'customer_email' => isset( $booking['customer_email'] ) && is_scalar( $booking['customer_email'] ) ? sanitize_email( (string) $booking['customer_email'] ) : '',
			'amount_cents'   => isset( $booking['amount_cents'] ) ? (int) $booking['amount_cents'] : 0,
		);
	}

	/**
	 * Store the last delivery failure.
	 *
	 * One option, overwritten each time: the question it answers is "is the endpoint still
	 * broken", not "what happened last month", and a growing log in wp_options is a bug.
	 *
	 * @param string $event   Event name.
	 * @param string $message Failure message.
	 * @return void
	 */
	private function remember_failure( $event, $message ) {
		try {
			update_option(
				self::OPTION_LAST_ERROR,
				array(
					'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'event'     => sanitize_text_field( (string) $event ),
					'message'   => mb_substr( sanitize_text_field( (string) $message ), 0, self::ERROR_LENGTH ),
				),
				false
			);
		} catch ( Throwable $error ) {
			// Bookkeeping about a failure must not become a failure of its own.
		}
	}

	/**
	 * Clear the stored failure after a request was handed to the transport.
	 *
	 * @return void
	 */
	private function forget_failure() {
		try {
			if ( false !== get_option( self::OPTION_LAST_ERROR, false ) ) {
				delete_option( self::OPTION_LAST_ERROR );
			}
		} catch ( Throwable $error ) {
			// Asking whether a stored failure exists must not fail either.
		}
	}
}

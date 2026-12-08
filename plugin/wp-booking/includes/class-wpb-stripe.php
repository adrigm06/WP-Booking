<?php
/**
 * Stripe Checkout payments.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Optional card payments through Stripe Checkout.
 *
 * Two rules shape this class. Nothing charges automatically: a booking is created without a
 * payment attempt, and a Checkout Session exists only because the customer asked for one through
 * the REST route. And the webhook is the only source of truth for "paid": the browser redirect
 * back to the portal can be closed, faked or lost, so payment_status is written from the signed
 * Stripe event and never from the page the customer lands on afterwards.
 *
 * The signature check is a static method taking plain strings, so it can be exercised without
 * WordPress and without network access.
 */
final class WPB_Stripe {

	/**
	 * Stripe Checkout Session endpoint.
	 */
	const ENDPOINT = 'https://api.stripe.com/v1/checkout/sessions';

	/**
	 * Route that starts a checkout session.
	 */
	const ROUTE_CHECKOUT = '/stripe/checkout';

	/**
	 * Route that receives Stripe events.
	 */
	const ROUTE_WEBHOOK = '/stripe/webhook';

	/**
	 * Accepted clock skew, in seconds, between Stripe and this site.
	 */
	const TOLERANCE = 300;

	/**
	 * Bookings repository.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $bookings;

	/**
	 * Booking service, the only way a booking status changes.
	 *
	 * @var WPB_Booking_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param WPB_Booking_Repository|null $bookings Repository injection.
	 * @param WPB_Booking_Service|null    $service  Service injection.
	 */
	public function __construct( $bookings = null, $service = null ) {
		$this->bookings = $bookings ? $bookings : new WPB_Booking_Repository();
		$this->service  = $service ? $service : new WPB_Booking_Service();
	}

	/**
	 * Register the REST routes.
	 *
	 * There is deliberately no `wpb_booking_created` listener: creating a booking must never
	 * charge a card behind the customer's back. The session is created on request, through the
	 * checkout route, with create_checkout_session().
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Declare both routes.
	 *
	 * The webhook is public because Stripe authenticates with the signature in the body, not with
	 * a WordPress cookie; the checkout route is as public as anonymous booking creation, so it
	 * requires the REST nonce a page of this site can print.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			WPB_REST::NAMESPACE,
			self::ROUTE_WEBHOOK,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handle_webhook' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		register_rest_route(
			WPB_REST::NAMESPACE,
			self::ROUTE_CHECKOUT,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_checkout' ),
					'permission_callback' => $this->checkout_permission(),
					'args'                => array(
						'booking_id' => array(
							'type'     => 'integer',
							'required' => false,
						),
						'token'      => array(
							'type'     => 'string',
							'required' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for starting a payment.
	 *
	 * Same rule as public booking creation: a logged-in manager, or a visitor carrying the REST
	 * nonce printed on a page of this site. Without it anyone could open checkout sessions for
	 * bookings that are not theirs.
	 *
	 * @return callable
	 */
	private function checkout_permission() {
		return function ( $request ) {
			if ( current_user_can( WPB_Capabilities::MANAGE ) ) {
				return true;
			}

			$nonce = (string) $request->get_header( 'X-WP-Nonce' );

			if ( '' !== $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return true;
			}

			return new WP_Error(
				'wpb_rest_invalid_nonce',
				__( 'A valid REST nonce is required to start a payment.', 'wp-booking' ),
				array( 'status' => 403 )
			);
		};
	}

	/**
	 * Whether the site can take card payments at all.
	 *
	 * An enabled checkbox with no secret key is not a working integration, so the key is part of
	 * the answer instead of being discovered only when Stripe rejects the request.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		if ( ! WPB_Settings::get( 'stripe_enabled' ) ) {
			return false;
		}

		$secret = WPB_Settings::get( 'stripe_secret_key', '' );

		return is_string( $secret ) && '' !== trim( $secret );
	}

	/**
	 * Route handler: open a Checkout Session for one booking.
	 *
	 * Accepts a booking id or the portal token. The token is the stronger of the two: it proves
	 * the caller was given the booking, which is exactly what an anonymous customer holds.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function create_checkout( WP_REST_Request $request ): WP_REST_Response {
		$booking = $this->resolve_booking( $request );

		if ( is_wp_error( $booking ) ) {
			return $this->respond_error( $booking );
		}

		$session = $this->create_checkout_session( (int) $booking['id'] );

		if ( is_wp_error( $session ) ) {
			return $this->respond_error( $session );
		}

		return new WP_REST_Response( $session, 200 );
	}

	/**
	 * Create a Stripe Checkout Session over HTTPS.
	 *
	 * On success the booking records that a payment was started: payment_status becomes pending
	 * and the audit trail says who opened which session. A session is not a payment, so nothing
	 * here confirms the booking; that happens when the webhook says the money arrived.
	 *
	 * @param int $booking_id Booking id.
	 * @return array{id:string,url:string}|WP_Error
	 */
	public function create_checkout_session( $booking_id ) {
		$booking_id = absint( $booking_id );

		if ( ! $booking_id ) {
			return new WP_Error( 'wpb_invalid_booking', __( 'A valid booking is required.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		if ( ! $this->is_enabled() ) {
			return new WP_Error( 'wpb_stripe_disabled', __( 'Card payments are not enabled on this site.', 'wp-booking' ), array( 'status' => 409 ) );
		}

		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
		}

		if ( isset( $booking['payment_status'] ) && 'paid' === $booking['payment_status'] ) {
			return new WP_Error( 'wpb_stripe_already_paid', __( 'This booking is already paid.', 'wp-booking' ), array( 'status' => 409 ) );
		}

		$amount = isset( $booking['amount_cents'] ) ? (int) $booking['amount_cents'] : 0;

		if ( $amount <= 0 ) {
			return new WP_Error( 'wpb_stripe_no_amount', __( 'This booking has no amount to charge.', 'wp-booking' ), array( 'status' => 409 ) );
		}

		$portal = $this->portal_url_for( $booking );

		/*
		 * Session metadata is not copied to the PaymentIntent, and a charge.refunded event carries
		 * a charge, not a session: without payment_intent_data a refund could never be matched back
		 * to its booking.
		 */
		$body = array(
			'mode'                                          => 'payment',
			'line_items[0][price_data][currency]'           => $this->currency(),
			'line_items[0][price_data][product_data][name]' => $this->line_item_name( $booking ),
			'line_items[0][price_data][unit_amount]'        => $amount,
			'line_items[0][quantity]'                       => 1,
			'success_url'                                   => add_query_arg( 'done', 'paid', $portal ),
			'cancel_url'                                    => $portal,
			'client_reference_id'                           => (string) $booking_id,
			'metadata[booking_id]'                          => (string) $booking_id,
			'payment_intent_data[metadata][booking_id]'     => (string) $booking_id,
		);

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . trim( (string) WPB_Settings::get( 'stripe_secret_key', '' ) ),
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => http_build_query( $body, '', '&' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpb_stripe_unreachable', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( $status < 200 || $status > 299 ) {
			return new WP_Error(
				'wpb_stripe_error',
				$this->stripe_error_message( wp_remote_retrieve_body( $response ) ),
				array(
					'status'        => 502,
					'stripe_status' => $status,
				)
			);
		}

		$data        = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$session_id  = ( is_array( $data ) && isset( $data['id'] ) && is_string( $data['id'] ) ) ? $data['id'] : '';
		$session_url = ( is_array( $data ) && isset( $data['url'] ) && is_string( $data['url'] ) ) ? $data['url'] : '';

		if ( '' === $session_id || '' === $session_url ) {
			return new WP_Error( 'wpb_stripe_bad_response', __( 'Stripe returned an unexpected response.', 'wp-booking' ), array( 'status' => 502 ) );
		}

		$updated = $this->bookings->update( $booking_id, array( 'payment_status' => 'pending' ) );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$this->bookings->add_event(
			$booking_id,
			'payment_started',
			sprintf(
				/* translators: %s: Stripe Checkout Session id. */
				__( 'Stripe Checkout Session %s opened.', 'wp-booking' ),
				$session_id
			),
			'stripe'
		);

		return array(
			'id'  => $session_id,
			'url' => $session_url,
		);
	}

	/**
	 * Public portal URL of a booking, taken from its token.
	 *
	 * Delegates to WPB_Portal so the link in the Stripe redirect is the same link as everywhere
	 * else, including the plain-permalink fallback.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return string
	 */
	public function portal_url_for( $booking ): string {
		if ( ! is_array( $booking ) || ! isset( $booking['token'] ) || ! is_string( $booking['token'] ) ) {
			return home_url( '/' );
		}

		$token = preg_replace( '/[^a-f0-9]/', '', strtolower( $booking['token'] ) );

		if ( ! is_string( $token ) || '' === $token ) {
			return home_url( '/' );
		}

		return WPB_Portal::url( $token );
	}

	/**
	 * Route handler: apply a signed Stripe event to its booking.
	 *
	 * Everything that reaches a write is authenticated by the signature first, so an attacker
	 * cannot mark a booking paid by posting JSON at the route. Every intentionally ignored event
	 * still answers 200: a non-2xx makes Stripe retry for days.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$payload = (string) $request->get_body();
		$header  = (string) $request->get_header( 'stripe-signature' );
		$secret  = (string) WPB_Settings::get( 'stripe_webhook_secret', '' );

		if ( ! self::verify_signature( $payload, $header, $secret, self::TOLERANCE ) ) {
			return $this->respond_error(
				new WP_Error(
					'wpb_stripe_invalid_signature',
					__( 'The Stripe signature could not be verified.', 'wp-booking' ),
					array( 'status' => 400 )
				)
			);
		}

		$event = json_decode( $payload, true );

		if ( ! is_array( $event ) || ! isset( $event['type'] ) || ! is_string( $event['type'] ) ) {
			return $this->respond_error(
				new WP_Error(
					'wpb_stripe_invalid_payload',
					__( 'The Stripe event could not be read.', 'wp-booking' ),
					array( 'status' => 400 )
				)
			);
		}

		$type   = $event['type'];
		$object = ( isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ) ? $event['data']['object'] : array();

		if ( 'checkout.session.completed' === $type ) {
			return $this->on_checkout_completed( $type, $object );
		}

		if ( 'charge.refunded' === $type ) {
			return $this->on_charge_refunded( $type, $object );
		}

		/*
		 * checkout.session.expired is recognised but changes nothing: an abandoned checkout only
		 * says the customer did not pay, which payment_status "pending" already states, and the
		 * customer may open a new session. Unknown types are ignored for the same reason.
		 */
		return $this->acknowledge( $type, 'ignored' );
	}

	/**
	 * Apply checkout.session.completed.
	 *
	 * Idempotent by design: Stripe delivers the same event more than once and in no guaranteed
	 * order, so a booking that is already paid is answered with 200 and left untouched.
	 *
	 * @param string              $type   Event type.
	 * @param array<string,mixed> $object Event object.
	 * @return WP_REST_Response
	 */
	private function on_checkout_completed( $type, array $object ) {
		$booking_id = $this->booking_id_from( $object );

		if ( ! $booking_id ) {
			return $this->acknowledge( $type, 'ignored' );
		}

		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return $this->acknowledge( $type, 'ignored', $booking_id );
		}

		if ( isset( $booking['payment_status'] ) && 'paid' === $booking['payment_status'] ) {
			return $this->acknowledge( $type, 'duplicate', $booking_id );
		}

		$updated = $this->bookings->update( $booking_id, array( 'payment_status' => 'paid' ) );

		if ( is_wp_error( $updated ) ) {
			// A failed write must be retried by Stripe, so this is the one non-2xx answer.
			return $this->respond_error(
				new WP_Error( 'wpb_stripe_payment_not_stored', $updated->get_error_message(), array( 'status' => 500 ) )
			);
		}

		/*
		 * Moving pending to confirmed is a convenience, not the payment record: a cancelled or
		 * completed booking rejects the transition, and the payment still has to be stored.
		 */
		$this->service->change_status( $booking_id, 'confirmed', 'stripe' );

		$session_id = ( isset( $object['id'] ) && is_string( $object['id'] ) ) ? $object['id'] : '';

		$this->bookings->add_event(
			$booking_id,
			'payment_paid',
			sprintf(
				/* translators: %s: Stripe Checkout Session id. */
				__( 'Payment received for Stripe Checkout Session %s.', 'wp-booking' ),
				$session_id
			),
			'stripe'
		);

		return $this->acknowledge( $type, 'paid', $booking_id );
	}

	/**
	 * Apply charge.refunded.
	 *
	 * A refund does not move the booking status: the appointment still happened, the money came
	 * back. Only payment_status records it.
	 *
	 * @param string              $type   Event type.
	 * @param array<string,mixed> $object Event object.
	 * @return WP_REST_Response
	 */
	private function on_charge_refunded( $type, array $object ) {
		$booking_id = $this->booking_id_from( $object );

		if ( ! $booking_id ) {
			return $this->acknowledge( $type, 'ignored' );
		}

		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return $this->acknowledge( $type, 'ignored', $booking_id );
		}

		if ( isset( $booking['payment_status'] ) && 'refunded' === $booking['payment_status'] ) {
			return $this->acknowledge( $type, 'duplicate', $booking_id );
		}

		$updated = $this->bookings->update( $booking_id, array( 'payment_status' => 'refunded' ) );

		if ( is_wp_error( $updated ) ) {
			return $this->respond_error(
				new WP_Error( 'wpb_stripe_refund_not_stored', $updated->get_error_message(), array( 'status' => 500 ) )
			);
		}

		$charge_id = ( isset( $object['id'] ) && is_string( $object['id'] ) ) ? $object['id'] : '';

		$this->bookings->add_event(
			$booking_id,
			'payment_refunded',
			sprintf(
				/* translators: %s: Stripe charge id. */
				__( 'Refund recorded for Stripe charge %s.', 'wp-booking' ),
				$charge_id
			),
			'stripe'
		);

		return $this->acknowledge( $type, 'refunded', $booking_id );
	}

	/**
	 * Verify a Stripe-Signature header.
	 *
	 * Stripe signs `timestamp.payload` with the webhook secret and sends both the timestamp and
	 * the HMAC in one header, `t=<timestamp>,v1=<hex>`. Recomputing the HMAC proves the body came
	 * from someone holding the secret, and the timestamp window stops a captured request from
	 * being replayed later. The comparison uses hash_equals so its duration does not reveal how
	 * much of the guess was right.
	 *
	 * The window is symmetric: a header dated far in the future is as suspect as an old one, and
	 * it is what an attacker gets by editing `t` to keep a replay alive.
	 *
	 * @param string $payload   Raw request body, byte for byte.
	 * @param string $header    Stripe-Signature header value.
	 * @param string $secret    Webhook signing secret.
	 * @param int    $tolerance Accepted clock difference in seconds.
	 * @return bool
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $tolerance = 300 ): bool {
		if ( '' === $payload || '' === $header || '' === $secret ) {
			return false;
		}

		$timestamp  = null;
		$signatures = array();

		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );

			if ( 2 !== count( $pair ) ) {
				continue;
			}

			if ( 't' === $pair[0] ) {
				$timestamp = trim( $pair[1] );
			} elseif ( 'v1' === $pair[0] ) {
				$signatures[] = strtolower( trim( $pair[1] ) );
			}
		}

		if ( null === $timestamp || '' === $timestamp || ! ctype_digit( $timestamp ) || ! $signatures ) {
			return false;
		}

		$signed_at = (int) $timestamp;

		if ( abs( time() - $signed_at ) > $tolerance ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );

		foreach ( $signatures as $signature ) {
			if ( '' !== $signature && hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Booking the request is about.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	private function resolve_booking( $request ) {
		$token = $request->get_param( 'token' );

		if ( is_string( $token ) ) {
			$token = strtolower( trim( $token ) );

			if ( '' !== $token ) {
				$booking = $this->bookings->find_by_token( $token );

				if ( ! $booking ) {
					return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
				}

				return $booking;
			}
		}

		$raw_id     = $request->get_param( 'booking_id' );
		$booking_id = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;

		if ( ! $booking_id ) {
			return new WP_Error( 'wpb_invalid_booking', __( 'A booking id or a booking token is required.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		$booking = $this->bookings->find( $booking_id );

		if ( ! $booking ) {
			return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
		}

		return $booking;
	}

	/**
	 * Booking id carried by a Stripe object.
	 *
	 * The portal sends it as client_reference_id on the session and as metadata on the session
	 * and on the PaymentIntent, so a charge event can be matched too.
	 *
	 * @param array<string,mixed> $object Stripe event object.
	 * @return int Booking id or 0 when the object does not name one.
	 */
	private function booking_id_from( array $object ) {
		$candidates = array();

		if ( isset( $object['metadata']['booking_id'] ) ) {
			$candidates[] = $object['metadata']['booking_id'];
		}

		if ( isset( $object['client_reference_id'] ) ) {
			$candidates[] = $object['client_reference_id'];
		}

		foreach ( $candidates as $candidate ) {
			if ( ! is_scalar( $candidate ) ) {
				continue;
			}

			$id = absint( $candidate );

			if ( $id ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Human readable name of the line item.
	 *
	 * Stripe shows this on the checkout page and on the receipt, so it has to identify the
	 * appointment without any reference the site would have to explain.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return string
	 */
	private function line_item_name( array $booking ) {
		$service = ( new WPB_Service_Repository() )->find( isset( $booking['service_id'] ) ? absint( $booking['service_id'] ) : 0 );
		$name    = ( $service && isset( $service['name'] ) ) ? sanitize_text_field( (string) $service['name'] ) : '';

		if ( '' === $name ) {
			$name = sanitize_text_field( (string) WPB_Settings::get( 'business_name', '' ) );
		}

		$date  = WPB_Datetime::to_local( isset( $booking['start_at'] ) ? (string) $booking['start_at'] : '' );
		$label = trim( trim( $name ) . ' - ' . trim( $date ), ' -' );

		if ( '' === $label ) {
			$label = __( 'Appointment', 'wp-booking' );
		}

		return mb_substr( $label, 0, 250 );
	}

	/**
	 * Currency code as Stripe expects it.
	 *
	 * @return string Lowercase ISO 4217 code.
	 */
	private function currency() {
		$code = strtoupper( (string) WPB_Settings::get( 'currency', 'EUR' ) );

		if ( ! preg_match( '/^[A-Z]{3}$/', $code ) ) {
			$code = 'EUR';
		}

		return strtolower( $code );
	}

	/**
	 * Stripe error message from a rejected response body.
	 *
	 * Stripe's own wording ("Your card was declined.") is more useful than anything this plugin
	 * could invent, so it is passed through verbatim and only falls back when absent.
	 *
	 * @param string $body Response body.
	 * @return string
	 */
	private function stripe_error_message( $body ) {
		$data = json_decode( (string) $body, true );

		if ( is_array( $data ) && isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) && '' !== $data['error']['message'] ) {
			return $data['error']['message'];
		}

		return __( 'Stripe rejected the request.', 'wp-booking' );
	}

	/**
	 * 200 answer for an event that was ignored or already applied.
	 *
	 * @param string $type       Event type.
	 * @param string $outcome    paid, refunded, duplicate or ignored.
	 * @param int    $booking_id Booking id when known.
	 * @return WP_REST_Response
	 */
	private function acknowledge( $type, $outcome, $booking_id = 0 ) {
		$body = array(
			'received' => true,
			'event'    => (string) $type,
			'outcome'  => (string) $outcome,
		);

		if ( $booking_id ) {
			$body['booking_id'] = (int) $booking_id;
		}

		return new WP_REST_Response( $body, 200 );
	}

	/**
	 * Turn a WP_Error into the plugin's REST error envelope.
	 *
	 * Same shape as WPB_REST_Controller: clients handle failures without knowing which route
	 * produced them.
	 *
	 * @param WP_Error $error Error.
	 * @return WP_REST_Response
	 */
	private function respond_error( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = 400;

		if ( is_array( $data ) && isset( $data['status'] ) ) {
			$status = (int) $data['status'];
		} elseif ( is_int( $data ) ) {
			$status = $data;
		}

		if ( $status < 400 || $status > 599 ) {
			$status = 400;
		}

		return new WP_REST_Response(
			array(
				'error'   => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}
}

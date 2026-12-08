<?php
/**
 * Bookings REST controller.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reading, creating, moving and cancelling bookings.
 *
 * Everything that writes a booking goes through WPB_Booking_Service, so the REST API cannot
 * bypass the state machine, the opening hours or the double-booking check. Reading stays
 * manager-only because a booking row is customer data; the public form only needs to create.
 */
final class WPB_REST_Bookings extends WPB_REST_Controller {

	/**
	 * Base of this controller's routes.
	 *
	 * @var string
	 */
	protected $rest_base = 'bookings';

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => $this->collection_args(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $this->can_create_permission(),
					'args'                => $this->create_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => $this->id_args(),
				),
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => array_merge( $this->id_args(), $this->update_args() ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => $this->id_args(),
				),
			)
		);
	}

	/**
	 * Permission callback for public booking creation.
	 *
	 * The public form posts from a page of this site, so it can send the REST nonce WordPress
	 * printed there. A request without that proof is refused: otherwise anyone could write rows
	 * into the bookings table from a script. A logged-in manager is exempt because the nonce in
	 * their browser is the same thing.
	 *
	 * @return callable
	 */
	protected function can_create_permission() {
		return function ( $request ) {
			if ( $this->can_manage() ) {
				return true;
			}

			$nonce = (string) $request->get_header( 'X-WP-Nonce' );

			if ( '' !== $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return true;
			}

			return new WP_Error(
				'wpb_rest_invalid_nonce',
				__( 'A valid REST nonce is required to create a booking.', 'wp-booking' ),
				array( 'status' => 403 )
			);
		};
	}

	/**
	 * Paginated list of bookings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$page     = absint( $request->get_param( 'page' ) );
		$per_page = absint( $request->get_param( 'per_page' ) );
		$page     = $page > 0 ? $page : 1;
		$per_page = $per_page > 0 ? $per_page : 20;

		$result = ( new WPB_Booking_Repository() )->paginate(
			array(
				'page'     => $page,
				'per_page' => $per_page,
				'status'   => (string) $request->get_param( 'status' ),
				'search'   => (string) $request->get_param( 'search' ),
			)
		);

		$items = array();

		foreach ( (array) $result['items'] as $row ) {
			$items[] = $this->prepare_booking( $row );
		}

		$total    = (int) $result['total'];
		$response = $this->respond(
			array(
				'items'    => $items,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
			)
		);

		return $this->pagination_headers( $response, $total, $per_page );
	}

	/**
	 * One booking plus its audit trail.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ) {
		$repo    = new WPB_Booking_Repository();
		$id      = absint( $request->get_param( 'id' ) );
		$booking = $repo->find( $id );

		if ( ! $booking ) {
			return $this->error_from( $this->not_found() );
		}

		return $this->respond(
			array(
				'booking' => $this->prepare_booking( $booking ),
				'events'  => (array) $repo->events( $id ),
			)
		);
	}

	/**
	 * Create a booking, from the admin or from the public form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function create_item( $request ) {
		$params = array(
			'service_id'     => absint( $request->get_param( 'service_id' ) ),
			'resource_id'    => absint( $request->get_param( 'resource_id' ) ),
			'start'          => (string) $request->get_param( 'start' ),
			'customer_name'  => (string) $request->get_param( 'customer_name' ),
			'customer_email' => (string) $request->get_param( 'customer_email' ),
			'customer_phone' => (string) $request->get_param( 'customer_phone' ),
			'notes'          => (string) $request->get_param( 'notes' ),
		);

		$user  = wp_get_current_user();
		$actor = ( $user && $user->exists() ) ? $user->user_login : $params['customer_email'];

		$id = ( new WPB_Booking_Service() )->create( $params, $actor );

		if ( is_wp_error( $id ) ) {
			return $this->error_from( $id );
		}

		$booking = ( new WPB_Booking_Repository() )->find( $id );

		return $this->respond( $booking ? $this->prepare_booking( $booking ) : array( 'id' => (int) $id ), 201 );
	}

	/**
	 * Change the status and/or the start time of a booking.
	 *
	 * Both changes go through the domain service, so an illegal transition is a 409 and a taken
	 * slot is a 409, never a silent overwrite.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_item( $request ) {
		$repo    = new WPB_Booking_Repository();
		$id      = absint( $request->get_param( 'id' ) );
		$booking = $repo->find( $id );

		if ( ! $booking ) {
			return $this->error_from( $this->not_found() );
		}

		$status = $request->get_param( 'status' );
		$start  = $request->get_param( 'start' );

		if ( null === $status && null === $start ) {
			return $this->error_from(
				new WP_Error(
					'wpb_nothing_to_change',
					__( 'Provide a status or a start time to change.', 'wp-booking' ),
					array( 'status' => 400 )
				)
			);
		}

		$user  = wp_get_current_user();
		$actor = ( $user && $user->user_login ) ? $user->user_login : 'system';
		$logic = new WPB_Booking_Service();

		if ( null !== $status ) {
			$changed = $logic->change_status( $id, (string) $status, $actor );

			if ( is_wp_error( $changed ) ) {
				return $this->error_from( $changed );
			}
		}

		if ( null !== $start ) {
			$moved = $logic->reschedule( $id, (string) $start, $actor );

			if ( is_wp_error( $moved ) ) {
				return $this->error_from( $moved );
			}
		}

		$fresh = $repo->find( $id );

		return $this->respond( $fresh ? $this->prepare_booking( $fresh ) : array( 'id' => $id ) );
	}

	/**
	 * Delete a booking and its audit trail.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function delete_item( $request ) {
		$id = absint( $request->get_param( 'id' ) );

		$user  = wp_get_current_user();
		$actor = ( $user && $user->user_login ) ? $user->user_login : 'system';

		if ( ! ( new WPB_Booking_Service() )->delete( $id, $actor ) ) {
			return $this->error_from( $this->not_found() );
		}

		return $this->respond(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * Error for a missing booking.
	 *
	 * @return WP_Error
	 */
	private function not_found() {
		return new WP_Error( 'wpb_not_found', __( 'Booking not found.', 'wp-booking' ), array( 'status' => 404 ) );
	}

	/**
	 * Shape a stored row for the response.
	 *
	 * The portal token is deliberately absent: it is the only thing that authorises a customer to
	 * manage their own booking, so it must never travel in a response an admin could leak.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	private function prepare_booking( array $row ) {
		$booking = array(
			'id'             => (int) $row['id'],
			'service_id'     => (int) $row['service_id'],
			'resource_id'    => (int) $row['resource_id'],
			'customer_name'  => (string) $row['customer_name'],
			'customer_email' => (string) $row['customer_email'],
			'customer_phone' => (string) $row['customer_phone'],
			'start_at'       => (string) $row['start_at'],
			'end_at'         => (string) $row['end_at'],
			'status'         => (string) $row['status'],
			'payment_status' => (string) $row['payment_status'],
			'amount_cents'   => (int) $row['amount_cents'],
			'notes'          => (string) $row['notes'],
			'created_at'     => (string) $row['created_at'],
			'updated_at'     => (string) $row['updated_at'],
		);

		// The join in the repository adds these; a plain row from find() does not have them.
		if ( isset( $row['service_name'] ) ) {
			$booking['service_name'] = (string) $row['service_name'];
		}

		if ( isset( $row['resource_name'] ) ) {
			$booking['resource_name'] = (string) $row['resource_name'];
		}

		return $booking;
	}

	/**
	 * Arguments of the collection route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function collection_args() {
		return array(
			'page'     => array(
				'description'       => 'Page of the result set, starting at 1.',
				'type'              => 'integer',
				'required'          => false,
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page' => array(
				'description'       => 'Rows per page, between 1 and 100.',
				'type'              => 'integer',
				'required'          => false,
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'status'   => array(
				'description'       => 'Filter by booking status.',
				'type'              => 'string',
				'required'          => false,
				'enum'              => WPB_Booking_Service::statuses(),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search'   => array(
				'description'       => 'Match against customer name and email.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Arguments shared by every route carrying an id in the path.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function id_args() {
		return array(
			'id' => array(
				'description'       => 'Booking id.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Body fields accepted when creating a booking.
	 *
	 * `status` is not part of it on purpose: a public request creates a pending booking and an
	 * admin confirms it, so the state machine is never entered halfway.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function create_args() {
		return array(
			'service_id'     => array(
				'description'       => 'Service to book.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'resource_id'    => array(
				'description'       => 'Resource delivering the service.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'start'          => array(
				'description'       => 'Start in site-local time, for example 2026-05-01T09:00.',
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'customer_name'  => array(
				'description'       => 'Customer name.',
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'customer_email' => array(
				'description'       => 'Customer email.',
				'type'              => 'string',
				'format'            => 'email',
				'required'          => true,
				'sanitize_callback' => 'sanitize_email',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'customer_phone' => array(
				'description'       => 'Customer phone.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'notes'          => array(
				'description'       => 'Notes for the business.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'wp_kses_post',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Body fields accepted when updating a booking.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function update_args() {
		return array(
			'status' => array(
				'description'       => 'Target status of the state machine.',
				'type'              => 'string',
				'required'          => false,
				'enum'              => WPB_Booking_Service::statuses(),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'start'  => array(
				'description'       => 'New start in site-local time, for example 2026-05-01T09:00.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}

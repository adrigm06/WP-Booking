<?php
/**
 * Services REST controller.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * CRUD over services through the REST API.
 *
 * Reading the catalogue is public because the booking form has to render it; creating, editing
 * and deleting change what the business sells and therefore require the manage capability.
 */
final class WPB_REST_Services extends WPB_REST_Controller {

	/**
	 * Base of this controller's routes.
	 *
	 * @var string
	 */
	protected $rest_base = 'services';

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
					'permission_callback' => $this->public_permission(),
					'args'                => $this->collection_args(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => $this->body_args( true ),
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
					'permission_callback' => $this->public_permission(),
					'args'                => $this->id_args(),
				),
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $this->can_manage_permission(),
					'args'                => array_merge( $this->id_args(), $this->body_args( false ) ),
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
	 * List services.
	 *
	 * Anonymous callers only ever see the active catalogue; asking for the inactive one is a
	 * management operation, so it is checked here instead of in the permission callback, which
	 * would then refuse the default request too.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$status = (string) $request->get_param( 'status' );
		$status = '' === $status ? 'active' : $status;

		if ( 'active' !== $status && ! $this->can_manage() ) {
			return new WP_Error(
				'wpb_rest_forbidden',
				__( 'You are not allowed to list inactive services.', 'wp-booking' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$items = ( new WPB_Service_Repository() )->all( $status );
		$data  = array();

		foreach ( (array) $items as $item ) {
			$data[] = $this->prepare_item( $item );
		}

		return $this->respond(
			array(
				'items' => $data,
				'total' => count( $data ),
			)
		);
	}

	/**
	 * Read one service.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$item = ( new WPB_Service_Repository() )->find( absint( $request->get_param( 'id' ) ) );

		if ( ! $item ) {
			return $this->error_from( $this->not_found() );
		}

		return $this->respond( $this->prepare_item( $item ) );
	}

	/**
	 * Create a service.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function create_item( $request ) {
		$repo = new WPB_Service_Repository();
		$data = $repo->prepare( $request->get_params() );

		if ( is_wp_error( $data ) ) {
			return $this->error_from( $data );
		}

		$id = $repo->insert( $data );

		if ( is_wp_error( $id ) ) {
			return $this->error_from( $id );
		}

		$item = $repo->find( $id );

		return $this->respond( $item ? $this->prepare_item( $item ) : array( 'id' => (int) $id ), 201 );
	}

	/**
	 * Update a service.
	 *
	 * The request is merged over the stored row before validation so a partial PATCH (flipping
	 * the status, for instance) does not have to resend fields it is not changing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_item( $request ) {
		$repo = new WPB_Service_Repository();
		$id   = absint( $request->get_param( 'id' ) );
		$item = $repo->find( $id );

		if ( ! $item ) {
			return $this->error_from( $this->not_found() );
		}

		$params = array_merge( $item, $request->get_params() );

		/*
		 * The repository takes a decimal price, the table stores cents. Without this mapping a
		 * PATCH that only changes the name would send no price and silently zero the amount.
		 */
		if ( ! isset( $params['price'] ) ) {
			$params['price'] = (int) $item['price_cents'] / 100;
		}

		$data = $repo->prepare( $params );

		if ( is_wp_error( $data ) ) {
			return $this->error_from( $data );
		}

		$updated = $repo->update( $id, $data );

		if ( is_wp_error( $updated ) ) {
			return $this->error_from( $updated );
		}

		$fresh = $repo->find( $id );

		return $this->respond( $fresh ? $this->prepare_item( $fresh ) : array( 'id' => $id ) );
	}

	/**
	 * Delete a service.
	 *
	 * A service referenced by bookings cannot disappear: the bookings would keep an id pointing at
	 * nothing, and their price and duration are already recorded on them, so hiding it with
	 * status "inactive" is the only safe alternative.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function delete_item( $request ) {
		$repo = new WPB_Service_Repository();
		$id   = absint( $request->get_param( 'id' ) );

		if ( ! $repo->find( $id ) ) {
			return $this->error_from( $this->not_found() );
		}

		$bookings = $this->booking_count( $id );

		if ( $bookings > 0 ) {
			return $this->error_from(
				new WP_Error(
					'wpb_service_in_use',
					sprintf(
						/* translators: %d: number of bookings. */
						__( 'This service cannot be deleted: %d bookings still reference it.', 'wp-booking' ),
						$bookings
					),
					array(
						'status'   => 409,
						'bookings' => $bookings,
					)
				)
			);
		}

		if ( ! $repo->delete( $id ) ) {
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
	 * How many bookings reference a service.
	 *
	 * This is the one query in the REST layer: WPB_Resource_Repository exposes booking_count(),
	 * the service repository does not, and adding it would mean editing a file outside this task.
	 * The prepared statement and table helper are the same ones the repositories use.
	 *
	 * @param int $service_id Service id.
	 * @return int
	 */
	private function booking_count( $service_id ) {
		return ( new WPB_Service_Repository() )->booking_count( $service_id );
	}

	/**
	 * Error for a missing service.
	 *
	 * @return WP_Error
	 */
	private function not_found() {
		return new WP_Error( 'wpb_not_found', __( 'Service not found.', 'wp-booking' ), array( 'status' => 404 ) );
	}

	/**
	 * Shape a stored row for the response.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	private function prepare_item( array $row ) {
		return array(
			'id'                => (int) $row['id'],
			'name'              => (string) $row['name'],
			'description'       => (string) $row['description'],
			'duration_min'      => (int) $row['duration_min'],
			'price_cents'       => (int) $row['price_cents'],
			'buffer_before_min' => (int) $row['buffer_before_min'],
			'buffer_after_min'  => (int) $row['buffer_after_min'],
			'capacity'          => (int) $row['capacity'],
			'status'            => (string) $row['status'],
			'created_at'        => (string) $row['created_at'],
			'updated_at'        => (string) $row['updated_at'],
		);
	}

	/**
	 * Arguments of the collection route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function collection_args() {
		return array(
			'status' => array(
				'description'       => 'active (default) or inactive. Inactive requires the manage capability.',
				'type'              => 'string',
				'required'          => false,
				'default'           => 'active',
				'enum'              => array( 'active', 'inactive' ),
				'sanitize_callback' => 'sanitize_key',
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
				'description'       => 'Service id.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Body fields accepted by create and update.
	 *
	 * @param bool $creating Whether the mandatory fields have to be present.
	 * @return array<string,array<string,mixed>>
	 */
	private function body_args( $creating ) {
		return array(
			'name'              => array(
				'description'       => 'Service name.',
				'type'              => 'string',
				'required'          => (bool) $creating,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'description'       => array(
				'description'       => 'Public description.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'wp_kses_post',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'duration_min'      => array(
				'description'       => 'Duration in minutes.',
				'type'              => 'integer',
				'required'          => (bool) $creating,
				'minimum'           => 5,
				'maximum'           => 1440,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'price'             => array(
				'description'       => 'Price in the site currency, decimal string such as "45.00".',
				'type'              => array( 'string', 'number' ),
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'buffer_before_min' => array(
				'description'       => 'Minutes blocked before the appointment.',
				'type'              => 'integer',
				'required'          => false,
				'minimum'           => 0,
				'maximum'           => 240,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'buffer_after_min'  => array(
				'description'       => 'Minutes blocked after the appointment.',
				'type'              => 'integer',
				'required'          => false,
				'minimum'           => 0,
				'maximum'           => 240,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'capacity'          => array(
				'description'       => 'How many customers fit in one slot.',
				'type'              => 'integer',
				'required'          => false,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'status'            => array(
				'description'       => 'active or inactive.',
				'type'              => 'string',
				'required'          => false,
				'enum'              => array( 'active', 'inactive' ),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}

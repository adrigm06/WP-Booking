<?php
/**
 * Resources REST controller.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * CRUD over resources plus their opening hours.
 *
 * A resource is who or what delivers the service (a person, a room, a chair). The catalogue is
 * readable without logging in so the booking form can list who is bookable; changing it, or
 * reading the schedule of someone who is not, needs the manage capability.
 */
final class WPB_REST_Resources extends WPB_REST_Controller {

	/**
	 * Base of this controller's routes.
	 *
	 * @var string
	 */
	protected $rest_base = 'resources';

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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/availability',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_availability' ),
					'permission_callback' => $this->public_permission(),
					'args'                => array_merge( $this->id_args(), $this->availability_args() ),
				),
			)
		);
	}

	/**
	 * List resources.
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
				__( 'You are not allowed to list inactive resources.', 'wp-booking' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$items = ( new WPB_Resource_Repository() )->all( $status );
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
	 * Read one resource.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ) {
		$item = ( new WPB_Resource_Repository() )->find( absint( $request->get_param( 'id' ) ) );

		if ( ! $item ) {
			return $this->error_from( $this->not_found() );
		}

		return $this->respond( $this->prepare_item( $item ) );
	}

	/**
	 * Create a resource.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function create_item( $request ) {
		$repo = new WPB_Resource_Repository();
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
	 * Update a resource.
	 *
	 * The stored row is merged under the request so a partial PATCH keeps the fields it omits.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_item( $request ) {
		$repo = new WPB_Resource_Repository();
		$id   = absint( $request->get_param( 'id' ) );
		$item = $repo->find( $id );

		if ( ! $item ) {
			return $this->error_from( $this->not_found() );
		}

		$data = $repo->prepare( array_merge( $item, $request->get_params() ) );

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
	 * Delete a resource.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function delete_item( $request ) {
		$repo = new WPB_Resource_Repository();
		$id   = absint( $request->get_param( 'id' ) );

		if ( ! $repo->find( $id ) ) {
			return $this->error_from( $this->not_found() );
		}

		$bookings = $repo->booking_count( $id );

		if ( $bookings > 0 ) {
			return $this->error_from(
				new WP_Error(
					'wpb_resource_in_use',
					sprintf(
						/* translators: %d: number of bookings. */
						__( 'This resource cannot be deleted: %d bookings still reference it.', 'wp-booking' ),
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
	 * Opening hours of one resource on one date, plus its date exceptions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_availability( $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$repo = new WPB_Resource_Repository();

		if ( ! $repo->find( $id ) ) {
			return $this->error_from( $this->not_found() );
		}

		$date = (string) $request->get_param( 'date' );

		if ( '' === $date ) {
			$date = WPB_Datetime::local_date( WPB_Datetime::now_utc() );
		}

		if ( ! $this->is_valid_date( $date ) ) {
			return $this->error_from(
				new WP_Error(
					'wpb_invalid_date',
					__( 'The date must be a real calendar date in YYYY-MM-DD format.', 'wp-booking' ),
					array(
						'status' => 400,
						'param'  => 'date',
					)
				)
			);
		}

		$availability = new WPB_Availability();

		return $this->respond(
			array(
				'resource_id' => $id,
				'date'        => $date,
				'weekday'     => (int) WPB_Datetime::weekday( $date ),
				'hours'       => $availability->hours_for( $id, $date ),
				'exceptions'  => $availability->exceptions( $id ),
			)
		);
	}

	/**
	 * Whether a string is a real Y-m-d date.
	 *
	 * The regex alone accepts 2026-02-31, which would silently produce an empty schedule.
	 *
	 * @param string $date Candidate date.
	 * @return bool
	 */
	private function is_valid_date( $date ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $matches ) ) {
			return false;
		}

		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Error for a missing resource.
	 *
	 * @return WP_Error
	 */
	private function not_found() {
		return new WP_Error( 'wpb_not_found', __( 'Resource not found.', 'wp-booking' ), array( 'status' => 404 ) );
	}

	/**
	 * Shape a stored row for the response.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	private function prepare_item( array $row ) {
		return array(
			'id'          => (int) $row['id'],
			'name'        => (string) $row['name'],
			'description' => (string) $row['description'],
			'email'       => (string) $row['email'],
			'timezone'    => (string) $row['timezone'],
			'status'      => (string) $row['status'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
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
				'description'       => 'Resource id.',
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Arguments of the availability sub-route.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function availability_args() {
		return array(
			'date' => array(
				'description'       => 'Local date in YYYY-MM-DD format. Defaults to today.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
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
			'name'        => array(
				'description'       => 'Resource name.',
				'type'              => 'string',
				'required'          => (bool) $creating,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'description' => array(
				'description'       => 'Public description.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'wp_kses_post',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'email'       => array(
				'description'       => 'Notification address of the resource.',
				'type'              => 'string',
				'format'            => 'email',
				'required'          => false,
				'sanitize_callback' => 'sanitize_email',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'timezone'    => array(
				'description'       => 'IANA timezone of the resource, empty for the site timezone.',
				'type'              => 'string',
				'required'          => false,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'status'      => array(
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

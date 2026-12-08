<?php
/**
 * REST controller base class.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared plumbing for every endpoint of the plugin.
 *
 * The controllers translate HTTP into repository and domain calls; they never touch SQL. Keeping
 * permissions, error mapping and pagination headers here means all routes answer with the same
 * envelope, so a client can handle failures without knowing which endpoint produced them.
 */
abstract class WPB_REST_Controller extends WP_REST_Controller {

	/**
	 * Namespace of this controller's routes.
	 *
	 * @var string
	 */
	protected $namespace = 'wp-booking/v1';

	/**
	 * Whether the current user may manage bookings, services and resources.
	 *
	 * @return bool
	 */
	protected function can_manage() {
		return current_user_can( WPB_Capabilities::MANAGE );
	}

	/**
	 * Permission callback for manager-only routes.
	 *
	 * A closure keeps the capability check next to the refusal message. WordPress calls it with
	 * the request; the check does not need it, so the argument is ignored.
	 *
	 * @return callable
	 */
	protected function can_manage_permission() {
		return function () {
			if ( $this->can_manage() ) {
				return true;
			}

			return new WP_Error(
				'wpb_rest_forbidden',
				__( 'You are not allowed to manage bookings.', 'wp-booking' ),
				array( 'status' => rest_authorization_required_code() )
			);
		};
	}

	/**
	 * Permission callback for read-only endpoints.
	 *
	 * @return callable
	 */
	protected function public_permission() {
		return '__return_true';
	}

	/**
	 * Turn a plugin WP_Error into a REST response.
	 *
	 * The domain already chose the HTTP status (409 for a taken slot, 404 for a missing row), so
	 * it is honoured instead of being flattened to 500: the client needs to tell "conflict" from
	 * "broken".
	 *
	 * @param WP_Error $error Error raised by a repository or the domain service.
	 * @return WP_REST_Response
	 */
	protected function error_from( WP_Error $error ) {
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

		return $this->respond(
			array(
				'error'   => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}

	/**
	 * Build a JSON response.
	 *
	 * @param mixed $data   Payload.
	 * @param int   $status HTTP status code.
	 * @return WP_REST_Response
	 */
	protected function respond( $data, $status = 200 ) {
		return new WP_REST_Response( $data, (int) $status );
	}

	/**
	 * Add the pagination headers WordPress clients expect.
	 *
	 * @param WP_REST_Response $response Response to decorate.
	 * @param int              $total    Total rows matching the query.
	 * @param int              $per_page Page size used for the query.
	 * @return WP_REST_Response
	 */
	protected function pagination_headers( WP_REST_Response $response, $total, $per_page ) {
		$total    = max( 0, (int) $total );
		$per_page = max( 1, (int) $per_page );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );

		return $response;
	}
}

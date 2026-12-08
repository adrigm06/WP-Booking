<?php
/**
 * Admin form handlers.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles every write coming from the admin panel.
 *
 * WordPress admin forms cannot call a controller directly: they POST to `admin-post.php` with an
 * action name, and the handler must check two things before touching data — the capability (may
 * this user do it?) and the nonce (did this request come from our form, not from a foreign site?).
 * Every handler here does both, then redirects. Redirecting after POST is what stops a browser
 * refresh from creating the booking twice.
 */
final class WPB_Admin_Actions {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		$actions = array(
			'wpb_save_service'   => 'save_service',
			'wpb_delete_service' => 'delete_service',
			'wpb_save_resource'  => 'save_resource',
			'wpb_delete_resource' => 'delete_resource',
			'wpb_save_booking'   => 'save_booking',
			'wpb_set_status'     => 'set_status',
			'wpb_delete_booking' => 'delete_booking',
			'wpb_save_schedule'  => 'save_schedule',
			'wpb_save_exception' => 'save_exception',
			'wpb_start_payment'  => 'start_payment',
		);

		foreach ( $actions as $hook => $method ) {
			add_action( 'admin_post_' . $hook, array( $this, $method ) );
		}
	}

	/**
	 * Create or update a service.
	 *
	 * @return void
	 */
	public function save_service() {
		$this->guard();

		check_admin_referer( 'wpb_save_service' );

		$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$repo  = new WPB_Service_Repository();
		$input = isset( $_POST['wpb_service'] ) ? (array) wp_unslash( $_POST['wpb_service'] ) : array();

		$data = $repo->prepare( $input );

		if ( is_wp_error( $data ) ) {
			$this->redirect( WPB_Admin::SLUG_SERVICES, 'error', $data->get_error_message() );
		}

		if ( $id ) {
			$saved = $repo->update( $id, $data );
		} else {
			$saved = $repo->insert( $data );
		}

		if ( is_wp_error( $saved ) ) {
			$this->redirect( WPB_Admin::SLUG_SERVICES, 'error', $saved->get_error_message() );
		}

		$this->redirect( WPB_Admin::SLUG_SERVICES, 'updated', __( 'Service saved.', 'wp-booking' ) );
	}

	/**
	 * Delete a service.
	 *
	 * @return void
	 */
	public function delete_service() {
		$this->guard();

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		check_admin_referer( 'wpb_delete_service_' . $id );

		$deleted = ( new WPB_Service_Repository() )->delete( $id );

		$this->redirect(
			WPB_Admin::SLUG_SERVICES,
			$deleted ? 'updated' : 'error',
			$deleted ? __( 'Service deleted.', 'wp-booking' ) : __( 'Could not delete the service.', 'wp-booking' )
		);
	}

	/**
	 * Create or update a resource.
	 *
	 * @return void
	 */
	public function save_resource() {
		$this->guard();

		check_admin_referer( 'wpb_save_resource' );

		$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$repo  = new WPB_Resource_Repository();
		$input = isset( $_POST['wpb_resource'] ) ? (array) wp_unslash( $_POST['wpb_resource'] ) : array();

		$data = $repo->prepare( $input );

		if ( is_wp_error( $data ) ) {
			$this->redirect( WPB_Admin::SLUG_RESOURCES, 'error', $data->get_error_message() );
		}

		if ( $id ) {
			$saved = $repo->update( $id, $data );
		} else {
			$saved = $repo->insert( $data );

			// A new resource starts with a bookable week instead of an empty calendar.
			if ( ! is_wp_error( $saved ) ) {
				( new WPB_Availability() )->seed_default_week( $saved );
			}
		}

		if ( is_wp_error( $saved ) ) {
			$this->redirect( WPB_Admin::SLUG_RESOURCES, 'error', $saved->get_error_message() );
		}

		$this->redirect( WPB_Admin::SLUG_RESOURCES, 'updated', __( 'Resource saved.', 'wp-booking' ) );
	}

	/**
	 * Delete a resource that no booking depends on.
	 *
	 * @return void
	 */
	public function delete_resource() {
		$this->guard();

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		check_admin_referer( 'wpb_delete_resource_' . $id );

		$repo  = new WPB_Resource_Repository();
		$count = $repo->booking_count( $id );

		if ( $count > 0 ) {
			$this->redirect(
				WPB_Admin::SLUG_RESOURCES,
				'error',
				sprintf(
					/* translators: %d: number of bookings. */
					_n( 'This resource still has %d booking and cannot be deleted.', 'This resource still has %d bookings and cannot be deleted.', $count, 'wp-booking' ),
					$count
				)
			);
		}

		$deleted = $repo->delete( $id );

		$this->redirect(
			WPB_Admin::SLUG_RESOURCES,
			$deleted ? 'updated' : 'error',
			$deleted ? __( 'Resource deleted.', 'wp-booking' ) : __( 'Could not delete the resource.', 'wp-booking' )
		);
	}

	/**
	 * Create a booking from the admin panel.
	 *
	 * @return void
	 */
	public function save_booking() {
		$this->guard();

		check_admin_referer( 'wpb_save_booking' );

		$input = isset( $_POST['wpb_booking'] ) ? (array) wp_unslash( $_POST['wpb_booking'] ) : array();
		$actor = wp_get_current_user()->user_login;

		$id = ( new WPB_Booking_Service() )->create( $input, $actor );

		if ( is_wp_error( $id ) ) {
			$this->redirect( WPB_Admin::SLUG_BOOKINGS, 'error', $id->get_error_message() );
		}

		$this->redirect(
			WPB_Admin::SLUG_BOOKINGS,
			'updated',
			sprintf(
				/* translators: %d: booking id. */
				__( 'Booking #%d created.', 'wp-booking' ),
				$id
			)
		);
	}

	/**
	 * Change the status of a booking from a row action.
	 *
	 * @return void
	 */
	public function set_status() {
		$this->guard();

		$id = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0;

		check_admin_referer( 'wpb_set_status_' . $id );

		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$result = ( new WPB_Booking_Service() )->change_status( $id, $status, wp_get_current_user()->user_login );

		if ( is_wp_error( $result ) ) {
			$this->redirect( WPB_Admin::SLUG_BOOKINGS, 'error', $result->get_error_message() );
		}

		$this->redirect( WPB_Admin::SLUG_BOOKINGS, 'updated', __( 'Booking updated.', 'wp-booking' ) );
	}

	/**
	 * Delete a booking.
	 *
	 * @return void
	 */
	public function delete_booking() {
		$this->guard();

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		check_admin_referer( 'wpb_delete_booking_' . $id );

		$deleted = ( new WPB_Booking_Service() )->delete( $id, wp_get_current_user()->user_login );

		$this->redirect(
			WPB_Admin::SLUG_BOOKINGS,
			$deleted ? 'updated' : 'error',
			$deleted ? __( 'Booking deleted.', 'wp-booking' ) : __( 'Could not delete the booking.', 'wp-booking' )
		);
	}

	/**
	 * Save the weekly hours of a resource.
	 *
	 * @return void
	 */
	public function save_schedule() {
		$this->guard();

		$resource_id = isset( $_POST['resource_id'] ) ? absint( $_POST['resource_id'] ) : 0;

		check_admin_referer( 'wpb_save_schedule_' . $resource_id );

		$week_input = isset( $_POST['wpb_week'] ) ? (array) wp_unslash( $_POST['wpb_week'] ) : array();
		$week       = array();

		for ( $day = 0; $day <= 6; $day++ ) {
			$week[ $day ] = array();

			if ( empty( $week_input[ $day ]['enabled'] ) ) {
				continue;
			}

			$week[ $day ][] = array(
				'start' => isset( $week_input[ $day ]['start'] ) ? $week_input[ $day ]['start'] : '09:00',
				'end'   => isset( $week_input[ $day ]['end'] ) ? $week_input[ $day ]['end'] : '18:00',
			);
		}

		( new WPB_Availability() )->save_week( $resource_id, $week );

		$this->redirect(
			add_query_arg(
				array(
					'page' => WPB_Admin::SLUG_RESOURCES,
					'action' => 'edit',
					'id'     => $resource_id,
				),
				admin_url( 'admin.php' )
			),
			'updated',
			__( 'Weekly hours saved.', 'wp-booking' )
		);
	}

	/**
	 * Save a date exception for a resource.
	 *
	 * @return void
	 */
	public function save_exception() {
		$this->guard();

		$resource_id = isset( $_POST['resource_id'] ) ? absint( $_POST['resource_id'] ) : 0;

		check_admin_referer( 'wpb_save_exception_' . $resource_id );

		$date   = isset( $_POST['exception_date'] ) ? sanitize_text_field( wp_unslash( $_POST['exception_date'] ) ) : '';
		$closed = ! empty( $_POST['closed'] );
		$start  = isset( $_POST['start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) : '';
		$end    = isset( $_POST['end_time'] ) ? sanitize_text_field( wp_unslash( $_POST['end_time'] ) ) : '';
		$note   = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';

		$result = ( new WPB_Availability() )->save_exception( $resource_id, $date, $closed, $start, $end, $note );

		$this->redirect(
			add_query_arg(
				array(
					'page'   => WPB_Admin::SLUG_RESOURCES,
					'action' => 'edit',
					'id'     => $resource_id,
				),
				admin_url( 'admin.php' )
			),
			is_wp_error( $result ) ? 'error' : 'updated',
			is_wp_error( $result ) ? $result->get_error_message() : __( 'Exception saved.', 'wp-booking' )
		);
	}

	/**
	 * Send an admin to the payment page of a booking.
	 *
	 * The same Stripe session the customer would get from the portal: this is the "charge it now"
	 * entry point for the reception desk.
	 *
	 * @return void
	 */
	public function start_payment() {
		$this->guard();

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		check_admin_referer( 'wpb_start_payment_' . $id );

		$session = ( new WPB_Stripe() )->create_checkout_session( $id );

		if ( is_wp_error( $session ) || empty( $session['url'] ) ) {
			$this->redirect(
				WPB_Admin::SLUG_BOOKINGS,
				'error',
				is_wp_error( $session ) ? $session->get_error_message() : __( 'The payment could not be started.', 'wp-booking' )
			);
		}

		wp_redirect( esc_url_raw( $session['url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external payment provider.
		exit;
	}

	/**
	 * Require the plugin capability before any write.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! WPB_Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wp-booking' ), 403 );
		}
	}

	/**
	 * Redirect back to a plugin screen with a notice.
	 *
	 * @param string $target Screen slug or full URL.
	 * @param string $type   updated or error.
	 * @param string $message Human readable message.
	 * @return void
	 */
	private function redirect( $target, $type, $message ) {
		$url = ( 0 === strpos( $target, 'http' ) )
			? $target
			: add_query_arg( array( 'page' => $target ), admin_url( 'admin.php' ) );

		$url = add_query_arg(
			array(
				'wpb_notice'  => $type,
				'wpb_message' => rawurlencode( $message ),
			),
			$url
		);

		wp_safe_redirect( $url );
		exit;
	}
}

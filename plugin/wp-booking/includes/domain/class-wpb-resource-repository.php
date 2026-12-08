<?php
/**
 * Resources repository.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * A resource is who or what delivers the service: a person, a room, a chair.
 *
 * Bookings point at a resource, not at a user: a room cannot log in, and a person may exist
 * without a WordPress account. Both are resources.
 */
final class WPB_Resource_Repository extends WPB_Repository {

	/**
	 * Logical table name.
	 *
	 * @return string
	 */
	public function table_name() {
		return 'resources';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string,string>
	 */
	protected function columns() {
		return array(
			'name'        => '%s',
			'description' => '%s',
			'email'       => '%s',
			'timezone'    => '%s',
			'status'      => '%s',
			'created_at'  => '%s',
			'updated_at'  => '%s',
		);
	}

	/**
	 * Validate and normalise resource input.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>|WP_Error
	 */
	public function prepare( array $input ) {
		$name = isset( $input['name'] ) ? sanitize_text_field( $input['name'] ) : '';

		if ( '' === $name ) {
			return new WP_Error( 'wpb_invalid_resource', __( 'The resource needs a name.', 'wp-booking' ), array( 'status' => 400 ) );
		}

		$email    = isset( $input['email'] ) ? sanitize_email( $input['email'] ) : '';
		$timezone = isset( $input['timezone'] ) ? sanitize_text_field( $input['timezone'] ) : '';

		if ( '' !== $timezone && ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			$timezone = '';
		}

		return array(
			'name'        => $name,
			'description' => isset( $input['description'] ) ? wp_kses_post( $input['description'] ) : '',
			'email'       => $email,
			'timezone'    => $timezone,
			'status'      => ( isset( $input['status'] ) && 'inactive' === $input['status'] ) ? 'inactive' : 'active',
		);
	}

	/**
	 * Resources referenced by at least one booking, for safe deletion decisions.
	 *
	 * @param int $resource_id Resource id.
	 * @return int
	 */
	public function booking_count( $resource_id ) {
		global $wpdb;

		$bookings = WPB_Schema::table( 'bookings' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bookings} WHERE resource_id = %d", (int) $resource_id ) );
	}
}

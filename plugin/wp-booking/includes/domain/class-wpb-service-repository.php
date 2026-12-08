<?php
/**
 * Services repository.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * A service is what a customer books: "Dental check-up, 45 minutes, 60 €".
 */
final class WPB_Service_Repository extends WPB_Repository {

	/**
	 * Logical table name.
	 *
	 * @return string
	 */
	public function table_name() {
		return 'services';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string,string>
	 */
	protected function columns() {
		return array(
			'name'              => '%s',
			'description'       => '%s',
			'duration_min'      => '%d',
			'price_cents'       => '%d',
			'buffer_before_min' => '%d',
			'buffer_after_min'  => '%d',
			'capacity'          => '%d',
			'status'            => '%s',
			'created_at'        => '%s',
			'updated_at'        => '%s',
		);
	}

	/**
	 * Bookings that reference this service.
	 *
	 * Deleting a service that bookings point at would leave them with a dangling id and no name
	 * in the admin list, so the count is the answer to "may this be deleted?".
	 *
	 * @param int $service_id Service id.
	 * @return int
	 */
	public function booking_count( $service_id ) {
		global $wpdb;

		$bookings = WPB_Schema::table( 'bookings' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bookings} WHERE service_id = %d", (int) $service_id ) );
	}

	/**
	 * Validate and normalise service input.
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>|WP_Error
	 */
	public function prepare( array $input ) {
		$errors = array();

		$name = isset( $input['name'] ) ? sanitize_text_field( $input['name'] ) : '';

		if ( '' === $name ) {
			$errors[] = __( 'The service needs a name.', 'wp-booking' );
		}

		$duration = isset( $input['duration_min'] ) ? absint( $input['duration_min'] ) : 0;

		if ( $duration < 5 || $duration > 1440 ) {
			$errors[] = __( 'Duration must be between 5 and 1440 minutes.', 'wp-booking' );
		}

		$price = 0;

		if ( isset( $input['price'] ) && '' !== $input['price'] ) {
			$price = (int) round( (float) str_replace( ',', '.', (string) $input['price'] ) * 100 );
		}

		if ( $price < 0 ) {
			$errors[] = __( 'The price cannot be negative.', 'wp-booking' );
		}

		if ( $errors ) {
			return new WP_Error( 'wpb_invalid_service', implode( ' ', $errors ), array( 'status' => 400 ) );
		}

		return array(
			'name'              => $name,
			'description'       => isset( $input['description'] ) ? wp_kses_post( $input['description'] ) : '',
			'duration_min'      => $duration,
			'price_cents'       => $price,
			'buffer_before_min' => isset( $input['buffer_before_min'] ) ? min( 240, absint( $input['buffer_before_min'] ) ) : 0,
			'buffer_after_min'  => isset( $input['buffer_after_min'] ) ? min( 240, absint( $input['buffer_after_min'] ) ) : 0,
			'capacity'          => isset( $input['capacity'] ) ? max( 1, absint( $input['capacity'] ) ) : 1,
			'status'            => ( isset( $input['status'] ) && 'inactive' === $input['status'] ) ? 'inactive' : 'active',
		);
	}
}

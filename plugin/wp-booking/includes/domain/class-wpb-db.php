<?php
/**
 * Database transaction helper.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs a unit of work atomically.
 *
 * WordPress offers no transaction API, so the plugin wraps the raw statements. Any WP_Error or
 * exception rolls the whole unit back: a half-written booking with no resource, or two bookings
 * created because the second failure was ignored, is worse than no booking at all.
 */
final class WPB_DB {

	/**
	 * Execute a callback inside a transaction.
	 *
	 * @param callable $callback Returns a value or a WP_Error.
	 * @return mixed|WP_Error The callback result, or a WP_Error when it must be rolled back.
	 */
	public static function transaction( $callback ) {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$result = $callback();

			if ( is_wp_error( $result ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return $result;
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			return $result;
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			return new WP_Error(
				'wpb_transaction_failed',
				$e->getMessage(),
				array( 'status' => 500 )
			);
		}
	}
}

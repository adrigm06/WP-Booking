<?php
/**
 * Repository base class.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared CRUD for a plugin table.
 *
 * WordPress gives you $wpdb and nothing else, so every table needs the same four operations.
 * Having them here means column names are declared once per table, used to build the SQL, and
 * therefore never come from user input. That is the difference between a prepared query and a
 * string that only looks prepared.
 */
abstract class WPB_Repository {

	/**
	 * Logical table name without prefix: services, resources or bookings.
	 *
	 * @return string
	 */
	abstract public function table_name();

	/**
	 * Writable columns and their $wpdb format placeholder.
	 *
	 * @return array<string,string>
	 */
	abstract protected function columns();

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public function table() {
		return WPB_Schema::table( $this->table_name() );
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * Storing UTC (never site-local time) is what keeps bookings correct across daylight saving
	 * changes: the site timezone is presentation, the database is absolute.
	 *
	 * @return string
	 */
	protected function now() {
		return current_time( 'mysql', true );
	}

	/**
	 * All rows, optionally filtered by status.
	 *
	 * @param string $status Optional status filter.
	 * @param string $order  Order direction.
	 * @return array<int,array<string,mixed>>
	 */
	public function all( $status = '', $order = 'ASC' ) {
		global $wpdb;

		$table = $this->table();
		$order = ( 'DESC' === strtoupper( $order ) ) ? 'DESC' : 'ASC';

		if ( '' === $status ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code, not input.
			$sql = "SELECT * FROM {$table} ORDER BY name {$order}";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- no placeholders to prepare: table is code-owned and $order is whitelisted.
			return $wpdb->get_results( $sql, ARRAY_A );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code, not input.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY name {$order}", $status );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is prepared on the call above.
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * One row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function find( $id ) {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code, not input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string,mixed> $data Column values, already validated by the caller.
	 * @return int|WP_Error Inserted id.
	 */
	public function insert( array $data ) {
		global $wpdb;

		$data = $this->filter_columns( $data );
		$data = $this->stamp( $data, true );

		$result = $wpdb->insert( $this->table(), $data, $this->formats_for( array_keys( $data ) ) );

		if ( false === $result ) {
			return new WP_Error( 'wpb_insert_failed', $wpdb->last_error ? $wpdb->last_error : __( 'Could not save the record.', 'wp-booking' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a row.
	 *
	 * @param int                 $id   Row id.
	 * @param array<string,mixed> $data Column values.
	 * @return true|WP_Error
	 */
	public function update( $id, array $data ) {
		global $wpdb;

		$data = $this->filter_columns( $data );
		$data = $this->stamp( $data, false );

		$result = $wpdb->update(
			$this->table(),
			$data,
			array( 'id' => (int) $id ),
			$this->formats_for( array_keys( $data ) ),
			array( '%d' )
		);

		if ( false === $result ) {
			return new WP_Error( 'wpb_update_failed', $wpdb->last_error ? $wpdb->last_error : __( 'Could not update the record.', 'wp-booking' ) );
		}

		return true;
	}

	/**
	 * Delete a row.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;

		return (bool) $wpdb->delete( $this->table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Keep only the declared columns.
	 *
	 * @param array<string,mixed> $data Raw data.
	 * @return array<string,mixed>
	 */
	protected function filter_columns( array $data ) {
		return array_intersect_key( $data, $this->columns() );
	}

	/**
	 * Build the $wpdb format list for a set of columns.
	 *
	 * @param string[] $keys Column names.
	 * @return string[]
	 */
	protected function formats_for( array $keys ) {
		$columns = $this->columns();
		$formats = array();

		foreach ( $keys as $key ) {
			$formats[] = isset( $columns[ $key ] ) ? $columns[ $key ] : '%s';
		}

		return $formats;
	}

	/**
	 * Add created_at/updated_at automatically.
	 *
	 * @param array<string,mixed> $data     Column values.
	 * @param bool                $creating True on insert.
	 * @return array<string,mixed>
	 */
	protected function stamp( array $data, $creating ) {
		$columns = $this->columns();
		$now     = $this->now();

		if ( $creating && isset( $columns['created_at'] ) && empty( $data['created_at'] ) ) {
			$data['created_at'] = $now;
		}

		if ( isset( $columns['updated_at'] ) && empty( $data['updated_at'] ) ) {
			$data['updated_at'] = $now;
		}

		return $data;
	}
}

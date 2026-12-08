<?php
/**
 * Base test case for the WP Booking suite.
 *
 * Every test runs inside a SQLite transaction that is rolled back in tearDown(), so the dev
 * database keeps its rows. Two details of this environment shape the implementation:
 *
 * 1. The SQLite drop-in supports START TRANSACTION/ROLLBACK for statements executed here.
 *    It is verified by test_the_sqlite_drop_in_supports_transaction_rollback().
 * 2. WPB_Booking_Service::create() opens its own transaction through WPB_DB::transaction().
 *    The drop-in emulates MySQL semantics for nested `START TRANSACTION`: it COMMITs the
 *    already-open transaction first. A booking write therefore commits everything created
 *    before it, and the closing ROLLBACK cannot undo it. For that reason tearDown() also
 *    deletes every fixture it created, by id and by the unique per-test marker, and then
 *    asserts that each plugin table is back to its starting row count.
 *
 * The marker (`PHPUnit <uniqid>`) travels in the service/resource names and the customer
 * email, so a fixture left behind by a crashed run can be found and removed by hand.
 *
 * @package WP_Booking
 */

/**
 * Shared fixtures, helpers and isolation for every test class.
 */
abstract class WPB_TestCase extends PHPUnit\Framework\TestCase {

	/**
	 * Unique marker of the current test, present in every fixture name.
	 *
	 * @var string
	 */
	protected $marker = '';

	/**
	 * Customer email used by the current test, also carrying the marker.
	 *
	 * @var string
	 */
	protected $email = '';

	/**
	 * Service ids created by the test.
	 *
	 * @var int[]
	 */
	protected $service_ids = array();

	/**
	 * Resource ids created by the test.
	 *
	 * @var int[]
	 */
	protected $resource_ids = array();

	/**
	 * Booking ids created by the test.
	 *
	 * @var int[]
	 */
	protected $booking_ids = array();

	/**
	 * Row counts of the plugin tables before the test.
	 *
	 * @var array<string,int>
	 */
	protected $starting_counts = array();

	/**
	 * Lazily created default service id.
	 *
	 * @var int
	 */
	private $default_service_id = 0;

	/**
	 * Lazily created default resource id.
	 *
	 * @var int
	 */
	private $default_resource_id = 0;

	/**
	 * Start a transaction, record the baseline and build a fresh marker.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wpdb;

		wp_set_current_user( 0 );

		$unique       = uniqid();
		$this->marker = 'PHPUnit ' . $unique;
		$this->email  = 'phpunit-' . $unique . '@example.test';

		$this->service_ids       = array();
		$this->resource_ids      = array();
		$this->booking_ids       = array();
		$this->default_service_id  = 0;
		$this->default_resource_id = 0;
		$this->starting_counts     = $this->table_counts();

		$started = $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertNotFalse(
			$started,
			'The SQLite drop-in refused START TRANSACTION: ' . $wpdb->last_error
		);
	}

	/**
	 * Roll back, remove the fixtures the test committed and prove the tables are unchanged.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $wpdb;

		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->remove_fixtures();

		$remaining = $this->changed_tables();

		parent::tearDown();

		$this->assertSame(
			array(),
			$remaining,
			'Test fixtures were left behind in the dev database. Row counts changed: ' .
			wp_json_encode( $remaining ) . '. Marker: ' . $this->marker
		);
	}

	/**
	 * Create a service and remember it for cleanup.
	 *
	 * @param array<string,mixed> $overrides Fields to override.
	 * @return int Service id.
	 */
	protected function create_service( array $overrides = array() ): int {
		$repo = new WPB_Service_Repository();

		$input = array_merge(
			array(
				'name'              => $this->marker . ' service',
				'description'       => 'Fixture created by ' . $this->marker,
				'duration_min'      => 30,
				'price'             => '0',
				'buffer_before_min' => 0,
				'buffer_after_min'  => 0,
				'capacity'          => 1,
				'status'            => 'active',
			),
			$overrides
		);

		$data = $repo->prepare( $input );

		if ( is_wp_error( $data ) ) {
			$this->fail( 'The service fixture is invalid: ' . $data->get_error_message() );
		}

		$id = $repo->insert( $data );

		if ( is_wp_error( $id ) ) {
			$this->fail( 'Could not insert the service fixture: ' . $id->get_error_message() );
		}

		$this->service_ids[] = (int) $id;

		return (int) $id;
	}

	/**
	 * Create a resource, seed its default week (Mon-Fri 09:00-18:00) and remember it.
	 *
	 * @param array<string,mixed> $overrides Fields to override.
	 * @return int Resource id.
	 */
	protected function create_resource( array $overrides = array() ): int {
		$repo = new WPB_Resource_Repository();

		$input = array_merge(
			array(
				'name'        => $this->marker . ' resource',
				'description' => 'Fixture created by ' . $this->marker,
				'email'       => $this->email,
				'timezone'    => '',
				'status'      => 'active',
			),
			$overrides
		);

		$data = $repo->prepare( $input );

		if ( is_wp_error( $data ) ) {
			$this->fail( 'The resource fixture is invalid: ' . $data->get_error_message() );
		}

		$id = $repo->insert( $data );

		if ( is_wp_error( $id ) ) {
			$this->fail( 'Could not insert the resource fixture: ' . $id->get_error_message() );
		}

		$id = (int) $id;

		( new WPB_Availability() )->seed_default_week( $id );

		$this->resource_ids[] = $id;

		return $id;
	}

	/**
	 * Create a booking through the domain service, as every entry point does.
	 *
	 * @param array<string,mixed> $overrides Fields to override.
	 * @return int|WP_Error Booking id or the service error.
	 */
	protected function create_booking( array $overrides = array() ) {
		if ( ! array_key_exists( 'service_id', $overrides ) ) {
			$overrides['service_id'] = $this->default_service_id();
		}

		if ( ! array_key_exists( 'resource_id', $overrides ) ) {
			$overrides['resource_id'] = $this->default_resource_id();
		}

		$input = array_merge(
			array(
				'start'          => $this->next_weekday_local(),
				'customer_name'  => $this->marker . ' customer',
				'customer_email' => $this->email,
				'customer_phone' => '',
				'notes'          => 'Fixture created by ' . $this->marker,
			),
			$overrides
		);

		$id = ( new WPB_Booking_Service() )->create( $input, 'phpunit' );

		if ( ! is_wp_error( $id ) ) {
			$this->booking_ids[] = (int) $id;
		}

		return $id;
	}

	/**
	 * A future weekday in site-local time.
	 *
	 * @param int    $days_ahead Minimum days from today.
	 * @param string $time       H:i.
	 * @return string Y-m-d H:i in the site timezone.
	 */
	protected function next_weekday_local( int $days_ahead = 1, string $time = '10:00' ): string {
		$timezone = wp_timezone();
		$now      = new DateTimeImmutable( 'now', $timezone );
		$candidate = ( new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $time, $timezone ) )
			->modify( sprintf( '+%d days', max( 0, $days_ahead ) ) );

		while ( (int) $candidate->format( 'N' ) >= 6 || $candidate <= $now ) {
			$candidate = $candidate->modify( '+1 day' );
		}

		return $candidate->format( 'Y-m-d H:i' );
	}

	/**
	 * Assert that a value is a WP_Error, optionally with an exact error code.
	 *
	 * @param mixed  $result  Value under test.
	 * @param string $code    Expected error code.
	 * @param string $message Failure message.
	 * @return void
	 */
	protected function assertWPError( $result, string $code = '', string $message = '' ): void {
		$this->assertInstanceOf( WP_Error::class, $result, $message );

		if ( '' !== $code ) {
			$this->assertSame( $code, $result->get_error_code(), $message );
		}
	}

	/**
	 * Kept out of create_booking() so a test that passes its own service does not get an extra one.
	 *
	 * @return int
	 */
	protected function default_service_id(): int {
		if ( 0 === $this->default_service_id ) {
			$this->default_service_id = $this->create_service();
		}

		return $this->default_service_id;
	}

	/**
	 * Kept out of create_booking() so a test that passes its own resource does not get an extra one.
	 *
	 * @return int
	 */
	protected function default_resource_id(): int {
		if ( 0 === $this->default_resource_id ) {
			$this->default_resource_id = $this->create_resource();
		}

		return $this->default_resource_id;
	}

	/**
	 * Current row count of every table the plugin owns.
	 *
	 * @return array<string,int>
	 */
	protected function table_counts(): array {
		global $wpdb;

		$counts = array();

		foreach ( $this->table_names() as $logical => $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
			$counts[ $logical ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

		return $counts;
	}

	/**
	 * Delete every fixture the test created, including rows committed by a booking transaction.
	 *
	 * @return void
	 */
	private function remove_fixtures(): void {
		global $wpdb;

		$tables = $this->table_names();
		$like   = $wpdb->esc_like( $this->marker ) . '%';

		$booking_ids = $this->find_ids(
			$tables['bookings'],
			'customer_email',
			$this->email,
			$this->booking_ids
		);

		foreach ( $booking_ids as $booking_id ) {
			$wpdb->delete( $tables['booking_events'], array( 'booking_id' => $booking_id ), array( '%d' ) );
			$wpdb->delete( $tables['slot_locks'], array( 'booking_id' => $booking_id ), array( '%d' ) );
			$wpdb->delete( $tables['notifications'], array( 'booking_id' => $booking_id ), array( '%d' ) );
			$wpdb->delete( $tables['bookings'], array( 'id' => $booking_id ), array( '%d' ) );
		}

		$wpdb->delete( $tables['notifications'], array( 'recipient' => $this->email ), array( '%s' ) );
		$wpdb->delete( $tables['booking_events'], array( 'actor' => $this->marker ), array( '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$resource_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$tables['resources']} WHERE name LIKE %s", $like ) );

		foreach ( array_unique( array_merge( $this->resource_ids, array_map( 'intval', (array) $resource_ids ) ) ) as $resource_id ) {
			$wpdb->delete( $tables['schedules'], array( 'resource_id' => $resource_id ), array( '%d' ) );
			$wpdb->delete( $tables['exceptions'], array( 'resource_id' => $resource_id ), array( '%d' ) );
			$wpdb->delete( $tables['resources'], array( 'id' => $resource_id ), array( '%d' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$service_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$tables['services']} WHERE name LIKE %s", $like ) );

		foreach ( array_unique( array_merge( $this->service_ids, array_map( 'intval', (array) $service_ids ) ) ) as $service_id ) {
			$wpdb->delete( $tables['services'], array( 'id' => $service_id ), array( '%d' ) );
		}
	}

	/**
	 * Ids matching a column value, merged with the ids the helper already knows about.
	 *
	 * @param string $table   Table name.
	 * @param string $column  Column to filter.
	 * @param string $value   Value to match.
	 * @param int[]  $tracked Ids recorded by the helper.
	 * @return int[]
	 */
	private function find_ids( string $table, string $column, string $value, array $tracked ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$column} = %s", $value ) );

		return array_values( array_unique( array_merge( array_map( 'intval', $tracked ), array_map( 'intval', (array) $found ) ) ) );
	}

	/**
	 * Tables whose row count differs from the baseline.
	 *
	 * @return array<string,array<string,int>>
	 */
	private function changed_tables(): array {
		$current = $this->table_counts();
		$changed = array();

		foreach ( $this->starting_counts as $logical => $expected ) {
			if ( (int) $current[ $logical ] !== (int) $expected ) {
				$changed[ $logical ] = array(
					'before' => (int) $expected,
					'after'  => (int) $current[ $logical ],
				);
			}
		}

		return $changed;
	}

	/**
	 * Logical name to fully qualified table name.
	 *
	 * @return array<string,string>
	 */
	private function table_names(): array {
		$tables = array();

		foreach ( array( 'services', 'resources', 'bookings', 'booking_events', 'schedules', 'exceptions', 'notifications', 'slot_locks' ) as $logical ) {
			$tables[ $logical ] = WPB_Schema::table( $logical );
		}

		return $tables;
	}
}

/*
 * PHPUnit 11 maps a test file to a class whose short name ends with the file basename. The
 * quality gate mandates `test-*.php` names, and a hyphen is not legal in a PHP class name, so
 * the per-file test methods are traits and this class composes them into the one class PHPUnit
 * can discover from TestCase.php. Each file still owns its rules and methods.
 */
require_once __DIR__ . '/test-booking-rules.php';
require_once __DIR__ . '/test-availability.php';
require_once __DIR__ . '/test-datetime.php';
require_once __DIR__ . '/test-rest-api.php';
require_once __DIR__ . '/test-integrations.php';

/**
 * The aggregate PHPUnit runs; short name ends with the file basename as PHPUnit requires.
 */
final class WPB_Booking_TestSuite_TestCase extends WPB_TestCase {

	use WPB_Booking_Rules_Tests;
	use WPB_Availability_Tests;
	use WPB_Datetime_Tests;
	use WPB_Rest_Api_Tests;
	use WPB_Integrations_Tests;
}

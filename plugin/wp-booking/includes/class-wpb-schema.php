<?php
/**
 * Database schema.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin tables and their upgrades.
 *
 * Table names are derived from $wpdb->prefix at runtime, so nothing outside this class may
 * assume "wp_". The schema version lives in an option and is compared on every load: that is
 * what lets a plugin update add a column on a site whose plugin folder was replaced instead of
 * reactivated (WordPress does not fire activation hooks on update).
 */
final class WPB_Schema {

	/**
	 * Current schema version. Bump whenever a table definition changes.
	 */
	const VERSION = '1.5.0';

	/**
	 * Option holding the installed schema version.
	 */
	const VERSION_OPTION = 'wpb_db_version';

	/**
	 * Fully qualified table name.
	 *
	 * @param string $table Logical name: services, resources or bookings.
	 * @return string
	 */
	public static function table( $table ) {
		global $wpdb;

		return $wpdb->prefix . 'wpb_' . $table;
	}

	/**
	 * Create or update every table.
	 *
	 * @return void
	 */
	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::definitions() as $sql ) {
			dbDelta( $sql );
		}

		self::drop_legacy_slot_index();

		/*
		 * The version is stamped only when the backfill reported success. Otherwise the upgrade is
		 * retried on the next request instead of leaving every existing booking without a lock while
		 * the option claims the site is up to date.
		 */
		if ( self::backfill_slot_locks() ) {
			update_option( self::VERSION_OPTION, self::VERSION );
		}
	}

	/**
	 * Run install() when the stored schema version is behind the code.
	 *
	 * @return bool True when an upgrade ran.
	 */
	public static function maybe_upgrade() {
		$installed = get_option( self::VERSION_OPTION );

		if ( self::VERSION === $installed ) {
			return false;
		}

		self::install();

		return true;
	}

	/**
	 * Remove the UNIQUE index older versions kept on bookings.
	 *
	 * dbDelta adds and changes columns and indexes but never drops one, so the legacy index has to
	 * be removed explicitly. Leaving it in place would block rebooking a cancelled slot, which is
	 * the defect this migration fixes. Idempotent: it returns as soon as the index is absent.
	 *
	 * @return void
	 */
	private static function drop_legacy_slot_index() {
		global $wpdb;

		$table = self::table( 'bookings' );
		$found = false;

		$wpdb->suppress_errors( true );
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is code.
		$wpdb->suppress_errors( false );

		foreach ( (array) $indexes as $index ) {
			if ( isset( $index['Key_name'] ) && 'slot' === $index['Key_name'] ) {
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			return;
		}

		$wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX slot" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- schema change, table name is code.
		$wpdb->suppress_errors( false );
	}

	/**
	 * Give the lock rows to bookings that hold their slot but predate the lock table.
	 *
	 * Without this, an existing site would upgrade and silently lose the race protection for every
	 * appointment already in the calendar. Idempotent: an existing lock is left alone.
	 *
	 * @return bool True when the lock table matches the bookings that need it.
	 */
	private static function backfill_slot_locks() {
		global $wpdb;

		$bookings = self::table( 'bookings' );
		$locks    = self::table( 'slot_locks' );

		$wpdb->suppress_errors( true );
		$result = $wpdb->query(
			"INSERT INTO {$locks} (resource_id, start_at, booking_id, created_at)
			SELECT b.resource_id, b.start_at, b.id, b.created_at
			FROM {$bookings} b
			LEFT JOIN {$locks} l ON l.booking_id = b.id
			WHERE l.id IS NULL AND b.status IN ('pending','confirmed')"
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- code-owned table names, no user input.
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( false );

		if ( false !== $result ) {
			delete_option( 'wpb_slot_lock_error' );

			return true;
		}

		/*
		 * Record why it failed and leave the schema version behind, so the upgrade is retried on the
		 * next request instead of claiming a state the database is not in. The option is what an
		 * administrator can look at; it is not logged as a PHP notice, which would fire on every page.
		 */
		if ( '' !== trim( (string) $error ) ) {
			update_option( 'wpb_slot_lock_error', $error );
		}

		return false;
	}

	/**
	 * Table definitions in dbDelta's expected format.
	 *
	 * dbDelta parses this text, so the formatting matters: one column per line, two spaces after
	 * PRIMARY KEY, lowercase KEY definitions, and the table definition closing parenthesis in its
	 * own statement. Deviating makes dbDelta silently skip the change.
	 *
	 * @return string[]
	 */
	private static function definitions() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$services        = self::table( 'services' );
		$resources       = self::table( 'resources' );
		$bookings        = self::table( 'bookings' );
		$events          = self::table( 'booking_events' );
		$schedules       = self::table( 'schedules' );
		$exceptions      = self::table( 'exceptions' );
		$notifications   = self::table( 'notifications' );
		$locks           = self::table( 'slot_locks' );

		$sql = array();

		$sql[] = "CREATE TABLE {$services} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL,
  description text NULL,
  duration_min smallint(5) unsigned NOT NULL DEFAULT 30,
  price_cents int(10) unsigned NOT NULL DEFAULT 0,
  buffer_before_min smallint(5) unsigned NOT NULL DEFAULT 0,
  buffer_after_min smallint(5) unsigned NOT NULL DEFAULT 0,
  capacity smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$resources} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL,
  description text NULL,
  email varchar(191) NULL,
  timezone varchar(64) NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset_collate};";

		/*
		 * Uniqueness lives in its own table (see below), not here: a cancelled booking keeps its row
		 * for history but must stop holding the slot, and a UNIQUE index on this table would keep
		 * the slot blocked forever.
		 *
		 * block_start/block_end are the appointment widened by the service buffers. Conflict checks
		 * compare those, so a 15-minute clean-up after a 10:00 appointment blocks until 11:00.
		 */
		$sql[] = "CREATE TABLE {$bookings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  service_id bigint(20) unsigned NOT NULL,
  customer_name varchar(191) NOT NULL,
  customer_email varchar(191) NOT NULL,
  customer_phone varchar(50) NULL,
  start_at datetime NOT NULL,
  end_at datetime NOT NULL,
  block_start datetime NOT NULL,
  block_end datetime NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  payment_status varchar(20) NOT NULL DEFAULT 'none',
  amount_cents int(10) unsigned NOT NULL DEFAULT 0,
  token char(64) NULL,
  notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY period (resource_id,block_start,block_end),
  KEY status (status),
  KEY customer_email (customer_email),
  KEY token (token)
) {$charset_collate};";

		/*
		 * The slot lock is the last line of defence against double booking, and it is a separate
		 * table on purpose. The UNIQUE index makes two concurrent inserts for the same slot fail at
		 * the database level even when both PHP processes passed the application check. Holding
		 * the lock in its own row means cancelling a booking deletes the lock and frees the slot,
		 * while the booking row itself stays as history.
		 */
		$sql[] = "CREATE TABLE {$locks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  start_at datetime NOT NULL,
  booking_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slot (resource_id,start_at),
  KEY booking (booking_id)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  event varchar(40) NOT NULL,
  actor varchar(191) NOT NULL DEFAULT 'system',
  message text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY booking (booking_id,id)
) {$charset_collate};";

		/*
		 * Weekly opening hours are rows, not a serialised array: "does any resource open on Sunday
		 * before 10:00" is then a query, and a calendar editor can save one row per day.
		 */
		$sql[] = "CREATE TABLE {$schedules} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  weekday tinyint(1) unsigned NOT NULL,
  start_time time NOT NULL,
  end_time time NOT NULL,
  PRIMARY KEY  (id),
  KEY resource_weekday (resource_id,weekday)
) {$charset_collate};";

		$sql[] = "CREATE TABLE {$exceptions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  resource_id bigint(20) unsigned NOT NULL,
  exception_date date NOT NULL,
  closed tinyint(1) unsigned NOT NULL DEFAULT 0,
  start_time time NULL,
  end_time time NULL,
  note varchar(191) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY resource_date (resource_id,exception_date)
) {$charset_collate};";

		/*
		 * Outgoing messages are rows before they are emails. A queue is what makes delivery
		 * observable and retryable: wp_mail() returns true for "handed to PHP", not for
		 * "delivered", and a reminder that fails silently is worse than one that is late.
		 */
		$sql[] = "CREATE TABLE {$notifications} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  type varchar(40) NOT NULL,
  recipient varchar(191) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  scheduled_at datetime NOT NULL,
  sent_at datetime NULL,
  last_error text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY due (status,scheduled_at),
  KEY booking (booking_id)
) {$charset_collate};";

		return $sql;
	}
}

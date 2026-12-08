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
	const VERSION = '1.4.0';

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

		update_option( self::VERSION_OPTION, self::VERSION );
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
		 * The UNIQUE index on (resource_id, start_at) is the last line of defence against double
		 * booking: it makes two inserts for the same slot fail at the database level, even if two
		 * PHP processes pass every check at the same moment. It does not prevent partially
		 * overlapping ranges (09:00-10:00 and 09:30-10:30), which the booking service rejects
		 * inside a transaction. Both layers are required.
		 *
		 * block_start/block_end are the appointment widened by the service buffers. Conflict checks
		 * compare those, so a 15-minute clean-up after a 10:00 appointment really blocks 10:15.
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
  UNIQUE KEY slot (resource_id,start_at),
  KEY period (resource_id,block_start,block_end),
  KEY status (status),
  KEY customer_email (customer_email),
  KEY token (token)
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

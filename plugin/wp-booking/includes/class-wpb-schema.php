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
	const VERSION = '1.0.0';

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
  status varchar(20) NOT NULL DEFAULT 'pending',
  payment_status varchar(20) NOT NULL DEFAULT 'none',
  amount_cents int(10) unsigned NOT NULL DEFAULT 0,
  token char(64) NULL,
  notes text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slot (resource_id,start_at),
  KEY period (resource_id,start_at,end_at),
  KEY status (status),
  KEY customer_email (customer_email),
  KEY token (token)
) {$charset_collate};";

		return $sql;
	}
}

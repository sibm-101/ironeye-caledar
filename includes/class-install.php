<?php
/**
 * Activation, database tables and capabilities.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installer.
 */
class IEB_Install {

	const DB_VERSION = '2';
	const CAP        = 'manage_ironeye_booking';

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( self::CAP );
		}
		update_option( 'ieb_db_version', self::DB_VERSION, false );
	}

	/**
	 * Run table upgrades after the plugin is updated.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'ieb_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Table names.
	 *
	 * @param string $name bookings|locks.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'ieb_' . $name;
	}

	/**
	 * Create or update tables.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$bookings = self::table( 'bookings' );
		$locks    = self::table( 'locks' );

		dbDelta(
			"CREATE TABLE {$bookings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  token varchar(64) NOT NULL,
  calendar_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  start_utc datetime NOT NULL,
  end_utc datetime NOT NULL,
  visitor_tz varchar(64) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(64) NOT NULL DEFAULT '',
  answers longtext NULL,
  appointment_name varchar(190) NOT NULL DEFAULT '',
  location_type varchar(20) NOT NULL DEFAULT '',
  location_details text NULL,
  google_calendar_id varchar(255) NOT NULL DEFAULT '',
  google_event_id varchar(255) NOT NULL DEFAULT '',
  google_event_link text NULL,
  admin_email_status varchar(20) NOT NULL DEFAULT '',
  visitor_email_status varchar(20) NOT NULL DEFAULT '',
  email_error text NULL,
  reminders_sent text NULL,
  error text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY calendar_start (calendar_id,start_utc),
  KEY status (status)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$locks} (
  lock_name varchar(100) NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (lock_name)
) {$charset};"
		);
	}
}

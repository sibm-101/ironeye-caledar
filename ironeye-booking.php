<?php
/**
 * Plugin Name:       Ironeye Booking
 * Plugin URI:        https://github.com/sibm-101/ironeye-caledar
 * Description:       Booking pages with logo, video and an appointment calendar connected to Google Calendar. Manage multiple calendars, custom questions, emails and bookings from the dashboard.
 * Version:           1.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Ironeye
 * License:           GPL-2.0-or-later
 * Text Domain:       ironeye-booking
 * Update URI:        https://github.com/sibm-101/ironeye-caledar
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

define( 'IEB_VERSION', '1.3.0' );
define( 'IEB_FILE', __FILE__ );
define( 'IEB_DIR', plugin_dir_path( __FILE__ ) );
define( 'IEB_URL', plugin_dir_url( __FILE__ ) );
define( 'IEB_DEFAULT_REPO', 'sibm-101/ironeye-caledar' );

require_once IEB_DIR . 'includes/class-crypto.php';
require_once IEB_DIR . 'includes/class-install.php';
require_once IEB_DIR . 'includes/class-calendars.php';
require_once IEB_DIR . 'includes/class-google.php';
require_once IEB_DIR . 'includes/class-availability.php';
require_once IEB_DIR . 'includes/class-bookings.php';
require_once IEB_DIR . 'includes/class-booking-service.php';
require_once IEB_DIR . 'includes/class-emails.php';
require_once IEB_DIR . 'includes/class-ics.php';
require_once IEB_DIR . 'includes/class-rest.php';
require_once IEB_DIR . 'includes/class-shortcodes.php';
require_once IEB_DIR . 'includes/class-updater.php';
require_once IEB_DIR . 'includes/class-reminders.php';

register_activation_hook( __FILE__, array( 'IEB_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'IEB_Reminders', 'unschedule' ) );

add_action( 'plugins_loaded', 'ieb_boot' );

/**
 * Boot the plugin.
 */
function ieb_boot() {
	IEB_Install::maybe_upgrade();
	IEB_Calendars::init();
	IEB_Google::init();
	IEB_Rest::init();
	IEB_Shortcodes::init();
	IEB_ICS::init();
	IEB_Updater::init();
	IEB_Reminders::init();

	if ( is_admin() ) {
		require_once IEB_DIR . 'includes/admin/class-admin.php';
		require_once IEB_DIR . 'includes/admin/class-bookings-table.php';
		IEB_Admin::init();
	}
}

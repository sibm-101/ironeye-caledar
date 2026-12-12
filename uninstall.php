<?php
/**
 * Uninstall: removes data only if the admin opted in (Settings > Data).
 *
 * @package IroneyeBooking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'ieb_send_reminders' );

if ( ! get_option( 'ieb_delete_on_uninstall' ) ) {
	return;
}

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ieb_bookings" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ieb_locks" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ieb\\_%' OR option_name LIKE '\\_transient\\_ieb\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ieb\\_%'" );
// phpcs:enable
foreach ( get_posts( array( 'post_type' => 'ieb_calendar', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
	wp_delete_post( $id, true );
}
$role = get_role( 'administrator' );
if ( $role ) {
	$role->remove_cap( 'manage_ironeye_booking' );
}

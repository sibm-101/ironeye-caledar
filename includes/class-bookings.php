<?php
/**
 * Booking records + locking.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Booking repository.
 */
class IEB_Bookings {

	const STATUSES = array(
		'pending'   => 'Pending',
		'confirmed' => 'Confirmed',
		'failed'    => 'Failed',
		'cancelled' => 'Cancelled',
	);

	/** Pending bookings older than this are considered abandoned (e.g. a crashed request). */
	const PENDING_TTL = 600;

	/**
	 * IDs of calendars that share the same Google calendar (they must not double-book each other).
	 *
	 * @param array $cal Calendar.
	 * @return int[]
	 */
	public static function sibling_calendar_ids( array $cal ) {
		$ids = array( (int) $cal['id'] );
		if ( '' === $cal['google_calendar_id'] ) {
			return $ids;
		}
		foreach ( IEB_Calendars::all() as $post ) {
			$other = IEB_Calendars::get( $post->ID );
			if ( $other && $other['google_calendar_id'] === $cal['google_calendar_id'] ) {
				$ids[] = (int) $post->ID;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Busy intervals from WordPress bookings (confirmed + recent pending).
	 *
	 * @param array $cal  Calendar.
	 * @param int   $from Start.
	 * @param int   $to   End.
	 * @return array
	 */
	public static function busy_intervals( array $cal, $from, $to ) {
		global $wpdb;
		$table = IEB_Install::table( 'bookings' );
		$ids   = self::sibling_calendar_ids( $cal );
		$in    = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_utc, end_utc FROM {$table}
				WHERE calendar_id IN ({$in})
				AND start_utc < %s AND end_utc > %s
				AND ( status = 'confirmed' OR ( status = 'pending' AND created_at > %s ) )",
				gmdate( 'Y-m-d H:i:s', $to ),
				gmdate( 'Y-m-d H:i:s', $from ),
				gmdate( 'Y-m-d H:i:s', time() - self::PENDING_TTL )
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( strtotime( $r['start_utc'] . ' UTC' ), strtotime( $r['end_utc'] . ' UTC' ) );
		}
		return $out;
	}

	/**
	 * Insert a booking.
	 *
	 * @param array $data Columns.
	 * @return int|false
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$data['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$ok                 = $wpdb->insert( IEB_Install::table( 'bookings' ), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Update a booking.
	 *
	 * @param int   $id   ID.
	 * @param array $data Columns.
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$wpdb->update( IEB_Install::table( 'bookings' ), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Get one booking.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = IEB_Install::table( 'bookings' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Get by public token.
	 *
	 * @param string $token Token.
	 * @return array|null
	 */
	public static function get_by_token( $token ) {
		global $wpdb;
		$table = IEB_Install::table( 'bookings' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ), ARRAY_A ); // phpcs:ignore
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Delete.
	 *
	 * @param int $id ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( IEB_Install::table( 'bookings' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Decode JSON columns and add unix times.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function hydrate( array $row ) {
		$answers        = json_decode( (string) $row['answers'], true );
		$row['answers'] = is_array( $answers ) ? $answers : array();
		$row['start']   = strtotime( $row['start_utc'] . ' UTC' );
		$row['end']     = strtotime( $row['end_utc'] . ' UTC' );
		$reminders             = json_decode( (string) ( $row['reminders_sent'] ?? '' ), true );
		$row['reminders_sent'] = is_array( $reminders ) ? $reminders : array();
		return $row;
	}

	/**
	 * Acquire a short-lived mutex (portable: a row with a primary key in our locks table).
	 *
	 * @param string $name    Lock name.
	 * @param int    $wait    Seconds to wait.
	 * @param int    $ttl     Seconds before an orphaned lock expires.
	 * @return bool
	 */
	public static function lock( $name, $wait = 10, $ttl = 60 ) {
		global $wpdb;
		$table    = IEB_Install::table( 'locks' );
		$deadline = microtime( true ) + $wait;
		$suppress = $wpdb->suppress_errors( true );
		do {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lock_name = %s AND expires_at < %d", $name, time() ) ); // phpcs:ignore
			$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (lock_name, expires_at) VALUES (%s, %d)", $name, time() + $ttl ) ); // phpcs:ignore
			if ( $ok ) {
				$wpdb->suppress_errors( $suppress );
				return true;
			}
			usleep( 150000 );
		} while ( microtime( true ) < $deadline );
		$wpdb->suppress_errors( $suppress );
		return false;
	}

	/**
	 * Release a mutex.
	 *
	 * @param string $name Lock name.
	 */
	public static function unlock( $name ) {
		global $wpdb;
		$wpdb->delete( IEB_Install::table( 'locks' ), array( 'lock_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

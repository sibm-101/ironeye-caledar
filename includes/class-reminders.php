<?php
/**
 * Reminder emails to visitors before their appointment (e.g. 1 hour and 10 minutes before).
 *
 * Runs every minute on WP-Cron. For exact timing on low-traffic sites, a real
 * server cron should call wp-cron.php (see Ironeye Booking > Settings).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reminders.
 */
class IEB_Reminders {

	const HOOK     = 'ieb_send_reminders';
	const LAST_RUN = 'ieb_reminders_last_run';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Every-minute schedule.
	 *
	 * @param array $s Schedules.
	 * @return array
	 */
	public static function schedules( $s ) {
		$s['ieb_every_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (Ironeye Booking reminders)',
		);
		return $s;
	}

	/**
	 * Make sure the cron event exists.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'ieb_every_minute', self::HOOK );
		}
	}

	/**
	 * Remove the cron event (deactivation).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Human text for a number of minutes ("1 hour", "10 minutes", "1 day 2 hours").
	 *
	 * @param int $minutes Minutes.
	 * @return string
	 */
	public static function human( $minutes ) {
		$minutes = (int) $minutes;
		$parts   = array();
		$days    = intdiv( $minutes, 1440 );
		$hours   = intdiv( $minutes % 1440, 60 );
		$mins    = $minutes % 60;
		if ( $days ) {
			/* translators: %d days */
			$parts[] = sprintf( _n( '%d day', '%d days', $days, 'ironeye-booking' ), $days );
		}
		if ( $hours ) {
			/* translators: %d hours */
			$parts[] = sprintf( _n( '%d hour', '%d hours', $hours, 'ironeye-booking' ), $hours );
		}
		if ( $mins || ! $parts ) {
			/* translators: %d minutes */
			$parts[] = sprintf( _n( '%d minute', '%d minutes', $mins, 'ironeye-booking' ), $mins );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Send any reminders that are due. Safe to call often.
	 *
	 * @param int|null $now Current time (for tests).
	 * @return int Number of reminder emails attempted.
	 */
	public static function run( $now = null ) {
		global $wpdb;
		$now = $now ? (int) $now : time();
		update_option( self::LAST_RUN, time(), false );

		if ( ! IEB_Bookings::lock( 'ieb_reminders', 0, 300 ) ) {
			return 0; // Another run is in progress.
		}

		$table = IEB_Install::table( 'bookings' );
		// Longest reminder allowed is 7 days, so only look that far ahead.
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = 'confirmed' AND start_utc > %s AND start_utc <= %s ORDER BY start_utc ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $now ),
				gmdate( 'Y-m-d H:i:s', $now + 7 * DAY_IN_SECONDS )
			)
		);

		$attempted = 0;
		$cals      = array();
		try {
			foreach ( (array) $rows as $id ) {
				$booking = IEB_Bookings::get( $id );
				if ( ! $booking ) {
					continue;
				}
				$cid = (int) $booking['calendar_id'];
				if ( ! array_key_exists( $cid, $cals ) ) {
					$cals[ $cid ] = IEB_Calendars::get( $cid );
				}
				$cal = $cals[ $cid ];
				if ( ! $cal || empty( $cal['reminders_enabled'] ) ) {
					continue;
				}
				$attempted += self::process( $cal, $booking, $now );
			}
		} finally {
			IEB_Bookings::unlock( 'ieb_reminders' );
		}
		return $attempted;
	}

	/**
	 * Handle one booking.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @param int   $now     Now.
	 * @return int Emails attempted.
	 */
	private static function process( array $cal, array $booking, $now ) {
		$offsets = IEB_Calendars::reminder_offsets( $cal );
		$sent    = $booking['reminders_sent'];
		$created = strtotime( $booking['created_at'] . ' UTC' );
		$changed = false;
		$due     = array();

		foreach ( $offsets as $m ) {
			if ( isset( $sent[ $m ] ) ) {
				continue;
			}
			$send_at = $booking['start'] - $m * 60;
			if ( $created > $send_at ) {
				// Booked after this reminder would have gone out (e.g. booked 30 min ahead): skip it.
				$sent[ $m ] = array( 'status' => 'skipped' );
				$changed    = true;
			} elseif ( $now >= $send_at ) {
				$due[] = $m;
			}
		}

		$attempted = 0;
		if ( $due ) {
			// If several are due at once (e.g. cron was delayed), only send the closest one.
			sort( $due );
			$send = array_shift( $due );
			foreach ( $due as $m ) {
				$sent[ $m ] = array( 'status' => 'skipped' );
			}
			// Use the real time left, so a late reminder never says "1 hour" when it's 40 minutes.
			$left   = max( 1, (int) round( ( $booking['start'] - $now ) / 60 ) );
			$result = IEB_Emails::send_reminder( $cal, $booking, $left >= $send - max( 1, min( 5, intdiv( $send, 5 ) ) ) ? $send : $left );
			$sent[ $send ] = true === $result
				? array( 'status' => 'sent', 'time' => $now )
				: array( 'status' => 'failed', 'time' => $now, 'error' => (string) $result );
			$changed = true;
			$attempted++;
		}

		if ( $changed ) {
			IEB_Bookings::update( $booking['id'], array( 'reminders_sent' => wp_json_encode( $sent ) ) );
		}
		return $attempted;
	}

	/**
	 * Short summary for the dashboard, e.g. "60 min: sent · 10 min: pending".
	 *
	 * @param array $booking Booking.
	 * @param array $cal     Calendar (or null).
	 * @return array List of [label, status, detail].
	 */
	public static function summary( array $booking, $cal ) {
		$out     = array();
		$sent    = $booking['reminders_sent'];
		$offsets = $cal && ! empty( $cal['reminders_enabled'] ) ? IEB_Calendars::reminder_offsets( $cal ) : array();
		$offsets = array_unique( array_merge( $offsets, array_map( 'intval', array_keys( $sent ) ) ) );
		rsort( $offsets );
		foreach ( $offsets as $m ) {
			$entry  = $sent[ $m ] ?? null;
			$status = $entry ? $entry['status'] : ( 'confirmed' === $booking['status'] && $booking['start'] > time() ? 'pending' : 'not sent' );
			$detail = '';
			if ( $entry && ! empty( $entry['time'] ) ) {
				$detail = wp_date( get_option( 'time_format' ), $entry['time'] );
			}
			if ( $entry && ! empty( $entry['error'] ) ) {
				$detail .= ' – ' . $entry['error'];
			}
			$out[] = array( self::human( $m ) . ' before', $status, $detail );
		}
		return $out;
	}
}

<?php
/**
 * Slot generation. All maths is done in the calendar's own time zone with real
 * DateTime objects (so daylight saving changes are handled) and returned as UTC.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Availability engine.
 */
class IEB_Availability {

	/**
	 * Pure slot computation (no I/O) — easy to test.
	 *
	 * @param array $cal  Calendar settings.
	 * @param int   $now  Current unix time.
	 * @param int   $from Window start (unix).
	 * @param int   $to   Window end (unix).
	 * @param array $busy List of [start, end] unix pairs.
	 * @return int[] Slot start times (unix, ascending).
	 */
	public static function compute( array $cal, $now, $from, $to, array $busy ) {
		$tz       = new DateTimeZone( $cal['timezone'] );
		$duration = (int) $cal['duration'] * 60;
		$step     = max( 5, (int) $cal['slot_interval'] ) * 60;
		$before   = (int) $cal['buffer_before'] * 60;
		$after    = (int) $cal['buffer_after'] * 60;
		$earliest = $now + (int) $cal['min_notice_hours'] * HOUR_IN_SECONDS;
		$latest   = $now + (int) $cal['max_advance_days'] * DAY_IN_SECONDS;
		$from     = max( $from, $earliest );
		$to       = min( $to, $latest );
		if ( $to < $from ) {
			return array();
		}
		$blackout = IEB_Calendars::blackout_set( $cal['blackout_dates'] );

		$day = ( new DateTimeImmutable( '@' . ( $from - DAY_IN_SECONDS ) ) )->setTimezone( $tz )->setTime( 0, 0 );
		$end = ( new DateTimeImmutable( '@' . $to ) )->setTimezone( $tz )->setTime( 0, 0 );

		$slots = array();
		for ( $guard = 0; $day <= $end && $guard < 800; $day = $day->modify( '+1 day' )->setTime( 0, 0 ), $guard++ ) {
			$date = $day->format( 'Y-m-d' );
			if ( isset( $blackout[ $date ] ) ) {
				continue;
			}
			$key = strtolower( $day->format( 'D' ) );
			foreach ( $cal['hours'][ $key ] ?? array() as $interval ) {
				list( $sh, $sm ) = array_map( 'intval', explode( ':', $interval['start'] ) );
				list( $eh, $em ) = array_map( 'intval', explode( ':', $interval['end'] ) );
				$start_min       = $sh * 60 + $sm;
				$end_min         = $eh * 60 + $em;
				$interval_end    = self::wall( $day, $end_min );

				for ( $m = $start_min; $m + (int) $cal['duration'] <= $end_min; $m += $step / 60 ) {
					$slot = self::wall( $day, $m );
					if ( null === $slot ) {
						continue; // Wall time does not exist (spring-forward gap).
					}
					$t = $slot->getTimestamp();
					if ( $t < $from || $t > $to || ( $interval_end && $t + $duration > $interval_end->getTimestamp() ) ) {
						continue;
					}
					if ( self::overlaps( $t - $before, $t + $duration + $after, $busy ) ) {
						continue;
					}
					$slots[ $t ] = $t;
				}
			}
		}
		ksort( $slots );
		return array_values( $slots );
	}

	/**
	 * Wall-clock time on a day, or null if it does not exist (DST gap).
	 *
	 * @param DateTimeImmutable $day     Midnight of the day in the calendar tz.
	 * @param int               $minutes Minutes after midnight (1440 = next midnight).
	 * @return DateTimeImmutable|null
	 */
	private static function wall( DateTimeImmutable $day, $minutes ) {
		if ( $minutes >= 1440 ) {
			return $day->modify( '+1 day' )->setTime( 0, 0 );
		}
		$h  = intdiv( $minutes, 60 );
		$mm = $minutes % 60;
		$dt = $day->setTime( $h, $mm );
		if ( (int) $dt->format( 'G' ) !== $h || (int) $dt->format( 'i' ) !== $mm ) {
			return null;
		}
		return $dt;
	}

	/**
	 * Does [s, e) overlap any busy interval.
	 *
	 * @param int   $s    Start.
	 * @param int   $e    End.
	 * @param array $busy Busy list.
	 * @return bool
	 */
	public static function overlaps( $s, $e, array $busy ) {
		foreach ( $busy as $b ) {
			if ( $s < $b[1] && $e > $b[0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Busy intervals from Google + existing WordPress bookings.
	 *
	 * @param array $cal   Calendar.
	 * @param int   $from  Window start.
	 * @param int   $to    Window end.
	 * @param bool  $fresh Bypass the short Google cache (used when booking).
	 * @return array|WP_Error
	 */
	public static function busy( array $cal, $from, $to, $fresh = false ) {
		$busy = IEB_Bookings::busy_intervals( $cal, $from, $to );

		if ( '' !== $cal['google_calendar_id'] ) {
			$cache_key = 'ieb_fb_' . md5( $cal['google_calendar_id'] . '|' . $from . '|' . $to );
			$google    = $fresh ? false : get_transient( $cache_key );
			if ( ! is_array( $google ) ) {
				$google = IEB_Google::busy( $cal['google_calendar_id'], $from, $to );
				if ( is_wp_error( $google ) ) {
					return $google;
				}
				set_transient( $cache_key, $google, MINUTE_IN_SECONDS );
			}
			$busy = array_merge( $busy, $google );
		}
		return $busy;
	}

	/**
	 * Available slots for a window.
	 *
	 * @param array $cal   Calendar.
	 * @param int   $from  Window start.
	 * @param int   $to    Window end.
	 * @param bool  $fresh Fresh Google data.
	 * @return int[]|WP_Error
	 */
	public static function slots( array $cal, $from, $to, $fresh = false ) {
		$pad  = ( (int) $cal['duration'] + (int) $cal['buffer_before'] + (int) $cal['buffer_after'] ) * 60 + DAY_IN_SECONDS;
		$busy = self::busy( $cal, $from - $pad, $to + $pad, $fresh );
		if ( is_wp_error( $busy ) ) {
			return $busy;
		}
		return self::compute( $cal, time(), $from, $to, $busy );
	}

	/**
	 * Is a specific start time bookable right now (fresh check).
	 *
	 * @param array $cal   Calendar.
	 * @param int   $start Start time.
	 * @return bool|WP_Error
	 */
	public static function is_available( array $cal, $start ) {
		$slots = self::slots( $cal, $start, $start, true );
		if ( is_wp_error( $slots ) ) {
			return $slots;
		}
		return in_array( (int) $start, $slots, true );
	}
}

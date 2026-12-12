<?php
/**
 * .ics calendar files (Apple Calendar, Outlook, etc.).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * ICS builder + download endpoint.
 */
class IEB_ICS {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_download' ) );
	}

	/**
	 * Download URL (unguessable token).
	 *
	 * @param array $booking Booking.
	 * @return string
	 */
	public static function url( array $booking ) {
		return add_query_arg( 'ieb_ics', $booking['token'], home_url( '/' ) );
	}

	/**
	 * Serve the file.
	 */
	public static function maybe_download() {
		if ( empty( $_GET['ieb_ics'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['ieb_ics'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			wp_die( esc_html__( 'Invalid link.', 'ironeye-booking' ), '', array( 'response' => 404 ) );
		}
		$booking = IEB_Bookings::get_by_token( $token );
		if ( ! $booking || 'confirmed' !== $booking['status'] ) {
			wp_die( esc_html__( 'Booking not found.', 'ironeye-booking' ), '', array( 'response' => 404 ) );
		}
		$cal = IEB_Calendars::get( $booking['calendar_id'] );
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $booking['appointment_name'] ) . '.ics"' );
		header( 'X-Robots-Tag: noindex' );
		echo self::build( $booking, $cal ? $cal : array() ); // phpcs:ignore WordPress.Security.EscapeOutput -- calendar file, escaped per RFC 5545.
		exit;
	}

	/**
	 * Build ICS content.
	 *
	 * @param array $booking Booking.
	 * @param array $cal     Calendar.
	 * @return string
	 */
	public static function build( array $booking, array $cal ) {
		$location_text = IEB_Calendars::location_text( $booking );
		$location      = in_array( $booking['location_type'], array( 'zoom', 'meet', 'in_person' ), true ) && $booking['location_details'] ? $booking['location_details'] : $location_text;
		$host          = wp_parse_url( home_url(), PHP_URL_HOST );
		$lines         = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Ironeye//Ironeye Booking//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . $booking['token'] . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', $booking['start'] ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', $booking['end'] ),
			'SUMMARY:' . self::esc( $booking['appointment_name'] ),
			'DESCRIPTION:' . self::esc( $location_text ),
			'LOCATION:' . self::esc( $location ),
		);
		if ( in_array( $booking['location_type'], array( 'zoom', 'meet' ), true ) && wp_http_validate_url( $booking['location_details'] ) ) {
			$lines[] = 'URL:' . $booking['location_details'];
		}
		$lines[] = 'STATUS:CONFIRMED';
		$lines[] = 'BEGIN:VALARM';
		$lines[] = 'TRIGGER:-PT15M';
		$lines[] = 'ACTION:DISPLAY';
		$lines[] = 'DESCRIPTION:' . self::esc( $booking['appointment_name'] );
		$lines[] = 'END:VALARM';
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( __CLASS__, 'fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * Escape text per RFC 5545.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function esc( $s ) {
		return str_replace( array( '\\', ';', ',', "\r\n", "\n", "\r" ), array( '\\\\', '\;', '\,', '\n', '\n', '' ), (string) $s );
	}

	/**
	 * Fold lines at 75 octets (UTF-8 safe).
	 *
	 * @param string $line Line.
	 * @return string
	 */
	private static function fold( $line ) {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out = '';
		$cur = '';
		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			$limit = '' === $out ? 75 : 74;
			if ( strlen( $cur . $ch ) > $limit ) {
				$out .= ( '' === $out ? '' : "\r\n " ) . $cur;
				$cur  = '';
			}
			$cur .= $ch;
		}
		return $out . ( '' === $out ? '' : "\r\n " ) . $cur;
	}
}

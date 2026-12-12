<?php
/**
 * Notification emails (via wp_mail, so any SMTP plugin works).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Emails.
 */
class IEB_Emails {

	/**
	 * Last wp_mail_failed error.
	 *
	 * @var string
	 */
	private static $last_error = '';

	/**
	 * Send visitor + admin emails and record the outcome on the booking.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 */
	public static function send_for_booking( array $cal, array $booking ) {
		$errors = array();
		$update = array();

		$res                            = self::send_visitor( $cal, $booking );
		$update['visitor_email_status'] = true === $res ? 'sent' : 'failed';
		if ( true !== $res ) {
			$errors[] = 'Visitor email: ' . $res;
		}

		if ( '' !== trim( $cal['notify_email'] ) ) {
			$res                          = self::send_admin( $cal, $booking );
			$update['admin_email_status'] = true === $res ? 'sent' : 'failed';
			if ( true !== $res ) {
				$errors[] = 'Notification email: ' . $res;
			}
		} else {
			$update['admin_email_status'] = 'skipped';
		}

		$update['email_error'] = implode( "\n", $errors );
		IEB_Bookings::update( $booking['id'], $update );
	}

	/**
	 * Placeholder values.
	 *
	 * @param array  $cal       Calendar.
	 * @param array  $booking   Booking.
	 * @param string $tz        Time zone for {date}/{time}/{timezone}.
	 * @param bool   $html      HTML context.
	 * @return array
	 */
	public static function tokens( array $cal, array $booking, $tz, $html ) {
		$fmt_date = get_option( 'date_format', 'F j, Y' );
		$fmt_time = get_option( 'time_format', 'g:i a' );
		$main     = new DateTimeZone( $tz );
		$vis      = new DateTimeZone( $booking['visitor_tz'] ? $booking['visitor_tz'] : $cal['timezone'] );
		$answers  = IEB_Booking_Service::answers_text( $booking['answers'] );
		return array(
			'{visitor_name}'     => $booking['name'],
			'{visitor_email}'    => $booking['email'],
			'{visitor_phone}'    => $booking['phone'],
			'{appointment_name}' => $booking['appointment_name'],
			'{calendar_name}'    => $cal['name'],
			'{duration}'         => (string) round( ( $booking['end'] - $booking['start'] ) / 60 ),
			'{date}'             => wp_date( $fmt_date, $booking['start'], $main ),
			'{time}'             => wp_date( $fmt_time, $booking['start'], $main ),
			'{timezone}'         => $main->getName(),
			'{visitor_date}'     => wp_date( $fmt_date, $booking['start'], $vis ),
			'{visitor_time}'     => wp_date( $fmt_time, $booking['start'], $vis ),
			'{visitor_timezone}' => $vis->getName(),
			'{location}'         => $html ? IEB_Calendars::location_html( $booking ) : IEB_Calendars::location_text( $booking ),
			'{answers}'          => $html ? nl2br( esc_html( $answers ) ) : $answers,
		);
	}

	/**
	 * Fill a template. Body text is escaped then converted to simple HTML.
	 *
	 * @param string $template Template.
	 * @param array  $plain    Plain tokens.
	 * @param array  $html     HTML tokens.
	 * @return string HTML.
	 */
	public static function render_html( $template, array $plain, array $html ) {
		$escaped = esc_html( $template );
		$out     = array();
		foreach ( $plain as $k => $v ) {
			$out[ $k ] = in_array( $k, array( '{location}', '{answers}' ), true ) ? $html[ $k ] : esc_html( $v );
		}
		$body = nl2br( strtr( $escaped, $out ) );
		return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1d2327;max-width:600px">' . $body . '</div>';
	}

	/**
	 * Reminder to the visitor.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @param int   $minutes Minutes until the appointment (for {time_until}).
	 * @return true|string
	 */
	public static function send_reminder( array $cal, array $booking, $minutes ) {
		$tz                    = $booking['visitor_tz'] ? $booking['visitor_tz'] : $cal['timezone'];
		$plain                 = self::tokens( $cal, $booking, $tz, false );
		$html                  = self::tokens( $cal, $booking, $tz, true );
		$plain['{time_until}'] = IEB_Reminders::human( $minutes );
		$html['{time_until}']  = $plain['{time_until}'];
		$subject               = strtr( $cal['reminder_email_subject'], $plain );
		$body                  = self::render_html( $cal['reminder_email_body'], $plain, $html );
		$headers               = array( 'Content-Type: text/html; charset=UTF-8' );
		$first                 = trim( explode( ',', $cal['notify_email'] )[0] );
		if ( is_email( $first ) ) {
			$headers[] = 'Reply-To: ' . $first;
		}
		return self::mail( $booking['email'], $subject, $body, $headers );
	}

	/**
	 * Visitor confirmation.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @return true|string
	 */
	public static function send_visitor( array $cal, array $booking ) {
		$tz      = $booking['visitor_tz'] ? $booking['visitor_tz'] : $cal['timezone'];
		$plain   = self::tokens( $cal, $booking, $tz, false );
		$html    = self::tokens( $cal, $booking, $tz, true );
		$subject = strtr( $cal['visitor_email_subject'], $plain );
		$body    = self::render_html( $cal['visitor_email_body'], $plain, $html );

		// Attach an .ics file (named nicely so mail apps show "invite.ics").
		$ics_dir  = trailingslashit( get_temp_dir() ) . 'ieb-' . $booking['token'];
		$ics_file = $ics_dir . '/invite.ics';
		$attach   = array();
		if ( wp_mkdir_p( $ics_dir ) && false !== file_put_contents( $ics_file, IEB_ICS::build( $booking, $cal ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$attach[] = $ics_file;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$first   = trim( explode( ',', $cal['notify_email'] )[0] );
		if ( is_email( $first ) ) {
			$headers[] = 'Reply-To: ' . $first;
		}
		$result = self::mail( $booking['email'], $subject, $body, $headers, $attach );
		if ( file_exists( $ics_file ) ) {
			wp_delete_file( $ics_file );
		}
		if ( is_dir( $ics_dir ) ) {
			@rmdir( $ics_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		return $result;
	}

	/**
	 * Notification to the site owner.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @return true|string
	 */
	public static function send_admin( array $cal, array $booking ) {
		$plain   = self::tokens( $cal, $booking, $cal['timezone'], false );
		$html    = self::tokens( $cal, $booking, $cal['timezone'], true );
		$subject = strtr( $cal['admin_email_subject'], $plain );
		$body    = self::render_html( $cal['admin_email_body'], $plain, $html );
		$to      = array_filter( array_map( 'trim', explode( ',', $cal['notify_email'] ) ), 'is_email' );
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'Reply-To: ' . $booking['name'] . ' <' . $booking['email'] . '>',
		);
		return self::mail( $to, $subject, $body, $headers );
	}

	/**
	 * wp_mail wrapper that captures the failure reason.
	 *
	 * @param string|array $to      Recipients.
	 * @param string       $subject Subject.
	 * @param string       $body    Body.
	 * @param array        $headers Headers.
	 * @param array        $attach  Attachments.
	 * @return true|string
	 */
	private static function mail( $to, $subject, $body, $headers, $attach = array() ) {
		self::$last_error = '';
		$catch            = function ( $wp_error ) {
			self::$last_error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : 'Unknown mail error';
		};
		add_action( 'wp_mail_failed', $catch );
		try {
			$ok = wp_mail( $to, $subject, $body, $headers, $attach );
		} catch ( Throwable $e ) {
			$ok               = false;
			self::$last_error = $e->getMessage();
		}
		remove_action( 'wp_mail_failed', $catch );
		if ( $ok ) {
			return true;
		}
		return self::$last_error ? self::$last_error : 'wp_mail() returned false (check your SMTP / mail settings).';
	}
}

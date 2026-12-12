<?php
/**
 * The booking transaction: validate, lock, re-check availability, create the
 * Google event, confirm, then send emails (email failures never undo a booking).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Booking service.
 */
class IEB_Booking_Service {

	/**
	 * Validate visitor input.
	 *
	 * @param array $cal   Calendar.
	 * @param array $input Raw input.
	 * @return array|WP_Error Clean data or WP_Error with field errors in data['fields'].
	 */
	public static function validate( array $cal, array $input ) {
		$errors = array();
		$clean  = array();

		$clean['name'] = sanitize_text_field( $input['name'] ?? '' );
		if ( '' === $clean['name'] ) {
			$errors['name'] = __( 'Please enter your name.', 'ironeye-booking' );
		} elseif ( mb_strlen( $clean['name'] ) > 190 ) {
			$errors['name'] = __( 'Name is too long.', 'ironeye-booking' );
		}

		$clean['email'] = sanitize_email( $input['email'] ?? '' );
		if ( ! is_email( $clean['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'ironeye-booking' );
		}

		$clean['phone'] = sanitize_text_field( $input['phone'] ?? '' );
		$digits         = preg_replace( '/\D/', '', $clean['phone'] );
		if ( '' === $clean['phone'] ) {
			$errors['phone'] = __( 'Please enter your phone number.', 'ironeye-booking' );
		} elseif ( ! preg_match( '/^[0-9 +().\-]{6,30}$/', $clean['phone'] ) || strlen( $digits ) < 6 ) {
			$errors['phone'] = __( 'Please enter a valid phone number.', 'ironeye-booking' );
		}

		$raw_answers      = is_array( $input['answers'] ?? null ) ? $input['answers'] : array();
		$clean['answers'] = array();
		foreach ( $cal['questions'] as $q ) {
			$raw = $raw_answers[ $q['id'] ] ?? '';
			if ( 'checkbox' === $q['type'] ) {
				$vals  = array_values( array_intersect( $q['options'], array_map( 'sanitize_text_field', (array) $raw ) ) );
				$value = $vals;
				$empty = ! $vals;
			} else {
				$value = 'textarea' === $q['type'] ? sanitize_textarea_field( is_string( $raw ) ? $raw : '' ) : sanitize_text_field( is_string( $raw ) ? $raw : '' );
				if ( in_array( $q['type'], array( 'select', 'radio' ), true ) && '' !== $value && ! in_array( $value, $q['options'], true ) ) {
					$errors[ 'q_' . $q['id'] ] = __( 'Please choose one of the options.', 'ironeye-booking' );
					continue;
				}
				if ( mb_strlen( $value ) > 5000 ) {
					$errors[ 'q_' . $q['id'] ] = __( 'This answer is too long.', 'ironeye-booking' );
					continue;
				}
				$empty = '' === trim( $value );
			}
			if ( $q['required'] && $empty ) {
				$errors[ 'q_' . $q['id'] ] = __( 'This question is required.', 'ironeye-booking' );
				continue;
			}
			$clean['answers'][] = array(
				'id'    => $q['id'],
				'label' => $q['label'],
				'value' => $value,
			);
		}

		$tz                 = sanitize_text_field( $input['timezone'] ?? '' );
		$clean['timezone']  = in_array( $tz, timezone_identifiers_list(), true ) ? $tz : $cal['timezone'];
		$clean['start']     = self::parse_time( $input['start'] ?? '' );
		if ( ! $clean['start'] ) {
			$errors['start'] = __( 'Please choose a time.', 'ironeye-booking' );
		}

		if ( $errors ) {
			return new WP_Error( 'ieb_validation', __( 'Please correct the highlighted fields.', 'ironeye-booking' ), array( 'status' => 422, 'fields' => $errors ) );
		}
		return $clean;
	}

	/**
	 * Parse an ISO-8601 or unix timestamp.
	 *
	 * @param mixed $v Value.
	 * @return int
	 */
	private static function parse_time( $v ) {
		if ( is_numeric( $v ) ) {
			return (int) $v;
		}
		$v = sanitize_text_field( (string) $v );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $v ) ) {
			return 0;
		}
		$t = strtotime( $v );
		return $t ? (int) $t : 0;
	}

	/**
	 * Create a booking.
	 *
	 * @param array $cal   Calendar.
	 * @param array $input Raw input.
	 * @return array|WP_Error Booking row.
	 */
	public static function book( array $cal, array $input ) {
		$data = self::validate( $cal, $input );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$lock = 'ieb_' . ( '' !== $cal['google_calendar_id'] ? 'g' . md5( $cal['google_calendar_id'] ) : 'c' . (int) $cal['id'] );
		if ( ! IEB_Bookings::lock( $lock ) ) {
			return new WP_Error( 'ieb_busy', __( 'We are processing another booking. Please try again in a moment.', 'ironeye-booking' ), array( 'status' => 503 ) );
		}

		// Re-check with fresh data while holding the lock, so two visitors can't take the same time.
		$available = IEB_Availability::is_available( $cal, $data['start'] );
		if ( is_wp_error( $available ) ) {
			IEB_Bookings::unlock( $lock );
			return new WP_Error( 'ieb_calendar_unavailable', __( 'We could not check the calendar right now, so your booking was not made. Please try again shortly.', 'ironeye-booking' ), array( 'status' => 503 ) );
		}
		if ( ! $available ) {
			IEB_Bookings::unlock( $lock );
			return new WP_Error( 'ieb_slot_unavailable', __( 'Sorry, that time has just been taken. Please choose another time.', 'ironeye-booking' ), array( 'status' => 409 ) );
		}

		$token = bin2hex( random_bytes( 16 ) );
		$end   = $data['start'] + (int) $cal['duration'] * 60;
		$id    = IEB_Bookings::insert(
			array(
				'token'              => $token,
				'calendar_id'        => (int) $cal['id'],
				'status'             => 'pending',
				'start_utc'          => gmdate( 'Y-m-d H:i:s', $data['start'] ),
				'end_utc'            => gmdate( 'Y-m-d H:i:s', $end ),
				'visitor_tz'         => $data['timezone'],
				'name'               => $data['name'],
				'email'              => $data['email'],
				'phone'              => $data['phone'],
				'answers'            => wp_json_encode( $data['answers'] ),
				'appointment_name'   => $cal['appointment_name'],
				'location_type'      => $cal['location_type'],
				'location_details'   => $cal['location_details'],
				'google_calendar_id' => $cal['google_calendar_id'],
			)
		);
		// The pending row now blocks this time for everyone else, so the lock can be released.
		IEB_Bookings::unlock( $lock );

		if ( ! $id ) {
			return new WP_Error( 'ieb_db', __( 'Your booking could not be saved. Please try again.', 'ironeye-booking' ), array( 'status' => 500 ) );
		}

		$booking = IEB_Bookings::get( $id );

		if ( '' !== $cal['google_calendar_id'] ) {
			$event = IEB_Google::create_event( $cal['google_calendar_id'], self::event_resource( $cal, $booking ) );
			if ( is_wp_error( $event ) ) {
				IEB_Bookings::update(
					$id,
					array(
						'status' => 'failed',
						'error'  => 'Google Calendar: ' . $event->get_error_message(),
					)
				);
				return new WP_Error( 'ieb_calendar_unavailable', __( 'We could not confirm your booking because the calendar is unavailable. Nothing was booked. Please try again shortly.', 'ironeye-booking' ), array( 'status' => 503 ) );
			}
			$update = array(
				'google_event_id'   => sanitize_text_field( $event['id'] ?? '' ),
				'google_event_link' => esc_url_raw( $event['htmlLink'] ?? '' ),
			);
			if ( IEB_Calendars::meet_auto( $cal ) ) {
				$update = array_merge( $update, self::meet_result( $cal, $event ) );
			}
			IEB_Bookings::update( $id, $update );
		} elseif ( 'meet' === $cal['location_type'] && ! empty( $cal['meet_auto'] ) ) {
			IEB_Bookings::update( $id, array( 'error' => 'Google Meet link not generated: no Google Calendar is selected for this calendar, so the fallback link was used.' ) );
		}

		IEB_Bookings::update( $id, array( 'status' => 'confirmed' ) );
		$booking = IEB_Bookings::get( $id );

		// Emails: failures are recorded on the booking but never undo the confirmed booking.
		try {
			IEB_Emails::send_for_booking( $cal, $booking );
		} catch ( Throwable $e ) {
			IEB_Bookings::update( $id, array( 'email_error' => 'Exception: ' . $e->getMessage() ) );
		}

		do_action( 'ieb_booking_confirmed', $booking, $cal );
		return IEB_Bookings::get( $id );
	}

	/**
	 * The generated Google Meet link (waits briefly if Google is still creating it).
	 * Falls back to the calendar's fixed Meet link if one is set.
	 *
	 * @param array $cal   Calendar.
	 * @param array $event Created event.
	 * @return array Booking columns to update.
	 */
	private static function meet_result( array $cal, array $event ) {
		$link = IEB_Google::meet_link( $event );
		for ( $i = 0; '' === $link && $i < 3 && ! empty( $event['id'] ); $i++ ) {
			$status = $event['conferenceData']['createRequest']['status']['statusCode'] ?? '';
			if ( 'failure' === $status ) {
				break;
			}
			sleep( 1 );
			$fresh = IEB_Google::get_event( $cal['google_calendar_id'], $event['id'] );
			if ( is_wp_error( $fresh ) ) {
				break;
			}
			$event = $fresh;
			$link  = IEB_Google::meet_link( $event );
		}
		if ( '' !== $link ) {
			return array(
				'location_type'    => 'meet',
				'location_details' => esc_url_raw( $link ),
			);
		}
		$fallback = trim( (string) $cal['location_details'] );
		return array(
			'location_type'    => $fallback ? 'meet' : 'other',
			'location_details' => $fallback ? $fallback : __( 'Google Meet – join using the link in your Google Calendar invitation.', 'ironeye-booking' ),
			'error'            => 'Google Meet link could not be generated' . ( $fallback ? '; the fallback Meet link was used.' : '; the visitor was told to use the link in the calendar invitation.' ),
		);
	}

	/**
	 * Plain-text answers.
	 *
	 * @param array $answers Answers.
	 * @return string
	 */
	public static function answers_text( array $answers ) {
		$lines = array();
		foreach ( $answers as $a ) {
			$v       = is_array( $a['value'] ) ? implode( ', ', $a['value'] ) : (string) $a['value'];
			$lines[] = $a['label'] . ":\n" . ( '' === $v ? '-' : $v );
		}
		return implode( "\n\n", $lines );
	}

	/**
	 * Google event description.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @return string
	 */
	public static function description( array $cal, array $booking ) {
		$parts   = array();
		$parts[] = 'Booked via Ironeye Booking (' . $cal['name'] . ')';
		$parts[] = "Name: {$booking['name']}\nEmail: {$booking['email']}\nPhone: {$booking['phone']}\nVisitor time zone: {$booking['visitor_tz']}";
		$parts[] = 'Location: ' . ( IEB_Calendars::meet_auto( $cal ) ? 'Google Meet (use the Join button on this event)' : IEB_Calendars::location_text( $booking ) );
		if ( $booking['answers'] ) {
			$parts[] = self::answers_text( $booking['answers'] );
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * Google Calendar event resource.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @return array
	 */
	public static function event_resource( array $cal, array $booking ) {
		$meet_auto = IEB_Calendars::meet_auto( $cal );
		$location  = in_array( $booking['location_type'], array( 'zoom', 'meet', 'in_person' ), true ) && $booking['location_details']
			? $booking['location_details']
			: IEB_Calendars::location_text( $booking );
		if ( $meet_auto ) {
			$location = ''; // Google shows the generated Meet link on the event itself.
		}
		$event    = array(
			// Deterministic ID (base32hex-safe) so a retried request can never create a duplicate event.
			'id'          => 'ieb' . $booking['token'],
			'summary'     => $booking['appointment_name'] . ' - ' . $booking['name'],
			'description' => self::description( $cal, $booking ),
			'location'    => $location,
			'start'       => array(
				'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $booking['start'] ),
				'timeZone' => $cal['timezone'],
			),
			'end'         => array(
				'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $booking['end'] ),
				'timeZone' => $cal['timezone'],
			),
			'attendees'   => array(
				array(
					'email'       => $booking['email'],
					'displayName' => $booking['name'],
				),
			),
			'reminders'   => array( 'useDefault' => true ),
		);
		if ( $meet_auto ) {
			$event['conferenceData'] = array(
				'createRequest' => array(
					'requestId'             => $booking['token'],
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			);
		}
		return apply_filters( 'ieb_google_event', $event, $booking, $cal );
	}

	/**
	 * "Add to Google Calendar" URL for the visitor.
	 *
	 * @param array $booking Booking.
	 * @return string
	 */
	public static function google_add_url( array $booking ) {
		return add_query_arg(
			array(
				'action'   => 'TEMPLATE',
				'text'     => rawurlencode( $booking['appointment_name'] ),
				'dates'    => gmdate( 'Ymd\THis\Z', $booking['start'] ) . '/' . gmdate( 'Ymd\THis\Z', $booking['end'] ),
				'details'  => rawurlencode( IEB_Calendars::location_text( $booking ) ),
				'location' => rawurlencode( in_array( $booking['location_type'], array( 'zoom', 'meet', 'in_person' ), true ) ? $booking['location_details'] : IEB_Calendars::location_text( $booking ) ),
			),
			'https://calendar.google.com/calendar/render'
		);
	}

	/**
	 * Public (visitor-safe) booking data for the confirmation screen.
	 *
	 * @param array $cal     Calendar.
	 * @param array $booking Booking.
	 * @return array
	 */
	public static function public_data( array $cal, array $booking ) {
		return array(
			'appointment_name' => $booking['appointment_name'],
			'start'            => gmdate( 'c', $booking['start'] ),
			'end'              => gmdate( 'c', $booking['end'] ),
			'timezone'         => $booking['visitor_tz'],
			'location_html'    => IEB_Calendars::location_html( $booking ),
			'thanks_headline'  => $cal['thanks_headline'],
			'thanks_message'   => wpautop( $cal['thanks_message'] ),
			'google_url'       => self::google_add_url( $booking ),
			'ics_url'          => IEB_ICS::url( $booking ),
		);
	}
}

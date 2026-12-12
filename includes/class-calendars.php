<?php
/**
 * Booking calendars (stored as a private custom post type with one settings meta).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calendar storage and settings.
 */
class IEB_Calendars {

	const POST_TYPE = 'ieb_calendar';
	const META      = '_ieb_settings';

	const DAYS = array(
		'mon' => 'Monday',
		'tue' => 'Tuesday',
		'wed' => 'Wednesday',
		'thu' => 'Thursday',
		'fri' => 'Friday',
		'sat' => 'Saturday',
		'sun' => 'Sunday',
	);

	const QUESTION_TYPES = array(
		'text'     => 'Short text',
		'textarea' => 'Paragraph',
		'select'   => 'Dropdown',
		'radio'    => 'Multiple choice',
		'checkbox' => 'Checkboxes',
	);

	const LOCATION_TYPES = array(
		'zoom'      => 'Zoom',
		'meet'      => 'Google Meet',
		'phone'     => 'Phone call',
		'in_person' => 'In person',
		'other'     => 'Other',
	);

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the post type (UI is provided by IEB_Admin).
	 */
	public static function register() {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'           => __( 'Booking calendars', 'ironeye-booking' ),
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => IEB_Install::CAP ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Default settings for a new calendar.
	 *
	 * @return array
	 */
	public static function defaults() {
		$hours = array();
		foreach ( array_keys( self::DAYS ) as $day ) {
			$hours[ $day ] = in_array( $day, array( 'sat', 'sun' ), true ) ? array() : array(
				array(
					'start' => '09:00',
					'end'   => '17:00',
				),
			);
		}
		return array(
			'appointment_name'      => 'Discovery call',
			'duration'              => 30,
			'google_calendar_id'    => '',
			'timezone'              => wp_timezone_string(),
			'hours'                 => $hours,
			'slot_interval'         => 30,
			'buffer_before'         => 0,
			'buffer_after'          => 0,
			'min_notice_hours'      => 4,
			'max_advance_days'      => 60,
			'blackout_dates'        => '',
			'location_type'         => 'zoom',
			'location_details'      => '',
			'meet_auto'             => true,
			'notify_email'          => get_option( 'admin_email' ),
			'questions'             => array(),
			'visitor_email_subject' => 'Confirmed: {appointment_name} on {date}',
			'visitor_email_body'    => "Hi {visitor_name},\n\nYour {appointment_name} is confirmed.\n\nWhen: {date} at {time} ({timezone})\nWhere: {location}\n\nA calendar invitation has also been sent to you. We look forward to speaking with you.\n\nIroneye",
			'reminders_enabled'     => true,
			'reminder_minutes'      => '60, 10',
			'reminder_email_subject' => 'Reminder: your {appointment_name} starts in {time_until}',
			'reminder_email_body'   => "Hi {visitor_name},\n\nThis is a reminder that your {appointment_name} starts in {time_until}.\n\nWhen: {date} at {time} ({timezone})\nWhere: {location}\n\nSee you soon,\nIroneye",
			'admin_email_subject'   => 'New booking: {visitor_name} - {appointment_name} on {date}',
			'admin_email_body'      => "You have a new booking.\n\nName: {visitor_name}\nEmail: {visitor_email}\nPhone: {visitor_phone}\n\nAppointment: {appointment_name}\nWhen: {date} at {time} ({timezone})\nVisitor time: {visitor_date} at {visitor_time} ({visitor_timezone})\nWhere: {location}\n\n{answers}",
			'thanks_headline'       => 'You are booked in!',
			'thanks_message'        => 'Thank you for booking. A confirmation email and calendar invitation are on their way to your inbox.',
			'logo_id'               => 0,
			'video_url'             => '',
			'headline'              => '',
			'intro_text'            => '',
			'button_color'          => '#1f6feb',
		);
	}

	/**
	 * All calendars.
	 *
	 * @return WP_Post[]
	 */
	public static function all() {
		return get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
	}

	/**
	 * Get a calendar with merged settings.
	 *
	 * @param int $id Calendar ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		$saved = get_post_meta( $post->ID, self::META, true );
		$cal   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );

		$cal['id']   = $post->ID;
		$cal['name'] = $post->post_title;
		if ( ! in_array( $cal['timezone'], timezone_identifiers_list(), true ) && ! preg_match( '/^[+-]\d{2}:\d{2}$/', $cal['timezone'] ) ) {
			$cal['timezone'] = 'UTC';
		}
		return $cal;
	}

	/**
	 * Save a calendar.
	 *
	 * @param int    $id       Calendar ID (0 to create).
	 * @param string $name     Name.
	 * @param array  $settings Already-sanitized settings.
	 * @return int|WP_Error
	 */
	public static function save( $id, $name, array $settings ) {
		$postarr = array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $name,
		);
		if ( $id ) {
			$postarr['ID'] = (int) $id;
			$result        = wp_update_post( $postarr, true );
		} else {
			$result = wp_insert_post( $postarr, true );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_post_meta( $result, self::META, $settings );
		return (int) $result;
	}

	/**
	 * Sanitize raw settings (from the admin form).
	 *
	 * @param array $raw Raw input (unslashed).
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$d   = self::defaults();
		$out = array();

		$out['appointment_name']   = sanitize_text_field( $raw['appointment_name'] ?? $d['appointment_name'] );
		$out['duration']           = self::int_range( $raw['duration'] ?? 30, 5, 600 );
		$out['google_calendar_id'] = sanitize_text_field( $raw['google_calendar_id'] ?? '' );
		$tz                        = sanitize_text_field( $raw['timezone'] ?? '' );
		$out['timezone']           = in_array( $tz, timezone_identifiers_list(), true ) ? $tz : wp_timezone_string();
		$out['slot_interval']      = self::int_range( $raw['slot_interval'] ?? 30, 5, 600 );
		$out['buffer_before']      = self::int_range( $raw['buffer_before'] ?? 0, 0, 600 );
		$out['buffer_after']       = self::int_range( $raw['buffer_after'] ?? 0, 0, 600 );
		$out['min_notice_hours']   = self::int_range( $raw['min_notice_hours'] ?? 0, 0, 8760 );
		$out['max_advance_days']   = self::int_range( $raw['max_advance_days'] ?? 60, 1, 730 );

		// Weekly hours.
		$out['hours'] = array();
		foreach ( array_keys( self::DAYS ) as $day ) {
			$out['hours'][ $day ] = array();
			if ( empty( $raw['hours'][ $day ]['enabled'] ) || empty( $raw['hours'][ $day ]['intervals'] ) || ! is_array( $raw['hours'][ $day ]['intervals'] ) ) {
				continue;
			}
			foreach ( $raw['hours'][ $day ]['intervals'] as $interval ) {
				$start = self::time( $interval['start'] ?? '' );
				$end   = self::time( $interval['end'] ?? '' );
				if ( $start && $end && $end > $start ) {
					$out['hours'][ $day ][] = array(
						'start' => $start,
						'end'   => $end,
					);
				}
			}
			usort(
				$out['hours'][ $day ],
				function ( $a, $b ) {
					return strcmp( $a['start'], $b['start'] );
				}
			);
		}

		// Blackout dates: keep only valid lines.
		$lines = preg_split( '/\r\n|\r|\n/', (string) ( $raw['blackout_dates'] ?? '' ) );
		$keep  = array();
		foreach ( $lines as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-|–)\s*(\d{4}-\d{2}-\d{2}))?$/', $line ) ) {
				$keep[] = $line;
			}
		}
		$out['blackout_dates'] = implode( "\n", $keep );

		$type                    = sanitize_key( $raw['location_type'] ?? 'other' );
		$out['location_type']    = isset( self::LOCATION_TYPES[ $type ] ) ? $type : 'other';
		$out['location_details'] = sanitize_textarea_field( $raw['location_details'] ?? '' );
		$out['meet_auto']        = isset( $raw['meet_auto'] ) ? ! empty( $raw['meet_auto'] ) : ! isset( $raw['location_type'] );
		if ( in_array( $out['location_type'], array( 'zoom', 'meet' ), true ) ) {
			$out['location_details'] = esc_url_raw( trim( $out['location_details'] ) );
		}

		$emails = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) ( $raw['notify_email'] ?? '' ) ) ) ) );
		$out['notify_email'] = isset( $raw['notify_email'] ) ? implode( ', ', $emails ) : $d['notify_email'];

		$out['questions'] = self::sanitize_questions( $raw['questions'] ?? array() );

		// Missing keys fall back to the defaults; fields submitted empty stay empty
		// (except email subjects/bodies and the thank-you headline, which must not be blank).
		$out['reminders_enabled'] = isset( $raw['reminders_enabled'] ) ? ! empty( $raw['reminders_enabled'] ) : $d['reminders_enabled'];
		$out['reminder_minutes']  = isset( $raw['reminder_minutes'] ) ? implode( ', ', self::parse_offsets( $raw['reminder_minutes'] ) ) : $d['reminder_minutes'];

		foreach ( array( 'visitor_email_subject', 'admin_email_subject', 'reminder_email_subject', 'thanks_headline', 'headline' ) as $key ) {
			$out[ $key ] = sanitize_text_field( $raw[ $key ] ?? $d[ $key ] );
		}
		foreach ( array( 'visitor_email_body', 'admin_email_body', 'reminder_email_body' ) as $key ) {
			$out[ $key ] = sanitize_textarea_field( $raw[ $key ] ?? $d[ $key ] );
		}
		foreach ( array( 'thanks_message', 'intro_text' ) as $key ) {
			$out[ $key ] = wp_kses_post( $raw[ $key ] ?? $d[ $key ] );
		}
		foreach ( array( 'visitor_email_subject', 'admin_email_subject', 'visitor_email_body', 'admin_email_body', 'reminder_email_subject', 'reminder_email_body', 'thanks_headline' ) as $key ) {
			if ( '' === trim( $out[ $key ] ) ) {
				$out[ $key ] = $d[ $key ];
			}
		}

		$out['logo_id']      = absint( $raw['logo_id'] ?? 0 );
		$out['video_url']    = esc_url_raw( trim( (string) ( $raw['video_url'] ?? '' ) ) );
		$color               = sanitize_hex_color( $raw['button_color'] ?? '' );
		$out['button_color'] = $color ? $color : $d['button_color'];

		return $out;
	}

	/**
	 * Sanitize the questions list (array or JSON string).
	 *
	 * @param mixed $questions Questions.
	 * @return array
	 */
	public static function sanitize_questions( $questions ) {
		if ( is_string( $questions ) ) {
			$questions = json_decode( $questions, true );
		}
		if ( ! is_array( $questions ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $questions as $q ) {
			if ( ! is_array( $q ) ) {
				continue;
			}
			$label = sanitize_text_field( $q['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$type = sanitize_key( $q['type'] ?? 'text' );
			$type = isset( self::QUESTION_TYPES[ $type ] ) ? $type : 'text';
			$id   = sanitize_key( $q['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = 'q' . substr( md5( $label . wp_rand() ), 0, 8 );
			}
			$seen[ $id ] = true;
			$options     = array();
			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$raw_opts = is_array( $q['options'] ?? null ) ? $q['options'] : preg_split( '/\r\n|\r|\n/', (string) ( $q['options'] ?? '' ) );
				foreach ( $raw_opts as $opt ) {
					$opt = sanitize_text_field( $opt );
					if ( '' !== $opt ) {
						$options[] = $opt;
					}
				}
				$options = array_values( array_unique( $options ) );
				if ( ! $options ) {
					$type = 'text';
				}
			}
			$out[] = array(
				'id'       => $id,
				'label'    => $label,
				'type'     => $type,
				'required' => ! empty( $q['required'] ),
				'options'  => $options,
			);
		}
		return $out;
	}

	/**
	 * Clamp an integer.
	 *
	 * @param mixed $v   Value.
	 * @param int   $min Min.
	 * @param int   $max Max.
	 * @return int
	 */
	private static function int_range( $v, $min, $max ) {
		return max( $min, min( $max, (int) $v ) );
	}

	/**
	 * Validate HH:MM.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function time( $v ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $v ) ) {
			return $v;
		}
		return '24:00' === $v ? '24:00' : '';
	}

	/**
	 * Parse "60, 10" (minutes) into a sorted list (largest first), 1 minute – 7 days, max 5.
	 *
	 * @param mixed $value Text or array.
	 * @return int[]
	 */
	public static function parse_offsets( $value ) {
		$parts = is_array( $value ) ? $value : preg_split( '/[^0-9]+/', (string) $value );
		$out   = array();
		foreach ( $parts as $p ) {
			$m = (int) $p;
			if ( $m >= 1 && $m <= 10080 ) {
				$out[ $m ] = $m;
			}
		}
		rsort( $out );
		return array_slice( array_values( $out ), 0, 5 );
	}

	/**
	 * Reminder offsets for a calendar (minutes before, largest first).
	 *
	 * @param array $cal Calendar.
	 * @return int[]
	 */
	public static function reminder_offsets( array $cal ) {
		return empty( $cal['reminders_enabled'] ) ? array() : self::parse_offsets( $cal['reminder_minutes'] ?? '' );
	}

	/**
	 * Does this calendar create a new Google Meet link for every booking?
	 *
	 * @param array $cal Calendar.
	 * @return bool
	 */
	public static function meet_auto( array $cal ) {
		return 'meet' === ( $cal['location_type'] ?? '' ) && ! empty( $cal['meet_auto'] ) && '' !== ( $cal['google_calendar_id'] ?? '' );
	}

	/**
	 * Location shown on the booking page before a time is booked.
	 *
	 * @param array $cal Calendar.
	 * @return string HTML.
	 */
	public static function public_location_html( array $cal ) {
		if ( self::meet_auto( $cal ) ) {
			return esc_html__( 'Google Meet (your personal link is sent when you book)', 'ironeye-booking' );
		}
		return self::location_html( $cal );
	}

	/**
	 * Location label + details, as plain text.
	 *
	 * @param array $cal Calendar or booking-like array with location_type/location_details.
	 * @return string
	 */
	public static function location_text( $cal ) {
		$type    = $cal['location_type'] ?? 'other';
		$details = trim( (string) ( $cal['location_details'] ?? '' ) );
		$label   = self::LOCATION_TYPES[ $type ] ?? '';
		if ( 'other' === $type ) {
			return $details;
		}
		if ( 'phone' === $type && '' === $details ) {
			$details = "We'll call you at the number provided.";
		}
		return '' === $details ? $label : $label . ': ' . $details;
	}

	/**
	 * Location as HTML (links made clickable).
	 *
	 * @param array $cal Calendar/booking.
	 * @return string
	 */
	public static function location_html( $cal ) {
		$type    = $cal['location_type'] ?? 'other';
		$details = trim( (string) ( $cal['location_details'] ?? '' ) );
		if ( in_array( $type, array( 'zoom', 'meet' ), true ) && $details ) {
			$label = self::LOCATION_TYPES[ $type ];
			return esc_html( $label ) . ': <a href="' . esc_url( $details ) . '" target="_blank" rel="noopener">' . esc_html( $details ) . '</a>';
		}
		if ( 'in_person' === $type && $details ) {
			$map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $details );
			return esc_html__( 'In person', 'ironeye-booking' ) . ': <a href="' . esc_url( $map ) . '" target="_blank" rel="noopener">' . nl2br( esc_html( $details ) ) . '</a>';
		}
		return make_clickable( nl2br( esc_html( self::location_text( $cal ) ) ) );
	}

	/**
	 * Parse blackout lines into a set of Y-m-d strings.
	 *
	 * @param string $text Blackout text.
	 * @return array<string,bool>
	 */
	public static function blackout_set( $text ) {
		$set = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-|–)\s*(\d{4}-\d{2}-\d{2}))?$/', trim( $line ), $m ) ) {
				continue;
			}
			$from = DateTimeImmutable::createFromFormat( '!Y-m-d', $m[1], new DateTimeZone( 'UTC' ) );
			$to   = ! empty( $m[2] ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $m[2], new DateTimeZone( 'UTC' ) ) : $from;
			if ( ! $from || ! $to ) {
				continue;
			}
			if ( $to < $from ) {
				list( $from, $to ) = array( $to, $from );
			}
			for ( $d = $from, $i = 0; $d <= $to && $i < 800; $d = $d->modify( '+1 day' ), $i++ ) {
				$set[ $d->format( 'Y-m-d' ) ] = true;
			}
		}
		return $set;
	}
}

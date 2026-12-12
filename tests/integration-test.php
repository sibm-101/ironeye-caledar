<?php
/**
 * Integration tests. Run against a disposable WordPress install with the plugin active:
 *
 *   php tests/integration-test.php /path/to/wordpress
 *
 * Google and GitHub HTTP calls are mocked with the pre_http_request filter.
 *
 * @package IroneyeBooking
 */

// phpcs:ignoreFile

$wp_path = $argv[1] ?? '';
if ( ! $wp_path || ! file_exists( $wp_path . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php tests/integration-test.php /path/to/wordpress\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . wp_rand_fallback();
function wp_rand_fallback() {
	return random_int( 2, 250 );
}
require $wp_path . '/wp-load.php';
wp_set_current_user( 1 );

$pass = 0;
$fail = 0;
function check( $cond, $label ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "  ✔ $label\n";
	} else {
		$fail++;
		echo "  ✘ $label\n";
	}
}
function section( $s ) {
	echo "\n$s\n";
}

global $wpdb;
$wpdb->query( 'DELETE FROM ' . IEB_Install::table( 'bookings' ) );
$wpdb->query( 'DELETE FROM ' . IEB_Install::table( 'locks' ) );
foreach ( IEB_Calendars::all() as $p ) {
	wp_delete_post( $p->ID, true );
}

/* ---------------- Mocks ---------------- */
$mock = array(
	'busy'          => array(),     // list of [start, end] for freeBusy.
	'freebusy_fail' => false,
	'insert_fail'   => false,
	'insert_409'    => false,
	'events'        => array(),
	'mail'          => array(),
	'mail_fail'     => false,
	'meet'          => 'success', // success | pending | failure
	'last_url'      => '',
);
// Pretend Google is connected.
IEB_Crypto::update_option( IEB_Google::OPT_TOKENS, array( 'access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => time() + 3600 ) );
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$mock ) {
		$json = function ( $code, $body ) {
			return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
		};
		if ( false !== strpos( $url, 'googleapis.com/calendar/v3/freeBusy' ) ) {
			if ( $mock['freebusy_fail'] ) {
				return $json( 500, array( 'error' => array( 'message' => 'Backend Error' ) ) );
			}
			$req  = json_decode( $args['body'], true );
			$id   = $req['items'][0]['id'];
			$busy = array();
			foreach ( $mock['busy'] as $b ) {
				$busy[] = array( 'start' => gmdate( 'c', $b[0] ), 'end' => gmdate( 'c', $b[1] ) );
			}
			return $json( 200, array( 'calendars' => array( $id => array( 'busy' => $busy ) ) ) );
		}
		if ( false !== strpos( $url, '/events?sendUpdates=all' ) ) {
			if ( $mock['insert_fail'] ) {
				return $json( 403, array( 'error' => array( 'message' => 'Insufficient Permission' ) ) );
			}
			$ev               = json_decode( $args['body'], true );
			$mock['events'][] = $ev;
			$mock['last_url'] = $url;
			if ( isset( $ev['conferenceData']['createRequest'] ) ) {
				if ( 'success' === $mock['meet'] ) {
					$ev['hangoutLink'] = 'https://meet.google.com/new-' . substr( $ev['id'], 3, 4 );
				} else {
					$ev['conferenceData']['createRequest']['status'] = array( 'statusCode' => $mock['meet'] );
				}
			}
			if ( $mock['insert_409'] ) {
				return $json( 409, array( 'error' => array( 'message' => 'The requested identifier already exists.' ) ) );
			}
			return $json( 200, array_merge( $ev, array( 'htmlLink' => 'https://calendar.google.com/event?eid=x' ) ) );
		}
		if ( false !== strpos( $url, 'googleapis.com/calendar/v3/calendars/' ) && 'GET' === $args['method'] ) {
			$got = array( 'id' => basename( wp_parse_url( $url, PHP_URL_PATH ) ), 'htmlLink' => 'https://calendar.google.com/event?eid=existing' );
			if ( 'pending' === $mock['meet'] ) {
				$got['conferenceData'] = array( 'entryPoints' => array( array( 'entryPointType' => 'video', 'uri' => 'https://meet.google.com/late-link' ) ) );
			}
			return $json( 200, $got );
		}
		if ( false !== strpos( $url, 'api.github.com/repos/' ) && false !== strpos( $url, '/releases/latest' ) ) {
			return $json( 200, array( 'tag_name' => 'v9.9.9', 'html_url' => 'https://github.com/x/y/releases/v9.9.9', 'body' => 'Notes', 'published_at' => '2026-12-12T00:00:00Z', 'assets' => array( array( 'name' => 'ironeye-booking.zip', 'url' => 'https://api.github.com/repos/sibm-101/ironeye-caledar/releases/assets/1' ) ) ) );
		}
		return $pre;
	},
	10,
	3
);
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) use ( &$mock ) {
		if ( $mock['mail_fail'] ) {
			return null; // Let wp_mail run; phpmailer_init below makes it fail.
		}
		$mock['mail'][] = $atts;
		return true;
	},
	10,
	2
);
add_action(
	'phpmailer_init',
	function () use ( &$mock ) {
		if ( $mock['mail_fail'] ) {
			throw new PHPMailer\PHPMailer\Exception( 'SMTP connect() failed.' );
		}
	}
);

function rest( $method, $path, $body = null, $query = array() ) {
	$req = new WP_REST_Request( $method, '/ieb/v1' . $path );
	if ( $query ) {
		$req->set_query_params( $query );
	}
	if ( null !== $body ) {
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
}

function weekdays_hours( $start, $end, $days = array( 'mon', 'tue', 'wed', 'thu', 'fri' ) ) {
	$h = array();
	foreach ( array_keys( IEB_Calendars::DAYS ) as $d ) {
		$h[ $d ] = in_array( $d, $days, true ) ? array( 'enabled' => 1, 'intervals' => array( array( 'start' => $start, 'end' => $end ) ) ) : array();
	}
	return $h;
}

/* ---------------- 1. Multiple calendars ---------------- */
section( '1. Multiple calendars with different settings' );
$a_id = IEB_Calendars::save(
	0,
	'Sales (London)',
	IEB_Calendars::sanitize(
		array(
			'appointment_name' => 'Sales call',
			'duration'         => 30,
			'timezone'         => 'Europe/London',
			'hours'            => weekdays_hours( '09:00', '12:00' ),
			'slot_interval'    => 30,
			'min_notice_hours' => 0,
			'max_advance_days' => 400,
			'location_type'    => 'zoom',
			'location_details' => 'https://zoom.us/j/123456',
			'notify_email'     => 'owner@example.com',
			'button_color'     => '#ff6600',
			'questions'        => wp_json_encode(
				array(
					array( 'label' => 'Company', 'type' => 'text', 'required' => true ),
					array( 'label' => 'Budget', 'type' => 'select', 'required' => true, 'options' => "Under 5k\n5k-20k\n20k+" ),
					array( 'label' => 'Interests', 'type' => 'checkbox', 'required' => false, 'options' => "Audit\nTraining" ),
					array( 'label' => 'Notes', 'type' => 'textarea', 'required' => false ),
					array( 'label' => 'Source', 'type' => 'radio', 'required' => false, 'options' => array( 'Google', 'Referral' ) ),
				)
			),
			'visitor_email_subject' => 'Confirmed: {appointment_name}',
			'visitor_email_body'    => "Hi {visitor_name}\n{date} {time} {timezone}\n{location}",
			'admin_email_subject'   => 'New: {visitor_name}',
			'admin_email_body'      => "{visitor_name} {visitor_phone} {visitor_email}\n{date} {time} {timezone}\n{location}\n{answers}",
			'thanks_headline'       => 'Thanks A',
			'thanks_message'        => 'See you soon <script>alert(1)</script>',
			'video_url'             => 'https://example.com/video.mp4',
			'headline'              => 'Book a call',
		)
	)
);
$b_id = IEB_Calendars::save(
	0,
	'Support (New York)',
	IEB_Calendars::sanitize(
		array(
			'appointment_name'   => 'Support session',
			'duration'           => 60,
			'timezone'           => 'America/New_York',
			'hours'              => weekdays_hours( '13:00', '17:00', array( 'mon', 'wed' ) ),
			'slot_interval'      => 60,
			'buffer_before'      => 15,
			'buffer_after'       => 15,
			'min_notice_hours'   => 0,
			'max_advance_days'   => 400,
			'google_calendar_id' => 'support@group.calendar.google.com',
			'location_type'      => 'in_person',
			'location_details'   => '1 Main St, New York',
			'notify_email'       => 'support@example.com',
		)
	)
);
$A = IEB_Calendars::get( $a_id );
$B = IEB_Calendars::get( $b_id );
check( $A && $B && $A['id'] !== $B['id'], 'two calendars created' );
check( 'Europe/London' === $A['timezone'] && 'America/New_York' === $B['timezone'], 'each has its own time zone' );
check( 5 === count( $A['questions'] ) && 0 === count( $B['questions'] ), 'questions are per calendar' );
check( array( 'Under 5k', '5k-20k', '20k+' ) === $A['questions'][1]['options'], 'dropdown options parsed' );
check( false === strpos( $A['thanks_message'], '<script' ), 'thank-you message is sanitised' );
check( array() === $A['hours']['sat'] && 1 === count( $A['hours']['mon'] ), 'weekly hours saved' );

/* ---------------- 2. Availability & time zones ---------------- */
section( '2. Slots, time zones and daylight saving' );
// Pick a known future Monday in winter and summer.
$mon_winter = strtotime( 'next monday', strtotime( '2027-01-10' ) ); // 2027-01-11
$slots      = IEB_Availability::compute( $A, strtotime( '2027-01-01' ), $mon_winter, $mon_winter + DAY_IN_SECONDS, array() );
check( 6 === count( $slots ) && gmdate( 'H:i', $slots[0] ) === '09:00', 'London winter: 6 slots from 09:00 UTC (GMT)' );
$mon_summer = gmmktime( 0, 0, 0, 7, 12, 2027 ); // Monday 2027-07-12
$slots      = IEB_Availability::compute( $A, strtotime( '2027-01-01' ), $mon_summer, $mon_summer + DAY_IN_SECONDS, array() );
check( gmdate( 'H:i', $slots[0] ) === '08:00', 'London summer: 09:00 BST = 08:00 UTC' );
$slots = IEB_Availability::compute( $B, strtotime( '2027-01-01' ), $mon_winter, $mon_winter + DAY_IN_SECONDS * 2, array() );
check( 4 === count( $slots ) && gmdate( 'H:i', $slots[0] ) === '18:00', 'New York winter: 13:00 EST = 18:00 UTC, 4 hourly slots' );
// DST transition day (US: 2027-03-14 is a Sunday; Monday 15th is EDT).
$slots = IEB_Availability::compute( $B, strtotime( '2027-01-01' ), gmmktime( 0, 0, 0, 3, 15, 2027 ), gmmktime( 23, 0, 0, 3, 15, 2027 ), array() );
check( isset( $slots[0] ) && gmdate( 'H:i', $slots[0] ) === '17:00', 'New York after DST change: 13:00 EDT = 17:00 UTC' );
// Spring-forward gap: London 2027-03-28 01:00-02:00 does not exist.
$gap         = $A;
$gap['hours'] = array_fill_keys( array_keys( IEB_Calendars::DAYS ), array() );
$gap['hours']['sun'] = array( array( 'start' => '00:00', 'end' => '03:00' ) );
$slots = IEB_Availability::compute( $gap, strtotime( '2027-01-01' ), gmmktime( 0, 0, 0, 3, 27, 2027 ), gmmktime( 0, 0, 0, 3, 29, 2027 ), array() );
$labels = array_map( function ( $t ) { return wp_date( 'H:i', $t, new DateTimeZone( 'Europe/London' ) ); }, $slots );
check( ! in_array( '01:00', $labels, true ) && ! in_array( '01:30', $labels, true ) && in_array( '00:00', $labels, true ) && in_array( '02:00', $labels, true ), 'non-existent DST times are skipped (' . implode( ',', $labels ) . ')' );
// Minimum notice + max advance.
$n          = $A;
$n['min_notice_hours'] = 48;
$now        = gmmktime( 9, 0, 0, 1, 11, 2027 ); // Monday 09:00 UTC.
$slots      = IEB_Availability::compute( $n, $now, $now, $now + 7 * DAY_IN_SECONDS, array() );
check( $slots && $slots[0] >= $now + 48 * HOUR_IN_SECONDS, 'minimum notice respected' );
$n['max_advance_days'] = 2;
$n['min_notice_hours'] = 0;
$slots = IEB_Availability::compute( $n, $now, $now, $now + 30 * DAY_IN_SECONDS, array() );
check( $slots && max( $slots ) <= $now + 2 * DAY_IN_SECONDS, 'booking window respected' );
// Blackout.
$bl                   = $A;
$bl['blackout_dates'] = "2027-01-11\n2027-01-13 to 2027-01-14";
$slots                = IEB_Availability::compute( $bl, strtotime( '2027-01-01' ), gmmktime( 0, 0, 0, 1, 11, 2027 ), gmmktime( 0, 0, 0, 1, 16, 2027 ), array() );
$days                 = array_unique( array_map( function ( $t ) { return gmdate( 'Y-m-d', $t ); }, $slots ) );
check( array( '2027-01-12', '2027-01-15' ) === array_values( $days ), 'unavailable dates and ranges removed' );
// Busy + buffers: busy 19:00-19:30 UTC blocks 18:00 (buffer after 15 → ends 19:15 ok?) and 19:00 and 20:00 (buffer before 15 → 19:45 ok).
$busy  = array( array( gmmktime( 19, 0, 0, 1, 11, 2027 ), gmmktime( 19, 30, 0, 1, 11, 2027 ) ) );
$slots = IEB_Availability::compute( $B, strtotime( '2027-01-01' ), $mon_winter, $mon_winter + DAY_IN_SECONDS, $busy );
$hours = array_map( function ( $t ) { return gmdate( 'H:i', $t ); }, $slots );
check( array( '20:00', '21:00' ) === $hours, 'busy time + 15 min buffers exclude overlapping slots (' . implode( ',', $hours ) . ')' );

/* ---------------- 3. REST slots, Google conflicts ---------------- */
section( '3. Slots endpoint and Google Calendar conflicts' );
$from = time();
$to   = $from + 30 * DAY_IN_SECONDS;
list( $st, $data ) = rest( 'GET', "/calendars/$b_id/slots", null, array( 'from' => $from, 'to' => $to ) );
check( 200 === $st && count( $data['slots'] ) > 0, 'slots returned for Google-connected calendar' );
$first = $data['slots'][0];
check( ! isset( $data['token'] ) && false === strpos( wp_json_encode( $data ), 'tok' ), 'no tokens in the public response' );
$mock['busy'] = array( array( $first - 600, $first + 600 ) );
delete_transient( 'ieb_fb_' . md5( $B['google_calendar_id'] . '|' . ( $from - ( 90 * 60 + DAY_IN_SECONDS ) ) . '|' . ( $to + 90 * 60 + DAY_IN_SECONDS ) ) );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
list( $st, $data ) = rest( 'GET', "/calendars/$b_id/slots", null, array( 'from' => $from, 'to' => $to ) );
check( ! in_array( $first, $data['slots'], true ), 'existing Google event hides the conflicting slot' );
$mock['busy'] = array();
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
$mock['freebusy_fail'] = true;
list( $st, $data ) = rest( 'GET', "/calendars/$b_id/slots", null, array( 'from' => $from, 'to' => $to ) );
check( 503 === $st && 'ieb_calendar_unavailable' === $data['code'], 'Google API error → 503 with a clear message, no times shown' );
$mock['freebusy_fail'] = false;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
list( $st ) = rest( 'GET', "/calendars/999999/slots", null, array( 'from' => $from, 'to' => $to ) );
check( 404 === $st, 'unknown calendar → 404' );
list( $st ) = rest( 'GET', "/calendars/$a_id/slots", null, array( 'from' => $from, 'to' => $from + 90 * DAY_IN_SECONDS ) );
check( 400 === $st, 'oversized range rejected' );

/* ---------------- 4. Validation ---------------- */
section( '4. Booking form validation and spam protection' );
list( $st, $data ) = rest( 'GET', "/calendars/$a_id/slots", null, array( 'from' => $from, 'to' => $to ) );
$a_slot = $data['slots'][0];
$base   = array( 'start' => $a_slot, 'timezone' => 'America/Los_Angeles', 'elapsed' => 5000, 'website' => '' );
list( $st, $data ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'name' => '', 'email' => 'bad', 'phone' => 'x', 'answers' => array() ) ) );
check( 422 === $st && isset( $data['data']['fields']['name'], $data['data']['fields']['email'], $data['data']['fields']['phone'] ), 'missing name / invalid email / invalid phone rejected' );
$q = $A['questions'];
check( isset( $data['data']['fields'][ 'q_' . $q[0]['id'] ], $data['data']['fields'][ 'q_' . $q[1]['id'] ] ) && ! isset( $data['data']['fields'][ 'q_' . $q[2]['id'] ] ), 'required custom questions enforced, optional ones not' );
list( $st, $data ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'name' => 'X', 'email' => 'x@example.com', 'phone' => '0123456789', 'answers' => array( $q[0]['id'] => 'Acme', $q[1]['id'] => 'Not an option' ) ) ) );
check( 422 === $st && isset( $data['data']['fields'][ 'q_' . $q[1]['id'] ] ), 'dropdown answer must be one of the options' );
list( $st ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'website' => 'http://spam', 'name' => 'Bot' ) ) );
check( 400 === $st, 'honeypot blocks bots' );
list( $st ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'elapsed' => 100, 'name' => 'Bot' ) ) );
check( 400 === $st, 'too-fast submissions blocked' );

/* ---------------- 5. Successful booking (WordPress-only calendar) ---------------- */
section( '5. Successful booking, emails, thank-you data, .ics' );
$answers = array( $q[0]['id'] => 'Acme Ltd', $q[1]['id'] => '5k-20k', $q[2]['id'] => array( 'Audit', 'Training', 'Hacked' ), $q[3]['id'] => "Line 1\nLine 2", $q[4]['id'] => 'Referral' );
$mock['mail'] = array();
list( $st, $data ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'name' => 'Jane Visitor', 'email' => 'jane@example.com', 'phone' => '+44 20 7946 0958', 'answers' => $answers ) ) );
check( 200 === $st && 'confirmed' === $data['status'], 'booking confirmed' );
$pub = $data['booking'];
check( 'Thanks A' === $pub['thanks_headline'] && 'Sales call' === $pub['appointment_name'] && 'America/Los_Angeles' === $pub['timezone'], 'thank-you data: headline, appointment, visitor time zone' );
check( false !== strpos( $pub['location_html'], 'href="https://zoom.us/j/123456"' ), 'Zoom link clickable on thank-you screen' );
check( false !== strpos( $pub['google_url'], 'calendar.google.com/calendar/render?action=TEMPLATE' ) && false !== strpos( $pub['google_url'], 'dates=' . gmdate( 'Ymd\THis\Z', $a_slot ) ), 'Add-to-Google-Calendar link has correct UTC times' );
$row = $wpdb->get_row( 'SELECT * FROM ' . IEB_Install::table( 'bookings' ) . " WHERE status='confirmed' ORDER BY id DESC", ARRAY_A );
$bk  = IEB_Bookings::get( $row['id'] );
check( 'Jane Visitor' === $bk['name'] && '+44 20 7946 0958' === $bk['phone'] && 5 === count( $bk['answers'] ), 'booking record stores visitor + answers' );
check( array( 'Audit', 'Training' ) === $bk['answers'][2]['value'], 'checkbox answers limited to defined options' );
check( 2 === count( $mock['mail'] ), 'two emails sent (visitor + owner)' );
$vis = $mock['mail'][0];
$adm = $mock['mail'][1];
check( 'jane@example.com' === $vis['to'] && false !== strpos( $vis['message'], 'America/Los_Angeles' ) && false !== strpos( $vis['message'], 'https://zoom.us/j/123456' ), 'visitor email: visitor time zone + meeting link' );
check( ! empty( $vis['attachments'] ) && preg_match( '/\.ics$/', $vis['attachments'][0] ), 'visitor email has .ics attached' );
check( false !== strpos( $adm['message'], 'Acme Ltd' ) && false !== strpos( $adm['message'], '+44 20 7946 0958' ) && false !== strpos( $adm['message'], 'Europe/London' ) && false !== strpos( $adm['message'], 'Line 1<br />' ), 'owner email: phone, answers, calendar time zone' );
check( 'sent' === $bk['visitor_email_status'] && 'sent' === $bk['admin_email_status'], 'email status recorded as sent' );
$ics = IEB_ICS::build( $bk, $A );
check( false !== strpos( $ics, "DTSTART:" . gmdate( 'Ymd\THis\Z', $a_slot ) . "\r\n" ) && false !== strpos( $ics, 'URL:https://zoom.us/j/123456' ) && false !== strpos( $ics, 'BEGIN:VEVENT' ), '.ics has correct start time and meeting link' );
$lines_ok = true;
foreach ( explode( "\r\n", $ics ) as $l ) {
	$lines_ok = $lines_ok && strlen( $l ) <= 75;
}
check( $lines_ok, '.ics lines folded to 75 octets' );
check( false !== strpos( $pub['ics_url'], 'ieb_ics=' . $bk['token'] ), '.ics download link uses the private booking token' );

/* ---------------- 6. Double booking ---------------- */
section( '6. Same time cannot be booked twice' );
list( $st, $data ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'name' => 'Second', 'email' => 's@example.com', 'phone' => '0123456789', 'answers' => $answers ) ) );
check( 409 === $st && 'ieb_slot_unavailable' === $data['code'], 'second booking for the same time → 409 "choose another time"' );
list( $st, $data ) = rest( 'GET', "/calendars/$a_id/slots", null, array( 'from' => $from, 'to' => $to ) );
check( ! in_array( $a_slot, $data['slots'], true ), 'booked slot no longer offered' );

/* ---------------- 7. Google event creation ---------------- */
section( '7. Google Calendar event creation and API errors' );
list( $st, $data ) = rest( 'GET', "/calendars/$b_id/slots", null, array( 'from' => $from, 'to' => $to ) );
$b_slot           = $data['slots'][0];
$bbase            = array( 'start' => gmdate( 'c', $b_slot ), 'timezone' => 'Europe/Paris', 'elapsed' => 5000, 'name' => 'Max Mustermann', 'email' => 'max@example.com', 'phone' => '+49 30 123456' );
$mock['insert_fail'] = true;
list( $st, $data ) = rest( 'POST', "/calendars/$b_id/bookings", $bbase );
check( 503 === $st && 'ieb_calendar_unavailable' === $data['code'], 'Google insert error → booking NOT confirmed, clear message' );
$failed = $wpdb->get_row( 'SELECT * FROM ' . IEB_Install::table( 'bookings' ) . " WHERE calendar_id = $b_id ORDER BY id DESC", ARRAY_A );
check( 'failed' === $failed['status'] && false !== strpos( $failed['error'], 'Insufficient Permission' ), 'failed attempt recorded with the error' );
$mock['insert_fail'] = false;
$mock['events']      = array();
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
list( $st, $data ) = rest( 'POST', "/calendars/$b_id/bookings", $bbase );
check( 200 === $st, 'retry after Google recovers succeeds (failed attempt does not block the slot)' );
$ev = $mock['events'][0] ?? array();
check( isset( $ev['attendees'][0]['email'] ) && 'max@example.com' === $ev['attendees'][0]['email'], 'visitor added as attendee' );
check( false !== strpos( $ev['description'], '+49 30 123456' ) && false !== strpos( $ev['description'], 'max@example.com' ), 'event description has phone + email' );
check( '1 Main St, New York' === $ev['location'], 'event location = address' );
check( preg_match( '/^ieb[a-f0-9]{32}$/', $ev['id'] ) === 1, 'deterministic event ID (prevents duplicate events)' );
$bk2 = IEB_Bookings::get( $wpdb->get_var( 'SELECT id FROM ' . IEB_Install::table( 'bookings' ) . " WHERE calendar_id = $b_id AND status='confirmed'" ) );
check( $bk2 && $bk2['google_event_id'] === $ev['id'] && $bk2['google_event_link'], 'event ID + link saved on booking' );
// Existing event conflict at submit time (fresh re-check).
list( $st, $data ) = rest( 'GET', "/calendars/$b_id/slots", null, array( 'from' => $from, 'to' => $to ) );
$b_slot2      = $data['slots'][0];
$mock['busy'] = array( array( $b_slot2, $b_slot2 + 3600 ) ); // Someone added a Google event after the page loaded.
list( $st, $data ) = rest( 'POST', "/calendars/$b_id/bookings", array_merge( $bbase, array( 'start' => $b_slot2 ) ) );
check( 409 === $st, 'availability rechecked with Google on submit' );
$mock['busy'] = array();
// Google down during submit.
$mock['freebusy_fail'] = true;
list( $st, $data ) = rest( 'POST', "/calendars/$b_id/bookings", array_merge( $bbase, array( 'start' => $b_slot2 ) ) );
check( 503 === $st, 'Google unreachable on submit → not booked, 503' );
$mock['freebusy_fail'] = false;
// 409 from Google (retry of an existing event) → treated as created, no duplicate.
$mock['insert_409'] = true;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
list( $st, $data ) = rest( 'POST', "/calendars/$b_id/bookings", array_merge( $bbase, array( 'start' => $b_slot2 ) ) );
check( 200 === $st, 'Google 409 "already exists" is treated as success (no duplicate event)' );
$mock['insert_409'] = false;
// Calendars sharing a Google calendar block each other.
$c_id = IEB_Calendars::save( 0, 'Shares B', array_merge( array_intersect_key( $B, IEB_Calendars::defaults() ) ) );
$C    = IEB_Calendars::get( $c_id );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
check( ! IEB_Availability::is_available( $C, $b_slot ), 'another calendar using the same Google calendar cannot take that time' );
wp_delete_post( $c_id, true );

/* ---------------- 8. Email failure ---------------- */
section( '8. Email failure after a successful booking' );
$mock['mail_fail'] = true;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%ieb_fb_%'" ); wp_cache_flush();
list( $st, $data ) = rest( 'GET', "/calendars/$a_id/slots", null, array( 'from' => $from, 'to' => $to ) );
list( $st, $data ) = rest( 'POST', "/calendars/$a_id/bookings", array_merge( $base, array( 'start' => $data['slots'][0], 'name' => 'Mail Fail', 'email' => 'mf@example.com', 'phone' => '0123456789', 'answers' => $answers ) ) );
check( 200 === $st && 'confirmed' === $data['status'], 'visitor still sees a confirmed booking' );
$mf = $wpdb->get_row( 'SELECT * FROM ' . IEB_Install::table( 'bookings' ) . " WHERE name='Mail Fail'", ARRAY_A );
check( 'confirmed' === $mf['status'] && 'failed' === $mf['visitor_email_status'] && 'failed' === $mf['admin_email_status'], 'email failure recorded, booking stays confirmed' );
check( preg_match( '/Visitor email: .+\nNotification email: .+/', $mf['email_error'] ) === 1, 'actual mail error recorded for the dashboard: ' . str_replace( "\n", ' | ', $mf['email_error'] ) );
$mock['mail_fail'] = false;

/* ---------------- 9. Shortcodes ---------------- */
section( '9. Shortcodes' );
wp_set_current_user( 0 );
$html = do_shortcode( '[ironeye_booking id="' . $a_id . '"]' );
check( false !== strpos( $html, 'ieb-video--file' ) && false !== strpos( $html, 'Book a call' ) && false !== strpos( $html, 'data-ieb-config' ), 'full page: headline, video, calendar' );
check( false !== strpos( $html, '--ieb-accent:#ff6600' ), 'calendar button colour applied' );
$cal_only = do_shortcode( '[ironeye_booking_calendar id="' . $a_id . '"]' );
check( false !== strpos( $cal_only, 'data-ieb-config' ) && false === strpos( $cal_only, 'ieb-video' ), 'calendar-only shortcode' );
check( false === strpos( $html . $cal_only, 'ref' . '"' ) && false === stripos( $html, 'client_secret' ), 'no secrets in front-end output' );
check( '' === do_shortcode( '[ironeye_booking id="999999"]' ), 'missing calendar renders nothing for visitors' );
wp_set_current_user( 1 );

/* ---------------- 10. Crypto + updater ---------------- */
section( '10. Secure storage and GitHub updates' );
$raw = get_option( IEB_Google::OPT_TOKENS );
check( 0 === strpos( $raw, 'ieb1:' ) && false === strpos( $raw, 'ref' ), 'tokens encrypted at rest' );
delete_transient( IEB_Updater::CACHE );
$upd = IEB_Updater::check( false, array(), plugin_basename( IEB_FILE ) );
check( is_array( $upd ) && '9.9.9' === $upd['version'] && false !== strpos( $upd['package'], '/releases/assets/' ), 'newer GitHub release offered as a WordPress update' );
$info = IEB_Updater::info( false, 'plugin_information', (object) array( 'slug' => dirname( plugin_basename( IEB_FILE ) ) ) );
check( is_object( $info ) && '9.9.9' === $info->version, '"View details" information available' );

/* ---------------- 12. Unique Google Meet links ---------------- */
section( '12. Unique Google Meet link per booking' );
$m_id = IEB_Calendars::save(
	0,
	'Meet calendar',
	IEB_Calendars::sanitize(
		array(
			'appointment_name'   => 'Meet call',
			'duration'           => 30,
			'timezone'           => 'Asia/Karachi',
			'hours'              => weekdays_hours( '19:00', '23:00', array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ) ),
			'slot_interval'      => 30,
			'min_notice_hours'   => 0,
			'max_advance_days'   => 60,
			'google_calendar_id' => 'meet@group.calendar.google.com',
			'location_type'      => 'meet',
			'meet_auto'          => '1',
			'location_details'   => '',
			'notify_email'       => 'owner@example.com',
		)
	)
);
$M = IEB_Calendars::get( $m_id );
check( IEB_Calendars::meet_auto( $M ), 'Meet auto-generation enabled for the calendar' );
wp_set_current_user( 0 );
check( false !== strpos( do_shortcode( '[ironeye_booking_calendar id="' . $m_id . '"]' ), 'personal link is sent when you book' ), 'booking page explains the link is sent after booking' );
wp_set_current_user( 1 );
wp_cache_flush();
list( $st, $data ) = rest( 'GET', "/calendars/$m_id/slots", null, array( 'from' => $from, 'to' => $to ) );
$mslots = $data['slots'];
$mbase  = array( 'timezone' => 'America/New_York', 'elapsed' => 5000, 'name' => 'Meet Guest', 'email' => 'mg@example.com', 'phone' => '+1 212 555 0100' );
$mock['events'] = array();
$mock['mail']   = array();
$mock['meet']   = 'success';
list( $st, $data ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[0] ) ) );
$ev = end( $mock['events'] );
check( 200 === $st && isset( $ev['conferenceData']['createRequest']['conferenceSolutionKey']['type'] ) && 'hangoutsMeet' === $ev['conferenceData']['createRequest']['conferenceSolutionKey']['type'], 'event requests a new Google Meet conference' );
check( false !== strpos( $mock['last_url'], 'conferenceDataVersion=1' ), 'conferenceDataVersion=1 sent to Google' );
$link = 'https://meet.google.com/new-' . substr( $ev['id'], 3, 4 );
check( false !== strpos( $data['booking']['location_html'], 'href="' . $link . '"' ), 'thank-you screen shows the unique, clickable Meet link' );
check( false !== strpos( $mock['mail'][0]['message'], $link ) && false !== strpos( $mock['mail'][1]['message'], $link ), 'both emails contain the unique Meet link' );
$mrow = IEB_Bookings::get( $wpdb->get_var( 'SELECT id FROM ' . IEB_Install::table( 'bookings' ) . " WHERE calendar_id = $m_id ORDER BY id DESC" ) );
check( $link === $mrow['location_details'] && '' === (string) $mrow['error'], 'booking record stores the unique Meet link' );
check( false !== strpos( IEB_ICS::build( $mrow, $M ), 'URL:' . $link ), '.ics contains the unique Meet link' );
check( false !== strpos( $data['booking']['google_url'], rawurlencode( $link ) ), 'Add-to-Google-Calendar link contains the Meet link' );
// Second booking gets a different link.
list( $st, $data2 ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[1], 'email' => 'mg2@example.com' ) ) );
check( 200 === $st && $data2['booking']['location_html'] !== $data['booking']['location_html'], 'each booking gets its own Meet link' );
// Pending: link appears when the event is re-read.
$mock['meet'] = 'pending';
list( $st, $data ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[2] ) ) );
check( 200 === $st && false !== strpos( $data['booking']['location_html'], 'https://meet.google.com/late-link' ), 'Meet link still delivered when Google creates it a moment later' );
// Failure without fallback.
$mock['meet'] = 'failure';
list( $st, $data ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[3] ) ) );
$frow = IEB_Bookings::get( $wpdb->get_var( 'SELECT id FROM ' . IEB_Install::table( 'bookings' ) . " WHERE calendar_id = $m_id ORDER BY id DESC" ) );
check( 200 === $st && false !== stripos( $data['booking']['location_html'], 'calendar invitation' ) && false !== strpos( $frow['error'], 'could not be generated' ), 'Meet failure: booking still confirmed, visitor pointed to invite, error logged' );
// Failure with a fallback link.
$M2                     = array_intersect_key( $M, IEB_Calendars::defaults() );
$M2['location_details'] = 'https://meet.google.com/fix-ed-link';
IEB_Calendars::save( $m_id, 'Meet calendar', $M2 );
list( $st, $data ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[4] ) ) );
check( 200 === $st && false !== strpos( $data['booking']['location_html'], 'https://meet.google.com/fix-ed-link' ), 'Meet failure with fallback link set: fallback link used' );
$mock['meet'] = 'success';
// Turning the option off uses the fixed link, no conference request.
$M2['meet_auto'] = false;
IEB_Calendars::save( $m_id, 'Meet calendar', $M2 );
$mock['events'] = array();
list( $st, $data ) = rest( 'POST', "/calendars/$m_id/bookings", array_merge( $mbase, array( 'start' => $mslots[5] ) ) );
$ev = end( $mock['events'] );
check( 200 === $st && ! isset( $ev['conferenceData'] ) && 'https://meet.google.com/fix-ed-link' === $ev['location'], 'option off: fixed Meet link used, no new conference' );
check( false === IEB_Calendars::sanitize( array( 'location_type' => 'meet', 'meet_auto' => '0' ) )['meet_auto'], 'unticking the option is saved' );

/* ---------------- 13. Reminder emails ---------------- */
section( '13. Reminder emails (1 hour and 10 minutes before)' );
$r_id = IEB_Calendars::save( 0, 'Reminder calendar', IEB_Calendars::sanitize( array( 'appointment_name' => 'Reminder call', 'location_type' => 'zoom', 'location_details' => 'https://zoom.us/j/999', 'hours' => weekdays_hours( '09:00', '17:00' ) ) ) );
$R    = IEB_Calendars::get( $r_id );
check( ! empty( $R['reminders_enabled'] ) && array( 60, 10 ) === IEB_Calendars::reminder_offsets( $R ), 'reminders on by default: 60 and 10 minutes before' );
check( '1440, 60, 10' === IEB_Calendars::sanitize( array( 'reminder_minutes' => '10, 1440, abc, 0, 60, 99999, 60' ) )['reminder_minutes'], 'reminder times parsed, cleaned and sorted' );
check( (bool) wp_next_scheduled( IEB_Reminders::HOOK ), 'reminder check scheduled with WP-Cron' );
function make_booking( $cal_id, $start, $created, $status = 'confirmed' ) {
	$id = IEB_Bookings::insert( array( 'token' => bin2hex( random_bytes( 16 ) ), 'calendar_id' => $cal_id, 'status' => $status, 'start_utc' => gmdate( 'Y-m-d H:i:s', $start ), 'end_utc' => gmdate( 'Y-m-d H:i:s', $start + 1800 ), 'visitor_tz' => 'America/Chicago', 'name' => 'Rita Reminder', 'email' => 'rita@example.com', 'phone' => '0123456789', 'answers' => '[]', 'appointment_name' => 'Reminder call', 'location_type' => 'zoom', 'location_details' => 'https://zoom.us/j/999' ) );
	IEB_Bookings::update( $id, array( 'created_at' => gmdate( 'Y-m-d H:i:s', $created ) ) );
	return $id;
}
$t0 = time() + 3 * DAY_IN_SECONDS; // A clean future "now" so other tests' bookings don't interfere.
$wpdb->query( 'DELETE FROM ' . IEB_Install::table( 'bookings' ) . " WHERE start_utc > '" . gmdate( 'Y-m-d H:i:s', time() ) . "' AND calendar_id <> $r_id" );
$b1 = make_booking( $r_id, $t0 + 55 * 60, $t0 - 2 * DAY_IN_SECONDS );
$mock['mail'] = array();
IEB_Reminders::run( $t0 - 10 * 60 );
check( 0 === count( $mock['mail'] ), 'nothing sent before the 1-hour mark' );
IEB_Reminders::run( $t0 );
$rb = IEB_Bookings::get( $b1 );
check( 1 === count( $mock['mail'] ) && 'rita@example.com' === $mock['mail'][0]['to'], '1-hour reminder sent to the visitor' );
check( false !== strpos( $mock['mail'][0]['subject'], 'starts in 1 hour' ) && false !== strpos( $mock['mail'][0]['message'], 'https://zoom.us/j/999' ) && false !== strpos( $mock['mail'][0]['message'], 'America/Chicago' ), 'reminder says “1 hour”, has the meeting link and visitor time zone' );
check( 'sent' === $rb['reminders_sent'][60]['status'] && ! isset( $rb['reminders_sent'][10] ), 'status recorded; 10-minute reminder still pending' );
IEB_Reminders::run( $t0 + 60 );
check( 1 === count( $mock['mail'] ), 'no duplicate on the next run' );
IEB_Reminders::run( $t0 + 46 * 60 );
check( 2 === count( $mock['mail'] ) && false !== strpos( $mock['mail'][1]['subject'], 'starts in 10 minutes' ), '10-minute reminder sent' );
IEB_Reminders::run( $t0 + 50 * 60 );
check( 2 === count( $mock['mail'] ), 'nothing more after both reminders' );
// Booked 30 minutes ahead: 1-hour reminder skipped, 10-minute one sent.
$b2 = make_booking( $r_id, $t0 + 30 * 60, $t0 );
$mock['mail'] = array();
IEB_Reminders::run( $t0 + 60 );
$rb = IEB_Bookings::get( $b2 );
check( 0 === count( $mock['mail'] ) && 'skipped' === $rb['reminders_sent'][60]['status'], 'booked 30 min ahead: 1-hour reminder skipped' );
IEB_Reminders::run( $t0 + 20 * 60 );
check( 1 === count( $mock['mail'] ) && false !== strpos( $mock['mail'][0]['subject'], '10 minutes' ), '… and the 10-minute reminder still sent' );
// Cron was late: both due at once → only the closest, with the real time left.
$b3 = make_booking( $r_id, $t0 + 5 * 60, $t0 - DAY_IN_SECONDS );
$mock['mail'] = array();
IEB_Reminders::run( $t0 );
$rb = IEB_Bookings::get( $b3 );
check( 1 === count( $mock['mail'] ) && 'skipped' === $rb['reminders_sent'][60]['status'] && 'sent' === $rb['reminders_sent'][10]['status'], 'late check sends one reminder, not two' );
check( false !== strpos( $mock['mail'][0]['subject'], '5 minutes' ), 'late reminder states the real time left (5 minutes)' );
// Cancelled and disabled calendars.
$b4 = make_booking( $r_id, $t0 + 50 * 60, $t0 - DAY_IN_SECONDS, 'cancelled' );
$mock['mail'] = array();
IEB_Reminders::run( $t0 );
check( 0 === count( $mock['mail'] ), 'no reminders for cancelled bookings' );
$Rs                      = array_intersect_key( $R, IEB_Calendars::defaults() );
$Rs['reminders_enabled'] = false;
IEB_Calendars::save( $r_id, 'Reminder calendar', $Rs );
$b5 = make_booking( $r_id, $t0 + 50 * 60, $t0 - DAY_IN_SECONDS );
IEB_Reminders::run( $t0 );
check( 0 === count( $mock['mail'] ), 'no reminders when switched off for the calendar' );
$Rs['reminders_enabled'] = true;
IEB_Calendars::save( $r_id, 'Reminder calendar', $Rs );
// Email failure is recorded.
$mock['mail_fail'] = true;
IEB_Reminders::run( $t0 );
$mock['mail_fail'] = false;
$rb = IEB_Bookings::get( $b5 );
check( 'failed' === $rb['reminders_sent'][60]['status'] && '' !== $rb['reminders_sent'][60]['error'], 'failed reminder recorded with the error' );
$sum = IEB_Reminders::summary( $rb, IEB_Calendars::get( $r_id ) );
check( 2 === count( $sum ) && '1 hour before' === $sum[0][0] && 'failed' === $sum[0][1] && 'pending' === $sum[1][1], 'dashboard summary: 1 hour failed, 10 minutes scheduled' );

/* ---------------- 11. Security ---------------- */
section( '11. Access control' );
wp_set_current_user( 0 );
check( ! current_user_can( IEB_Install::CAP ), 'logged-out users cannot manage bookings' );
$sub = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => 'x', 'role' => 'editor' ) );
wp_set_current_user( $sub );
check( ! current_user_can( IEB_Install::CAP ), 'editors cannot manage bookings (administrators only)' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $sub );
wp_set_current_user( 1 );
check( current_user_can( IEB_Install::CAP ), 'administrators can' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );

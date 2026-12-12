<?php
/**
 * Public REST endpoints used by the booking widget. No secrets are ever returned.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST API.
 */
class IEB_Rest {

	const NS = 'ieb/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/calendars/(?P<id>\d+)/slots',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'slots' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'from' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'to'   => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/calendars/(?P<id>\d+)/bookings',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'book' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * GET slots.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function slots( WP_REST_Request $req ) {
		$cal = IEB_Calendars::get( (int) $req['id'] );
		if ( ! $cal ) {
			return new WP_Error( 'ieb_not_found', __( 'Calendar not found.', 'ironeye-booking' ), array( 'status' => 404 ) );
		}
		$from = (int) $req['from'];
		$to   = (int) $req['to'];
		if ( $to <= $from || $to - $from > 45 * DAY_IN_SECONDS ) {
			return new WP_Error( 'ieb_range', __( 'Invalid date range.', 'ironeye-booking' ), array( 'status' => 400 ) );
		}
		$slots = IEB_Availability::slots( $cal, $from, $to );
		if ( is_wp_error( $slots ) ) {
			return new WP_Error( 'ieb_calendar_unavailable', __( 'We can’t load available times right now. Please try again in a few minutes.', 'ironeye-booking' ), array( 'status' => 503 ) );
		}
		$response = rest_ensure_response(
			array(
				'slots'    => $slots,
				'duration' => (int) $cal['duration'],
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * POST booking.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function book( WP_REST_Request $req ) {
		$cal = IEB_Calendars::get( (int) $req['id'] );
		if ( ! $cal ) {
			return new WP_Error( 'ieb_not_found', __( 'Calendar not found.', 'ironeye-booking' ), array( 'status' => 404 ) );
		}
		$params = $req->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $req->get_body_params();
		}

		// Spam protection: honeypot, minimum fill time, per-IP rate limit.
		if ( ! empty( $params['website'] ) || (int) ( $params['elapsed'] ?? 0 ) < 2000 ) {
			return new WP_Error( 'ieb_spam', __( 'Your booking could not be submitted. Please try again.', 'ironeye-booking' ), array( 'status' => 400 ) );
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'ieb_rl_' . md5( wp_salt( 'nonce' ) . $ip );
		$count = (int) get_transient( $key );
		$limit = (int) apply_filters( 'ieb_rate_limit_per_hour', 20 );
		if ( $count >= $limit ) {
			return new WP_Error( 'ieb_rate_limited', __( 'Too many booking attempts. Please try again later.', 'ironeye-booking' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$booking = IEB_Booking_Service::book( $cal, $params );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		return rest_ensure_response(
			array(
				'status'  => 'confirmed',
				'booking' => IEB_Booking_Service::public_data( $cal, $booking ),
			)
		);
	}
}

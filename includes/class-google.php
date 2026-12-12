<?php
/**
 * Google Calendar integration (OAuth 2.0 + Calendar API v3) using the WordPress HTTP API.
 * All credentials and tokens stay on the server, encrypted in the options table.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Google client.
 */
class IEB_Google {

	const OPT_CLIENT_ID     = 'ieb_google_client_id';
	const OPT_CLIENT_SECRET = 'ieb_google_client_secret'; // Encrypted.
	const OPT_TOKENS        = 'ieb_google_tokens';        // Encrypted JSON.
	const OPT_ACCOUNT       = 'ieb_google_account';
	const OPT_LAST_ERROR    = 'ieb_google_last_error';

	const SCOPES = 'https://www.googleapis.com/auth/calendar.readonly https://www.googleapis.com/auth/calendar.events openid email';
	const API    = 'https://www.googleapis.com/calendar/v3';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_ieb_google_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_ieb_google_callback', array( __CLASS__, 'handle_callback' ) );
		add_action( 'admin_post_ieb_google_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	/**
	 * OAuth redirect URL that must be registered in Google Cloud.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=ieb_google_callback' );
	}

	/**
	 * Client ID.
	 *
	 * @return string
	 */
	public static function client_id() {
		return (string) get_option( self::OPT_CLIENT_ID, '' );
	}

	/**
	 * Has client credentials.
	 *
	 * @return bool
	 */
	public static function has_credentials() {
		return '' !== self::client_id() && '' !== IEB_Crypto::get_option( self::OPT_CLIENT_SECRET );
	}

	/**
	 * Is an account connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$t = IEB_Crypto::get_option( self::OPT_TOKENS, true );
		return ! empty( $t['refresh_token'] );
	}

	/**
	 * Connected account email.
	 *
	 * @return string
	 */
	public static function account_email() {
		return (string) get_option( self::OPT_ACCOUNT, '' );
	}

	/**
	 * Start OAuth.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( IEB_Install::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ironeye-booking' ), 403 );
		}
		check_admin_referer( 'ieb_google_connect' );
		if ( ! self::has_credentials() ) {
			self::back( 'error', __( 'Save your Google Client ID and Client Secret first.', 'ironeye-booking' ) );
		}
		$state = wp_generate_password( 32, false );
		set_transient( 'ieb_oauth_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'client_id'              => rawurlencode( self::client_id() ),
				'redirect_uri'           => rawurlencode( self::redirect_uri() ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( self::SCOPES ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- external Google URL.
		exit;
	}

	/**
	 * OAuth callback.
	 */
	public static function handle_callback() {
		if ( ! current_user_can( IEB_Install::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ironeye-booking' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth state parameter is verified instead.
		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$expected = get_transient( 'ieb_oauth_state_' . get_current_user_id() );
		delete_transient( 'ieb_oauth_state_' . get_current_user_id() );
		if ( ! $expected || ! hash_equals( $expected, $state ) ) {
			self::back( 'error', __( 'Google connection failed: the request expired or was invalid. Please try again.', 'ironeye-booking' ) );
		}
		if ( ! empty( $_GET['error'] ) ) {
			self::back( 'error', sprintf( /* translators: %s error code */ __( 'Google connection was cancelled or refused (%s).', 'ironeye-booking' ), sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable
		$res = self::token_request(
			array(
				'code'          => $code,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => self::redirect_uri(),
			)
		);
		if ( is_wp_error( $res ) ) {
			self::back( 'error', __( 'Google connection failed: ', 'ironeye-booking' ) . $res->get_error_message() );
		}
		if ( empty( $res['refresh_token'] ) ) {
			self::back( 'error', __( 'Google did not return a refresh token. Remove the app from your Google account permissions and connect again.', 'ironeye-booking' ) );
		}
		self::store_tokens( $res );
		$email = '';
		if ( ! empty( $res['id_token'] ) ) {
			$parts = explode( '.', $res['id_token'] );
			if ( isset( $parts[1] ) ) {
				$payload = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				$email   = isset( $payload['email'] ) ? sanitize_email( $payload['email'] ) : '';
			}
		}
		update_option( self::OPT_ACCOUNT, $email, false );
		delete_option( self::OPT_LAST_ERROR );
		self::back( 'success', __( 'Google Calendar connected. Now choose a Google Calendar on each booking calendar.', 'ironeye-booking' ) );
	}

	/**
	 * Disconnect + revoke.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( IEB_Install::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ironeye-booking' ), 403 );
		}
		check_admin_referer( 'ieb_google_disconnect' );
		$t = IEB_Crypto::get_option( self::OPT_TOKENS, true );
		if ( ! empty( $t['refresh_token'] ) ) {
			wp_remote_post(
				'https://oauth2.googleapis.com/revoke',
				array(
					'timeout' => 10,
					'body'    => array( 'token' => $t['refresh_token'] ),
				)
			);
		}
		self::disconnect_local();
		self::back( 'success', __( 'Google Calendar disconnected.', 'ironeye-booking' ) );
	}

	/**
	 * Remove stored tokens.
	 */
	public static function disconnect_local() {
		delete_option( self::OPT_TOKENS );
		delete_option( self::OPT_ACCOUNT );
		delete_transient( 'ieb_google_calendars' );
	}

	/**
	 * Redirect back to the Google settings screen.
	 *
	 * @param string $type    success|error.
	 * @param string $message Message.
	 */
	private static function back( $type, $message ) {
		set_transient( 'ieb_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=ieb-google' ) );
		exit;
	}

	/**
	 * POST to Google's token endpoint.
	 *
	 * @param array $params Params.
	 * @return array|WP_Error
	 */
	private static function token_request( array $params ) {
		$params['client_id']     = self::client_id();
		$params['client_secret'] = IEB_Crypto::get_option( self::OPT_CLIENT_SECRET );
		$response                = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 15,
				'body'    => $params,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$msg = is_array( $body ) ? trim( ( $body['error'] ?? '' ) . ' ' . ( $body['error_description'] ?? '' ) ) : '';
			return new WP_Error( 'ieb_google_token', $msg ? $msg : 'HTTP ' . $code, array( 'oauth_error' => $body['error'] ?? '' ) );
		}
		return $body;
	}

	/**
	 * Persist tokens (keeps existing refresh token if a refresh response omits it).
	 *
	 * @param array $res Token response.
	 */
	private static function store_tokens( array $res ) {
		$current = IEB_Crypto::get_option( self::OPT_TOKENS, true );
		IEB_Crypto::update_option(
			self::OPT_TOKENS,
			array(
				'access_token'  => $res['access_token'],
				'refresh_token' => ! empty( $res['refresh_token'] ) ? $res['refresh_token'] : ( $current['refresh_token'] ?? '' ),
				'expires_at'    => time() + (int) ( $res['expires_in'] ?? 3600 ) - 60,
			)
		);
	}

	/**
	 * Valid access token (refreshing when needed).
	 *
	 * @return string|WP_Error
	 */
	private static function access_token() {
		$t = IEB_Crypto::get_option( self::OPT_TOKENS, true );
		if ( empty( $t['refresh_token'] ) ) {
			return new WP_Error( 'ieb_google_not_connected', __( 'Google Calendar is not connected.', 'ironeye-booking' ) );
		}
		if ( ! empty( $t['access_token'] ) && ( $t['expires_at'] ?? 0 ) > time() ) {
			return $t['access_token'];
		}
		$res = self::token_request(
			array(
				'refresh_token' => $t['refresh_token'],
				'grant_type'    => 'refresh_token',
			)
		);
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( isset( $data['oauth_error'] ) && 'invalid_grant' === $data['oauth_error'] ) {
				// Access was revoked in Google: drop the dead connection so the dashboard shows it.
				self::disconnect_local();
			}
			self::record_error( $res->get_error_message() );
			return $res;
		}
		self::store_tokens( $res );
		return $res['access_token'];
	}

	/**
	 * Remember the last API error for the dashboard.
	 *
	 * @param string $msg Message.
	 */
	public static function record_error( $msg ) {
		update_option(
			self::OPT_LAST_ERROR,
			array(
				'time'    => time(),
				'message' => $msg,
			),
			false
		);
	}

	/**
	 * Calendar API request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path after /calendar/v3.
	 * @param array|null $body   JSON body.
	 * @return array|WP_Error Decoded body; WP_Error data contains 'status'.
	 */
	public static function api( $method, $path, $body = null ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			self::record_error( $response->get_error_message() );
			return new WP_Error( 'ieb_google_http', $response->get_error_message(), array( 'status' => 0 ) );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			$msg = $decoded['error']['message'] ?? ( 'HTTP ' . $status );
			if ( 409 !== $status ) {
				self::record_error( $msg );
			}
			return new WP_Error( 'ieb_google_api', $msg, array( 'status' => $status ) );
		}
		if ( false !== get_option( self::OPT_LAST_ERROR, false ) ) {
			delete_option( self::OPT_LAST_ERROR ); // Google is working again.
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Calendars the connected account can write to.
	 *
	 * @param bool $fresh Skip cache.
	 * @return array|WP_Error id => summary
	 */
	public static function list_calendars( $fresh = false ) {
		$cached = get_transient( 'ieb_google_calendars' );
		if ( ! $fresh && is_array( $cached ) ) {
			return $cached;
		}
		$res = self::api( 'GET', '/users/me/calendarList?minAccessRole=writer&maxResults=250' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( $res['items'] ?? array() as $item ) {
			$out[ $item['id'] ] = ( $item['summary'] ?? $item['id'] ) . ( ! empty( $item['primary'] ) ? ' (primary)' : '' );
		}
		set_transient( 'ieb_google_calendars', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Busy intervals.
	 *
	 * @param string $calendar_id Google calendar ID.
	 * @param int    $from        Unix start.
	 * @param int    $to          Unix end.
	 * @return array|WP_Error list of [start, end] unix pairs.
	 */
	public static function busy( $calendar_id, $from, $to ) {
		$res = self::api(
			'POST',
			'/freeBusy',
			array(
				'timeMin' => gmdate( 'c', $from ),
				'timeMax' => gmdate( 'c', $to ),
				'items'   => array( array( 'id' => $calendar_id ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$cal = $res['calendars'][ $calendar_id ] ?? null;
		if ( ! $cal ) {
			return new WP_Error( 'ieb_google_api', __( 'Google did not return availability for this calendar.', 'ironeye-booking' ), array( 'status' => 0 ) );
		}
		if ( ! empty( $cal['errors'] ) ) {
			$reason = $cal['errors'][0]['reason'] ?? 'unknown';
			self::record_error( 'Free/busy error for ' . $calendar_id . ': ' . $reason );
			return new WP_Error( 'ieb_google_api', 'Free/busy error: ' . $reason, array( 'status' => 0 ) );
		}
		$out = array();
		foreach ( $cal['busy'] ?? array() as $b ) {
			$out[] = array( strtotime( $b['start'] ), strtotime( $b['end'] ) );
		}
		return $out;
	}

	/**
	 * Create an event. Uses a deterministic event ID so retries never create duplicates.
	 *
	 * @param string $calendar_id Google calendar ID.
	 * @param array  $event       Event resource.
	 * @return array|WP_Error Event resource.
	 */
	public static function create_event( $calendar_id, array $event ) {
		$path = '/calendars/' . rawurlencode( $calendar_id ) . '/events?sendUpdates=all&conferenceDataVersion=1';
		$res  = self::api( 'POST', $path, $event );
		if ( is_wp_error( $res ) && 409 === ( $res->get_error_data()['status'] ?? 0 ) && ! empty( $event['id'] ) ) {
			// Already created by a previous attempt: fetch it instead of creating a duplicate.
			return self::get_event( $calendar_id, $event['id'] );
		}
		return $res;
	}

	/**
	 * Fetch one event.
	 *
	 * @param string $calendar_id Google calendar ID.
	 * @param string $event_id    Event ID.
	 * @return array|WP_Error
	 */
	public static function get_event( $calendar_id, $event_id ) {
		return self::api( 'GET', '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id ) );
	}

	/**
	 * Google Meet join link of an event ('' if none yet).
	 *
	 * @param array $event Event resource.
	 * @return string
	 */
	public static function meet_link( array $event ) {
		if ( ! empty( $event['hangoutLink'] ) ) {
			return (string) $event['hangoutLink'];
		}
		foreach ( $event['conferenceData']['entryPoints'] ?? array() as $ep ) {
			if ( 'video' === ( $ep['entryPointType'] ?? '' ) && ! empty( $ep['uri'] ) ) {
				return (string) $ep['uri'];
			}
		}
		return '';
	}
}

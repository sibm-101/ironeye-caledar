<?php
/**
 * Shortcodes:
 *   [ironeye_booking id="123"]           Full page: logo, headline, video, calendar.
 *   [ironeye_booking_calendar id="123"]  Booking calendar only.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes + front-end assets.
 */
class IEB_Shortcodes {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_shortcode( 'ironeye_booking', array( __CLASS__, 'full_page' ) );
		add_shortcode( 'ironeye_booking_calendar', array( __CLASS__, 'calendar_only' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Register (not enqueue) assets.
	 */
	public static function register_assets() {
		wp_register_style( 'ieb-frontend', IEB_URL . 'assets/css/frontend.css', array(), IEB_VERSION );
		wp_register_script( 'ieb-frontend', IEB_URL . 'assets/js/frontend.js', array(), IEB_VERSION, true );
	}

	/**
	 * Full booking page.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function full_page( $atts ) {
		$cal = self::calendar_from_atts( $atts );
		if ( ! $cal ) {
			return self::missing();
		}
		$logo_id = $cal['logo_id'] ? $cal['logo_id'] : (int) get_option( 'ieb_default_logo_id', 0 );
		ob_start();
		?>
		<div class="ieb-page" style="<?php echo esc_attr( self::style_vars( $cal ) ); ?>">
			<?php if ( $logo_id ) : ?>
				<div class="ieb-logo">
					<?php echo wp_get_attachment_image( $logo_id, 'medium', false, array( 'alt' => esc_attr__( 'Ironeye', 'ironeye-booking' ), 'loading' => 'eager' ) ); ?>
				</div>
			<?php endif; ?>
			<?php if ( $cal['headline'] ) : ?>
				<h1 class="ieb-headline"><?php echo esc_html( $cal['headline'] ); ?></h1>
			<?php endif; ?>
			<?php if ( $cal['intro_text'] ) : ?>
				<div class="ieb-intro"><?php echo wp_kses_post( wpautop( $cal['intro_text'] ) ); ?></div>
			<?php endif; ?>
			<?php echo self::video( $cal['video_url'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts / oEmbed. ?>
			<?php echo self::widget( $cal ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Calendar only.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function calendar_only( $atts ) {
		$cal = self::calendar_from_atts( $atts );
		if ( ! $cal ) {
			return self::missing();
		}
		return '<div class="ieb-page ieb-page--embed" style="' . esc_attr( self::style_vars( $cal ) ) . '">' . self::widget( $cal ) . '</div>';
	}

	/**
	 * Resolve the calendar.
	 *
	 * @param array $atts Attributes.
	 * @return array|null
	 */
	private static function calendar_from_atts( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts );
		return IEB_Calendars::get( absint( $atts['id'] ) );
	}

	/**
	 * Message for a missing calendar (only visible to admins).
	 *
	 * @return string
	 */
	private static function missing() {
		if ( current_user_can( IEB_Install::CAP ) ) {
			return '<p class="ieb-admin-note">' . esc_html__( 'Ironeye Booking: calendar not found. Check the shortcode ID.', 'ironeye-booking' ) . '</p>';
		}
		return '';
	}

	/**
	 * CSS custom properties for the calendar colour.
	 *
	 * @param array $cal Calendar.
	 * @return string
	 */
	private static function style_vars( $cal ) {
		$color = sanitize_hex_color( $cal['button_color'] );
		$color = $color ? $color : '#1f6feb';
		return '--ieb-accent:' . $color . ';--ieb-accent-text:' . self::contrast( $color ) . ';';
	}

	/**
	 * Black or white text for a background colour.
	 *
	 * @param string $hex Colour.
	 * @return string
	 */
	public static function contrast( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$rgb = array_map( 'hexdec', str_split( $hex, 2 ) );
		$lum = array_map(
			function ( $c ) {
				$c /= 255;
				return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
			},
			$rgb
		);
		$l = 0.2126 * $lum[0] + 0.7152 * $lum[1] + 0.0722 * $lum[2];
		return $l > 0.179 ? '#111111' : '#ffffff';
	}

	/**
	 * Responsive video (YouTube / Vimeo / any oEmbed URL, or a self-hosted file).
	 *
	 * @param string $url Video URL.
	 * @return string
	 */
	public static function video( $url ) {
		if ( ! $url ) {
			return '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '/\.(mp4|webm|ogv|mov|m4v)$/i', $path ) ) {
			return '<div class="ieb-video ieb-video--file"><video controls playsinline preload="metadata" src="' . esc_url( $url ) . '"></video></div>';
		}
		$embed = wp_oembed_get( $url, array( 'width' => 900 ) );
		if ( ! $embed ) {
			return '<div class="ieb-video ieb-video--link"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Watch the video', 'ironeye-booking' ) . '</a></div>';
		}
		return '<div class="ieb-video ieb-video--embed">' . $embed . '</div>';
	}

	/**
	 * The booking widget (JS-driven, with a no-JS message).
	 *
	 * @param array $cal Calendar.
	 * @return string
	 */
	public static function widget( array $cal ) {
		wp_enqueue_style( 'ieb-frontend' );
		wp_enqueue_script( 'ieb-frontend' );

		$questions = array();
		foreach ( $cal['questions'] as $q ) {
			$questions[] = array(
				'id'       => $q['id'],
				'label'    => $q['label'],
				'type'     => $q['type'],
				'required' => (bool) $q['required'],
				'options'  => $q['options'],
			);
		}
		$config = array(
			'id'              => (int) $cal['id'],
			'rest'            => esc_url_raw( rest_url( IEB_Rest::NS . '/calendars/' . (int) $cal['id'] ) ),
			'appointmentName' => $cal['appointment_name'],
			'duration'        => (int) $cal['duration'],
			'locationHtml'    => IEB_Calendars::public_location_html( $cal ),
			'calendarTz'      => $cal['timezone'],
			'maxAdvanceDays'  => (int) $cal['max_advance_days'],
			'questions'       => $questions,
			'locale'          => str_replace( '_', '-', get_locale() ),
			'weekStart'       => (int) get_option( 'start_of_week', 1 ),
		);
		$uid = 'ieb-' . (int) $cal['id'] . '-' . wp_rand( 1000, 9999 );
		ob_start();
		?>
		<div class="ieb-booking" id="<?php echo esc_attr( $uid ); ?>" data-ieb-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<noscript><p><?php esc_html_e( 'Please enable JavaScript to book an appointment.', 'ironeye-booking' ); ?></p></noscript>
		</div>
		<?php
		return ob_get_clean();
	}
}

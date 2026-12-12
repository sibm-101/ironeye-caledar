<?php
/**
 * Dashboard screens.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class IEB_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_ieb_save_calendar', array( __CLASS__, 'save_calendar' ) );
		add_action( 'admin_post_ieb_delete_calendar', array( __CLASS__, 'delete_calendar' ) );
		add_action( 'admin_post_ieb_duplicate_calendar', array( __CLASS__, 'duplicate_calendar' ) );
		add_action( 'admin_post_ieb_save_google', array( __CLASS__, 'save_google' ) );
		add_action( 'admin_post_ieb_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_ieb_check_updates', array( __CLASS__, 'check_updates' ) );
		add_action( 'admin_post_ieb_booking_action', array( __CLASS__, 'booking_action' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( IEB_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		$cap = IEB_Install::CAP;
		add_menu_page( 'Ironeye Booking', 'Ironeye Booking', $cap, 'ieb-calendars', array( __CLASS__, 'page_calendars' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'ieb-calendars', 'Booking calendars', 'Calendars', $cap, 'ieb-calendars', array( __CLASS__, 'page_calendars' ) );
		add_submenu_page( 'ieb-calendars', 'Bookings', 'Bookings', $cap, 'ieb-bookings', array( __CLASS__, 'page_bookings' ) );
		add_submenu_page( 'ieb-calendars', 'Google Calendar', 'Google Calendar', $cap, 'ieb-google', array( __CLASS__, 'page_google' ) );
		add_submenu_page( 'ieb-calendars', 'Settings', 'Settings', $cap, 'ieb-settings', array( __CLASS__, 'page_settings' ) );
	}

	/**
	 * Plugins screen links.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=ieb-calendars' ) ) . '">' . esc_html__( 'Calendars', 'ironeye-booking' ) . '</a>' );
		return $links;
	}

	/**
	 * Assets.
	 *
	 * @param string $hook Hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'ieb-' ) ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'ieb-admin', IEB_URL . 'assets/css/admin.css', array(), IEB_VERSION );
		wp_enqueue_media();
		wp_enqueue_script( 'ieb-admin', IEB_URL . 'assets/js/admin.js', array( 'jquery', 'wp-color-picker' ), IEB_VERSION, true );
		wp_localize_script(
			'ieb-admin',
			'IEB_ADMIN',
			array(
				'types' => IEB_Calendars::QUESTION_TYPES,
			)
		);
	}

	/**
	 * Guard.
	 */
	private static function guard() {
		if ( ! current_user_can( IEB_Install::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ironeye-booking' ), 403 );
		}
	}

	/**
	 * Queue a notice and redirect.
	 *
	 * @param string $url     URL.
	 * @param string $type    success|error|warning.
	 * @param string $message Message.
	 */
	private static function redirect( $url, $type, $message ) {
		set_transient( 'ieb_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Show queued notices + warnings.
	 */
	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'ieb-' ) ) {
			return;
		}
		$n = get_transient( 'ieb_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'ieb_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
		$err = get_option( IEB_Google::OPT_LAST_ERROR );
		if ( is_array( $err ) && $err['time'] > time() - DAY_IN_SECONDS ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s <em>(%s)</em></p></div>',
				esc_html__( 'Google Calendar problem:', 'ironeye-booking' ),
				esc_html( $err['message'] ),
				esc_html( human_time_diff( $err['time'] ) . ' ago' )
			);
		}
	}

	/* ===================================================================
	 * Calendars
	 * =================================================================== */

	/**
	 * Calendars page router.
	 */
	public static function page_calendars() {
		self::guard();
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit' === $action || 'new' === $action ) {
			self::calendar_form( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$calendars = IEB_Calendars::all();
		?>
		<div class="wrap ieb-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Booking calendars', 'ironeye-booking' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-calendars&action=new' ) ); ?>"><?php esc_html_e( 'Add calendar', 'ironeye-booking' ); ?></a>
			<hr class="wp-header-end">
			<?php if ( ! IEB_Google::is_connected() ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'Google Calendar is not connected yet. Calendars without a Google Calendar accept bookings in WordPress only and do not check your Google availability.', 'ironeye-booking' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-google' ) ); ?>"><?php esc_html_e( 'Connect Google Calendar', 'ironeye-booking' ); ?></a>
				</p></div>
			<?php endif; ?>
			<?php if ( ! $calendars ) : ?>
				<div class="ieb-empty">
					<p><?php esc_html_e( 'You have no booking calendars yet.', 'ironeye-booking' ); ?></p>
					<a class="button button-primary button-hero" href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-calendars&action=new' ) ); ?>"><?php esc_html_e( 'Create your first calendar', 'ironeye-booking' ); ?></a>
				</div>
			<?php else : ?>
				<table class="widefat striped ieb-cal-table">
					<thead><tr>
						<th><?php esc_html_e( 'Calendar', 'ironeye-booking' ); ?></th>
						<th><?php esc_html_e( 'Appointment', 'ironeye-booking' ); ?></th>
						<th><?php esc_html_e( 'Google Calendar', 'ironeye-booking' ); ?></th>
						<th><?php esc_html_e( 'Shortcodes', 'ironeye-booking' ); ?></th>
					</tr></thead>
					<tbody>
					<?php
					foreach ( $calendars as $post ) :
						$cal  = IEB_Calendars::get( $post->ID );
						$edit = admin_url( 'admin.php?page=ieb-calendars&action=edit&id=' . $post->ID );
						?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $cal['name'] ); ?></a></strong>
								<div class="row-actions">
									<a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'ironeye-booking' ); ?></a> |
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ieb_duplicate_calendar&id=' . $post->ID ), 'ieb_duplicate_' . $post->ID ) ); ?>"><?php esc_html_e( 'Duplicate', 'ironeye-booking' ); ?></a> |
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-bookings&calendar=' . $post->ID ) ); ?>"><?php esc_html_e( 'Bookings', 'ironeye-booking' ); ?></a> |
									<span class="trash"><a class="ieb-confirm" data-confirm="<?php esc_attr_e( 'Delete this calendar? Existing booking records are kept.', 'ironeye-booking' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ieb_delete_calendar&id=' . $post->ID ), 'ieb_delete_' . $post->ID ) ); ?>"><?php esc_html_e( 'Delete', 'ironeye-booking' ); ?></a></span>
								</div>
							</td>
							<td><?php echo esc_html( $cal['appointment_name'] . ' · ' . $cal['duration'] . ' min' ); ?></td>
							<td>
								<?php
								if ( $cal['google_calendar_id'] ) {
									echo '<span class="ieb-ok">●</span> ' . esc_html( $cal['google_calendar_id'] );
								} else {
									echo '<span class="ieb-warn">●</span> ' . esc_html__( 'Not connected (WordPress only)', 'ironeye-booking' );
								}
								?>
							</td>
							<td class="ieb-shortcodes">
								<?php self::shortcode_box( $post->ID ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Shortcode copy boxes.
	 *
	 * @param int $id Calendar ID.
	 */
	private static function shortcode_box( $id ) {
		$codes = array(
			__( 'Full page (logo, video, calendar)', 'ironeye-booking' ) => '[ironeye_booking id="' . (int) $id . '"]',
			__( 'Calendar only', 'ironeye-booking' )                     => '[ironeye_booking_calendar id="' . (int) $id . '"]',
		);
		foreach ( $codes as $label => $code ) {
			echo '<div class="ieb-copy"><span class="ieb-copy-label">' . esc_html( $label ) . '</span><input type="text" readonly value="' . esc_attr( $code ) . '" aria-label="' . esc_attr( $label ) . '"><button type="button" class="button ieb-copy-btn">' . esc_html__( 'Copy', 'ironeye-booking' ) . '</button></div>';
		}
	}

	/**
	 * Calendar edit form.
	 *
	 * @param int $id Calendar ID.
	 */
	private static function calendar_form( $id ) {
		$cal = $id ? IEB_Calendars::get( $id ) : null;
		if ( $id && ! $cal ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Calendar not found.', 'ironeye-booking' ) . '</p></div>';
			return;
		}
		if ( ! $cal ) {
			$cal         = IEB_Calendars::defaults();
			$cal['id']   = 0;
			$cal['name'] = '';
		}
		$s = $cal;

		$sections = array(
			'general'       => __( 'General', 'ironeye-booking' ),
			'availability'  => __( 'Availability', 'ironeye-booking' ),
			'location'      => __( 'Meeting location', 'ironeye-booking' ),
			'questions'     => __( 'Booking form', 'ironeye-booking' ),
			'notifications' => __( 'Emails', 'ironeye-booking' ),
			'thanks'        => __( 'Thank-you screen', 'ironeye-booking' ),
			'design'        => __( 'Page design', 'ironeye-booking' ),
		);
		?>
		<div class="wrap ieb-wrap">
			<h1>
				<?php echo $id ? esc_html( sprintf( /* translators: %s calendar name */ __( 'Edit calendar: %s', 'ironeye-booking' ), $cal['name'] ) ) : esc_html__( 'New booking calendar', 'ironeye-booking' ); ?>
			</h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-calendars' ) ); ?>">← <?php esc_html_e( 'All calendars', 'ironeye-booking' ); ?></a></p>
			<p class="description"><?php esc_html_e( 'Every setting on this page applies only to this calendar.', 'ironeye-booking' ); ?></p>

			<?php if ( $id ) : ?>
				<div class="ieb-panel ieb-panel--shortcodes">
					<h2><?php esc_html_e( 'Shortcodes for this calendar', 'ironeye-booking' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Paste a shortcode into any page or post (in the block editor use a “Shortcode” block).', 'ironeye-booking' ); ?></p>
					<?php self::shortcode_box( $id ); ?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ieb-form-admin" id="ieb-calendar-form">
				<input type="hidden" name="action" value="ieb_save_calendar">
				<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
				<?php wp_nonce_field( 'ieb_save_calendar' ); ?>

				<nav class="ieb-tabs" aria-label="<?php esc_attr_e( 'Calendar settings sections', 'ironeye-booking' ); ?>">
					<?php foreach ( $sections as $key => $label ) : ?>
						<a href="#ieb-sec-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>

				<!-- General -->
				<div class="ieb-panel" id="ieb-sec-general">
					<h2><?php esc_html_e( 'General', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><label for="ieb-name"><?php esc_html_e( 'Calendar name', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="regular-text" id="ieb-name" name="name" required value="<?php echo esc_attr( $cal['name'] ); ?>">
							<p class="description"><?php esc_html_e( 'For your reference in the dashboard, e.g. “Sales demo page”.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><label for="ieb-appt"><?php esc_html_e( 'Appointment name', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="regular-text" id="ieb-appt" name="settings[appointment_name]" required value="<?php echo esc_attr( $s['appointment_name'] ); ?>">
							<p class="description"><?php esc_html_e( 'Shown to visitors and used as the calendar event title.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><label for="ieb-duration"><?php esc_html_e( 'Duration (minutes)', 'ironeye-booking' ); ?></label></th>
							<td><input type="number" min="5" max="600" step="5" id="ieb-duration" name="settings[duration]" value="<?php echo (int) $s['duration']; ?>" class="small-text"></td></tr>
						<tr><th><label for="ieb-gcal"><?php esc_html_e( 'Google Calendar', 'ironeye-booking' ); ?></label></th>
							<td><?php self::google_select( $s['google_calendar_id'] ); ?></td></tr>
						<tr><th><label for="ieb-tz"><?php esc_html_e( 'Your time zone', 'ironeye-booking' ); ?></label></th>
							<td><select id="ieb-tz" name="settings[timezone]"><?php echo wp_timezone_choice( $s['timezone'], get_user_locale() ); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
							<p class="description"><?php esc_html_e( 'Your available hours below are in this time zone. Visitors see times converted to their own time zone, and daylight saving changes are handled automatically.', 'ironeye-booking' ); ?></p></td></tr>
					</table>
				</div>

				<!-- Availability -->
				<div class="ieb-panel" id="ieb-sec-availability">
					<h2><?php esc_html_e( 'Availability', 'ironeye-booking' ); ?></h2>
					<h3><?php esc_html_e( 'Available days and hours', 'ironeye-booking' ); ?></h3>
					<table class="ieb-hours">
						<?php
						foreach ( IEB_Calendars::DAYS as $day => $label ) :
							$intervals = $s['hours'][ $day ] ?? array();
							$enabled   = ! empty( $intervals );
							if ( ! $intervals ) {
								$intervals = array(
									array(
										'start' => '09:00',
										'end'   => '17:00',
									),
								);
							}
							?>
							<tr class="ieb-day-row<?php echo $enabled ? '' : ' is-off'; ?>" data-day="<?php echo esc_attr( $day ); ?>">
								<th scope="row"><label><input type="checkbox" class="ieb-day-toggle" name="settings[hours][<?php echo esc_attr( $day ); ?>][enabled]" value="1" <?php checked( $enabled ); ?>> <?php echo esc_html( $label ); ?></label></th>
								<td class="ieb-intervals">
									<?php foreach ( array_values( $intervals ) as $i => $iv ) : ?>
										<div class="ieb-interval">
											<input type="time" aria-label="<?php echo esc_attr( $label . ' start' ); ?>" name="settings[hours][<?php echo esc_attr( $day ); ?>][intervals][<?php echo (int) $i; ?>][start]" value="<?php echo esc_attr( $iv['start'] ); ?>">
											<span>–</span>
											<input type="time" aria-label="<?php echo esc_attr( $label . ' end' ); ?>" name="settings[hours][<?php echo esc_attr( $day ); ?>][intervals][<?php echo (int) $i; ?>][end]" value="<?php echo esc_attr( '24:00' === $iv['end'] ? '23:59' : $iv['end'] ); ?>">
											<button type="button" class="button-link ieb-remove-interval" aria-label="<?php esc_attr_e( 'Remove hours', 'ironeye-booking' ); ?>">✕</button>
										</div>
									<?php endforeach; ?>
									<button type="button" class="button button-small ieb-add-interval"><?php esc_html_e( '+ Add hours', 'ironeye-booking' ); ?></button>
									<button type="button" class="button button-small ieb-copy-day" aria-expanded="false" aria-controls="ieb-copy-<?php echo esc_attr( $day ); ?>"><?php esc_html_e( 'Copy times to…', 'ironeye-booking' ); ?></button>
									<span class="ieb-unavailable"><?php esc_html_e( 'Unavailable', 'ironeye-booking' ); ?></span>
									<fieldset class="ieb-copy-panel" id="ieb-copy-<?php echo esc_attr( $day ); ?>" hidden>
										<legend><?php echo esc_html( sprintf( /* translators: %s day name */ __( 'Copy %s’s times to:', 'ironeye-booking' ), $label ) ); ?></legend>
										<p class="ieb-copy-quick">
											<button type="button" class="button-link" data-pick="weekdays"><?php esc_html_e( 'Weekdays', 'ironeye-booking' ); ?></button> ·
											<button type="button" class="button-link" data-pick="all"><?php esc_html_e( 'All days', 'ironeye-booking' ); ?></button> ·
											<button type="button" class="button-link" data-pick="none"><?php esc_html_e( 'None', 'ironeye-booking' ); ?></button>
										</p>
										<?php foreach ( IEB_Calendars::DAYS as $target => $target_label ) : ?>
											<?php if ( $target === $day ) { continue; } ?>
											<label><input type="checkbox" value="<?php echo esc_attr( $target ); ?>"> <?php echo esc_html( $target_label ); ?></label>
										<?php endforeach; ?>
										<p>
											<button type="button" class="button button-primary button-small ieb-copy-apply"><?php esc_html_e( 'Copy', 'ironeye-booking' ); ?></button>
											<button type="button" class="button button-small ieb-copy-cancel"><?php esc_html_e( 'Cancel', 'ironeye-booking' ); ?></button>
										</p>
									</fieldset>
								</td>
							</tr>
						<?php endforeach; ?>
					</table>

					<table class="form-table" role="presentation">
						<tr><th><label for="ieb-interval"><?php esc_html_e( 'Time between slot start times', 'ironeye-booking' ); ?></label></th>
							<td><input type="number" min="5" max="600" step="5" id="ieb-interval" name="settings[slot_interval]" value="<?php echo (int) $s['slot_interval']; ?>" class="small-text"> <?php esc_html_e( 'minutes', 'ironeye-booking' ); ?>
							<p class="description"><?php esc_html_e( 'E.g. 30 shows 9:00, 9:30, 10:00 …', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><?php esc_html_e( 'Buffers', 'ironeye-booking' ); ?></th>
							<td>
								<label><?php esc_html_e( 'Before', 'ironeye-booking' ); ?> <input type="number" min="0" max="600" step="5" name="settings[buffer_before]" value="<?php echo (int) $s['buffer_before']; ?>" class="small-text"></label>
								&nbsp; <label><?php esc_html_e( 'After', 'ironeye-booking' ); ?> <input type="number" min="0" max="600" step="5" name="settings[buffer_after]" value="<?php echo (int) $s['buffer_after']; ?>" class="small-text"></label> <?php esc_html_e( 'minutes', 'ironeye-booking' ); ?>
								<p class="description"><?php esc_html_e( 'Free time kept clear before/after each appointment (also respected around your other Google Calendar events).', 'ironeye-booking' ); ?></p>
							</td></tr>
						<tr><th><label for="ieb-notice"><?php esc_html_e( 'Minimum notice', 'ironeye-booking' ); ?></label></th>
							<td><input type="number" min="0" max="8760" id="ieb-notice" name="settings[min_notice_hours]" value="<?php echo (int) $s['min_notice_hours']; ?>" class="small-text"> <?php esc_html_e( 'hours', 'ironeye-booking' ); ?></td></tr>
						<tr><th><label for="ieb-advance"><?php esc_html_e( 'Visitors can book up to', 'ironeye-booking' ); ?></label></th>
							<td><input type="number" min="1" max="730" id="ieb-advance" name="settings[max_advance_days]" value="<?php echo (int) $s['max_advance_days']; ?>" class="small-text"> <?php esc_html_e( 'days in advance', 'ironeye-booking' ); ?></td></tr>
						<tr><th><label for="ieb-blackout"><?php esc_html_e( 'Unavailable dates / holidays', 'ironeye-booking' ); ?></label></th>
							<td>
								<div class="ieb-blackout-add"><input type="date" id="ieb-blackout-date" aria-label="<?php esc_attr_e( 'Date to block', 'ironeye-booking' ); ?>"> <button type="button" class="button" id="ieb-blackout-btn"><?php esc_html_e( 'Add date', 'ironeye-booking' ); ?></button></div>
								<textarea id="ieb-blackout" name="settings[blackout_dates]" rows="5" class="large-text code" placeholder="2026-12-25&#10;2026-12-31 to 2027-01-02"><?php echo esc_textarea( $s['blackout_dates'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One per line: a date (YYYY-MM-DD) or a range (YYYY-MM-DD to YYYY-MM-DD).', 'ironeye-booking' ); ?></p>
							</td></tr>
					</table>
				</div>

				<!-- Location -->
				<div class="ieb-panel" id="ieb-sec-location">
					<h2><?php esc_html_e( 'Meeting location or link', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><?php esc_html_e( 'Meeting type', 'ironeye-booking' ); ?></th>
							<td><fieldset class="ieb-loc-types">
								<?php foreach ( IEB_Calendars::LOCATION_TYPES as $key => $label ) : ?>
									<label><input type="radio" name="settings[location_type]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $s['location_type'], $key ); ?>> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
							</fieldset></td></tr>
						<tr class="ieb-meet-auto-row"><th><?php esc_html_e( 'Unique Meet links', 'ironeye-booking' ); ?></th>
							<td><input type="hidden" name="settings[meet_auto]" value="0">
								<label><input type="checkbox" id="ieb-meet-auto" name="settings[meet_auto]" value="1" <?php checked( ! empty( $s['meet_auto'] ) ); ?>> <?php esc_html_e( 'Create a new Google Meet link for every booking', 'ironeye-booking' ); ?></label>
								<p class="description"><?php esc_html_e( 'The link is created in your connected Google Calendar and sent to the visitor in the calendar invitation, confirmation email, thank-you screen and .ics file. Needs a Google Calendar selected under General.', 'ironeye-booking' ); ?></p>
								<?php if ( ! empty( $s['meet_auto'] ) && 'meet' === $s['location_type'] && '' === $s['google_calendar_id'] && ! empty( $s['id'] ) ) : ?>
									<p class="ieb-error-text"><?php esc_html_e( 'No Google Calendar is selected for this calendar, so Meet links cannot be generated – the link below is used instead.', 'ironeye-booking' ); ?></p>
								<?php endif; ?>
							</td></tr>
						<tr><th><label for="ieb-loc-details" id="ieb-loc-label"><?php esc_html_e( 'Details', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-loc-details" name="settings[location_details]" rows="3" class="large-text"><?php echo esc_textarea( $s['location_details'] ); ?></textarea>
							<p class="description" id="ieb-loc-help"></p></td></tr>
					</table>
				</div>

				<!-- Questions -->
				<div class="ieb-panel" id="ieb-sec-questions">
					<h2><?php esc_html_e( 'Booking form questions', 'ironeye-booking' ); ?></h2>
					<p><?php esc_html_e( 'Name, email address and phone number are always asked and required. Add your own questions below; use the arrows to reorder them.', 'ironeye-booking' ); ?></p>
					<input type="hidden" name="settings[questions]" id="ieb-questions-json" value="<?php echo esc_attr( wp_json_encode( $s['questions'] ) ); ?>">
					<div id="ieb-questions" class="ieb-questions" aria-live="polite"></div>
					<button type="button" class="button" id="ieb-add-question"><?php esc_html_e( '+ Add question', 'ironeye-booking' ); ?></button>
				</div>

				<!-- Emails -->
				<div class="ieb-panel" id="ieb-sec-notifications">
					<h2><?php esc_html_e( 'Emails', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><label for="ieb-notify"><?php esc_html_e( 'Send booking notifications to', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="regular-text" id="ieb-notify" name="settings[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>">
							<p class="description"><?php esc_html_e( 'Separate multiple addresses with commas.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><label for="ieb-ves"><?php esc_html_e( 'Visitor confirmation – subject', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="large-text" id="ieb-ves" name="settings[visitor_email_subject]" value="<?php echo esc_attr( $s['visitor_email_subject'] ); ?>"></td></tr>
						<tr><th><label for="ieb-veb"><?php esc_html_e( 'Visitor confirmation – message', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-veb" name="settings[visitor_email_body]" rows="10" class="large-text"><?php echo esc_textarea( $s['visitor_email_body'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'An .ics calendar file is attached automatically.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><label for="ieb-aes"><?php esc_html_e( 'Your notification – subject', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="large-text" id="ieb-aes" name="settings[admin_email_subject]" value="<?php echo esc_attr( $s['admin_email_subject'] ); ?>"></td></tr>
						<tr><th><label for="ieb-aeb"><?php esc_html_e( 'Your notification – message', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-aeb" name="settings[admin_email_body]" rows="12" class="large-text"><?php echo esc_textarea( $s['admin_email_body'] ); ?></textarea></td></tr>
						<tr><th><?php esc_html_e( 'Reminder emails to the visitor', 'ironeye-booking' ); ?></th>
							<td><input type="hidden" name="settings[reminders_enabled]" value="0">
								<label><input type="checkbox" name="settings[reminders_enabled]" value="1" <?php checked( ! empty( $s['reminders_enabled'] ) ); ?>> <?php esc_html_e( 'Send reminder emails before the appointment', 'ironeye-booking' ); ?></label>
								<p><label for="ieb-rem-min"><?php esc_html_e( 'Send them this many minutes before:', 'ironeye-booking' ); ?></label>
								<input type="text" id="ieb-rem-min" class="regular-text" name="settings[reminder_minutes]" value="<?php echo esc_attr( $s['reminder_minutes'] ); ?>" placeholder="60, 10"></p>
								<p class="description"><?php esc_html_e( 'Separate with commas, e.g. “1440, 60, 10” for 1 day, 1 hour and 10 minutes before (up to 5 reminders). A reminder is skipped if the visitor booked after it would have been sent.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><label for="ieb-res"><?php esc_html_e( 'Reminder – subject', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="large-text" id="ieb-res" name="settings[reminder_email_subject]" value="<?php echo esc_attr( $s['reminder_email_subject'] ); ?>"></td></tr>
						<tr><th><label for="ieb-reb"><?php esc_html_e( 'Reminder – message', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-reb" name="settings[reminder_email_body]" rows="9" class="large-text"><?php echo esc_textarea( $s['reminder_email_body'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Use {time_until} for “1 hour”, “10 minutes”, etc.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><?php esc_html_e( 'Placeholders', 'ironeye-booking' ); ?></th>
							<td class="ieb-placeholders"><code>{visitor_name}</code> <code>{visitor_email}</code> <code>{visitor_phone}</code> <code>{appointment_name}</code> <code>{calendar_name}</code> <code>{duration}</code> <code>{date}</code> <code>{time}</code> <code>{timezone}</code> <code>{visitor_date}</code> <code>{visitor_time}</code> <code>{visitor_timezone}</code> <code>{location}</code> <code>{answers}</code> <code>{time_until}</code>
							<p class="description"><?php esc_html_e( '{date}/{time}/{timezone} use the visitor’s time zone in the visitor email and your time zone in your notification.', 'ironeye-booking' ); ?></p></td></tr>
					</table>
				</div>

				<!-- Thanks -->
				<div class="ieb-panel" id="ieb-sec-thanks">
					<h2><?php esc_html_e( 'Thank-you screen', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><label for="ieb-th"><?php esc_html_e( 'Headline', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="large-text" id="ieb-th" name="settings[thanks_headline]" value="<?php echo esc_attr( $s['thanks_headline'] ); ?>"></td></tr>
						<tr><th><label for="ieb-tm"><?php esc_html_e( 'Message', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-tm" name="settings[thanks_message]" rows="4" class="large-text"><?php echo esc_textarea( $s['thanks_message'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The appointment, date, time, time zone, location and add-to-calendar buttons are shown below this automatically.', 'ironeye-booking' ); ?></p></td></tr>
					</table>
				</div>

				<!-- Design -->
				<div class="ieb-panel" id="ieb-sec-design">
					<h2><?php esc_html_e( 'Page design', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><?php esc_html_e( 'Logo', 'ironeye-booking' ); ?></th>
							<td class="ieb-media" data-type="image">
								<input type="hidden" name="settings[logo_id]" class="ieb-media-id" value="<?php echo (int) $s['logo_id']; ?>">
								<div class="ieb-media-preview"><?php echo $s['logo_id'] ? wp_get_attachment_image( $s['logo_id'], 'medium' ) : ''; ?></div>
								<button type="button" class="button ieb-media-pick"><?php esc_html_e( 'Choose logo', 'ironeye-booking' ); ?></button>
								<button type="button" class="button-link ieb-media-clear"><?php esc_html_e( 'Remove', 'ironeye-booking' ); ?></button>
								<p class="description"><?php esc_html_e( 'Leave empty to use the default logo from Settings.', 'ironeye-booking' ); ?></p>
							</td></tr>
						<tr><th><label for="ieb-video"><?php esc_html_e( 'Video', 'ironeye-booking' ); ?></label></th>
							<td class="ieb-media" data-type="video">
								<input type="url" class="large-text" id="ieb-video" name="settings[video_url]" value="<?php echo esc_attr( $s['video_url'] ); ?>" placeholder="https://www.youtube.com/watch?v=…">
								<p><button type="button" class="button ieb-media-pick ieb-video-pick"><?php esc_html_e( 'Upload / choose video file', 'ironeye-booking' ); ?></button></p>
								<p class="description"><?php esc_html_e( 'Paste a YouTube, Vimeo or Wistia link, or choose an MP4 from the media library. Shown at up to 900px wide and resized on smaller screens.', 'ironeye-booking' ); ?></p>
							</td></tr>
						<tr><th><label for="ieb-headline"><?php esc_html_e( 'Headline', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" class="large-text" id="ieb-headline" name="settings[headline]" value="<?php echo esc_attr( $s['headline'] ); ?>"></td></tr>
						<tr><th><label for="ieb-intro"><?php esc_html_e( 'Supporting text', 'ironeye-booking' ); ?></label></th>
							<td><textarea id="ieb-intro" name="settings[intro_text]" rows="3" class="large-text"><?php echo esc_textarea( $s['intro_text'] ); ?></textarea></td></tr>
						<tr><th><label for="ieb-color"><?php esc_html_e( 'Main button colour', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" id="ieb-color" class="ieb-color" name="settings[button_color]" value="<?php echo esc_attr( $s['button_color'] ); ?>" data-default-color="#1f6feb"></td></tr>
					</table>
				</div>

				<div class="ieb-savebar">
					<?php submit_button( $id ? __( 'Save calendar', 'ironeye-booking' ) : __( 'Create calendar', 'ironeye-booking' ), 'primary large', 'submit', false ); ?>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Google calendar dropdown.
	 *
	 * @param string $current Current ID.
	 */
	private static function google_select( $current ) {
		if ( ! IEB_Google::is_connected() ) {
			echo '<input type="hidden" name="settings[google_calendar_id]" value="' . esc_attr( $current ) . '">';
			echo '<p>' . esc_html__( 'Google Calendar is not connected.', 'ironeye-booking' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=ieb-google' ) ) . '">' . esc_html__( 'Connect it first', 'ironeye-booking' ) . '</a>.</p>';
			if ( $current ) {
				echo '<p class="description">' . esc_html( sprintf( /* translators: %s id */ __( 'Previously selected: %s', 'ironeye-booking' ), $current ) ) . '</p>';
			}
			return;
		}
		$list = IEB_Google::list_calendars();
		if ( is_wp_error( $list ) ) {
			echo '<input type="hidden" name="settings[google_calendar_id]" value="' . esc_attr( $current ) . '">';
			echo '<p class="ieb-error-text">' . esc_html__( 'Could not load your Google calendars: ', 'ironeye-booking' ) . esc_html( $list->get_error_message() ) . '</p>';
			return;
		}
		echo '<select id="ieb-gcal" name="settings[google_calendar_id]">';
		echo '<option value="">' . esc_html__( '— None (WordPress only, no Google availability check) —', 'ironeye-booking' ) . '</option>';
		if ( $current && ! isset( $list[ $current ] ) ) {
			echo '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current . ' (not found in your account)' ) . '</option>';
		}
		foreach ( $list as $gid => $label ) {
			echo '<option value="' . esc_attr( $gid ) . '" ' . selected( $current, $gid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Existing events in this calendar block those times, and new bookings are added to it with the visitor invited.', 'ironeye-booking' ) . '</p>';
	}

	/**
	 * Save calendar.
	 */
	public static function save_calendar() {
		self::guard();
		check_admin_referer( 'ieb_save_calendar' );
		$id       = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$name     = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$raw      = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in IEB_Calendars::sanitize().
		$settings = IEB_Calendars::sanitize( $raw );
		if ( '' === $name ) {
			$name = $settings['appointment_name'] ? $settings['appointment_name'] : __( 'Booking calendar', 'ironeye-booking' );
		}
		if ( $id && ! IEB_Calendars::get( $id ) ) {
			wp_die( esc_html__( 'Calendar not found.', 'ironeye-booking' ) );
		}
		$result = IEB_Calendars::save( $id, $name, $settings );
		if ( is_wp_error( $result ) ) {
			self::redirect( admin_url( 'admin.php?page=ieb-calendars' ), 'error', $result->get_error_message() );
		}
		$has_hours = false;
		foreach ( $settings['hours'] as $intervals ) {
			$has_hours = $has_hours || ! empty( $intervals );
		}
		$msg = $has_hours ? __( 'Calendar saved.', 'ironeye-booking' ) : __( 'Calendar saved, but no available days are switched on, so visitors will not see any times.', 'ironeye-booking' );
		self::redirect( admin_url( 'admin.php?page=ieb-calendars&action=edit&id=' . $result ), $has_hours ? 'success' : 'warning', $msg );
	}

	/**
	 * Delete calendar.
	 */
	public static function delete_calendar() {
		self::guard();
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ieb_delete_' . $id );
		if ( IEB_Calendars::get( $id ) ) {
			wp_delete_post( $id, true );
		}
		self::redirect( admin_url( 'admin.php?page=ieb-calendars' ), 'success', __( 'Calendar deleted.', 'ironeye-booking' ) );
	}

	/**
	 * Duplicate calendar.
	 */
	public static function duplicate_calendar() {
		self::guard();
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ieb_duplicate_' . $id );
		$cal = IEB_Calendars::get( $id );
		if ( ! $cal ) {
			wp_die( esc_html__( 'Calendar not found.', 'ironeye-booking' ) );
		}
		$settings = array_intersect_key( $cal, IEB_Calendars::defaults() );
		$new      = IEB_Calendars::save( 0, $cal['name'] . ' (copy)', $settings );
		self::redirect( admin_url( 'admin.php?page=ieb-calendars&action=edit&id=' . (int) $new ), 'success', __( 'Calendar duplicated. Remember: the copy has its own new shortcodes.', 'ironeye-booking' ) );
	}

	/* ===================================================================
	 * Bookings
	 * =================================================================== */

	/**
	 * Bookings page.
	 */
	public static function page_bookings() {
		self::guard();
		$view = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $view ) {
			self::booking_detail( $view );
			return;
		}
		$table = new IEB_Bookings_Table();
		$table->prepare_items();
		?>
		<div class="wrap ieb-wrap">
			<h1><?php esc_html_e( 'Bookings', 'ironeye-booking' ); ?></h1>
			<form method="get">
				<input type="hidden" name="page" value="ieb-bookings">
				<?php
				$table->search_box( __( 'Search bookings', 'ironeye-booking' ), 'ieb-search' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Booking detail.
	 *
	 * @param int $id Booking ID.
	 */
	private static function booking_detail( $id ) {
		$b = IEB_Bookings::get( $id );
		if ( ! $b ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Booking not found.', 'ironeye-booking' ) . '</p></div>';
			return;
		}
		$cal     = IEB_Calendars::get( $b['calendar_id'] );
		$cal_tz  = $cal ? $cal['timezone'] : wp_timezone_string();
		$fmt     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$action  = function ( $do, $label, $class = 'button', $confirm = '' ) use ( $id ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=ieb_booking_action&do=' . $do . '&id=' . $id ), 'ieb_booking_' . $id );
			printf( '<a class="%s%s" href="%s"%s>%s</a> ', esc_attr( $class ), $confirm ? ' ieb-confirm' : '', esc_url( $url ), $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '', esc_html( $label ) );
		};
		?>
		<div class="wrap ieb-wrap">
			<h1><?php echo esc_html( sprintf( /* translators: %s name */ __( 'Booking: %s', 'ironeye-booking' ), $b['name'] ) ); ?></h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ieb-bookings' ) ); ?>">← <?php esc_html_e( 'All bookings', 'ironeye-booking' ); ?></a></p>
			<div class="ieb-panel">
				<table class="form-table ieb-detail" role="presentation">
					<tr><th><?php esc_html_e( 'Status', 'ironeye-booking' ); ?></th><td><?php echo self::status_badge( $b['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><th><?php esc_html_e( 'Name', 'ironeye-booking' ); ?></th><td><?php echo esc_html( $b['name'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Email', 'ironeye-booking' ); ?></th><td><a href="mailto:<?php echo esc_attr( $b['email'] ); ?>"><?php echo esc_html( $b['email'] ); ?></a></td></tr>
					<tr><th><?php esc_html_e( 'Phone', 'ironeye-booking' ); ?></th><td><a href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $b['phone'] ) ); ?>"><?php echo esc_html( $b['phone'] ); ?></a></td></tr>
					<tr><th><?php esc_html_e( 'Calendar', 'ironeye-booking' ); ?></th><td><?php echo esc_html( ( $cal ? $cal['name'] : __( '(deleted calendar)', 'ironeye-booking' ) ) . ' — ' . $b['appointment_name'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'When (your time)', 'ironeye-booking' ); ?></th><td><?php echo esc_html( wp_date( $fmt, $b['start'], new DateTimeZone( $cal_tz ) ) . ' – ' . wp_date( get_option( 'time_format' ), $b['end'], new DateTimeZone( $cal_tz ) ) . ' (' . $cal_tz . ')' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'When (visitor time)', 'ironeye-booking' ); ?></th><td><?php echo esc_html( wp_date( $fmt, $b['start'], new DateTimeZone( $b['visitor_tz'] ? $b['visitor_tz'] : 'UTC' ) ) . ' (' . $b['visitor_tz'] . ')' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Location', 'ironeye-booking' ); ?></th><td><?php echo wp_kses_post( IEB_Calendars::location_html( $b ) ); ?></td></tr>
					<?php foreach ( $b['answers'] as $a ) : ?>
						<tr><th><?php echo esc_html( $a['label'] ); ?></th><td><?php echo nl2br( esc_html( is_array( $a['value'] ) ? implode( ', ', $a['value'] ) : $a['value'] ) ); ?></td></tr>
					<?php endforeach; ?>
					<tr><th><?php esc_html_e( 'Google Calendar event', 'ironeye-booking' ); ?></th><td>
						<?php
						if ( $b['google_event_link'] ) {
							echo '<a href="' . esc_url( $b['google_event_link'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open in Google Calendar', 'ironeye-booking' ) . '</a>';
						} elseif ( $b['google_calendar_id'] ) {
							esc_html_e( 'Not created', 'ironeye-booking' );
						} else {
							esc_html_e( 'Not used (no Google Calendar selected for this calendar)', 'ironeye-booking' );
						}
						?>
					</td></tr>
					<tr><th><?php esc_html_e( 'Emails', 'ironeye-booking' ); ?></th><td>
						<?php
						echo esc_html__( 'Visitor:', 'ironeye-booking' ) . ' ' . self::email_badge( $b['visitor_email_status'] ) . ' &nbsp; ' . esc_html__( 'Notification:', 'ironeye-booking' ) . ' ' . self::email_badge( $b['admin_email_status'] ); // phpcs:ignore WordPress.Security.EscapeOutput
						if ( $b['email_error'] ) {
							echo '<pre class="ieb-error-text">' . esc_html( $b['email_error'] ) . '</pre>';
						}
						?>
					</td></tr>
					<?php $reminders = IEB_Reminders::summary( $b, $cal ); ?>
					<?php if ( $reminders ) : ?>
						<tr><th><?php esc_html_e( 'Reminder emails', 'ironeye-booking' ); ?></th><td>
							<?php foreach ( $reminders as $r ) : ?>
								<div><?php echo esc_html( $r[0] ) . ': ' . self::email_badge( $r[1] ) . ( $r[2] ? ' <span class="description">' . esc_html( $r[2] ) . '</span>' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
							<?php endforeach; ?>
						</td></tr>
					<?php endif; ?>
					<?php if ( $b['error'] ) : ?>
						<tr><th><?php esc_html_e( 'Error', 'ironeye-booking' ); ?></th><td><pre class="ieb-error-text"><?php echo esc_html( $b['error'] ); ?></pre></td></tr>
					<?php endif; ?>
					<tr><th><?php esc_html_e( 'Booked at', 'ironeye-booking' ); ?></th><td><?php echo esc_html( wp_date( $fmt, strtotime( $b['created_at'] . ' UTC' ) ) ); ?></td></tr>
				</table>
				<p>
					<?php
					if ( 'confirmed' === $b['status'] ) {
						$action( 'resend', __( 'Resend emails', 'ironeye-booking' ) );
						$action( 'cancel', __( 'Mark as cancelled (frees the time slot)', 'ironeye-booking' ), 'button', __( 'Mark this booking as cancelled? This does not delete the Google Calendar event or email the visitor.', 'ironeye-booking' ) );
					}
					$action( 'delete', __( 'Delete booking record', 'ironeye-booking' ), 'button-link-delete', __( 'Permanently delete this booking record?', 'ironeye-booking' ) );
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_badge( $status ) {
		$label = IEB_Bookings::STATUSES[ $status ] ?? $status;
		return '<span class="ieb-badge ieb-badge--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Email badge.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function email_badge( $status ) {
		$labels = array(
			'sent'    => __( 'Sent', 'ironeye-booking' ),
			'failed'  => __( 'Failed', 'ironeye-booking' ),
			'skipped' => __( 'Skipped', 'ironeye-booking' ),
			'pending' => __( 'Scheduled', 'ironeye-booking' ),
			'not sent' => __( 'Not sent', 'ironeye-booking' ),
			''        => '—',
		);
		return '<span class="ieb-badge ieb-badge--mail-' . esc_attr( $status ? $status : 'none' ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Booking actions.
	 */
	public static function booking_action() {
		self::guard();
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ieb_booking_' . $id );
		$do = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : '';
		$b  = IEB_Bookings::get( $id );
		if ( ! $b ) {
			wp_die( esc_html__( 'Booking not found.', 'ironeye-booking' ) );
		}
		$back = admin_url( 'admin.php?page=ieb-bookings&booking=' . $id );
		if ( 'delete' === $do ) {
			IEB_Bookings::delete( $id );
			self::redirect( admin_url( 'admin.php?page=ieb-bookings' ), 'success', __( 'Booking deleted.', 'ironeye-booking' ) );
		}
		if ( 'cancel' === $do ) {
			IEB_Bookings::update( $id, array( 'status' => 'cancelled' ) );
			self::redirect( $back, 'success', __( 'Booking marked as cancelled.', 'ironeye-booking' ) );
		}
		if ( 'resend' === $do ) {
			$cal = IEB_Calendars::get( $b['calendar_id'] );
			if ( ! $cal ) {
				self::redirect( $back, 'error', __( 'The calendar for this booking was deleted, so emails cannot be resent.', 'ironeye-booking' ) );
			}
			IEB_Emails::send_for_booking( $cal, $b );
			$b = IEB_Bookings::get( $id );
			$ok = ! $b['email_error'];
			self::redirect( $back, $ok ? 'success' : 'error', $ok ? __( 'Emails sent.', 'ironeye-booking' ) : __( 'Sending failed again – see the error below.', 'ironeye-booking' ) );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/* ===================================================================
	 * Google
	 * =================================================================== */

	/**
	 * Google page.
	 */
	public static function page_google() {
		self::guard();
		$connected = IEB_Google::is_connected();
		$redirect  = IEB_Google::redirect_uri();
		$origin    = untrailingslashit( preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url() ) );
		?>
		<div class="wrap ieb-wrap">
			<h1><?php esc_html_e( 'Google Calendar connection', 'ironeye-booking' ); ?></h1>

			<div class="ieb-panel">
				<h2><?php esc_html_e( 'Status', 'ironeye-booking' ); ?></h2>
				<?php if ( $connected ) : ?>
					<p><span class="ieb-ok">●</span> <strong><?php esc_html_e( 'Connected', 'ironeye-booking' ); ?></strong>
						<?php echo IEB_Google::account_email() ? esc_html( '(' . IEB_Google::account_email() . ')' ) : ''; ?></p>
					<?php
					$list = IEB_Google::list_calendars( true );
					if ( is_wp_error( $list ) ) {
						echo '<p class="ieb-error-text">' . esc_html__( 'Connection test failed: ', 'ironeye-booking' ) . esc_html( $list->get_error_message() ) . '</p>';
					} else {
						echo '<p>' . esc_html( sprintf( /* translators: %d count */ _n( 'Connection test passed – %d calendar available.', 'Connection test passed – %d calendars available.', count( $list ), 'ironeye-booking' ), count( $list ) ) ) . '</p>';
					}
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="ieb_google_disconnect">
						<?php wp_nonce_field( 'ieb_google_disconnect' ); ?>
						<button class="button ieb-confirm" data-confirm="<?php esc_attr_e( 'Disconnect Google Calendar? Calendars using Google will stop accepting bookings until you reconnect.', 'ironeye-booking' ); ?>"><?php esc_html_e( 'Disconnect Google Calendar', 'ironeye-booking' ); ?></button>
					</form>
				<?php else : ?>
					<p><span class="ieb-warn">●</span> <strong><?php esc_html_e( 'Not connected', 'ironeye-booking' ); ?></strong></p>
					<?php if ( IEB_Google::has_credentials() ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="ieb_google_connect">
							<?php wp_nonce_field( 'ieb_google_connect' ); ?>
							<button class="button button-primary button-hero"><?php esc_html_e( 'Connect Google Calendar', 'ironeye-booking' ); ?></button>
						</form>
					<?php else : ?>
						<p><?php esc_html_e( 'Follow the steps below, save your Client ID and Secret, then click “Connect”.', 'ironeye-booking' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<div class="ieb-panel">
				<h2><?php esc_html_e( 'Google API credentials', 'ironeye-booking' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ieb_save_google">
					<?php wp_nonce_field( 'ieb_save_google' ); ?>
					<table class="form-table" role="presentation">
						<tr><th><?php esc_html_e( 'Authorised redirect URI', 'ironeye-booking' ); ?></th>
							<td><div class="ieb-copy"><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $redirect ); ?>" aria-label="<?php esc_attr_e( 'Redirect URI', 'ironeye-booking' ); ?>"><button type="button" class="button ieb-copy-btn"><?php esc_html_e( 'Copy', 'ironeye-booking' ); ?></button></div></td></tr>
						<tr><th><?php esc_html_e( 'Authorised JavaScript origin', 'ironeye-booking' ); ?></th>
							<td><div class="ieb-copy"><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $origin ); ?>" aria-label="<?php esc_attr_e( 'Origin', 'ironeye-booking' ); ?>"><button type="button" class="button ieb-copy-btn"><?php esc_html_e( 'Copy', 'ironeye-booking' ); ?></button></div></td></tr>
						<tr><th><label for="ieb-cid"><?php esc_html_e( 'Client ID', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" id="ieb-cid" class="large-text code" name="client_id" value="<?php echo esc_attr( IEB_Google::client_id() ); ?>" autocomplete="off"></td></tr>
						<tr><th><label for="ieb-csec"><?php esc_html_e( 'Client Secret', 'ironeye-booking' ); ?></label></th>
							<td><input type="password" id="ieb-csec" class="regular-text code" name="client_secret" value="" autocomplete="new-password" placeholder="<?php echo IEB_Google::has_credentials() ? esc_attr__( '•••••••• (saved – leave blank to keep)', 'ironeye-booking' ) : ''; ?>">
							<p class="description"><?php esc_html_e( 'Stored encrypted on your server and never sent to visitors’ browsers.', 'ironeye-booking' ); ?></p></td></tr>
					</table>
					<?php submit_button( __( 'Save credentials', 'ironeye-booking' ) ); ?>
				</form>
			</div>

			<div class="ieb-panel ieb-steps">
				<h2><?php esc_html_e( 'How to set up Google Calendar (about 10 minutes)', 'ironeye-booking' ); ?></h2>
				<ol>
					<li>Go to <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">console.cloud.google.com</a>, sign in with the Google account that owns the calendar, and create a project (top bar → <em>Select a project</em> → <em>New project</em>, e.g. “Ironeye Booking”).</li>
					<li>Open <a href="https://console.cloud.google.com/apis/library/calendar-json.googleapis.com" target="_blank" rel="noopener">APIs &amp; Services → Library → Google Calendar API</a> and click <strong>Enable</strong>.</li>
					<li>Open <strong>Google Auth Platform → Branding</strong> (formerly “OAuth consent screen”), enter an app name and your email, and save. Then open <strong>Audience</strong>:
						<ul style="list-style:disc;margin-left:20px">
							<li><strong>If the calendar is on a Google Workspace account (e.g. you@yourcompany.com):</strong> set User type to <strong>Internal</strong>. No verification, no warning screen and no expiry. (The Cloud project must have been created while signed in with that Workspace account.)</li>
							<li><strong>Otherwise (e.g. a @gmail.com account):</strong> keep User type <strong>External</strong> and click <strong>Publish app</strong> so the status is <em>In production</em>. When you connect, Google shows “Google hasn’t verified this app” – click <em>Advanced → Go to (app name) (unsafe)</em>. This is safe because it is your own app; verification is only needed for apps used by the public.</li>
						</ul>
						<em>Seeing “Access blocked: … has not completed the Google verification process”?</em> The app is still in <em>Testing</em> and your account is not a test user. Use one of the two options above. (Adding yourself under <em>Test users</em> also works, but Google then disconnects the calendar every 7 days.)</li>
					<li>Open <strong>APIs &amp; Services → Credentials → Create credentials → OAuth client ID</strong>. Application type: <strong>Web application</strong>.</li>
					<li>Under <strong>Authorised JavaScript origins</strong> add the origin shown above, and under <strong>Authorised redirect URIs</strong> add the redirect URI shown above (use the Copy buttons – it must match exactly).</li>
					<li>Click <strong>Create</strong>, copy the <strong>Client ID</strong> and <strong>Client Secret</strong> into the form above and click <strong>Save credentials</strong>.</li>
					<li>Click <strong>Connect Google Calendar</strong>, choose your Google account and allow access to view your calendars and manage events.</li>
					<li>Edit each booking calendar (<em>Ironeye Booking → Calendars</em>) and choose which Google Calendar it uses.</li>
				</ol>
			</div>
		</div>
		<?php
	}

	/**
	 * Save Google credentials.
	 */
	public static function save_google() {
		self::guard();
		check_admin_referer( 'ieb_save_google' );
		$cid    = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$secret = isset( $_POST['client_secret'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['client_secret'] ) ) ) : '';
		if ( $cid !== IEB_Google::client_id() && IEB_Google::is_connected() ) {
			IEB_Google::disconnect_local(); // New app = new connection needed.
		}
		update_option( IEB_Google::OPT_CLIENT_ID, $cid, false );
		if ( '' !== $secret ) {
			IEB_Crypto::update_option( IEB_Google::OPT_CLIENT_SECRET, $secret );
		}
		self::redirect( admin_url( 'admin.php?page=ieb-google' ), 'success', __( 'Credentials saved.', 'ironeye-booking' ) );
	}

	/* ===================================================================
	 * Settings
	 * =================================================================== */

	/**
	 * Settings page.
	 */
	public static function page_settings() {
		self::guard();
		$logo    = (int) get_option( 'ieb_default_logo_id', 0 );
		$release = get_transient( IEB_Updater::CACHE );
		?>
		<div class="wrap ieb-wrap">
			<h1><?php esc_html_e( 'Ironeye Booking settings', 'ironeye-booking' ); ?></h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ieb_save_settings">
				<?php wp_nonce_field( 'ieb_save_settings' ); ?>

				<div class="ieb-panel">
					<h2><?php esc_html_e( 'Default logo', 'ironeye-booking' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr><th><?php esc_html_e( 'Ironeye logo', 'ironeye-booking' ); ?></th>
							<td class="ieb-media" data-type="image">
								<input type="hidden" name="default_logo_id" class="ieb-media-id" value="<?php echo (int) $logo; ?>">
								<div class="ieb-media-preview"><?php echo $logo ? wp_get_attachment_image( $logo, 'medium' ) : ''; ?></div>
								<button type="button" class="button ieb-media-pick"><?php esc_html_e( 'Choose logo', 'ironeye-booking' ); ?></button>
								<button type="button" class="button-link ieb-media-clear"><?php esc_html_e( 'Remove', 'ironeye-booking' ); ?></button>
								<p class="description"><?php esc_html_e( 'Used on every booking page unless a calendar has its own logo.', 'ironeye-booking' ); ?></p>
							</td></tr>
					</table>
				</div>

				<div class="ieb-panel">
					<h2><?php esc_html_e( 'Plugin updates (GitHub)', 'ironeye-booking' ); ?></h2>
					<p><?php esc_html_e( 'New versions published as GitHub releases appear in Dashboard → Updates and on the Plugins screen. You can also switch on auto-updates for this plugin on the Plugins screen.', 'ironeye-booking' ); ?></p>
					<table class="form-table" role="presentation">
						<tr><th><label for="ieb-repo"><?php esc_html_e( 'GitHub repository', 'ironeye-booking' ); ?></label></th>
							<td><input type="text" id="ieb-repo" class="regular-text code" name="update_repo" value="<?php echo esc_attr( IEB_Updater::repo() ); ?>"></td></tr>
						<tr><th><label for="ieb-token"><?php esc_html_e( 'Access token (private repos)', 'ironeye-booking' ); ?></label></th>
							<td><input type="password" id="ieb-token" class="regular-text code" name="update_token" value="" autocomplete="new-password" placeholder="<?php echo IEB_Crypto::get_option( IEB_Updater::OPT_TOKEN ) ? esc_attr__( '•••••••• (saved – leave blank to keep)', 'ironeye-booking' ) : ''; ?>">
							<label><input type="checkbox" name="update_token_clear" value="1"> <?php esc_html_e( 'Remove saved token', 'ironeye-booking' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only needed if the repository is private: a GitHub fine-grained token with read-only “Contents” access to this one repository. Stored encrypted.', 'ironeye-booking' ); ?></p></td></tr>
						<tr><th><?php esc_html_e( 'Versions', 'ironeye-booking' ); ?></th>
							<td>
								<?php
								echo esc_html( sprintf( /* translators: %s version */ __( 'Installed: %s', 'ironeye-booking' ), IEB_VERSION ) );
								if ( is_array( $release ) && ! empty( $release['version'] ) ) {
									echo ' · ' . esc_html( sprintf( /* translators: %s version */ __( 'Latest on GitHub: %s', 'ironeye-booking' ), $release['version'] ) );
								} elseif ( is_array( $release ) && ! empty( $release['error'] ) ) {
									echo ' · <span class="ieb-error-text">' . esc_html( $release['error'] ) . '</span>';
								}
								?>
								<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ieb_check_updates' ), 'ieb_check_updates' ) ); ?>"><?php esc_html_e( 'Check for updates now', 'ironeye-booking' ); ?></a></p>
							</td></tr>
					</table>
				</div>

				<div class="ieb-panel">
					<h2><?php esc_html_e( 'Email delivery', 'ironeye-booking' ); ?></h2>
					<?php
					$last = (int) get_option( IEB_Reminders::LAST_RUN, 0 );
					$ok   = $last && $last > time() - 15 * MINUTE_IN_SECONDS;
					?>
					<p><strong><?php esc_html_e( 'Reminder emails:', 'ironeye-booking' ); ?></strong>
						<?php
						if ( $ok ) {
							echo '<span class="ieb-ok">●</span> ' . esc_html( sprintf( /* translators: %s time ago */ __( 'the reminder check last ran %s ago.', 'ironeye-booking' ), human_time_diff( $last ) ) );
						} else {
							echo '<span class="ieb-warn">●</span> ' . esc_html( $last ? sprintf( /* translators: %s time ago */ __( 'the reminder check last ran %s ago, so reminders may arrive late.', 'ironeye-booking' ), human_time_diff( $last ) ) : __( 'the reminder check has not run yet.', 'ironeye-booking' ) );
						}
						?>
					</p>
					<p class="description"><?php echo esc_html__( 'Reminders are checked every minute by WordPress’s scheduler, which only runs when someone visits your site. For reminders exactly on time (important for 10-minute reminders), ask your host to add a server cron job that runs every minute, or use a free service such as cron-job.org, calling:', 'ironeye-booking' ); ?></p>
					<div class="ieb-copy"><input type="text" readonly class="large-text code" value="<?php echo esc_attr( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?>" aria-label="<?php esc_attr_e( 'Cron URL', 'ironeye-booking' ); ?>"><button type="button" class="button ieb-copy-btn"><?php esc_html_e( 'Copy', 'ironeye-booking' ); ?></button></div>
					<p><?php esc_html_e( 'Emails are sent with WordPress’s built-in mail function. Many hosts deliver these poorly (or into spam). For reliable delivery install an SMTP plugin such as “WP Mail SMTP” or “FluentSMTP” and connect it to your email provider (Google Workspace, Microsoft 365, SendGrid, Mailgun, Amazon SES, etc.). Every booking records whether each email was sent; failures are shown in Bookings and can be resent.', 'ironeye-booking' ); ?></p>
				</div>

				<div class="ieb-panel">
					<h2><?php esc_html_e( 'Data', 'ironeye-booking' ); ?></h2>
					<label><input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( get_option( 'ieb_delete_on_uninstall' ) ); ?>> <?php esc_html_e( 'Delete all calendars, bookings and settings when the plugin is deleted', 'ironeye-booking' ); ?></label>
				</div>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Save settings.
	 */
	public static function save_settings() {
		self::guard();
		check_admin_referer( 'ieb_save_settings' );
		update_option( 'ieb_default_logo_id', isset( $_POST['default_logo_id'] ) ? absint( $_POST['default_logo_id'] ) : 0 );
		$repo = isset( $_POST['update_repo'] ) ? sanitize_text_field( wp_unslash( $_POST['update_repo'] ) ) : '';
		update_option( IEB_Updater::OPT_REPO, preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ? $repo : IEB_DEFAULT_REPO, false );
		if ( ! empty( $_POST['update_token_clear'] ) ) {
			delete_option( IEB_Updater::OPT_TOKEN );
		} elseif ( ! empty( $_POST['update_token'] ) ) {
			IEB_Crypto::update_option( IEB_Updater::OPT_TOKEN, sanitize_text_field( wp_unslash( $_POST['update_token'] ) ) );
		}
		update_option( 'ieb_delete_on_uninstall', ! empty( $_POST['delete_on_uninstall'] ) ? 1 : 0, false );
		delete_transient( IEB_Updater::CACHE );
		self::redirect( admin_url( 'admin.php?page=ieb-settings' ), 'success', __( 'Settings saved.', 'ironeye-booking' ) );
	}

	/**
	 * Force an update check.
	 */
	public static function check_updates() {
		self::guard();
		check_admin_referer( 'ieb_check_updates' );
		$release = IEB_Updater::latest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		if ( is_wp_error( $release ) ) {
			self::redirect( admin_url( 'admin.php?page=ieb-settings' ), 'error', $release->get_error_message() );
		}
		$newer = version_compare( $release['version'], IEB_VERSION, '>' );
		self::redirect(
			$newer ? self_admin_url( 'update-core.php' ) : admin_url( 'admin.php?page=ieb-settings' ),
			'success',
			$newer ? sprintf( /* translators: %s version */ __( 'Version %s is available.', 'ironeye-booking' ), $release['version'] ) : __( 'You have the latest version.', 'ironeye-booking' )
		);
	}
}

<?php
/**
 * Bookings list table.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Bookings table.
 */
class IEB_Bookings_Table extends WP_List_Table {

	/**
	 * Calendar cache.
	 *
	 * @var array
	 */
	private $cals = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'booking',
				'plural'   => 'bookings',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'name'     => __( 'Visitor', 'ironeye-booking' ),
			'phone'    => __( 'Phone', 'ironeye-booking' ),
			'calendar' => __( 'Calendar / appointment', 'ironeye-booking' ),
			'start'    => __( 'Date & time', 'ironeye-booking' ),
			'location' => __( 'Location', 'ironeye-booking' ),
			'answers'  => __( 'Answers', 'ironeye-booking' ),
			'status'   => __( 'Status', 'ironeye-booking' ),
			'emails'   => __( 'Emails', 'ironeye-booking' ),
		);
	}

	/**
	 * Sortable.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'start' => array( 'start_utc', true ),
			'name'  => array( 'name', false ),
		);
	}

	/**
	 * Filters.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$cur_cal    = isset( $_GET['calendar'] ) ? absint( $_GET['calendar'] ) : 0;
		$cur_status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$cur_when   = isset( $_GET['when'] ) ? sanitize_key( $_GET['when'] ) : '';
		// phpcs:enable
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="ieb-f-cal">' . esc_html__( 'Calendar', 'ironeye-booking' ) . '</label><select name="calendar" id="ieb-f-cal"><option value="0">' . esc_html__( 'All calendars', 'ironeye-booking' ) . '</option>';
		foreach ( IEB_Calendars::all() as $p ) {
			echo '<option value="' . (int) $p->ID . '" ' . selected( $cur_cal, $p->ID, false ) . '>' . esc_html( $p->post_title ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="ieb-f-status">' . esc_html__( 'Status', 'ironeye-booking' ) . '</label><select name="status" id="ieb-f-status"><option value="">' . esc_html__( 'All statuses', 'ironeye-booking' ) . '</option>';
		foreach ( IEB_Bookings::STATUSES as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $cur_status, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '<option value="email_failed" ' . selected( $cur_status, 'email_failed', false ) . '>' . esc_html__( 'Email failed', 'ironeye-booking' ) . '</option>';
		echo '</select>';
		echo '<label class="screen-reader-text" for="ieb-f-when">' . esc_html__( 'When', 'ironeye-booking' ) . '</label><select name="when" id="ieb-f-when">';
		foreach ( array( '' => __( 'All dates', 'ironeye-booking' ), 'upcoming' => __( 'Upcoming', 'ironeye-booking' ), 'past' => __( 'Past', 'ironeye-booking' ) ) as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $cur_when, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		submit_button( __( 'Filter', 'ironeye-booking' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Load items.
	 */
	public function prepare_items() {
		global $wpdb;
		$table = IEB_Install::table( 'bookings' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $_GET['calendar'] ) ) {
			$where[] = 'calendar_id = %d';
			$args[]  = absint( $_GET['calendar'] );
		}
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		if ( 'email_failed' === $status ) {
			$where[] = "( admin_email_status = 'failed' OR visitor_email_status = 'failed' )";
		} elseif ( isset( IEB_Bookings::STATUSES[ $status ] ) ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		$when = isset( $_GET['when'] ) ? sanitize_key( $_GET['when'] ) : '';
		if ( 'upcoming' === $when ) {
			$where[] = 'start_utc >= %s';
			$args[]  = gmdate( 'Y-m-d H:i:s' );
		} elseif ( 'past' === $when ) {
			$where[] = 'start_utc < %s';
			$args[]  = gmdate( 'Y-m-d H:i:s' );
		}
		if ( ! empty( $_REQUEST['s'] ) ) {
			$like    = '%' . $wpdb->esc_like( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) . '%';
			$where[] = '( name LIKE %s OR email LIKE %s OR phone LIKE %s )';
			array_push( $args, $like, $like, $like );
		}
		$orderby = isset( $_GET['orderby'] ) && 'name' === $_GET['orderby'] ? 'name' : 'start_utc';
		$order   = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( $_GET['order'] ) ) ? 'ASC' : 'DESC';
		// phpcs:enable
		$per_page = 25;
		$paged    = $this->get_pagenum();
		$sql_where = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.DirectDatabaseQuery
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql );
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per_page, ( $paged - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable
		$this->items = array();
		foreach ( (array) $rows as $r ) {
			$this->items[] = IEB_Bookings::get( $r['id'] );
		}
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Calendar lookup.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	private function cal( $id ) {
		if ( ! array_key_exists( $id, $this->cals ) ) {
			$this->cals[ $id ] = IEB_Calendars::get( $id );
		}
		return $this->cals[ $id ];
	}

	/**
	 * Name column.
	 *
	 * @param array $b Booking.
	 * @return string
	 */
	protected function column_name( $b ) {
		$url = admin_url( 'admin.php?page=ieb-bookings&booking=' . (int) $b['id'] );
		return '<strong><a href="' . esc_url( $url ) . '">' . esc_html( $b['name'] ) . '</a></strong><br><a href="mailto:' . esc_attr( $b['email'] ) . '">' . esc_html( $b['email'] ) . '</a>'
			. '<div class="row-actions"><a href="' . esc_url( $url ) . '">' . esc_html__( 'View details', 'ironeye-booking' ) . '</a></div>';
	}

	/**
	 * Default columns.
	 *
	 * @param array  $b    Booking.
	 * @param string $col  Column.
	 * @return string
	 */
	protected function column_default( $b, $col ) {
		switch ( $col ) {
			case 'phone':
				return esc_html( $b['phone'] );
			case 'calendar':
				$cal = $this->cal( $b['calendar_id'] );
				return esc_html( $cal ? $cal['name'] : __( '(deleted)', 'ironeye-booking' ) ) . '<br><span class="description">' . esc_html( $b['appointment_name'] ) . '</span>';
			case 'start':
				$cal = $this->cal( $b['calendar_id'] );
				$tz  = $cal ? $cal['timezone'] : wp_timezone_string();
				return esc_html( wp_date( get_option( 'date_format' ), $b['start'], new DateTimeZone( $tz ) ) ) . '<br>'
					. esc_html( wp_date( get_option( 'time_format' ), $b['start'], new DateTimeZone( $tz ) ) . ' (' . $tz . ')' )
					. ( $b['visitor_tz'] && $b['visitor_tz'] !== $tz ? '<br><span class="description">' . esc_html( sprintf( /* translators: 1 time 2 tz */ __( 'Visitor: %1$s %2$s', 'ironeye-booking' ), wp_date( get_option( 'time_format' ), $b['start'], new DateTimeZone( $b['visitor_tz'] ) ), $b['visitor_tz'] ) ) . '</span>' : '' );
			case 'location':
				return wp_kses_post( IEB_Calendars::location_html( $b ) );
			case 'answers':
				$out = array();
				foreach ( $b['answers'] as $a ) {
					$v     = is_array( $a['value'] ) ? implode( ', ', $a['value'] ) : $a['value'];
					$out[] = '<strong>' . esc_html( $a['label'] ) . ':</strong> ' . esc_html( wp_trim_words( $v, 12 ) );
				}
				return $out ? implode( '<br>', $out ) : '—';
			case 'status':
				return IEB_Admin::status_badge( $b['status'] ) . ( $b['error'] ? '<br><span class="ieb-error-text">' . esc_html( wp_trim_words( $b['error'], 12 ) ) . '</span>' : '' );
			case 'emails':
				return esc_html__( 'Visitor:', 'ironeye-booking' ) . ' ' . IEB_Admin::email_badge( $b['visitor_email_status'] ) . '<br>' . esc_html__( 'You:', 'ironeye-booking' ) . ' ' . IEB_Admin::email_badge( $b['admin_email_status'] )
					. self::reminders_text( $b, $this->cal( $b['calendar_id'] ) )
					. ( $b['email_error'] ? '<br><span class="ieb-error-text">' . esc_html( wp_trim_words( $b['email_error'], 14 ) ) . '</span>' : '' );
		}
		return '';
	}

	/**
	 * Compact reminders line.
	 *
	 * @param array      $b   Booking.
	 * @param array|null $cal Calendar.
	 * @return string
	 */
	private static function reminders_text( $b, $cal ) {
		$parts = array();
		foreach ( IEB_Reminders::summary( $b, $cal ) as $r ) {
			$parts[] = esc_html( str_replace( ' before', '', $r[0] ) ) . ' ' . IEB_Admin::email_badge( $r[1] );
		}
		return $parts ? '<br>' . esc_html__( 'Reminders:', 'ironeye-booking' ) . ' ' . implode( ' ', $parts ) : '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No bookings found.', 'ironeye-booking' );
	}
}

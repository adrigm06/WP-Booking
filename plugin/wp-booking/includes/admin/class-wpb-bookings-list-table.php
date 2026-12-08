<?php
/**
 * Bookings list table.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Admin list of bookings.
 *
 * Extending WP_List_Table instead of hand-writing a <table> gives pagination, bulk actions,
 * search, sortable columns and screen options for free, and it looks native because it *is*
 * native: the same class WordPress uses for posts and users.
 */
final class WPB_Bookings_List_Table extends WP_List_Table {

	/**
	 * Repository.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $repo;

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

		$this->repo = new WPB_Booking_Repository();
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'             => '<input type="checkbox" />',
			'customer_name'  => __( 'Customer', 'wp-booking' ),
			'service_name'   => __( 'Service', 'wp-booking' ),
			'resource_name'  => __( 'Resource', 'wp-booking' ),
			'start_at'       => __( 'Starts', 'wp-booking' ),
			'duration'       => __( 'Duration', 'wp-booking' ),
			'status'         => __( 'Status', 'wp-booking' ),
			'amount_cents'   => __( 'Amount', 'wp-booking' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public function get_sortable_columns() {
		return array(
			'start_at'      => array( 'start_at', false ),
			'customer_name' => array( 'customer_name', false ),
			'status'        => array( 'status', false ),
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="booking[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Customer column with row actions.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_customer_name( $item ) {
		$view_url = add_query_arg(
			array(
				'page' => WPB_Admin::SLUG_BOOKINGS,
				'view' => (int) $item['id'],
			),
			admin_url( 'admin.php' )
		);

		$actions = array(
			'view' => sprintf( '<a href="%s">%s</a>', esc_url( $view_url ), esc_html__( 'View', 'wp-booking' ) ),
		);

		$service = new WPB_Booking_Service();

		foreach ( WPB_Booking_Service::transitions() as $from => $targets ) {
			if ( $from !== $item['status'] ) {
				continue;
			}

			foreach ( $targets as $target ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action'  => 'wpb_set_status',
							'booking' => (int) $item['id'],
							'status'  => $target,
						),
						admin_url( 'admin-post.php' )
					),
					'wpb_set_status_' . (int) $item['id']
				);

				$labels = WPB_Booking_Service::status_labels();

				$actions[ 'status_' . $target ] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $url ),
					esc_html( $labels[ $target ] )
				);
			}
		}

		unset( $service );

		return sprintf(
			'<strong><a href="%1$s">%2$s</a></strong><br /><span class="description">%3$s</span>%4$s',
			esc_url( $view_url ),
			esc_html( $item['customer_name'] ),
			esc_html( $item['customer_email'] ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Service name column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_service_name( $item ) {
		return esc_html( $item['service_name'] ? $item['service_name'] : __( '(deleted)', 'wp-booking' ) );
	}

	/**
	 * Resource name column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_resource_name( $item ) {
		return esc_html( $item['resource_name'] ? $item['resource_name'] : __( '(deleted)', 'wp-booking' ) );
	}

	/**
	 * Start column, rendered in the site timezone.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_start_at( $item ) {
		$local = WPB_Datetime::to_local( $item['start_at'], 'Y-m-d H:i' );

		return sprintf(
			'<span title="%s UTC">%s</span>',
			esc_attr( $item['start_at'] ),
			esc_html( $local )
		);
	}

	/**
	 * Duration column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_duration( $item ) {
		$minutes = WPB_Datetime::diff_minutes( $item['start_at'], $item['end_at'] );

		return esc_html( sprintf( '%d min', $minutes ) );
	}

	/**
	 * Status column with a colour-coded badge.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_status( $item ) {
		$labels = WPB_Booking_Service::status_labels();
		$label  = isset( $labels[ $item['status'] ] ) ? $labels[ $item['status'] ] : $item['status'];

		return sprintf(
			'<span class="wpb-badge wpb-badge--%s">%s</span>',
			esc_attr( $item['status'] ),
			esc_html( $label )
		);
	}

	/**
	 * Amount column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_amount_cents( $item ) {
		return esc_html( WPB_Settings::format_amount( $item['amount_cents'] ) );
	}

	/**
	 * Message when there are no bookings.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No bookings yet.', 'wp-booking' );
	}

	/**
	 * Load the current page of rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = 20;
		$paged    = $this->get_pagenum();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		// phpcs:enable

		$result = $this->repo->paginate(
			array(
				'per_page' => $per_page,
				'page'     => $paged,
				'status'   => $status,
				'search'   => $search,
			)
		);

		$this->items = $result['items'];

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Status filter above the table.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	public function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$current = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$labels  = WPB_Booking_Service::status_labels();

		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="wpb-status-filter">' . esc_html__( 'Filter by status', 'wp-booking' ) . '</label>';
		echo '<select name="status" id="wpb-status-filter">';
		echo '<option value="">' . esc_html__( 'All statuses', 'wp-booking' ) . '</option>';

		foreach ( $labels as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $current, $key, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
		submit_button( __( 'Filter', 'wp-booking' ), 'secondary', 'filter_action', false );
		echo '</div>';
	}
}

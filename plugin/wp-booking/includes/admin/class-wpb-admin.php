<?php
/**
 * Admin panel.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the plugin's own admin panel.
 *
 * Screens are registered through the WordPress admin menu API and rendered by plain PHP views.
 * There is no JavaScript build step: the panel is server-rendered, which keeps the plugin
 * installable as a ZIP and debuggable with nothing but the browser.
 */
final class WPB_Admin {

	/**
	 * Main menu slug, also the slug of the Bookings screen.
	 */
	const SLUG_BOOKINGS = 'wpb-bookings';

	/**
	 * Services screen slug.
	 */
	const SLUG_SERVICES = 'wpb-services';

	/**
	 * Resources screen slug.
	 */
	const SLUG_RESOURCES = 'wpb-resources';

	/**
	 * Calendar screen slug.
	 */
	const SLUG_CALENDAR = 'wpb-calendar';

	/**
	 * Settings screen slug.
	 */
	const SLUG_SETTINGS = 'wpb-settings';

	/**
	 * Metrics dashboard slug.
	 */
	const SLUG_METRICS = 'wpb-metrics';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_wpb_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( 'WPB_Calendar', 'enqueue' ) );
	}

	/**
	 * Register the top-level menu and its screens.
	 *
	 * @return void
	 */
	public function register_menu() {
		$capability = WPB_Capabilities::MANAGE;

		add_menu_page(
			__( 'WP Booking', 'wp-booking' ),
			__( 'WP Booking', 'wp-booking' ),
			$capability,
			self::SLUG_BOOKINGS,
			array( $this, 'render_bookings' ),
			'dashicons-calendar-alt',
			26
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Bookings', 'wp-booking' ),
			__( 'Bookings', 'wp-booking' ),
			$capability,
			self::SLUG_BOOKINGS,
			array( $this, 'render_bookings' )
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Dashboard', 'wp-booking' ),
			__( 'Dashboard', 'wp-booking' ),
			$capability,
			self::SLUG_METRICS,
			array( $this, 'render_metrics' )
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Calendar', 'wp-booking' ),
			__( 'Calendar', 'wp-booking' ),
			$capability,
			self::SLUG_CALENDAR,
			array( $this, 'render_calendar' )
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Services', 'wp-booking' ),
			__( 'Services', 'wp-booking' ),
			$capability,
			self::SLUG_SERVICES,
			array( $this, 'render_services' )
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Resources', 'wp-booking' ),
			__( 'Resources', 'wp-booking' ),
			$capability,
			self::SLUG_RESOURCES,
			array( $this, 'render_resources' )
		);

		add_submenu_page(
			self::SLUG_BOOKINGS,
			__( 'Settings', 'wp-booking' ),
			__( 'Settings', 'wp-booking' ),
			'manage_options',
			self::SLUG_SETTINGS,
			array( $this, 'render_settings' )
		);
	}

	/**
	 * Load admin styles only on the plugin screens.
	 *
	 * @param string $hook_suffix Current screen hook.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, 'wpb-' ) ) {
			return;
		}

		wp_enqueue_style(
			'wpb-admin',
			WPB_URL . 'assets/admin.css',
			array(),
			WPB_VERSION
		);
	}

	/**
	 * Bookings screen.
	 *
	 * @return void
	 */
	public function render_bookings() {
		$this->guard();

		$table = new WPB_Bookings_List_Table();
		$table->prepare_items();

		require WPB_PATH . 'includes/admin/views/bookings.php';
	}

	/**
	 * Metrics dashboard.
	 *
	 * @return void
	 */
	public function render_metrics() {
		$this->guard();

		$metrics = new WPB_Metrics();

		require WPB_PATH . 'includes/admin/views/metrics.php';
	}

	/**
	 * Calendar screen.
	 *
	 * @return void
	 */
	public function render_calendar() {
		$this->guard();

		$resource_id = isset( $_GET['resource_id'] ) ? absint( $_GET['resource_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$resources   = ( new WPB_Resource_Repository() )->all( 'active' );

		require WPB_PATH . 'includes/admin/views/calendar.php';
	}

	/**
	 * Services screen.
	 *
	 * @return void
	 */
	public function render_services() {
		$this->guard();

		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$item_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$repo    = new WPB_Service_Repository();

		$item = ( 'edit' === $action && $item_id ) ? $repo->find( $item_id ) : null;

		if ( 'list' === $action ) {
			$items = $repo->all();
		}

		require WPB_PATH . 'includes/admin/views/services.php';
	}

	/**
	 * Resources screen.
	 *
	 * @return void
	 */
	public function render_resources() {
		$this->guard();

		$action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$item_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$repo    = new WPB_Resource_Repository();

		$item = ( 'edit' === $action && $item_id ) ? $repo->find( $item_id ) : null;

		if ( 'list' === $action ) {
			$items = $repo->all();
		}

		require WPB_PATH . 'includes/admin/views/resources.php';
	}

	/**
	 * Settings screen.
	 *
	 * @return void
	 */
	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-booking' ) );
		}

		$settings = WPB_Settings::all();

		require WPB_PATH . 'includes/admin/views/settings.php';
	}

	/**
	 * Persist the settings form.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wp-booking' ) );
		}

		check_admin_referer( 'wpb_save_settings' );

		$input = isset( $_POST['wpb_settings'] ) ? (array) wp_unslash( $_POST['wpb_settings'] ) : array();

		WPB_Settings::update( $input );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::SLUG_SETTINGS,
					'wpb_notice'  => 'updated',
					'wpb_message' => rawurlencode( __( 'Settings saved.', 'wp-booking' ) ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Refuse direct access to a booking screen without the plugin capability.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! WPB_Capabilities::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-booking' ) );
		}
	}
}

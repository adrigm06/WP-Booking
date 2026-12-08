<?php
/**
 * Customer portal.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public, login-free page where a customer manages one booking.
 *
 * The unguessable token in the URL is the credential. That is deliberate: requiring a second
 * check would lock out the anonymous visitor the portal exists for. Every page therefore loads
 * exactly one booking by its token, and nothing on it can reach another one.
 */
final class WPB_Portal {

	/**
	 * Query var that carries the token.
	 */
	const QUERY_VAR = 'wpb_portal_token';

	/**
	 * admin-post action used by the portal forms.
	 */
	const ACTION = 'wpb_portal_action';

	/**
	 * Bookings repository.
	 *
	 * @var WPB_Booking_Repository
	 */
	private $bookings;

	/**
	 * Booking service, the only way the portal writes.
	 *
	 * @var WPB_Booking_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param WPB_Booking_Repository|null $bookings Repository injection.
	 * @param WPB_Booking_Service|null    $service  Service injection.
	 */
	public function __construct( $bookings = null, $service = null ) {
		$this->bookings = $bookings ? $bookings : new WPB_Booking_Repository();
		$this->service  = $service ? $service : new WPB_Booking_Service();
	}

	/**
	 * Register the rewrite rule, the renderer and the form handler.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		/*
		 * Before redirect_canonical (priority 10): the portal owns the request, and a token page
		 * must not be bounced through a canonical redirect built from a 404 query.
		 */
		add_action( 'template_redirect', array( $this, 'maybe_render' ), 1 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_action' ) );
	}

	/**
	 * Rewrite /wpb-portal/<token>/ onto the query var.
	 *
	 * @return void
	 */
	public function add_rewrite_rules() {
		add_rewrite_rule(
			'^wpb-portal/([a-f0-9]{32,64})/?$',
			'index.php?' . self::QUERY_VAR . '=$matches[1]',
			'top'
		);
	}

	/**
	 * Make the token readable with get_query_var().
	 *
	 * @param string[] $vars Public query vars.
	 * @return string[]
	 */
	public function add_query_var( $vars ) {
		if ( ! is_array( $vars ) ) {
			$vars = array();
		}

		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Render the portal when the current request carries a token.
	 *
	 * @return void
	 */
	public function maybe_render() {
		$token = $this->sanitize_token( get_query_var( self::QUERY_VAR ) );

		if ( '' === $token ) {
			return;
		}

		$done = '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner state.
		if ( isset( $_GET['done'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only banner state.
			$done = sanitize_key( $this->sanitize_token( wp_unslash( $_GET['done'] ) ) );
		}

		if ( ! $this->is_valid_token( $token ) ) {
			$this->render( null, $token, $done );

			return;
		}

		$booking = $this->bookings->find_by_token( $token );

		if ( ! $booking || 'cancelled' === $booking['status'] ) {
			$this->render( null, $token, $done );

			return;
		}

		$this->render( $booking, $token, $done );
	}

	/**
	 * Apply a reschedule or a cancellation coming from the portal.
	 *
	 * Reached from admin-post.php, so it exists for logged-out visitors too. The nonce and the
	 * token are the only checks, which is exactly what a token page can require.
	 *
	 * @return void
	 */
	public function handle_action() {
		$token = $this->sanitize_token( isset( $_POST['wpb_portal_token'] ) ? wp_unslash( $_POST['wpb_portal_token'] ) : '' );

		if ( ! $this->is_valid_token( $token ) ) {
			wp_die( esc_html__( 'This booking link is not valid.', 'wp-booking' ), '', array( 'response' => 400 ) );
		}

		$booking = $this->bookings->find_by_token( $token );

		if ( ! $booking ) {
			wp_die( esc_html__( 'This booking does not exist or is no longer available.', 'wp-booking' ), '', array( 'response' => 404 ) );
		}

		$cancel = isset( $_POST['wpb_portal_cancel'] );
		$pay    = isset( $_POST['wpb_portal_pay'] );

		if ( $pay ) {
			check_admin_referer( 'wpb_portal_pay_' . $token );

			$session = ( new WPB_Stripe() )->create_checkout_session( (int) $booking['id'] );

			if ( is_wp_error( $session ) || empty( $session['url'] ) ) {
				wp_safe_redirect( self::url( $token, array( 'done' => 'pay-failed' ) ) );
				exit;
			}

			/*
			 * The Checkout page lives on Stripe's domain, so wp_safe_redirect() would refuse it. The URL
			 * comes from Stripe's own API response, not from the request, and it is escaped before use.
			 */
			wp_redirect( esc_url_raw( $session['url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external payment provider.
			exit;
		}

		if ( $cancel ) {
			check_admin_referer( 'wpb_portal_cancel_' . $token );

			$result = $this->service->change_status( (int) $booking['id'], 'cancelled', 'customer' );
			$done   = is_wp_error( $result ) ? 'cancel-failed' : 'cancelled';
		} else {
			check_admin_referer( 'wpb_portal_reschedule_' . $token );

			$start  = isset( $_POST['wpb_portal_start'] ) ? sanitize_text_field( wp_unslash( $_POST['wpb_portal_start'] ) ) : '';
			$result = $this->service->reschedule( (int) $booking['id'], $start, 'customer' );
			$done   = is_wp_error( $result ) ? 'reschedule-failed' : 'rescheduled';
		}

		wp_safe_redirect( self::url( $token, array( 'done' => $done ) ) );
		exit;
	}

	/**
	 * Public URL of a booking portal.
	 *
	 * Falls back to the query var form on sites that keep plain permalinks, so a link in an
	 * email keeps working whatever the site's permalink setting is.
	 *
	 * @param string              $token Booking token.
	 * @param array<string,mixed> $args  Extra query arguments.
	 * @return string
	 */
	public static function url( $token, array $args = array() ) {
		$token = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $token ) );

		if ( '' === $token ) {
			return home_url( '/' );
		}

		if ( get_option( 'permalink_structure' ) ) {
			$url = home_url( user_trailingslashit( 'wpb-portal/' . $token ) );
		} else {
			$url = add_query_arg( self::QUERY_VAR, $token, home_url( '/' ) );
		}

		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/**
	 * Render the portal template and stop the request.
	 *
	 * @param array<string,mixed>|null $booking Booking row, null when it cannot be shown.
	 * @param string                   $token   Token from the URL.
	 * @param string                   $done    Banner key from the redirect.
	 * @return void
	 */
	private function render( $booking, $token, $done ) {
		$not_found = ! is_array( $booking );

		if ( $not_found ) {
			status_header( 404 );

			if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ) {
				$GLOBALS['wp_query']->set_404();
			}
		} else {
			status_header( 200 );

			if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ) {
				$GLOBALS['wp_query']->is_404 = false;
			}
		}

		nocache_headers();

		wp_enqueue_style( 'wpb-portal', WPB_URL . 'assets/portal.css', array(), WPB_VERSION );

		$business_name = (string) WPB_Settings::get( 'business_name' );

		if ( '' === $business_name ) {
			$business_name = get_bloginfo( 'name' );
		}

		$service_name  = '';
		$resource_name = '';

		if ( ! $not_found ) {
			$service       = ( new WPB_Service_Repository() )->find( $booking['service_id'] );
			$resource      = ( new WPB_Resource_Repository() )->find( $booking['resource_id'] );
			$service_name  = $service ? $service['name'] : '';
			$resource_name = $resource ? $resource['name'] : '';
		}

		if ( function_exists( 'get_header' ) ) {
			get_header();
		}

		require WPB_PATH . 'includes/views/portal/portal.php';

		if ( function_exists( 'get_footer' ) ) {
			get_footer();
		}

		exit;
	}

	/**
	 * Normalise a token coming from the URL or a form.
	 *
	 * @param mixed $value Raw value.
	 * @return string Lowercase hex token or empty string.
	 */
	private function sanitize_token( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}

		return strtolower( trim( $value ) );
	}

	/**
	 * Whether a normalised value has the shape of a booking token.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	private function is_valid_token( $token ) {
		return 1 === preg_match( '/^[a-f0-9]{32,64}$/', $token );
	}
}

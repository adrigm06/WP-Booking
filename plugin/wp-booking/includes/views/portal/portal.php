<?php
/**
 * Portal template.
 *
 * Rendered by WPB_Portal::render() after the theme header, so this file only draws the card.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed>|null $booking       Booking row, null when the token cannot be shown.
 * @var string                   $token         Token from the URL.
 * @var string                   $done          Banner key: rescheduled, cancelled, cancel-failed, reschedule-failed.
 * @var bool                     $not_found     True when the answer is a 404 page.
 * @var string                   $business_name Business name.
 * @var string                   $service_name  Service name.
 * @var string                   $resource_name Resource name.
 */

defined( 'ABSPATH' ) || exit;

$wpb_banners = array(
	'rescheduled'       => array( 'ok', __( 'Your booking has been rescheduled.', 'wp-booking' ) ),
	'cancelled'         => array( 'ok', __( 'Your booking has been cancelled.', 'wp-booking' ) ),
	'cancel-failed'     => array( 'error', __( 'The booking could not be cancelled. Please try again.', 'wp-booking' ) ),
	'pay-failed'        => array( 'error', __( 'The payment could not be started. Please try again.', 'wp-booking' ) ),
	'paid'              => array( 'ok', __( 'Payment received. Your booking is confirmed.', 'wp-booking' ) ),
	'reschedule-failed' => array( 'error', __( 'The booking could not be rescheduled. Please choose another time.', 'wp-booking' ) ),
);

$wpb_labels    = WPB_Booking_Service::status_labels();
$wpb_can_edit  = ! $not_found && in_array( $booking['status'], WPB_Booking_Repository::blocking_statuses(), true );
$wpb_status    = $not_found ? '' : ( isset( $wpb_labels[ $booking['status'] ] ) ? $wpb_labels[ $booking['status'] ] : $booking['status'] );
$wpb_when      = $not_found ? '' : WPB_Datetime::to_local( $booking['start_at'] ) . ' - ' . WPB_Datetime::to_local( $booking['end_at'], 'H:i' ) . ' (' . wp_timezone_string() . ')';
?>
<div class="wpb-portal">
	<div class="wpb-portal__card">
		<p class="wpb-portal__brand"><?php echo esc_html( $business_name ); ?></p>
		<h1 class="wpb-portal__title"><?php esc_html_e( 'Manage your booking', 'wp-booking' ); ?></h1>

		<?php if ( isset( $wpb_banners[ $done ] ) ) : ?>
			<p class="wpb-portal__banner wpb-portal__banner--<?php echo esc_attr( $wpb_banners[ $done ][0] ); ?>" role="<?php echo esc_attr( 'ok' === $wpb_banners[ $done ][0] ? 'status' : 'alert' ); ?>">
				<?php echo esc_html( $wpb_banners[ $done ][1] ); ?>
			</p>
		<?php endif; ?>

		<?php if ( $not_found ) : ?>
			<p><?php esc_html_e( 'This booking does not exist or is no longer available. If you need help, please contact the business.', 'wp-booking' ); ?></p>
		<?php else : ?>
			<dl class="wpb-portal__summary">
				<dt><?php esc_html_e( 'Service', 'wp-booking' ); ?></dt>
				<dd><?php echo esc_html( $service_name ); ?></dd>

				<dt><?php esc_html_e( 'Resource', 'wp-booking' ); ?></dt>
				<dd><?php echo esc_html( $resource_name ); ?></dd>

				<dt><?php esc_html_e( 'Date and time', 'wp-booking' ); ?></dt>
				<dd><?php echo esc_html( $wpb_when ); ?></dd>

				<dt><?php esc_html_e( 'Status', 'wp-booking' ); ?></dt>
				<dd><?php echo esc_html( $wpb_status ); ?></dd>
			</dl>

			<?php if ( $wpb_can_edit ) : ?>
				<?php
				$wpb_stripe  = new WPB_Stripe();
				$wpb_payable = $wpb_stripe->is_enabled()
					&& (int) $booking['amount_cents'] > 0
					&& 'paid' !== $booking['payment_status'];
				?>

				<?php if ( $wpb_payable ) : ?>
					<h2><?php esc_html_e( 'Payment', 'wp-booking' ); ?></h2>
					<form class="wpb-portal__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( WPB_Portal::ACTION ); ?>" />
						<input type="hidden" name="wpb_portal_token" value="<?php echo esc_attr( $token ); ?>" />
						<?php wp_nonce_field( 'wpb_portal_pay_' . $token ); ?>

						<p class="wpb-portal__amount">
							<?php
							printf(
								/* translators: %s: amount to pay. */
								esc_html__( 'Amount due: %s', 'wp-booking' ),
								esc_html( WPB_Settings::format_amount( $booking['amount_cents'] ) )
							);
							?>
						</p>

						<button class="wpb-portal__button" type="submit" name="wpb_portal_pay" value="1">
							<?php esc_html_e( 'Pay now', 'wp-booking' ); ?>
						</button>
					</form>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Reschedule', 'wp-booking' ); ?></h2>
				<form class="wpb-portal__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( WPB_Portal::ACTION ); ?>" />
					<input type="hidden" name="wpb_portal_token" value="<?php echo esc_attr( $token ); ?>" />
					<?php wp_nonce_field( 'wpb_portal_reschedule_' . $token ); ?>

					<label for="wpb-portal-start"><?php esc_html_e( 'New date and time', 'wp-booking' ); ?></label>
					<input type="datetime-local" id="wpb-portal-start" name="wpb_portal_start" value="<?php echo esc_attr( WPB_Datetime::to_input( $booking['start_at'] ) ); ?>" required />
					<button class="wpb-portal__button" type="submit" name="wpb_portal_reschedule" value="1"><?php esc_html_e( 'Reschedule', 'wp-booking' ); ?></button>
				</form>

				<h2><?php esc_html_e( 'Cancel', 'wp-booking' ); ?></h2>
				<form class="wpb-portal__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( WPB_Portal::ACTION ); ?>" />
					<input type="hidden" name="wpb_portal_token" value="<?php echo esc_attr( $token ); ?>" />
					<?php wp_nonce_field( 'wpb_portal_cancel_' . $token ); ?>

					<button class="wpb-portal__button wpb-portal__button--secondary" type="submit" name="wpb_portal_cancel" value="1"><?php esc_html_e( 'Cancel this booking', 'wp-booking' ); ?></button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'This booking can no longer be changed. Please contact the business if you need help.', 'wp-booking' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>

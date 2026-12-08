<?php
/**
 * Email: new booking for the staff.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed> $booking   Booking row, with service_name and resource_name.
 * @var string              $title     Heading, provided by WPB_Mailer::title().
 * @var string              $admin_url Link to the bookings screen.
 * @var WPB_Mailer          $this      Mailer instance that included this template.
 */

defined( 'ABSPATH' ) || exit;

$wpb_lines  = '<p style="margin:0 0 12px;">';
$wpb_lines .= sprintf(
	/* translators: 1: customer name, 2: customer email. */
	esc_html__( '%1$s (%2$s) created a booking.', 'wp-booking' ),
	esc_html( $booking['customer_name'] ),
	esc_html( $booking['customer_email'] )
);
$wpb_lines .= '</p>';

if ( ! empty( $booking['customer_phone'] ) ) {
	$wpb_lines .= '<p style="margin:0 0 12px;">';
	$wpb_lines .= sprintf(
		/* translators: %s: customer phone number. */
		esc_html__( 'Phone: %s', 'wp-booking' ),
		esc_html( $booking['customer_phone'] )
	);
	$wpb_lines .= '</p>';
}

if ( ! empty( $admin_url ) ) {
	$wpb_lines .= '<p style="margin:0 0 12px;"><a href="' . esc_url( $admin_url ) . '">' . esc_html__( 'Open the bookings screen', 'wp-booking' ) . '</a></p>';
}

echo $this->wrap( $title, $wpb_lines, $booking ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrap() escapes every value it prints.

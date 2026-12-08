<?php
/**
 * Email: booking received.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed> $booking    Booking row, with service_name and resource_name.
 * @var string              $title      Heading, provided by WPB_Mailer::title().
 * @var string              $portal_url Portal URL, empty when the booking has no token.
 * @var WPB_Mailer          $this       Mailer instance that included this template.
 */

defined( 'ABSPATH' ) || exit;

$wpb_lines  = '<p style="margin:0 0 12px;">';
$wpb_lines .= sprintf(
	/* translators: %s: customer name. */
	esc_html__( 'Hello %s, thank you for your booking. The details are below.', 'wp-booking' ),
	esc_html( $booking['customer_name'] )
);
$wpb_lines .= '</p>';

if ( ! empty( $portal_url ) ) {
	$wpb_lines .= '<p style="margin:0 0 12px;">';
	$wpb_lines .= sprintf(
		/* translators: %s: link to the booking portal. */
		esc_html__( 'You can view, reschedule or cancel it here: %s', 'wp-booking' ),
		'<a href="' . esc_url( $portal_url ) . '">' . esc_html__( 'Manage my booking', 'wp-booking' ) . '</a>'
	);
	$wpb_lines .= '</p>';
}

echo $this->wrap( $title, $wpb_lines, $booking ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrap() escapes every value it prints.

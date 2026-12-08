<?php
/**
 * Email: appointment reminder.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed> $booking     Booking row, with service_name and resource_name.
 * @var string              $title       Heading, provided by WPB_Mailer::title().
 * @var string              $local_start Appointment start in the site timezone, human formatted.
 * @var string              $portal_url  Portal URL, empty when the booking has no token.
 * @var WPB_Mailer          $this        Mailer instance that included this template.
 */

defined( 'ABSPATH' ) || exit;

$wpb_local_start = isset( $local_start ) ? (string) $local_start : '';

$wpb_lines  = '<p style="margin:0 0 12px;">' . esc_html__( 'This is a reminder for your upcoming appointment:', 'wp-booking' ) . '</p>';
$wpb_lines .= '<p style="margin:0 0 12px;font-size:17px;font-weight:600;">' . esc_html( $wpb_local_start ) . '</p>';
$wpb_lines .= '<p style="margin:0 0 12px;">' . esc_html__( 'If you cannot attend, please reschedule or cancel as soon as possible.', 'wp-booking' ) . '</p>';

if ( ! empty( $portal_url ) ) {
	$wpb_lines .= '<p style="margin:0 0 12px;">';
	$wpb_lines .= sprintf(
		/* translators: %s: link to the booking portal. */
		esc_html__( 'Manage your booking here: %s', 'wp-booking' ),
		'<a href="' . esc_url( $portal_url ) . '">' . esc_html__( 'Manage my booking', 'wp-booking' ) . '</a>'
	);
	$wpb_lines .= '</p>';
}

echo $this->wrap( $title, $wpb_lines, $booking ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrap() escapes every value it prints.

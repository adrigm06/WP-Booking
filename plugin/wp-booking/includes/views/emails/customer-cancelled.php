<?php
/**
 * Email: booking cancelled.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed> $booking       Booking row, with service_name and resource_name.
 * @var string              $title         Heading, provided by WPB_Mailer::title().
 * @var string              $business_name Business name.
 * @var WPB_Mailer          $this          Mailer instance that included this template.
 */

defined( 'ABSPATH' ) || exit;

$wpb_lines  = '<p style="margin:0 0 12px;">' . esc_html__( 'Your booking has been cancelled. The details of the cancelled appointment are below.', 'wp-booking' ) . '</p>';

if ( ! empty( $business_name ) ) {
	$wpb_lines .= '<p style="margin:0 0 12px;">';
	$wpb_lines .= sprintf(
		/* translators: %s: business name. */
		esc_html__( 'If you did not expect this, please contact %s.', 'wp-booking' ),
		esc_html( $business_name )
	);
	$wpb_lines .= '</p>';
}

echo $this->wrap( $title, $wpb_lines, $booking ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrap() escapes every value it prints.

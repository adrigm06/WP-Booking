<?php
/**
 * Admin notice partial.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only notice.
$wpb_notice  = isset( $_GET['wpb_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpb_notice'] ) ) : '';
$wpb_message = isset( $_GET['wpb_message'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['wpb_message'] ) ) ) : '';
// phpcs:enable

if ( ! $wpb_notice || ! $wpb_message ) {
	return;
}

$wpb_class = ( 'error' === $wpb_notice ) ? 'notice-error' : 'notice-success';

printf(
	'<div class="notice %s is-dismissible"><p>%s</p></div>',
	esc_attr( $wpb_class ),
	esc_html( $wpb_message )
);

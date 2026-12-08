<?php
/**
 * Calendar screen.
 *
 * Server-rendered shell only. The FullCalendar instance is loaded by a later task; this view
 * publishes the REST endpoint the script will read, so the URL is built once by PHP with the
 * site's own permalink settings instead of being guessed in JavaScript.
 *
 * @package WP_Booking
 *
 * @var int                            $resource_id Selected resource, 0 for all.
 * @var array<int,array<string,mixed>> $resources   Active resources.
 */

defined( 'ABSPATH' ) || exit;

$wpb_events_url = rest_url( 'wp-booking/v1/calendar' );

if ( $resource_id ) {
	$wpb_events_url = add_query_arg( array( 'resource_id' => $resource_id ), $wpb_events_url );
}
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Calendar', 'wp-booking' ); ?></h1>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wpb-actions">
		<input type="hidden" name="page" value="<?php echo esc_attr( WPB_Admin::SLUG_CALENDAR ); ?>" />
		<label for="wpb-calendar-resource"><?php esc_html_e( 'Resource', 'wp-booking' ); ?></label>
		<select name="resource_id" id="wpb-calendar-resource">
			<option value="0"><?php esc_html_e( 'All resources', 'wp-booking' ); ?></option>
			<?php foreach ( $resources as $wpb_resource ) : ?>
				<option value="<?php echo (int) $wpb_resource['id']; ?>" <?php selected( $resource_id, (int) $wpb_resource['id'] ); ?>>
					<?php echo esc_html( $wpb_resource['name'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wp-booking' ); ?></button>
	</form>

	<p class="description">
		<?php esc_html_e( 'The calendar loads its bookings and blocks from this site\'s REST API.', 'wp-booking' ); ?>
		<code><?php echo esc_html( $wpb_events_url ); ?></code>
	</p>

	<div
		id="wpb-calendar"
		data-resource="<?php echo esc_attr( (int) $resource_id ); ?>"
		data-events-url="<?php echo esc_url( $wpb_events_url ); ?>"
	></div>

	<noscript>
		<p class="description">
			<?php esc_html_e( 'The calendar needs JavaScript. The same data is served by the REST API as JSON.', 'wp-booking' ); ?>
		</p>
	</noscript>
</div>

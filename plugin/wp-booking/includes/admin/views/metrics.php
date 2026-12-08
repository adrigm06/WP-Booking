<?php
/**
 * Metrics screen.
 *
 * The screen only reads: one period filter, a summary, two breakdown tables, the occupancy line
 * and the next appointments. Every number comes from WPB_Metrics, so this file contains no SQL
 * and no arithmetic beyond formatting.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/*
 * Screen slug written into the filter form. The menu entry is registered by WPB_Admin with the
 * same slug; the view keeps it as a local because the constant belongs to the menu owner.
 */
$wpb_slug = 'wpb-metrics';

$wpb_month_start = WPB_Datetime::to_local( WPB_Datetime::now_utc(), 'Y-m-01' );
$wpb_month_end   = WPB_Datetime::to_local( WPB_Datetime::now_utc(), 'Y-m-t' );

/*
 * A date from the query string is accepted only when it is a real Y-m-d date. The format
 * round-trip matters: createFromFormat() silently turns 2026-02-31 into March, so the value is
 * compared back with its own formatted form.
 */
$wpb_parse_date = function ( $value, $fallback ) {
	$value = is_string( $value ) ? trim( $value ) : '';

	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
		return $fallback;
	}

	$date = DateTimeImmutable::createFromFormat( 'Y-m-d', $value );

	if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
		return $fallback;
	}

	return $value;
};

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only period filter.
$wpb_from_input = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only period filter.
$wpb_to_input = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';

$wpb_from_local = $wpb_parse_date( $wpb_from_input, $wpb_month_start );
$wpb_to_local   = $wpb_parse_date( $wpb_to_input, $wpb_month_end );

if ( $wpb_from_local > $wpb_to_local ) {
	$wpb_swap       = $wpb_from_local;
	$wpb_from_local = $wpb_to_local;
	$wpb_to_local   = $wpb_swap;
}

/*
 * The database stores UTC and the filter is filled in site time, so both ends are converted here
 * instead of in the query. The end of the range is 23:59:59 so the last day is inclusive.
 */
$wpb_from_utc = (string) WPB_Datetime::to_utc( $wpb_from_local . ' 00:00:00' );
$wpb_to_utc   = (string) WPB_Datetime::to_utc( $wpb_to_local . ' 23:59:59' );

$wpb_metrics     = new WPB_Metrics();
$wpb_summary     = $wpb_metrics->summary( $wpb_from_utc, $wpb_to_utc );
$wpb_by_resource = $wpb_metrics->by_resource( $wpb_from_utc, $wpb_to_utc );
$wpb_by_service  = $wpb_metrics->by_service( $wpb_from_utc, $wpb_to_utc );
$wpb_occupancy   = $wpb_metrics->occupancy( $wpb_from_utc, $wpb_to_utc );
$wpb_upcoming    = $wpb_metrics->upcoming( 5 );

$wpb_status_labels = WPB_Booking_Service::status_labels();

$wpb_total_bookings = (int) $wpb_summary['bookings_total'];

$wpb_format_hours = static function ( $minutes ) {
	return number_format_i18n( (int) $minutes / 60, 1 );
};
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'WP Booking', 'wp-booking' ); ?></h1>
	<p class="description">
		<?php esc_html_e( 'Occupancy, revenue and no-show rate for the selected period.', 'wp-booking' ); ?>
	</p>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wpb-actions">
		<input type="hidden" name="page" value="<?php echo esc_attr( $wpb_slug ); ?>" />
		<label for="wpb-metrics-from"><?php esc_html_e( 'From', 'wp-booking' ); ?></label>
		<input type="date" id="wpb-metrics-from" name="from" value="<?php echo esc_attr( $wpb_from_local ); ?>" />
		<label for="wpb-metrics-to"><?php esc_html_e( 'To', 'wp-booking' ); ?></label>
		<input type="date" id="wpb-metrics-to" name="to" value="<?php echo esc_attr( $wpb_to_local ); ?>" />
		<button type="submit" class="button"><?php esc_html_e( 'Apply', 'wp-booking' ); ?></button>
	</form>

	<p class="description">
		<?php
		printf(
			/* translators: %s: site timezone, for example Europe/Madrid. */
			esc_html__( 'Dates are read in the site timezone (%s) and booked minutes only count appointments that were not cancelled.', 'wp-booking' ),
			esc_html( wp_timezone_string() )
		);
		?>
	</p>

	<div class="wpb-metrics" style="display: flex; flex-wrap: wrap; gap: 16px;">
		<div class="wpb-card" style="flex: 1 1 200px; margin: 0;">
			<h2><?php esc_html_e( 'Total bookings', 'wp-booking' ); ?></h2>
			<p style="font-size: 28px; line-height: 1.2; margin: 0 0 8px;">
				<?php echo esc_html( number_format_i18n( $wpb_total_bookings ) ); ?>
			</p>
			<span class="wpb-badge wpb-badge--pending">
				<?php
				printf(
					/* translators: %s: number of pending bookings. */
					esc_html__( '%s pending', 'wp-booking' ),
					esc_html( number_format_i18n( (int) $wpb_summary['pending'] ) )
				);
				?>
			</span>
		</div>

		<div class="wpb-card" style="flex: 1 1 200px; margin: 0;">
			<h2><?php esc_html_e( 'Revenue', 'wp-booking' ); ?></h2>
			<p style="font-size: 28px; line-height: 1.2; margin: 0 0 8px;">
				<?php echo esc_html( WPB_Settings::format_amount( (int) $wpb_summary['revenue_cents'] ) ); ?>
			</p>
			<span class="wpb-badge wpb-badge--completed">
				<?php
				printf(
					/* translators: %s: number of completed bookings. */
					esc_html__( '%s completed', 'wp-booking' ),
					esc_html( number_format_i18n( (int) $wpb_summary['completed'] ) )
				);
				?>
			</span>
		</div>

		<div class="wpb-card" style="flex: 1 1 200px; margin: 0;">
			<h2><?php esc_html_e( 'No-show rate', 'wp-booking' ); ?></h2>
			<p style="font-size: 28px; line-height: 1.2; margin: 0 0 8px;">
				<?php echo esc_html( number_format_i18n( (float) $wpb_summary['no_show_rate'], 1 ) . '%' ); ?>
			</p>
			<span class="wpb-badge wpb-badge--no_show">
				<?php
				printf(
					/* translators: %s: number of no-show bookings. */
					esc_html__( '%s no-shows', 'wp-booking' ),
					esc_html( number_format_i18n( (int) $wpb_summary['no_show'] ) )
				);
				?>
			</span>
		</div>

		<div class="wpb-card" style="flex: 1 1 200px; margin: 0;">
			<h2><?php esc_html_e( 'Cancellation rate', 'wp-booking' ); ?></h2>
			<p style="font-size: 28px; line-height: 1.2; margin: 0 0 8px;">
				<?php echo esc_html( number_format_i18n( (float) $wpb_summary['cancellation_rate'], 1 ) . '%' ); ?>
			</p>
			<span class="wpb-badge wpb-badge--cancelled">
				<?php
				printf(
					/* translators: %s: number of cancelled bookings. */
					esc_html__( '%s cancelled', 'wp-booking' ),
					esc_html( number_format_i18n( (int) $wpb_summary['cancelled'] ) )
				);
				?>
			</span>
		</div>
	</div>

	<div class="wpb-card">
		<h2><?php esc_html_e( 'By resource', 'wp-booking' ); ?></h2>

		<table class="widefat striped wpb-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Resource', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Bookings', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Booked hours', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Revenue', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'No-shows', 'wp-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $wpb_by_resource ) ) : ?>
					<tr>
						<td colspan="5"><?php esc_html_e( 'No bookings per resource in this period.', 'wp-booking' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $wpb_by_resource as $wpb_row ) : ?>
						<tr>
							<td>
								<?php
								echo esc_html(
									'' !== $wpb_row['resource_name']
										? $wpb_row['resource_name']
										: __( '(deleted)', 'wp-booking' )
								);
								?>
							</td>
							<td><?php echo esc_html( number_format_i18n( (int) $wpb_row['bookings'] ) ); ?></td>
							<td><?php echo esc_html( $wpb_format_hours( (int) $wpb_row['minutes'] ) ); ?></td>
							<td><?php echo esc_html( WPB_Settings::format_amount( (int) $wpb_row['revenue_cents'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) $wpb_row['no_shows'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>

	<div class="wpb-card">
		<h2><?php esc_html_e( 'By service', 'wp-booking' ); ?></h2>

		<table class="widefat striped wpb-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Service', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Bookings', 'wp-booking' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Revenue', 'wp-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $wpb_by_service ) ) : ?>
					<tr>
						<td colspan="3"><?php esc_html_e( 'No bookings per service in this period.', 'wp-booking' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $wpb_by_service as $wpb_row ) : ?>
						<tr>
							<td>
								<?php
								echo esc_html(
									'' !== $wpb_row['service_name']
										? $wpb_row['service_name']
										: __( '(deleted)', 'wp-booking' )
								);
								?>
							</td>
							<td><?php echo esc_html( number_format_i18n( (int) $wpb_row['bookings'] ) ); ?></td>
							<td><?php echo esc_html( WPB_Settings::format_amount( (int) $wpb_row['revenue_cents'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>

	<div class="wpb-card">
		<h2><?php esc_html_e( 'Occupancy', 'wp-booking' ); ?></h2>

		<p>
			<?php
			printf(
				/* translators: 1: booked hours, 2: open hours, 3: occupancy percentage. */
				esc_html__( '%1$s of %2$s open hours booked (%3$s%%).', 'wp-booking' ),
				esc_html( $wpb_format_hours( (int) $wpb_occupancy['booked_minutes'] ) ),
				esc_html( $wpb_format_hours( (int) $wpb_occupancy['open_minutes'] ) ),
				esc_html( number_format_i18n( (float) $wpb_occupancy['percentage'], 1 ) )
			);
			?>
		</p>

		<p class="description">
			<?php
			printf(
				/* translators: 1: booked minutes, 2: open minutes. */
				esc_html__( 'Booked minutes: %1$s. Open minutes: %2$s, computed from the weekly schedule of the resources multiplied by the whole weeks in the period.', 'wp-booking' ),
				esc_html( number_format_i18n( (int) $wpb_occupancy['booked_minutes'] ) ),
				esc_html( number_format_i18n( (int) $wpb_occupancy['open_minutes'] ) )
			);
			?>
		</p>

		<?php if ( 0 === (int) $wpb_occupancy['open_minutes'] ) : ?>
			<p class="description">
				<?php esc_html_e( 'No weekly schedule is configured yet, so there are no open minutes to compare against.', 'wp-booking' ); ?>
			</p>
		<?php endif; ?>
	</div>

	<div class="wpb-card">
		<h2><?php esc_html_e( 'Next appointments', 'wp-booking' ); ?></h2>

		<?php if ( empty( $wpb_upcoming ) ) : ?>
			<p class="description"><?php esc_html_e( 'No upcoming appointments.', 'wp-booking' ); ?></p>
		<?php else : ?>
			<ul class="wpb-timeline">
				<?php foreach ( $wpb_upcoming as $wpb_booking ) : ?>
					<?php
					$wpb_booking_id = isset( $wpb_booking['id'] ) ? (int) $wpb_booking['id'] : 0;
					$wpb_status     = isset( $wpb_booking['status'] ) ? (string) $wpb_booking['status'] : '';
					$wpb_url        = add_query_arg(
						array(
							'page' => WPB_Admin::SLUG_BOOKINGS,
							'view' => $wpb_booking_id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<li>
						<a href="<?php echo esc_url( $wpb_url ); ?>">
							<span class="wpb-timeline__time"><?php echo esc_html( WPB_Datetime::to_local( $wpb_booking['start_at'], 'Y-m-d H:i' ) ); ?></span>
							<span class="wpb-timeline__text">
								<?php echo esc_html( isset( $wpb_booking['customer_name'] ) ? $wpb_booking['customer_name'] : '' ); ?>
							</span>
						</a>
						<span class="wpb-timeline__text">
							—
							<?php
							echo esc_html(
								isset( $wpb_booking['service_name'] ) && null !== $wpb_booking['service_name'] && '' !== $wpb_booking['service_name']
									? $wpb_booking['service_name']
									: __( '(deleted)', 'wp-booking' )
							);
							?>
							·
							<?php
							echo esc_html(
								isset( $wpb_booking['resource_name'] ) && null !== $wpb_booking['resource_name'] && '' !== $wpb_booking['resource_name']
									? $wpb_booking['resource_name']
									: __( '(deleted)', 'wp-booking' )
							);
							?>
						</span>
						<span class="wpb-badge wpb-badge--<?php echo esc_attr( $wpb_status ); ?>">
							<?php
							echo esc_html(
								isset( $wpb_status_labels[ $wpb_status ] )
									? $wpb_status_labels[ $wpb_status ]
									: $wpb_status
							);
							?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</div>
</div>

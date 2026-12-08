<?php
/**
 * Bookings screen.
 *
 * @package WP_Booking
 *
 * @var WPB_Bookings_List_Table $table Prepared list table.
 */

defined( 'ABSPATH' ) || exit;

$wpb_service  = new WPB_Booking_Service();
$wpb_services = ( new WPB_Service_Repository() )->all( 'active' );
$wpb_resources = ( new WPB_Resource_Repository() )->all( 'active' );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch.
$wpb_view_id = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0;
$wpb_booking = $wpb_view_id ? ( new WPB_Booking_Repository() )->find( $wpb_view_id ) : null;
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Bookings', 'wp-booking' ); ?></h1>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<?php if ( $wpb_booking ) : ?>
		<?php
		$wpb_events = ( new WPB_Booking_Repository() )->events( $wpb_booking['id'] );
		$wpb_labels = WPB_Booking_Service::status_labels();
		$wpb_days   = array(
			'pending'   => __( 'Pending', 'wp-booking' ),
			'confirmed' => __( 'Confirmed', 'wp-booking' ),
		);
		?>
		<div class="wpb-card">
			<h2>
				<?php
				printf(
					/* translators: %d: booking id. */
					esc_html__( 'Booking #%d', 'wp-booking' ),
					(int) $wpb_booking['id']
				);
				?>
			</h2>

			<table class="widefat striped wpb-detail">
				<tbody>
					<tr>
						<th><?php esc_html_e( 'Customer', 'wp-booking' ); ?></th>
						<td>
							<strong><?php echo esc_html( $wpb_booking['customer_name'] ); ?></strong><br />
							<a href="mailto:<?php echo esc_attr( $wpb_booking['customer_email'] ); ?>"><?php echo esc_html( $wpb_booking['customer_email'] ); ?></a>
							<?php if ( $wpb_booking['customer_phone'] ) : ?>
								<br /><?php echo esc_html( $wpb_booking['customer_phone'] ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'When', 'wp-booking' ); ?></th>
						<td>
							<?php
							echo esc_html(
								sprintf(
									'%s → %s',
									WPB_Datetime::to_local( $wpb_booking['start_at'], 'Y-m-d H:i' ),
									WPB_Datetime::to_local( $wpb_booking['end_at'], 'H:i' )
								)
							);
							?>
							<br /><span class="description"><?php echo esc_html( wp_timezone_string() ); ?></span>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Status', 'wp-booking' ); ?></th>
						<td>
							<span class="wpb-badge wpb-badge--<?php echo esc_attr( $wpb_booking['status'] ); ?>">
								<?php echo esc_html( $wpb_labels[ $wpb_booking['status'] ] ); ?>
							</span>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Amount', 'wp-booking' ); ?></th>
						<td><?php echo esc_html( WPB_Settings::format_amount( $wpb_booking['amount_cents'] ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Notes', 'wp-booking' ); ?></th>
						<td><?php echo $wpb_booking['notes'] ? wp_kses_post( $wpb_booking['notes'] ) : '—'; ?></td>
					</tr>
				</tbody>
			</table>

			<?php
			$wpb_transitions = WPB_Booking_Service::transitions();
			$wpb_allowed     = isset( $wpb_transitions[ $wpb_booking['status'] ] ) ? $wpb_transitions[ $wpb_booking['status'] ] : array();
			?>

			<?php if ( $wpb_allowed ) : ?>
				<p class="wpb-actions">
					<?php if ( ( new WPB_Stripe() )->is_enabled() && (int) $wpb_booking['amount_cents'] > 0 && 'paid' !== $wpb_booking['payment_status'] ) : ?>
						<a class="button button-primary" href="<?php
							echo esc_url(
								wp_nonce_url(
									add_query_arg(
										array(
											'action' => 'wpb_start_payment',
											'id'     => (int) $wpb_booking['id'],
										),
										admin_url( 'admin-post.php' )
									),
									'wpb_start_payment_' . (int) $wpb_booking['id']
								)
							);
						?>">
							<?php
							printf(
								/* translators: %s: amount. */
								esc_html__( 'Charge %s', 'wp-booking' ),
								esc_html( WPB_Settings::format_amount( $wpb_booking['amount_cents'] ) )
							);
							?>
						</a>
					<?php endif; ?>
					<?php foreach ( $wpb_allowed as $wpb_target ) : ?>
						<?php
						$wpb_url = wp_nonce_url(
							add_query_arg(
								array(
									'action'  => 'wpb_set_status',
									'booking' => (int) $wpb_booking['id'],
									'status'  => $wpb_target,
								),
								admin_url( 'admin-post.php' )
							),
							'wpb_set_status_' . (int) $wpb_booking['id']
						);
						?>
						<a class="button" href="<?php echo esc_url( $wpb_url ); ?>">
							<?php
							printf(
								/* translators: %s: target status label. */
								esc_html__( 'Mark as %s', 'wp-booking' ),
								esc_html( $wpb_labels[ $wpb_target ] )
							);
							?>
						</a>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>

			<?php if ( $wpb_events ) : ?>
				<h3><?php esc_html_e( 'History', 'wp-booking' ); ?></h3>
				<ul class="wpb-timeline">
					<?php foreach ( $wpb_events as $wpb_event ) : ?>
						<li>
							<span class="wpb-timeline__time"><?php echo esc_html( WPB_Datetime::to_local( $wpb_event['created_at'], 'Y-m-d H:i' ) ); ?></span>
							<span class="wpb-timeline__text"><?php echo esc_html( $wpb_event['message'] ); ?></span>
							<span class="wpb-timeline__actor">— <?php echo esc_html( $wpb_event['actor'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<p>
				<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => WPB_Admin::SLUG_BOOKINGS ), admin_url( 'admin.php' ) ) ); ?>">
					<?php esc_html_e( '← Back to all bookings', 'wp-booking' ); ?>
				</a>
				<a class="button button-link-delete" href="<?php
					echo esc_url(
						wp_nonce_url(
							add_query_arg(
								array(
									'action' => 'wpb_delete_booking',
									'id'     => (int) $wpb_booking['id'],
								),
								admin_url( 'admin-post.php' )
							),
							'wpb_delete_booking_' . (int) $wpb_booking['id']
						)
					);
				?>">
					<?php esc_html_e( 'Delete booking', 'wp-booking' ); ?>
				</a>
			</p>
		</div>
	<?php endif; ?>

	<details class="wpb-card" id="wpb-new-booking" <?php echo $wpb_booking ? '' : 'open'; ?>>
		<summary><strong><?php esc_html_e( 'Add a booking', 'wp-booking' ); ?></strong></summary>

		<?php if ( ! $wpb_services || ! $wpb_resources ) : ?>
			<p class="description">
				<?php esc_html_e( 'Create at least one service and one resource before adding bookings.', 'wp-booking' ); ?>
			</p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpb_save_booking" />
				<?php wp_nonce_field( 'wpb_save_booking' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpb-service"><?php esc_html_e( 'Service', 'wp-booking' ); ?></label></th>
						<td>
							<select name="wpb_booking[service_id]" id="wpb-service" required>
								<?php foreach ( $wpb_services as $wpb_item ) : ?>
									<option value="<?php echo (int) $wpb_item['id']; ?>">
										<?php
										echo esc_html(
											sprintf(
												'%s — %d min — %s',
												$wpb_item['name'],
												(int) $wpb_item['duration_min'],
												WPB_Settings::format_amount( $wpb_item['price_cents'] )
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-resource"><?php esc_html_e( 'Resource', 'wp-booking' ); ?></label></th>
						<td>
							<select name="wpb_booking[resource_id]" id="wpb-resource" required>
								<?php foreach ( $wpb_resources as $wpb_item ) : ?>
									<option value="<?php echo (int) $wpb_item['id']; ?>"><?php echo esc_html( $wpb_item['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-start"><?php esc_html_e( 'Starts', 'wp-booking' ); ?></label></th>
						<td>
							<input type="datetime-local" name="wpb_booking[start]" id="wpb-start" required />
							<p class="description">
								<?php
								printf(
									/* translators: %s: timezone name. */
									esc_html__( 'Time zone: %s', 'wp-booking' ),
									esc_html( wp_timezone_string() )
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-customer"><?php esc_html_e( 'Customer', 'wp-booking' ); ?></label></th>
						<td><input type="text" class="regular-text" name="wpb_booking[customer_name]" id="wpb-customer" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-email"><?php esc_html_e( 'Email', 'wp-booking' ); ?></label></th>
						<td><input type="email" class="regular-text" name="wpb_booking[customer_email]" id="wpb-email" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-phone"><?php esc_html_e( 'Phone', 'wp-booking' ); ?></label></th>
						<td><input type="tel" class="regular-text" name="wpb_booking[customer_phone]" id="wpb-phone" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-status"><?php esc_html_e( 'Status', 'wp-booking' ); ?></label></th>
						<td>
							<select name="wpb_booking[status]" id="wpb-status">
								<?php foreach ( $wpb_labels as $wpb_key => $wpb_label ) : ?>
									<option value="<?php echo esc_attr( $wpb_key ); ?>" <?php selected( $wpb_key, 'confirmed' ); ?>>
										<?php echo esc_html( $wpb_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-notes"><?php esc_html_e( 'Notes', 'wp-booking' ); ?></label></th>
						<td><textarea name="wpb_booking[notes]" id="wpb-notes" rows="3" class="large-text"></textarea></td>
					</tr>
				</table>

				<?php submit_button( __( 'Create booking', 'wp-booking' ) ); ?>
			</form>
		<?php endif; ?>
	</details>

	<form method="post">
		<input type="hidden" name="page" value="<?php echo esc_attr( WPB_Admin::SLUG_BOOKINGS ); ?>" />
		<?php
		$table->search_box( __( 'Search bookings', 'wp-booking' ), 'wpb-bookings' );
		$table->display();
		?>
	</form>
</div>

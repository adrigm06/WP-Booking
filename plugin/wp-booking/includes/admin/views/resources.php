<?php
/**
 * Resources screen.
 *
 * A resource is who or what delivers the service, plus the weekly hours and date
 * exceptions that make it bookable. The resource form and the availability forms are
 * separate POST targets on purpose: one request must never carry two nonces.
 *
 * @package WP_Booking
 *
 * @var string                         $action  edit or list.
 * @var int                            $item_id Edited item.
 * @var array<string,mixed>|null       $item    Edited row.
 * @var array<int,array<string,mixed>> $items   Listed rows.
 */

defined( 'ABSPATH' ) || exit;

$wpb_is_edit = ( 'edit' === $action && $item );
$wpb_days    = WPB_Datetime::weekday_names();
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Resources', 'wp-booking' ); ?></h1>
	<a href="<?php echo esc_url( add_query_arg( array( 'page' => WPB_Admin::SLUG_RESOURCES, 'action' => 'edit' ), admin_url( 'admin.php' ) ) ); ?>" class="page-title-action">
		<?php esc_html_e( 'Add resource', 'wp-booking' ); ?>
	</a>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<?php if ( ! $wpb_is_edit ) : ?>
		<table class="widefat striped wpb-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Email', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Timezone', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'wp-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $items ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No resources yet. Create the first one.', 'wp-booking' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $items as $wpb_resource ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $wpb_resource['name'] ); ?></strong>
								<?php if ( $wpb_resource['description'] ) : ?>
									<br /><span class="description"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $wpb_resource['description'] ), 12 ) ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $wpb_resource['email'] ) : ?>
									<a href="mailto:<?php echo esc_attr( $wpb_resource['email'] ); ?>"><?php echo esc_html( $wpb_resource['email'] ); ?></a>
								<?php else : ?>
									<span class="description"><?php esc_html_e( 'None', 'wp-booking' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $wpb_resource['timezone'] ) : ?>
									<?php echo esc_html( $wpb_resource['timezone'] ); ?>
								<?php else : ?>
									<span class="description"><?php esc_html_e( 'Site timezone', 'wp-booking' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<span class="wpb-badge wpb-badge--<?php echo 'active' === $wpb_resource['status'] ? 'confirmed' : 'cancelled'; ?>">
									<?php echo 'active' === $wpb_resource['status'] ? esc_html__( 'Active', 'wp-booking' ) : esc_html__( 'Inactive', 'wp-booking' ); ?>
								</span>
							</td>
							<td>
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => WPB_Admin::SLUG_RESOURCES, 'action' => 'edit', 'id' => (int) $wpb_resource['id'] ), admin_url( 'admin.php' ) ) ); ?>">
									<?php esc_html_e( 'Edit', 'wp-booking' ); ?>
								</a>
								|
								<a class="submitdelete" href="<?php
									echo esc_url(
										wp_nonce_url(
											add_query_arg( array( 'action' => 'wpb_delete_resource', 'id' => (int) $wpb_resource['id'] ), admin_url( 'admin-post.php' ) ),
											'wpb_delete_resource_' . (int) $wpb_resource['id']
										)
									);
								?>">
									<?php esc_html_e( 'Delete', 'wp-booking' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<div class="wpb-card">
		<h2><?php echo $wpb_is_edit ? esc_html__( 'Edit resource', 'wp-booking' ) : esc_html__( 'New resource', 'wp-booking' ); ?></h2>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpb_save_resource" />
			<?php if ( $wpb_is_edit ) : ?>
				<input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>" />
			<?php endif; ?>
			<?php wp_nonce_field( 'wpb_save_resource' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpb-resource-name"><?php esc_html_e( 'Name', 'wp-booking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="wpb-resource-name" name="wpb_resource[name]" value="<?php echo esc_attr( $wpb_is_edit ? $item['name'] : '' ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-resource-description"><?php esc_html_e( 'Description', 'wp-booking' ); ?></label></th>
					<td><textarea id="wpb-resource-description" name="wpb_resource[description]" rows="3" class="large-text"><?php echo esc_textarea( $wpb_is_edit ? $item['description'] : '' ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-resource-email"><?php esc_html_e( 'Email', 'wp-booking' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="wpb-resource-email" name="wpb_resource[email]" value="<?php echo esc_attr( $wpb_is_edit ? $item['email'] : '' ); ?>" />
						<p class="description"><?php esc_html_e( 'Used for the staff notifications of this resource.', 'wp-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-resource-timezone"><?php esc_html_e( 'Timezone', 'wp-booking' ); ?></label></th>
					<td>
						<select id="wpb-resource-timezone" name="wpb_resource[timezone]">
							<option value="" <?php selected( $wpb_is_edit ? $item['timezone'] : '', '' ); ?>><?php esc_html_e( 'Site timezone', 'wp-booking' ); ?></option>
							<?php foreach ( timezone_identifiers_list() as $wpb_timezone ) : ?>
								<option value="<?php echo esc_attr( $wpb_timezone ); ?>" <?php selected( $wpb_is_edit ? $item['timezone'] : '', $wpb_timezone ); ?>>
									<?php echo esc_html( $wpb_timezone ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php
							printf(
								/* translators: %s: site timezone name. */
								esc_html__( 'Leave it empty to use the site timezone (%s).', 'wp-booking' ),
								esc_html( wp_timezone_string() )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-resource-status"><?php esc_html_e( 'Status', 'wp-booking' ); ?></label></th>
					<td>
						<select id="wpb-resource-status" name="wpb_resource[status]">
							<option value="active" <?php selected( $wpb_is_edit ? $item['status'] : 'active', 'active' ); ?>><?php esc_html_e( 'Active', 'wp-booking' ); ?></option>
							<option value="inactive" <?php selected( $wpb_is_edit ? $item['status'] : '', 'inactive' ); ?>><?php esc_html_e( 'Inactive', 'wp-booking' ); ?></option>
						</select>
					</td>
				</tr>
			</table>

			<?php submit_button( $wpb_is_edit ? __( 'Save resource', 'wp-booking' ) : __( 'Create resource', 'wp-booking' ) ); ?>
		</form>
	</div>

	<?php if ( $wpb_is_edit ) : ?>
		<?php
		$wpb_availability = new WPB_Availability();
		$wpb_week         = $wpb_availability->week( (int) $item['id'] );
		$wpb_exceptions   = $wpb_availability->exceptions( (int) $item['id'] );
		?>

		<div class="wpb-card">
			<h2><?php esc_html_e( 'Weekly hours', 'wp-booking' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'A resource with no weekly hours is treated as always available.', 'wp-booking' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpb_save_schedule" />
				<input type="hidden" name="resource_id" value="<?php echo (int) $item['id']; ?>" />
				<?php wp_nonce_field( 'wpb_save_schedule_' . (int) $item['id'] ); ?>

				<table class="form-table" role="presentation">
					<?php foreach ( $wpb_days as $wpb_day => $wpb_day_label ) : ?>
						<?php
						$wpb_intervals = isset( $wpb_week[ $wpb_day ] ) ? $wpb_week[ $wpb_day ] : array();
						$wpb_open      = ! empty( $wpb_intervals );
						$wpb_start     = $wpb_open ? $wpb_intervals[0]['start'] : '09:00';
						$wpb_end       = $wpb_open ? $wpb_intervals[0]['end'] : '18:00';
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $wpb_day_label ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="wpb_week[<?php echo (int) $wpb_day; ?>][enabled]" value="1" <?php checked( $wpb_open ); ?> />
									<?php esc_html_e( 'Open', 'wp-booking' ); ?>
								</label>
								<input
									type="time"
									name="wpb_week[<?php echo (int) $wpb_day; ?>][start]"
									value="<?php echo esc_attr( $wpb_start ); ?>"
									aria-label="<?php echo esc_attr( sprintf( /* translators: %s: weekday name. */ __( '%s opening time', 'wp-booking' ), $wpb_day_label ) ); ?>"
								/>
								<input
									type="time"
									name="wpb_week[<?php echo (int) $wpb_day; ?>][end]"
									value="<?php echo esc_attr( $wpb_end ); ?>"
									aria-label="<?php echo esc_attr( sprintf( /* translators: %s: weekday name. */ __( '%s closing time', 'wp-booking' ), $wpb_day_label ) ); ?>"
								/>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<?php submit_button( __( 'Save weekly hours', 'wp-booking' ) ); ?>
			</form>
		</div>

		<div class="wpb-card">
			<h2><?php esc_html_e( 'Date exceptions', 'wp-booking' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'An exception replaces the weekly hours of a single date. Saving the same date twice updates it.', 'wp-booking' ); ?>
			</p>

			<table class="widefat striped wpb-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date', 'wp-booking' ); ?></th>
						<th><?php esc_html_e( 'Hours', 'wp-booking' ); ?></th>
						<th><?php esc_html_e( 'Note', 'wp-booking' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $wpb_exceptions ) ) : ?>
						<tr><td colspan="3"><?php esc_html_e( 'No date exceptions yet.', 'wp-booking' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $wpb_exceptions as $wpb_exception ) : ?>
							<tr>
								<td><?php echo esc_html( $wpb_exception['exception_date'] ); ?></td>
								<td>
									<?php if ( (int) $wpb_exception['closed'] ) : ?>
										<span class="wpb-badge wpb-badge--cancelled"><?php esc_html_e( 'Closed', 'wp-booking' ); ?></span>
									<?php else : ?>
										<?php
										printf(
											/* translators: 1: opening time, 2: closing time. */
											esc_html__( '%1$s to %2$s', 'wp-booking' ),
											esc_html( substr( (string) $wpb_exception['start_time'], 0, 5 ) ),
											esc_html( substr( (string) $wpb_exception['end_time'], 0, 5 ) )
										);
										?>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $wpb_exception['note'] ) : ?>
										<?php echo esc_html( $wpb_exception['note'] ); ?>
									<?php else : ?>
										<span class="description"><?php esc_html_e( 'None', 'wp-booking' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpb_save_exception" />
				<input type="hidden" name="resource_id" value="<?php echo (int) $item['id']; ?>" />
				<?php wp_nonce_field( 'wpb_save_exception_' . (int) $item['id'] ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpb-exception-date"><?php esc_html_e( 'Date', 'wp-booking' ); ?></label></th>
						<td>
							<input type="date" id="wpb-exception-date" name="exception_date" required />
							<p class="description"><?php esc_html_e( 'Days without an exception follow the weekly hours.', 'wp-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Whole day', 'wp-booking' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="closed" value="1" />
								<?php esc_html_e( 'Closed all day', 'wp-booking' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Opening window', 'wp-booking' ); ?></th>
						<td>
							<input
								type="time"
								name="start_time"
								value="09:00"
								aria-label="<?php esc_attr_e( 'Opening time', 'wp-booking' ); ?>"
							/>
							<input
								type="time"
								name="end_time"
								value="18:00"
								aria-label="<?php esc_attr_e( 'Closing time', 'wp-booking' ); ?>"
							/>
							<p class="description"><?php esc_html_e( 'Ignored when the whole day is closed.', 'wp-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpb-exception-note"><?php esc_html_e( 'Note', 'wp-booking' ); ?></label></th>
						<td><input type="text" class="regular-text" id="wpb-exception-note" name="note" /></td>
					</tr>
				</table>

				<?php submit_button( __( 'Save exception', 'wp-booking' ) ); ?>
			</form>
		</div>
	<?php endif; ?>
</div>

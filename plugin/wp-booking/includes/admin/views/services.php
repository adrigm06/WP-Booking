<?php
/**
 * Services screen.
 *
 * @package WP_Booking
 *
 * @var string                       $action edit or list.
 * @var int                          $item_id Edited item.
 * @var array<string,mixed>|null     $item   Edited row.
 * @var array<int,array<string,mixed>> $items Listed rows.
 */

defined( 'ABSPATH' ) || exit;

$wpb_is_edit = ( 'edit' === $action && $item );
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Services', 'wp-booking' ); ?></h1>
	<a href="<?php echo esc_url( add_query_arg( array( 'page' => WPB_Admin::SLUG_SERVICES, 'action' => 'edit' ), admin_url( 'admin.php' ) ) ); ?>" class="page-title-action">
		<?php esc_html_e( 'Add service', 'wp-booking' ); ?>
	</a>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<?php if ( ! $wpb_is_edit ) : ?>
		<table class="widefat striped wpb-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Duration', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Price', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Buffers', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-booking' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'wp-booking' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $items ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No services yet. Create the first one.', 'wp-booking' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $items as $wpb_service ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $wpb_service['name'] ); ?></strong>
								<?php if ( $wpb_service['description'] ) : ?>
									<br /><span class="description"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $wpb_service['description'] ), 12 ) ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( sprintf( '%d min', (int) $wpb_service['duration_min'] ) ); ?></td>
							<td><?php echo esc_html( WPB_Settings::format_amount( $wpb_service['price_cents'] ) ); ?></td>
							<td>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: minutes before, 2: minutes after. */
										__( '%1$d / %2$d min', 'wp-booking' ),
										(int) $wpb_service['buffer_before_min'],
										(int) $wpb_service['buffer_after_min']
									)
								);
								?>
							</td>
							<td>
								<span class="wpb-badge wpb-badge--<?php echo 'active' === $wpb_service['status'] ? 'confirmed' : 'cancelled'; ?>">
									<?php echo 'active' === $wpb_service['status'] ? esc_html__( 'Active', 'wp-booking' ) : esc_html__( 'Inactive', 'wp-booking' ); ?>
								</span>
							</td>
							<td>
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => WPB_Admin::SLUG_SERVICES, 'action' => 'edit', 'id' => (int) $wpb_service['id'] ), admin_url( 'admin.php' ) ) ); ?>">
									<?php esc_html_e( 'Edit', 'wp-booking' ); ?>
								</a>
								|
								<a class="submitdelete" href="<?php
									echo esc_url(
										wp_nonce_url(
											add_query_arg( array( 'action' => 'wpb_delete_service', 'id' => (int) $wpb_service['id'] ), admin_url( 'admin-post.php' ) ),
											'wpb_delete_service_' . (int) $wpb_service['id']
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
		<h2><?php echo $wpb_is_edit ? esc_html__( 'Edit service', 'wp-booking' ) : esc_html__( 'New service', 'wp-booking' ); ?></h2>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpb_save_service" />
			<?php if ( $wpb_is_edit ) : ?>
				<input type="hidden" name="id" value="<?php echo (int) $item['id']; ?>" />
			<?php endif; ?>
			<?php wp_nonce_field( 'wpb_save_service' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpb-name"><?php esc_html_e( 'Name', 'wp-booking' ); ?></label></th>
					<td><input type="text" class="regular-text" id="wpb-name" name="wpb_service[name]" value="<?php echo esc_attr( $wpb_is_edit ? $item['name'] : '' ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-description"><?php esc_html_e( 'Description', 'wp-booking' ); ?></label></th>
					<td><textarea id="wpb-description" name="wpb_service[description]" rows="3" class="large-text"><?php echo esc_textarea( $wpb_is_edit ? $item['description'] : '' ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-duration"><?php esc_html_e( 'Duration (minutes)', 'wp-booking' ); ?></label></th>
					<td><input type="number" min="5" max="1440" step="5" id="wpb-duration" name="wpb_service[duration_min]" value="<?php echo esc_attr( $wpb_is_edit ? $item['duration_min'] : 30 ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-price"><?php esc_html_e( 'Price', 'wp-booking' ); ?></label></th>
					<td>
						<input type="text" id="wpb-price" name="wpb_service[price]" value="<?php echo esc_attr( $wpb_is_edit ? number_format( $item['price_cents'] / 100, 2, '.', '' ) : '0.00' ); ?>" />
						<span class="description"><?php echo esc_html( WPB_Settings::get( 'currency' ) ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Buffer around the appointment', 'wp-booking' ); ?></th>
					<td>
						<label>
							<?php esc_html_e( 'Before', 'wp-booking' ); ?>
							<input type="number" min="0" max="240" step="5" name="wpb_service[buffer_before_min]" value="<?php echo esc_attr( $wpb_is_edit ? $item['buffer_before_min'] : 0 ); ?>" class="small-text" />
						</label>
						<label>
							<?php esc_html_e( 'After', 'wp-booking' ); ?>
							<input type="number" min="0" max="240" step="5" name="wpb_service[buffer_after_min]" value="<?php echo esc_attr( $wpb_is_edit ? $item['buffer_after_min'] : 15 ); ?>" class="small-text" />
						</label>
						<p class="description"><?php esc_html_e( 'Cleaning or travel time. It blocks the slot without counting as appointment time.', 'wp-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-capacity"><?php esc_html_e( 'Capacity', 'wp-booking' ); ?></label></th>
					<td><input type="number" min="1" max="100" id="wpb-capacity" name="wpb_service[capacity]" value="<?php echo esc_attr( $wpb_is_edit ? $item['capacity'] : 1 ); ?>" class="small-text" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wpb-status-service"><?php esc_html_e( 'Status', 'wp-booking' ); ?></label></th>
					<td>
						<select id="wpb-status-service" name="wpb_service[status]">
							<option value="active" <?php selected( $wpb_is_edit ? $item['status'] : 'active', 'active' ); ?>><?php esc_html_e( 'Active', 'wp-booking' ); ?></option>
							<option value="inactive" <?php selected( $wpb_is_edit ? $item['status'] : '', 'inactive' ); ?>><?php esc_html_e( 'Inactive', 'wp-booking' ); ?></option>
						</select>
					</td>
				</tr>
			</table>

			<?php submit_button( $wpb_is_edit ? __( 'Save service', 'wp-booking' ) : __( 'Create service', 'wp-booking' ) ); ?>
		</form>
	</div>
</div>

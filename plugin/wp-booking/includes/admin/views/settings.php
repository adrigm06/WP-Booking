<?php
/**
 * Settings screen.
 *
 * One option array behind one form, split into three visual sections. Every field is a known
 * key of WPB_Settings::update(), which drops anything else a crafted POST might add.
 *
 * @package WP_Booking
 *
 * @var array<string,mixed> $settings Stored settings with defaults applied.
 */

defined( 'ABSPATH' ) || exit;

$wpb_webhook_url = rest_url( 'wp-booking/v1/stripe/webhook' );
?>
<div class="wrap wpb-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Settings', 'wp-booking' ); ?></h1>
	<hr class="wp-header-end" />

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="wpb_save_settings" />
		<?php wp_nonce_field( 'wpb_save_settings' ); ?>

		<h2><?php esc_html_e( 'Business', 'wp-booking' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="wpb-business-name"><?php esc_html_e( 'Business name', 'wp-booking' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" id="wpb-business-name" name="wpb_settings[business_name]" value="<?php echo esc_attr( $settings['business_name'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Shown in the emails and in the booking pages.', 'wp-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-admin-email"><?php esc_html_e( 'Admin email', 'wp-booking' ); ?></label></th>
				<td>
					<input type="email" class="regular-text" id="wpb-admin-email" name="wpb_settings[admin_email]" value="<?php echo esc_attr( $settings['admin_email'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Receives the staff notifications of every booking.', 'wp-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-currency"><?php esc_html_e( 'Currency', 'wp-booking' ); ?></label></th>
				<td>
					<input type="text" class="small-text" id="wpb-currency" name="wpb_settings[currency]" maxlength="3" value="<?php echo esc_attr( $settings['currency'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Three-letter ISO code, for example EUR or USD.', 'wp-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-week-starts-on"><?php esc_html_e( 'Week starts on', 'wp-booking' ); ?></label></th>
				<td>
					<select id="wpb-week-starts-on" name="wpb_settings[week_starts_on]">
						<?php foreach ( WPB_Datetime::weekday_names() as $wpb_day => $wpb_day_label ) : ?>
							<option value="<?php echo (int) $wpb_day; ?>" <?php selected( (int) $settings['week_starts_on'], $wpb_day ); ?>>
								<?php echo esc_html( $wpb_day_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Notifications', 'wp-booking' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Email the staff', 'wp-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="wpb_settings[notify_admin]" value="1" <?php checked( ! empty( $settings['notify_admin'] ) ); ?> />
						<?php esc_html_e( 'Send an email to the admin address when a booking is created, confirmed or cancelled.', 'wp-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Email the customer', 'wp-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="wpb_settings[notify_customer]" value="1" <?php checked( ! empty( $settings['notify_customer'] ) ); ?> />
						<?php esc_html_e( 'Send an email to the customer when a booking is created, confirmed or cancelled.', 'wp-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Confirmation', 'wp-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="wpb_settings[require_confirmation]" value="1" <?php checked( ! empty( $settings['require_confirmation'] ) ); ?> />
						<?php esc_html_e( 'New bookings wait for staff confirmation before taking the slot.', 'wp-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Reminders', 'wp-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="wpb_settings[reminder_enabled]" value="1" <?php checked( ! empty( $settings['reminder_enabled'] ) ); ?> />
						<?php esc_html_e( 'Send a reminder before the appointment.', 'wp-booking' ); ?>
					</label>
					<p>
						<label for="wpb-reminder-hours"><?php esc_html_e( 'Hours before the appointment', 'wp-booking' ); ?></label>
						<input type="number" min="1" max="336" step="1" class="small-text" id="wpb-reminder-hours" name="wpb_settings[reminder_hours]" value="<?php echo esc_attr( $settings['reminder_hours'] ); ?>" />
					</p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Payments (Stripe)', 'wp-booking' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Stripe', 'wp-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="wpb_settings[stripe_enabled]" value="1" <?php checked( ! empty( $settings['stripe_enabled'] ) ); ?> />
						<?php esc_html_e( 'Enable card payments through Stripe Checkout.', 'wp-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-stripe-mode"><?php esc_html_e( 'Mode', 'wp-booking' ); ?></label></th>
				<td>
					<select id="wpb-stripe-mode" name="wpb_settings[stripe_mode]">
						<option value="test" <?php selected( $settings['stripe_mode'], 'test' ); ?>><?php esc_html_e( 'Test', 'wp-booking' ); ?></option>
						<option value="live" <?php selected( $settings['stripe_mode'], 'live' ); ?>><?php esc_html_e( 'Live', 'wp-booking' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-stripe-public-key"><?php esc_html_e( 'Publishable key', 'wp-booking' ); ?></label></th>
				<td><input type="text" class="regular-text code" id="wpb-stripe-public-key" name="wpb_settings[stripe_public_key]" value="<?php echo esc_attr( $settings['stripe_public_key'] ); ?>" autocomplete="off" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-stripe-secret-key"><?php esc_html_e( 'Secret key', 'wp-booking' ); ?></label></th>
				<td><input type="password" class="regular-text code" id="wpb-stripe-secret-key" name="wpb_settings[stripe_secret_key]" value="<?php echo esc_attr( $settings['stripe_secret_key'] ); ?>" autocomplete="new-password" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="wpb-stripe-webhook-secret"><?php esc_html_e( 'Webhook signing secret', 'wp-booking' ); ?></label></th>
				<td><input type="password" class="regular-text code" id="wpb-stripe-webhook-secret" name="wpb_settings[stripe_webhook_secret]" value="<?php echo esc_attr( $settings['stripe_webhook_secret'] ); ?>" autocomplete="new-password" /></td>
			</tr>
		</table>

		<p class="description">
			<?php
			printf(
				/* translators: %s: Stripe webhook URL. */
				esc_html__( 'The secret keys are stored in this site\'s options. The webhook URL to register in Stripe is %s.', 'wp-booking' ),
				'<code>' . esc_html( $wpb_webhook_url ) . '</code>'
			);
			?>
		</p>

		<?php submit_button( __( 'Save settings', 'wp-booking' ) ); ?>
	</form>
</div>

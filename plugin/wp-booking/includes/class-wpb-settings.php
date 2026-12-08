<?php
/**
 * Plugin settings.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the single settings option.
 *
 * One option array instead of one option per field: fewer rows in wp_options, one autoload
 * entry, and a schema that can grow without touching the database.
 */
final class WPB_Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'wpb_general_settings';

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'business_name'      => get_bloginfo( 'name' ),
			'admin_email'        => get_option( 'admin_email' ),
			'currency'           => 'EUR',
			'currency_symbol'    => '€',
			'week_starts_on'     => 1,
			'notify_admin'       => 1,
			'notify_customer'    => 1,
			'reminder_hours'     => 24,
			'reminder_enabled'   => 1,
			'require_confirmation' => 0,
			'portal_page_id'     => 0,
			'stripe_enabled'     => 0,
			'stripe_mode'        => 'test',
			'stripe_public_key'  => '',
			'stripe_secret_key'  => '',
			'stripe_webhook_secret' => '',
		);
	}

	/**
	 * All settings, defaults applied.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return wp_parse_args( $stored, self::defaults() );
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key     Setting name.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Sanitize and store a partial update.
	 *
	 * Unknown keys are dropped: the sanitizer is the write whitelist, so a crafted POST cannot
	 * add new options to the site.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed> Stored settings.
	 */
	public static function update( array $input ) {
		$current = self::all();
		$clean   = $current;

		if ( isset( $input['business_name'] ) ) {
			$clean['business_name'] = sanitize_text_field( $input['business_name'] );
		}

		if ( isset( $input['admin_email'] ) ) {
			$email                  = sanitize_email( $input['admin_email'] );
			$clean['admin_email']   = $email ? $email : $current['admin_email'];
		}

		if ( isset( $input['currency'] ) ) {
			$code                  = strtoupper( sanitize_text_field( $input['currency'] ) );
			$clean['currency']     = preg_match( '/^[A-Z]{3}$/', $code ) ? $code : $current['currency'];
			$clean['currency_symbol'] = self::symbol_for( $clean['currency'] );
		}

		if ( isset( $input['week_starts_on'] ) ) {
			$start                    = absint( $input['week_starts_on'] );
			$clean['week_starts_on']  = ( $start >= 0 && $start <= 6 ) ? $start : $current['week_starts_on'];
		}

		if ( isset( $input['reminder_hours'] ) ) {
			$hours                   = absint( $input['reminder_hours'] );
			$clean['reminder_hours'] = ( $hours > 0 && $hours <= 336 ) ? $hours : $current['reminder_hours'];
		}

		foreach ( array( 'notify_admin', 'notify_customer', 'reminder_enabled', 'require_confirmation', 'stripe_enabled' ) as $flag ) {
			$clean[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		if ( isset( $input['stripe_mode'] ) ) {
			$mode                  = sanitize_key( $input['stripe_mode'] );
			$clean['stripe_mode']  = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : 'test';
		}

		/*
		 * Secrets are only overwritten when a value is posted: an empty password field means
		 * "keep the stored key", never "delete it". Saving an unrelated setting must not break
		 * the payment integration.
		 */
		foreach ( array( 'stripe_public_key', 'stripe_secret_key', 'stripe_webhook_secret' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$value = trim( sanitize_text_field( $input[ $key ] ) );

				if ( '' !== $value ) {
					$clean[ $key ] = $value;
				}
			}
		}

		update_option( self::OPTION, $clean );

		return $clean;
	}

	/**
	 * Currency symbol for a supported code.
	 *
	 * @param string $code ISO 4217 code.
	 * @return string
	 */
	public static function symbol_for( $code ) {
		$symbols = array(
			'EUR' => '€',
			'USD' => '$',
			'GBP' => '£',
			'MXN' => 'MX$',
			'ARS' => 'AR$',
			'COP' => 'CO$',
			'CLP' => 'CL$',
		);

		return isset( $symbols[ $code ] ) ? $symbols[ $code ] : $code;
	}

	/**
	 * Format an amount stored in cents.
	 *
	 * @param int $cents Amount in the smallest currency unit.
	 * @return string
	 */
	public static function format_amount( $cents ) {
		$cents = (int) $cents;

		return sprintf(
			'%s%s',
			self::get( 'currency_symbol', '€' ),
			number_format_i18n( $cents / 100, 2 )
		);
	}
}

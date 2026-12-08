<?php
/**
 * Capabilities.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin capabilities.
 *
 * A dedicated capability (instead of `manage_options`) lets a site delegate booking work to a
 * receptionist without handing over the whole site. It is granted to administrators on
 * activation and removed on uninstall, so no role is left carrying a permission for a plugin
 * that no longer exists.
 */
final class WPB_Capabilities {

	/**
	 * Capability required to manage bookings, services and resources.
	 */
	const MANAGE = 'manage_wpb_bookings';

	/**
	 * Grant the capability to administrators.
	 *
	 * @return void
	 */
	public static function grant() {
		$role = get_role( 'administrator' );

		if ( $role && ! $role->has_cap( self::MANAGE ) ) {
			$role->add_cap( self::MANAGE, true );
		}
	}

	/**
	 * Remove the capability from every role.
	 *
	 * @return void
	 */
	public static function revoke() {
		foreach ( wp_roles()->roles as $name => $role_data ) {
			$role = get_role( $name );

			if ( $role && $role->has_cap( self::MANAGE ) ) {
				$role->remove_cap( self::MANAGE );
			}
		}
	}

	/**
	 * Whether the current user may manage bookings.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		return current_user_can( self::MANAGE );
	}
}

=== WP Booking ===
Contributors: wpbooking
Tags: booking, appointments, reservations, calendar, rest-api
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Appointment and booking management for businesses: custom admin panel, availability calendar, booking CRUD, own REST API and automatic notifications.

== Description ==

WP Booking manages business appointments without leaving WordPress.

**Planned and in progress**

* Custom admin panel for bookings, services and resources.
* Availability calendar with weekly opening hours, exceptions and buffers.
* Booking CRUD with a state machine and an audit trail.
* Own REST API (`wp-booking/v1`) so any front end can consume it.
* Automatic notifications: confirmations and reminders for staff and customers.

== Installation ==

1. Upload the `wp-booking` folder to `/wp-content/plugins/`, or upload the ZIP from
   Plugins › Add New › Upload Plugin.
2. Activate the plugin from the Plugins screen.
3. Open **WP Booking** in the admin menu.

== Frequently Asked Questions ==

= Does it require an external service? =

No. Bookings are stored in your own database. Optional integrations (payments, calendar
sync) are configured separately and stay inert until credentials are provided.

= Can it run on a shared host? =

Yes. It requires PHP 7.4+ and WordPress 6.5+, with the standard `mysqli` extension, and has
no build step: the ZIP is the plugin.

== Changelog ==

= 0.2.0 =
* Database schema: services, resources and bookings tables with a schema version and automatic upgrade.
* UNIQUE index on (resource_id, start_at) as the database-level guard against double booking.

= 0.1.0 =
* Initial release: plugin bootstrap, requirement guards, activation/deactivation and i18n.

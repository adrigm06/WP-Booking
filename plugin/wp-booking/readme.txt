=== WP Booking ===
Contributors: wpbooking
Tags: booking, appointments, reservations, calendar, rest-api
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Appointment and booking management for businesses: custom admin panel, availability calendar, booking CRUD, own REST API and automatic notifications.

== Description ==

WP Booking manages business appointments without leaving WordPress. Services and resources are
defined once, availability is computed from their opening hours, and every booking is stored in
your own database.

= Admin panel =

* A top-level **WP Booking** menu with Dashboard, Bookings, Calendar, Services, Resources and Settings screens, built with the native WordPress admin UI.
* Bookings list and editor with the `pending`, `confirmed`, `completed`, `cancelled` and `no_show` states, plus an audit trail of who changed what and when.
* Availability calendar showing bookings and closed dates per resource.

= Availability =

* Weekly opening hours per resource, date exceptions and holidays, per-service buffers before and after the appointment, and variable service duration.
* Times are stored in UTC and displayed in the site timezone, so DST changes and customers abroad do not shift an appointment.

= No double booking =

* An overlap check inside a write transaction, serialised by a lock on the resource slot and backed by a unique index on `(resource_id, start_at)`: a concurrent request for a taken slot fails with a conflict instead of writing a second overlapping booking.

= REST API =

* Namespaced routes under `wp-booking/v1` for services, resources, availability, calendar and bookings, each with its own permission check, validated arguments, pagination and `WP_Error` responses with the correct HTTP status.

= Notifications =

* Admin and customer emails on create, confirm, cancel and reschedule, written to a queue table with up to three retries so a mail problem never breaks a booking.
* Reminders at a configurable number of hours before the appointment, sent from the same queue.

= Customer portal =

* A public page addressed by an unguessable per-booking token, where the customer views, reschedules or cancels their own booking without an account.

= Payments (optional) =

* Stripe Checkout for a deposit or the full amount, confirmed only by a signed Stripe webhook and applied through an idempotent booking transition.

= Calendars and integrations (optional) =

* Read-only iCal feed per resource at `/wpb-ical/<resource-id>/?key=<signature>` for Outlook, Google Calendar or Apple Calendar. The key is derived from the site secret, so the URL cannot be guessed by walking resource ids; the feed publishes appointment times and the service name, never customer details.
* Outgoing webhook on create, status change, reschedule and delete, sent without blocking the request so a slow endpoint cannot fail a booking.

= Metrics =

* Dashboard with occupancy per resource, revenue and no-show rate for a selectable period.

= Data =

* Own tables created and upgraded with `dbDelta` from a stored schema version: services, resources, bookings, schedules, exceptions, slot locks, booking events and the notification queue. Nothing is written to core WordPress tables.

== Installation ==

1. Upload the `wp-booking` folder to `/wp-content/plugins/`, or upload the ZIP from
   Plugins › Add New › Upload Plugin.
2. Activate the plugin from the Plugins screen.
3. Open **WP Booking** in the admin menu and add your first resource and service.

The ZIP is the deliverable: it contains every file the plugin needs, so there is no build step,
no dependency install and no asset compilation. Requirements are WordPress 6.5+ and PHP 7.4+.

== Frequently Asked Questions ==

= Does it require an external service? =

No. Bookings are stored in your own database, and the admin panel, the calendar, the REST API and
the customer portal all work on their own. Stripe payments and outgoing webhooks are optional:
they stay inert until credentials or a destination URL are provided in Settings.

= Can it run on a shared host? =

Yes. It requires PHP 7.4+ and WordPress 6.5+, with the same database extensions WordPress itself
needs. There is no build step: upload the ZIP and activate it.

= Do customers need an account? =

No. The confirmation email carries a link to the customer portal with an unguessable token.
Anyone holding that link can view, reschedule or cancel exactly that one booking.

== Changelog ==

= 1.1.0 =
* Payment entry points in the UI: "Pay now" in the customer portal and "Charge" in the booking detail.
* Spanish (es_ES) translation shipped as .po/.mo.
* Fixed the rewrite flush on activation, which left the portal and iCal URLs answering 404 until the next flush.

= 1.0.0 =
* Custom admin panel: Dashboard, Bookings, Calendar, Services, Resources and Settings screens, capability-gated and nonce-protected.
* Own database tables with a schema version and automatic `dbDelta` upgrades.
* Times stored in UTC and displayed in the site timezone, so DST changes do not move appointments.
* Double-booking protection: an overlap check inside a write transaction with a resource slot lock, plus a unique index on `(resource_id, start_at)`.
* REST API `wp-booking/v1` for services, resources, availability, calendar and bookings, with permissions, argument schemas and pagination.
* Notification queue with retries and reminders, so a failed email is visible and re-sent instead of lost.
* Customer portal by unguessable token: view, reschedule and cancel without an account.
* Optional Stripe deposits through Checkout, confirmed by signed webhooks and an idempotent status transition.
* Read-only iCal feed per resource and outgoing webhooks on booking lifecycle events.
* Metrics dashboard: occupancy per resource, revenue and no-show rate for a selectable period.

= 0.2.0 =
* Database schema: services, resources and bookings tables with a schema version and automatic upgrade.
* UNIQUE index on (resource_id, start_at) as the database-level guard against double booking.

= 0.1.0 =
* Initial release: plugin bootstrap, requirement guards, activation/deactivation and i18n.

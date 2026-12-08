# WP Booking — feature specification

Booking management plugin for WordPress: custom admin panel, availability calendar,
booking CRUD, own REST API and automatic notifications.
Delivered in slices on branch `feature/wp-booking`; local dev environment is portable PHP + SQLite.

## Specs

- **S1 — Local dev environment.** The project must run on Windows without admin rights, without
  Docker and without a system-wide PHP/MySQL install. Requirement source L2: "PHP portátil + SQLite
  (cero admin, cero Docker)". WordPress core runs from `wp/` with the official
  `sqlite-database-integration` drop-in; the plugin source lives in `plugin/wp-booking/` and is
  served through a directory junction, so no core file is tracked by git.

- **S2 — Installable plugin.** L1: "Plugin instalable en cualquier WordPress para gestionar citas
  de negocios." A standard plugin folder with a main file header, safe direct-access guard,
  activation/deactivation hooks, `Requires PHP: 7.4` / `Requires at least: 6.5` headers,
  text domain `wp-booking`, and a `readme.txt`. It must activate cleanly with `WP_DEBUG` and
  `WP_DEBUG_DISPLAY` on, emitting no notice, warning or deprecation.

- **S3 — Custom admin panel.** L1: "Panel de administración personalizado." A top-level menu
  `WP Booking` with its own screens (Dashboard, Bookings, Services, Resources, Settings),
  built with the classic WP admin UI (L2 decision: "PHP clásico (admin nativo de WP)"),
  capability-gated and nonce-protected.

- **S4 — Availability calendar.** L1: "Calendario de disponibilidad." Weekly opening hours per
  resource, date exceptions/holidays, buffer minutes between appointments, variable service
  duration, and correct timezone handling (stored in UTC, rendered in the site timezone).
  Rendered in the admin with FullCalendar, showing bookings and blocks.

- **S5 — Booking CRUD.** L1: "CRUD de reservas." Create, read, update, delete bookings from the
  admin and from the public form. State machine `pending → confirmed → completed | cancelled |
  no_show` with an audit trail (who changed what, when).

- **S6 — Own REST API.** L1: "API REST propia." Namespaced routes (`wp-booking/v1`) for services,
  resources, availability and bookings, each with `permission_callback`, argument schema
  validation, pagination, and `WP_Error` responses with correct HTTP status codes.

- **S7 — No double booking.** A concurrent request for an already-taken slot must fail with a
  conflict, never write a second overlapping booking. Two layers are required because neither is
  sufficient alone: an overlap check inside a write transaction (serialised by a lock on the
  resource row) rejects partially overlapping ranges, and `UNIQUE KEY (resource_id, start_at)`
  makes the exact-same-instant race fail at the database level. Verified with an insert that must
  be rejected and with a deliberate partial overlap that the index alone does not stop.

- **S8 — Automatic notifications.** L1: "Notificaciones automáticas." Admin and customer emails on
  create/confirm/cancel, and reminders at configurable offsets before the appointment, scheduled
  with Action Scheduler (or an equivalent retrying queue) instead of bare `wp-cron`. Uses
  `wp_mail`, filterable templates and an SMTP-agnostic path.

- **S9 — Customer portal.** L2: "portal del cliente por token" — a no-login page where the customer
  can view, reschedule and cancel their own booking using an unguessable token, with an expiry.

- **S10 — Payments.** L2: "pagos (Stripe)" — optional per-service deposit or full payment through
  Stripe Checkout, with webhook confirmation and an idempotent booking state transition.

- **S11 — iCal and webhooks.** L2: "iCal" — per-resource `.ics` export and an `.ics` feed URL,
  plus an outgoing webhook on booking lifecycle events.

- **S12 — Metrics.** L2: "métricas" — admin dashboard with occupancy per resource, revenue and
  no-show rate over a selectable period.

- **S13 — Quality gate.** Tests for every rule above, `phpcs` with WordPress Coding Standards
  clean, Plugin Check (PCP) clean, a generated `.pot`, and a distributable installable ZIP.
  A regression in an existing command/screen the request did not name counts as a failure.

## Tasks

All tasks are complete. Commits are on branch `feature/wp-booking`.

| ID | Specs | Commit |
| --- | --- | --- |
| T1 — Local environment: portable PHP, WordPress, SQLite drop-in, WP-CLI, start/stop scripts | S1 | `381d848` |
| T2 — Plugin skeleton: header, guards, activation, i18n, readme | S2 | `330ab94` |
| T3 — Data model: tables via dbDelta, schema version, slot uniqueness | S3,S5,S7 | `0bd4e7f` |
| T4 — Admin panel: menu, bookings list table, services, resources, settings | S3,S5 | `dedac8e` |
| T5 — Booking domain: validation, state machine, audit trail, conflicts | S5,S7 | `bd586f4` |
| T6 — REST API `wp-booking/v1`: services, resources, availability, bookings, calendar | S6 | `fea6b5f` |
| T7 — Availability engine: weekly hours, exceptions, buffers, UTC storage | S4 | `bd586f4` |
| T8 — Admin calendar: FullCalendar vendored + REST feed | S4 | `6b12adf` |
| T9 — Notifications: queue with retries, templates, reminders | S8 | `fea6b5f` |
| T10 — Customer portal by token: view, reschedule, cancel | S9 | `fea6b5f` |
| T11 — Stripe: Checkout session + signed idempotent webhook | S10 | `6b12adf` |
| T12 — iCal feed per resource + outgoing webhooks | S11 | `6b12adf` |
| T13 — Metrics dashboard: KPIs, per resource/service, occupancy | S12 | `6b12adf` |
| T14 — Quality gate: 43 PHPUnit tests, Plugin Check 0 errors, POT, release ZIP | S13 | `3761ee5` |
| T15 — Concurrency fix: resource lock inside the transaction | S7 | `3761ee5` |

## Log

- **L1 (user request, verbatim):**
  > Soy nuevo en Wordpress, me han pedido para una empresa saber wordpress. no tengo nada instalado si lo requiere y tengo cuenta en la web. Quiero crear un plugin.
  >
  > Dame ideas pero tengo por ejemplo
  > WP Booking — Plugin de gestión de reservas
  >
  > Plugin instalable en cualquier WordPress para gestionar citas de negocios.
  > - Panel de administración personalizado.
  > - Calendario de disponibilidad.
  > - CRUD de reservas.
  > - API REST propia.
  > - Notificaciones automáticas.
  >
  > Todo lo que necesito para hacer el plugin, lo puedes descargar tu?

- **L2 (answered decisions, verbatim option labels):** environment "PHP portátil + SQLite (cero admin,
  cero Docker)"; scope "Producto completo" (adds recursos/staff, pagos Stripe, portal del cliente por
  token, iCal y métricas); WP account "wordpress.com Gratis / Personal / Premium" (cannot install
  third-party plugins, so it is not a test target); admin panel "PHP clásico (admin nativo de WP)".

- **L3 (evidence, environment):** no PHP/Composer/MySQL/WP-CLI on the machine; Docker 29 installed but
  daemon stopped; Node 24.19.0, npm 11.17.0, git 2.52.0, curl 8.17.0, winget 1.29.380 available.
  WordPress current 7.1.5 (min PHP 7.4); PHP Windows build 8.4.28 chosen.

- **L4 (evidence, T1–T3):** environment verified: `/` 200, `/wp-login.php` 200, `/wp-admin/` 302,
  `/wp-json/` 200, unknown path 404, no PHP error in the server log; admin login renders the
  Plugins screen with exactly one active plugin and no PHP notice. Plugin activates, deactivates
  and reactivates with `WP_DEBUG`/`WP_DEBUG_LOG` on and emits no `debug.log`. Schema verified:
  `services` 11 columns, `resources` 8, `bookings` 15; index `slot` is UNIQUE on
  (resource_id, start_at), `period` covers (resource_id, start_at, end_at); `dbDelta` re-run twice
  is a no-op. A duplicate `(resource_id, start_at)` insert fails with
  `UNIQUE constraint failed: wp_wpb_bookings.resource_id, wp_wpb_bookings.start_at`, while a
  partial overlap (09:00-10:00 then 09:30-10:30) is accepted by the index, which is why S7 needs
  the transactional overlap check and not the index alone. Note: the SQLite drop-in emulates
  MySQL, so schema introspection must use `DESCRIBE` / `SHOW INDEX`, not `PRAGMA`.

- **L5 (final evidence, 1.0.0):** release gates observed in order: `dev/test.sh` → OK (43 tests,
  327 assertions); `wp plugin check wp-booking --format=json --exclude-directories=bin,dist` →
  0 ERROR (warnings remain: direct DB queries, nonces on read-only filters, and the
  `trademarked_term` warning that "WP" cannot prefix a WordPress.org submission);
  `bin/build-zip.sh` → `dist/wp-booking-1.0.0.zip`, 66 entries, 200 KiB, archive root `wp-booking/`,
  no `bin/`, `dist/` or `tests/` inside; POT with 291 msgid lines. Admin UI path verified by hand:
  creating a booking from the panel returns "Booking #286 created." and the row appears in the list
  with its status badge and no PHP notice. Concurrency verified with two processes: A held a
  transaction open for 3 seconds while B requested an overlapping slot; B was rejected with
  `wpb_slot_taken` and exactly one booking was written.

- **L6 (defects found and fixed during verification):**
  1. `conflicts()` passed the window bounds in reverse order, turning the overlap test into a
     containment test; the UNIQUE index hid it for identical starts only.
  2. The plugin assets were served as 404 because `dev/router.php` compared `realpath()` output
     with the WordPress root while the plugin is a Windows junction pointing outside it.
  3. A cancelled booking kept blocking its slot: the UNIQUE index lived on `bookings`. Moved to a
     `slot_locks` table with an explicit migration and backfill.
  4. Two overlapping bookings could both commit under concurrency: the overlap check ran before the
     transaction. Fixed by locking the resource row inside the transaction.
  5. `uninstall.php` called `WPB_Capabilities::revoke()` while the plugin classes are not loaded
     during uninstall; the revocation is now inline.
  6. The slot-lock backfill ignored its own failure and stamped the schema version anyway.

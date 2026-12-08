# WP Booking

Booking and appointment management plugin for WordPress.

The plugin source lives in `plugin/wp-booking/` and is versioned. The WordPress install used to
run it locally lives in `wp/` and is **not** versioned: it can be rebuilt from this file.

## What is here

```
plugin/wp-booking/   the plugin (this is what we develop)
dev/                 local environment scripts and router
odd/tasks/           feature specification, tasks and decision log
wp/                  local WordPress install (ignored by git)
.tools/              portable PHP, WP-CLI and download cache (ignored by git)
```

## Requirements

Nothing system-wide. No Docker, no admin rights, no MySQL.

* PHP 8.4 portable, extracted in `.tools/php/`
* WordPress core with the official `sqlite-database-integration` drop-in
* WP-CLI in `.tools/wp-cli.phar`

## Start the local site

```
dev\start.cmd
```

Then open:

| URL | What |
| --- | --- |
| http://localhost:8080 | the site |
| http://localhost:8080/wp-admin/ | admin panel |
| http://localhost:8080/wp-json/ | REST API index |

Local admin account: `admin` / `Admin.Local.2026` (local development only, never reused anywhere).

Stop it with `Ctrl+C` in that window, or run `dev\stop.cmd`.

## WP-CLI

```
dev\wp.cmd plugin list
dev\wp.cmd option get siteurl
dev\wp.cmd eval "echo get_bloginfo('version');"
```

## Rebuild the local install from scratch

```
mkdir -p .tools && cd .tools
curl -fL -o php.zip https://downloads.php.net/~windows/releases/php-8.4.28-nts-Win32-vs17-x64.zip
curl -fL -o wordpress-es_ES.zip https://es.wordpress.org/latest-es_ES.zip
curl -fL -o wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
curl -fL -o sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.zip
```

Then extract `php.zip` into `php/`, extract the WordPress ZIP to `wp/`, extract `sqlite.zip` into
`wp/wp-content/plugins/`, copy `wp-content/plugins/sqlite-database-integration/db.copy` to
`wp/wp-content/db.php`, and run `wp core install`. See `odd/tasks/wp-booking.md` for the verified
sequence.

## Current state

Version 1.0.0: the whole plugin described in `odd/tasks/wp-booking.md` is implemented — custom
admin panel (Dashboard, Bookings, Calendar, Services, Resources, Settings), own tables with
schema upgrades, UTC storage displayed in the site timezone, double-booking protection with a slot
lock, the `wp-booking/v1` REST API, a notification queue with retries and reminders, the customer
portal by token, optional Stripe deposits with signed webhooks, iCal feeds, outgoing webhooks and
the metrics dashboard.

`php -l` is clean, the test suite is green and Plugin Check reports no errors. The remaining
findings are warnings: direct `$wpdb` queries and interpolated table names (the plugin owns its
tables and reads them without caching), nonce-verification and input-sanitization warnings in the
admin views and the portal, a `load_plugin_textdomain()` recommendation, and the restricted `wp`
term in the plugin name and slug.

## Tests

```
./dev/test.sh
```

Runs the PHPUnit suite in `plugin/tests/` against the local WordPress install. It covers the
booking rules and the state machine, the availability engine, timezone and DST handling, REST
permissions and response codes, the Stripe webhook signature check and the customer portal
tokens. A single rule can be selected with `./dev/test.sh --filter <name>`.

Current result: **40 tests, 301 assertions, all passing** (PHPUnit 11.5.58, PHP 8.4.28).

## Quality gate

```
./dev/wp.sh plugin check wp-booking --format=json --exclude-directories=bin,dist
```

It prints one JSON array per file, one entry per finding with `line`, `column`, `type` (`ERROR` or
`WARNING`), `code` and `message`; the gate passes when no entry has `"type":"ERROR"`. `bin/` and
`dist/` are excluded because they hold the build tooling and the built ZIP inside the plugin
folder and are never shipped — the packaging script below leaves them out of the archive.

## Release

```
./plugin/wp-booking/bin/build-zip.sh
```

Reads the `Version:` header, lints every file that will ship and writes
`plugin/wp-booking/dist/wp-booking-<version>.zip`. The archive has a single top-level
`wp-booking/` folder, so it is uploaded as-is through Plugins › Add New › Upload Plugin; `bin/`,
`dist/`, `tests/`, `node_modules/`, VCS metadata and stray ZIPs are not included.

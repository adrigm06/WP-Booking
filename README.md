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

## Package the plugin

```
cd plugin && zip -r ../wp-booking.zip wp-booking -x "wp-booking/node_modules/*"
```

The ZIP is the deliverable: Plugins › Add New › Upload Plugin in any WordPress 6.5+ / PHP 7.4+ site.

## Current state

Version 0.1.0: bootstrap only (requirement guards, activation, i18n, uninstall). Bookings,
calendar, REST API and notifications are tracked in `odd/tasks/wp-booking.md`.

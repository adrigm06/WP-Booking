#!/usr/bin/env bash
# WP-CLI wrapper for this local install: dev/wp.sh <args>
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
exec "$ROOT/.tools/php/php.exe" -c "$ROOT/.tools/php/php.ini" "$ROOT/.tools/wp-cli.phar" "$@" --path="$ROOT/wp"

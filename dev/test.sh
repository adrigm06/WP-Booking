#!/usr/bin/env bash
# Run the WP Booking PHPUnit suite against the local WordPress install.
#
# Usage:
#   ./dev/test.sh                         # whole suite
#   ./dev/test.sh --filter test_to_utc    # one rule
#   ./dev/test.sh --testsuite wp-booking  # explicit suite
#
# Single test-*.php files cannot be passed directly: they hold traits because PHPUnit 11
# derives the class name from the file name (see plugin/tests/TestCase.php).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

exec "$ROOT/.tools/php/php.exe" -c "$ROOT/.tools/php/php.ini" "$ROOT/.tools/phpunit.phar" -c "$ROOT/plugin/tests/phpunit.xml" "$@"

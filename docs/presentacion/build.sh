#!/usr/bin/env bash
# Build the presentation PDF from presentacion.html with headless Chrome.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CHROME="${CHROME:-/c/Program Files/Google/Chrome/Application/chrome.exe}"
OUT_WIN="$(cygpath -w "$ROOT/docs/WP-Booking-presentacion.pdf" 2>/dev/null || echo "$ROOT/docs/WP-Booking-presentacion.pdf")"
HTML_WIN="$(cygpath -w "$ROOT/docs/presentacion/presentacion.html" 2>/dev/null || echo "$ROOT/docs/presentacion/presentacion.html")"

node "$ROOT/docs/presentacion/build.js"

"$CHROME" --headless=new --disable-gpu --no-pdf-header-footer \
	--print-to-pdf="$OUT_WIN" "file:///${HTML_WIN//\\//}" >/dev/null 2>&1

ls -lh "$ROOT/docs/WP-Booking-presentacion.pdf" | awk '{print "PDF:", $5}'

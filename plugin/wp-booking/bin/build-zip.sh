#!/usr/bin/env bash
#
# Build the distributable ZIP of this plugin: bin/build-zip.sh
#
# The archive is written to dist/<slug>-<version>.zip, where <version> is read
# from the plugin header, and contains a single top-level <slug>/ directory so
# it can be uploaded as-is through Plugins > Add New > Upload Plugin.
#
# PHP is required twice: to lint every shipped file and to write the archive
# with ZipArchive, so the build works the same on hosts without a `zip` binary.

set -euo pipefail

# Resolve the plugin root from this script's own location, so the build works
# from any working directory and from a checkout in an arbitrary location.
script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
plugin_root="$(cd -- "${script_dir}/.." && pwd -P)"
plugin_slug="$(basename -- "${plugin_root}")"
main_file="${plugin_root}/${plugin_slug}.php"

if [ ! -f "${main_file}" ]; then
  echo "error: main plugin file not found: ${main_file}" >&2
  exit 1
fi

# PHP lookup order: explicit override, then PATH, then the portable PHP that
# the repository dev environment installs (see dev/start.cmd).
php_bin="${WPB_PHP:-}"
if [ -z "${php_bin}" ]; then
  if command -v php >/dev/null 2>&1; then
    php_bin="php"
  else
    for candidate in "${plugin_root}/../../.tools/php/php" "${plugin_root}/../../.tools/php/php.exe"; do
      if [ -x "${candidate}" ]; then
        php_bin="${candidate}"
        break
      fi
    done
  fi
fi

if [ -z "${php_bin}" ]; then
  echo "error: no PHP binary found; set WPB_PHP or put php on PATH" >&2
  exit 1
fi

# The plugin header is the single source of truth for the version.
version="$("${php_bin}" -r '$data = file_get_contents($argv[1]); if (preg_match("/^[ \t\/*#@]*Version:\s*(.+)$/mi", $data, $m)) { echo trim($m[1]); }' "${main_file}")"
case "${version}" in
  '' | *[!0-9A-Za-z.+-]*)
    echo "error: could not read the Version header from ${main_file}" >&2
    exit 1
    ;;
esac

stage="$(mktemp -d)"
trap 'rm -rf "${stage}"' EXIT INT TERM

# Build the file list once: linting and packaging must see the same files.
# bin/, dist/, tests/, node_modules/, VCS metadata, stray archives and the
# FullCalendar source map are never shipped (missing paths are simply absent).
find "${plugin_root}" \
  \( -name '.git*' -o -name bin -o -name dist -o -name node_modules -o -name tests \) -prune -o \
  -name '*.zip' -prune -o \
  -path "${plugin_root}/assets/vendor/fullcalendar/index.global.min.js.map" -prune -o \
  -type f -print0 > "${stage}/files.lst"

# Lint every file that will be shipped and abort on the first failure.
linted=0
while IFS= read -r -d '' file; do
  if ! output="$("${php_bin}" -l "${file}" 2>&1)"; then
    printf '%s\n' "${output}" >&2
    echo "error: syntax check failed: ${file}" >&2
    exit 1
  fi
  linted=$((linted + 1))
done < "${stage}/files.lst"

if [ "${linted}" -eq 0 ]; then
  echo "error: no PHP files found under ${plugin_root}" >&2
  exit 1
fi

# Stage the tree so the archive has exactly one top-level folder.
mkdir -p "${stage}/${plugin_slug}"
while IFS= read -r -d '' file; do
  relative="${file#"${plugin_root}/"}"
  mkdir -p "${stage}/${plugin_slug}/$(dirname -- "${relative}")"
  cp -p "${file}" "${stage}/${plugin_slug}/${relative}"
done < "${stage}/files.lst"

mkdir -p "${plugin_root}/dist"
zip_path="${plugin_root}/dist/${plugin_slug}-${version}.zip"

entries="$(WPB_ZIP_PATH="${zip_path}" WPB_ZIP_SOURCE="${stage}" WPB_ZIP_SLUG="${plugin_slug}" "${php_bin}" <<'PHP_ZIP'
<?php
$zip_path = (string) getenv( 'WPB_ZIP_PATH' );
$source   = rtrim( str_replace( '\\', '/', (string) getenv( 'WPB_ZIP_SOURCE' ) ), '/' );
$slug     = (string) getenv( 'WPB_ZIP_SLUG' );

if ( ! class_exists( 'ZipArchive' ) ) {
	fwrite( STDERR, "error: the zip extension is required to build the archive\n" );
	exit( 1 );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "error: cannot create {$zip_path}\n" );
	exit( 1 );
}

$root   = $source . '/' . $slug;
$prefix = $source . '/';
$files  = array();

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
);

foreach ( $iterator as $entry ) {
	if ( $entry->isFile() ) {
		$files[] = str_replace( '\\', '/', $entry->getPathname() );
	}
}
sort( $files );

$added = 0;
foreach ( $files as $file ) {
	if ( 0 !== strpos( $file, $root . '/' ) || 0 !== strpos( $file, $prefix ) ) {
		fwrite( STDERR, "error: unexpected staged path: {$file}\n" );
		exit( 1 );
	}

	// Keep the top-level <slug>/ folder inside the archive.
	$local_name = substr( $file, strlen( $prefix ) );
	if ( true !== $zip->addFile( $file, $local_name ) ) {
		fwrite( STDERR, "error: cannot add {$local_name} to the archive\n" );
		exit( 1 );
	}
	++$added;
}

if ( true !== $zip->close() ) {
	fwrite( STDERR, "error: cannot write {$zip_path}\n" );
	exit( 1 );
}

echo $added;
PHP_ZIP
)"

bytes="$(wc -c < "${zip_path}" | tr -d '[:space:]')"
kib=$(( (bytes + 1023) / 1024 ))

echo "Created: ${zip_path}"
echo "Entries: ${entries} files (${linted} PHP files linted)"
echo "Size:    ${bytes} bytes (${kib} KiB)"

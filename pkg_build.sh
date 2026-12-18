#!/usr/bin/env bash
# Build a Slackware-compatible .txz from source/ and write it to archive/.
#
# Usage:
#   ./pkg_build.sh
#
# The package name uses the version in plugins/zfs.rewrite.plg so the
# installer URL and the archive stay in step.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
SOURCE_DIR="$ROOT/source/zfs.rewrite"
ARCHIVE_DIR="$ROOT/archive"
PLG="$ROOT/plugins/zfs.rewrite.plg"

if [ ! -d "$SOURCE_DIR" ]; then
	echo "Source tree not found at:" >&2
	echo "  $SOURCE_DIR" >&2
	echo "Run ./copy_to_git.sh first." >&2
	exit 1
fi

version="$(sed -n 's/.*ENTITY version[[:space:]]*"\([^"]*\)".*/\1/p' "$PLG" | head -n 1)"
if [ -z "$version" ]; then
	echo "Could not read the version from $PLG" >&2
	exit 1
fi

output="$ARCHIVE_DIR/zfs.rewrite-${version}-x86_64-1.txz"
mkdir -p "$ARCHIVE_DIR"

staging="$(mktemp -d -t pkg_build.XXXXXX)"
trap 'rm -rf "$staging"' EXIT

echo "==> Staging $SOURCE_DIR"
COPYFILE_DISABLE=1 cp -R "$SOURCE_DIR/" "$staging/"

find "$staging" \( \
	-name ".DS_Store" -o \
	-name "._*"       -o \
	-name "sftp-config.json" -o \
	-name "zfs.rewrite.plg" \
	\) -delete
find "$staging" -name ".claude" -type d -prune -exec rm -rf {} + 2>/dev/null || true

chmod -R 0755 "$staging"

echo "==> Building $output"
# Plain ustar with no macOS attributes, such as com.apple.quarantine.
COPYFILE_DISABLE=1 tar -C "$staging" --format ustar --no-xattrs --no-mac-metadata --no-fflags --uid 0 --gid 0 --uname root --gname root -cJf "$output" .

echo "==> Wrote $(du -h "$output" | awk '{print $1}')"
echo "MD5: $(md5 -q "$output")"

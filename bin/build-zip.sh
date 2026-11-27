#!/usr/bin/env bash
# Build the WordPress.org release zip from a committed revision (default HEAD):
#   bin/build-zip.sh [rev]   ->  build/valkey-object-cache-<version>.zip
# Files marked export-ignore in .gitattributes (tests, tooling, CI) are left out.
set -euo pipefail
cd "$(dirname "$0")/.."
command -v gum >/dev/null || { echo "gum is required" >&2; exit 1; }

rev=${1:-HEAD}
if [ "$rev" = HEAD ] && [ -n "$(git status --porcelain)" ]; then
  gum style --foreground 214 "! Uncommitted changes are not in the zip; it is built from HEAD."
fi
version=$(git show "$rev:valkey-object-cache.php" | sed -n 's/^ \* Version: *//p')
stable=$(git show "$rev:readme.txt" | sed -n 's/^Stable tag: *//p')
[ -n "$version" ] || { gum style --foreground 196 "✗ no Version header at $rev"; exit 1; }
[ "$version" = "$stable" ] || { gum style --foreground 196 "✗ Version $version and readme.txt Stable tag $stable differ"; exit 1; }

mkdir -p build
zip="build/valkey-object-cache-$version.zip"
gum spin --title "Archiving $rev" -- git archive --format=zip --prefix=valkey-object-cache/ -o "$zip" "$rev"
gum style --foreground 42 "✓ $zip ($(du -h "$zip" | cut -f1), $(unzip -Z1 "$zip" | grep -vc '/$') files)"

#!/usr/bin/env bash
set -euo pipefail

wordpress_dir=$(cd -- "$(dirname -- "$0")" && pwd)
root=$(cd -- "$wordpress_dir/../.." && pwd)
output=${1:-"$root/dist/eitaa-dashboard-0.1.0.zip"}
mkdir -p -- "$(dirname -- "$output")"
output="$(cd -- "$(dirname -- "$output")" && pwd)/$(basename -- "$output")"

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
plugin="$work/eitaa-dashboard"
mkdir -p "$plugin/core"
cp "$wordpress_dir/eitaa-dashboard/"{eitaa-dashboard.php,uninstall.php} "$plugin/"
cp -R "$wordpress_dir/eitaa-dashboard/src" "$plugin/src"
cp "$root/packages/core/composer.json" "$plugin/core/"
cp -R "$root/packages/core/src" "$plugin/core/src"

php "$wordpress_dir/prefix-core.php" "$plugin/core"
composer --working-dir="$plugin/core" dump-autoload --no-dev --classmap-authoritative --no-interaction
(cd "$work" && zip -qr plugin.zip eitaa-dashboard)
unzip -tq "$work/plugin.zip"
mv -f -- "$work/plugin.zip" "$output"
printf '%s\n' "$output"

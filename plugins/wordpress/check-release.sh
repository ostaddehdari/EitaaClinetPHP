#!/usr/bin/env bash
set -euo pipefail

wordpress_dir=$(cd -- "$(dirname -- "$0")" && pwd)
root=$(cd -- "$wordpress_dir/../.." && pwd)
artifact=${1:-"$root/dist/eitaa-dashboard-0.1.0.zip"}

composer --working-dir="$root/packages/core" validate --strict
composer --working-dir="$root/packages/core" install --no-interaction --no-progress
composer --working-dir="$root/packages/core" test
find "$root/packages/core/src" "$root/packages/core/tests" "$root/packages/core/examples" "$wordpress_dir"     -type f -name '*.php' -print0 | xargs -0 -r -n 1 php -l

"$wordpress_dir/build-plugin.sh" "$artifact"
inspection=$(mktemp -d)
trap 'rm -rf -- "$inspection"' EXIT
unzip -q "$artifact" -d "$inspection"
php "$wordpress_dir/tests/connection.php" "$inspection/eitaa-dashboard"
php -r '
    require $argv[1];
    require $argv[2];
    if (!class_exists("Ostaddehdari\\EitaaClient\\EitaaClient")
        || !class_exists("Ostaddehdari\\EitaaDashboard\\Vendor\\EitaaClient\\EitaaClient")) {
        fwrite(STDERR, "The bundled and standalone cores could not load together.\n");
        exit(1);
    }
    echo "Bundled and standalone core namespaces coexist.\n";
' "$root/packages/core/vendor/autoload.php" "$inspection/eitaa-dashboard/core/vendor/autoload.php"

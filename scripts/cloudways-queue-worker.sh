#!/usr/bin/env bash

set -euo pipefail

app_directory="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php_binary="${CLOUDWAYS_PHP_BINARY:-/usr/bin/php8.5}"

cd "$app_directory"

exec flock -n -E 0 "$app_directory/storage/framework/cloudways-queue-worker.lock" \
    "$php_binary" artisan queue:work database \
    --queue=pdf,default --sleep=2 --tries=3 --timeout=900 --no-interaction

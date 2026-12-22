#!/usr/bin/env bash
set -Eeuo pipefail

app="$HOME/luxquote/public_html"
state="$HOME/luxquote/private_html/github-deploy"
stage="${1:?Release staging directory required}"
revision="${2:?Release revision required}"
php=/usr/bin/php8.5
baseline="$state/baseline.sha256"

[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { echo 'Invalid release revision.' >&2; exit 1; }
[[ "$stage" == "$state"/incoming-* && -d "$stage" ]] || { echo 'Invalid staging directory.' >&2; exit 1; }
mkdir -p "$state/backups"
chmod 700 "$state" "$state/backups"
exec 9>"$state/deploy.lock"
flock -n 9 || { echo 'Another deployment is running.' >&2; exit 1; }
cd "$app"
[ -f "$baseline" ] || { echo 'Deployment baseline missing; check the live files before initializing it.' >&2; exit 1; }
[ -f "$stage/.deploy-manifest.sha256" ] || { echo 'Release manifest missing.' >&2; exit 1; }
sha256sum --quiet -c "$baseline" || { echo 'Live files differ from the last deployed baseline; deploy stopped.' >&2; exit 1; }
(cd "$stage" && sha256sum --quiet -c .deploy-manifest.sha256) || { echo 'Release verification failed.' >&2; exit 1; }
while IFS= read -r path; do
    [ -f "$stage/$path" ] || { echo "Previously managed file removed: $path. Review removal manually." >&2; exit 1; }
done < <(cut -c 67- "$baseline")

# Read migration names without loading or executing migration files.
pending="$($php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config("database.default") !== "mysql" || config("database.connections.mysql.database") !== "bhgsbsqfmx") { fwrite(STDERR, "Unexpected production database; deploy stopped.\n"); exit(1); }
$migrator = app("migrator");
$ran = $migrator->getRepository()->getRan();
foreach ($migrator->getMigrationFiles([$argv[1]]) as $name => $path) { if (!in_array($name, $ran, true)) { echo $name, "\n"; } }
' "$stage/database/migrations")"
if [ -n "$pending" ]; then
    printf 'Database bhgsbsqfmx: pending migrations require manual review and a separately approved forward migration; no migration was run:\n%s\n' "$pending" >&2
    exit 1
fi

backup="$state/backups/$(date -u +%Y%m%dT%H%M%SZ)-$revision"
mkdir -m 700 "$backup"
echo 'Database bhgsbsqfmx: requesting a non-destructive queue restart and waiting for active PDF work.'
"$php" artisan queue:restart --no-interaction
exec 8>"$app/storage/framework/cloudways-queue-worker.lock"
flock -w 960 8 || { echo 'Timed out waiting for the PDF worker.' >&2; exit 1; }

# Never take a site out of maintenance mode that was already down.
[ ! -f storage/framework/down ] || { echo 'Application is already in maintenance mode; deploy stopped.' >&2; exit 1; }
"$php" artisan down --no-interaction
mutation_started=0
cleanup() {
    result=$?
    if [ "$result" -ne 0 ] && [ "$mutation_started" -eq 0 ]; then
        "$php" artisan up --no-interaction || true
    elif [ "$result" -ne 0 ]; then
        echo "Deployment failed after files changed; maintenance remains enabled. Replaced files are backed up in $backup." >&2
    fi
}
trap cleanup EXIT
mutation_started=1
rsync -rlt --no-perms --no-owner --no-group --omit-dir-times --backup --backup-dir="$backup" \
    --exclude='/.deploy-manifest.sha256' --exclude='/storage/' --exclude='/.env' \
    --exclude='/public/storage' --exclude='/public/hot' --exclude='/bootstrap/cache/' \
    --include='/scripts/cloudways-queue-worker.sh' --exclude='/scripts/*' \
    "$stage/" "$app/"
"$php" artisan config:clear --no-interaction
"$php" artisan package:discover --no-interaction
"$php" artisan route:clear --no-interaction
"$php" artisan view:clear --no-interaction
echo 'Database bhgsbsqfmx: running the non-destructive production health check.'
"$php" artisan app:production-health-check --no-interaction
cp "$stage/.deploy-manifest.sha256" "$baseline.tmp"
mv "$baseline.tmp" "$baseline"
printf '%s\n' "$revision" > "$state/current-revision"
"$php" artisan up --no-interaction
trap - EXIT
echo "Deployment $revision completed. The Cloudways cron will restart the PDF worker."

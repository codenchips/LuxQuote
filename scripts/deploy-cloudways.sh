#!/usr/bin/env bash
set -Eeuo pipefail
umask 022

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
# Only these exact, reviewed forward migrations may run automatically. Any other
# pending migration must be reviewed and explicitly added to a future release.
while IFS= read -r migration; do
    [ -n "$migration" ] || continue
    case "$migration" in
        2026_12_23_101622_add_salesforce_status_to_projects_table)
            expected=ad3c819733e7ae5f0dcdb1b5c7c7139c7b77641b3642a8443df45acf1dc7c838 ;;
        2026_12_23_110635_add_business_units_to_users_and_projects)
            expected=cea612dec89be52a6961c1cac421f3215045001464ea23f9f83d1a0711f79400 ;;
        *) printf 'Database bhgsbsqfmx: unreviewed pending migration %s; deployment stopped.\n' "$migration" >&2; exit 1 ;;
    esac
    printf '%s  %s\n' "$expected" "$stage/database/migrations/$migration.php" | sha256sum --quiet -c - || {
        echo "Reviewed migration differs from the approved version: $migration" >&2; exit 1;
    }
done <<< "$pending"

backup="$(mktemp -d "$state/backups/$(date -u +%Y%m%dT%H%M%SZ)-$revision-XXXXXX")"
echo 'Database bhgsbsqfmx: requesting a non-destructive queue restart and waiting for active PDF work.'
"$php" artisan queue:restart --no-interaction
exec 8>"$app/storage/framework/cloudways-queue-worker.lock"
flock -w 960 8 || { echo 'Timed out waiting for the PDF worker.' >&2; exit 1; }

# Never take a site out of maintenance mode that was already down.
[ ! -f storage/framework/down ] || { echo 'Application is already in maintenance mode; deploy stopped.' >&2; exit 1; }
"$php" artisan down --no-interaction
mutation_started=0
dump_path=''
cleanup() {
    result=$?
    if [ -n "$dump_path" ]; then
        rm -f -- "$dump_path"
    fi
    rm -f -- "$backup/database.sql.gz.tmp"
    if [ "$result" -ne 0 ] && [ "$mutation_started" -eq 0 ]; then
        "$php" artisan up --no-interaction || true
    elif [ "$result" -ne 0 ]; then
        echo "Deployment failed after files changed; maintenance remains enabled. File and database backups are in $backup." >&2
    fi
}
trap cleanup EXIT

# Block database imports and let in-flight application requests and guarded
# scheduled jobs finish before taking the snapshot. Do not truncate lock files.
for lock in luxquote-database-import.lock luxquote-database-requests.lock; do
    [ -f "storage/framework/$lock" ] || touch "storage/framework/$lock"
done
exec 7<storage/framework/luxquote-database-import.lock
flock -w 60 7 || { echo 'Timed out waiting for a database import.' >&2; exit 1; }
exec 6<storage/framework/luxquote-database-requests.lock
flock -w 60 6 || { echo 'Timed out waiting for active database requests.' >&2; exit 1; }

echo 'Database bhgsbsqfmx: creating a non-destructive pre-deployment backup.'
dump_path="$($php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
if ($db->getDriverName() !== "mysql" || $db->getDatabaseName() !== "bhgsbsqfmx") { fwrite(STDERR, "Unexpected production database; backup stopped.\n"); exit(1); }
$nonTransactional = $db->select("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND TABLE_TYPE = ? AND (ENGINE IS NULL OR ENGINE <> ?)", ["BASE TABLE", "InnoDB"]);
if ($nonTransactional !== []) { fwrite(STDERR, "Non-InnoDB tables prevent a consistent backup; deployment stopped.\n"); exit(1); }
$pending = explode("\n", $argv[1]);
$columns = [
    "2026_12_23_101622_add_salesforce_status_to_projects_table" => [["projects", "salesforce_status"]],
    "2026_12_23_110635_add_business_units_to_users_and_projects" => [["users", "business_units"], ["projects", "business_unit"]],
];
foreach ($pending as $migration) {
    foreach ($columns[$migration] ?? [] as [$table, $column]) {
        if (Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
            fwrite(STDERR, "A pending migration column already exists: {$table}.{$column}; deployment stopped.\n"); exit(1);
        }
    }
}
echo app(App\Services\DatabaseBackup::class)->createDump();
' "$pending")"
[ -s "$dump_path" ] || { echo 'Database dump is missing or empty.' >&2; exit 1; }
(umask 077; gzip -c -- "$dump_path" > "$backup/database.sql.gz.tmp")
gzip -t "$backup/database.sql.gz.tmp" || { echo 'Database backup failed integrity verification.' >&2; exit 1; }
mv -- "$backup/database.sql.gz.tmp" "$backup/database.sql.gz"
rm -f -- "$dump_path"
dump_path=''
echo "Database backup verified: $backup/database.sql.gz"

mutation_started=1
rsync -rlt --no-perms --no-owner --no-group --omit-dir-times --backup --backup-dir="$backup" \
    --exclude='/.deploy-manifest.sha256' --exclude='/storage/' --exclude='/.env' \
    --exclude='/public/storage' --exclude='/public/hot' --exclude='/bootstrap/cache/' \
    --include='/scripts/cloudways-queue-worker.sh' --exclude='/scripts/*' \
    "$stage/" "$app/"
while IFS= read -r migration; do
    [ -n "$migration" ] || continue
    echo "Database bhgsbsqfmx: applying reviewed, non-destructive forward migration $migration."
    "$php" artisan migrate --path="database/migrations/$migration.php" --force --no-interaction
done <<< "$pending"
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

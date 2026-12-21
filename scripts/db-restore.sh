#!/bin/bash
# Restores a backups/*.sql.gz (or deploy-dumps/*/database.sql.gz) dump into the running `db`
# container, replacing the current database: the file is verified first, app, scheduler and backup
# are stopped, the database is dropped and recreated (dumps hold no DROP/CREATE, so tables made
# after the dump would otherwise survive and break the next migrate), the dump is imported, and the
# services start again (the app entrypoint migrates). Usage: scripts/db-restore.sh <file> [--yes]
# Needs bash for pipefail; re-executes itself under bash when started with sh.
[ -n "${BASH_VERSION:-}" ] || exec bash "$0" "$@"
set -euo pipefail

file="${1:-}"
confirmed="${2:-}"

cd "$(dirname "$0")/.."
. scripts/lib.sh

if [ -z "$file" ] || [ ! -f "$file" ]; then
    echo "Usage: scripts/db-restore.sh <backups/file.sql.gz> [--yes]" >&2
    exit 1
fi

if ! gzip -t "$file"; then
    echo "ERROR: $file is not a valid gzip file; nothing was changed" >&2
    exit 1
fi

if [ "$confirmed" != "--yes" ]; then
    printf "This will DROP '%s' and REPLACE it with the contents of %s. Continue? [y/N] " "$DB_DATABASE" "$file"
    read -r reply
    case "$reply" in
        y|Y|yes|YES) ;;
        *) echo "Aborted."; exit 1 ;;
    esac
fi

if ! db_up; then
    echo "ERROR: database unavailable; nothing was changed" >&2
    exit 1
fi

# Keep the current charset and collation for the recreated database.
charset=$(docker compose exec -T db sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mariadb -u root -N -B -e "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = \"$MYSQL_DATABASE\""' || true)
cs=$(printf '%s' "$charset" | cut -f1)
co=$(printf '%s' "$charset" | cut -f2)
case "$cs$co" in
    *[!A-Za-z0-9_]*|'') cs=utf8mb4; co=utf8mb4_unicode_ci ;;
esac

echo "Stopping app, scheduler and backup ..."
# The restarted scheduler must wait for the app's migrate, not find this boot's old ready marker.
docker compose exec -T app rm -f storage/framework/cache/.ready 2>/dev/null || true
docker compose stop app scheduler backup

echo "Recreating '$DB_DATABASE' ..."
docker compose exec -T db sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mariadb -u root -e "DROP DATABASE IF EXISTS \`$MYSQL_DATABASE\`; CREATE DATABASE \`$MYSQL_DATABASE\` CHARACTER SET $0 COLLATE $1"' "$cs" "$co"

echo "Restoring $file into '$DB_DATABASE' ..."
if ! gunzip -c "$file" | db_exec mariadb; then
    echo "ERROR: import failed. '$DB_DATABASE' is empty or partial and app, scheduler and backup are STOPPED." >&2
    echo "Fix the cause and run this script again; do not start the app on this database." >&2
    exit 1
fi

echo "Starting app, scheduler and backup ..."
docker compose up -d app scheduler backup

echo "Done. If a failed deploy left the site in maintenance mode, run: docker compose exec app php artisan up"

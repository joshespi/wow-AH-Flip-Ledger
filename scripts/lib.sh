# Shared setup for db-backup.sh / db-restore.sh / deploy.sh. Source, don't execute,
# from the repo root.
. scripts/env.sh
require_env

DB_DATABASE=$(env_value DB_DATABASE)

if [ -z "$DB_DATABASE" ]; then
    echo "DB_DATABASE is not set in .env" >&2
    exit 1
fi

# db_exec <client> [args]: runs a MariaDB client in the `db` container as root against the app's
# database, reading stdin. Used for mariadb-dump and mariadb.
db_exec() {
    docker compose exec -T db sh -c 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; c=$1; shift; exec "$c" "$@" -u root "$MYSQL_DATABASE"' sh "$@"
}

# db_up: starts the `db` container if needed and waits for it to be healthy.
db_up() {
    docker compose up -d --no-recreate --wait --wait-timeout 120 db
}

# db_dump_gz <file.sql.gz> [sync]: dumps the database to a gzipped file and verifies it (the dump
# ends with "Dump completed", gzip -t passes); with `sync` also flushes it to disk. Dumps to a file
# first so a failing mariadb-dump cannot hide behind a successful gzip. On failure removes the
# partial files and returns 1. Same flags and checks as docker/backup/backup.sh dump(); change
# both together.
db_dump_gz() {
    dump_gz=$1
    dump_sql=${dump_gz%.gz}
    if db_exec mariadb-dump --single-transaction --quick --routines --default-character-set=utf8mb4 > "$dump_sql" \
        && tail -c 300 "$dump_sql" | grep -q 'Dump completed' \
        && gzip "$dump_sql" && gzip -t "$dump_gz" \
        && { [ "${2:-}" != sync ] || sync -f "$dump_gz"; }; then
        return 0
    fi
    rm -f "$dump_sql" "$dump_gz"
    return 1
}

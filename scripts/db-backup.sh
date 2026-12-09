#!/bin/sh
# Dumps the `db` container's database to backups/, gzipped and timestamped.
# Usage: scripts/db-backup.sh
set -eu
umask 077

cd "$(dirname "$0")/.."
. scripts/lib.sh

mkdir -p backups
out="backups/${DB_DATABASE}-$(date +%Y%m%d_%H%M%S).sql.gz"

echo "Backing up '$DB_DATABASE' to $out ..."
db_dump_gz "$out" || { echo "ERROR: dump failed" >&2; exit 1; }

echo "Done: $out ($(du -h "$out" | cut -f1))"

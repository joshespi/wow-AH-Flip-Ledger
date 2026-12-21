#!/bin/sh
# First-run setup: creates .env from .env.example, fills the blank secrets, starts the stack.
# Reruns are safe: only blank values are filled, so a live secret is never rotated.
# Usage: scripts/setup.sh [--no-start]
set -eu

cd "$(dirname "$0")/.."
. scripts/env.sh

[ -f .env ] || cp .env.example .env

# Secrets: owner read/write, group read for the container's www-data (gid 33, php image), which
# reads .env through the read-only bind mount. Linux only: Docker Desktop ignores host modes.
WWW_GID=33
if [ "$(uname -s)" = Linux ]; then
    chmod 640 .env
    chgrp "$WWW_GID" .env 2>/dev/null ||
        echo "WARNING: could not give .env group $WWW_GID; the app may not read it. Run: sudo chgrp $WWW_GID .env" >&2
fi

rand() { head -c 96 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "$1"; }

fill() {
    key="$1"
    val="$2"
    grep -q "^${key}=$" .env || return 0
    awk -v k="$key" -v v="$val" 'BEGIN { FS = OFS = "=" } $1 == k && NF == 2 && $2 == "" { print k "=" v; next } { print }' .env | (umask 077; cat > .env.tmp)
    cat .env.tmp > .env
    rm .env.tmp
}

fill APP_KEY "base64:$(head -c 32 /dev/urandom | base64)"
fill DB_PASSWORD "$(rand 24)"
fill DB_ROOT_PASSWORD "$(rand 24)"

if [ "${1:-}" = "--no-start" ]; then
    echo ".env ready."
    exit 0
fi

docker compose up -d --build
echo "Up at $(env_value APP_URL) (first start installs dependencies and builds assets; watch: docker compose logs -f app)"

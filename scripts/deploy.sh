#!/bin/sh
# Brings the running stack up to date with the tip of main, or with one tag or commit: rebuilds
# images only when Docker files changed, lets the app entrypoint run composer, npm, build, migrate
# and caches, and checks /up through nginx.
#
# Usage: scripts/deploy.sh [--no-pull] [--rebuild] [--ref REF | --status]
#   --ref REF    check out REF (tag or sha) on a detached HEAD instead of pulling main;
#                DEPLOY_REF=REF does the same (what CI uses, via deploy-app on the server)
#   --status     report whether the last attempt needs manual recovery (never changes code)
#   --no-pull    redeploy what is checked out
#   --rebuild    rebuild images even when Docker files did not change
#
# When something changes the site is in maintenance mode (/up still answers) from before the checkout
# until /up passes; a failed deploy leaves it down. Then the newest DUMP_KEEP pre-deploy dumps stay.
# A --ref older than what is checked out is refused unless ALLOW_DOWNGRADE=1: the database may
# already be on a newer schema.
# DEPLOY_REMOTE (default origin) and DEPLOY_BRANCH (default main) pick what to pull.
#
# Everything runs inside main() so the shell parses the whole file up front: the checkout below
# can rewrite this very script mid-run, and sh otherwise reads scripts as it goes.
set -eu

cd "$(dirname "$0")/.."
. scripts/lib.sh

# Records the guarded attempt's previous commit, target commit and verified dump. Git-ignored.
STATE=.deploy-previous

# Pre-deploy dumps, one folder per attempt. Git-ignored. After a successful deploy only the newest
# DUMP_KEEP stay; a failed deploy prunes nothing. The scheduled backup service is the real history.
DUMP_DIR=deploy-dumps
DUMP_KEEP=5

# Paths whose change means the images or service definitions need rebuilding.
BUILD_PATHS="docker docker-compose.yml"

main() {
    pull=1
    force_build=0
    ref=${DEPLOY_REF:-}
    remote=${DEPLOY_REMOTE:-origin}
    show_status=0
    while [ $# -gt 0 ]; do
        case "$1" in
            --no-pull) pull=0 ;;
            --rebuild) force_build=1 ;;
            --ref) [ $# -ge 2 ] || usage; ref=$2; shift ;;
            --status) show_status=1 ;;
            *) usage ;;
        esac
        shift
    done

    lock

    if [ "$show_status" = 1 ]; then
        check_status
        return
    fi

    # Refuse to deploy over hand-edits to tracked files; a checkout would fail halfway or keep a
    # stale hotfix. Untracked files (.env, db_data, backups, node_modules, public/build) are fine.
    changes=$(git status --porcelain --untracked-files=no)
    if [ -n "$changes" ]; then
        echo "ERROR: tracked files were edited here; commit or discard them first:" >&2
        git status --short --untracked-files=no >&2
        exit 1
    fi

    before=$(git rev-parse HEAD)
    target=$before
    if [ -n "$ref" ]; then
        echo "==> fetch $ref"
        git fetch --quiet --force --tags "$remote"
        target=$(git rev-parse --verify --end-of-options "$ref^{commit}")
        if [ "$target" != "$before" ] && git merge-base --is-ancestor "$target" "$before" \
            && [ "${ALLOW_DOWNGRADE:-0}" != 1 ]; then
            echo "ERROR: $ref is older than the deployed $(short "$before"); set ALLOW_DOWNGRADE=1 to deploy it anyway" >&2
            exit 1
        fi
    elif [ "$pull" = 1 ]; then
        branch=${DEPLOY_BRANCH:-main}
        echo "==> fetch $remote/$branch"
        git fetch --quiet "$remote" "$branch"
        upstream=$(git rev-parse --verify 'FETCH_HEAD^{commit}')
        if ! git merge-base --is-ancestor "$upstream" "$before"; then
            if ! git merge-base --is-ancestor "$before" "$upstream"; then
                echo "ERROR: cannot fast-forward to $remote/$branch" >&2
                exit 1
            fi
            target=$upstream
        fi
    fi

    # Nothing changes on a no-op run (same commit, no --rebuild): no dump, no recovery record.
    recorded=0
    if [ "$before" != "$target" ] || [ "$force_build" = 1 ]; then
        recorded=1
        backup_file=$(database_dump "$before" "$target")
        echo "==> verified pre-deploy database dump: $backup_file"

        # The app uses bind-mounted code and its entrypoint runs migrations on startup.
        # Persist the guard before changing that code or running compose up, including on retries.
        record_deploy "$before" "$target" "$backup_file"
        trap 'status=$?; if [ "$status" -ne 0 ]; then recovery_details "$before" "$target" "$backup_file"; fi' 0
    else
        echo "==> nothing to deploy; skipping the pre-deploy dump"
    fi

    # New code must not serve requests on the old vendor/, caches and schema while the images build
    # and migrations run. /up stays reachable in maintenance mode (the framework exempts it), so the
    # health check below still works. Cleared only after /up passes; a failed deploy stays down.
    if [ "$recorded" = 1 ]; then
        maintenance_on
    fi

    if [ -n "$ref" ]; then
        echo "==> checkout $ref"
        git checkout --quiet --detach "$target"
    elif [ "$before" != "$target" ]; then
        git merge --ff-only --quiet "$target"
    fi
    echo "==> $(short "$before") -> $(short "$target")"

    rebuild=$force_build
    # shellcheck disable=SC2086
    if [ "$before" != "$target" ] && ! git diff --quiet "$before" "$target" -- $BUILD_PATHS; then
        echo "==> Docker files changed since $(short "$before")"
        rebuild=1
    fi

    # A recreated container must not find the last run's marker before its entrypoint clears it.
    if [ "$recorded" = 1 ]; then
        app rm -f storage/framework/cache/.ready 2>/dev/null || true
    fi

    app_before=$(docker compose ps -q app)
    if [ "$rebuild" = 1 ]; then
        echo "==> docker compose up -d --build"
        BUILDX_NO_DEFAULT_ATTESTATIONS=1 docker compose up -d --build --remove-orphans
    else
        echo "==> docker compose up -d"
        docker compose up -d --remove-orphans
    fi

    # The entrypoint (composer, npm, build, migrate, optimize) only runs when the container starts.
    # Bind-mounted code changed under a container compose did not recreate: restart it to rerun it.
    if [ "$before" != "$target" ] && [ "$app_before" = "$(docker compose ps -q app)" ]; then
        echo "==> restart app"
        docker compose restart app
    fi

    # The entrypoint touches this marker when its pass is done.
    echo "==> waiting for app entrypoint"
    if ! retry 100 docker compose exec -T app test -f storage/framework/cache/.ready; then
        echo "app did not become ready; check: docker compose logs app" >&2
        exit 1
    fi

    # Keep php-fpm workers (www-data) able to write what the root-run steps created.
    app sh -c 'chown -R www-data:www-data storage bootstrap/cache' || true

    # schedule:work keeps the old code loaded; nginx reads its template only at start; backup runs
    # its bind-mounted script in one long-lived shell.
    echo "==> restart scheduler, nginx and backup"
    docker compose restart scheduler nginx backup

    smoke_test
    # This attempt finished: nothing left to recover. A no-op run keeps an earlier failed record.
    if [ "$recorded" = 1 ]; then
        # The deploy itself succeeded: clear the record first, so a failing `artisan up` reports only that.
        rm -f "$STATE"
        trap - 0
        maintenance_off
        prune_dumps
    fi
    echo "Deployed $(short "$target")."
}

usage() {
    echo "Usage: $0 [--no-pull] [--rebuild] [--ref REF | --status]" >&2
    exit 2
}

short() { git rev-parse --short "$1"; }

app() { docker compose exec -T app "$@"; }

# Keep deploy dumps separate from the daily backup files and their retention schedule.
# db_dump_gz (scripts/lib.sh) does the dump and its checks.
database_dump() {
    umask 077
    echo "==> taking pre-deploy database dump" >&2
    if ! db_up >&2; then
        echo "ERROR: database unavailable for the pre-deploy dump" >&2
        return 1
    fi
    # Not backups/: Docker creates that root-owned for the backup service, so the deploy user can't write there.
    if ! mkdir -p "$DUMP_DIR" || [ ! -w "$DUMP_DIR" ]; then
        echo "ERROR: $DUMP_DIR is not writable by $(id -un); deployment stopped before checkout" >&2
        return 1
    fi
    dump_dir=$(mktemp -d "$DUMP_DIR/$(date -u +%Y%m%d_%H%M%S)-$1-to-$2-XXXXXXXX") || return 1
    if db_dump_gz "$dump_dir/database.sql.gz" sync >&2; then
        printf '%s\n' "$dump_dir/database.sql.gz"
        return 0
    fi

    rmdir "$dump_dir"
    echo "ERROR: pre-deploy database dump failed; deployment stopped before checkout" >&2
    return 1
}

# php artisan down on the still-running old code. Not fatal when the app is not running (the deploy
# may be what fixes it), but say so.
maintenance_on() {
    echo "==> maintenance mode on"
    if ! app php artisan down --retry=60; then
        echo "WARN: could not enable maintenance mode (app container not running?); continuing" >&2
    fi
}

maintenance_off() {
    echo "==> maintenance mode off"
    if ! app php artisan up; then
        echo "ERROR: /up passed but 'php artisan up' failed; the site may still answer 503" >&2
        exit 1
    fi
}

# Keeps the newest DUMP_KEEP attempt folders (names start with a UTC timestamp, so a reverse sort is
# newest first). Never fails the deploy.
prune_dumps() {
    old=$(ls -1 "$DUMP_DIR" 2>/dev/null | grep '^[0-9]\{8\}_[0-9]\{6\}-' | sort -r | tail -n "+$((DUMP_KEEP + 1))") || return 0
    for d in $old; do
        echo "==> pruning old pre-deploy dump $d"
        rm -rf "${DUMP_DIR:?}/$d" || true
    done
}

record_deploy() {
    state_tmp=$(mktemp "$STATE.XXXXXXXX")
    if ! printf 'guarded\n%s\n%s\n%s\n' "$1" "$2" "$3" > "$state_tmp" \
        || ! mv -f "$state_tmp" "$STATE" || ! sync -f "$STATE"; then
        rm -f "$state_tmp"
        echo "ERROR: could not persist deploy recovery state; deployment stopped before checkout" >&2
        return 1
    fi
}

check_status() {
    if [ ! -f "$STATE" ]; then
        echo "==> no recorded deployment needing recovery"
        return 0
    fi

    if ! { IFS= read -r phase && IFS= read -r previous && IFS= read -r target \
        && IFS= read -r backup_file; } < "$STATE" \
        || [ "$phase" != guarded ] || [ -z "$previous" ] || [ -z "$target" ] || [ -z "$backup_file" ]; then
        echo "ERROR: legacy or incomplete recovery state in $STATE" >&2
        return 1
    fi

    echo "ERROR: last deploy attempt needs manual recovery" >&2
    recovery_details "$previous" "$target" "$backup_file"
    return 1
}

recovery_details() {
    echo "The site may be in maintenance mode (503) until fixed: docker compose exec app php artisan up" >&2
    echo "Migrations may have run. Review the database before switching code or retrying." >&2
    echo "Previous commit: $1; target commit: $2; pre-deploy dump: $3" >&2
    echo "Manual recovery: docs/deploy-runner.md" >&2
}

# Runs the command up to N times, 3 s apart; fails if it never succeeds.
retry() {
    n=$1
    shift
    while ! "$@"; do
        n=$((n - 1))
        [ "$n" -gt 0 ] || return 1
        sleep 3
    done
}

# Two deploys at once would race on git, compose and the build. A second one waits up to 10 min.
lock() {
    exec 9>"${TMPDIR:-/tmp}/wow-flip-ledger-deploy.lock"
    if ! flock -w 600 9; then
        echo "ERROR: could not acquire the deploy lock; check flock and any running deploys" >&2
        exit 1
    fi
}

# Laravel's /up through nginx. trustHosts() pins Host to APP_URL, so send that host. A redirect
# (LEDGER_FORCE_HTTPS) still means Laravel answered.
smoke_test() {
    hostport=$(docker compose port nginx 80)
    addr=${hostport%:*}
    case "$addr" in 0.0.0.0|'[::]'|'') addr=127.0.0.1 ;; esac
    url="http://$addr:${hostport##*:}/up"
    host=$(env_value APP_DOMAIN)
    case "$host" in *'$'*|'') host=localhost ;; esac
    if ! retry 5 curl -fsS -o /dev/null --max-time 15 -H "Host: $host" "$url"; then
        echo "ERROR: health check $url (Host: $host) failed" >&2
        docker compose logs --tail 50 app >&2
        exit 1
    fi
    echo "==> /up OK"
}

main "$@"
exit

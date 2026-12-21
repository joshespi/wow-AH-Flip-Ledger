# Deploy runner and recovery

CI deploys a `v*` tag on main (or a merged PR labelled `deploy`, by sha). The `deploy` job in
`.github/workflows/ci.yml` runs on a self-hosted runner and does one thing: SSH to the app server
and run `deploy-app ledger <ref>`, which runs `scripts/deploy.sh` there.

```
GitHub (checks on hosted runners) -> self-hosted runner -> ssh forced command -> deploy-app -> scripts/deploy.sh
```

## Runner

- Self-hosted GitHub Actions runner with labels `self-hosted`, `homelab`, `ledger` (the `runs-on` of the
  `deploy` job). Register it for this repo only.
- Job runs in the `production` environment (GitHub: add a required reviewer there) and in the
  `deploy-ledger` concurrency group (one deploy at a time, none cancelled).
- The runner user holds an SSH private key (ci.yml: `/home/runner/.ssh/deploy`) used only for this.
  `DEPLOY_SSH` in ci.yml names the key; the server user and host come from the repository variable
  `DEPLOY_SSH_TARGET` (`user@host`). Keep them in step with the server.
- Fork PRs must not reach this runner: in repo settings require approval for workflows from outside
  contributors (Actions > General), and limit the runner group to this repo and to `main` / `v*` refs.
  A private repo needs neither.
- GitHub side: a ruleset limiting who may create `v*` tags. The gate only deploys a plain version tag
  (`^v[0-9][0-9A-Za-z.-]*$`) whose commit is on main, or a sha of a merged PR labelled `deploy`.

## Server

Needs: Docker with compose, git, `flock`, `curl`, a clone of this repo with `.env` (see README), and a
deploy user in the `docker` group who owns the clone.

`~/.ssh/authorized_keys` of the deploy user restricts the runner's key to one command:

```
restrict,command="/usr/local/bin/deploy-app" ssh-ed25519 AAAA... ci-deploy
```

`deploy-app` receives the client's command in `SSH_ORIGINAL_COMMAND` and must treat it as hostile. It
accepts exactly `ledger <ref>` where `<ref>` is a plain version tag or a 40-hex sha, and nothing else:

```sh
#!/bin/sh
# /usr/local/bin/deploy-app: forced command for the CI key.
set -eu
REPO=/srv/wow-flip-ledger   # placeholder: path of the clone

set -f                       # no globbing of the untrusted words
# shellcheck disable=SC2086
set -- ${SSH_ORIGINAL_COMMAND:-}
if [ $# -ne 2 ] || [ "$1" != ledger ]; then
    echo "usage: ledger <ref>" >&2; exit 2
fi
case "$2" in
    v[0-9]*) case "$2" in *[!0-9A-Za-z.-]*) echo "bad ref" >&2; exit 2 ;; esac ;;
    *) case "$2" in *[!0-9a-f]*) echo "bad ref" >&2; exit 2 ;; esac
       [ ${#2} -eq 40 ] || { echo "bad ref" >&2; exit 2; } ;;
esac
cd "$REPO"
exec env DEPLOY_REF="$2" scripts/deploy.sh
```

Never pass the command to a shell (`sh -c "$SSH_ORIGINAL_COMMAND"`), and never accept a ref starting with `-`
(the tag pattern above cannot). `restrict` turns off port, agent and X11 forwarding and the pty.

## scripts/deploy.sh

```
scripts/deploy.sh                # fast-forward to the tip of main
scripts/deploy.sh --ref <tag|sha>   # detached checkout (DEPLOY_REF does the same)
scripts/deploy.sh --status       # print the recovery record of the last attempt; changes nothing
scripts/deploy.sh --no-pull | --rebuild
```

An older `--ref` than the deployed commit is refused unless `ALLOW_DOWNGRADE=1` (the schema may be newer).
Tracked files edited on the server also stop it. Two deploys at once wait on a lock.

When something changes, in order:

1. Pre-deploy dump to `deploy-dumps/<utc>-<from>-to-<to>-<rand>/database.sql.gz` (verified), then the
   recovery record `.deploy-previous` (previous commit, target commit, dump path).
2. **Maintenance mode on** (`php artisan down` in the still-running old app), so new code never serves
   requests on the old vendor, caches and schema while images build and migrations run. `/up` stays
   reachable, so the health check still works.
3. Checkout, `docker compose up -d [--build]`, app entrypoint (composer, npm, build, migrate, optimize),
   restart of scheduler, nginx, backup, then the `/up` check through nginx.
4. **Maintenance mode off** only after `/up` passed, recovery record removed, then **dump prune**: the
   newest 5 folders in `deploy-dumps/` stay (`DUMP_KEEP` in the script). A failed deploy prunes nothing.
   The daily `backup` service is the real history.

A run with nothing to do (same commit, no `--rebuild`) takes no dump and does not touch maintenance mode.

## After a failed deploy

The job fails and the site **stays in maintenance mode (503)** on purpose; the log ends with the previous
commit, the target commit and the dump path. Do not just retry or switch refs: migrations may have run.

```sh
cd <clone>
scripts/deploy.sh --status               # prints the same record; exit 1 while a record exists
docker compose ps; docker compose logs --tail 100 app
git status; git rev-parse HEAD           # which code is checked out
```

Pick one:

- **Fix forward** (usual; migrations are additive): fix the cause, then `scripts/deploy.sh --ref <fixed>`
  (or `--no-pull` for the checked-out code). A successful run clears the record and maintenance mode.
- **Roll back code** only if the migrations that ran are compatible with the old code:
  `ALLOW_DOWNGRADE=1 scripts/deploy.sh --ref <previous>`.
- **Roll back data** (schema is incompatible or data is damaged): restore the dump named in the record.
  `scripts/db-restore.sh deploy-dumps/<dir>/database.sql.gz` checks the file (`gzip -t`), stops app,
  scheduler and backup, drops and recreates the database, imports it, and starts them again. Everything
  written since the dump is lost. Then check out the previous commit by hand
  (`git checkout --detach <previous>`), `docker compose up -d --build`, and `docker compose restart app`.
- Last resort, only once you are sure the state is fine: delete `.deploy-previous` to clear the record.

After any manual fix make sure the site is up again:

```sh
docker compose exec app php artisan up
curl -fsS -o /dev/null -H "Host: <APP_DOMAIN>" http://<APP_BIND>:8087/up && echo up  # APP_BIND from .env (127.0.0.1 if unset)
```

If the `docker compose exec` fails because the app container is not running, start it first
(`docker compose up -d app`; its entrypoint migrates), then run `php artisan up`.

`--status` with no record prints "no recorded deployment needing recovery".

## Scheduler start order

The app entrypoint writes the kernel boot id to `storage/framework/cache/.ready` when composer, build and
migrations are done; the scheduler waits for a marker holding the current boot id, so after a reboot it
ignores the previous boot's marker. Changes to `docker/php/entrypoint.sh` need `docker compose build app`.

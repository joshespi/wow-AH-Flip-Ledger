# .env helpers for the scripts. Source from the repo root (after cd), don't execute.

# require_env: stops unless .env exists.
require_env() {
    if [ ! -f .env ]; then
        echo "No .env found in $(pwd). Run scripts/setup.sh first." >&2
        exit 1
    fi
}

# env_value KEY: one value from .env, quotes and CR (a .env saved on Windows) stripped. Never
# source .env: its values may hold shell metacharacters.
env_value() {
    grep -m1 "^$1=" .env | cut -d= -f2- | tr -d '"\r' || true
}

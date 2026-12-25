#!/bin/sh
# Checks the desktop app's Go code in Docker: format, vet (Linux and Windows) and the tests, against a
# fake WoW folder and a fake site. The window itself is not covered.
set -eu

cd "$(dirname "$0")/.."
. scripts/docker.sh

docker build -q -t "$DESKTOP_IMAGE" docker/desktop >/dev/null

desktop_run '
    set -eu
    UNFORMATTED=$(gofmt -l main.go internal)
    [ -z "$UNFORMATTED" ] || { echo "run gofmt on: $UNFORMATTED" >&2; exit 1; }
    go vet ./internal/...
    GOOS=windows CGO_ENABLED=0 go vet -tags production ./...
    CGO_ENABLED=1 go test -race -count=1 ./internal/...
'

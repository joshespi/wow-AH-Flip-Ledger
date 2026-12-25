#!/bin/sh
# Builds the Windows desktop app and its installer in Docker, into desktop/dist/ (git-ignored).
#   scripts/build-desktop.sh                                       # for the real site
#   LEDGER_SITE=http://localhost:8087 scripts/build-desktop.sh     # for a local site; its window says so
#
# The version comes from desktop/VERSION. The site is fixed in the build. Unsigned: Windows shows a
# warning on first run.
set -eu

cd "$(dirname "$0")/.."
. scripts/docker.sh

VERSION=$(tr -d '\r\n' < desktop/VERSION)
printf '%s\n' "$VERSION" | grep -Eqx '[0-9]+\.[0-9]+\.[0-9]+' || {
    echo 'desktop/VERSION must contain an x.y.z release number' >&2
    exit 1
}

SITE=${LEDGER_SITE:-https://wowledger.joshespi.com}
printf '%s\n' "$SITE" | grep -Eqx 'https://[a-z0-9.-]+|http://localhost(:[0-9]+)?' || {
    echo 'LEDGER_SITE must be https://host or http://localhost:port, without a path' >&2
    exit 1
}

docker build -t "$DESKTOP_IMAGE" docker/desktop

desktop_run '
    set -eu
    VERSION=$1 SITE=$2
    WORK=$(mktemp -d)
    trap "rm -f rsrc_windows_amd64.syso" EXIT
    rm -rf dist && mkdir dist

    sed "s/@VERSION@/$VERSION/g" windows/app.manifest > "$WORK/app.manifest"
    sed "s/@VERSION@/$VERSION/g" windows/info.json > "$WORK/info.json"
    wails3 generate syso -arch amd64 -icon icon.ico \
        -manifest "$WORK/app.manifest" -info "$WORK/info.json" -out rsrc_windows_amd64.syso
    wails3 generate webview2bootstrapper -dir "$WORK"

    export GOOS=windows GOARCH=amd64 CGO_ENABLED=0
    go vet -tags production ./...
    go build -tags production -trimpath \
        -ldflags "-s -w -H windowsgui -X main.version=$VERSION -X main.site=$SITE" \
        -o dist/WoWFlipLedger.exe .

    makensis -V2 -WX "-DVERSION=$VERSION" "-DWEBVIEW2=$WORK/MicrosoftEdgeWebview2Setup.exe" \
        windows/installer.nsi
    cd dist && sha256sum WoWFlipLedger-Setup-*.exe > SHA256SUMS && ls -l && cat SHA256SUMS
' build "$VERSION" "$SITE"
echo "Built for $SITE"

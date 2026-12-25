# Builds the Windows desktop app (desktop/): Go cross-compiles it without cgo, NSIS makes the
# installer, and the wails3 CLI supplies the exe resources and the WebView2 bootstrapper.
FROM golang:1.27-bookworm

# Keep in step with desktop/go.mod.
ARG WAILS_VERSION=v3.2.0

RUN apt-get update \
    && apt-get install -y --no-install-recommends nsis \
    && rm -rf /var/lib/apt/lists/*

RUN CGO_ENABLED=0 go install "github.com/wailsapp/wails/v3/cmd/wails3@${WAILS_VERSION}"

# The build runs as the calling user, so its caches go to a mounted folder.
ENV GOCACHE=/cache/build GOMODCACHE=/cache/mod HOME=/tmp GOFLAGS=-buildvcs=false
WORKDIR /repo/desktop

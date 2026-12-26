#!/bin/sh
# Loads the addon under Lua 5.1 with stubbed WoW APIs, against the sample feed in fixtures/feed.lua,
# and drives the recorder with simulated game events. Needs Docker only. Checks logic and load
# errors, not the UI or real client behaviour in game.
# Also writes addon/tests/out/WowFlipLedger.lua, the saved variables of a Forever session
# with two auction houses (houses.lua).
set -eu

cd "$(dirname "$0")/../.."
. scripts/docker.sh
mkdir -p addon/tests/out

alpine_run '
    set -e
    apk add --no-cache lua5.1 >/dev/null
    for f in addon/WowFlipLedger/*.lua addon/tests/fixtures/feed.lua; do luac5.1 -p "$f" || exit 1; done
    echo "syntax ok"
    lua5.1 addon/tests/run.lua addon/tests/fixtures/feed.lua addon/WowFlipLedger addon/tests/fixtures/import.txt
    lua5.1 addon/tests/recorder.lua addon/WowFlipLedger
    lua5.1 addon/tests/prices.lua addon/WowFlipLedger
    lua5.1 addon/tests/houses.lua addon/WowFlipLedger addon/tests/out/WowFlipLedger.lua
    lua5.1 addon/tests/vendor.lua addon/WowFlipLedger
    lua5.1 addon/tests/minimap.lua addon/WowFlipLedger
'

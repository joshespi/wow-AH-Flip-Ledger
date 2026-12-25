# Desktop app release

The Windows app (`desktop/`) ships as a GitHub Release. `/setup` links to it; the site serves no binaries.

## First release (once)

1. Decide on signing (PLAN.md Phase 25, chunk 4). Unsigned, Windows shows a big warning on first run.
2. Deploy the site version that has the API, then set `LEDGER_DESKTOP=true` in the production `.env` and move the "Last updated" date on the privacy page.
3. Release addon 1.8.0 or later (`docs/addon-release.md`): older ones ignore the data the app puts into the game.

## Each release

1. Bump `desktop/VERSION`.
2. `scripts/test-desktop.sh`, then `scripts/build-desktop.sh`. Install `desktop/dist/WoWFlipLedger-Setup-<version>.exe` on a PC and try connect, upload and uninstall.
3. Commit, merge to main, and push the tag `desktop-v<version>`. `publish-desktop.yml` tests, builds and makes the release.
4. Set `LEDGER_DESKTOP_VERSION=<version>` in the production `.env` and restart the app. Installed apps then offer the update, and `/setup` links to that release.
5. Only when an old app would do harm: `LEDGER_DESKTOP_MIN_VERSION=<version>` makes older ones stop until they are updated.

## Trying it against a local site

```bash
LEDGER_SITE=http://localhost:8087 scripts/build-desktop.sh
```

The window says "Test build for localhost:8087". A connection to one site is never used with another.

# Addon release (CurseForge)

The addon ships through CurseForge project 1783753 (`X-Curse-Project-ID` in `WowFlipLedger.toc`, the default in `scripts/publish-curseforge.sh`). The public project page text lives in [`addon/CURSEFORGE.md`](../addon/CURSEFORGE.md).

## Setup (once)

Create an API token at https://www.curseforge.com/account/api-tokens. Export it as `CURSEFORGE_TOKEN` to publish by hand, or store it as the `CF_API_KEY` secret for `publish-addon.yml`. Never commit it.

## Each release

1. Bump the shared release number in [`src/VERSION`](../src/VERSION) and add a matching `## x.y.z` section to `addon/CHANGELOG.md`. The build writes that version into the packaged TOC.
2. Check the `## Interface:` numbers against the live clients (`/dump (select(4, GetBuildInfo()))`).
3. `addon/tests/run.sh`, then `scripts/build-addon.sh`. It writes `addon/dist/wowflipledger-addon-<version>.zip`.
4. If the release changes what the addon writes, deploy the site first: an older `AddonParser` silently reads nothing it does not know (1.3.0's hourly price buckets, for one).
5. Upload it with `scripts/publish-curseforge.sh`, the Publish addon workflow (`addon-v*` tag or by hand), or the web form. Deploy the same release to update the web footer. `/setup` links to the project through `LEDGER_ADDON_URL`.

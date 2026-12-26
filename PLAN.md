# WoW Flip Ledger: Plan

A hosted, multi-user Laravel app for tracking WoW auction house flips. Players sign up, upload their `WowFlipLedger.lua` (our addon) or `TradeSkillMaster.lua` by hand, and see realized P/L, positions and market prices. This file holds the decisions, the open work and a short history per phase. [CLAUDE.md](CLAUDE.md) is the codebase guide.

## Conventions

- Don't commit. Leave changes uncommitted; I make my own commits. End each phase with a terse commit message and a short summary of what changed and why.
- New phases get a checklist here; check items off as they land. When a phase is done, condense it to a few lines under Phase history and move anything left to Open work.
- Comments: terse and to the point. No filler, no AI-speak.
- Everything runs in Docker. No local PHP/Node/Go. Repo root holds Docker and scripts, the Laravel app lives in `src/`.
- Never write to anything under the WoW folder, except that the desktop app writes its own addon folder `Interface/AddOns/WowFlipLedger_Sync` while the game is closed (Phase 25).
- Surface artisan/composer/npm commands as `docker compose exec app ...`.

## Decisions (made with me, don't reopen)

| Topic | Decision |
|---|---|
| Name | **WoW Flip Ledger**. Slug `wow-flip-ledger`. Display name only from `APP_NAME`. |
| Hosting | One instance hosted by me, behind a reverse proxy, at **wowledger.joshespi.com**. |
| Accounts | Open signup, email verification, Brevo SMTP. |
| Data in | Manual upload, or the Windows app once it is released (Phase 25; the old Go uploader was removed 2026-11-28). Our addon's `WowFlipLedger.lua` and TSM's `TradeSkillMaster.lua` both go through `IngestService`. |
| Data out to game | An import string: pasted into `/wfl import` (Phase 20), or put there by the Windows app (Phase 25). |
| Addon delivery | CurseForge (project 1783753). The app builds and serves no zip. |
| Prices | Retail: **Blizzard AH API**, hourly. Forever and Classic: the user's own addon scans (Phase 17). No TSM AppData in the product. |
| Metrics | Recent, typical, 60d hist and sold/day are **derived from our own data**, labeled as estimates, and show "collecting data" until `min_days` of history exists. |
| Scope | US region, commodities only. Retail, Forever and Classic ledgers. Schema carries `region` so EU can be added without a migration. |
| Stack | Laravel 13, Livewire 4, Blade, Alpine, Tailwind v3, Vite, Chart.js, MariaDB 11.8, nginx, php-fpm. Thin controllers, Services, Policies. |
| Python tool | `legacy/` stays as the parity oracle and for dev-only calibration; removed after Phase 4 calibration. |

## Domain primer

- **Commodities** (mats, fish, ore) trade on one region-wide auction house. Prices are per unit.
- Money is stored as **copper** integers: 1g = 100s = 10,000c. Use BIGINT. Display as `1,234g 56s 78c`, with g/s/c colored gold/silver/copper.
- The **AH cut** is 5% of the sale price. The deposit is refunded on a sale, so it is not profit; it is lost on an expiry or cancel (Phase 16).
- **Break-even** = avg cost / 0.95. Default **target margin** is 15%, so the target sell price is avg cost × 1.15 / 0.95.
- **Rank variants** of the same item are separate item IDs, e.g. Void-Tempered Leather 238511 (R1) and 238512 (R2). Keep them as separate rows.
- **Cost basis** is weighted average cost, not FIFO (recipe ROI tags lots FIFO, Phase 19, but cost basis stays average).
- **Own stock**: sales beyond the tracked held quantity are gathered or pre-existing stock. Report them separately and keep them out of flip P/L.

## Data sources and gotchas

**`TradeSkillMaster.lua`** (uploaded, per WoW account)
- Written only on /reload or logout. Windows CRLF line endings. Timestamps are UTC epoch.
- `r@<realm>@internalData@csvSales`, `csvBuys`, `csvExpired`, `csvCancelled` are CSV strings inside Lua strings, with escaped `\n`. `csvSales.price` is **per unit, after the 5% cut**; ignore `Vendor` sales for flips.
- **`csvBuys` is unreliable for commodities** (double-counted or split lots). Used only as Reconcile suggestions.
- Item names: `TSMItemInfoDB.names` / `.itemStrings`, parallel arrays chunked and joined with `\x02`.
- Inventory from `s@<char>@internalData@{bag,bank,reagentBank,auction,mail}Quantity` plus `g@...warbankQuantity`. Has shown wrong counts; the screens warn on mismatches.
- **Cumulative**: every upload re-sends all history, so ingest is idempotent (`dedupe_key`).
- **PCRE limits**: parsed with a line scanner and anchored, non-nested patterns, never a regex over a whole string value.

**`WowFlipLedger.lua`** (our addon, account-wide SavedVariables): one string per record (`kind|time|realm|item|qty|...`, with the auction house last when known), so the client writes one per line. Carries buys, sales, expiries, cancels, lost deposits, scans, gold, inventory and the client's `interface`. See CLAUDE.md "Addon recorder".

**Blizzard Game Data API**
- OAuth client credentials. Commodities: `/data/wow/auctions/commodities`, namespace `dynamic-us`, about hourly. Tens of MB: downloaded to a temp file and stream-parsed. Limits 100 req/s, 36,000/h per client.
- No Forever auction feed; Classic namespaces are empty or 404 (probed 2026-11-14).
- Names from the item API, cached in `items`. Precedence Blizzard > TSM > none; uploads only fill nulls.

**Source-of-truth rules**
- Buys come from `trades` (entered, imported, or accepted in Reconcile). Sales from `tsm_sales`, counted from an item's first tracked buy onward.
- TSM wins where it has data (`tsm_spans`); the addon covers the rest.

## Architecture

```
repo root
  docker-compose.yml   nginx, app (php-fpm + Node), scheduler (schedule:work), db (MariaDB), backup
  docker/              php, nginx (envsubst template)
  scripts/             setup, db backup/restore, update-images, build-addon, publish-curseforge
  addon/               WowFlipLedger addon, Lua 5.1 test harness
  legacy/              tsm_ledger.py oracle, golden and AppData dumpers (removed after calibration)
  src/                 Laravel app (Services, Support, Livewire, Policies, Console)
```

- Scheduler is the in-stack `scheduler` service. Every entry uses `onOneServer()` and `withoutOverlapping()`.
- Ingest is synchronous (~0.3 s for a real file); no queue worker. Don't add `ShouldQueue` jobs without one.
- nginx caps bodies at 2 MB except `POST /uploads` (50 MB). `TRUSTED_PROXIES` is the proxy's IP, never `*`.

## Schema (MariaDB)

**Shared**
```
items(id PK, name, base_name, quality, icon_url, is_commodity, name_source, fetched_at)
price_snapshots(region, taken_at, item_id, floor, quantity, num_auctions)   -- PK (region, taken_at, item_id)
price_daily(region, day, item_id, floor_min, floor_median, qty_avg, auctions_avg, samples)
item_stats(region, item_id, floor, quantity, recent, typical, hist60, sold_per_day_est, days_of_data, updated_at)
fetch_runs(id, region, started_at, finished_at, status, rows, last_modified, error)
```

**Per user** (every table has `user_id`, FK with cascade delete)
```
users(+ is_admin, is_demo, timezone, region, target_margin, stale_minutes, market_share_pct, alerts_*,
      enabled_games, game_view, home_markets json, scoreboard_opt_in, scoreboard_nickname unique)
uploads(user_id, game, source 'manual'|'app'|'uploader' (legacy), client_version, wow_account, file_mtime,
        received_at, bytes, status, error, counts json)
trades(id, user_id, game, ts, item_id, qty, cost_copper,
       side 'buy'|'adjust'|'writeoff'|'vendor'|'craftout'|'craftin', craft_id, recipe_id, note,
       source 'manual'|'paste'|'csv'|'tsm'|'craft', tsm_ref, import_key, house)
tsm_sales, tsm_expired, tsm_cancelled, tsm_buy_candidates
              (+ game, house, origin 'tsm'|'addon', account, upload_id, dedupe_key; candidates carry status)
inventory(user_id, game, item_id, qty, origin, taken_at)          -- latest only
tsm_spans(user_id, game, account, from, to)                       -- TSM wins inside it
ah_deposits(user_id, game, account, realm, house, item_id, qty, lost_copper, at, upload_id, dedupe_key)
scan_prices(user_id, region, game, realm, house, taken_at, item_id, floor, quantity, num_auctions, scanned_at)  -- hourly, 90 d
scan_stats(user_id, region, game, realm, house, item_id, <item_stats columns>)
gold_days(user_id, game, day, copper, at)
recipes(user_id, game, item_id, name, cost_copper, bought_at, note)
user_item_names(user_id, game, item_id, name)
watchlist_items(user_id, game, item_id, group_name, target_buy_copper, target_sell_copper, notes, sort)
alert_states(user_id, game, item_id, kind, is_on, last_sent_at)
user_activity_days(user_id, day)                                  -- 90 days
scoreboard_entries(user_id, game, period, pnl_copper, sales_copper, units, flips, computed_at)
admin_audit_logs
```

- **Idempotent ingest.** `dedupe_key` = hash of the row plus an occurrence index among identical rows in the file; non-retail keys are game-prefixed, addon keys `addon:`.
- **Data minimization.** No buyer or seller names; characters are a salted GUID hash. Raw files are never stored.
- **Tenant isolation.** Policies on every owned model, `ownedBy($user)` on every query; `TenantIsolationTest` walks every route.
- **Retention.** Hourly snapshots 10 days, then `price_daily` (400 days). Scans 90 days. Activity 90 days.
- A new stored thing about a user needs a line in the export, the privacy page and `README.txt`.

## Derived price metrics

| UI label | Derived from | Notes |
|---|---|---|
| Floor | latest snapshot min unit price | exact |
| Recent | median floor, last 24 h | |
| Typical | median of daily floors, last 30 d | |
| 60d hist | mean of daily floors, last 60 d | |
| Est. sold/day | hourly quantity drops, net of relists, 7 d | Retail only; always null for scans |

Every derived field is gated on `days_of_data >= ledger.prices.min_days` (14); below it the UI shows "collecting data". Thresholds (`min_days`, falling knife, days-to-sell share) are uncalibrated until Phase 4 calibration.

## Screens

Dashboard (per game, or the combined All view), Positions, Item detail, Trades (add, paste, crafts, CSV import/export, corrections), Reconcile, Recipes, Market (watchlist) and Scan (per game), Calculator, Uploads (with undo and the wrong-game check), Send to addon (`/addon/import`), Setup, Settings, Profile (scoreboard opt-in), Admin, public Stats and Scoreboard, demo, About/Privacy/Terms. Dark-first, table-first, readable at phone width.

## Phase 23: CI and deploy runner

Same pattern as tv-tracking: checks on GitHub's runners, deploy on a self-hosted homelab runner that SSHes to `apps` and runs `deploy-app ledger <ref>`. Steps in `docs/deploy-runner.md`.

- [x] `.github/workflows/ci.yml` builds the Docker image and runs phpunit, Pint, Composer audit and the asset build in it, plus the addon tests. A `v*` tag on main or a merged PR labelled `deploy` deploys. Failures flag the deploy step for manual recovery.
- [x] `scripts/deploy.sh` locks the checkout, verifies a database dump before switching refs, and records the dump with both commit hashes. `--status` reports a failed attempt's record (nothing rolls back automatically, migrations may have run). A successful deploy clears the record; an older `--ref` needs `ALLOW_DOWNGRADE=1`. The script restarts scheduler, nginx and backup and checks `/up`.
- [ ] GitHub: `production` environment and `deploy` label (mine).
- [ ] Register a second runner on the homelab for this repo, labels `homelab,ledger` (mine).
- [ ] Add the `ledger` case to `/usr/local/bin/deploy-app` on `apps` (mine).
- [ ] Verify the pre-deploy dump and `--status` on a non-production homelab deployment, then run the first CI deploy.
- [ ] GitHub: required reviewer on `production` and a `v*` tag ruleset (mine; see `docs/deploy-runner.md`).

## Phase 25: Desktop app (auto-upload and sync back)

Uploading means finding a file deep in the WoW folder after every session, and getting site data into the game means copy and paste into `/wfl import`. Goal: a small Windows app like the Wowhead client. Install it, click Connect once, forget it. When WoW closes it uploads, then brings positions and prices back into the game.

A Go uploader existed and was removed on 2026-11-28. The upload logic was tested; the experience was the problem (commands, a hand-pasted token, a hidden script, no visible status). **Rule for this version: the user never sees a command, a token or a config file.**

### Decisions

| Topic | Decision |
|---|---|
| Platform | Windows first. Mac later. |
| Look | One small window plus a tray icon. Closing the window keeps it running. |
| Direction | Both ways: file up, positions and prices back into the game. |
| Trigger | When WoW closes. Optional switch: also after `/reload` or logout. |
| Signing | Not while only I use it; decide before release (chunk 4). The first run shows a big red warning. |
| Toolkit | Go + Wails v3, in a new `desktop/` folder, built in Docker. Reuses the old Go code. |
| Download | GitHub Releases, linked from `/setup`. The site serves no binaries. |

Chunks 1 to 5 are built and switched off in production. Manual upload and `/wfl import` both stay.

### What the user sees

1. Download the installer from `/setup` and run it. No admin prompt.
2. The window opens with one button, **Connect**. The browser opens the site: "Connect MY-PC to your ledger? Code K7QM-42". Click **Connect**.
3. The app finds the WoW folder itself (a Browse button if it can't) and uploads what is there.
4. From then on it starts with Windows and works quietly. A notification appears only when something needs attention.

```
Connected as Josh                 [Disconnect]
Retail    Uploaded 10:42 PM, 14 new sales
Forever   Waiting for WoW to close
[Upload now]   [Open my ledger]
[x] Start with Windows
[ ] Also upload after /reload or logout
[x] Send positions and prices to the game
WoW folder: E:\World of Warcraft        [Change]
```

### Chunks

Each one is its own session and set of commits. **After chunk 4 auto-upload is usable; after chunk 5 it syncs both ways.**

#### 0. Prove the toolkit (small)
Do this first; it is the biggest unknown.

Built; the check on my PC passed so far: `scripts/build-desktop.sh` makes `desktop/dist/WoWFlipLedger-Setup-<version>.exe` in Docker (Go 1.27, Wails v3.2.0, NSIS). Wails has the tray, single instance and autostart built in. Under Wine a silent install and uninstall leaves nothing behind, and both refuse while the app runs; the page and its calls answer in Wails' server mode. On my PC (2026-12-24, Windows build 26300): installed, window and tray icon work, closing keeps it running, a second start brings the same window forward, and the autostart entry is written with `--hidden`. Windows showed a big red warning first. It could be clicked through, but I would not have if I had not built the app. Wails passes; no fallback needed.

Not proven: a start after a reboot, uninstalling on real Windows, installing WebView2 (this PC already had it), and PCs with Smart App Control on (it is off here).

- [ ] Bare Wails v3 app: window, tray icon, single instance, start with Windows. Built with its installer entirely in Docker, then run on my PC.
- [x] Confirm Windows lets the unsigned app run at all: yes, after a warning, with Smart App Control off.
- [ ] Same with Smart App Control on, which can block outright, not just warn (needs another PC).

#### 1. Site: connect and receive (done, switched off)
Built 2026-12-24 behind `LEDGER_DESKTOP` (default off: the API and `/link` answer 404). `DeviceLinkService` connects a PC (10-minute codes in the cache, token made when the app claims it); Sanctum tokens, `routes/api.php` with link, ping and ingest; Connected PCs in Settings; export, privacy page and isolation tests. The whole flow ran on MariaDB through nginx with a 4.9 MB file. Differences from the plan: codes are 8 characters (`K7QM-42XB`), at most 10 PCs per account, and a browser session never opens the API.

Left for release (chunk 4):
- [x] Set `LEDGER_DESKTOP=true` in production (2026-12-25).
- [ ] Deploy the privacy page's new "Last updated" date (25 December 2026).

#### 2. App engine (done)
Built 2026-12-24 in `desktop/internal/`: `wow` (finds games and files), `winsys` (registry, drives, running programs, DPAPI), `client`, `state`, `engine` (connect, the upload rule, status texts). `scripts/test-desktop.sh` runs its tests against a fake WoW folder and site, with the race detector; they also passed as Windows programs under Wine. Choices: `_classic_` and `_classic_era_` both count as Classic, and the account played last is sent unless one is picked; not knowing what runs counts as running; Disconnect also tells the site (`DELETE /api/v1/link`).

#### 3. App window and tray (done, not yet seen on Windows)
The window and tray menu above, in the site's look; the tray icon gets a red dot when something needs me. The whole app ran headless against my local site on 2026-12-24: connect, upload, wait for the game, a refused file, picking an account, data back into the game, quit.

Left:
- [x] 0.1.0 on my PC against production (2026-12-25): connect, upload of Retail and Forever, "Upload now" again added no rows.
- [ ] Rest of 0.1.0 on my PC: tray menu and red dot, Change folder, start after a reboot. ("Something wrong?" opens the log.)
- [ ] Pop-up notifications: left out. Wails' own leave registry keys and a temp file behind that the uninstaller can't name. The red dot covers it for now.

#### 4. Installer and release (built, not released)
Uninstall takes the data out of the game, disconnects the PC, and removes autostart and the saved connection (checked under Wine; nothing left). `publish-desktop.yml` makes the GitHub Release on a `desktop-v*` tag; `ci.yml` runs the Go tests. `/setup` leads with the app once it is switched on. The ping names the newest version (`LEDGER_DESKTOP_VERSION`) and the app then offers it. Steps: `docs/desktop-release.md`.

Left:
- [ ] Decide on signing before anyone else gets the installer (options in Later): Windows' big red warning on my PC would stop a stranger. It is SmartScreen ("unrecognized app"); whether a signature clears it is open.
- [ ] Installing WebView2 where it is missing (my PC has it), and uninstalling on real Windows.
- [ ] First release: the "once" list in `docs/desktop-release.md`.

#### 5. Sync back into the game (built, not tried in game)
`GET /api/v1/addon-feed?game=` returns the `/wfl import` text (token ability `feed`). `desktop/internal/gamesync` is the only code that writes under a WoW folder: `Interface/AddOns/WowFlipLedger_Sync/` (`.toc`, `Data.lua`), only while that game is closed, only next to an installed WowFlipLedger, never through a link, and only text with the format's own characters and a right checksum. Refreshed at startup, after each upload and hourly. Switching it off, disconnecting or uninstalling removes it. Addon 1.8.0 (`ns.importSync`) uses it at login when it is newer than what it has.

Limit: every WoW account on the PC shares the folder.

- [ ] In game: the client loads `WowFlipLedger_Sync` before the addon, tooltips are current without a paste, and `/wfl import` still works.

- [ ] Check addon 1.8.1 or newer in game (Retail and Forever still ran 1.8.0 on 2026-12-25, and still save zeros): after a full logout, `money` and `bags` in the saved file are not 0 and empty. 1.8.0 and older re-read both at `PLAYER_LOGOUT`, and all 14 characters in my files were saved that way (seen 2026-12-25).

#### 6. Later
- [ ] One-click self-update with a checked download.
- [ ] Signing, before promoting it to others: Azure Artifact Signing (listed at about $10/month, shows my legal name) or SignPath Foundation (free for open source, by application, shows their name). Neither removes the SmartScreen warning on day one.
- [ ] Mac: menu bar app, launch at login, Apple developer account for notarizing.

### Files

- New: `desktop/`, `scripts/build-desktop.sh`, `.github/workflows/publish-desktop.yml`, `src/routes/api.php`, `src/app/Services/DeviceLinkService.php`, `src/app/Http/Controllers/Api/*`, a link page and controller, a tokens migration.
- Changed: `IngestService`, `Upload`, `User`, `bootstrap/app.php`, `config/ledger.php`, `AppServiceProvider` (rate limits), `PasswordController` and the password reset, `DataExportService`, settings, setup and privacy views, `docker/nginx/default.conf.template`, `scripts/update-images.sh` (Go image).
- Addon: `Core.lua`, `WowFlipLedger.toc`, `CHANGELOG.md`, `addon/tests/run.lua`.
- Docs: the conventions and decisions above, `CLAUDE.md` ("Uploader (removed)" and the WoW folder rule), `README.md`.

### Verification

- **Site:** phpunit for connect (approve, cancel, expired, used twice, demo and impersonation refused), disconnect, 401/422/426/429/503 replies, and one user's token never reaching another's data. Smoke test on MariaDB with a real file over 2 MB through nginx.
- **Engine:** Go tests in Docker against a fake WoW folder and fake server: file still being written, unchanged file, offline then back, crash catch-up, two games open at once. A full run changes nothing under the WoW folder except `WowFlipLedger_Sync`.
- **Addon:** `addon/tests/run.sh` with a newer, older, damaged and missing sync file.
- **On my PC:** install, connect, play, quit WoW, see the upload on the site without touching anything. Log back in and see current tooltips with no paste. Reboot and confirm it starts by itself. Uninstall and confirm nothing is left.
- **Done when** someone who has never seen a terminal can go from `/setup` to a first upload unaided.

## Open work

**Deploy and launch** (mine unless noted)
- [ ] Reverse proxy, DNS and certificate for the hostname; set `TRUSTED_PROXIES`, then `LEDGER_FORCE_HTTPS` (Phase 10; the README's HSTS check verifies it).
- [ ] Brevo: verify a sender on `wowledger.joshespi.com` and create the SMTP key; `MAIL_MAILER=log` until then.
- [ ] Have the Privacy and Terms draft reviewed before opening signup (Phase 9).
- [ ] Public name: keep "WoW" with the disclaimer, or drop it before opening signup.
- [ ] Soft launch to a few friends (checklist in the README).
- [ ] After the next deploy, re-measure ingest in production: the entrypoint now turns off OPcache's file checks there (Phase 2).

**Prices**
- [ ] Calibrate: 57 days of prices are stored locally (2026-12-26), but TSM is no longer installed on my PC, so there is no `AppData.lua`. Install TSM and its desktop app once for a dump, or decide to calibrate without TSM. Then: `prices:calibrate` against a fresh `legacy/dump_appdata.py` dump; tune `min_days`, the sold window, falling-knife and days-to-sell cut-offs; record findings under Phase 4.
- [ ] Then remove `legacy/` (and `prices:calibrate`'s dependency on it) (Phase 1).

**In-game checks** (need a client; the Lua harness can't prove these)
- [ ] Retail: cancelled mail (expired mail is recorded: 85 records in my file on 2026-12-25), bank and warband bank scanning (Phase 12).
- [ ] Forever: check the recorded values and the banks (Phases 12, 17). Buys, sales, expired, cancelled and deposits all appear in my file (2026-12-25), and scans or records name a Horde and a neutral market. Its AH is per realm, with separate faction and neutral houses (Phase 24).
- [ ] Auction houses (Phase 24): what `UnitFactionGroup("npc")` returns at a goblin auctioneer and at a faction one; `C_Map.GetBestMapForUnit("player")` in Booty Bay, Gadgetzan and Everlook (the addon's zone ids are unverified); the sender names on sale, expired and cancelled mail from each house; a full scan at Booty Bay and one at a capital land in separate markets.
- [ ] Lost deposits: which event confirms a post, `CalculateCommodityDeposit` vs gold taken, `GetCancelCost`, the refund on a partial sale (Phase 16).
- [ ] Forever scans: `COMMODITY_SEARCH_RESULTS_UPDATED`/`_ADDED`, `HasFullCommoditySearchResults`, browse results (Phase 17).
- [ ] Classic on a real client; Classic Era may still use `QueryAuctionItems` for browsing, which `Prices.lua` doesn't read (only the full scan's getAll is read) (Phase 17).
- [ ] Full AH scan (Phase 22): verify commodity coverage on Forever and legacy getAll on Classic Era, and check the button on both auction house frames. Record auction and commodity counts and the longest frame during a scan.
- [ ] Measure a player's full-scan SavedVariables file after two weeks of use: retained price rows, serialized size, and login/reload time. If that cost warrants reducing retention, compare the resulting hourly coverage and derived price history before changing the 150k cap or sampling frequency.
- [ ] Import string: paste a real one, compare tooltip and panel with Positions, buy one item and see "since import" move (Phase 20).
- [ ] Tooltip history: browse the AH, collect a sale mail, hover the item, Retail and Forever (Phase 20).
- [ ] Under-vendor warning: the sell banner on Retail (`CommoditiesSellFrame` / `ItemSellFrame`, `GetItem`, `GetUnitPrice`, above `AuctionHouseFrame`) and Classic/Forever (`AuctionFrameAuctions.priceType`, `BuyoutPrice`, `AuctionsStackSizeEntry`, `GetAuctionSellItemInfo` itemID); whether `PostItem` buyout is per unit; that the banner sits above the window without covering it, and the raid-warning text and sound fire on a post (Under-vendor warning).
- [ ] Minimap button (1.9.0): look, place and dragging on Retail, Forever and Classic, and the entry in Retail's addon menu.
- [ ] Gold: `PLAYER_MONEY` / `ACCOUNT_MONEY` timing, `C_Bank.FetchDepositedMoney(Enum.BankType.Account)`, Forever and Classic (Phase 21).

## Phase history

Condensed. Unverified-in-game notes and known limits are kept; the detail lives in the code, CLAUDE.md and git.

### Phase 0: Scaffold and conventions
Docker stack (nginx, php-fpm, MariaDB 11.8, scheduler), Laravel 13 with Breeze, Livewire 4, Tailwind v3, Vite, Chart.js, PHPUnit on SQLite with the `tests/bootstrap.php` env-forcing trick. `tsm_ledger.py` moved to `legacy/`. Folder rename to `wow-flip-ledger` dropped. `npm audit` is clean on Tailwind v3 since 2026-12-25 (in-range updates, no v4 migration needed).

### Phase 1: Domain core in PHP
`Money`, `LuaString`, `ItemName`, `TsmParser` (line scanner, size/line/row caps, adversarial tests), `LedgerService` (weighted average, own-stock split, Python's integer math). Parity with `tsm_ledger.py` via `legacy/dump_golden.py` goldens and known-answer tests (Arcane Wyrmfish realized 7,203g 07s; Practically Pork 15,402 held at 50s 79c).

### Phase 2: Accounts and ingest
Signup with verification, per-user timezone and region, `IngestService` with idempotent `INSERT IGNORE` on `dedupe_key`, gzip with a bomb-safe cap, per-IP and per-user throttles, `TenantIsolationTest`. Measured: parse 45–60 ms, ingest 170–280 ms on the real file, so synchronous, no queue.

### Phase 3: Companion uploader
Superseded: the Go uploader, the token API (`/api/v1/*`), Sanctum and the 426 version gate were removed on 2026-11-28 (it never worked in practice). Old `uploads` rows keep `source = 'uploader'`.

### Phase 4: Blizzard prices
`BlizzardClient` (cached OAuth token), `prices:fetch` (stream-parsed, all-or-nothing, deduped on `Last-Modified`, every attempt in `fetch_runs`), `prices:names`, `prices:rollup`, `prices:prune`, `PriceStatsService` (windows anchored at the latest snapshot), `prices:probe`, dev-only `prices:calibrate`. Verified on MariaDB against a local mock server. Running against the real API locally since at least 2026-11-25 (hundreds of fetches, none failed in the kept log); `prices:probe` passed on 2026-12-25, 304 is honored, so fetches run every 10 minutes.

### Phase 5: Dashboard and Positions
Light/system/dark theme, `<x-money>`, freshness strip (newest good `fetch_runs` row, stale after `ledger.prices.stale_hours`), trades table and CSV import pulled forward, dashboard and positions on `PositionsService`, "collecting data" gating, landing page, logo, themed error pages.

### Phase 6: Trades and Reconcile
Livewire trades (add, edit, delete, paste parser, CSV export), Reconcile (pending buy candidates with no matching buy within ±10 min, "likely double count" flag, accept / edit / ignore), and "Vendored" (`side = vendor`, proceeds minus average cost).

### Phase 7: Market and Scan
Watchlist with per-unit targets, groups and reorder; falling-knife flag (`ledger.market.knife_ratio` 0.8, uncalibrated); Scan by % under typical and sold/day.

### Phase 8: Item detail
Item page with timeline, gated market tiles, lazy-loaded Chart.js price chart (daily rollup only), running position in step with `LedgerService`, and Correct holdings (`adjust` / `writeoff`, Undo).

### Phase 9: Onboarding, privacy, alerts, admin
`/setup` (now links to CurseForge; the uploader download and token wizard are gone), demo account (`demo:seed`, read-only twice over), alert emails (`alerts:send`, opt-in, three rules, cooldown, one-click unsubscribe), data export zip, account deletion, admin with read-only impersonation and an audit log, About/Privacy/Terms (draft, needs review), buy calculator.

### Phase 10: Harden and ship
Security headers and CSP with a per-request nonce (`unsafe-eval` kept for Alpine), forced-HTTPS switch, secure cookies, `backup` service with a tested restore, `health:check` admin mails, deploy README. Left: the proxy and soft launch (Open work).

### Phase 11: In-game addon feed
Superseded by Phase 20: the uploader-written `Data.lua` feed and `/api/v1/addon-feed` were removed. The addon's tooltips and `/wfl` panel came from here.

### Phase 12: Own recorder and CurseForge
The addon records commodity buys (purchase hooks and events), sales, expiries and cancels from collected mail, and inventory, as one string per record. Sale mail has names only: resolved from a learned name→id map, ambiguous names held back, resolved on the server only when one commodity has that name. TSM wins inside `tsm_spans`. Packaged for CurseForge. Seen in game on Retail (2026-11-04): buys and sale invoices correct, the real file layout (CRLF, no indentation). Forever interface `16001` (2026-11-05). Not yet seen: see Open work.

### Phase 13: Retail / Forever / Classic views
`game` on every per-game table, `inGame()`, `users.enabled_games` and the sidebar switch (`game_view`; All needs two or more games), per-game tone (Forever teal dashed, Classic violet dotted; the one exception to the single accent), combined All dashboard (`CombinedService`). Upload undo of the newest upload per game (`UploadService::undo()`). Wrong-game check (`UploadGameCheck`, addon `interface` stamp from 0.2.1) after a Forever file was misfiled as Retail on prod on 2026-11-07; prod cleanup done. Watchlist and alerts are per game since 2026-12-25: Forever and Classic alert on a fresh scan of the home market, with the user's own item names in the email.

### Phase 14: Public stats and opt-in scoreboard
`/stats` (anonymous counts only, cached, `User::counted()`), `user_activity_days` recorded in `RecordActivity::terminate()`, opt-in scoreboard by nickname (`scoreboard:build` hourly, filtered at read time), privacy page sections, export files.

### Phase 15: DRY and polish pass
Shared backend helpers (`Holding`, `Utc`, `Bounds`, `Csv`, source constants), shared CSS classes and Blade components, test seed traits. The addon/scripts pass and the deferred items (`<x-table>`, `<x-chart>`, `<x-field>`, `MarketStats::numbers()`, the Reconcile bulk helper, CSV import through `ItemName::idsByName()`, more seed helpers) landed on 2026-11-28 with the other parked refactors. The 2026-11-28 review's follow-ups landed on 2026-11-29: item-picker searches kept by query, one conditional upsert for gold and scan samples (`Bulk::upsertNewer()`), the addon's since-import merge resumed instead of replayed, craft stock kept across round trips, button-shaped range data, the gold card's payload, and trade CSV names resolved per game (`ItemName::candidates()`).

### Phase 16: Lost AH deposits
Addon 0.3.0 keeps each post as an open lot; expired or cancelled mail consumes lots and writes a `deposit` record. Stored in `ah_deposits` (never span-filtered, removed by undo), booked as a P/L-only loss from the item's first buy. No estimates: TSM files and older records book nothing. Unverified in game: see Open work.

### Phase 17: Forever and Classic prices (addon scans)
No Blizzard feed for Forever or Classic, so addon 0.4.0 records commodity searches and browse results hourly (`d.prices`). Stored **per user** in `scan_prices` / `scan_stats` (pooled scans would let one upload fake everyone's floor); `MarketStats::forItems()` picks Blizzard or scans. `sold_per_day_est` is always null for scans. Assumed Forever's AH was region-wide; it is per realm with faction and neutral houses, so Phase 24 keys prices by realm and house.

### Phase 18: Crafting
`craftout` / `craftin` rows grouped by `craft_id`; one time-ordered replay costs the product at the ingredients' average cost; vendor ingredients are `buy` rows with `source = craft`; `keepLaterCrafts()` refuses a write that leaves a later craft shorter of stock. `PositionsService::estimateCraft()` uses the ledger replay to preview the batch's booked cost, including same-second craft uses and vendor purchases of an ingredient already held.

### Phase 19: Recipes and ROI
`recipes` table; the cost is a realized loss on the product; crafted units are FIFO-tagged so their sales credit the recipe; `/recipes` ROI table.

### Phase 20: Site data in game (import string)
`/addon/import` shows `AddonImportString::encode(AddonFeedService::forUser())` (`WFL1:...:adler32`) for the active game; `/wfl import` stores it, and `ns.merge` replays the addon's own records after `through` ("since import"). Watchlist and alerts are not in the string. Per-item expiry counts (auctions since the newest auction sale, all time, age of the newest, sold or not) ride as negative-id 12-entry positions so 1.2.0 still parses the line; 1.3.0+ ignores fields and entries past the 12th. Tooltip history from the addon's own events and `d.ahSeen`. Known limits: `through` is per game, not per WoW account; buys since the import count before Reconcile accepts them; a lost deposit on an item with no open position is missing from the in-game total; numbers refresh only on a new paste.

### Phase 21: TSM de-branding and gold over time
TSM promo removed (file support, stock-mismatch warnings and disclaimers kept). Addon 1.2.0 records gold per character plus the warband bank into `d.gold`; `gold_days` keeps the newest sample per day per game; dashboard gold card with net worth (gold + stock at floor, else cost). Known limit: no account key, so with two WoW accounts a day holds the last uploaded account's total.

### Phase 22: Full AH scan
Addon 1.3.0 adds a full AH scan on Forever and Classic, available from the auction house button or `/wfl scan` every 15 minutes. It reads modern replicate results in chunks and captures the legacy getAll list before it can change. Both paths spread commodity classification and price writes across frames. The addon migrates flat prices to hourly buckets on login and trims whole buckets by age and count. Release the addon and the updated upload parser together. The parser continues to accept flat files and expands one hour at a time for SQLite or MariaDB writes.

A synthetic two-week fixture with 14 daily 10,000-item scans occupied 4.90 MB flat and 4.76 MB bucketed. A separate 200,000-row parse and SQLite store used 223.2 MiB peak before the change, then 65.2 MiB flat and 63.0 MiB bucketed. See Open work for live-client measurements.

### Phase 24: Auction houses (Alliance, Horde, Neutral)
Forever and Classic have three houses per realm with different prices, so Phase 17's region-wide assumption was wrong. Decisions:
- A **market** is realm + house (`a`/`h`/`n`, `''` = unknown: old rows, TSM rows, Retail). Retail stays one market.
- **Home market** per user and game (`users.home_markets`); unset = the market scanned last, even after a single lookup. Every single-number view uses it; the item page compares all markets.
- Records are **tagged with the house** where known, never guessed. Positions stay per item (stock is in bags); realized P/L gets a by-house breakdown.
- Dedupe keys **exclude** house, so re-uploading an old record can't duplicate (nor correct its house).
- Scans from before houses were tracked **stay unknown**; each market collects its own `min_days`. Realm spellings that differ only in case or accents are one market.
- `ExpiryStats` counts all houses.

Addon 1.7.0; the migration, the new keys and `Bulk::upsertNewer` were smoke-tested on MariaDB. Details: CLAUDE.md "Auction houses" and `docs/spec/`. What needs a client is in Open work.

### Under-vendor warning
Addon 1.6.0 (`Vendor.lua`), banner, large text and sound in 1.7.2: warns when unit price x 0.95 is below the vendor sell price. A large pulsing red banner over the auction window (Retail and legacy) while the price is too low, and a chat line plus raid-warning text and sound after `PostCommodity`, `PostItem` or `PostAuction` (TSM posts included; once per item per 30 s). Read-only hooks: it cannot stop a post. Frame names unverified in game: see Open work.

### Minimap button
Addon 1.9.0 (`Minimap.lua`): click toggles the positions panel, drag moves it, `/wfl minimap` hides or shows it; Retail's addon menu has an entry too. No LibDBIcon: the addon bundles no libraries, so on a square minimap the button can sit off the edge. Unverified in game: see Open work.

### Tip jar
`/donate` page (404 unless a method is set) with Venmo (`LEDGER_VENMO` and `public/venmo-qr.png`), GitHub Sponsors (`LEDGER_GITHUB_SPONSORS`) and Bitcoin (`LEDGER_BITCOIN_ADDRESS`). The shared footer links to the tip jar when any donation method is set, and to Discord when `LEDGER_DISCORD_URL` is set. The addon Support panel (`/wfl support`) offers copyable links and the Bitcoin address.

## Out of scope (v1)

- Writing to TSM's files, or anything under the WoW folder but the desktop app's own `WowFlipLedger_Sync` addon.
- Posting or buying automation.
- EU region and realm-specific (non-commodity) items.
- Using or redistributing TSM AppData.
- Billing or paid tiers.

## Done when

- A new user can sign up, verify email, install the addon from CurseForge, upload a file, and see their ledger within a minute.
- Prices refresh hourly without intervention, and failures are visible in Admin and by mail.
- All known-answer, parity, idempotency and tenant-isolation tests pass.
- One user can never read or write another user's data, by any route.

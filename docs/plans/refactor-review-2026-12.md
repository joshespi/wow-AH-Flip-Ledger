> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Refactors parked by the December 2026 review

Read `CLAUDE.md` first. Everything runs in Docker (`docker compose exec app ...`); don't commit.

## Craft estimate: one set of checks, no full replay per render

**Why:** `Trades::craftEstimate()` (a `#[Computed]` without persist) runs on every Livewire round trip, including each keystroke in an item picker. It resolves every ingredient row by name (`ItemName::resolve`) and, through `PositionsService::estimateCraft()` / `projectCraftUses()`, queries `trades` and `tsm_sales` and replays the ledger, the same work `craftHoldings` already caches for 300 s. `estimateCraft()` also re-applies part of `TradesService::addCraft()`'s validation by hand (`Bounds::validPrice`, `tradeProblem` with placeholder item/time) but not the duplicate-item, product-as-ingredient or 20-row checks, so the estimate and the save can disagree. It books each form row as its own craft with a fake id `PHP_INT_MAX - $n` because `LedgerService` reports cost per craft only. Separately, `readIngredient()` returns `{item, qty, vendor: bool, price}` while `addCraft()` takes `{item, qty, vendor: ?int}`, so `saveCraft` remaps it.

**Where:**
- `src/app/Livewire/Trades.php`: `craftEstimate()`, `craftHoldings()`, `readIngredient()`, `saveCraft()`
- `src/app/Services/PositionsService.php`: `estimateCraft()`, `projectCraftUses()`, `craftInputs()`, `heldAt()`
- `src/app/Services/TradesService.php`: `addCraft()`
- `src/app/Services/LedgerService.php`: craft cost output (`craftCosts`)

**Proposed approach:**
- Pull `addCraft()`'s per-row and whole-form checks into one `TradesService::craftProblems()` that both the estimate and the save call.
- Make `readIngredient()` return `addCraft()`'s shape (keep a separate `picked vendor` bool only where the estimate needs it).
- Cache the replay inputs (buys, adjustments, crafts, sales) beside `craftHoldings` (same 300 s persist, same unset points) and reuse them in `projectCraftUses()`.
- Skip `projectCraftUses()` when every row is from stock and covered: the `holdingsForCraft()` average cost is then exact.
- Optionally have `LedgerService` report cost per (craft, ingredient), dropping the sentinel ids.

**Door:** two-way (internal; no stored data or public API changes).

**Risks / open questions:**
- `CraftTest::test_the_stock_replay_is_kept_until_the_craft_time_changes_or_the_page_writes` counts replays; extend it rather than loosen it.
- Changing `LedgerService` output touches every replay (`PositionsService`, `ItemDetailService`, scoreboard); keep it optional and last.

**Suggested scope:** in: shared validation, ingredient shape, cached inputs, the skip. Out: `LedgerService` per-ingredient costs unless the rest is done and simple.

Verify: `docker compose exec app php vendor/bin/phpunit --filter 'CraftTest|Trades|Recipe'`, then smoke-test the craft form on MariaDB.

## One "expired since the newest sale" rule on the server

**Why:** The rule is written twice in PHP: in SQL in `AddonFeedService::expiries()` (`e.at > s.sold_at`) and as a loop in `ItemDetailService::expiredAfterSale()`. They can drift. The feed query also groups all of the user's `tsm_sales` for the game and joins it to every `tsm_expired` row on each GET of `/addon/import`, before `LIMIT $cap` applies. (The addon side was fixed in this review: `Core.lua` now keeps expiry times and counts at read time.)

**Where:**
- `src/app/Services/AddonFeedService.php`: `expiries()`
- `src/app/Services/ItemDetailService.php`: `expiredAfterSale()`, `saleRange()`
- Tests: `src/tests/Feature/AddonFeedServiceTest.php`, `src/tests/Feature/ItemDetailTest.php`

**Proposed approach:**
- One helper, e.g. `ExpiryStats::forItems(User $user, string $game, ?array $ids, int $cap)`, returning `item_id => {since, total, last_expired_at, sold}`.
- Query shape: aggregate `tsm_expired` per item first, keep the top `$cap` by `max(at)`, then look up `max(sold_at)` only for those ids (`whereIn`), then count `at > sold_at` for them.
- `ItemDetailService` calls it with one id; `AddonFeedService` with none and the cap.
- While there: `saleRange()` / `expiredAfterSale()` re-parse every `sold_at`/`at`; take the values from the event loop that already parses them.

**Door:** two-way.

**Risks / open questions:** keep the feed's output shape (`AddonImportStringTest::GOLDEN` and `addon/tests/fixtures/import.txt` must not change). Smoke-test the SQL on MariaDB, not only SQLite.

**Suggested scope:** in: the helper, both callers, the query shape. Out: caching the feed.

Verify: `docker compose exec app php vendor/bin/phpunit --filter 'AddonFeedServiceTest|AddonImportStringTest|ItemDetailTest'`.

## Scan prices: derive the hour from each row again

**Why:** `ScanStatsService::hourlySamples()` takes `taken_at` from the caller's hour key instead of computing it from each row's time, so correctness depends on every caller grouping rows by hour correctly. `AddonParser` also rebuilds `"time|item|floor|qty|auctions"` strings that `TsmData::priceRows()` / `priceHours()` split apart again, a second private channel next to `csv`.

**Where:**
- `src/app/Services/ScanStatsService.php`: `hourlySamples()`, `store()`
- `src/app/Services/AddonParser.php`: price row handling (around the bucketed/flat price formats)
- `src/app/Services/TsmData.php`: `priceRows()`, `priceHours()`

**Proposed approach:**
- Compute the hour bucket from each row's own time inside `hourlySamples()`; keep the caller's grouping only as a memory optimisation (or drop it).
- Decide whether the pipe strings are deliberate (memory at up to 200k rows). If yes, document it on `TsmData`; if not, store parsed ints.

**Door:** two-way (stored rows keep the same shape; `scan_prices` keys unchanged).

**Risks / open questions:** memory at 200k price rows; measure before replacing strings with arrays.

**Suggested scope:** in: hour derivation, a comment or the string change. Out: changing `scan_prices` schema.

Verify: `docker compose exec app php vendor/bin/phpunit --filter 'ScanPricesTest|AddonParserTest|BulkTest'`.

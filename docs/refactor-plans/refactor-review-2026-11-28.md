# Refactors from the 2026-11-28 review

Efficiency findings parked for their own session. None changes behavior.

## 1. Addon: parse the event log once, incrementally

**Why:** after any new record, the next tooltip hover runs both `ns.merge()` and `ns.history()` over every row of `d.events`, each `split()`ing it (up to `ns.MAX_EVENTS` = 50000 rows, about 100k table/string allocations inside `OnTooltipSetItem`). `ns.history` also rebuilds every hour, only to move its 30-day window.

**Where:** `addon/WowFlipLedger/Core.lua`: `ns.merge()`, `ns.positions()` (cache key), `ns.history()`; `ns.addEvent` in `Recorder.lua` (the only appender).

**Proposed approach:**
- One shared cache of decoded rows. The log is append-only, so when the key changes, parse only rows `prev+1..#events`. Rebuild fully only when the count drops (trim).
- In `merge`, skip rows at or before `feed.through` with a cheap `row:match("^%a+|(%d+)|")` before splitting.
- Keep 30-day sales per day bucket so the hour turn does not need a rescan.

**Risks / open questions:** the trim in `Recorder.lua` removes rows from the front, so indices shift: detect it (count drop, or a trim counter in `d`). Lua 5.1 only; the stubbed tests cannot measure in-game hitching.

**Suggested scope:** in: Core.lua caches plus tests in `addon/tests/run.lua` for append, trim and hour turn. Out: changing the record format. Bump the addon version. Verify with `addon/tests/run.sh`.

## 2. Item picker: one name lookup per render

**Why:** `PicksItems::pickerNames()` misses its per-request cache for each ingredient row holding a different `i:ID`, so the craft form makes up to 21 `ItemName::forUser` calls per Livewire round trip. Before the picker refactor it made one.

**Where:** `src/app/Livewire/Concerns/PicksItems.php` (`pickerFor`, `pickerNames`), `src/app/Livewire/Trades.php` (`craftItemPicker`, the craft form's product and ingredients), `resources/views/livewire/trades.blade.php`.

**Proposed approach:** before rendering, collect every entered id (item box, product, ingredients) and the offered ids, and prime `$pickerNames` with one `forUser` call (a `primePickerNames(array $ids)` the component calls in `render()`).

**Risks / open questions:** the trait must stay usable by components without crafts (Recipes, Market). Check the query count in a test (`DB::enableQueryLog`).

**Suggested scope:** in: the trait, Trades, a query-count test. Out: changing what the picker shows.

## 3. Item box: search only the box that changed, never while editing

**Why:** every Livewire round trip (each 250 ms keystroke in any field, paging) re-runs `ItemName::search()` for every box with at least 2 characters of non-id text, including while a trade row is being edited (the old `suggestions()` returned `[]` then). The search is a `UNION` with `lower(name) like '%x%'`, which scans the `items` catalog.

**Where:** `src/app/Livewire/Concerns/PicksItems.php` (`pickerFor`), `src/app/Livewire/Trades.php`, `Recipes.php`, the item-picker views.

**Proposed approach:** keep each box's choices in a property set from `updated{Field}` (or `updated($name)`), and render from it. Skip the search while `editing !== null`.

**Risks / open questions:** Livewire property hydration for nested ingredient rows (`ingredients.3.item`). Choices must clear when the text becomes an id.

**Suggested scope:** in: the trait and the two components, with tests that a render without a changed box runs no search. Out: the search query itself.

## 4. Craft writes: reuse one replay for the "before" shortages

**Why:** `TradesService::keepLaterCrafts()` replays the user's trades and sales twice (`PositionsService::craftShortages()` before and after). `addCraft` already runs `stockForCraft()` (a third replay), and `updateCraftTime` runs `heldForCraft()` once per held ingredient. This only happens on writes, so it is cheap today, but each replay loads all trades and sales for those items.

**Where:** `src/app/Services/TradesService.php` (`addCraft`, `updateCraftTime`, `keepLaterCrafts`, `stockForCraft`, `heldForCraft`), `src/app/Services/PositionsService.php` (`craftShortages`), `LedgerService::buildFromSales()` (`$shortages` out-param).

**Proposed approach:** get the "before" shortages from the `buildFromSales` pass `stockForCraft()` already makes, and compute all held ingredients in `updateCraftTime` from one pass.

**Risks / open questions:** everything runs inside `lockStock()`'s transaction; keep the reads inside it. `CraftTest` covers the rules; smoke-test on MariaDB.

**Suggested scope:** in: TradesService and PositionsService internals. Out: the shortage rule itself.

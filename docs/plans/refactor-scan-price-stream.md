> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Refactors parked by the December 2026 review (second pass)

Read `CLAUDE.md` first. Everything runs in Docker (`docker compose exec app ...`); don't commit.

## Scan prices: one row stream, one "newest sample" rule

**Why:** `ScanStatsService::hourlySamples()` now derives each row's hour itself and keeps its own newest-per-(hour, item) map of compact tuples over the whole upload. That makes the parser's hour grouping pointless and duplicates `Support\Samples::newest()` (still used by `GoldService::store()`). Names and comments now mislead: `TsmData::priceHours()`, the `$hours` parameter of `store()` / `hourlySamples()`, the `@param ... $priceRecords  addon price records grouped by hour`, and the new `TsmData` docblock saying the strings are expanded "in priceHours() to limit parser memory".

**Where:**
- `src/app/Services/ScanStatsService.php`: `store()`, `hourlySamples()`
- `src/app/Services/TsmData.php`: constructor docblock, `priceHours()`, `priceRows()`
- `src/app/Services/AddonParser.php`: price parsing (`$prices[$hour][] = ...`, around line 134, and the bucketed format around line 108)
- `src/app/Services/IngestService.php`: `$data->priceHours()` (around line 217)
- `src/app/Support/Samples.php` (and its caller `GoldService`)

**Proposed approach:**
- Parser keeps a flat list of price strings; `TsmData` exposes one generator of parsed rows (e.g. `priceRecords()`); rename `$hours` to `$rows` in `ScanStatsService`.
- Measure peak memory of storing 200k scan rows (one full scan, `ns.MAX_PRICES` 150k plus headroom) with the current compact tuples versus `Samples::newest()` holding full rows.
- If the difference is small, use `Samples::newest()` with key `"$hour:$item"`. If not, give `Samples` a variant that keeps a compact value and maps to the row on output, and use it from both `GoldService` and `ScanStatsService`.
- Fix the `TsmData` memory comment to say what actually holds memory.

**Door:** two-way (internal; `scan_prices` rows and keys unchanged, file format unchanged).

**Risks / open questions:**
- `ScanPricesTest::test_scan_storage_uses_row_times_across_misgrouped_batches` passes batches keyed by hour; it changes shape with the API, keep its assertions (first wins ties, `seen` counts unique (hour, item)).
- Smoke-test an upload on MariaDB (`Bulk::upsertNewer` SQL differs per driver).

**Suggested scope:** in: parser/TsmData flattening, renames, one newest-sample implementation, the memory measurement. Out: `scan_prices` schema, Phase 24 per-market keys (but do this first; Phase 24 changes the same code).

Verify: `docker compose exec app php vendor/bin/phpunit --filter 'ScanPricesTest|AddonParserTest|BulkTest|GoldTest|IngestTest'`.

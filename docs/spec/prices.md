# Prices and market

What the app promises about item prices, the numbers derived from them, and the screens and emails built on them (Market, Scan, price columns, freshness header, alerts).

## Behaviors

### Where prices come from

1. Retail prices come from Blizzard's region-wide commodity listings (only the US region is selectable) and are shared by every user. A new snapshot is stored about once per Blizzard update; the app checks every 10 minutes.
2. A fetch is all or nothing: a failed or partial download changes no prices, and the last good ones stay on screen.
3. Without Blizzard credentials the price jobs do not run. Run by hand, they answer "Blizzard credentials are not set (BLIZZARD_CLIENT_ID and BLIZZARD_CLIENT_SECRET in .env)." and make no request.
4. Forever and Classic prices come only from the signed-in user's own addon auction house scans, uploaded with their file. A Retail upload stores no scans.
5. Scans are kept one per item per hour, per user, game, region and market (realm and auction house, rule 43). The newest scan of an hour wins, whether in one file or across uploads; an older upload never replaces a newer scan.
6. A scan row is silently dropped if it is implausible: bad item id, floor or quantity below 1, value over its bound, or a time more than one hour in the future.

### Floor and derived numbers

7. The floor is the lowest listed unit price and is shown as is, with no history required.
8. A Retail item with no listing in the latest snapshot has no price. A Forever or Classic item shows the newest scan's floor in the home market, which may be older than that market's latest scan; with no scan there in the 60 days up to it, it has no price.
9. An item with no price shows a dash, and "no price yet" (positions) or "No price yet." (item page). Its value at floor and unrealized P/L are not made up, and the dashboard says how many items have no price yet.
10. For Forever and Classic, if no held item has a scan price, the total stock at floor and unrealized P/L are blank, not zero.
11. Derived numbers appear only once an item has 14 days of data within the last 60 (on Forever and Classic, counted per market). Before that the screens say "collecting data (N/14)".
12. The derived numbers are:
    - **recent**: median floor over the last 24 hours.
    - **typical**: median of the daily median floors over 30 days (over 60 if the item has none in the last 30).
    - **hist60** ("60d avg"): mean of the daily median floors over 60 days.
    - **sold / day**: Retail only, estimated from drops in listed supply over 7 days.
13. Forever and Classic never show sold / day or days to sell.
14. Positions show "In profit" when the floor after the 5% AH cut is above average cost, else "Under water".
15. "Below typical" appears when floor / typical is 0.75 or less, "Above typical" when it is 1.15 or more; neither appears while collecting data.
16. Days to sell is units held ÷ (sold per day × the user's Market share setting), and is blank without a sold estimate.
17. The item page charts daily floors for up to the last 90 days held, ending at the newest day with data rather than today.

### Item names

18. An item with no known name is shown as "Item #id".
19. The shared catalog shows Blizzard's names only. A user's own learned name (from their uploads, per game) takes precedence for that user alone; Forever and Classic use only the user's own names.

### Freshness header

20. The header shows "Prices" with the time and age of the data: Blizzard's own snapshot time for Retail, the newest scan of the home market (which it names when known) for Forever and Classic.
21. With no data it says "not fetched yet" (Retail) or "none scanned yet: open the auction house in game" (others).
22. Retail shows "Prices stale" when Blizzard's own snapshot time (else the finish time of the last successful fetch) is more than 3 hours old, so Blizzard publishing nothing new turns it stale too; alert emails and the admin health check use the same rule, and "Price fetch failing" when the latest fetch failed. Scan-based prices are never flagged stale.
23. The header refreshes every 5 minutes while the tab is visible.
24. Admins are emailed when a configured Retail fetch is failing or stale, with reminders while it lasts.

### Market page (watchlist)

25. Each game has its own watchlist, and the page shows the active game's. Forever and Classic prices are the home market's, which the page names and lets the user switch; they have no sold / day column. The Calculator does not depend on a game.
26. A user adds an item by a known name or `i:ID` (or bare id), with an optional group. In Retail, names there and in alert emails are Blizzard's only, never one from the user's own uploads; in Forever and Classic they are the user's own for that game. Until a name is known it is "Item #id". Success says "Added to your watchlist."
27. Add is refused with: `No item named "X" is known yet. Use its item id.`, `"X" matches several items. Use its item id.`, "That item id is out of range.", "That item is already on your watchlist." or "Your watchlist is full (500 items)." (per game).
28. Each row has optional per-unit buy and sell targets (gold text; blank clears), a group, a note, and up/down ordering within its group. Bad targets are refused with `"X" is not a gold amount.` or a message giving the allowed range.
29. A row is marked "At buy target" when the floor is at or under the buy target, and "At sell target" when at or over the sell target.
30. "Falling knife" ("Cheap versus typical, and still dropping.") appears when the floor is at most 0.8 × typical and below recent, and recent is below typical. It never appears while collecting data.

### Scan page

31. Scan ranks only items with 14 or more days of data. Rankings are "Cheapest vs typical" (default), "Best margin" (typical after the cut minus floor), "Fast sellers" (Retail only) and "Your past winners" (items whose average sale after the cut beat the average buy, now at or under typical).
32. Filters are minimum percent under typical, minimum sold per day (Retail only), minimum item id and number of rows (default 50, at most 200). Columns are sortable, with missing values last.
33. Each row shows floor, recent, typical, floor / typical, margin per unit, ROI, a 14-day trend line (needs two days) and the falling-knife flag.
34. While no item has enough history, an empty result says "Still collecting price history." with the days collected out of those needed; otherwise "Nothing matches. Try clearing the filters above, or pick a different ranking."
35. Rows can be added to that game's watchlist with "Watch" (then shown as "Watching"). Forever and Classic scans rank the user's own data.
36. On the Market and Scan pages, a write after the game was switched in another tab is refused: "The game changed in another tab. Reload this page." On Market, changing a row of another game is refused with "That entry belongs to another game."

### Price alert emails

37. Alerts are off by default. In Settings the user turns them on and picks rules: a watchlist item reaches its buy target, reaches its sell target, or a held position's floor clears break-even after the cut.
38. Alerts need only the exact floor, not 14 days of history.
39. An email is sent when a rule turns on, not while it stays on. The same item and rule is not mailed again within 24 hours, even if the price leaves and returns, the item has no listings for a while, or the home market changes.
40. A user gets at most one email per run, listing up to 50 alerts from every game that had new prices; the rest follow after a later refresh. A failed send is retried.
41. Alerts go out only after new prices, never on stale ones, and only to verified, non-demo accounts. For Retail that is a Blizzard refresh. For Forever and Classic it is a new scan of the home market under 3 hours old, checked every 30 minutes; an item whose own last price is older than that (counted in whole hours) or that has none in that market keeps its state and waits for a newer price. The rules and the on/off switch are shared by all games; a game the user has turned off in Settings sends none.
42. Each email links to the items and Settings and offers one-click unsubscribe. The signed link works without signing in: opening it only asks for confirmation, and confirming turns all price alerts off.

### Auction houses (Forever, Classic)

43. Each realm has an Alliance, a Horde and a neutral auction house. A **market** is a realm and one of them, and each has its own prices, history and 14-day gate. Scans with no known realm or house, including all those from before houses were tracked, form an "Unknown (older scans)" market and stay there. Retail has one market.
44. Screens that show one price per item (Positions, the dashboard, Market, Scan, the item page's tiles, the header and the addon text) use the home market: the one the user chose, else the one scanned most recently.
45. The home market is chosen per game in Settings, or with the switch on Positions, Market and Scan when there is more than one. "Automatic" goes back to the newest scan. A market that was never scanned is refused with "Pick one of the auction houses you have scanned."
46. The item page compares every market that has prices for the item in a "By auction house" table (home first) once one of them is a known market, and charts a line for each.
47. Realm spellings that differ only in case or accents are one market.

## Invariants

1. A derived number (recent, typical, 60d, sold / day, and anything built on them) is never shown for an item with fewer than `min_days` days of data. Missing data is a dash or a message, never an estimate or zero.
2. The floor shown is an observed price, never an estimate.
3. Forever and Classic scans, and the stats from them, are visible to and computed from their owner only. They are never pooled.
4. One user's upload never changes another user's prices or item names, or the shared catalog's names.
5. Watchlists and alerts are private to their owner.
6. Read-only sessions (demo, admin viewing as a user) cannot add, edit, reorder or remove watchlist items.
7. A price fetch never duplicates a Blizzard snapshot and never leaves a half-written one.
8. The browser makes no third-party requests, for prices or anything else; Blizzard is called only by the server, with no personal data.

## Constraints

| Limit | Value |
|---|---|
| History needed for derived numbers (`ledger.prices.min_days`) | 14 days |
| Retail stale threshold (`ledger.prices.stale_hours`) | 3 hours |
| Sold / day window | 7 days |
| Retail hourly snapshots / daily rollups kept | 10 days (`LEDGER_SNAPSHOT_DAYS`) / 400 days |
| Scans kept | 90 days |
| Scan rows read per upload | 200,000 |
| Item name lookups | 300 per run, every 15 minutes |
| Watchlist | 500 items per game; group 64 characters, note 255 |
| Scan rows | default 50, max 200 |
| Alerts | 24-hour cooldown (`LEDGER_ALERT_COOLDOWN_HOURS`), 50 per email |
| Unsubscribe submissions | 20 per hour |
| Falling-knife ratio / below / above typical | 0.8 / 0.75 / 1.15 |

The falling-knife and estimate thresholds are not yet calibrated against real data (PLAN.md Phase 4).

## Out of scope

- Pooled or shared scans for Forever and Classic.
- The sold / day estimate outside Retail.
- Assigning scans from before houses were tracked to a market.
- Regions other than US, for now.
- Non-commodity (per-realm) Retail auctions.

## Pending (unverified)

- The Blizzard price pipeline has been checked against a mock only, not the live API (PLAN.md Phase 4).
- Forever scan events and browse results (unverified in game, PLAN.md Phase 17).
- Classic scans on a real client, including Classic Era browsing (unverified in game, PLAN.md Phase 17).
- Full AH scan commodity coverage on Forever and Classic Era (unverified in game, PLAN.md Phase 22).
- How the addon tells the auction houses apart (unverified in game, PLAN.md Phase 24).

## Where in the code

- Blizzard fetch and stats: `../../src/app/Services/PriceFetchService.php`, `PriceRollup.php`, `PriceStatsService.php`, `PricePruner.php`, `ItemNameFetcher.php` (same folder); schedule in `../../src/bootstrap/app.php`; limits in `../../src/config/ledger.php`.
  - Tests in `../../src/tests/Feature/`: `PriceFetchServiceTest`, `PriceRollupAndStatsTest`, `PriceMediansAndRollupSkipTest`, `PriceCommandsTest`, `ItemNameFetcherTest`, `HealthCheckTest`.
- Scan prices: `../../src/app/Services/ScanStatsService.php`, `../../src/app/Support/Market/`.
  - Tests: `ScanPricesTest`, `StatsIncrementalEqualityTest`.
- Markets: `../../src/app/Support/AuctionMarket.php`, `AuctionHouse.php`, `MarketHome.php` (same folder), `../../src/app/Services/HomeMarketService.php`, `ItemMarketsService.php`.
  - Tests: `AuctionMarketsTest`, `ItemHousesTest`, `HouseScreensTest`.
- Gating, freshness, names: `../../src/app/Support/MarketStats.php`, `../../src/app/Support/ItemName.php`, `../../src/app/Services/Freshness.php`, `../../src/app/Services/PositionsService.php`.
  - Tests: `MarketStatsTest`, `ItemNameIsolationTest`, `PositionsServiceTest`.
- Market and Scan pages: `../../src/app/Services/WatchlistService.php`, `ScanService.php`, `FallingKnife.php`; `../../src/app/Livewire/Market.php`, `Scan.php`.
  - Tests: `MarketTest`, `../../src/tests/Unit/FallingKnifeTest.php`.
- Alerts: `../../src/app/Services/AlertService.php`, `../../src/app/Console/Commands/AlertsSend.php`, `../../src/app/Http/Controllers/AlertUnsubscribeController.php`.
  - Tests: `AlertTest`, `GameWatchlistTest`.

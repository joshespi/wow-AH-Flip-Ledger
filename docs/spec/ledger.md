# Ledger

What a user's buys, sales and other records add up to: stock, cost, profit and net worth, and the screens that show them. Entering and editing trades is in [trades-reconcile.md](trades-reconcile.md); market prices are in [prices.md](prices.md).

## Behaviors

### The math

1. Stock is held at weighted average cost in whole copper: a buy adds its quantity and total cost, and removing units takes `floor(cost × removed / held)`.
2. The AH cut is 5%. A sale counts at its per-unit price net of the cut: `realized = net proceeds − average cost × qty sold`.
3. Only auction house sales move stock or P/L. An item is tracked from its first buy or first crafted output; earlier sales are ignored.
4. A sale of more units than are held takes what is held and counts the rest as "own stock": its share of the proceeds is reported apart and left out of realized profit.
5. Events replay in time order. At the same second the order is: buy, craft use, craft output, sale, corrections (adjust, writeoff, vendor), then lost deposits and recipe costs.
6. `break-even = avg cost / 0.95` and `target sell = avg cost × (1 + target margin) / 0.95`.
7. For held stock with a price: `value at floor = floor price × held × 0.95` (rounded) and `unrealized = value at floor − cost`. The status is "profit" when `floor × 0.95 > avg cost`, otherwise "under water".

### Corrections, deposits, recipes

8. `adjust` removes units at average cost and books no P/L. `writeoff` removes them and books their cost as a loss. `vendor` removes them and books `gold received − removed cost`.
9. A correction, like a sale, counts only from the item's first buy, and removes no more than is held.
10. A lost AH deposit is a loss in realized P/L with no stock change, counted from the item's first buy. Only deposits the addon recorded count; nothing is estimated for other expiries or cancels.
11. A recipe's cost is a realized loss on the item it makes, dated when the recipe was bought (even before the first craft), provided that item is tracked at all.
12. The Recipes page shows, per recipe: cost, linked crafts, units made and sold, profit on the sold units before the recipe cost, `net = profit − cost`, `ROI = net / cost` (dash until a unit sells) and the amount still to go or "Paid back".
13. Recipe credit follows stock oldest first: a sale credits a recipe only for the units it consumes that were crafted with that recipe.
14. A recipe is refused with "Name the recipe.", "Enter what the recipe cost." or "You can keep at most 500 recipes.". A craft linked to a recipe that is not the user's, or is for another item or game, is refused with "Pick one of your recipes for this item.".
15. Deleting a recipe removes its loss and unlinks its crafts, which stay. Changing a recipe's item unlinks its crafts.

### Crafts

16. A craft uses up its ingredients at their average cost with no P/L, and its output comes in costing their sum. The output's later sales book profit against that cost.
17. A vendor-priced ingredient is bought in the same step. Any other ingredient must be held in full at the craft time, or the save is refused: "The ledger has fewer than N of item X at the craft time. Check when you recorded the ingredient buy, or enter the price if it came from a vendor."
18. A write that would leave another recorded craft shorter of an ingredient (or, on moving a craft, of its output) than before is refused: "That would leave your craft of X on DATE short of Y. Check the craft times, or record more of that ingredient first." This covers new or moved crafts, buy edits and deletes, vendoring, raising a correction and deleting a craft.
19. A shortage that already existed does not block a write. A sale that a craft change leaves uncovered counts as own stock instead of being refused.
20. Deleting a craft removes all of its rows, including its vendor buys.

### Dashboard and Positions

21. The dashboard shows realized P/L, unrealized P/L, stock at cost, stock at floor and own-stock sales, plus "Deposits lost" when any exist (already inside realized; recipe costs are not part of it).
22. It warns "Concentrated:" when one item is more than 40% of stock at cost.
23. "Realized over time" covers today, this week (from Monday), this month, this quarter and all time, in the user's timezone, each but all time with the previous period.
24. It lists the 12 largest open positions by cost and the 20 newest buys and tracked sales. A user with no positions sees "Your ledger is empty" with import, upload and setup links.
25. Positions lists open positions, largest cost first, and hides closed ones (none held) behind "Show N closed positions". Closed positions show no floor but keep realized P/L.
26. A held item with no price shows "no price yet" and is left out of stock at floor and unrealized; the tile says how many are unpriced. For Forever and Classic with nothing priced, both totals show a dash.
27. Recent, typical, 60-day average, sold per day and everything built on them stay blank until the item has 14 days of history, with "collecting data (N/14)". Days to sell is `held / (sold per day × market share)`. See [prices.md](prices.md).
28. When the latest inventory upload shows fewer units than the ledger holds (an item absent from it counts as 0), the row says "N more than your TSM stock". No snapshot means no warning.
29. Items without a name show as "Item #id"; two held items sharing a name get their id appended.

### Item page

30. The item page shows held, average cost, realized, floor and the gated estimates; highest, lowest and average sale price per unit after the cut; and a count of expired auctions since the last sale ("Expired, never sold" if none ever sold).
31. The timeline lists buys, sales, crafts, corrections, expiries, cancels, lost deposits and recipe costs, newest first, with the position after each counted stock move. Events the ledger does not count are marked "untracked".
32. The timeline shows the newest 100 events and says "Showing the newest N of M events."; totals and position always use the full history.
33. Sold units not covered by tracked buys are noted: "N sold units were not covered by your tracked buys (own stock) and are left out of realized profit."
34. The chart covers the last 90 days of the newest data held, not of today's date.
35. The page is a 404 when the user has no events for the item and there is no name or price for it. `?game=` picks one of the user's enabled games; anything else follows the game switch.

### Games

36. Retail, Forever and Classic are separate ledgers; the same item id in two games is never merged.
37. The sidebar switch offers each enabled game, plus All when two or more are enabled. The choice is remembered (a read-only session keeps it for that session only); a default game set by the user applies to new sessions.
38. Under All, the dashboard shows each game and a total (sums only), running realized P/L per game and in total, a side-by-side table and open positions tagged by game.
39. Side by side: sell-through is `sold / (sold + held)`; "Flips per day (30d)" is the number of sales that booked profit or loss in the last 30 days (not write-offs, vendor sales, deposits or recipe costs), divided by 30.
40. A total with no price data in one game adds up only the priced games.
41. Under All, a page that works on one game shows the first enabled game and says so; Positions redirects to the dashboard.

### Gold and net worth

42. The gold card shows the latest gold, `net worth = gold + held stock at floor (at cost where unpriced)`, and one total per UTC day over 30 days, 90 days, 1 year or all time, with the change over each range.
43. Ranges end at the newest recorded day, not today. A change needs at least two days.
44. With several games, each game's last value is carried forward; "As of" is the oldest of the games' newest samples.
45. For one day and game the sample recorded latest wins, so an older file cannot overwrite a newer total. Undoing an upload leaves gold history.
46. With no gold data the card says "Upload a file from addon 1.2.0 or later to start tracking your gold. Each character counts from the first time you log into it with that version."

### Display

47. Money reads `1,234g 56s 78c`; under 1g it drops the gold and silver padding (`5s 03c`). Profit and loss also carry a `+` or `−` sign, so colour is not the only cue.
48. No data is shown as a dash, never as zero or a made-up number.

### Calculator

49. The Calculator page takes a per-unit cost (gold text such as `5g25s55c` or `5.2555`) and an optional quantity, and reads or stores nothing.
50. For margins 0, 5, 10, 15 and 25% plus the user's target margin it shows `sell = ceil(cost × (1 + margin) / 0.95)` and `profit = round(sell × 0.95) − cost` per unit, and per stack when a quantity is given.
51. Bad input is refused with "Not a gold amount. Try 5g25s55c or 5.2555." or "That cost is out of range.".

### Auction houses (Forever, Classic)

52. Sales, expiries, cancels, lost deposits and buys carry the auction house when known. It is a label only: stock and cost stay one pool per item (stock is in bags), and no figure is computed differently for it.
53. The dashboard's "Realized by auction house" card splits all-time realized P/L and sales by house, once any has a known one. The rows add up to realized P/L; the "Unknown or not an auction" row holds auctions with no recorded house, write-offs, vendor sales and recipes.
54. The item page's timeline marks each event that has a known house. Which market's prices the screens use is in [prices.md](prices.md).

## Invariants

1. One replay produces the numbers: the dashboard, positions, item page, recipes, craft checks, addon feed and scoreboard agree for the same data.
2. A user's ledger is built only from that user's records, plus shared Retail prices and names. Another user's rows never change it, and another user's recipe is not found.
3. Realized totals equal the sum of the booked P/L events, so the all-time range matches the dashboard tile.
4. Floor, cost and P/L are exact; only the estimates are gated.
5. A new write or upload shows on the next page load.
6. Read-only sessions (demo, impersonation) cannot record recipes or crafts; see [accounts-privacy.md](accounts-privacy.md).
7. Gold is shown only to its owner and carries no character names.

## Constraints

1. Quantity 1 to 10,000,000 per trade; cost at most 100,000,000g per trade; unit price at most 10,000,000g; item id at most 999,999,999.
2. Times from 2004-01-01 to 2 days in the future. Gold samples may be at most 1 hour ahead and at most 1,000,000,000g.
3. At most 20 ingredients per craft and 500 recipes per user.
4. Target margin 0 to 500%; market share 0.1 to 100% (both in Settings).

## Out of scope

- Multiple WoW accounts per game, for now. Gold has no account key, so a day holds one account's total (the newest sample), not the sum.
- Splitting stock or average cost by realm or auction house, and splitting P/L by realm. One ledger per game; only realized P/L is broken down by auction house.
- Lot-by-lot costing (FIFO or LIFO) for P/L; only recipe credit follows oldest stock.
- Estimating deposits, or counting TradeSkillMaster expiries as deposit losses.
- Profit on own stock (gathered or pre-existing items).

## Pending (unverified in game)

- Lost deposits: the post confirmation event, deposit amount and partial-sale refund behind the recorded loss (unverified in game, PLAN.md Phase 16).
- Expired and cancelled auctions on the item page, and bank and warband bank counts behind "more than your TSM stock" (unverified in game, PLAN.md Phase 12).
- Forever buys, sales, mail and banks (unverified in game, PLAN.md Phases 12, 17).
- Gold and warband bank event timing on all games (unverified in game, PLAN.md Phase 21).
- The auction house recorded on buys and mail (unverified in game, PLAN.md Phase 24).

## Where in the code

- Replay and math: [LedgerService](../../src/app/Services/LedgerService.php), [LedgerEvents](../../src/app/Services/LedgerEvents.php), [Holding](../../src/app/Support/Holding.php), [Money](../../src/app/Support/Money.php), [Bounds](../../src/app/Support/Bounds.php)
- Screens: [PositionsService](../../src/app/Services/PositionsService.php), [ItemDetailService](../../src/app/Services/ItemDetailService.php), [CombinedService](../../src/app/Services/CombinedService.php), [RealizedRangesService](../../src/app/Services/RealizedRangesService.php), [GoldService](../../src/app/Services/GoldService.php), [views](../../src/resources/views/)
- Crafts and recipes: [TradesService](../../src/app/Services/TradesService.php), [RecipesService](../../src/app/Services/RecipesService.php)
- Games: [Game](../../src/app/Support/Game.php), [User](../../src/app/Models/User.php)
- Tests: [LedgerServiceTest](../../src/tests/Unit/LedgerServiceTest.php) (including legacy-tool parity), [MoneyTest](../../src/tests/Unit/MoneyTest.php), [PositionsServiceTest](../../src/tests/Feature/PositionsServiceTest.php), [LedgerPagesTest](../../src/tests/Feature/LedgerPagesTest.php), [ItemDetailTest](../../src/tests/Feature/ItemDetailTest.php), [CraftTest](../../src/tests/Feature/CraftTest.php), [RecipeTest](../../src/tests/Feature/RecipeTest.php), [RealizedRangesTest](../../src/tests/Feature/RealizedRangesTest.php), [GameViewTest](../../src/tests/Feature/GameViewTest.php), [GoldTest](../../src/tests/Feature/GoldTest.php), [CalculatorTest](../../src/tests/Feature/CalculatorTest.php)
- Calculator: [Calculator](../../src/app/Livewire/Calculator.php)

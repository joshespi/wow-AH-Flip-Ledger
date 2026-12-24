# Trades and reconcile

What the app must do when a user records what they bought, crafted, learned or lost. Profit and loss, cost basis and holdings math are in [ledger.md](ledger.md); uploads are in [ingest.md](ingest.md).

## Behaviors

### Trades

1. A buy has an item, a quantity, a lot total cost (not per unit), a time, an optional note and, on Forever and Classic, an optional auction house (Alliance, Horde or Neutral; unknown by default). Gold reads as `2730.82` or `2,730g 82s`, and the time is read in the user's timezone.
2. While the quantity and cost are typed, the form shows the per-unit price.
3. The list shows the current game's trades (buys, corrections and craft rows), newest first, 25 per page. Buys can be edited and deleted; craft rows are changed only as a whole craft.
4. The filter matches the shown item name. It also matches by item id only when the text is a bare id (`242639` or `i:242639`), so "Tier 3" does not match item 3.
5. An item box takes an id or an exact name (any case) and suggests items by shown name. A shown name is the user's own name from their uploads, else (Retail only) Blizzard's name, else `Item #id`.
6. An unknown name is refused with `No item named "X" is known yet. Use its item id.` A name two items show is refused with `"X" matches several items. Use its item id.`
7. On Retail, a Blizzard name that the user's own name replaced still resolves, if no item shows that name and only one Blizzard item has it.
8. Paste reads "You won an auction for [Name]xQty for price" lines and ignores other lines; quantity defaults to 1, and an item link gives the id. The buys are stamped with the current time.
9. A paste is all or nothing, and a bad line is named (`line N: ...`). A paste with no such lines is refused with `No "You won an auction for ..." lines found.`; one over 256 KB with `That paste is too large.`
10. Editing a buy that was vendored through Reconcile moves its vendor sale with it, at the same price each. Deleting that buy also deletes the vendor sale, and the confirmation says so.
11. Deleting a buy that came from Reconcile puts its suggestion back in the pending list.
12. Another user's trade is "not found".

### CSV import/export

13. Import takes a file or pasted text with a header row holding `time,item,qty,cost` and optionally `note` and `house`, in any order. A template can be downloaded and imports cleanly.
14. `time` is ISO 8601, read in the user's timezone when it has no offset. `item` is `i:ID` or a name that matches exactly one item; a bare number is read as an item id. `cost` is the lot total in gold. `house` is `a`, `h`, `n` or Alliance, Horde, Neutral, Unknown (any case), or empty; anything else is refused with `line N: bad house "..." (...)`, and naming a house for Retail with `... has no separate auction houses, leave house empty`.
15. Import is all or nothing. Row errors name the CSV line (the header is line 1), for example `line 4: "X" matches 2 items, use i:ID`, `line 4: bad qty "..."`, `line 4: bad time "..." (...)`, `line 4: Not a gold amount.` or `line 4: quantity must be between 1 and 10,000,000.`
16. A header missing a column or repeating one is refused as a `line 1:` error. Pet items are refused with `only items (i:ID) can be traded`.
17. Importing the same file again adds nothing, and the page reports how many buys were new and how many were already imported. Rows are the same when time, item, quantity and cost match (not the note or house); identical lines in one file are separate buys.
18. The duplicate check covers all of the game's buys, however they were entered (hand, paste, reconcile, import), except craft vendor buys; re-importing the export adds nothing. With n matching buys stored, a file's first n identical rows are duplicates. Two identical buys in the same second can't be told apart.
19. Submitting nothing shows `Choose a CSV file or paste its contents.` After an error, pasted text up to 64 KB is kept in the box.
20. Export downloads the active game's buys, oldest first, in the import format (`time,item,qty,cost,note,house`). Craft vendor buys and corrections are left out.
21. Exported text that a spreadsheet would read as a formula is prefixed with `'`.

### Crafts and recipes

22. A craft records what was made and its ingredients, each taken from held stock or bought from a vendor at a unit price. It is all or nothing, and its cost moves into the product with no profit or loss ([ledger.md](ledger.md)).
23. A stock ingredient must be held in full at the craft time. Otherwise: `The ledger has fewer than N of item ID at the craft time. Check when you recorded the ingredient buy, or enter the price if it came from a vendor.`
24. Other refusals are `Add at least one ingredient.`, `A craft can have at most 20 ingredients.`, `List each ingredient once, and not the item you are making.` and `Enter the vendor price of each ingredient, at most 10,000,000 gold.` A field that does not read is prefixed `Ingredient N:`.
25. While the form is filled in, it suggests held stock or the last vendor price paid, and estimates the batch cost.
26. If the user has exactly one recipe for the product, the craft links to it unless "none" is chosen. A recipe that is not the user's, or not for that item and game, is refused with `Pick one of your recipes for this item.`
27. Repeat craft records the same ingredients scaled to a new output quantity. A quantity that would need part of a unit is refused with `Choose an output quantity that uses whole units of every ingredient.`
28. A craft's time can be edited, and a craft is deleted as a whole: product, ingredient use and its vendor buys.
29. **Craft shortage rule:** recording or moving a craft, editing or deleting a buy, vendoring, raising a correction or deleting a craft is refused if it would leave another recorded craft shorter of an ingredient than before. The message is `That would leave your craft of X on DATE short of Y. Check the craft times, or record more of that ingredient first.`
30. A shortage that already existed does not block a write. Sales are not re-checked: a sale left uncovered counts as the user's own stock.
31. The recipes page adds, edits and deletes bought recipes (name, product, cost, date, note) and shows crafts, units made and sold, profit, net and ROI. ROI is shown only once a unit has sold.
32. Recipe refusals include `Name the recipe.`, `Enter what the recipe cost.` and `You can keep at most 500 recipes.`
33. Deleting a recipe keeps its crafts, unlinked, and removes its cost from P/L. Changing a recipe's product also unlinks its crafts.

### Corrections

34. The item page's "Correct holdings" card sets the held quantity lower, either as "The ledger was wrong" (removed at average cost, no P/L) or "Written off" (their cost is a realized loss). It cannot add stock.
35. Refusals are `Held must be a whole number.`, `The ledger holds none of this item.`, `Held must be less than N. To add stock, add a buy.` and `Pick what happened to the rest.`
36. If the latest inventory snapshot shows less than the ledger holds, the card warns that uncollected sale mail may be the reason, so that sales are not counted twice.
37. The card lists up to 20 corrections for the item. A holding correction's units, kind and note can be edited (its time stays); any correction, including a vendor sale, can be undone.
38. An edited correction must remove at least 1 (`Removed must be at least 1. To remove none, undo the correction.`) and no more than was held (`Removed must be at most N.`).
39. On an item page opened for a specific enabled game, corrections go to that game.

### Reconcile

40. Buys found in uploads are only suggestions. Nothing enters the ledger until the user accepts it.
41. Pending suggestions are listed newest first, at most 200 at a time. A suggestion is hidden when a recorded buy of the same item and quantity is within 10 minutes of it.
42. A CSV-imported buy also hides suggestions of that item within 10 minutes whose unit price is within 10%, whatever the quantity.
43. A suggestion whose quantity is exactly twice a nearby buy's is flagged "Likely double count".
44. Accept adds a buy with the suggested values, including the auction house the upload recorded (shown in the list on Forever and Classic); Edit lets the user correct quantity, cost and time first.
45. Vendored adds the buy and sells all of it to a vendor at the buy's time, as one action; the price difference is realized P/L. The price box starts from the user's last vendor price for the item, else Blizzard's sell price. A missing or too large price is refused.
46. Ignore removes a suggestion for good; a re-upload does not bring it back. When a TSM upload replaces an ignored addon suggestion, the TSM copy stays ignored.
47. Rows can be accepted, vendored or ignored in bulk, or all except likely doubles. Rows that cannot be handled are skipped, and the message says how many were skipped.
48. A suggestion that was already handled, or belongs to another user or game, is refused with `That suggestion was already handled.`
49. An upload whose suggestions were accepted cannot be undone: `Some of its buys are already in your trades. Delete those trades first.` Deleting those trades unblocks undo.

## Invariants

1. Users see and change only their own trades, recipes and suggestions.
2. A user's uploaded names are shown to and resolved for that user only. They never change the shared catalog or let an item claim a name for anyone else.
3. Forever and Classic never use the Retail catalog's names.
4. Every write here is refused in a read-only session: `The demo is read-only. Create an account to try this.` or `You are viewing this account as an admin, so it is read-only.` A plain form post (CSV import) redirects back with a read-only notice in the banner.
5. An admin viewing as a user cannot export trades.
6. Trades, crafts, recipes, corrections and suggestions belong to one game and never show in another's ledger.
7. A page stays on the game it was drawn for. Adding a buy, paste, repeat craft, craft, recipe, CSV import, and every Reconcile or correction action is refused after a switch in another tab: `The game changed in another tab. Reload this page.` Editing or deleting an existing row on the trades or recipes page is not refused.
8. A refused write saves nothing (imports, pastes and crafts are all or nothing; bulk Reconcile actions skip only the rows that fail).

## Constraints

| Limit | Value |
|---|---|
| Quantity | 1 to 10,000,000 |
| Lot cost | 0 to 100,000,000 gold (a recipe's cost must be above 0) |
| Vendor price each | up to 10,000,000 gold |
| Item id | 1 to 999,999,999 |
| Time | from 2004-01-01 (UTC) to 2 days ahead of now |
| Note | 255 characters (longer is cut); control characters are removed |
| Recipe name | 100 characters (longer is cut) |
| Recipes per user | 500 |
| Ingredients per craft | 20 |
| CSV import | 1 MB and 5,000 rows; 20 imports per user per hour by default |
| Paste | 256 KB |

Quantity boxes take whole numbers of at most 9 digits, with or without thousands commas.

## Out of scope

- Adding stock through a correction (add a buy instead).
- Editing a single row of a craft.
- Selling to a vendor from the Correct holdings card (use Vendored in Reconcile).
- Importing anything but buys by CSV.
- Separate handling of multiple WoW accounts in one game (a known gap, out of scope for now).

## Pending (unverified in game)

- Suggestions from the addon's recorded buys on Forever and Classic (unverified in game, PLAN.md Phases 12, 17). Retail buys are confirmed.
- The Correct holdings stock hint when it comes from the addon's bank or warband bank scan (unverified in game, PLAN.md Phase 12).

## Where in the code

- [TradesService](../../src/app/Services/TradesService.php), [TradesPasteParser](../../src/app/Services/TradesPasteParser.php)
- [TradesImportService](../../src/app/Services/TradesImportService.php), [TradesCsvParser](../../src/app/Services/TradesCsvParser.php), [TradesController (export)](../../src/app/Http/Controllers/TradesController.php)
- [ReconcileService](../../src/app/Services/ReconcileService.php), [RecipesService](../../src/app/Services/RecipesService.php)
- [ItemName](../../src/app/Support/ItemName.php), [Bounds](../../src/app/Support/Bounds.php)
- [Livewire components](../../src/app/Livewire)

Tests, in [tests/Feature](../../src/tests/Feature): `TradesPageTest`, `TradesImportTest`, `CraftTest`, `RecipeTest`, `CorrectHoldingsTest`, `ReconcileTest`, `ItemNameLookupTest`, `ItemNameIsolationTest`, `ReadOnlyServicesTest`, `UploadUndoTest`, `AddonIngestTest`; and [LivewireWriteGuardTest](../../src/tests/Unit/LivewireWriteGuardTest.php).

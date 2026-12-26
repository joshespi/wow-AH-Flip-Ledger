# Addon and feed

What the in-game addon records for the site, how the site's ledger gets back into the game, and what must stay compatible across addon versions. Upload and ingest rules are in [ingest.md](ingest.md).

## Behaviors

### What the addon records

1. The addon makes no network requests. It writes `WowFlipLedger.lua` (account-wide SavedVariables) at logout or `/reload`, and the player uploads that file by hand.
2. It records commodity purchases with the total copper paid. A purchase whose price it cannot tell is counted as missed, not recorded.
3. It records a sale when the player collects the mail: item, quantity, gross price (the bid, else the buyout) and the auction house cut (5%). The site books gross minus cut.
4. It records expired and cancelled auctions when their mail is collected. Sales and these records are only seen if the mail is collected with the addon loaded.
5. It records a lost deposit when an expiry or cancel uses up a commodity post it saw being made (addon 0.3.0+). Posts it did not see, and posts older than 40 days, book no deposit.
6. Every record carries its realm. A record made before the client knows the realm is held until it does, never guessed; the site drops records with no realm or an invalid one. On Forever and Classic a record also carries its auction house when the addon knows it (rule 36).
7. Sale mail names the item but not its id. The addon uses the names it has learned; a name matching several items, or none, is held back and uploaded as unresolved. See [ingest.md](ingest.md) for how the site treats those.
8. It records held stock per item, summed over characters: bags, bank, warband bank, own unsold auctions and mail, each as last seen. Bank contents are read only while the bank is open.
9. It records total gold (every character's plus the warband bank), one value per UTC day, the day's last save winning. Gold and bags are read during play, never while logging out or zoning (the client answers 0 and empty then); a total of 0 is not written.
10. A character not seen for 90 days stops counting toward stock and gold.
11. On Forever and Classic it records auction house prices from searches, browse results and full scans; Retail records none for the site. A full scan is allowed once per 15 minutes. Prices are kept apart per market (realm and auction house); while either is unknown they go to one unknown market.
12. Characters appear in the file only as salted hashes of their GUID. No character names, buyer names or seller names are written.
13. The file names the client that wrote it (`interface` number), which the site uses to refuse a file uploaded as another game ([ingest.md](ingest.md)).

### Send to addon

14. `/addon/import` (signed-in, verified users) shows one line of text for the active game, with a Copy button and the number of positions in it. With the All view it uses the first enabled game.
15. The text holds open positions (held, average cost, break-even, target sell, floor, recent, typical, unrealized, profit/underwater, below/above), the realized, unrealized and stock-at-floor totals, the target margin, the data and price times, and whether prices are stale. It carries item ids, not names.
16. Values the screens do not show (too little history, no price) are empty in the text, never invented.
17. It also carries per-item auction expiry counts, the exact cost of held stock, which items the ledger tracks, the newest addon upload's file time and the TradeSkillMaster span.
18. At most 300 positions are sent. When more are open, the page says "Only your first :n positions fit."
19. For Forever and Classic the page says the prices come from the user's own auction house scans.
20. In game, `/wfl import` opens a box; a good paste is stored and reported as "Imported N <Game> positions."
21. A bad paste is refused and the previous import kept, with one of these messages:
    - "That is not ledger text. Copy it again from the site (Send to addon)."
    - "The text is cut off or changed. Copy it again from the site." (checksum)
    - "This text is from a newer version of the site. Update the addon." (not `WFL1`)
    - "The text is damaged. Copy it again from the site."
    - "This text names an unknown game."
    - "This text is for <Game> and this is <Game>. Switch game on the site and copy again."
22. Imported numbers change only with a new paste, or at login when the desktop app has put newer text into the game (1.8.0; a bad, older or other game's text there is ignored without a message). The addon says how old the data is, and past one day asks the player to upload and import again; stale prices are flagged too.
23. Older addon versions (1.2.0 on) still accept the text. Those before 1.5.0 may report more imported positions than they show: 1.3.0 and later versions count one extra, 1.2.0 also counts each per-item entry.

### Since-import merge

24. The addon adds its own records that the import does not hold on top of the imported positions, and marks them "since import". No `/reload` is needed.
25. A record is new if its time is after the newest sale, expiry, cancel, buy or lost deposit the site holds for the game (`through`).
26. It is also new if the addon added it after its last save at or before the uploaded file's time and it falls outside the TradeSkillMaster span (lost deposits count even inside the span). This catches back-dated mail collected after the upload.
27. Without the upload time or the addon's save history (including records from before 1.5.0), only rule 25 applies.
28. A buy adds stock at weighted average cost, before the user accepts it on Reconcile. A sale removes stock at average cost and books net minus cost, only for the units the merged position holds; a sale of an item with no held stock changes nothing.
29. A lost deposit is booked as a realized loss only for an item with a position in the merge or one the site tracks (has a buy or craft).
30. Changed positions get new average, break-even, target sell, unrealized and profit/underwater figures, using the imported floor. A position that reaches zero held is no longer listed, and stock at floor stays as imported.
31. Expiry counts in the tooltip start from the site's counts and add the addon's own later expiries; a later own sale restarts the "since last sale" count.

### Under-vendor warning (1.6.0)

32. When a unit price after the 5% cut is below the vendor price, a large red banner shows over the auction house window.
33. After such a post (including TradeSkillMaster's posts) a chat line and large on-screen text with a warning sound appear, at most once per item per 30 seconds. It only warns and never stops or changes a post.

### Distribution

34. The addon ships through CurseForge (project 1783753). `/setup` links to it (`LEDGER_ADDON_URL` overrides the link); the site builds and serves no zip.
35. The addon shares the release number in `src/VERSION`. Packaging fails unless `addon/CHANGELOG.md` has a section for that version, and every addon change gets a new version and entry.

### Auction houses (1.7.0, Forever and Classic)

36. The open auction house is read from the auctioneer's faction (no answer leaves the house unknown); the zones of Booty Bay, Gadgetzan and Everlook always count as neutral. A buy takes the house it was bought at; a mail takes it from the sender's name, else from the posts it uses up when all open posts of the item agree, else it is left unknown. Retail has one house and records none.
37. Tooltips show the last price seen at each auction house, and `/wfl recorder` shows the current house and the records per house.

### Minimap button (1.9.0)

38. A button on the minimap's edge opens and closes the positions panel, as `/wfl` does. Its tooltip says how old the data is.
39. Dragging moves it around the edge. `/wfl minimap` hides or shows it (shown by default). Place and visibility are saved for the whole WoW account.
40. On Retail the addon menu by the minimap opens the panel too, also while the button is hidden.

## Invariants

1. The import string keeps format `WFL1`: 12 colon-separated top-level fields (`WFL1` included) followed by an Adler-32 checksum.
2. Every position entry has exactly 12 comma-separated fields. There is never a 13th, because addon 1.2.0 demands exactly 12 (1.3.0+ ignore extra fields and entries).
3. New data rides inside the positions field as 12-field entries that 1.2.0 reads as held-0 positions it never shows: one meta entry (id `0`) and per-item entries (negative id). Per-item entries are sent only when there is a `through`.
4. The golden line (`AddonImportStringTest::GOLDEN` and `addon/tests/fixtures/import.txt`) changes together with the site encoder and the addon's `ns.parseImport`.
5. The site and the addon compute the same money: average cost, 5% cut, break-even `ceil(avg / 0.95)`, target sell `ceil(avg × (1 + margin) / 0.95)`, and unrealized as net value at floor minus cost.
6. The text is made only from the signed-in user's data for one game, and the addon refuses it on a client of another game.
7. The string carries no item names or other free text, so it cannot inject chat escape codes.
8. No character names in the addon's file.
9. A record the site's copy already covers is not counted again in "since import" (see the multiple-account gap below).
10. Record shapes are a contract between the addon and the site's parser: players run older addon versions, so a change must not make their records unreadable.

## Constraints

- Feed: 300 open positions, 300 items with expiry counts, 300 closed tracked items.
- Addon log: 50,000 records (trimmed once 1,000 over), 500 unresolved sales, 500 records waiting for a realm, 6,000 learned names, 2,000 open posts, 200 save stamps.
- Addon prices: 150,000 rows over 14 days. Gold: 400 days.
- Site parser: file 48 MiB, 1,000,000 lines, 300,000 log records, 200,000 price rows, 1,000 gold rows, 50,000 names; realm names up to 64 characters. Upload request limits are in [ingest.md](ingest.md).
- Record widths are exact: expired and cancelled 5 fields, buy and deposit 6, sale 7, each plus one more field (`a`, `h` or `n`) when the auction house is known. A record of another width, or with another house code, is dropped.

## Out of scope

- More than one WoW account per game, for now (known gap). The upload time sent to the addon is the newest across accounts, so the account that did not upload last can miss records from "since import". Gold per day also shows whichever account's sample was recorded latest that day.
- Watchlist and alerts: not in the import string, and the addon has neither.
- Crafts, sale corrections and other site-only entries made after the import are not reproduced in game; they arrive with the next paste.
- Lost-deposit estimates: an expiry without a recorded deposit books nothing.
- Sharing price scans between users.
- The addon's other in-game UI (panel, tooltip history), except where it shows imported data.

## Pending (unverified in game)

Retail commodity buys and sale invoices were confirmed on a real client (PLAN.md Phase 12). The following were not:

- Retail expired and cancelled mail, and bank and warband bank scanning (unverified in game, PLAN.md Phase 12).
- Forever buys, sales, mail and banks (unverified in game, PLAN.md Phases 12 and 17).
- Lost deposits: the post confirmation event, the quoted deposit against gold taken, and the refund on a partial sale (unverified in game, PLAN.md Phase 16).
- Forever and Classic price scans, including Classic browsing (unverified in game, PLAN.md Phase 17).
- Auction houses: the faction read at a goblin auctioneer, the map ids of the goblin towns, and the sender names on mail from each house (English clients only) (unverified in game, PLAN.md Phase 24).
- Full scan coverage on Forever and Classic (unverified in game, PLAN.md Phase 22).
- Pasting a real import string and watching "since import" move (unverified in game, PLAN.md Phase 20).
- Gold and warband bank event timing (unverified in game, PLAN.md Phase 21).
- Under-vendor warning frames and prices (unverified in game, PLAN.md Open work).

## Where in the code

- Feed and string: [AddonFeedService](../../src/app/Services/AddonFeedService.php), [AddonImportString](../../src/app/Support/AddonImportString.php)
- Page: [AddonImportController](../../src/app/Http/Controllers/AddonImportController.php), [import.blade.php](../../src/resources/views/addon/import.blade.php)
- File parser: [AddonParser](../../src/app/Services/AddonParser.php)
- Addon: [Core.lua](../../addon/WowFlipLedger/Core.lua) (`ns.parseImport`, `ns.merge`, `ns.cutoff`), [Recorder.lua](../../addon/WowFlipLedger/Recorder.lua), [Inventory.lua](../../addon/WowFlipLedger/Inventory.lua), [Prices.lua](../../addon/WowFlipLedger/Prices.lua), [Scan.lua](../../addon/WowFlipLedger/Scan.lua), [Vendor.lua](../../addon/WowFlipLedger/Vendor.lua), [Minimap.lua](../../addon/WowFlipLedger/Minimap.lua)
- Release: [CHANGELOG](../../addon/CHANGELOG.md), [addon-release.md](../addon-release.md)
- Site tests: [AddonImportStringTest](../../src/tests/Unit/AddonImportStringTest.php), [AddonImportPageTest](../../src/tests/Feature/AddonImportPageTest.php), [AddonFeedServiceTest](../../src/tests/Feature/AddonFeedServiceTest.php), [AddonFeedCutoffTest](../../src/tests/Feature/AddonFeedCutoffTest.php), [AddonParserTest](../../src/tests/Unit/AddonParserTest.php), [AddonParserRecordShapeTest](../../src/tests/Unit/AddonParserRecordShapeTest.php)
- Addon tests: [addon/tests](../../addon/tests/run.sh)

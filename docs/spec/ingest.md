# Ingest

How a user's game data gets into the site: the upload page (`/uploads`), what is accepted or refused, what is stored, and how an upload is undone.

## Behaviors

### Uploading

1. Only a signed-in, verified user can reach `/uploads`. Manual upload there is the only way to send game data, unless the desktop app is switched on for the site (`LEDGER_DESKTOP`): then a connected PC can upload the same files, with the same checks except the realm-based game check.
2. A user can upload `WowFlipLedger.lua` (our addon) or `TradeSkillMaster.lua`, plain or gzipped. A file that starts with `WowFlipLedgerDB = {` is read as an addon file; anything else is read as a TSM file.
3. A user with several games enabled picks the game the file came from; with one enabled game it is not asked. An unknown game value is refused, and a form request with no game counts as Retail. The desktop app must name the game: without a known one its upload is refused.
4. A successful upload shows "Upload processed." and switches that game on for the user if it was off.
5. A file is required. A file over 50 MB fails validation.
6. The page lists the user's 20 newest uploads, failed ones included: time received, file saved time, game (if several), source, result with any error, and counts of new sales, expired and cancelled rows.
7. That summary also says how many records were skipped for having no realm or an unreadable realm name.

### Refused files

Every refusal below is shown to the user and recorded in the history as a failed upload. It changes no data.

8. Wrong or damaged files are refused with:
    - "That does not look like TradeSkillMaster.lua (no TradeSkillMasterDB table)."
    - "That does not look like WowFlipLedger.lua (no WowFlipLedgerDB table)."
    - "The compressed upload is corrupt or expands to more than the allowed size."
9. Oversized files are refused with "That file is too large to be a ... data file.", "That file has too many lines to be a ... data file." or "That file has too many log entries to be a ... data file.", naming TradeSkillMaster or WoW Flip Ledger.
10. A second upload that cannot start within 10 seconds because another is running is refused with "Another upload for your account is still being processed. Try again in a minute."
11. If saving fails, the user sees "Could not save your data. Nothing was changed."

### Wrong-game check

12. An addon file that names a different client from the chosen game is always refused: "This file was saved by the :file client but was uploaded as :game. Upload it as :file."
13. A TSM file (or an addon file whose client is not recognized) is judged by its realms. It passes if any of them is already in the user's data for the chosen game.
14. If all its realms are known in exactly one other game, it is refused: "This file's realms (:realms) are in your :other data, not :game. Upload it as :other, or tick "Upload anyway" if it really is from :game." If that other game is switched off, "Turn :other on in Settings first." is added.
15. Otherwise, if the chosen game already has data, it is refused: "None of this file's realms (:realms) are in your :game data. Check which game folder it came from, or tick "Upload anyway" if it really is from :game." A user with one enabled game also sees "If it is from another game, turn that game on in Settings first."
16. A first upload to a game with no comparable data passes.
17. After a realm-based refusal (14 or 15) the user can tick "Upload anyway (choose the file again)" and resubmit. A client mismatch (12) offers no override.
18. Realm names match ignoring case, spaces and hyphens. Forever and Classic addon realm names are not compared, because they never match TSM's.

### What gets stored

19. An upload stores auction sales, expired and cancelled auctions, auction buys (as suggestions), inventory counts and item names. An addon file also adds lost deposits, daily gold totals and, for Forever and Classic, price scans. Item names are kept per user and game for every game, Retail included. The upload page's "only ... are stored" line lists all of these. On Forever and Classic, sales, expiries, cancels, buy suggestions, lost deposits and price scans also carry the auction house (Alliance, Horde or neutral) when the addon recorded it, else unknown; TSM rows are always unknown.
20. Uploaded buys never become trades on their own; they wait as pending suggestions for Reconcile (see trades-reconcile.md). Vendor purchases in a TSM file are ignored.
21. An addon sale is stored at its price after the auction house cut.
22. A row with an implausible item, quantity, price, time or missing realm is skipped; the rest of the file is still imported.
23. A Retail addon sale that carries only an item name gets an id only when exactly one item has that name, among the user's own names and Blizzard's commodity names. Otherwise it is skipped; such sales in Forever and Classic are always skipped.
24. Inventory is the latest snapshot only. A file older than the stored snapshot does not replace it, and a file with no inventory does not wipe it.
25. A TSM file replaces the whole inventory of its game. An addon file updates only the items it lists and removes items an earlier addon file counted that it no longer lists.
26. The addon's snapshot is dated by its last save. A TSM file is dated by the file's modified time; if that is missing or more than a day in the future, it cannot replace an existing snapshot.
27. Addon price scans (Forever, Classic) keep one price per market (realm and auction house), item and hour, the newest scan winning. Scans with no known realm or house are kept in one unknown market. Retail files store no scans.
28. Gold is kept as one total per UTC day per game, the newest sample winning, so an older file cannot overwrite a newer total. A total of 0 is neither stored nor charted (addons up to 1.8.0 wrote false zeros).

### Undoing an upload

29. A user can undo the newest successful upload of each game, after confirming "Remove the rows this upload added?". Failed uploads do not block this.
30. Undo removes the sales, expired, cancelled, buy suggestion and lost deposit rows that upload added, and its history entry. It then reports "Upload undone: :n rows removed."
31. "Also clear this game's inventory snapshot" is ticked by default; unticked, inventory is left as it was.
32. Undo leaves item names, price scans, gold totals and the enabled game.
33. Undo is refused with "Only the newest upload for a game can be undone.", "Some of its buys are already in your trades. Delete those trades first." or "An upload for your account is still being processed. Try again in a minute."
34. A file uploaded again after an undo brings its rows back.

## Invariants

1. Uploading the same file or the same history again adds no rows. Two truly identical records in one file are both kept. The auction house is not part of a record's identity: sending it again with a house adds nothing and leaves the stored row as it was.
2. The same record uploaded to two games is kept separately in each.
3. TSM wins where it has data: per user and game, addon sales, expiries, cancels and buys inside the time span TSM uploads cover are not stored.
4. A TSM upload that widens that span removes addon rows now inside it. A buy the user had ignored stays ignored on TSM's matching record (same item and quantity, within 10 minutes).
5. The span covers all of a user's WoW accounts, and after an undo it matches the TSM rows still stored.
6. Lost deposits are never removed or hidden by TSM data, which has none.
7. A failed or refused upload leaves stored data as it was. A successful one is applied as a whole.
8. A user's upload and undo touch only that user's data. Another user's upload or upload id gives a "not found" response.
9. The demo account and an admin viewing as a user cannot upload or undo.
10. The uploaded file is read and discarded, never stored. Admins see upload results, not file contents.
11. Buyer and seller names are not stored, and neither is the addon's character label.
12. Uploads never write to the shared item catalog. Item names from a file are kept for that user and game only, and change nothing another user sees or can resolve.
13. A TSM file names only items recorded in that upload; an addon file's learned names are all kept.
14. Price scans are private to the user who uploaded them.

## Constraints

| Limit | Value |
|---|---|
| Upload request | 50 MB (app, nginx and PHP agree) |
| Other request bodies | 2 MB |
| File size after decompression | 48 MiB |
| Lines per file | 1,000,000 |
| Log entries per file | 300,000 |
| Price scan rows per addon file | 200,000 (extra rows dropped) |
| Gold rows / item names per addon file | 1,000 / 50,000 (extra dropped) |
| Uploads per user | 20 per hour (`LEDGER_MANUAL_UPLOAD_PER_HOUR`) |
| Uploads per connected PC (desktop app) | 60 per hour |
| Upload POSTs per client address (nginx) | 30 per minute, burst 10 |
| Row time | 2004-01-01 to 2 days ahead |
| Gold and scan sample time | at most 1 hour ahead |
| Item id | 1 to 999,999,999 |
| Quantity per row | 1 to 10,000,000 |
| Unit price / lot cost or deposit | 10,000,000 gold / 100,000,000 gold |
| Daily gold total | 1,000,000,000 gold |
| Price scan retention | 90 days |

Going over a rate limit answers 429 ("Slow down a little").

## Out of scope

- **Multiple WoW accounts per game**, for now. The TSM span covers every account, so one account's addon rows can be dropped because another account's TSM file covers that time. A day's gold total is the sample recorded latest that day, whichever account it came from, and inventory from one account's TSM file replaces the other's.
- The desktop app's own behaviour (when it uploads, what it shows). The former companion uploader and its API were removed; old history rows still show `uploader`.
- Undoing an upload older than the newest one for its game.
- Pooled price scans shared between users.

## Pending (unverified in game)

- Addon records of expired and cancelled mail, and bank and warband bank inventory on Retail (unverified in game, PLAN.md Phase 12).
- Forever buys, sales, mail and banks (unverified in game, PLAN.md Phases 12 and 17).
- Lost deposit records, including the refund on a partial sale (unverified in game, PLAN.md Phase 16).
- Forever price scans and Classic on a real client (unverified in game, PLAN.md Phase 17).
- Full auction house scans on Forever and Classic (unverified in game, PLAN.md Phase 22).
- Gold totals: event timing, the warband bank call, Forever and Classic (unverified in game, PLAN.md Phase 21).

## Where in the code

Upload page, refusals and limits
- [UploadController](../../src/app/Http/Controllers/UploadController.php), [upload view](../../src/resources/views/uploads/index.blade.php), [ledger config](../../src/config/ledger.php), [nginx](../../docker/nginx/default.conf.template)
- Tests: [ManualUploadTest](../../src/tests/Feature/ManualUploadTest.php), [IngestServiceTest](../../src/tests/Feature/IngestServiceTest.php)

Parsing, storing and TSM span
- [IngestService](../../src/app/Services/IngestService.php), [TsmParser](../../src/app/Services/TsmParser.php), [AddonParser](../../src/app/Services/AddonParser.php), [TsmSpan](../../src/app/Support/TsmSpan.php), [Bounds](../../src/app/Support/Bounds.php)
- Tests: [AddonIngestTest](../../src/tests/Feature/AddonIngestTest.php), [GameIngestTest](../../src/tests/Feature/GameIngestTest.php), [GoldTest](../../src/tests/Feature/GoldTest.php), [ScanPricesTest](../../src/tests/Feature/ScanPricesTest.php)

Wrong-game check
- [UploadGameCheck](../../src/app/Services/UploadGameCheck.php)
- Tests: [UploadGameCheckTest](../../src/tests/Feature/UploadGameCheckTest.php)

Undo
- [UploadService](../../src/app/Services/UploadService.php)
- Tests: [UploadUndoTest](../../src/tests/Feature/UploadUndoTest.php)

Item names and privacy
- [ItemName](../../src/app/Support/ItemName.php), [privacy page](../../src/resources/views/pages/privacy.blade.php)
- Tests: [ItemNameIsolationTest](../../src/tests/Feature/ItemNameIsolationTest.php), [TenantIsolationTest](../../src/tests/Feature/TenantIsolationTest.php)

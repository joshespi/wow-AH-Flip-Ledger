# Changelog

## 1.9.0

- New: a minimap button opens your positions, the same as /wfl. Drag it around the edge to move it; /wfl minimap hides or shows it. On Retail the addon menu by the minimap opens them too.

- Fixed: logging out saved every character's gold as 0 and their bags as empty, so the gold chart fell to 0 and items in bags were missing from your stock. Both are now read while you play. Log in once on each character to bring its gold and bags back.

## 1.8.0

- Works with the new WoW Flip Ledger app for Windows: it uploads your file when you close WoW and brings your positions and prices back into the game, so there is nothing to paste. /wfl import still works, and the newer of the two is used.

## 1.7.2

- The under-vendor warning is much harder to miss: a large pulsing red banner over the auction house window while your price is too low, and large mid-screen text with a warning sound after a post below vendor (the chat line stays).

## 1.7.0

- New: auction houses are tracked on Forever and Classic. Alliance, Horde and the neutral goblin auction house have their own prices, so the addon now notes which one a buy, sale, expired or cancelled auction, lost deposit or price belongs to. Retail is unchanged: it has one auction house.
- Prices recorded before this version count as an unknown house. Each house collects its own price history from now on.
- Tooltips show the last price seen at each auction house, and /wfl recorder shows the current house and the records per house (not on Retail).
- Going back to a 1.6.x addon drops price scans that have not been uploaded yet (upload your file first) and forgets open auctions posted with 1.7.0, so their lost deposits are not booked.

## 1.6.3

- No addon changes: this release fixes site bugs (item names, TSM spans across accounts, ledger cache, scan stats, trade import) and adds the behavior spec.

## 1.6.0

- Warns when an auction pays less than a vendor would: a red line on the auction house sell frame while the price, after the 5% cut, is below the vendor price, and a chat and on-screen warning after any such post (TSM posts too).

## 1.5.0

- Fixed: several identical auction mails (auctions of one item expiring or cancelled together, or identical sales) were booked as one, which undercounted expiries and lost deposits.
- Fixed: gold, a buy or a price above about 214,748 gold could be written as a negative number on some clients and dropped by the site.
- Characters not seen for 90 days (deleted or transferred) no longer count toward your stock and gold.
- Added Classic Era (interface 11509) to the TOC.
- Fixed: a sale, expiry or lost deposit collected from the mailbox after your last upload no longer goes missing from "since import" until the next upload, even when the mail is dated before it.
- Positions imported from the site now use the exact cost, so profit after an import matches the site to the copper.
- A lost deposit on an item the site tracks now counts since import even when you hold none of it.
- Site: "Send to addon" text carries the last upload's save time, exact cost and tracked items. Older addon versions (1.2.0 on) still read it but may report more imported positions than they show: 1.3.0 and later count one extra, 1.2.0 also counts each per-item entry.
- Site: realms with accented or non-Latin names are no longer dropped from uploads.

## 1.4.1

- No addon changes: this release fixes site bugs (item page order, scoreboard totals, pasted Forever buys, deleting a reconciled buy) and hardens deploys.

## 1.4.0

- The site dashboard now shows unrealized profit or loss for each priced position, based on its value at the floor minus its cost.
- The site reads auction scan rows in one stream and uses the same newest-sample rule for scan prices and daily gold. No addon changes.

## 1.3.1

- No addon changes: this release updates the site.

## 1.3.0

- The ledger panel's Support button and /wfl support show copyable Discord, Venmo, GitHub Sponsors and Bitcoin details.
- New: full auction house scan on Forever (Classic is not checked yet). Press "Full scan" on the auction house (or type /wfl scan while it is open) to record the lowest price, quantity and number of auctions of every commodity at once, instead of only the items you search. The server allows one full scan every 15 minutes; the button counts down. Upload the file as usual and the site uses the scan for floors and history. The scan also updates the tooltip's last seen price (up to 20,000 items). Retail is unchanged: its prices come from Blizzard.
- The addon now keeps up to 150,000 price rows, for about two weeks: one full scan a day of 10,000 commodities. A larger auction house keeps fewer days.
- A search the game has only partly loaded no longer replaces a complete search or full scan of the same hour.
- /wfl recorder says when you last ran a full scan.
- Prices are saved by hour, so the addon can drop old hours together. Existing price history is converted the first time you log in after updating.
- Browse results and full scans now agree on what counts as a commodity: the game's own answer first, else the item's class (gear and pets are skipped).
- A full scan ignores an auction list that is not the scan's answer, and records nothing when the auction house closes and the game drops the rows before they are read.
- New: item tooltips say how many of your auctions of the item expired since you last sold one (or that it never sold), and when the last one expired; amber at 3 or more, with the all-time count in grey when it differs. Gear included. Cancelled auctions don't count. Versions of an item at other item levels share one count, and a commodity stack the game returned in several attachments counts once per attachment.
- /wfl import also brings the expiries the site knows (from TradeSkillMaster, or older uploads), so the tooltip's expired count includes auctions from before you used the addon. Your own expiries and sales after the import are added on top. Older addon versions accept the new text and ignore the counts. From this version on, /wfl import also accepts text from a newer site that adds fields, and ignores what it does not know.
- New: item tooltips show the lowest and highest price per item you sold it for ("Sold range"), next to the average, once you have sold it at two different prices.
- The ledger panel (/wfl) is easier to read: gold column headers on a darker bar, faint striped rows with a highlight under the mouse, and an amber "above typical" in the Status column. A zero unrealized P/L is now white instead of green, in the panel and the tooltip.

## 1.2.0

- New: the addon remembers each character's gold (and the warband bank's on Retail) and saves your total once a day. Upload the file and the site's dashboard shows your gold and net worth over time. Characters count from the first time you log into them after updating.
- /wfl recorder also says how many days of gold are kept.
- New: tooltips without the game's sell price (auction house listings, gear included) show the vendor sell price per item.
- Tooltips are easier to read: a gold heading, indented lines, brighter labels and grey text, and your own sales and buys under a "Your AH history" subheading.
- Tooltips stay quick with a long record history: the log is read once and new records are added as they come, and the "since import" numbers only add the new records instead of replaying the whole log.
- Web app: the site no longer presents itself as built on TradeSkillMaster. TradeSkillMaster.lua uploads still work.

## 1.1.0

- New: /wfl import. On the site, open Send to addon, press Copy and paste the text into the box. Item tooltips and the /wfl panel then show your positions, average cost, break-even, target sell, floor and P/L from the site, for the game you are in (text made for another game is refused).
- Buys, sales and lost deposits the addon records after your last upload are added on top, marked "since import", so the numbers stay current until you upload again. No /reload needed.
- Messages no longer mention the removed uploader.
- Data.lua is gone: the ledger now arrives only through /wfl import. After updating, import once from the site's Send to addon page.
- The watchlist view, login alerts and /wfl alerts are gone: the import carries positions only. Old data warnings at login stay.
- New: item tooltips show the lowest price you last saw on the auction house (with how long ago), your last sale price, how many you sold and at what average (all time and the last 30 days), and how many you bought at what average. These come from what the addon recorded, so they work without an import, on every game.
- New: a stack's tooltip shows the vendor sell price per item ("Vendor sell: 3c each (x5)") next to the game's price for the whole stack.

## 1.0.4

- Web app changes only. No addon changes.

## 1.0.3

- Web app changes only. No addon changes.

## 1.0.2

- Web app changes only. No addon changes.

## 1.0.1

- Fixes purchases, sales and expiries still going missing on Forever. The realm is now also read from your character and remembered per character. A record made while the realm is still unknown is held (and saved) until it is known, then booked under it, instead of being dropped or guessed. Records already saved without a realm are filled in only when your file names a single realm. The web app now says how many records in an upload had no realm and were skipped.

## 1.0.0

- Shares the web app's release number.

## 0.4.3

- Republished so the CurseForge listing also covers the Forever client (1.60.1). No addon changes.

## 0.4.2

- Fixes a sale going missing when two of your characters collect an identical auction mail (same item, quantity and price) around the same time, as with bank alts. Each character's mail is now counted on its own.

## 0.4.1

- Fixes purchases, sales and expiries going missing from the site. The game sometimes reports an empty realm name, and records saved without a realm were dropped on upload. The addon now keeps the last known realm and, on load, fills in the realm of records already saved without one (when your records name a single realm).

## 0.4.0

- Records the auction house prices you see in World of Warcraft: Forever and Classic (lowest price, quantity, listings; at most one per item per hour), so the site can show your floors, history and "vs typical" there. Your scans are used for your account only. Retail is unchanged: its prices come from Blizzard.
- `/wfl recorder` reports how many price scans are recorded.

## 0.3.0

- Records the deposit you lose when an auction expires or is cancelled (matched to the post it came from, so the site can count it as a loss). Auctions posted before this version have no deposit on record.

## 0.2.2

- Internal clean-up, no behaviour change.

## 0.2.1

- Loads in World of Warcraft: Forever (interface 16001). Some 0.2.0 downloads lacked it, so Forever showed the addon as incompatible and recorded nothing. If yours did, install this version in `_forever_\Interface\AddOns`.
- The saved file now notes which game client wrote it, so the site refuses a Forever or Classic file uploaded as Retail (and the other way round) instead of mixing the ledgers.

## 0.2.0

- New: the addon now records your own auction house activity, so TradeSkillMaster is no longer needed.
  - Commodity purchases (price paid), sales (after the auction house cut), expired and cancelled auctions, and what you hold across your characters (bags, bank, warband bank, auctions, mail).
  - Saved to `WTF/Account/<account>/SavedVariables/WowFlipLedger.lua` when you log out or `/reload`. The WoW Flip Ledger uploader (or the site's upload page) sends that file to your ledger.
  - No character names are stored in the file: characters are a hash.
- New: `/wfl recorder` shows what has been recorded and what the client reports (interface number, auction house API).
- Sales mail names the item but not its id. A sale whose name matches more than one item (such as quality tiers of one reagent) is held back, not guessed.
- Tooltips, the `/wfl` panel and login alerts are unchanged.

## 0.1.0

- Item tooltip lines, the `/wfl` panel and login alerts, fed by the uploader's data file.

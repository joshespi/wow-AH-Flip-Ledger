# WoW Flip Ledger (CurseForge project page)

Paste the text between the rules into the project's description. Everything else in this file is for you.

---

**WoW Flip Ledger records your auction house flips so the site can tell you whether you actually made gold.**

No TradeSkillMaster needed. The addon quietly notes:

- what you pay for commodities,
- what your auctions sell for (after the 5% cut), and what expires or is cancelled,
- what you hold across your characters (bags, bank, warband bank, auctions, mail).

It saves this in a file in your WoW folder when you log out or `/reload`. Addons cannot send data anywhere, so you upload the file yourself on the site. Nothing leaves your computer until you do.

**See your ledger in game:** on the site, open Send to addon and copy the text, then `/wfl import` and paste. Tooltips and the `/wfl` panel show your positions, break-even, target sell, floor and P/L, and add what you buy and sell after that.

**Under-vendor warning:** a large red banner appears over the auction house window when your price, after the 5% cut, pays less than a vendor would, and a post like that gets a mid-screen warning with a sound, plus a line in chat.

**Minimap button:** click it to open your positions, drag it to move it, `/wfl minimap` to hide or show it.

**Commands:** `/wfl` panel, `/wfl import`, `/wfl status`, `/wfl recorder` (what has been recorded), `/wfl minimap` (hide or show the button), `/wfl support` (copy Discord and donation links).

**Privacy:** the file holds item ids, quantities, prices, times, your realm and which of its auction houses you used. It has no character names (characters are an anonymous hash), and the site never stores the raw file.

Site and help: https://wowledger.joshespi.com

## Discord and donations

Join the [Discord server](https://discord.gg/6QXzmaSjW) for help, bug reports, or feature requests.

If you’d like to support the project, you can donate through [Venmo](https://venmo.com/u/Josh-Espinoza-18) or [GitHub Sponsors](https://github.com/sponsors/joshespi).

Bitcoin (BTC) address `bc1q3742790fs0xe93nlcj3e4ta5m0fenykkt5euqq`

Not affiliated with Blizzard Entertainment or TradeSkillMaster. World of Warcraft is a trademark of Blizzard Entertainment.

---

## Game versions

- Retail: the TOC lists `120007, 120100, 120105`.
- World of Warcraft: Forever: interface `16001` (in the TOC, confirmed in game 2026-11-05). Select Forever's game version on the CurseForge file if CurseForge lists one.

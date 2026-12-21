# Behavior spec

What the app promises its users, one file per area. Reviews check a change against these. A promise is anything a user sees or is told (screens, refusals and their messages, the math, the privacy and terms pages) plus the invariants that protect it. Internal mechanics are free to change and live in `CLAUDE.md`; decisions and history live in `PLAN.md`.

| Area | File |
|---|---|
| Uploads, parsers, TSM span, undo | [ingest.md](ingest.md) |
| Replay, P/L, positions, crafts, recipes, deposits, gold, calculator | [ledger.md](ledger.md) |
| Blizzard prices, addon scans, derived metrics, market, alerts | [prices.md](prices.md) |
| Trades, CSV import/export, crafts entry, corrections, reconcile | [trades-reconcile.md](trades-reconcile.md) |
| What the addon records, "Send to addon" string, since-import merge | [addon-feed.md](addon-feed.md) |
| Sign-up, settings, read-only sessions, admin, export, stats, scoreboard | [accounts-privacy.md](accounts-privacy.md) |

Conventions: items tagged "(unverified in game, PLAN.md Phase N)" are built but not yet confirmed on a real client. "For now" under Out of scope marks a known gap, not a permanent decision. When a change alters a promise, update the spec in the same change.

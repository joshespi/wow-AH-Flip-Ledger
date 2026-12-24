# WoW Ledger style guide

The ledger uses Laravel Blade, Tailwind, Livewire, and Chart.js. Dark is the default. Light and System are available from the theme switcher.

## Color and type

[tailwind.config.js](src/tailwind.config.js) is the one palette: the `gray` (cool ink) and `indigo` (gold) scales, and the theme roles for light and dark, which it emits as CSS variables. Never copy a hex value elsewhere; [app.css](src/resources/css/app.css) and the views read the roles as `var(--role)` or through the semantic utilities below, which follow the theme without a `dark:` twin.

| Role (variable) | Utility | Use |
| --- | --- | --- |
| `--background` | `bg-canvas` | Page canvas |
| `--surface` | `bg-surface` | Cards and dialogs |
| `--surface-elevated` | `bg-surface-elevated` | Table headers and interactive hover states |
| `--surface-inset` | `bg-surface-inset` | Navigation, fields, and subdued panels |
| `--surface-sunken` | `bg-surface-sunken` | Code samples, darker than their card |
| `--border` / `--border-control` | `border-line` / `border-line-control` | Panel separators and interactive boundaries |
| `--primary` / `--primary-highlight` | `bg-accent` / `bg-accent-highlight` | Primary actions, with the highlight on hover |
| `--accent-text` / `--accent-surface` | `text-accent-text` / `bg-accent-surface` | Gold text and links; the selected or edited item |
| `--success` / `--danger` / `--warning` | `text-success` / `text-danger` (or `.text-loss`) / `text-warning` | Gains, losses, and cautions; `success-*` and `warning-*` surfaces and borders for banners |
| `--text` / `--text-label` | `text-ink` / `text-ink-label` | Main text; form labels and body copy one step down |
| `--text-secondary` / `--text-muted` | `text-ink-secondary` / `text-ink-muted` | Supporting text; footnotes and "no data" dashes |
| `--focus` | | Keyboard focus |

Retune a role in the config, never by remapping a Tailwind hue (`green-600`, `amber-600`...). Badge tones (`<x-chip tone>`, `<x-session-banner>`) and the coin colors in `<x-money>` are fixed hues on purpose.

Use Inter for interface copy and JetBrains Mono with tabular numerals for financial values. Use `.page-title` for page headings, `.card-title` for sections, and `.note` for supporting explanations. Use the text labels and signs provided by `<x-chip>`, `<x-money pnl>`, and `<x-pct>` to convey status and direction.

## Layout and components

- Use `<x-app-layout>` for authenticated pages and `<x-section>` for titled panels. Standard cards use 16 px padding, increasing to 24 px on wider screens.
- Use `<x-stat-tile>` inside `.metric-grid` for dashboard figures. The `featured` prop emphasizes the main metric. Keep units and any valuation caveats visible. An amount in a narrow tile is `<x-money wrap>`, so it can break across lines.
- Reuse the primary, secondary, and danger button components and the shared `.field` class (`<x-field>` for a labelled text box). Tables are `<x-table :label :caption>`, chart canvases `<x-chart :label>`, chart range buttons `<x-range-buttons>`. Use `.seg` with `aria-pressed` or `aria-current` for current ranges and tabs; `.seg-stack` stacks a label over a figure (chart ranges).
- Put wide `.data-table` tables in a named `.table-scroll` region with `tabindex="0"`. Use `.num` on numeric columns and retain the table caption, scope, and sort state. Add `.data-table-sticky` where the header should stay visible during vertical scrolling. Mark a row's state with `data-row` (`current` for the row being edited, `buy` / `sell` for market rows at a target), never a background utility.
- Auction houses (Forever, Classic): `<x-market-switch :game>` names the market a page's prices come from, `<x-market-options>` fills a home market select, `<x-market-name>` writes a market out, `<x-house-chip>` marks a row (nothing when unknown) and `<x-house-cell>` is the table column ("Unknown" in words). On a price chart the other markets are neutral lines told apart by dash and marker shape (`Game::marketLine()`), not by a new hue.
- Item boxes are `<x-item-picker>` with the `PicksItems` Livewire concern: suggestions and typed names follow the same rules everywhere.
- Use `.empty` for empty results, `<x-input-error>` for field errors, and a delayed Livewire status message for changing results. Use `<x-modal>` with its heading ID as `labelledby`.
- Charts use theme tokens and distinguish series through labels, line patterns, marker shapes, or a zero baseline. Motion follows the user's reduced-motion preference.

## Branding

Use the supplied wide wordmark on the public landing page and the compact emblem for navigation, account screens, favicons, and install icons. Gold identifies the ledger and primary actions. Teal and violet retain their existing game-specific meanings in the interface.

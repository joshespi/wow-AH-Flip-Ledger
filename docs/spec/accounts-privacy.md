# Accounts, security and privacy

What the app promises about accounts, access and personal data. It covers user-visible behavior and what the [privacy](../../src/resources/views/pages/privacy.blade.php) and [terms](../../src/resources/views/pages/terms.blade.php) pages tell users.

## Behaviors

### Sign-up and sign-in

1. Sign-up asks for name, lowercase email and a confirmed password, and saves the browser's timezone (UTC if none; an invalid zone is refused). It does not sign the person in.
2. A new address and a taken one get the same answer on the login page: "Check your email to finish signing up. If you already have an account, the email says how to sign in."
3. A new account gets a verification email. A taken address's owner gets a notice instead, at most once an hour; the demo address gets nothing.
4. A signed-in user who has not verified their email cannot open the ledger screens, uploads, settings or export. They can still open Profile, change their password, delete the account and log out.
5. A failed login says "These credentials do not match our records." After too many tries it says to wait, with the number of seconds.
6. The forgot-password form gives the same answer for known and unknown addresses. A reset link sets a new password and returns the user to the login page.
7. Changing or resetting the password signs out every other session and remember-me cookie of the account. A change made from Profile keeps the current session signed in. Either way every connected PC (desktop app) is disconnected.
8. Changing the email on Profile requires the current password; changing only the name does not. A new email is unverified until verified again, and the user sends the verification email from the resend link.

### Settings

1. Settings holds timezone, region, target margin, market share, stale-data warning time, price alert choices, enabled games and default game. Out-of-range values are refused and nothing is saved.
2. At least one game must stay on ("Keep at least one game on."). An upload for a game also switches it on.
3. Stored times are shown in the user's timezone.
4. Theme is light, system or dark; dark is the default. The choice is kept in the browser's local storage, not on the account.
5. Price alert emails are off by default. The unsubscribe link in an alert turns all alerts off without signing in; opening the link alone changes nothing until confirmed.

### Read-only sessions and admin

1. "Try the demo" signs a guest in to the shared demo account, which has sample data and no usable password. Without a demo account the button is hidden and the route returns 404.
2. The demo and an admin viewing as another user can look but not change anything. A banner says which one it is and offers the way out.
3. A refused form post returns to the page with "The demo is read-only." or "Changes are not allowed in this view."; a JSON request gets 403. A refused in-page action shows "The demo is read-only. Create an account to try this." or "You are viewing this account as an admin, so it is read-only."
4. The only writes allowed are logging out, ending the admin view, and switching the game shown (kept for the session only).
5. The admin area returns 404 to everyone who is not an admin, including an admin while viewing as someone else. Admin is granted or revoked only with `php artisan admin:grant`, never from the web, and never to the demo.
6. Admins see an overview, users (searchable by name or email), upload history and price fetch runs, and can run a price fetch now. Uploaded file contents are not stored, so there are none to see.
7. An admin can view another account read-only. Other admins, the demo, the admin's own account and unverified accounts are refused, and both the start and the stop are logged.
8. An admin viewing as a user cannot download the data export or the trades export (403).

### Export and deletion

1. Settings, "Download my data" returns `wow-flip-ledger-export-<date>.zip` of CSV files plus `README.txt`, holding only that user's rows.
2. The files are `trades.csv`, `corrections.csv`, `crafts.csv`, `recipes.csv`, `sales.csv`, `expired.csv`, `cancelled.csv`, `deposits.csv`, `price_scans.csv`, `gold.csv`, `item_names.csv`, `buy_suggestions.csv`, `watchlist.csv`, `alert_states.csv`, `uploads.csv`, `connected_pcs.csv`, `account.csv`, `scoreboard.csv` and `activity_days.csv`. `account.csv` holds every stored setting (including enabled games, game view, default game, home markets and alert settings); `scoreboard.csv` holds the user's computed scoreboard rows; `alert_states.csv` holds each price alert's last state and when it was last sent.
The trades, sales, expired, cancelled, deposit and buy suggestion files carry the auction house, and `price_scans.csv` carries realm and auction house for every market.
3. `trades.csv` loads back through trade import. The password and the shared price data are never exported.
4. Times in the export are ISO 8601 in the user's timezone (plain UTC days in `gold.csv` and `activity_days.csv`). Text starting with a spreadsheet formula character gets a leading apostrophe.
5. Deleting an account requires the current password, removes the account and its data immediately (its sessions and password reset tokens included), signs the user out and leaves other users' data alone. Backup copies go when those backups expire.
6. The admin audit trail keeps the admin's and the viewed user's email, the admin's IP and the time after an account is deleted (retained, not anonymized); the privacy page says so.

### Public stats and scoreboard

1. `/stats` is public and shows account count, active users today, over 7 and over 30 days, and per-day active users, sales, buys and successful uploads for the last 30 days.
2. Only verified, non-demo accounts are counted. The figures can be up to about 20 minutes old.
3. `/scoreboard` is public. A user is on it only after turning it on in Profile with a nickname ("Pick a nickname to join the scoreboard."); it is off by default.
4. A nickname is 3–24 letters, numbers, spaces, dots, dashes or underscores. Reserved names ("That nickname is reserved.") and names in use in any letter case ("That nickname is taken.") are refused.
5. The board shows nickname, realized P/L, sales, units and flips (sales that realized a profit or loss) for 7 days, 30 days or all time, per game, ranked by P/L, sales or units, top 50. It never shows the name or email.
6. Joining lists the user at once and turning it off removes them at once. Figures refresh hourly; unknown query values fall back to the defaults.

### Site-wide

1. Every response carries a Content Security Policy that allows only the site's own origin (scripts need a per-request nonce), refuses framing, and sets the usual hardening headers. Over HTTPS it also sends HSTS.
2. No page loads anything from a third party: fonts and chart code are served by the site. There are no analytics or advertising scripts.
3. When the operator turns on forced HTTPS, HTTP requests are redirected to the configured site address, never to the request's own host. The `/up` health check is exempt.
4. Error pages (403, 404, 419, 429, 500, 503) are themed and use no database, session or signed-in user. The 429 page says when to try again.
5. The footer always has the version and "Report an issue". "Tip jar", "Discord" and the contact address on the legal pages appear only when configured; `/donate` returns 404 without a payment option.

## Invariants

1. Tenant isolation: a user never sees or changes another user's data. Another user's id on any signed-in route gets 403 or 404, guests are refused, and a new public route must be put on the test's allow-list.
2. One user's upload changes nothing another user sees. Item names and price scans from uploads stay private to their account.
3. Read-only sessions refuse every data write, including new ones: forms, in-page actions and write services alike.
4. A password, or a hash of it, is never shown or exported. Buyer, seller and character names are not stored.
5. `/stats` shows counts and dates only: never money, names, emails, nicknames, realms, items, or any per-person figure.
6. The scoreboard is opt-in and reveals only the nickname and its figures.
7. Other users never see a user's data apart from the scoreboard; admin views are read-only and logged. Data is not sold or shared, apart from what the email provider needs to deliver mail.
8. The WoW account folder name is never stored; upload history holds at most a short label derived from it, and only on old uploads from the removed companion uploader (new uploads set neither label nor client version).
9. Any new thing stored about a user needs a line in the export, the privacy page and the export's `README.txt`.

## Constraints

| Limit | Value |
|---|---|
| Sign-up | 10 per hour per IP |
| Login | 5 failed tries per email and IP (then wait); 20 requests per minute per IP |
| Forgot and reset password | 10 per hour per IP; one link per account per 60 s |
| Reset link lifetime | 60 minutes |
| Verification link and resend | 6 per minute |
| Demo sign-in, alert unsubscribe | 20 per hour |
| Data export | 5 per hour |
| Scoreboard setting | 10 per hour |
| Admin "Fetch now" | 6 per hour |
| Manual upload, trade import | 20 per hour per user each (configurable) |
| Connecting a PC (desktop app) | 20 codes per hour per IP, each valid 10 minutes; 20 page requests per minute per user; 10 PCs per account |

- New passwords (sign-up, change, reset): at least 10 characters with upper and lower case letters and a number. They are not checked against a third-party breach list.
- Settings ranges: target margin 0–500 %, market share 0.1–100 %, stale warning 5–1440 minutes. The only region is US.
- Activity is one UTC date per user per active day, kept 90 days; demo and admin-view sessions are not recorded.
- Price scans are kept 90 days.

## Out of scope

- Regions other than US.
- Granting admin from the web, and any admin write to another user's account.
- More than one WoW account per game is a known gap, out of scope for now.

## Where in the code

- Routes: [web.php](../../src/routes/web.php), [auth.php](../../src/routes/auth.php); throttles and password rule: [AppServiceProvider.php](../../src/app/Providers/AppServiceProvider.php)
- Auth: [Controllers/Auth](../../src/app/Http/Controllers/Auth), [LoginRequest.php](../../src/app/Http/Requests/Auth/LoginRequest.php); profile and settings: [ProfileController.php](../../src/app/Http/Controllers/ProfileController.php), [SettingsController.php](../../src/app/Http/Controllers/SettingsController.php)
- Read-only and headers: [Middleware](../../src/app/Http/Middleware), [User.php](../../src/app/Models/User.php) (`assertWritable`); admin: [ImpersonationController.php](../../src/app/Http/Controllers/ImpersonationController.php), [AdminService.php](../../src/app/Services/AdminService.php)
- Export, stats, scoreboard: [DataExportService.php](../../src/app/Services/DataExportService.php), [SiteStatsService.php](../../src/app/Services/SiteStatsService.php), [ScoreboardService.php](../../src/app/Services/ScoreboardService.php), [ScoreboardRequest.php](../../src/app/Http/Requests/ScoreboardRequest.php); values: [ledger.php](../../src/config/ledger.php)
- Tests in [tests/Feature](../../src/tests/Feature): `Auth/*`, `ProfileTest`, `SettingsTest`, `LedgerSettingsTest`, `RegistrationTimezoneTest`, `TenantIsolationTest`, `ItemNameIsolationTest`, `DemoTest`, `ReadOnlyServicesTest`, `../Unit/LivewireWriteGuardTest`, `AdminTest`, `DataExportTest`, `AccountDeletionTest`, `StatsPageTest`, `RecordActivityTest`, `ScoreboardTest`, `SecurityHeadersTest`, `ErrorPagesTest`, `PublicPagesTest`

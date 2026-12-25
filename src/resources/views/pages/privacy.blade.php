<x-public-layout :title="__('Privacy')">
    <article class="legal">
        <h1 class="page-title">{{ __('Privacy') }}</h1>
        <p class="text-sm text-ink-secondary">Last updated 25 December 2026</p>

        <p>This explains what {{ config('app.name') }} stores about you, why, and how to get it out or have it deleted.</p>

        <h2>What we store</h2>
        <ul class="list-disc ps-5 space-y-2">
            <li><strong>Account:</strong> your name, email address and a hash of your password (never the password), plus your settings: timezone, region, target margin, market share, the stale-data warning time and any home auction house you choose.</li>
            <li><strong>From the addon's record or your TradeSkillMaster data:</strong> your auction sales, expired and cancelled auctions (with the deposit lost on each, when the addon recorded it), your auction buys (kept only as suggestions) and your inventory counts: item, quantity, price, time, realm and, on Forever and Classic, the auction house (Alliance, Horde or Neutral). <strong>Buyer and seller names are not stored.</strong> The addon's file also holds a hashed label per character and the item names it has learned. The label is not stored. See below for how we use item names. The site reads the uploaded file in memory and then discards it; the file is not kept.</li>
            <li><strong>Price scans (Forever, Classic):</strong> the auction house prices the addon saw when you opened the auction house: item, lowest price, quantity, number of listings and the hour, with your region, game, realm and auction house. They price your own positions only and are never shown to anyone else. Kept {{ config('ledger.prices.scan_days') }} days.</li>
            <li><strong>Gold:</strong> the total gold of your characters plus the warband bank, as the addon last saw each one, once per day and per game. No character names; it is shown only to you.</li>
            <li><strong>Item names:</strong> for every game (Retail, Forever and Classic) we keep the names your addon learned, including names for items from earlier uploads, and TradeSkillMaster names for items recorded in the current upload. These names are kept for your account only and never change the shared catalog.</li>
            <li><strong>What you enter:</strong> your buys (with the auction house, if you pick one), crafts, recipes you bought (name, item, cost and date), notes, watchlist items, targets and groups.</li>
            <li><strong>Price alerts:</strong> for each item and alert rule, whether it was on at the last check and when an alert email was last sent.</li>
            <li><strong>Upload history:</strong> when each upload arrived, its size, what kind of file it was (addon or TradeSkillMaster), whether it worked, and any error message. Uploads made with the old companion uploader (since removed) also carry its client version and a short label derived from your WoW account folder (not the folder name itself); uploads made on this site set neither.</li>
            @if (config('ledger.desktop.enabled'))
                <li><strong>Connected PCs:</strong> if you connect the Windows app, the PC's name, when it was connected and when it last contacted the site, plus a hash of its access key (never the key). Its uploads also carry the app's version. The app downloads your positions, prices and profit to a file in your WoW folder, so the addon can show them in the game. Disconnecting it in Settings, or changing your password, deletes this record.</li>
            @endif
            <li><strong>Activity:</strong> the days you used the site or uploaded data (the date only, not the time or what you did). Kept {{ config('ledger.stats.activity_days') }} days, then deleted. Used only to count active users.</li>
            <li><strong>Technical data:</strong> your IP address is used to limit abuse, and the web server keeps ordinary request logs for security and troubleshooting.</li>
        </ul>
        <p>Retail item prices and names come from Blizzard's public data and are shared by everyone. Item names from your uploads are kept for your account only and never change the shared catalog. None of your personal data is sent to Blizzard. Forever and Classic use your own price scans for your account only.</p>

        <h2>Cookies and tracking</h2>
        <p>The site sets a session cookie and a security (CSRF) cookie so you can stay signed in, and a remember-me cookie when you tick "Remember me" at sign-in (it stops working when you sign out or change your password). Your light, dark or system theme choice is kept in your browser's local storage. There are no analytics, advertising or tracking scripts, and no pages load anything from third parties.</p>

        <h2 id="stats">Public stats</h2>
        <p>The <a class="underline" href="{{ route('stats') }}">stats page</a> shows site-wide totals only: how many accounts there are, how many were active each day, and how many sales, buys and uploads were recorded each day. These are counts added up across everyone. They never include names, emails, nicknames, realms, items, prices or gold amounts, and no figure is shown per person. The demo account is not counted. There is nothing to opt out of because nothing on it identifies you.</p>

        <h2 id="scoreboard">Scoreboard</h2>
        <p>Off unless you turn it on in <a class="underline" href="{{ route('profile.edit') }}">Profile</a>. When it's on, your nickname (never your name or email) and your realized P/L, sales, units and flips for the last 7 days, 30 days and all time are public, on the <a class="underline" href="{{ route('scoreboard') }}">scoreboard</a>. Turning it off removes you right away. P/L uses the buy prices you entered.</p>

        <h2>Who else sees it</h2>
        <p>Other users never see your data, apart from the scoreboard if you join it. To help with a problem, a site admin can view an account read-only; every such view is logged. We do not sell or share your data. Email (address verification, password resets, and price alerts if you turn them on in Settings) is sent through an email delivery provider, which receives your address and the message. Hosting and backups are run by the site operator.</p>

        <h2>Your choices</h2>
        <ul class="list-disc ps-5 space-y-2">
            <li><strong>Export:</strong> Settings, then Download my data, gives you everything above as CSV files.</li>
            <li><strong>Delete:</strong> deleting your account on the Profile page removes your account, trades, recipes, sales, watchlist and upload history immediately. Copies in backups disappear when those backups expire. The admin audit log is kept: if an admin viewed your account, the log still holds the admin's email address and yours, the admin's IP address and the time.</li>
        </ul>

        <h2>The demo</h2>
        <p>The demo account is shared and read-only, and contains only sample data. Nothing you do there is saved.</p>

        <h2>Changes and contact</h2>
        <p>If this notice changes in a meaningful way, the date above changes with it.
            @if ($contact = config('ledger.contact_email'))
                Contact: <a class="underline" href="mailto:{{ $contact }}">{{ $contact }}</a>.
            @endif
        </p>
    </article>
</x-public-layout>

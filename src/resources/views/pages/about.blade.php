<x-public-layout :title="__('About')">
    <article class="legal">
        <h1 class="page-title">{{ __('About') }}</h1>

        <p>{{ config('app.name') }} is a ledger for World of Warcraft auction house traders. It answers one question: did my flips actually make gold?</p>

        <h2>How it works</h2>
        <ul class="list-disc ps-5 space-y-2">
            <li><strong>Your sales</strong> come from your own auction activity, recorded by this site's in-game addon. Upload the saved file by hand. The ledger reads sales, expirations and cancellations, then discards the file. A TradeSkillMaster.lua file can be uploaded too, including history from before you installed the addon.</li>
            <li><strong>Your buys</strong> are entered by you (typed, pasted from chat, or imported from a CSV), or accepted in Reconcile from the buys your uploads recorded. Recorded buys are only suggestions because TradeSkillMaster's buy log double-counts commodity lots.</li>
            <li><strong>Costs</strong> use a weighted average. Profit is counted after the 5% auction house cut.</li>
            <li><strong>Market prices</strong> are fetched from Blizzard's auction house data every hour. Recent, typical, 60-day and sold-per-day figures are our own estimates built from those snapshots, and are shown only once an item has enough history. Forever and Classic have no Blizzard feed, so their prices come from what your own addon sees when you open the auction house (yours only, never pooled with other players'); history there is as complete as your scans.</li>
        </ul>

        <h2>Coverage</h2>
        <p>The ledger reports on in-game gold for commodity items in the US region. You manage auctions in the game and upload the saved data here.</p>

        <p class="pt-2">
            {{ __('Not affiliated with Blizzard Entertainment or TradeSkillMaster. World of Warcraft is a trademark of Blizzard Entertainment.') }}
            See the <a class="underline" href="{{ route('privacy') }}">privacy notice</a> and <a class="underline" href="{{ route('terms') }}">terms</a>.
        </p>

        @if ($contact = config('ledger.contact_email'))
            <p>Questions: <a class="underline" href="mailto:{{ $contact }}">{{ $contact }}</a></p>
        @endif
    </article>
</x-public-layout>

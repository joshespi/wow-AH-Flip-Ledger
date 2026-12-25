<x-app-layout :title="__('Set up')" games="any">
    <div class="max-w-3xl mx-auto space-y-6">
        <x-section :title="__('1. Install the addon')" width="max-w-none"
                   :description="__('The addon records your auction buys, sales and expiries as you play (no TradeSkillMaster needed). It saves them to a file when you log out or /reload.')">
            <x-primary-button :href="$addonUrl" class="mt-4" target="_blank" rel="noopener">{{ __('Get the addon on CurseForge') }}</x-primary-button>

            <p class="mt-3 text-sm text-ink-secondary">{{ __('Inside your World of Warcraft installation, choose the folder for your game (:folders). Install it with the CurseForge app, or unzip it so the WowFlipLedger folder sits under Interface\AddOns.', ['folders' => implode(', ', \App\Support\Game::FOLDERS)]) }}</p>
        </x-section>

        @if ($appUrl)
            <x-section :title="__('2. Get the Windows app')" width="max-w-none"
                       :description="__('It uploads by itself when you close WoW, and brings your positions and prices back into the game.')">
                <x-primary-button :href="$appUrl" class="mt-4" target="_blank" rel="noopener">{{ __('Get the Windows app') }}</x-primary-button>
                <ol class="mt-4 list-decimal space-y-1 ps-5 text-sm text-ink-secondary">
                    <li>{{ __('Download the file whose name starts with WoWFlipLedger-Setup and run it. It does not need an administrator.') }}</li>
                    <li>{{ __('Click Connect in the app, then Connect on the page that opens here.') }}</li>
                    <li>{{ __('Play. When you close WoW, the app uploads what is new.') }}</li>
                </ol>
                <p class="note mt-3">{{ __('The app is not signed yet, so Windows may warn you that it does not know it. Only run a copy you downloaded through this page. If you would rather not, upload by hand as below.') }}</p>
            </x-section>
        @endif

        <x-section :title="$appUrl ? __('Or upload by hand') : __('2. Upload your file')" width="max-w-none"
                   :description="__('After you log out or /reload, upload the addon\'s file (and TradeSkillMaster\'s, if you use it) from your WoW folder. Pick the game it came from.')">
            <p class="mt-4 text-sm text-ink-secondary">{{ __('In the same game folder, look under WTF\Account\<your account>\SavedVariables for WowFlipLedger.lua or TradeSkillMaster.lua.') }}</p>
            <x-primary-button :href="route('uploads.index')" class="mt-4">{{ __('Go to uploads') }}</x-primary-button>
        </x-section>

        <x-section :title="__('3. Check it arrived')" width="max-w-none">
            <div class="mt-4">
                <livewire:setup-progress />
            </div>
        </x-section>

        <x-section :title="__('4. See it in game (optional)')" width="max-w-none"
                   :description="$appUrl ? __('The Windows app does this for you. Without it, copy your ledger from the site and paste it into /wfl import to see your positions, prices and P/L on item tooltips.') : __('Copy your ledger from the site and paste it into /wfl import to see your positions, prices and P/L on item tooltips.')">
            <x-secondary-button :href="route('addon.import')" class="mt-4">{{ __('Send to addon') }}</x-secondary-button>
        </x-section>
    </div>
</x-app-layout>

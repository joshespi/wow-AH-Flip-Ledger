<div class="space-y-6">
    @if ($message)
        <x-success>{{ $message }}</x-success>
    @endif

    <x-section :title="$editing ? __('Edit buy') : __('Add a buy')" width="max-w-none"
               :description="__('Type the lot total, not the per-unit price: 2730.82 or 2,730g 82s.')">
        <form wire:submit="save" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-7">
            <x-item-picker id="item" model="item" :label="__('Item')" :picker="$this->itemPicker($item)" pick="pick"
                           :hint="__('Search by name or enter its item ID.')" class="lg:col-span-2" />
            <x-field id="qty" :label="__('Quantity')" inputmode="numeric" wire:model.live.debounce.250ms="qty" />
            <x-field id="cost" :label="__('Total cost')" wire:model.live.debounce.250ms="cost" placeholder="2,730g 82s">
                <p class="mt-1 note">
                    @if ($this->unitCopper !== null)
                        {{ __('Per unit:') }} <x-money :copper="$this->unitCopper" />
                    @else
                        &nbsp;
                    @endif
                </p>
            </x-field>
            <x-field class="lg:col-span-2" id="time" :label="__('When (:tz)', ['tz' => $user->timezone])" type="datetime-local" wire:model="time" />
            <x-field id="note" :label="__('Note')" maxlength="{{ \App\Support\Bounds::MAX_NOTE }}" wire:model="note" />

            <div class="sm:col-span-2 lg:col-span-7 flex items-center gap-3">
                <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save changes') : __('Add buy') }}</x-primary-button>
                @if ($editing)
                    <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
                @endif
                <x-input-error :messages="$errors->get('form')" />
            </div>
        </form>
    </x-section>

    <x-section :title="__('Paste from chat')" width="max-w-none"
               :description="__('Paste the auction-house lines, for example: You won an auction for [Practically Pork]x5351 for 2,730g 82s. Other lines are ignored. They are stamped with the current time; edit a row afterwards if needed.')">
        <form wire:submit="addPasted" class="mt-4 space-y-3">
            <textarea wire:model="pasted" rows="4" spellcheck="false" aria-label="{{ __('Pasted chat lines') }}"
                      class="block w-full field font-mono text-xs"></textarea>
            <x-input-error :messages="$errors->get('pasted')" />
            <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="addPasted">{{ __('Add pasted buys') }}</x-secondary-button>
        </form>
    </x-section>

    <x-section id="record-craft" :title="__('Record a craft')" width="max-w-none"
               :description="__('Use the date and time you crafted the batch so its cost is available when the ledger matches your sales. Add or reconcile any auction-house ingredient buys first.')">
        <form wire:submit="saveCraft" class="mt-4 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-item-picker id="product" model="product" :label="__('Makes')"
                                    :picker="$this->craftItemPicker($product)" class="lg:col-span-2" />
                <x-field id="made" :label="__('Quantity made')" inputmode="numeric" wire:model.blur="made" />
                <x-field id="craftTime" :label="__('Crafted (:tz)', ['tz' => $user->timezone])" type="datetime-local" step="1" wire:model.change="craftTime" />
            </div>

            <fieldset class="space-y-3">
                <legend class="dl-label">{{ __('Ingredients') }}</legend>
                <p class="note">{{ __('Enter the total quantity used for the batch. Ingredients from stock use their average ledger cost at the craft time.') }}</p>
                @php($estimate = $this->craftEstimate)
                @foreach ($ingredients as $n => $ing)
                    @php($picker = $this->craftItemPicker($ing['item'], (bool) $ing['vendor']))
                    @php($cost = $estimate['rows'][$n])
                    <div class="grid gap-3 rounded-md border border-[var(--border)] p-3 sm:grid-cols-6 lg:grid-cols-12" wire:key="ing{{ $n }}">
                        <x-item-picker id="ingredient-{{ $n }}" model="ingredients.{{ $n }}.item"
                                            :label="__('Ingredient')" :picker="$picker" :row="$n"
                                            :vendor="(bool) $ing['vendor']" class="sm:col-span-6 lg:col-span-3" />
                        <x-field class="sm:col-span-2" id="ingredient-qty-{{ $n }}" :label="__('Quantity used')" inputmode="numeric" wire:model.blur="ingredients.{{ $n }}.qty" />
                        <div class="sm:col-span-2">
                            <x-input-label for="ingredient-source-{{ $n }}" :value="__('Source')" />
                            <select id="ingredient-source-{{ $n }}" wire:model.live.boolean="ingredients.{{ $n }}.vendor"
                                    class="mt-1 block w-full field text-sm">
                                <option value="0">{{ __('From stock') }}</option>
                                <option value="1">{{ __('From vendor') }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2" wire:key="ingredient-price-{{ $n }}-{{ $ing['vendor'] ? 'v' : 's' }}">
                            @if ($ing['vendor'])
                                <x-field id="ingredient-price-{{ $n }}" :label="__('Vendor price each')" wire:model.blur="ingredients.{{ $n }}.price" placeholder="2g 50s">
                                    @if (isset($picker['selected']['price']))
                                        <button type="button" wire:click="pickCraftItem({{ $picker['id'] }}, {{ $n }})" class="mt-1 link text-start text-sm">
                                            {{ $picker['selected']['listed'] ? __('Use vendor price') : __('Use last price') }} <x-money :copper="$picker['selected']['price']" />
                                        </button>
                                    @endif
                                </x-field>
                            @else
                                <x-input-label :value="__('Cost each')" />
                                <p class="mt-1 py-2 text-sm"><x-money :copper="$cost['each']" /></p>
                            @endif
                        </div>
                        <div class="sm:col-span-2">
                            <x-input-label :value="__('Total')" />
                            <p class="mt-1 py-2 text-sm"><x-money :copper="$cost['total']" /></p>
                        </div>
                        <button type="button" wire:click="removeCraftRow({{ $n }})"
                                class="link-danger self-start text-start text-sm sm:col-span-2 lg:col-span-1 lg:mt-8">{{ __('Remove') }}</button>
                    </div>
                @endforeach
                <p class="text-sm text-ink-secondary" aria-live="polite">
                    {{ __('Estimated cost') }}: <x-money :copper="$estimate['total']" />
                    @if ($estimate['per'] !== null)
                        · {{ __('each made') }}: <x-money :copper="$estimate['per']" />
                    @endif
                    @if ($estimate['missing'] > 0 && $estimate['total'] !== null)
                        <span class="note">({{ trans_choice('{1} one ingredient has no cost yet|[2,*] :count ingredients have no cost yet', $estimate['missing']) }})</span>
                    @endif
                </p>
                @if ($estimate['problem'] !== null && ! $errors->has('craft'))
                    <p class="text-loss text-sm" role="status">{{ $estimate['problem'] }}</p>
                @endif
                <button type="button" wire:click="addCraftRow" class="link text-sm">{{ __('Add ingredient') }}</button>
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-field id="craftNote" :label="__('Note')" wire:model="craftNote" maxlength="{{ \App\Support\Bounds::MAX_NOTE }}" />
                @if ($recipes->isNotEmpty())
                    <div>
                        <x-input-label for="craftRecipe" :value="__('Recipe')" />
                        <select id="craftRecipe" wire:model="craftRecipe" class="mt-1 block w-full field text-sm">
                            <option value="">{{ __('Automatic (the recipe for this item)') }}</option>
                            <option value="none">{{ __('None') }}</option>
                            @foreach ($recipes as $r)
                                <option value="{{ $r->id }}">{{ $r->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
            <x-input-error :messages="$errors->get('craft')" />
            <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="saveCraft">{{ __('Record craft') }}</x-secondary-button>
        </form>
    </x-section>

    <div class="card p-4 sm:p-6">
        <x-loading-status target="search,delete,deleteCraft,gotoPage,nextPage,previousPage">{{ __('Updating trades…') }}</x-loading-status>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Filter by item') }}" aria-label="{{ __('Filter by item') }}"
                   class="w-full sm:w-64 field text-sm">
            <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                <a href="{{ route('reconcile.index') }}" class="link">{{ __('Reconcile recorded buys') }}</a>
                <a href="{{ route('trades.import.create') }}" class="link">{{ __('Import CSV') }}</a>
                <a href="{{ route('trades.export') }}" class="link">{{ __('Export CSV') }}</a>
            </div>
        </div>

        @if ($rows->isEmpty())
            <p class="empty">{{ $search !== '' ? __('No buys match that filter.') : __('No buys yet. Add one above, paste from chat, or import a CSV.') }}</p>
        @else
            <x-table class="mt-4" :label="__('Trades')" :caption="__('Your buys, newest first.')">
                <thead>
                    <tr>
                        <th scope="col">{{ __('When') }}</th>
                        <th scope="col">{{ __('Item') }}</th>
                        <th scope="col" class="num">{{ __('Qty') }}</th>
                        <th scope="col" class="num">{{ __('Total') }}</th>
                        <th scope="col" class="num">{{ __('Per unit') }}</th>
                        <th scope="col">{{ __('Note') }}</th>
                        <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $t)
                        <tr wire:key="t{{ $t->id }}" @if ($editing === $t->id) data-row="current" @endif>
                            <td><x-time :at="$t->traded_at" /></td>
                            <td><x-item-link :id="$t->item_id" :name="$t->name" /></td>
                            @php($buy = $t->side === \App\Models\Trade::SIDE_BUY)
                            @php($craft = $t->craft_id !== null)
                            @if ($buy)
                                <td class="num">{{ number_format($t->qty) }}</td>
                                <td class="num"><x-money :copper="$t->cost_copper" /></td>
                                <td class="num"><x-money :copper="$t->qty > 0 ? $t->cost_copper / $t->qty : null" /></td>
                            @else
                                {{-- A correction removes stock at average cost; only a vendor sale has a price: the gold received. --}}
                                @php($proceeds = \App\Models\Trade::proceeds($t->side, (int) $t->cost_copper))
                                <td class="num">{{ $t->side === \App\Models\Trade::SIDE_CRAFTIN ? '+' : '−' }}{{ number_format($t->qty) }}</td>
                                @if ($proceeds !== null)
                                    <td class="num"><x-money :copper="$proceeds" /></td>
                                @endif
                                <td @if ($proceeds === null) colspan="2" @endif class="text-end note">{{ \App\Models\Trade::correctionLabel($t->side) }}</td>
                            @endif
                            <td class="text-ink-secondary">{{ $t->note }}</td>
                            <td class="whitespace-nowrap text-end">
                                @if ($t->side === \App\Models\Trade::SIDE_CRAFTIN)
                                    <button type="button" wire:click="startRepeatCraft({{ $t->craft_id }})" class="me-3 link text-sm">{{ __('Repeat craft') }}</button>
                                @endif
                                @if ($buy && ! $craft)
                                    <button type="button" wire:click="edit({{ $t->id }})" class="link text-sm">{{ __('Edit') }}</button>
                                @endif
                                @if ($craft && $editingCraft === (int) $t->craft_id)
                                    <input type="datetime-local" step="1" wire:model="craftEditTime" aria-label="{{ __('Craft time') }}" class="field text-sm">
                                    <button type="button" wire:click="saveCraftTime" class="link text-sm">{{ __('Save') }}</button>
                                    <button type="button" wire:click="cancelCraftTime" class="link text-sm">{{ __('Cancel') }}</button>
                                @elseif ($craft)
                                    <button type="button" wire:click="editCraftTime({{ $t->craft_id }})" class="link text-sm">{{ __('Edit time') }}</button>
                                @endif
                                <button type="button" wire:click="{{ $craft ? 'deleteCraft('.$t->craft_id.')' : 'delete('.$t->id.')' }}" wire:confirm="{{ $craft ? __('Delete this whole craft? Its ingredient use and any vendor buys it added are deleted too.') : (! $buy ? __('Undo this correction?') : ((int) $t->vendored > 0 ? __('Delete this buy? A vendor sale booked with it is deleted too.') : __('Delete this buy?'))) }}"
                                        class="ms-3 link-danger text-sm">{{ __('Delete') }}</button>
                            </td>
                        </tr>
                        @if ($t->side === \App\Models\Trade::SIDE_CRAFTIN && $repeatingCraft === (int) $t->craft_id)
                            <tr wire:key="repeat-{{ $t->craft_id }}">
                                <td colspan="7">
                                    <form wire:submit="saveRepeatCraft" class="flex flex-wrap items-end gap-3">
                                        <label>{{ __('Additional units') }}
                                            <input type="number" min="1" max="{{ \App\Support\Bounds::MAX_QTY }}" required wire:model="repeatQty" class="mt-1 block w-28 field text-sm">
                                        </label>
                                        <label>{{ __('Crafted (:tz)', ['tz' => $user->timezone]) }}
                                            <input type="datetime-local" step="1" required wire:model="repeatTime" class="mt-1 block field text-sm">
                                        </label>
                                        <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="saveRepeatCraft">{{ __('Record craft') }}</x-secondary-button>
                                        <button type="button" wire:click="cancelRepeatCraft" class="link text-sm">{{ __('Cancel') }}</button>
                                    </form>
                                    <x-input-error :messages="$errors->get('repeat')" />
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </x-table>

            <div class="mt-4">{{ $rows->links() }}</div>
        @endif
    </div>
</div>

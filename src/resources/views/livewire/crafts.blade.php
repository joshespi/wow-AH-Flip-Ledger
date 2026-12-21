<div class="space-y-6">
    @if ($message)
        <x-success>{{ $message }}</x-success>
    @endif

    <x-section id="record-craft" :title="__('Record a craft')" width="max-w-none"
               :description="__('Use the date and time you crafted the batch so its cost is available when the ledger matches your sales. Add or reconcile any auction-house ingredient buys first.')">
        <form wire:submit="saveCraft" class="mt-4 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-item-picker id="product" model="product" :label="__('Makes')"
                                    :picker="$this->craftItemPicker($product)" class="lg:col-span-2" />
                <x-field id="made" :label="__('Quantity made')" inputmode="numeric" wire:model.live.blur="made" />
                <x-field id="craftTime" :label="__('Crafted (:tz)', ['tz' => $user->timezone])" type="datetime-local" step="1" wire:model.live.change="craftTime" />
            </div>

            <fieldset class="space-y-3">
                <legend class="dl-label">{{ __('Ingredients') }}</legend>
                <p class="note">{{ __('Enter the total quantity used for the batch. Ingredients from stock use their average ledger cost at the craft time.') }}</p>
                @php($estimate = $this->craftEstimate)
                @foreach ($ingredients as $n => $ing)
                    @php($picker = $this->craftItemPicker($ing['item'], (bool) $ing['vendor']))
                    @php($cost = $estimate['rows'][$n])
                    <div class="grid gap-3 rounded-md border border-line p-3 sm:grid-cols-6 lg:grid-cols-12" wire:key="ing{{ $n }}">
                        <x-item-picker id="ingredient-{{ $n }}" model="ingredients.{{ $n }}.item"
                                            :label="__('Ingredient')" :picker="$picker" :row="$n"
                                            :vendor="(bool) $ing['vendor']" class="sm:col-span-6 lg:col-span-3" />
                        <x-field class="sm:col-span-2" id="ingredient-qty-{{ $n }}" :label="__('Quantity used')" inputmode="numeric" wire:model.live.blur="ingredients.{{ $n }}.qty" />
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
                                <x-field id="ingredient-price-{{ $n }}" :label="__('Vendor price each')" wire:model.live.blur="ingredients.{{ $n }}.price" placeholder="2g 50s">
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
</div>

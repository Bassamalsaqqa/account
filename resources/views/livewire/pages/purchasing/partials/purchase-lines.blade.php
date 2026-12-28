@foreach($lines as $index => $line)
    @php
        $lineProd = !empty($line['product_id']) ? $selectedProducts->get($line['product_id']) : null;
        $lineProdLabel = $lineProd ? $lineProd->displayName() . ($lineProd->sku ? ' (' . $lineProd->sku . ')' : '') : ($line['item_description'] ?? '');
        $selectedUnit = collect($unitOptions[$index] ?? [])->firstWhere('id', $line['product_unit_id'] ?? null);
        $lineAllowsFraction = $selectedUnit?->unit?->allows_fraction ?? false;

        $hasLegacyDiscount = false;
        if (($line['discount_type'] ?? 'none') !== 'none' && ! empty($line['discount_value'])) {
            try {
                $hasLegacyDiscount = \Brick\Math\BigDecimal::of($line['discount_value'])->isPositive();
            } catch (\Throwable) {
                $hasLegacyDiscount = false;
            }
        }

        $hasRowOptionErrors = $errors->hasAny(["lines.{$index}.item_description", "lines.{$index}.tax_rate_id"]);
        $productError = $errors->has("lines.{$index}.product_id") || ! $lineProd;
        $isRowOptionsOpen = ($expandedRowOptions[$index] ?? false) || $hasRowOptionErrors;
    @endphp
    <article wire:key="purchase-line-{{ $line['row_key'] }}"
             @if ($hideStarter) hidden @else data-document-row="{{ $line['row_key'] }}" @endif
             class="border-t border-border pt-2 space-y-2">
        {{-- Keep the keyed row and its option state through the first selection. --}}
        @unless ($hideStarter)
            <div class="document-entry-row grid-cols-2! @xs:grid-cols-[minmax(0,1fr)_9.75rem]! @xl:grid-cols-[minmax(0,1fr)_9.75rem_minmax(0,1fr)_minmax(0,1fr)]! @2xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)_9.75rem_minmax(0,1fr)_minmax(0,1fr)]! border-b-0! py-0!">
                <div class="min-w-0 col-span-full @2xl:col-auto">
                    <details wire:key="purchase-product-{{ $line['row_key'] }}" data-entry-disclosure
                             data-auto-open="{{ $productError ? '1' : '0' }}" @if ($productError) open @endif>
                        <summary class="min-h-11 lg:min-h-9.5 cursor-pointer wrap-anywhere rounded-control text-base font-semibold hover:text-primary focus-visible:ring-2 focus-visible:ring-primary">
                            <bdi>{{ $lineProd?->displayName() ?? __('purchasing.product') }}</bdi>
                            @if ($lineProd?->sku)
                                <bdi dir="ltr" class="text-sm font-normal text-text-secondary">{{ $lineProd->sku }}</bdi>
                            @endif
                        </summary>
                        <x-searchable-combobox
                            id="line-product-{{ $index }}"
                            type="product"
                            context="purchasing"
                            :row-key="$line['row_key']"
                            :selected-id="$line['product_id'] ?? null"
                            :selected-label="$lineProdLabel"
                            on-select="selectProduct"
                            :extra-args="[$line['row_key']]"
                            :placeholder="__('purchasing.select_product')"
                            :aria-label="__('purchasing.product') . ' ' . ($index + 1)"
                            :has-error="$errors->has('lines.'.$index.'.product_id')"
                        />
                        @error('lines.'.$index.'.product_id') <span id="line-product-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                    </details>
                    @if ($hasLegacyDiscount)
                        <span class="text-sm font-semibold text-warning">
                            {{ __('purchasing.legacy_discount_badge', ['value' => $line['discount_value'] . ($line['discount_type'] === 'percent' ? '%' : ' ' . $currency_code)]) }}
                        </span>
                    @endif
                </div>

                <div class="min-w-0 col-span-2 @xs:col-span-1">
                    <label for="line-unit-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.unit') }}</label>
                    <select wire:key="pf-unit-{{ $line['row_key'] }}" id="line-unit-{{ $index }}" @error('lines.'.$index.'.product_unit_id') aria-invalid="true" aria-describedby="line-unit-{{ $index }}-error" @enderror wire:change="changeUnit('{{ $line['row_key'] }}', $event.target.value)" class="w-full min-h-11 lg:min-h-9.5 px-2 border border-border-control bg-canvas rounded-control text-base lg:text-sm" @disabled(empty($line['product_id'])) :disabled="documentBusy || saving">
                        <option value="" disabled @selected(! $selectedUnit)>{{ __('purchasing.select_unit') }}</option>
                        @foreach($unitOptions[$index] ?? [] as $unit)
                            <option value="{{ $unit->id }}" @selected(($line['product_unit_id'] ?? null) == $unit->id)>{{ $unit->unit->name() }}</option>
                        @endforeach
                    </select>
                    @error('lines.'.$index.'.product_unit_id') <span id="line-unit-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>

                <div class="min-w-0 col-span-2 @xs:col-span-1">
                    <label for="line-quantity-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.quantity') }} <span class="text-danger">*</span></label>
                    <x-touch-quantity-stepper
                        :index="$index"
                        :row-key="$line['row_key']"
                        :preview-input="true"
                        :allows-fraction="$lineAllowsFraction"
                        :step="\App\Support\QuantityStep::forUnit($selectedUnit?->unit)"
                        id="line-quantity-{{ $index }}"
                        :aria-label="__('purchasing.quantity') . ' ' . ($index + 1)"
                    />
                    @error('lines.'.$index.'.quantity') <span id="line-quantity-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>

                <div class="min-w-0">
                    <label for="line-unit_cost-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.unit_cost') }} <span class="text-danger">*</span></label>
                    <input wire:key="pf-cost-{{ $line['row_key'] }}" id="line-unit_cost-{{ $index }}" @error('lines.'.$index.'.unit_cost') aria-invalid="true" aria-describedby="line-unit_cost-{{ $index }}-error" @enderror wire:model="lines.{{ $index }}.unit_cost" data-purchase-preview-input inputmode="decimal" dir="ltr" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2 border border-border-control bg-canvas rounded-control text-base lg:text-sm font-mono tabular-nums text-end" placeholder="0.00" :disabled="documentBusy || saving"/>
                    @error('lines.'.$index.'.unit_cost') <span id="line-unit_cost-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                    @if(isset($lastPriceHints[$index]))
                        <p class="text-sm text-text-secondary mt-1 leading-snug wrap-anywhere" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
                            @php
                                $hintPrice = (string) $lastPriceHints[$index]['unit_cost'];
                                $hintTrimmed = strpos($hintPrice, '.') !== false ? rtrim(rtrim($hintPrice, '0'), '.') : $hintPrice;
                                $hintParts = explode('.', $hintTrimmed);
                                $hintDecimals = isset($hintParts[1]) ? strlen($hintParts[1]) : 0;
                                $formattedHintPrice = $hintDecimals > 2 ? $hintTrimmed : \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($hintPrice, $lastPriceHints[$index]['currency_code']);
                            @endphp
                            {{ __('purchasing.last_purchased_hint', [
                                'price' => $formattedHintPrice,
                                'currency' => $lastPriceHints[$index]['currency_code'],
                                'unit' => $lastPriceHints[$index]['unit_name'] ?: '—',
                                'date' => $lastPriceHints[$index]['purchase_date'],
                            ]) }}
                        </p>
                    @endif
                </div>

                <div class="min-w-0">
                    <span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.line_total') }}</span>
                    <output class="block min-h-11 lg:min-h-9.5 py-2 px-2 text-sm font-bold bg-surface-soft rounded-control text-end tabular-nums wrap-anywhere"><bdi dir="ltr">{{ isset($line['preview_total']) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['preview_total'], $currency_code, $currency_minor_units ?? 2) : '—' }}</bdi></output>
                </div>
            </div>
        @endunless

        <div class="flex flex-wrap items-center justify-between gap-2">
            <button type="button" :disabled="documentBusy || saving" wire:click="toggleRowOptions('{{ $line['row_key'] }}')" aria-expanded="{{ $isRowOptionsOpen ? 'true' : 'false' }}" aria-controls="purchase-line-options-{{ $index }}" class="min-h-11 lg:min-h-9.5 px-2.5 text-sm font-semibold text-text-secondary hover:text-text-primary border border-border-control rounded-control hover:bg-surface-soft transition-colors cursor-pointer">
                {{ __('purchasing.row_options') }}
            </button>
            @unless ($hideStarter)
                <button type="button" aria-label="{{ __('purchasing.remove_line') }} {{ $index + 1 }}" wire:click="removeLine('{{ $line['row_key'] }}')" class="min-h-11 lg:min-h-9.5 px-2.5 text-danger text-sm font-bold cursor-pointer hover:bg-danger/10 rounded-control transition-colors" wire:loading.attr="disabled" wire:target="removeLine" :disabled="documentBusy || saving">
                    {{ __('purchasing.remove_line') }}
                </button>
            @endunless
        </div>
        <div id="purchase-line-options-{{ $index }}" @class([
            'bg-surface-soft p-3 rounded-control',
            'hidden' => ! $isRowOptionsOpen,
        ])>
            @unless ($hideStarter)
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label for="line-description-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.description') }}</label>
                        <input wire:key="pf-desc-{{ $line['row_key'] }}" id="line-description-{{ $index }}" @error('lines.'.$index.'.item_description') aria-invalid="true" aria-describedby="line-description-{{ $index }}-error" @enderror wire:model="lines.{{ $index }}.item_description" maxlength="500" class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving"/>
                        @error('lines.'.$index.'.item_description') <span id="line-description-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>
                    @if($taxes->isNotEmpty())
                        <div>
                            <label for="line-tax-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.tax') }}</label>
                            <select wire:key="pf-tax-{{ $line['row_key'] }}" id="line-tax-{{ $index }}" @error('lines.'.$index.'.tax_rate_id') aria-invalid="true" aria-describedby="line-tax-{{ $index }}-error" @enderror wire:model.live="lines.{{ $index }}.tax_rate_id" class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
                                <option value="">{{ __('purchasing.no_tax') }}</option>
                                @foreach($taxes as $tax)
                                    <option value="{{ $tax->id }}">{{ $tax->displayName() }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($tax->rate, 'ILS') }}%) — {{ __('refinement.tax_'.$tax->calculation) }}</option>
                                @endforeach
                            </select>
                            @error('lines.'.$index.'.tax_rate_id') <span id="line-tax-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                        </div>
                    @endif
                </div>
            @endunless
        </div>

        @if ($expiryLines[$index] ?? false)
            @include('livewire.pages.purchasing.partials.purchase-lots')
        @endif
    </article>
@endforeach

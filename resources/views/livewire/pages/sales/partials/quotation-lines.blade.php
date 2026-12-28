<div class="document-entry-lines @container" @if ($hideStarter) hidden @endif
     style="--entry-columns: minmax(0,2fr) minmax(4.25rem,1fr) 10rem minmax(5rem,1fr) {{ $taxes->isNotEmpty() ? 'minmax(5rem,1fr)' : '' }} minmax(7.5rem,1.5fr)">
@foreach ($lines as $index => $line)
    @php
        $key = $line['row_key'];
        $selectedProduct = $selectedProducts->get($line['product_id'] ?? null);
        $unit = $selectedProduct?->productUnits->firstWhere('id', $line['product_unit_id'] ?? null);
        $legacyDiscount = $persistedLineDiscounts[$line['id'] ?? 0] ?? null;
        $lineAllowsFraction = $unit?->unit?->allows_fraction ?? false;
        $productError = $errors->has("lines.{$index}.product_id");
        $description = trim((string) $line['item_description']);
        $descAutoOpen = $errors->has("lines.{$index}.item_description")
            || ($description !== '' && $description !== trim((string) $selectedProduct?->displayName()))
            || (!$selectedProduct && $key === $descriptionRowKey);
    @endphp
    <article wire:key="quote-line-{{ $key }}" @unless ($hideStarter) data-document-row="{{ $key }}" @endunless
             class="document-entry-row grid-cols-2! @md:grid-cols-[minmax(0,1fr)_10rem_minmax(0,1fr)]! @2xl:grid-cols-[var(--entry-columns)]!">
        <div class="document-entry-field min-w-0 col-span-full! @2xl:col-auto!">
            @unless ($hideStarter)
                <details wire:key="quote-product-{{ $key }}" data-entry-disclosure
                         data-auto-open="{{ $productError ? '1' : '0' }}" @if ($productError) open @endif>
                    <summary class="cursor-pointer wrap-anywhere rounded-control text-base font-semibold hover:text-primary focus-visible:ring-2 focus-visible:ring-primary">
                        @if ($selectedProduct)
                            <span class="sr-only">{{ __('quotation.change_product') }}</span>
                            <bdi>{{ $selectedProduct->displayName() }}</bdi>
                            @if ($selectedProduct->sku)
                                <bdi dir="ltr" class="text-sm font-normal text-text-secondary">{{ $selectedProduct->sku }}</bdi>
                            @endif
                        @else
                            {{ __('quotation.choose_item') }}
                        @endif
                    </summary>
                    <x-searchable-combobox id="quotation-line-{{ $key }}-product-id" type="product" context="quotation"
                        :row-key="$key" :selected-id="$line['product_id'] ?? null"
                        :selected-label="$selectedProduct ? $selectedProduct->displayName().($selectedProduct->sku ? ' ('.$selectedProduct->sku.')' : '') : ''"
                        on-select="selectProduct" :extra-args="[$key]" compact :placeholder="__('sales.product')"
                        :aria-label="__('sales.product').' '.($index + 1)" :has-error="$productError" />
                    @error('lines.'.$index.'.product_id') <span id="quotation-line-{{ $key }}-product-id-error" role="alert" class="text-danger text-sm block">{{ $message }}</span> @enderror
                </details>
            @endunless
            @include('livewire.partials.line-description-toggle', [
                'rowKey' => $key, 'index' => $index, 'inputId' => 'quotation-line-'.$key.'-description',
                'wireKey' => 'quote-description', 'errorKey' => 'lines.'.$index.'.item_description', 'autoOpen' => $descAutoOpen,
            ])
            @if ($legacyDiscount && $legacyDiscount['discount_type'] !== 'none' && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($legacyDiscount['discount_value']))
                <p class="text-sm font-semibold text-warning wrap-anywhere">
                    {{ __('sales.manual_discount') }}
                    <bdi dir="ltr" class="tabular-nums">
                        {{ $legacyDiscount['discount_type'] === 'percent'
                            ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($legacyDiscount['discount_value']).'%'
                            : \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($legacyDiscount['discount_value'], $currency_code).' '.$currency_code }}
                    </bdi>
                </p>
            @endif
        </div>

        <div class="document-entry-field min-w-0 col-span-2 @xs:col-span-1">
            @if ($selectedProduct)
                <label for="quotation-line-{{ $key }}-unit" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.unit') }} <span class="sr-only">{{ $index + 1 }}</span></label>
                <select wire:key="quote-unit-{{ $key }}" id="quotation-line-{{ $key }}-unit"
                        @error('lines.'.$index.'.product_unit_id') aria-invalid="true" aria-describedby="quotation-line-{{ $key }}-unit-error" @enderror
                        wire:change="changeUnit('{{ $key }}', $event.target.value)"
                        class="w-full min-h-11 lg:min-h-9.5 px-1.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm" :disabled="documentBusy || saving">
                    @if (!$unit)
                        <option value="" disabled selected>{{ __('inventory.select_unit') }}</option>
                    @endif
                    @foreach ($selectedProduct->productUnits as $pu)
                        <option value="{{ $pu->id }}" @selected($unit?->id === $pu->id) @disabled(!$pu->active || !$pu->unit?->active)>
                            {{ $pu->unit?->name() ?? $pu->unit?->code ?? __('sales.unit') }}
                        </option>
                    @endforeach
                </select>
                @if (!$unit || !$unit->active || !$unit->unit?->active)
                    <p class="text-sm text-warning">{{ __('sales.draft_unit_recovery_hint') }}</p>
                @endif
            @endif
            @error('lines.'.$index.'.product_unit_id') <span id="quotation-line-{{ $key }}-unit-error" role="alert" class="text-danger text-sm block">{{ $message }}</span> @enderror
        </div>

        <div class="document-entry-field min-w-0 col-span-2 @xs:col-span-1">
            <span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.quantity') }}</span>
            <x-touch-quantity-stepper
                :index="$index"
                :defer-input="true"
                :row-key="$key"
                :allows-fraction="$lineAllowsFraction"
                :step="\App\Support\QuantityStep::forUnit($unit?->unit)"
                id="quote-line-{{ $key }}-quantity"
                :aria-label="__('sales.quantity') . ' ' . ($index + 1)"
            />
            @error('lines.'.$index.'.quantity')
                <span id="quote-line-{{ $key }}-quantity-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span>
            @else
                @if (\App\Support\SalesLineInput::incomplete($line['quantity']))
                    <span role="status" class="mt-1 block text-xs text-text-secondary">{{ __('sales.finish_quantity') }}</span>
                @endif
            @enderror
            @if (isset($line['available_quantity']))
                <div class="text-xs text-text-secondary wrap-anywhere">
                    {{ __('sales.available') }} <bdi class="font-bold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($line['available_quantity']) }}</bdi>
                </div>
            @endif
        </div>

        <div class="document-entry-field min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.unit_price') }}</span>
            <input wire:key="quote-price-{{ $key }}" id="quotation-line-{{ $key }}-price" @error('lines.'.$index.'.unit_price') aria-invalid="true" aria-describedby="quotation-line-{{ $key }}-price-error" @enderror aria-label="{{ __('sales.unit_price') }} {{ $index + 1 }}" type="number" inputmode="decimal"
                   step="any"
                   wire:model="lines.{{ $index }}.unit_price"
                   wire:change="recalculate"
                   required
                   min="0"
                   dir="ltr"
                   class="w-full min-h-11 lg:min-h-9.5 px-2 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums"  :disabled="documentBusy || saving"/>
            @error('lines.'.$index.'.unit_price')
                <span id="quotation-line-{{ $key }}-price-error" role="alert" class="text-danger text-xs block">{{ $message }}</span>
            @else
                @if (\App\Support\SalesLineInput::incomplete($line['unit_price']))
                    <span role="status" class="mt-1 block text-xs text-text-secondary">{{ __('sales.finish_unit_price') }}</span>
                @endif
            @enderror
            <x-customer-last-price :price="$lastCustomerPrices[$line['product_id'] ?? 0] ?? null" />
        </div>

        @if ($taxes->isNotEmpty())
            <div class="document-entry-field min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.tax') }}</span>
                <select wire:key="quote-tax-{{ $key }}" id="quotation-line-{{ $key }}-tax" @error('lines.'.$index.'.tax_rate_id') aria-invalid="true" aria-describedby="quotation-line-{{ $key }}-tax-error" @enderror aria-label="{{ __('sales.tax') }} {{ $index + 1 }}" wire:model.change="lines.{{ $index }}.tax_rate_id"
                        wire:change="recalculate"
                        class="w-full min-h-11 lg:min-h-9.5 px-1.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm" :disabled="documentBusy || saving">
                    <option value="">{{ __('sales.none') }} (0%)</option>
                    @foreach ($taxes as $t)
                        <option value="{{ $t->id }}">
                            {{ $t->displayName() }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($t->rate) }}%) — {{ __('refinement.tax_'.$t->calculation) }}
                        </option>
                    @endforeach
                </select>
                @error('lines.'.$index.'.tax_rate_id') <span id="quotation-line-{{ $key }}-tax-error" role="alert" class="text-danger text-xs block">{{ $message }}</span> @enderror
            </div>
        @endif

        <div class="document-entry-field col-span-full flex min-w-0 items-center justify-between gap-1 @md:col-span-2 @2xl:col-auto">
            <div class="min-w-0">
                <span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.total') }}</span>
                <bdi dir="ltr" x-bind:style="previewVisibility" class="block wrap-anywhere font-mono text-base font-bold tabular-nums">
                    {{ $documentTotalsValid ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['line_total'] ?? '0', $currency_code) : '—' }}
                </bdi>
            </div>
            <button type="button" wire:click="removeLine('{{ $key }}')" title="{{ __('sales.remove_line') }}"
                    aria-label="{{ __('sales.remove_line') }} {{ $index + 1 }}"
                    class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 inline-flex shrink-0 items-center justify-center rounded-control text-danger hover:bg-danger/10 focus-visible:ring-2 focus-visible:ring-primary"
                    wire:loading.attr="disabled" wire:target="removeLine" :disabled="documentBusy || saving">
                <x-icon name="trash" class="size-5" aria-hidden="true" />
            </button>
        </div>
    </article>
@endforeach
</div>

@php
    $hasTradeDiscount = $documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($totals['discount'] ?? null);
@endphp
@unless ($hideStarter)
<x-trade-line-headings purchase :discount="$hasTradeDiscount" />
@endunless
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
             class="purchase-entry">
        {{-- Keep the keyed row and its option state through the first selection. --}}
        @unless ($hideStarter)
            <div class="document-entry-row invoice-line">
                <div class="line-product min-w-0">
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
                        @if ($documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line['preview_discount'] ?? null))
                            <p class="text-sm text-text-secondary">{{ __('documents.discount_share') }}
                                <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['preview_discount']) }} {{ $currency_code }}</bdi>
                            </p>
                        @endif
                        @if ($documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line['preview_tax'] ?? null))
                            <p class="text-sm text-text-secondary">{{ __('purchasing.tax') }}
                                <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['preview_tax']) }} {{ $currency_code }}</bdi>
                            </p>
                        @endif
                    </details>
                    @include('livewire.pages.purchasing.partials.purchase-row-options')
                    @if ($hasLegacyDiscount)
                        <span class="text-sm font-semibold text-warning">
                            {{ __('purchasing.legacy_discount_badge', ['value' => $line['discount_value'] . ($line['discount_type'] === 'percent' ? '%' : ' ' . $currency_code)]) }}
                        </span>
                    @endif
                </div>

                <div class="line-unit min-w-0">
                    <label for="line-unit-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.unit') }}</label>
                    <select wire:key="pf-unit-{{ $line['row_key'] }}" id="line-unit-{{ $index }}" @error('lines.'.$index.'.product_unit_id') aria-invalid="true" aria-describedby="line-unit-{{ $index }}-error" @enderror wire:change="changeUnit('{{ $line['row_key'] }}', $event.target.value)" class="w-full min-h-11 lg:min-h-9.5 px-2 bg-canvas rounded-control text-base lg:text-sm" @disabled(empty($line['product_id'])) :disabled="documentBusy || saving">
                        <option value="" disabled @selected(! $selectedUnit)>{{ __('purchasing.select_unit') }}</option>
                        @foreach($unitOptions[$index] ?? [] as $unit)
                            <option value="{{ $unit->id }}" @selected(($line['product_unit_id'] ?? null) == $unit->id)>{{ $unit->unit->name() }}</option>
                        @endforeach
                    </select>
                    @error('lines.'.$index.'.product_unit_id') <span id="line-unit-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>

                <div class="line-quantity min-w-0">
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

                <div class="line-price min-w-0">
                    <label for="line-unit_cost-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.unit_cost') }} <span class="text-danger">*</span></label>
                    <input wire:key="pf-cost-{{ $line['row_key'] }}" id="line-unit_cost-{{ $index }}" @error('lines.'.$index.'.unit_cost') aria-invalid="true" aria-describedby="line-unit_cost-{{ $index }}-error" @enderror wire:model="lines.{{ $index }}.unit_cost" data-purchase-preview-input inputmode="decimal" dir="ltr" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2 bg-canvas rounded-control text-base lg:text-sm font-mono tabular-nums text-end" placeholder="0.00" :disabled="documentBusy || saving"/>
                    @error('lines.'.$index.'.unit_cost') <span id="line-unit_cost-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>

                <div class="line-total flex items-center justify-between gap-1 min-w-0">
                    <div class="min-w-0">
                        <span class="block text-xs font-semibold text-text-secondary mb-1">{{ $hasTradeDiscount ? __('documents.after_discount') : __('purchasing.line_total') }}</span>
                        <output class="block py-1 font-bold tabular-nums"><bdi dir="ltr">{{ isset($line['preview_total']) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['preview_total']) : '—' }}</bdi></output>
                    </div>
                    <button type="button" aria-label="{{ __('purchasing.remove_line') }} {{ $index + 1 }}" wire:click="removeLine('{{ $line['row_key'] }}')"
                            wire:loading.attr="disabled" wire:target="removeLine" :disabled="documentBusy || saving"
                            class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-control text-danger hover:bg-danger-bg" title="{{ __('purchasing.remove_line') }}">
                        <x-icon name="trash" class="size-5" />
                    </button>
                </div>
            </div>
        @else
            @include('livewire.pages.purchasing.partials.purchase-row-options')
        @endunless

        <div id="purchase-line-options-{{ $index }}" @class([
            'bg-surface-soft p-3 rounded-control',
            'hidden' => ! $isRowOptionsOpen,
        ])>
            @unless ($hideStarter)
                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label for="line-description-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.description') }}</label>
                        <input wire:key="pf-desc-{{ $line['row_key'] }}" id="line-description-{{ $index }}" @error('lines.'.$index.'.item_description') aria-invalid="true" aria-describedby="line-description-{{ $index }}-error" @enderror wire:model="lines.{{ $index }}.item_description" maxlength="500" class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving"/>
                        @error('lines.'.$index.'.item_description') <span id="line-description-{{ $index }}-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                    </div>
                    @if($taxes->isNotEmpty())
                        <div>
                            <label for="line-tax-{{ $index }}" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.tax') }}</label>
                            <select wire:key="pf-tax-{{ $line['row_key'] }}" id="line-tax-{{ $index }}" @error('lines.'.$index.'.tax_rate_id') aria-invalid="true" aria-describedby="line-tax-{{ $index }}-error" @enderror wire:model.live="lines.{{ $index }}.tax_rate_id" class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
                                <option value="">{{ __('purchasing.no_tax') }}</option>
                                @foreach($taxes as $tax)
                                    <option value="{{ $tax->id }}">{{ $tax->displayName() }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($tax->rate) }}%) — {{ __('refinement.tax_'.$tax->calculation) }}</option>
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

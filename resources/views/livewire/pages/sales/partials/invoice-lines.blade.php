<div class="document-entry-lines @container">
@php
    $hasTradeDiscount = $documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($previewDiscountTotal);
@endphp
<x-trade-line-headings :tax="$taxes->isNotEmpty()" :discount="$hasTradeDiscount" />
@foreach ($lines as $index => $line)
    @php
        $selectedProduct = !empty($line['product_id']) ? $selectedProducts->get($line['product_id']) : null;
        $unitInputId = 'invoice-line-'.$line['row_key'].'-product-unit-id';
        $unitErrorKey = 'lines.'.$index.'.product_unit_id';
        $needsUnitRecovery = isset($draftLinesNeedingUnit[$index]);
        $unitDescriptions = $errors->has($unitErrorKey) ? [$unitInputId.'-error'] : [];
        if ($needsUnitRecovery) {
            $unitDescriptions[] = $unitInputId.'-hint';
        }
        $productError = $errors->has("lines.{$index}.product_id");
        $productLabel = $selectedProduct ? $selectedProduct->displayName() . ($selectedProduct->sku ? ' (' . $selectedProduct->sku . ')' : '') : '';
        $descText = trim((string) ($line['item_description'] ?? ''));
        $hasCustomDescription = $descText !== '' && $descText !== trim((string) $selectedProduct?->displayName());
        $descAutoOpen = $errors->has("lines.{$index}.item_description") || $hasCustomDescription
            || (! $selectedProduct && $line['row_key'] === $descriptionRowKey);
    @endphp
    <article wire:key="inv-line-{{ $line['row_key'] }}" data-document-row="{{ $line['row_key'] }}"
             class="document-entry-row invoice-line">
        <div class="document-entry-field line-product min-w-0">
            <details wire:key="inv-product-{{ $line['row_key'] }}" data-entry-disclosure
                     data-auto-open="{{ $productError ? '1' : '0' }}" @if ($productError) open @endif>
                <summary class="cursor-pointer wrap-anywhere rounded-control text-base font-semibold text-text-primary hover:text-primary focus-visible:ring-2 focus-visible:ring-primary">
                    <bdi>{{ $selectedProduct?->displayName() ?? __('sales.product') }}</bdi>
                    @if ($selectedProduct?->sku)
                        <bdi dir="ltr" class="text-xs font-normal text-text-secondary">{{ $selectedProduct->sku }}</bdi>
                    @endif
                </summary>
                <x-searchable-combobox
                    id="invoice-line-{{ $line['row_key'] }}-product-id"
                    type="product"
                    context="sales"
                    :row-key="$line['row_key']"
                    :selected-id="$line['product_id'] ?? null"
                    :selected-label="$productLabel"
                    on-select="selectProduct"
                    :extra-args="[$line['row_key']]"
                    compact
                    :placeholder="__('sales.product')"
                    :aria-label="__('sales.product') . ' ' . ($index + 1)"
                    :has-error="$errors->has('lines.'.$index.'.product_id')"
                />
                @error('lines.'.$index.'.product_id') <span id="invoice-line-{{ $line['row_key'] }}-product-id-error" role="alert" class="text-danger text-xs block">{{ $message }}</span> @enderror
                @if ($documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line['discount_amount'] ?? null))
                    <p class="text-sm text-text-secondary">{{ __('documents.discount_share') }}
                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['discount_amount']) }} {{ $currency_code }}</bdi>
                    </p>
                @endif
                @if ($documentTotalsValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line['tax_amount'] ?? null))
                    <p class="text-sm text-text-secondary">{{ __('sales.tax') }}
                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['tax_amount']) }} {{ $currency_code }}</bdi>
                    </p>
                @endif
                @if (!empty($line['available_quantity']))
                    <div class="text-xs text-text-secondary wrap-anywhere">
                        {{ __('sales.available') }}: <span class="font-bold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($line['available_quantity']) }}</span>
                    </div>
                @endif
            </details>
            @include('livewire.partials.line-description-toggle', [
                'rowKey' => $line['row_key'],
                'index' => $index,
                'inputId' => 'invoice-line-'.$line['row_key'].'-item-description',
                'wireKey' => 'inv-desc',
                'errorKey' => 'lines.'.$index.'.item_description',
                'autoOpen' => $descAutoOpen,
            ])

            @php
                $hasLegacyDiscount = false;
                if (($line['discount_type'] ?? 'none') !== 'none' && ! empty($line['discount_value'])) {
                    try {
                        $hasLegacyDiscount = \Brick\Math\BigDecimal::of((string) $line['discount_value'])->isPositive();
                    } catch (\Throwable) {
                        $hasLegacyDiscount = false;
                    }
                }
            @endphp
            @if($hasLegacyDiscount)
                <div class="mt-1">
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-warning border border-border text-xs font-medium">
                        {{ __('sales.legacy_discount_badge', ['value' => $line['discount_value'] . ($line['discount_type'] === 'percent' ? '%' : ' ' . $currency_code)]) }}
                    </span>
                </div>
            @endif
        </div>

        <div class="document-entry-field line-unit min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.unit') }}</span>
            @if ($selectedProduct && $selectedProduct->productUnits->isNotEmpty())
                <select wire:key="inv-unit-{{ $line['row_key'] }}" id="{{ $unitInputId }}" aria-label="{{ __('sales.unit') }} {{ $index + 1 }}" @error($unitErrorKey) aria-invalid="true" @enderror @if($unitDescriptions) aria-describedby="{{ implode(' ', $unitDescriptions) }}" @endif wire:change="changeUnit('{{ $line['row_key'] }}', $event.target.value)"
                        @if ($needsUnitRecovery)
                            x-on:invoice-draft-unit-rejected.window="if ($event.detail.rowKey === @js($line['row_key'])) $el.value = ''"
                        @endif
                        class="w-full min-h-11 lg:min-h-9.5 px-1.5 rounded-control bg-canvas text-base lg:text-sm" :disabled="documentBusy || saving">
                    @if (empty($line['product_unit_id']))
                        <option value="" disabled selected>{{ __('inventory.select_unit') }}</option>
                    @endif
                    @foreach ($selectedProduct->productUnits as $pu)
                         <option value="{{ $pu->id }}" @selected(($line['product_unit_id'] ?? null) == $pu->id)>
                            {{ $pu->unit?->name() ?? $pu->unit?->code ?? 'Unit' }}
                        </option>
                    @endforeach
                </select>
                @if ($needsUnitRecovery)
                    <p id="{{ $unitInputId }}-hint" class="basis-full mt-1 text-xs text-text-secondary">{{ __('sales.draft_unit_recovery_hint') }}</p>
                @endif
                @error($unitErrorKey)
                    <span id="{{ $unitInputId }}-error" role="alert" class="basis-full text-danger text-xs block">{{ $message }}</span>
                @enderror
            @else
                <span class="text-text-muted text-xs block sm:pt-1.5">-</span>
            @endif
        </div>

        <div class="document-entry-field line-quantity min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.quantity') }}</span>
            @php
                $selectedProductUnit = $selectedProduct && !empty($line['product_unit_id']) ? $selectedProduct->productUnits->firstWhere('id', $line['product_unit_id']) : null;
                $lineAllowsFraction = $selectedProductUnit?->unit?->allows_fraction ?? false;
            @endphp
            <x-touch-quantity-stepper
                :index="$index"
                :defer-input="true"
                :row-key="$line['row_key']"
                :allows-fraction="$lineAllowsFraction"
                :step="\App\Support\QuantityStep::forUnit($selectedProductUnit?->unit)"
                id="invoice-line-{{ $line['row_key'] }}-quantity"
                :aria-label="__('sales.quantity') . ' ' . ($index + 1)"
            />
            @error('lines.'.$index.'.quantity')
                <span id="invoice-line-{{ $line['row_key'] }}-quantity-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span>
            @else
                @if (\App\Support\SalesLineInput::incomplete($line['quantity']))
                    <span role="status" class="mt-1 block text-xs text-text-secondary">{{ __('sales.finish_quantity') }}</span>
                @endif
            @enderror
        </div>

        <div class="document-entry-field line-price min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.unit_price') }}</span>
            <input wire:key="inv-price-{{ $line['row_key'] }}" id="invoice-line-{{ $line['row_key'] }}-unit-price" aria-label="{{ __('sales.unit_price') }} {{ $index + 1 }}" @error('lines.'.$index.'.unit_price') aria-invalid="true" aria-describedby="invoice-line-{{ $line['row_key'] }}-unit-price-error" @enderror type="number" inputmode="decimal"
                   step="any"
                   wire:model="lines.{{ $index }}.unit_price"
                   wire:change="recalculate"
                   required
                   min="0"
                   dir="ltr"
                   @if (! $canChangePrice) readonly title="{{ __('sales.price_permission_required') }}" @endif
                   class="w-full min-h-11 lg:min-h-9.5 px-2 rounded-control bg-canvas text-base lg:text-sm font-mono tabular-nums {{ ! $canChangePrice ? 'bg-surface-soft cursor-not-allowed' : '' }}"  :disabled="documentBusy || saving"/>

            @error('lines.'.$index.'.unit_price')
                <span id="invoice-line-{{ $line['row_key'] }}-unit-price-error" role="alert" class="text-danger text-xs block">{{ $message }}</span>
            @else
                @if (\App\Support\SalesLineInput::incomplete($line['unit_price']))
                    <span role="status" class="mt-1 block text-xs text-text-secondary">{{ __('sales.finish_unit_price') }}</span>
                @endif
            @enderror
        </div>

        @if ($taxes->isNotEmpty())
            <div class="document-entry-field line-tax min-w-0"><span class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.tax') }}</span>
                <select wire:key="inv-tax-{{ $line['row_key'] }}" id="invoice-line-{{ $line['row_key'] }}-tax-rate-id" aria-label="{{ __('sales.tax') }} {{ $index + 1 }}" @error('lines.'.$index.'.tax_rate_id') aria-invalid="true" aria-describedby="invoice-line-{{ $line['row_key'] }}-tax-rate-id-error" @enderror wire:model.change="lines.{{ $index }}.tax_rate_id"
                        wire:change="recalculate"
                        class="w-full min-h-11 lg:min-h-9.5 px-1.5 rounded-control bg-canvas text-base lg:text-sm" :disabled="documentBusy || saving">
                    <option value="">{{ __('sales.none') }} (0%)</option>
                    @foreach ($taxes as $t)
                        <option value="{{ $t->id }}">
                            {{ $t->displayName() }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($t->rate) }}%) — {{ __('refinement.tax_'.$t->calculation) }}
                        </option>
                    @endforeach
                </select> @error('lines.'.$index.'.tax_rate_id') <span id="invoice-line-{{ $line['row_key'] }}-tax-rate-id-error" role="alert" class="text-danger text-xs block">{{ $message }}</span> @enderror
            </div>
        @endif

        <div class="document-entry-field line-total flex min-w-0 items-center justify-between gap-1">
            <div class="min-w-0">
                <span class="block text-xs font-semibold text-text-secondary mb-1">{{ $hasTradeDiscount ? __('documents.after_discount') : __('sales.total') }}</span>
                <bdi dir="ltr" x-bind:style="previewVisibility" class="block wrap-anywhere font-mono text-base font-bold tabular-nums">
                    {{ $documentTotalsValid ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['line_total'] ?? '0') : '—' }}
                </bdi>
            </div>
            <button type="button"
                    wire:click="removeLine('{{ $line['row_key'] }}')"
                    title="{{ __('sales.remove_line') }}"
                    aria-label="{{ __('sales.remove_line') }} {{ $index + 1 }}"
                    class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 inline-flex shrink-0 items-center justify-center rounded-control text-danger hover:bg-danger/10 hover:text-danger-hover transition-colors p-1 cursor-pointer" wire:loading.attr="disabled" wire:target="removeLine" :disabled="documentBusy || saving">
                <x-icon name="trash" class="w-5 h-5" />
            </button>
        </div>
        @php($lastPrice = $lastCustomerPrices[$line['product_id'] ?? 0] ?? null)
        @if ($lastPrice)
            <div class="col-span-full min-w-0">
                <x-customer-last-price :price="$lastPrice" />
            </div>
        @endif
    </article>
@endforeach
</div>

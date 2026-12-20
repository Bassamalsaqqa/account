@php
    $manualLots = $expandedLotCustomization[$index] ?? false;
    $unitName = $selectedUnit?->unit?->name() ?? '';
    $lotError = $errors->first("lines.{$index}.lots");
    $progress = $lotProgress[$index] ?? null;
    $remaining = $progress['remaining'] ?? null;
@endphp
<section wire:key="purchase-lots-{{ $line['row_key'] }}" aria-labelledby="lots-title-{{ $index }}"
         class="space-y-2 rounded-control bg-surface-soft p-3 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <h3 id="lots-title-{{ $index }}" class="font-bold">{{ __('purchasing.receiving_intent') }}</h3>
        @if (! $manualLots)
            <button type="button" data-lot-start wire:click="customizeLots('{{ $line['row_key'] }}')"
                    wire:loading.attr="disabled" wire:target="customizeLots" :disabled="documentBusy || saving"
                    class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-surface px-3 text-primary font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                {{ __('purchase_entry.split') }}
            </button>
        @endif
    </div>

    @if (! $manualLots)
        <p class="text-text-secondary">
            {{ __('purchase_settlement.auto_lot_notice') }}
            @if ($documentTotalsValid)
                <bdi dir="ltr" class="font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['quantity']) }}</bdi> {{ $unitName }}
            @endif
            · {{ __('purchasing.unknown_expiry') }}
        </p>
    @else
        <p class="text-text-secondary">{{ __('purchasing.partial_lot_hint') }}</p>
        @foreach ($line['lots'] ?? [] as $lotIndex => $lot)
            <div wire:key="intent-{{ $line['row_key'] }}-{{ $lot['lot_key'] }}"
                 class="grid grid-cols-1 gap-2 border-t border-border pt-2 @sm:grid-cols-2 @2xl:grid-cols-[1fr_1fr_1fr_auto]">
                <div>
                    <label for="lot-{{ $index }}-{{ $lotIndex }}-lot_number" class="block mb-1 font-semibold">{{ __('purchasing.lot_number') }}</label>
                    <input wire:key="pf-lot-num-{{ $line['row_key'] }}-{{ $lot['lot_key'] }}" id="lot-{{ $index }}-{{ $lotIndex }}-lot_number"
                           @error('lines.'.$index.'.lots.'.$lotIndex.'.lot_number') aria-invalid="true" aria-describedby="lot-{{ $index }}-{{ $lotIndex }}-lot_number-error" @enderror
                           type="text" maxlength="128" wire:model="lines.{{ $index }}.lots.{{ $lotIndex }}.lot_number" dir="ltr" :disabled="documentBusy || saving"
                           class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2 border border-border-control bg-surface rounded-control text-base lg:text-sm tabular-nums"/>
                    @error('lines.'.$index.'.lots.'.$lotIndex.'.lot_number') <span id="lot-{{ $index }}-{{ $lotIndex }}-lot_number-error" role="alert" class="text-danger text-sm block mt-1">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="lot-{{ $index }}-{{ $lotIndex }}-expiry_date" class="block mb-1 font-semibold">{{ __('purchasing.expiry_date') }}</label>
                    <input wire:key="pf-lot-exp-{{ $line['row_key'] }}-{{ $lot['lot_key'] }}" id="lot-{{ $index }}-{{ $lotIndex }}-expiry_date"
                           @error('lines.'.$index.'.lots.'.$lotIndex.'.expiry_date') aria-invalid="true" aria-describedby="lot-{{ $index }}-{{ $lotIndex }}-expiry_date-error" @enderror
                           type="date" wire:model.live.change="lines.{{ $index }}.lots.{{ $lotIndex }}.expiry_date" dir="ltr" :disabled="documentBusy || saving"
                           class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2 border border-border-control bg-surface rounded-control text-base lg:text-sm tabular-nums"/>
                    @error('lines.'.$index.'.lots.'.$lotIndex.'.expiry_date')
                        <span id="lot-{{ $index }}-{{ $lotIndex }}-expiry_date-error" role="alert" class="text-danger text-sm block mt-1">{{ $message }}</span>
                    @else
                        @if (empty($lot['expiry_date']))
                            <p class="mt-1 text-text-secondary">{{ __('purchasing.unknown_expiry') }}</p>
                        @elseif (is_string($lot['expiry_date']) && $lot['expiry_date'] < $companyToday)
                            <p role="status" class="mt-1 font-semibold text-warning">{{ __('inventory.lot_expired_status') }}</p>
                        @endif
                    @enderror
                </div>
                <div>
                    <label for="lot-{{ $index }}-{{ $lotIndex }}-quantity" class="block mb-1 font-semibold">{{ __('purchasing.allocated_quantity') }}</label>
                    <input wire:key="pf-lot-qty-{{ $line['row_key'] }}-{{ $lot['lot_key'] }}" id="lot-{{ $index }}-{{ $lotIndex }}-quantity"
                           @error('lines.'.$index.'.lots.'.$lotIndex.'.quantity')
                               aria-invalid="true" aria-describedby="lot-{{ $index }}-{{ $lotIndex }}-quantity-error"
                           @else
                               @if ($lotError && $loop->last) aria-invalid="true" aria-describedby="lots-{{ $index }}-error" @endif
                           @enderror
                           type="text" inputmode="{{ $lineAllowsFraction ? 'decimal' : 'numeric' }}" wire:model="lines.{{ $index }}.lots.{{ $lotIndex }}.quantity"
                           data-purchase-preview-input dir="ltr" :disabled="documentBusy || saving"
                           class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2 border border-border-control bg-surface rounded-control text-base lg:text-sm tabular-nums"/>
                    @error('lines.'.$index.'.lots.'.$lotIndex.'.quantity') <span id="lot-{{ $index }}-{{ $lotIndex }}-quantity-error" role="alert" class="text-danger text-sm block mt-1">{{ $message }}</span> @enderror
                </div>
                <button type="button" wire:click="removeLot('{{ $line['row_key'] }}', '{{ $lot['lot_key'] }}')"
                        aria-label="{{ __('purchasing.remove_lot') }} {{ $lotIndex + 1 }}" wire:loading.attr="disabled" wire:target="removeLot" :disabled="documentBusy || saving"
                        class="self-start @sm:mt-6 min-h-11 lg:min-h-9.5 px-2 text-danger font-semibold hover:bg-danger/10 rounded-control focus-visible:ring-2 focus-visible:ring-primary">
                    {{ __('purchasing.remove_lot') }}
                </button>
            </div>
        @endforeach

        <div role="status" class="flex flex-wrap justify-between gap-2 border-t border-border pt-2">
            @if ($remaining !== null)
                <span>
                    {{ __('purchase_entry.allocated') }}
                    <bdi dir="ltr" class="font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($progress['allocated']) }}</bdi> {{ $unitName }}
                </span>
                <span @class(['font-semibold', 'text-warning' => $remaining->isPositive(), 'text-danger' => $remaining->isNegative()])>
                    {{ __($remaining->isNegative() ? 'purchase_entry.excess' : 'purchase_entry.remaining') }}
                    <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($remaining->abs()) }}</bdi> {{ $unitName }}
                </span>
            @else
                <span class="text-warning">{{ __('purchase_entry.check_quantity') }}</span>
            @endif
        </div>
        @if ($lotError)
            <p id="lots-{{ $index }}-error" role="alert" class="font-semibold text-danger">{{ $lotError }}</p>
        @elseif ($remaining?->isPositive())
            <p class="text-text-secondary">{{ __('purchase_entry.partial') }}</p>
        @elseif ($remaining?->isNegative())
            <p class="text-danger">{{ __('purchasing.lot_quantity_exceeds_line') }}</p>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-2">
            <button type="button" data-lot-start wire:click="addLot('{{ $line['row_key'] }}')"
                    @if ($lotError && empty($line['lots'])) aria-invalid="true" aria-describedby="lots-{{ $index }}-error" @endif
                    wire:loading.attr="disabled" wire:target="addLot" :disabled="documentBusy || saving"
                    class="min-h-11 lg:min-h-9.5 px-3 border border-border-control bg-surface rounded-control text-primary font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                + {{ __('purchasing.add_lot') }}
            </button>
            <button type="button" wire:click="resetToAutoLot('{{ $line['row_key'] }}')"
                    @if (! empty($line['lots'])) wire:confirm="{{ __('purchase_entry.clear_lots') }}" @endif
                    wire:loading.attr="disabled" wire:target="resetToAutoLot" :disabled="documentBusy || saving"
                    class="min-h-11 lg:min-h-9.5 px-2 rounded-control text-text-secondary hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                {{ __('purchase_settlement.collapse_lots') }}
            </button>
        </div>
    @endif
</section>

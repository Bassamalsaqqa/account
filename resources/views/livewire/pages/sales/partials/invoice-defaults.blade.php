<div class="trade-dates" x-data="{ editDates: false }">
    <div class="min-w-0">
        @if (! $errors->hasAny(['issue_date', 'due_date']) && $issue_date !== '')
            <button type="button" class="trade-date-summary" @click="editDates = true; $nextTick(() => $refs.date.focus())"
                    :aria-expanded="editDates" aria-controls="invoice-dates">
                <span class="flex min-w-0 flex-1 flex-wrap justify-between gap-x-4">
                    <span>{{ __('sales.date') }} <bdi dir="ltr" x-text="$wire.issue_date"></bdi></span>
                    <span x-show="$wire.due_date">{{ __('sales.due_date') }} <bdi dir="ltr" x-text="$wire.due_date"></bdi></span>
                </span>
                <x-icon name="edit" class="size-4 shrink-0" />
            </button>
        @endif
        <div id="invoice-dates" class="trade-date-fields" :class="{ 'is-editing': editDates }">
            <div class="grid gap-2 @[18rem]:grid-cols-2">
                <!-- Issue Date -->
                <div class="min-w-0">
                    <label for="invoice-issue-date" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('sales.date') }} <span class="text-danger">*</span> <x-trade-date-hint field="issue_date" />
                    </label>
                    <input x-ref="date" id="invoice-issue-date" @error('issue_date') aria-invalid="true" aria-describedby="invoice-issue-date-error" @enderror type="date" dir="ltr"
                           wire:model="issue_date"
                           required
                           class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-1.5 rounded-control bg-canvas text-base lg:text-sm text-text-primary tabular-nums" :disabled="documentBusy || saving"/>
                    @error('issue_date') <span id="invoice-issue-date-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>

                <!-- Due Date -->
                <div class="min-w-0">
                    <label for="invoice-due-date" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('sales.due_date') }} <x-trade-date-hint field="due_date" />
                    </label>
                    <input id="invoice-due-date" @error('due_date') aria-invalid="true" aria-describedby="invoice-due-date-error" @enderror type="date" dir="ltr"
                           wire:model="due_date"
                           class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-1.5 rounded-control bg-canvas text-base lg:text-sm text-text-primary tabular-nums" :disabled="documentBusy || saving"/>
                    @error('due_date') <span id="invoice-due-date-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
            </div>
        </div>
    </div>
</div>

@php
    $defaultWarehouse = $warehouses->firstWhere('id', $warehouse_id);
@endphp
<x-trade-defaults id="invoice-defaults" :warehouse="$defaultWarehouse" :currency="$currency_code"
                  :required="! $defaultWarehouse || $currency_code !== $baseCurrencyCode
                      || $errors->hasAny(['warehouse_id', 'currency_code', 'exchange_rate'])">
    <div class="entry-grid grid grid-cols-12 gap-y-3 gap-x-[min(0.75rem,5%)] @md:grid-cols-2">
        <!-- Warehouse -->
        <div class="col-span-12 @[18rem]:col-span-7 @md:col-span-1">
            <label for="invoice-warehouse-id" class="block text-sm font-semibold text-text-primary mb-1.5">
                {{ __('sales.warehouse') }}
            </label>
            <select x-ref="location" id="invoice-warehouse-id" @error('warehouse_id') aria-invalid="true" aria-describedby="invoice-warehouse-id-error" @enderror wire:model.live="warehouse_id"
                    class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving">
                <option value="">{{ __('sales.select_warehouse') }}</option>
                @foreach ($warehouses as $w)
                    <option value="{{ $w->id }}">{{ $w->displayName() }}</option>
                @endforeach
            </select>
            @error('warehouse_id') <span id="invoice-warehouse-id-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
        </div>

        <!-- Currency -->
        <div class="col-span-12 @[18rem]:col-span-5 @md:col-span-1">
            <label for="invoice-currency-code" class="block text-sm font-semibold text-text-primary mb-1.5">
                {{ __('sales.currency') }} <span class="text-danger">*</span>
            </label>
            <select id="invoice-currency-code" @error('currency_code') aria-invalid="true" aria-describedby="invoice-currency-code-error" @enderror wire:model.live="currency_code"
                    class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving">
                @foreach ($currencies as $curr)
                    <option value="{{ $curr->currency_code }}">{{ $curr->currency_code }}</option>
                @endforeach
            </select>
            @error('currency_code') <span id="invoice-currency-code-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
        </div>

        @if ($currency_code !== $baseCurrencyCode)
            <!-- Exchange Rate -->
            <div class="col-span-12 @md:col-span-2">
                <label for="invoice-exchange-rate" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('sales.exchange_rate') }} <span class="text-danger">*</span>
                </label>
                <input id="invoice-exchange-rate" @error('exchange_rate') aria-invalid="true" aria-describedby="invoice-exchange-rate-error" @enderror type="number" inputmode="decimal"
                       step="0.0000000001"
                       wire:model.lazy="exchange_rate"
                       dir="ltr"
                       required
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary font-mono tabular-nums"  :disabled="documentBusy || saving"/>
                @error('exchange_rate') <span id="invoice-exchange-rate-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>
        @endif
    </div>
</x-trade-defaults>
@include('livewire.partials.sales-currency-review', ['allowEnteredPrices' => $canChangePrice])

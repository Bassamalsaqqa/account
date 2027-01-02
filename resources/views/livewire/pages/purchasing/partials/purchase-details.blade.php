@php
    $hasDrawerErrors = $errors->hasAny([
        'vendor_invoice_number',
        'due_date',
        'document_locale',
        'notes',
    ]);
    $isMoreDetailsOpen = $showMoreDetails || $hasDrawerErrors;
@endphp

<div class="trade-dates grid grid-cols-12 gap-2 items-end" x-data="{ editDates: false }">
    <div class="col-span-12 @[18rem]:col-span-6 min-w-0">
        @if (! $errors->hasAny(['purchase_date', 'due_date']) && $purchase_date !== '')
            <button type="button" class="trade-date-summary" @click="editDates = true; $nextTick(() => $refs.date.focus())"
                    :aria-expanded="editDates" aria-controls="purchase-dates">
                <span>{{ __('purchasing.purchase_date') }} <bdi dir="ltr" x-text="$wire.purchase_date"></bdi></span>
                <x-icon name="edit" class="size-4 shrink-0" />
            </button>
        @endif
        <div id="purchase-dates" class="trade-date-fields" :class="{ 'is-editing': editDates }">
            <div class="grid gap-2">
                <!-- Purchase Date -->
                <div class="min-w-0">
                    <label for="purchase-purchase_date" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('purchasing.purchase_date') }} <span class="text-danger">*</span> <x-trade-date-hint field="purchase_date" />
                    </label>
                    <input x-ref="date" id="purchase-purchase_date" @error('purchase_date') aria-invalid="true" aria-describedby="purchase-purchase_date-error" @enderror type="date" dir="ltr" wire:model="purchase_date" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 bg-canvas rounded-control text-base lg:text-sm text-text-primary" required :disabled="documentBusy || saving"/>
                    @error('purchase_date') <span id="purchase-purchase_date-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>

            </div>
        </div>
    </div>
    <div class="col-span-12 @[18rem]:col-span-6 flex min-w-0 sm:justify-end">
        <button type="button" wire:click="toggleMoreDetails" :disabled="saving || documentBusy" aria-expanded="{{ $isMoreDetailsOpen ? 'true' : 'false' }}" aria-controls="extendedDetailsDrawer" class="w-full sm:w-auto inline-flex items-center justify-center gap-1.5 px-3 min-h-11 lg:min-h-9.5 bg-surface-soft hover:bg-surface-soft/80 text-text-primary rounded-control font-semibold text-sm border border-border-control transition-colors cursor-pointer">
            <x-icon name="tune" class="w-3.5 h-3.5 text-text-secondary" />
            <span>{{ $isMoreDetailsOpen ? __('purchasing.hide_more_details') : __('purchasing.more_details') }}</span>
            <x-icon name="chevron-down" class="w-3.5 h-3.5 text-text-secondary transition-transform duration-200 {{ $isMoreDetailsOpen ? 'rotate-180' : '' }}" />
        </button>
    </div>
</div>

@php
    $defaultWarehouse = $warehouses->firstWhere('id', $warehouse_id);
@endphp
<x-trade-defaults id="purchase-defaults" :warehouse="$defaultWarehouse" :currency="$currency_code"
                  :required="! $defaultWarehouse || $currency_code !== $baseCurrencyCode || $warehouseTypeMismatch || $unavailableWarehouse !== null
                      || $errors->hasAny(['warehouse_id', 'currency_code', 'exchange_rate'])">
    <div class="pt-1">
        <div class="entry-grid grid grid-cols-12 sm:grid-cols-2 {{ $currency_code !== $baseCurrencyCode ? '@xl:grid-cols-3' : '' }} gap-y-3 gap-x-[min(0.75rem,5%)] sm:gap-4">
            <div class="col-span-12 min-[360px]:col-span-7 sm:col-span-1">
                <label for="purchase-warehouse" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.receiving_warehouse') }} <span class="text-danger">*</span>
                </label>
                @php
                    $warehouseHint = null;
                    if ($warehouses->isEmpty()) {
                        $warehouseHint = __($staged ? 'purchasing.no_transit_warehouse' : 'purchasing.no_direct_warehouse');
                    } elseif ($warehouseTypeMismatch) {
                        $warehouseHint = __($staged ? 'purchasing.transit_warehouse_required' : 'purchasing.direct_warehouse_required');
                    } elseif ($unavailableWarehouse !== null) {
                        $warehouseHint = __('purchasing.receiving_warehouse_required');
                    }
                    $warehouseDescription = $errors->has('warehouse_id') ? 'purchase-warehouse-error' : ($warehouseHint !== null ? 'purchase-warehouse-hint' : null);
                @endphp
                <select id="purchase-warehouse" x-ref="location"
                    :aria-describedby="retryAction ? 'purchase-retry' : @js($warehouseDescription)"
                    @if ($warehouseDescription !== null) aria-describedby="{{ $warehouseDescription }}" @endif
                    @error('warehouse_id') aria-invalid="true" @enderror
                    wire:model="warehouse_id" required class="w-full min-h-11 lg:min-h-9.5 px-3 bg-canvas rounded-control text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving || !!retryAction">
                    <option value="" disabled @selected($warehouse_id === null)>{{ __('purchasing.select_warehouse') }}</option>
                    @if ($unavailableWarehouse !== null)
                        <option value="{{ $warehouse_id }}" disabled selected>{{ $unavailableWarehouse }}</option>
                    @endif
                    @foreach($warehouses as $warehouse)
                        <option value="{{ $warehouse->id }}" @selected($warehouse_id === $warehouse->id)>{{ $warehouse->displayName() }}</option>
                    @endforeach
                </select>
                @error('warehouse_id')
                    <span id="purchase-warehouse-error" x-cloak x-show="!retryAction" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span>
                @else
                    @if ($warehouseHint !== null)
                        <span id="purchase-warehouse-hint" role="status" class="text-danger text-xs mt-1 block"
                            x-cloak x-show="!retryAction && $wire.warehouse_id == @js($warehouse_id)">{{ $warehouseHint }}</span>
                    @endif
                @enderror
            </div>

            <div class="col-span-12 min-[360px]:col-span-5 sm:col-span-1">
                <label for="purchase-currency" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.currency') }} <span class="text-danger">*</span>
                </label>
                <select id="purchase-currency" @error('currency_code') aria-invalid="true" aria-describedby="purchase-currency-error" @enderror wire:model.live="currency_code" data-purchase-preview-change dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 bg-canvas rounded-control text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving">
                    @foreach($currencies as $currency)
                        <option value="{{ $currency->currency_code }}">{{ $currency->currency_code }}</option>
                    @endforeach
                </select>
                @error('currency_code') <span id="purchase-currency-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>

            @if ($currency_code !== $baseCurrencyCode)
            <div class="col-span-12 sm:col-span-1">
                <label for="purchase-rate" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.exchange_rate') }} <span class="text-danger">*</span>
                </label>
                <input id="purchase-rate" @error('exchange_rate') aria-invalid="true" aria-describedby="purchase-rate-error" @enderror wire:model="exchange_rate" data-purchase-preview-input inputmode="decimal" dir="ltr" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 bg-canvas rounded-control text-base lg:text-sm font-mono tabular-nums text-text-primary" :disabled="documentBusy || saving"/>
                @error('exchange_rate') <span id="purchase-rate-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>
            @endif
        </div>
    </div>
</x-trade-defaults>

<!-- Collapsible More Details Drawer: Optional Bill #, Due Date & Contextual Metadata -->
<div id="extendedDetailsDrawer" @class([
    'bg-surface-soft p-2 @xl:p-3 rounded-control [&>div]:min-w-0',
    'grid grid-cols-1 @[18rem]:grid-cols-2 @xl:grid-cols-3 gap-2' => $isMoreDetailsOpen,
    'hidden' => ! $isMoreDetailsOpen,
])>
    <div>
        <label for="supplier-number" class="block text-xs font-semibold text-text-secondary mb-1">
            {{ __('purchasing.vendor_invoice_number') }}
        </label>
        <input id="supplier-number" @error('vendor_invoice_number') aria-invalid="true" aria-describedby="supplier-number-error" @enderror wire:model.blur="vendor_invoice_number" maxlength="128" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm font-mono tabular-nums" placeholder="PUR-..." :disabled="documentBusy || saving"/>
        @error('vendor_invoice_number') <span id="supplier-number-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
    </div>

    <div>
        <label for="purchase-due_date" class="block text-xs font-semibold text-text-secondary mb-1">
            {{ __('purchasing.due_date') }} <x-trade-date-hint field="due_date" />
        </label>
        <input id="purchase-due_date" @error('due_date') aria-invalid="true" aria-describedby="purchase-due_date-error" @enderror type="date" dir="ltr" wire:model="due_date" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving"/>
        @error('due_date') <span id="purchase-due_date-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
    </div>

    <div>
        <label for="purchase-locale" class="block text-xs font-semibold text-text-secondary mb-1">
            {{ __('purchasing.document_language') }}
        </label>
        <select id="purchase-locale" wire:model="document_locale" @error('document_locale') aria-invalid="true" aria-describedby="purchase-locale-error" @enderror class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
            @if (in_array($document_locale, ['ar', 'en'], true) && ! $languages->contains('locale', $document_locale))
                <option value="{{ $document_locale }}" disabled>{{ __('purchasing.locale_'.$document_locale) }}</option>
            @endif
            @foreach($languages as $language)
                <option value="{{ $language->locale }}">{{ __('purchasing.locale_'.$language->locale) }}</option>
            @endforeach
        </select>
        @error('document_locale') <span id="purchase-locale-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
    </div>

    <div class="@xl:col-span-full">
        <label for="purchase-notes" class="block text-xs font-semibold text-text-secondary mb-1">
            {{ __('purchasing.notes') }}
        </label>
        <textarea id="purchase-notes" wire:model="notes" @error('notes') aria-invalid="true" aria-describedby="purchase-notes-error" @enderror rows="2" class="block w-full bg-surface rounded-control p-2.5 text-base lg:text-sm" placeholder="{{ __('purchasing.notes') }}" :disabled="documentBusy || saving"></textarea>
        @error('notes') <span id="purchase-notes-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
    </div>
</div>

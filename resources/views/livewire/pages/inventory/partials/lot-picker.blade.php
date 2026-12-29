<label for="inventory-lot" class="mb-1.5 block text-sm font-semibold text-text-primary">{{ $lotLabel }} <span class="text-danger">*</span></label>
<x-select-input id="inventory-lot" wire:model="lot_id" required :aria-describedby="$errors->has('lot_id') ? 'inventory-lot-hint inventory-lot-date inventory-lot-error' : 'inventory-lot-hint inventory-lot-date'" aria-invalid="{{ $errors->has('lot_id') ? 'true' : 'false' }}" ::disabled="documentBusy || saving" class="w-full min-w-0 px-2.5 text-base lg:text-sm text-text-primary focus-visible:outline-2 focus-visible:outline-primary">
    <option value="">{{ __('inventory.select_lot') }}</option>
    @foreach ($availableLots as $lb)
        @php
            $expiry = $lb->lot?->expiry_date?->toDateString();
            $status = match (true) {
                $expiry === null => __('inventory.lot_unknown_expiry'),
                $expiry < $lotReferenceDate->toDateString() => __('inventory.lot_expired_status'),
                $expiry === $lotReferenceDate->toDateString() => ($lotReferenceIsToday ?? true)
                    ? __('inventory.lot_today_status') : __('inventory.lot_on_date_status'),
                default => __('inventory.lot_valid_status'),
            };
        @endphp
        <option value="{{ $lb->lot_id }}">
            {{ $lb->lot?->lot_number ?? __('inventory.lot_prefix').$lb->lot_id }} — @if ($expiry)&#x2066;{{ $expiry }}&#x2069; · @endif{{ $status }} — {{ __('inventory.base_available') }} &#x2066;{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($lb->quantity_base) }}&#x2069; {{ $selectedProduct->baseUnit?->name() }}
        </option>
    @endforeach
</x-select-input>
@error('lot_id') <p role="alert" id="inventory-lot-error" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
<p id="inventory-lot-hint" class="mt-2 text-sm text-text-secondary">{{ $availableLots->isEmpty() ? __('inventory.no_available_lots') : __('inventory.lot_order_hint') }}</p>
<p id="inventory-lot-date" class="mt-1 text-sm text-text-secondary">
    {{ __('stock_workflow.as_of') }} <bdi dir="ltr" class="tabular-nums">{{ $lotReferenceDate->toDateString() }}</bdi>
    @if ($prefix === 'stock-adjustment')
        {{ __('stock_workflow.adjust_lots') }}
        @if ($canBrowseStock)
            <a class="touch-action inline-flex items-center font-semibold text-primary hover:underline" href="{{ route('inventory.expiry', ['product' => $product_id, 'warehouse' => $warehouse_id, 'filter' => 'expired']) }}">{{ __('stock_workflow.expiry') }}</a>
        @endif
    @endif
</p>

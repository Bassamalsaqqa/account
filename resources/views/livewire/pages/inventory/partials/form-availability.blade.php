@if ($stockAvailability !== null)
    <div role="status" class="space-y-1 rounded-control bg-surface-soft p-3 text-sm md:col-span-2">
        <p class="font-semibold">
            {{ __('stock_workflow.on_hand') }}
            <bdi>{{ $warehouses->firstWhere('id', $source_warehouse_id ?? $warehouse_id ?? null)?->name() }}</bdi>
            <bdi dir="ltr" class="ms-1 font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($stockAvailability['quantity']) }}</bdi>
            {{ $stockAvailability['unit'] }}
        </p>
        <x-stock-breakdown :parts="$stockAvailability['packages']" />
    </div>
@endif

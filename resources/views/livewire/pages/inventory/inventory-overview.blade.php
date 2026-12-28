<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl sm:text-2xl font-bold leading-normal text-text-primary">{{ __('stock_workflow.current') }}</h1>
        <div class="flex flex-wrap items-center gap-2 text-sm font-semibold">
            <a id="stock-all-movements" data-restore-focus href="{{ route('inventory.movements') }}"
               class="touch-action inline-flex items-center gap-1.5 rounded-control bg-primary px-3 py-2 text-white hover:bg-primary-hover">
                <x-icon name="receipt" class="h-4 w-4" />
                {{ __('stock_workflow.movements') }}
            </a>
            <a id="stock-all-lots" data-restore-focus href="{{ route('inventory.expiry') }}" class="touch-action inline-flex items-center gap-1.5 rounded-control border border-border-control bg-surface px-3 py-2 hover:bg-surface-soft">
                <x-icon name="expiry" class="h-4 w-4" />
                {{ __('stock_workflow.expiry') }}
            </a>
            @if ($canAdjust && $canViewCost)
                <a id="stock-opening" data-restore-focus class="touch-action inline-flex items-center px-1 hover:underline" href="{{ route('inventory.opening-stock.create') }}">{{ __('inventory.opening_stock') }}</a>
            @endif
            @if ($canAdjust)
                <a id="stock-adjust" data-restore-focus class="touch-action inline-flex items-center px-1 hover:underline" href="{{ route('inventory.adjustments.create') }}">{{ __('stock_workflow.adjust') }}</a>
            @endif
            @if ($canTransfer)
                <a id="stock-transfer" data-restore-focus class="touch-action inline-flex items-center px-1 hover:underline" href="{{ route('inventory.transfers.create') }}">{{ __('stock_workflow.transfer') }}</a>
            @endif
        </div>
    </div>
    <x-refinement-filters :active-count="(int) filled($selectedWarehouseId) + (int) ($stockFilter !== 'all')">
        <x-slot:search>
            <x-text-input type="search" id="inventory-stock-search" dir="auto" wire:model.live.debounce.300ms="search"
                          aria-label="{{ __('inventory.search_products_placeholder') }}" placeholder="{{ __('inventory.search_products_placeholder') }}"
                          class="min-w-0 w-full text-base lg:text-sm" />
        </x-slot:search>
        <x-select-input wire:model.live="selectedWarehouseId" id="inventory-stock-warehouse" aria-label="{{ __('inventory.warehouse') }}" class="min-w-0 w-full">
            <option value="">{{ __('inventory.all_warehouses') }}</option>
            @foreach ($warehouses as $wh)
                <option value="{{ $wh->id }}">{{ $wh->displayName() }}</option>
            @endforeach
        </x-select-input>
        <x-select-input wire:model.live="stockFilter" id="inventory-stock-status" aria-label="{{ __('inventory.stock_status') }}" class="min-w-0 w-full">
            <option value="all">{{ __('sales.all') }}</option>
            <option value="in_stock">{{ __('inventory.in_stock') }}</option>
            <option value="low_stock">{{ __('inventory.low_stock_metric') }}</option>
            <option value="out_of_stock">{{ __('inventory.out_of_stock') }}</option>
        </x-select-input>
        <button type="button" wire:click="resetFilters" wire:loading.attr="disabled" class="touch-action justify-self-start text-sm font-semibold text-primary hover:underline">{{ __('stock_workflow.reset') }}</button>
    </x-refinement-filters>

    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-sm">
                <caption class="sr-only">{{ __('inventory.stock_by_location') }}</caption>
                <thead class="border-b border-border bg-surface-soft text-text-secondary">
                    <tr>
                        <th scope="col" class="text-start">{{ __('inventory.product') }}</th>
                        <th scope="col" class="text-start">{{ __('inventory.warehouse') }}</th>
                        <th scope="col" class="text-end">{{ __('inventory.stock_quantity') }}</th>
                        <th scope="col" class="text-end">{{ __('inventory.actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($stockBalances as $balance)
                        @php($product = $balance->product)
                        <tr wire:key="stock-balance-row-{{ $balance->id }}" data-row-surface>
                            <td class="td-primary text-start">
                                <a id="stock-product-{{ $balance->id }}" data-row-link data-restore-focus href="{{ route('products.show', $product->public_id) }}"
                                   class="touch-action inline-flex max-w-full items-center font-bold text-text-primary hover:text-primary hover:underline lg:max-w-xs">
                                    <span class="truncate" title="{{ $product->displayName() }}">{{ $product->displayName() }}</span>
                                </a>
                                <div class="text-sm text-text-secondary">
                                    <span class="lg:hidden">{{ $balance->warehouse->displayName() }}</span>
                                    @if ($product->sku)
                                        <bdi dir="ltr" class="font-mono text-xs">{{ $product->sku }}</bdi>
                                    @endif
                                </div>
                            </td>
                            <td class="hidden text-start text-text-secondary lg:table-cell">{{ $balance->warehouse->displayName() }}</td>
                            <td class="td-end text-end">
                                <bdi dir="ltr" class="font-mono font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($balance->quantity_base) }}</bdi>
                                {{ $product->baseUnit?->name() }}
                                <x-stock-breakdown :parts="$stockBreakdowns[$balance->id] ?? []" />
                            </td>
                            <td class="table-actions table-actions--inline text-end">
                                <div class="flex flex-wrap justify-end gap-x-4 text-sm font-semibold text-primary">
                                    <a id="stock-movements-{{ $balance->id }}" data-restore-focus class="inline-flex min-h-11 items-center hover:underline lg:min-h-9"
                                       href="{{ route('inventory.movements', ['product' => $product->id, 'warehouse' => $balance->warehouse_id]) }}">
                                        {{ __('stock_workflow.movements') }}
                                        <span class="sr-only">{{ $product->name() }} · {{ $balance->warehouse->name() }}</span>
                                    </a>
                                    @if ($product->track_expiry)
                                        <a id="stock-lots-{{ $balance->id }}" data-restore-focus class="inline-flex min-h-11 items-center hover:underline lg:min-h-9"
                                           href="{{ route('inventory.expiry', ['product' => $product->id, 'warehouse' => $balance->warehouse_id]) }}">
                                            {{ __('stock_workflow.expiry') }}
                                            <span class="sr-only">{{ $product->name() }} · {{ $balance->warehouse->name() }}</span>
                                        </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-center text-text-secondary">{{ __('inventory.no_stock_found') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-border p-3">
            <x-table-pagination :paginator="$stockBalances" />
        </div>
    </x-card>
    @if ($canViewCost)
        <p class="text-sm text-text-secondary">{{ __('stock_workflow.company_value') }}
            <bdi dir="ltr" class="ms-2 font-mono font-semibold tabular-nums text-text-primary">{{ $totalValuation }} {{ $company->base_currency_code }}</bdi>
        </p>
    @endif
</div>

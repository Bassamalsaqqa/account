<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl sm:text-2xl font-bold leading-normal text-text-primary">{{ __('stock_workflow.movements') }}</h1>
        <a href="{{ route('inventory.overview') }}" class="touch-action inline-flex items-center gap-2 text-sm font-semibold text-primary hover:underline">
            <x-icon name="arrow-right" class="h-4 w-4 rtl:rotate-0 ltr:rotate-180" />
            {{ __('stock_workflow.current') }}
        </a>
    </div>
    <p class="text-sm text-text-secondary">{{ __('stock_workflow.movement_hint') }}</p>

    <x-refinement-filters reset-focus="stock-movement-product-filter" filter-targets="productFilter,warehouseFilter,typeFilter,fromDate,toDate"
                          :active-count="(int) filled($productFilter) + (int) filled($warehouseFilter) + (int) filled($typeFilter) + (int) filled($fromDate) + (int) filled($toDate)">
        <x-slot:search>
            @php
                $selectedProduct = $productFilter ? $products->firstWhere('id', (int) $productFilter) : null;
            @endphp
            <label for="stock-movement-product-filter" class="mb-1.5 flex items-center gap-2 font-semibold text-text-primary">
                <x-icon name="search" class="size-5 shrink-0" aria-hidden="true" />
                {{ __('inventory.product') }}
            </label>
            <x-searchable-combobox
                id="stock-movement-product-filter"
                type="product"
                context="inventory"
                wire-model="productFilter"
                :selected-id="$selectedProduct?->id"
                :selected-label="$selectedProduct?->name() ?? ''"
                :options="$products->map(fn ($p) => ['id' => (string) $p->id, 'label' => $p->name(), 'sublabel' => $p->sku])->values()->all()"
                :placeholder="__('inventory.search_products_placeholder')"
                :aria-label="__('inventory.product')"
            />
        </x-slot:search>

        <x-select-input id="stock-movements-warehouse" aria-label="{{ __('inventory.all_warehouses') }}" wire:model.live="warehouseFilter" class="min-w-0 w-full">
            <option value="">{{ __('inventory.all_warehouses') }}</option>
            @foreach ($warehouses as $warehouse)
                <option value="{{ $warehouse->id }}">{{ $warehouse->name() }}</option>
            @endforeach
        </x-select-input>
        <x-select-input id="stock-movements-type" aria-label="{{ __('inventory.all_movement_types') }}" wire:model.live="typeFilter" class="min-w-0 w-full">
            <option value="">{{ __('inventory.all_movement_types') }}</option>
            @foreach ($movementTypes as $type)
                <option value="{{ $type }}">{{ __('inventory.type_'.$type) }}</option>
            @endforeach
        </x-select-input>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 md:col-span-2">
            <label for="stock-movements-from-date" class="grid min-w-0 gap-1 text-sm text-text-secondary">
                {{ __('inventory.date_from') }}
                <x-text-input id="stock-movements-from-date" type="date" wire:model.live="fromDate" dir="ltr" class="min-w-0 w-full tabular-nums"
                              :aria-invalid="$dateErrors->has('fromDate') ? 'true' : null"
                              :aria-describedby="$dateErrors->has('fromDate') ? 'movement-date-error' : null" />
            </label>
            <label for="stock-movements-to-date" class="grid min-w-0 gap-1 text-sm text-text-secondary">
                {{ __('inventory.date_to') }}
                <x-text-input id="stock-movements-to-date" type="date" wire:model.live="toDate" dir="ltr" class="min-w-0 w-full tabular-nums"
                              :aria-invalid="$dateErrors->has('toDate') ? 'true' : null"
                              :aria-describedby="$dateErrors->has('toDate') ? 'movement-date-error' : null" />
            </label>
        </div>
    </x-refinement-filters>

    <x-card padding="p-0">
        <ul class="divide-y divide-border" aria-label="{{ __('stock_workflow.movements') }}">
            @forelse ($movements as $m)
                @php
                    $origin = $origins[$m->id] ?? null;
                    $inbound = $m->isInbound();
                    $typeLabel = match ($m->source_type) {
                        'sales_invoice_void', 'sales_return_void', 'purchase_void', 'purchase_return_void' => __('stock_workflow.'.$m->source_type),
                        default => __('inventory.type_'.$m->movement_type),
                    };
                    $baseUnit = $m->product?->baseUnit?->name();
                    $transfer = $transferWarehouses[$m->inventory_operation_id] ?? [];
                @endphp
                <li wire:key="movement-row-{{ $m->id }}" class="min-w-0 px-3 py-2 text-sm [overflow-wrap:anywhere] sm:px-4">
                    <div data-row-surface class="grid grid-cols-[minmax(0,1fr)_fit-content(48%)] items-center gap-x-3 gap-y-1 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.5fr)_minmax(0,1fr)_minmax(0,1.25fr)]">
                        <div class="min-w-0">
                            @if ($m->product)
                                <a id="movement-product-{{ $m->public_id }}" data-restore-focus @if (!$origin) data-row-link @endif
                                   href="{{ route('products.show', $m->product->public_id) }}"
                                   class="inline-flex min-h-11 items-center font-bold text-text-primary hover:text-primary hover:underline lg:min-h-9">
                                    {{ $m->product->name() }}
                                </a>
                            @else
                                <span>{{ __('stock_workflow.unavailable_product') }}</span>
                            @endif
                            <p class="text-sm text-text-secondary">
                                <bdi dir="ltr" class="tabular-nums">{{ $m->movement_date->toDateString() }}</bdi>
                                @if ($m->warehouse) · {{ $m->warehouse->name() }} @endif
                            </p>
                        </div>
                        <div class="col-start-1 min-w-0 lg:col-start-auto">
                            <span class="font-semibold">{{ $typeLabel }}</span>
                            @if ($m->lot_id)
                                <div class="text-text-secondary">
                                    <bdi dir="ltr" class="font-mono">{{ $m->lot?->lot_number ?? __('inventory.lot_prefix').$m->lot_id }}</bdi>
                                    @if ($m->lot?->expiry_date)
                                        · <bdi dir="ltr" class="tabular-nums">{{ $m->lot->expiry_date->toDateString() }}</bdi>
                                    @else
                                        · {{ __('inventory.lot_unknown_expiry') }}
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div class="col-start-2 row-start-1 min-w-0 text-end lg:col-start-auto lg:row-start-auto">
                            <span class="block text-sm text-text-secondary">{{ __($inbound ? 'stock_workflow.in' : 'stock_workflow.out') }}</span>
                            <bdi dir="ltr" class="font-mono font-bold tabular-nums {{ $inbound ? 'text-success' : 'text-text-primary' }}">{{ $inbound ? '+' : '' }}{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($m->quantity_delta_base) }}</bdi>
                            {{ $baseUnit }}
                        </div>
                        @if ($origin)
                            <a id="movement-source-{{ $m->public_id }}" data-row-link data-restore-focus href="{{ $origin['url'] }}"
                               class="inline-flex min-h-11 min-w-0 flex-wrap items-center justify-end gap-x-1 justify-self-end text-end text-sm font-semibold text-primary hover:underline lg:min-h-9">
                                {{ __('stock_workflow.open_source') }}
                                <bdi dir="ltr" class="tabular-nums">{{ $origin['number'] }}</bdi>
                            </a>
                        @endif
                    </div>
                    <details class="mt-1">
                        <summary class="min-h-11 w-fit cursor-pointer content-center text-sm font-semibold text-primary focus-visible:outline-2 focus-visible:outline-primary lg:min-h-9">
                            {{ __('stock_workflow.details') }}
                            <span class="sr-only">{{ $m->product?->name() }} · {{ $typeLabel }}</span>
                        </summary>
                        <dl class="grid gap-3 border-t border-border py-3 sm:grid-cols-2 lg:grid-cols-3">
                            @if (isset($transfer['transfer_out'], $transfer['transfer_in']))
                                <div>
                                    <dt class="text-text-secondary">{{ __('stock_workflow.from') }}</dt>
                                    <dd>{{ $transfer['transfer_out'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-text-secondary">{{ __('stock_workflow.to') }}</dt>
                                    <dd>{{ $transfer['transfer_in'] }}</dd>
                                </div>
                            @endif
                            @if ($m->unit && $m->unit_id !== $m->product?->base_unit_id && $m->source_quantity !== null)
                                <div>
                                    <dt class="text-text-secondary">{{ __('stock_workflow.entered') }}</dt>
                                    <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($m->source_quantity) }}</bdi> {{ $m->unit->name() }}</dd>
                                </div>
                            @endif
                            @if (isset($movementReasons[$m->id]))
                                <div>
                                    <dt class="text-text-secondary">{{ __('inventory.reason') }}</dt>
                                    <dd><bdi>{{ $movementReasons[$m->id] }}</bdi></dd>
                                </div>
                            @endif
                            <div>
                                <dt class="text-text-secondary">{{ __('inventory.actor') }}</dt>
                                <dd>{{ $m->user?->name ?? __('stock_workflow.system') }}</dd>
                            </div>
                            @if ($canViewCost)
                                @foreach (['unit_cost' => $m->unit_cost_base, 'value_delta' => $m->value_delta_base, 'average_cost_after' => $m->average_cost_after] as $label => $amount)
                                    <div>
                                        <dt class="text-text-secondary">{{ __('inventory.'.$label) }}</dt>
                                        <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($amount) }} {{ $company->base_currency_code }}</bdi></dd>
                                    </div>
                                @endforeach
                            @endif
                        </dl>
                    </details>
                </li>
            @empty
                @if ($dateErrors->isNotEmpty())
                    <li class="p-4 text-sm font-semibold text-danger"><p id="movement-date-error" role="alert">{{ __('stock_workflow.movement_dates') }}</p></li>
                @else
                    <li class="p-6 text-center text-sm text-text-secondary">{{ __('stock_workflow.no_movements') }}</li>
                @endif
            @endforelse
        </ul>
        @if ($dateErrors->isEmpty() && ($movements->count() > 0 || $movements->currentPage() > 1))
            <div class="border-t border-border p-3">
                <x-table-pagination :paginator="$movements" />
            </div>
        @endif
    </x-card>
</div>

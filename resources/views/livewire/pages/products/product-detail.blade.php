<div class="space-y-3">
    @php
        $baseUnit = $product->baseUnit?->name();
        $tabs = [
            'overview' => __('inventory.overview'),
            'warehouses' => __('products.by_warehouse'),
            'movements' => __('products.movements'),
        ];
        if ($product->track_expiry) {
            $tabs['lots'] = __('inventory.lots_and_expiry');
        }
        $tabs += [
            'units' => __('products.packages'),
            'barcodes' => __('inventory.barcodes'),
            'images' => __('inventory.images'),
        ];
        if ($canViewPurchasingCost) {
            $tabs['purchase_history'] = __('purchasing.purchase_price_history');
        }
        $counts = [
            'warehouses' => $warehouseBalances->total(),
            'lots' => $product->track_expiry ? $lots->total() : null,
            'units' => $product->productUnits->count(),
            'barcodes' => $product->barcodes->count(),
            'images' => $product->images->count(),
        ];
    @endphp
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex min-w-0 items-start gap-2">
            <a href="{{ route('products.index') }}#product-{{ $product->public_id }}" aria-label="{{ __('products.title') }}" title="{{ __('products.title') }}"
               wire:ignore.self x-data x-init="if (document.referrer) {
                   const from = new URL(document.referrer);
                   if (from.origin === $el.origin && from.pathname === $el.pathname) $el.search = from.search;
               }"
               class="touch-action shrink-0 bg-surface text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                <x-icon name="arrow-right" class="size-4 ltr:rotate-180" />
            </a>
            <div class="min-w-0 wrap-anywhere">
                <h1 class="text-xl font-bold text-text-primary"><bdi>{{ $product->name() }}</bdi></h1>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-text-secondary">
                    @if (filled($product->sku))
                        <bdi dir="ltr" class="font-mono tabular-nums">{{ $product->sku }}</bdi>
                    @endif
                    <x-badge :variant="$product->active ? 'success' : 'muted'">
                        {{ $product->active ? __('inventory.active') : __('inventory.inactive') }}
                    </x-badge>
                    {{ __('inventory.type_' . $product->product_type) }}
                </div>
            </div>
        </div>
        @if ($canReceiveStock || $canManageProduct)
            <div class="flex flex-wrap items-center gap-2 text-sm">
                @if ($canReceiveStock)
                    <a href="{{ route('purchases.create', ['receiveProduct' => $product->public_id]) }}"
                       class="touch-action bg-primary text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="plus" class="size-4 shrink-0" />
                        {{ __('quick_product.receive_stock') }}
                    </a>
                @endif
                @if ($canManageProduct)
                    <a href="{{ route('products.edit', $product->public_id) }}" class="touch-action bg-surface text-text-primary hover:bg-surface-soft">
                        <x-icon name="edit" class="size-4 shrink-0" />
                        {{ __('inventory.edit_product') }}
                    </a>
                @endif
            </div>
        @endif
    </header>

    <x-card padding="p-3 sm:p-4">
        <dl class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] gap-3 wrap-anywhere text-sm text-text-secondary">
            <div>
                <dt>{{ __('products.stock') }}</dt>
                <dd>
                    @if ($product->track_stock)
                        <bdi dir="ltr" class="font-mono text-2xl font-bold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($stockTotal) }}</bdi>
                        {{ $baseUnit }}
                        <x-stock-breakdown :parts="$stockBreakdown" />
                    @else
                        {{ __('products.not_tracked') }}
                    @endif
                </dd>
            </div>
            <div>
                <dt>{{ __('inventory.suggested_sale_price') }}</dt>
                <dd>
                    @if ($product->default_sale_price_base !== null)
                        <bdi dir="ltr">
                            <span class="font-mono text-xl font-bold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($product->default_sale_price_base) }}</span>
                            {{ $company->base_currency_code }}
                        </bdi>
                    @else
                        —
                    @endif
                </dd>
            </div>
            @if ($canViewCost && $product->track_stock)
                @foreach (['average_cost_base' => __('inventory.average_cost_short'), 'inventory_value_base' => __('inventory.stock_value_short')] as $attribute => $label)
                    <div>
                        <dt>{{ $label }}</dt>
                        <dd>
                            @if ($costState?->{$attribute} !== null)
                                <bdi dir="ltr">
                                    <span class="font-mono text-lg font-semibold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($costState->{$attribute}) }}</span>
                                    {{ $company->base_currency_code }}
                                </bdi>
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                @endforeach
            @endif
        </dl>
    </x-card>

    <div role="tablist" aria-label="{{ __('inventory.product_details') }}"
         @keydown="window.handleTablistKeydown?.($event, $el)"
         class="flex flex-wrap items-center gap-x-2 border-b border-border text-sm font-semibold">
        @foreach ($tabs as $tab => $label)
            <button type="button" role="tab" id="tab-{{ $tab }}" aria-controls="panel-product"
                    aria-selected="{{ $activeTab === $tab ? 'true' : 'false' }}" tabindex="{{ $activeTab === $tab ? '0' : '-1' }}"
                    wire:click="setTab('{{ $tab }}')" wire:key="product-tab-{{ $tab }}"
                    class="min-h-11 min-w-11 cursor-pointer border-b-2 px-2 py-1 wrap-anywhere focus-visible:outline-2 focus-visible:outline-primary lg:min-h-9.5 {{ $activeTab === $tab ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                {{ $label }}
                @isset ($counts[$tab])
                    <bdi dir="ltr" class="text-xs tabular-nums">({{ $counts[$tab] }})</bdi>
                @endisset
            </button>
        @endforeach
    </div>
    <p wire:loading.delay wire:target="setTab" role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>

    @if ($activeTab === 'overview')
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-overview" tabindex="0">
            <x-card padding="p-3 sm:p-4" class="space-y-3 wrap-anywhere">
                <h2 class="text-base font-bold text-text-primary">{{ __('inventory.product_details') }}</h2>
                <dl class="grid grid-cols-1 gap-3 text-sm text-text-secondary sm:grid-cols-2 xl:grid-cols-3">
                    <div>
                        <dt>{{ __('inventory.base_unit') }}</dt>
                        <dd class="font-semibold text-text-primary">{{ $baseUnit ?? '—' }}</dd>
                    </div>
                    @if ($product->track_stock)
                        <div>
                            <dt>{{ __('products.minimum') }}</dt>
                            <dd class="font-semibold text-text-primary">
                                <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($product->minimum_stock_base) }}</bdi>
                                @if ($product->minimum_stock_base !== null) {{ $baseUnit }} @endif
                            </dd>
                        </div>
                        <div>
                            <dt>{{ __('products.track_expiry') }}</dt>
                            <dd class="font-semibold text-text-primary">{{ $product->track_expiry ? __('inventory.yes') : __('inventory.no') }}</dd>
                        </div>
                    @endif
                    @foreach (['name_ar' => $product->name_ar, 'name_en' => $product->name_en, 'category' => $product->category?->name(), 'brand' => $product->brand?->name()] as $field => $value)
                        <div>
                            <dt>{{ __('inventory.' . $field) }}</dt>
                            <dd class="font-semibold text-text-primary"><bdi>{{ $value ?? '—' }}</bdi></dd>
                        </div>
                    @endforeach
                </dl>
                @if ($product->description_ar || $product->description_en)
                    <p class="border-t border-border pt-3 text-sm leading-relaxed text-text-secondary">
                        <bdi>{{ app()->getLocale() === 'en' ? ($product->description_en ?: $product->description_ar) : ($product->description_ar ?: $product->description_en) }}</bdi>
                    </p>
                @endif
            </x-card>
        </div>
    @elseif ($activeTab === 'warehouses')
        <!-- Stock by Warehouse Table -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-warehouses" tabindex="0">
        <x-card padding="p-0">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive w-full text-start text-sm">
                    <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                        <tr>
                            <th class="p-3.5">{{ __('inventory.warehouse') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.current_stock') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.unit') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($warehouseBalances as $bal)
                            <tr wire:key="pdet-wh-{{ $bal->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary p-3.5 font-bold text-text-primary">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="wrap-anywhere">{{ app()->getLocale() === 'en' ? ($bal->warehouse?->name_en ?: $bal->warehouse?->name_ar) : $bal->warehouse?->name_ar }}</span>
                                        @if ($bal->warehouse?->is_default)
                                            <x-badge variant="info">{{ __('inventory.default') }}</x-badge>
                                        @endif
                                    </div>
                                    <div class="lg:hidden font-normal text-xs text-text-secondary mt-0.5">
                                        {{ $baseUnit }}
                                    </div>
                                </td>
                                <td class="td-end p-3.5 text-center font-mono font-bold text-sm tabular-nums text-text-primary">
                                    <div class="inline-flex items-center gap-2">
                                        <span class="max-lg:max-w-[34vw] wrap-anywhere">
                                            <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($bal->quantity_base) }}</bdi>
                                            <x-stock-breakdown :parts="$warehouseBreakdowns[$bal->id]" />
                                        </span>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                                <td class="td-secondary p-3.5 text-center text-text-secondary" data-label="{{ __('inventory.unit') }}">
                                    {{ $baseUnit }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="p-6 text-center text-text-muted">
                                    {{ __('inventory.no_warehouse_stock') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
                <div class="p-4"><x-table-pagination :paginator="$warehouseBalances" /></div>
        </x-card>
        </div>
    @elseif ($activeTab === 'lots')
        <!-- Lots Table -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-lots" tabindex="0">
        <x-card padding="p-0">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive w-full text-start text-sm">
                    <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                        <tr>
                            <th class="p-3.5">{{ __('inventory.lot_number') }}</th>
                            <th class="p-3.5">{{ __('inventory.warehouse') }}</th>
                            <th class="p-3.5">{{ __('inventory.expiry_date') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.days_remaining') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.current_stock') }} ({{ $baseUnit }})</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y border-border">
                        @forelse ($lots as $lb)
                            @php
                                $days = $lb->lot ? $lb->lot->daysUntilExpiry() : null;
                                $isExpired = $lb->lot && $lb->lot->isExpired();
                                $whTitle = app()->getLocale() === 'en' ? ($lb->warehouse?->name_en ?: $lb->warehouse?->name_ar) : $lb->warehouse?->name_ar;
                            @endphp
                            <tr wire:key="pdet-lot-{{ $lb->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary p-3.5 font-mono font-bold text-text-primary">
                                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                                        <bdi dir="ltr" class="wrap-anywhere">{{ $lb->lot?->lot_number ?? __('inventory.lot_prefix') . $lb->lot_id }}</bdi>
                                        <span class="lg:hidden font-sans shrink-0">
                                            @if ($isExpired)<x-badge variant="danger">{{ __('inventory.expired') }}</x-badge>
                                            @elseif ($days !== null && $days <= 30)<x-badge variant="warn">{{ $days }} {{ __('inventory.days') }}</x-badge>@endif
                                        </span>
                                    </div>
                                    <div class="mt-0.5 wrap-anywhere font-sans text-xs font-normal text-text-secondary lg:hidden">
                                        {{ $whTitle }} &middot; <bdi dir="ltr" class="font-mono">{{ $lb->lot?->expiry_date?->toDateString() ?? '—' }}</bdi>
                                    </div>
                                </td>
                                <td class="td-secondary p-3.5 text-text-secondary" data-label="{{ __('inventory.warehouse') }}">
                                    {{ $whTitle }}
                                </td>
                                <td class="td-secondary p-3.5 font-mono text-text-secondary" data-label="{{ __('inventory.expiry_date') }}" dir="ltr">
                                    {{ $lb->lot?->expiry_date?->toDateString() ?? '—' }}
                                </td>
                                <td class="td-secondary p-3.5 text-center" data-label="{{ __('inventory.days_remaining') }}">
                                    @if ($isExpired)
                                        <x-badge variant="danger">{{ __('inventory.expired') }}</x-badge>
                                    @elseif ($days !== null && $days <= 30)
                                        <x-badge variant="warn">{{ $days }} {{ __('inventory.days') }}</x-badge>
                                    @elseif ($days !== null)
                                        <span class="font-mono text-text-secondary">{{ $days }} {{ __('inventory.days') }}</span>
                                    @else
                                        <span class="text-text-muted">—</span>
                                    @endif
                                </td>
                                <td class="td-end p-3.5 text-center font-mono font-bold tabular-nums text-text-primary">
                                    <div class="inline-flex items-center gap-2">
                                        <span class="max-lg:max-w-[30vw] wrap-anywhere"><bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($lb->quantity_base) }}</bdi> <span class="font-sans text-sm lg:hidden">{{ $baseUnit }}</span></span>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="p-6 text-center text-text-muted">
                                    {{ __('inventory.no_lots_with_balance') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
                <div class="p-4"><x-table-pagination :paginator="$lots" /></div>
        </x-card>
        </div>
    @elseif ($activeTab === 'movements')
        <!-- Movements History Table -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-movements" tabindex="0">
        <x-card padding="p-0">
            <p class="border-b border-border px-3 py-2 text-sm leading-relaxed text-text-secondary">
                {{ __('products.movement_hint') }}
                @if ($movementSources)
                    {{ __('products.correction') }}
                @endif
            </p>
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive w-full text-start text-sm">
                    <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                        <tr>
                            <th class="p-3.5">{{ __('inventory.movement_date') }}</th>
                            <th class="p-3.5">{{ __('inventory.movement_type') }}</th>
                            <th class="p-3.5">{{ __('inventory.warehouse') }}</th>
                            <th class="p-3.5 text-center">{{ __('products.change') }} ({{ $baseUnit }})</th>
                            @if ($canViewCost)
                                <th class="p-3.5 text-center">{{ __('inventory.unit_cost') }} <bdi dir="ltr">({{ $company->base_currency_code }})</bdi></th>
                                <th class="p-3.5 text-center">{{ __('inventory.value_delta') }} <bdi dir="ltr">({{ $company->base_currency_code }})</bdi></th>
                            @endif
                            <th class="p-3.5">{{ __('inventory.reason') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($movements as $m)
                            @php
                                $whName = app()->getLocale() === 'en' ? ($m->warehouse?->name_en ?: $m->warehouse?->name_ar) : $m->warehouse?->name_ar;
                                $isVoid = in_array($m->source_type, ['sales_invoice_void', 'sales_return_void', 'purchase_void', 'purchase_return_void'], true);
                                $movementLabel = $isVoid ? __('products.' . $m->source_type) : __('inventory.type_' . $m->movement_type);
                            @endphp
                            <tr wire:key="pdet-mov-{{ $m->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-secondary p-3.5 font-mono text-text-secondary" data-label="{{ __('inventory.movement_date') }}" dir="ltr">
                                    {{ $m->movement_date->toDateString() }}
                                </td>
                                <td class="td-primary p-3.5">
                                    @if (isset($movementSources[$m->id]))
                                        <a href="{{ $movementSources[$m->id]['url'] }}" data-row-link
                                           class="touch-action text-primary underline! underline-offset-4 hover:text-primary-hover focus-visible:ring-2 focus-visible:ring-primary">
                                            {{ $movementLabel }}
                                            <span class="sr-only">{{ __('products.source') }}</span>
                                            <bdi dir="ltr" class="tabular-nums">{{ $movementSources[$m->id]['number'] }}</bdi>
                                        </a>
                                    @else
                                        <span class="font-semibold">{{ $movementLabel }}</span>
                                    @endif
                                    <div class="mt-0.5 wrap-anywhere text-xs font-normal text-text-secondary lg:hidden">
                                        <bdi dir="ltr" class="font-mono tabular-nums">{{ $m->movement_date->toDateString() }}</bdi>@if($whName) &middot; {{ $whName }}@endif
                                    </div>
                                </td>
                                <td class="td-secondary p-3.5 text-text-secondary" data-label="{{ __('inventory.warehouse') }}">
                                    {{ $whName }}
                                </td>
                                <td class="td-end p-3.5 text-center font-mono font-bold tabular-nums {{ $m->isInbound() ? 'text-success' : 'text-danger' }}">
                                    <div class="inline-flex items-center gap-2">
                                        <span class="max-lg:max-w-[30vw] wrap-anywhere">
                                            <bdi dir="ltr">{{ $m->isInbound() ? '+' : '' }}{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($m->quantity_delta_base) }}</bdi>
                                            <span class="font-sans text-sm font-normal text-text-secondary lg:hidden">{{ $baseUnit }}</span>
                                        </span>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                                @if ($canViewCost)
                                    <td class="td-secondary p-3.5 text-center font-mono tabular-nums text-text-secondary" data-label="{{ __('inventory.unit_cost') }} ({{ $company->base_currency_code }})">
                                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($m->unit_cost_base) }}</bdi>
                                    </td>
                                    <td class="td-secondary p-3.5 text-center font-mono font-bold tabular-nums text-text-primary" data-label="{{ __('inventory.value_delta') }} ({{ $company->base_currency_code }})">
                                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($m->value_delta_base) }}</bdi>
                                    </td>
                                @endif
                                <td class="td-secondary p-3.5 text-text-muted lg:truncate lg:max-w-xs" data-label="{{ __('inventory.reason') }}" title="{{ $movementReasons[$m->id] ?? '' }}">
                                    <bdi>{{ $movementReasons[$m->id] ?? '—' }}</bdi>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $canViewCost ? 7 : 5 }}" class="p-6 text-center text-text-muted">
                                    {{ __('inventory.no_movements_recorded') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
                <div class="p-4"><x-table-pagination :paginator="$movements" /></div>
        </x-card>
        </div>
    @elseif ($activeTab === 'units')
        <!-- Units Tab -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-units" tabindex="0">
        <x-card padding="p-0">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive w-full text-start text-sm">
                    <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                        <tr>
                            <th class="p-3.5">{{ __('inventory.unit') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.conversion_factor_to_base') }}</th>
                            <th class="p-3.5 text-center">{{ __('products.unit_type') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.default_sale_unit') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.default_purchase_unit') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.filter_status') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($product->productUnits as $pu)
                            <tr wire:key="pdet-unit-{{ $pu->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary p-3.5 font-bold text-text-primary">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="wrap-anywhere">{{ $pu->unit?->name() }} <bdi dir="ltr">({{ $pu->unit?->code }})</bdi></span>
                                        <span class="lg:hidden shrink-0">
                                            @if ($pu->is_base)<x-badge variant="info">{{ __('inventory.base_unit') }}</x-badge>@endif
                                        </span>
                                    </div>
                                    <div class="lg:hidden font-normal text-xs text-text-secondary mt-0.5">
                                        &times;<bdi dir="ltr" class="font-mono">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($pu->conversion_to_base) }}</bdi>
                                    </div>
                                </td>
                                <td class="td-secondary p-3.5 text-center font-mono font-bold" data-label="{{ __('inventory.conversion_factor_to_base') }}" dir="ltr">
                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($pu->conversion_to_base) }}
                                </td>
                                <td class="td-secondary p-3.5 text-center" data-label="{{ __('products.unit_type') }}">
                                    @if ($pu->is_base)
                                        <x-badge variant="info">{{ __('inventory.base_unit') }}</x-badge>
                                    @else
                                        <x-badge variant="muted">{{ __('inventory.sub_unit') }}</x-badge>
                                    @endif
                                </td>
                                <td class="td-secondary p-3.5 text-center" data-label="{{ __('inventory.default_sale_unit') }}">
                                    @if ($pu->is_default_sale)
                                        <span class="font-semibold">{{ __('inventory.yes') }}</span>
                                    @else
                                        <span class="text-text-secondary">{{ __('inventory.no') }}</span>
                                    @endif
                                </td>
                                <td class="td-secondary p-3.5 text-center" data-label="{{ __('inventory.default_purchase_unit') }}">
                                    @if ($pu->is_default_purchase)
                                        <span class="font-semibold">{{ __('inventory.yes') }}</span>
                                    @else
                                        <span class="text-text-secondary">{{ __('inventory.no') }}</span>
                                    @endif
                                </td>
                                <td class="td-end p-3.5 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        @if ($pu->active)
                                            <x-badge variant="success">{{ __('inventory.active') }}</x-badge>
                                        @else
                                            <x-badge variant="muted">{{ __('inventory.inactive') }}</x-badge>
                                        @endif
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="p-6 text-center text-text-muted">
                                    {{ __('inventory.no_units_registered') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        </div>
    @elseif ($activeTab === 'barcodes')
        <!-- Barcodes Tab -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-barcodes" tabindex="0">
        <x-card padding="p-0">
            @if ($product->barcodes->isNotEmpty() && auth()->user()?->hasPermissionTo('inventory.barcode_labels.print') && auth()->user()?->hasAnyPermission(['inventory.stock.view', 'inventory.product.manage']))
                <div class="flex flex-wrap items-center justify-between gap-2 p-3.5 border-b border-border bg-surface-soft">
                    <span class="text-xs font-bold text-text-secondary">{{ __('inventory.barcodes') }}</span>
                    <a href="{{ route('labels.index', ['search' => $product->sku ?? ($product->barcodes->first()?->barcode ?? '')]) }}"
                       class="touch-action inline-flex items-center gap-1.5 px-3 py-1.5 rounded-control border border-border bg-surface text-xs font-bold text-text-secondary hover:text-text-primary hover:bg-surface transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="printer" class="w-3.5 h-3.5 text-primary" />
                        <span>{{ __('release_b1_workflow.print_barcode_labels') }}</span>
                    </a>
                </div>
            @endif
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive w-full text-start text-sm">
                    <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                        <tr>
                            <th class="p-3.5">{{ __('inventory.barcode') }}</th>
                            <th class="p-3.5">{{ __('inventory.barcode_type') }}</th>
                            <th class="p-3.5">{{ __('inventory.associated_unit') }}</th>
                            <th class="p-3.5 text-center">{{ __('inventory.primary') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($product->barcodes as $bc)
                            <tr wire:key="pdet-bc-{{ $bc->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary p-3.5 font-mono font-bold text-text-primary">
                                    <bdi dir="ltr" class="wrap-anywhere tabular-nums">{{ $bc->barcode }}</bdi>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5">
                                        {{ $bc->type }} &middot; {{ $bc->unit?->name() ?? $baseUnit ?? '—' }}
                                    </div>
                                </td>
                                <td class="td-secondary p-3.5 font-mono text-text-secondary" data-label="{{ __('inventory.barcode_type') }}" dir="ltr">
                                    {{ $bc->type }}
                                </td>
                                <td class="td-secondary p-3.5 text-text-secondary" data-label="{{ __('inventory.associated_unit') }}">
                                    {{ $bc->unit?->name() ?? $baseUnit ?? '—' }}
                                </td>
                                <td class="td-end p-3.5 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        @if ($bc->is_primary)
                                            <x-badge variant="success">{{ __('inventory.primary') }}</x-badge>
                                        @else
                                            <span class="text-text-muted">—</span>
                                        @endif
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="p-6 text-center text-text-muted">
                                    {{ __('inventory.no_barcodes_registered') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        </div>
    @elseif ($activeTab === 'images')
        <!-- Images Tab -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-images" tabindex="0">
        <x-card padding="p-6">
            @if ($product->images->isNotEmpty())
                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-4">
                    @foreach ($product->images as $img)
                        <div class="rounded-control border border-border overflow-hidden bg-surface-soft space-y-2 p-2">
                            <div class="aspect-square rounded-control overflow-hidden bg-surface relative">
                                <img src="{{ asset('storage/' . $img->path) }}" alt="{{ (app()->getLocale() === 'en' ? ($img->alt_en ?: $img->alt_ar) : $img->alt_ar) ?? $product->name() }}" class="w-full h-full object-cover" />
                                @if ($img->is_primary)
                                    <div class="absolute end-1.5 top-1.5">
                                        <x-badge variant="success">{{ __('inventory.primary') }}</x-badge>
                                    </div>
                                @endif
                            </div>
                            <div class="text-xs text-text-muted truncate">
                                {{ $img->width }}x{{ $img->height }} • {{ round($img->file_size / 1024) }} KB
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="p-12 text-center text-text-muted">
                    <x-icon name="box" class="w-12 h-12 mx-auto mb-3 text-text-muted/40" />
                    <p class="text-xs">{{ __('inventory.no_images_for_product') }}</p>
                </div>
            @endif
        </x-card>
        </div>
    @elseif ($activeTab === 'purchase_history' && $canViewPurchasingCost)
        <!-- Purchase Price History Tab -->
        <div role="tabpanel" id="panel-product" aria-labelledby="tab-purchase_history" tabindex="0">
        <div class="space-y-6">
            <!-- Commercial Comparison Metric Explanatory Banner -->
            <div class="p-3.5 bg-surface-soft border border-border rounded-card text-xs text-text-secondary flex items-start gap-2.5">
                <span class="text-primary font-bold mt-0.5" aria-hidden="true">ℹ</span>
                <div>
                    <span class="font-bold text-text-primary block mb-0.5">{{ __('purchasing.net_commercial_price_per_base_unit') }}</span>
                    <span>{{ __('purchasing.commercial_price_metric_explanation') }}</span>
                </div>
            </div>

            <x-card padding="p-0" class="overflow-hidden">
                <div class="p-4 border-b border-border flex items-center justify-between gap-3">
                    <h3 class="text-sm font-extrabold text-text-primary">{{ __('purchasing.purchase_price_history') }}</h3>
                </div>

                @if ($purchaseHistory->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive w-full text-sm">
                            <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                                <tr>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_number') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_date') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.vendor') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.unit') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.quantity') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.raw_unit_cost') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.discount') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.net_commercial_price_per_base_unit') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($purchaseHistory as $histIdx => $item)
                                    <tr wire:key="pdet-hist-{{ $histIdx }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-canvas transition-colors">
                                        <td class="td-secondary py-3 px-4 font-mono font-bold whitespace-nowrap" data-label="{{ __('purchasing.purchase_number') }}">
                                            @if ($canViewPurchases)
                                                <a href="{{ route('purchases.show', $item->purchase_public_id) }}" class="touch-action text-primary hover:underline">
                                                    {{ $item->purchase_number }}
                                                </a>
                                            @else
                                                <span class="text-text-secondary">{{ $item->purchase_number }}</span>
                                            @endif
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-text-secondary whitespace-nowrap font-mono" data-label="{{ __('purchasing.purchase_date') }}" dir="ltr">
                                            {{ $item->purchase_date }}
                                        </td>
                                        <td class="td-primary py-3 px-4 font-bold text-text-primary">
                                            <div class="truncate">
                                                @if ($item->vendor_public_id && $canViewVendors)
                                                    <a href="{{ route('vendors.show', $item->vendor_public_id) }}" class="touch-action text-primary hover:underline">
                                                        {{ $item->vendor_name }}
                                                    </a>
                                                @else
                                                    {{ $item->vendor_name }}
                                                @endif
                                            </div>
                                            @if ($item->vendor_code)
                                                <span class="hidden lg:block text-xs text-text-muted font-mono">{{ $item->vendor_code }}</span>
                                            @endif
                                            <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                                <bdi dir="ltr" class="font-mono">{{ $item->purchase_number }}</bdi> &middot; <bdi dir="ltr" class="font-mono">{{ $item->purchase_date }}</bdi> &middot; {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity(strpos($item->quantity, '.') !== false ? rtrim(rtrim($item->quantity, '0'), '.') : $item->quantity) }} {{ $item->unit_name }}
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-text-secondary whitespace-nowrap" data-label="{{ __('purchasing.unit') }}">
                                            {{ $item->unit_name }}
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono" data-label="{{ __('purchasing.quantity') }}" dir="ltr">
                                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity(strpos($item->quantity, '.') !== false ? rtrim(rtrim($item->quantity, '0'), '.') : $item->quantity) }}
                                        </td>
                                        <td class="td-end py-3 px-4 text-end font-mono font-bold">
                                            <div class="inline-flex items-center gap-2">
                                                <bdi dir="ltr" class="max-lg:max-w-[32vw] wrap-anywhere tabular-nums">
                                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney(strpos($item->unit_cost, '.') !== false ? rtrim(rtrim($item->unit_cost, '0'), '.') : $item->unit_cost) }}
                                                    <span class="text-xs font-normal text-text-muted">{{ $item->currency_code }}</span>
                                                </bdi>
                                                <x-row-details-toggle />
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono whitespace-nowrap" data-label="{{ __('purchasing.discount') }}" dir="ltr">
                                            @if ($item->discount_type && $item->discount_type !== 'none')
                                                <span class="text-danger">
                                                    {{ $item->discount_type === 'percent' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($item->discount_value) : \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($item->discount_value) }}
                                                    {{ $item->discount_type === 'percent' ? '%' : $item->currency_code }}
                                                </span>
                                            @else
                                                <span class="text-text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono font-bold text-primary whitespace-nowrap" data-label="{{ __('purchasing.net_commercial_price_per_base_unit') }}" dir="ltr">
                                            @if ($item->net_commercial_price_per_base_unit !== null)
                                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($item->net_commercial_price_per_base_unit) }}
                                                <span class="text-xs font-normal text-text-muted">{{ $item->base_currency_code }}</span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="p-4"><x-table-pagination :paginator="$purchaseHistory" /></div>
                @else
                    <div class="p-8 text-center text-text-muted">
                        <p class="text-xs">{{ __('purchasing.no_price_history') }}</p>
                    </div>
                @endif
            </x-card>
        </div>
        </div>
    @endif
</div>

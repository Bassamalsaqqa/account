<div class="space-y-3">
    <x-page-heading :title="__('products.title')" class="flex-row! flex-wrap items-center justify-between gap-2!">
        @php
            $productPageActor = auth()->user();
            $canBrowseCatalogs = $productPageActor?->can('catalogs.view') && $productPageActor?->hasAnyPermission(['inventory.stock.view', 'inventory.product.manage']);
        @endphp
        @if ($canManageProduct)
            <a href="{{ route('products.create') }}" class="touch-action bg-primary text-sm text-white hover:bg-primary-hover">
                <x-icon name="plus" class="size-4 shrink-0" />
                {{ __('products.add') }}
            </a>
        @endif
        @if ($canManageProduct || $canBrowseCatalogs || $canPrintLabels)
            <details class="group text-sm" @keydown.escape="$el.open = false; $refs.tools.focus()" x-data>
                <summary x-ref="tools" class="touch-action cursor-pointer list-none bg-surface text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                    {{ __('products.tools') }}
                    <x-icon name="chevron-down" class="size-4 shrink-0 group-open:rotate-180" />
                </summary>
                <div class="mt-2 flex flex-wrap gap-2">
                    @if ($canBrowseCatalogs)
                        <a href="{{ route('catalogs.index') }}" class="touch-action bg-surface text-text-secondary hover:bg-surface-soft">
                            {{ __('catalogs.catalogs') }}
                        </a>
                    @endif
                    @if ($canPrintLabels)
                        <a href="{{ route('labels.index') }}" class="touch-action bg-surface text-text-secondary hover:bg-surface-soft">
                            {{ __('products.labels') }}
                        </a>
                    @endif
                    @if ($canManageProduct)
                        <a href="{{ route('brands.index') }}" class="touch-action bg-surface text-text-secondary hover:bg-surface-soft">
                            {{ __('inventory.brands') }}
                        </a>
                    @endif
                </div>
            </details>
        @endif
    </x-page-heading>

    <x-refinement-filters :active-count="(int) filled($categoryFilter) + (int) filled($brandFilter) + (int) $lowStockOnly + (int) $expiryOnly"
                          class="max-[25rem]:[&>div:first-child]:flex max-[25rem]:[&>div:first-child]:flex-wrap max-[25rem]:[&>div:first-child>div:first-child]:basis-full max-[25rem]:[&>div:first-child>div:last-child]:flex-wrap">
        <x-slot:search>
            <div data-entry-start="first" class="flex min-w-0 items-center rounded-control border border-border-control bg-surface focus-within:border-primary focus-within:ring-1 focus-within:ring-primary">
                <input id="products-search" aria-label="{{ __('inventory.search_products_placeholder') }}" type="search"
                       wire:model.live.debounce.300ms="search" placeholder="{{ __('products.search') }}"
                       class="min-h-11 w-full min-w-0 rounded-control border-0 bg-transparent px-3 text-base text-text-primary outline-hidden focus:ring-0 lg:min-h-9.5 lg:text-sm" />
                <x-camera-scanner :compact="true" button-class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 inline-flex items-center justify-center rounded-control text-primary hover:bg-surface-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" />
            </div>
        </x-slot:search>
        <x-slot:statuses>
            @foreach (['all' => __('inventory.filter_all_status'), 'active' => __('inventory.active'), 'inactive' => __('inventory.inactive')] as $status => $label)
                <button type="button" wire:click="$set('statusFilter', '{{ $status }}')" wire:loading.attr="disabled" wire:target="statusFilter"
                        aria-pressed="{{ $statusFilter === $status ? 'true' : 'false' }}"
                        class="touch-action shrink-0 text-sm {{ $statusFilter === $status ? 'border-primary! bg-primary-50 text-primary' : 'bg-surface text-text-secondary hover:bg-surface-soft' }}">
                    {{ $label }}
                </button>
            @endforeach
        </x-slot:statuses>
        <x-select-input id="products-category-filter" wire:model.live="categoryFilter" :aria-label="__('inventory.category')" class="w-full">
            <option value="">{{ __('inventory.filter_category') }}</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}">{{ $category->name() }}</option>
            @endforeach
        </x-select-input>
        <x-select-input id="products-brand-filter" wire:model.live="brandFilter" :aria-label="__('inventory.brand')" class="w-full">
            <option value="">{{ __('inventory.filter_brand') }}</option>
            @foreach ($brands as $brand)
                <option value="{{ $brand->id }}">{{ $brand->name() }}@if (! $brand->active) ({{ __('inventory.inactive') }})@endif</option>
            @endforeach
        </x-select-input>
        <label for="products-low-stock-only" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm text-text-secondary lg:min-h-9.5">
            <input id="products-low-stock-only" type="checkbox" wire:model.live="lowStockOnly" class="size-4 rounded border-border-control text-primary" />
            {{ __('inventory.filter_low_stock') }}
        </label>
        <label for="products-expiry-only" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm text-text-secondary lg:min-h-9.5">
            <input id="products-expiry-only" type="checkbox" wire:model.live="expiryOnly" class="size-4 rounded border-border-control text-primary" />
            {{ __('inventory.filter_expiry') }}
        </label>
    </x-refinement-filters>
    @error('cameraBarcode') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
    @if (filled($cameraBarcode))
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span class="min-w-0 wrap-anywhere">{{ __('camera.filtered_by_barcode') }} <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ $cameraBarcode }}</bdi></span>
            <button wire:loading.attr="disabled" type="button" wire:click="clearCameraBarcode" class="touch-action bg-surface text-primary hover:bg-surface-soft">
                {{ __('camera.clear_filter') }}
            </button>
        </div>
    @endif
    <p wire:loading.delay role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>

    @php
        $hasRowActions = $canManageProduct || $canPrintLabels;
    @endphp
    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table role="table" class="data-table table-products w-full text-start text-sm">
                <thead role="rowgroup" class="bg-surface-soft border-b border-border text-text-secondary font-bold select-none">
                    <tr role="row">
                        <th scope="col" role="columnheader" class="p-3.5">{{ __('inventory.product') }}</th>
                        <th scope="col" role="columnheader" class="lg:hidden">{{ __('refinement_lists.show_details') }}</th>
                        <th scope="col" role="columnheader" class="p-3.5">{{ __('inventory.category') }}</th>
                        <th scope="col" role="columnheader" class="p-3.5">{{ __('inventory.base_unit') }}</th>
                        <th scope="col" role="columnheader" class="p-3.5 text-center">{{ __('products.stock') }}</th>
                        @if ($canViewCost)
                            <th scope="col" role="columnheader" class="p-3.5 text-center"><abbr title="{{ __('inventory.moving_average_cost') }}" class="no-underline">{{ __('inventory.average_cost_short') }}</abbr></th>
                            <th scope="col" role="columnheader" class="p-3.5 text-center">{{ __('inventory.stock_value_short') }}</th>
                        @endif
                        <th scope="col" role="columnheader" class="p-3.5 text-center">{{ __('inventory.filter_status') }}</th>
                        @if ($hasRowActions)
                            <th scope="col" role="columnheader" class="p-3.5 text-end">{{ __('refinement_lists.actions') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody role="rowgroup" class="divide-y divide-border">
                    @forelse ($products as $product)
                        @php
                            $low = $product->track_stock && $product->minimum_stock_base !== null
                                && \Brick\Math\BigDecimal::of($product->stock_quantity)->isLessThanOrEqualTo($product->minimum_stock_base);
                        @endphp
                        <tr role="row" id="product-{{ $product->public_id }}" wire:key="product-{{ $product->id }}" class="product-catalog-row scroll-mt-20 hover:bg-surface-soft/60 transition-colors"
                            x-data="{ expanded: false }" :data-expanded="expanded.toString()">
                            <!-- Product Name & Thumbnail -->
                            <td role="cell" class="table-primary product-row-name p-3.5">
                                <div class="flex items-center gap-3">
                                    @if ($product->primaryImage)
                                        <img loading="lazy" decoding="async" width="40" height="40" src="{{ asset('storage/' . $product->primaryImage->thumbnail_path) }}"
                                             alt="" class="size-10 shrink-0 rounded-control object-cover" />
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <a href="{{ route('products.show', $product->public_id) }}" data-row-link
                                           title="{{ $product->name() }}" class="touch-action min-w-0 font-bold text-text-primary hover:text-primary focus-visible:ring-2 focus-visible:ring-primary">
                                            <bdi>{{ $product->name() }}</bdi>
                                        </a>
                                        <div class="table-cell-secondary text-xs text-text-muted">
                                            @if (filled($product->sku))
                                                <bdi dir="ltr" class="font-mono tabular-nums">{{ $product->sku }}</bdi>
                                            @endif
                                            @if (filled($product->name_ar) && filled($product->name_en) && $product->name_ar !== $product->name_en)
                                                <bdi class="hidden lg:inline">{{ app()->getLocale() === 'en' ? $product->name_ar : $product->name_en }}</bdi>
                                            @endif
                                            @if ($product->default_sale_price_base !== null)
                                                <span class="min-w-0 wrap-anywhere text-sm text-text-secondary">
                                                    {{ __('products.sale') }}
                                                    <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($product->default_sale_price_base) }} {{ $company->base_currency_code }}</bdi>
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>

                            <td role="cell" class="product-row-toggle lg:hidden">
                                <x-row-details-toggle :details-id="'product-category-' . $product->id . ' product-unit-' . $product->id
                                    . ($hasRowActions ? ' product-actions-' . $product->id : '')
                                    . ($canViewCost ? ' product-cost-' . $product->id . ' product-valuation-' . $product->id : '')" />
                            </td>

                            <!-- Category -->
                            <td role="cell" id="product-category-{{ $product->id }}" class="product-row-detail p-3.5 text-text-secondary">
                                <span class="product-row-detail-label lg:hidden">{{ __('inventory.category') }}</span>
                                {{ $product->category?->name() ?? '—' }}
                            </td>

                            <!-- Base Unit -->
                            <td role="cell" id="product-unit-{{ $product->id }}" class="product-row-detail product-row-unit p-3.5 text-text-secondary">
                                <span class="product-row-detail-label lg:hidden">{{ __('inventory.base_unit') }}</span>
                                {{ $product->baseUnit?->name() ?? '—' }}
                            </td>

                            <!-- Stock -->
                            <td role="cell" class="product-row-stock p-3.5 text-center">
                                @if ($product->track_stock)
                                    <span class="product-row-stock-unit hidden text-xs text-text-secondary">{{ __('products.stock') }}</span>
                                    <bdi dir="ltr" class="font-mono font-bold tabular-nums {{ $low ? 'text-danger' : 'text-text-primary' }}">
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($product->stock_quantity) }}
                                    </bdi>
                                    <span class="product-row-stock-unit hidden text-xs text-text-muted">{{ $product->baseUnit?->name() }}</span>
                                @else
                                    <span class="text-xs text-text-secondary">{{ __('products.not_tracked') }}</span>
                                @endif
                            </td>

                            <!-- Cost & Valuation (Gated server-side) -->
                            @if ($canViewCost)
                                <td role="cell" id="product-cost-{{ $product->id }}" class="product-row-detail p-3.5 text-center font-mono tabular-nums text-text-secondary">
                                    <span class="product-row-detail-label lg:hidden">{{ __('inventory.moving_average_cost') }}</span>
                                    <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($product->costState?->average_cost_base) }}</bdi>
                                    @if ($product->costState?->average_cost_base !== null)
                                        <bdi dir="ltr" class="text-xs text-text-muted">{{ $company->base_currency_code }}</bdi>
                                    @endif
                                </td>
                                <td role="cell" id="product-valuation-{{ $product->id }}" class="product-row-detail p-3.5 text-center font-mono font-bold tabular-nums text-text-primary">
                                    <span class="product-row-detail-label lg:hidden">{{ __('inventory.inventory_value') }}</span>
                                    <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($product->costState?->inventory_value_base) }}</bdi>
                                    @if ($product->costState?->inventory_value_base !== null)
                                        <bdi dir="ltr" class="text-xs text-text-muted">{{ $company->base_currency_code }}</bdi>
                                    @endif
                                </td>
                            @endif

                            <!-- Status & Badges -->
                            <td role="cell" class="product-row-status p-3.5 text-center">
                                <div class="table-status max-w-full flex-wrap! wrap-anywhere">
                                    @if ($product->active)
                                        <x-badge variant="success">{{ __('inventory.active') }}</x-badge>
                                    @else
                                        <x-badge>{{ __('inventory.inactive') }}</x-badge>
                                    @endif
                                    @if ($low)
                                        <x-badge variant="warn">{{ __('products.low') }}</x-badge>
                                    @endif
                                    @if ($product->track_expiry)
                                        <span class="hidden lg:inline-flex"><x-badge variant="muted">{{ __('inventory.expiry_date') }}</x-badge></span>
                                    @endif
                                </div>
                            </td>

                            @if ($hasRowActions)
                                <td role="cell" id="product-actions-{{ $product->id }}" class="product-row-detail table-actions p-3.5 text-end">
                                    <div class="row-action-group justify-end" role="group" aria-label="{{ __('refinement_lists.actions') }}">
                                        @if ($product->active && $canPrintLabels)
                                            <x-row-action :href="route('labels.index', ['search' => mb_substr((string) ($product->sku ?: $product->name()), 0, 120)])" :label="__('refinement_lists.barcode_labels')" icon="barcode" />
                                        @endif
                                        @if ($canManageProduct)
                                            <x-row-action :href="route('products.edit', $product->public_id)" :label="__('inventory.edit_product')" icon="edit" tone="primary" />
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr role="row">
                            <td role="cell" colspan="{{ 6 + (int) $hasRowActions + ($canViewCost ? 2 : 0) }}" class="p-8 text-center text-text-muted">
                                <p>{{ __('inventory.no_products_found') }}</p>
                                @if (filled($search) || filled($cameraBarcode) || $categoryFilter || $brandFilter || $lowStockOnly || $expiryOnly || $statusFilter !== 'all')
                                    <a href="{{ route('products.index') }}" class="touch-action mt-2 text-sm text-primary hover:bg-surface-soft">{{ __('camera.clear_filter') }}</a>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($products->count() > 0 || $products->currentPage() > 1)
            <div class="p-4 border-t border-border">
                <x-table-pagination :paginator="$products" />
            </div>
        @endif
    </x-card>
</div>

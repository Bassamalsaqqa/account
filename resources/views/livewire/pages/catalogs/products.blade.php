@php
    $selected = array_flip(array_column($items, 'product_id'));
    $atLimit = count($items) >= \App\Services\Catalogs\CatalogService::MAX_ITEMS;
@endphp
<div class="grid min-w-0 items-start gap-4 {{ $canManage ? 'xl:grid-cols-[minmax(18rem,2fr)_minmax(0,3fr)]' : '' }}">
    @if($canManage)
        <x-card class="min-w-0 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-x-2">
                <h2 class="text-lg font-bold">{{ __('catalog_workflow.choose_products') }}</h2>
                <a href="#selected-products" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline">
                    {{ __('catalogs.selected_products') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ count($items) }}</bdi>
                </a>
            </div>
            @include('livewire.pages.catalogs.search', ['searchId' => 'catalog-product-search', 'field' => 'productSearch', 'hint' => __('catalog_workflow.product_search')])
            @if($atLimit)
                <p role="status" class="text-sm text-warning">{{ __('catalogs.product_limit_reached') }}</p>
            @endif
            <ul class="max-h-[min(44dvh,30rem)] divide-y divide-border overflow-y-auto" wire:loading.class="opacity-60" wire:target="productSearch">
                @forelse($availableProducts as $product)
                    @php($added = isset($selected[$product->id]))
                    <li class="flex flex-wrap items-center gap-2 py-2 pe-1" wire:key="catalog-avail-{{ $product->id }}">
                        <div class="min-w-0 flex-1 basis-28 wrap-anywhere">
                            <bdi class="font-semibold">{{ $product->name() }}</bdi>
                            <div class="flex flex-wrap gap-x-3 text-sm text-text-secondary">
                                <bdi>{{ $product->baseUnit?->name() }}</bdi>
                                <bdi dir="ltr" class="font-mono tabular-nums">{{ $product->sku }}</bdi>
                            </div>
                        </div>
                        @if($added)
                            <a href="#catalog-item-{{ $product->id }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-semibold text-success hover:underline">
                                <x-icon name="check-circle" aria-hidden="true" class="size-4" /> {{ __('catalog_workflow.added') }}
                                <span class="sr-only">{{ $product->name() }}</span>
                            </a>
                        @else
                            <x-secondary-button wire:click="addProduct({{ $product->id }})" wire:loading.attr="disabled"
                                :disabled="$atLimit" :aria-label="__('labels.select').' '.$product->name()">
                                <x-icon name="plus" class="size-4 text-primary" /> {{ __('labels.select') }}
                            </x-secondary-button>
                        @endif
                    </li>
                @empty
                    <li role="status" class="py-5 text-sm text-text-secondary">{{ __('catalogs.no_matching_products') }}</li>
                @endforelse
            </ul>
            @if($availableProducts->count() || $availableProducts->currentPage() > 1)
                <x-table-pagination :paginator="$availableProducts" />
            @endif
        </x-card>
    @endif

    <x-card class="min-w-0 scroll-mt-24" id="selected-products" tabindex="-1">
        <div class="flex flex-wrap items-center justify-between gap-x-2">
            <h2 class="text-lg font-bold">
                {{ __('catalogs.selected_products') }}
                <bdi dir="ltr" class="font-mono tabular-nums">{{ count($items) }}</bdi>
            </h2>
            @if($items)
                <a href="#catalog-actions" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">
                    {{ __('catalog_workflow.summary') }}
                </a>
            @endif
        </div>
        <x-input-error :messages="$errors->get('items')" />
        <ol class="divide-y divide-border">
            @forelse($items as $idx => $item)
                @include('livewire.pages.catalogs.product-row')
            @empty
                <li class="py-5 text-sm text-text-secondary">{{ __('catalog_workflow.empty_selection') }}</li>
            @endforelse
        </ol>
        @if($canManage && $items)
            <a href="#catalog-product-search" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline">
                <x-icon name="plus" class="size-4" /> {{ __('catalog_workflow.more_products') }}
            </a>
        @endif
    </x-card>
</div>

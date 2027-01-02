<div x-data="{ scanOpen: false }" @mobile-camera-open.window="scanOpen = true">
    @isset($entryCount)
        <div class="flex flex-wrap items-baseline justify-between gap-x-2 mb-1">
            <label for="{{ $prefix }}-product-search" class="text-sm font-bold text-text-primary">{{ $searchLabel }}</label>
            <span data-entry-count class="text-sm font-semibold text-text-secondary">{{ __('mobile.entry_lines') }} <bdi dir="ltr" class="tabular-nums">{{ $entryCount }}</bdi></span>
        </div>
    @else
        <label for="{{ $prefix }}-product-search" class="block text-sm font-bold text-text-primary mb-1">{{ $searchLabel }}</label>
    @endisset
    <div class="product-picker">
        <div>
            <x-searchable-combobox
                id="{{ $prefix }}-product-search"
                type="product"
                :context="$context"
                on-select="quickAddProduct"
                :reset-after-select="true"
                :has-error="$errors->has('quickProduct')"
                :placeholder="$searchHint"
                :aria-label="$searchLabel"
            />
        </div>
        @if (auth()->user()->hasPermissionTo('inventory.product.manage'))
            <button type="button" wire:click="openQuickProductModal" aria-haspopup="dialog" title="{{ __('quick_product.create') }}"
                    class="party-create-button min-w-11" wire:loading.attr="disabled" wire:target="openQuickProductModal" :disabled="documentBusy || saving">
                <span aria-hidden="true" class="max-sm:text-lg">+</span> <span class="max-sm:sr-only">{{ __('quick_product.create') }}</span>
            </button>
        @endif
        <button type="button" @click="scanOpen = !scanOpen" :aria-expanded="scanOpen.toString()" aria-controls="{{ $prefix }}-scan" title="{{ __('workflow.scan_barcode_or_sku') }}"
                :disabled="scanOpen && documentBusy"
                class="inline-flex min-h-11 min-w-11 items-center justify-center gap-1 rounded-control px-1 text-sm font-semibold text-primary hover:bg-surface-soft disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-primary">
            <x-icon name="barcode" aria-hidden="true" class="size-5" />
            <span class="max-sm:sr-only">{{ __('mobile.scan') }}</span>
        </button>
    </div>
    @error('quickProduct') <span id="{{ $prefix }}-product-search-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror

    {{-- Keep the scanner mounted for the mobile camera shortcut and pending scans. --}}
    <div id="{{ $prefix }}-scan" x-cloak x-show="scanOpen" class="mt-3">
        @error('barcodeSearch') <span hidden x-init="scanOpen = true"></span> @enderror
        @include('livewire.partials.barcode-entry', ['prefix' => $prefix])
    </div>
</div>

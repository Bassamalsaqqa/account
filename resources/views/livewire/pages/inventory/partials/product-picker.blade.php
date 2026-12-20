{{-- Keep search and scans outside the save form so Enter cannot submit a movement. --}}
<div>
    <label for="{{ $prefix }}-product-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.product') }} <span class="text-danger">*</span></label>
    @php
        $prodLabel = $selectedProduct?->name() ?? '';
        if ($selectedProduct?->sku) {
            $prodLabel .= ' ('.$selectedProduct->sku.')';
        }
        $prodOptions = $products->map(fn ($p) => [
            'id' => (string) $p->id,
            'label' => $p->name(),
            'sublabel' => $p->sku,
        ])->values()->all();
    @endphp
    <div class="flex items-start gap-1">
        <div class="min-w-0 flex-1">
            <x-searchable-combobox
                id="{{ $prefix }}-product-id"
                type="product"
                context="inventory"
                wire-model="product_id"
                on-select="selectProduct"
                :selected-id="$product_id"
                :selected-label="$prodLabel"
                :options="$prodOptions"
                :placeholder="__('inventory.search_products_placeholder')"
                :aria-label="__('inventory.product')"
                :has-error="$errors->has('product_id')"
                required
            />
        </div>
        <x-camera-scanner :compact="true" button-class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 inline-flex items-center justify-center rounded-control border border-border-control bg-surface text-primary hover:bg-surface-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary cursor-pointer" />
    </div>
    @error('barcode') <p role="alert" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
    @error('product_id') <p id="{{ $prefix }}-product-id-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
</div>

<div data-entry-form class="space-y-6 max-w-5xl mx-auto" x-data="{
        saving: false, operationFailed: false, savingMode: null,
        run(method, args = [], terminal = false) {
            if (this.saving) return;
            if (terminal &amp;&amp; [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            this.savingMode = args[0] ? 'another' : 'normal';
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = true; })
                .finally(() => {
                    if (terminal) {
                        this.saving = false;
                        this.savingMode = null;
                    }
                });
        }
    }">
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex items-center gap-3">
            <a href="{{ route('products.index') }}"
               aria-label="{{ __('inventory.products') }}"
               class="min-h-11 min-w-11 shrink-0 lg:min-w-9.5 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft transition-colors">
                <x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-0 ltr:rotate-180" />
            </a>
            <div>
                <h1 class="text-xl font-extrabold text-text-primary">
                    {{ $isEditing ? __('inventory.edit_product') . ': ' . $product?->name() : __('inventory.add_product') }}
                </h1>
                <p class="text-xs text-text-secondary mt-0.5">
                    {{ $isEditing ? __('inventory.product_details') : __('inventory.add_product_subtitle') }}
                </p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if (! $isEditing)
                <button type="button"
                        @click="run('save', [true], true)" :disabled="saving"
                        wire:loading.attr="disabled"
                        class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-4 bg-surface hover:bg-surface-soft active:bg-surface-soft border border-border-control text-text-primary text-sm font-bold rounded-control shadow-xs transition-colors disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-primary cursor-pointer">
                    <span x-show="savingMode !== 'another'">{{ __('release_b1_workflow.save_and_add_another') }}</span>
                    <span x-cloak x-show="savingMode === 'another'">{{ __('release_b1_workflow.saving_and_adding') }}</span>
                </button>
            @else
                @if ($canViewProduct && $product)
                    <a href="{{ route('products.show', $product->public_id) }}"
                       class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-1.5 px-3 bg-surface hover:bg-surface-soft border border-border-control text-text-secondary hover:text-text-primary text-sm font-semibold rounded-control transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="dashboard" class="w-3.5 h-3.5 text-primary" />
                        <span>{{ __('release_b1_workflow.view_product') }}</span>
                    </a>
                @endif
                @if ($canManageProduct)
                    <a href="{{ route('products.create') }}"
                       class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-1.5 px-3 bg-surface hover:bg-surface-soft border border-border-control text-text-secondary hover:text-text-primary text-sm font-semibold rounded-control transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="plus" class="w-3.5 h-3.5 text-primary" />
                        <span>{{ __('release_b1_workflow.add_new_product') }}</span>
                    </a>
                @endif
            @endif

            <button type="button"
                    @click="run('save', [false], true)" :disabled="saving"
                    wire:loading.attr="disabled"
                    class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-5 bg-primary hover:bg-primary-hover text-white text-sm font-bold rounded-control shadow-button transition-colors disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-primary cursor-pointer">
                <span x-show="savingMode !== 'normal'">{{ __('inventory.save_data') }}</span>
                <span x-cloak x-show="savingMode === 'normal'">{{ __('inventory.saving') }}</span>
            </button>
        </div>
    </div>

    <!-- Messages -->
    @if ($successMessage)
        <div class="p-3.5 rounded-control bg-success-bg border border-success/30 text-success text-xs font-semibold flex items-center justify-between">
            <span>{{ $successMessage }}</span>
            <button type="button" aria-label="{{ __('inventory.close') }}" wire:click="$set('successMessage', null)" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-success hover:opacity-75" wire:loading.attr="disabled">&times;</button>
        </div>
    @endif
    @if ($errorMessage)
        <div class="p-3.5 rounded-control bg-danger-bg border border-danger/30 text-danger text-xs font-semibold flex items-center justify-between">
            <span>{{ $errorMessage }}</span>
            <button type="button" aria-label="{{ __('inventory.close') }}" wire:click="$set('errorMessage', null)" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-danger hover:opacity-75" wire:loading.attr="disabled">&times;</button>
        </div>
    @endif

    <!-- Main Catalog Details Card -->
    <x-card padding="p-4 sm:p-6">
        <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-3 mb-5 flex items-center gap-2">
            <x-icon name="box" class="w-4 h-4 text-primary" />
            <span>{{ __('inventory.basic_info') }}</span>
        </h2>

        <p class="text-sm text-text-secondary mb-4">{{ __('inventory.product_name_required') }}</p>
        <div class="entry-grid grid grid-cols-1 sm:grid-cols-2 gap-4">
            <!-- Arabic Name -->
            <div class="space-y-1">
                <label for="product-name-ar" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.name_ar') }}
                </label>
                <input id="product-name-ar" @error('name_ar') aria-invalid="true" aria-describedby="product-name-ar-error" @enderror type="text"
                       wire:model="name_ar"
                       dir="rtl"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('name_ar') border-danger @enderror" />
                @error('name_ar') <span id="product-name-ar-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- English Name -->
            <div class="space-y-1">
                <label for="product-name-en" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.name_en') }}
                </label>
                <input id="product-name-en" @error('name_en') aria-invalid="true" aria-describedby="product-name-en-error" @enderror type="text"
                       wire:model="name_en"
                       dir="ltr"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('name_en') border-danger @enderror" />
                @error('name_en') <span id="product-name-en-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- SKU -->
            <div class="space-y-1">
                <label for="product-sku" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.sku') }}
                </label>
                <input id="product-sku" @error('sku') aria-invalid="true" aria-describedby="product-sku-error" @enderror type="text"
                       wire:model="sku"
                       dir="ltr"
                       placeholder="{{ __('inventory.sku_placeholder') }}"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('sku') border-danger @enderror" />
                @error('sku') <span id="product-sku-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Product Type -->
            <div class="space-y-1">
                <label for="product-product-type" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.product_type') }} <span class="text-danger">*</span>
                </label>
                <select id="product-product-type" @error('product_type') aria-invalid="true" aria-describedby="product-product-type-error" @enderror wire:model="product_type"
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring">
                    <option value="{{ \App\Models\Product::TYPE_STOCK }}">{{ __('inventory.type_stock') }}</option>
                    <option value="{{ \App\Models\Product::TYPE_NON_STOCK }}">{{ __('inventory.type_non_stock') }}</option>
                    <option value="{{ \App\Models\Product::TYPE_SERVICE }}">{{ __('inventory.type_service') }}</option>
                </select>
                @error('product_type') <span id="product-product-type-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Base Unit -->
            <div class="space-y-1">
                <label for="product-base-unit-id" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.base_unit') }} <span class="text-danger">*</span>
                </label>
                <select id="product-base-unit-id" @error('base_unit_id') aria-invalid="true" aria-describedby="product-base-unit-id-error" @enderror wire:model="base_unit_id"
                        @disabled($hasMovements)
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring disabled:bg-surface-soft disabled:text-text-muted">
                    <option value="">{{ __('inventory.select_base_unit') }}</option>
                    @foreach ($units as $u)
                        <option value="{{ $u->id }}">{{ $u->name_ar }} ({{ $u->symbol_ar ?? $u->code }})</option>
                    @endforeach
                </select>
                @if ($hasMovements)
                    <span class="text-xs text-text-muted">{{ __('inventory.cannot_change_base_unit_notice') }}</span>
                @endif
                @error('base_unit_id') <span id="product-base-unit-id-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Status Checkbox -->
            <div class="space-y-1 flex items-center pt-5">
                <label for="product-active" class="flex items-center gap-2 cursor-pointer select-none">
                    <input id="product-active" type="checkbox" wire:model="active" class="rounded border-border text-primary focus:ring-primary w-4 h-4" />
                    <span class="text-xs font-bold text-text-primary">{{ __('inventory.active') }}</span>
                </label>
            </div>
        </div>

        <!-- Tracking & Pricing Section -->
        <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-3 mb-5 mt-8 flex items-center gap-2">
            <x-icon name="check" class="w-4 h-4 text-primary" />
            <span>{{ __('inventory.pricing_and_policies') }}</span>
        </h2>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <!-- Track Stock -->
            <div class="p-3.5 rounded-control border border-border bg-surface-soft/60 space-y-1">
                <label for="product-track-stock" class="flex items-center gap-2 cursor-pointer select-none">
                    <input id="product-track-stock" type="checkbox" wire:model="track_stock" class="rounded border-border text-primary focus:ring-primary w-4 h-4" />
                    <span class="text-xs font-bold text-text-primary">{{ __('inventory.track_stock') }}</span>
                </label>
                <p class="text-xs text-text-muted pr-6">{{ __('inventory.track_stock_hint') }}</p>
            </div>

            <!-- Track Expiry -->
            <div class="p-3.5 rounded-control border border-border bg-surface-soft/60 space-y-1">
                <label for="product-track-expiry" class="flex items-center gap-2 cursor-pointer select-none">
                    <input id="product-track-expiry" type="checkbox" wire:model="track_expiry" class="rounded border-border text-primary focus:ring-primary w-4 h-4" />
                    <span class="text-xs font-bold text-text-primary">{{ __('inventory.track_expiry') }}</span>
                </label>
                <p class="text-xs text-text-muted pr-6">{{ __('inventory.track_expiry_hint') }}</p>
            </div>

            <!-- Minimum Stock -->
            <div class="space-y-1">
                <label for="product-minimum-stock" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.minimum_stock') }}
                </label>
                <input id="product-minimum-stock" @error('minimum_stock') aria-invalid="true" aria-describedby="product-minimum-stock-error" @enderror type="number"
                       step="any"
                       wire:model="minimum_stock"
                       dir="ltr"
                       placeholder="0"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('minimum_stock') border-danger @enderror" inputmode="decimal" />
                @error('minimum_stock') <span id="product-minimum-stock-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Suggested Sale Price -->
            <div class="space-y-1">
                <label for="product-suggested-sale-price" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.suggested_sale_price') }} ({{ $company->base_currency_code }})
                </label>
                <input id="product-suggested-sale-price" @error('suggested_sale_price') aria-invalid="true" aria-describedby="product-suggested-sale-price-error" @enderror type="number"
                       step="any"
                       wire:model="suggested_sale_price"
                       dir="ltr"
                       placeholder="0.00"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('suggested_sale_price') border-danger @enderror" inputmode="decimal" />
                <span class="text-xs text-text-muted">{{ __('inventory.suggested_sale_price_hint') }}</span>
                @error('suggested_sale_price') <span id="product-suggested-sale-price-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Suggested Purchase Cost (GATED by canViewCost) -->
            @if ($canViewCost)
                <div class="space-y-1">
                    <label for="product-suggested-purchase-cost" class="block text-sm font-bold text-text-secondary">
                        {{ __('inventory.suggested_purchase_cost') }} ({{ $company->base_currency_code }})
                    </label>
                    <input id="product-suggested-purchase-cost" @error('suggested_purchase_cost') aria-invalid="true" aria-describedby="product-suggested-purchase-cost-error" @enderror type="number"
                           step="any"
                           wire:model="suggested_purchase_cost"
                           dir="ltr"
                           placeholder="0.00"
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring @error('suggested_purchase_cost') border-danger @enderror" inputmode="decimal" />
                    <span class="text-xs text-text-muted">{{ __('inventory.suggested_purchase_cost_hint') }}</span>
                    @error('suggested_purchase_cost') <span id="product-suggested-purchase-cost-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            @endif
        </div>
        <details class="entry-options mt-4" @if($errors->hasAny(['category_id','brand_id']) || $category_id || $brand_id || $showBrandModal || $moreOptionsOpen) open @endif>
            <summary>{{ __('workflow.more_options') }}</summary>
            <div class="entry-grid grid grid-cols-1 sm:grid-cols-2 gap-4 pt-3">            <!-- Category -->
            <div class="space-y-1">
                <label for="product-category-id" class="block text-sm font-bold text-text-secondary">
                    {{ __('inventory.category') }}
                </label>
                <select id="product-category-id" @error('category_id') aria-invalid="true" aria-describedby="product-category-id-error" @enderror wire:model="category_id"
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring">
                    <option value="">{{ __('inventory.select_category') }}</option>
                    @foreach ($categories as $c)
                        <option value="{{ $c->id }}">{{ $c->name_ar }}</option>
                    @endforeach
                </select>
                @error('category_id') <span id="product-category-id-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <!-- Brand -->
            <div class="space-y-1">
                <div class="flex items-center justify-between">
                    <label for="product-brand-id" class="block text-sm font-bold text-text-secondary">
                        {{ __('inventory.brand') }}
                    </label>
                    @if ($canManageProduct)
                        <button id="product-add-brand-trigger" type="button" wire:click="openCreateBrandModal"
                                class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-sm text-primary hover:underline font-bold" wire:loading.attr="disabled">
                            <x-icon name="plus" class="w-3 h-3" />
                            <span>{{ __('inventory.add_brand') }}</span>
                        </button>
                    @endif
                </div>
                <select id="product-brand-id" @error('brand_id') aria-invalid="true" aria-describedby="product-brand-id-error" @enderror wire:model="brand_id"
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary focus:ring-2 focus:ring-focus-ring">
                    <option value="">{{ __('inventory.select_brand') }}</option>
                    @foreach ($brands as $b)
                        <option value="{{ $b->id }}">
                            {{ $b->name_ar }}@if(! $b->active) ({{ __('inventory.inactive') }})@endif
                        </option>
                    @endforeach
                </select>
                @error('brand_id') <span id="product-brand-id-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

</div>
        </details>
    </x-card>

    @if (! $isEditing)
        <x-card padding="p-4 sm:p-6">
            <label for="product-draft-barcode" class="block font-bold text-sm mb-2">{{ __('inventory.barcode') }}</label>
            <input id="product-draft-barcode" type="text" wire:model="new_barcode" maxlength="128" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm px-3 font-mono" />
            <div class="mt-3"><x-camera-scanner /></div>
            <p class="text-xs text-text-secondary mt-2">{{ __('refinement.barcode_create_hint') }}</p>
            @error('new_barcode') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
        </x-card>
    @endif

    @if ($isEditing && $product)
        <!-- Alternate Units Management -->
        <x-card padding="p-4 sm:p-6">
            <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-3 mb-4 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <x-icon name="dashboard" class="w-4 h-4 text-primary" />
                    <span>{{ __('inventory.alternate_units') }}</span>
                </div>
            </h2>

            <div class="space-y-4">
                <!-- Add Alternate Unit Form -->
                <div class="p-4 rounded-control bg-surface-soft border border-border grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 items-end">
                    <div>
                        <label for="product-new-alt-unit-id" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.alternate_unit') }}</label>
                        <select id="product-new-alt-unit-id" @error('new_alt_unit_id') aria-invalid="true" aria-describedby="product-new-alt-unit-id-error" @enderror wire:model="new_alt_unit_id"
                                class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary">
                            <option value="">{{ __('inventory.select_unit') }}</option>
                            @foreach ($units as $u)
                                @if ($u->id !== $product->base_unit_id)
                                    <option value="{{ $u->id }}">{{ app()->getLocale() === 'en' ? ($u->name_en ?: $u->name_ar) : $u->name_ar }}</option>
                                @endif
                            @endforeach
                        </select>
                        @error('new_alt_unit_id') <span id="product-new-alt-unit-id-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="product-new-alt-conversion" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.conversion_factor') }}</label>
                        <input id="product-new-alt-conversion" @error('new_alt_conversion') aria-invalid="true" aria-describedby="product-new-alt-conversion-error" @enderror type="number" step="any" wire:model="new_alt_conversion" dir="ltr" placeholder="{{ __('inventory.example_conversion') }}"
                               class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums" inputmode="decimal" />
                        @error('new_alt_conversion') <span id="product-new-alt-conversion-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
                    </div>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <label for="product-new-alt-sell" class="flex items-center gap-1.5 text-sm text-text-secondary cursor-pointer min-h-11 lg:min-h-9.5">
                            <input id="product-new-alt-sell" type="checkbox" wire:model="new_alt_sell" class="rounded border-border-control text-primary w-4 h-4" />
                            <span>{{ __('inventory.default_sale_unit') }}</span>
                        </label>
                        <label for="product-new-alt-purchase" class="flex items-center gap-1.5 text-sm text-text-secondary cursor-pointer min-h-11 lg:min-h-9.5">
                            <input id="product-new-alt-purchase" type="checkbox" wire:model="new_alt_purchase" class="rounded border-border-control text-primary w-4 h-4" />
                            <span>{{ __('inventory.default_purchase_unit') }}</span>
                        </label>
                    </div>
                    <div>
                        <button type="button" wire:click="addAlternateUnit"
                                class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary w-full rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer" wire:loading.attr="disabled">
                            {{ __('inventory.add_alternate_unit') }}
                        </button>
                    </div>
                </div>

                <!-- Existing Alternate Units Table -->
                @if ($productUnits->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                            <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                                <tr>
                                    <th class="p-2.5">{{ __('inventory.unit') }}</th>
                                    <th class="p-2.5">{{ __('inventory.conversion_factor_to_base') }} (→ {{ app()->getLocale() === 'en' ? ($product->baseUnit?->name_en ?: $product->baseUnit?->name_ar) : $product->baseUnit?->name_ar }})</th>
                                    <th class="p-2.5 text-center">{{ __('inventory.default_sale_unit') }}</th>
                                    <th class="p-2.5 text-center">{{ __('inventory.default_purchase_unit') }}</th>
                                    <th class="p-2.5 text-center w-16"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($productUnits as $pu)
                                    <tr data-expanded="true">
                                        <td data-label="{{ __('inventory.unit') }}" class="td-primary p-2.5 font-bold text-text-primary">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span>{{ app()->getLocale() === 'en' ? ($pu->unit?->name_en ?: $pu->unit?->name_ar) : $pu->unit?->name_ar }}</span>
                                                @if ($pu->is_base)
                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-bold bg-primary/10 text-primary">{{ __('inventory.base_unit_badge') }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td data-label="{{ __('inventory.conversion_factor_to_base') }}" class="td-secondary p-2.5 font-mono tabular-nums">
                                            @if ($pu->is_base)
                                                <bdi dir="ltr">1</bdi> ({{ __('inventory.base_unit_badge') }})
                                            @else
                                                <bdi dir="ltr">1 {{ app()->getLocale() === 'en' ? ($pu->unit?->name_en ?: $pu->unit?->name_ar) : $pu->unit?->name_ar }} = {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($pu->conversion_to_base) }} {{ app()->getLocale() === 'en' ? ($product->baseUnit?->name_en ?: $product->baseUnit?->name_ar) : $product->baseUnit?->name_ar }}</bdi>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('inventory.default_sale_unit') }}" class="td-secondary p-2.5 lg:text-center">
                                            @if ($pu->is_default_sale)
                                                <span class="text-success font-bold">{{ __('inventory.yes') }}</span>
                                            @else
                                                <span class="text-text-muted">{{ __('inventory.no') }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('inventory.default_purchase_unit') }}" class="td-secondary p-2.5 lg:text-center">
                                            @if ($pu->is_default_purchase)
                                                <span class="text-success font-bold">{{ __('inventory.yes') }}</span>
                                            @else
                                                <span class="text-text-muted">{{ __('inventory.no') }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('inventory.actions') }}" class="table-actions table-actions--inline p-2.5 lg:text-center">
                                            @if ($pu->is_base)
                                                <span class="text-text-muted">-</span>
                                            @else
                                                <button type="button" wire:click="removeAlternateUnit({{ $pu->id }})" wire:loading.attr="disabled"
                                                        class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control border border-danger/30 px-3 text-danger hover:bg-danger-bg text-xs cursor-pointer">
                                                    {{ __('inventory.delete') }}
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </x-card>

        <!-- Barcodes Management -->
        <x-card padding="p-4 sm:p-6">
            <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-3 mb-4 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <x-icon name="receipt" class="w-4 h-4 text-primary" />
                    <span>{{ __('inventory.barcodes') }}</span>
                </div>
            </h2>

            <div class="space-y-4">
                <!-- Add Barcode Form -->
                <div class="p-4 rounded-control bg-surface-soft border border-border grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                    <div>
                        <label for="product-new-barcode" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.barcode') }}</label>
                        <input id="product-new-barcode" @error('new_barcode') aria-invalid="true" aria-describedby="product-new-barcode-error" @enderror type="text" wire:model="new_barcode" dir="ltr" placeholder="{{ __('inventory.scan_or_type_barcode') }}"
                               class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono" />
                        <div class="mt-2"><x-camera-scanner /></div>
                        <p class="text-xs text-text-secondary mt-2">{{ __('refinement.barcode_capture_hint') }}</p>
                        @error('new_barcode') <span id="product-new-barcode-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="product-new-barcode-unit-id" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.associated_unit') }}</label>
                        <select id="product-new-barcode-unit-id" wire:model="new_barcode_unit_id"
                                class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary">
                            <option value="">{{ __('inventory.base_unit') }} ({{ app()->getLocale() === 'en' ? ($product->baseUnit?->name_en ?: $product->baseUnit?->name_ar) : $product->baseUnit?->name_ar }})</option>
                            @foreach ($productUnits as $pu)
                                <option value="{{ $pu->unit_id }}">{{ app()->getLocale() === 'en' ? ($pu->unit?->name_en ?: $pu->unit?->name_ar) : $pu->unit?->name_ar }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-2 pb-1">
                        <label for="product-new-barcode-primary" class="flex items-center gap-1.5 text-sm text-text-secondary cursor-pointer min-h-11 lg:min-h-9.5">
                            <input id="product-new-barcode-primary" type="checkbox" wire:model="new_barcode_primary" class="rounded border-border-control text-primary w-4 h-4" />
                            <span>{{ __('inventory.primary_barcode') }}</span>
                        </label>
                    </div>
                    <div>
                        <button type="button" wire:click="addBarcode"
                                class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary w-full rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer" wire:loading.attr="disabled">
                            {{ __('inventory.add_barcode') }}
                        </button>
                    </div>
                </div>

                <!-- Existing Barcodes Table -->
                @if ($productBarcodes->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                            <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                                <tr>
                                    <th class="p-2.5">{{ __('inventory.barcode') }}</th>
                                    <th class="p-2.5">{{ __('inventory.unit') }}</th>
                                    <th class="p-2.5 text-center">{{ __('inventory.primary') }}</th>
                                    <th class="p-2.5 text-center w-16"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($productBarcodes as $pb)
                                    <tr data-expanded="true">
                                        <td data-label="{{ __('inventory.barcode') }}" class="td-primary p-2.5 font-mono font-bold text-text-primary" dir="ltr">{{ $pb->barcode }}</td>
                                        <td data-label="{{ __('inventory.unit') }}" class="td-secondary p-2.5 text-text-secondary">{{ app()->getLocale() === 'en' ? ($pb->unit?->name_en ?: $pb->unit?->name_ar ?? $product->baseUnit?->name_en ?: $product->baseUnit?->name_ar) : ($pb->unit?->name_ar ?? $product->baseUnit?->name_ar) }}</td>
                                        <td data-label="{{ __('inventory.primary') }}" class="td-secondary p-2.5 lg:text-center">
                                            @if ($pb->is_primary)
                                                <x-badge variant="success">{{ __('inventory.yes') }}</x-badge>
                                            @else
                                                <span class="text-text-secondary">{{ __('inventory.no') }}</span>
                                            @endif
                                        </td>
                                        <td data-label="{{ __('inventory.actions') }}" class="table-actions table-actions--inline p-2.5 lg:text-center">
                                            <button type="button" wire:click="removeBarcode({{ $pb->id }})" wire:loading.attr="disabled"
                                                    class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control border border-danger/30 px-3 text-danger hover:bg-danger-bg text-xs cursor-pointer">
                                                {{ __('inventory.delete') }}
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </x-card>

        <!-- Images Gallery & Upload -->
        <x-card padding="p-4 sm:p-6">
            <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-3 mb-4 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <x-icon name="camera" class="w-4 h-4 text-primary" />
                    <span>{{ __('inventory.images') }}</span>
                </div>
            </h2>

            <div class="space-y-4">
                <!-- Upload input -->
                <div class="p-4 rounded-control border-2 border-dashed border-border bg-surface-soft/40 flex flex-col sm:flex-row items-center justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold text-text-primary">{{ __('inventory.add_product_images') }}</p>
                        <p class="text-xs text-text-muted mt-0.5">{{ __('inventory.accepted_image_formats_hint') }}</p>
                    </div>
                    <div class="flex w-full min-w-0 flex-col items-stretch gap-2 sm:w-auto sm:items-end">
                        <input id="product-new-image" aria-label="{{ __('inventory.add_product_images') }}" @error('new_image') aria-invalid="true" aria-describedby="product-new-image-error" @enderror type="file" wire:model="new_image" accept="image/jpeg,image/png,image/webp" class="block w-full min-w-0 max-w-full text-base lg:text-sm text-text-secondary file:mr-2 file:py-1.5 file:px-3 file:rounded-control file:border-0 file:text-sm file:font-semibold file:bg-primary-50 file:text-primary hover:file:bg-primary-100" />
                        <button type="button" wire:click="uploadImage" wire:loading.attr="disabled"
                                class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary py-1.5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors disabled:opacity-50">
                            {{ __('inventory.upload_image') }}
                        </button>
                    </div>
                </div>
                @error('new_image') <span id="product-new-image-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror

                <!-- Images Grid -->
                @if ($productImages->isNotEmpty())
                    <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 gap-3 pt-2">
                        @foreach ($productImages as $img)
                            <div class="relative group rounded-control border border-border overflow-hidden bg-surface-soft">
                                <img src="{{ asset('storage/' . $img->thumbnail_path) }}" alt="{{ $product->name() }}" class="w-full h-24 object-cover" />
                                <div class="absolute inset-0 bg-slate-900/60 opacity-0 group-hover:opacity-100 transition-opacity flex flex-col items-center justify-center gap-1.5 p-1 text-xs">
                                    @if (! $img->is_primary)
                                        <button type="button" wire:click="setPrimaryImage({{ $img->id }})" wire:loading.attr="disabled" class="min-h-11 rounded-control border border-white/50 px-3 py-2 text-white hover:bg-black/20">
                                            {{ __('inventory.set_as_primary') }}
                                        </button>
                                    @else
                                        <span class="text-success font-bold">{{ __('inventory.primary') }}</span>
                                    @endif
                                    <button type="button" wire:click="deleteImage({{ $img->id }})" wire:loading.attr="disabled" class="min-h-11 rounded-control border border-danger/30 px-3 py-2 text-danger hover:bg-danger-bg">
                                        {{ __('inventory.delete') }}
                                    </button>
                                </div>
                                @if ($img->is_primary)
                                    <div class="absolute top-1 right-1">
                                        <x-badge variant="success">{{ __('inventory.primary') }}</x-badge>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-card>
    @endif

    <!-- Inline Brand Modal -->
    @if ($showBrandModal)
        <x-dialog-shell :title="__('inventory.add_brand')" title-id="inline-brand-modal-title" close-action="closeCreateBrandModal" save-target="saveInlineBrand" max-width="max-w-md">
            <div class="space-y-3 text-sm">
                <div>
                    <label for="inline-brand-name-ar" class="block font-bold text-text-secondary mb-1">
                        {{ __('inventory.brand_name_ar') }} <span class="text-danger">*</span>
                    </label>
                    <input id="inline-brand-name-ar" type="text" wire:model="new_brand_name_ar" dir="rtl"
                           aria-invalid="{{ $errors->has('new_brand_name_ar') ? 'true' : 'false' }}"
                           @if ($errors->has('new_brand_name_ar')) aria-describedby="inline-brand-name-ar-error" @endif
                           class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:outline-none focus:border-primary @error('new_brand_name_ar') border-danger @enderror" />
                    @error('new_brand_name_ar')
                        <span role="alert" id="inline-brand-name-ar-error" class="text-danger text-xs">{{ $message }}</span>
                    @enderror
                </div>
                <div>
                    <label for="inline-brand-name-en" class="block font-bold text-text-secondary mb-1">
                        {{ __('inventory.brand_name_en') }}
                    </label>
                    <input id="inline-brand-name-en" type="text" wire:model="new_brand_name_en" dir="ltr"
                           aria-invalid="{{ $errors->has('new_brand_name_en') ? 'true' : 'false' }}"
                           @if ($errors->has('new_brand_name_en')) aria-describedby="inline-brand-name-en-error" @endif
                           class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:outline-none focus:border-primary @error('new_brand_name_en') border-danger @enderror" />
                    @error('new_brand_name_en')
                        <span role="alert" id="inline-brand-name-en-error" class="text-danger text-xs">{{ $message }}</span>
                    @enderror
                </div>
            </div>
            <x-slot:footer>
                <x-secondary-button type="button" wire:click="closeCreateBrandModal" wire:loading.attr="disabled">
                    {{ __('inventory.cancel') }}
                </x-secondary-button>
                <x-primary-button type="button" wire:click="saveInlineBrand" wire:loading.attr="disabled" wire:target="saveInlineBrand">
                    {{ __('inventory.save') }}
                </x-primary-button>
            </x-slot:footer>
        </x-dialog-shell>
    @endif
    <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-2 rounded-control border border-border bg-surface p-3 shadow-sm md:hidden">
        <span wire:loading wire:target="save" role="status" class="text-xs text-primary">{{ __('refinement.working') }}</span>
        @if (! $isEditing)
            <button type="button" @click="run('save', [true], true)" :disabled="saving" wire:loading.attr="disabled" class="min-h-11 rounded-control border border-border bg-surface px-3 py-2 text-sm font-bold text-text-primary hover:bg-surface-soft disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-primary">
                <span x-show="savingMode !== 'another'">{{ __('release_b1_workflow.save_and_add_another') }}</span>
                <span x-cloak x-show="savingMode === 'another'">{{ __('release_b1_workflow.saving_and_adding') }}</span>
            </button>
        @else
            @if ($canViewProduct && $product)
                <a href="{{ route('products.show', $product->public_id) }}" class="min-h-11 inline-flex items-center justify-center gap-1 rounded-control border border-border bg-surface px-3 py-2 text-xs font-bold text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                    <x-icon name="dashboard" class="w-3.5 h-3.5 text-primary" />
                    <span>{{ __('release_b1_workflow.view_product') }}</span>
                </a>
            @endif
            @if ($canManageProduct)
                <a href="{{ route('products.create') }}" class="min-h-11 inline-flex items-center justify-center gap-1 rounded-control border border-border bg-surface px-3 py-2 text-sm font-bold text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                    <x-icon name="plus" class="w-3.5 h-3.5 text-primary" />
                    <span>{{ __('release_b1_workflow.add_new_product') }}</span>
                </a>
            @endif
        @endif
        <button type="button" @click="run('save', [false], true)" :disabled="saving" wire:loading.attr="disabled" class="min-h-11 rounded-control bg-primary px-4 py-2 text-sm font-bold text-white hover:bg-primary-hover disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-primary">
            <span x-show="savingMode !== 'normal'">{{ __('inventory.save') }}</span>
            <span x-cloak x-show="savingMode === 'normal'">{{ __('inventory.saving') }}</span>
        </button>
    </div>
</div>

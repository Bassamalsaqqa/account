<div data-entry-form class="mx-auto max-w-5xl space-y-3 wrap-anywhere" x-data="{
        saving: false, operationFailed: false, savingMode: null,
        saveProduct(another) {
            if (this.saving || [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length)) return;
            this.saving = true;
            this.operationFailed = false;
            this.savingMode = another ? 'another' : 'normal';
            window.enqueueDocumentOperation($wire, 'save', [another])
                .catch(() => {
                    this.operationFailed = true;
                    this.$nextTick(() => this.$refs.failure.focus());
                })
                .finally(() => {
                    this.saving = false;
                    this.savingMode = null;
                });
        }
    }">
    <header class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex min-w-0 items-center gap-3">
            <a href="{{ route('products.index') }}" aria-label="{{ __('products.title') }}"
               class="touch-action shrink-0 bg-surface text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                <x-icon name="arrow-right" class="size-4 ltr:rotate-180" />
            </a>
            <h1 class="min-w-0 text-xl font-bold text-text-primary">
                @if ($isEditing)
                    {{ __('inventory.edit_product') }} · <bdi>{{ $product?->name() }}</bdi>
                @else
                    {{ __('products.add') }}
                @endif
            </h1>
        </div>
        @if ($isEditing)
            <div class="flex flex-wrap items-center gap-2 text-sm">
                @if ($canViewProduct && $product)
                    <a href="{{ route('products.show', $product->public_id) }}" class="touch-action bg-surface text-primary hover:bg-surface-soft">
                        {{ __('release_b1_workflow.view_product') }}
                    </a>
                @endif
                @if ($canManageProduct)
                    <a href="{{ route('products.create') }}" class="touch-action bg-surface text-text-secondary hover:bg-surface-soft">
                        <x-icon name="plus" class="size-4 shrink-0" />
                        {{ __('release_b1_workflow.add_new_product') }}
                    </a>
                @endif
            </div>
        @endif
    </header>

    <p x-cloak x-show="operationFailed" x-ref="failure" tabindex="-1" role="alert" class="text-sm text-danger">
        {{ __('products.save_failed') }}
    </p>
    @if ($errorMessage)
        <div role="alert" tabindex="-1" data-form-attention x-data x-init="$nextTick(() => $el.focus())"
             class="flex items-center justify-between gap-2 rounded-control border border-danger/30 bg-danger-bg px-3 text-sm text-danger">
            <span>{{ $errorMessage }}</span>
            <button type="button" aria-label="{{ __('inventory.close') }}" wire:click="$set('errorMessage', null)" wire:loading.attr="disabled" class="min-h-11 min-w-11 text-lg">&times;</button>
        </div>
    @elseif ($feedback && ! $errors->any())
        <div wire:dirty.remove role="status" class="rounded-control border border-success/30 bg-success-bg px-3 py-2 text-sm font-semibold text-success">
            <span x-show="!operationFailed && !saving">{{ $feedback }}</span>
        </div>
    @endif
    @unless ($showBrandModal)
        <x-form-attention />
    @endunless

    @php
        $nameLocales = app()->getLocale() === 'en' ? ['en', 'ar'] : ['ar', 'en'];
        $trackingOpen = $isEditing || $errors->hasAny(['product_type', 'track_stock', 'track_expiry', 'minimum_stock', 'active'])
            || $product_type !== \App\Models\Product::TYPE_STOCK || ! $track_stock || $track_expiry || filled($minimum_stock) || ! $active;
        $moreOpen = $isEditing || $errors->hasAny(['category_id', 'brand_id', 'suggested_purchase_cost'])
            || $category_id || $brand_id || $showBrandModal || $moreOptionsOpen || ($canViewCost && filled($suggested_purchase_cost));
    @endphp

    <form novalidate data-entry-start="name" @submit.prevent="saveProduct(false)" class="space-y-3">
        <x-card padding="p-3 sm:p-4">
            <p id="product-name-hint" class="mb-2 text-sm text-text-secondary">{{ __('products.name_hint') }}</p>
            <div class="entry-grid grid grid-cols-1 gap-3 sm:grid-cols-2">
                @foreach ($nameLocales as $locale)
                    @php($field = 'name_' . $locale)
                    <div class="space-y-1">
                        <x-input-label for="product-name-{{ $locale }}" :value="__('inventory.' . $field)" />
                        <x-text-input id="product-name-{{ $locale }}" type="text" wire:model="{{ $field }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}"
                                      aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}"
                                      aria-describedby="{{ $errors->has($field) ? 'product-name-' . $locale . '-error' : 'product-name-hint' }}"
                                      class="w-full" />
                        <x-input-error id="product-name-{{ $locale }}-error" :messages="$errors->get($field)" />
                    </div>
                @endforeach
                <div class="col-span-full grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] gap-3">
                    <div class="space-y-1">
                        <x-input-label for="product-base-unit-id">{{ __('inventory.base_unit') }} <span class="text-danger">*</span></x-input-label>
                        <x-select-input id="product-base-unit-id" wire:model="base_unit_id" :disabled="$hasMovements" required
                                        aria-invalid="{{ $errors->has('base_unit_id') ? 'true' : 'false' }}"
                                        :aria-describedby="$errors->has('base_unit_id') ? 'product-base-unit-id-error' : ($hasMovements ? 'product-base-unit-note' : null)" class="w-full">
                            <option value="">{{ __('inventory.select_base_unit') }}</option>
                            @foreach ($units as $unit)
                                <option value="{{ $unit->id }}">{{ $unit->name() }}</option>
                            @endforeach
                        </x-select-input>
                        @if ($hasMovements)
                            <p id="product-base-unit-note" class="text-sm text-text-secondary">{{ __('inventory.cannot_change_base_unit_notice') }}</p>
                        @endif
                        <x-input-error id="product-base-unit-id-error" :messages="$errors->get('base_unit_id')" />
                    </div>
                    <div class="space-y-1">
                        <x-input-label for="product-suggested-sale-price">{{ __('products.sale') }} <bdi dir="ltr">({{ $company->base_currency_code }})</bdi></x-input-label>
                        <x-text-input id="product-suggested-sale-price" type="text" inputmode="decimal" dir="ltr" placeholder="0.00"
                                      wire:model="suggested_sale_price" class="w-full font-mono tabular-nums"
                                      aria-invalid="{{ $errors->has('suggested_sale_price') ? 'true' : 'false' }}"
                                      aria-describedby="{{ $errors->has('suggested_sale_price') ? 'product-suggested-sale-price-error' : 'product-price-hint' }}" />
                        <x-input-error id="product-suggested-sale-price-error" :messages="$errors->get('suggested_sale_price')" />
                        <p id="product-price-hint" class="text-xs text-text-secondary">{{ __('products.price_hint') }}</p>
                    </div>
                </div>
                <div class="space-y-1">
                    <x-input-label for="product-sku" :value="__('products.sku')" />
                    <x-text-input id="product-sku" type="text" wire:model="sku" dir="ltr" x-on:keydown.enter.prevent="$event.stopPropagation()" class="w-full font-mono tabular-nums"
                                  aria-invalid="{{ $errors->has('sku') ? 'true' : 'false' }}"
                                  :aria-describedby="$errors->has('sku') ? 'product-sku-error' : null" />
                    <x-input-error id="product-sku-error" :messages="$errors->get('sku')" />
                </div>
                @unless ($isEditing)
                    <div class="space-y-1">
                        <x-input-label for="product-draft-barcode" :value="__('inventory.barcode')" />
                        <div class="flex min-w-0 items-center gap-1">
                            <x-text-input id="product-draft-barcode" type="text" wire:model="new_barcode" maxlength="128" dir="ltr"
                                          x-on:keydown.enter.prevent="$event.stopPropagation()" aria-describedby="product-draft-barcode-hint"
                                          class="min-w-0 flex-1 font-mono tabular-nums" />
                            <x-camera-scanner :compact="true" />
                        </div>
                        <p id="product-draft-barcode-hint" class="text-xs text-text-secondary" x-cloak x-show="$wire.new_barcode !== ''">{{ __('products.barcode_draft') }}</p>
                    </div>
                @endunless
            </div>

            <details id="product-tracking" class="entry-options mt-3" data-entry-disclosure data-auto-open="{{ $trackingOpen ? '1' : '0' }}" @if ($trackingOpen) open @endif>
                <summary>{{ __('products.tracking') }}</summary>
                <div class="entry-grid grid grid-cols-1 gap-3 pb-2 pt-1 sm:grid-cols-2">
                    <div class="space-y-1">
                        <x-input-label for="product-product-type" :value="__('inventory.product_type')" />
                        <x-select-input id="product-product-type" wire:model="product_type" required class="w-full"
                                        aria-invalid="{{ $errors->has('product_type') ? 'true' : 'false' }}"
                                        :aria-describedby="$errors->has('product_type') ? 'product-product-type-error' : null">
                            <option value="{{ \App\Models\Product::TYPE_STOCK }}">{{ __('inventory.type_stock') }}</option>
                            <option value="{{ \App\Models\Product::TYPE_NON_STOCK }}">{{ __('inventory.type_non_stock') }}</option>
                            <option value="{{ \App\Models\Product::TYPE_SERVICE }}">{{ __('inventory.type_service') }}</option>
                        </x-select-input>
                        <x-input-error id="product-product-type-error" :messages="$errors->get('product_type')" />
                    </div>
                    <div class="space-y-1">
                        <x-input-label for="product-minimum-stock" :value="__('products.minimum')" />
                        <x-text-input id="product-minimum-stock" type="text" inputmode="decimal" wire:model="minimum_stock" dir="ltr"
                                      class="w-full font-mono tabular-nums" aria-invalid="{{ $errors->has('minimum_stock') ? 'true' : 'false' }}"
                                      :aria-describedby="$errors->has('minimum_stock') ? 'product-minimum-stock-error' : null" />
                        <x-input-error id="product-minimum-stock-error" :messages="$errors->get('minimum_stock')" />
                    </div>
                    <div>
                        <label for="product-track-stock" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold lg:min-h-9.5">
                            <input id="product-track-stock" type="checkbox" wire:model="track_stock" class="size-4 rounded border-border-control text-primary" />
                            {{ __('products.track_stock') }}
                        </label>
                        <label for="product-active" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold lg:min-h-9.5">
                            <input id="product-active" type="checkbox" wire:model="active" class="size-4 rounded border-border-control text-primary" />
                            {{ __('inventory.active') }}
                        </label>
                    </div>
                    <div>
                        <label for="product-track-expiry" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold lg:min-h-9.5">
                            <input id="product-track-expiry" type="checkbox" wire:model="track_expiry" aria-describedby="product-expiry-hint" class="size-4 rounded border-border-control text-primary" />
                            {{ __('products.track_expiry') }}
                        </label>
                        <p id="product-expiry-hint" class="text-xs text-text-secondary">{{ __('products.expiry_hint') }}</p>
                    </div>
                </div>
            </details>
            <details id="product-options" class="entry-options border-t-0!" data-entry-disclosure data-auto-open="{{ $moreOpen ? '1' : '0' }}" @if ($moreOpen) open @endif>
                <summary>{{ $canViewCost ? __('products.more_with_cost') : __('products.more') }}</summary>
                <div class="entry-grid grid grid-cols-1 gap-3 pb-2 pt-1 sm:grid-cols-2 {{ $canViewCost ? 'xl:grid-cols-3' : '' }}">
                    @if ($canViewCost)
                        <div class="space-y-1">
                            <x-input-label for="product-suggested-purchase-cost">{{ __('products.cost') }} <bdi dir="ltr">({{ $company->base_currency_code }})</bdi></x-input-label>
                            <x-text-input id="product-suggested-purchase-cost" type="text" inputmode="decimal" wire:model="suggested_purchase_cost"
                                          dir="ltr" placeholder="0.00" class="w-full font-mono tabular-nums"
                                          aria-invalid="{{ $errors->has('suggested_purchase_cost') ? 'true' : 'false' }}"
                                          aria-describedby="{{ $errors->has('suggested_purchase_cost') ? 'product-suggested-purchase-cost-error' : 'product-cost-hint' }}" />
                            <x-input-error id="product-suggested-purchase-cost-error" :messages="$errors->get('suggested_purchase_cost')" />
                            <p id="product-cost-hint" class="text-xs text-text-secondary">{{ __('products.cost_hint') }}</p>
                        </div>
                    @endif
                    <div class="space-y-1">
                        <x-input-label for="product-category-id" :value="__('inventory.category')" />
                        <x-select-input id="product-category-id" wire:model="category_id" class="w-full"
                                        aria-invalid="{{ $errors->has('category_id') ? 'true' : 'false' }}"
                                        :aria-describedby="$errors->has('category_id') ? 'product-category-id-error' : null">
                            <option value="">{{ __('inventory.select_category') }}</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name() }}</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error id="product-category-id-error" :messages="$errors->get('category_id')" />
                    </div>
                    <div class="space-y-1">
                        <x-input-label for="product-brand-id" :value="__('inventory.brand')" />
                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                            <x-select-input id="product-brand-id" wire:model="brand_id" class="min-w-0 flex-[1_1_8rem]"
                                            aria-invalid="{{ $errors->has('brand_id') ? 'true' : 'false' }}"
                                            :aria-describedby="$errors->has('brand_id') ? 'product-brand-id-error' : null">
                                <option value="">{{ __('inventory.select_brand') }}</option>
                                @foreach ($brands as $brand)
                                    <option value="{{ $brand->id }}">{{ $brand->name() }}@if (! $brand->active) ({{ __('inventory.inactive') }})@endif</option>
                                @endforeach
                            </x-select-input>
                            @if ($canManageProduct)
                                <x-secondary-button id="product-add-brand-trigger" type="button" wire:click="openCreateBrandModal" wire:loading.attr="disabled"
                                                    :aria-label="__('inventory.add_brand')" :title="__('inventory.add_brand')" class="min-w-11 px-2!">
                                    <x-icon name="plus" class="size-4" />
                                </x-secondary-button>
                            @endif
                        </div>
                        <x-input-error id="product-brand-id-error" :messages="$errors->get('brand_id')" />
                    </div>
                </div>
            </details>
            @unless ($isEditing)
                <p class="pt-3 text-sm text-text-secondary">{{ __('products.after_save') }}</p>
            @endunless
        </x-card>

        <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-2 rounded-control border border-border bg-surface p-2 shadow-sm lg:static">
            <x-primary-button type="submit" x-bind:disabled="saving" wire:loading.attr="disabled" class="whitespace-normal!">
                <span x-show="savingMode !== 'normal'">{{ __('inventory.save') }}</span>
                <span x-cloak x-show="savingMode === 'normal'">{{ __('inventory.saving') }}</span>
            </x-primary-button>
            @unless ($isEditing)
                <x-secondary-button type="button" x-on:click="saveProduct(true)" x-bind:disabled="saving" wire:loading.attr="disabled" class="whitespace-normal! px-3!">
                    <span x-show="savingMode !== 'another'">{{ __('release_b1_workflow.save_and_add_another') }}</span>
                    <span x-cloak x-show="savingMode === 'another'">{{ __('release_b1_workflow.saving_and_adding') }}</span>
                </x-secondary-button>
            @endunless
        </div>
    </form>

    @if ($isEditing && $product)
        <x-card padding="p-3 sm:p-4">
            <p class="pb-2 text-sm text-text-secondary">{{ __('products.separate') }}</p>
            @php($barcodesOpen = filled($new_barcode) || $errors->hasAny(['new_barcode', 'new_barcode_unit_id']))
            <details id="product-barcodes" class="entry-options" data-entry-disclosure data-auto-open="{{ $barcodesOpen ? '1' : '0' }}" @if ($barcodesOpen) open @endif>
                <summary>{{ __('inventory.barcodes') }}</summary>
                <div class="space-y-3 py-2">
                    <!-- Add Barcode Form -->
                    <div class="grid grid-cols-1 items-start gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <div>
                            <label for="product-new-barcode" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.barcode') }}</label>
                            <div class="flex min-w-0 items-center gap-1">
                                <x-text-input id="product-new-barcode" type="text" wire:model="new_barcode" dir="ltr" class="min-w-0 flex-1 font-mono tabular-nums"
                                              aria-invalid="{{ $errors->has('new_barcode') ? 'true' : 'false' }}"
                                              aria-describedby="{{ $errors->has('new_barcode') ? 'product-new-barcode-error' : 'product-barcode-hint' }}" />
                                <x-camera-scanner :compact="true" />
                            </div>
                            <x-input-error id="product-new-barcode-error" :messages="$errors->get('new_barcode')" />
                            <p id="product-barcode-hint" class="mt-1 text-xs text-text-secondary" x-show="$wire.new_barcode !== ''">{{ __('products.barcode_pending') }}</p>
                        </div>
                        <div>
                            <x-input-label for="product-new-barcode-unit-id" :value="__('inventory.associated_unit')" class="mb-1" />
                            <x-select-input id="product-new-barcode-unit-id" wire:model="new_barcode_unit_id" class="w-full"
                                            aria-invalid="{{ $errors->has('new_barcode_unit_id') ? 'true' : 'false' }}"
                                            :aria-describedby="$errors->has('new_barcode_unit_id') ? 'product-new-barcode-unit-id-error' : null">
                                <option value="">{{ __('inventory.base_unit') }} ({{ $product->baseUnit?->name() }})</option>
                                @foreach ($productUnits as $pu)
                                    <option value="{{ $pu->unit_id }}">{{ $pu->unit?->name() }}</option>
                                @endforeach
                            </x-select-input>
                            <x-input-error id="product-new-barcode-unit-id-error" :messages="$errors->get('new_barcode_unit_id')" />
                        </div>
                        <div class="flex items-center gap-2 xl:pt-6">
                            <label for="product-new-barcode-primary" class="flex items-center gap-1.5 text-sm text-text-secondary cursor-pointer min-h-11 lg:min-h-9.5">
                                <input id="product-new-barcode-primary" type="checkbox" wire:model="new_barcode_primary" class="rounded border-border-control text-primary w-4 h-4" />
                                <span>{{ __('inventory.primary_barcode') }}</span>
                            </label>
                        </div>
                        <div>
                            <x-secondary-button type="button" wire:click="addBarcode" wire:loading.attr="disabled" class="w-full whitespace-normal! xl:mt-6">
                                {{ __('inventory.add_barcode') }}
                            </x-secondary-button>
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
                                            <td data-label="{{ __('inventory.barcode') }}" class="td-primary p-2.5 font-mono font-bold tabular-nums text-text-primary"><bdi dir="ltr">{{ $pb->barcode }}</bdi></td>
                                            <td data-label="{{ __('inventory.unit') }}" class="td-secondary p-2.5 text-text-secondary">{{ $pb->unit?->name() ?? $product->baseUnit?->name() }}</td>
                                            <td data-label="{{ __('inventory.primary') }}" class="td-secondary p-2.5 lg:text-center">
                                                @if ($pb->is_primary)
                                                    <x-badge variant="success">{{ __('inventory.yes') }}</x-badge>
                                                @else
                                                    <span class="text-text-secondary">{{ __('inventory.no') }}</span>
                                                @endif
                                            </td>
                                            <td data-label="{{ __('inventory.actions') }}" class="table-actions table-actions--inline p-2.5 lg:text-center">
                                                <button type="button" wire:click="removeBarcode({{ $pb->id }})" wire:loading.attr="disabled"
                                                        class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control border border-danger/30 px-3 text-danger hover:bg-danger-bg text-sm cursor-pointer">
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
            </details>
            @php($packagesOpen = $errors->hasAny(['new_alt_unit_id', 'new_alt_conversion']) || $new_alt_unit_id || filled($new_alt_conversion))
            <details id="product-packages" class="entry-options" data-entry-disclosure data-auto-open="{{ $packagesOpen ? '1' : '0' }}" @if ($packagesOpen) open @endif>
                <summary>{{ __('products.packages') }}</summary>
                <div class="space-y-3 py-2">
                    <p class="text-sm text-text-secondary">{{ __('inventory.conversion_hint') }}</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 items-end">
                        <div>
                            <label for="product-new-alt-unit-id" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.alternate_unit') }}</label>
                            <select id="product-new-alt-unit-id" @error('new_alt_unit_id') aria-invalid="true" aria-describedby="product-new-alt-unit-id-error" @enderror wire:model="new_alt_unit_id"
                                    class="w-full min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary">
                                <option value="">{{ __('inventory.select_unit') }}</option>
                                @foreach ($units as $u)
                                    @if ($u->id !== $product->base_unit_id)
                                        <option value="{{ $u->id }}">{{ $u->name() }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('new_alt_unit_id') <span id="product-new-alt-unit-id-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="product-new-alt-conversion" class="block text-sm font-bold text-text-secondary mb-1">{{ __('inventory.conversion_factor') }}</label>
                            <input id="product-new-alt-conversion" @error('new_alt_conversion') aria-invalid="true" aria-describedby="product-new-alt-conversion-error" @enderror type="text" wire:model="new_alt_conversion" dir="ltr" placeholder="{{ __('inventory.example_conversion') }}"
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
                            <x-secondary-button type="button" wire:click="addAlternateUnit" wire:loading.attr="disabled" class="w-full whitespace-normal!">
                                {{ __('inventory.add_alternate_unit') }}
                            </x-secondary-button>
                        </div>
                    </div>

                    <!-- Existing Alternate Units Table -->
                    @if ($productUnits->isNotEmpty())
                        <div class="overflow-x-auto">
                            <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                                <thead class="bg-surface-soft border-b border-border text-text-secondary font-bold">
                                    <tr>
                                        <th class="p-2.5">{{ __('inventory.unit') }}</th>
                                        <th class="p-2.5">{{ __('inventory.conversion_factor_to_base') }} (→ {{ $product->baseUnit?->name() }})</th>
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
                                                    <span>{{ $pu->unit?->name() }}</span>
                                                    @if ($pu->is_base)
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-bold bg-primary/10 text-primary">{{ __('inventory.base_unit_badge') }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td data-label="{{ __('inventory.conversion_factor_to_base') }}" class="td-secondary p-2.5 font-mono tabular-nums">
                                                @if ($pu->is_base)
                                                    <bdi dir="ltr">1</bdi> ({{ __('inventory.base_unit_badge') }})
                                                @else
                                                    <bdi dir="ltr">1 {{ $pu->unit?->name() }} = {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($pu->conversion_to_base) }} {{ $product->baseUnit?->name() }}</bdi>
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
                                                            class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control border border-danger/30 px-3 text-danger hover:bg-danger-bg text-sm cursor-pointer">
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
            </details>
            @php($imagesOpen = $new_image || $errors->has('new_image'))
            <details id="product-images" class="entry-options" data-entry-disclosure data-auto-open="{{ $imagesOpen ? '1' : '0' }}" @if ($imagesOpen) open @endif>
                <summary>{{ __('inventory.images') }}</summary>
                <div class="space-y-3 py-2">
                    <!-- Upload input -->
                    <div class="p-4 rounded-control border-2 border-dashed border-border bg-surface-soft/40 flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-bold text-text-primary">{{ __('inventory.add_product_images') }}</p>
                            <p class="text-xs text-text-muted mt-0.5">{{ __('inventory.accepted_image_formats_hint') }}</p>
                        </div>
                        <div class="flex w-full min-w-0 flex-col items-stretch gap-2 sm:w-auto sm:items-end">
                            <input id="product-new-image" aria-label="{{ __('inventory.add_product_images') }}" @error('new_image') aria-invalid="true" aria-describedby="product-new-image-error" @enderror type="file" wire:model="new_image" accept="image/jpeg,image/png,image/webp" class="block w-full min-w-0 max-w-full text-base lg:text-sm text-text-secondary file:me-2 file:min-h-11 file:py-1.5 file:px-3 file:rounded-control file:border-0 file:text-sm file:font-semibold file:bg-primary-50 file:text-primary hover:file:bg-primary-100" />
                            <button type="button" wire:click="uploadImage" wire:loading.attr="disabled"
                                    class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary py-1.5 rounded-control border border-border-control bg-surface text-primary text-sm font-bold hover:bg-surface-soft transition-colors disabled:opacity-50">
                                {{ __('inventory.upload_image') }}
                            </button>
                        </div>
                    </div>
                    @error('new_image') <span id="product-new-image-error" role="alert" class="text-xs text-danger">{{ $message }}</span> @enderror

                    <!-- Images Grid -->
                    @if ($productImages->isNotEmpty())
                        <div class="grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-4 gap-3 pt-2">
                            @foreach ($productImages as $img)
                                <div class="flex flex-col gap-2">
                                    <img src="{{ asset('storage/' . $img->thumbnail_path) }}" alt="{{ $product->name() }}" class="h-24 w-full rounded-control object-cover" />
                                    <div class="flex flex-wrap items-center justify-center gap-2 text-sm">
                                        @if (! $img->is_primary)
                                            <button type="button" wire:click="setPrimaryImage({{ $img->id }})" wire:loading.attr="disabled" class="min-h-11 rounded-control border border-border-control px-3 py-2 text-primary hover:bg-surface-soft">
                                                {{ __('inventory.set_as_primary') }}
                                            </button>
                                        @else
                                            <span class="text-success font-bold">{{ __('inventory.primary') }}</span>
                                        @endif
                                        <button type="button" wire:click="deleteImage({{ $img->id }})" wire:loading.attr="disabled" class="min-h-11 rounded-control border border-danger/30 px-3 py-2 text-danger hover:bg-danger-bg">
                                            {{ __('inventory.delete') }}
                                        </button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </details>
        </x-card>
    @endif

    <!-- Inline Brand Modal -->
    @if ($showBrandModal)
        <x-dialog-shell :title="__('inventory.add_brand')" title-id="inline-brand-modal-title" close-action="closeCreateBrandModal" save-target="saveInlineBrand" max-width="max-w-md">
            <div data-entry-form class="space-y-3 text-sm">
                @if ($errors->hasAny(['new_brand_name_ar', 'new_brand_name_en']))
                    <x-form-attention />
                @endif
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
</div>

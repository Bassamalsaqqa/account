<div data-entry-form class="max-w-3xl mx-auto space-y-6 pb-28 md:pb-6" x-data="{
        saving: false, documentBusy: false, operationFailed: false,
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = true; })
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" @document-operation-state.window="if ($event.detail.id === $wire.$id) documentBusy = $event.detail.busy">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <x-form-attention />
    <!-- Header -->
    <div class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-text-primary flex items-center gap-2.5">
                <x-icon name="plus" class="w-6 h-6 text-primary" />
                <span>{{ __('inventory.register_opening_stock') }}</span>
            </h1>
            <p class="text-xs text-text-secondary mt-1">{{ __('inventory.opening_stock_description') }}</p>
        </div>
        <a href="{{ route('inventory.overview') }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
            <x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-0 ltr:rotate-180" />
            <span>{{ __('inventory.inventory_overview') }}</span>
        </a>
    </div>

    <!-- Messages -->
    @if ($successMessage)
        <div class="p-3.5 rounded-control bg-success-bg border border-success/30 text-success text-xs font-semibold flex items-center justify-between">
            <span role="status">{{ $successMessage }}</span>
            <button type="button" wire:click="$set('successMessage', null)" aria-label="{{ __('inventory.close') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-success hover:opacity-75" wire:loading.attr="disabled" :disabled="documentBusy || saving">&times;</button>
        </div>
    @endif
    @if ($errorMessage)
        <div class="p-3.5 rounded-control bg-danger-bg border border-danger/30 text-danger text-xs font-semibold flex items-center justify-between">
            <span role="alert">{{ $errorMessage }}</span>
            <button type="button" wire:click="$set('errorMessage', null)" aria-label="{{ __('inventory.close') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-danger hover:opacity-75" wire:loading.attr="disabled" :disabled="documentBusy || saving">&times;</button>
        </div>
    @endif

    <form novalidate @submit.prevent="run('save', [], true)" class="space-y-6">
        <x-card padding="p-4 sm:p-6" class="space-y-4 max-w-3xl">
            <h2 class="text-sm font-extrabold text-text-primary border-b border-border pb-2.5">{{ __('inventory.opening_stock_details') }}</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                <!-- Product Select -->
                <div>
                    <label for="opening-stock-product-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.product') }} <span class="text-danger">*</span></label>
                    @php
                        $selectedProd = $product_id ? $products->firstWhere('id', $product_id) : null;
                        $prodLabel = $selectedProd ? (app()->getLocale() === 'en' ? ($selectedProd->name_en ?: $selectedProd->name_ar) : $selectedProd->name_ar) . ($selectedProd->sku ? ' (' . $selectedProd->sku . ')' : '') : '';
                        $prodOptions = $products->map(fn($p) => [
                            'id' => (string) $p->id,
                            'label' => (app()->getLocale() === 'en' ? ($p->name_en ?: $p->name_ar) : $p->name_ar) . ($p->sku ? ' (' . $p->sku . ')' : ''),
                            'sublabel' => $p->sku,
                        ])->values()->all();
                    @endphp
                    <div class="flex items-start gap-1">
                        <div class="min-w-0 flex-1">
                            <x-searchable-combobox
                                id="opening-stock-product-id"
                                type="product"
                                context="inventory"
                                wire-model="product_id"
                                on-select="selectProduct"
                                :selected-id="$product_id"
                                :selected-label="$prodLabel"
                                :options="$prodOptions"
                                :placeholder="__('inventory.select_product')"
                                :aria-label="__('inventory.product')"
                                :has-error="$errors->has('product_id')"
                                required
                            />
                        </div>
                        <x-camera-scanner :compact="true" button-class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 inline-flex items-center justify-center rounded-control border border-border-control bg-surface text-primary hover:bg-surface-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary cursor-pointer" />
                    </div>
                    @error('barcode') <p role="alert" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                    @error('product_id') <p id="opening-stock-product-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Warehouse Select -->
                <div>
                    <label for="opening-stock-warehouse-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.warehouse') }} <span class="text-danger">*</span></label>
                    <x-select-input id="opening-stock-warehouse-id" wire:model.live="warehouse_id" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control text-base lg:text-sm bg-canvas focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('warehouse_id') ? 'opening-stock-warehouse-id-error' : null">
                        <option value="">— {{ __('inventory.select_warehouse') }} —</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ app()->getLocale() === 'en' ? ($w->name_en ?: $w->name_ar) : $w->name_ar }} {{ $w->is_default ? ('(' . __('inventory.default') . ')') : '' }}</option>
                        @endforeach
                    </x-select-input>
                    @error('warehouse_id') <p id="opening-stock-warehouse-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                @include('livewire.pages.inventory.partials.form-availability')

                <!-- Quantity -->
                <div>
                    <label for="opening-stock-quantity" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.quantity') }} <span class="text-danger">*</span></label>
                    <div class="flex items-center gap-2" dir="ltr">
                        <button type="button" @click="run('stepInventoryQuantity', ['down'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 rounded-control border border-border-control bg-danger-bg text-danger hover:opacity-90 active:bg-rose-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.decrease_quantity') }}">-</button>
                        <x-text-input id="opening-stock-quantity" type="text" inputmode="decimal" wire:model="quantity" dir="ltr" placeholder="0" aria-label="{{ __('inventory.quantity') }}" class="min-h-11 lg:min-h-9.5 min-w-0 w-full px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-center font-mono tabular-nums"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('quantity') ? 'true' : 'false'" :aria-describedby="$errors->has('quantity') ? 'opening-stock-quantity-error' : null" />
                        <button type="button" @click="run('stepInventoryQuantity', ['up'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 rounded-control border border-border-control bg-success-bg text-success hover:opacity-90 active:bg-emerald-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.increase_quantity') }}">+</button>
                    </div>
                    @error('quantity') <p id="opening-stock-quantity-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Unit -->
                <div>
                    <label for="opening-stock-unit-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.unit') }}</label>
                    <x-select-input id="opening-stock-unit-id" wire:model="unit_id" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control text-base lg:text-sm bg-canvas focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_id') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_id') ? 'opening-stock-unit-id-error' : null">
                        @if ($selectedProduct)
                            @foreach ($availableUnits as $u)
                                <option value="{{ $u->id }}">{{ app()->getLocale() === 'en' ? ($u->name_en ?: $u->name_ar) : $u->name_ar }} ({{ $u->code }})</option>
                            @endforeach
                        @else
                            <option value="">— {{ __('inventory.select_product_first') }} —</option>
                        @endif
                    </x-select-input>
                    @error('unit_id') <p id="opening-stock-unit-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Unit Cost -->
                <div>
                    <label for="opening-stock-unit-cost" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.unit_cost_base_currency') }} <span class="text-danger">*</span></label>
                    <x-text-input id="opening-stock-unit-cost" type="text" wire:model="unit_cost_base" dir="ltr" placeholder="0.000000"
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums focus:outline-none focus:border-primary" inputmode="decimal"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_cost_base') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_cost_base') ? 'opening-stock-unit-cost-error' : null" />
                    <span class="text-xs text-text-muted mt-0.5 block">{{ __('inventory.base_currency') }}: <bdi dir="ltr">{{ $company->base_currency_code }}</bdi></span>
                    @error('unit_cost_base') <p id="opening-stock-unit-cost-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Movement Date -->
                <div>
                    <label for="opening-stock-movement-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.opening_stock_date') }} <span class="text-danger">*</span></label>
                    <x-text-input id="opening-stock-movement-date" type="date" wire:model="movement_date" dir="ltr"
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('movement_date') ? 'true' : 'false'" :aria-describedby="$errors->has('movement_date') ? 'opening-stock-movement-date-error' : null" />
                    @error('movement_date') <p id="opening-stock-movement-date-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Lot Number (if expiry tracked) -->
                @if ($selectedProduct && $selectedProduct->track_expiry)
                    <div>
                        <label for="opening-stock-lot-number" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.lot_number') }}</label>
                        <x-text-input id="opening-stock-lot-number" type="text" wire:model="lot_number" dir="ltr" placeholder="LOT-001"
                               class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('lot_number') ? 'true' : 'false'" :aria-describedby="$errors->has('lot_number') ? 'opening-stock-lot-number-error' : null" />
                        @error('lot_number') <p id="opening-stock-lot-number-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                    </div>

                    <!-- Expiry Date -->
                    <div>
                        <label for="opening-stock-expiry-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.expiry_date') }} <span class="text-danger">*</span></label>
                        <x-text-input id="opening-stock-expiry-date" type="date" wire:model="expiry_date" dir="ltr"
                               class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('expiry_date') ? 'true' : 'false'" :aria-describedby="$errors->has('expiry_date') ? 'opening-stock-expiry-date-error' : null" />
                        @error('expiry_date') <p id="opening-stock-expiry-date-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                    </div>
                @endif
            </div>

            <!-- Reason -->
            <div class="pt-2 text-sm">
                <label for="opening-stock-reason" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.reason') }}</label>
                <x-text-input id="opening-stock-reason" type="text" wire:model="reason"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:outline-none focus:border-primary"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('reason') ? 'true' : 'false'" :aria-describedby="$errors->has('reason') ? 'opening-stock-reason-error' : null" />
                @error('reason') <p id="opening-stock-reason-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
            </div>

            <p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
            <div class="sticky bottom-[calc(5rem+env(safe-area-inset-bottom))] z-20 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface p-3 shadow-sm md:static md:shadow-none">
                <a href="{{ route('inventory.overview') }}"
                   class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-text-secondary hover:bg-surface-soft text-sm font-semibold transition-colors">
                    {{ __('common.cancel') }}
                </a>
                <button type="submit" :disabled="saving || window.isDocumentBlocked($wire)"
                        class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-5 rounded-control bg-primary text-white hover:bg-primary-hover text-sm font-bold shadow-button transition-colors disabled:opacity-50 cursor-pointer" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('inventory.save_opening_stock_generate_entry') }}</span>
                    <span wire:loading wire:target="save">{{ __('inventory.saving') }}</span>
                </button>
            </div>
        </x-card>
    </form>
</div>

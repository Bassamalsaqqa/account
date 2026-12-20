<div data-entry-form class="space-y-6 max-w-3xl mx-auto pb-28 md:pb-6" x-data="{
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
    <div class="flex items-center gap-3">
        <a href="{{ route('inventory.overview') }}" aria-label="{{ __('inventory.inventory_overview') }}"
           class="min-h-11 min-w-11 shrink-0 lg:min-w-9.5 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary p-2 rounded-control border border-border bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft transition-colors">
            <x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-0 ltr:rotate-180" />
        </a>
        <div>
            <h1 class="text-xl font-extrabold text-text-primary flex items-center gap-2">
                <x-icon name="plus" class="w-5 h-5 text-primary" />
                <span>{{ __('inventory.adjust_stock') }}</span>
            </h1>
            <p class="text-xs text-text-secondary mt-0.5">{{ __('inventory.adjustment_subtitle') }}</p>
        </div>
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

    <x-card padding="p-4 sm:p-6">
        <form novalidate @submit.prevent="run('save', [], true)" class="space-y-4 text-sm">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <!-- Product -->
                <div>
                    <label for="stock-adjustment-product-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.product') }} <span class="text-danger">*</span></label>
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
                                id="stock-adjustment-product-id"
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
                    @error('product_id') <p id="stock-adjustment-product-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Warehouse -->
                <div>
                    <label for="stock-adjustment-warehouse-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.warehouse') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-adjustment-warehouse-id" wire:model.live="warehouse_id" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('warehouse_id') ? 'stock-adjustment-warehouse-id-error' : null">
                        <option value="">{{ __('inventory.select_warehouse') }}</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ app()->getLocale() === 'en' ? ($w->name_en ?: $w->name_ar) : $w->name_ar }} {{ $w->is_default ? ('(' . __('inventory.default') . ')') : '' }}</option>
                        @endforeach
                    </x-select-input>
                    @error('warehouse_id') <p id="stock-adjustment-warehouse-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Adjustment Type -->
                <div>
                    <label for="stock-adjustment-type" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.movement_type') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-adjustment-type" wire:model.live="type" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('type') ? 'true' : 'false'" :aria-describedby="$errors->has('type') ? 'stock-adjustment-type-error' : null">
                        <option value="{{ \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE }}">{{ __('inventory.type_adjustment_increase') }}</option>
                        <option value="{{ \App\Models\StockMovement::TYPE_ADJUSTMENT_DECREASE }}">{{ __('inventory.type_adjustment_decrease') }}</option>
                        <option value="{{ \App\Models\StockMovement::TYPE_DAMAGE_OR_LOSS }}">{{ __('inventory.type_damage_or_loss') }}</option>
                    </x-select-input>
                    @error('type') <p id="stock-adjustment-type-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Movement Date -->
                <div>
                    <label for="stock-adjustment-movement-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.movement_date') }} <span class="text-danger">*</span></label>
                    <x-text-input id="stock-adjustment-movement-date" type="date" wire:model.live="movement_date" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('movement_date') ? 'true' : 'false'" :aria-describedby="$errors->has('movement_date') ? 'stock-adjustment-movement-date-error' : null" />
                    @error('movement_date') <p id="stock-adjustment-movement-date-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                @include('livewire.pages.inventory.partials.form-availability')

                <!-- Quantity -->
                <div>
                    <label for="stock-adjustment-quantity" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.quantity_delta') }} <span class="text-danger">*</span></label>
                    <div class="flex items-center gap-2" dir="ltr">
                        <button type="button" @click="run('stepInventoryQuantity', ['down'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 rounded-control border border-border-control bg-danger-bg text-danger hover:opacity-90 active:bg-rose-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.decrease_quantity') }}">-</button>
                        <x-text-input id="stock-adjustment-quantity" type="text" inputmode="decimal" wire:model="quantity" dir="ltr" placeholder="0" aria-label="{{ __('inventory.quantity') }}" class="min-h-11 lg:min-h-9.5 min-w-0 w-full px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-center font-mono tabular-nums"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('quantity') ? 'true' : 'false'" :aria-describedby="$errors->has('quantity') ? 'stock-adjustment-quantity-error' : null" />
                        <button type="button" @click="run('stepInventoryQuantity', ['up'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 min-w-11 lg:min-h-9.5 lg:min-w-9.5 rounded-control border border-border-control bg-success-bg text-success hover:opacity-90 active:bg-emerald-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.increase_quantity') }}">+</button>
                    </div>
                    @error('quantity') <p id="stock-adjustment-quantity-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Unit -->
                <div>
                    <label for="stock-adjustment-unit-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.unit') }}</label>
                    <x-select-input id="stock-adjustment-unit-id" wire:model="unit_id" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_id') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_id') ? 'stock-adjustment-unit-id-error' : null">
                        @foreach ($availableUnits as $u)
                            <option value="{{ $u->id }}">{{ app()->getLocale() === 'en' ? ($u->name_en ?: $u->name_ar) : $u->name_ar }}</option>
                        @endforeach
                    </x-select-input>
                    @error('unit_id') <p id="stock-adjustment-unit-id-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>

                <!-- Unit Cost (Increase only, Gated by canViewCost) -->
                @if ($type === \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE && $canViewCost)
                    <div>
                        <label for="stock-adjustment-unit-cost" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.unit_cost') }} (<bdi dir="ltr">{{ $company->base_currency_code }}</bdi>)</label>
                        <x-text-input id="stock-adjustment-unit-cost" type="number" step="any" wire:model="unit_cost_base" dir="ltr" placeholder="{{ __('inventory.optional_current_average_cost') }}" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums" inputmode="decimal"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_cost_base') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_cost_base') ? 'stock-adjustment-unit-cost-error' : null" />
                        @error('unit_cost_base') <p id="stock-adjustment-unit-cost-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                        <span class="text-xs text-text-muted mt-0.5 block">{{ __('inventory.optional_cost_hint') }}</span>
                    </div>
                @endif

                <!-- Lot Selection for Expiry Tracked -->
                @if ($selectedProduct && $selectedProduct->track_expiry)
                    @if ($type === \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE)
                        <!-- New lot or existing -->
                        <div>
                            <label for="stock-adjustment-lot-number" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.lot_number') }}</label>
                            <x-text-input id="stock-adjustment-lot-number" type="text" wire:model="lot_number" dir="ltr" placeholder="{{ __('inventory.lot_number_optional') }}" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('lot_number') ? 'true' : 'false'" :aria-describedby="$errors->has('lot_number') ? 'stock-adjustment-lot-number-error' : null" />
                            @error('lot_number') <p id="stock-adjustment-lot-number-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="stock-adjustment-expiry-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.expiry_date') }}</label>
                            <x-text-input id="stock-adjustment-expiry-date" type="date" wire:model="expiry_date" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('expiry_date') ? 'true' : 'false'" :aria-describedby="$errors->has('expiry_date') ? 'stock-adjustment-expiry-date-error' : null" />
                            @error('expiry_date') <p id="stock-adjustment-expiry-date-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <!-- Outbound requires lot selection -->
                        <div class="md:col-span-2">
                            @include('livewire.pages.inventory.partials.lot-picker', ['lotLabel' => __('inventory.select_affected_lot')])
                        </div>
                    @endif
                @endif

                <!-- Reason (Mandatory) -->
                <div class="md:col-span-2">
                    <label for="stock-adjustment-reason" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.reason') }} <span class="text-danger">*</span></label>
                    <x-textarea-input id="stock-adjustment-reason" wire:model="reason" rows="2" placeholder="{{ __('inventory.adjustment_reason_placeholder') }}" class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('reason') ? 'true' : 'false'" :aria-describedby="$errors->has('reason') ? 'stock-adjustment-reason-error' : null"></x-textarea-input>
                    @error('reason') <p id="stock-adjustment-reason-error" role="alert" class="mt-1 text-danger text-xs">{{ $message }}</p> @enderror
                </div>
            </div>

            <p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
            <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-2 border-t border-border bg-surface p-3 shadow-sm md:static md:shadow-none">
                <a href="{{ route('inventory.overview') }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-text-secondary hover:bg-surface-soft font-semibold text-sm">
                    {{ __('inventory.cancel') }}
                </a>
                <button type="submit" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
                        class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-5 rounded-control bg-primary text-white hover:bg-primary-hover font-bold text-sm shadow-button transition-colors disabled:opacity-50 cursor-pointer">
                    <span wire:loading.remove wire:target="save">{{ __('inventory.save_stock_adjustment') }}</span>
                    <span wire:loading wire:target="save">{{ __('inventory.saving') }}</span>
                </button>
            </div>
        </form>
    </x-card>
</div>

<div data-entry-form class="max-w-3xl mx-auto space-y-4 pb-28 md:pb-6" x-data="{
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
    @php
        $prefix = 'opening-stock';
        $backUrl = route($canBrowseStock ? 'inventory.overview' : 'dashboard');
        $backLabel = __($canBrowseStock ? 'stock_workflow.current' : 'stock_workflow.home');
    @endphp
    @include('livewire.pages.inventory.partials.entry-header', [
        'title' => __('stock_workflow.opening'),
        'hint' => __('stock_workflow.opening_hint'),
    ])

    <x-card padding="p-4 sm:p-6" class="space-y-4">
        @include('livewire.pages.inventory.partials.product-picker')
        <form novalidate @submit.prevent="run('save', [], true)" class="space-y-4 text-sm">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <!-- Warehouse Select -->
                <div class="md:col-span-2">
                    <label for="opening-stock-warehouse-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.warehouse') }} <span class="text-danger">*</span></label>
                    <x-select-input id="opening-stock-warehouse-id" wire:model.live="warehouse_id" required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control text-base lg:text-sm bg-canvas focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('warehouse_id') ? 'opening-stock-warehouse-id-error' : null">
                        <option value="">— {{ __('inventory.select_warehouse') }} —</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ $w->name() }} {{ $w->is_default ? ('(' . __('inventory.default') . ')') : '' }}</option>
                        @endforeach
                    </x-select-input>
                    @error('warehouse_id') <p id="opening-stock-warehouse-id-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                @include('livewire.pages.inventory.partials.form-availability')

                @include('livewire.pages.inventory.partials.quantity-unit', [
                    'quantityLabel' => __('stock_workflow.opening_qty'),
                ])

                <!-- Unit Cost -->
                <div>
                    <label for="opening-stock-unit-cost" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.base_cost') }} @if ($selectedProduct?->baseUnit) · {{ $selectedProduct->baseUnit->name() }} @endif <span class="text-danger">*</span></label>
                    <x-text-input id="opening-stock-unit-cost" type="text" wire:model="unit_cost_base" dir="ltr" placeholder="0.00" required
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums focus:outline-none focus:border-primary" inputmode="decimal" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_cost_base') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_cost_base') ? 'opening-stock-unit-cost-error' : null" />
                    <span class="text-xs text-text-muted mt-0.5 block">{{ __('inventory.base_currency') }}: <bdi dir="ltr">{{ $company->base_currency_code }}</bdi></span>
                    @error('unit_cost_base') <p id="opening-stock-unit-cost-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                <!-- Movement Date -->
                <div>
                    <label for="opening-stock-movement-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.opening_stock_date') }} <span class="text-danger">*</span></label>
                    <x-text-input id="opening-stock-movement-date" type="date" wire:model="movement_date" required dir="ltr"
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('movement_date') ? 'true' : 'false'" :aria-describedby="$errors->has('movement_date') ? 'opening-stock-movement-date-error' : null" />
                    @error('movement_date') <p id="opening-stock-movement-date-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                <!-- Lot Number (if expiry tracked) -->
                @if ($selectedProduct && $selectedProduct->track_expiry)
                    <div>
                        <label for="opening-stock-lot-number" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.lot_number_optional') }}</label>
                        <x-text-input id="opening-stock-lot-number" type="text" wire:model="lot_number" dir="ltr" placeholder="LOT-001"
                               class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('lot_number') ? 'true' : 'false'" :aria-describedby="$errors->has('lot_number') ? 'opening-stock-lot-number-error' : null" />
                        @error('lot_number') <p id="opening-stock-lot-number-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                    </div>

                    <!-- Expiry Date -->
                    <div>
                        <label for="opening-stock-expiry-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.expiry_date') }} <span class="text-danger">*</span></label>
                        <x-text-input id="opening-stock-expiry-date" type="date" wire:model="expiry_date" required dir="ltr"
                               class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('expiry_date') ? 'true' : 'false'" :aria-describedby="$errors->has('expiry_date') ? 'opening-stock-expiry-date-error' : null" />
                        @error('expiry_date') <p id="opening-stock-expiry-date-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                    </div>
                @endif
            </div>

            <!-- Optional reason -->
            <div class="pt-2 text-sm">
                <label for="opening-stock-reason" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.optional_reason') }}</label>
                <x-text-input id="opening-stock-reason" type="text" wire:model="reason"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('reason') ? 'true' : 'false'" :aria-describedby="$errors->has('reason') ? 'opening-stock-reason-error' : null" />
                @error('reason') <p id="opening-stock-reason-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
            </div>

            @include('livewire.pages.inventory.partials.entry-actions', ['saveLabel' => __('stock_workflow.save_opening')])
        </form>
    </x-card>
</div>

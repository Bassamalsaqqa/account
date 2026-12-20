<div data-entry-form class="space-y-4 max-w-3xl mx-auto pb-28 md:pb-6" x-data="{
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
        $prefix = 'stock-adjustment';
        $backUrl = route($canBrowseStock ? 'inventory.overview' : 'dashboard');
        $backLabel = __($canBrowseStock ? 'stock_workflow.current' : 'stock_workflow.home');
    @endphp
    @include('livewire.pages.inventory.partials.entry-header', [
        'title' => __('stock_workflow.adjust'),
        'hint' => __('stock_workflow.adjust_hint'),
    ])

    <x-card padding="p-4 sm:p-6" class="space-y-4">
        @include('livewire.pages.inventory.partials.product-picker')
        <form novalidate @submit.prevent="run('save', [], true)" class="space-y-4 text-sm">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <!-- Warehouse -->
                <div class="md:col-span-2">
                    <label for="stock-adjustment-warehouse-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.warehouse') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-adjustment-warehouse-id" wire:model.live="warehouse_id" required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('warehouse_id') ? 'stock-adjustment-warehouse-id-error' : null">
                        <option value="">{{ __('inventory.select_warehouse') }}</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ $w->name() }} {{ $w->is_default ? ('(' . __('inventory.default') . ')') : '' }}</option>
                        @endforeach
                    </x-select-input>
                    @error('warehouse_id') <p id="stock-adjustment-warehouse-id-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                <!-- Adjustment Type -->
                <div>
                    <label for="stock-adjustment-type" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.movement_type') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-adjustment-type" wire:model.live="type" required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('type') ? 'true' : 'false'" :aria-describedby="$errors->has('type') ? 'stock-adjustment-type-error' : null">
                        <option value="{{ \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE }}">{{ __('stock_workflow.increase') }}</option>
                        <option value="{{ \App\Models\StockMovement::TYPE_ADJUSTMENT_DECREASE }}">{{ __('stock_workflow.decrease') }}</option>
                        <option value="{{ \App\Models\StockMovement::TYPE_DAMAGE_OR_LOSS }}">{{ __('stock_workflow.loss') }}</option>
                    </x-select-input>
                    @error('type') <p id="stock-adjustment-type-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                <!-- Movement Date -->
                <div>
                    <label for="stock-adjustment-movement-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.movement_date') }} <span class="text-danger">*</span></label>
                    <x-text-input id="stock-adjustment-movement-date" type="date" wire:model.live="movement_date" required dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('movement_date') ? 'true' : 'false'" :aria-describedby="$errors->has('movement_date') ? 'stock-adjustment-movement-date-error' : null" />
                    @error('movement_date') <p id="stock-adjustment-movement-date-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                @include('livewire.pages.inventory.partials.form-availability')

                @include('livewire.pages.inventory.partials.quantity-unit', [
                    'quantityLabel' => __($type === \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE ? 'stock_workflow.add_qty' : 'stock_workflow.remove_qty'),
                ])

                <!-- Unit Cost (Increase only, Gated by canViewCost) -->
                @if ($type === \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE && $canViewCost)
                    <div>
                        <label for="stock-adjustment-unit-cost" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.base_cost') }} @if ($selectedProduct?->baseUnit) · {{ $selectedProduct->baseUnit->name() }} @endif (<bdi dir="ltr">{{ $company->base_currency_code }}</bdi>)</label>
                        <x-text-input id="stock-adjustment-unit-cost" type="text" wire:model="unit_cost_base" dir="ltr" placeholder="{{ __('inventory.optional_current_average_cost') }}" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums" inputmode="decimal" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_cost_base') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_cost_base') ? 'stock-adjustment-unit-cost-error' : null" />
                        @error('unit_cost_base') <p id="stock-adjustment-unit-cost-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                        <span class="text-xs text-text-muted mt-0.5 block">{{ __('stock_workflow.average_hint') }}</span>
                    </div>
                @endif

                <!-- Lot Selection for Expiry Tracked -->
                @if ($selectedProduct && $selectedProduct->track_expiry)
                    @if ($type === \App\Models\StockMovement::TYPE_ADJUSTMENT_INCREASE)
                        <!-- New lot -->
                        <div>
                            <label for="stock-adjustment-lot-number" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.lot_number_optional') }}</label>
                            <x-text-input id="stock-adjustment-lot-number" type="text" wire:model="lot_number" dir="ltr" placeholder="{{ __('inventory.lot_number_optional') }}" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('lot_number') ? 'true' : 'false'" :aria-describedby="$errors->has('lot_number') ? 'stock-adjustment-lot-number-error' : null" />
                            @error('lot_number') <p id="stock-adjustment-lot-number-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="stock-adjustment-expiry-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.expiry_date') }}</label>
                            <x-text-input id="stock-adjustment-expiry-date" type="date" wire:model="expiry_date" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('expiry_date') ? 'true' : 'false'" :aria-describedby="$errors->has('expiry_date') ? 'adjust-expiry-hint stock-adjustment-expiry-date-error' : 'adjust-expiry-hint'" />
                            <p id="adjust-expiry-hint" class="mt-1 text-sm text-text-secondary">{{ __('stock_workflow.unknown_hint') }}</p>
                            @error('expiry_date') <p id="stock-adjustment-expiry-date-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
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
                    <x-textarea-input id="stock-adjustment-reason" wire:model="reason" required rows="2" placeholder="{{ __('inventory.adjustment_reason_placeholder') }}" class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('reason') ? 'true' : 'false'" :aria-describedby="$errors->has('reason') ? 'stock-adjustment-reason-error' : null"></x-textarea-input>
                    @error('reason') <p id="stock-adjustment-reason-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>
            </div>

            @include('livewire.pages.inventory.partials.entry-actions', ['saveLabel' => __('stock_workflow.save_adjust')])
        </form>
    </x-card>
</div>

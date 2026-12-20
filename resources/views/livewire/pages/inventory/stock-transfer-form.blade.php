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
        $prefix = 'stock-transfer';
        $backUrl = route($canBrowseStock ? 'inventory.overview' : 'dashboard');
        $backLabel = __($canBrowseStock ? 'stock_workflow.current' : 'stock_workflow.home');
    @endphp
    @include('livewire.pages.inventory.partials.entry-header', [
        'title' => __('stock_workflow.transfer'),
        'hint' => __('stock_workflow.transfer_hint'),
    ])

    <x-card padding="p-4 sm:p-6" class="space-y-4">
        @include('livewire.pages.inventory.partials.product-picker')
        <form novalidate @submit.prevent="run('save', [], true)" class="space-y-4 text-sm">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <!-- Source Warehouse -->
                <div>
                    <label for="stock-transfer-source-warehouse" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.from') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-transfer-source-warehouse" wire:model.live="source_warehouse_id" required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('source_warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('source_warehouse_id') ? 'stock-transfer-source-warehouse-error' : null">
                        <option value="">{{ __('inventory.select_source_warehouse') }}</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}">{{ $w->name() }}</option>
                        @endforeach
                    </x-select-input>
                    @error('source_warehouse_id') <p id="stock-transfer-source-warehouse-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                <!-- Destination Warehouse -->
                <div>
                    <label for="stock-transfer-destination-warehouse" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.to') }} <span class="text-danger">*</span></label>
                    <x-select-input id="stock-transfer-destination-warehouse" wire:model.live="destination_warehouse_id" required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('destination_warehouse_id') ? 'true' : 'false'" :aria-describedby="$errors->has('destination_warehouse_id') ? 'stock-transfer-destination-warehouse-error' : null">
                        <option value="">{{ __('inventory.select_destination_warehouse') }}</option>
                        @foreach ($warehouses as $w)
                            @if ($w->id !== (int) $source_warehouse_id)
                                <option value="{{ $w->id }}">{{ $w->name() }}</option>
                            @endif
                        @endforeach
                    </x-select-input>
                    @error('destination_warehouse_id') <p id="stock-transfer-destination-warehouse-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                @if ($warehouses->count() < 2)
                    <p role="status" class="text-sm text-warning md:col-span-2">{{ __('stock_workflow.two_warehouses') }}</p>
                @endif

                <!-- Movement Date -->
                <div class="md:col-span-2">
                    <label for="stock-transfer-movement-date" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.movement_date') }} <span class="text-danger">*</span></label>
                    <x-text-input id="stock-transfer-movement-date" type="date" wire:model="movement_date" required dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('movement_date') ? 'true' : 'false'" :aria-describedby="$errors->has('movement_date') ? 'stock-transfer-movement-date-error' : null" />
                    @error('movement_date') <p id="stock-transfer-movement-date-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>

                @include('livewire.pages.inventory.partials.form-availability')

                @include('livewire.pages.inventory.partials.quantity-unit', [
                    'quantityLabel' => __('stock_workflow.transfer_qty'),
                ])

                <!-- Lot Selection for Expiry Tracked -->
                @if ($selectedProduct && $selectedProduct->track_expiry)
                    <div class="md:col-span-2">
                        @include('livewire.pages.inventory.partials.lot-picker', ['lotLabel' => __('inventory.select_lot_to_transfer')])
                    </div>
                @endif

                <!-- Reason (Optional) -->
                <div class="md:col-span-2">
                    <label for="stock-transfer-reason" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('stock_workflow.optional_reason') }}</label>
                    <x-textarea-input id="stock-transfer-reason" wire:model="reason" rows="2" placeholder="{{ __('inventory.transfer_reason_notes') }}" class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:outline-none focus:border-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('reason') ? 'true' : 'false'" :aria-describedby="$errors->has('reason') ? 'stock-transfer-reason-error' : null"></x-textarea-input>
                    @error('reason') <p id="stock-transfer-reason-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
                </div>
            </div>

            @include('livewire.pages.inventory.partials.entry-actions', ['saveLabel' => __('stock_workflow.save_transfer')])
        </form>
    </x-card>
</div>

<div data-entry-form class="mx-auto space-y-4 pb-4"
     x-data="{
         saving: false, documentBusy: false, operationBlocked: window.isDocumentBlocked($wire), operationFailed: false,
         edited: false, discardOnce: false, lastField: null, stopListening: null,
         init() {
             this.edited = Boolean($wire.aiFormToken);
             this.stopListening = $wire.$interceptMessage(({ message, onSuccess }) => {
                 onSuccess(({ payload, onRender }) => {
                     if (payload.effects?.redirect) this.edited = false;
                     else if ([...message.actions].some(action => action.name === 'cancelPreview' || action.name === 'confirmPost')) {
                         // The editor actions are recreated when the preview closes.
                         onRender(() => {
                             if ($wire.showPreview || document.activeElement !== document.body) return;
                             const button = $wire.$el.querySelector('#invoice-actions [data-mobile-confirm]');
                             if (button && !button.disabled) {
                                 button.focus();
                                 if ($wire.$el.querySelector('#invoice-review-error')) {
                                     $wire.$el.querySelector('#invoice-actions').scrollIntoView({block: 'center', behavior: 'instant'});
                                 }
                             }
                             else $wire.$el.querySelector('#invoice-actions')?.focus();
                         });
                     }
                     else if ([...message.actions].some(action => action.name === 'saveQuickCustomer')) {
                         onRender(() => { if (!$wire.showQuickCustomerModal) this.edited = true; });
                     }
                 });
             });
         },
         destroy() { this.stopListening?.(); },
         canEdit() {
             if (this.saving || window.isDocumentBlocked($wire) || $wire.showPreview || $wire.showQuickCustomerModal || $wire.showQuickProductModal) return false;
             if ([...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length)) return false;
             if ($wire.$el.dataset.rowMutationBusy !== 'true') return true;
             const status = $wire.$el.querySelector('[data-row-mutation-status]');
             if (status) status.textContent = status.dataset.retryLabel;
             return false;
         },
         handleSaveDraft() {
             if (!this.canEdit()) return;
             this.saving = true;
             window.enqueueDocumentOperation($wire, 'saveDraft').catch(() => { this.operationFailed = true; }).finally(() => { this.saving = false; });
         },
         describeItem() {
             if (!this.canEdit() || this.documentBusy) return;
             window.enqueueDocumentOperation($wire, 'addLine', [true]).then(() => {
                 this.$nextTick(() => {
                     const input = document.getElementById('invoice-line-' + $wire.descriptionRowKey + '-item-description');
                     if (!input) return;
                     input.closest('details').open = true;
                     input.focus();
                 });
             }).catch(() => { this.operationFailed = true; });
         }
     }"
     @input="if (!$event.target.closest('[role=dialog], [role=combobox], #invoice-barcodeSearch')) edited = true"
     @click="if ($event.target.closest('[data-touch-stepper] button')) edited = true"
     @combobox-selected="edited = true" @combobox-cleared="edited = true"
     @document-row-mutation-settled="edited = true"
     @focusin="if (!$event.target.closest('[role=dialog]')) lastField = $event.target.closest('[data-document-row]') ? $event.target : null"
     @pageshow.window="if ($event.persisted && document.activeElement === document.body && lastField?.isConnected) lastField.focus({ preventScroll: true })"
     @beforeunload.window="if (discardOnce) { discardOnce = false; } else if (edited || $wire.$el.dataset.rowMutationBusy === 'true' || $wire.showQuickProductModal || $wire.showQuickCustomerModal) { $event.preventDefault(); $event.returnValue = true; }"
     @document-operation-state.window="if ($event.detail.id === $wire.$id) {
         documentBusy = $event.detail.busy || $event.detail.recovering;
         operationBlocked = $event.detail.blocked;
         if (documentBusy || $event.detail.blocked) edited = true;
         else operationFailed = false;
     }"
     @keydown.window.prevent.ctrl.s="if (!$event.repeat) handleSaveDraft()"
     @keydown.window.prevent.meta.s="if (!$event.repeat) handleSaveDraft()"
     @keydown.window.prevent.alt.n="if (!$event.repeat && canEdit()) document.getElementById('invoice-product-search')?.focus()">
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <!-- Header -->
    <div class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-text-primary">
                {{ $isEditing ? __('sales.edit_invoice_draft') : __('sales.new_invoice') }}
            </h1>
            @if ($isEditing)
                <p class="text-xs text-text-secondary mt-1"><bdi dir="ltr">{{ $invoice->invoice_number ?? __('sales.draft') }}</bdi></p>
            @endif
        </div>

        <x-document-back :href="$isEditing ? route('invoices.show', $invoice->public_id) : route('invoices.index')"
                         :editing="$isEditing" :preview="$showPreview" />
    </div>

    @if ($creditLimitWarning)
        <div role="status" class="rounded-card border border-warning/30 bg-warning/10 p-3 text-sm text-text-primary">
            {{ __('sales.credit_limit_warning') }}
        </div>
    @endif

    @if ($previewError && ($showPreview || $draftConflict))
        <div role="alert" class="rounded-card border border-danger/30 bg-danger/10 p-3 text-xs text-danger font-medium flex items-center justify-between">
            <span>{{ $previewError }}</span>
            @if ($invoice && $draftConflict)
                <a class="touch-action font-bold underline" href="{{ route('invoices.show', $invoice->public_id) }}">{{ __('workflow.open') }}</a>
            @endif
            <button type="button" wire:click="$set('previewError', null)" aria-label="{{ __('workflow.close') }}" class="min-h-11 min-w-11 text-danger font-bold cursor-pointer">×</button>
        </div>
    @endif

    <x-form-attention :summarize-fields="['lines.*.quantity']" :quick-create-open="$showQuickCustomerModal || $showQuickProductModal" />
    @include('livewire.ai.unsaved-notice')

    <div wire:key="invoice-workspace" @include('livewire.partials.sales-preview-attributes')
         class="document-workspace grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(21rem,33%)]">
        <section wire:key="invoice-cart" aria-label="{{ __('sales.invoice_details') }}"
                 class="trade-cart min-w-0 space-y-3
                        [&_#invoice-scan_[data-row-mutation-action]]:border [&_#invoice-scan_[data-row-mutation-action]]:border-border-control
                        [&_#invoice-scan_[data-row-mutation-action]]:bg-surface [&_#invoice-scan_[data-row-mutation-action]]:text-primary">
            <div class="trade-panel trade-party">
                <!-- Customer -->
                <div>
                    <div class="flex flex-wrap items-baseline gap-x-2 mb-1">
                        <label for="invoice-customer-id" class="text-sm font-bold text-text-primary">
                            {{ __('sales.invoice_customer') }} <span class="text-danger">*</span>
                        </label>
                    </div>
                    @php
                        $customerLabel = $selectedCustomer ? $selectedCustomer->displayName() . ' (' . ($selectedCustomer->default_currency_code ?? $baseCurrencyCode) . ')' : '';
                    @endphp
                    <div class="party-picker">
                        <x-searchable-combobox
                            id="invoice-customer-id"
                            type="customer"
                            context="sales"
                            wire-model="customer_id"
                            :selected-id="$customer_id"
                            :selected-label="$customerLabel"
                            :placeholder="__('sales.invoice_select_customer')"
                            :aria-label="__('sales.invoice_customer')"
                            :has-error="$errors->has('customer_id')"
                            required
                        />
                        @if ($canManageCustomers)
                            <button type="button" id="invoice-create-customer" wire:click="openQuickCustomerModal" class="party-create-button" aria-haspopup="dialog" wire:loading.attr="disabled" wire:target="openQuickCustomerModal" :disabled="documentBusy || saving">
                                <span aria-hidden="true">+</span> <span class="party-create-label">{{ __('sales.invoice_new_customer') }}</span>
                            </button>
                        @endif
                    </div>
                    @error('customer_id') <span id="invoice-customer-id-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>

                @include('livewire.pages.sales.partials.invoice-defaults')
            </div>
            <div class="trade-panel">
                @include('livewire.partials.trade-item-search', [
                    'prefix' => 'invoice',
                    'context' => 'sales',
                    'searchHint' => __('sales.find_product'),
                    'searchLabel' => __('sales.search_products'),
                    'entryCount' => $hideStarter ? 0 : count($lines),
                ])
                <p data-row-mutation-status data-retry-label="{{ __('workflow.retry_after_line_update') }}" data-busy-label="{{ __('workflow.updating_lines') }}" role="status" class="text-sm text-text-secondary empty:hidden"></p>

                @if ($hideStarter || !$lines)
                    <x-draft-operation-feedback />
                    <div class="grid justify-items-center gap-2 py-6 text-text-secondary">
                        <x-icon name="box" class="size-7" aria-hidden="true" />
                        <p>{{ __('sales.invoice_empty') }}</p>
                    </div>
                @else
                    @include('livewire.pages.sales.partials.invoice-lines')
                @endif

                @include('livewire.pages.sales.partials.invoice-discount')

                @php
                    $hasOptionalErrors = $errors->hasAny(['terms', 'notes']);
                    $optionalDetailsOpen = $hasOptionalErrors
                        || trim((string) ($terms ?? '')) !== ''
                        || trim((string) ($notes ?? '')) !== '';
                @endphp
                <details id="invoice-optional-details" class="entry-options" data-entry-disclosure data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}" @if ($optionalDetailsOpen) open @endif>
                    <summary>{{ __('sales.invoice_options') }}</summary>
                    <div class="space-y-4 pt-3">
                        @if ($canChangePrice)
                            <button type="button" data-row-mutation-action @click="describeItem()"
                                    :disabled="documentBusy || saving" class="min-h-11 rounded-control text-sm font-semibold text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                                {{ __('sales.describe_unlisted_item') }}
                            </button>
                        @endif
                        <div>
                            <label for="invoice-terms" class="block text-sm font-semibold text-text-primary mb-1.5">
                                {{ __('sales.terms') }}
                            </label>
                            <textarea id="invoice-terms" wire:model="terms" @error('terms') aria-invalid="true" aria-describedby="invoice-terms-error" @enderror
                                      rows="3"
                                      class="w-full p-2.5 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving"></textarea>
                            @error('terms') <span id="invoice-terms-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="invoice-notes" class="block text-sm font-semibold text-text-primary mb-1.5">
                                {{ __('sales.notes') }}
                            </label>
                            <textarea id="invoice-notes" wire:model="notes" @error('notes') aria-invalid="true" aria-describedby="invoice-notes-error" @enderror
                                      rows="2"
                                      class="w-full p-2.5 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving"></textarea>
                            @error('notes') <span id="invoice-notes-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                    </div>
                </details>
            </div>
        </section>

        <section wire:key="invoice-summary" aria-label="{{ __('sales.invoice_summary') }}" class="trade-summary min-w-0 rounded-card bg-surface">
            <div class="trade-summary-body space-y-3">
                <x-sales-preview class="space-y-1 text-sm">
                    @include('livewire.pages.sales.partials.invoice-totals')
                </x-sales-preview>

                @include('livewire.partials.immediate-sale-settlement')
            </div>

            @if (! $showPreview)
                <div id="invoice-actions" tabindex="-1">
                    @php($reviewError = $draftConflict ? null : $previewError)
                    @if ($reviewError)
                        <div role="alert" class="flex items-center gap-2 bg-danger-bg px-3 py-2 text-sm font-medium text-danger">
                            <span id="invoice-review-error" class="min-w-0 flex-1 wrap-anywhere">{{ $reviewError }}</span>
                            <button type="button" wire:click="$set('previewError', null)" aria-label="{{ __('workflow.close') }}" class="min-h-11 min-w-11 font-bold">×</button>
                        </div>
                    @endif
                    <x-document-mobile-actions integrated :review-first="$needsFreshReview || (bool) $reviewError || $this->requiresPaymentReview()" :confirm-description="$reviewError ? 'invoice-review-error' : null" :empty-label="($hideStarter || !$lines) ? __('sales.choose_item') : null" :total="$previewGrandTotal" :currency="$currency_code" :valid="$documentTotalsValid" :can-confirm="$canPost" :confirm-label="__('commands.review_post')" />
                </div>
            @endif
        </section>
    </div>

    @if ($showPreview && $previewData)
        <x-sales-command-preview :preview="$previewData" :invoice="$invoice" :currency="$currency_code" confirm-action="confirmPost" cancel-action="cancelPreview" cancel-return-id="" />
    @endif

    @include('livewire.partials.quick-customer-modal')
    @include('livewire.partials.quick-product-modal')
</div>

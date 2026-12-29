<div data-entry-form class="mx-auto space-y-4 pb-4"
     x-data="{
         saving: false, documentBusy: false, operationBlocked: window.isDocumentBlocked($wire), operationFailed: false,
         edited: false, lastField: null, stopListening: null,
         init() {
             this.stopListening = $wire.$interceptMessage(({ message, onSuccess }) => {
                 onSuccess(({ payload, onRender }) => {
                     if (payload.effects?.redirect) this.edited = false;
                     else if ([...message.actions].some(action => action.name === 'saveQuickCustomer')) {
                         onRender(() => { if (!$wire.showQuickCustomerModal) this.edited = true; });
                     }
                 });
             });
         },
         destroy() { this.stopListening?.(); },
         canEdit() {
             if (this.saving || window.isDocumentBlocked($wire) || $wire.showQuickCustomerModal || $wire.showQuickProductModal) return false;
             if ([...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length)) return false;
             if ($wire.$el.dataset.rowMutationBusy !== 'true') return true;
             const status = $wire.$el.querySelector('[data-row-mutation-status]');
             if (status) status.textContent = status.dataset.retryLabel;
             return false;
         },
         handleSaveDraft() {
             if (!this.canEdit()) return;
             this.saving = true;
             this.operationFailed = false;
             window.enqueueDocumentOperation($wire, 'saveDraft').catch(() => { this.operationFailed = true; }).finally(() => { this.saving = false; });
         },
         describeItem() {
             if (!this.canEdit() || this.documentBusy) return;
             this.operationFailed = false;
             window.enqueueDocumentOperation($wire, 'addLine', [true]).then(() => {
                 this.$nextTick(() => {
                     const input = document.getElementById('quotation-line-' + $wire.descriptionRowKey + '-description');
                     if (!input) return;
                     input.closest('details').open = true;
                     input.focus();
                 });
             }).catch(() => { this.operationFailed = true; });
         }
     }"
     @input="if (!$event.target.closest('[role=dialog], [role=combobox], #quotation-barcodeSearch')) edited = true"
     @click="if ($event.target.closest('[data-touch-stepper] button')) edited = true"
     @combobox-selected="edited = true" @combobox-cleared="edited = true"
     @document-row-mutation-settled="edited = true"
     @focusin="if (!$event.target.closest('[role=dialog]')) lastField = $event.target.closest('[data-document-row]') ? $event.target : null"
     @pageshow.window="if ($event.persisted && document.activeElement === document.body && lastField?.isConnected) lastField.focus({ preventScroll: true })"
     @beforeunload.window="if (edited || $wire.showQuickProductModal || $wire.showQuickCustomerModal) { $event.preventDefault(); $event.returnValue = true; }"
     @document-operation-state.window="if ($event.detail.id === $wire.$id) {
         documentBusy = $event.detail.busy || $event.detail.recovering;
         operationBlocked = $event.detail.blocked;
     }"
     @keydown.window.prevent.ctrl.s="if (!$event.repeat) handleSaveDraft()"
     @keydown.window.prevent.meta.s="if (!$event.repeat) handleSaveDraft()"
     @keydown.window.prevent.alt.n="if (!$event.repeat && canEdit()) document.getElementById('quotation-product-search')?.focus()">
    <header class="flex items-center justify-between gap-3">
        <div class="min-w-0 wrap-anywhere">
            <h1 class="text-xl sm:text-2xl font-bold text-text-primary">{{ $isEditing ? __('sales.edit_quotation') : __('sales.new_quotation') }}</h1>
            @if ($isEditing)
                <bdi dir="ltr" class="text-sm tabular-nums text-text-secondary">{{ $quotation->quotation_number }}</bdi>
            @endif
        </div>
        @include('livewire.pages.sales.partials.quotation-back', [
            'fallback' => $isEditing ? route('quotations.show', $quotation->public_id) : route('quotations.index'),
            'row' => $quotation?->public_id,
        ])
    </header>

    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <x-form-attention :summarize-fields="['lines.*.quantity']" :quick-create-open="$showQuickCustomerModal || $showQuickProductModal"
                      :inline-fields="['issue_date', 'expiry_date']" />
    @if ($hideStarter || !$lines)
        <x-draft-operation-feedback />
    @endif

    {{-- Only the explicit draft button and shortcuts enter the operation queue. Enter belongs to the picker or scanner. --}}
    <form wire:key="quotation-workspace" @include('livewire.partials.sales-preview-attributes')
          novalidate @submit.prevent="$event.stopPropagation()"
          class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(21rem,33%)]">
        <section wire:key="quotation-cart" aria-label="{{ __('sales.quotation_details') }}"
                 class="@container min-w-0 rounded-card bg-surface p-3 sm:p-4 space-y-3
                        [&_#quotation-scan_[data-row-mutation-action]]:border [&_#quotation-scan_[data-row-mutation-action]]:border-border-control
                        [&_#quotation-scan_[data-row-mutation-action]]:bg-surface [&_#quotation-scan_[data-row-mutation-action]]:text-primary">
            @include('livewire.partials.trade-item-search', [
                'prefix' => 'quotation',
                'context' => 'quotation',
                'searchHint' => __('sales.find_product'),
                'searchLabel' => __('sales.search_products'),
            ])
            <p data-row-mutation-status data-retry-label="{{ __('workflow.retry_after_line_update') }}" data-busy-label="{{ __('workflow.updating_lines') }}" role="status" class="text-sm text-text-secondary empty:hidden"></p>
            @error('lines') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
            @include('livewire.pages.sales.partials.quotation-lines')

            <button type="button" data-row-mutation-action @click="describeItem()" :disabled="documentBusy || saving"
                    class="touch-action text-sm font-semibold text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                + {{ __('quotation.describe') }}
            </button>
            @include('livewire.pages.sales.partials.quotation-defaults')

            @php
                $optionalDetailsOpen = $errors->hasAny(['terms', 'notes']) || filled($notes) || ($isEditing && filled($terms));
            @endphp
            <details id="quotation-optional-details" class="entry-options" data-entry-disclosure data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}" @if ($optionalDetailsOpen) open @endif>
                <summary>{{ __('quotation.terms_notes') }}</summary>
                @foreach (['terms' => 3, 'notes' => 2] as $field => $rows)
                    <div class="pt-3">
                        <label for="quotation-{{ $field }}" class="block text-sm font-semibold text-text-primary mb-1">{{ __('sales.'.$field) }}</label>
                        <textarea id="quotation-{{ $field }}" wire:model="{{ $field }}" rows="{{ $rows }}"
                                  @error($field) aria-invalid="true" aria-describedby="quotation-{{ $field }}-error" @enderror
                                  class="w-full p-2.5 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="documentBusy || saving"></textarea>
                        @error($field) <span id="quotation-{{ $field }}-error" role="alert" class="mt-1 block text-sm text-danger">{{ $message }}</span> @enderror
                    </div>
                @endforeach
            </details>
        </section>

        <section wire:key="quotation-summary" aria-label="{{ __('quotation.summary') }}" class="min-w-0 rounded-card bg-surface p-3 sm:p-4 space-y-3">
            <div>
                <div class="flex flex-wrap items-baseline gap-x-2 mb-1">
                    <label for="quotation-customer-id" class="text-sm font-bold text-text-primary">
                        {{ __('quotation.customer') }} <span class="text-danger">*</span>
                    </label>
                    @if ($selectedCustomer)
                        <bdi class="min-w-0 wrap-anywhere text-sm font-semibold">{{ $selectedCustomer->displayName() }}</bdi>
                    @endif
                </div>
                <div class="party-picker">
                    <x-searchable-combobox id="quotation-customer-id" type="customer" context="quotation" wire-model="customer_id"
                        :selected-id="$customer_id"
                        :selected-label="$selectedCustomer ? $selectedCustomer->displayName().' ('.($selectedCustomer->default_currency_code ?? $baseCurrencyCode).')' : ''"
                        :placeholder="__('quotation.select_customer')" :aria-label="__('quotation.customer')"
                        :has-error="$errors->has('customer_id')" required />
                    @if ($canManageCustomers)
                        <button type="button" id="quotation-create-customer" wire:click="openQuickCustomerModal" aria-haspopup="dialog"
                                class="party-create-button" wire:loading.attr="disabled" wire:target="openQuickCustomerModal" :disabled="documentBusy || saving">
                            + {{ __('quotation.new_customer') }}
                        </button>
                    @endif
                </div>
                @error('customer_id') <span id="quotation-customer-id-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>

            @include('livewire.pages.sales.partials.quotation-discount')
            <x-sales-preview>
                @if ($documentTotalsValid)
                    @include('livewire.pages.sales.partials.quotation-totals', [
                        'subtotal' => $previewSubtotal, 'discount' => $previewDiscountTotal, 'tax' => $previewTaxTotal,
                        'total' => $previewGrandTotal, 'currency' => $currency_code, 'scope' => $discount_scope, 'preview' => true,
                    ])
                @else
                    <p role="status" class="text-sm text-text-secondary">{{ $hideStarter || !$lines ? __('quotation.choose_item') : __('camera.totals_unavailable') }}</p>
                @endif
            </x-sales-preview>
            <span wire:loading wire:target="saveDraft" role="status" class="text-sm text-text-secondary">{{ __('quotation.saving') }}</span>
            <div class="[&_[data-mobile-actions]]:block! lg:[&_[data-mobile-actions]>div>div:first-child]:hidden">
                <x-document-mobile-actions integrated :empty-label="($hideStarter || !$lines) ? __('quotation.choose_item') : null"
                    :total="$previewGrandTotal" :currency="$currency_code" :valid="$documentTotalsValid" />
            </div>
        </section>
    </form>
    @include('livewire.partials.quick-customer-modal')
    @include('livewire.partials.quick-product-modal')
</div>

@php
    $area = 'sales';
    $sourceAllocation = $sourceInvoiceId !== null ? collect($allocations)->firstWhere('sales_invoice_id', $sourceInvoiceId) : null;
    $simplePayment = $sourceAllocation !== null && ($sourceAllocation['document_currency_code'] ?? null) === $currency_code;
    $canViewSource = $sourceInvoicePublicId && auth()->user()?->hasPermissionTo('sales.invoice.view');
@endphp
<div data-entry-form class="{{ $isModal ? 'space-y-5' : 'max-w-4xl mx-auto space-y-3 sm:space-y-6 pb-6' }}" x-data="{
        saving: false, documentBusy: false, operationBlocked: window.isDocumentBlocked($wire), previewCurrent: false,
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...this.$el.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => {})
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" :aria-busy="saving || documentBusy" @document-operation-state.window="if ($event.detail.id === $wire.$id) {
        documentBusy = $event.detail.busy;
        operationBlocked = $event.detail.blocked;
        if (operationBlocked &amp;&amp; !documentBusy &amp;&amp; !$event.detail.recovering) {
            $nextTick(() => $el.querySelector('[data-operation-review]')?.focus());
        }
    }">
    <x-draft-operation-feedback :payment="true" />
    <x-form-attention />
    @unless ($isModal)
        <x-payment-entry-header
            :title="__('payment_entry.sales.title')"
            :back-href="$canViewSource ? route('invoices.show', $sourceInvoicePublicId) : route($paymentBackRoute)"
            :source-number="$canViewSource ? $sourceInvoiceNumber : null"
            :back-label="$canViewSource ? __('release_b1_workflow.back_to_invoice') : __('sales.back')" />
    @endunless

    @if ($invalidPaymentSource)
        <p class="text-sm font-semibold text-danger" role="alert">{{ __('payment_entry.invalid_source') }}</p>
    @else
    <form :inert="operationBlocked" @unless($isModal) data-entry-start="{{ $customer_id ? 'amount' : 'party' }}" @endunless
          @keydown.enter="if ($event.target.tagName === 'INPUT') $event.preventDefault()"
          novalidate @submit.prevent="run('save', [], true)" class="{{ $isModal ? 'space-y-5' : 'bg-surface rounded-card p-3 sm:p-5 space-y-4' }}">

        @include('livewire.partials.payment-entry-fields', [
            'partyType' => 'customer',
            'partyContext' => 'receipt',
            'partyId' => $customer_id,
            'parties' => $customers,
            'sourceNumber' => $isModal && $canViewSource ? $sourceInvoiceNumber : null,
            'amountMinimum' => $paymentAmountMinimum,
            'dateLabel' => __('sales.date'),
        ])

        @if ($canAllocate)
            @include('livewire.partials.payment-entry-allocations', ['partyId' => $customer_id])
        @endif

        @php
            $hasOptionalErrors = $errors->hasAny(['reference_number', 'notes']);
            $optionalDetailsOpen = $hasOptionalErrors
                || trim((string) ($reference_number ?? '')) !== ''
                || trim((string) ($notes ?? '')) !== '';
        @endphp
        <details id="sales-payment-{{ $this->getId() }}-optional-details"
                 class="entry-options"
                 data-entry-disclosure
                 data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}"
                 @if ($optionalDetailsOpen) open @endif>
            <summary>{{ __('workflow.more_options') }}</summary>
            <div class="grid grid-cols-1 gap-4 pt-3">
                <div>
                    <label for="sales-payment-{{ $this->getId() }}-reference_number" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('sales.payment_reference') }}
                    </label>
                    <input id="sales-payment-{{ $this->getId() }}-reference_number"
                           type="text"
                           wire:model="reference_number"
                           @error('reference_number') aria-invalid="true" aria-describedby="sales-payment-{{ $this->getId() }}-reference_number-error" @enderror
                           placeholder="{{ __('sales.payment_reference_placeholder') }}"
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                           :disabled="documentBusy || saving"/>
                    @error('reference_number') <span id="sales-payment-{{ $this->getId() }}-reference_number-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="sales-payment-{{ $this->getId() }}-notes" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('sales.notes') }}
                    </label>
                    <textarea id="sales-payment-{{ $this->getId() }}-notes"
                              wire:model="notes"
                              rows="2"
                              @error('notes') aria-invalid="true" aria-describedby="sales-payment-{{ $this->getId() }}-notes-error" @enderror
                              class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                              :disabled="documentBusy || saving"></textarea>
                    @error('notes') <span id="sales-payment-{{ $this->getId() }}-notes-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
            </div>
        </details>

        @include('livewire.partials.payment-entry-actions', [
            'cancelRoute' => $paymentBackRoute,
            'cancelLabel' => __('sales.cancel'),
            'submitLabel' => __('payment_entry.sales.submit'),
        ])
    </form>
    @endif
</div>

<div data-entry-form class="max-w-4xl mx-auto space-y-4 pb-28 md:pb-6" x-data="{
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
    }" x-init="$nextTick(() => {
        if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches && !location.hash && !$el.querySelector('[aria-invalid=true]')) {
            const target = $el.querySelector('[data-touch-stepper] input:not([disabled])') || $el.querySelector('select:not([disabled])');
            target?.focus({ preventScroll: true });
        }
    })" @document-operation-state.window="if ($event.detail.id === $wire.$id) documentBusy = $event.detail.busy">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('return_workflow.unknown_result') }}</p>
    <x-form-attention :focus="false" />
    <!-- Header -->
    <div class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                {{ $draftPublicId ? __('corrections.edit') : __('sales.new_return') }}
            </h1>
        </div>

        <a href="{{ $backUrl ?? route('returns.index') }}"
           class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-text-secondary hover:bg-surface-soft hover:text-text-primary text-sm font-semibold transition-colors">
            {{ __('sales.back') }}
        </a>
    </div>

    <!-- Main Form -->
    <form novalidate :aria-busy="saving || documentBusy" @submit.prevent="run('save', [false], true)" class="space-y-4">
        <!-- Invoice & Date Selection -->
        <div class="entry-grid grid grid-cols-1 gap-3 rounded-card border border-border bg-surface p-4 md:grid-cols-3">
            <div class="min-w-0 md:col-span-2">
                <label for="sales-return-invoice" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('sales.original_invoice') }} <span class="text-danger">*</span>
                </label>
                <select id="sales-return-invoice"
                        wire:model.live="sales_invoice_id" wire:loading.attr="disabled" wire:target="sales_invoice_id"
                        @disabled($draftPublicId !== null)
                        @error('sales_invoice_id') aria-invalid="true" aria-describedby="sales-return-invoice-error" @enderror
                        required
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                        :disabled="{{ $draftPublicId !== null ? 'true' : 'false' }} || documentBusy || saving">
                    <option value="">-- {{ __('sales.original_invoice') }} --</option>
                    @foreach ($invoices as $inv)
                        <option value="{{ $inv->id }}">
                            &#x2066;{{ $inv->invoice_number }}&#x2069; · {{ $inv->customer?->displayName() }} · &#x2066;{{ $inv->issue_date?->toDateString() }} · {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($inv->grand_total_currency, $inv->currency_code) }} {{ $inv->currency_code }}&#x2069;
                        </option>
                    @endforeach
                </select>
                @if ($selected = $invoices->firstWhere('id', $sales_invoice_id))
                    <p class="mt-1 wrap-anywhere text-sm text-text-secondary">
                        <bdi>{{ $selected->customer?->displayName() }}</bdi> · <bdi dir="ltr" class="tabular-nums">{{ $selected->invoice_number }}</bdi>
                    </p>
                @endif
                @error('sales_invoice_id') <span id="sales-return-invoice-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="sales-return-date" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.return_date') }} <span class="text-danger">*</span>
                </label>
                <input id="sales-return-date"
                       type="date"
                       wire:model="issue_date"
                       @error('issue_date') aria-invalid="true" aria-describedby="sales-return-date-error" @enderror
                       required
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                       :disabled="documentBusy || saving"/>
                @error('issue_date') <span id="sales-return-date-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>

            <div class="md:col-span-3">
                <label for="sales-return-reason" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('sales.return_reason') }}
                </label>
                <input id="sales-return-reason"
                       type="text"
                       wire:model="reason"
                       @error('reason') aria-invalid="true" aria-describedby="sales-return-reason-error" @enderror
                       placeholder="{{ __('sales.return_reason_hint') }}"
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                       :disabled="documentBusy || saving"/>
                @error('reason') <span id="sales-return-reason-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>
        </div>

        @if (empty($lines))
            @unless ($errors->has('sales_invoice_id'))
                <p class="py-4 text-center text-sm text-text-secondary">{{ $sales_invoice_id ? __('sales.all_items_returned') : __('sales.select_return_invoice') }}</p>
            @endunless
        @else
            <fieldset wire:loading.attr="disabled" wire:target="sales_invoice_id" class="min-w-0 divide-y divide-border rounded-card border border-border bg-surface">
                <legend class="sr-only">{{ __('sales.return_details') }}</legend>
                @foreach ($lines as $idx => $line)
                    <article class="p-4" wire:key="sales-return-line-{{ $line['sales_invoice_line_id'] }}">
                        @include('livewire.partials.return-line', ['sales' => true])
                    </article>
                @endforeach
            </fieldset>
        @endif

        @php
            $hasOptionalErrors = $errors->hasAny(['notes']);
            $optionalDetailsOpen = $hasOptionalErrors || trim((string) ($notes ?? '')) !== '';
        @endphp
        <details id="sales-return-optional-details"
                 class="entry-options"
                 data-entry-disclosure
                 data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}"
                 @if ($optionalDetailsOpen) open @endif>
            <summary>{{ __('sales.notes') }} ({{ __('sales.optional') }})</summary>
            <div class="pt-3">
                <label for="sales-return-notes" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('sales.notes') }}
                </label>
                <textarea id="sales-return-notes"
                          wire:model="notes"
                          rows="2"
                          @error('notes') aria-invalid="true" aria-describedby="sales-return-notes-error" @enderror
                          class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                          :disabled="documentBusy || saving"></textarea>
                @error('notes') <span id="sales-return-notes-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
            </div>
        </details>

        @if ($lines && $preReturnTotal !== null)
            @include('livewire.partials.return-summary', ['sales' => true, 'mayConfirm' => $canPost])
        @endif
    </form>
</div>

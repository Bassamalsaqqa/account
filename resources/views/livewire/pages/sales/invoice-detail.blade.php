<div class="space-y-6">
    @foreach($this->correctionHistory as $link)
        <a href="{{ $link['url'] }}" class="touch-action text-sm underline">{{ $link['label'] }}</a>
    @endforeach
    @if($correctionOpen)
        <x-correction-preview :correction-mode="$correctionMode" :correction-preview="$correctionPreview" />
    @endif

    <!-- Header Card -->
    <div class="bg-surface rounded-card border border-border shadow-xs p-6 space-y-4">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="min-w-0 space-y-1.5">
                <div class="flex flex-wrap items-center gap-2.5">
                    <h1 class="text-2xl font-bold tracking-tight text-text-primary tabular-nums whitespace-nowrap">
                        @if($invoice->invoice_number)
                            <bdi dir="ltr">{{ $invoice->invoice_number }}</bdi>
                        @else
                            {{ __('sales.draft') }}
                        @endif
                    </h1>
                    <x-badge :variant="$invoice->status === 'posted' ? 'success' : ($invoice->status === 'void' ? 'danger' : 'draft')">
                        {{ __('sales.' . $invoice->status) }}
                    </x-badge>
                    <x-badge :variant="$paymentStatus === 'paid' ? 'success' : ($paymentStatus === 'partially_paid' ? 'warn' : ($paymentStatus === 'credit' ? 'info' : 'neutral'))">
                        {{ __('sales.' . $paymentStatus) }}
                    </x-badge>
                </div>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-text-secondary">
                    <span class="inline-flex items-center gap-1.5">
                        {{ __('sales.customer') }}:
                        <a href="{{ route('customers.show', $invoice->customer->public_id) }}" class="touch-action font-bold text-text-primary hover:text-primary border-border-control/40">
                            {{ $invoice->customer->displayName() }}
                        </a>
                    </span>
                    @if (auth()->user()?->hasPermissionTo('sales.quote.view') && $invoice->quotation)
                        <span class="inline-flex items-center gap-1.5">
                            {{ __('sales.quotation') }}:
                            <a href="{{ route('quotations.show', $invoice->quotation->public_id) }}" class="touch-action font-bold text-text-primary hover:text-primary tabular-nums border-border-control/40" dir="ltr">
                                {{ $invoice->quotation->quotation_number ?? __('sales.draft') }}
                            </a>
                        </span>
                    @endif
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex flex-wrap items-center gap-2">
                <x-correction-shortcuts family="sales_invoice" :public-id="$invoice->public_id" :status="$invoice->status" :detail="true" />
                @if ($canPost && ! $showPreview)
                    <button id="invoice-detail-post-button"
                            type="button"
                            wire:click="postInvoice"
                            wire:loading.attr="disabled"
                            class="app-button min-h-11 lg:min-h-9.5 px-3.5 py-1.5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors shadow-xs cursor-pointer">
                        {{ __('commands.review_post') }}
                    </button>
                @endif

                @if ($canEditDraft)
                    <a href="{{ route('invoices.edit', $invoice->public_id) }}"
                       class="touch-action px-3 py-1.5 rounded-control bg-surface border border-border-control text-sm font-bold text-text-primary hover:bg-surface-soft transition-colors">
                        {{ __('sales.edit_invoice_draft') }}
                    </a>
                @endif

                @if ($canEditDraft && auth()->user()->hasRole('Owner') && $invoice->quotation_id === null)
                    <button type="button" wire:click="deleteDraft" wire:confirm="{{ __('sales.delete_draft_confirm') }}" wire:loading.attr="disabled"
                            class="app-button min-h-11 lg:min-h-9.5 px-3 py-1.5 rounded-control bg-surface border border-border-control text-sm font-semibold text-danger hover:bg-danger-bg focus-visible:ring-2 focus-visible:ring-primary cursor-pointer">
                        {{ __('sales.delete_draft') }}
                    </button>
                @endif
                @error('deleteDraft') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror

                @if ($canPay)
                    <a id="invoice-detail-pay-button"
                       href="{{ route('payments.create', ['customer_id' => $invoice->customer_id, 'invoice_id' => $invoice->id]) }}"
                       data-dialog-fallback="payment-summary"
                       @click="if (!$event.metaKey && !$event.ctrlKey && !$event.shiftKey && !$event.altKey) { $event.preventDefault(); $wire.$set('showPaymentModal', true) }"
                       class="app-button touch-action px-3.5 py-1.5 rounded-control bg-success text-white border-success text-sm font-bold hover:opacity-95 transition-opacity shadow-xs">
                        + {{ __('sales.new_payment') }}
                    </a>
                @endif

                @if ($canReturn)
                    <a href="{{ route('returns.create', ['invoice_id' => $invoice->id]) }}"
                       class="touch-action px-3 py-1.5 rounded-control bg-surface border border-border-control text-sm font-bold text-text-primary hover:bg-surface-soft transition-colors">
                        ↩ {{ __('sales.new_return') }}
                    </a>
                @endif

                @if ($canCreateInvoice)
                    <a href="{{ route('invoices.create') }}"
                       class="touch-action inline-flex items-center gap-1.5 px-3 py-1.5 rounded-control bg-surface border border-border-control text-sm font-bold text-text-primary hover:bg-surface-soft transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="plus" class="size-4 text-primary" />
                        <span>{{ __('release_b1_workflow.new_invoice') }}</span>
                    </a>
                @endif

                <x-document-actions route-name="pdf.invoice" :parameters="['publicId' => $invoice->public_id]" :permissions="['sales.document.pdf', 'sales.invoice.view']" />

                <a href="{{ route('invoices.index') }}"
                   class="touch-action px-3 py-1.5 rounded-control bg-surface-soft border border-border-control text-text-primary hover:bg-surface text-sm font-bold transition-colors">
                    {{ __('sales.back') }}
                </a>
            </div>
        </div>



        <!-- Metadata Summary -->
        @php
            $hasPaymentSummary = $invoice->isPosted();
        @endphp
        <div class="grid grid-cols-2 {{ $hasPaymentSummary ? 'md:grid-cols-3' : 'md:grid-cols-4' }} gap-4 pt-4 border-t border-border text-xs wrap-anywhere">
            <div>
                <span class="text-text-muted block text-xs">{{ __('sales.date') }}</span>
                <span class="font-bold text-text-primary" dir="ltr">{{ $invoice->issue_date ? $invoice->issue_date->toDateString() : '—' }}</span>
            </div>
            @unless ($hasPaymentSummary)
                <div>
                    <span class="text-text-muted block text-xs">{{ __('sales.due_date') }}</span>
                    <span class="font-bold text-text-primary" dir="ltr">{{ $invoice->due_date ? $invoice->due_date->toDateString() : '—' }}</span>
                </div>
            @endunless
            <div>
                <span class="text-text-muted block text-xs">{{ __('sales.warehouse') }}</span>
                <span class="font-bold text-text-primary">{{ $invoice->warehouse?->displayName() ?? '—' }}</span>
            </div>
            <div>
                <span class="text-text-muted block text-xs">{{ __('sales.currency') }}</span>
                <span class="font-bold text-text-primary">{{ $invoice->currency_code }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($invoice->exchange_rate, 4) }})</span>
            </div>
        </div>

        @if ($hasPaymentSummary)
            <div class="pt-4 border-t border-border">
                <x-document-summary-cards id="payment-summary" tabindex="-1" aria-live="polite" aria-atomic="true"
                    :total="$invoice->grand_total_currency"
                    :paid="$paidAmount"
                    :remaining="$outstanding"
                    :currency="$invoice->currency_code"
                    :due-date="$invoice->due_date ? $invoice->due_date->toDateString() : null"
                    :returned="$returnedTotal"
                />
            </div>
        @endif
    </div>

    <!-- Phase 11 Command Preview & Errors -->
    @if ($previewError)
        <div role="alert" class="rounded-card border border-danger/30 bg-danger/10 p-3 text-xs text-danger font-medium flex items-center justify-between">
            <span>{{ $previewError }}</span>
            <button type="button" wire:click="$set('previewError', null)" class="text-danger hover:opacity-75 font-bold cursor-pointer">✕</button>
        </div>
    @endif

    @if ($showPreview && $previewData)
        <x-sales-command-preview :preview="$previewData" :invoice="$invoice" :currency="$invoice->currency_code" confirm-action="confirmPost" cancel-action="cancelPreview" cancel-return-id="invoice-detail-post-button" />
    @endif

    <!-- Lines Table -->
    <div class="bg-surface rounded-card border border-border shadow-xs overflow-hidden">
        <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
            {{ __('sales.invoice_details') }}
        </div>
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-xs border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase">
                        <th class="py-2.5 px-4 text-start">#</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.product') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.quantity') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.unit_price') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.discount') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.tax') }}</th>
                        <th class="py-2.5 px-4 text-end">{{ __('sales.total') }}</th>
                        @if ($canViewCost)
                            <th class="py-2.5 px-4 text-end">{{ __('sales.cogs') }} (Base)</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($invoice->lines as $line)
                        <tr wire:key="inv-detail-line-{{ $line->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/40">
                            <td class="td-secondary py-2.5 px-4 text-text-muted" data-label="#">{{ $line->line_number }}</td>
                            <td class="td-primary py-2.5 px-4">
                                <div class="font-bold text-text-primary">{{ $line->item_description }}</div>
                                @if ($line->product_sku)
                                    <div class="hidden lg:block text-xs font-mono text-text-muted">SKU: {{ $line->product_sku }}</div>
                                @endif
                                <div class="lg:hidden text-xs text-text-secondary mt-0.5">
                                    <bdi dir="ltr" class="font-mono">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line->quantity) }} {{ $line->unit_name_ar ?? '' }} &times; {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->unit_price, $invoice->currency_code) }}</bdi>
                                </div>
                            </td>
                            <td class="td-secondary py-2.5 px-4 font-mono" data-label="{{ __('sales.quantity') }}" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line->quantity) }} {{ $line->unit_name_ar ?? '' }}
                            </td>
                            <td class="td-secondary py-2.5 px-4 tabular-nums" data-label="{{ __('sales.unit_price') }}" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->unit_price, $invoice->currency_code) }}
                            </td>
                            <td class="td-secondary py-2.5 px-4 tabular-nums text-danger" data-label="{{ __('sales.discount') }}" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line->discount_amount) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->discount_amount, $invoice->currency_code) : '—' }}
                            </td>
                            <td class="td-secondary py-2.5 px-4 tabular-nums" data-label="{{ __('sales.tax') }}" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($line->tax_amount) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->tax_amount, $invoice->currency_code) : '—' }}
                            </td>
                            <td class="td-end py-2.5 px-4 tabular-nums font-bold text-end text-text-primary">
                                <div class="inline-flex items-center gap-2">
                                    <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->line_total, $invoice->currency_code) }}</bdi>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                            @if ($canViewCost)
                                <td class="td-secondary py-2.5 px-4 tabular-nums text-end text-text-muted" data-label="{{ __('sales.cogs') }}" dir="ltr">
                                    {{ $line->cogs_total_base !== null ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->cogs_total_base, $invoice->company->base_currency_code) : '—' }}
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <!-- Totals Footer -->
        <div class="p-6 bg-surface-soft/40 border-t border-border flex flex-col md:flex-row justify-between gap-6 text-xs">
            <div class="space-y-3 max-w-md">
                @if ($invoice->terms)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.terms') }}:</span>
                        <p class="text-text-secondary whitespace-pre-line text-xs">{{ $invoice->terms }}</p>
                    </div>
                @endif
                @if ($invoice->notes)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.notes') }}:</span>
                        <p class="text-text-secondary whitespace-pre-line text-xs">{{ $invoice->notes }}</p>
                    </div>
                @endif
                @if ($invoice->void_reason)
                    <div class="p-2.5 bg-danger-bg border border-danger/20 rounded-control text-danger">
                        <span class="font-bold block">{{ __('sales.void_reason') }}:</span>
                        <p class="text-xs mt-0.5">{{ $invoice->void_reason }}</p>
                    </div>
                @endif
            </div>

            <div class="w-full md:w-64 space-y-2">
                <div class="flex justify-between py-1 border-b border-border/50">
                    <span class="text-text-secondary">{{ __('sales.subtotal') }}:</span>
                    <span class="tabular-nums font-bold text-text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($invoice->subtotal, $invoice->currency_code) }} {{ $invoice->currency_code }}</span>
                </div>
                <div class="flex justify-between py-1 border-b border-border/50">
                    <span class="text-text-secondary">{{ __('sales.discount') }}:</span>
                    <span class="tabular-nums text-danger font-bold" dir="ltr">-{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($invoice->discount_total, $invoice->currency_code) }} {{ $invoice->currency_code }}</span>
                </div>
                <div class="flex justify-between py-1 border-b border-border/50">
                    <span class="text-text-secondary">{{ __('sales.tax') }}:</span>
                    <span class="tabular-nums font-bold text-text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($invoice->tax_total, $invoice->currency_code) }} {{ $invoice->currency_code }}</span>
                </div>
                <div class="flex justify-between py-2 border-t border-border text-base font-extrabold text-text-primary">
                    <span>{{ __('sales.grand_total') }}:</span>
                    <span class="tabular-nums text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($invoice->grand_total, $invoice->currency_code) }} {{ $invoice->currency_code }}</span>
                </div>
                @if ($invoice->currency_code !== $invoice->company->base_currency_code)
                    <div class="flex justify-between text-xs text-text-muted">
                        <span>Base ({{ $invoice->company->base_currency_code }}):</span>
                        <span class="tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($invoice->base_grand_total, $invoice->company->base_currency_code) }}</span>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <!-- Linked Payments & Allocations (if any) -->
    @if ($invoice->allocations->isNotEmpty())
        <div class="bg-surface rounded-card border border-border shadow-xs overflow-hidden">
            <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
                {{ __('sales.tab_payments') }}
            </div>
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-start text-xs border-collapse">
                    <thead>
                        <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase">
                            <th class="py-2.5 px-4 text-start">{{ __('sales.payment_number') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('sales.date') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('sales.allocated') }}</th>
                            @if ($canViewFx)<th class="py-2.5 px-4 text-start">{{ __('sales.realized_fx') }}</th>@endif
                            <th class="py-2.5 px-4 text-end">{{ __('sales.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($invoice->allocations as $alloc)
                            <tr wire:key="inv-alloc-{{ $alloc->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                    <a href="{{ route('payments.show', $alloc->payment->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate block" dir="ltr">
                                        {{ $alloc->payment->payment_number }}
                                    </a>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">
                                        {{ $alloc->payment?->payment_date ? $alloc->payment->payment_date->toDateString() : '—' }}
                                    </div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('sales.date') }}" dir="ltr">{{ $alloc->payment?->payment_date ? $alloc->payment->payment_date->toDateString() : '—' }}</td>
                                <td class="td-end py-2.5 px-4 font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc->payment_currency_amount, $alloc->payment->currency_code) }} {{ $alloc->payment->currency_code }}</bdi>
                                        <x-row-details-toggle labelled />
                                    </div>
                                </td>
                                @if ($canViewFx)
                                <td class="td-secondary py-2.5 px-4 font-mono" data-label="{{ __('sales.realized_fx') }}" dir="ltr">
                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc->realized_fx_gain_loss_base) }}
                                </td>
                                @endif
                                <td class="table-actions py-2.5 px-4 text-end">
                                    <a href="{{ route('payments.show', $alloc->payment->public_id) }}" class="touch-action text-primary hover:underline font-bold text-xs">
                                         {{ __('sales.payment_details') }}
                                     </a>
                                 </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- Linked Returns (if any) -->
    @if ($invoice->returns->isNotEmpty())
        <div class="bg-surface rounded-card border border-border shadow-xs overflow-hidden">
            <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
                {{ __('sales.tab_returns') }}
            </div>
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-start text-xs border-collapse">
                    <thead>
                        <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase">
                            <th class="py-2.5 px-4 text-start">{{ __('sales.return_number') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('sales.date') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('sales.grand_total') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('sales.status') }}</th>
                            <th class="py-2.5 px-4 text-end">{{ __('sales.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($invoice->returns as $ret)
                            <tr wire:key="inv-ret-{{ $ret->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('returns.show', $ret->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate" dir="ltr">
                                            {{ $ret->return_number ?? __('sales.draft') }}
                                        </a>
                                        <span class="lg:hidden shrink-0">
                                            <x-badge :variant="$ret->status === 'posted' ? 'success' : ($ret->status === 'void' ? 'danger' : 'draft')">{{ __('sales.' . $ret->status) }}</x-badge>
                                        </span>
                                    </div>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">
                                        {{ $ret->issue_date ? $ret->issue_date->toDateString() : '—' }}
                                    </div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('sales.date') }}" dir="ltr">{{ $ret->issue_date ? $ret->issue_date->toDateString() : '—' }}</td>
                                <td class="td-end py-2.5 px-4 font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($ret->grand_total, $ret->currency_code) }} {{ $ret->currency_code }}</bdi>
                                        <x-row-details-toggle labelled />
                                    </div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('sales.status') }}">
                                    <x-badge :variant="$ret->status === 'posted' ? 'success' : ($ret->status === 'void' ? 'danger' : 'draft')">
                                        {{ __('sales.' . $ret->status) }}
                                    </x-badge>
                                </td>
                                <td class="table-actions py-2.5 px-4 text-end">
                                    <a href="{{ route('returns.show', $ret->public_id) }}" class="touch-action text-primary hover:underline font-bold text-xs">
                                        {{ __('sales.return_details') }}
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- Void Modal -->
    @if ($showVoidModal)
        <x-dialog-shell :title="__('sales.confirm_void_invoice')" close-action="$set('showVoidModal', false)" save-target="voidInvoice" max-width="max-w-md">
            <div class="space-y-3 text-xs">
                <div>
                    <label for="invoice-void-reason" class="block font-bold text-text-primary mb-1">{{ __('sales.void_reason') }} <span class="text-danger">*</span></label>
                    <textarea id="invoice-void-reason" wire:model="voidReason" rows="3" required class="w-full p-2.5 rounded-control border border-border-control bg-surface text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary"></textarea>
                    @error('voidReason') <span role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>
            </div>
            <x-slot:footer>
                <x-secondary-button type="button" wire:click="$set('showVoidModal', false)">
                    {{ __('sales.cancel') }}
                </x-secondary-button>
                <x-danger-button type="button" wire:click="voidInvoice" wire:loading.attr="disabled" wire:target="voidInvoice">
                    {{ __('sales.void') }}
                </x-danger-button>
            </x-slot:footer>
        </x-dialog-shell>
    @endif

    <!-- Share Modal -->


    @if ($showPaymentModal && $canPay)
        @include('livewire.pages.sales.partials.payment-modal', ['payingInvoiceId' => $invoice->id])
    @endif

    @if($invoice->isPosted() && collect(['sales.document.share', 'sales.invoice.view'])->every(fn ($permission) => auth()->user()->can($permission)))
        <livewire:financial-share-manager subject-type="sales_invoice" :subject-id="$invoice->id" :key="'financial-share-'.$invoice->public_id" />
    @endif
</div>

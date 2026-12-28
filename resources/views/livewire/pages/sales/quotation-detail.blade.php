<div class="space-y-4">
    @php
        $customerHref = $canViewCustomer ? route('customers.show', $quotation->customer->public_id) : null;
        $currency = $quotation->currency_code;
        $pastExpiry = $quotation->expiry_date && ($quotation->isDraft() || $quotation->isSent())
            && $quotation->expiry_date->toDateString() < now($company->timezone)->toDateString();
    @endphp
    <header class="flex items-start justify-between gap-3">
        <div class="min-w-0 flex flex-wrap items-center gap-2">
            <h1 class="min-w-0 text-xl sm:text-2xl font-bold wrap-anywhere">
                {{ __('sales.quotation') }} <bdi class="tabular-nums" dir="ltr">{{ $quotation->quotation_number }}</bdi>
            </h1>
            @include('livewire.pages.sales.partials.quotation-status', ['status' => $quotation->status])
        </div>
        @include('livewire.pages.sales.partials.quotation-back', [
            'fallback' => route('quotations.index'), 'row' => $quotation->public_id, 'customerHref' => $customerHref,
        ])
    </header>
    <x-form-attention />

    <section aria-label="{{ __('quotation.summary') }}" class="rounded-card border border-border bg-surface p-3 sm:p-4 space-y-3">
        <div class="grid items-start gap-4 md:grid-cols-[minmax(0,1fr)_minmax(18rem,36%)]">
            <div class="min-w-0 space-y-2">
                <div class="text-lg font-bold wrap-anywhere">
                    @if ($customerHref)
                        <a href="{{ $customerHref }}" class="inline-flex items-center min-h-11 lg:min-h-9.5 max-w-full text-primary hover:underline">
                            <bdi>{{ $quotation->customer->displayName() }}</bdi>
                        </a>
                    @else
                        <bdi>{{ $quotation->customer->displayName() }}</bdi>
                    @endif
                </div>
                <dl class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                    <div>
                        <dt class="text-text-secondary">{{ __('sales.date') }}</dt>
                        <dd class="font-semibold tabular-nums"><bdi dir="ltr">{{ $quotation->issue_date->toDateString() }}</bdi></dd>
                    </div>
                    <div>
                        <dt class="text-text-secondary">{{ __('sales.valid_until') }}</dt>
                        <dd class="font-semibold tabular-nums">
                            <bdi dir="ltr">{{ $quotation->expiry_date?->toDateString() ?? '—' }}</bdi>
                            @if ($pastExpiry)<span class="text-warning">{{ __('quotation.past_expiry') }}</span>@endif
                        </dd>
                    </div>
                    @if ($currency !== $company->base_currency_code)
                        <div>
                            <dt class="text-text-secondary">{{ __('sales.exchange_rate') }}</dt>
                            <dd class="font-semibold tabular-nums wrap-anywhere">
                                <bdi dir="ltr">1 {{ $currency }} = {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($quotation->exchange_rate) }} {{ $company->base_currency_code }}</bdi>
                            </dd>
                        </div>
                    @endif
                </dl>
            </div>
            @include('livewire.pages.sales.partials.quotation-totals', [
                'subtotal' => $quotation->subtotal_currency, 'discount' => $quotation->discount_total_currency,
                'tax' => $quotation->tax_total_currency, 'total' => $quotation->grand_total_currency,
                'scope' => $quotation->discount_scope, 'preview' => false,
            ])
        </div>

        @if ($quotation->isConverted())
            <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3 text-sm">
                <span class="font-semibold">{{ __('workflow.converted_to_invoice') }}</span>
                @if ($quotation->converted_at)
                    <bdi dir="ltr" class="tabular-nums text-text-secondary">{{ $quotation->converted_at->timezone($company->timezone)->toDateString() }}</bdi>
                @endif
                @if ($invoice)
                    <a href="{{ route('invoices.show', $invoice->public_id) }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center text-primary font-semibold hover:underline">
                        @if ($invoice->isDraft())
                            {{ __('workflow.view_invoice_draft') }}
                        @else
                            <bdi dir="ltr" class="tabular-nums wrap-anywhere">{{ $invoice->invoice_number }}</bdi>
                        @endif
                    </a>
                    @if ($invoice->isDraft() && $canEditInvoiceDraft)
                        <a href="{{ route('invoices.edit', $invoice->public_id) }}" class="touch-action bg-primary text-white text-sm hover:bg-primary-hover">
                            {{ __('workflow.edit_invoice_draft') }}
                        </a>
                    @endif
                @endif
            </div>
        @endif

        <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3 text-sm empty:hidden">
            @if ($canConvert)
                <p id="quotation-convert-hint" class="basis-full text-text-secondary">{{ __('quotation.convert_hint') }}</p>
                <button type="button" wire:click="convertToInvoice" wire:confirm="{{ __('quotation.confirm_conversion') }}"
                        wire:loading.attr="disabled" aria-describedby="quotation-convert-hint" class="touch-action bg-primary text-white hover:bg-primary-hover">
                    {{ __('sales.convert_to_invoice') }}
                </button>
            @endif
            @if ($canEdit)
                <a href="{{ route('quotations.edit', $quotation->public_id) }}" class="touch-action bg-primary text-white hover:bg-primary-hover">
                    {{ __('sales.edit_quotation') }}
                </a>
            @endif
            @if ($canSend)
                <button type="button" wire:click="markAsSent" wire:loading.attr="disabled" class="touch-action {{ $canEdit ? 'text-primary hover:bg-surface-soft' : 'bg-primary text-white hover:bg-primary-hover' }}">
                    {{ __('sales.mark_as_sent') }}
                </button>
            @endif
            @if ($canReturnToDraft)
                <button type="button" wire:click="markAsAccepted" wire:confirm="{{ __('quotation.confirm_acceptance') }}" wire:loading.attr="disabled"
                        class="touch-action bg-primary text-white hover:bg-primary-hover">
                    {{ __('sales.mark_as_accepted') }}
                </button>
                <button type="button" wire:click="returnToDraft" wire:loading.attr="disabled" class="touch-action hover:bg-surface-soft">
                    {{ __('sales.return_to_draft') }}
                </button>
                <button type="button" wire:click="markAsRejected" wire:confirm="{{ __('quotation.confirm_rejection') }}" wire:loading.attr="disabled"
                        class="touch-action text-danger hover:bg-danger-bg">
                    {{ __('sales.mark_as_rejected') }}
                </button>
            @endif
            <x-document-actions route-name="pdf.quotation" :parameters="['publicId' => $quotation->public_id]" :permissions="['sales.document.pdf', 'sales.quote.view']" />
        </div>
    </section>

    <section class="bg-surface rounded-card border border-border overflow-hidden" aria-labelledby="quotation-lines-title">
        <h2 id="quotation-lines-title" class="p-3 sm:p-4 border-b border-border font-bold text-base">{{ __('sales.quotation_details') }}</h2>
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-sm" aria-labelledby="quotation-lines-title">
                <thead>
                    <tr class="bg-surface-soft text-text-secondary">
                        <th scope="col" class="text-start">#</th>
                        <th scope="col" class="text-start">{{ __('sales.product') }}</th>
                        <th scope="col" class="text-start">{{ __('sales.quantity') }}</th>
                        <th scope="col" class="text-start">{{ __('sales.unit_price') }}</th>
                        <th scope="col" class="text-start">{{ __('sales.discount') }}</th>
                        <th scope="col" class="text-start">{{ __('sales.tax') }}</th>
                        <th scope="col" class="text-end">{{ __('sales.total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($quotation->lines as $line)
                        <tr wire:key="quote-detail-line-{{ $line->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'"
                            class="[&_.td-primary]:whitespace-normal! [&_.td-primary]:wrap-anywhere">
                            <td class="td-secondary text-text-secondary" data-label="#"><bdi dir="ltr">{{ $line->line_number }}</bdi></td>
                            <x-sales-line-cells :line="$line" :currency="$currency" :sku="$line->product_sku" />
                            @foreach (['discount' => $line->line_discount, 'tax' => $line->line_tax] as $label => $value)
                                <td class="td-secondary tabular-nums" data-label="{{ __('sales.'.$label) }}">
                                    <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($value, $currency) }}</bdi>
                                </td>
                            @endforeach
                            <td class="td-end font-bold text-end">
                                <div class="flex flex-wrap items-center justify-end gap-1">
                                    <bdi dir="ltr" class="tabular-nums wrap-anywhere">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->line_total, $currency) }}<span class="lg:hidden"> {{ $currency }}</span></bdi>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @foreach (['terms' => $quotation->terms, 'notes' => $quotation->notes] as $field => $value)
            @if (filled($value))
                <div class="border-t border-border p-3 sm:p-4 text-sm">
                    <h3 class="font-semibold">{{ __('sales.'.$field) }}</h3>
                    <p class="whitespace-pre-line wrap-anywhere text-text-secondary">{{ $value }}</p>
                </div>
            @endif
        @endforeach
    </section>

    @if ($canShare)
        <livewire:financial-share-manager subject-type="quotation" :subject-id="$quotation->id" :key="'financial-share-'.$quotation->public_id" />
    @endif
</div>

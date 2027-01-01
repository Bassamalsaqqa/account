<div class="overflow-hidden rounded-card bg-surface">
    <div class="overflow-x-auto">
        <table class="data-table data-table--responsive merchant-table trade-register w-full text-start">
            <thead>
                <tr>
                    <th scope="col" class="text-start">{{ $sales ? __('sales.invoice_number') : __('purchasing.purchase_number') }}</th>
                    <th scope="col" class="text-start">{{ $sales ? __('sales.invoice_customer') : __('purchasing.vendor') }}</th>
                    <th scope="col" class="text-start">{{ __('sales.status') }}</th>
                    <th scope="col" class="text-end">{{ $sales || $withCost ? __('refinement_lists.total_and_balance') : __('purchasing.currency') }}</th>
                    <th scope="col" class="text-end">{{ __('sales.actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @php
                    $owner = auth()->user()->hasRole('Owner');
                @endphp
                @forelse ($documents as $document)
                    @php
                        $currency = $document->currency_code;
                        if ($sales) {
                            $party = $document->customer;
                            $partyHref = $canViewCustomer && $party?->public_id ? route('customers.show', $party->public_id) : null;
                            $detailHref = route('invoices.show', $document->public_id);
                            $number = $document->invoice_number;
                            $date = $document->issue_date;
                            $summary = $summaries[$document->id];
                            $due = $summary['outstanding'];
                            $credit = $due->isNegative() ? $due->negated() : null;
                            $statusKey = $document->isPosted() ? \App\Domain\Sales\Formatters\InvoiceSettlementLabel::key($summary)
                                : ($document->isVoid() ? 'voided' : 'draft');
                            $status = __('sales.'.$statusKey);
                        } else {
                            $party = $document->vendor;
                            $partyHref = $canViewVendor && $party?->public_id ? route('vendors.show', $party->public_id) : null;
                            $detailHref = route('purchases.show', $document->public_id);
                            $number = $document->purchase_number;
                            $date = $document->purchase_date;
                            $position = $withCost ? ($payablePositions[$document->id] ?? null) : null;
                            $due = $position?->outstanding;
                            $credit = $position?->hasCredit() ? $position->credit : null;
                            $statusKey = $document->isPosted() ? ($position?->status ?? $document->status) : $document->status;
                            $status = __('purchasing.'.$statusKey);
                        }
                        $name = $party?->displayName() ?: '—';
                        $hasReturn = $sales && $document->isPosted() && $summary['returned']->isPositive();
                        $settled = $document->isPosted() && $due?->isZero() && $credit === null;
                        $hasBalance = $document->isPosted() && ($credit || ($due?->isPositive() && !$due->isEqualTo($document->grand_total_currency)));
                    @endphp
                    <tr wire:key="trade-{{ $document->public_id }}" data-row-surface>
                        <td class="td-primary">
                            <a id="return-trade-{{ $document->public_id }}" data-restore-focus data-row-link href="{{ $detailHref }}" class="trade-register-link font-semibold text-primary hover:underline">
                                <bdi class="lg:hidden">{{ $name }}</bdi>
                                <span class="flex flex-wrap gap-x-2 text-sm font-normal tabular-nums text-text-secondary">
                                    @if ($number)<bdi dir="ltr" class="font-semibold text-primary wrap-anywhere">{{ $number }}</bdi>@endif
                                    @if ($date)<bdi dir="ltr" class="whitespace-nowrap">{{ $date->toDateString() }}</bdi>@endif
                                </span>
                                @if (!$sales && $document->vendor_invoice_number)
                                    <span class="text-sm font-normal text-text-secondary">
                                        {{ __('purchasing.vendor_invoice_number') }} <bdi>{{ $document->vendor_invoice_number }}</bdi>
                                    </span>
                                @endif
                            </a>
                        </td>
                        <td class="td-secondary">
                            @if ($partyHref)
                                <a href="{{ $partyHref }}" class="font-semibold hover:text-primary hover:underline"><bdi>{{ $name }}</bdi></a>
                            @else
                                <bdi>{{ $name }}</bdi>
                            @endif
                        </td>
                        <td class="trade-register-status {{ $settled && ! $hasReturn ? 'text-success' : 'text-text-secondary' }}">
                            @if (in_array($statusKey, ['paid', 'settled', 'partially_paid', 'unpaid', 'credit', 'partially_returned', 'fully_returned', 'settled_after_return'], true))
                                <x-badge :variant="$statusKey">{{ $status }}</x-badge>
                            @else
                                {{ $status }}
                            @endif
                        </td>
                        <td class="td-end text-end">
                            @if ($hasBalance)
                                <div class="font-bold" data-trade-balance>
                                    {{ $credit ? __('refinement_lists.'.($sales ? 'customer_credit' : 'vendor_credit')) : __('refinement_lists.due') }}
                                    <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($credit ?? $due) }} {{ $currency }}</bdi>
                                </div>
                            @endif
                            <div @class(['text-sm text-text-secondary' => $hasBalance, 'font-bold' => !$hasBalance])>
                                @if ($hasBalance || $hasReturn){{ __('sales.total') }}@endif
                                <bdi dir="ltr" class="tabular-nums">{{ $sales || $withCost ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($document->grand_total_currency).' '.$currency : $currency }}</bdi>
                            </div>
                            @if ($hasReturn)
                                @foreach (['paid', 'returned'] as $part)
                                    @if ($summary[$part]->isPositive())
                                        <div class="text-sm text-text-secondary">
                                            {{ __('sales.'.$part.'_amount') }}
                                            <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($summary[$part]) }} {{ $currency }}</bdi>
                                        </div>
                                    @endif
                                @endforeach
                            @endif
                        </td>
                        <td class="table-actions table-actions--inline text-end">
                            <div class="row-action-group justify-end" role="group" aria-label="{{ __('sales.actions') }} · {{ $name }} {{ $number }}">
                                @if ($document->isDraft())
                                    @if ($canEditDraft)
                                        <x-row-action :href="route($sales ? 'invoices.edit' : 'purchases.edit', $document->public_id)" :label="__('workflow.edit')" icon="edit" tone="primary" />
                                    @endif
                                    @if (($sales ? $canPostDraft : $canPostPurchase) && isset($reviewedDrafts[$document->public_id]))
                                        <x-row-action :href="$detailHref" wire:click.prevent="{{ $sales ? 'postInvoice' : 'postPurchase' }}('{{ $document->public_id }}', '{{ $reviewedDrafts[$document->public_id] }}')"
                                                      wire:confirm="{{ $sales ? __('sales.confirm_post_invoice') : __('purchasing.post_confirmation') }}" wire:loading.attr="disabled"
                                                      :label="$sales ? __('sales.confirm') : __('purchasing.post_purchase')" icon="check-circle" tone="primary" />
                                    @endif
                                @elseif ($document->isPosted() && $due?->isPositive() && ($sales ? $canCollect : $canPay))
                                    <x-row-action :href="$sales ? route('payments.create', ['invoice_id' => $document->id]) : route('vendor-payments.create', ['purchase_id' => $document->id])"
                                                  id="collect-trade-{{ $document->public_id }}"
                                                  data-dialog-fallback="return-trade-{{ $document->public_id }}"
                                                  data-dialog-empty="{{ $sales ? 'invoices-search' : 'purchases-search' }}"
                                                  wire:click.prevent="openPaymentModal({{ $document->id }})" wire:loading.attr="disabled"
                                                  :label="$sales ? __('refinement_lists.collect') : __('purchasing.pay')" icon="money" tone="primary" />
                                @endif
                                @if ($canPrint)
                                    <x-row-action :href="route($sales ? 'pdf.invoice' : 'pdf.purchase', ['publicId' => $document->public_id, 'locale' => app()->getLocale()])"
                                                  :label="__('refinement_lists.pdf')" icon="pdf" :new-tab="true" />
                                @endif
                                @if ($document->isDraft() && $canEditDraft && $owner && (!$sales || $document->quotation_id === null))
                                    <x-document-options draft compact>
                                        <x-row-action :label="$sales ? __('sales.delete_draft') : __('purchase_draft_delete.delete')"
                                                      icon="trash" tone="danger" wire:click="deleteDraft('{{ $document->public_id }}')"
                                                      wire:confirm="{{ $sales ? __('sales.delete_draft_confirm') : __('purchase_draft_delete.confirm') }}" wire:loading.attr="disabled" />
                                    </x-document-options>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-8 text-center text-text-secondary">{{ $sales ? __('sales.no_invoices_found') : __('purchasing.no_purchases') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($documents->count() || $documents->currentPage() > 1)
        <div class="border-t border-border p-3"><x-table-pagination :paginator="$documents" /></div>
    @endif
</div>

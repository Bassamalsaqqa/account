<div class="space-y-6">
    <!-- Header Card -->
    <div class="bg-surface rounded-card p-4 sm:p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0 wrap-anywhere">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="text-2xl font-mono font-bold tracking-tight text-text-primary wrap-anywhere" dir="ltr">
                        {{ $payment->payment_number }}
                    </h1>
                    @if ($payment->is_reversed)
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-bold bg-danger-bg text-danger">
                            {{ __('money.reversed') }}
                        </span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-bold bg-success-bg text-success">
                            {{ __('sales.posted') }}
                        </span>
                    @endif
                </div>
                <div class="text-sm text-text-secondary mt-1">
                    {{ __('sales.invoice_customer') }}:
                    <a href="{{ route('customers.show', $payment->customer->public_id) }}" class="touch-action font-bold text-text-primary hover:text-primary">
                        {{ $payment->customer->displayName() }}
                    </a>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if($canAllocate)
                    <button type="button" wire:click="openCreditForm" class="px-3 py-2 bg-primary text-white rounded-control text-sm font-bold" wire:loading.attr="disabled" wire:target="openCreditForm">{{ __('sales.allocate_customer_credit') }}</button>
                @endif
                @if ($canReverse)
                    <button type="button"
                            wire:click="openReversalReview" aria-haspopup="dialog" wire:loading.attr="disabled" wire:target="openReversalReview"
                            class="touch-action px-3.5 py-1.5 rounded-control bg-danger-bg text-danger border border-danger/30 text-sm font-bold hover:bg-danger hover:text-white transition-colors cursor-pointer">
                        ✕ {{ __('sales.reverse') }}
                    </button>
                @endif

                @if ($singleAllocatedInvoice)
                    <a href="{{ route('invoices.show', $singleAllocatedInvoice->public_id) }}"
                       class="touch-action inline-flex items-center gap-1.5 px-3 py-1.5 rounded-control border border-border text-sm font-bold text-text-secondary hover:text-text-primary hover:bg-surface-soft transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="arrow-right" class="w-3.5 h-3.5 rtl:rotate-0 ltr:rotate-180 text-primary" />
                        <span class="wrap-anywhere">{{ __('release_b1_workflow.back_to_invoice') }}: <bdi dir="ltr" class="tabular-nums">{{ $singleAllocatedInvoice->invoice_number }}</bdi></span>
                    </a>
                @endif

                <x-document-actions route-name="pdf.payment" :parameters="['publicId' => $payment->public_id]" :permissions="['sales.document.pdf', 'money.receipt.view']" />

                <a href="{{ $registerBack }}"
                   class="touch-action px-3 py-1.5 rounded-control bg-surface-soft text-text-secondary hover:text-text-primary text-sm font-bold transition-colors">
                    {{ __('sales.back') }}
                </a>
            </div>
        </div>

        <!-- Metadata Row -->
        <div class="grid grid-cols-2 md:grid-cols-3 gap-4 pt-4 border-t border-border text-sm wrap-anywhere">
            <div class="col-span-full md:col-span-1">
                <span class="text-text-muted block text-sm">{{ __('sales.money_account') }}</span>
                <span class="font-bold text-text-primary">{{ $payment->check_id !== null ? __('money.check_number').' #'.$payment->checkInstrument?->check_number : ($payment->moneyAccount?->displayName() ?? '—') }}</span>
            </div>
            <div>
                <span class="text-text-muted block text-sm">{{ __('sales.payment_method') }}</span>
                <span class="font-bold text-text-primary">{{ $payment->payment_method === 'check' ? __('fin1.check') : __('sales.' . $payment->payment_method) }}</span>
            </div>
            <div>
                <span class="text-text-muted block text-sm">{{ __('sales.currency') }}</span>
                <span class="font-bold text-text-primary">{{ $payment->currency_code }}</span>
            </div>
        </div>

        <!-- Shared Summary Cards -->
        @php
            $amountLabel = __($payment->is_reversed ? 'money.original_amount' : 'sales.received_amount');
            $unallocated = $unallocatedAmount ?? $payment->unallocated_amount;
            $receiptCards = [
                [
                    'label' => $amountLabel,
                    'value' => $payment->amount,
                    'currency' => $payment->currency_code,
                    'variant' => 'success',
                ],
                [
                    'label' => __('sales.allocated_amount'),
                    'value' => $allocatedAmount,
                    'currency' => $payment->currency_code,
                    'variant' => 'primary',
                ],
                [
                    'label' => __('sales.credit_available'),
                    'value' => $unallocated,
                    'currency' => $payment->currency_code,
                    'variant' => \Brick\Math\BigDecimal::of((string) $unallocated)->isPositive() ? 'default' : 'muted',
                ],
                [
                    'label' => __('sales.date'),
                    'raw_value' => $payment->payment_date->toDateString(),
                    'is_date' => true,
                    'variant' => 'default',
                ],
            ];
        @endphp
        <div>
            <x-document-summary-cards :cards="$receiptCards" :currency="$payment->currency_code" />
        </div>
    </div>
    @if($showCreditForm)
        <form wire:submit="applyCredit" data-pwa-protect class="bg-surface p-4 rounded-card space-y-4">
            <h2 class="font-bold">{{ __('sales.allocate_customer_credit') }}</h2>
            <div>
                <x-input-label for="credit-application-date" :value="__('sales.application_date')" />
                <x-text-input id="credit-application-date" type="date" wire:model="applicationDate" required
                              class="mt-1 block w-full sm:w-auto" dir="ltr"
                              :aria-invalid="$errors->has('applicationDate') ? 'true' : null"
                              :aria-describedby="$errors->has('applicationDate') ? 'credit-application-date-error' : null" />
                <x-input-error id="credit-application-date-error" :messages="$errors->get('applicationDate')" />
            </div>
            @foreach($openInvoices as $invoice)
                @php
                    $amountKey = 'creditAmounts.'.$invoice['id'];
                    $paymentKey = 'creditPaymentAmounts.'.$invoice['id'];
                    $fieldId = 'credit-amount-'.$invoice['id'];
                @endphp
                <fieldset wire:key="credit-invoice-{{ $invoice['id'] }}" class="min-w-0 border-b border-border pb-3">
                    <legend class="font-bold"><bdi dir="ltr">{{ $invoice['number'] }}</bdi></legend>
                    <div class="mt-1 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <p>{{ __('sales.invoice_outstanding') }} <bdi class="tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($invoice['outstanding']) }} {{ $invoice['currency'] }}</bdi></p>
                        <div>
                            <x-input-label :for="$fieldId">{{ __('sales.allocated') }} <bdi dir="ltr">({{ $invoice['currency'] }})</bdi></x-input-label>
                            <x-text-input :id="$fieldId" type="text" inputmode="decimal" wire:model="{{ $amountKey }}"
                                          class="mt-1 block w-full tabular-nums" dir="ltr"
                                          :aria-invalid="$errors->has($amountKey) ? 'true' : null"
                                          :aria-describedby="$errors->has($amountKey) ? $fieldId.'-error' : null" />
                            <x-input-error :id="$fieldId.'-error'" :messages="$errors->get($amountKey)" />
                        </div>
                        @if($invoice['currency'] !== $payment->currency_code)
                            <div>
                                <x-input-label :for="$fieldId.'-payment'">{{ __('money.payment_consumed') }} <bdi dir="ltr">({{ $payment->currency_code }})</bdi></x-input-label>
                                <x-text-input :id="$fieldId.'-payment'" type="text" inputmode="decimal" wire:model="{{ $paymentKey }}"
                                              class="mt-1 block w-full tabular-nums" dir="ltr"
                                              :aria-invalid="$errors->has($paymentKey) ? 'true' : null"
                                              :aria-describedby="$errors->has($paymentKey) ? $fieldId.'-payment-error' : null" />
                                <x-input-error :id="$fieldId.'-payment-error'" :messages="$errors->get($paymentKey)" />
                            </div>
                        @endif
                    </div>
                </fieldset>
            @endforeach
            <x-input-error :messages="$errors->get('creditAmounts')" />
            <div class="flex flex-wrap gap-2">
                <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="applyCredit">{{ __('sales.save') }}</x-primary-button>
                <x-secondary-button type="button" wire:click="$set('showCreditForm', false)" wire:loading.attr="disabled" wire:target="applyCredit">{{ __('sales.cancel') }}</x-secondary-button>
            </div>
        </form>
    @endif
    <div class="bg-surface rounded-card overflow-hidden">
        <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
            {{ __('sales.invoice_allocations') }}
        </div>
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-sm border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-sm uppercase">
                        <th class="py-2.5 px-4 text-start">{{ __('sales.invoice_number') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.date') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.allocated') }}</th>
                        @if($canViewFx)<th class="py-2.5 px-4 text-start">{{ __('sales.realized_fx') }}</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($payment->allocations as $alloc)
                        @php
                            $allocationCurrency = $alloc->openingTradeItem?->currency_code ?? $alloc->salesInvoice?->currency_code ?? $payment->currency_code;
                        @endphp
                        <tr wire:key="pmt-alloc-{{ $alloc->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                            <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                <div class="wrap-anywhere">
                                    @if ($payment->is_reversed || $alloc->applicationEvent?->reversed_at !== null)
                                        <span class="font-semibold text-danger">{{ __('money.reversed') }}</span>
                                    @endif
                                    @if ($alloc->openingTradeItem)
                                        <span>{{ __('accounting.opening_balance') }} — <bdi dir="ltr">{{ $alloc->openingTradeItem->public_id }}</bdi></span>
                                    @elseif ($alloc->salesInvoice && auth()->user()?->hasPermissionTo('sales.invoice.view'))
                                        <a href="{{ route('invoices.show', $alloc->salesInvoice->public_id) }}" data-row-link class="touch-action text-primary hover:underline">
                                            <bdi dir="ltr" class="tabular-nums">{{ $alloc->salesInvoice?->invoice_number }}</bdi>
                                        </a>
                                    @else
                                        <bdi dir="ltr" class="tabular-nums">{{ $alloc->salesInvoice?->invoice_number }}</bdi>
                                    @endif
                                </div>
                                <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">
                                    {{ $alloc->salesInvoice?->issue_date ? $alloc->salesInvoice->issue_date->toDateString() : '—' }}
                                </div>
                            </td>
                            <td class="td-secondary py-2.5 px-4" data-label="{{ __('sales.date') }}" dir="ltr">{{ $alloc->salesInvoice?->issue_date ? $alloc->salesInvoice->issue_date->toDateString() : '—' }}</td>
                            <td class="td-end py-2.5 px-4 font-bold">
                                <div class="inline-flex items-center gap-2">
                                    <div class="text-end">
                                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($alloc->allocated_amount) }} {{ $allocationCurrency }}</bdi>
                                        <span class="hidden lg:block text-sm text-text-muted">{{ __('money.payment_consumed') }}: <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($alloc->payment_currency_amount) }} {{ $payment->currency_code }}</bdi></span>
                                        <span x-show="expanded" x-cloak class="lg:hidden text-sm text-text-muted">{{ __('money.payment_consumed') }}: <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($alloc->payment_currency_amount) }} {{ $payment->currency_code }}</bdi></span>
                                    </div>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                            @if($canViewFx)<td class="td-secondary py-2.5 px-4 font-mono" data-label="{{ __('sales.realized_fx') }}" dir="ltr">
                                @php
                                    $fxVal = $alloc->realized_fx_gain_loss_base;
                                    $isPos = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($fxVal);
                                    $isNeg = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isNegative($fxVal);
                                @endphp
                                <span class="{{ $isPos ? 'text-success font-bold' : ($isNeg ? 'text-danger font-bold' : 'text-text-muted') }}">
                                    {{ ! \App\Domain\Sales\Formatters\SalesMoneyFormatter::isZero($fxVal) ? ($isPos ? '+' : '') . \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($fxVal) : '—' }}
                                </span>
                            </td>@endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canViewFx ? 4 : 3 }}" class="py-6 text-center text-text-muted">
                                @if ($payment->is_reversed)
                                    {{ __('money.no_allocations') }}
                                @else
                                    {{ __('sales.unallocated_amount') }}: {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unallocated) }} {{ $payment->currency_code }}
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="p-6 bg-surface-soft/40 border-t border-border flex flex-col md:flex-row justify-between gap-6 text-sm">
            <div class="space-y-3 max-w-md">
                @if ($payment->reference_number)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.reference_number') }}</span>
                        <p class="text-text-secondary text-sm">{{ $payment->reference_number }}</p>
                    </div>
                @endif
                @if ($payment->notes)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.notes') }}:</span>
                        <p class="text-text-secondary text-sm">{{ $payment->notes }}</p>
                    </div>
                @endif
                @if ($payment->reversal_reason)
                    <div class="p-2.5 bg-danger-bg border border-danger/20 rounded-control text-danger">
                        <span class="font-bold block">{{ __('sales.reverse_reason') }}:</span>
                        <p class="text-sm mt-0.5">{{ $payment->reversal_reason }}</p>
                    </div>
                @endif
            </div>

            <div class="w-full md:w-64 space-y-2">
                <div class="flex flex-wrap justify-between gap-x-3 gap-y-1 py-1">
                    <span class="text-text-muted">{{ $amountLabel }}:</span>
                    <span class="font-mono font-bold text-success" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($payment->amount) }} {{ $payment->currency_code }}</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Reverse Modal -->


    @if(! $payment->is_reversed && collect(['sales.document.share', 'money.receipt.view', 'money.receipt.share'])->every(fn ($permission) => auth()->user()->can($permission)))
        <livewire:financial-share-manager subject-type="customer_payment" :subject-id="$payment->id" :key="'financial-share-'.$payment->public_id" />
    @endif
    <x-standalone-reversal-review />
</div>

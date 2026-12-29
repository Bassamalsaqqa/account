<div class="space-y-6">
    <!-- Flash Messages -->
    @if (session()->has('success'))
        <div class="p-4 rounded-control bg-success-bg border border-success text-success text-sm font-bold">
            {{ session('success') }}
        </div>
    @endif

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
                            {{ __('purchasing.reversed') }}
                        </span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-sm font-bold bg-success-bg text-success">
                            {{ __('purchasing.posted') }}
                        </span>
                    @endif
                </div>
                <div class="text-sm text-text-secondary mt-1">
                    {{ __('purchasing.vendor') }}:
                    @if ($payment->vendor || isset($payment->vendor_snapshot['public_id']))
                        <a href="{{ route('vendors.show', $payment->vendor?->public_id ?? $payment->vendor_snapshot['public_id']) }}" class="touch-action font-bold text-text-primary hover:text-primary">
                            {{ $payment->vendorDisplayName() }}
                        </a>
                    @else
                        <span class="font-bold text-text-primary">{{ $payment->vendorDisplayName() }}</span>
                    @endif
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if ($canAllocate)
                    <button type="button" wire:click="openCreditForm" class="px-3 py-1.5 bg-primary text-white rounded-control text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer" wire:loading.attr="disabled" wire:target="openCreditForm">
                        ⚡ {{ __('purchasing.apply_advance') }}
                    </button>
                @endif
                @if ($canReverse)
                    <button type="button"
                            wire:click="openReversalReview" aria-haspopup="dialog" wire:loading.attr="disabled" wire:target="openReversalReview"
                            class="touch-action px-3.5 py-1.5 rounded-control bg-danger-bg text-danger border border-danger/30 text-sm font-bold hover:bg-danger hover:text-white transition-colors cursor-pointer">
                        ✕ {{ __('purchasing.reverse_payment') }}
                    </button>
                @endif

                @if ($singleAllocatedPurchase)
                    <a href="{{ route('purchases.show', $singleAllocatedPurchase->public_id) }}"
                       class="touch-action inline-flex items-center gap-1.5 px-3 py-1.5 rounded-control border border-border text-sm font-bold text-text-secondary hover:text-text-primary hover:bg-surface-soft transition-colors focus-visible:ring-2 focus-visible:ring-primary">
                        <x-icon name="arrow-right" class="w-3.5 h-3.5 rtl:rotate-0 ltr:rotate-180 text-primary" />
                        <span class="wrap-anywhere">{{ __('release_b1_workflow.back_to_purchase') }}: <bdi dir="ltr" class="tabular-nums">{{ $singleAllocatedPurchase->purchase_number }}</bdi></span>
                    </a>
                @endif

                @if(app(\App\Services\Purchasing\VendorFinancialRead::class)->allows((int) $payment->company_id))
                    <x-document-actions route-name="pdf.vendor-payment" :parameters="['publicId' => $payment->public_id]" :permissions="['purchasing.document.pdf']" />
                @endif

                <a href="{{ route('vendor-payments.index') }}"
                   class="touch-action px-3 py-1.5 rounded-control bg-surface-soft text-text-secondary hover:text-text-primary text-sm font-bold transition-colors">
                    {{ __('purchasing.back') }}
                </a>
            </div>
        </div>

        @if ($payment->is_reversed)
            <div class="p-3 rounded-control bg-danger-bg border border-danger text-danger text-sm font-medium space-y-1">
                <div class="font-bold">{{ __('purchasing.reversed') }}</div>
                <div>{{ __('purchasing.reversal_reason') }}: {{ $payment->reversal_reason }}</div>
                <div class="text-sm text-text-secondary" dir="ltr">{{ $payment->reversed_at }}</div>
            </div>
        @endif

        <!-- Metadata Row -->
        <div class="grid grid-cols-2 md:grid-cols-3 gap-4 pt-4 border-t border-border text-sm wrap-anywhere">
            <div class="col-span-full md:col-span-1">
                <span class="text-text-muted block text-sm">{{ __('purchasing.money_account') }}</span>
                <span class="font-bold text-text-primary">{{ $payment->check_id !== null ? __('money.check').' #'.$payment->checkInstrument?->check_number : ($payment->moneyAccount?->displayName() ?? '—') }}</span>
            </div>
            <div>
                <span class="text-text-muted block text-sm">{{ __('purchasing.payment_method') }}</span>
                <span class="font-bold text-text-primary">{{ __('purchasing.' . $payment->payment_method) }}</span>
            </div>
            <div>
                <span class="text-text-muted block text-sm">{{ __('purchasing.currency') ?? __('sales.currency') }}</span>
                <span class="font-bold text-text-primary" dir="ltr">{{ $payment->currency_code }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($payment->exchange_rate) }})</span>
            </div>
        </div>

        <!-- Shared Summary Cards -->
        @php
            $amountLabel = __($payment->is_reversed ? 'money.original_amount' : 'purchasing.paid_amount');
            $unallocated = $payment->unallocated_amount;
            $vendorPaymentCards = [
                [
                    'label' => $amountLabel,
                    'value' => $payment->amount,
                    'currency' => $payment->currency_code,
                    'variant' => 'primary',
                ],
                [
                    'label' => __('purchasing.allocated_amount'),
                    'value' => $payment->allocated_amount,
                    'currency' => $payment->currency_code,
                    'variant' => 'success',
                ],
                [
                    'label' => __('purchasing.unallocated_amount'),
                    'value' => $unallocated,
                    'currency' => $payment->currency_code,
                    'variant' => \Brick\Math\BigDecimal::of((string) $unallocated)->isPositive() ? 'default' : 'muted',
                ],
                [
                    'label' => __('purchasing.payment_date'),
                    'raw_value' => $payment->payment_date->toDateString(),
                    'is_date' => true,
                    'variant' => 'default',
                ],
            ];
        @endphp
        <div>
            <x-document-summary-cards :cards="$vendorPaymentCards" :currency="$payment->currency_code" />
        </div>
    </div>

    <!-- Apply Advance Section (Credit Form) -->
    @if ($showCreditForm)
        <form wire:submit="applyCredit" data-pwa-protect class="bg-surface p-4 sm:p-5 rounded-card space-y-4">
            <div class="flex items-center justify-between pb-2 border-b border-border">
                <h2 class="font-bold text-sm text-text-primary">
                    {{ __('purchasing.apply_advance') }} ({{ $payment->currency_code }})
                </h2>
                <div class="text-sm text-text-secondary">
                    {{ __('purchasing.unallocated_advance') }}:
                    <span class="font-bold text-info" dir="ltr">
                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unallocated) }} {{ $payment->currency_code }}
                    </span>
                </div>
            </div>

            <div class="max-w-xs">
                <label for="vendor-payment-application-date" class="block text-sm font-bold text-text-primary mb-1">
                    {{ __('purchasing.application_date') }} <span class="text-danger">*</span>
                </label>
                <input id="vendor-payment-application-date"
                       type="date"
                       wire:model="applicationDate"
                       @error('applicationDate') aria-invalid="true" aria-describedby="vendor-payment-application-date-error" @enderror
                       class="w-full min-h-11 px-3 rounded-control bg-surface text-sm"
                       required />
                @error('applicationDate') <span id="vendor-payment-application-date-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>

            <div class="space-y-3 pt-2">
                <h3 class="text-sm font-bold text-text-secondary uppercase tracking-wider">
                    {{ __('purchasing.open_purchases') }}
                </h3>

                @forelse ($openPurchases as $purchase)
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3 rounded-control bg-canvas items-center text-sm">
                        <div class="font-mono font-bold text-primary" dir="ltr">
                            {{ $purchase['number'] }}
                            <span class="block text-sm text-text-muted font-normal">{{ $purchase['date'] }}</span>
                        </div>
                        <div>
                            <span class="text-text-muted block text-sm uppercase">{{ __('purchasing.outstanding_balance') }}</span>
                            <span class="font-mono font-bold text-text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($purchase['outstanding']) }} {{ $purchase['currency'] }}</span>
                        </div>
                        <div class="space-y-1">
                            <label for="vendor-credit-amount-{{ $purchase['id'] }}" class="block text-sm text-text-muted uppercase">{{ __('purchasing.allocated') }}</label>
                            <div class="flex items-center gap-2">
                                <input id="vendor-credit-amount-{{ $purchase['id'] }}"
                                       type="text"
                                       inputmode="decimal"
                                       wire:model="creditAmounts.{{ $purchase['id'] }}"
                                       @error('creditAmounts.' . $purchase['id']) aria-invalid="true" aria-describedby="vendor-credit-amount-{{ $purchase['id'] }}-error" @enderror
                                       placeholder="0.00"
                                       class="w-full min-h-11 px-2 rounded-control bg-surface text-sm font-mono font-bold text-end"
                                       dir="ltr" />
                                <span class="text-sm shrink-0" dir="ltr">{{ $purchase['currency'] }}</span>
                            </div>
                            @if($purchase['currency'] !== $payment->currency_code)
                                <label for="vendor-credit-payment-amount-{{ $purchase['id'] }}" class="block text-sm pt-1">
                                    {{ __('money.payment_consumed') }} ({{ $payment->currency_code }})
                                </label>
                                <input id="vendor-credit-payment-amount-{{ $purchase['id'] }}"
                                       type="text"
                                       inputmode="decimal"
                                       wire:model="creditPaymentAmounts.{{ $purchase['id'] }}"
                                       @error('creditPaymentAmounts.' . $purchase['id']) aria-invalid="true" aria-describedby="vendor-credit-payment-amount-{{ $purchase['id'] }}-error" @enderror
                                       class="w-full min-h-11 bg-surface rounded-control p-2 font-mono text-sm"
                                       dir="ltr" />
                            @endif
                            @error('creditAmounts.' . $purchase['id']) <span id="vendor-credit-amount-{{ $purchase['id'] }}-error" role="alert" class="text-danger text-sm block mt-1">{{ $message }}</span> @enderror
                            @error('creditPaymentAmounts.' . $purchase['id']) <span id="vendor-credit-payment-amount-{{ $purchase['id'] }}-error" role="alert" class="text-danger text-sm block mt-1">{{ $message }}</span> @enderror
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-text-muted py-4 text-center">{{ __('purchasing.no_purchases') }}</p>
                @endforelse
            </div>

            @error('creditAmounts') <p role="alert" class="text-danger text-sm font-bold">{{ $message }}</p> @enderror

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-border">
                <button type="button" wire:click="$set('showCreditForm', false)" class="px-3 py-1.5 rounded-control border border-border text-sm font-bold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer">
                    {{ __('purchasing.cancel') }}
                </button>
                <button type="submit" class="px-4 py-1.5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer">
                    ⚡ {{ __('purchasing.apply_advance') }}
                </button>
            </div>
        </form>
    @endif

    <!-- Allocations Table -->
    <div class="bg-surface rounded-card overflow-hidden">
        <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
            {{ __('purchasing.purchase_lines') }} ({{ __('purchasing.allocated') }})
        </div>
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-sm border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-sm uppercase">
                        <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_number') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_date') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('purchasing.allocated') }}</th>
                        @if ($canViewFx)<th class="py-2.5 px-4 text-start">{{ __('purchasing.realized_fx') }}</th>@endif
                        <th class="py-2.5 px-4 text-start">{{ __('purchasing.status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($payment->allocations as $alloc)
                        @php
                            $allocationCurrency = $alloc->openingTradeItem?->currency_code ?? $alloc->purchase?->currency_code ?? $payment->currency_code;
                        @endphp
                        <tr wire:key="vpmt-alloc-{{ $alloc->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                            <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                <div class="wrap-anywhere">
                                    @if ($alloc->openingTradeItem)
                                        <span>{{ __('accounting.opening_balance') }} — <bdi dir="ltr">{{ $alloc->openingTradeItem->public_id }}</bdi></span>
                                    @elseif ($alloc->purchase && auth()->user()?->hasPermissionTo('purchasing.purchase.view'))
                                        <a href="{{ route('purchases.show', $alloc->purchase->public_id) }}" data-row-link class="touch-action text-primary hover:underline">
                                            <bdi dir="ltr" class="tabular-nums">{{ $alloc->purchase->purchase_number }}</bdi>
                                        </a>
                                    @else
                                        <bdi dir="ltr" class="tabular-nums">{{ $alloc->purchase ? $alloc->purchase->purchase_number : ('#' . $alloc->purchase_id) }}</bdi>
                                    @endif
                                </div>
                                <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">
                                    {{ $alloc->purchase?->purchase_date ? $alloc->purchase->purchase_date->toDateString() : '—' }}
                                </div>
                            </td>
                            <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.purchase_date') }}" dir="ltr">
                                {{ $alloc->purchase?->purchase_date ? $alloc->purchase->purchase_date->toDateString() : '—' }}
                            </td>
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
                            @if ($canViewFx)<td class="td-secondary py-2.5 px-4 font-mono" data-label="{{ __('purchasing.realized_fx') }}" dir="ltr">
                                @php
                                    $fxVal = $alloc->realized_fx_gain_loss_base;
                                    $isPos = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($fxVal);
                                    $isNeg = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isNegative($fxVal);
                                @endphp
                                <span class="{{ $isPos ? 'text-danger font-bold' : ($isNeg ? 'text-success font-bold' : 'text-text-muted') }}">
                                    @if (! \App\Domain\Sales\Formatters\SalesMoneyFormatter::isZero($fxVal))
                                        {{ $isPos ? '+' . \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($fxVal) . ' (' . __('purchasing.realized_fx_loss') . ')' : \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($fxVal) . ' (' . __('purchasing.realized_fx_gain') . ')' }}
                                    @else
                                        —
                                    @endif
                                </span>
                            </td>@endif
                            <td class="td-secondary py-2.5 px-4 text-text-secondary" data-label="{{ __('purchasing.status') }}">
                                @if ($payment->is_reversed || $alloc->applicationEvent?->reversed_at !== null)
                                    <span class="px-2 py-0.5 rounded-full text-sm font-bold bg-danger-bg text-danger">
                                        {{ __('purchasing.reversed') }}
                                    </span>
                                @elseif ($alloc->application_event_id === null)
                                    <span class="px-2 py-0.5 rounded-full text-sm font-bold bg-surface-soft text-text-secondary">
                                        {{ __('purchasing.posted') }}
                                    </span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full text-sm font-bold bg-info-bg text-info">
                                        {{ __('purchasing.apply_advance') }} ({{ $alloc->applicationEvent?->application_date?->toDateString() }})
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canViewFx ? 5 : 4 }}" class="py-6 text-center text-text-muted">
                                @if ($payment->is_reversed)
                                    {{ __('money.no_allocations') }}
                                @else
                                    {{ __('purchasing.unallocated_advance') }}: {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unallocated) }} {{ $payment->currency_code }}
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
                        <span class="font-bold text-text-primary block">{{ __('purchasing_documents.reference') }}</span>
                        <p class="text-text-secondary text-sm font-mono"><bdi dir="ltr">{{ $payment->reference_number }}</bdi></p>
                    </div>
                @endif
                @if ($payment->notes)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('purchasing.notes') }}</span>
                        <p class="text-text-secondary text-sm break-words whitespace-pre-line">{{ $payment->notes }}</p>
                    </div>
                @endif
            </div>

            <div class="w-full md:w-64 space-y-2">
                <div class="flex flex-wrap justify-between gap-x-3 gap-y-1 py-1">
                    <span class="text-text-muted">{{ $amountLabel }}:</span>
                    <span class="font-mono font-bold text-text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($payment->amount) }} {{ $payment->currency_code }}</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Reversal Modal -->

    <x-standalone-reversal-review />
</div>

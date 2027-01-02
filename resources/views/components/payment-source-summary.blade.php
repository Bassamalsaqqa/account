@props(['area', 'allocation', 'number', 'currency', 'unallocated', 'paymentCurrency', 'valid', 'settlementOnly' => false])

<section aria-label="{{ __('refinement.payment_summary') }}" class="@container rounded-control bg-surface-soft p-2 sm:p-4 space-y-2">
    @if ($allocation !== null)
    @php
        $due = \Brick\Math\BigDecimal::of((string) ($allocation['outstanding'] ?? '0'));
        $entered = trim((string) ($allocation['allocated_amount'] ?? ''));
        $applied = $valid ? \Brick\Math\BigDecimal::of($entered === '' ? '0' : $entered) : null;
        $remaining = $applied === null ? null : $due->minus($applied);
    @endphp
    @if (filled($number))
        <p class="text-sm font-semibold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ $number }}</bdi></p>
    @endif
    <dl class="grid gap-1 @[26rem]:grid-cols-3 @[26rem]:gap-3 text-sm wrap-anywhere">
        @foreach (['due_now' => $due, 'paying_now' => $applied, 'remaining_after' => $remaining] as $label => $value)
            <div class="flex flex-wrap justify-between gap-x-2 @[26rem]:grid @[26rem]:row-span-2 @[26rem]:grid-rows-subgrid">
                <dt class="text-text-secondary">{{ __('refinement.'.$label) }}</dt>
                <dd class="min-w-0 @[26rem]:mt-1 font-semibold text-text-primary">
                    <span x-cloak x-show="!previewCurrent">{{ $label === 'remaining_after' ? __('refinement.updating_balance') : '—' }}</span>
                    <span x-cloak x-show="previewCurrent">
                        @if ($value === null)
                            {{ __('money.unavailable') }}
                        @else
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($value) }} {{ $currency }}</bdi>
                        @endif
                    </span>
                </dd>
            </div>
        @endforeach
    </dl>
    @if ($valid && \Brick\Math\BigDecimal::of($unallocated)->isPositive())
        <p x-cloak x-show="previewCurrent" class="text-sm text-text-secondary wrap-anywhere">
            <bdi dir="ltr" class="font-mono font-semibold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unallocated) }} {{ $paymentCurrency }}</bdi>
            {{ $settlementOnly ? __('payment_entry.purchasing.excess') : __('refinement.extra_payment.'.$area) }}
        </p>
    @endif
    @endif
</section>

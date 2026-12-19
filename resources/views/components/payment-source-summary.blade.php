@props(['allocation', 'number', 'currency', 'unallocated', 'paymentCurrency'])

<section aria-label="{{ __('refinement.payment_summary') }}" class="rounded-control bg-surface-soft p-2 sm:p-4 space-y-2">
    @if ($allocation !== null)
@php
    $due = \Brick\Math\BigDecimal::of((string) ($allocation['outstanding'] ?? '0'));
    $entered = trim((string) ($allocation['allocated_amount'] ?? ''));
    $applied = $entered === '' ? \Brick\Math\BigDecimal::zero()
        : (preg_match('/^-?\d+(?:\.\d{1,6})?$/D', $entered) ? \Brick\Math\BigDecimal::max('0', $entered) : null);
    $remaining = $applied === null || $applied->isGreaterThan($due) ? null : $due->minus($applied);
@endphp
    @if (filled($number))
        <p class="text-sm font-semibold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ $number }}</bdi></p>
    @endif
    <dl class="grid grid-cols-3 gap-x-1 sm:gap-x-3 text-sm wrap-anywhere">
        @foreach (['due_now' => $due, 'paying_now' => $applied, 'remaining_after' => $remaining] as $label => $value)
            <div class="grid row-span-2 grid-rows-subgrid">
                <dt class="text-text-secondary">{{ __('refinement.'.$label) }}</dt>
                <dd class="mt-1 font-semibold text-text-primary">
                    @if ($value === null)
                        {{ __('money.unavailable') }}
                    @else
                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($value, $currency) }} {{ $currency }}</bdi>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
    @if ($remaining !== null && \Brick\Math\BigDecimal::of($unallocated)->isPositive())
        <p class="text-sm text-text-secondary">{{ __('refinement.extra_payment') }} <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($unallocated, $paymentCurrency) }} {{ $paymentCurrency }}</bdi></p>
    @endif
    @endif
</section>

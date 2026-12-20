@props(['area', 'allocation', 'number', 'currency', 'unallocated', 'paymentCurrency'])

<section aria-label="{{ __('refinement.payment_summary') }}" class="rounded-control bg-surface-soft p-2 sm:p-4 space-y-2">
    @if ($allocation !== null)
    @php
        $due = \Brick\Math\BigDecimal::of((string) ($allocation['outstanding'] ?? '0'));
        $entered = trim((string) ($allocation['allocated_amount'] ?? ''));
        $applied = $entered === '' ? \Brick\Math\BigDecimal::zero()
            : (preg_match('/^-?\d+(?:\.\d{1,6})?$/D', $entered) ? \Brick\Math\BigDecimal::max('0', $entered) : null);
        // Automatic allocation clears to zero for blank or invalid input. A manual zero is meaningful.
        if ($currency === $paymentCurrency && $applied?->isZero()) {
            $applied = null;
        }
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
                    @if ($label !== 'due_now')
                        <span wire:dirty wire:target="amount,money_account_id">{{ $label === 'remaining_after' ? __('refinement.updating_balance') : '—' }}</span>
                    @endif
                    <span @if ($label !== 'due_now') wire:dirty.remove wire:target="amount,money_account_id" @endif>
                        @if ($value === null)
                            {{ __('money.unavailable') }}
                        @else
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatMoneyInput($value) }} {{ $currency }}</bdi>
                        @endif
                    </span>
                </dd>
            </div>
        @endforeach
    </dl>
    @if ($remaining !== null && ! $errors->hasAny(['amount', 'allocations', 'allocations.*', 'exchange_rate']) && \Brick\Math\BigDecimal::of($unallocated)->isPositive())
        <p wire:dirty.remove wire:target="amount,money_account_id" class="text-sm text-text-secondary wrap-anywhere">
            <bdi dir="ltr" class="font-mono font-semibold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatMoneyInput($unallocated) }} {{ $paymentCurrency }}</bdi>
            {{ __('refinement.extra_payment.'.$area) }}
        </p>
    @endif
    @endif
</section>

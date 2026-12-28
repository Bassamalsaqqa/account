@props(['movement', 'baseCurrency'])
@use('App\Domain\Sales\Formatters\SalesMoneyFormatter')

@php
    // Cash and bank are debit-normal assets. Reversal lines already swap the two sides.
    $direction = match (true) {
        SalesMoneyFormatter::isPositive($movement->debit_base) && SalesMoneyFormatter::isZero($movement->credit_base) => 'in',
        SalesMoneyFormatter::isPositive($movement->credit_base) && SalesMoneyFormatter::isZero($movement->debit_base) => 'out',
        default => null,
    };
@endphp
<div class="min-w-0 text-end wrap-anywhere">
    @if ($direction !== null)
        <span class="text-sm font-medium text-text-secondary">{{ __('money.'.$direction) }}</span>
        <x-money-account-amount transaction class="font-bold text-text-primary"
            :amount="$movement->transaction_amount" :currency="$movement->transaction_currency_code"
            :base-amount="$direction === 'in' ? $movement->debit_base : $movement->credit_base" :base-currency="$baseCurrency" />
    @else
        {{-- Keep both recorded sides when an older row has no single direction. --}}
        @if ($movement->transaction_amount !== null)
            <span>{{ __('money.transaction') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ SalesMoneyFormatter::displayMoney($movement->transaction_amount) }} {{ $movement->transaction_currency_code }}</bdi></span>
        @endif
        @foreach (['in' => $movement->debit_base, 'out' => $movement->credit_base] as $side => $value)
            <span class="block">{{ __('money.'.$side) }} <bdi dir="ltr" class="font-mono tabular-nums">{{ SalesMoneyFormatter::displayMoney($value) }} {{ $baseCurrency }}</bdi></span>
        @endforeach
    @endif
</div>

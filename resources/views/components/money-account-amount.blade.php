@props(['amount', 'currency', 'baseAmount', 'baseCurrency', 'transaction' => false])
@use('App\Domain\Sales\Formatters\SalesMoneyFormatter')
@use('Brick\Math\BigDecimal')

@php
    $distinctTransaction = $transaction && $currency === $baseCurrency && $amount !== null
        && ! BigDecimal::of($amount)->isEqualTo($baseAmount);
@endphp
<span {{ $attributes->class('block min-w-0 wrap-anywhere') }}>
    @if ($amount === null && $currency !== null)
        <span class="text-sm font-normal text-text-secondary">{{ __('money.unavailable') }} <bdi dir="ltr">{{ $currency }}</bdi></span>
    @elseif ($amount !== null)
        @if ($distinctTransaction)
            <span class="text-xs font-normal text-text-secondary">{{ __('money.transaction') }}</span>
        @endif
        <bdi dir="ltr" class="font-mono tabular-nums">{{ SalesMoneyFormatter::displayMoney($amount) }} {{ $currency }}</bdi>
        @if ($currency === null)
            <span class="text-xs font-normal text-text-secondary">{{ __('money.currency_unknown') }}</span>
        @endif
    @endif
    @if ($currency !== $baseCurrency || $amount === null || $distinctTransaction)
        <span @class(['mt-0.5 block whitespace-normal', 'text-xs font-normal text-text-secondary' => $amount !== null])>
            <span class="text-xs font-normal text-text-secondary">{{ __('money.base_value') }}</span>
            <bdi dir="ltr" class="font-mono tabular-nums">{{ SalesMoneyFormatter::displayMoney($baseAmount) }} {{ $baseCurrency }}</bdi>
        </span>
    @endif
</span>

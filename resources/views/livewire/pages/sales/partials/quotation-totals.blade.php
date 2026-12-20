@php
    $hasDiscount = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($discount);
@endphp
<dl class="space-y-1 text-sm">
    @foreach (['subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax] as $key => $amount)
        @continue($key === 'discount' && !$hasDiscount)
        <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1">
            <dt class="text-text-secondary">{{ __('sales.'.($key === 'discount' && $scope === 'line' ? 'manual_discount' : $key)) }}</dt>
            <dd @class(['min-w-0 wrap-anywhere font-semibold tabular-nums', 'text-danger' => $key === 'discount'])>
                <bdi dir="ltr">{{ $key === 'discount' ? '−' : '' }}{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($amount, $currency) }} {{ $currency }}</bdi>
            </dd>
        </div>
    @endforeach
    <div @class(['flex-wrap items-baseline justify-between gap-x-2 pt-2 border-t border-border font-bold', 'hidden lg:flex' => $preview, 'flex' => !$preview])>
        <dt class="text-base">{{ __('sales.grand_total') }}</dt>
        <dd class="min-w-0 wrap-anywhere text-2xl sm:text-3xl tabular-nums">
            <bdi dir="ltr" @if ($preview) data-document-total @endif>{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($total, $currency) }} {{ $currency }}</bdi>
        </dd>
    </div>
</dl>

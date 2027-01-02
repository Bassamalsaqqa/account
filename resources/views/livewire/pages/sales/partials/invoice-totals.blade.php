@if ($documentTotalsValid)
    <div class="document-total flex flex-wrap items-baseline justify-between gap-x-2 text-base font-extrabold text-text-primary">
        <span>{{ __('sales.grand_total') }}</span>
        <span data-document-total class="font-mono text-2xl tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewGrandTotal) }} {{ $currency_code }}</span>
    </div>

    <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1">
        <span class="text-text-secondary">{{ __('sales.subtotal') }}</span>
        <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewSubtotal) }} {{ $currency_code }}</span>
    </div>

    @php
        $hasDiscountAmount = false;
        if ($documentTotalsValid && isset($previewDiscountTotal) && $previewDiscountTotal !== '') {
            try {
                $hasDiscountAmount = \Brick\Math\BigDecimal::of($previewDiscountTotal)->isPositive();
            } catch (\Throwable) {
                $hasDiscountAmount = false;
            }
        }
    @endphp
    @if($hasDiscountAmount)
        <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1 text-text-secondary">
            <span>{{ ($discount_scope ?? 'document') === 'line' ? __('sales.manual_discount') : __('sales.discount') }}</span>
            <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">-{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewDiscountTotal) }} {{ $currency_code }}</span>
        </div>
    @endif
    @if ($taxes->isNotEmpty() || \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($previewTaxTotal))
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1">
        <span class="text-text-secondary">{{ __('sales.tax') }}</span>
        <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewTaxTotal) }} {{ $currency_code }}</span>
    </div>
    @endif
@elseif (! $hideStarter && $lines !== [])
    <p role="status" class="text-sm font-semibold text-warning">{{ __('camera.totals_unavailable') }}</p>
@else
    <div class="document-total flex flex-wrap items-center justify-between gap-2">
        <span>{{ __('sales.grand_total') }}</span>
        <bdi dir="ltr" class="font-bold tabular-nums">— {{ $currency_code }}</bdi>
    </div>
@endif

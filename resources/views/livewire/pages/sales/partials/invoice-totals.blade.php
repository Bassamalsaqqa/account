@if ($documentTotalsValid)
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1 border-b border-border/50">
        <span class="text-text-secondary">{{ __('sales.subtotal') }}</span>
        <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($previewSubtotal, $currency_code) }} {{ $currency_code }}</span>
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
        <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1 border-b border-border/50 text-danger">
            <span>{{ ($discount_scope ?? 'document') === 'line' ? __('sales.manual_discount') : __('sales.discount') }}</span>
            <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">-{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($previewDiscountTotal, $currency_code) }} {{ $currency_code }}</span>
        </div>
    @endif
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-1 border-b border-border/50">
        <span class="text-text-secondary">{{ __('sales.tax') }}</span>
        <span class="font-mono font-bold tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($previewTaxTotal, $currency_code) }} {{ $currency_code }}</span>
    </div>
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 py-2 border-t border-border text-base font-extrabold text-text-primary">
        <span>{{ __('sales.grand_total') }}</span>
        <span data-document-total class="font-mono text-2xl sm:text-3xl tabular-nums wrap-anywhere" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($previewGrandTotal, $currency_code) }} {{ $currency_code }}</span>
    </div>
@elseif (! $hideStarter && $lines !== [])
    <p role="status" class="text-sm font-semibold text-warning">{{ __('camera.totals_unavailable') }}</p>
@else
    <p role="status" class="text-sm text-text-secondary">{{ __('sales.invoice_empty') }}</p>
@endif

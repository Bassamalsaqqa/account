@php
    $showTotals = ! $cartEmpty && $documentTotalsValid;
    $hasDiscount = $showTotals && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($totals['discount'] ?? null);
    $hasTax = $showTotals && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($totals['tax'] ?? null);
@endphp
<div data-purchase-summary class="py-1 text-sm space-y-2">
    <div class="min-h-5 flex flex-wrap justify-between gap-2">
        <h2 class="font-bold text-base">{{ __('purchasing.purchase_summary') }}</h2>
        <p wire:loading.delay wire:target="lines,exchange_rate,discount_value,discount_type,currency_code,vendor_id" role="status" class="text-xs text-text-secondary">{{ __('purchasing.updating_totals') }}</p>
    </div>
    @unless ($cartEmpty)
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-text-secondary">{{ __('purchasing.subtotal') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">
                {{ $showTotals ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($totals['subtotal'] ?? null) : '—' }} {{ $currency_code }}
            </bdi>
        </div>
    @endunless

    @if ($hasDiscount)
        <div class="flex flex-wrap items-center justify-between gap-2 text-text-secondary">
            <span>{{ __($discount_scope === 'line' ? 'purchasing.manual_discount' : 'purchase_entry.deducted') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">−{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($totals['discount']) }} {{ $currency_code }}</bdi>
        </div>
    @endif
    @if (! $cartEmpty && ($taxes->isNotEmpty() || $hasTax))
        <div class="flex flex-wrap items-center justify-between gap-2 text-text-secondary">
            <span>{{ __('purchasing.tax') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">{{ $showTotals ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($totals['tax'] ?? null) : '—' }} {{ $currency_code }}</bdi>
        </div>
    @endif
    <div class="document-total flex flex-wrap items-baseline justify-between gap-2">
        <span class="font-bold">{{ __('purchasing.total') }}</span>
        @if ($cartEmpty)
            <span class="text-text-secondary">{{ __('purchase_entry.choose_product') }}</span>
        @else
            <bdi dir="ltr" @if ($showTotals) data-document-total @endif class="tabular-nums text-2xl font-bold wrap-anywhere">{{ $displayTotal }} {{ $currency_code }}</bdi>
        @endif
    </div>
    @if (! $cartEmpty && ! $documentTotalsValid)
        <p role="status" class="text-sm text-warning">{{ __('camera.totals_unavailable') }}</p>
    @endif
</div>

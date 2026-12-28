@php
    $showTotals = ! $cartEmpty && $documentTotalsValid;
    $hasDiscount = $showTotals && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($totals['discount'] ?? null);
    $hasTax = $showTotals && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($totals['tax'] ?? null);
@endphp
<div class="border-y border-border py-3 text-sm space-y-2">
    <div class="min-h-5 flex flex-wrap justify-between gap-2">
        <h2 class="font-bold text-base">{{ __('purchasing.purchase_summary') }}</h2>
        <p wire:loading.delay wire:target="lines,exchange_rate,discount_value,discount_type,currency_code,vendor_id" role="status" class="text-xs text-text-secondary">{{ __('purchasing.updating_totals') }}</p>
    </div>
    @unless ($cartEmpty)
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-text-secondary">{{ __('purchasing.subtotal') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">
                {{ $showTotals ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($totals['subtotal'] ?? null, $currency_code) : '—' }} {{ $currency_code }}
            </bdi>
        </div>
    @endunless

    @if ($discount_scope === 'document')
        <div class="flex flex-wrap items-center justify-between gap-x-2">
            <span class="font-semibold">{{ __('purchasing.document_discount') }}</span>
            <button type="button" data-purchase-discount wire:click="toggleDiscountControl"
                    aria-expanded="{{ $showDiscountControl ? 'true' : 'false' }}" aria-controls="purchase-document-discount-container"
                    :disabled="documentBusy || saving" wire:loading.attr="disabled" wire:target="toggleDiscountControl"
                    @class(['min-h-11 lg:min-h-9.5 px-2 rounded-control font-semibold hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary',
                        'text-danger' => $showDiscountControl, 'border border-border-control text-primary' => ! $showDiscountControl])>
                {{ $showDiscountControl ? __('purchasing.remove_discount') : '+ '.__('purchasing.add_discount') }}
            </button>
        </div>
        <div id="purchase-document-discount-container" @if (! $showDiscountControl) hidden @endif>
            @if ($showDiscountControl)
                <div class="grid @if($discount_type !== 'none') min-[360px]:grid-cols-2 @else grid-cols-1 @endif gap-2">
                    <div>
                        <label for="purchase-discount-type" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.discount') }}</label>
                        <select id="purchase-discount-type" wire:model.live="discount_type" class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
                            <option value="none">{{ __('purchasing.discount_none') }}</option>
                            <option value="percent">{{ __('purchasing.discount_percent') }}</option>
                            <option value="fixed">{{ __('purchasing.discount_fixed') }}</option>
                        </select>
                    </div>
                    @if ($discount_type !== 'none')
                        <div>
                            <label for="purchase-discount-value" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.discount_value') }} <bdi dir="ltr">({{ $discount_type === 'percent' ? '%' : $currency_code }})</bdi></label>
                            <input id="purchase-discount-value" @error('discount_value') aria-invalid="true" aria-describedby="purchase-discount-value-error" @enderror type="text" inputmode="decimal" dir="ltr" wire:model="discount_value" data-purchase-preview-input class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-surface rounded-control text-base lg:text-sm font-mono tabular-nums" placeholder="0.00" :disabled="documentBusy || saving" />
                        </div>
                    @endif
                </div>
                @error('discount_value')
                    @if ($focusFormErrors)
                        <span x-init="$nextTick(() => document.getElementById('purchase-discount-value')?.focus())"></span>
                    @endif
                    <span id="purchase-discount-value-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span>
                @enderror
            @endif
        </div>
    @endif
    @if ($hasDiscount)
        <div class="flex flex-wrap items-center justify-between gap-2 text-text-secondary">
            <span>{{ __($discount_scope === 'line' ? 'purchasing.manual_discount' : 'purchase_entry.deducted') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">−{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($totals['discount'], $currency_code) }} {{ $currency_code }}</bdi>
        </div>
    @endif
    @if (! $cartEmpty && ($taxes->isNotEmpty() || $hasTax))
        <div class="flex flex-wrap items-center justify-between gap-2 text-text-secondary">
            <span>{{ __('purchasing.tax') }}</span>
            <bdi dir="ltr" class="font-semibold tabular-nums">{{ $showTotals ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($totals['tax'] ?? null, $currency_code) : '—' }} {{ $currency_code }}</bdi>
        </div>
    @endif
    <div class="flex flex-wrap items-baseline justify-between gap-2 pt-2 border-t border-border">
        <span class="font-bold">{{ __('purchasing.total') }}</span>
        @if ($cartEmpty)
            <span class="text-text-secondary">{{ __('purchase_entry.choose_product') }}</span>
        @else
            <bdi dir="ltr" @if ($showTotals) data-document-total @endif class="tabular-nums text-3xl font-bold">{{ $displayTotal }} {{ $currency_code }}</bdi>
        @endif
    </div>
    @if (! $cartEmpty && ! $documentTotalsValid)
        <p role="status" class="text-sm text-warning">{{ __('camera.totals_unavailable') }}</p>
    @endif
</div>

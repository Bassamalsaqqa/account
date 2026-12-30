<p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
<div @unless ($isModal) data-mobile-actions @endunless
     class="flex flex-wrap items-center justify-end gap-2 bg-surface {{ $isModal ? 'payment-dialog-actions' : 'mobile-form-actions sticky z-20 py-3 lg:static' }}">
    @if (! $invalidPaymentSource && $money_account_id && $sourceOpen && ! $errors->hasAny(['amount', 'allocations', 'allocations.*', 'exchange_rate']))
        <div role="status" aria-atomic="true"
             @if ($fromDocument) x-cloak x-show="previewCurrent"
             @else wire:dirty.remove wire:target="amount,money_account_id,exchange_rate,allocations" @endif
             class="me-auto basis-full sm:basis-auto text-sm font-semibold wrap-anywhere">
            @if ($previewValid && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($unallocatedAmount))
                {{ ($settlementOnly ?? false) ? __('payment_entry.purchasing.excess') : __('payment_entry.'.$area.'.advance') }}
                <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unallocatedAmount) }} {{ $currency_code }}</bdi>
            @elseif (\App\Domain\Sales\Formatters\SalesMoneyFormatter::isNegative($unallocatedAmount))
                <span class="text-danger">{{ __('money.allocation_above_payment') }}</span>
            @endif
        </div>
    @endif
    @if ($isModal)
        <button type="button" @click="$dispatch('dialog-close')" class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer">{{ __('workflow.close') }}</button>
    @else
        <a href="{{ route($cancelRoute) }}"
           class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors">
            {{ $cancelLabel }}
        </a>
    @endif
    <button type="submit" :disabled="saving || operationBlocked"
            class="min-h-11 lg:min-h-9.5 grow sm:grow-0 inline-flex items-center justify-center gap-2 focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 px-4 rounded-control bg-primary text-white text-base lg:text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer" wire:loading.attr="disabled" wire:target="save">
        {{ $submitLabel }}
    </button>
</div>

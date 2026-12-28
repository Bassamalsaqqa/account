@if ($originalPrices !== null)
    <section x-cloak x-show="previewCurrent" aria-label="{{ __('sales.check_prices') }}" class="space-y-1 border-s-2 border-warning ps-3">
        <p class="text-sm font-semibold" role="status">{{ __('sales.price_currency_changed', ['to' => $currency_code]) }}</p>
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="applyCataloguePrices" wire:loading.attr="disabled" class="touch-action font-semibold text-primary hover:underline">{{ __('sales.refresh_prices') }}</button>
            @if ($allowEnteredPrices)
                <button type="button" wire:click="acceptEnteredPrices" wire:loading.attr="disabled" class="touch-action font-semibold text-text-secondary hover:underline">{{ __('sales.accept_prices', ['currency' => $currency_code]) }}</button>
            @endif
        </div>
    </section>
@elseif ($customerCurrencyHint)
    <p role="status" class="text-sm text-text-secondary">{{ __('sales.currency_kept', ['currency' => $currency_code, 'preferred' => $customerCurrencyHint]) }}</p>
@endif

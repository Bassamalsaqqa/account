@props(['cleared', 'currency'])

<div role="status" aria-atomic="true" class="text-sm text-text-secondary">
    @if ($cleared)
        <p class="mt-1.5">{{ __('money.amount_cleared_for_currency') }} <bdi dir="ltr">{{ $currency }}</bdi>.</p>
    @endif
</div>

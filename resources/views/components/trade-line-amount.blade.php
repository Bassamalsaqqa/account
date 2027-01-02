@props(['discount', 'currency'])
@if (\App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($discount))
    <div {{ $attributes->class('line-net min-w-0 max-w-full') }}>
        {{ $slot }}
        <small class="block text-xs text-text-secondary tabular-nums" data-line-discount
               title="{{ __('documents.discount_share') }} ({{ $currency }})">
            <span class="sr-only">{{ __('documents.discount_share') }}</span>
            <span dir="ltr" class="block whitespace-nowrap overflow-x-auto">−{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($discount) }}<span class="sr-only"> {{ $currency }}</span></span>
        </small>
    </div>
@else
    {{ $slot }}
@endif

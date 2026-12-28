@props(['aging', 'currency'])

<dl aria-label="{{ __('sales.aging_analysis') }}" data-aging-currency="{{ $currency }}"
    class="grid grid-cols-2 gap-2 text-xs sm:grid-cols-3 xl:grid-cols-6">
    @foreach (\App\Services\Sales\StatementPresentation::CUSTOMER_AGING as $bucket => $label)
        <div data-aging="{{ $bucket }}" @class([
            'min-w-0 [overflow-wrap:anywhere]',
            'col-span-full flex flex-wrap items-baseline justify-between gap-1 text-sm' => $bucket === 'total',
            'rounded-control bg-canvas p-2' => $bucket !== 'total',
        ])>
            <dt class="text-text-secondary">{{ __('sales.'.$label) }}</dt>
            <dd class="font-bold text-text-primary">
                <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney((string) $aging[$bucket], $currency) }} {{ $currency }}</bdi>
            </dd>
        </div>
    @endforeach
</dl>

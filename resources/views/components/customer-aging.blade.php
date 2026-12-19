@props(['aging', 'currency'])

<dl aria-label="{{ __('sales.aging_analysis') }}" data-aging-currency="{{ $currency }}"
    class="grid grid-cols-2 gap-2 text-xs sm:grid-cols-3 xl:grid-cols-6">
    @foreach ([
        'total' => 'aging_outstanding',
        'unspecified' => 'aging_unspecified',
        'current' => 'aging_current',
        'days_1_30' => 'aging_1_30',
        'days_31_60' => 'aging_31_60',
        'days_61_90' => 'aging_61_90',
        'days_90_plus' => 'aging_90_plus',
    ] as $bucket => $label)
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

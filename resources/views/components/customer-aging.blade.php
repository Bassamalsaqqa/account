@props(['statement', 'toDate' => null])

@php
    $currency = $statement['currency'];
    $summary = \App\Services\Sales\StatementPresentation::customerAgingSummary($statement, $toDate);
    $labels = \App\Services\Sales\StatementPresentation::CUSTOMER_AGING;
@endphp

<dl aria-label="{{ __('sales.aging_analysis') }}" data-aging-currency="{{ $currency }}"
    class="grid grid-cols-2 gap-2 text-xs sm:grid-cols-3 xl:grid-cols-6">
    @foreach ($summary as $field => $amount)
        <div data-aging="{{ $field }}" @class([
            'col-span-full flex min-w-0 flex-wrap items-baseline justify-between gap-1 text-sm [overflow-wrap:anywhere]',
            'sm:col-span-1 sm:flex-col xl:col-span-2' => count($summary) > 1,
        ])>
            <dt class="text-text-secondary">{{ __('sales.'.($labels[$field] ?? 'aging_'.$field)) }}</dt>
            <dd class="font-bold text-text-primary">
                <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($amount) }} {{ $currency }}</bdi>
            </dd>
        </div>
    @endforeach
    @foreach (array_diff_key($labels, $summary) as $bucket => $label)
        <div data-aging="{{ $bucket }}" class="min-w-0 rounded-control bg-canvas p-2 [overflow-wrap:anywhere]">
            <dt class="text-text-secondary">{{ __('sales.'.$label) }}</dt>
            <dd class="font-bold text-text-primary">
                <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($statement['aging'][$bucket]) }} {{ $currency }}</bdi>
            </dd>
        </div>
    @endforeach
</dl>

@php
    $presenter = app(\App\Application\Reporting\Presentation\ReportPresenter::class);
    $table = new \App\Application\Reporting\Presentation\ReportTable(
        $presenter, $definition['key'] ?? $result->reportType, $result, $columns, $company->base_currency_code
    );
    $hasLinks = (bool) array_filter($sourceLinks);
@endphp
<div class="overflow-x-auto">
    <table class="data-table data-table--responsive merchant-table report-table w-full text-sm text-start border-collapse">
        <caption class="sr-only">{{ $title }}</caption>
        <thead class="bg-surface-soft border-b border-border text-sm text-text-secondary">
            <tr>
                @foreach ($table->columns as $column)
                    <th scope="col" class="py-3 px-4 text-start whitespace-nowrap">{{ $column['label'] }}</th>
                @endforeach
                @if ($hasLinks)
                    <th scope="col" class="py-3 px-4 text-end whitespace-nowrap">{{ __('reports.open_source') }}</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-border">
            @include('livewire.pages.reporting.rows')
        </tbody>
    </table>
</div>

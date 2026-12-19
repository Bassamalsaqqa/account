@php
    $presenter = app(\App\Application\Reporting\Presentation\ReportPresenter::class);
    $table = new \App\Application\Reporting\Presentation\ReportTable(
        $presenter, $definition['key'] ?? $result->reportType, $result, $columns, $company->base_currency_code
    );
    $hasLinks = (bool) array_filter($sourceLinks);
@endphp
<div class="overflow-x-auto">
    <table class="data-table data-table--responsive merchant-table w-full text-sm text-start border-collapse">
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
            @foreach ($result->rows as $rowIndex => $row)
                @php
                    $measure = $table->measure($row);
                    $details = count($table->columns) > ($measure ? 2 : 1) || !empty($sourceLinks[$rowIndex]);
                @endphp
                <tr wire:key="report-row-{{ $rowIndex }}" data-row-surface x-data="{ expanded: false }"
                    :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft">
                    @foreach ($table->columns as $key => $column)
                        @php
                            $primary = $loop->first;
                            $answer = $key === $measure;
                            $decimal = $column['type'] === 'decimal';
                            $value = $presenter->displayValue($row, $column);
                            $unit = $decimal ? $presenter->unit($result, $row, $key) : '';
                        @endphp
                        <td @class([
                            'py-3 px-4 wrap-anywhere',
                            'td-primary font-semibold text-text-primary' => $primary,
                            'td-end font-bold' => $answer,
                            'td-secondary' => !$primary && !$answer,
                            'tabular-nums lg:whitespace-nowrap' => $decimal,
                            'lg:max-w-64' => !$decimal,
                        ]) @if (!$primary && !$answer) data-label="{{ $column['label'] }}" @endif>
                            @if ($answer)
                                <span class="lg:hidden block font-sans text-sm font-normal text-text-secondary">{{ $table->measureLabel($row, $key) }}</span>
                            @endif
                            <div class="flex min-w-0 flex-wrap gap-x-1 items-baseline {{ $answer ? 'justify-end lg:justify-start' : '' }}">
                                <span @if ($decimal) dir="ltr" @endif class="inline-flex min-w-0 flex-wrap gap-x-1 items-baseline {{ $decimal ? '' : 'whitespace-normal' }}">
                                    <bdi dir="{{ $decimal || preg_match('/(?:^|_)(?:date|number|sku|code|period|period_key)$/D', $key) ? 'ltr' : 'auto' }}">{{ $value ?? __('reports.unavailable') }}</bdi>
                                    @if ($unit !== '')
                                        <span class="text-sm font-medium text-text-secondary"><bdi dir="{{ preg_match('/^[A-Z]{3}$/D', $unit) ? 'ltr' : 'auto' }}">{{ $unit }}</bdi></span>
                                    @endif
                                </span>
                            </div>
                            @if ($primary)
                                <div class="lg:hidden font-normal text-sm text-text-secondary" x-show="!expanded">
                                    @foreach ($table->context($row) as $context)
                                        <bdi class="block">{{ $context }}</bdi>
                                    @endforeach
                                </div>
                                @if (!$measure)
                                    <span class="lg:hidden block font-normal">{{ __('reports.unavailable') }}</span>
                                @endif
                            @endif
                            @if ($details && ($answer || ($primary && !$measure)))
                                <x-row-details-toggle :labelled="true" class="mt-1 gap-1 px-2 font-medium" />
                            @endif
                        </td>
                    @endforeach
                    @if ($hasLinks)
                        <td class="table-actions py-3 px-4 text-end">
                            @if (!empty($sourceLinks[$rowIndex]))
                                <div class="row-action-group justify-end">
                                    @foreach ($sourceLinks[$rowIndex] as $link)
                                        <x-row-action :href="$link['url']" :label="$link['label']" icon="eye" />
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

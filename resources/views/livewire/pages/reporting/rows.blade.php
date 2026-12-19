@foreach ($result->rows as $rowIndex => $row)
    @php
        $measure = $table->measure($row);
        $details = count($table->columns) > ($measure ? 2 : 1) || ! empty($sourceLinks[$rowIndex]);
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
                $role = $primary ? 'td-primary font-semibold text-text-primary' : ($answer ? 'td-end font-bold' : 'td-secondary');
                $ltr = $decimal || preg_match('/(?:^|_)(?:date|number|sku|code|period|period_key)$/D', $key);
            @endphp
            <td class="{{ $role }} {{ $decimal ? 'tabular-nums' : 'lg:max-w-64' }}" data-label="{{ $column['label'] }}">
                @if ($answer)
                    <span class="lg:hidden block font-sans text-sm font-normal text-text-secondary">{{ $table->measureLabel($row, $key) }}</span>
                @endif
                <span class="report-value" @if ($decimal) dir="ltr" @endif>
                    <bdi dir="{{ $ltr ? 'ltr' : 'auto' }}">{{ $value ?? __('reports.unavailable') }}</bdi>
                    @if ($unit !== '')
                        <bdi class="text-sm font-medium text-text-secondary" dir="{{ preg_match('/^[A-Z]{3}$/D', $unit) ? 'ltr' : 'auto' }}">{{ $unit }}</bdi>
                    @endif
                </span>
                @if ($primary || $answer)
                    @if ($primary)
                        <div class="lg:hidden font-normal text-sm text-text-secondary" x-show="!expanded">
                            @foreach ($table->context($row, $measure) as $context)
                                <bdi class="block">{{ $context }}</bdi>
                            @endforeach
                        </div>
                        @if (! $measure)
                            <span class="lg:hidden block font-normal">{{ __('reports.unavailable') }}</span>
                        @endif
                    @endif
                    @if ($details && ($answer || ! $measure))
                        <x-row-details-toggle :labelled="true" class="mt-1 gap-1 px-2 font-medium" />
                    @endif
                @endif
            </td>
        @endforeach
        @if ($hasLinks)
            <td class="table-actions py-3 px-4 text-end">
                @if (! empty($sourceLinks[$rowIndex]))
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

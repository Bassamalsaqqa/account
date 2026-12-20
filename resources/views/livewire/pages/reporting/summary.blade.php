@php
    $answers = \App\Application\Reporting\Presentation\ReportSummary::answers($result);
    $visible = count(array_filter($totals, static fn ($item) => in_array($item['key'], $answers, true)));
    // No configured answer may be available, e.g. an empty currency breakdown.
    $preview = $visible > 0 ? $visible : count($totals);
@endphp
<section class="rounded-card bg-surface border border-border px-4 lg:px-5" aria-labelledby="report-summary-heading">
    <h2 id="report-summary-heading" class="sr-only">{{ __('reports.summary') }}</h2>
    @foreach (array_filter([array_slice($totals, 0, $preview), array_slice($totals, $preview)]) as $metrics)
        @if (!$loop->first)
            <details class="border-t border-border">
                <summary class="min-h-11 py-3 text-sm font-bold text-primary cursor-pointer">{{ __('reports.more_figures') }}</summary>
        @endif
        <dl class="divide-y divide-border">
            @foreach ($metrics as $metric)
                @php
                    $headline = $loop->first && $loop->parent->first && $visible;
                    $label = \App\Application\Reporting\Presentation\ReportSummary::label($result->reportType, $metric);
                @endphp
                <div class="flex flex-wrap justify-between gap-x-3 gap-y-1 items-baseline py-2.5 wrap-anywhere">
                    <dt @class(['text-sm font-semibold', 'text-text-primary' => $headline, 'text-text-secondary' => !$headline])>{{ $label }}</dt>
                    <dd @class(['tabular-nums font-bold text-text-primary', 'text-2xl lg:text-3xl' => $headline, 'text-base' => !$headline])>
                        <bdi dir="ltr">{{ \App\Application\Reporting\Presentation\ReportSummary::display($metric) }}</bdi>
                    </dd>
                </div>
            @endforeach
        </dl>
        @if (!$loop->first)
            </details>
        @endif
    @endforeach
</section>

<dl class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-sm">
    @foreach ($values as $field => $value)
        @if (is_scalar($value) || $value === null)
            <div class="rounded-control bg-surface p-2">
                <dt class="text-xs text-text-secondary">{{ $summary->label($answer['report_key'], (string) $field) }}</dt>
                <dd class="font-semibold mt-1"><bdi dir="ltr" class="tabular-nums">{{ $summary->display((string) $field, $value, $answer['currency']['base_currency_code']) }}</bdi></dd>
            </div>
        @elseif (is_array($value))
            <div class="sm:col-span-2 space-y-2">
                <p class="text-xs font-semibold">{{ $summary->label($answer['report_key'], (string) $field) }}</p>
                @foreach ($value as $code => $amount)
                    @if (is_array($amount))
                        <p class="font-semibold"><bdi>{{ $code }}</bdi></p>
                        @include('livewire.ai.partials.turn-values', ['values' => $amount])
                    @elseif (is_scalar($amount) || $amount === null)
                        <p><bdi dir="ltr" class="tabular-nums">{{ $code }} {{ app(\App\Application\Reporting\Presentation\ReportPresenter::class)->displayMetric((string) $code, $amount) ?? __('assistant_v2.value_unavailable') }}</bdi></p>
                    @endif
                @endforeach
            </div>
        @endif
    @endforeach
</dl>

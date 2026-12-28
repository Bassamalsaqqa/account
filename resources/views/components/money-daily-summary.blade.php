@props(['summaries', 'selectedDate', 'today'])
<section class="rounded-card bg-surface overflow-hidden" aria-labelledby="daily-summary-title">
    <div class="p-4 sm:p-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <h2 id="daily-summary-title" class="text-lg font-bold text-text-primary">{{ __('money.daily_summary') }}</h2>
            <p class="mt-1 text-sm text-text-secondary">{{ __('money.as_of_date') }} <bdi dir="ltr">{{ $selectedDate }}</bdi></p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <label for="daily-summary-date" class="text-sm text-text-secondary">
                <span class="block mb-1">{{ __('money.selected_date') }}</span>
                <input id="daily-summary-date" type="date" dir="ltr" @error('date') aria-invalid="true" aria-describedby="daily-summary-error" @enderror value="{{ $selectedDate }}" wire:model.live="date" class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-surface px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary">
            </label>
            <button type="button" wire:click="$set('date', '{{ $today }}')" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 px-3 border border-border-control rounded-control text-sm font-semibold hover:bg-surface-soft focus:ring-2 focus:ring-primary disabled:opacity-50">{{ __('money.today') }}</button>
            <button type="button" wire:click="$set('date', '{{ \Carbon\CarbonImmutable::parse($today)->subDay()->format('Y-m-d') }}')" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 px-3 border border-border-control rounded-control text-sm font-semibold hover:bg-surface-soft focus:ring-2 focus:ring-primary disabled:opacity-50">{{ __('money.yesterday') }}</button>
        </div>
    </div>
    @error('date')<p id="daily-summary-error" class="px-4 sm:px-6 pb-3 text-sm text-danger" role="alert">{{ $message }}</p>@enderror
    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('money.daily_summary') }}">
        <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
            <thead class="bg-surface-soft border-b border-border text-text-secondary">
                <tr>
                    <th scope="col" class="px-4 py-3 text-start">{{ __('money.account') }}</th>
                    @foreach(['opening_balance', 'daily_inflows', 'daily_outflows', 'closing_balance'] as $label)
                        <th scope="col" class="px-4 py-3 text-end">{{ __('money.'.$label) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.class="opacity-50" wire:target="date">
                @foreach($summaries as $summaryIdx => $summary)
                    <tr wire:key="daily-sum-{{ $summary['public_id'] ?? $summaryIdx }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                        <td class="td-primary px-4 py-3 text-start font-medium">
                            <a href="{{ route('money.accounts.show', $summary['public_id']) }}" data-row-link class="touch-action font-semibold text-primary hover:underline focus:ring-2 focus:ring-primary truncate flex items-center">{{ $summary['name'] }}</a>
                            @if(!$summary['is_available'])
                                <bdi dir="ltr" class="font-mono text-xs text-text-secondary">{{ $summary['currency_code'] }}</bdi>
                            @endif
                        </td>
                        @if(!$summary['is_available'])
                            <td colspan="4" class="px-4 py-3 text-text-secondary">{{ __('money.daily_activity_restricted') }}</td>
                        @else
                            @foreach(['opening' => 'opening_balance', 'inflow' => 'daily_inflows', 'outflow' => 'daily_outflows'] as $field => $label)
                                <td class="td-secondary px-4 py-3 text-end tabular-nums" data-label="{{ __('money.'.$label) }}">
                                    <x-money-account-amount
                                        :amount="$summary[$field.'_currency']" :currency="$summary['currency_code']"
                                        :base-amount="$summary[$field.'_base']" :base-currency="$summary['base_currency_code']" />
                                </td>
                            @endforeach
                            <td class="td-end px-4 py-3 text-end tabular-nums font-bold">
                                <div class="inline-flex items-center gap-2">
                                    <div class="min-w-0 text-end">
                                        <span class="block text-xs font-medium text-text-secondary lg:hidden">{{ __('money.closing_balance') }}</span>
                                        <x-money-account-amount
                                            :amount="$summary['closing_currency']" :currency="$summary['currency_code']"
                                            :base-amount="$summary['closing_base']" :base-currency="$summary['base_currency_code']" />
                                    </div>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                        @endif
                    </tr>
                    @if($summary['is_available'] && !$summary['currency_available'])
                        <tr><td colspan="5" class="px-4 pb-3 text-xs text-warning">{{ __('money.native_unavailable') }}</td></tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
</section>

@php
    $prefix = $payment ? 'salary-payment-entry' : 'salary-entry-advance';
    $remainingLabel = $payment ? __('payroll.remaining_payable') : __('payroll.remaining_amount');
    $inputLabel = $payment ? __('payroll.allocate_payment') : __('payroll.allocate_advance');
@endphp
<div x-show="calculation === 'ready'" class="overflow-x-auto">
    <table class="data-table w-full text-start text-sm max-sm:block">
        <caption class="sr-only">{{ $payment ? __('payroll.unpaid_entries') : __('payroll.available_advances') }}</caption>
        <thead class="border-b border-border bg-surface-soft text-text-secondary max-sm:sr-only">
            <tr>
                <th scope="col" class="text-start">{{ $payment ? __('payroll.entry_number') : __('payroll.advance_number') }}</th>
                <th scope="col" class="text-start">{{ $remainingLabel }}</th>
                <th scope="col" class="text-start">{{ $inputLabel }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-border max-sm:block">
            @foreach ($positions as $pos)
                @php
                    $record = $payment ? $pos['entry'] : $pos['advance'];
                    $number = $payment ? $record->salary_number : $record->advance_number;
                    $date = $payment ? $record->recognition_date : $record->advance_date;
                    $remaining = $payment ? $pos['remaining_payable'] : $pos['remaining_amount'];
                    $field = ($payment ? 'entryAllocations.' : 'advanceAllocations.').$record->id;
                    $inputId = $prefix.'-'.$record->id;
                @endphp
                <tr wire:key="{{ $inputId }}-row" class="max-sm:grid max-sm:gap-2 max-sm:py-3 max-sm:[&>td]:p-0!">
                    <td class="wrap-anywhere">
                        <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ $number }}</bdi>
                        <bdi dir="ltr" class="text-text-secondary tabular-nums">{{ $date->toDateString() }}</bdi>
                        @if ($payment)
                            <p class="text-xs text-text-secondary">
                                {{ __('payroll.period') }} <bdi dir="ltr" class="tabular-nums">{{ $record->period_start->toDateString() }} – {{ $record->period_end->toDateString() }}</bdi>
                            </p>
                        @endif
                        <p class="text-xs text-text-secondary">
                            {{ $payment ? __('payroll.net_payable') : __('payroll.original_amount') }}
                            <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($payment ? $pos['net_payable'] : $pos['original_amount']) }} {{ $currencyCode }}</bdi>
                        </p>
                    </td>
                    <td class="wrap-anywhere">
                        <span class="sm:hidden">{{ $remainingLabel }}</span>
                        <bdi dir="ltr" class="font-mono font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($remaining) }} {{ $currencyCode }}</bdi>
                    </td>
                    <td class="min-w-0 sm:w-2/5">
                        <label for="{{ $inputId }}" class="mb-1 block font-semibold sm:sr-only">
                            {{ $inputLabel }} <bdi dir="ltr" class="sr-only">{{ $number }}</bdi>
                        </label>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-text-input id="{{ $inputId }}" type="text" inputmode="decimal" dir="ltr" placeholder="0.00"
                                wire:model.live.debounce.300ms="{{ $field }}" class="w-full min-w-0 flex-1 basis-24 font-mono text-base tabular-nums"
                                :aria-invalid="$errors->has($field) || ($pos['overpaid'] ?? false) ? 'true' : 'false'"
                                :aria-describedby="$errors->has($field) || ($pos['overpaid'] ?? false) ? $inputId.'-error' : null" />
                            <button type="button" wire:loading.attr="disabled"
                                    wire:click="$set('{{ $field }}', '{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatMoneyInput($remaining) }}')"
                                    aria-label="{{ __('refinement.full_balance') }} — {{ $number }}"
                                    class="touch-action border border-border-control text-sm font-semibold text-primary hover:bg-surface-soft">
                                {{ __('refinement.full_balance') }}
                            </button>
                        </div>
                        @error($field)
                            <p id="{{ $inputId }}-error" role="alert" class="mt-1 text-sm text-danger">{{ $message }}</p>
                        @else
                            @if ($pos['overpaid'] ?? false)
                                <p id="{{ $inputId }}-error" role="alert" class="mt-1 text-sm text-danger">{{ $payment ? __('payroll.overpaid') : __('payroll.advance_excess') }}</p>
                            @elseif ($payment && $pos['after_payment'] !== null && filled($entryAllocations[$record->id] ?? null))
                                <p role="status" class="mt-1 text-sm text-text-secondary">
                                    {{ __('payroll.after_payment') }}
                                    <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($pos['after_payment']) }} {{ $currencyCode }}</bdi>
                                </p>
                            @endif
                        @enderror
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

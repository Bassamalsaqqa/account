@php
    $statementScope = 'customer-statement-'.$this->getId();
@endphp
<div class="space-y-4">
    <!-- Header Card -->
    <div class="bg-surface rounded-card border border-border shadow-xs p-4 sm:p-6 space-y-4">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div class="min-w-0">
                <h1 class="text-xl md:text-2xl font-bold tracking-tight text-text-primary">
                    {{ __('sales.customer_statement') }}
                </h1>
                <p class="text-base font-semibold text-text-secondary mt-1 [overflow-wrap:anywhere]">
                    <bdi>{{ $customer->displayName() }}</bdi>
                    @if(filled($customer->code))<bdi dir="ltr" class="font-mono text-sm tabular-nums">{{ $customer->code }}</bdi>@endif
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if($periodValid)
                    <div wire:dirty.remove wire:target="fromDate,toDate" class="flex flex-wrap gap-2">
                        <x-document-actions route-name="pdf.statement" :parameters="['publicId' => $customer->public_id, 'from' => $fromDate, 'to' => $toDate]" :permissions="['sales.document.pdf', 'sales.statement.view', 'customers.statement.view']" />
                    </div>
                @endif
                @if($canViewCustomer)
                    <a href="{{ route('customers.show', $customer->public_id) }}"
                       class="touch-action inline-flex min-h-11 lg:min-h-9.5 items-center justify-center px-3 py-1.5 rounded-control border border-border-control bg-surface-soft text-text-secondary hover:text-text-primary text-sm font-bold transition-colors">
                        {{ __('sales.back') }}
                    </a>
                @endif
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="grid grid-cols-1 min-[24rem]:grid-cols-2 sm:flex sm:flex-wrap sm:items-start gap-3 pt-3 border-t border-border text-sm">
            <div class="flex flex-col sm:flex-row sm:items-center gap-1.5 sm:gap-2 min-w-0">
                <label for="{{ $statementScope }}-from" class="font-bold text-text-primary shrink-0">{{ __('sales.from_date') }}:</label>
                <div class="min-w-0 space-y-1">
                    <input id="{{ $statementScope }}-from"
                           type="date" required
                           dir="ltr"
                           wire:model.live="fromDate"
                           aria-invalid="{{ $errors->has('fromDate') ? 'true' : 'false' }}"
                           @error('fromDate') aria-describedby="{{ $statementScope }}-from-error" @enderror
                           class="min-h-11 lg:min-h-9.5 w-full min-w-0 sm:w-auto px-2.5 rounded-control border border-border-control bg-surface text-base md:text-sm tabular-nums text-text-primary aria-invalid:border-danger" />
                    @error('fromDate')<p id="{{ $statementScope }}-from-error" class="text-xs font-semibold text-danger" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="flex flex-col sm:flex-row sm:items-center gap-1.5 sm:gap-2 min-w-0">
                <label for="{{ $statementScope }}-to" class="font-bold text-text-primary shrink-0">{{ __('sales.to_date') }}:</label>
                <div class="min-w-0 space-y-1">
                    <input id="{{ $statementScope }}-to"
                           type="date" required
                           dir="ltr"
                           wire:model.live="toDate"
                           aria-invalid="{{ $errors->has('toDate') ? 'true' : 'false' }}"
                           @error('toDate') aria-describedby="{{ $statementScope }}-to-error" @enderror
                           class="min-h-11 lg:min-h-9.5 w-full min-w-0 sm:w-auto px-2.5 rounded-control border border-border-control bg-surface text-base md:text-sm tabular-nums text-text-primary aria-invalid:border-danger" />
                    @error('toDate')<p id="{{ $statementScope }}-to-error" class="text-xs font-semibold text-danger" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>
    </div>

    <p wire:loading wire:target="fromDate,toDate" role="status" class="text-sm text-text-secondary">{{ __('sharing.loading') }}</p>
    @forelse ($statements as $curr => $currencyStatement)
        <section wire:key="statement-{{ $curr }}" wire:loading.attr="inert" wire:target="fromDate,toDate"
                 aria-labelledby="{{ $statementScope }}-{{ $curr }}" class="bg-surface rounded-card border border-border shadow-xs p-4 sm:p-5 space-y-4">
            <div class="flex flex-wrap items-baseline justify-between gap-2 [overflow-wrap:anywhere]" aria-live="polite">
                <div>
                    <h2 id="{{ $statementScope }}-{{ $curr }}" class="text-lg font-bold text-text-primary">
                        {{ \App\Services\Sales\StatementPresentation::balanceLabel($currencyStatement['closing_balance']) }}
                    </h2>
                    <p class="text-sm text-text-secondary">{{ __('sales.closing_balance') }} · <bdi dir="ltr" class="tabular-nums">{{ $toDate }}</bdi></p>
                </div>
                <bdi dir="ltr" class="tabular-nums text-3xl font-bold text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($currencyStatement['closing_balance'], $curr) }} {{ $curr }}</bdi>
            </div>
            <dl class="grid gap-x-4 gap-y-2 border-y border-border py-3 text-sm sm:grid-cols-3">
                @foreach(['opening_balance', 'total_debits', 'total_credits'] as $field)
                    <div class="flex flex-wrap justify-between gap-1 sm:block min-w-0 [overflow-wrap:anywhere]">
                        <dt class="text-text-secondary">{{ __('purchasing_documents.'.$field) }}</dt>
                        <dd class="font-semibold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($currencyStatement[$field], $curr) }} {{ $curr }}</bdi></dd>
                    </div>
                @endforeach
            </dl>

            <x-customer-aging :aging="$currencyStatement['aging']" :currency="$curr" />

            <!-- Ledger Entries Table -->
            <div class="overflow-x-auto border border-border rounded-control">
                <table class="data-table data-table--responsive merchant-table w-full text-start text-sm border-collapse">
                    <caption class="sr-only">{{ __('sales.customer_statement') }} <bdi dir="ltr">{{ $curr }}</bdi></caption>
                    <thead>
                        <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase">
                            <th scope="col" class="py-2.5 px-3 text-start">{{ __('sales.date') }}</th>
                            <th scope="col" class="py-2.5 px-3 text-start">{{ __('sales.document_type') }}</th>
                            <th scope="col" class="py-2.5 px-3 text-start">{{ __('sales.debit') }}</th>
                            <th scope="col" class="py-2.5 px-3 text-start">{{ __('sales.credit_col') }}</th>
                            <th scope="col" class="py-2.5 px-3 text-start">{{ __('sales.running_balance') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($currencyStatement['entries'] as $entryIdx => $entry)
                            <tr wire:key="cust-stmt-{{ $curr }}-{{ $fromDate }}-{{ $toDate }}-{{ $entryIdx }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/40">
                                <td class="td-secondary py-2.5 px-3" data-label="{{ __('sales.date') }}"><bdi class="tabular-nums" dir="ltr">{{ $entry['date'] }}</bdi></td>
                                <td class="td-primary py-2.5 px-3">
                                    <div class="whitespace-normal [overflow-wrap:anywhere]">
                                        <bdi dir="ltr" class="font-bold font-mono tabular-nums">{{ $entry['number'] }}</bdi>
                                        <span class="text-text-muted text-xs">({{ __('sales.statement_type_'.$entry['type']) }})</span>
                                    </div>
                                    <bdi class="lg:hidden text-xs text-text-secondary tabular-nums" dir="ltr">{{ $entry['date'] }}</bdi>
                                    @if(filled($entry['reference']) && $entry['reference'] !== $entry['number'])
                                        <div class="whitespace-normal text-sm text-text-secondary [overflow-wrap:anywhere]">
                                            {{ __('documents.reference') }} <bdi dir="ltr" class="tabular-nums">{{ $entry['reference'] }}</bdi>
                                        </div>
                                    @endif
                                </td>
                                @foreach(['debit' => 'debit', 'credit' => 'credit_col'] as $field => $label)
                                    <td class="td-secondary py-2.5 px-3" data-label="{{ __('sales.'.$label) }}">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry[$field], $curr) }}</bdi>
                                    </td>
                                @endforeach
                                <td class="td-end py-2.5 px-3 font-mono font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <span class="sr-only">{{ __('sales.running_balance') }}</span>
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry['balance'], $curr) }} {{ $curr }}</bdi>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="py-4 text-center text-text-muted">
                                    {{ __('sales.no_transactions') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @empty
        @if($periodValid)
            <p role="status" class="bg-surface rounded-card border border-border p-6 text-center text-text-secondary text-sm">
                {{ __('sales.no_statement_data') }}
            </p>
        @endif
    @endforelse

    @if($canShare)
        {{-- Keep the child mounted so correcting dates preserves its history and pending settings. --}}
        <div wire:dirty.remove wire:target="fromDate,toDate" @if(!$periodValid) hidden inert @endif>
            <livewire:financial-share-manager
                subject-type="customer_statement"
                :subject-id="$customer->id"
                :initial-from="$fromDate"
                :initial-to="$toDate"
                :key="'financial-share-'.$customer->public_id" />
        </div>
    @endif
</div>

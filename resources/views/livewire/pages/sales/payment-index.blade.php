<div class="space-y-4 wrap-anywhere" data-trade-page="{{ $payments->currentPage() }}">
    <x-page-heading :title="__('sales.customer_payments')" :count="$payments->total()"
                    :create-href="$canCreate ? route('payments.create') : null"
                    :create-label="__('sales.new_payment')" />

    <x-refinement-filters :active-count="(int) filled($customerFilter) + (int) filled($accountFilter)">
        <x-slot:search>
            <x-list-search id="receipts-search" :label="__('refinement_lists.find_receipt')"
                           :placeholder="__('refinement_lists.find_receipt')" :aria-label="__('refinement_lists.find_receipt')" />
        </x-slot:search>

        <div class="grid min-w-0 gap-1">
            <label for="receipts-customer" class="text-sm font-semibold">{{ __('sales.invoice_customer') }}</label>
            <select id="receipts-customer" aria-label="{{ __('sales.select_customer') }}" wire:model.live="customerFilter" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 rounded-control bg-surface text-sm text-text-primary">
                <option value="">{{ __('sales.select_customer') }}</option>
                @foreach ($customers as $c)
                    <option value="{{ $c->id }}">{{ $c->displayName() }}</option>
                @endforeach
            </select>
        </div>
        <div class="grid min-w-0 gap-1">
            <label for="receipts-account" class="text-sm font-semibold">{{ __('sales.money_account') }}</label>
            <select id="receipts-account" wire:model.live="accountFilter" class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 rounded-control bg-surface text-sm text-text-primary">
                <option value="">{{ __('sales.select_money_account') }}</option>
                @foreach ($accounts as $acc)
                    <option value="{{ $acc->id }}">{{ $acc->displayName() }} ({{ $acc->currency_code }})</option>
                @endforeach
            </select>
        </div>
    </x-refinement-filters>

    <!-- Payments Table -->
    <div class="bg-surface rounded-card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-xs border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase tracking-wider">
                        <th class="py-3 px-4 text-start">{{ __('sales.payment_number') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.invoice_customer') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.money_account') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.payment_method') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.date') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.payment_amount') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.status') }}</th>
                        <th class="py-3 px-4 text-end">{{ __('sales.actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($payments as $pmt)
                        <tr wire:key="payment-row-{{ $pmt->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60 transition-colors">
                            <td class="td-primary py-3 px-4 font-mono font-bold">
                                <div class="flex items-center gap-2 min-w-0">
                                    <a id="return-trade-{{ $pmt->public_id }}" data-restore-focus href="{{ route('payments.show', $pmt->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate" dir="ltr">
                                        {{ $pmt->payment_number }}
                                    </a>
                                    @if ($pmt->is_reversed)
                                        <span class="lg:hidden px-2 py-0.5 rounded-full text-xs font-sans font-bold shrink-0 bg-danger-bg text-danger">
                                            {{ __('money.reversed') }}
                                        </span>
                                    @else
                                        <span class="lg:hidden px-2 py-0.5 rounded-full text-xs font-sans font-bold shrink-0 bg-success-bg text-success">
                                            {{ __('sales.posted') }}
                                        </span>
                                    @endif
                                </div>
                                <div class="lg:hidden font-sans font-normal text-xs text-text-secondary truncate mt-0.5">
                                    {{ $pmt->customer->displayName() }} &middot; <bdi dir="ltr">{{ $pmt->payment_date->toDateString() }}</bdi>
                                </div>
                            </td>
                            <td class="td-secondary py-3 px-4" data-label="{{ __('sales.invoice_customer') }}">
                                <a href="{{ route('customers.show', $pmt->customer->public_id) }}" class="touch-action font-bold text-text-primary hover:text-primary">
                                    {{ $pmt->customer->displayName() }}
                                </a>
                            </td>
                            <td class="td-secondary py-3 px-4 text-text-secondary" data-label="{{ __('sales.money_account') }}">
                                {{ $pmt->checkInstrument?->check_number ?? $pmt->moneyAccount?->displayName() ?? '—' }}
                            </td>
                            <td class="td-secondary py-3 px-4" data-label="{{ __('sales.payment_method') }}">
                                <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-surface-soft text-text-secondary">
                                    {{ $pmt->payment_method === 'check' ? __('money.check') : __('sales.' . $pmt->payment_method) }}
                                </span>
                            </td>
                            <td class="td-secondary py-3 px-4" data-label="{{ __('sales.date') }}" dir="ltr">
                                {{ $pmt->payment_date->toDateString() }}
                            </td>
                            <td class="td-end py-3 px-4 font-bold">
                                <div class="inline-flex items-center gap-2">
                                    <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($pmt->amount) }} {{ $pmt->currency_code }}</bdi>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                            <td class="td-secondary py-3 px-4" data-label="{{ __('sales.status') }}">
                                @if ($pmt->is_reversed)
                                    <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-danger-bg text-danger">
                                        {{ __('money.reversed') }}
                                    </span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-success-bg text-success">
                                        {{ __('sales.posted') }}
                                    </span>
                                @endif
                            </td>
                            <td class="table-actions py-3 px-4 text-end">
                                <div class="row-action-group justify-end" role="group" aria-label="{{ __('sales.actions') }}">
                                    <x-row-action data-row-link :href="route('payments.show', $pmt->public_id)" :label="__('workflow.open')" icon="eye" />
                                    @if(auth()->user()->can('sales.document.pdf') && auth()->user()->can('money.receipt.view'))
                                        <x-row-action :href="route('pdf.payment', ['publicId' => $pmt->public_id, 'locale' => app()->getLocale()])" :label="__('refinement_lists.pdf')" icon="pdf" :new-tab="true" />
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-8 text-center text-text-muted">
                                <x-icon name="credit-card" class="w-8 h-8 mx-auto mb-2 opacity-40" />
                                <p>{{ __('sales.no_payments_found') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($payments->count() > 0 || $payments->currentPage() > 1)
            <div class="p-4 border-t border-border">
                <x-table-pagination :paginator="$payments" />
            </div>
        @endif
    </div>
</div>

<div class="space-y-3">
    <x-page-heading :title="__('sales.quotations')" :count="$quotations->total()" class="flex-row! items-center justify-between gap-2!">
        @if ($canCreate)
            <a href="{{ route('quotations.create') }}" class="touch-action bg-primary text-sm text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary">
                <x-icon name="plus" class="size-4 shrink-0" aria-hidden="true" />
                {{ __('sales.new_quotation') }}
            </a>
        @endif
    </x-page-heading>

    <x-refinement-filters :active-count="(int) filled($customerFilter)">
        <x-slot:search>
            <input id="quotations-search" aria-label="{{ __('quotation.find') }}" placeholder="{{ __('quotation.find') }}"
                   type="search" wire:model.live.debounce.300ms="search"
                   class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control bg-surface px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" />
        </x-slot:search>
        <x-slot:statuses>
            <label for="quotations-status" class="text-sm font-semibold">{{ __('sales.status') }}</label>
            <select id="quotations-status" wire:model.live="statusFilter"
                    class="min-h-11 lg:min-h-9.5 min-w-0 flex-1 rounded-control border border-border-control bg-surface px-3 text-base lg:text-sm focus:border-primary focus:ring-primary">
                <option value="all">{{ __('quotation.all_statuses') }}</option>
                @foreach (['draft', 'sent', 'accepted', 'converted', 'rejected', 'expired'] as $status)
                    <option value="{{ $status }}">{{ __('sales.status_'.$status) }}</option>
                @endforeach
            </select>
        </x-slot:statuses>
        <select id="quotations-customer" aria-label="{{ __('quotation.customer') }}" wire:model.live="customerFilter"
                class="min-h-11 lg:min-h-9.5 min-w-0 rounded-control border border-border-control bg-surface px-3 focus:border-primary focus:ring-primary">
            <option value="">{{ __('quotation.all_customers') }}</option>
            @foreach ($customers as $customer)
                <option value="{{ $customer->id }}">{{ $customer->displayName() }}</option>
            @endforeach
        </select>
    </x-refinement-filters>

    <div class="overflow-hidden rounded-card border border-border bg-surface">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table trade-register w-full text-start" aria-label="{{ __('sales.quotations') }}">
                <thead>
                    <tr>
                        <th scope="col" class="text-start">{{ __('sales.quote_number') }}</th>
                        <th scope="col" class="text-start">{{ __('quotation.customer') }}</th>
                        <th scope="col" class="text-start">{{ __('sales.status') }}</th>
                        <th scope="col" class="text-end">{{ __('sales.grand_total') }}</th>
                        @if ($canEdit || $canPrint)<th scope="col" class="text-end">{{ __('sales.actions') }}</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($quotations as $quote)
                        @php($name = $quote->customer->displayName())
                        <tr wire:key="quote-row-{{ $quote->public_id }}" data-row-surface>
                            <td class="td-primary">
                                <a id="return-quotation-{{ $quote->public_id }}" data-row-link data-restore-focus href="{{ route('quotations.show', $quote->public_id) }}"
                                   class="trade-register-link inline-grid items-center min-h-11 lg:min-h-0 scroll-mt-20 rounded-control font-semibold text-primary wrap-anywhere hover:underline focus-visible:ring-2 focus-visible:ring-primary">
                                    <bdi class="lg:hidden">{{ $name }}</bdi>
                                    <span class="flex flex-wrap gap-x-2 text-sm tabular-nums">
                                        <bdi dir="ltr">{{ $quote->quotation_number }}</bdi>
                                        <bdi dir="ltr" class="font-normal text-text-secondary">{{ $quote->issue_date->toDateString() }}</bdi>
                                    </span>
                                </a>
                            </td>
                            <td class="td-secondary whitespace-normal! wrap-anywhere">
                                @if ($canViewCustomer)
                                    <a href="{{ route('customers.show', $quote->customer->public_id) }}" class="font-semibold hover:text-primary hover:underline">
                                        <bdi>{{ $name }}</bdi>
                                    </a>
                                @else
                                    <bdi>{{ $name }}</bdi>
                                @endif
                            </td>
                            <td class="trade-register-status whitespace-normal! wrap-anywhere">
                                @include('livewire.pages.sales.partials.quotation-status', ['status' => $quote->status])
                                @if ($quote->expiry_date)
                                    <div class="mt-1 text-xs font-normal text-text-secondary">{{ __('sales.valid_until') }} <bdi dir="ltr" class="tabular-nums">{{ $quote->expiry_date->toDateString() }}</bdi></div>
                                @endif
                            </td>
                            <td class="td-end text-end font-bold wrap-anywhere">
                                <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($quote->grand_total_currency, $quote->currency_code) }} {{ $quote->currency_code }}</bdi>
                            </td>
                            @if ($canEdit || $canPrint)
                                <td class="table-actions table-actions--inline text-end">
                                    @include('livewire.partials.quotation-row-actions')
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canEdit || $canPrint ? 5 : 4 }}" class="py-8 text-center text-text-secondary">{{ __('sales.no_quotations_found') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($quotations->count() || $quotations->currentPage() > 1)
            <div class="border-t border-border p-3"><x-table-pagination :paginator="$quotations" /></div>
        @endif
    </div>
</div>

<div class="space-y-3">
    @php
        $route = $sales ? 'returns' : 'purchase-returns';
        $searchLabel = __($sales ? 'return_workflow.find_sale' : 'return_workflow.find_purchase');
        $partyLabel = __($sales ? 'sales.customer' : 'purchasing.vendor');
    @endphp
    <header class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-bold">
            {{ __($sales ? 'sales.sales_returns' : 'purchasing.purchase_returns') }}
            <bdi dir="ltr" class="align-middle text-sm font-medium tabular-nums text-text-secondary">({{ $returns->total() }})</bdi>
        </h1>
        @if($canCreate)
            <a href="{{ $createHref }}" aria-label="{{ $createLabel }}" title="{{ $createLabel }}"
               class="touch-action gap-1.5 rounded-control bg-primary text-sm font-bold text-white hover:bg-primary-hover">
                <x-icon name="plus" class="size-5" aria-hidden="true" />
                <span class="hidden sm:inline">{{ $createLabel }}</span>
            </a>
        @endif
    </header>
    <x-refinement-filters :active-count="(int) filled($selectedParty)">
        <x-slot:search>
            <x-text-input id="{{ $route }}-search" type="search" wire:model.live.debounce.300ms="search"
                          :aria-label="$searchLabel" :placeholder="$searchLabel" class="w-full min-w-0 text-base lg:text-sm"
                          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches && !location.hash && !history.state?.rowReturn) $el.focus({ preventScroll: true })" />
        </x-slot:search>
        <x-slot:statuses>
            @foreach (['all', 'draft', 'posted', 'void'] as $status)
                <button type="button" wire:click="$set('statusFilter', '{{ $status }}')" wire:loading.attr="disabled" wire:target="statusFilter"
                        aria-pressed="{{ $statusFilter === $status ? 'true' : 'false' }}"
                        class="min-h-11 shrink-0 cursor-pointer rounded-control px-3 text-sm font-semibold lg:min-h-9 {{ $statusFilter === $status ? 'bg-surface-soft text-primary ring-1 ring-inset ring-primary' : 'text-text-secondary hover:bg-surface-soft' }}">
                    {{ $status === 'all' ? __('sales.all') : __('return_workflow.'.$status) }}
                </button>
            @endforeach
        </x-slot:statuses>
        <x-select-input id="{{ $route }}-party" wire:model.live="{{ $partyFilter }}" :aria-label="$partyLabel" class="min-w-0">
            <option value="">{{ __($sales ? 'sales.select_customer' : 'purchasing.all_vendors') }}</option>
            @foreach ($parties as $party)
                <option value="{{ $party->id }}">{{ $party->displayName() }}</option>
            @endforeach
        </x-select-input>
    </x-refinement-filters>

    <div class="overflow-hidden rounded-card border border-border bg-surface">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start">
                <thead>
                    <tr>
                        <th scope="col" class="text-start">{{ __('sales.return_number') }}</th>
                        <th scope="col" class="text-start">{{ $partyLabel }}</th>
                        <th scope="col" class="text-start">{{ __($sales ? 'sales.original_invoice' : 'purchasing.purchase_number') }}</th>
                        <th scope="col" class="text-end">{{ $withCost ? __('return_workflow.total') : __('sales.currency') }} · {{ __('sales.status') }}</th>
                        @if($canEdit)<th scope="col" class="text-end">{{ __('sales.actions') }}</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($returns as $record)
                        @php
                            $party = $sales ? $record->customer : $record->vendor;
                            $name = $party?->displayName() ?: '—';
                            $partyHref = $canViewParty && $party?->public_id ? route($sales ? 'customers.show' : 'vendors.show', $party->public_id) : null;
                            $source = $sales ? $record->salesInvoice : $record->purchase;
                            $sourceNumber = $sales ? $source?->invoice_number : $source?->purchase_number;
                            $date = $sales ? $record->issue_date : $record->return_date;
                            $detail = route($route.'.show', $record->public_id);
                        @endphp
                        <tr wire:key="return-{{ $record->public_id }}" data-row-surface>
                            <td class="td-primary">
                                <a id="return-{{ $record->public_id }}" data-restore-focus data-row-link href="{{ $detail }}"
                                   class="flex min-h-11 flex-wrap items-center gap-x-2 font-semibold text-primary hover:underline lg:min-h-9">
                                    <bdi dir="ltr" class="wrap-anywhere tabular-nums">{{ $record->return_number ?: $sourceNumber }}</bdi>
                                    <bdi dir="ltr" class="text-sm font-normal tabular-nums text-text-secondary">{{ $date?->toDateString() }}</bdi>
                                    <span class="sr-only">{{ $name }}</span>
                                </a>
                                <div class="lg:hidden">
                                    @if ($record->return_number && $sourceNumber)
                                        <div class="text-sm text-text-secondary"><bdi dir="ltr" class="tabular-nums">{{ $sourceNumber }}</bdi></div>
                                    @endif
                                    @if ($partyHref)
                                        <a href="{{ $partyHref }}" class="inline-flex min-h-11 items-center font-semibold hover:underline"><bdi>{{ $name }}</bdi></a>
                                    @else
                                        <bdi>{{ $name }}</bdi>
                                    @endif
                                </div>
                            </td>
                            <td class="td-secondary">
                                @if ($partyHref)
                                    <a href="{{ $partyHref }}" class="font-semibold hover:text-primary hover:underline"><bdi>{{ $name }}</bdi></a>
                                @else
                                    <bdi>{{ $name }}</bdi>
                                @endif
                            </td>
                            <td class="td-secondary">
                                @if ($canViewSource && $source)
                                    <a href="{{ route($sales ? 'invoices.show' : 'purchases.show', $source->public_id) }}" class="text-primary hover:underline">
                                        <bdi dir="ltr" class="tabular-nums">{{ $sourceNumber }}</bdi>
                                    </a>
                                @else
                                    <bdi dir="ltr" class="tabular-nums">{{ $sourceNumber ?: '—' }}</bdi>
                                @endif
                            </td>
                            <td class="td-end text-end">
                                <bdi dir="ltr" class="wrap-anywhere font-bold tabular-nums">{{ $withCost ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($record->grand_total_currency, $record->currency_code).' '.$record->currency_code : $record->currency_code }}</bdi>
                                <div class="text-sm {{ $record->isVoid() ? 'text-danger' : 'text-text-secondary' }}">{{ __('return_workflow.'.$record->status) }}</div>
                            </td>
                            @if ($canEdit)
                                <td class="td-secondary text-end">
                                    @if ($record->isDraft() || ($record->isPosted() && $canVoid))
                                        <x-row-action :href="$record->isDraft() ? route($route.'.edit', $record->public_id) : route($route.'.show', ['publicId' => $record->public_id, 'correction' => 'edit'])"
                                                      :label="__('corrections.edit')" icon="edit" />
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canEdit ? 5 : 4 }}" class="p-8 text-center text-text-secondary">{{ __($sales ? 'sales.no_returns_found' : 'purchasing.no_purchase_returns') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($returns->count() || $returns->currentPage() > 1)
            <div class="border-t border-border p-3"><x-table-pagination :paginator="$returns" /></div>
        @endif
    </div>
</div>

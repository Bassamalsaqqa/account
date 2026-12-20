<div class="space-y-4 [overflow-wrap:anywhere]">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                {{ __('sales.customer_directory') }}
            </h1>
            <p class="text-xs text-text-secondary mt-1">
                {{ __('sales.customers') }} ({{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($customers->total()) }})
            </p>
        </div>

        @if ($canManage)
            <div class="flex items-center gap-2">
                <a href="{{ route('customers.create') }}"
                   class="touch-action gap-1.5 bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors shadow-sm">
                    <x-icon name="plus" class="w-4 h-4" />
                    <span>{{ __('sales.new_customer') }}</span>
                </a>
            </div>
        @endif
    </div>

    <!-- Filters & Search Bar -->
    <x-refinement-filters :active-count="(int) ($statusFilter !== 'all')">
        <x-slot:search>
            <input id="customers-search" type="search" dir="auto" aria-label="{{ __('parties.search') }}"
                   wire:model.live.debounce.300ms="search" placeholder="{{ __('parties.search') }}"
                   class="min-h-11 w-full min-w-0 rounded-control border border-border-control bg-surface px-3 py-2 text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary" />
        </x-slot:search>
        <x-slot:statuses><button wire:loading.attr="disabled" type="button"
                        wire:click="$set('statusFilter', 'all')" aria-pressed="{{ $statusFilter === 'all' ? 'true' : 'false' }}"
                        class="touch-action font-semibold transition-colors {{ $statusFilter === 'all' ? 'bg-primary text-white' : 'bg-surface-soft text-text-secondary hover:text-text-primary' }}">
                    {{ __('sales.all') }}
                </button>
        <button wire:loading.attr="disabled" type="button"
                        wire:click="$set('statusFilter', 'active')" aria-pressed="{{ $statusFilter === 'active' ? 'true' : 'false' }}"
                        class="touch-action font-semibold transition-colors {{ $statusFilter === 'active' ? 'bg-primary text-white' : 'bg-surface-soft text-text-secondary hover:text-text-primary' }}">
                    {{ __('sales.active') }}
                </button>
        <button wire:loading.attr="disabled" type="button"
                        wire:click="$set('statusFilter', 'inactive')" aria-pressed="{{ $statusFilter === 'inactive' ? 'true' : 'false' }}"
                        class="touch-action font-semibold transition-colors {{ $statusFilter === 'inactive' ? 'bg-primary text-white' : 'bg-surface-soft text-text-secondary hover:text-text-primary' }}">
                    {{ __('sales.inactive') }}
                </button></x-slot:statuses>

    </x-refinement-filters>

    <!-- Customers Table / Cards -->
    <div class="bg-surface rounded-card border border-border shadow-xs overflow-hidden">
        <div class="hidden lg:block overflow-x-auto">
            <table class="data-table w-full text-start text-xs border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase tracking-wider">
                        <th class="py-3 px-4 text-start">{{ __('sales.code') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.customer') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.phone') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.currency') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('parties.balance') }}</th>
                        <th class="py-3 px-4 text-start">{{ __('sales.status') }}</th>
                        <th class="py-3 px-4 text-end">{{ __('sales.actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($customers as $customer)
                        <tr class="hover:bg-surface-soft/60 transition-colors">
                            <td class="py-3 px-4 font-mono text-xs text-text-muted" dir="ltr">
                                {{ $customer->code ?? '—' }}
                            </td>
                            <td class="table-primary whitespace-normal! py-3 px-4">
                                <a href="{{ route('customers.show', $customer->public_id) }}" class="touch-action font-bold text-text-primary hover:text-primary transition-colors">
                                    <bdi>{{ $customer->displayName() }}</bdi>
                                </a>
                                @if ($customer->business_name_ar || $customer->business_name_en)
                                    <div class="text-xs text-text-muted">
                                        {{ app()->getLocale() === 'ar' ? ($customer->business_name_ar ?? $customer->business_name_en) : ($customer->business_name_en ?? $customer->business_name_ar) }}
                                    </div>
                                @endif
                            </td>
                            <td class="py-3 px-4 text-text-secondary" dir="ltr">
                                {{ $customer->phone ?? $customer->whatsapp ?? '—' }}
                            </td>
                            <td class="py-3 px-4 font-bold text-text-secondary">
                                {{ $customer->default_currency_code ?? '—' }}
                            </td>
                            <td class="py-3 px-4">
                                @foreach ($currencyBalances[$customer->id] ?? [] as $currency => $balance)
                                    @php $position = \Brick\Math\BigDecimal::of($balance['outstanding']); @endphp
                                    <div class="text-sm">
                                        <span class="block text-text-secondary">{{ __('parties.customer_balance.'.$position->getSign()) }}</span>
                                        <bdi dir="ltr" class="font-bold tabular-nums {{ $position->isPositive() ? 'text-danger' : 'text-text-primary' }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($position->abs(), $currency) }} {{ $currency }}</bdi>
                                    </div>
                                @endforeach
                            </td>
                            <td class="py-3 px-4">
                                @if ($customer->is_active)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-success-bg text-success">
                                        {{ __('sales.active') }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-slate-100 text-slate-600">
                                        {{ __('sales.inactive') }}
                                    </span>
                                @endif
                            </td>
                            <td class="table-actions py-3 px-4 text-end">
                                <div class="row-action-group justify-end" role="group" aria-label="{{ __('sales.actions') }}">
                                    <x-row-action data-row-link :href="route('customers.show', $customer->public_id)" :label="__('sales.customer_details')" icon="eye" />
                                    @if ($customer->is_active && $canCreateInvoice)
                                        <x-row-action :href="route('invoices.create', ['customer_id' => $customer->id])" :label="__('mobile.new_invoice')" icon="plus" tone="primary" />
                                    @endif
                                    @if ($customer->is_active && $canRecordPayment)
                                        <x-row-action :href="route('payments.create', ['customer_id' => $customer->id])" :label="__('mobile.record_payment')" icon="money" />
                                    @endif
                                    @if ($canManage)
                                        <x-row-action :href="route('customers.edit', $customer->public_id)" :label="__('sales.edit_customer')" icon="edit" tone="primary" />
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-8 text-center text-text-muted">
                                <x-icon name="users" class="w-8 h-8 mx-auto mb-2 opacity-40" />
                                <p>{{ __('sales.no_customers_found') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Mobile Card List -->
        <div class="lg:hidden divide-y divide-border">
            @forelse ($customers as $customer)
                @php
                    $custBizName = ($customer->business_name_ar || $customer->business_name_en)
                        ? (app()->getLocale() === 'ar' ? ($customer->business_name_ar ?? $customer->business_name_en) : ($customer->business_name_en ?? $customer->business_name_ar))
                        : null;
                @endphp
                <x-compact-mobile-row wire:key="customer-mobile-{{ $customer->id }}">
                    <x-slot:primary>
                        <a href="{{ route('customers.show', $customer->public_id) }}" data-row-link class="touch-action font-bold text-text-primary text-sm hover:text-primary whitespace-normal text-start">
                            <bdi>{{ $customer->displayName() }}</bdi>
                        </a>
                        @if ($customer->is_active)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-success-bg text-success shrink-0">
                                {{ __('sales.active') }}
                            </span>
                        @else
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-slate-100 text-slate-600 shrink-0">
                                {{ __('sales.inactive') }}
                            </span>
                        @endif
                    </x-slot:primary>

                    <x-slot:subtitle>
                        @if ($custBizName){{ $custBizName }}@endif
                        @if ($custBizName && $customer->code) &middot; @endif
                        @if ($customer->code)<bdi dir="ltr" class="font-mono">{{ $customer->code }}</bdi>@endif
                        @if (($custBizName || $customer->code) && ($customer->phone || $customer->whatsapp)) &middot; @endif
                        @if ($customer->phone || $customer->whatsapp)<bdi dir="ltr" class="tabular-nums">{{ $customer->phone ?? $customer->whatsapp }}</bdi>@endif
                    </x-slot:subtitle>

                    <x-slot:trailing>
                        @foreach ($currencyBalances[$customer->id] ?? [] as $currency => $balance)
                            @php $position = \Brick\Math\BigDecimal::of($balance['outstanding']); @endphp
                            <div class="text-sm">
                                <span class="block text-text-secondary">{{ __('parties.customer_balance.'.$position->getSign()) }}</span>
                                <bdi dir="ltr" class="font-bold tabular-nums {{ $position->isPositive() ? 'text-danger' : 'text-text-primary' }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($position->abs(), $currency) }} {{ $currency }}</bdi>
                            </div>
                        @endforeach
                    </x-slot:trailing>

                    <x-slot:details>
                        <dl class="grid grid-cols-2 gap-2">
                            <div>
                                <dt class="text-text-secondary">{{ __('sales.code') }}</dt>
                                <dd class="font-mono font-semibold text-text-primary mt-0.5" dir="ltr">{{ $customer->code ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-text-secondary">{{ __('sales.phone') }}</dt>
                                <dd class="font-mono font-semibold text-text-primary mt-0.5" dir="ltr">{{ $customer->phone ?? $customer->whatsapp ?? '—' }}</dd>
                            </div>
                        </dl>
                        <div class="flex justify-end">
                            <div class="row-action-group justify-end" role="group" aria-label="{{ __('sales.actions') }}">
                                <x-row-action data-row-link :href="route('customers.show', $customer->public_id)" :label="__('sales.customer_details')" icon="eye" />
                                @if ($customer->is_active && $canCreateInvoice)
                                    <x-row-action :href="route('invoices.create', ['customer_id' => $customer->id])" :label="__('mobile.new_invoice')" icon="plus" tone="primary" />
                                @endif
                                @if ($customer->is_active && $canRecordPayment)
                                    <x-row-action :href="route('payments.create', ['customer_id' => $customer->id])" :label="__('mobile.record_payment')" icon="money" />
                                @endif
                                @if ($canManage)
                                    <x-row-action :href="route('customers.edit', $customer->public_id)" :label="__('sales.edit_customer')" icon="edit" tone="primary" />
                                @endif
                            </div>
                        </div>
                    </x-slot:details>
                </x-compact-mobile-row>
            @empty
                <div class="py-8 text-center text-text-muted">
                    <p>{{ __('sales.no_customers_found') }}</p>
                </div>
            @endforelse
        </div>

        @if ($customers->count() > 0 || $customers->currentPage() > 1)
            <div class="p-4 border-t border-border">
                <x-table-pagination :paginator="$customers" />
            </div>
        @endif
    </div>
</div>

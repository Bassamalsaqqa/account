<div class="space-y-6">
    @if($canStatement)
        <div class="flex justify-end"><x-document-actions route-name="pdf.vendor-statement" :parameters="['publicId' => $vendor->public_id, 'from' => $statementFrom, 'to' => $statementTo]" :permissions="['purchasing.document.pdf']" /></div>
    @endif
    <!-- Top Action / Info Banner -->
    <div class="bg-surface rounded-card border border-border shadow-xs p-6 space-y-4">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div>
                <div class="flex items-center gap-3">
                    <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                        {{ $vendor->displayName() }}
                    </h1>
                    @if ($vendor->status === 'active')
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold bg-success-bg text-success">
                            {{ __('purchasing.active') }}
                        </span>
                    @else
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold bg-slate-100 text-slate-600">
                            {{ __('purchasing.inactive') }}
                        </span>
                    @endif
                </div>

                @if ($vendor->business_name_ar || $vendor->business_name_en)
                    <p class="text-xs text-text-secondary mt-0.5">
                        {{ app()->getLocale() === 'ar' ? ($vendor->business_name_ar ?? $vendor->business_name_en) : ($vendor->business_name_en ?? $vendor->business_name_ar) }}
                    </p>
                @endif

                <div class="flex flex-wrap items-center gap-4 text-xs text-text-muted mt-2">
                    @if ($vendor->code)
                        <span class="font-mono bg-canvas px-2 py-0.5 rounded-control text-text-secondary" dir="ltr">
                            {{ $vendor->code }}
                        </span>
                    @endif
                    @if ($vendor->phone)
                        <span dir="ltr">📞 {{ $vendor->phone }}</span>
                    @endif
                    @if ($vendor->whatsapp)
                        <span dir="ltr">💬 {{ $vendor->whatsapp }}</span>
                    @endif
                    @if ($vendor->email)
                        <span dir="ltr">✉️ {{ $vendor->email }}</span>
                    @endif
                </div>
            </div>

            <!-- Header Quick Actions -->
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('vendors.index') }}" class="touch-action px-3 py-1.5 text-sm text-text-secondary hover:text-text-primary">
                    {{ __('purchasing.back') }}
                </a>
                @if ($canManage)
                    <a href="{{ route('vendors.edit', $vendor->public_id) }}"
                       class="touch-action px-3 py-1.5 rounded-control border border-border text-xs font-bold text-text-secondary hover:bg-surface-soft transition-colors">
                        {{ __('purchasing.edit_vendor_button') }}
                    </a>
                @endif
                @if ($vendor->status === 'active' && $canCreatePurchase)
                    <a href="{{ route('purchases.create', ['vendor_id' => $vendor->id]) }}"
                       class="touch-action px-3 py-1.5 rounded-control bg-primary text-white text-xs font-bold hover:bg-primary-hover transition-colors shadow-xs">
                        + {{ __('purchasing.new_purchase') }}
                    </a>
                @endif
                @if ($vendor->status === 'active' && $canCreatePayment)
                    <a href="{{ route('vendor-payments.create', ['vendor_id' => $vendor->id]) }}"
                       class="touch-action px-3 py-1.5 rounded-control bg-success text-white text-xs font-bold hover:opacity-90 transition-opacity shadow-xs">
                        + {{ __('purchasing.new_vendor_payment') }}
                    </a>
                @endif
            </div>
        </div>

        @if (session()->has('success'))
            <p role="status" class="p-3 rounded-control bg-success-bg text-success text-sm font-bold">{{ session('success') }}</p>
        @endif

        @if ($withCost && ! empty($currencyBalances))
            <!-- Financial Summary KPI Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 pt-4 border-t border-border">
                @foreach ($currencyBalances as $curr => $b)
                    @php
                        $bal = \Brick\Math\BigDecimal::of($b['balance']);
                        $isPayable = $bal->isPositive();
                        $isCredit = $bal->isNegative();
                    @endphp
                    <div class="p-4 rounded-control bg-canvas border border-border col-span-1 sm:col-span-2 lg:col-span-4">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-border pb-2">
                            <span class="text-xs font-bold uppercase tracking-wider text-text-primary">{{ $curr }}</span>
                            <div class="text-sm font-extrabold" dir="ltr">
                                @if ($isPayable)
                                    <span class="text-danger">{{ __('purchasing.net_payable') }}: {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($b['balance'], $curr) }} {{ $curr }}</span>
                                @elseif ($isCredit)
                                    <span class="text-success">{{ __('purchasing.net_credit') }}: {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney((string) $bal->abs(), $curr) }} {{ $curr }}</span>
                                @else
                                    <span class="text-text-muted">{{ __('purchasing.settled') }}: 0.00 {{ $curr }}</span>
                                @endif
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-2 pt-2 text-sm [overflow-wrap:anywhere] sm:grid-cols-3 lg:grid-cols-1">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                                <span class="text-text-secondary text-sm">{{ __('purchasing.purchases') }}</span>
                                <span class="font-semibold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($b['purchased'], $curr) }}</span>
                            </div>
                            <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                                <span class="text-text-secondary text-sm">{{ __('purchasing.purchase_returns') }}</span>
                                <span class="font-semibold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($b['returned'], $curr) }}</span>
                            </div>
                            <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                                <span class="text-text-secondary text-sm">{{ __('purchasing.vendor_payments') }}</span>
                                <span class="font-semibold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($b['paid'], $curr) }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    @if ($withCost || $canViewCost)
        <!-- Tabs Navigation -->
        <div role="tablist"
             aria-label="{{ __('purchasing.vendor_details') }}"
             @keydown="window.handleTablistKeydown?.($event, $el)"
             class="border-b border-border flex items-center gap-4 text-xs font-bold overflow-x-auto [&>button]:shrink-0 [&>button]:whitespace-nowrap">
            <button type="button"
                    role="tab"
                    id="tab-vendor-overview"
                    aria-controls="panel-vendor"
                    aria-selected="{{ $activeTab === 'overview' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'overview' ? '0' : '-1' }}"
                    wire:click="$set('activeTab', 'overview')"
                    class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'overview' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                {{ __('purchasing.vendor_details') }}
            </button>
            @if ($canViewCost)
                <button type="button"
                        role="tab"
                        id="tab-vendor-products"
                        aria-controls="panel-vendor"
                        aria-selected="{{ $activeTab === 'products' ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === 'products' ? '0' : '-1' }}"
                        wire:click="$set('activeTab', 'products')"
                        class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'products' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                    {{ __('purchasing.products_and_prices') }}
                </button>
            @endif
            @if ($withCost)
                <button type="button"
                        role="tab"
                        id="tab-vendor-purchases"
                        aria-controls="panel-vendor"
                        aria-selected="{{ $activeTab === 'purchases' ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === 'purchases' ? '0' : '-1' }}"
                        wire:click="$set('activeTab', 'purchases')"
                        class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'purchases' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                    {{ __('purchasing.purchases') }}
                </button>
                <button type="button"
                        role="tab"
                        id="tab-vendor-returns"
                        aria-controls="panel-vendor"
                        aria-selected="{{ $activeTab === 'returns' ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === 'returns' ? '0' : '-1' }}"
                        wire:click="$set('activeTab', 'returns')"
                        class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'returns' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                    {{ __('purchasing.purchase_returns') }}
                </button>
                <button type="button"
                        role="tab"
                        id="tab-vendor-payments"
                        aria-controls="panel-vendor"
                        aria-selected="{{ $activeTab === 'payments' ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === 'payments' ? '0' : '-1' }}"
                        wire:click="$set('activeTab', 'payments')"
                        class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'payments' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                    {{ __('purchasing.vendor_payments') }}
                </button>
                @if ($canStatement)
                    <button type="button"
                            role="tab"
                            id="tab-vendor-statement"
                            aria-controls="panel-vendor"
                            aria-selected="{{ $activeTab === 'statement' ? 'true' : 'false' }}"
                            tabindex="{{ $activeTab === 'statement' ? '0' : '-1' }}"
                            wire:click="$set('activeTab', 'statement')"
                            class="pb-3 border-b-2 cursor-pointer transition-colors {{ $activeTab === 'statement' ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
                        {{ __('purchasing.statement') }} & {{ __('purchasing.aging') }}
                    </button>
                @endif
            @endif
        </div>
    @endif

    <!-- Tab Contents -->
    <div @if ($withCost || $canViewCost) role="tabpanel" id="panel-vendor" aria-labelledby="tab-vendor-{{ $activeTab }}" tabindex="0" @endif wire:key="vendor-panel-{{ $activeTab }}" wire:loading.class="opacity-70">
    @if ($activeTab === 'overview')
        <div class="space-y-5">
            <section class="bg-surface border border-border rounded-card p-4 sm:p-5">
                <dl class="grid sm:grid-cols-2 gap-5 text-sm">
                    @foreach (['name_ar' => 'vendor_name_ar', 'name_en' => 'vendor_name_en', 'business_name_ar' => 'business_name_ar', 'business_name_en' => 'business_name_en', 'code' => 'vendor_code', 'tax_number' => 'tax_number', 'phone' => 'phone', 'whatsapp' => 'whatsapp', 'email' => 'email', 'address_ar' => 'address_ar', 'address_en' => 'address_en', 'city_ar' => 'city_ar', 'city_en' => 'city_en', 'postal_code' => 'postal_code', 'country_code' => 'country_code'] as $field => $label)
                        <div class="min-w-0">
                            <dt class="text-xs text-text-secondary mb-1">{{ __('purchasing.' . $label) }}</dt>
                            <dd class="break-words whitespace-pre-line"><bdi>{{ $vendor->{$field} ?? '—' }}</bdi></dd>
                        </div>
                    @endforeach
                    <div>
                        <dt class="text-xs text-text-secondary mb-1">{{ __('purchasing.preferred_locale') }}</dt>
                        <dd>{{ $vendor->preferred_locale ? __('purchasing.language_' . $vendor->preferred_locale) : __('purchasing.company_default') }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-text-secondary mb-1">{{ __('purchasing.default_currency') }}</dt>
                        <dd>{{ $vendor->default_currency_code ?? __('purchasing.company_default') }}</dd>
                    </div>
                </dl>
            </section>
            <section class="bg-surface border border-border rounded-card p-4 sm:p-5">
                <h2 class="text-sm font-bold mb-3">{{ __('purchasing.notes') }}</h2>
                <p class="text-sm text-text-secondary break-words whitespace-pre-line">{{ $vendor->notes ?? __('purchasing.no_notes') }}</p>
            </section>
        </div>
    @elseif ($activeTab === 'purchases' && $withCost)
        <div class="bg-surface rounded-card border border-border overflow-hidden">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-xs">
                    <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                        <tr>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_number') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_date') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.all_statuses') }}</th>
                            <th class="py-2.5 px-4 text-end">{{ __('purchasing.total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($tabPurchases as $purchase)
                            <tr wire:key="vdet-pur-{{ $purchase->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('purchases.show', $purchase->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate" dir="ltr">
                                            {{ $purchase->purchase_number ?? __('purchasing.draft') }}
                                        </a>
                                        <span class="lg:hidden text-xs font-sans font-semibold text-text-secondary shrink-0">{{ __('purchasing.' . $purchase->status) }}</span>
                                    </div>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">{{ $purchase->purchase_date->toDateString() }}</div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.purchase_date') }}" dir="ltr">{{ $purchase->purchase_date->toDateString() }}</td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.all_statuses') }}">{{ __('purchasing.' . $purchase->status) }}</td>
                                <td class="td-end py-2.5 px-4 font-mono text-end font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($purchase->grand_total_currency, $purchase->currency_code) }} {{ $purchase->currency_code }}</bdi>
                                        <x-row-details-toggle labelled />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="p-6 text-center text-text-muted">{{ __('purchasing.no_purchases') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($tabPurchases->count() > 0 || $tabPurchases->currentPage() > 1)
                <div class="p-3 border-t border-border"><x-table-pagination :paginator="$tabPurchases" /></div>
            @endif
        </div>
    @elseif ($activeTab === 'returns' && $withCost)
        <div class="bg-surface rounded-card border border-border overflow-hidden">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-xs">
                    <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                        <tr>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_return_number') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.return_date') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.all_statuses') }}</th>
                            <th class="py-2.5 px-4 text-end">{{ __('purchasing.total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($tabReturns as $ret)
                            <tr wire:key="vdet-ret-{{ $ret->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('purchase-returns.show', $ret->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate" dir="ltr">
                                            {{ $ret->return_number ?? __('purchasing.draft') }}
                                        </a>
                                        <span class="lg:hidden text-xs font-sans font-semibold text-text-secondary shrink-0">{{ __('purchasing.' . $ret->status) }}</span>
                                    </div>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5" dir="ltr">{{ $ret->return_date->toDateString() }}</div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.return_date') }}" dir="ltr">{{ $ret->return_date->toDateString() }}</td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.all_statuses') }}">{{ __('purchasing.' . $ret->status) }}</td>
                                <td class="td-end py-2.5 px-4 font-mono text-end font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($ret->grand_total_currency, $ret->currency_code) }} {{ $ret->currency_code }}</bdi>
                                        <x-row-details-toggle labelled />
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="p-6 text-center text-text-muted">{{ __('purchasing.no_purchase_returns') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($tabReturns->count() > 0 || $tabReturns->currentPage() > 1)
                <div class="p-3 border-t border-border"><x-table-pagination :paginator="$tabReturns" /></div>
            @endif
        </div>
    @elseif ($activeTab === 'payments' && $withCost)
        <div class="bg-surface rounded-card border border-border overflow-hidden">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-xs">
                    <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                        <tr>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.payment_number') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.payment_date') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.money_account') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.payment_amount') }}</th>
                            <th class="py-2.5 px-4 text-start">{{ __('purchasing.all_statuses') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($tabPayments as $pmt)
                            <tr wire:key="vdet-pmt-{{ $pmt->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                <td class="td-primary py-2.5 px-4 font-mono font-bold">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('vendor-payments.show', $pmt->public_id) }}" data-row-link class="touch-action text-primary hover:underline truncate" dir="ltr">
                                            {{ $pmt->payment_number }}
                                        </a>
                                        @if ($pmt->is_reversed)
                                            <span class="lg:hidden px-2 py-0.5 rounded-full text-xs font-sans font-bold shrink-0 bg-danger-bg text-danger">{{ __('purchasing.reversed') }}</span>
                                        @else
                                            <span class="lg:hidden px-2 py-0.5 rounded-full text-xs font-sans font-bold shrink-0 bg-success-bg text-success">{{ __('purchasing.posted') }}</span>
                                        @endif
                                    </div>
                                    <div class="lg:hidden font-sans font-normal text-xs text-text-secondary mt-0.5">
                                        <bdi dir="ltr">{{ $pmt->payment_date->toDateString() }}</bdi> &middot; {{ $pmt->moneyAccount?->displayName() ?? '—' }}
                                    </div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.payment_date') }}" dir="ltr">{{ $pmt->payment_date->toDateString() }}</td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.money_account') }}">{{ $pmt->moneyAccount?->displayName() ?? '—' }}</td>
                                <td class="td-end py-2.5 px-4 font-mono font-bold">
                                    <div class="inline-flex items-center gap-2">
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($pmt->amount, $pmt->currency_code) }} {{ $pmt->currency_code }}</bdi>
                                        <x-row-details-toggle labelled />
                                    </div>
                                </td>
                                <td class="td-secondary py-2.5 px-4" data-label="{{ __('purchasing.all_statuses') }}">
                                    @if ($pmt->is_reversed)
                                        <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-danger-bg text-danger">
                                            {{ __('purchasing.reversed') }}
                                        </span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-xs font-bold bg-success-bg text-success">
                                            {{ __('purchasing.posted') }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-6 text-center text-text-muted">{{ __('purchasing.no_payments_found') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($tabPayments->count() > 0 || $tabPayments->currentPage() > 1)
                <div class="p-3 border-t border-border"><x-table-pagination :paginator="$tabPayments" /></div>
            @endif
        </div>
    @elseif ($activeTab === 'statement' && $canStatement)
        <div class="space-y-6">
            <!-- Date Filters -->
            <div class="bg-surface p-4 rounded-card border border-border flex flex-wrap gap-4 items-center">
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <label for="statement-from" class="font-bold text-text-secondary">{{ __('purchasing.statement_from') }}:</label>
                    <input id="statement-from" type="date" wire:model.live="statementFrom" class="min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control text-base lg:text-sm" />
                    <label for="statement-to" class="font-bold text-text-secondary">{{ __('purchasing.statement_to') }}:</label>
                    <input id="statement-to" type="date" wire:model.live="statementTo" class="min-h-11 lg:min-h-9.5 px-2.5 rounded-control border border-border-control text-base lg:text-sm" />
                </div>
            </div>

            @error('statementDates')
                <p role="alert" class="text-sm text-danger">{{ $message }}</p>
            @enderror
            @if ($statementData !== null)
            @forelse ($statementData['currencies'] as $currKey => $s)
                <div class="bg-surface rounded-card border border-border p-6 space-y-6">
                    <div class="flex items-center justify-between border-b border-border pb-3">
                        <h2 class="text-lg font-bold text-text-primary">{{ __('purchasing.statement') }} ({{ $currKey }})</h2>
                        <div class="text-xs text-text-secondary">
                            {{ __('purchasing.outstanding_balance') }}:
                            <span class="font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['closing_balance'], $currKey) }} {{ $currKey }}</span>
                        </div>
                    </div>

                    <!-- Entries Table -->
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive merchant-table w-full text-xs">
                            <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                                <tr>
                                    <th class="py-2 px-3 text-start">{{ __('purchasing.statement_date') }}</th>
                                    <th class="py-2 px-3 text-start">{{ __('purchasing.statement_type') }}</th>
                                    <th class="py-2 px-3 text-start">{{ __('purchasing.statement_number') }}</th>
                                    <th class="py-2 px-3 text-start">{{ __('purchasing.description') }}</th>
                                    <th class="py-2 px-3 text-end">{{ __('purchasing.statement_credit') }}</th>
                                    <th class="py-2 px-3 text-end">{{ __('purchasing.statement_debit') }}</th>
                                    <th class="py-2 px-3 text-end">{{ __('purchasing.outstanding_balance') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr class="bg-surface-soft/40 font-semibold">
                                    <td colspan="6" class="py-2 px-3">{{ __('purchasing.opening_balance') }}</td>
                                    <td class="py-2 px-3 text-end font-mono" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['opening_balance'], $currKey) }}</td>
                                </tr>
                                @foreach ($s['entries'] as $entryIdx => $entry)
                                    <tr wire:key="vdet-stmt-{{ $currKey }}-{{ $entryIdx }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                        <td class="td-secondary py-2 px-3 font-mono" data-label="{{ __('purchasing.statement_date') }}" dir="ltr">{{ $entry['date'] }}</td>
                                        <td class="td-secondary py-2 px-3" data-label="{{ __('purchasing.statement_type') }}">{{ __('purchasing.'.($entry['type'] === 'payment_reversal' ? 'vendor_payment_reversal' : $entry['type'])) }}</td>
                                        <td class="td-primary py-2 px-3 font-mono">
                                            <div class="font-bold text-text-primary truncate" dir="ltr">{{ $entry['number'] }}</div>
                                            <div class="lg:hidden font-sans font-normal text-xs text-text-secondary truncate mt-0.5">
                                                {{ __('purchasing.'.($entry['type'] === 'payment_reversal' ? 'vendor_payment_reversal' : $entry['type'])) }} &middot; <bdi dir="ltr">{{ $entry['date'] }}</bdi>
                                            </div>
                                        </td>
                                        <td class="td-secondary py-2 px-3" data-label="{{ __('purchasing.description') }}">{{ $entry['description'] }}</td>
                                        <td class="td-secondary py-2 px-3 text-end font-mono" data-label="{{ __('purchasing.statement_credit') }}" dir="ltr">{{ $entry['credit'] !== '0.00' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry['credit'], $currKey) : '—' }}</td>
                                        <td class="td-secondary py-2 px-3 text-end font-mono" data-label="{{ __('purchasing.statement_debit') }}" dir="ltr">{{ $entry['debit'] !== '0.00' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry['debit'], $currKey) : '—' }}</td>
                                        <td class="td-end py-2 px-3 text-end font-mono font-bold">
                                            <div class="inline-flex items-center gap-2">
                                                <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry['balance'], $currKey) }}</bdi>
                                                <x-row-details-toggle labelled />
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                                <tr class="bg-surface-soft/60 font-bold border-t-2 border-border">
                                    <td colspan="4" class="py-2 px-3">{{ __('purchasing.total') }}</td>
                                    <td class="py-2 px-3 text-end font-mono" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['total_credits'], $currKey) }}</td>
                                    <td class="py-2 px-3 text-end font-mono" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['total_debits'], $currKey) }}</td>
                                    <td class="py-2 px-3 text-end font-mono" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['closing_balance'], $currKey) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Aging Breakdown -->
                    <div class="border-t border-border pt-4">
                        <h3 class="text-xs font-bold text-text-secondary uppercase tracking-wider mb-3">
                            {{ __('purchasing.aging') }} ({{ $currKey }})
                        </h3>
                        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 text-xs">
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.current') }}</span>
                                <span class="font-mono font-bold text-text-primary mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['current'], $currKey) }}</span>
                            </div>
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.days_1_30') }}</span>
                                <span class="font-mono font-bold text-text-primary mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['days_1_30'], $currKey) }}</span>
                            </div>
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.days_31_60') }}</span>
                                <span class="font-mono font-bold text-text-primary mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['days_31_60'], $currKey) }}</span>
                            </div>
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.days_61_90') }}</span>
                                <span class="font-mono font-bold text-text-primary mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['days_61_90'], $currKey) }}</span>
                            </div>
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.days_90_plus') }}</span>
                                <span class="font-mono font-bold text-danger mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['days_90_plus'], $currKey) }}</span>
                            </div>
                            <div class="p-3 rounded-control bg-canvas border border-border">
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.unspecified') }}</span>
                                <span class="font-mono font-bold text-text-primary mt-1 block" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['unspecified'], $currKey) }}</span>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs mt-3 pt-3 border-t border-border">
                            <div>
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.gross_open_purchases') }}</span>
                                <span class="font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['gross_open_purchases'], $currKey) }}</span>
                            </div>
                            <div>
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.unapplied_credit') }}</span>
                                <span class="font-mono font-bold text-info" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['unapplied_credit_position'], $currKey) }}</span>
                            </div>
                            <div>
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.net_payable') }}</span>
                                <span class="font-mono font-bold text-danger" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['net_payable'], $currKey) }}</span>
                            </div>
                            <div>
                                <span class="text-text-muted block text-xs uppercase">{{ __('purchasing.net_credit') }}</span>
                                <span class="font-mono font-bold text-success" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($s['aging']['net_vendor_credit'], $currKey) }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            @empty
                <p class="text-xs text-text-muted py-6 text-center bg-surface rounded-card border border-border">{{ __('purchasing.no_purchases') }}</p>
            @endforelse
            @endif
        </div>
    @elseif ($activeTab === 'products' && $canViewCost)
        <div class="space-y-6">
            <!-- Commercial Comparison Metric Explanatory Banner -->
            <div class="p-3.5 bg-surface-soft border border-border rounded-card text-xs text-text-secondary flex items-start gap-2.5">
                <span class="text-primary font-bold mt-0.5" aria-hidden="true">ℹ</span>
                <div>
                    <span class="font-bold text-text-primary block mb-0.5">{{ __('purchasing.net_commercial_price_per_base_unit') }}</span>
                    <span>{{ __('purchasing.commercial_price_metric_explanation') }}</span>
                </div>
            </div>

            <!-- Supplied Products Summary -->
            <div class="bg-surface rounded-card border border-border overflow-hidden">
                <div class="p-4 border-b border-border flex flex-wrap items-center justify-between gap-3">
                    <div><h3 class="text-sm font-extrabold text-text-primary">{{ __('purchasing.supplied_products') }}</h3>
                    <p class="text-xs text-text-muted mt-1">{{ __('purchasing.supplied_products_window', ['count' => \App\Domain\Purchasing\Queries\VendorProductHistoryQuery::SUMMARY_LINE_LIMIT]) }}</p></div>
                    @if ($selectedProductId !== null)
                        <button type="button" wire:click="selectProductFilter(null)" class="text-sm text-primary font-bold hover:underline" wire:loading.attr="disabled" wire:target="selectProductFilter">
                            {{ __('purchasing.all_supplied_products') }}
                        </button>
                    @endif
                </div>

                @if ($vendorProducts->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive merchant-table w-full text-xs">
                            <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                                <tr>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.product') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.last_purchase_date') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.last_price') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.net_commercial_price_per_base_unit') }}</th>
                                    <th class="py-2.5 px-4 text-center">{{ __('purchasing.total_purchases') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.total_quantity') }}</th>
                                    <th class="py-2.5 px-4 text-center"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($vendorProducts as $p)
                                    <tr wire:key="vdet-prod-{{ $p['product_id'] }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-canvas transition-colors {{ $selectedProductId === $p['product_id'] ? 'bg-primary-50/50' : '' }}">
                                        <td class="td-primary py-3 px-4 font-bold text-text-primary">
                                            <div class="truncate">
                                                @if ($p['product_public_id'] && $canViewProducts)
                                                    <a href="{{ route('products.show', $p['product_public_id']) }}" class="touch-action text-primary hover:underline">
                                                        {{ $p['product_name'] }}
                                                    </a>
                                                @else
                                                    {{ $p['product_name'] }}
                                                @endif
                                            </div>
                                            @if ($p['product_sku'])
                                                <span class="hidden lg:block text-xs text-text-muted font-mono">{{ $p['product_sku'] }}</span>
                                            @endif
                                            <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                                @if ($p['product_sku'])<bdi dir="ltr" class="font-mono">{{ $p['product_sku'] }}</bdi> &middot; @endif
                                                <bdi dir="ltr" class="font-mono">{{ $p['latest_purchase_date'] }}</bdi>
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-text-secondary whitespace-nowrap font-mono" data-label="{{ __('purchasing.last_purchase_date') }}" dir="ltr">
                                            {{ $p['latest_purchase_date'] }}
                                        </td>
                                        <td class="td-end py-3 px-4 text-end font-mono font-bold whitespace-nowrap">
                                            <div class="inline-flex items-center gap-2">
                                                <bdi dir="ltr" class="tabular-nums">
                                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney(strpos($p['latest_unit_cost'], '.') !== false ? rtrim(rtrim($p['latest_unit_cost'], '0'), '.') : $p['latest_unit_cost']) }}
                                                    <span class="text-xs font-normal text-text-muted">{{ $p['latest_currency_code'] }} / {{ $p['latest_unit_name'] }}</span>
                                                </bdi>
                                                <x-row-details-toggle labelled />
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono font-bold text-primary whitespace-nowrap" data-label="{{ __('purchasing.net_commercial_price_per_base_unit') }}" dir="ltr">
                                            @if ($p['latest_net_commercial_price_per_base_unit'] !== null)
                                                <bdi dir="ltr" class="tabular-nums">
                                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($p['latest_net_commercial_price_per_base_unit']) }}
                                                    <span class="text-xs font-normal text-text-muted">{{ $p['base_currency_code'] }}</span>
                                                </bdi>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-center font-mono" data-label="{{ __('purchasing.total_purchases') }}">
                                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($p['purchases_count']) }}
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono" data-label="{{ __('purchasing.total_quantity') }}" dir="ltr">
                                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity(strpos($p['total_quantity_base'], '.') !== false ? rtrim(rtrim($p['total_quantity_base'], '0'), '.') : $p['total_quantity_base']) }}
                                        </td>
                                        <td class="table-actions py-3 px-4 text-center whitespace-nowrap">
                                            @if ($selectedProductId === $p['product_id'])
                                                <button type="button" wire:click="selectProductFilter(null)" class="px-2.5 py-1 bg-surface-soft border border-border rounded text-sm font-bold text-text-secondary hover:text-text-primary" wire:loading.attr="disabled" wire:target="selectProductFilter">
                                                    {{ __('purchasing.all_products') }}
                                                </button>
                                            @else
                                                <button type="button" wire:click="selectProductFilter({{ $p['product_id'] }})" class="px-2.5 py-1 bg-primary text-white rounded text-sm font-bold hover:opacity-90" wire:loading.attr="disabled" wire:target="selectProductFilter">
                                                    {{ __('purchasing.filter_by_product') }}
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-xs text-text-muted py-6 text-center">{{ __('purchasing.no_supplied_products') }}</p>
                @endif
            </div>

            <!-- Recent Purchase Price History Lines -->
            <div class="bg-surface rounded-card border border-border overflow-hidden">
                <div class="p-4 border-b border-border flex flex-wrap items-center justify-between gap-3">
                    <h3 class="text-sm font-extrabold text-text-primary">{{ __('purchasing.purchase_price_history') }}</h3>
                    @if ($selectedProductId !== null)
                        <span class="text-xs bg-primary-100 text-primary px-2.5 py-1 rounded-full font-bold">
                            {{ __('purchasing.filter_by_product') }}: {{ $vendorPriceLines->first()?->product_name }}
                        </span>
                    @endif
                </div>

                @if ($vendorPriceLines->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="data-table data-table--responsive merchant-table w-full text-xs">
                            <thead class="bg-surface-soft text-text-muted font-bold text-xs uppercase">
                                <tr>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_number') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.purchase_date') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.product') }}</th>
                                    <th class="py-2.5 px-4 text-start">{{ __('purchasing.unit') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.quantity') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.raw_unit_cost') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.discount') }}</th>
                                    <th class="py-2.5 px-4 text-end">{{ __('purchasing.net_commercial_price_per_base_unit') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach ($vendorPriceLines as $lineIdx => $line)
                                    <tr wire:key="vdet-price-{{ $lineIdx }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-canvas transition-colors">
                                        <td class="td-secondary py-3 px-4 font-mono font-bold whitespace-nowrap" data-label="{{ __('purchasing.purchase_number') }}">
                                            @if ($canViewPurchases)
                                                <a href="{{ route('purchases.show', $line->purchase_public_id) }}" class="touch-action text-primary hover:underline">
                                                    {{ $line->purchase_number }}
                                                </a>
                                            @else
                                                <span class="text-text-secondary">{{ $line->purchase_number }}</span>
                                            @endif
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-text-secondary whitespace-nowrap font-mono" data-label="{{ __('purchasing.purchase_date') }}" dir="ltr">
                                            {{ $line->purchase_date }}
                                        </td>
                                        <td class="td-primary py-3 px-4 font-bold text-text-primary">
                                            <div class="truncate">
                                                @if ($line->product_public_id && $canViewProducts)
                                                    <a href="{{ route('products.show', $line->product_public_id) }}" class="touch-action text-primary hover:underline">
                                                        {{ $line->product_name }}
                                                    </a>
                                                @else
                                                    {{ $line->product_name }}
                                                @endif
                                            </div>
                                            @if ($line->product_sku)
                                                <span class="hidden lg:block text-xs text-text-muted font-mono">{{ $line->product_sku }}</span>
                                            @endif
                                            <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                                <bdi dir="ltr" class="font-mono">{{ $line->purchase_number }}</bdi> &middot; <bdi dir="ltr" class="font-mono">{{ $line->purchase_date }}</bdi> &middot; {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity(strpos($line->quantity, '.') !== false ? rtrim(rtrim($line->quantity, '0'), '.') : $line->quantity) }} {{ $line->unit_name }}
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-text-secondary whitespace-nowrap" data-label="{{ __('purchasing.unit') }}">
                                            {{ $line->unit_name }}
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono" data-label="{{ __('purchasing.quantity') }}" dir="ltr">
                                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity(strpos($line->quantity, '.') !== false ? rtrim(rtrim($line->quantity, '0'), '.') : $line->quantity) }}
                                        </td>
                                        <td class="td-end py-3 px-4 text-end font-mono font-bold whitespace-nowrap">
                                            <div class="inline-flex items-center gap-2">
                                                <bdi dir="ltr" class="tabular-nums">
                                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney(strpos($line->unit_cost, '.') !== false ? rtrim(rtrim($line->unit_cost, '0'), '.') : $line->unit_cost) }}
                                                    <span class="text-xs font-normal text-text-muted">{{ $line->currency_code }}</span>
                                                </bdi>
                                                <x-row-details-toggle labelled />
                                            </div>
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono whitespace-nowrap" data-label="{{ __('purchasing.discount') }}" dir="ltr">
                                            @if ($line->discount_type && $line->discount_type !== 'none')
                                                <span class="text-danger">
                                                    {{ $line->discount_type === 'percent' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($line->discount_value) : \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->discount_value) }}
                                                    {{ $line->discount_type === 'percent' ? '%' : $line->currency_code }}
                                                </span>
                                            @else
                                                <span class="text-text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="td-secondary py-3 px-4 text-end font-mono font-bold text-primary whitespace-nowrap" data-label="{{ __('purchasing.net_commercial_price_per_base_unit') }}" dir="ltr">
                                            @if ($line->net_commercial_price_per_base_unit !== null)
                                                <bdi dir="ltr" class="tabular-nums">
                                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->net_commercial_price_per_base_unit) }}
                                                    <span class="text-xs font-normal text-text-muted">{{ $line->base_currency_code }}</span>
                                                </bdi>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-xs text-text-muted py-6 text-center">{{ __('purchasing.no_price_history') }}</p>
                @endif
            </div>
        </div>
    @endif
    </div>
</div>

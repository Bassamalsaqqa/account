<div class="mx-auto max-w-4xl space-y-3 wrap-anywhere">
    <header class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl font-bold">
            {{ __('expenses.expense') }} <bdi dir="ltr" class="tabular-nums">{{ $expense->expense_number }}</bdi>
        </h1>
        <a href="{{ route('expenses.index') }}#expense-{{ $expense->public_id }}" class="touch-action bg-surface text-sm text-text-secondary"
           x-data x-init="if (document.referrer) { const source = new URL(document.referrer); if (source.origin === location.origin && source.pathname === $el.pathname) $el.search = source.search }">
            <x-icon name="arrow-right" class="size-4 ltr:rotate-180" /> {{ __('expenses.expenses') }}
        </a>
    </header>
    @if (session()->has('success'))
        <p role="status" class="text-sm font-semibold text-success">{{ session('success') }}</p>
    @endif

    <div class="space-y-3 rounded-card bg-surface p-4">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
            <div>
                <p class="text-sm text-text-secondary">{{ __('expenses.amount') }} · {{ __('expenses.'.$expense->payment_method) }}</p>
                @if ($detail['redact_cost'])
                    <span class="text-sm text-text-muted">{{ __('expenses.cost_redacted') }}</span>
                @else
                    <bdi dir="ltr" class="text-2xl font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($expense->amount) }} {{ $expense->currency_code }}</bdi>
                @endif
            </div>
            <div class="grid justify-items-end gap-1">
                <x-badge :variant="$expense->status === 'posted' ? 'success' : 'danger'">{{ __('expenses.'.$expense->status) }}</x-badge>
                <bdi dir="ltr" class="text-sm tabular-nums">{{ $expense->expense_date->toDateString() }}</bdi>
            </div>
        </div>
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            @if ($expense->vendor_snapshot)
                <div>
                    <dt class="text-text-secondary">{{ __('purchasing.vendor') }}</dt>
                    <dd class="font-semibold">
                        @php($vendorName = app()->getLocale() === 'en' ? ($expense->vendor_snapshot['name_en'] ?: $expense->vendor_snapshot['name_ar']) : ($expense->vendor_snapshot['name_ar'] ?: $expense->vendor_snapshot['name_en']))
                        @if ($canViewVendor && $detail['vendor'] && ! $detail['vendor']->trashed())
                            <a href="{{ route('vendors.show', $detail['vendor']->public_id) }}" class="touch-action text-primary hover:underline"><bdi>{{ $vendorName }}</bdi></a>
                        @else
                            <bdi>{{ $vendorName }}</bdi>
                        @endif
                    </dd>
                </div>
            @endif
            @if (filled($expense->payee_name) || ! $expense->vendor_snapshot)
                <div>
                    <dt class="text-text-secondary">{{ __('expenses.payee') }}</dt>
                    <dd class="font-semibold"><bdi>{{ filled($expense->payee_name) ? $expense->payee_name : '—' }}</bdi></dd>
                </div>
            @endif
            <div>
                <dt class="text-text-secondary">{{ $expense->payment_method === 'check' ? __('expenses.check') : __('expenses.pay_from') }}</dt>
                <dd class="font-semibold">
                    @if ($canViewCheck && $detail['check'])
                        <a href="{{ route('money.checks.show', $detail['check']->public_id) }}" class="touch-action text-primary hover:underline">
                            <bdi dir="ltr" class="tabular-nums">{{ $detail['check']->check_number }}</bdi>
                            <bdi>{{ $detail['check']->bank_name }}</bdi> · {{ __('money.'.$detail['check']->status) }}
                        </a>
                    @elseif ($expense->payment_method === 'check')
                        {{ __('expenses.check_restricted') }}
                    @else
                        <bdi>{{ $detail['moneyAccount']?->displayName() ?? '—' }}</bdi>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('expenses.category') }}</dt>
                <dd class="font-semibold">
                    {{ app()->getLocale() === 'en' ? ($expense->category_snapshot['name_en'] ?: $expense->category_snapshot['name_ar']) : ($expense->category_snapshot['name_ar'] ?: $expense->category_snapshot['name_en']) }}
                    · {{ __('expenses.'.$expense->classification) }}
                </dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('expenses.description') }}</dt>
                <dd>{{ $expense->description }}</dd>
            </div>
            @if (filled($expense->notes))
                <div class="col-span-full">
                    <dt class="text-text-secondary">{{ __('expenses.notes') }}</dt>
                    <dd class="whitespace-pre-line">{{ $expense->notes }}</dd>
                </div>
            @endif
        </dl>
        @if ($expense->attachment_path)
            <a href="{{ route('attachments.expenses.download', $expense->public_id) }}" class="touch-action max-w-full text-sm text-primary hover:bg-surface-soft">
                <x-icon name="file" class="size-4 shrink-0" />
                {{ __('expenses.download_attachment') }} <bdi>{{ $expense->attachment_name }}</bdi>
            </a>
        @endif
    </div>

    <!-- Landed Cost Allocations (if applicable) -->
    @if($expense->classification === 'landed_cost' && $detail['has_cost_view'])
        <div class="rounded-card bg-surface p-4 space-y-3">
            <h2 class="font-bold text-base text-text-primary">{{ __('expenses.allocations') }}</h2>
            @if($detail['is_capitalized'])
                <div class="rounded-control bg-warning-bg border border-warning/20 p-3 text-sm text-warning">
                    {{ __('expenses.capitalized_notice') }}
                </div>
            @endif

            @if($detail['allocations']->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                        <thead class="bg-surface-soft border-b border-border text-sm text-text-muted">
                            <tr>
                                <th class="px-3 py-2 text-start">{{ __('expenses.purchase') }}</th>
                                <th class="px-3 py-2 text-start">{{ __('purchasing.product') }}</th>
                                <th class="px-3 py-2 text-start">{{ __('expenses.allocated_base') }}</th>
                                <th class="px-3 py-2 text-start">{{ __('expenses.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach($detail['allocations'] as $alloc)
                                @php($allocProdName = app()->getLocale()==='en' ? ($alloc->purchaseLine->product_name_en ?: $alloc->purchaseLine->product_name_ar ?: $alloc->purchaseLine->item_description) : ($alloc->purchaseLine->product_name_ar ?: $alloc->purchaseLine->product_name_en ?: $alloc->purchaseLine->item_description))
                                <tr wire:key="exp-alloc-{{ $alloc->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'">
                                    <td class="td-primary px-3 py-2 font-medium text-primary">
                                        <div class="truncate">
                                            @if($canViewPurchase)<a href="{{ route('purchases.show', $alloc->purchase->public_id) }}" data-row-link class="touch-action hover:underline">@endif
                                                <bdi dir="ltr" class="tabular-nums">{{ $alloc->purchase->purchase_number }}</bdi>
                                            @if($canViewPurchase)</a>@endif
                                        </div>
                                        <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                            {{ $allocProdName }}
                                        </div>
                                    </td>
                                    <td class="td-secondary px-3 py-2 text-text-secondary" data-label="{{ __('purchasing.product') }}">
                                        {{ $allocProdName }}
                                    </td>
                                    <td class="td-end px-3 py-2 font-semibold">
                                        <div class="inline-flex items-center gap-2">
                                            <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc->allocated_base) }} {{ $baseCurrencyCode }}</bdi>
                                            <x-row-details-toggle />
                                        </div>
                                    </td>
                                    <td class="td-secondary px-3 py-2" data-label="{{ __('expenses.status') }}">
                                        <span class="text-sm font-semibold px-2 py-0.5 rounded {{ $alloc->status === 'locked' ? 'bg-success-bg text-success' : 'bg-surface-soft text-text-secondary' }}">
                                            {{ __('expenses.allocation_'.$alloc->status) }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-text-muted">{{ __('expenses.no_allocations') }}</p>
            @endif
        </div>
    @endif

    <!-- Reversal Section -->
    @if($canReverse)
        <x-secondary-button id="expense-review" aria-haspopup="dialog" wire:click="openReversalReview" wire:loading.attr="disabled" class="min-h-11">{{ __('expenses.reverse') }}</x-secondary-button>
    @elseif ($expense->status === 'posted' && $canViewCheck)
        <p class="text-sm text-text-secondary">{{ __('expenses.cannot_reverse_check') }}</p>
    @elseif($expense->status === 'reversed')
        <div class="rounded-card bg-surface-soft p-4 space-y-2">
            <span class="block text-sm font-semibold text-text-muted uppercase">{{ __('expenses.reversal_reason') }}</span>
            <p class="text-sm font-medium text-text-secondary">{{ $expense->reversal_reason }}</p>
            <bdi dir="ltr" class="block text-sm text-text-muted tabular-nums">{{ $expense->reversed_at?->toDateTimeString() }}</bdi>
        </div>
    @endif
    <x-standalone-reversal-review />
</div>

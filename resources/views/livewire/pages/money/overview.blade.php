<div class="min-w-0 space-y-4">
@include('livewire.pages.money.nav')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">{{ $type ? __('money.'.$type) : __('money.title') }}</h1>
        <span class="text-xs text-text-secondary">{{ __('money.current_balance') }}</span>
    </div>
    <div class="grid gap-x-4 gap-y-2 rounded-card bg-surface p-2 sm:grid-cols-2 xl:grid-cols-3">
    @forelse($accounts as $account)
    <a class="min-w-0 rounded-control p-3 space-y-1 hover:bg-surface-soft" href="{{ route('money.accounts.show', $account['public_id']) }}">
        <div class="flex gap-3 items-start justify-between">
            <h2 class="font-semibold break-words">{{ $account['name'] }}</h2>
            <span class="text-xs text-text-secondary">{{ __('money.'.$account['account_type']) }}</span>
        </div>
        <x-money-account-amount class="text-xl font-bold"
            :amount="$account['balance_currency']" :currency="$account['currency_code']"
            :base-amount="$account['balance_base']" :base-currency="$account['base_currency_code']" />
        @if(!$account['currency_balance_available'])<p class="text-xs text-warning">{{ __('money.native_unavailable') }}</p>@endif
        @if(!$account['is_active'])<span class="text-xs text-text-muted">{{ __('money.inactive') }}</span>@endif
    </a>
    @empty<p class="text-text-secondary">{{ __('money.no_accounts') }}</p>
    @endforelse
    </div>
</div>

@if(!empty($dailySummaries))
<x-money-daily-summary :summaries="$dailySummaries" :selected-date="$selectedDate" :today="$today" />
@endif

@if($checkSummary !== [])<section class="rounded-card bg-surface p-4 sm:p-5 space-y-3">
<h2 class="font-bold">{{ __('money.outstanding_checks') }}</h2>
@foreach($checkSummary as $summary)<p>{{ __('money.'.$summary['direction']) }} · {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($summary['count']) }} · <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($summary['total']) }} {{ $summary['currency_code'] }}</bdi>
</p>@endforeach</section>@endif
@if($dueSoon->isNotEmpty())<section class="rounded-card bg-surface p-4 sm:p-5 space-y-3">
<h2 class="font-bold">{{ __('money.due_soon') }}</h2>
@foreach($dueSoon as $check)<a href="{{ route('money.checks.show', $check->public_id) }}" class="touch-action flex w-full flex-wrap justify-between gap-3 py-2 hover:bg-surface-soft">
<bdi dir="ltr" class="tabular-nums">{{ $check->check_number }}</bdi>
<bdi dir="ltr" class="tabular-nums">{{ $check->due_date->toDateString() }}</bdi>
<bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($check->amount) }} {{ $check->currency_code }}</bdi>
</a>@endforeach</section>@endif
<section class="rounded-card bg-surface p-4 sm:p-5 space-y-3">
<h2 class="font-bold">{{ __('money.recent_activity') }}</h2>
@forelse($activity as $movement)
<article class="grid grid-cols-2 gap-2 border-b border-border py-2 text-sm wrap-anywhere sm:grid-cols-3">
    <div class="min-w-0">
        <a class="touch-action max-w-full whitespace-normal text-primary" href="{{ route('money.accounts.show', $movement->account_public_id) }}">{{ app()->getLocale() === 'en' ? ($movement->name_en ?: $movement->name_ar) : $movement->name_ar }}</a>
        <p class="text-xs text-text-secondary"><bdi dir="ltr" class="font-mono tabular-nums">{{ $movement->posting_date }}</bdi></p>
    </div>
    <p class="col-span-2 row-start-2 sm:col-span-1 sm:row-auto">
        {{ $movement->description }}
        @if(isset($sourceLinks[$movement->id]))<a class="touch-action text-primary" href="{{ $sourceLinks[$movement->id] }}">{{ __('money.source') }}</a>@endif
    </p>
    <x-money-movement-amount :movement="$movement" :base-currency="$company->base_currency_code" />
</article>
@empty<p class="text-sm text-text-muted">{{ __('money.empty') }}</p>@endforelse
</section>
</div>

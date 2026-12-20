<div class="min-w-0 space-y-6">
@include('livewire.pages.money.nav')
<h1 class="text-2xl font-bold">{{ $account->displayName() }}</h1>

<section class="rounded-card border border-border bg-surface p-4 sm:p-6">
    <p class="text-xs text-text-secondary">{{ __('money.current_balance') }}</p>
    <x-money-account-amount class="text-xl font-bold"
        :amount="$balance['balance_currency']" :currency="$account->currency_code"
        :base-amount="$balance['balance_base']" :base-currency="$balance['base_currency_code']" />
    @if ($balance['balance_currency'] === null)
        <p class="text-xs text-warning">{{ __('money.native_unavailable') }}</p>
    @endif
</section>

<x-money-daily-summary :summaries="[$dailySummary]" :selected-date="$selectedDate" :today="$today" />

<section class="rounded-card border border-border bg-surface overflow-hidden">
<div class="px-4 py-3 border-b border-border bg-surface-soft/50">
    <h2 class="font-bold text-sm text-text-primary">{{ __('money.movements') }}</h2>
</div>
<div class="divide-y divide-border">
@php
    $foreignAccount = $account->currency_code !== $balance['base_currency_code'];
@endphp
@forelse($movements as $movement)
    <div wire:key="account-movement-{{ $movement->id }}" x-data="{ expanded: false }" class="money-list-row px-4 py-2.5">
        <div class="merchant-row">
            <div class="min-w-0">
                <p class="font-semibold text-text-primary">{{ $movement->description ?: __('money.movement') }}</p>
                <p class="text-xs text-text-secondary mt-0.5">
                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $movement->posting_date }}</bdi>
                    @if(isset($sourceLinks[$movement->id])) &middot; <a class="touch-action text-primary hover:underline" href="{{ $sourceLinks[$movement->id] }}">{{ __('money.source') }}</a>@endif
                </p>
            </div>
            <div class="merchant-row-end">
                <div class="min-w-0 text-end">
                    <x-money-movement-amount :movement="$movement" :base-currency="$balance['base_currency_code']" />
                    <p class="mt-1 text-xs text-text-secondary">{{ $foreignAccount ? __('money.running_base') : __('money.running_balance') }}
                        <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($movement->running_base ?? __('money.unavailable')) }} {{ $balance['base_currency_code'] }}</bdi>
                    </p>
                    @if ($foreignAccount)
                        @php
                            $runningCurrency = $movement->running_base !== null && $movement->unknown_currency_lines == 0
                                ? $movement->known_running_currency : null;
                        @endphp
                        <p id="movement-details-{{ $movement->id }}" x-show="expanded" x-cloak class="mt-1 text-xs text-text-secondary lg:block!">
                            {{ __('money.running_currency') }}
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($runningCurrency ?? __('money.unavailable')) }} {{ $account->currency_code }}</bdi>
                        </p>
                    @endif
                </div>
                @if ($foreignAccount)
                    <x-row-details-toggle labelled class="lg:hidden!" details-id="movement-details-{{ $movement->id }}" />
                @endif
            </div>
        </div>
    </div>
@empty
    <p class="p-6 text-center text-sm text-text-secondary">{{ __('money.empty') }}</p>
@endforelse
</div>
@if ($movements->count() > 0 || $movements->currentPage() > 1)
    <div class="p-4 border-t border-border"><x-table-pagination :paginator="$movements" /></div>
@endif
</section>
</div>

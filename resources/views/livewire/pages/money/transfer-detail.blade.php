<div class="min-w-0 space-y-4 wrap-anywhere">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="min-w-0 text-xl font-bold">
            {{ __('check_transfer.transfer') }}
            <bdi dir="ltr" class="tabular-nums">{{ $transfer->transfer_number }}</bdi>
        </h1>
        @include('livewire.pages.money.check-transfer-back', ['register' => 'transfers', 'canView' => true])
    </div>
    <x-card class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <div role="status">
                <x-badge :variant="$transfer->is_reversed ? 'danger' : 'success'">
                    <bdi>{{ __('money.'.($transfer->is_reversed ? 'reversed' : 'posted')) }}</bdi>
                </x-badge>
            </div>
            <p>{{ __('money.date') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $transfer->transfer_date->toDateString() }}</bdi></p>
        </div>
        @if ($transfer->is_reversed)
            <p class="text-sm font-semibold">
                {{ __('check_transfer.reversal_date') }}
                <bdi dir="ltr" class="font-mono tabular-nums">{{ $transfer->reversal_date?->toDateString() }}</bdi>
            </p>
            @if ($canReverse && filled($transfer->reversal_reason))
                <div class="text-sm">
                    <p class="font-semibold">{{ __('check_transfer.reversal_reason') }}</p>
                    <p dir="auto" class="whitespace-pre-line">{{ $transfer->reversal_reason }}</p>
                </div>
            @endif
        @endif
        <div class="grid gap-4 border-y border-border py-4 sm:grid-cols-2">
            @foreach (['from', 'to'] as $side)
                @php($code = $transfer->{$side.'_currency_code'})
                <section class="min-w-0 space-y-1">
                    <h2 class="text-lg font-semibold">
                        <span class="block text-sm font-medium text-text-secondary">{{ __('money.'.$side.'_account') }}</span>
                        @include('livewire.pages.money.check-transfer-account-name', ['snapshot' => $transfer->{$side.'_account_snapshot'}])
                    </h2>
                    <p class="text-sm text-text-secondary">{{ __('money.'.$side.'_amount') }}</p>
                    <p class="text-2xl font-bold sm:text-3xl">
                        <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($transfer->{$side.'_amount'}) }} {{ $code }}</bdi>
                    </p>
                    @if ($code !== $transfer->base_currency_code)
                        <p class="text-sm text-text-secondary">
                            {{ __('money.rate') }}
                            <bdi dir="ltr" class="font-mono tabular-nums">1 {{ $code }} = {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($transfer->{$side.'_exchange_rate'}) }} {{ $transfer->base_currency_code }}</bdi>
                        </p>
                    @endif
                </section>
            @endforeach
        </div>
        @if ($canViewFx && $transfer->from_currency_code !== $transfer->to_currency_code)
            <p class="text-sm">
                {{ __('money.realized_fx') }}
                <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($transfer->fx_gain_loss_base) }} {{ $transfer->base_currency_code }}</bdi>
            </p>
        @endif
        @if (filled($transfer->notes))<p dir="auto" class="whitespace-pre-line">{{ $transfer->notes }}</p>@endif
    </x-card>
    @if ($canReverse && ! $transfer->is_reversed)
        <x-secondary-button wire:click="openReversalReview" wire:loading.attr="disabled">{{ __('money.reverse_transfer') }}</x-secondary-button>
        <span wire:loading wire:target="openReversalReview" role="status" class="text-sm text-primary">{{ __('refinement.working') }}</span>
    @endif
    <x-standalone-reversal-review />
</div>

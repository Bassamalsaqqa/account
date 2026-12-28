<div class="min-w-0 space-y-3">
    @include('livewire.pages.money.nav')
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-bold">{{ __('money.transfers') }}</h1>
        @if ($canCreate)
            <a class="touch-action bg-primary text-sm font-semibold text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary"
               href="{{ route('money.transfers.create', $registerQuery ?? []) }}">{{ __('money.new_transfer') }}</a>
        @endif
    </div>
    <x-text-input type="search" wire:model.live.debounce.300ms="search" class="w-full min-w-0" dir="auto"
        :aria-label="__('check_transfer.find_transfer')" :placeholder="__('check_transfer.find_transfer')" />
    <p wire:loading.delay wire:target="search,perPage,gotoPage" role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>
    <div class="overflow-hidden rounded-card border border-border bg-surface">
        <ul class="divide-y divide-border">
            @forelse ($transfers as $transfer)
                <li wire:key="transfer-{{ $transfer->public_id }}" id="money-{{ $transfer->public_id }}" tabindex="-1" class="scroll-mt-24">
                    <x-money-list-row :href="route('money.transfers.show', ['publicId' => $transfer->public_id] + ($registerQuery ?? []))" :number="$transfer->transfer_number">
                        <x-slot:status>
                            <x-badge :variant="$transfer->is_reversed ? 'danger' : 'success'">
                                <bdi>{{ __('money.'.($transfer->is_reversed ? 'reversed' : 'posted')) }}</bdi>
                            </x-badge>
                        </x-slot:status>
                        <x-slot:subtitle>
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ $transfer->transfer_date->toDateString() }}</bdi>
                        </x-slot:subtitle>
                        <x-slot:amount>
                            <div class="grid gap-x-5 gap-y-1.5 sm:grid-cols-2">
                                @foreach (['from', 'to'] as $side)
                                    <div class="min-w-0">
                                        <div class="text-sm font-medium text-text-secondary">
                                            {{ __('money.'.$side.'_account') }}
                                            @include('livewire.pages.money.check-transfer-account-name', ['snapshot' => $transfer->{$side.'_account_snapshot'} ?? null])
                                        </div>
                                        <span class="sr-only">{{ __('money.'.$side.'_amount') }}</span>
                                        <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($transfer->{$side.'_amount'}) }} {{ $transfer->{$side.'_currency_code'} }}</bdi>
                                    </div>
                                @endforeach
                            </div>
                        </x-slot:amount>
                    </x-money-list-row>
                </li>
            @empty
                <li class="px-4 py-8 text-center text-sm text-text-secondary">{{ filled($search ?? '') ? __('check_transfer.no_matches') : __('money.empty') }}</li>
            @endforelse
        </ul>
        @if ($transfers->count() > 0 || $transfers->currentPage() > 1)
            <div class="border-t border-border p-4"><x-table-pagination :paginator="$transfers" /></div>
        @endif
    </div>
</div>

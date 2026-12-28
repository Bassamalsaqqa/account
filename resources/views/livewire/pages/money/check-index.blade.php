<div class="min-w-0 space-y-3">
    @include('livewire.pages.money.nav')
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-bold">{{ __('money.checks') }}</h1>
        <div class="flex flex-wrap gap-2">
            @if ($canIncoming)
                <a class="touch-action bg-primary text-sm font-semibold text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary"
                   href="{{ route('money.checks.create', ['direction' => 'incoming'] + ($registerQuery ?? [])) }}">{{ __('money.receive_check') }}</a>
            @endif
            @if ($canOutgoing)
                <a class="touch-action border text-sm font-semibold focus-visible:ring-2 focus-visible:ring-primary {{ $canIncoming ? 'border-border-control bg-surface text-primary hover:bg-surface-soft' : 'border-primary bg-primary text-white hover:bg-primary-hover' }}"
                   href="{{ route('money.checks.create', ['direction' => 'outgoing'] + ($registerQuery ?? [])) }}">{{ __('money.issue_check') }}</a>
            @endif
        </div>
    </div>
    @php($activeCount = count(array_filter([$direction, $status, $dateFrom, $dateTo], filled(...))))
    @php($filtered = $activeCount > 0 || filled($search) || filled($attention))
    <x-refinement-filters :active-count="$activeCount">
        <x-slot:search>
            <x-text-input type="search" wire:model.live.debounce.300ms="search" class="w-full min-w-0" dir="auto"
                :aria-label="__('check_transfer.find_check')" :placeholder="__('check_transfer.find_check')" />
        </x-slot:search>
        <x-slot:statuses>
            <div role="group" aria-label="{{ __('money.quick_filters') }}" class="flex gap-2">
                @foreach (['open', 'today', 'overdue', 'next_7_days'] as $filter)
                    @php($active = $attention === $filter)
                    <button type="button" wire:click="setAttention('{{ $active ? '' : $filter }}')" wire:loading.attr="disabled"
                        aria-pressed="{{ $active ? 'true' : 'false' }}"
                        class="touch-action shrink-0 gap-1.5 border text-sm font-medium focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary {{ $active ? 'border-primary bg-primary text-white' : 'border-border-control bg-surface text-text-primary hover:bg-surface-soft' }}">
                        {{ __('money.'.$filter) }}
                        @isset($attentionCounts[$filter])
                            <bdi dir="ltr" class="font-mono font-bold tabular-nums">{{ $attentionCounts[$filter] }}</bdi>
                        @endisset
                    </button>
                @endforeach
            </div>
        </x-slot:statuses>
        <label class="grid min-w-0 gap-1 text-sm font-medium">
            {{ __('money.direction') }}
            <x-select-input wire:model.live="direction" class="w-full min-w-0">
                <option value="">{{ __('money.all') }}</option>
                <option value="incoming">{{ __('money.incoming') }}</option>
                @if ($canViewOutgoing)<option value="outgoing">{{ __('money.outgoing') }}</option>@endif
            </x-select-input>
        </label>
        <label class="grid min-w-0 gap-1 text-sm font-medium">
            {{ __('money.status') }}
            <x-select-input wire:model.live="status" class="w-full min-w-0">
                <option value="">{{ __('money.all') }}</option>
                @foreach (['due', 'received', 'deposited', 'issued', 'cleared', 'returned', 'cancelled'] as $state)
                    <option value="{{ $state }}">{{ __('money.'.$state) }}</option>
                @endforeach
            </x-select-input>
        </label>
        @foreach (['dateFrom' => 'due_from', 'dateTo' => 'due_to'] as $field => $label)
            <div class="min-w-0 space-y-1 text-sm font-medium">
                <label for="filter-{{ $field }}">{{ __('check_transfer.'.$label) }}</label>
                <x-text-input type="date" dir="ltr" wire:model.live="{{ $field }}" id="filter-{{ $field }}" class="w-full min-w-0 font-mono tabular-nums"
                    :aria-invalid="$errors->has($field) ? 'true' : null" :aria-describedby="$errors->has($field) ? $field.'-error' : null" />
                <x-input-error :id="$field.'-error'" :messages="$errors->get($field)" />
            </div>
        @endforeach
    </x-refinement-filters>
    @if ($filtered)
        <x-secondary-button wire:loading.attr="disabled" wire:click="resetFilters">{{ __('money.reset_filters') }}</x-secondary-button>
    @endif
    <p wire:loading.delay role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>
    <div class="overflow-hidden rounded-card border border-border bg-surface">
        <ul class="divide-y divide-border">
            @forelse ($checks as $check)
                <li wire:key="check-{{ $check->public_id }}" id="money-{{ $check->public_id }}" tabindex="-1" class="scroll-mt-24">
                    <x-money-list-row :href="route('money.checks.show', ['publicId' => $check->public_id] + ($registerQuery ?? []))" :number="$check->check_number">
                        <x-slot:status>
                            @include('livewire.pages.money.check-status')
                            <bdi class="font-semibold text-text-primary">{{ $check->partyDisplayName() }}</bdi>
                        </x-slot:status>
                        <x-slot:subtitle>
                            <span class="text-sm">{{ __('money.due_date') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $check->due_date->toDateString() }}</bdi></span>
                        </x-slot:subtitle>
                        <x-slot:amount>
                            <span class="block text-sm font-medium text-text-secondary">{{ __('money.'.$check->direction) }}</span>
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($check->amount) }} {{ $check->currency_code }}</bdi>
                        </x-slot:amount>
                    </x-money-list-row>
                </li>
            @empty
                <li class="px-4 py-8 text-center text-sm text-text-secondary">{{ $filtered ? __('check_transfer.no_matches') : __('money.empty') }}</li>
            @endforelse
        </ul>
        @if ($checks->count() > 0 || $checks->currentPage() > 1)
            <div class="border-t border-border p-4"><x-table-pagination :paginator="$checks" /></div>
        @endif
    </div>
</div>

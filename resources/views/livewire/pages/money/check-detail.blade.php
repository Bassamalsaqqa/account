<div class="min-w-0 space-y-4 wrap-anywhere">
    @php($incoming = $check->direction === 'incoming')
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="min-w-0 text-xl font-bold">
            {{ __('money.'.$check->direction) }}
            <bdi dir="ltr" class="font-mono tabular-nums">{{ $check->check_number }}</bdi>
        </h1>
        @include('livewire.pages.money.check-transfer-back', ['register' => 'checks', 'canView' => true])
    </div>
    <x-card class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-lg font-semibold">
                {{ __('check_transfer.'.$check->direction.'_from_to') }}
                <bdi>{{ $check->partyDisplayName() }}</bdi>
            </p>
            <div role="status">
                @include('livewire.pages.money.check-status')
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-2xl font-bold sm:text-3xl">
                <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($check->amount) }} {{ $check->currency_code }}</bdi>
            </p>
            <p class="text-sm font-semibold">{{ __('money.due_date') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $check->due_date->toDateString() }}</bdi></p>
        </div>
        <dl class="grid gap-3 border-t border-border pt-3 text-sm sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <dt class="text-text-secondary">{{ __('money.bank_name') }}</dt>
                <dd class="font-semibold"><bdi>{{ $check->bank_name }}</bdi></dd>
            </div>
            @if (! $incoming && $canViewBank)
                <div>
                    <dt class="text-text-secondary">{{ __('money.drawn_bank') }}</dt>
                    <dd class="font-semibold">@include('livewire.pages.money.check-transfer-account-name', ['snapshot' => $check->bank_snapshot])</dd>
                </div>
            @elseif ($depositAccount)
                <div>
                    <dt class="text-text-secondary">{{ __('check_transfer.deposit_account') }}</dt>
                    <dd class="font-semibold"><bdi>{{ $depositAccount->displayName() }}</bdi></dd>
                </div>
            @endif
            @if (filled($check->drawer))
                <div>
                    <dt class="text-text-secondary">{{ __('money.drawer') }}</dt>
                    <dd class="font-semibold"><bdi>{{ $check->drawer }}</bdi></dd>
                </div>
            @endif
            <div>
                <dt class="text-text-secondary">{{ __('check_transfer.'.$check->direction.'_date') }}</dt>
                <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ $check->received_issued_date->toDateString() }}</bdi></dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('check_transfer.source') }}</dt>
                <dd class="font-semibold">
                    @if ($sourceUrl)
                        <a href="{{ $sourceUrl }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:ring-2 focus-visible:ring-primary lg:min-h-9">{{ __('check_transfer.'.$sourceType) }}</a>
                    @else
                        {{ __('check_transfer.'.$sourceType) }}
                    @endif
                </dd>
            </div>
        </dl>
        @if (filled($check->notes))<p dir="auto" class="whitespace-pre-line">{{ $check->notes }}</p>@endif
    </x-card>
    <div data-entry-form class="space-y-3">
        <x-form-attention />
        @if ($canDeposit || $canClear || $canUndo)
            <section wire:key="actions-{{ $check->status }}" class="space-y-3 rounded-card border border-border bg-surface p-4">
                <h2 class="text-lg font-bold">{{ __('check_transfer.change_status') }}</h2>
                @if ($canDeposit || $canClear)
                    <p class="text-sm text-text-secondary">
                        {{ $canDeposit ? __('check_transfer.deposit_help') : __('check_transfer.clear_'.$check->direction) }}
                    </p>
                @endif
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @include('livewire.pages.money.check-transfer-input', ['field' => 'eventDate', 'label' => __('money.date'), 'type' => 'date'])
                    @if ($canDeposit)
                        <div class="min-w-0 space-y-1 text-sm">
                            <label for="deposit-bank" class="block font-semibold">{{ __('money.settlement_bank') }}</label>
                            <x-select-input id="deposit-bank" wire:model="bankId" class="w-full min-w-0"
                                :aria-invalid="$errors->has('bankId') ? 'true' : null" :aria-describedby="$errors->has('bankId') ? 'deposit-bank-error' : null">
                                <option value="">{{ __('money.select_account') }}</option>
                                @foreach ($banks as $bank)
                                    <option value="{{ $bank->id }}">{{ $bank->displayName() }} · &#x2066;{{ $bank->currency_code }}&#x2069;</option>
                                @endforeach
                            </x-select-input>
                            @if ($banks->isEmpty())<p role="status" class="text-text-secondary">{{ __('check_transfer.no_bank') }}</p>@endif
                            <x-input-error id="deposit-bank-error" :messages="$errors->get('bankId')" />
                        </div>
                    @elseif ($canClear && $check->currency_code !== $check->base_currency_code)
                        @include('livewire.pages.money.check-transfer-input', [
                            'field' => 'rate', 'label' => __('money.clearing_rate'), 'decimal' => true,
                            'unit' => $check->base_currency_code.' / 1 '.$check->currency_code, 'required' => false,
                        ])
                    @endif
                    @include('livewire.pages.money.check-transfer-input', ['field' => 'notes', 'label' => __('check_transfer.notes'), 'limit' => 2000, 'required' => false])
                </div>
                @if ($canDeposit)
                    <x-primary-button type="button" wire:click="recordTransition('deposit')" wire:confirm="{{ __('check_transfer.deposit_confirm') }}"
                        wire:loading.attr="disabled" class="w-full sm:w-auto">{{ __('money.deposit') }}</x-primary-button>
                @elseif ($canClear)
                    <x-primary-button type="button" wire:click="recordTransition('clear')" wire:confirm="{{ __('money.clear_confirm') }}"
                        wire:loading.attr="disabled" class="w-full sm:w-auto">{{ __('check_transfer.settle_'.$check->direction) }}</x-primary-button>
                @endif
                @if ($canUndo)
                    <details class="border-t border-border pt-2">
                        <summary class="cursor-pointer rounded-control py-2 text-sm font-semibold text-danger focus-visible:ring-2 focus-visible:ring-primary">
                            {{ $check->status === 'cleared' ? __('money.return') : __('check_transfer.other_actions') }}
                        </summary>
                        <p class="mb-3 text-sm">{{ $check->status === 'cleared' ? __('check_transfer.undo_cleared') : __('check_transfer.undo') }}</p>
                        <div class="flex flex-wrap gap-3">
                            <x-danger-button type="button" wire:click="recordTransition('return')"
                                wire:confirm="{{ $check->status === 'cleared' ? __('check_transfer.return_cleared_confirm') : __('check_transfer.return_confirm') }}"
                                wire:loading.attr="disabled">{{ __('money.return') }}</x-danger-button>
                            @if ($check->status !== 'cleared')
                                <x-danger-button type="button" wire:click="recordTransition('cancel')" wire:confirm="{{ __('check_transfer.cancel_confirm') }}"
                                    wire:loading.attr="disabled">{{ __('money.cancel') }}</x-danger-button>
                            @endif
                        </div>
                    </details>
                @endif
                <p wire:loading wire:target="recordTransition" role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
            </section>
        @endif
    </div>
    <section class="rounded-card border border-border bg-surface p-4">
        <h2 class="mb-2 text-lg font-bold">{{ __('money.history') }}</h2>
        <ol class="divide-y divide-border">
            @foreach ($events as $event)
                <li class="flex flex-wrap items-baseline gap-x-4 gap-y-1 py-2 text-sm">
                    <bdi class="font-semibold">{{ __(! $incoming && $event->to_status === 'cleared' ? 'check_transfer.outgoing_cleared' : 'money.'.$event->to_status) }}</bdi>
                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $event->event_date->toDateString() }}</bdi>
                    @if ($canViewFx && $event->fx_gain_loss_base !== null)
                        <span>{{ __('money.realized_fx') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($event->fx_gain_loss_base) }} {{ $check->base_currency_code }}</bdi></span>
                    @endif
                </li>
            @endforeach
        </ol>
    </section>
</div>

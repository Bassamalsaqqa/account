<div class="min-w-0 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-bold">{{ __('money.new_transfer') }}</h1>
        @include('livewire.pages.money.check-transfer-back', ['register' => 'transfers'])
    </div>
    @if ($transferRecorded)
        <x-card>
            <p role="status" class="font-semibold text-success">{{ __('check_transfer.recorded') }}</p>
            <a href="{{ route('money.transfers.create') }}" class="touch-action mt-3 border border-border-control text-primary">{{ __('money.new_transfer') }}</a>
        </x-card>
    @elseif ($accounts->count() < 2 && $fromId === null && $toId === null)
        <x-card><p role="status">{{ __('check_transfer.need_accounts') }}</p></x-card>
    @else
        <form data-entry-form wire:submit="save" wire:confirm="{{ __('check_transfer.confirm_transfer') }}" novalidate
              class="space-y-4 rounded-card bg-surface p-4 sm:p-5">
            <x-form-attention />
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['from', 'to'] as $side)
                    @php($accountField = $side.'Id')
                    <div class="min-w-0 space-y-1 text-sm">
                        <label for="transfer-{{ $side }}" class="block font-semibold">{{ __('money.'.$side.'_account') }}</label>
                        <x-select-input id="transfer-{{ $side }}" wire:model.live="{{ $accountField }}" required class="w-full min-w-0"
                            :aria-invalid="$errors->has($accountField) ? 'true' : null"
                            :aria-describedby="$errors->has($accountField) ? $accountField.'-error' : null">
                            <option value="">{{ __('money.select_account') }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @disabled($side === 'to' && $account->id === $fromId)>{{ $account->displayName() }} · &#x2066;{{ $account->currency_code }}&#x2069;</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error :id="$accountField.'-error'" :messages="$errors->get($accountField)" />
                    </div>
                @endforeach
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['from' => $fromCurrency, 'to' => $toCurrency] as $side => $code)
                    @continue(!$code || ($side === 'from' ? ! $fromId : ! $toId || $sameCurrency))
                    @php($cleared = $side === 'from' ? $fromCleared && blank($fromAmount) : $toCleared && blank($toAmount))
                    <div wire:key="transfer-{{ $side }}-{{ $code }}" class="min-w-0 space-y-3">
                        @include('livewire.pages.money.check-transfer-input', [
                            'field' => $side.'Amount', 'label' => $sameCurrency ? __('check_transfer.shared_amount') : __('money.'.$side.'_amount'),
                            'decimal' => true, 'unit' => $code,
                        ])
                        @if ($sameCurrency && ($fromCleared || $toCleared))
                            <p role="status" class="text-sm text-text-secondary">{{ __('check_transfer.shared_change') }}</p>
                        @else
                            <x-payment-currency-notice :cleared="$cleared" :currency="$code" />
                        @endif
                        @if ($code !== $baseCurrency)
                            @include('livewire.pages.money.check-transfer-input', [
                                'field' => $side.'Rate', 'label' => __('money.rate'), 'decimal' => true,
                                'unit' => $baseCurrency.' / 1 '.$code,
                            ])
                            @if (($side === 'from' ? filled($fromAmount) && blank($fromRate) : filled($toAmount) && blank($toRate)))
                                <p role="status" class="text-sm text-text-secondary">{{ __('check_transfer.new_rate') }}</p>
                            @endif
                        @endif
                    </div>
                @endforeach
            </div>
            <p class="text-sm text-text-secondary">{{ __('check_transfer.fees') }}</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @include('livewire.pages.money.check-transfer-input', ['field' => 'date', 'label' => __('money.date'), 'type' => 'date'])
                @include('livewire.pages.money.check-transfer-input', ['field' => 'notes', 'label' => __('money.notes'), 'limit' => 2000, 'required' => false])
            </div>
            <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface py-3 lg:static">
                <span wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</span>
                <x-primary-button type="submit" wire:loading.attr="disabled" class="w-full sm:w-auto">{{ __('check_transfer.record_transfer') }}</x-primary-button>
            </div>
        </form>
    @endif
</div>

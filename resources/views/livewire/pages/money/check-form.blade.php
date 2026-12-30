<div class="min-w-0 space-y-4">
    @php($incoming = $direction === 'incoming')
    @php($action = __('money.'.($incoming ? 'receive_check' : 'issue_check')))
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-2xl font-bold">{{ $action }}</h1>
        @include('livewire.pages.money.check-transfer-back', ['register' => 'checks'])
    </div>
    @if ($checkRecorded)
        <x-card>
            <p role="status" class="font-semibold text-success">{{ __('money.check_recorded') }}</p>
            <a href="{{ route('money.checks.create', ['direction' => $direction]) }}"
               class="touch-action mt-3 border border-border-control text-primary hover:bg-surface-soft">{{ __('money.record_another_check') }}</a>
        </x-card>
    @else
        <form data-entry-form wire:submit="save" wire:confirm="{{ __('check_transfer.confirm_'.$direction) }}" novalidate
              class="space-y-4 rounded-card bg-surface p-4 sm:p-5">
            <x-form-attention />
            @if ($recordedCheckUrl !== null)
                <a href="{{ $recordedCheckUrl }}" class="touch-action font-semibold text-primary underline">{{ __('money.view_recorded_check') }}</a>
            @elseif ($errors->has('checkRetryConflict'))
                <p class="text-sm text-danger">{{ __('money.check_retry_verify_before_resubmitting') }}</p>
            @endif
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div class="min-w-0 space-y-1 text-sm">
                    <label for="check-party" class="block font-semibold">{{ __('check_transfer.'.$direction.'_party') }}</label>
                    <x-select-input id="check-party" wire:model.live="partyId" required class="w-full min-w-0"
                        :aria-invalid="$errors->has('partyId') ? 'true' : null" :aria-describedby="$errors->has('partyId') ? 'check-party-error' : null">
                        <option value="">{{ __('money.select_party') }}</option>
                        @foreach ($parties as $party)
                            <option value="{{ $party->id }}">{{ $party->displayName() }}</option>
                        @endforeach
                    </x-select-input>
                    <x-input-error id="check-party-error" :messages="$errors->get('partyId')" />
                </div>
                <div class="min-w-0 space-y-1 text-sm">
                    <label for="check-currency" class="block font-semibold">{{ __('money.currency') }}</label>
                    <x-select-input id="check-currency" wire:model.live="currency" required dir="ltr" class="w-full min-w-0 font-mono tabular-nums">
                        @foreach ($currencies as $code)
                            <option value="{{ $code }}">{{ $code }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div wire:key="check-amount-{{ $currency }}" class="min-w-0">
                    @include('livewire.pages.money.check-transfer-input', ['field' => 'amount', 'label' => __('money.amount'), 'decimal' => true, 'unit' => $currency])
                    <x-payment-currency-notice :cleared="$amountClearedForCurrency && blank($amount)" :currency="$currency" />
                </div>
                @if ($currency !== $baseCurrency)
                    <div wire:key="check-rate-{{ $currency }}" class="min-w-0">
                        @include('livewire.pages.money.check-transfer-input', ['field' => 'rate', 'label' => __('money.rate'), 'decimal' => true, 'unit' => $baseCurrency.' / 1 '.$currency])
                    </div>
                @endif
                @if (! $incoming)
                    <div wire:key="check-bank-{{ $currency }}" class="min-w-0 space-y-1 text-sm">
                        <label for="check-bank" class="block font-semibold">{{ __('money.drawn_bank') }}</label>
                        <x-select-input id="check-bank" wire:model="bankId" required class="w-full min-w-0"
                            :aria-invalid="$errors->has('bankId') ? 'true' : null" :aria-describedby="$errors->has('bankId') ? 'check-bank-error' : null">
                            <option value="">{{ __('money.select_account') }}</option>
                            @foreach ($banks as $bank)
                                <option value="{{ $bank->id }}">{{ $bank->displayName() }} · &#x2066;{{ $bank->currency_code }}&#x2069;</option>
                            @endforeach
                        </x-select-input>
                        @if ($banks->isEmpty())<p role="status" class="text-text-secondary">{{ __('check_transfer.no_bank') }}</p>@endif
                        <x-input-error id="check-bank-error" :messages="$errors->get('bankId')" />
                    </div>
                @endif
                @include('livewire.pages.money.check-transfer-input', ['field' => 'number', 'label' => __('money.check_number')])
                @include('livewire.pages.money.check-transfer-input', ['field' => 'bankName', 'label' => __('money.bank_name')])
                @include('livewire.pages.money.check-transfer-input', ['field' => 'date', 'label' => __('check_transfer.'.$direction.'_date'), 'type' => 'date'])
                @include('livewire.pages.money.check-transfer-input', ['field' => 'dueDate', 'label' => __('money.due_date'), 'type' => 'date'])
            </div>
            @if ($detailsClearedForCurrency)
                <p role="status" class="text-sm text-text-secondary">{{ __('check_transfer.reset_'.$direction) }}</p>
            @endif
            @if ($partyId !== null)
                <section class="space-y-2 border-t border-border pt-4">
                    <h2 class="text-lg font-bold">{{ __('check_transfer.documents') }}</h2>
                    @if ($targets === [])
                        <p role="status" class="text-sm text-text-secondary">{{ __('check_transfer.no_documents') }}</p>
                    @else
                        <p class="text-sm text-text-secondary">{{ __('check_transfer.apply_help') }}</p>
                    @endif
                    @foreach ($targets as $target)
                        @php($sameCurrency = $target['currency'] === $currency)
                        <div class="grid items-start gap-3 border-b border-border py-3 {{ $sameCurrency ? 'sm:grid-cols-2' : 'md:grid-cols-3' }}"
                             wire:key="target-{{ $target['id'] }}-{{ $currency }}">
                            <div class="min-w-0 wrap-anywhere">
                                <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ $target['number'] }}</bdi>
                                <p class="text-sm text-text-secondary">
                                    {{ __('check_transfer.document_due') }}
                                    <bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($target['outstanding']) }} {{ $target['currency'] }}</bdi>
                                </p>
                            </div>
                            @foreach ($sameCurrency ? ['document'] : ['document', 'payment'] as $part)
                                @include('livewire.pages.money.check-transfer-input', [
                                    'field' => 'allocations.'.$target['id'].'.'.$part, 'controlId' => 'check-allocation-'.$target['id'].'-'.$part,
                                    'label' => $part === 'document' ? __('money.apply_document') : __('money.use_payment'),
                                    'decimal' => true, 'unit' => $part === 'document' ? $target['currency'] : $currency, 'required' => false,
                                ])
                            @endforeach
                        </div>
                    @endforeach
                </section>
            @endif
            <details @if(filled($drawer) || filled($notes) || $errors->hasAny(['drawer', 'notes'])) open @endif>
                <summary class="cursor-pointer rounded-control py-2 text-sm font-semibold text-primary focus-visible:ring-2 focus-visible:ring-primary">{{ __('check_transfer.extra') }}</summary>
                <div class="grid gap-4 pt-2 sm:grid-cols-2">
                    @include('livewire.pages.money.check-transfer-input', ['field' => 'drawer', 'label' => __('money.drawer'), 'required' => false])
                    @include('livewire.pages.money.check-transfer-input', ['field' => 'notes', 'label' => __('money.notes'), 'limit' => 2000, 'required' => false])
                </div>
            </details>
            <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface py-3 lg:static">
                <span wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</span>
                <x-primary-button type="submit" wire:loading.attr="disabled" class="w-full sm:w-auto">{{ $action }}</x-primary-button>
            </div>
        </form>
    @endif
</div>

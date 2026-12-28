@if ($canReceive && ! $showPreview)
    @php
        $paymentCurrency = $this->settlementPaymentCurrency();
        $company = app(\App\Support\Tenancy\CompanyContext::class)->company();
        $isBasePayment = $paymentCurrency === $company->base_currency_code;
        $isSameCurrency = $paymentCurrency === $currency_code;
        $excess = $documentTotalsValid ? app(\App\Services\Sales\ImmediateSettlementPreview::class)
            ->cashExcess($previewGrandTotal, $currency_code, $settlement, $paymentCurrency) : null;
        $showCreditHelp = $isSameCurrency && ($settlement['mode'] ?? null) === 'full' && ($settlement['payment_method'] ?? null) !== 'cash';
        $paymentError = static fn (string $field) => $errors->first('settlement.'.$field)
            ?: ($prospectiveBalanceErrorField === $field ? $prospectiveBalanceError : null);
    @endphp
    <fieldset class="@container min-w-0 space-y-3 border-t border-border pt-2" :disabled="saving || documentBusy">
        <legend class="px-1 text-base font-bold text-text-primary">{{ __('fin1.title') }}</legend>
        <div class="grid gap-1.5 @[17rem]:grid-cols-3">
            @foreach (['unpaid', 'full', 'partial'] as $mode)
                <label for="settlement-mode-{{ $mode }}" class="flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-control px-1.5 py-1 text-sm font-semibold hover:bg-surface-soft has-checked:bg-primary-50 has-checked:text-primary">
                    <input id="settlement-mode-{{ $mode }}" type="radio" wire:model.live="settlement.mode" value="{{ $mode }}" name="settlement-mode" class="shrink-0 accent-primary" />
                    <span>{{ __('fin1.mode_'.$mode) }}</span>
                </label>
            @endforeach
        </div>
        @error('settlement.mode') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
        @if (($settlement['mode'] ?? 'unpaid') !== 'unpaid')
            @if ($errors->has('settlement.*'))
                <p class="text-sm text-danger">
                    {{ __('fin1.correct_fields') }}
                    @if ($invoice?->isDraft()) {{ __('fin1.saved_draft') }} @endif
                </p>
            @endif
            <div class="grid gap-3 @sm:grid-cols-2">
                <div class="@sm:col-span-2">
                    <label for="settlement-amount" class="mb-1 block text-base font-bold">
                        {{ __('sales.invoice_received') }} <bdi dir="ltr">{{ $paymentCurrency }}</bdi> <span class="text-danger">*</span>
                    </label>
                    <input id="settlement-amount" type="text" inputmode="decimal" dir="ltr"
                           wire:model.live.debounce.300ms="settlement.amount"
                           @if ($paymentError('amount')) aria-invalid="true" aria-describedby="settlement-amount-error"
                           @elseif ($showCreditHelp) aria-describedby="settlement-credit-help" @endif
                           class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base font-mono font-bold tabular-nums text-start focus:ring-2 focus:ring-primary" />
                    @if ($paymentError('amount')) <p id="settlement-amount-error" role="status" class="mt-1 text-sm text-danger">{{ $paymentError('amount') }}</p> @endif
                    @if ($excess !== null)
                        <fieldset data-cash-excess class="mt-3 space-y-1">
                            <legend class="text-sm font-semibold">{{ __('sales.choose_excess') }}</legend>
                            @foreach (['change' => __('sales.give_change'), 'credit' => __('sales.keep_credit')] as $choice => $label)
                                <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-control px-2 text-sm font-medium hover:bg-surface-soft">
                                    <input type="radio" name="cash-excess" wire:model.live="cashExcess" value="{{ $choice }}" class="accent-primary" />
                                    <span class="flex-1">{{ $label }}</span>
                                    <bdi dir="ltr" x-bind:style="previewVisibility" class="text-base font-bold tabular-nums {{ $choice === 'change' ? 'text-success' : '' }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($excess) }} {{ $currency_code }}</bdi>
                                </label>
                            @endforeach
                            @error('cashExcess') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
                            @if ($cashExcess !== '')
                                <p role="status" class="text-sm text-text-secondary">
                                    {{ __('sales.record_receipt') }}
                                    <bdi dir="ltr" x-bind:style="previewVisibility" class="font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($cashExcess === 'change' ? $previewGrandTotal : $settlement['amount']) }} {{ $currency_code }}</bdi>
                                </p>
                            @endif
                        </fieldset>
                    @elseif ($showCreditHelp)
                        <p id="settlement-credit-help" class="mt-1 text-sm text-text-secondary">{{ __('sales.invoice_excess_credit') }}</p>
                    @endif
                </div>

                <div>
                    <label for="settlement-method" class="mb-1 block text-sm font-semibold">{{ __('fin1.payment_method') }}</label>
                    <select id="settlement-method" wire:model.live="settlement.payment_method" @error('settlement.payment_method') aria-invalid="true" aria-describedby="settlement-payment_method-error" @enderror class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary">
                        <option value="cash">{{ __('fin1.cash') }}</option>
                        <option value="bank_transfer">{{ __('fin1.bank_transfer') }}</option>
                        @if ($canReceiveCheck) <option value="check">{{ __('fin1.check') }}</option> @endif
                    </select>
                </div>
                @if (($settlement['payment_method'] ?? null) === 'check')
                    <div>
                        <label for="settlement-currency" class="mb-1 block text-sm font-semibold">{{ __('fin1.currency_code') }}</label>
                        <select id="settlement-currency" wire:model.live="settlement.currency_code" @error('settlement.currency_code') aria-invalid="true" aria-describedby="settlement-currency_code-error" @enderror class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary">
                            <option value="">{{ __('fin1.choose') }}</option>
                            @foreach ($currencies as $currency) <option value="{{ $currency->currency_code }}">{{ $currency->currency_code }}</option> @endforeach
                        </select>
                    </div>
                @else
                    <div>
                        <label for="settlement-account" class="mb-1 block text-sm font-semibold">{{ __('fin1.money_account_id') }}</label>
                        <select id="settlement-account" wire:model.live="settlement.money_account_id" @error('settlement.money_account_id') aria-invalid="true" aria-describedby="settlement-money_account_id-error" @enderror class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary">
                            <option value="">{{ __('fin1.choose') }}</option>
                            @foreach ($settlementAccounts as $account)
                                <option value="{{ $account->id }}">{{ app()->getLocale() === 'ar' ? ($account->name_ar ?: $account->name_en) : ($account->name_en ?: $account->name_ar) }} — {{ $account->currency_code }}</option>
                            @endforeach
                        </select>
                        @if ($settlementAccounts->isEmpty()) <p class="mt-1 text-sm text-text-secondary">{{ __('fin1.no_accounts') }}</p> @endif
                    </div>
                @endif

                <div>
                    <label for="settlement-payment_date" class="mb-1 block text-sm font-semibold">{{ __('fin1.payment_date') }}</label>
                    <input id="settlement-payment_date" type="date" dir="ltr"
                           wire:model="settlement.payment_date"
                           @if ($errors->has('settlement.payment_date')) aria-invalid="true" aria-describedby="settlement-payment_date-error settlement-date-help"
                           @else aria-describedby="settlement-date-help" @endif
                           class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary" />
                    <p id="settlement-date-help" class="mt-1 text-xs text-text-secondary">{{ __('fin1.date_help') }}</p>
                    @error('settlement.payment_date') <p id="settlement-payment_date-error" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                </div>

                @if (($settlement['mode'] ?? null) === 'partial' && ! $isSameCurrency)
                    <div>
                        <label for="settlement-invoice_amount" class="mb-1 block text-sm font-semibold">
                            {{ __('fin1.invoice_amount') }} ({{ $currency_code }}) <span class="text-danger">*</span>
                        </label>
                        <input id="settlement-invoice_amount" type="text" inputmode="decimal" dir="ltr"
                               wire:model.live.debounce.300ms="settlement.invoice_amount"
                               @if ($paymentError('invoice_amount')) aria-invalid="true" aria-describedby="settlement-invoice_amount-error" @endif
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums text-start focus:ring-2 focus:ring-primary" />
                        @if ($paymentError('invoice_amount')) <p id="settlement-invoice_amount-error" role="status" class="mt-1 text-sm text-danger">{{ $paymentError('invoice_amount') }}</p> @endif
                    </div>
                @endif

                @if (! $isBasePayment)
                    <div>
                        <label for="settlement-exchange_rate" class="mb-1 block text-sm font-semibold">
                            {{ __('fin1.exchange_rate') }} <span class="text-danger">*</span>
                        </label>
                        <input id="settlement-exchange_rate" type="text" inputmode="decimal" dir="ltr"
                               wire:model.live.debounce.300ms="settlement.exchange_rate"
                               @if ($paymentError('exchange_rate')) aria-invalid="true" aria-describedby="settlement-exchange_rate-error" @endif
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums text-start focus:ring-2 focus:ring-primary" />
                        @if ($paymentError('exchange_rate')) <p id="settlement-exchange_rate-error" role="status" class="mt-1 text-sm text-danger">{{ $paymentError('exchange_rate') }}</p> @endif
                    </div>
                @endif

                @if (! $isSameCurrency)
                    <div>
                        <label for="settlement-payment_currency_amount" class="mb-1 block text-sm font-semibold">
                            {{ __('fin1.payment_currency_amount') }} ({{ $paymentCurrency }}) <span class="text-danger">*</span>
                        </label>
                        <input id="settlement-payment_currency_amount" type="text" inputmode="decimal" dir="ltr"
                               wire:model.live.debounce.300ms="settlement.payment_currency_amount"
                               @if ($paymentError('payment_currency_amount')) aria-invalid="true" aria-describedby="settlement-payment_currency_amount-error" @endif
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums text-start focus:ring-2 focus:ring-primary" />
                        @if ($paymentError('payment_currency_amount')) <p id="settlement-payment_currency_amount-error" role="status" class="mt-1 text-sm text-danger">{{ $paymentError('payment_currency_amount') }}</p> @endif
                    </div>
                @endif

                @if (($settlement['payment_method'] ?? null) === 'check')
                    <div>
                        <label for="settlement-check_number" class="mb-1 block text-sm font-semibold">{{ __('fin1.check_number') }} <span class="text-danger">*</span></label>
                        <input id="settlement-check_number" type="text"
                               wire:model="settlement.check_number"
                               @error('settlement.check_number') aria-invalid="true" aria-describedby="settlement-check_number-error" @enderror
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary" />
                        @error('settlement.check_number') <p id="settlement-check_number-error" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="settlement-bank_name" class="mb-1 block text-sm font-semibold">{{ __('fin1.bank_name') }} <span class="text-danger">*</span></label>
                        <input id="settlement-bank_name" type="text"
                               wire:model="settlement.bank_name"
                               @error('settlement.bank_name') aria-invalid="true" aria-describedby="settlement-bank_name-error" @enderror
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary" />
                        @error('settlement.bank_name') <p id="settlement-bank_name-error" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="settlement-drawer" class="mb-1 block text-sm font-semibold">{{ __('fin1.drawer') }}</label>
                        <input id="settlement-drawer" type="text"
                               wire:model="settlement.drawer"
                               @error('settlement.drawer') aria-invalid="true" aria-describedby="settlement-drawer-error" @enderror
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary" />
                        @error('settlement.drawer') <p id="settlement-drawer-error" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="settlement-due_date" class="mb-1 block text-sm font-semibold">{{ __('fin1.due_date') }} <span class="text-danger">*</span></label>
                        <input id="settlement-due_date" type="date" dir="ltr"
                               wire:model="settlement.due_date"
                               @error('settlement.due_date') aria-invalid="true" aria-describedby="settlement-due_date-error" @enderror
                               class="min-h-11 lg:min-h-9.5 w-full rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:ring-2 focus:ring-primary" />
                        @error('settlement.due_date') <p id="settlement-due_date-error" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                @endif
            </div>

            @if (($settlement['mode'] ?? null) === 'partial')
                <div id="settlement-prospective-summary"
                     role="status"
                     aria-live="polite"
                     class="rounded-control bg-surface-soft p-3 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-medium text-text-secondary">
                            {{ __('fin1.outstanding_invoice_amount') }}
                        </span>
                        <span class="font-mono text-base font-bold tabular-nums wrap-anywhere text-text-primary" dir="ltr" x-bind:style="previewVisibility">
                            @if ($prospectiveRemainingBalance !== null)
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($prospectiveRemainingBalance) }} {{ $currency_code }}
                            @else
                                —
                            @endif
                        </span>
                    </div>
                </div>
            @endif
            @foreach (['payment_method', 'money_account_id', 'currency_code'] as $field)
                @error('settlement.'.$field) <p id="settlement-{{ $field }}-error" role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
            @endforeach
            @if (! $isBasePayment || ! $isSameCurrency)
                <p class="text-sm text-text-secondary">{{ __('fin1.fx_help') }}</p>
            @endif
        @endif
    </fieldset>
@endif

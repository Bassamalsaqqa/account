@php
    $prefix = $area.'-payment-'.$this->getId();
    $partyField = $partyType.'_id';
    $partyLabel = __($area === 'sales' ? 'sales.invoice_customer' : 'purchasing.vendor');
    $selectedParty = $partyId ? $parties->firstWhere('id', $partyId) : null;
    $partyName = $selectedParty?->displayName();
    $methods = ['cash' => __($area.'.cash'), 'bank_transfer' => __($area.'.bank_transfer')];
    $foreign = $currency_code !== $company->base_currency_code;
    $dateIssue = $errors->first('payment_date') ?: $paymentDateIssue;
@endphp

{{-- The save queue focuses the first invalid field after the controls are enabled again. --}}
@if ($errors->any())
    @php
        $inlineFields = [$partyField, 'amount', 'money_account_id', 'payment_method', 'payment_date', 'document_locale', 'reference_number', 'notes'];
        if ($foreign) $inlineFields[] = 'exchange_rate';
        if ($area === 'purchasing' || $canAllocate) {
            $inlineFields[] = 'allocations';
            if (! $simplePayment && $partyId && $money_account_id) {
                foreach ($allocations as $index => $row) {
                    $inlineFields[] = "allocations.$index.allocated_amount";
                    if ($row['document_currency_code'] !== $currency_code) $inlineFields[] = "allocations.$index.payment_currency_amount";
                }
            }
        }
    @endphp
    <x-form-attention :focus="false" :inline-fields="$inlineFields" />
@endif

{{-- A previous response can clear wire:dirty while a newer edit is still pending. --}}
<div class="space-y-2 sm:space-y-3"
     @if ($fromDocument)
         x-effect="previewCurrent = $wire.paymentPreviewInputs.every(([field, value]) => String($wire.$get(field) ?? '') === value)"
     @endif>
    <div class="entry-grid grid grid-cols-1 gap-2 sm:gap-3 {{ $fromDocument ? 'sm:grid-cols-2' : 'md:grid-cols-[1fr_1.25fr_1fr]' }}">
        @if ($fromDocument)
            <section class="col-span-full">
                <p data-payment-party class="text-base text-text-primary wrap-anywhere">
                    <span class="font-semibold">{{ $partyLabel }}:</span> <bdi>{{ filled($partyName) ? $partyName : '—' }}</bdi>
                </p>
                @error($partyField) <span data-payment-error tabindex="-1" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </section>
        @else
            <div>
                <label for="{{ $prefix }}-{{ $partyField }}" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ $partyLabel }} <span class="text-danger">*</span>
                </label>
                @php
                    $partyOptions = $parties->map(fn ($party) => [
                        'id' => (string) $party->id,
                        'label' => $party->displayName(),
                        'sublabel' => $party->code ?: $party->phone,
                    ])->values()->all();
                @endphp
                <x-searchable-combobox
                    id="{{ $prefix }}-{{ $partyField }}"
                    :type="$partyType"
                    :context="$partyContext"
                    :wire-model="$partyField"
                    :selected-id="$partyId"
                    :selected-label="$partyName ?? ''"
                    :options="$partyOptions"
                    :placeholder="__($area.'.select_'.$partyType)"
                    :aria-label="$partyLabel"
                    :has-error="$errors->has($partyField)"
                    required
                />
                @error($partyField) <span id="{{ $prefix }}-{{ $partyField }}-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>
        @endif

        <div>
            <label for="{{ $prefix }}-amount" class="block text-sm font-semibold text-text-primary mb-1.5">
                {{ __('payment_entry.'.$area.'.amount') }} (<bdi dir="ltr">{{ $currency_code }}</bdi>) <span class="text-danger">*</span>
            </label>
            {{-- Keep the local model current for immediate submit. Only the read-only preview waits. --}}
            <div class="flex flex-wrap items-stretch gap-2">
                <input id="{{ $prefix }}-amount" data-payment-amount
                       wire:key="{{ $prefix }}-amount-{{ $simplePayment ? 'automatic' : 'manual' }}"
                       @if ($simplePayment)
                           type="text" data-localized-decimal
                           wire:model="amount"
                           x-data="{ previewPending: false }"
                           @input="previewPending = true"
                           @document-operation-state.window="if ($event.detail.id === $wire.$id && $event.detail.busy) previewPending = false"
                           @input.debounce.300ms="if (previewPending && $el.isConnected && !saving && !documentBusy && !window.isDocumentBlocked($wire)) {
                               previewPending = false;
                               $wire.$commit();
                           }"
                       @else
                           type="text" data-localized-decimal data-minimum="{{ $amountMinimum }}"
                           wire:model.live.blur="amount"
                       @endif
                       @error('amount') aria-invalid="true" aria-describedby="{{ $prefix }}-amount-error" @enderror
                       required
                       dir="ltr"
                       class="min-w-0 grow basis-32 min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-xl font-mono tabular-nums font-bold text-text-primary text-start"
                       inputmode="decimal"
                       :disabled="documentBusy || saving"/>
                @if (($area !== 'sales' || $canAllocate) && $selectedParty?->status === 'active' && ! $selectedParty->deleted_at && $money_account_id && ($simplePayment || $sourceAllocation === null))
                    {{-- A delayed amount preview must not blur the next Tab stop. --}}
                    <button type="button"
                            @click="if (!documentBusy &amp;&amp; !$el.hasAttribute('aria-disabled')) run('useFullBalance')"
                            :disabled="saving || window.isDocumentBlocked($wire)"
                            wire:loading.attr="{{ $simplePayment ? 'aria-disabled' : 'disabled' }}"
                            class="min-h-11 lg:min-h-9.5 px-2 inline-flex items-center justify-center rounded-control bg-surface-soft hover:bg-primary-50 text-sm font-bold text-primary border border-border-control disabled:opacity-50 transition-colors cursor-pointer">
                        {{ __('payment_entry.'.($fromDocument ? 'full_invoice' : 'open_total')) }}
                    </button>
                @endif
            </div>
            <x-payment-currency-notice :cleared="$amountClearedForCurrency && $amount === ''" :currency="$currency_code" />
            @error('amount')
                <span id="{{ $prefix }}-amount-error" role="alert" x-bind:role="saving ? null : 'alert'" class="text-danger text-sm mt-1 block">
                    <span aria-hidden="true">⚠</span> {{ $message }}
                </span>
            @enderror
        </div>

        <div>
            <x-payment-money-account id="{{ $prefix }}-money_account_id"
                                     :accounts="$accounts" :selected="$money_account_id"
                                     :label="__('payment_entry.'.$area.'.account')" :placeholder="__($area.'.select_money_account')" />
            @if ($fromDocument)
                <p id="{{ $prefix }}-payment_method" class="mt-1 text-sm text-text-secondary">
                    {{ __($area.'.payment_method') }}: {{ $money_account_id === null ? '—' : ($methods[$payment_method] ?? '—') }}
                </p>
                @error('payment_method') <span id="{{ $prefix }}-payment_method-error" data-payment-error tabindex="-1" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            @endif
        </div>
    </div>

    @if ($fromDocument && $money_account_id && ! $sourceOpen)
        @unless ($errors->has('allocations'))
            <p x-cloak x-show="previewCurrent" class="text-sm font-semibold text-danger" role="alert">{{ __('money.payment_source_closed') }}</p>
        @endunless
    @elseif ($sourceAllocation !== null && $accounts->contains('id', $money_account_id))
        <div role="status" aria-atomic="true">
            <h2 class="mb-1 text-sm font-semibold text-text-primary">{{ __('payment_entry.this_invoice') }}</h2>
            <x-payment-source-summary :area="$area" :allocation="$sourceAllocation" :number="$sourceNumber"
                                      :currency="$sourceAllocation['document_currency_code'] ?? $currency_code"
                                      :settlement-only="$settlementOnly ?? false" :unallocated="$unallocatedAmount" :payment-currency="$currency_code" :valid="$previewValid" />
        </div>
    @endif

    @if ($canViewBalance)
        <div data-party-balance>
            <button type="button" wire:click="$toggle('showPartyBalance')" wire:loading.attr="disabled"
                    :disabled="documentBusy || saving" aria-expanded="{{ $showPartyBalance ? 'true' : 'false' }}"
                    aria-controls="{{ $prefix }}-balance"
                    class="inline-flex min-h-11 lg:min-h-9.5 items-center gap-2 rounded-control text-start text-sm font-semibold text-primary focus-visible:ring-2 focus-visible:ring-primary">
                {{ __('payment_entry.'.$area.'.balance') }}
                <span aria-hidden="true">{{ $showPartyBalance ? '−' : '+' }}</span>
            </button>
            <div id="{{ $prefix }}-balance" role="status" aria-atomic="true">
                @if ($showPartyBalance)
                    @forelse ($partyBalances as $code => $balance)
                        @php $net = \Brick\Math\BigDecimal::of($balance); @endphp
                        <p class="flex flex-wrap justify-between gap-1 text-sm text-text-secondary">
                            {{ $net->isZero() ? __('payment_entry.settled') : __('payment_entry.'.$area.'.'.($net->isNegative() ? 'credit' : 'due')) }}
                            <bdi dir="ltr" class="font-mono font-semibold tabular-nums text-text-primary wrap-anywhere">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($net->abs()) }} {{ $code }}</bdi>
                        </p>
                    @empty
                        <p class="text-sm text-text-secondary">{{ __('payment_entry.settled') }}</p>
                    @endforelse
                @endif
            </div>
        </div>
    @endif

    <div @class([
        'entry-grid grid gap-3',
        'grid-cols-[repeat(auto-fit,minmax(min(100%,9.5rem),1fr))]' => ! $foreign,
        'grid-cols-[repeat(auto-fit,minmax(min(100%,12rem),1fr))]' => $foreign,
    ])>
        @if ($foreign)
            <div wire:key="{{ $prefix }}-fx">
                <label for="{{ $prefix }}-exchange_rate" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('payment_entry.rate') }} (<bdi dir="ltr">{{ $currency_code }} → {{ $company->base_currency_code }}</bdi>) <span class="text-danger">*</span>
                </label>
                <input id="{{ $prefix }}-exchange_rate"
                       type="number"
                       step="0.0000000001"
                       wire:model.live.blur="exchange_rate"
                       @error('exchange_rate') aria-invalid="true" aria-describedby="{{ $prefix }}-exchange_rate-error" @enderror
                       dir="ltr"
                       required
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary font-mono tabular-nums text-start"
                       inputmode="decimal"
                       :disabled="documentBusy || saving"/>
                @error('exchange_rate') <span id="{{ $prefix }}-exchange_rate-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>
        @endif

        <div>
            <label for="{{ $prefix }}-payment_date" class="block text-sm font-semibold text-text-primary mb-1.5">
                {{ $dateLabel }} <span class="text-danger">*</span>
            </label>
            <input id="{{ $prefix }}-payment_date"
                   type="date"
                   wire:model.live.change="payment_date"
                   @if ($dateIssue) aria-invalid="true" aria-describedby="{{ $prefix }}-payment_date-error" @endif
                   required
                   dir="ltr"
                   class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary tabular-nums"
                   :disabled="documentBusy || saving"/>
            @if ($dateIssue)
                <span id="{{ $prefix }}-payment_date-error" role="alert" class="text-danger text-sm mt-1 block">{{ $dateIssue }}</span>
            @endif
        </div>

        <div>
            <label for="{{ $prefix }}-document_locale" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __($area.'.document_language') }}</label>
            <select id="{{ $prefix }}-document_locale"
                    wire:model="document_locale"
                    @error('document_locale') aria-invalid="true" aria-describedby="{{ $prefix }}-document_locale-error" @enderror
                    class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary"
                    :disabled="documentBusy || saving">
                @foreach ($company->languages()->where('enabled', true)->get() as $language)
                    <option value="{{ $language->locale }}" @selected($document_locale === $language->locale)>{{ __($area.'.language_'.$language->locale) }}</option>
                @endforeach
            </select>
            @error('document_locale') <span id="{{ $prefix }}-document_locale-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
        </div>

        @unless ($fromDocument)
            <div>
                <label for="{{ $prefix }}-payment_method" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __($area.'.payment_method') }} <span class="text-danger">*</span>
                </label>
                <select id="{{ $prefix }}-payment_method"
                        wire:model.live="payment_method"
                        @error('payment_method') aria-invalid="true" aria-describedby="{{ $prefix }}-payment_method-error" @enderror
                        required
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary"
                        :disabled="documentBusy || saving">
                    @foreach ($methods as $method => $methodLabel)
                        <option value="{{ $method }}" @selected($payment_method === $method)>{{ $methodLabel }}</option>
                    @endforeach
                </select>
                @error('payment_method') <span id="{{ $prefix }}-payment_method-error" data-payment-error tabindex="-1" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>
        @endunless
    </div>
</div>

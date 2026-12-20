@php
    $prefix = $area.'-payment-'.$this->getId();
    $partyField = $partyType.'_id';
    $partyLabel = __($area.'.'.$partyType);
    $partyName = $partyId ? $parties->firstWhere('id', $partyId)?->displayName() : null;
    $methods = ['cash' => __($area.'.cash'), 'bank_transfer' => __($area.'.bank_transfer')];
    $foreign = $currency_code !== $company->base_currency_code;
@endphp

<div class="space-y-2 sm:space-y-3 border-b border-border pb-4">
    <div class="entry-grid grid grid-cols-1 gap-2 sm:gap-3 {{ $fromDocument ? 'sm:grid-cols-2' : 'md:grid-cols-[1fr_1.25fr_1fr]' }}">
        @if ($fromDocument)
            <section class="col-span-full">
                <p data-payment-party class="text-base text-text-primary wrap-anywhere">
                    <span class="font-semibold">{{ $partyLabel }}:</span> <bdi>{{ filled($partyName) ? $partyName : '—' }}</bdi>
                </p>
                @error($partyField) <span role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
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
                {{ __($area.'.payment_amount') }} (<bdi dir="ltr">{{ $currency_code }}</bdi>) <span class="text-danger">*</span>
            </label>
            <div class="flex flex-wrap items-stretch gap-2">
                <input id="{{ $prefix }}-amount"
                       type="number"
                       step="any"
                       wire:model.live.blur="amount"
                       @error('amount') aria-invalid="true" aria-describedby="{{ $prefix }}-amount-error" @enderror
                       required
                       min="{{ $amountMinimum }}"
                       dir="ltr"
                       class="min-w-0 grow basis-28 min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums font-bold text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden text-start"
                       inputmode="decimal"
                       :disabled="documentBusy || saving"/>
                <button type="button"
                        @click="run('useFullBalance')"
                        :disabled="saving || window.isDocumentBlocked($wire)"
                        wire:loading.attr="disabled"
                        class="min-h-11 lg:min-h-9.5 px-2 inline-flex items-center justify-center rounded-control bg-surface-soft hover:bg-primary-50 text-sm font-bold text-primary border border-border-control disabled:opacity-50 transition-colors cursor-pointer">
                    {{ __('refinement.full_balance') }}
                </button>
            </div>
            <x-payment-currency-notice :cleared="$amountClearedForCurrency && $amount === ''" :currency="$currency_code" />
            @error('amount') <span id="{{ $prefix }}-amount-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
        </div>

        <div>
            <x-payment-money-account id="{{ $prefix }}-money_account_id"
                                     :accounts="$accounts" :selected="$money_account_id"
                                     :label="__($area.'.money_account')" :placeholder="__($area.'.select_money_account')" />
            @if ($fromDocument)
                <p id="{{ $prefix }}-payment_method" class="mt-1 text-sm text-text-secondary">
                    {{ __($area.'.payment_method') }}: {{ $money_account_id === null ? '—' : ($methods[$payment_method] ?? '—') }}
                </p>
                @error('payment_method') <span id="{{ $prefix }}-payment_method-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            @endif
        </div>
    </div>

    @if ($sourceAllocation !== null)
        <x-payment-source-summary :allocation="$sourceAllocation" :number="$sourceNumber"
                                  :currency="$sourceAllocation['document_currency_code'] ?? $currency_code"
                                  :unallocated="$unallocatedAmount" :payment-currency="$currency_code" />
    @endif

    <div @class([
        'entry-grid grid gap-3',
        'grid-cols-[repeat(auto-fit,minmax(min(100%,9.5rem),1fr))]' => $fromDocument && ! $foreign,
        'grid-cols-[repeat(auto-fit,minmax(min(100%,12rem),1fr))]' => ! $fromDocument || $foreign,
    ])>
        @if ($foreign)
            <div wire:key="{{ $prefix }}-fx">
                <label for="{{ $prefix }}-exchange_rate" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __($area.'.exchange_rate') }} <span class="text-danger">*</span>
                </label>
                <input id="{{ $prefix }}-exchange_rate"
                       type="number"
                       step="0.0000000001"
                       wire:model.live.blur="exchange_rate"
                       @error('exchange_rate') aria-invalid="true" aria-describedby="{{ $prefix }}-exchange_rate-error" @enderror
                       dir="ltr"
                       required
                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden font-mono tabular-nums text-start"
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
                   wire:model="payment_date"
                   @error('payment_date') aria-invalid="true" aria-describedby="{{ $prefix }}-payment_date-error" @enderror
                   required
                   dir="ltr"
                   class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary tabular-nums focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                   :disabled="documentBusy || saving"/>
            @error('payment_date') <span id="{{ $prefix }}-payment_date-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
        </div>

        <div>
            <label for="{{ $prefix }}-document_locale" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __($area.'.document_language') }}</label>
            <select id="{{ $prefix }}-document_locale"
                    wire:model="document_locale"
                    @error('document_locale') aria-invalid="true" aria-describedby="{{ $prefix }}-document_locale-error" @enderror
                    class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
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
                        wire:model="payment_method"
                        @error('payment_method') aria-invalid="true" aria-describedby="{{ $prefix }}-payment_method-error" @enderror
                        required
                        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                        :disabled="documentBusy || saving">
                    @foreach ($methods as $method => $methodLabel)
                        <option value="{{ $method }}" @selected($payment_method === $method)>{{ $methodLabel }}</option>
                    @endforeach
                </select>
                @error('payment_method') <span id="{{ $prefix }}-payment_method-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
            </div>
        @endunless
    </div>
</div>

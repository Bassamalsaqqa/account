<div class="entry-grid grid grid-cols-1 gap-3 @xs:grid-cols-2 @2xl:grid-cols-[10rem_10rem_6rem_minmax(0,1fr)]">
    @foreach (['issue_date' => 'date', 'expiry_date' => 'valid_until'] as $field => $label)
        @php($id = 'quotation-'.str_replace('_', '-', $field))
        <div>
            <label for="{{ $id }}" class="block text-sm font-semibold mb-1">
                {{ __('sales.'.$label) }} @if ($field === 'issue_date') <span class="text-danger">*</span> @endif
            </label>
            <input id="{{ $id }}" type="date" dir="ltr" wire:model="{{ $field }}" @required($field === 'issue_date')
                   @error($field) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror
                   class="w-full min-w-0 min-h-11 lg:min-h-9.5 px-1.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm tabular-nums focus:border-primary focus:ring-1 focus:ring-primary" :disabled="documentBusy || saving" />
            @error($field) <span id="{{ $id }}-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
        </div>
    @endforeach
    <div>
        <label for="quotation-currency-code" class="block text-sm font-semibold mb-1">{{ __('sales.currency') }} <span class="text-danger">*</span></label>
        <select id="quotation-currency-code" wire:model.live="currency_code" dir="ltr" required
                @error('currency_code') aria-invalid="true" aria-describedby="quotation-currency-code-error" @enderror
                class="w-full min-h-11 lg:min-h-9.5 px-2 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary" :disabled="documentBusy || saving">
            @foreach ($currencies as $curr)
                <option value="{{ $curr->currency_code }}">{{ $curr->currency_code }}</option>
            @endforeach
        </select>
        @error('currency_code') <span id="quotation-currency-code-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
    </div>
    <div>
        <label for="quotation-document-locale" class="block text-sm font-semibold mb-1">{{ __('sales.preferred_locale') }}</label>
        <select id="quotation-document-locale" wire:model="document_locale"
                @error('document_locale') aria-invalid="true" aria-describedby="quotation-document-locale-error" @enderror
                class="w-full min-h-11 lg:min-h-9.5 px-2 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary" :disabled="documentBusy || saving">
            <option value="ar">{{ __('sales.language_ar') }}</option>
            <option value="en">{{ __('sales.language_en') }}</option>
        </select>
        @error('document_locale') <span id="quotation-document-locale-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
    </div>
    @if ($currency_code !== $baseCurrencyCode)
        <div class="@2xl:col-span-2">
            <label for="quotation-exchange-rate" class="block text-sm font-semibold mb-1">
                {{ __('sales.exchange_rate') }} <span class="text-danger">*</span>
            </label>
            <input id="quotation-exchange-rate" type="number" inputmode="decimal" step="0.0000000001" dir="ltr" required
                   wire:model.live.blur="exchange_rate"
                   @error('exchange_rate') aria-invalid="true" aria-describedby="quotation-exchange-rate-error" @enderror
                   class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-1 focus:ring-primary" :disabled="documentBusy || saving" />
            @error('exchange_rate') <span id="quotation-exchange-rate-error" role="alert" class="text-danger text-sm mt-1 block">{{ $message }}</span> @enderror
        </div>
    @endif
    <label class="inline-flex min-h-11 lg:min-h-9.5 items-center self-end gap-2 text-sm font-semibold cursor-pointer @2xl:col-span-2">
        <input type="checkbox" wire:model="include_product_images" :disabled="documentBusy || saving" class="size-4 rounded border-border-control text-primary focus:ring-primary">
        {{ __('sales.include_product_images') }}
    </label>
</div>
@include('livewire.partials.sales-currency-review', ['allowEnteredPrices' => true])

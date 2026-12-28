<div class="min-w-0">
    <label for="{{ $prefix }}-currency" class="mb-1 block text-sm font-semibold">{{ __('expenses.currency') }} *</label>
    <x-select-input id="{{ $prefix }}-currency" wire:model.live="currencyCode" dir="ltr" required class="w-full"
        :aria-invalid="$errors->has('currencyCode') ? 'true' : 'false'"
        :aria-describedby="$errors->has('currencyCode') ? $prefix.'-currency-error' : null">
        @foreach ($currencies as $currency)
            <option value="{{ $currency->currency_code }}">{{ $currency->currency_code }}</option>
        @endforeach
    </x-select-input>
    @error('currencyCode') <span id="{{ $prefix }}-currency-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
</div>
@if ($currencyCode !== $baseCurrency)
    <div wire:key="{{ $prefix }}-rate-{{ $currencyCode }}" x-show="calculation === 'ready'" class="min-w-0">
        <label for="{{ $prefix }}-exchange-rate" class="mb-1 block text-sm font-semibold">
            {{ __('expenses.rate') }} * <bdi dir="ltr" class="tabular-nums text-text-secondary">1 {{ $currencyCode }} → {{ $baseCurrency }}</bdi>
        </label>
        <x-text-input id="{{ $prefix }}-exchange-rate" type="text" inputmode="decimal" dir="ltr" wire:model="exchangeRate"
            :aria-invalid="$errors->has('exchangeRate') ? 'true' : 'false'"
            :aria-describedby="$errors->has('exchangeRate') ? $prefix.'-exchange-rate-error' : null"
            required class="w-full text-base lg:text-sm font-mono tabular-nums" />
        @error('exchangeRate') <span id="{{ $prefix }}-exchange-rate-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
    </div>
@endif
@if ($currencyChanged ?? false)
    <p x-show="calculation === 'ready'" role="status" class="col-span-full text-sm font-medium text-warning">
        {{ $prefix === 'salary-payment' ? __('payroll.choose_allocations') : __('expenses.review_currency') }}
        @if ($currencyCode !== $baseCurrency) {{ __('expenses.renew_rate') }} @endif
    </p>
@endif

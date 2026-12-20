@php
    $byCheck = $paymentMethod === 'check';
    $accountField = $byCheck ? 'drawnMoneyAccountId' : 'moneyAccountId';
    $accountId = $prefix === 'expense'
        ? ($byCheck ? 'expense-drawn-money-account' : 'expense-money-account')
        : $prefix.($byCheck ? '-drawn-bank' : '-account');
    $confirmationId = $prefix.'-check-bank-confirmed';
    $sharedReviewError = $byCheck && $errors->has('checkBankConfirmed')
        && $errors->first($accountField) === $errors->first('checkBankConfirmed');
    $dueId = $prefix === 'expense' ? 'expense-check-due-date' : $prefix.'-due-date';
@endphp
<div class="grid gap-3 sm:grid-cols-2">
    <fieldset class="min-w-0">
        <legend class="mb-1 text-sm font-semibold">{{ __('expenses.payment_method') }}</legend>
        <div class="flex flex-wrap gap-1.5">
            @foreach ($paymentMethods as $method)
                <label for="{{ $prefix }}-method-{{ $method }}"
                       class="flex min-h-11 flex-auto cursor-pointer items-center justify-center gap-1.5 rounded-control border px-2 text-sm font-semibold lg:min-h-9.5 {{ $paymentMethod === $method ? 'border-primary bg-primary-50 text-primary' : 'border-border-control hover:bg-surface-soft' }}">
                    <input id="{{ $prefix }}-method-{{ $method }}" type="radio" name="{{ $prefix }}-payment-method"
                           wire:model.live="paymentMethod" value="{{ $method }}" class="accent-primary">
                    {{ __('expenses.'.$method) }}
                </label>
            @endforeach
        </div>
        @error('paymentMethod') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
    </fieldset>

    <div wire:key="{{ $accountId }}-{{ $paymentMethod }}-{{ $currencyCode }}" x-show="calculation === 'ready'" class="min-w-0">
        <label for="{{ $accountId }}" class="mb-1 block text-sm font-semibold">
            {{ $byCheck ? __('money.drawn_bank') : __('expenses.pay_from') }} *
        </label>
        <x-select-input id="{{ $accountId }}" required class="w-full"
            :wire:model.live="$byCheck ? $accountField : null" :wire:model="$byCheck ? null : $accountField"
            :aria-invalid="$errors->has($accountField) ? 'true' : 'false'"
            :aria-describedby="$errors->has($accountField) ? ($sharedReviewError ? $confirmationId : $accountId).'-error' : null">
            <option value="">{{ __('expenses.select_account') }}</option>
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}">{{ $account->displayName() }} ({{ $account->currency_code }})</option>
            @endforeach
        </x-select-input>
        @error($accountField)
            @unless ($sharedReviewError)
                <span id="{{ $accountId }}-error" role="alert" class="text-sm text-danger">{{ $message }}</span>
            @endunless
        @else
            @if ($accounts->isEmpty())
                <p role="status" class="mt-1 text-sm text-warning">{{ __('expenses.no_account') }}</p>
            @endif
        @enderror
    </div>
</div>
@if ($byCheck)
    <fieldset wire:key="{{ $prefix }}-check" x-show="calculation === 'ready'" class="grid min-w-0 gap-3 sm:grid-cols-3">
        <legend class="sr-only">{{ __('money.check_details') }}</legend>
        <div>
            <label for="{{ $prefix }}-check-number" class="mb-1 block text-sm font-semibold">{{ __('money.check_number') }} *</label>
            <x-text-input id="{{ $prefix }}-check-number" type="text" dir="ltr" wire:model="checkNumber" maxlength="64" required
                :aria-invalid="$errors->has('checkNumber') ? 'true' : 'false'"
                :aria-describedby="$errors->has('checkNumber') ? $prefix.'-check-number-error' : null"
                class="w-full text-base lg:text-sm tabular-nums" />
            @error('checkNumber') <span id="{{ $prefix }}-check-number-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="{{ $dueId }}" class="mb-1 block text-sm font-semibold">{{ __('money.due_date') }} *</label>
            <x-text-input id="{{ $dueId }}" type="date" dir="ltr" wire:model="dueDate" required
                :aria-invalid="$errors->has('dueDate') ? 'true' : 'false'"
                :aria-describedby="$errors->has('dueDate') ? $dueId.'-error' : null"
                class="w-full text-base lg:text-sm tabular-nums" />
            @error('dueDate') <span id="{{ $dueId }}-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
        </div>
        <div>
            <label for="{{ $prefix }}-bank-name" class="mb-1 block text-sm font-semibold">{{ __('money.bank_name') }}</label>
            <x-text-input id="{{ $prefix }}-bank-name" type="text" wire:model="bankName" maxlength="200" class="w-full text-base lg:text-sm"
                :aria-invalid="$errors->has('bankName') ? 'true' : 'false'"
                :aria-describedby="$errors->has('bankName') ? $prefix.'-bank-name-error' : null" />
            @error('bankName') <span id="{{ $prefix }}-bank-name-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
        </div>
        @if ($checkReviewRequired ?? false)
            <div wire:key="{{ $prefix }}-review-check-{{ $drawnMoneyAccountId }}" class="col-span-full">
                <label for="{{ $confirmationId }}" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold">
                    <input id="{{ $confirmationId }}" type="checkbox" wire:model="checkBankConfirmed" required
                           class="size-5 shrink-0 accent-primary"
                           @error('checkBankConfirmed') aria-invalid="true" aria-describedby="{{ $confirmationId }}-error" @enderror>
                    {{ __('expenses.confirm_check_bank') }}
                </label>
                @error('checkBankConfirmed')
                    <span id="{{ $confirmationId }}-error" role="alert" class="text-sm text-danger">{{ $message }}</span>
                @enderror
            </div>
        @endif
    </fieldset>
@endif

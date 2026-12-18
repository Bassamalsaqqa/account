<div class="max-w-4xl mx-auto space-y-6" data-entry-form>
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold">{{ __('expenses.create_expense') }}</h1>
            <p class="text-sm text-text-muted">{{ __('expenses.expenses') }}</p>
        </div>
        <a href="{{ route('expenses.index') }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center rounded-control border border-border-control bg-surface px-3 text-sm font-semibold text-text-secondary hover:bg-surface-soft">
            {{ __('expenses.cancel') }}
        </a>
    </div>

    <form data-entry-start="amount"
          x-data="{ uploading: false, uploadProgress: 0, uploadFailed: false, discardingUpload: false }"
          x-on:livewire-upload-start="uploading = true; uploadProgress = 0; uploadFailed = false"
          x-on:livewire-upload-progress="uploadProgress = $event.detail.progress"
          x-on:livewire-upload-finish="uploading = false; uploadFailed = false"
          x-on:livewire-upload-error="uploading = false; uploadFailed = true; $refs.attachmentDetails.open = true"
          x-on:livewire-upload-cancel="uploading = false; uploadFailed = true; $refs.attachmentDetails.open = true"
          x-on:submit.capture="if (uploading || uploadFailed || discardingUpload) { $event.preventDefault(); $event.stopImmediatePropagation(); }"
          wire:submit.prevent="save" novalidate class="rounded-card border border-border bg-surface p-4 sm:p-6 space-y-6">
        <x-form-attention />
        <!-- Classification -->
        <div class="border-b border-border pb-6">
            <p id="expense-classification-label" class="block text-sm font-bold text-text-primary mb-2">{{ __('expenses.classification') }}</p>
            <div role="radiogroup" aria-labelledby="expense-classification-label" class="grid gap-3 sm:grid-cols-2">
                <label class="flex items-start gap-3 p-3 rounded-control border cursor-pointer {{ $classification === 'operating' ? 'border-primary bg-primary-50' : 'border-border' }}">
                    <input type="radio" name="expense-classification" wire:model.live="classification" value="operating" class="mt-1 text-primary focus:ring-primary">
                    <div>
                        <span class="block font-semibold text-sm">{{ __('expenses.operating') }}</span>
                        <span class="block text-xs text-text-muted">{{ __('expenses.operating_hint') }}</span>
                    </div>
                </label>
                @if($canLandedCost)
                <label class="flex items-start gap-3 p-3 rounded-control border cursor-pointer {{ $classification === 'landed_cost' ? 'border-primary bg-primary-50' : 'border-border' }}">
                    <input type="radio" name="expense-classification" wire:model.live="classification" value="landed_cost" class="mt-1 text-primary focus:ring-primary">
                    <div>
                        <span class="block font-semibold text-sm">{{ __('expenses.landed_cost') }}</span>
                        <span class="block text-xs text-text-muted">{{ __('expenses.landed_cost_hint') }}</span>
                    </div>
                </label>
                @endif
            </div>
        </div>

        <!-- Main fields -->
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="expense-category" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.category') }} *</label>
                <select aria-invalid="{{ $errors->has('categoryId') ? 'true' : 'false' }}" @if ($errors->has('categoryId')) aria-describedby="expense-category-error" @endif id="expense-category" wire:model="categoryId" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                    <option value="">{{ __('expenses.select_category') }}</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->id }}">{{ app()->getLocale() === 'en' ? ($cat->name_en ?: $cat->name_ar) : $cat->name_ar }}</option>
                    @endforeach
                </select>
                @error('categoryId') <span role="alert" id="expense-category-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="expense-date" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.expense_date') }} *</label>
                <input aria-invalid="{{ $errors->has('expenseDate') ? 'true' : 'false' }}" @if ($errors->has('expenseDate')) aria-describedby="expense-date-error" @endif id="expense-date" type="date" wire:model="expenseDate" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                @error('expenseDate') <span role="alert" id="expense-date-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>
        </div>

        <div>
            <label for="expense-description" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.description') }} *</label>
            <input aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}" @if ($errors->has('description')) aria-describedby="expense-description-error" @endif id="expense-description" type="text" wire:model="description" placeholder="{{ __('expenses.description') }}" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
            @error('description') <span role="alert" id="expense-description-error" class="text-xs text-danger">{{ $message }}</span> @enderror
        </div>

        <!-- Financials -->
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="expense-amount" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.amount') }} *</label>
                <input aria-invalid="{{ $errors->has('amount') ? 'true' : 'false' }}" @if ($errors->has('amount')) aria-describedby="expense-amount-error" @endif id="expense-amount" type="text" inputmode="decimal" dir="ltr" wire:model="amount" placeholder="0.00" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary" required>
                @error('amount') <span role="alert" id="expense-amount-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="expense-currency" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.currency') }} *</label>
                <select aria-invalid="{{ $errors->has('currencyCode') ? 'true' : 'false' }}" @if ($errors->has('currencyCode')) aria-describedby="expense-currency-error" @endif id="expense-currency" wire:model.live="currencyCode" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                    @foreach($currencies as $curr)
                        <option value="{{ $curr->currency_code }}">{{ $curr->currency_code }}</option>
                    @endforeach
                </select>
                @error('currencyCode') <span role="alert" id="expense-currency-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            @if ($currencyCode !== $baseCurrency)
<div>
                <label for="expense-exchange-rate" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.rate') }} *</label>
                <input aria-invalid="{{ $errors->has('exchangeRate') ? 'true' : 'false' }}" @if ($errors->has('exchangeRate')) aria-describedby="expense-exchange-rate-error" @endif id="expense-exchange-rate" type="text" inputmode="decimal" dir="ltr" wire:model="exchangeRate" placeholder="1.0000000000" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary" required>
                @error('exchangeRate') <span role="alert" id="expense-exchange-rate-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>
            @endif
        </div>

        <!-- Payment method -->
        <div class="border-t border-border pt-6 space-y-4">
            <h2 id="expense-payment-method-label" class="font-bold text-sm text-text-primary">{{ __('expenses.payment_method') }}</h2>
            <div role="radiogroup" aria-labelledby="expense-payment-method-label" class="grid gap-3 sm:grid-cols-3">
                @foreach($paymentMethods as $method)
                    <label class="flex items-center gap-2 p-3 rounded-control border cursor-pointer {{ $paymentMethod === $method ? 'border-primary bg-primary-50' : 'border-border' }}">
                        <input type="radio" name="expense-payment-method" wire:model.live="paymentMethod" value="{{ $method }}" class="text-primary focus:ring-primary">
                        <span class="text-sm font-semibold">{{ __('expenses.'.$method) }}</span>
                    </label>
                @endforeach
            </div>

            @if($paymentMethod !== 'check')
                <div>
                    <label for="expense-money-account" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.account') }} *</label>
                    <select aria-invalid="{{ $errors->has('moneyAccountId') ? 'true' : 'false' }}" @if ($errors->has('moneyAccountId')) aria-describedby="expense-money-account-error" @endif id="expense-money-account" wire:model="moneyAccountId" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                        <option value="">{{ __('expenses.select_account') }}</option>
                        @foreach($accounts as $acc)
                            <option value="{{ $acc->id }}">{{ $acc->displayName() }}</option>
                        @endforeach
                    </select>
                    @error('moneyAccountId') <span role="alert" id="expense-money-account-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            @else
                <div class="rounded-control border border-border bg-surface-soft p-4 space-y-4">
                    <h3 class="font-semibold text-xs text-text-primary">{{ __('money.check_details') }}</h3>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="expense-check-number" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('money.check_number') }} *</label>
                            <input aria-invalid="{{ $errors->has('checkNumber') ? 'true' : 'false' }}" @if ($errors->has('checkNumber')) aria-describedby="expense-check-number-error" @endif id="expense-check-number" type="text" wire:model="checkNumber" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                            @error('checkNumber') <span role="alert" id="expense-check-number-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="expense-check-due-date" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('money.due_date') }} *</label>
                            <input aria-invalid="{{ $errors->has('dueDate') ? 'true' : 'false' }}" @if ($errors->has('dueDate')) aria-describedby="expense-check-due-date-error" @endif id="expense-check-due-date" type="date" wire:model="dueDate" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                            @error('dueDate') <span role="alert" id="expense-check-due-date-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="expense-drawn-money-account" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('money.drawn_bank') }} *</label>
                            <select aria-invalid="{{ $errors->has('drawnMoneyAccountId') ? 'true' : 'false' }}" @if ($errors->has('drawnMoneyAccountId')) aria-describedby="expense-drawn-money-account-error" @endif id="expense-drawn-money-account" wire:model="drawnMoneyAccountId" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                                <option value="">{{ __('money.select_account') }}</option>
                                @foreach($accounts as $acc)
                                    <option value="{{ $acc->id }}">{{ $acc->displayName() }}</option>
                                @endforeach
                            </select>
                            @error('drawnMoneyAccountId') <span role="alert" id="expense-drawn-money-account-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="expense-bank-name" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('money.bank_name') }}</label>
                            <input id="expense-bank-name" type="text" wire:model="bankName" placeholder="Bank of Palestine" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary">
                        </div>
                    </div>
                </div>
            @endif
        </div>

        @php
            $optionalDetailsOpen = $errors->hasAny(['vendorId', 'payeeName', 'attachment', 'notes'])
                || $vendorId !== null
                || trim($payeeName) !== ''
                || $attachment !== null
                || trim($notes) !== '';
        @endphp
        <details x-ref="attachmentDetails" id="expense-optional-details" class="entry-options"
                 data-entry-disclosure data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}"
                 @if ($optionalDetailsOpen) open @endif>
            <summary>{{ __('workflow.more_options') }}</summary>
            <div class="grid gap-4 pt-3 sm:grid-cols-2">
                <div>
                    <label for="expense-vendor" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.vendor') }}</label>
                    <x-select-input id="expense-vendor" wire:model="vendorId" class="w-full"
                        :aria-invalid="$errors->has('vendorId') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('vendorId') ? 'expense-vendor-error' : null">
                        <option value="">{{ __('expenses.select_vendor') }}</option>
                        @foreach($vendors as $ven)
                            <option value="{{ $ven->id }}">{{ $ven->displayName() }}</option>
                        @endforeach
                    </x-select-input>
                    @error('vendorId') <span role="alert" id="expense-vendor-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="expense-payee-name" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.payee_name') }}</label>
                    <x-text-input id="expense-payee-name" type="text" wire:model="payeeName"
                        placeholder="{{ __('expenses.payee_name') }}" class="w-full text-base lg:text-sm"
                        :aria-invalid="$errors->has('payeeName') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('payeeName') ? 'expense-payee-name-error' : null" />
                    @error('payeeName') <span role="alert" id="expense-payee-name-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="space-y-4 pt-4">
                <div>
                    <label for="expense-attachment" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.attachment') }}</label>
                    <input x-bind:disabled="discardingUpload" x-ref="expenseAttachment" aria-invalid="{{ $errors->has('attachment') ? 'true' : 'false' }}" aria-describedby="expense-attachment-hint{{ $errors->has('attachment') ? ' expense-attachment-error' : '' }}" id="expense-attachment" type="file" wire:model="attachment" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm text-text-secondary file:mr-4 file:py-2 file:px-4 file:rounded-control file:border-0 file:text-sm file:font-semibold file:bg-primary-50 file:text-primary hover:file:bg-primary-100">
                    <div x-cloak x-show="uploading" role="status" class="mt-2 text-sm text-text-secondary">
                        <span>{{ __('documents.uploading') }}</span>
                        <progress max="100" x-bind:value="uploadProgress" aria-label="{{ __('documents.uploading') }}" class="block w-full"></progress>
                    </div>
                    <div x-cloak x-show="uploadFailed" class="mt-2 space-y-2">
                        <p role="alert" class="text-sm text-danger">{{ __('expenses.upload_failed_choice') }}</p>
                        <button type="button" x-bind:disabled="discardingUpload"
                                x-on:click="discardingUpload = true; try { if (await $wire.discardAttachment() === true) { $refs.expenseAttachment.value = ''; uploadFailed = false; } } catch { uploadFailed = true; } finally { discardingUpload = false; }"
                                class="min-h-11 inline-flex items-center rounded-control border border-border-control px-3 text-sm font-semibold text-text-secondary">
                            {{ __('expenses.continue_without_receipt') }}
                        </button>
                    </div>
                    <span id="expense-attachment-hint" class="block text-xs text-text-muted mt-1">{{ __('expenses.attachment_hint') }}</span>
                    @error('attachment') <span role="alert" id="expense-attachment-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="expense-notes" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.notes') }}</label>
                    <x-textarea-input id="expense-notes" wire:model="notes" rows="3" class="w-full"
                        :aria-invalid="$errors->has('notes') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('notes') ? 'expense-notes-error' : null" />
                    @error('notes') <span role="alert" id="expense-notes-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>
        </details>

        <div class="flex flex-wrap justify-end gap-3 pt-4 border-t border-border">
            <a href="{{ route('expenses.index') }}" class="min-h-11 lg:min-h-9.5 inline-flex justify-center items-center rounded-control border border-border-control bg-surface px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft">
                {{ __('expenses.cancel') }}
            </a>
            <button type="submit" x-bind:disabled="uploading || uploadFailed || discardingUpload" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 inline-flex justify-center items-center rounded-control bg-primary px-6 text-sm font-semibold text-white hover:bg-primary-hover focus:ring-2 focus:ring-primary focus:ring-offset-2 cursor-pointer">
                {{ __('expenses.save') }}
            </button>
        </div>
    </form>
</div>

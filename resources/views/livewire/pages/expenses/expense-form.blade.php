<div class="mx-auto max-w-4xl space-y-3" data-entry-form
     x-data="{ uploading: false, uploadProgress: 0, uploadFailed: false, discardingUpload: false }"
     x-on:submit.capture="if (uploading || uploadFailed || discardingUpload) { $event.preventDefault(); $event.stopImmediatePropagation(); }">
    <x-payment-entry-header :title="__('expenses.create_expense')"
        :back-href="$canViewExpenses ? route('expenses.index') : route('dashboard')"
        :back-label="$canViewExpenses ? __('expenses.expenses') : __('dashboard.home')" />

    <x-payment-entry-form data-entry-start="amount"
          x-on:livewire-upload-start="uploading = true; uploadProgress = 0; uploadFailed = false"
          x-on:livewire-upload-progress="uploadProgress = $event.detail.progress"
          x-on:livewire-upload-finish="uploading = false; uploadFailed = false"
          x-on:livewire-upload-error="uploading = false; uploadFailed = true; $refs.attachmentDetails.open = true"
          x-on:livewire-upload-cancel="uploading = false; uploadFailed = true; $refs.attachmentDetails.open = true">
        <x-form-attention />
        {{-- Keep cancellable payment changes separate from receipt uploads and discards. --}}
        <fieldset wire:ignore.self x-bind:disabled="uploading || discardingUpload" class="min-w-0 space-y-4">
            <div class="grid gap-3 {{ $currencyCode === $baseCurrency ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}">
                <div>
                    <label for="expense-amount" class="mb-1 block text-sm font-semibold">
                        {{ __('expenses.amount_paid') }} <span x-show="calculation === 'ready'">(<bdi dir="ltr">{{ $currencyCode }}</bdi>)</span> *
                    </label>
                    <x-text-input id="expense-amount" type="text" inputmode="decimal" dir="ltr" wire:model="amount" placeholder="0.00" required
                        :aria-invalid="$errors->has('amount') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('amount') ? 'expense-amount-error' : null"
                        class="w-full text-base font-mono font-bold tabular-nums" />
                    @error('amount') <span id="expense-amount-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
                @include('livewire.pages.expenses.partials.currency', ['prefix' => 'expense'])
            </div>
            @include('livewire.pages.expenses.partials.outgoing-payment', ['prefix' => 'expense'])
        </fieldset>

        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="expense-category" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.category') }} *</label>
                <select aria-invalid="{{ $errors->has('categoryId') ? 'true' : 'false' }}" @if ($errors->has('categoryId')) aria-describedby="expense-category-error" @endif id="expense-category" wire:model="categoryId" class="w-full min-h-11 lg:min-h-9.5 rounded-control bg-canvas px-3 text-base lg:text-sm" required>
                    <option value="">{{ __('expenses.select_category') }}</option>
                    @foreach($categories as $cat)
                        <option value="{{ $cat->id }}">{{ app()->getLocale() === 'en' ? ($cat->name_en ?: $cat->name_ar) : $cat->name_ar }}</option>
                    @endforeach
                </select>
                @error('categoryId') <span role="alert" id="expense-category-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="expense-date" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.expense_date') }} *</label>
                <input aria-invalid="{{ $errors->has('expenseDate') ? 'true' : 'false' }}" @if ($errors->has('expenseDate')) aria-describedby="expense-date-error" @endif id="expense-date" type="date" dir="ltr" wire:model="expenseDate" class="w-full min-h-11 lg:min-h-9.5 rounded-control bg-canvas px-3 text-base lg:text-sm" required>
                @error('expenseDate') <span role="alert" id="expense-date-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>
        </div>

        <div>
            <label for="expense-description" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('expenses.description') }} *</label>
            <input aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}" @if ($errors->has('description')) aria-describedby="expense-description-error" @endif id="expense-description" type="text" wire:model="description" placeholder="{{ __('expenses.description') }}" class="w-full min-h-11 lg:min-h-9.5 rounded-control bg-canvas px-3 text-base lg:text-sm" required>
            @error('description') <span role="alert" id="expense-description-error" class="text-xs text-danger">{{ $message }}</span> @enderror
        </div>

        <fieldset class="min-w-0">
            <legend class="text-sm font-semibold">{{ __('expenses.classification') }}</legend>
            <div class="flex flex-wrap gap-x-5">
                @foreach ($canLandedCost ? ['operating', 'landed_cost'] : ['operating'] as $type)
                    <label for="expense-{{ $type }}" class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm lg:min-h-9.5">
                        <input id="expense-{{ $type }}" type="radio" name="expense-classification" wire:model="classification"
                               value="{{ $type }}" class="accent-primary">
                        {{ __('expenses.'.$type) }}
                    </label>
                @endforeach
            </div>
            @if ($canLandedCost)
                <p class="text-sm text-text-secondary">
                    <span x-cloak x-show="$wire.classification === 'operating'">{{ __('expenses.operating_hint') }}</span>
                    <span x-cloak x-show="$wire.classification === 'landed_cost'">{{ __('expenses.landed_cost_hint') }}</span>
                </p>
            @endif
            @error('classification') <p role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
        </fieldset>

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
            <summary>{{ __('expenses.optional_details') }}</summary>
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
                    <input x-bind:disabled="discardingUpload" x-ref="expenseAttachment" aria-invalid="{{ $errors->has('attachment') ? 'true' : 'false' }}" aria-describedby="expense-attachment-hint{{ $errors->has('attachment') ? ' expense-attachment-error' : '' }}" id="expense-attachment" type="file" wire:model="attachment" accept=".pdf,.jpg,.jpeg,.png" class="min-w-0 w-full text-sm text-text-secondary file:me-3 file:min-h-11 file:py-2 file:px-4 file:rounded-control file:border-0 file:text-sm file:font-semibold file:bg-primary-50 file:text-primary hover:file:bg-primary-100">
                    <div x-cloak x-show="uploading" role="status" class="mt-2 text-sm text-text-secondary">
                        <span>{{ __('documents.uploading') }}</span>
                        <progress max="100" x-bind:value="uploadProgress" aria-label="{{ __('documents.uploading') }}" class="block w-full"></progress>
                    </div>
                    <div x-cloak x-show="uploadFailed" class="mt-2 space-y-2">
                        <p :role="uploadFailed ? 'alert' : null" class="text-sm text-danger">{{ __('expenses.upload_failed_choice') }}</p>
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
                    <x-textarea-input id="expense-notes" wire:model="notes" rows="2" class="w-full"
                        :aria-invalid="$errors->has('notes') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('notes') ? 'expense-notes-error' : null" />
                    @error('notes') <span role="alert" id="expense-notes-error" class="text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>
        </details>

        <div class="expense-actions flex flex-wrap items-center justify-end gap-3 bg-surface pt-3">
            <a href="{{ $canViewExpenses ? route('expenses.index') : route('dashboard') }}"
               class="inline-flex min-h-11 items-center rounded-control bg-surface-soft px-4 font-semibold">{{ __('workflow.cancel') }}</a>
            <x-primary-button x-bind:disabled="calculation !== 'ready' || uploading || uploadFailed || discardingUpload" wire:loading.attr="disabled" wire:target="save" class="min-h-11 w-full sm:w-auto">
                <span wire:loading.remove wire:target="save">{{ __('expenses.record_expense') }}</span>
                <span wire:loading wire:target="save" role="status">{{ __('expenses.saving') }}</span>
            </x-primary-button>
        </div>
    </x-payment-entry-form>
</div>

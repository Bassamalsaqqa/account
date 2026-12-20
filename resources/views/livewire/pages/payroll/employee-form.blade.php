<div class="mx-auto max-w-3xl space-y-3" data-entry-form>
    <x-payment-entry-header :title="$publicId ? __('payroll.edit_employee') : __('payroll.create_employee')"
        :back-href="$publicId ? route('employees.show', $publicId) : route('employees.index')"
        :back-label="$publicId ? __('payroll.back_employee') : __('payroll.employees')" />

    <form data-entry-start="name" wire:submit="save" novalidate class="space-y-3 rounded-card border border-border bg-surface p-4 sm:p-5">
        <x-form-attention />
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="employee-name" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.name') }} *</label>
                <input aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" @if ($errors->has('name')) aria-describedby="employee-name-error" @endif id="employee-name" type="text" wire:model="name" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                @error('name') <span role="alert" id="employee-name-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>
            <div>
                <label for="employee-code" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.code') }} *</label>
                <input aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}" @if ($errors->has('code')) aria-describedby="employee-code-error" @endif id="employee-code" type="text" wire:model="code" dir="ltr" placeholder="EMP-001" class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" required>
                @error('code') <span role="alert" id="employee-code-error" class="text-xs text-danger">{{ $message }}</span> @enderror
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-3">
            <div>
                <label for="employee-phone" class="mb-1 block text-sm font-semibold">{{ __('payroll.phone') }} ({{ __('workflow.optional') }})</label>
                <x-text-input id="employee-phone" type="tel" wire:model="phone" dir="ltr" class="w-full text-base lg:text-sm tabular-nums"
                    :aria-invalid="$errors->has('phone') ? 'true' : 'false'" :aria-describedby="$errors->has('phone') ? 'employee-phone-error' : null" />
                @error('phone') <span id="employee-phone-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
            </div>
            <div>
                <label for="employee-hire-date" class="mb-1 block text-sm font-semibold">{{ __('payroll.hire_date') }}</label>
                <x-text-input id="employee-hire-date" type="date" dir="ltr" wire:model="hireDate" class="w-full text-base lg:text-sm tabular-nums"
                    :aria-invalid="$errors->has('hireDate') ? 'true' : 'false'" :aria-describedby="$errors->has('hireDate') ? 'employee-hire-date-error' : null" />
                @error('hireDate') <span id="employee-hire-date-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
            </div>
            <div class="self-end">
                <label for="employee-active" class="inline-flex min-h-11 min-w-11 items-center gap-2 cursor-pointer">
                    <input id="employee-active" type="checkbox" wire:model="active" class="size-5 rounded accent-primary"
                        aria-invalid="{{ $errors->has('active') ? 'true' : 'false' }}" @if ($errors->has('active')) aria-describedby="employee-active-error" @endif>
                    <span class="text-sm font-semibold">{{ __('payroll.active') }}</span>
                </label>
                @error('active') <p id="employee-active-error" role="alert" class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
        </div>

        @php($detailsOpen = $publicId || $errors->hasAny(['jobTitle', 'notes', 'defaultSalary', 'salaryCurrencyCode']) || filled($jobTitle) || filled($notes) || filled($defaultSalary))
        <details class="entry-options" data-entry-disclosure data-auto-open="{{ $detailsOpen ? '1' : '0' }}" @if ($detailsOpen) open @endif>
            <summary>{{ $canSalary ? __('payroll.job_and_salary') : __('payroll.job_and_notes') }}</summary>
            <div class="grid gap-3 pt-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="employee-job-title" class="mb-1 block text-sm font-semibold">{{ __('payroll.job_title') }}</label>
                    <x-text-input id="employee-job-title" type="text" wire:model="jobTitle" class="w-full text-base lg:text-sm"
                        :aria-invalid="$errors->has('jobTitle') ? 'true' : 'false'" :aria-describedby="$errors->has('jobTitle') ? 'employee-job-title-error' : null" />
                    @error('jobTitle') <span id="employee-job-title-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
                @if ($canSalary)
                    <div>
                        <label for="employee-default-salary" class="mb-1 block text-sm font-semibold">{{ __('payroll.salary') }}</label>
                        <x-text-input id="employee-default-salary" type="text" inputmode="decimal" dir="ltr" wire:model="defaultSalary" placeholder="0.00"
                            class="w-full text-base lg:text-sm font-mono tabular-nums" :aria-invalid="$errors->has('defaultSalary') ? 'true' : 'false'"
                            :aria-describedby="$errors->has('defaultSalary') ? 'employee-default-salary-error' : null" />
                        @error('defaultSalary') <span id="employee-default-salary-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="employee-salary-currency" class="mb-1 block text-sm font-semibold">{{ __('payroll.salary_currency') }}</label>
                        <x-select-input id="employee-salary-currency" wire:model="salaryCurrencyCode" dir="ltr" class="w-full"
                            :aria-invalid="$errors->has('salaryCurrencyCode') ? 'true' : 'false'" :aria-describedby="$errors->has('salaryCurrencyCode') ? 'employee-salary-currency-error' : null">
                            @foreach ($currencies as $currency)
                                <option value="{{ $currency->currency_code }}">{{ $currency->currency_code }}</option>
                            @endforeach
                        </x-select-input>
                        @error('salaryCurrencyCode') <span id="employee-salary-currency-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                    </div>
                @endif
                <div class="col-span-full">
                    <label for="employee-notes" class="mb-1 block text-sm font-semibold">{{ __('payroll.notes') }}</label>
                    <x-textarea-input id="employee-notes" wire:model="notes" rows="2" class="w-full"
                        :aria-invalid="$errors->has('notes') ? 'true' : 'false'" :aria-describedby="$errors->has('notes') ? 'employee-notes-error' : null" />
                    @error('notes') <span id="employee-notes-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
            </div>
        </details>
        <div class="flex justify-end border-t border-border pt-3">
            <x-primary-button wire:loading.attr="disabled" class="min-h-11 w-full sm:w-auto">
                <span wire:loading.remove wire:target="save">{{ $publicId ? __('payroll.save') : __('payroll.create_employee') }}</span>
                <span wire:loading wire:target="save" role="status">{{ __('payroll.saving') }}</span>
            </x-primary-button>
        </div>
    </form>
</div>

<div class="mx-auto max-w-4xl space-y-3" data-entry-form>
    @include('livewire.pages.payroll.partials.header', ['title' => __('payroll.create_salary_entry')])

    @if ($reviewRequired)
        <x-card>
            <p role="alert" class="font-semibold text-text-primary">{{ __('payroll.access_changed') }}</p>
            <x-primary-button type="button" wire:click="reviewSalary" wire:loading.attr="disabled" class="mt-3 min-h-11">
                {{ __('payroll.review_changed_salary') }}
            </x-primary-button>
        </x-card>
    @else
        <x-payment-entry-form data-entry-start="first">
            <x-form-attention />
            <div class="grid gap-3 sm:grid-cols-2">
                @include('livewire.pages.payroll.partials.employee', ['prefix' => 'salary-entry'])
                <div>
                    <label for="salary-entry-base-salary" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.base_salary') }} *</label>
                    <input id="salary-entry-base-salary"
                           type="text"
                           inputmode="decimal"
                           dir="ltr"
                           wire:model.live.debounce.300ms="baseSalary"
                           aria-invalid="{{ $errors->has('baseSalary') ? 'true' : 'false' }}"
                           @if ($errors->has('baseSalary')) aria-describedby="salary-entry-base-salary-error" @endif
                           placeholder="0.00"
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary"
                           required>
                    @error('baseSalary') <span id="salary-entry-base-salary-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="grid gap-3 {{ $currencyCode === $baseCurrency ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
                @include('livewire.pages.expenses.partials.currency', ['prefix' => 'salary-entry'])
                <div>
                    <label for="salary-entry-bonus" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.bonus') }}</label>
                    <input id="salary-entry-bonus"
                           type="text"
                           inputmode="decimal"
                           dir="ltr"
                           wire:model.live.debounce.300ms="bonus"
                           aria-invalid="{{ $errors->has('bonus') ? 'true' : 'false' }}"
                           @if ($errors->has('bonus')) aria-describedby="salary-entry-bonus-error" @endif
                           placeholder="0.00"
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary">
                    @error('bonus') <span id="salary-entry-bonus-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="salary-entry-deduction" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.deduction') }}</label>
                    <input id="salary-entry-deduction"
                           type="text"
                           inputmode="decimal"
                           dir="ltr"
                           wire:model.live.debounce.300ms="deduction"
                           aria-invalid="{{ $errors->has('deduction') ? 'true' : 'false' }}"
                           @if ($errors->has('deduction')) aria-describedby="salary-entry-deduction-error" @endif
                           placeholder="0.00"
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary">
                    @error('deduction') <span id="salary-entry-deduction-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label for="salary-entry-recognition-date" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.recognition_date') }} *</label>
                    <input id="salary-entry-recognition-date"
                           type="date" dir="ltr"
                           wire:model="recognitionDate"
                           aria-invalid="{{ $errors->has('recognitionDate') ? 'true' : 'false' }}"
                           @if ($errors->has('recognitionDate')) aria-describedby="salary-entry-recognition-date-error" @endif
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary"
                           required>
                    @error('recognitionDate') <span id="salary-entry-recognition-date-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="salary-entry-period-start" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.period_start') }} *</label>
                    <input id="salary-entry-period-start"
                           type="date" dir="ltr"
                           wire:model="periodStart"
                           aria-invalid="{{ $errors->has('periodStart') ? 'true' : 'false' }}"
                           @if ($errors->has('periodStart')) aria-describedby="salary-entry-period-start-error" @endif
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary"
                           required>
                    @error('periodStart') <span id="salary-entry-period-start-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="salary-entry-period-end" class="block text-sm font-semibold text-text-secondary mb-1">{{ __('payroll.period_end') }} *</label>
                    <input id="salary-entry-period-end"
                           type="date" dir="ltr"
                           wire:model="periodEnd"
                           aria-invalid="{{ $errors->has('periodEnd') ? 'true' : 'false' }}"
                           @if ($errors->has('periodEnd')) aria-describedby="salary-entry-period-end-error" @endif
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary"
                           required>
                    @error('periodEnd') <span id="salary-entry-period-end-error" role="alert" class="mt-1 block text-xs text-danger">{{ $message }}</span> @enderror
                </div>
            </div>

            @if ($employeeId && $canReadAdvances)
                @if ($availableAdvances)
                    <h2 x-show="calculation === 'ready'" class="text-base font-semibold">{{ __('payroll.available_advances') }}</h2>
                    @include('livewire.pages.payroll.partials.allocations', ['positions' => $availableAdvances, 'payment' => false])
                @else
                    <p x-show="calculation === 'ready'" class="text-sm text-text-secondary">{{ __('payroll.no_available_advances') }}</p>
                @endif
            @endif

            <dl x-show="calculation === 'ready'" role="status" aria-atomic="true" class="grid gap-3 border-y border-border py-3 text-sm wrap-anywhere sm:grid-cols-3">
                <div>
                    <dt class="text-text-secondary">{{ __('payroll.earned_salary') }}</dt>
                    <dd><bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewEarned) }} {{ $currencyCode }}</bdi></dd>
                </div>
                @if ($canReadAdvances)
                    <div>
                        <dt class="text-text-secondary">{{ __('payroll.advances_applied') }}</dt>
                        <dd><bdi dir="ltr" class="font-mono font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewApplied) }} {{ $currencyCode }}</bdi></dd>
                    </div>
                @endif
                <div>
                    <dt class="text-text-secondary">{{ __('payroll.net_payable') }}</dt>
                    @if ($previewNetPayable?->isNegative())
                        <dd class="text-danger">{{ __('payroll.reduce_deductions') }}</dd>
                    @else
                        <dd><bdi dir="ltr" class="text-xl font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($previewNetPayable) }} {{ $currencyCode }}</bdi></dd>
                    @endif
                </div>
            </dl>
            @include('livewire.pages.payroll.partials.notes-and-save', ['prefix' => 'salary-entry', 'submitLabel' => __('payroll.record_entry')])
        </x-payment-entry-form>
    @endif
</div>

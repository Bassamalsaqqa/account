<div class="mx-auto max-w-4xl space-y-3" data-entry-form>
    @include('livewire.pages.payroll.partials.header', ['title' => __('payroll.create_salary_payment')])

    @if (! $canReadSalary)
        <p role="status" class="rounded-control border border-border bg-surface p-4 text-sm">{{ __('payroll.salary_restricted') }}</p>
    @else
        <x-payment-entry-form data-entry-start="first">
            <x-form-attention />
            <div class="grid gap-3 sm:grid-cols-2">
                @include('livewire.pages.payroll.partials.employee', ['prefix' => 'salary-payment'])
                <div>
                    <label for="salary-payment-date" class="mb-1 block text-sm font-semibold">{{ __('payroll.payment_date') }} *</label>
                    <x-text-input id="salary-payment-date" type="date" dir="ltr" wire:model="paymentDate" required
                        :aria-invalid="$errors->has('paymentDate') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('paymentDate') ? 'salary-payment-date-error' : null"
                        class="w-full text-base lg:text-sm tabular-nums" />
                    @error('paymentDate') <span id="salary-payment-date-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
            </div>
            <div class="grid gap-3 {{ $currencyCode === $baseCurrency ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}">
                <div x-show="calculation === 'ready'" role="status" aria-atomic="true" class="wrap-anywhere">
                    <span class="mb-1 block text-sm font-semibold">{{ __('payroll.paying_now') }}</span>
                    <bdi dir="ltr" class="text-2xl font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unpaidEntries ? $totalAllocated : null) }} {{ $currencyCode }}</bdi>
                </div>
                @include('livewire.pages.expenses.partials.currency', ['prefix' => 'salary-payment'])
            </div>

            @if ($unpaidEntries)
                @include('livewire.pages.payroll.partials.allocations', ['positions' => $unpaidEntries, 'payment' => true])
            @else
                <p x-show="calculation === 'ready'" role="status" class="text-sm text-text-secondary">{{ $employeeId ? __('payroll.no_unpaid_entries') : __('payroll.choose_employee') }}</p>
            @endif

            @include('livewire.pages.expenses.partials.outgoing-payment', ['prefix' => 'salary-payment'])
            @include('livewire.pages.payroll.partials.notes-and-save', ['prefix' => 'salary-payment', 'submitLabel' => __('payroll.record_payment')])
        </x-payment-entry-form>
    @endif
</div>

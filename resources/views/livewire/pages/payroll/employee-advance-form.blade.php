<div class="mx-auto max-w-4xl space-y-3" data-entry-form>
    @include('livewire.pages.payroll.partials.header', ['title' => __('payroll.create_advance')])

    @if ($reviewRequired)
        <x-card>
            <p role="alert" class="font-semibold text-text-primary">{{ __('payroll.advance_access_changed') }}</p>
            <x-primary-button type="button" wire:click="reviewAdvance" wire:loading.attr="disabled" class="mt-3 min-h-11">
                {{ __('payroll.review_advance_amount') }}
            </x-primary-button>
        </x-card>
    @else
        <form data-entry-start="amount" wire:submit="save" novalidate class="space-y-4 rounded-card border border-border bg-surface p-4 sm:p-5">
            <x-form-attention />
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="employee-advance-amount" class="mb-1 block text-sm font-semibold">
                        {{ __('payroll.advance_amount') }} (<bdi dir="ltr">{{ $currencyCode }}</bdi>) *
                    </label>
                    <x-text-input id="employee-advance-amount" type="text" inputmode="decimal" dir="ltr" wire:model="amount" placeholder="0.00"
                        required class="w-full font-mono text-base font-bold tabular-nums"
                        :aria-invalid="$errors->has('amount') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('amount') ? 'employee-advance-amount-error' : null" />
                    @error('amount') <span id="employee-advance-amount-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
                @include('livewire.pages.payroll.partials.employee', ['prefix' => 'employee-advance'])
            </div>
            <div class="grid gap-3 {{ $currencyCode === $baseCurrency ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}">
                <div>
                    <label for="employee-advance-date" class="mb-1 block text-sm font-semibold">{{ __('payroll.advance_date') }} *</label>
                    <x-text-input id="employee-advance-date" type="date" wire:model="advanceDate" dir="ltr" required class="w-full text-base lg:text-sm tabular-nums"
                        :aria-invalid="$errors->has('advanceDate') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('advanceDate') ? 'employee-advance-date-error' : null" />
                    @error('advanceDate') <span id="employee-advance-date-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
                </div>
                @include('livewire.pages.expenses.partials.currency', ['prefix' => 'employee-advance'])
            </div>
            @include('livewire.pages.expenses.partials.outgoing-payment', ['prefix' => 'employee-advance'])
            @include('livewire.pages.payroll.partials.notes-and-save', ['prefix' => 'employee-advance', 'submitLabel' => __('payroll.create_advance')])
        </form>
    @endif
</div>

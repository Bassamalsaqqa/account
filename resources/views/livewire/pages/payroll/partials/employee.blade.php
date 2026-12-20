<div class="min-w-0">
    <label for="{{ $prefix }}-employee" class="mb-1 block text-sm font-semibold">{{ __('payroll.employee') }} *</label>
    <x-select-input id="{{ $prefix }}-employee" wire:model.live="employeeId" required class="w-full"
        :aria-invalid="$errors->has('employeeId') ? 'true' : 'false'"
        :aria-describedby="$errors->has('employeeId') ? $prefix.'-employee-error' : null">
        <option value="">{{ __('payroll.select_employee') }}</option>
        @foreach ($employees as $employee)
            <option value="{{ $employee->id }}">{{ $employee->name }} ({{ $employee->code }})@if ($employee->trashed()) — {{ __('payroll.archived') }}@elseif (! $employee->active) — {{ __('payroll.inactive') }}@endif</option>
        @endforeach
    </x-select-input>
    @error('employeeId') <span id="{{ $prefix }}-employee-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
</div>

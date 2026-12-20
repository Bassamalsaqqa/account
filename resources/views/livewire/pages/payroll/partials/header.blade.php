@can('employees.view')
    @php($backEmployee = $backEmployee ?? (isset($employeePublicId) ? $employees->firstWhere('public_id', $employeePublicId)?->public_id : null))
    <x-payment-entry-header :title="$title"
        :back-href="$backEmployee ? route('employees.show', $backEmployee) : route('employees.index')"
        :back-label="$backEmployee ? __('payroll.back_employee') : __('payroll.employees')" />
@else
    <x-payment-entry-header :title="$title" :back-href="route('dashboard')" :back-label="__('dashboard.home')" />
@endcan

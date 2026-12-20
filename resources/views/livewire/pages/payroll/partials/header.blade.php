@php($origin = $employeePublicId ? $employees->firstWhere('public_id', $employeePublicId) : null)
<x-payment-entry-header :title="$title"
    :back-href="$origin ? route('employees.show', $origin->public_id) : route('employees.index')"
    :back-label="$origin ? __('payroll.back_employee') : __('payroll.employees')" />

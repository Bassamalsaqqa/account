<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Payroll\Concerns;

use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\Employee;

trait CompletesPayrollForms
{
    use AuthorizesMoneyPages;

    private function finishForEmployee(Employee|int $employee, string $message): void
    {
        $publicId = null;
        if ($this->canMoney('employees.view')) {
            $publicId = $employee instanceof Employee ? $employee->public_id : Employee::withTrashed()
                ->where('company_id', $this->pageCompanyId)->whereKey($employee)->value('public_id');
        }

        session()->flash('success', __($message));
        $this->redirect($publicId ? route('employees.show', $publicId) : route('dashboard'), navigate: true);
    }
}

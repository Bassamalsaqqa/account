<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\IssueCheckAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

abstract class PaymentRetryTestCase extends Phase7TestCase
{
    protected const SOURCES = ['expense', 'employee_advance', 'salary_payment'];

    private ?int $salaryEntryId = null;

    /** @return array{class-string, array<string, mixed>} */
    protected function paymentRequest(string $source, string $method, string $key, string $amount = '12.50'): array
    {
        $data = [
            'currency_code' => 'USD', 'exchange_rate' => '3.5', 'amount' => $amount,
            'idempotency_key' => $key, 'payment_method' => $method,
            'money_account_id' => $method === 'cash' ? $this->usdCashAccount->id : $this->usdBankAccount->id,
        ];
        if ($source === 'expense') {
            $data += ['expense_date' => '2026-10-02', 'category_id' => $this->operatingCategory->id, 'description' => 'Electricity'];
            $action = PostExpenseAction::class;
        } elseif ($source === 'employee_advance') {
            $data += ['advance_date' => '2026-10-02', 'employee_id' => $this->employee->id];
            $action = PostEmployeeAdvanceAction::class;
        } else {
            // Leave enough unpaid for a duplicate to post if the key check is missing.
            $this->salaryEntryId ??= app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
                'employee_id' => $this->employee->id, 'recognition_date' => '2026-10-01',
                'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
                'currency_code' => 'USD', 'exchange_rate' => '3.5', 'base_salary' => '200',
                'idempotency_key' => 'salary-for-retries',
            ])->id;
            $data += [
                'payment_date' => '2026-10-02', 'employee_id' => $this->employee->id,
                'allocations' => [['salary_entry_id' => $this->salaryEntryId, 'allocated_amount' => $amount]],
            ];
            $action = PostSalaryPaymentAction::class;
        }

        if ($method === 'check') {
            $data += ['source_type' => $source, 'bank_name' => 'Test Bank', 'check_number' => 'CHK-'.$key];
            $action = IssueCheckAction::class;
        }

        return [$action, $data];
    }

    protected function submitPayment(string $action, array $data): Model
    {
        return app($action)->execute($this->company, $this->owner, $data);
    }

    /** @return array<string, string> */
    protected function paymentHistory(): array
    {
        $rows = [];
        foreach (['document_sequences', 'expenses', 'employee_advances', 'salary_payments', 'salary_payment_allocations',
            'checks', 'check_events', 'posting_batches', 'posting_lines', 'audit_events'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }
}

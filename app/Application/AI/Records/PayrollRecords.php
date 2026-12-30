<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LedgerAccount;
use App\Models\MoneyAccount;
use App\Models\PlatformOperatorGrant;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\MoneyAccountLedger;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class PayrollRecords implements PostedRecord
{
    use ResolvesRecord;

    public const ACTIONS = ['employee.advance', 'salary.entry', 'salary.payment'];

    private const WRITE = [
        'employee.advance' => 'payroll.advance.manage',
        'salary.entry' => 'payroll.salary.post',
        'salary.payment' => 'payroll.salary.pay',
    ];

    /** @param list<string> $permissions
     * @return list<string> */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (app(SupportViewContext::class)->active() || ! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || ! in_array('employees.view', $permissions, true)
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')
            || (! $viewOnly && (! RecordProfile::Payroll->enabled() || $who->company->base_currency_code !== 'ILS'
                || ! in_array('ai.assistant.use', $permissions, true)))) {
            return [];
        }

        if (! $viewOnly) {
            try {
                if (app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($who->company, 'ILS', lockForUpdate: true) !== 2) {
                    return [];
                }
            } catch (InvalidArgumentException) {
                return [];
            }
        }

        $cash = in_array('money.cash.view', $permissions, true);
        $salary = in_array('payroll.salary.view', $permissions, true);
        $advance = in_array('payroll.advance.manage', $permissions, true);

        return array_values(array_filter(self::ACTIONS, static fn (string $action) => ($viewOnly || in_array(self::WRITE[$action], $permissions, true))
            && ($action === 'salary.entry' || $cash) && ($salary || ($action === 'employee.advance' && $advance))));
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, 'employees.view');
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor);
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
            app(TenantWriteAccess::class)->assertWritable($company->id);
            if ($company->base_currency_code !== 'ILS'
                || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS', lockForUpdate: true) !== 2) {
                throw new InvalidArgumentException;
            }
        }

        return $company;
    }

    /** @param array<string,mixed> $form
     * @param array<string,string>|null $expectedEmployee
     * @return array<string,mixed> */
    public function prepare(AssistantIdentity $who, string $action, array $form, ?array $expectedEmployee = null): array
    {
        $company = $this->authorize($who, $action);
        $date = now($company->timezone)->toDateString();
        $form = PayrollForm::normalize($action, $form);
        try {
            $employee = self::exact(Employee::where('company_id', $company->id)->where('active', true)
                ->select(['id', 'company_id', 'public_id', 'code', 'name']), 'code', $form['employee_code']);
            $identity = ['id' => $employee->public_id, 'code' => $employee->code, 'label' => PayrollForm::text($employee->name, 255)];
        } catch (InvalidArgumentException $error) {
            throw $expectedEmployee === null ? $error : AssistantFault::stale();
        }
        if ($expectedEmployee !== null && $identity !== $expectedEmployee) {
            throw AssistantFault::stale();
        }
        $account = isset($form['account']) ? self::cash($company->id, $form['account']) : null;
        $earned = $net = null;
        if ($action === 'employee.advance') {
            $matches = $employee->advances()->where(['advance_date' => $date, 'currency_code' => 'ILS', 'amount' => $form['amount']])
                ->lockForUpdate()->get();
        } elseif ($action === 'salary.entry') {
            if ($form['period_end'] > $date) {
                throw new InvalidArgumentException;
            }
            $matches = $employee->salaryEntries()
                ->where('period_start', '<=', $form['period_end'])->where('period_end', '>=', $form['period_start'])
                ->lockForUpdate()->get();
            [$earned, $net] = PayrollForm::totals($form);
        }
        foreach ($matches ?? [] as $prior) {
            if ($prior->status !== 'reversed') {
                throw new InvalidArgumentException;
            }
            PayrollHistory::validate($prior, $date);
        }
        [$advance, $salary, $source] = PayrollHistory::selection($employee, $form, $date);
        $terms = ['form' => $form, 'employee' => $identity, 'currency' => 'ILS', 'date' => $date,
            'account' => $account ? ['id' => $account->public_id, 'label' => $form['account']] : null,
            'advance' => $advance, 'salary' => $salary, 'earned' => $earned, 'net' => $net];
        self::distinct($who, $terms);
        $private = ['company' => $company->id, 'employee' => $employee->id, 'account' => $account?->id,
            'account_version' => self::version($account), 'source' => $source, 'ledgers' => self::routes($company->id, $action, $account)];

        return compact('action', 'terms', 'private');
    }

    private static function cash(int $company, string $name): MoneyAccount
    {
        $matches = MoneyAccount::where(['company_id' => $company, 'account_type' => 'cash', 'currency_code' => 'ILS', 'is_active' => true])
            ->where(fn ($query) => $query->where('name_ar', $name)->orWhere('name_en', $name))->limit(2)->lockForUpdate()->get();
        $account = $matches->first();
        if (! $account || $matches->count() !== 1 || ! in_array($name, [$account->name_ar, $account->name_en], true)) {
            throw new InvalidArgumentException;
        }

        return $account;
    }

    /** @return array<string,?string> */
    private static function routes(int $company, string $action, ?MoneyAccount $account): array
    {
        $keys = match ($action) {
            'employee.advance' => ['employee_advances'],
            'salary.entry' => ['salary_expense', 'employee_advances', 'salary_payable'],
            'salary.payment' => ['salary_payable'],
            default => throw new InvalidArgumentException,
        };
        $routes = [];
        if ($account) {
            $keys[] = 'cash_control';
            $ledger = LedgerAccount::where('company_id', $company)->whereKey($account->ledger_account_id)->lockForUpdate()->first();
            $routes['cash'] = self::version($ledger);
        }
        foreach ($keys as $key) {
            $routes[$key] = self::version(self::exact(LedgerAccount::where('company_id', $company)->where('active', true), 'system_key', $key));
        }
        if ($account) {
            app(MoneyAccountLedger::class)->validate($account, true);
        }

        return $routes;
    }

    /** @param array<string,mixed> $terms */
    private static function distinct(AssistantIdentity $who, array $terms, ?string $result = null): void
    {
        $ids = [$who->company->public_id, $who->actor->public_id, $terms['employee']['id'] ?? null];
        foreach (['account', 'advance', 'salary'] as $field) {
            if (isset($terms[$field])) {
                $ids[] = $terms[$field]['id'] ?? null;
            }
        }
        if ($result !== null) {
            $ids[] = $result;
        }
        foreach ($ids as $id) {
            self::requireId($id);
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException;
        }
    }

    /** @param array<string,mixed> $oldQuote
     * @param array<string,mixed> $newQuote */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        if ($oldQuote['action'] !== $newQuote['action'] || $oldQuote['private'] !== $newQuote['private']) {
            throw AssistantFault::stale();
        }
        foreach (['date', 'employee', 'account', 'currency'] as $field) {
            if ($oldQuote['terms'][$field] !== $newQuote['terms'][$field]) {
                throw AssistantFault::stale();
            }
        }
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return PayrollHistory::evidence($company, $key) !== [];
    }

    /** @param array<string,mixed> $quote
     * @return array{id:string,number:string} */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::Payroll);
        $company = $this->authorize($who, $quote['action']);
        $terms = $quote['terms'];
        $form = $terms['form'];
        $private = $quote['private'];
        if (now($company->timezone)->toDateString() !== $terms['date']) {
            throw AssistantFault::stale();
        }
        $data = ['idempotency_key' => $key, 'employee_id' => $private['employee'], 'currency_code' => 'ILS', 'exchange_rate' => '1'];
        if ($quote['action'] === 'salary.entry') {
            $data += ['recognition_date' => $terms['date'], 'period_start' => $form['period_start'], 'period_end' => $form['period_end'],
                'base_salary' => $form['base_salary'], 'bonus' => $form['bonus'], 'deduction' => $form['deduction'],
                'advances' => $terms['advance'] === null ? [] : [['advance_id' => $private['source']['id'], 'allocated_amount' => $form['advance_amount']]]];
            $entry = app(PostSalaryEntryAction::class)->execute($company, $who->actor, $data);

            return ['id' => $entry->public_id, 'number' => $entry->salary_number];
        }
        $data += ['amount' => $form['amount'], 'payment_method' => 'cash', 'money_account_id' => $private['account']];
        if ($quote['action'] === 'employee.advance') {
            $advance = app(PostEmployeeAdvanceAction::class)->execute($company, $who->actor, $data + ['advance_date' => $terms['date']]);

            return ['id' => $advance->public_id, 'number' => $advance->advance_number];
        }
        $payment = app(PostSalaryPaymentAction::class)->execute($company, $who->actor, $data + ['payment_date' => $terms['date'],
            'allocations' => [['salary_entry_id' => $private['source']['id'], 'allocated_amount' => $form['amount']]]]);

        return ['id' => $payment->public_id, 'number' => $payment->payment_number];
    }

    /** @param array<string,mixed> $terms
     * @param array<string,mixed> $record */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        $company = $this->authorize($who, $action, true);
        try {
            if (! isset($record['id'], $record['number']) || ! is_array($terms['form'] ?? null)) {
                throw AssistantFault::unavailable();
            }
            self::distinct($who, $terms, $record['id']);
            PayrollForm::text($record['number'], 120);

            return PayrollHistory::verify($who, $action, $terms, $record, $key, now($company->timezone)->toDateString());
        } catch (InvalidArgumentException|\TypeError) {
            throw AssistantFault::unavailable();
        }
    }
}

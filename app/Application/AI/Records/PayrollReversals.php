<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Payroll\ReverseEmployeeAdvanceAction;
use App\Actions\Payroll\ReverseSalaryEntryAction;
use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\TenantWriteAccess;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\MoneyAccount;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\MoneyAccountLedger;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PayrollReversals implements PostedRecord
{
    use ResolvesRecord;

    public const ACTIONS = ['employee.advance.reverse', 'salary.entry.reverse', 'salary.payment.reverse'];

    private ?string $pendingProof = null;

    /** @param array<string,mixed> $form
     * @return array{number:string,reason:string} */
    public static function normalize(array $form): array
    {
        if (count($form) !== 2) {
            throw new InvalidArgumentException;
        }

        return ['number' => PayrollForm::text($form['number'] ?? null, 120), 'reason' => PayrollForm::text($form['reason'] ?? null, 200)];
    }

    /** @param list<string> $permissions
     * @return list<string> */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! $viewOnly) {
            if (! RecordProfile::PayrollReversals->enabled() || ! in_array('ai.assistant.use', $permissions, true)
                || $who->company->base_currency_code !== 'ILS') {
                return [];
            }
            try {
                if (app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($who->company, 'ILS', lockForUpdate: true) !== 2) {
                    return [];
                }
            } catch (InvalidArgumentException) {
                return [];
            }
        }

        // Salary reversal and original posting are separate grants. Retain the original read boundary.
        $readable = app(PayrollRecords::class)->available($who, $permissions, true);
        $actions = [];
        foreach ($readable as $source) {
            $grant = $source === 'employee.advance' ? 'payroll.advance.manage' : 'payroll.salary.reverse';
            if ($viewOnly || in_array($grant, $permissions, true)) {
                $actions[] = $source.'.reverse';
            }
        }

        return $actions;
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
     * @param array<string,mixed>|null $previousQuote
     * @return array<string,mixed> */
    public function prepare(AssistantIdentity $who, string $action, array $form, ?array $previousQuote = null): array
    {
        $company = $this->authorize($who, $action);
        if ($previousQuote !== null && ($previousQuote['action'] !== $action
            || $previousQuote['terms']['source']['number'] !== ($form['number'] ?? null))) {
            throw AssistantFault::stale();
        }
        $date = now($company->timezone)->toDateString();
        try {
            [$source, $terms, $proof] = self::original($who, $action, $form, $date);
            $employee = self::exact(Employee::where('company_id', $company->id)->where('active', true)
                ->select(['id', 'public_id', 'code', 'name']), 'code', $terms['employee']['code']);
            if ($employee->id !== $source->employee_id || $employee->public_id !== $terms['employee']['id']
                || $employee->name !== $terms['employee']['label']) {
                throw new InvalidArgumentException;
            }

            $cash = null;
            if (! $source instanceof SalaryEntry) {
                $label = $terms['account']['label'];
                $matches = MoneyAccount::where(['company_id' => $company->id, 'account_type' => 'cash', 'is_active' => true, 'currency_code' => 'ILS'])
                    ->where(fn ($query) => $query->where('name_ar', $label)->orWhere('name_en', $label))->limit(2)->lockForUpdate()->get();
                $cash = $matches->first();
                if (! $cash || $matches->count() !== 1 || $cash->id !== $source->money_account_id
                    || $cash->public_id !== $terms['account']['id'] || ! in_array($label, [$cash->name_ar, $cash->name_en], true)) {
                    throw new InvalidArgumentException;
                }
                app(MoneyAccountLedger::class)->validate($cash, true);
            }
            $private = ['proof' => $proof, 'source' => self::version($source), 'account' => self::version($cash),
                'dependencies' => self::dependencies($source, $terms, $date)];
        } catch (InvalidArgumentException $error) {
            throw $previousQuote === null ? $error : AssistantFault::stale();
        }

        return compact('action', 'terms', 'private');
    }

    /** @param array<string,mixed> $oldQuote
     * @param array<string,mixed> $newQuote */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        unset($oldQuote['terms']['form']['reason'], $newQuote['terms']['form']['reason']);
        if ($oldQuote !== $newQuote) {
            throw AssistantFault::stale();
        }
    }

    /** Canonical inverse keys identify the original batch, so the committed operation owns the assistant key. */
    public static function hasEvidence(int $company, string $key): bool
    {
        $prefix = RecordWorkflows::key('');

        return str_starts_with($key, $prefix) && DB::table('assistant_operations')
            ->where('company_id', $company)->where('request_key', substr($key, strlen($prefix)))
            ->whereIn('action_family', self::ACTIONS)->lockForUpdate()->first() !== null;
    }

    private static function source(int $company, string $action, string $number): EmployeeAdvance|SalaryEntry|SalaryPayment
    {
        return match ($action) {
            'employee.advance.reverse' => self::exact(EmployeeAdvance::where('company_id', $company), 'advance_number', $number),
            'salary.entry.reverse' => self::exact(SalaryEntry::where('company_id', $company), 'salary_number', $number),
            'salary.payment.reverse' => self::exact(SalaryPayment::where('company_id', $company), 'payment_number', $number),
            default => throw new InvalidArgumentException,
        };
    }

    /**
     * Resolve the receipt from the canonical posting key, never from an operator-supplied reference.
     *
     * @param  array<string,mixed>  $form
     * @return array{EmployeeAdvance|SalaryEntry|SalaryPayment,array<string,mixed>,string}
     */
    private static function original(AssistantIdentity $who, string $action, array $form, string $date, ?string $inverse = null): array
    {
        if (! StockCorrectionForm::validDate($date)) {
            throw new InvalidArgumentException;
        }
        $form = self::normalize($form);
        $number = $form['number'];
        $source = self::source($who->company->id, $action, $number);
        $prefix = RecordWorkflows::key('');
        if ($source->created_by !== $who->actor->id || ! str_starts_with($source->idempotency_key, $prefix)
            || $source->status !== ($inverse === null ? 'posted' : 'reversed')) {
            throw new InvalidArgumentException;
        }
        $request = substr($source->idempotency_key, strlen($prefix));
        $row = DB::table('assistant_operations')->where($who->ids())->where('request_key', $request)->lockForUpdate()->first();
        if (! $row || $row->request_key !== $request
            || $row->workspace !== $who->workspace() || $row->channel !== $who->channel || $row->action_family.'.reverse' !== $action) {
            throw new InvalidArgumentException;
        }
        $saved = RecordReceipt::verified($who, $row);
        $record = $saved['card']['record'];
        $original = $saved['terms'];
        if ($record !== ['id' => $source->public_id, 'number' => $number] || $original['date'] > $date
            || count(array_unique([$request, $row->client_event_id, $row->operation_ref, $row->review_ref])) !== 4
            || ! DB::table('assistant_operation_requests')->where($who->ids())->where(['request_key' => $request,
                'operation_ref' => $row->operation_ref, 'revision' => $row->revision])->lockForUpdate()->first()
            || RecordWorkflows::lifecycle(app(PayrollRecords::class), $who, $row->action_family, $original, $record, $request, []) !== $source->status) {
            throw AssistantFault::unavailable();
        }

        $target = $original['advance'] ?? $original['salary'];
        $amount = $original['net'] ?? $original['form']['amount'];
        $allocation = null;
        if ($target !== null) {
            $release = $original['form']['advance_amount'] ?? $amount;
            if (! BigDecimal::of($target['outstanding'])->minus($target['remaining'])->isEqualTo($release)) {
                throw AssistantFault::unavailable();
            }
            $allocation = ['id' => $target['id'], 'number' => $target['number'], 'amount' => $release];
        }
        $terms = ['form' => $form, 'date' => $date, 'currency' => 'ILS',
            'source' => $record + ['date' => $original['date']], 'employee' => $original['employee'], 'account' => $original['account'],
            'amount' => $amount, 'period' => $source instanceof SalaryEntry ? ['start' => $original['form']['period_start'],
                'end' => $original['form']['period_end'], 'earned' => $original['earned']] : null, 'allocation' => $allocation];
        // PayrollRecords has already proved all source IDs distinct.
        if ($inverse !== null) {
            self::requireId($inverse);
            if (in_array($inverse, [$who->company->public_id, $who->actor->public_id, $record['id'], $terms['employee']['id'],
                $terms['account']['id'] ?? null, $allocation['id'] ?? null], true)) {
                throw AssistantFault::unavailable();
            }
        }

        return [$source, $terms, hash('sha256', $row->sealed_receipt)];
    }

    /**
     * Bind all consumers, including releases made after review, and the balance being restored.
     * Historical reads use PayrollHistory's posting boundary instead of today's balance.
     *
     * @param  array<string,mixed>  $terms
     */
    private static function dependencies(EmployeeAdvance|SalaryEntry|SalaryPayment $source, array $terms, string $date): string
    {
        $versions = [];
        if (! $source instanceof SalaryPayment) {
            $versions[] = self::consumers($source, $date, true);
        }
        if ($terms['allocation'] !== null) {
            $target = $source instanceof SalaryPayment
                ? self::exact(SalaryEntry::where('company_id', $source->company_id), 'public_id', $terms['allocation']['id'])
                : self::exact(EmployeeAdvance::where('company_id', $source->company_id), 'public_id', $terms['allocation']['id']);
            if ($target->status !== 'posted') {
                throw new InvalidArgumentException;
            }
            $versions[] = self::version($target);
            $versions[] = self::consumers($target, $date, false);
        }
        $salary = $source instanceof SalaryEntry ? $source : ($target ?? null);
        if ($salary instanceof SalaryEntry) {
            $overlaps = SalaryEntry::where(['company_id' => $salary->company_id, 'employee_id' => $salary->employee_id])
                ->whereKeyNot($salary->id)->where('period_start', '<=', $salary->getRawOriginal('period_end'))
                ->where('period_end', '>=', $salary->getRawOriginal('period_start'))->orderBy('id')->lockForUpdate()->get();
            foreach ($overlaps as $other) {
                if ($other->status !== 'reversed' || $other->reversal_posting_batch_id >= $salary->posting_batch_id) {
                    throw new InvalidArgumentException;
                }
                PayrollHistory::validate($other, $salary->getRawOriginal('recognition_date'));
                $versions[] = self::version($other);
            }
        }

        return hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<mixed>> */
    private static function consumers(EmployeeAdvance|SalaryEntry $target, string $date, bool $mustBeReleased): array
    {
        $advance = $target instanceof EmployeeAdvance;
        $relation = $advance ? 'salaryEntry' : 'salaryPayment';
        $rows = ($advance ? $target->salaryAdvanceAllocations() : $target->paymentAllocations())
            ->with([$relation => fn ($query) => $query->where('company_id', $target->company_id)->lockForUpdate()])
            ->orderBy('id')->lockForUpdate()->get();
        $balance = BigDecimal::of($target instanceof EmployeeAdvance ? $target->amount : $target->net_payable);
        $versions = [];
        foreach ($rows as $row) {
            $parent = $row->getRelation($relation);
            if (! $parent || $row->company_id !== $target->company_id || $parent->company_id !== $target->company_id) {
                throw AssistantFault::unavailable();
            }
            if ($mustBeReleased && $parent->status !== 'reversed') {
                throw new InvalidArgumentException;
            }
            PayrollHistory::validate($parent, $date);
            if ($parent->status === 'posted') {
                $balance = $balance->minus($row->allocated_amount);
            }
            $versions[] = [self::version($row), self::version($parent), self::version($parent->reversalPostingBatch()->lockForUpdate()->first())];
        }
        if ($balance->isNegative()) {
            throw AssistantFault::unavailable();
        }

        return $versions;
    }

    /** @param array<string,mixed> $quote
     * @return array{id:string,number:string} */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::PayrollReversals);
        $company = $this->authorize($who, $quote['action']);
        $terms = $quote['terms'];
        $source = self::source($company->id, $quote['action'], $terms['source']['number']);
        // Ordinary reverse actions intentionally replay an existing inverse. Never adopt one here.
        if ($source->status !== 'posted' || $source->reversal_posting_batch_id !== null || $source->idempotency_key === $key
            || self::version($source) !== $quote['private']['source'] || now($company->timezone)->toDateString() !== $terms['date']) {
            throw AssistantFault::stale();
        }
        $reason = $terms['form']['reason'];
        $result = match (true) {
            $source instanceof EmployeeAdvance => app(ReverseEmployeeAdvanceAction::class)->execute($source, $who->actor, $reason, $terms['date']),
            $source instanceof SalaryEntry => app(ReverseSalaryEntryAction::class)->execute($source, $who->actor, $reason, $terms['date']),
            default => app(ReverseSalaryPaymentAction::class)->execute($source, $who->actor, $reason, $terms['date']),
        };
        $inverse = $result->reversalPostingBatch()->where('company_id', $company->id)->lockForUpdate()->first();
        if (! $inverse) {
            throw AssistantFault::unavailable();
        }

        $record = ['id' => $inverse->public_id, 'number' => $terms['source']['number']];
        $this->pendingProof = self::proof($who, $quote['action'], $terms, $record, $key);

        return $record;
    }

    /** @param array<string,mixed> $terms
     * @param array<string,mixed> $record */
    private static function proof(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        return hash('sha256', json_encode([$who->ids(), $who->workspace(), $action, $terms, $record, $key], JSON_THROW_ON_ERROR));
    }

    /** The canonical journal key cannot prove which assistant approval produced it.
     * @param array<string,mixed> $terms
     * @param array<string,mixed> $record */
    private function requireApproval(AssistantIdentity $who, string $action, array $terms, array $record, string $key): void
    {
        $pending = $this->pendingProof;
        $this->pendingProof = null;
        if ($pending !== null && $pending === self::proof($who, $action, $terms, $record, $key)) {
            return;
        }
        $row = DB::table('assistant_operations')->where($who->ids())->where('action_family', $action)
            ->where('request_key', substr($key, strlen(RecordWorkflows::key(''))))->lockForUpdate()->first();
        if (! $row || RecordWorkflows::key($row->request_key) !== $key) {
            throw AssistantFault::unavailable();
        }
        $saved = RecordReceipt::verified($who, $row);
        if ($saved['terms'] !== $terms || $saved['card']['record'] !== $record) {
            throw AssistantFault::unavailable();
        }
    }

    /** @param array<string,mixed> $terms
     * @param array<string,mixed> $record */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        $company = $this->authorize($who, $action, true);
        try {
            $this->requireApproval($who, $action, $terms, $record, $key);
            if (! isset($record['id'], $terms['date'], $terms['form']) || $terms['date'] > now($company->timezone)->toDateString()
                || StockEvidence::exists($company->id, $key)) {
                throw AssistantFault::unavailable();
            }
            [$source, $expected] = self::original($who, $action, $terms['form'], $terms['date'], $record['id']);
            $inverse = $source->reversalPostingBatch()->where('company_id', $company->id)->lockForUpdate()->first();
            if (! $inverse || $source->idempotency_key === $key || $terms !== $expected
                || $record !== ['id' => $inverse->public_id, 'number' => $expected['source']['number']]
                || $source->reversed_by !== $who->actor->id || $source->reversal_reason !== $expected['form']['reason']
                || $inverse->getRawOriginal('posting_date') !== $expected['date']) {
                throw AssistantFault::unavailable();
            }

            return 'posted';
        } catch (InvalidArgumentException|\TypeError) {
            throw AssistantFault::unavailable();
        }
    }
}

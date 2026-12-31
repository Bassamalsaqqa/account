<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Domain\Accounting\Exceptions\ImmutableRecordException;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\MoneyAccount;
use App\Models\PostingBatch;
use App\Models\SalaryAdvanceAllocation;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use App\Models\SalaryPaymentAllocation;
use App\Services\Phase7\Phase7History;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final class PayrollHistory
{
    use ResolvesRecord;

    private const MODELS = [
        'employee.advance' => EmployeeAdvance::class,
        'salary.entry' => SalaryEntry::class,
        'salary.payment' => SalaryPayment::class,
    ];

    /** @return array<string,list<int>> */
    public static function evidence(int $company, string $key): array
    {
        $found = [];
        foreach (self::MODELS as $action => $model) {
            $ids = $model::where('company_id', $company)->where(fn ($query) => $query
                ->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':%'))
                ->limit(2)->lockForUpdate()->pluck('id')->all();
            if ($ids) {
                $found[$action] = $ids;
            }
        }

        return $found;
    }

    public static function validate(EmployeeAdvance|SalaryEntry|SalaryPayment $item, ?string $cutoff): void
    {
        $inverse = self::document($item, $cutoff);
        if ($inverse && ! $item instanceof SalaryPayment) {
            self::allocations($item, $cutoff, $inverse);
        }
    }

    /** The original receipt proves the source and its releases. Also prove siblings present at reversal. */
    public static function validateInverse(EmployeeAdvance|SalaryEntry|SalaryPayment $source, ?string $targetId, PostingBatch $inverse): void
    {
        if ($targetId !== null) {
            $target = $source instanceof SalaryPayment
                ? self::exact(SalaryEntry::where('company_id', $source->company_id), 'public_id', $targetId)
                : self::exact(EmployeeAdvance::where('company_id', $source->company_id), 'public_id', $targetId);
            self::allocations($target, $inverse->getRawOriginal('posting_date'), null, $inverse->id);
        }
        $salary = $source instanceof SalaryEntry ? $source : ($target ?? null);
        if ($salary instanceof SalaryEntry) {
            self::overlapVersions($salary, $inverse->id);
        }
    }

    /** @return list<string|null> */
    public static function overlapVersions(SalaryEntry $salary, ?int $before = null): array
    {
        $versions = [];
        $overlaps = SalaryEntry::where(['company_id' => $salary->company_id, 'employee_id' => $salary->employee_id])
            ->whereKeyNot($salary->id)->where('period_start', '<=', $salary->getRawOriginal('period_end'))
            ->where('period_end', '>=', $salary->getRawOriginal('period_start'))->orderBy('id')->lockForUpdate()->get();
        foreach ($overlaps as $other) {
            if ($before !== null && $other->posting_batch_id > $before) {
                continue;
            }
            if ($other->status !== 'reversed' || $other->reversal_posting_batch_id >= $salary->posting_batch_id) {
                throw new InvalidArgumentException;
            }
            self::validate($other, $salary->getRawOriginal('recognition_date'));
            $versions[] = self::version($other);
        }

        return $versions;
    }

    /** Phase7 reconstructs the original request, journals, exact book relief and inverse lines. */
    private static function document(EmployeeAdvance|SalaryEntry|SalaryPayment $item, ?string $cutoff, ?int $before = null): ?PostingBatch
    {
        try {
            app(Phase7History::class)->validate($item);
            $original = $item->postingBatch()->lockForUpdate()->firstOrFail();
            if ($original->status !== $item->status || ($cutoff !== null && $original->getRawOriginal('posting_date') > $cutoff)
                || $original->reversed_by_batch_id !== $item->reversal_posting_batch_id) {
                throw AssistantFault::unavailable();
            }
            $key = 'reversal-batch-'.$original->public_id;
            $inverses = PostingBatch::where('company_id', $item->company_id)->where(fn ($query) => $query
                ->where('reversal_of_id', $original->id)->orWhere('idempotency_key', $key)
                ->orWhere(fn ($source) => $source->where('source_type', 'reversal')->where('source_id', $original->id)))
                ->limit(2)->lockForUpdate()->get();
            $inverse = $inverses->first();
            if ($item->status === 'posted' ? $inverses->isNotEmpty()
                : (! $inverse || $inverses->count() !== 1 || $inverse->id !== $item->reversal_posting_batch_id
                    || $inverse->id <= $original->id || $inverse->idempotency_key !== $key
                    || ($cutoff !== null && ($before === null || $inverse->id <= $before) && $inverse->getRawOriginal('posting_date') > $cutoff))) {
                throw AssistantFault::unavailable();
            }

            return $inverse;
        } catch (ImmutableRecordException|InvalidMoneyException|ModelNotFoundException|InvalidArgumentException|MathException|\JsonException|\TypeError) {
            throw AssistantFault::unavailable();
        }
    }

    /**
     * Follow consumers only, from advance to entry to payment. A reversed target
     * needs every release proved, even those after the receipt being recovered.
     *
     * @return list<array{SalaryAdvanceAllocation|SalaryPaymentAllocation,SalaryEntry|SalaryPayment}>
     */
    private static function allocations(EmployeeAdvance|SalaryEntry $target, ?string $cutoff, ?PostingBatch $inverse, ?int $before = null): array
    {
        $advance = $target instanceof EmployeeAdvance;
        $relation = $advance ? 'salaryEntry' : 'salaryPayment';
        $rows = ($advance ? $target->salaryAdvanceAllocations() : $target->paymentAllocations())
            ->with([$relation => fn ($query) => $query->where('company_id', $target->company_id)->lockForUpdate()])
            ->orderBy('id')->lockForUpdate()->get();
        $history = [];
        foreach ($rows as $row) {
            $parent = $row->getRelation($relation);
            if (! $parent || $row->company_id !== $target->company_id || $parent->company_id !== $target->company_id
                || $parent->posting_batch_id === null) {
                throw AssistantFault::unavailable();
            }
            $prior = $before === null || $parent->posting_batch_id < $before;
            if (! $prior && ! $inverse) {
                continue;
            }
            $release = self::document($parent, $cutoff, $before);
            if ($inverse && (! $release || $row->status !== 'reversed' || $row->reversed_at === null
                || $release->id >= $inverse->id || $release->getRawOriginal('posting_date') > $inverse->getRawOriginal('posting_date'))) {
                throw AssistantFault::unavailable();
            }
            if ($release && $parent instanceof SalaryEntry) {
                self::allocations($parent, $before !== null && $release->id > $before ? null : $cutoff, $release);
            }
            if ($prior) {
                $history[] = [$row, $parent];
            }
        }

        return $history;
    }

    /**
     * Rebuild the balance at the original posting boundary for receipt recovery.
     * For live reviews bind every allocation and its parent, even if later reversed.
     *
     * @param  array<string,mixed>  $form
     * @return array{?array<string,string>,?array<string,string>,?array<string,mixed>}
     */
    public static function selection(Employee $employee, array $form, string $today, ?int $before = null): array
    {
        $advance = isset($form['advance_number']);
        if (! $advance && ! isset($form['salary_number'])) {
            return [null, null, null];
        }
        $target = $advance
            ? self::exact(EmployeeAdvance::where('company_id', $employee->company_id), 'advance_number', $form['advance_number'])
            : self::exact(SalaryEntry::where('company_id', $employee->company_id), 'salary_number', $form['salary_number']);
        if ($target->employee_id !== $employee->id || $target->currency_code !== 'ILS'
            || ($before === null && $target->status !== 'posted')
            || $target->getRawOriginal($advance ? 'advance_date' : 'recognition_date') > $today) {
            throw new InvalidArgumentException;
        }
        // New work cannot reuse a future release. Receipts follow the canonical batch sequence.
        $cutoff = $before === null ? $today : null;
        $inverse = self::document($target, $cutoff);
        $balance = BigDecimal::of($target instanceof EmployeeAdvance ? $target->amount : $target->net_payable);
        $versions = [];
        foreach (self::allocations($target, $cutoff, $inverse, $before) as [$row, $parent]) {
            $versions[] = [self::version($row), self::version($parent)];
            if ($parent->reversal_posting_batch_id === null || ($before !== null && $parent->reversal_posting_batch_id > $before)) {
                $balance = $balance->minus($row->allocated_amount);
            }
        }
        $remaining = $balance->minus($advance ? $form['advance_amount'] : $form['amount']);
        if ($remaining->isNegative() || $balance->strippedOfTrailingZeros()->getScale() > 2) {
            throw new InvalidArgumentException;
        }
        $terms = ['id' => $target->public_id, 'number' => $advance ? $form['advance_number'] : $form['salary_number'],
            'outstanding' => PayrollForm::money((string) $balance->toScale(2)), 'remaining' => PayrollForm::money((string) $remaining->toScale(2), true)];
        $source = ['id' => $target->id, 'version' => self::version($target), 'reversal' => $target->reversal_posting_batch_id,
            'allocations' => hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR))];

        return [$advance ? $terms : null, $advance ? null : $terms, $source];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(AssistantIdentity $who, string $action, array $terms, array $record, string $key, string $today): string
    {
        $company = $who->company->id;
        $form = PayrollForm::normalize($action, $terms['form']);
        $item = match (self::MODELS[$action] ?? null) {
            EmployeeAdvance::class => self::exact(EmployeeAdvance::where('company_id', $company), 'public_id', $record['id']),
            SalaryEntry::class => self::exact(SalaryEntry::where('company_id', $company), 'public_id', $record['id']),
            SalaryPayment::class => self::exact(SalaryPayment::where('company_id', $company), 'public_id', $record['id']),
            default => throw AssistantFault::unavailable(),
        };
        if ($item->idempotency_key !== $key || $item->created_by !== $who->actor->id || $item->notes !== null
            || $item->currency_code !== 'ILS' || $item->exchange_rate !== '1.0000000000' || $item->posting_batch_id === null
            || self::evidence($company, $key) !== [$action => [$item->id]] || StockEvidence::exists($company, $key)) {
            throw AssistantFault::unavailable();
        }
        if ($terms['date'] > $today) {
            throw AssistantFault::unavailable();
        }
        self::validate($item, null);
        $employee = self::exact(Employee::withTrashed()->where('company_id', $company)->select(['id', 'company_id', 'public_id']),
            'public_id', $terms['employee']['id']);
        $snapshot = $item->employee_snapshot;
        if ($item->employee_id !== $employee->id || ($snapshot['employee_id'] ?? null) !== $employee->id
            || ($snapshot['code'] ?? null) !== $form['employee_code']) {
            throw AssistantFault::unavailable();
        }
        [$advance, $salary, $source] = self::selection($employee, $form, $terms['date'], $item->posting_batch_id);
        if ($source !== null && $source['reversal'] !== null
            && ($item->reversal_posting_batch_id === null || $item->reversal_posting_batch_id >= $source['reversal'])) {
            throw AssistantFault::unavailable();
        }
        $account = $earned = $net = null;
        if ($item instanceof SalaryEntry) {
            $date = $item->getRawOriginal('recognition_date');
            $number = $item->salary_number;
            [$earned, $net] = PayrollForm::totals($form);
            $allocations = $item->advanceAllocations()->lockForUpdate()->get();
            if ($item->getRawOriginal('period_start') !== $form['period_start'] || $item->getRawOriginal('period_end') !== $form['period_end']
                || $form['period_end'] > $date || ! BigDecimal::of($item->base_salary)->isEqualTo($form['base_salary'])
                || ! BigDecimal::of($item->bonus)->isEqualTo($form['bonus']) || ! BigDecimal::of($item->deduction)->isEqualTo($form['deduction'])
                || ! BigDecimal::of($item->net_payable)->isEqualTo($net) || ! BigDecimal::of($item->earned_salary)->isEqualTo($earned)
                || $allocations->count() !== ($source === null ? 0 : 1)
                || ($source !== null && ($allocations->first()->employee_advance_id !== $source['id']
                    || ! BigDecimal::of($allocations->first()->allocated_amount)->isEqualTo($form['advance_amount'])))) {
                throw AssistantFault::unavailable();
            }
        } else {
            $cash = self::exact(MoneyAccount::withTrashed()->where('company_id', $company), 'public_id', $terms['account']['id'] ?? '');
            $account = ['id' => $cash->public_id, 'label' => $form['account']];
            if ($item->payment_method !== 'cash' || $item->money_account_id !== $cash->id || ! BigDecimal::of($item->amount)->isEqualTo($form['amount'])) {
                throw AssistantFault::unavailable();
            }
            if ($item instanceof SalaryPayment) {
                $date = $item->getRawOriginal('payment_date');
                $number = $item->payment_number;
                $allocations = $item->allocations()->lockForUpdate()->get();
                if ($allocations->count() !== 1 || $allocations->first()->salary_entry_id !== $source['id']
                    || ! BigDecimal::of($allocations->first()->allocated_amount)->isEqualTo($form['amount'])) {
                    throw AssistantFault::unavailable();
                }
            } else {
                $date = $item->getRawOriginal('advance_date');
                $number = $item->advance_number;
            }
        }
        $identity = ['id' => $employee->public_id, 'code' => $form['employee_code'], 'label' => PayrollForm::text($snapshot['name'], 255)];
        if ($record !== ['id' => $item->public_id, 'number' => $number]
            || $terms !== ['form' => $form, 'employee' => $identity, 'currency' => 'ILS', 'date' => $date,
                'account' => $account, 'advance' => $advance, 'salary' => $salary, 'earned' => $earned, 'net' => $net]) {
            throw AssistantFault::unavailable();
        }

        return $item->status;
    }
}

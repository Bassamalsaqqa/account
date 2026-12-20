<?php

declare(strict_types=1);

namespace App\Services\Phase7;

use App\Models\User;
use App\Services\Money\MoneyActorGuard;
use App\Services\Purchasing\VendorFinancialRead;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Phase7FinancialRead
{
    public function allows(int $companyId, string $permission): bool
    {
        try {
            app(MoneyActorGuard::class)->authorize($companyId, $permission);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    public function actor(int $companyId, User $actor, string $permission): void
    {
        $current = app(MoneyActorGuard::class)->authorize($companyId, $permission);
        if ((int) $actor->id !== (int) $current->id) {
            throw new AuthorizationException('Financial read actor mismatch.');
        }
    }

    public function advance(int $companyId): bool
    {
        return $this->allows($companyId, 'payroll.salary.view') || $this->allows($companyId, 'payroll.advance.manage');
    }

    public function visibleExpenseIds(int $companyId): Builder
    {
        $permissions = app(MoneyActorGuard::class)->allowedPermissions($companyId, ['money.expense.view', 'purchasing.cost.view']);

        return $this->expenseIds($companyId, $permissions);
    }

    /** @param array<string, bool> $permissions */
    private function expenseIds(int $companyId, array $permissions): Builder
    {
        $view = $permissions['money.expense.view'];
        $cost = $permissions['purchasing.cost.view'];

        return DB::table('expenses')->where('company_id', $companyId)->when(! $view, fn ($q) => $q->whereRaw('0=1'))
            ->when(! $cost, fn ($q) => $q->where('classification', 'operating'))->select('id');
    }

    /** Shared financial source filter, applied before pagination, aggregates and recent limits. */
    public function visibleCheckIds(int $companyId, bool $requireCheckRead = true): Builder
    {
        return $this->checkIds($companyId, $requireCheckRead, $this->sourcePermissions($companyId));
    }

    /** One fresh permission batch for all source filters in the same movement query.
     * @return array{expenses: Builder, checks: Builder, salary: bool, advance: bool, vendor: bool}
     */
    public function movementSources(int $companyId): array
    {
        $actor = auth()->user();
        $permissions = $this->sourcePermissions($companyId, VendorFinancialRead::PAYMENT_OR_STATEMENT_PERMISSIONS);
        $vendor = VendorFinancialRead::matchesPermissions(static fn (string $permission): bool => $permissions[$permission]);

        return [
            'expenses' => $this->expenseIds($companyId, $permissions),
            'checks' => $this->checkIds($companyId, false, $permissions),
            'salary' => $permissions['payroll.salary.view'],
            'advance' => $permissions['payroll.salary.view'] || $permissions['payroll.advance.manage'],
            // MoneyActorGuard already checked active membership. Vendor reads also require the persisted actor.
            'vendor' => $vendor && $actor !== null && $actor->fresh()?->is($actor) === true,
        ];
    }

    /**
     * @param  list<string>  $additional
     * @return array<string, bool>
     */
    private function sourcePermissions(int $companyId, array $additional = []): array
    {
        return app(MoneyActorGuard::class)->allowedPermissions($companyId, [
            'money.check.view',
            'purchasing.cost.view',
            'money.expense.view',
            'payroll.salary.view',
            'payroll.advance.manage',
            ...$additional,
        ]);
    }

    /** @param array<string, bool> $permissions */
    private function checkIds(int $companyId, bool $requireCheckRead, array $permissions): Builder
    {
        $check = $permissions['money.check.view'];
        $cost = $permissions['purchasing.cost.view'];
        $expense = $permissions['money.expense.view'];
        $salary = $permissions['payroll.salary.view'];
        $advance = $salary || $permissions['payroll.advance.manage'];

        return DB::table('checks as visible_check')->where('visible_check.company_id', $companyId)
            ->when($requireCheckRead && ! $check, fn ($q) => $q->whereRaw('0=1'))
            ->where(function (Builder $q) use ($companyId, $check, $cost, $expense, $advance, $salary): void {
                $q->where('visible_check.direction', 'incoming');
                if (! $check) {
                    return;
                }
                $q->orWhere(function (Builder $out) use ($companyId, $cost, $expense, $advance, $salary): void {
                    $out->where('visible_check.direction', 'outgoing')->where(function (Builder $sources) use ($companyId, $cost, $expense, $advance, $salary): void {
                        $sources->whereRaw('0=1');
                        foreach (['vendor_payments' => $cost, 'expenses' => $expense, 'employee_advances' => $advance, 'salary_payments' => $salary] as $table => $allowed) {
                            if (! $allowed) {
                                continue;
                            }
                            $sources->orWhereExists(function (Builder $source) use ($table, $companyId, $cost): void {
                                $source->selectRaw('1')->from($table)->where($table.'.company_id', $companyId)
                                    ->whereColumn($table.'.check_id', 'visible_check.id');
                                if ($table === 'expenses' && ! $cost) {
                                    $source->where('classification', 'operating');
                                }
                            });
                        }
                    });
                });
            })->select('visible_check.id');
    }
}

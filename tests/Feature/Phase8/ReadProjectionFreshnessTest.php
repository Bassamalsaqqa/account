<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Application\Reporting\Presentation\DashboardReports;
use App\Application\Reporting\Presentation\ReportPresentationPolicy;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Services\Money\MoneyActorGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;

final class ReadProjectionFreshnessTest extends Phase8TestCase
{
    public function test_cash_and_bank_choices_share_one_read_and_refresh_on_every_definition(): void
    {
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        $policy = app(ReportPresentationPolicy::class);
        $registry = app(ReportRegistry::class);
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, '`role_has_permissions`') && str_contains($query->sql, 'union')) {
                $reads++;
            }
        });

        foreach ([['cash', 'bank'], ['cash'], ['bank']] as $available) {
            foreach (['money.balances', 'money.movements'] as $key) {
                $reads = 0;
                $definition = $policy->definition($this->company, $registry->definition($key));
                $this->assertSame(count($available) === 2, $definition['both_account_types']);
                if ($key === 'money.balances') {
                    $this->assertSame($available, $definition['options']['grouping']);
                }
                // Independent checks for the definition and its column projection.
                $this->assertSame(2, $reads);
            }
            if (count($available) === 2) {
                $role->revokePermissionTo('money.bank.view');
            } elseif ($available === ['cash']) {
                $role->givePermissionTo('money.bank.view');
                $role->revokePermissionTo('money.cash.view');
            }
        }
    }

    public function test_sort_and_sensitive_columns_share_only_their_own_authority_read(): void
    {
        $policy = app(ReportPresentationPolicy::class);
        $definition = app(ReportRegistry::class)->definition('sales.by-product');
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'role_has_permissions') && str_contains($query->sql, 'union')) {
                $reads++;
            }
        });

        foreach ([true, false, true] as $canViewProfit) {
            $reads = 0;
            $page = $policy->definition($this->company, $definition);
            $this->assertSame($canViewProfit, in_array('profit_desc', $page['options']['sort'], true));
            $this->assertSame($canViewProfit, in_array('gross_profit_base', array_column($page['columns'], 'key'), true));
            $this->assertSame(2, $reads, 'Read once for options and once for the separate column projection.');
            if ($canViewProfit) {
                $role->revokePermissionTo('reports.profit.view');
            } else {
                $role->givePermissionTo('reports.profit.view');
            }
        }
    }

    public function test_money_read_permissions_do_not_load_actors_roles_or_reuse_prior_grants(): void
    {
        $id = (int) $this->company->id;
        $guard = app(MoneyActorGuard::class);
        $role = Role::where('company_id', $id)->where('name', 'Owner')->sole();
        $permissions = ['money.cash.view', 'money.bank.view'];

        foreach ([[true, true], [false, true], [true, false], [false, false]] as [$cash, $bank]) {
            auth()->user()->load('roles', 'permissions');
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $this->assertSame(array_combine($permissions, [$cash, $bank]), $guard->allowedPermissions($id, $permissions));
                $this->assertCount(2, DB::getQueryLog(), 'Verify membership, then read current team permissions together.');
            } finally {
                DB::disableQueryLog();
            }
            if ($cash && $bank) {
                $role->revokePermissionTo('money.cash.view');
            } elseif ($bank) {
                $role->revokePermissionTo('money.bank.view');
                auth()->user()->givePermissionTo('money.cash.view');
            } elseif ($cash) {
                auth()->user()->revokePermissionTo('money.cash.view');
            }
        }
    }

    public function test_navigation_does_not_hide_unexpected_database_failures(): void
    {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_contains($sql, '`permissions`')) {
                throw new RuntimeException('Synthetic permission-store failure');
            }
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synthetic permission-store failure');
        app(ReportRegistry::class)->visible($this->company);
    }

    public function test_dashboard_refuses_membership_revoked_during_report_retrieval(): void
    {
        $reads = 0;
        $revoked = false;
        DB::listen(function (QueryExecuted $event) use (&$reads, &$revoked): void {
            if (! $revoked && str_starts_with($event->sql, 'select') && str_contains($event->sql, '`company_user`') && ++$reads === 3) {
                $revoked = true;
                DB::table('company_user')->where('company_id', $this->company->id)
                    ->where('user_id', $this->owner->id)->update(['status' => 'inactive']);
            }
        });

        try {
            app(DashboardReports::class)->readHome($this->company, 'this_month');
            $this->fail('Dashboard delivered after membership revocation');
        } catch (AuthorizationException) {
            $this->assertTrue($revoked);
        }
    }

    public function test_navigation_refuses_membership_revoked_during_visibility_projection(): void
    {
        $reads = 0;
        $revoked = false;
        DB::listen(function (QueryExecuted $event) use (&$reads, &$revoked): void {
            if (! $revoked && str_starts_with($event->sql, 'select') && str_contains($event->sql, '`company_user`') && ++$reads === 2) {
                $revoked = true;
                DB::table('company_user')->where('company_id', $this->company->id)
                    ->where('user_id', $this->owner->id)->update(['status' => 'inactive']);
            }
        });

        try {
            app(ReportRegistry::class)->visible($this->company);
            $this->fail('Navigation delivered after membership revocation');
        } catch (AuthorizationException) {
            $this->assertTrue($revoked);
        }
    }
}

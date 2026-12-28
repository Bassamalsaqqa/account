<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Domain\Money\Queries\MoneyActivityQuery;
use App\Domain\Money\Queries\MoneyDailySummaryQuery;
use App\Domain\Money\Queries\MoneyMovementVisibility;
use App\Domain\Money\Queries\MoneySourceLinksQuery;
use App\Models\CompanyUser;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase6\Phase6TestCase;

final class MoneyMovementSourceReadTest extends Phase6TestCase
{
    public function test_every_selector_build_reads_membership_and_team_grants_once(): void
    {
        $batchId = $this->vendorBatchId();
        $visibility = app(MoneyMovementVisibility::class);
        $restricted = $this->customActor(['money.cash.view', 'purchasing.cost.view']);

        foreach ([[$this->owner, true], [$restricted, false]] as [$reader, $canReadVendor]) {
            $this->activate($reader);
            // Warm only Spatie's permission catalog before counting the per-query authorization reads.
            $reader->hasPermissionTo('money.check.view');
            for ($i = 0; $i < 2; $i++) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $selector = $visibility->visibleBatchIds($this->company->id);
                    $reads = collect(DB::getQueryLog())->pluck('query');
                } finally {
                    DB::disableQueryLog();
                    DB::flushQueryLog();
                }

                // One active membership query, one direct/role union, plus the fresh vendor actor when permitted.
                $this->assertCount($canReadVendor ? 3 : 2, $reads);
                $this->assertCount(1, $reads->filter(fn ($sql) => str_contains($sql, 'model_has_roles')
                    && str_contains($sql, 'model_has_permissions') && str_contains(strtolower($sql), 'union')));
                foreach (['company_user', 'companies', 'model_has_permissions', 'model_has_roles', 'users'] as $table) {
                    $expected = $table === 'users' && ! $canReadVendor ? 0 : 1;
                    $this->assertCount($expected, $reads->filter(fn ($sql) => str_contains($sql, "`{$table}`")), $table);
                }
                $this->assertSame($canReadVendor, $selector->where('vb.id', $batchId)->exists());
            }
        }
    }

    public function test_daily_recent_and_link_reads_recheck_role_and_direct_grants_independently(): void
    {
        $this->vendorBatchId();
        $this->event($this->check('outgoing'), 'clear');
        $reader = $this->customActor(['money.cash.view', 'money.bank.view', 'money.check.view', 'purchasing.cost.view', 'vendors.statement.view']);
        $this->activate($reader);
        $companyId = $this->company->id;
        $daily = app(MoneyDailySummaryQuery::class);
        $activity = app(MoneyActivityQuery::class);
        $links = app(MoneySourceLinksQuery::class);
        $this->assertSame('73.290000', $daily->forAccount($this->usdCashAccount, '2026-10-03')['outflow_currency']);

        $role = $reader->roles->sole();
        $role->revokePermissionTo('vendors.statement.view');
        $this->assertSame(['check_event'], $activity->recent($companyId, ['cash', 'bank'])->pluck('source_type')->all());
        $this->assertFalse($daily->forAccount($this->usdCashAccount, '2026-10-03')['is_available']);

        $reader->fresh()->givePermissionTo('money.vendor_payment.allocate');
        $rows = $activity->recent($companyId, ['cash', 'bank']);
        $this->assertCount(2, $rows);
        $vendorLine = $rows->sole('source_type', 'vendor_payment')->id;
        $this->assertArrayHasKey($vendorLine, $links->forRows($companyId, $rows));
        $reader->fresh()->revokePermissionTo('money.vendor_payment.allocate');
        $this->assertArrayNotHasKey($vendorLine, $links->forRows($companyId, $rows));
        $this->assertSame(['check_event'], $activity->recent($companyId, ['cash', 'bank'])->pluck('source_type')->all());

        $role->revokePermissionTo('purchasing.cost.view');
        $this->assertCount(0, $activity->recent($companyId, ['cash', 'bank']));
    }

    public function test_vendor_rows_require_a_persisted_actor_and_fresh_active_membership_and_company(): void
    {
        $batchId = $this->vendorBatchId();
        $visibility = app(MoneyMovementVisibility::class);
        $visible = fn (): bool => $visibility->visibleBatchIds($this->company->id)->where('vb.id', $batchId)->exists();
        $this->assertTrue($visible());

        $unsaved = new User;
        $unsaved->id = $this->owner->id;
        $this->actingAs($unsaved);
        $this->assertFalse($visible());
        $this->actingAsGuest();
        $this->assertFalse($visible());
        $outsider = User::factory()->create();
        $this->actingAs($outsider);
        $this->assertFalse($visible());
        $outsider->id = $this->owner->id;
        $this->assertFalse($visible());

        $this->activate($this->owner);
        $this->assertTrue($visible());
        $membership = CompanyUser::where('company_id', $this->company->id)->where('user_id', $this->owner->id);
        $membership->update(['status' => 'suspended']);
        $this->assertFalse($visible());
        $membership->update(['status' => 'active']);
        $this->assertTrue($visible());
        $this->company->update(['status' => 'suspended']);
        $this->assertFalse($visible());
    }

    public function test_missing_context_foreign_context_and_stale_team_cannot_supply_vendor_access(): void
    {
        $batchId = $this->vendorBatchId();
        $visibility = app(MoneyMovementVisibility::class);
        $visible = fn (): bool => $visibility->visibleBatchIds($this->company->id)->where('vb.id', $batchId)->exists();
        $this->assertTrue($visible());
        $reader = $this->customActor(['money.cash.view']);
        $context = app(CompanyContext::class);
        $context->clear();
        $this->assertFalse($visible());

        $other = app(CreateCompanyAction::class)->execute($reader, ['name_ar' => 'Other team', 'base_currency_code' => 'ILS']);
        $other->users()->attach($this->owner->id, ['status' => 'active']);
        $context->setCompany($other, $this->owner);
        $this->assertFalse($visible());

        $this->activate($reader);
        setPermissionsTeamId($other->id);
        $this->assertTrue($reader->hasPermissionTo('purchasing.cost.view'));
        $this->assertTrue($reader->hasPermissionTo('money.vendor_payment.create'));
        $this->assertFalse($visible());
        $this->assertSame($this->company->id, getPermissionsTeamId());
    }

    private function vendorBatchId(): int
    {
        return (int) app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'money_account_id' => $this->usdCashAccount->id, 'payment_method' => 'cash',
            'amount' => '73.29', 'exchange_rate' => '3.5', 'payment_date' => '2026-10-03',
            'idempotency_key' => 'movement-source-payment', 'allocations' => [],
        ])->posting_batch_id;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Records\RecordProfile;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantRecordMenuTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['protocol_version' => 1, 'record_version' => 1, 'menu_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        foreach (RecordProfile::cases() as $profile) {
            config(['assistant_platform.'.$profile->value.'_enabled' => true]);
        }
    }

    public function test_menu_matches_individual_cards_in_requested_order_without_creating_work(): void
    {
        $profiles = RecordProfile::cases();
        $profiles = [RecordProfile::Records, ...array_reverse(array_slice($profiles, 1))];
        $cards = [];
        foreach ($profiles as $profile) {
            $cards[] = $this->api($profile->value.'/capabilities', $profile->version())->assertOk()->json();
        }
        $this->api('records/menu', self::VERSION + ['profiles' => array_column($profiles, 'value')])
            ->assertOk()->assertHeader('X-Assistant-Shop-Date')
            ->assertExactJson(self::VERSION + ['kind' => 'record_menu', 'cards' => $cards]);
        $this->assertDatabaseCount('assistant_operations', 0);
        $this->assertDatabaseCount('assistant_operation_requests', 0);
        $uris = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->uri());
        self::assertFalse($uris->contains('api/mobile/assistant/v1/companies/{companyId}/records/menu'));
    }

    public function test_staff_identity_requires_its_own_switch_and_current_grants(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'staff', 'directories']];
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['employee.create', 'employee.edit']);
        config(['assistant_platform.staff_enabled' => 'true']);
        $this->api('staff/capabilities', RecordProfile::Staff->version())->assertNotFound();
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', []);
        config(['assistant_platform.staff_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('employees.manage');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', [])
            ->assertJsonPath('cards.2.actions', ['unit.create', 'unit.edit', 'warehouse.create', 'warehouse.edit']);
    }

    public function test_reversal_menu_requires_both_flags_and_independent_salary_reversal_permission(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'payroll_reversals']];
        foreach ([[false, true], [true, false], [true, 'true']] as [$payroll, $reversals]) {
            config(['assistant_platform.payroll_enabled' => $payroll, 'assistant_platform.payroll_reversals_enabled' => $reversals]);
            $this->api('payroll_reversals/capabilities', RecordProfile::PayrollReversals->version())->assertNotFound();
            $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', []);
        }
        config(['assistant_platform.payroll_reversals_enabled' => true]);
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', RecordProfile::PayrollReversals->actions());
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('payroll.salary.reverse');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['employee.advance.reverse']);
    }

    public function test_payroll_menu_keeps_employee_identity_and_cash_grants_separate(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'payroll', 'staff']];
        config(['assistant_platform.payroll_enabled' => 'true']);
        $this->api('payroll/capabilities', RecordProfile::Payroll->version())->assertNotFound();
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', [])
            ->assertJsonPath('cards.2.actions', ['employee.create', 'employee.edit']);
        config(['assistant_platform.payroll_enabled' => true, 'assistant_platform.staff_enabled' => false]);
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.2.actions', [])
            ->assertJsonPath('cards.1.actions', ['employee.advance', 'salary.entry', 'salary.payment']);

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('money.cash.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['salary.entry']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $role->revokePermissionTo('employees.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', []);
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_hidden_profiles_are_empty_and_permissions_are_rechecked(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'updates']];
        $first = $this->api('records/menu', $request)->assertOk()->json('cards');
        self::assertContains('customer.create', $first[0]['actions']);
        self::assertContains('customer.edit', $first[1]['actions']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('customers.view');
        $next = $this->api('records/menu', $request)->assertOk()->json('cards');
        self::assertNotContains('customer.create', $next[0]['actions']);
        self::assertNotContains('customer.edit', $next[1]['actions']);
        config(['assistant_platform.updates_enabled' => false]);
        $this->api('records/menu', $request)->assertOk()->assertExactJson(self::VERSION + [
            'kind' => 'record_menu', 'cards' => [$next[0], ['actions' => []] + $next[1]],
        ]);
        $this->api('records/menu', $request, ['X-Assistant-Workspace' => str_repeat('0', 64)])->assertForbidden();
        config(['assistant_platform.records_enabled' => false]);
        $this->api('records/menu', $request)->assertNotFound();
    }

    public function test_corrections_require_explicit_releases_and_recheck_cost_visibility_without_disabling_transfers(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'inventory', 'corrections']];
        $enabled = $this->api('records/menu', $request)->assertOk()->json('cards');
        self::assertSame(['stock.transfer'], $enabled[1]['actions']);
        self::assertSame(['stock.increase', 'stock.increase_priced', 'stock.decrease', 'stock.damage', 'stock.dispose'], $enabled[2]['actions']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $limited = $this->api('records/menu', $request)->assertOk()->json('cards');
        self::assertSame(['stock.increase', 'stock.decrease', 'stock.damage', 'stock.dispose'], $limited[2]['actions']);

        config(['assistant_platform.corrections_enabled' => false]);
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['stock.transfer'])
            ->assertJsonPath('cards.2.actions', []);
        config(['assistant_platform.inventory_enabled' => false, 'assistant_platform.corrections_enabled' => true]);
        $this->api('corrections/capabilities', RecordProfile::Corrections->version())->assertNotFound();
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', [])
            ->assertJsonPath('cards.2.actions', []);
    }

    public function test_opening_inventory_is_separate_from_adjustments_and_requires_cost_access(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'stock_openings', 'corrections']];
        config(['assistant_platform.corrections_enabled' => false]);
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['stock.opening'])
            ->assertJsonPath('cards.2.actions', []);
        config(['assistant_platform.corrections_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', [])
            ->assertJsonPath('cards.2.actions', ['stock.increase', 'stock.decrease', 'stock.damage', 'stock.dispose']);
    }

    public function test_return_discovery_requires_current_posting_and_view_grants(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'returns']];
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['sale.return']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.return.post');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', []);
        config(['assistant_platform.returns_enabled' => false]);
        $this->api('returns/capabilities', RecordProfile::Returns->version())->assertNotFound();
    }

    public function test_supplier_returns_have_their_own_switch_and_current_cost_grant(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'returns']];
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['sale.return']);
        config(['assistant_platform.purchase_returns_enabled' => true]);
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['sale.return', 'purchase.return']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['sale.return']);
    }

    public function test_openings_require_separate_current_party_and_accounting_authority(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'openings']];
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['customer.opening', 'vendor.opening']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['customer.opening']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('settings.accounting.manage');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', []);
        config(['assistant_platform.openings_enabled' => false]);
        $this->api('openings/capabilities', RecordProfile::Openings->version())->assertNotFound();
    }

    public function test_credit_and_receiving_require_their_own_grants_and_draft_workflows(): void
    {
        $request = self::VERSION + ['profiles' => ['records', 'posting', 'receiving']];
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', ['sale.post_credit'])
            ->assertJsonPath('cards.2.actions', ['purchase.receive_unpaid']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.post');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.1.actions', [])
            ->assertJsonPath('cards.2.actions', ['purchase.receive_unpaid']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->api('records/menu', $request)->assertOk()->assertJsonPath('cards.2.actions', []);

        config(['assistant_platform.drafts_enabled' => false, 'assistant_platform.amendments_enabled' => false]);
        foreach ([RecordProfile::Posting, RecordProfile::Receiving] as $profile) {
            $this->api($profile->value.'/capabilities', $profile->version())->assertNotFound();
            self::assertSame(['capabilities', 'prepare', 'confirm', 'cancel', 'status'], $profile->verbs());
        }
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_menu_is_closed_and_requires_distinct_known_profiles_starting_with_records(): void
    {
        foreach ([[], ['updates'], ['records', 'records'], ['records', 'unknown'], ['records', 1],
            (object) ['0' => 'records'], array_fill(0, 9, 'records')] as $profiles) {
            $this->api('records/menu', self::VERSION + ['profiles' => $profiles])->assertStatus(400);
        }
        $request = self::VERSION + ['profiles' => ['records']];
        $this->api('records/menu', $request + ['action' => 'customer.create'])->assertStatus(400);
        foreach (array_keys(self::VERSION) as $field) {
            $this->api('records/menu', [$field => 2] + $request)->assertStatus(422);
            $this->api('records/menu', [$field => '1'] + $request)->assertStatus(400);
        }
    }
}

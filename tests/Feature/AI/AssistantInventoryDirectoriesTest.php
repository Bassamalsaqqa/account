<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\InventoryDirectories;
use App\Models\Company;
use App\Models\CompanyInventorySettings;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

final class AssistantInventoryDirectoriesTest extends TestCase
{
    use RefreshDatabase;

    private AssistantIdentity $who;

    private InventoryDirectories $directories;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'المتجر الأول']);
        $this->who = $this->identity($company, $owner);
        $this->directories = app(InventoryDirectories::class);
    }

    private function identity(Company $company, User $user): AssistantIdentity
    {
        $this->actingAs($user);
        app(CompanyContext::class)->setCompany($company, $user);
        $request = Request::create('/api/assistant/v1/directories/prepare', 'POST');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        return AssistantIdentity::http($request);
    }

    public function test_creation_quotes_preserve_codes_and_leave_catalog_defaults_and_stock_untouched(): void
    {
        $company = $this->who->company;
        $settings = CompanyInventorySettings::where('company_id', $company->id)->sole()->getRawOriginal();
        $counts = [Unit::count(), Warehouse::count(), StockMovement::count()];
        $warehouse = ['code' => 'N-007', 'name_ar' => 'الشمال', 'name_en' => null];
        $unit = ['code' => 'R-007', 'name_ar' => 'بكرة', 'name_en' => 'Reel', 'allows_fraction' => true, 'decimal_places' => 6];
        foreach (['warehouse.create' => $warehouse, 'unit.create' => $unit] as $action => $form) {
            $quote = $this->directories->prepare($this->who, $action, $form);
            self::assertSame([
                'form' => $form, 'code' => $form['code'], 'before' => null, 'after' => array_slice($form, 1),
            ], $quote['terms']);
        }
        self::assertSame($counts, [Unit::count(), Warehouse::count(), StockMovement::count()]);
        self::assertSame($settings, CompanyInventorySettings::where('company_id', $company->id)->sole()->getRawOriginal());
    }

    public function test_closed_forms_reject_coercion_identity_collisions_and_operational_changes(): void
    {
        $warehouse = ['code' => 'N-007', 'name_ar' => 'الشمال', 'name_en' => null];
        $unit = $warehouse + ['allows_fraction' => false, 'decimal_places' => 0];
        self::assertSame($unit, InventoryDirectories::normalize('unit.create', $unit));
        foreach ([
            ['allows_fraction' => 1], ['decimal_places' => '0'], ['decimal_places' => 1],
            ['allows_fraction' => true, 'decimal_places' => 7], ['decimal_places' => -1],
            ['code' => 'PIECE'], ['name_en' => 'Carton'], ['name_en' => 'ctn'],
            ['name_ar' => str_repeat('س', 129)], ['symbol_ar' => 'x'], ['active' => false],
        ] as $invalid) {
            $this->reject('unit.create', $invalid + $unit);
        }
        foreach ([
            ['code' => 'wh-transit'], ['code' => ' N-007'], ['code' => str_repeat('A', 33)],
            ['name_ar' => ''], ['name_en' => "unsafe\nlabel"], ['name_en' => str_repeat('A', 256)],
            ['is_default' => true], ['is_transit' => true], ['created_by' => 1],
        ] as $invalid) {
            $this->reject('warehouse.create', $invalid + $warehouse);
        }
        foreach ([
            [], ['name_en' => 'Piece'], ['name_ar' => 'قطعة', 'name_en' => 'Single'],
            ['name_en' => 'Box'], ['name_en' => null], ['name_en' => ' '], ['code' => 'Other'],
            ['allows_fraction' => true], ['decimal_places' => 2], ['conversion_ratio' => '2'], ['active' => false],
        ] as $changes) {
            $this->reject('unit.edit', ['code' => 'piece', 'changes' => $changes]);
        }
        $this->reject('unit.edit', ['code' => 'PIECE', 'changes' => ['name_en' => 'Single']]);
        $this->reject('warehouse.edit', ['code' => 'WH-MAIN', 'changes' => ['is_default' => false]]);
        $this->reject('unit.delete', ['code' => 'piece']);
    }

    public function test_warehouse_review_excludes_addresses_and_rejects_default_inactive_and_reserved_rows(): void
    {
        $company = $this->who->company;
        $warehouse = Warehouse::create([
            'company_id' => $company->id, 'created_by' => $this->who->actor->id,
            'code' => 'North-01', 'name_ar' => 'الشمال', 'name_en' => null, 'address_en' => 'Private address',
        ]);
        $form = ['code' => 'North-01', 'changes' => ['name_en' => 'North']];
        $quote = $this->directories->prepare($this->who, 'warehouse.edit', $form);
        self::assertSame([
            'id' => $warehouse->public_id, 'name_ar' => 'الشمال', 'name_en' => null,
        ], $quote['terms']['before']);
        self::assertSame(['name_ar' => 'الشمال', 'name_en' => 'North'], $quote['terms']['after']);
        self::assertNull($warehouse->refresh()->name_en);
        self::assertSame('Private address', $warehouse->address_en);
        $this->reject('warehouse.edit', ['code' => 'WH-MAIN'] + $form);
        $this->reject('warehouse.edit', ['code' => 'north-01'] + $form);
        app(ProductCatalogService::class)->deactivateWarehouse($company, $warehouse);
        $this->reject('warehouse.edit', $form);
        $this->reject('warehouse.create', ['code' => 'N2', 'name_ar' => 'الشمال', 'name_en' => null]);
    }

    public function test_label_and_hidden_metadata_changes_invalidate_review_without_exposing_symbols(): void
    {
        $unit = Unit::where('code', 'kg')->sole();
        $form = ['code' => 'kg', 'changes' => ['name_en' => 'Metric kilogram']];
        $review = fn () => $this->directories->prepare($this->who, 'unit.edit', $form);
        $first = $review();
        self::assertSame([
            'id' => $unit->public_id, 'name_ar' => $unit->name_ar, 'name_en' => 'Kilogram',
            'allows_fraction' => true, 'decimal_places' => 3,
        ], $first['terms']['before']);
        self::assertSame([
            'name_ar' => $unit->name_ar, 'name_en' => 'Metric kilogram', 'allows_fraction' => true, 'decimal_places' => 3,
        ], $first['terms']['after']);
        $catalog = app(ProductCatalogService::class);
        $catalog->updateUnit($this->who->company, $unit, ['symbol_en' => 'kilo']);
        $second = $review();
        self::assertSame($first['terms'], $second['terms']);
        self::assertNotSame($first['private'], $second['private']);
        $catalog->updateUnit($this->who->company, $unit, ['name_ar' => 'كيلو غرام']);
        self::assertNotSame($second['terms'], $review()['terms']);
        self::assertSame('Kilogram', $unit->refresh()->name_en);
    }

    public function test_same_code_in_another_shop_cannot_recover_the_first_receipt(): void
    {
        $form = ['code' => 'piece', 'changes' => ['name_en' => 'Single']];
        $terms = $this->directories->prepare($this->who, 'unit.edit', $form)['terms'];
        $record = ['id' => $terms['before']['id'], 'number' => 'piece'];
        $owner = $this->who->actor;
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'المتجر الثاني']);
        $who = $this->identity($other, $owner);
        $local = $this->directories->prepare($who, 'unit.edit', $form);
        self::assertNotSame($record['id'], $local['terms']['before']['id']);
        $this->expectException(InvalidArgumentException::class);
        $this->directories->lifecycle($who, 'unit.edit', $terms, $record);
    }

    public function test_recovery_rechecks_view_access_and_reports_later_label_and_status_changes(): void
    {
        $company = $this->who->company;
        $clerk = User::factory()->create();
        $company->users()->attach($clerk->id, ['is_owner' => false, 'status' => 'active']);
        $who = $this->identity($company, $clerk);
        $clerk->givePermissionTo(['inventory.stock.view', 'inventory.product.manage', 'ai.assistant.use']);
        $form = ['code' => 'piece', 'changes' => ['name_en' => 'Single']];
        $terms = $this->directories->prepare($who, 'unit.edit', $form)['terms'];
        $unit = Unit::where('code', 'piece')->sole();
        $record = ['id' => $unit->public_id, 'number' => 'piece'];
        $catalog = app(ProductCatalogService::class);
        $catalog->updateUnit($company, $unit, $form['changes']);
        $clerk->revokePermissionTo('inventory.product.manage');
        $status = fn () => $this->directories->lifecycle($who, 'unit.edit', $terms, $record);
        self::assertSame('active', $status());
        try {
            $this->directories->prepare($who, 'unit.edit', ['code' => 'piece', 'changes' => ['name_en' => 'Item']]);
            self::fail('Revoked manager prepared a review');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->identity($company, $this->who->actor);
        $catalog->updateUnit($company, $unit, ['name_en' => 'Individual']);
        $this->identity($company, $clerk);
        self::assertSame('changed', $status());
        $this->identity($company, $this->who->actor);
        $catalog->deactivateUnit($company, $unit);
        $this->identity($company, $clerk);
        self::assertSame('inactive', $status());
        $clerk->revokePermissionTo('inventory.stock.view');
        $this->expectException(AuthorizationException::class);
        $status();
    }

    /** @param array<string,mixed> $form */
    private function reject(string $action, array $form): void
    {
        try {
            $this->directories->prepare($this->who, $action, $form);
            self::fail('Unexpected directory review');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

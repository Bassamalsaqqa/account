<?php

declare(strict_types=1);

namespace Tests\Feature\Phase3;

use App\Actions\Company\CreateCompanyAction;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\Exceptions\HistoricalConversionLockedException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Livewire\Pages\Catalog\BrandIndex;
use App\Livewire\Pages\Catalog\CategoryIndex;
use App\Livewire\Pages\Catalog\UnitIndex;
use App\Livewire\Pages\Catalog\WarehouseIndex;
use App\Livewire\Pages\Products\ProductForm;
use App\Models\Brand;
use App\Models\Company;
use App\Models\CompanyInventorySettings;
use App\Models\InventoryLot;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\InventoryPrimitiveFixture;
use Tests\TestCase;

class CatalogInvariantsAndDefaultWarehouseTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Company $company;

    protected Warehouse $warehouse;

    protected Unit $unitPiece;

    protected Unit $unitBox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['locale' => 'ar']);
        $this->company = app(CreateCompanyAction::class)->execute($this->user, [
            'name_ar' => 'شركة تجارب الأصناف والمستودعات',
            'base_currency_code' => 'ILS',
        ]);

        app(CompanyContext::class)->setCompany($this->company, $this->user);
        $this->actingAs($this->user);

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->where('is_default', true)->firstOrFail();
        $this->unitPiece = Unit::where('company_id', $this->company->id)->where('code', 'piece')->firstOrFail();
        $this->unitBox = Unit::where('company_id', $this->company->id)->where('code', 'box')->firstOrFail();
    }

    public function test_catalog_creation_forms_cannot_follow_a_company_switch_in_another_tab(): void
    {
        $forms = [];
        foreach ([CategoryIndex::class, UnitIndex::class, WarehouseIndex::class] as $component) {
            $form = Livewire::test($component)->call('openCreateModal')->set('name_ar', 'عنصر من نافذة قديمة');
            if ($component !== CategoryIndex::class) {
                $form->set('code', 'oldtab');
            }
            if ($component === WarehouseIndex::class) {
                $form->set('is_default', true);
            }
            $forms[] = $form;
        }

        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->user, [
            'name_ar' => 'شركة ثانية', 'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($other, $this->user);
        session(['active_company_id' => $other->id]);
        setPermissionsTeamId($other->id);
        $otherDefault = Warehouse::where('company_id', $other->id)->where('is_default', true)->sole();

        foreach ($forms as $form) {
            $form->call('save')->assertForbidden();
        }
        foreach ([$this->warehouse, $otherDefault] as $warehouse) {
            $this->assertDatabaseHas('warehouses', ['id' => $warehouse->id, 'is_default' => true]);
            $this->assertDatabaseHas('company_inventory_settings', [
                'company_id' => $warehouse->company_id, 'default_warehouse_id' => $warehouse->id,
            ]);
        }
        foreach (['product_categories', 'units', 'warehouses'] as $table) {
            $this->assertDatabaseMissing($table, ['name_ar' => 'عنصر من نافذة قديمة']);
        }
    }

    public function test_catalog_editors_recheck_permission_before_the_next_interaction(): void
    {
        $forms = [];
        foreach ([CategoryIndex::class, UnitIndex::class, WarehouseIndex::class] as $component) {
            $forms[] = Livewire::test($component);
        }
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()
            ->revokePermissionTo('inventory.product.manage');
        foreach ($forms as $form) {
            $form->call('openCreateModal')->assertForbidden();
        }
    }

    public function test_category_delete_rechecks_product_assignments_inside_the_write(): void
    {
        $category = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'مواد غذائية']);
        $page = Livewire::test(CategoryIndex::class);
        $product = Product::create([
            'company_id' => $this->company->id, 'category_id' => $category->id, 'name_ar' => 'حليب',
            'sku' => 'MILK', 'base_unit_id' => $this->unitPiece->id, 'product_type' => Product::TYPE_STOCK,
            'track_stock' => true, 'track_expiry' => false, 'active' => true, 'created_by' => $this->user->id,
        ]);
        $page->call('deleteCategory', $category->id)->assertSet('successMessage', null)
            ->assertSet('errorMessage', __('inventory.cannot_delete_category_with_products'));
        $this->assertNotSoftDeleted($category);
        $this->assertSame($category->id, $product->refresh()->category_id);
    }

    public function test_category_delete_rechecks_children_and_rejects_stale_deletion_without_success(): void
    {
        $parent = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'رئيسي']);
        $page = Livewire::test(CategoryIndex::class);
        $child = ProductCategory::create([
            'company_id' => $this->company->id, 'name_ar' => 'فرعي', 'parent_id' => $parent->id,
        ]);
        $page->call('deleteCategory', $parent->id)
            ->assertSet('successMessage', null)->assertSet('errorMessage', __('inventory.category_has_children'));
        $this->assertNotSoftDeleted($parent);
        $this->assertSame($parent->id, $child->refresh()->parent_id);

        $page->call('deleteCategory', $child->id)->assertSet('successMessage', __('inventory.category_deleted_success'))
            ->call('deleteCategory', $parent->id)->assertSet('successMessage', __('inventory.category_deleted_success'))
            ->call('deleteCategory', $parent->id)->assertSet('successMessage', null)
            ->assertSet('errorMessage', __('inventory.catalog_record_unavailable'));
        $this->assertSoftDeleted($parent);
        $this->assertSoftDeleted($child);
    }

    public function test_product_creation_provisions_base_unit_row_with_factor_one(): void
    {
        Livewire::test(ProductForm::class)
            ->set('name_ar', 'مسحوق غسيل 3 كجم')
            ->set('sku', 'WASH-3KG')
            ->set('base_unit_id', $this->unitPiece->id)
            ->set('product_type', 'stock')
            ->set('track_stock', true)
            ->set('track_expiry', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee(__('inventory.product_saved_success'));

        /** @var Product $product */
        $product = Product::where('sku', 'WASH-3KG')->firstOrFail();

        // Exactly one ProductUnit base row must exist
        $baseUnitRow = ProductUnit::where('product_id', $product->id)
            ->where('unit_id', $this->unitPiece->id)
            ->first();

        $this->assertNotNull($baseUnitRow);
        $this->assertSame('1.000000', $baseUnitRow->conversion_to_base);
        $this->assertTrue((bool) $baseUnitRow->is_base);
        $this->assertTrue((bool) $baseUnitRow->active);
    }

    public function test_cannot_mutate_conversion_factor_when_movements_exist(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id,
            'name_ar' => 'شوكولاتة بالحليب',
            'sku' => 'CHOC-001',
            'base_unit_id' => $this->unitPiece->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitPiece->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'active' => true,
        ]);

        $boxUnit = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitBox->id,
            'conversion_to_base' => '12.000000',
            'is_base' => false,
            'active' => true,
        ]);

        // Record a stock movement using this product
        InventoryPrimitiveFixture::record(app(InventoryMovementService::class), new StockMovementCommand(
            companyId: $this->company->id,
            movementType: StockMovement::TYPE_OPENING_BALANCE,
            movementDate: '2026-10-01',
            lines: [
                new StockMovementLineCommand(
                    productId: $product->id,
                    warehouseId: $this->warehouse->id,
                    quantity: Quantity::of(10),
                    unitCostBase: '5.000000',
                ),
            ],
            sourceType: 'opening_balance',
            sourceId: 201,
            idempotencyKey: (string) Str::ulid(),
            createdBy: $this->user->id
        ));

        // Attempting to mutate conversion factor must throw HistoricalConversionLockedException
        $this->expectException(HistoricalConversionLockedException::class);
        app(UnitConversionService::class)->assertCanMutateConversion($product, $this->unitBox->id, '24.000000');
    }

    public function test_cannot_remove_alternate_unit_with_movement_history(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id,
            'name_ar' => 'بسكويت ويفر',
            'sku' => 'WAFER-001',
            'base_unit_id' => $this->unitPiece->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitPiece->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'active' => true,
        ]);

        $boxUnit = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitBox->id,
            'conversion_to_base' => '20.000000',
            'is_base' => false,
            'active' => true,
        ]);

        // Record a movement referencing this alternate unit
        InventoryPrimitiveFixture::record(app(InventoryMovementService::class), new StockMovementCommand(
            companyId: $this->company->id,
            movementType: StockMovement::TYPE_OPENING_BALANCE,
            movementDate: '2026-10-01',
            lines: [
                new StockMovementLineCommand(
                    productId: $product->id,
                    warehouseId: $this->warehouse->id,
                    quantity: Quantity::of(5),
                    unitCostBase: '50.000000',
                    unitId: $this->unitBox->id,
                ),
            ],
            sourceType: 'opening_balance',
            sourceId: 202,
            idempotencyKey: (string) Str::ulid(),
            createdBy: $this->user->id
        ));

        // Removing via ProductForm must show error and preserve the unit
        Livewire::test(ProductForm::class, ['publicId' => $product->public_id])
            ->call('removeAlternateUnit', $boxUnit->id)
            ->assertSee('لا يمكن حذف وحدة قياس لها حركات مخزنية مسجلة');

        $this->assertDatabaseHas('product_units', [
            'id' => $boxUnit->id,
        ]);
    }

    public function test_cannot_disable_track_expiry_when_lots_exist(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id,
            'name_ar' => 'حليب طويل الأجل',
            'sku' => 'MILK-UHT-01',
            'base_unit_id' => $this->unitPiece->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => true,
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitPiece->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'active' => true,
        ]);

        InventoryLot::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'lot_number' => 'LOT-2026-001',
            'expiry_date' => '2027-06-30',
            'received_date' => '2026-10-01',
            'source_type' => 'opening_stock',
            'source_id' => 1,
        ]);

        // Attempt to disable track_expiry in ProductForm
        Livewire::test(ProductForm::class, ['publicId' => $product->public_id])
            ->set('track_expiry', false)
            ->call('save')
            ->assertSee('لا يمكن إلغاء تتبع الصلاحية لوجود دفعات مسجلة مسبقاً');

        $product->refresh();
        $this->assertTrue((bool) $product->track_expiry);
    }

    public function test_unit_precision_is_validated_only_while_fractions_are_enabled(): void
    {
        $form = Livewire::test(UnitIndex::class)->call('openCreateModal')
            ->set('code', 'parcel')->set('name_ar', 'طرد')
            ->set('allow_fractions', true)->set('decimal_places', 7)
            ->call('save')->assertHasErrors(['decimal_places' => 'max'])
            ->assertSet('showModal', true)->assertSet('successMessage', null);
        $form->set('allow_fractions', false)->assertHasNoErrors('decimal_places')
            ->assertDontSeeHtml('id="unit-decimal-places"')->call('save')->assertHasNoErrors()
            ->assertSet('showModal', false)->assertSet('errorMessage', null);
        $unit = Unit::where('code', 'parcel')->sole();
        $this->assertFalse($unit->allows_fraction);
        $this->assertSame(0, $unit->decimal_places);

        $form->call('openEditModal', $unit->id)->set('allow_fractions', true)
            ->set('decimal_places', 6)->call('save')->assertHasNoErrors();
        $this->assertSame(6, $unit->refresh()->decimal_places);
    }

    public function test_category_edits_validate_the_current_tree_and_allow_an_unchanged_retry(): void
    {
        $root = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Root']);
        $child = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Child']);
        $leaf = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Leaf', 'parent_id' => $child->id]);
        $form = Livewire::test(CategoryIndex::class)->call('openEditModal', $root->id)
            ->set('name_ar', 'New name')->set('parent_id', $leaf->id);

        // Another editor moves the subtree after the first editor selected a parent.
        Livewire::test(CategoryIndex::class)->call('openEditModal', $child->id)
            ->set('parent_id', $root->id)->call('save')->assertHasNoErrors();
        $form->call('save')->assertHasErrors('parent_id')->assertSee(__('inventory.category_invalid_parent'))
            ->assertSet('showModal', true)->assertSet('successMessage', null)
            ->assertSet('parent_id', $leaf->id)->assertSet('name_ar', 'New name')
            ->assertDontSee('Category hierarchy cycle detected');
        $this->assertNull($root->refresh()->parent_id);
        $this->assertSame('Root', $root->name_ar);

        $form->set('parent_id', null)->call('save')->assertHasNoErrors()->assertSet('showModal', false);
        $this->assertSame('New name', $root->refresh()->name_ar);
        $form->call('openEditModal', $root->id)->call('save')->assertHasNoErrors()
            ->assertSet('showModal', false)->assertSet('successMessage', __('inventory.category_saved_success'));
    }

    public function test_preexisting_cyclic_ancestry_blocks_create_and_edit_without_partial_writes(): void
    {
        $a = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'A']);
        $b = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'B', 'parent_id' => $a->id]);
        $other = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Other']);
        // Simulate a legacy cycle created by an update that skipped model events.
        ProductCategory::whereKey($a->id)->update(['parent_id' => $b->id]);
        foreach ([['openCreateModal'], ['openEditModal', $other->id]] as $action) {
            Livewire::test(CategoryIndex::class)->call(...$action)->set('parent_id', $a->id)
                ->set('name_ar', 'Blocked')->call('save')->assertHasErrors('parent_id')
                ->assertSet('showModal', true)->assertSet('successMessage', null);
        }
        $this->assertFalse(ProductCategory::where('name_ar', 'Blocked')->exists());
        $this->assertNull($other->refresh()->parent_id);
    }

    public function test_deleted_category_and_parent_fail_locally_without_losing_input(): void
    {
        $target = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Target']);
        $parent = ProductCategory::create(['company_id' => $this->company->id, 'name_ar' => 'Parent']);
        $form = Livewire::test(CategoryIndex::class)->call('openEditModal', $target->id)
            ->set('name_ar', 'Keep me')->set('parent_id', $parent->id);
        $parent->delete();
        $form->call('save')->assertHasErrors('parent_id')->assertSet('name_ar', 'Keep me');
        $target->delete();
        $form->set('parent_id', null)->call('save')->assertSet('showModal', true)
            ->assertSet('successMessage', null)->assertSet('name_ar', 'Keep me')
            ->assertSee(__('inventory.catalog_record_unavailable'))->assertDontSee('No query results');
        $this->assertSame('Target', ProductCategory::withTrashed()->findOrFail($target->id)->name_ar);
        $this->assertSoftDeleted($target);
    }

    public function test_other_catalog_editors_keep_the_dialog_open_when_the_record_disappears(): void
    {
        $fields = ['company_id' => $this->company->id, 'name_ar' => 'Before'];
        $records = [
            BrandIndex::class => Brand::create($fields),
            WarehouseIndex::class => Warehouse::create($fields + ['code' => 'other']),
            UnitIndex::class => Unit::create($fields + ['code' => 'other']),
        ];
        foreach ($records as $editor => $record) {
            $form = Livewire::test($editor)->call('openEditModal', $record->id)->set('name_ar', 'Unsaved');
            $record->delete();
            $form->call('save')->assertSet('showModal', true)->assertSet('name_ar', 'Unsaved')
                ->assertSet('successMessage', null)->assertSee(__('inventory.catalog_record_unavailable'))
                ->assertDontSee('No query results');
        }
    }

    public function test_warehouse_retry_replaces_the_modal_error_with_only_the_success_notice(): void
    {
        $error = __('inventory.cannot_deactivate_default_warehouse');
        $form = Livewire::test(WarehouseIndex::class)->call('openEditModal', $this->warehouse->id)
            ->set('active', false)->call('save')->assertSet('showModal', true)
            ->assertSet('successMessage', null)->assertSet('errorMessage', $error);
        $document = new \DOMDocument;
        $document->loadHTML($form->html(false), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//*[@role="dialog"]//*[@role="alert"]')->length);
        $this->assertSame(1, substr_count($form->html(false), $error));

        $form->set('active', true)->call('save')->assertHasNoErrors()
            ->assertSet('showModal', false)->assertSet('errorMessage', null)
            ->assertDontSee($error)->assertSee(__('inventory.warehouse_saved_success'));
        $this->assertTrue((bool) $this->warehouse->refresh()->active);
    }

    public function test_new_catalog_attempt_clears_previous_outcomes_before_validation(): void
    {
        foreach ([BrandIndex::class, CategoryIndex::class, UnitIndex::class, WarehouseIndex::class] as $component) {
            Livewire::test($component)->call('openCreateModal')
                ->set('successMessage', 'previous success')->set('errorMessage', 'previous error')
                ->call('save')->assertHasErrors('name_ar')->assertSet('showModal', true)
                ->assertSet('successMessage', null)->assertSet('errorMessage', null)
                ->assertDontSee('previous success')->assertDontSee('previous error');
        }
    }

    public function test_unit_service_errors_are_redacted_and_cleared_on_cancel(): void
    {
        $this->mock(ProductCatalogService::class, function ($mock): void {
            $mock->shouldReceive('updateUnit')->once()->andThrow(new \RuntimeException('internal database details'));
        });
        Livewire::test(UnitIndex::class)->call('openEditModal', $this->unitPiece->id)
            ->call('save')->assertSet('showModal', true)->assertSet('successMessage', null)
            ->assertSet('errorMessage', __('inventory.catalog_change_failed'))
            ->assertDontSee('internal database details')
            ->set('showModal', false)->assertSet('errorMessage', null);
    }

    public function test_cannot_deactivate_or_unset_sole_default_warehouse(): void
    {
        // Sole default warehouse is $this->warehouse
        Livewire::test(WarehouseIndex::class)
            ->call('openEditModal', $this->warehouse->id)
            ->set('active', false)
            ->set('is_default', false)
            ->call('save')
            ->assertSee('لا يمكن');

        $this->warehouse->refresh();
        $this->assertTrue((bool) $this->warehouse->is_default);
        $this->assertTrue((bool) $this->warehouse->active);
    }

    public function test_setting_new_default_warehouse_atomically_updates_previous_and_settings(): void
    {
        // Create second warehouse
        $warehouse2 = Warehouse::create([
            'company_id' => $this->company->id,
            'name_ar' => 'مستودع الخليل الجديد',
            'code' => 'WH-HEB',
            'is_default' => false,
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        // Edit warehouse2 and set is_default = true
        Livewire::test(WarehouseIndex::class)
            ->call('openEditModal', $warehouse2->id)
            ->set('is_default', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->warehouse->refresh();
        $warehouse2->refresh();

        $this->assertFalse((bool) $this->warehouse->is_default);
        $this->assertTrue((bool) $warehouse2->is_default);

        $settings = CompanyInventorySettings::where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame($warehouse2->id, $settings->default_warehouse_id);
    }

    public function test_pre_history_base_unit_change_reconciles_existing_alternate_unit(): void
    {
        $product = Product::create([
            'company_id' => $this->company->id,
            'name_ar' => 'صنف تعديل الوحدة',
            'sku' => 'UNIT-SWAP-01',
            'base_unit_id' => $this->unitPiece->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitPiece->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'active' => true,
        ]);

        $altUnit = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->unitBox->id,
            'conversion_to_base' => '12.000000',
            'is_base' => false,
            'active' => true,
        ]);

        // 1. Must reject when alternate units exist
        Livewire::test(ProductForm::class, ['publicId' => $product->public_id])
            ->set('base_unit_id', $this->unitBox->id)
            ->call('save')
            ->assertSet('errorMessage', "Cannot change base unit: product [{$product->id}] has alternate unit configurations. Alternate units must be removed first.");

        $product->refresh();
        $this->assertSame($this->unitPiece->id, $product->base_unit_id);

        // 2. Remove alternate unit -> Product is now pristine -> Base change succeeds
        $altUnit->delete();

        Livewire::test(ProductForm::class, ['publicId' => $product->public_id])
            ->set('base_unit_id', $this->unitBox->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('errorMessage', null);

        $product->refresh();
        $this->assertSame($this->unitBox->id, $product->base_unit_id);

        $baseRows = ProductUnit::where('product_id', $product->id)->where('is_base', true)->get();
        $this->assertCount(1, $baseRows, 'Pristine base unit change must leave exactly one base row.');
        $this->assertSame($this->unitBox->id, $baseRows->first()->unit_id);
        $this->assertSame('1.000000', $baseRows->first()->conversion_to_base);
    }

    public function test_unit_index_correctly_renders_allows_fraction_status_in_arabic_and_english(): void
    {
        // 1. Arabic locale
        app()->setLocale('ar');
        $arTest = Livewire::test(UnitIndex::class);
        $arHtml = $arTest->html();

        // Fraction units show Yes (نعم)
        $this->assertStringContainsString('كيلوغرام', $arHtml);
        $this->assertStringContainsString('لتر', $arHtml);
        $this->assertStringContainsString('متر', $arHtml);
        $this->assertStringContainsString('غرام', $arHtml);
        $this->assertStringContainsString('نعم', $arHtml);

        // Discrete units show No (لا)
        $this->assertStringContainsString('قطعة', $arHtml);
        $this->assertStringContainsString('كرتونة', $arHtml);
        $this->assertStringContainsString('صندوق', $arHtml);
        $this->assertStringContainsString('لا', $arHtml);

        // 2. English locale
        app()->setLocale('en');
        $enTest = Livewire::test(UnitIndex::class);
        $enHtml = $enTest->html();

        // Fraction units show Yes
        $this->assertStringContainsString('Kilogram', $enHtml);
        $this->assertStringContainsString('Liter', $enHtml);
        $this->assertStringContainsString('Meter', $enHtml);
        $this->assertStringContainsString('Yes', $enHtml);

        // Discrete units show No
        $this->assertStringContainsString('Piece', $enHtml);
        $this->assertStringContainsString('Carton', $enHtml);
        $this->assertStringContainsString('No', $enHtml);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Accounting\EnsurePhase7FoundationAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\SalesInvoice;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Sales\SalesDocumentRules;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SalesSelectedUnitReadOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private Warehouse $warehouse;

    private Unit $pieceUnit;

    private Unit $cartonUnit;

    private Unit $boxUnit;

    private Product $product;

    private ProductUnit $baseProductUnit;

    private ProductUnit $cartonProductUnit;

    private Customer $customer;

    private MoneyAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['locale' => 'en']);
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة اختبار الوحدات',
            'name_en' => 'Selected Unit Opt Co',
            'base_currency_code' => 'ILS',
        ]);
        app(EnsurePhase7FoundationAction::class)->execute($this->company);

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->firstOrFail();
        $this->pieceUnit = Unit::where('company_id', $this->company->id)->where('code', 'piece')->firstOrFail();
        $this->cartonUnit = Unit::where('company_id', $this->company->id)->where('code', 'carton')->firstOrFail();
        $this->boxUnit = Unit::where('company_id', $this->company->id)->where('code', 'box')->firstOrFail();

        $this->product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'زيت زيتون',
            'name_en' => 'Olive Oil',
            'sku' => 'UNIT-OPT-01',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_purchase_cost_base' => '10.000000',
            'default_sale_price_base' => '25.000000',
        ], $this->owner->id)->refresh();

        $this->baseProductUnit = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $this->product->id)
            ->where('is_base', true)
            ->firstOrFail();

        $this->cartonProductUnit = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->product->id,
            'unit_id' => $this->cartonUnit->id,
            'conversion_to_base' => '12.000000',
            'is_base' => false,
            'is_default_sale' => false,
            'is_default_purchase' => false,
            'active' => true,
        ]);

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->warehouse,
            quantity: Quantity::of('200'),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'unit-opt-opening',
            movementDate: '2026-10-01',
        );

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الاختبار',
            'name_en' => 'Unit Opt Customer',
            'default_currency_code' => 'ILS',
            'preferred_locale' => 'en',
            'created_by' => $this->owner->id,
            'status' => 'active',
        ]);

        $this->cashAccount = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_CASH,
            'currency_code' => 'ILS',
            'name_ar' => 'صندوق الشيكل',
            'name_en' => 'ILS Cash',
        ]);
    }

    public function test_unit_conversion_service_keeps_original_public_signatures(): void
    {
        $this->assertSame(2, (new ReflectionMethod(UnitConversionService::class, 'toBase'))->getNumberOfParameters());
        $this->assertSame(2, (new ReflectionMethod(UnitConversionService::class, 'fromBase'))->getNumberOfParameters());
        $this->assertSame(1, (new ReflectionMethod(UnitConversionService::class, 'validateProductBaseInvariants'))->getNumberOfParameters());
        $this->assertSame(1, (new ReflectionMethod(UnitConversionService::class, 'getHealthyBaseUnit'))->getNumberOfParameters());
    }

    public function test_selected_unit_reuses_fresh_reads_with_locked_product_for_default_and_alternate(): void
    {
        $rules = app(SalesDocumentRules::class);

        [$defaultSelected, $defaultQueries] = $this->captureSelectedUnitQueries(
            fn (): ProductUnit => $rules->selectedUnit($this->product, $this->baseProductUnit->id, Quantity::of('3'))
        );

        $this->assertSame((int) $this->baseProductUnit->id, (int) $defaultSelected->id);
        $this->assertCount(4, $defaultQueries);
        $this->assertCount(1, array_filter($defaultQueries, static fn (string $sql): bool => str_contains($sql, '`products`')));
        $this->assertCount(1, array_filter($defaultQueries, static fn (string $sql): bool => str_contains($sql, '`units`')));
        $this->assertCount(2, array_filter($defaultQueries, static fn (string $sql): bool => str_contains($sql, '`product_units`')));

        [$alternateSelected, $alternateQueries] = $this->captureSelectedUnitQueries(
            fn (): ProductUnit => $rules->selectedUnit($this->product, $this->cartonProductUnit->id, Quantity::of('2'))
        );

        $this->assertSame((int) $this->cartonProductUnit->id, (int) $alternateSelected->id);
        $this->assertCount(6, $alternateQueries);
        $this->assertCount(1, array_filter($alternateQueries, static fn (string $sql): bool => str_contains($sql, '`products`')));
        $this->assertCount(2, array_filter($alternateQueries, static fn (string $sql): bool => str_contains($sql, '`units`')));
        $this->assertCount(3, array_filter($alternateQueries, static fn (string $sql): bool => str_contains($sql, '`product_units`')));
    }

    public function test_nonbase_default_allows_selecting_default_base_and_third_unit(): void
    {
        $boxProductUnit = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->product->id,
            'unit_id' => $this->boxUnit->id,
            'conversion_to_base' => '6.000000',
            'is_base' => false,
            'is_default_sale' => false,
            'is_default_purchase' => false,
            'active' => true,
        ]);

        $this->baseProductUnit->update(['is_default_sale' => false]);
        $this->cartonProductUnit->update(['is_default_sale' => true]);

        $rules = app(SalesDocumentRules::class);

        // Selecting default (non-base carton)
        [$defaultSelected, $defaultQueries] = $this->captureSelectedUnitQueries(
            fn (): ProductUnit => $rules->selectedUnit($this->product, null, Quantity::of('2'))
        );
        $this->assertSame((int) $this->cartonProductUnit->id, (int) $defaultSelected->id);
        $this->assertCount(5, $defaultQueries);

        // Selecting base unit when default is non-base (piece unit reused from selected)
        [$baseSelected, $baseQueries] = $this->captureSelectedUnitQueries(
            fn (): ProductUnit => $rules->selectedUnit($this->product, $this->baseProductUnit->id, Quantity::of('4'))
        );
        $this->assertSame((int) $this->baseProductUnit->id, (int) $baseSelected->id);
        $this->assertCount(6, $baseQueries);

        // Selecting 3rd unit when default is non-base (must also verify piece base unit)
        [$thirdSelected, $thirdQueries] = $this->captureSelectedUnitQueries(
            fn (): ProductUnit => $rules->selectedUnit($this->product, $boxProductUnit->id, Quantity::of('3'))
        );
        $this->assertSame((int) $boxProductUnit->id, (int) $thirdSelected->id);
        $this->assertCount(7, $thirdQueries);
    }

    public function test_fractional_alternate_unit_enforces_integer_base_constraints(): void
    {
        $this->cartonUnit->update(['allows_fraction' => true, 'decimal_places' => 2]);
        $rules = app(SalesDocumentRules::class);

        // 0.5 carton * 12 = 6 pieces (exact integer base) passes
        $selected = DB::transaction(
            fn (): ProductUnit => $rules->selectedUnit($this->product, $this->cartonProductUnit->id, Quantity::of('0.5'))
        );
        $this->assertSame((int) $this->cartonProductUnit->id, (int) $selected->id);

        // 0.1 carton * 12 = 1.2 pieces fails integer-only base unit
        try {
            DB::transaction(function () use ($rules): void {
                $rules->selectedUnit($this->product, $this->cartonProductUnit->id, Quantity::of('0.1'));
            });
            $this->fail('Expected InvalidQuantityException for fractional base conversion result.');
        } catch (InvalidQuantityException) {
            $this->addToAssertionCount(1);
        }

        // Direct fractional quantity on integer-only base unit fails
        $this->expectException(InvalidQuantityException::class);
        DB::transaction(function () use ($rules): void {
            $rules->selectedUnit($this->product, $this->baseProductUnit->id, Quantity::of('1.5'));
        });
    }

    public function test_selected_unit_rejects_duplicate_default_and_duplicate_base_rows(): void
    {
        $rules = app(SalesDocumentRules::class);

        // Duplicate is_default_sale=true
        $this->cartonProductUnit->update(['is_default_sale' => true]);
        try {
            DB::transaction(function () use ($rules): void {
                $rules->selectedUnit($this->product, null, Quantity::of('1'));
            });
            $this->fail('Expected InvalidArgumentException for duplicate default sales units.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Restore single default, then add duplicate is_base=true row
        $this->cartonProductUnit->update(['is_default_sale' => false, 'is_base' => true]);
        $this->expectException(InvalidUnitConversionException::class);
        DB::transaction(function () use ($rules): void {
            $rules->selectedUnit($this->product, $this->baseProductUnit->id, Quantity::of('1'));
        });
    }

    public function test_selected_unit_rejects_foreign_and_inactive_units(): void
    {
        $rules = app(SalesDocumentRules::class);

        $otherProduct = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صنف آخر',
            'name_en' => 'Other Product',
            'sku' => 'UNIT-OPT-02',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_purchase_cost_base' => '5.000000',
        ], $this->owner->id);
        $otherUnit = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $otherProduct->id)
            ->firstOrFail();

        try {
            DB::transaction(function () use ($rules, $otherUnit): void {
                $rules->selectedUnit($this->product, $otherUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected ModelNotFoundException for foreign product unit.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->cartonProductUnit->update(['active' => false]);
        try {
            DB::transaction(function () use ($rules): void {
                $rules->selectedUnit($this->product, $this->cartonProductUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected InvalidUnitConversionException for inactive product unit.');
        } catch (InvalidUnitConversionException) {
            $this->addToAssertionCount(1);
        }

        $this->cartonProductUnit->update(['active' => true]);
        Unit::whereKey($this->cartonUnit->id)->update(['active' => false]);
        try {
            DB::transaction(function () use ($rules): void {
                $rules->selectedUnit($this->product, $this->cartonProductUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected InvalidUnitConversionException for inactive alternate unit.');
        } catch (InvalidUnitConversionException) {
            $this->addToAssertionCount(1);
        }

        Unit::whereKey($this->pieceUnit->id)->update(['active' => false]);
        $this->expectException(InvalidUnitConversionException::class);
        DB::transaction(function () use ($rules): void {
            $rules->selectedUnit($this->product, $this->baseProductUnit->id, Quantity::of('1'));
        });
    }

    public function test_selected_unit_rejects_stale_soft_deleted_and_forged_supplied_models(): void
    {
        $rules = app(SalesDocumentRules::class);
        $staleProduct = Product::where('company_id', $this->company->id)->whereKey($this->product->id)->firstOrFail();

        // 1. Spoofed baseUnit relation on supplied Product cannot relax DB integer constraint
        $spoofedBaseUnit = new Unit([
            'company_id' => $this->company->id,
            'allows_fraction' => true,
            'decimal_places' => 4,
            'active' => true,
        ]);
        $spoofedBaseUnit->id = $this->pieceUnit->id;
        $staleProduct->setRelation('baseUnit', $spoofedBaseUnit);

        try {
            DB::transaction(function () use ($rules, $staleProduct): void {
                $rules->selectedUnit($staleProduct, $this->baseProductUnit->id, Quantity::of('1.5'));
            });
            $this->fail('Expected InvalidQuantityException against DB base unit.');
        } catch (InvalidQuantityException) {
            $this->addToAssertionCount(1);
        }

        // 2. Forged unsaved Product model (even carrying a real persisted ID) is rejected
        $forgedProduct = new Product([
            'company_id' => $this->company->id,
            'active' => true,
            'base_unit_id' => $this->pieceUnit->id,
        ]);
        $forgedProduct->id = $this->product->id;
        try {
            DB::transaction(function () use ($rules, $forgedProduct): void {
                $rules->selectedUnit($forgedProduct, $this->baseProductUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected InvalidUnitConversionException for unsaved forged product.');
        } catch (InvalidUnitConversionException) {
            $this->addToAssertionCount(1);
        }

        // 3. Stale Product model whose DB row was deactivated is rejected
        Product::whereKey($this->product->id)->update(['active' => false]);
        try {
            DB::transaction(function () use ($rules, $staleProduct): void {
                $rules->selectedUnit($staleProduct, $this->baseProductUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected InvalidArgumentException for DB-deactivated product.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // 4. Stale Product model whose DB base_unit_id changed is validated against fresh DB base_unit_id
        Product::whereKey($this->product->id)->update(['active' => true, 'base_unit_id' => $this->cartonUnit->id]);
        try {
            DB::transaction(function () use ($rules, $staleProduct): void {
                $rules->selectedUnit($staleProduct, $this->baseProductUnit->id, Quantity::of('1'));
            });
            $this->fail('Expected InvalidUnitConversionException when DB base_unit_id changed.');
        } catch (InvalidUnitConversionException) {
            $this->addToAssertionCount(1);
        }

        // 5. Soft-deleted Product in DB while caller holds stale instance is rejected
        Product::whereKey($this->product->id)->update(['base_unit_id' => $this->pieceUnit->id]);
        $this->product->delete();
        $this->expectException(InvalidUnitConversionException::class);
        DB::transaction(function () use ($rules, $staleProduct): void {
            $rules->selectedUnit($staleProduct, $this->baseProductUnit->id, Quantity::of('1'));
        });
    }

    public function test_preview_keeps_each_line_and_aggregates_stock_across_repeated_and_distinct_units(): void
    {
        $commands = app(SalesInvoiceCommands::class);
        $draft = $this->mixedUnitDraft($commands);

        $preview = $commands->preview($draft, $this->owner);

        $this->assertSame([], $preview['blockers']);
        $this->assertSame(['12.000000', '24.000000', '3.000000'], array_column($preview['lines'], 'quantity_base'));
        $products = $preview['stock_availability']['products'];
        $this->assertCount(1, $products);
        $this->assertSame((int) $this->product->id, $products[0]['product_id']);
        $this->assertSame('39.000000', $products[0]['quantity_needed_base']);
    }

    /** @return array<string, array{string}> */
    public static function changedPriceSources(): array
    {
        return [
            'product' => ['product'],
            'repeated carton' => ['cartonProductUnit'],
            'distinct piece' => ['baseProductUnit'],
        ];
    }

    #[DataProvider('changedPriceSources')]
    public function test_confirmation_rechecks_each_price_fingerprint(string $source): void
    {
        $commands = app(SalesInvoiceCommands::class);
        $draft = $this->mixedUnitDraft($commands);
        $preview = $commands->preview($draft, $this->owner);
        $this->assertTrue($preview['can_execute']);

        $this->{$source}->update(['default_sale_price_base' => '31.000000']);

        try {
            $commands->execute($draft, $this->owner, $preview['confirmation_token'], (string) Str::uuid());
            $this->fail('A changed catalog price must invalidate confirmation.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame('Inventory, tax, or pricing context has changed since preview.', $exception->getMessage());
        }

        $this->assertTrue($draft->refresh()->isDraft());
        $fresh = $commands->preview($draft, $this->owner);
        $this->assertTrue($fresh['can_execute']);
        $this->assertSame($preview['draft_revision'], $fresh['draft_revision']);
        $this->assertNotSame($preview['preview_revision'], $fresh['preview_revision']);
    }

    public function test_preview_revalidates_fractional_quantity_on_second_line_of_same_unit(): void
    {
        $this->cartonUnit->update(['allows_fraction' => true, 'decimal_places' => 2]);
        $commands = app(SalesInvoiceCommands::class);
        $draft = $this->mixedUnitDraft($commands, '0.5');
        $this->assertTrue($commands->preview($draft, $this->owner)['can_execute']);

        // Half a carton still converts to six whole pieces. Only the carton rule changed.
        $this->cartonUnit->update(['allows_fraction' => false, 'decimal_places' => 0]);

        $this->expectException(InvalidQuantityException::class);
        $this->expectExceptionMessage('does not allow fractional quantities');
        $commands->preview($draft, $this->owner);
    }

    private function mixedUnitDraft(SalesInvoiceCommands $commands, string $secondQuantity = '2'): SalesInvoice
    {
        $carton = [
            'product_id' => $this->product->id,
            'product_unit_id' => $this->cartonProductUnit->id,
            'item_description' => 'Olive Oil',
            'quantity' => '1',
            'unit_price' => '300.00',
            'discount_type' => null,
            'discount_value' => '0',
            'tax_rate_id' => null,
        ];

        return $commands->create($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-05',
            'due_date' => '2026-11-05',
            'document_locale' => 'en',
            'lines' => [
                $carton,
                [...$carton, 'quantity' => $secondQuantity],
                [...$carton, 'product_unit_id' => $this->baseProductUnit->id, 'quantity' => '3', 'unit_price' => '25.00'],
            ],
        ], (string) Str::uuid());
    }

    public function test_sales_checkout_preview_and_execute_parity_preserved(): void
    {
        $commands = app(SalesInvoiceCommands::class);
        $immediate = app(ImmediateSaleCommands::class);

        $draft = $commands->create($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-05',
            'due_date' => '2026-11-05',
            'document_locale' => 'en',
            'lines' => [[
                'product_id' => $this->product->id,
                'product_unit_id' => $this->baseProductUnit->id,
                'item_description' => 'Olive Oil',
                'quantity' => '2',
                'unit_price' => '80.00',
                'discount_type' => null,
                'discount_value' => '0',
                'tax_rate_id' => null,
            ]],
        ], (string) Str::uuid());

        $preview = $immediate->preview($draft, $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '160.00',
            'exchange_rate' => '1.0000000000',
        ]);

        $executed = $immediate->execute($draft, $this->owner, $preview['confirmation_token'], (string) Str::uuid());

        /** @var SalesInvoice $posted */
        $posted = $executed['invoice'];
        /** @var CustomerPayment|null $payment */
        $payment = $executed['payment'];

        $this->assertSame(SalesInvoice::STATUS_POSTED, $posted->status);
        $this->assertSame('160.000000', (string) $posted->grand_total_currency);
        $this->assertNotNull($payment);
        $this->assertSame('160.000000', (string) $payment->amount);
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_PAID, $posted->derivedPaymentStatus());
    }

    /**
     * @param  callable(): ProductUnit  $callback
     * @return array{0: ProductUnit, 1: list<string>}
     */
    private function captureSelectedUnitQueries(callable $callback): array
    {
        return DB::transaction(function () use ($callback): array {
            Product::where('company_id', $this->company->id)
                ->whereKey($this->product->id)
                ->lockForUpdate()
                ->firstOrFail();

            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $selected = $callback();
                $queries = array_values(array_map(
                    static fn (array $entry): string => (string) $entry['query'],
                    DB::getQueryLog()
                ));
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            return [$selected, $queries];
        });
    }
}

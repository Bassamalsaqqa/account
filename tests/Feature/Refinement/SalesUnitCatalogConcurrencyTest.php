<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Accounting\EnsurePhase7FoundationAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Domain\Inventory\Exceptions\HistoricalConversionLockedException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class SalesUnitCatalogConcurrencyTest extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    private User $owner;

    private User $seller;

    private Company $company;

    private Warehouse $warehouse;

    private Unit $pieceUnit;

    private Unit $cartonUnit;

    private Customer $customer;

    private MoneyAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterIsolatedDisposableSchema();

        app(CompanyContext::class)->clear();

        $this->owner = User::factory()->create(['locale' => 'en']);
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة اختبار التزامن للوحدات',
            'name_en' => 'Unit Catalog Race Co',
            'base_currency_code' => 'ILS',
        ]);
        app(EnsurePhase7FoundationAction::class)->execute($this->company);

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seller = User::factory()->create(['locale' => 'en']);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->seller->id,
            'role' => 'sales',
            'status' => 'active',
        ]);
        $this->seller->givePermissionTo([
            'sales.invoice.view',
            'sales.invoice.create',
            'sales.invoice.edit_draft',
            'sales.invoice.post',
        ]);

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->firstOrFail();
        $this->pieceUnit = Unit::where('company_id', $this->company->id)->where('code', 'piece')->firstOrFail();
        $this->cartonUnit = Unit::where('company_id', $this->company->id)->where('code', 'carton')->firstOrFail();

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل التزامن',
            'name_en' => 'Concurrency Customer',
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

    protected function tearDown(): void
    {
        try {
            $this->exitAndVerifyIsolatedDisposableSchema();
        } finally {
            parent::tearDown();
        }
    }

    public function test_sales_product_selection_overlapping_pristine_base_unit_update_in_both_commit_orders(): void
    {
        // Order A: Catalog updateProduct() (pristine base_unit_id + default_sale_price_base + name_en)
        // holds products lock first; SalesProductSelection::select() blocks and must return a coherent
        // post-commit snapshot (new base ProductUnit ID + new price + new description, never mixed).
        $productA = $this->createNonStockProduct('PRISTINE-A', 'Olive Oil', '10.000000');
        $oldBasePuA = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $productA->id)
            ->where('is_base', true)
            ->firstOrFail();

        [$catalogOutA, $selectOutA] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $productA->id,
                'data' => [
                    'name_ar' => 'زيت زيتون كرتون',
                    'name_en' => 'Olive Oil Carton',
                    'base_unit_id' => $this->cartonUnit->id,
                    'default_sale_price_base' => '120.000000',
                ],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->seller->id,
                'operation' => 'select_product',
                'product_id' => $productA->id,
                'product_unit_id' => null,
                'exchange_rate' => '1.0000000000',
                'warehouse_id' => $this->warehouse->id,
            ],
            expectedWaitTable: 'products',
        );

        $this->assertSame('ok', $catalogOutA['outcome'], json_encode($catalogOutA));
        $this->assertSame('ok', $selectOutA['outcome'], json_encode($selectOutA));

        $newBasePuA = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $productA->id)
            ->where('is_base', true)
            ->firstOrFail();
        $this->assertNotSame((int) $oldBasePuA->id, (int) $newBasePuA->id);
        $this->assertSame((int) $this->cartonUnit->id, (int) $newBasePuA->unit_id);

        $selectedA = $selectOutA['selected'];
        $this->assertSame((int) $newBasePuA->id, (int) $selectedA['product_unit_id']);
        $this->assertSame('120.00', (string) $selectedA['unit_price']);
        $this->assertSame('Olive Oil Carton', (string) $selectedA['item_description']);

        // Order B: SalesProductSelection::select() holds products lock first; catalog updateProduct() waits.
        $productB = $this->createNonStockProduct('PRISTINE-B', 'Olive Oil B', '10.000000');
        $oldBasePuB = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $productB->id)
            ->where('is_base', true)
            ->firstOrFail();

        [$selectOutB, $catalogOutB] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->seller->id,
                'operation' => 'select_product',
                'product_id' => $productB->id,
                'product_unit_id' => null,
                'exchange_rate' => '1.0000000000',
                'warehouse_id' => $this->warehouse->id,
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $productB->id,
                'data' => [
                    'name_ar' => 'زيت زيتون كرتون ب',
                    'name_en' => 'Olive Oil Carton B',
                    'base_unit_id' => $this->cartonUnit->id,
                    'default_sale_price_base' => '120.000000',
                ],
            ],
            expectedWaitTable: 'products',
        );

        $this->assertSame('ok', $selectOutB['outcome'], json_encode($selectOutB));
        $this->assertSame('ok', $catalogOutB['outcome'], json_encode($catalogOutB));
        $this->assertSame((int) $oldBasePuB->id, (int) $selectOutB['selected']['product_unit_id']);
        $this->assertSame('10.00', (string) $selectOutB['selected']['unit_price']);

        // Attempting to create a draft from the pre-update unit ID or stale suggested price fails closed.
        $this->actingAs($this->seller);
        app(CompanyContext::class)->setCompany($this->company, $this->seller);
        setPermissionsTeamId($this->company->id);
        try {
            app(SalesInvoiceCommands::class)->create($this->company, $this->seller, [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'issue_date' => '2026-10-05',
                'due_date' => '2026-11-05',
                'document_locale' => 'en',
                'lines' => [[
                    'product_id' => $productB->id,
                    'product_unit_id' => $oldBasePuB->id,
                    'item_description' => 'Olive Oil B',
                    'quantity' => '1',
                    'unit_price' => '10.00',
                    'discount_type' => null,
                    'discount_value' => '0',
                    'tax_rate_id' => null,
                ]],
            ], (string) Str::uuid());
            $this->fail('Expected ModelNotFoundException for replaced pre-update ProductUnit.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            app(SalesInvoiceCommands::class)->create($this->company, $this->seller, [
                'customer_id' => $this->customer->id,
                'warehouse_id' => $this->warehouse->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'issue_date' => '2026-10-05',
                'due_date' => '2026-11-05',
                'document_locale' => 'en',
                'lines' => [[
                    'product_id' => $productB->id,
                    'product_unit_id' => null,
                    'item_description' => 'Olive Oil B',
                    'quantity' => '1',
                    'unit_price' => '10.00',
                    'discount_type' => null,
                    'discount_value' => '0',
                    'tax_rate_id' => null,
                ]],
            ], (string) Str::uuid());
            $this->fail('Expected AuthorizationException when non-privileged seller submits stale pre-update price.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Fresh UI selection via Livewire InvoiceForm sees the committed post-update base unit & price and posts cleanly.
        app()->setLocale('en');
        $form = Livewire::test(InvoiceForm::class)
            ->set('customer_id', $this->customer->id)
            ->call('selectProduct', 0, $productB->id);
        $newBasePuB = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $productB->id)
            ->where('is_base', true)
            ->firstOrFail();
        $form->assertSet('lines.0.product_unit_id', (int) $newBasePuB->id)
            ->assertSet('lines.0.unit_price', '120.00')
            ->assertSet('lines.0.item_description', 'Olive Oil Carton B')
            ->call('saveAndConfirm')
            ->assertHasNoErrors();

        $posted = SalesInvoice::where('company_id', $this->company->id)->sole();
        $this->assertSame(SalesInvoice::STATUS_POSTED, $posted->status);
        $this->assertSame('120.000000', (string) $posted->grand_total_currency);
        $this->assertSame((int) $newBasePuB->id, (int) $posted->lines()->sole()->product_unit_id);
        $this->assertAllSixReconciliationsPass();
    }

    public function test_sales_selection_and_draft_create_overlapping_default_sale_unit_update_in_both_commit_orders(): void
    {
        [$product, $piecePu, $cartonPu] = $this->createStockProductWithCarton('DEF-RACE-01', '200', '25.000000');

        // Order A: Catalog promotes carton (conversion=12) to is_default_sale=true while holding lock;
        // SalesProductSelection::select(null) waits on products lock and resolves carton (300.00, avail 16).
        [$catalogOutA, $selectOutA] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_alternate_unit',
                'product_id' => $product->id,
                'unit_id' => $this->cartonUnit->id,
                'conversion_to_base' => '12.000000',
                'is_default_sale' => true,
                'is_default_purchase' => false,
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->seller->id,
                'operation' => 'select_product',
                'product_id' => $product->id,
                'product_unit_id' => null,
                'exchange_rate' => '1.0000000000',
                'warehouse_id' => $this->warehouse->id,
            ],
            expectedWaitTable: 'products',
        );

        $this->assertSame('ok', $catalogOutA['outcome'], json_encode($catalogOutA));
        $this->assertSame('ok', $selectOutA['outcome'], json_encode($selectOutA));
        $this->assertSame((int) $cartonPu->id, (int) $selectOutA['selected']['product_unit_id']);
        $this->assertSame('300.00', (string) $selectOutA['selected']['unit_price']);
        $this->assertSame('16.666666', (string) $selectOutA['selected']['available_quantity']);

        // Order B: SalesInvoiceCommands::create() (default product_unit_id=null) overlaps reverting default
        // back to piece (conversion=1, suggested=25.00). Sales creates first -> gets carton (12x),
        // then catalog commits piece as default.
        [$createOutB, $catalogOutB] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_create_draft',
                'key' => (string) Str::uuid(),
                'payload' => [
                    'customer_id' => $this->customer->id,
                    'warehouse_id' => $this->warehouse->id,
                    'currency_code' => 'ILS',
                    'exchange_rate' => '1.0000000000',
                    'issue_date' => '2026-10-05',
                    'due_date' => '2026-11-05',
                    'document_locale' => 'en',
                    'lines' => [[
                        'product_id' => $product->id,
                        'product_unit_id' => null,
                        'item_description' => 'Stock Race Item',
                        'quantity' => '2',
                        'unit_price' => '300.00',
                        'discount_type' => null,
                        'discount_value' => '0',
                        'tax_rate_id' => null,
                    ]],
                ],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_alternate_unit',
                'product_id' => $product->id,
                'unit_id' => $this->cartonUnit->id,
                'conversion_to_base' => '12.000000',
                'is_default_sale' => false,
                'is_default_purchase' => false,
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $createOutB['outcome'], json_encode($createOutB));
        $this->assertSame('ok', $catalogOutB['outcome'], json_encode($catalogOutB));
        $this->assertSame((int) $cartonPu->id, (int) $createOutB['line']['product_unit_id']);
        $this->assertSame('12.000000', (string) $createOutB['line']['unit_conversion_ratio']);
        $this->assertSame('24.000000', (string) $createOutB['line']['quantity_base']);
        $this->assertTrue((bool) $piecePu->fresh()->is_default_sale);
        $this->assertFalse((bool) $cartonPu->fresh()->is_default_sale);
    }

    public function test_checkout_execute_overlapping_default_and_conversion_update_prevents_stale_posting(): void
    {
        // Subcase A: Stock-tracked product, allowable is_default_sale switch overlapping ImmediateSaleCommands::execute()
        // Order 1: Catalog updates is_default_sale first -> ImmediateSaleCommands::execute() sees preview_revision
        // drift (409) with zero posting/movements/payments.
        [$stockProduct, $piecePu, $cartonPu] = $this->createStockProductWithCarton('CHK-DEF-01', '100', '25.000000');
        $draftA = $this->createDraftInvoice($stockProduct, $piecePu, '2', '25.00');
        $this->actingAs($this->owner);
        $previewA = app(ImmediateSaleCommands::class)->preview($draftA, $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '50.00',
            'exchange_rate' => '1.0000000000',
        ]);

        [$catalogOut1, $execOut1] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_alternate_unit',
                'product_id' => $stockProduct->id,
                'unit_id' => $this->cartonUnit->id,
                'conversion_to_base' => '12.000000',
                'is_default_sale' => true,
                'is_default_purchase' => false,
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_immediate',
                'invoice_id' => $draftA->id,
                'token' => $previewA['confirmation_token'],
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $catalogOut1['outcome'], json_encode($catalogOut1));
        $this->assertSame('exception', $execOut1['outcome'], json_encode($execOut1));
        $this->assertSame(409, $execOut1['status']);
        $this->assertSame(SalesInvoice::STATUS_DRAFT, $draftA->fresh()->status);
        $this->assertSame(0, PostingBatch::where('company_id', $this->company->id)->where('source_type', 'sales_invoice')->count());
        $this->assertSame(0, CustomerPayment::where('company_id', $this->company->id)->count());

        // Fresh re-preview + execute succeeds cleanly for the active piece unit and passes all 6 reconciliations.
        $freshPreviewA = app(ImmediateSaleCommands::class)->preview($draftA->fresh(), $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '50.00',
            'exchange_rate' => '1.0000000000',
        ]);
        $freshExecA = app(ImmediateSaleCommands::class)->execute(
            $draftA->fresh(),
            $this->owner,
            $freshPreviewA['confirmation_token'],
            (string) Str::uuid(),
        );
        $this->assertSame(SalesInvoice::STATUS_POSTED, $freshExecA['invoice']->status);

        // Order 2: ImmediateSaleCommands::execute() holds lock first -> posts invoice (piece, 2x1=2 base),
        // then catalog switches default back to piece (allowable even with stock movements).
        $draftB = $this->createDraftInvoice($stockProduct, $cartonPu, '1', '300.00');
        $previewB = app(ImmediateSaleCommands::class)->preview($draftB, $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '300.00',
            'exchange_rate' => '1.0000000000',
        ]);

        [$execOut2, $catalogOut2] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_immediate',
                'invoice_id' => $draftB->id,
                'token' => $previewB['confirmation_token'],
                'key' => (string) Str::uuid(),
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_alternate_unit',
                'product_id' => $stockProduct->id,
                'unit_id' => $this->cartonUnit->id,
                'conversion_to_base' => '12.000000',
                'is_default_sale' => false,
                'is_default_purchase' => false,
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $execOut2['outcome'], json_encode($execOut2));
        $this->assertSame('ok', $catalogOut2['outcome'], json_encode($catalogOut2));
        $postedLineB = $draftB->fresh()->lines()->sole();
        $this->assertSame('12.000000', (string) $postedLineB->unit_conversion_ratio);
        $this->assertSame('12.000000', (string) $postedLineB->quantity_base);
        $this->assertTrue((bool) $piecePu->fresh()->is_default_sale);

        // Subcase B: Non-stock product (0 movements -> conversion_to_base mutation allowed):
        // Updating conversion_to_base 12 -> 24 before execute() blocks stale checkout with 409 unit_conversion_changed.
        $nonStock = $this->createNonStockProduct('NS-CONV-01', 'Service Pack', '25.000000');
        $nsCartonPu = app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
            $nonStock,
            $this->cartonUnit->id,
            '12.000000',
            true,
            false,
        );
        $nsDraft = $this->createDraftInvoice($nonStock, $nsCartonPu, '2', '300.00');
        $nsPreview = app(SalesInvoiceCommands::class)->preview($nsDraft, $this->owner);

        [$convCatalogOut, $nsExecOut] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_alternate_unit',
                'product_id' => $nonStock->id,
                'unit_id' => $this->cartonUnit->id,
                'conversion_to_base' => '24.000000',
                'is_default_sale' => true,
                'is_default_purchase' => false,
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_invoice',
                'invoice_id' => $nsDraft->id,
                'token' => $nsPreview['confirmation_token'],
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $convCatalogOut['outcome'], json_encode($convCatalogOut));
        $this->assertSame('exception', $nsExecOut['outcome'], json_encode($nsExecOut));
        $this->assertSame(409, $nsExecOut['status']);
        $this->assertStringContainsString('Draft unit conversion changed', (string) $nsExecOut['message']);
        $this->assertSame(SalesInvoice::STATUS_DRAFT, $nsDraft->fresh()->status);

        // Updating the draft and re-previewing posts cleanly with the fresh 24x conversion factor (2 * 24 = 48 base).
        $updatedNsDraft = app(SalesInvoiceCommands::class)->update($nsDraft->fresh(), $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-05',
            'due_date' => '2026-11-05',
            'document_locale' => 'en',
            'lines' => [[
                'product_id' => $nonStock->id,
                'product_unit_id' => $nsCartonPu->id,
                'item_description' => 'Service Pack',
                'quantity' => '2',
                'unit_price' => '600.00',
                'discount_type' => null,
                'discount_value' => '0',
                'tax_rate_id' => null,
            ]],
        ], (string) Str::uuid());
        $freshNsPreview = app(SalesInvoiceCommands::class)->preview($updatedNsDraft, $this->owner);
        $postedNs = app(SalesInvoiceCommands::class)->execute(
            $updatedNsDraft,
            $this->owner,
            $freshNsPreview['confirmation_token'],
            (string) Str::uuid(),
        );
        $this->assertSame(SalesInvoice::STATUS_POSTED, $postedNs->status);
        $this->assertSame('24.000000', (string) $postedNs->lines()->sole()->unit_conversion_ratio);
        $this->assertSame('48.000000', (string) $postedNs->lines()->sole()->quantity_base);

        $this->assertAllSixReconciliationsPass();
    }

    public function test_checkout_overlapping_base_unit_mutation_enforces_historical_lock_and_prevents_stale_posting(): void
    {
        // 1. Product with stock movement history & alternate unit: attempting base_unit_id mutation
        // in either commit order is rejected with HistoricalConversionLockedException while checkout posts.
        [$stockProduct, $piecePu, $cartonPu] = $this->createStockProductWithCarton('BASE-LOCK-01', '100', '25.000000');

        $draft1 = $this->createDraftInvoice($stockProduct, $piecePu, '2', '25.00');
        $preview1 = app(ImmediateSaleCommands::class)->preview($draft1, $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '50.00',
            'exchange_rate' => '1.0000000000',
        ]);

        // Order A: Catalog base_unit_id change locks products first -> throws HistoricalConversionLockedException ->
        // checkout posts with unchanged base unit.
        [$baseMutOut1, $execOut1] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $stockProduct->id,
                'data' => ['base_unit_id' => $this->cartonUnit->id],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_immediate',
                'invoice_id' => $draft1->id,
                'token' => $preview1['confirmation_token'],
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('exception', $baseMutOut1['outcome'], json_encode($baseMutOut1));
        $this->assertSame(HistoricalConversionLockedException::class, $baseMutOut1['exception']);
        $this->assertSame('ok', $execOut1['outcome'], json_encode($execOut1));
        $this->assertSame((int) $this->pieceUnit->id, (int) $stockProduct->fresh()->base_unit_id);

        // Order B: Checkout locks products first -> posts -> catalog base_unit_id change fails closed.
        $draft2 = $this->createDraftInvoice($stockProduct, $cartonPu, '1', '300.00');
        $preview2 = app(ImmediateSaleCommands::class)->preview($draft2, $this->owner, [
            'mode' => 'full',
            'payment_method' => CustomerPayment::METHOD_CASH,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => '2026-10-05',
            'amount' => '300.00',
            'exchange_rate' => '1.0000000000',
        ]);

        [$execOut2, $baseMutOut2] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_immediate',
                'invoice_id' => $draft2->id,
                'token' => $preview2['confirmation_token'],
                'key' => (string) Str::uuid(),
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $stockProduct->id,
                'data' => ['base_unit_id' => $this->cartonUnit->id],
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $execOut2['outcome'], json_encode($execOut2));
        $this->assertSame('exception', $baseMutOut2['outcome'], json_encode($baseMutOut2));
        $this->assertSame(HistoricalConversionLockedException::class, $baseMutOut2['exception']);
        $this->assertSame((int) $this->pieceUnit->id, (int) $stockProduct->fresh()->base_unit_id);

        // 2. Pristine non-stock product where base_unit_id change IS allowed: if an existing draft
        // still references the deleted pre-switch ProductUnit ID, execute() rolls back with zero stale posting.
        $pristine = $this->createNonStockProduct('BASE-PRISTINE-01', 'Pristine Item', '10.000000');
        $oldPristinePu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $pristine->id)
            ->where('is_base', true)
            ->firstOrFail();
        $pristineDraft = $this->createDraftInvoice($pristine, $oldPristinePu, '2', '10.00');
        $pristinePreview = app(SalesInvoiceCommands::class)->preview($pristineDraft, $this->owner);

        [$pristineCatalogOut, $pristineExecOut] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $pristine->id,
                'data' => [
                    'base_unit_id' => $this->cartonUnit->id,
                    'default_sale_price_base' => '120.000000',
                ],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_invoice',
                'invoice_id' => $pristineDraft->id,
                'token' => $pristinePreview['confirmation_token'],
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $pristineCatalogOut['outcome'], json_encode($pristineCatalogOut));
        $this->assertSame('exception', $pristineExecOut['outcome'], json_encode($pristineExecOut));
        $this->assertSame(409, $pristineExecOut['status']);
        $this->assertSame(SalesInvoice::STATUS_DRAFT, $pristineDraft->fresh()->status);
        $this->assertNull($pristineDraft->fresh()->posting_batch_id);
        $this->assertSame(0, StockMovement::where('company_id', $this->company->id)->where('source_id', $pristineDraft->id)->count());

        $this->assertAllSixReconciliationsPass();
    }

    private function createNonStockProduct(string $sku, string $nameEn, string $salePriceBase): Product
    {
        return app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => $nameEn,
            'name_en' => $nameEn,
            'sku' => $sku,
            'product_type' => Product::TYPE_SERVICE,
            'track_stock' => false,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_sale_price_base' => $salePriceBase,
        ], $this->owner->id)->refresh();
    }

    /**
     * @return array{0: Product, 1: ProductUnit, 2: ProductUnit}
     */
    private function createStockProductWithCarton(string $sku, string $openingQty, string $salePriceBase): array
    {
        $product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صنف سباق المخزون',
            'name_en' => 'Stock Race Item',
            'sku' => $sku,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_purchase_cost_base' => '10.000000',
            'default_sale_price_base' => $salePriceBase,
        ], $this->owner->id)->refresh();

        $piecePu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $product->id)
            ->where('is_base', true)
            ->firstOrFail();

        $cartonPu = app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
            $product,
            $this->cartonUnit->id,
            '12.000000',
            false,
            false,
        );

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $product,
            warehouse: $this->warehouse,
            quantity: Quantity::of($openingQty),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'opening-'.$sku.'-'.Str::uuid(),
            movementDate: '2026-10-01',
        );

        return [$product, $piecePu, $cartonPu];
    }

    private function createDraftInvoice(Product $product, ProductUnit $unit, string $qty, string $unitPrice): SalesInvoice
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        return app(SalesInvoiceCommands::class)->create($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-05',
            'due_date' => '2026-11-05',
            'document_locale' => 'en',
            'lines' => [[
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'item_description' => $product->displayName(),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'discount_type' => null,
                'discount_value' => '0',
                'tax_rate_id' => null,
            ]],
        ], (string) Str::uuid());
    }

    /**
     * @param  array<string, mixed>  $holder
     * @param  array<string, mixed>  $contender
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runOrderedRace(array $holder, array $contender, string $expectedWaitTable): array
    {
        $schema = $this->requireIsolatedDisposableSchema();
        $directory = sys_get_temp_dir().'/sales_unit_catalog_race_'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $first = null;
        $second = null;

        try {
            $first = $this->startWorkerProcess($schema, $directory, 'worker-a', $holder);
            touch($directory.'/go-worker-a');
            StrictBarrier::await(fn (): bool => is_file($directory.'/worker-a.locked'), fn (): bool => $first->isRunning());

            $second = $this->startWorkerProcess($schema, $directory, 'worker-b', $contender);
            touch($directory.'/go-worker-b');
            $contenderCid = trim((string) file_get_contents($directory.'/worker-b.connection'));
            $database = DB::connection()->getDatabaseName();

            StrictBarrier::await(function () use ($contenderCid, $database, $expectedWaitTable): bool {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    $query = strtolower((string) ($row->Info ?? ''));
                    if ((string) $row->Id === $contenderCid
                        && $row->db === $database
                        && str_contains($query, "from `{$expectedWaitTable}`")
                        && str_contains($query, 'for update')) {
                        return true;
                    }
                }

                return false;
            }, fn (): bool => $first->isRunning() && $second->isRunning());

            touch($directory.'/release-holder');

            $outputs = [];
            foreach ([$first, $second] as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                $decoded = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded, $worker->getOutput());
                $outputs[] = $decoded;
            }

            return $outputs;
        } finally {
            foreach ([$first, $second] as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop();
                }
            }
            if (is_dir($directory)) {
                @array_map('unlink', glob($directory.'/*') ?: []);
                @rmdir($directory);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function startWorkerProcess(
        DisposableMariaDbSchema $schema,
        string $directory,
        string $slot,
        array $payload,
    ): Process {
        file_put_contents($directory.'/'.$slot.'.json', json_encode($payload, JSON_THROW_ON_ERROR));
        chmod($directory.'/'.$slot.'.json', 0600);

        $settings = DisposableMariaDbSchema::testSettings();
        $env = array_replace([
            'APP_KEY' => (string) (config('app.key') ?: getenv('APP_KEY')),
            'PHASE8_ALLOW_DISPOSABLE_DB' => '1',
            'PHASE8_TEST_DB_HOST' => $settings['HOST'],
            'PHASE8_TEST_DB_PORT' => $settings['PORT'],
            'PHASE8_TEST_DB_USERNAME' => $settings['USERNAME'],
            'PHASE8_TEST_DB_PASSWORD' => $settings['PASSWORD'],
            'PHASE8_TEST_DB_EMPTY_PASSWORD' => $settings['PASSWORD'] === '' ? '1' : '0',
        ], $schema->environment());

        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/Refinement/sales-unit-catalog-race-worker.php'), $directory, $slot],
            base_path(),
            $env,
        );
        $process->setTimeout(60)->start();

        StrictBarrier::await(
            fn (): bool => is_file($directory.'/'.$slot.'.ready'),
            fn (): bool => $process->isRunning(),
            20000,
        );

        return $process;
    }

    private function assertAllSixReconciliationsPass(): void
    {
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        $acct = app(AccountingReconciliationService::class)->reconcile($this->company);
        $this->assertTrue($acct->isHealthy, 'Accounting reconciliation failed: '.json_encode($acct->violations));

        $inv = app(InventoryReconciliationService::class)->auditCompany($this->company);
        $this->assertTrue($inv->isHealthy, 'Inventory reconciliation failed: '.json_encode($inv->discrepancies));

        $sales = app(SalesReconciliationService::class)->reconcile($this->company);
        $this->assertTrue($sales->isHealthy, 'Sales reconciliation failed: '.json_encode($sales->violations));

        $pay = app(PayablesReconciliationService::class)->reconcile($this->company);
        $this->assertTrue($pay->isHealthy, 'Payables reconciliation failed: '.json_encode($pay->violations));

        $money = app(MoneyReconciliationService::class)->reconcile($this->company);
        $this->assertTrue($money->isHealthy, 'Money reconciliation failed: '.json_encode($money->violations));

        $p7 = app(Phase7ReconciliationService::class)->reconcile($this->company);
        $this->assertTrue($p7->isHealthy, 'Phase 7 reconciliation failed: '.json_encode($p7->violations));
    }
}

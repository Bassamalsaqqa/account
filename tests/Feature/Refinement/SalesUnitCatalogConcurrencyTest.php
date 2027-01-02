<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Accounting\EnsurePhase7FoundationAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Domain\Inventory\Exceptions\HistoricalConversionLockedException;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\CommandReceipt;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\LedgerAccount;
use App\Models\MoneyAccount;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesHistoryAudit;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertDatabaseMissing('stock_movements', [
            'company_id' => $this->company->id,
            'source_type' => 'sales_invoice',
            'source_id' => $draftA->id,
        ]);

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
        $this->assertSame($cartonPu->id, $postedLineB->product_unit_id);
        $movementB = StockMovement::where('company_id', $this->company->id)
            ->where('source_type', 'sales_invoice')
            ->where('source_id', $draftB->id)
            ->sole();
        $this->assertSame('12.000000', $movementB->source_quantity);
        $this->assertSame('-12.000000', $movementB->quantity_delta_base);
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

        // 2. Non-stock product with an existing draft referencing its base ProductUnit:
        // base_unit_id mutation is blocked with HistoricalConversionLockedException (preventing
        // ON DELETE SET NULL corruption of draft/posted lines), while checkout posts cleanly.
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

        $this->assertSame('exception', $pristineCatalogOut['outcome'], json_encode($pristineCatalogOut));
        $this->assertSame(HistoricalConversionLockedException::class, $pristineCatalogOut['exception']);
        $this->assertSame((int) $this->pieceUnit->id, (int) $pristine->fresh()->base_unit_id);
        $this->assertSame('ok', $pristineExecOut['outcome'], json_encode($pristineExecOut));
        $this->assertSame(SalesInvoice::STATUS_POSTED, $pristineDraft->fresh()->status);
        $this->assertSame((int) $oldPristinePu->id, (int) $pristineDraft->fresh()->lines()->sole()->product_unit_id);

        // 3. Order B (non-stock checkout-before-base_unit_id update): checkout posts first,
        // then base_unit_id update waits and fails closed with HistoricalConversionLockedException,
        // preserving posted sales_invoice_lines.product_unit_id (never ON DELETE SET NULL).
        $nonStockOrderB = $this->createNonStockProduct('NS-ORDER-B-01', 'Non-Stock Order B', '15.000000');
        $orderBPu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $nonStockOrderB->id)
            ->where('is_base', true)
            ->firstOrFail();
        $orderBDraft = $this->createDraftInvoice($nonStockOrderB, $orderBPu, '3', '15.00');
        $orderBPreview = app(SalesInvoiceCommands::class)->preview($orderBDraft, $this->owner);

        [$orderBExecOut, $orderBCatalogOut] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_execute_invoice',
                'invoice_id' => $orderBDraft->id,
                'token' => $orderBPreview['confirmation_token'],
                'key' => (string) Str::uuid(),
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $nonStockOrderB->id,
                'data' => [
                    'base_unit_id' => $this->cartonUnit->id,
                    'default_sale_price_base' => '180.000000',
                ],
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $orderBExecOut['outcome'], json_encode($orderBExecOut));
        $this->assertSame('exception', $orderBCatalogOut['outcome'], json_encode($orderBCatalogOut));
        $this->assertSame(HistoricalConversionLockedException::class, $orderBCatalogOut['exception']);
        $this->assertSame((int) $this->pieceUnit->id, (int) $nonStockOrderB->fresh()->base_unit_id);
        $this->assertSame('15.000000', $nonStockOrderB->fresh()->default_sale_price_base);
        $this->assertSame(SalesInvoice::STATUS_POSTED, $orderBDraft->fresh()->status);
        $this->assertSame((int) $orderBPu->id, (int) $orderBDraft->fresh()->lines()->sole()->product_unit_id);
        $this->assertDatabaseHas('product_units', ['id' => $orderBPu->id, 'product_id' => $nonStockOrderB->id]);
        $this->assertSame([], app(SalesHistoryAudit::class)->audit($this->company->id));

        $this->assertAllSixReconciliationsPass();
    }

    public function test_recovering_a_missing_unit_preserves_a_negotiated_subcent_price(): void
    {
        [$product, $baseUnit, $carton] = $this->createStockProductWithCarton('PRECISE-UNIT', '100', '20.000000');
        $draft = $this->createDraftInvoice($product, $baseUnit, '2', '17.351234');
        DB::table('sales_invoice_lines')->where('sales_invoice_id', $draft->id)->update(['product_unit_id' => null]);

        $editor = Livewire::test(InvoiceForm::class, ['publicId' => $draft->public_id])
            ->assertSetStrict('lines.0.unit_price', '17.351234');
        $editor->call('changeUnit', $editor->get('lines.0.row_key'), $carton->id)
            ->assertHasNoErrors()
            ->assertSetStrict('lines.0.unit_price', '17.351234')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertRedirect(route('invoices.show', $draft->public_id));

        $line = $draft->lines()->sole();
        $this->assertSame($carton->id, $line->product_unit_id);
        $this->assertSame('17.351234', $line->unit_price);
    }

    public function test_unpreviewed_draft_with_null_product_unit_id_fails_closed_on_preview_and_post(): void
    {
        [$product, $basePu, $cartonPu] = $this->createStockProductWithCarton('LEGACY-UNIT-01', '100', '20.000000');
        app(CompanyContext::class)->clear();
        $foreignCompany = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة أخرى',
            'name_en' => 'Other company',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($foreignCompany, $this->owner);
        $foreignPiece = Unit::where('company_id', $foreignCompany->id)->where('code', 'piece')->sole();
        $foreignProduct = app(ProductCatalogService::class)->createProduct($foreignCompany, [
            'name_ar' => 'منتج آخر',
            'sku' => 'FOREIGN-UNIT-01',
            'product_type' => Product::TYPE_SERVICE,
            'track_stock' => false,
            'track_expiry' => false,
            'base_unit_id' => $foreignPiece->id,
        ], $this->owner->id);
        $foreignUnit = $foreignProduct->productUnits()->where('is_base', true)->sole();
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        $taxAccount = LedgerAccount::create([
            'company_id' => $this->company->id,
            'code' => '2199',
            'name_ar' => 'ضريبة المبيعات',
            'account_type' => 'liability',
            'normal_balance' => 'credit',
            'active' => true,
            'is_control' => false,
        ]);
        $tax = TaxRate::create([
            'company_id' => $this->company->id,
            'code' => 'LEGACY20',
            'name_ar' => 'ضريبة',
            'rate' => '20.000000',
            'calculation' => TaxRate::CALC_INCLUSIVE,
            'active' => true,
            'sales_tax_account_id' => $taxAccount->id,
        ]);
        $payload = $this->draftInvoicePayload($product, $basePu, '2', '17.35');
        $payload['discount_scope'] = 'line';
        $payload['lines'][0] = array_replace($payload['lines'][0], [
            'item_description' => 'Negotiated order description',
            'discount_type' => 'fixed',
            'discount_value' => '4.70',
            'tax_rate_id' => $tax->id,
        ]);
        $draft = app(SalesInvoiceCommands::class)->create($this->company, $this->owner, $payload, (string) Str::uuid());

        // Simulate a legacy pre-fix ON DELETE SET NULL line.
        $line = $draft->lines()->sole();
        DB::table('sales_invoice_lines')
            ->where('id', $line->id)
            ->update(['product_unit_id' => null]);

        $batchesBefore = PostingBatch::where('company_id', $this->company->id)->count();
        $movementsBefore = StockMovement::where('company_id', $this->company->id)->count();

        try {
            app(SalesInvoiceCommands::class)->preview($draft->fresh(), $this->owner);
            $this->fail('Expected InvalidArgumentException when previewing a product draft line with null product_unit_id.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(__('sales.draft_select_unit_to_continue'), $e->getMessage());
        }

        try {
            app(PostSalesInvoiceAction::class)->execute($draft->fresh(), $this->owner);
            $this->fail('Expected InvalidArgumentException when posting a product draft line with null product_unit_id.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(__('sales.draft_select_unit_to_continue'), $e->getMessage());
        }

        $freshDraft = $draft->fresh();
        $this->assertSame(SalesInvoice::STATUS_DRAFT, $freshDraft->status);
        $this->assertNull($freshDraft->posting_batch_id);
        $this->assertNull($freshDraft->invoice_number);
        $this->assertSame($batchesBefore, PostingBatch::where('company_id', $this->company->id)->count());
        $this->assertSame($movementsBefore, StockMovement::where('company_id', $this->company->id)->count());

        $catalogPayload = $payload;
        $catalogPayload['lines'][0]['unit_price'] = '20.00';
        $commands = app(SalesInvoiceCommands::class);
        $catalogDraft = $commands->create($this->company, $this->owner, $catalogPayload, (string) Str::uuid());
        DB::table('sales_invoice_lines')
            ->where('sales_invoice_id', $catalogDraft->id)
            ->update(['product_unit_id' => null]);

        $this->seller->givePermissionTo('sales.invoice.change_discount');
        $this->assertTrue($this->seller->hasPermissionTo('sales.invoice.change_discount'));
        $this->assertFalse($this->seller->hasPermissionTo('sales.invoice.change_price'));
        $this->actingAs($this->seller);
        app(CompanyContext::class)->setCompany($this->company, $this->seller);

        $catalogEditor = Livewire::test(InvoiceForm::class, ['publicId' => $catalogDraft->public_id]);
        $catalogEditor->call('changeUnit', $catalogEditor->get('lines.0.row_key'), $basePu->id)
            ->assertHasNoErrors()
            ->assertSet('lines.0.product_unit_id', $basePu->id)
            ->assertSetStrict('lines.0.unit_price', '20.00')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertRedirect(route('invoices.show', $catalogDraft->public_id));
        $catalogLine = $catalogDraft->lines()->sole();
        $this->assertSame($basePu->id, $catalogLine->product_unit_id);
        $this->assertSame('20.000000', $catalogLine->unit_price);

        $legacyLineBefore = $line->fresh()->getRawOriginal();
        $receiptsBefore = CommandReceipt::where('company_id', $this->company->id)->count();
        $sellerEditor = Livewire::test(InvoiceForm::class, ['publicId' => $draft->public_id]);
        $sellerEditor->call('changeUnit', $sellerEditor->get('lines.0.row_key'), $basePu->id)
            ->assertHasNoErrors()
            ->assertSet('lines.0.product_unit_id', $basePu->id)
            ->assertSetStrict('lines.0.unit_price', '17.35')
            ->call('saveDraft')
            ->assertForbidden();

        // The web error page is generic, so check the canonical update's exact denial.
        try {
            $commands->update($freshDraft, $this->seller, $payload, (string) Str::uuid());
            $this->fail('Expected the retained negotiated price to require price-change permission.');
        } catch (AuthorizationException $e) {
            $this->assertSame('Manual price permission is required when there is no matching suggested price.', $e->getMessage());
        }

        $this->assertSame($freshDraft->getRawOriginal(), $draft->fresh()->getRawOriginal());
        $this->assertSame($legacyLineBefore, $draft->lines()->sole()->getRawOriginal());
        $this->assertSame($receiptsBefore, CommandReceipt::where('company_id', $this->company->id)->count());
        $this->assertSame($batchesBefore, PostingBatch::where('company_id', $this->company->id)->count());
        $this->assertSame($movementsBefore, StockMovement::where('company_id', $this->company->id)->count());

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $editor = Livewire::test(InvoiceForm::class, ['publicId' => $draft->public_id])
            ->assertSet('lines.0.product_unit_id', null)
            ->assertSee(__('sales.draft_unit_recovery_hint'))
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.product_unit_id']);
        $rowKey = $editor->get('lines.0.row_key');

        $editor->call('selectProduct', $rowKey, $product->id)
            ->assertSet('lines.0.product_unit_id', null);
        $beforeSelection = $editor->get('lines.0');
        foreach ([0, $foreignUnit->id] as $invalidUnitId) {
            $editor->call('changeUnit', $rowKey, $invalidUnitId)
                ->assertHasErrors(['lines.0.product_unit_id'])
                ->assertSet('lines.0', $beforeSelection);
        }

        $editor->set('lines.0.quantity', '2.5')
            ->call('changeUnit', $rowKey, $basePu->id)
            ->assertHasErrors(['lines.0.product_unit_id'])
            ->assertSee(__('sales.draft_unit_quantity_mismatch'))
            ->assertSet('lines.0.product_unit_id', null)
            ->assertSet('lines.0.quantity', '2.5');

        $editor->set('lines.0.quantity', '2.000000')
            ->call('changeUnit', $rowKey, $cartonPu->id)
            ->assertHasNoErrors()
            ->assertSet('lines.0.product_unit_id', $cartonPu->id)
            ->assertSetStrict('lines.0.unit_price', '17.35')
            ->assertSet('lines.0.item_description', 'Negotiated order description')
            ->assertSet('lines.0.discount_value', $line->discount_value)
            ->assertSet('lines.0.tax_rate_id', $tax->id)
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertRedirect(route('invoices.show', $draft->public_id));

        $saved = $draft->fresh();
        $savedLine = $saved->lines()->sole();
        $this->assertSame(SalesInvoice::STATUS_DRAFT, $saved->status);
        $this->assertSame($cartonPu->id, $savedLine->product_unit_id);
        $this->assertSame('24.000000', $savedLine->quantity_base);
        $this->assertSame('17.350000', $savedLine->unit_price);
        $this->assertSame($line->unit_price, $savedLine->unit_price);
        $this->assertSame($line->item_description, $savedLine->item_description);
        $this->assertSame($line->tax_rate_snapshot, $savedLine->tax_rate_snapshot);
        $this->assertSame($line->discount_value, $savedLine->discount_value);

        $preview = $commands->preview($saved, $this->owner);
        $this->assertSame('30.000000', $preview['totals']['grand_total_currency']);
        $this->assertSame('5.000000', $preview['totals']['tax_total_currency']);
        $this->assertNotEmpty($preview['confirmation_token']);
        $posted = $commands->execute($saved, $this->owner, $preview['confirmation_token'], (string) Str::uuid());
        $this->assertSame(SalesInvoice::STATUS_POSTED, $posted->status);
        $this->assertSame('30.000000', $posted->grand_total_currency);
        $this->assertNotNull($posted->posting_batch_id);
        $this->assertAllSixReconciliationsPass();

        Livewire::test(InvoiceForm::class)
            ->call('selectProduct', 0, $product->id)
            ->assertSet('lines.0.unit_price', '20.00')
            ->call('changeUnit', 0, $cartonPu->id)
            ->assertSet('lines.0.unit_price', '240.00');
    }

    public function test_base_replacement_detects_draft_reference_committed_after_outer_snapshot(): void
    {
        $product = $this->createNonStockProduct('SNAPSHOT-REF-01', 'Service Draft Snapshot', '15.000000');
        $unit = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $product->id)
            ->where('is_base', true)
            ->sole();

        [$catalog, $draft] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'snapshot' => 'sales_invoice_lines',
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'data' => ['base_unit_id' => $this->cartonUnit->id],
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'sales_create_draft',
                'key' => (string) Str::uuid(),
                'payload' => $this->draftInvoicePayload($product, $unit, '1', '15.00'),
            ],
            expectedWaitTable: null,
        );

        $this->assertSame('ok', $draft['outcome'], json_encode($draft));
        $this->assertSame('exception', $catalog['outcome'], json_encode($catalog));
        $this->assertSame(HistoricalConversionLockedException::class, $catalog['exception']);
        $this->assertSame($this->pieceUnit->id, $product->fresh()->base_unit_id);
        $this->assertDatabaseHas('product_units', ['id' => $unit->id, 'product_id' => $product->id]);
        $this->assertDatabaseHas('sales_invoice_lines', [
            'sales_invoice_id' => $draft['invoice_id'],
            'product_unit_id' => $unit->id,
        ]);
    }

    public function test_alternate_ratio_change_detects_opening_stock_committed_after_outer_snapshot(): void
    {
        $product = $this->createStockProduct('RATIO-RACE-01', '15.000000');
        $alternate = app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
            $product,
            $this->cartonUnit->id,
            '12.000000',
            true,
            true,
        );
        $catalogRows = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $product->id)
            ->orderBy('id');
        $catalogBefore = $catalogRows->get()->map->getAttributes()->all();
        $batches = PostingBatch::where('company_id', $this->company->id);
        $batchCountBefore = $batches->count();

        $identity = [
            'company_id' => $this->company->id,
            'actor_id' => $this->owner->id,
            'product_id' => $product->id,
            'unit_id' => $alternate->unit_id,
        ];
        [$catalog, $opening] = $this->runOrderedRace(
            holder: $identity + [
                'operation' => 'catalog_update_alternate_unit',
                'snapshot' => 'stock_movements',
                'conversion_to_base' => '13.000000',
                'is_default_sale' => false,
                'is_default_purchase' => false,
            ],
            contender: $identity + [
                'operation' => 'post_opening_stock',
                'warehouse_id' => $this->warehouse->id,
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: null,
        );

        $this->assertSame('ok', $opening['outcome'], json_encode($opening));
        $this->assertSame('exception', $catalog['outcome'], json_encode($catalog));
        $this->assertSame(HistoricalConversionLockedException::class, $catalog['exception']);
        $this->assertSame(
            HistoricalConversionLockedException::cannotMutateConversion($product->id, $alternate->unit_id)->getMessage(),
            $catalog['message'],
        );
        $this->assertSame($catalogBefore, $catalogRows->get()->map->getAttributes()->all());
        $this->assertSame(1, StockMovement::where('company_id', $this->company->id)->where('product_id', $product->id)->count());
        $this->assertDatabaseHas('stock_movements', [
            'id' => $opening['movement_id'],
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $alternate->unit_id,
            'source_type' => 'opening_stock',
            'source_quantity' => '2.000000',
            'quantity_delta_base' => '24.000000',
            'conversion_to_base' => '12.000000',
        ]);
        $this->assertSame($batchCountBefore + 1, $batches->count());
        $this->assertDatabaseHas('posting_batches', [
            'id' => $opening['batch_id'],
            'company_id' => $this->company->id,
            'source_type' => 'opening_stock',
            'source_id' => $opening['movement_id'],
        ]);
    }

    public function test_opening_stock_uses_fresh_alternate_ratio_when_catalog_commits_first(): void
    {
        $product = $this->createStockProduct('RATIO-RACE-02', '15.000000');
        $alternate = app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
            $product,
            $this->cartonUnit->id,
            '12.000000',
            true,
            true,
        );
        $identity = [
            'company_id' => $this->company->id,
            'actor_id' => $this->owner->id,
            'product_id' => $product->id,
            'unit_id' => $alternate->unit_id,
        ];

        [$catalog, $opening] = $this->runOrderedRace(
            holder: $identity + [
                'operation' => 'catalog_update_alternate_unit',
                'conversion_to_base' => '13.125000',
                'is_default_sale' => true,
                'is_default_purchase' => true,
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: $identity + [
                'operation' => 'post_opening_stock',
                'warehouse_id' => $this->warehouse->id,
                'key' => (string) Str::uuid(),
            ],
            expectedWaitTable: 'companies',
        );

        $this->assertSame('ok', $catalog['outcome'], json_encode($catalog));
        $this->assertSame('ok', $opening['outcome'], json_encode($opening));
        $this->assertSame('13.125000', $alternate->fresh()->conversion_to_base);
        $this->assertDatabaseHas('stock_movements', [
            'id' => $opening['movement_id'],
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $alternate->unit_id,
            'source_type' => 'opening_stock',
            'source_quantity' => '2.000000',
            'quantity_delta_base' => '26.250000',
            'conversion_to_base' => '13.125000',
        ]);
        $this->assertDatabaseHas('posting_batches', [
            'id' => $opening['batch_id'],
            'company_id' => $this->company->id,
            'source_type' => 'opening_stock',
            'source_id' => $opening['movement_id'],
        ]);
        $this->assertAllSixReconciliationsPass();
    }

    #[DataProvider('unitDeletionDependencies')]
    public function test_unit_deletion_and_dependency_creation_respect_both_snapshot_commit_orders(
        bool $replaceBase,
        bool $openingStock,
        bool $deleteFirst,
    ): void {
        $product = $this->createStockProduct('DELETE-RACE-01', '15.000000');
        $base = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $product->id)
            ->where('is_base', true)
            ->sole();
        $removed = $replaceBase ? $base : app(ProductCatalogService::class)->addOrUpdateAlternateUnit(
            $product,
            $this->cartonUnit->id,
            '12.000000',
            true,
            true,
        );
        $identity = [
            'company_id' => $this->company->id,
            'actor_id' => $this->owner->id,
            'product_id' => $product->id,
            'product_unit_id' => $removed->id,
            'unit_id' => $removed->unit_id,
        ];
        $deletion = $identity + [
            'operation' => $replaceBase ? 'catalog_update_product' : 'catalog_remove_alternate_unit',
            'data' => ['base_unit_id' => $this->cartonUnit->id, 'name_en' => 'Replacement Name'],
        ];
        $dependency = $identity + [
            'operation' => $openingStock ? 'post_opening_stock' : 'catalog_add_barcode',
            'warehouse_id' => $this->warehouse->id,
            'key' => (string) Str::uuid(),
            'barcode' => 'DELETE-RACE-BARCODE',
        ];
        $table = $openingStock ? 'stock_movements' : 'product_barcodes';

        if ($deleteFirst) {
            [$write, $catalog] = $this->runOrderedRace(
                holder: $dependency + ['snapshot' => 'product_units'],
                contender: $deletion,
                expectedWaitTable: null,
            );

            $this->assertSame('ok', $catalog['outcome'], json_encode($catalog));
            $this->assertSame('exception', $write['outcome'], json_encode($write));
            if ($openingStock) {
                $this->assertSame(InvalidInventoryMovementException::class, $write['exception']);
                $this->assertSame("Unit [{$removed->unit_id}] is not an active configured unit for product [{$product->id}].", $write['message']);
                $this->assertDatabaseMissing('posting_batches', [
                    'company_id' => $this->company->id,
                    'source_type' => 'opening_stock',
                ]);
                $this->assertDatabaseMissing('inventory_operations', [
                    'company_id' => $this->company->id,
                    'idempotency_key' => $dependency['key'].':inv',
                ]);
                foreach (['inventory_balances', 'inventory_cost_states'] as $inventoryTable) {
                    $this->assertDatabaseMissing($inventoryTable, ['company_id' => $this->company->id, 'product_id' => $product->id]);
                }
            } else {
                $this->assertSame(InvalidArgumentException::class, $write['exception']);
                $this->assertSame("Unit [{$removed->unit_id}] is not configured for product [{$product->id}].", $write['message']);
            }
            $this->assertDatabaseMissing($table, ['company_id' => $this->company->id, 'product_id' => $product->id]);
            $this->assertDatabaseMissing('product_units', ['id' => $removed->id]);
            $this->assertDatabaseHas('product_units', [
                'product_id' => $product->id,
                'unit_id' => $replaceBase ? $this->cartonUnit->id : $this->pieceUnit->id,
                'is_base' => true,
                'is_default_sale' => true,
                'is_default_purchase' => true,
            ]);
            $this->assertSame($replaceBase ? $this->cartonUnit->id : $this->pieceUnit->id, $product->fresh()->base_unit_id);

            return;
        }

        // Capture the flags after configuring the alternate as the default.
        $productBefore = $product->fresh()->getAttributes();
        $baseBefore = $base->fresh()->getAttributes();
        $removedBefore = $removed->fresh()->getAttributes();
        [$catalog, $write] = $this->runOrderedRace(
            holder: $deletion + ['snapshot' => $table],
            contender: $dependency,
            expectedWaitTable: null,
        );

        $this->assertSame('ok', $write['outcome'], json_encode($write));
        $this->assertSame('exception', $catalog['outcome'], json_encode($catalog));
        $this->assertSame(
            $openingStock || $replaceBase ? HistoricalConversionLockedException::class : InvalidArgumentException::class,
            $catalog['exception'],
        );
        $message = match (true) {
            $openingStock && $replaceBase => HistoricalConversionLockedException::cannotMutateConversion($product->id, $base->unit_id)->getMessage(),
            $openingStock => __('inventory.cannot_remove_unit_with_movement_history', [], 'en'),
            $replaceBase => "Cannot change base unit: product [{$product->id}] has unit-linked barcodes.",
            default => __('inventory.cannot_remove_unit_with_barcodes', [], 'en'),
        };
        $this->assertSame($message, $catalog['message']);
        $this->assertSame($baseBefore, $base->fresh()->getAttributes());
        $this->assertSame($removedBefore, $removed->fresh()->getAttributes());
        $this->assertSame($productBefore, $product->fresh()->getAttributes());

        if ($openingStock) {
            $this->assertDatabaseHas('stock_movements', [
                'id' => $write['movement_id'],
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'unit_id' => $removed->unit_id,
                'source_type' => 'opening_stock',
                'source_quantity' => '2.000000',
                'quantity_delta_base' => $replaceBase ? '2.000000' : '24.000000',
                'conversion_to_base' => $replaceBase ? '1.000000' : '12.000000',
            ]);
            $this->assertDatabaseHas('posting_batches', [
                'id' => $write['batch_id'],
                'company_id' => $this->company->id,
                'source_type' => 'opening_stock',
                'source_id' => $write['movement_id'],
            ]);
        } else {
            $this->assertDatabaseHas('product_barcodes', [
                'id' => $write['barcode_id'],
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'unit_id' => $removed->unit_id,
                'barcode' => 'DELETE-RACE-BARCODE',
                'is_primary' => true,
            ]);
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function unitDeletionDependencies(): iterable
    {
        foreach (['base replacement' => true, 'alternate removal' => false] as $path => $replaceBase) {
            foreach (['opening stock' => true, 'linked barcode' => false] as $dependency => $openingStock) {
                yield "{$path}, {$dependency} first" => [$replaceBase, $openingStock, false];
                yield "{$path} first, {$dependency}" => [$replaceBase, $openingStock, true];
            }
        }
    }

    public function test_unit_deletion_blocks_all_document_line_references_and_preserves_unused_edits(): void
    {
        $catalog = app(ProductCatalogService::class);
        $boxUnit = Unit::where('company_id', $this->company->id)->where('code', 'box')->firstOrFail();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        // 1. Unused non-stock product: legitimate base_unit_id change succeeds.
        $unused = $this->createNonStockProduct('UNUSED-NS-01', 'Unused Non-Stock', '10.000000');
        $updatedUnused = $catalog->updateProduct($unused, ['base_unit_id' => $this->cartonUnit->id], $this->owner->id);
        $this->assertSame((int) $this->cartonUnit->id, (int) $updatedUnused->base_unit_id);
        $this->assertSame(
            (int) $this->cartonUnit->id,
            (int) ProductUnit::where('company_id', $this->company->id)->where('product_id', $unused->id)->where('is_base', true)->sole()->unit_id
        );

        // 2. Non-stock product with posted SalesInvoiceLine + posted SalesReturnLine:
        // base_unit_id change and referenced alternate-unit removal are blocked,
        // while price/name updates, adding alternates, default switches, and unreferenced alternate removal succeed.
        $serviceProd = $this->createNonStockProduct('HIST-NS-01', 'Service With History', '30.000000');
        $serviceBasePu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $serviceProd->id)
            ->where('is_base', true)
            ->firstOrFail();
        $serviceCartonPu = $catalog->addOrUpdateAlternateUnit($serviceProd, $this->cartonUnit->id, '12.000000', false, false);
        $serviceBoxPu = $catalog->addOrUpdateAlternateUnit($serviceProd, $boxUnit->id, '6.000000', false, false);

        // Unused alternate unit removal works even when base/other alternates exist.
        $catalog->removeAlternateUnit($serviceProd, $serviceBoxPu->id);
        $this->assertDatabaseMissing('product_units', ['id' => $serviceBoxPu->id]);

        // Post invoice using carton alternate unit, then post a return against it.
        $invoiceDraft = $this->createDraftInvoice($serviceProd, $serviceCartonPu, '2', '360.00');
        $invoicePreview = app(SalesInvoiceCommands::class)->preview($invoiceDraft, $this->owner);
        $postedInvoice = app(SalesInvoiceCommands::class)->execute(
            $invoiceDraft,
            $this->owner,
            $invoicePreview['confirmation_token'],
            (string) Str::uuid(),
        );
        $postedLine = $postedInvoice->lines()->sole();

        try {
            $catalog->removeAlternateUnit($serviceProd, $serviceCartonPu->id);
            $this->fail('Expected HistoricalConversionLockedException when removing alternate unit referenced by posted non-stock invoice.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertDatabaseHas('product_units', ['id' => $serviceCartonPu->id]);
        $this->assertSame((int) $serviceCartonPu->id, (int) $postedLine->fresh()->product_unit_id);

        $returnDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $postedInvoice->id,
            'issue_date' => '2026-10-06',
            'lines' => [[
                'sales_invoice_line_id' => $postedLine->id,
                'quantity' => '1',
            ]],
        ]);
        $postedReturn = app(PostSalesReturnAction::class)->execute($returnDraft, $this->owner);
        $postedReturnLine = $postedReturn->lines()->sole();

        // Removing invoice line temporarily? No — test SalesReturnLine check directly on a separate alternate unit
        // referenced only by a SalesReturnLine (no SalesInvoiceLine referencing that ProductUnit) so we cover the SalesReturnLine branch.
        $returnOnlyProd = $this->createNonStockProduct('HIST-RET-01', 'Return Branch Item', '25.000000');
        $returnOnlyBasePu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $returnOnlyProd->id)
            ->where('is_base', true)
            ->firstOrFail();
        $returnOnlyAltPu = $catalog->addOrUpdateAlternateUnit($returnOnlyProd, $this->cartonUnit->id, '12.000000', false, false);
        $retInvDraft = $this->createDraftInvoice($returnOnlyProd, $returnOnlyBasePu, '2', '25.00');
        $retInvPreview = app(SalesInvoiceCommands::class)->preview($retInvDraft, $this->owner);
        $retInvPosted = app(SalesInvoiceCommands::class)->execute($retInvDraft, $this->owner, $retInvPreview['confirmation_token'], (string) Str::uuid());
        $retInvLine = $retInvPosted->lines()->sole();
        $retDraft2 = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $retInvPosted->id,
            'issue_date' => '2026-10-06',
            'lines' => [['sales_invoice_line_id' => $retInvLine->id, 'quantity' => '1']],
        ]);
        // Point the draft return line to $returnOnlyAltPu to exercise the SalesReturnLine guard directly.
        DB::table('sales_return_lines')->where('sales_return_id', $retDraft2->id)->update(['product_unit_id' => $returnOnlyAltPu->id]);

        try {
            $catalog->removeAlternateUnit($returnOnlyProd, $returnOnlyAltPu->id);
            $this->fail('Expected HistoricalConversionLockedException when removing unit referenced by sales return line.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertDatabaseHas('product_units', ['id' => $returnOnlyAltPu->id]);
        $this->assertSame((int) $postedReturnLine->product_unit_id, (int) $postedReturnLine->fresh()->product_unit_id);

        // Updating price/name and switching is_default_sale on used non-stock product remain allowed.
        $catalog->updateProduct($serviceProd->fresh(), [
            'name_en' => 'Service Updated Price',
            'default_sale_price_base' => '35.000000',
        ], $this->owner->id);
        $this->assertSame('Service Updated Price', $serviceProd->fresh()->name_en);
        $promoted = $catalog->addOrUpdateAlternateUnit($serviceProd->fresh(), $this->cartonUnit->id, '12.000000', true, false);
        $this->assertTrue((bool) $promoted->is_default_sale);

        // Adding and removing a brand-new unused alternate unit still works on a product with posted history.
        $unusedAlt = $catalog->addOrUpdateAlternateUnit($serviceProd->fresh(), $boxUnit->id, '6.000000', false, false);
        $catalog->removeAlternateUnit($serviceProd->fresh(), $unusedAlt->id);
        $this->assertDatabaseMissing('product_units', ['id' => $unusedAlt->id]);

        // 3. QuotationLine (draft) blocks base_unit_id change with HistoricalConversionLockedException.
        $quotedProd = $this->createNonStockProduct('QUOTE-REF-01', 'Quoted Item', '40.000000');
        $quotedBasePu = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $quotedProd->id)
            ->where('is_base', true)
            ->firstOrFail();
        $quotation = app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-05',
            'document_locale' => 'en',
            'lines' => [[
                'product_id' => $quotedProd->id,
                'product_unit_id' => $quotedBasePu->id,
                'item_description' => 'Quoted Item',
                'quantity' => '1',
                'unit_price' => '40.00',
                'discount_type' => null,
                'discount_value' => '0',
                'tax_rate_id' => null,
            ]],
        ]);
        $quoteLine = $quotation->lines()->sole();

        try {
            $catalog->updateProduct($quotedProd, ['base_unit_id' => $this->cartonUnit->id], $this->owner->id);
            $this->fail('Expected HistoricalConversionLockedException for quotation line reference.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertSame((int) $this->pieceUnit->id, (int) $quotedProd->fresh()->base_unit_id);
        $this->assertSame((int) $quotedBasePu->id, (int) $quoteLine->fresh()->product_unit_id);

        // 4. Purchasing lines (restrictOnDelete schemas): PurchaseLine, PurchaseReturnLine, GoodsReceiptNoteLine
        // must fail with canonical HistoricalConversionLockedException instead of opaque SQL 1451 FK errors.
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name_ar' => 'مورد الاختبار',
            'name_en' => 'Unit Guard Vendor',
            'default_currency_code' => 'ILS',
            'preferred_locale' => 'en',
            'created_by' => $this->owner->id,
            'status' => 'active',
        ]);

        // 4a. Draft PurchaseLine (0 movements) blocks base_unit_id replacement.
        $purchBaseProd = $catalog->createProduct($this->company, [
            'name_ar' => 'صنف شراء 1',
            'name_en' => 'Purchase Draft Item',
            'sku' => 'PUR-BASE-GUARD-01',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_purchase_cost_base' => '10.000000',
        ], $this->owner->id)->refresh();
        $purchBasePu = ProductUnit::where('company_id', $this->company->id)->where('product_id', $purchBaseProd->id)->where('is_base', true)->firstOrFail();

        $draftPurchase = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-10-05',
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'document_locale' => 'en',
            'lines' => [[
                'product_id' => $purchBaseProd->id,
                'product_unit_id' => $purchBasePu->id,
                'quantity' => '2',
                'unit_cost' => '10.00',
            ]],
        ]);
        $this->assertSame((int) $purchBasePu->id, (int) $draftPurchase->lines()->sole()->product_unit_id);

        try {
            $catalog->updateProduct($purchBaseProd, ['base_unit_id' => $this->cartonUnit->id], $this->owner->id);
            $this->fail('Expected HistoricalConversionLockedException for draft purchase line reference.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertSame((int) $this->pieceUnit->id, (int) $purchBaseProd->fresh()->base_unit_id);
        $this->assertDatabaseHas('product_units', ['id' => $purchBasePu->id]);

        // 4b. PurchaseReturnLine (with 0 stock movements on the alternate unit) throws HistoricalConversionLockedException.
        $purchRetProd = $catalog->createProduct($this->company, [
            'name_ar' => 'صنف مرتجع شراء',
            'name_en' => 'Purchase Return Unit Guard',
            'sku' => 'PUR-RET-GUARD-01',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => $this->pieceUnit->id,
            'default_purchase_cost_base' => '10.000000',
        ], $this->owner->id)->refresh();
        $purchRetBasePu = ProductUnit::where('company_id', $this->company->id)->where('product_id', $purchRetProd->id)->where('is_base', true)->firstOrFail();
        $purchRetAltPu = $catalog->addOrUpdateAlternateUnit($purchRetProd, $this->cartonUnit->id, '12.000000', false, false);
        $postedPurchaseForRet = app(PostPurchaseAction::class)->execute(
            app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
                'vendor_id' => $vendor->id,
                'warehouse_id' => $this->warehouse->id,
                'purchase_date' => '2026-10-05',
                'currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'document_locale' => 'en',
                'lines' => [[
                    'product_id' => $purchRetProd->id,
                    'product_unit_id' => $purchRetBasePu->id,
                    'quantity' => '12',
                    'unit_cost' => '10.00',
                ]],
            ]),
            $this->owner,
        );
        $postedPurchaseLine = $postedPurchaseForRet->lines()->sole();
        $draftPurchaseReturn = PurchaseReturn::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'purchase_id' => $postedPurchaseForRet->id,
            'vendor_id' => $vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'base_currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'return_date' => '2026-10-06',
            'status' => PurchaseReturn::STATUS_DRAFT,
            'subtotal_currency' => '120.00',
            'discount_total_currency' => '0.00',
            'tax_total_currency' => '0.00',
            'grand_total_currency' => '120.00',
            'subtotal_base' => '120.00',
            'discount_total_base' => '0.00',
            'tax_total_base' => '0.00',
            'grand_total_base' => '120.00',
            'document_locale' => 'en',
            'created_by' => $this->owner->id,
        ]);
        PurchaseReturnLine::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'purchase_return_id' => $draftPurchaseReturn->id,
            'purchase_line_id' => $postedPurchaseLine->id,
            'line_number' => 1,
            'product_id' => $purchRetProd->id,
            'product_unit_id' => $purchRetAltPu->id,
            'item_description' => 'Purchase Return Unit Guard',
            'quantity' => '1.000000',
            'quantity_base' => '12.000000',
            'unit_cost' => '120.00',
            'discount_value' => '0.00',
            'line_discount' => '0.00',
            'line_subtotal' => '120.00',
            'line_tax' => '0.00',
            'line_total' => '120.00',
            'line_subtotal_base' => '120.00',
            'line_discount_base' => '0.00',
            'line_tax_base' => '0.00',
            'line_total_base' => '120.00',
            'unit_conversion_ratio' => '12.000000',
            'product_name_ar' => 'صنف مرتجع شراء',
            'product_name_en' => 'Purchase Return Unit Guard',
        ]);

        try {
            $catalog->removeAlternateUnit($purchRetProd, $purchRetAltPu->id);
            $this->fail('Expected HistoricalConversionLockedException for purchase return line reference.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertDatabaseHas('product_units', ['id' => $purchRetAltPu->id]);

        // 4c. GoodsReceiptNoteLine (with 0 stock movements on the alternate unit) throws HistoricalConversionLockedException.
        $grnAltPu = $catalog->addOrUpdateAlternateUnit($purchRetProd, $boxUnit->id, '6.000000', false, false);
        $grn = GoodsReceiptNote::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'purchase_id' => $postedPurchaseForRet->id,
            'grn_number' => 'GRN-GUARD-01',
            'warehouse_id' => $this->warehouse->id,
            'receipt_date' => '2026-10-06',
            'status' => GoodsReceiptNote::STATUS_DRAFT,
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'grn-guard-01'),
            'created_by' => $this->owner->id,
        ]);
        GoodsReceiptNoteLine::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'goods_receipt_note_id' => $grn->id,
            'purchase_line_id' => $postedPurchaseLine->id,
            'product_id' => $purchRetProd->id,
            'product_unit_id' => $grnAltPu->id,
            'quantity' => '1.000000',
            'quantity_base' => '6.000000',
        ]);

        try {
            $catalog->removeAlternateUnit($purchRetProd, $grnAltPu->id);
            $this->fail('Expected HistoricalConversionLockedException for GRN line reference.');
        } catch (HistoricalConversionLockedException $e) {
            $this->assertSame(__('inventory.cannot_remove_unit_referenced_by_document'), $e->getMessage());
        }
        $this->assertDatabaseHas('product_units', ['id' => $grnAltPu->id]);

        // Clean up the synthetic draft return/GRN lines referencing alternate units before running reconciliations
        // (note SalesHistoryAudit only audits posted/void sales, and draft purchases/returns/GRNs are separate,
        // but keep posted fixtures clean for all 6 reconciliations).
        DB::table('goods_receipt_note_lines')->where('goods_receipt_note_id', $grn->id)->delete();
        DB::table('goods_receipt_notes')->where('id', $grn->id)->delete();
        DB::table('purchase_return_lines')->where('purchase_return_id', $draftPurchaseReturn->id)->delete();
        DB::table('purchase_returns')->where('id', $draftPurchaseReturn->id)->delete();
        DB::table('sales_return_lines')->where('sales_return_id', $retDraft2->id)->update(['product_unit_id' => $returnOnlyBasePu->id]);

        $this->assertSame([], app(SalesHistoryAudit::class)->audit($this->company->id));
        $this->assertAllSixReconciliationsPass();
    }

    public function test_available_quantities_fallback_locks_product_and_reads_fresh_product_under_concurrent_update(): void
    {
        // Unused product where catalog updateProduct() deactivates the product under lock while
        // availableQuantities() hits the fallback path (unknown/replaced product_unit_id).
        // With Product::lockForUpdate() in the fallback branch, availableQuantities() waits on
        // the products lock instead of failing with MariaDB 1020 and reads the post-commit state.
        $product = $this->createNonStockProduct('AVAIL-FB-01', 'Availability Fallback Item', '15.000000');
        $staleMissingUnitId = 999999999;

        [$catalogOut, $availOut] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $product->id,
                'data' => [
                    'active' => false,
                ],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->seller->id,
                'operation' => 'available_quantities',
                'lines' => [[
                    'product_id' => $product->id,
                    'product_unit_id' => $staleMissingUnitId,
                ]],
                'exchange_rate' => '1.0000000000',
                'warehouse_id' => $this->warehouse->id,
            ],
            expectedWaitTable: 'products',
        );

        $this->assertSame('ok', $catalogOut['outcome'], json_encode($catalogOut));
        $this->assertSame('exception', $availOut['outcome'], json_encode($availOut));
        $this->assertSame(InvalidArgumentException::class, $availOut['exception']);
        $this->assertStringContainsString('Inactive products cannot be used', (string) $availOut['message']);
    }

    public function test_available_quantities_successful_fallback_uses_fresh_stock_tracking(): void
    {
        $product = $this->createNonStockProduct('AVAIL-FB-02', 'Reactivated Availability Item', '25.000000');
        $catalog = app(ProductCatalogService::class);
        $catalog->updateProduct($product, ['active' => false], $this->owner->id);

        [$catalogOut, $availOut] = $this->runOrderedRace(
            holder: [
                'company_id' => $this->company->id,
                'actor_id' => $this->owner->id,
                'operation' => 'catalog_update_product',
                'product_id' => $product->id,
                'data' => [
                    'active' => true,
                    'product_type' => Product::TYPE_STOCK,
                    'track_stock' => true,
                ],
                'hold_lock_table' => 'products',
                'wait_for_file' => 'release-holder',
            ],
            contender: [
                'company_id' => $this->company->id,
                'actor_id' => $this->seller->id,
                'operation' => 'available_quantities',
                'lines' => [[
                    'product_id' => $product->id,
                    'product_unit_id' => null,
                ]],
                'exchange_rate' => '1.0000000000',
                'warehouse_id' => $this->warehouse->id,
            ],
            expectedWaitTable: 'products',
        );

        $this->assertSame('ok', $catalogOut['outcome'], json_encode($catalogOut));
        // The inactive, non-stock snapshot forces fallback. A fresh tracked product reports zero instead of null.
        $this->assertSame('ok', $availOut['outcome'], json_encode($availOut));
        $this->assertSame(['0'], $availOut['availability']);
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
        $product = $this->createStockProduct($sku, $salePriceBase);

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

    private function createStockProduct(string $sku, string $salePriceBase): Product
    {
        return app(ProductCatalogService::class)->createProduct($this->company, [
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
    }

    private function createDraftInvoice(Product $product, ProductUnit $unit, string $qty, string $unitPrice): SalesInvoice
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        return app(SalesInvoiceCommands::class)->create(
            $this->company,
            $this->owner,
            $this->draftInvoicePayload($product, $unit, $qty, $unitPrice),
            (string) Str::uuid(),
        );
    }

    /** @return array<string, mixed> */
    private function draftInvoicePayload(Product $product, ProductUnit $unit, string $qty, string $unitPrice): array
    {
        return [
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
        ];
    }

    /**
     * @param  array<string, mixed>  $holder
     * @param  array<string, mixed>  $contender
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runOrderedRace(array $holder, array $contender, ?string $expectedWaitTable): array
    {
        // The server must supply READ COMMITTED and snapshot isolation ON for this qualification mode.
        $useSessionDefaults = getenv('SALES_UNIT_CATALOG_READ_COMMITTED') === '1';
        $holder['use_session_defaults'] = $useSessionDefaults;
        $contender['use_session_defaults'] = $useSessionDefaults;
        $schema = $this->requireIsolatedDisposableSchema();
        $directory = sys_get_temp_dir().'/sales_unit_catalog_race_'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $first = null;
        $second = null;

        try {
            $first = $this->startWorkerProcess($schema, $directory, 'worker-a', $holder);
            touch($directory.'/go-worker-a');
            $holderSignal = $expectedWaitTable === null ? 'snapshot' : 'locked';
            StrictBarrier::await(fn (): bool => is_file($directory.'/worker-a.'.$holderSignal), fn (): bool => $first->isRunning());

            $second = $this->startWorkerProcess($schema, $directory, 'worker-b', $contender);
            touch($directory.'/go-worker-b');
            if ($expectedWaitTable === null) {
                $this->assertSame(0, $second->wait(), $second->getErrorOutput().$second->getOutput());
            } else {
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
            }

            touch($directory.'/release-holder');

            $outputs = [];
            foreach ([[$first, $holder], [$second, $contender]] as [$worker, $input]) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                $decoded = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded, $worker->getOutput());
                $session = $decoded['session'];
                $settings = json_encode($session, JSON_THROW_ON_ERROR);
                if ($useSessionDefaults) {
                    $this->assertSame('READ-COMMITTED', $session['isolation'], $settings);
                    $this->assertSame('ON', $session['snapshot_isolation'], $settings);
                } elseif (isset($input['snapshot'])) {
                    $this->assertSame('REPEATABLE-READ', $session['isolation'], $settings);
                    $this->assertContains($session['snapshot_isolation'], ['OFF', null], $settings);
                }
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

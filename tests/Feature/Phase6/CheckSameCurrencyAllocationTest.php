<?php

declare(strict_types=1);

namespace Tests\Feature\Phase6;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Money\TransitionCheckAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Domain\Money\Queries\SettlementTargetsQuery;
use App\Livewire\Pages\Money\CheckForm;
use App\Models\Check;
use App\Models\CompanyCurrency;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\Unit;
use App\Models\User;
use App\Models\VendorPayment;
use App\Models\VendorPaymentAllocation;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\CheckHistory;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class CheckSameCurrencyAllocationTest extends Phase6TestCase
{
    public function test_noncanonical_currencies_and_incomplete_or_malformed_allocation_rows_fail_without_writes(): void
    {
        $invoice = $this->invoice('USD', '3.50', '100');
        $before = [Check::count(), CustomerPayment::count(), CustomerPaymentAllocation::count(), PostingBatch::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()];
        $cases = [
            ['usd', [$invoice->id => ['document' => '100', 'payment' => '50']], 'check'],
            ['USD ', [$invoice->id => ['document' => '100', 'payment' => '50']], 'check'],
            ['USD', ['0'.$invoice->id => ['document' => '50']], 'check'],
            ['USD', ['9223372036854775808' => ['document' => '50']], 'check'],
            ['USD', [$invoice->id => ['document' => '', 'payment' => '50']], 'allocations.'.$invoice->id.'.document'],
            ['USD', [$invoice->id => ['document' => '', 'payment' => ['invalid']]], 'check'],
        ];

        foreach ($cases as $index => [$currency, $allocations, $errorKey]) {
            Livewire::test(CheckForm::class, ['direction' => 'incoming'])
                ->set('partyId', $invoice->customer_id)
                ->set('currency', $currency)
                ->set('rate', '3.50')
                ->set('number', 'INVALID-ROW-'.$index)
                ->set('bankName', 'Bank')
                ->set('date', '2026-10-02')
                ->set('dueDate', '2026-10-03')
                ->set('amount', '100')
                ->set('allocations', $allocations)
                ->call('save')
                ->assertHasErrors($errorKey)
                ->assertNoRedirect();

            $this->assertSame($before, [Check::count(), CustomerPayment::count(), CustomerPaymentAllocation::count(), PostingBatch::count(),
                DB::table('document_sequences')->orderBy('id')->get()->toJson()]);
        }
    }

    public function test_visible_missing_amount_errors_are_linked_to_the_correct_row_in_ar_and_en(): void
    {
        $usd = $this->invoice('USD', '3.50', '100');
        $ils = $this->createPostedInvoiceForCustomer((int) $usd->customer_id, 'ILS', '1', '100');
        $before = [Check::count(), CustomerPayment::count(), PostingBatch::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (['document', 'payment'] as $missing) {
                $row = ['document' => '50', 'payment' => '15'];
                $key = 'allocations.'.$ils->id.'.'.$missing;
                $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
                    ->set('partyId', $usd->customer_id)
                    ->set('currency', 'USD')
                    ->set('rate', '3.50')
                    ->set('number', 'ROW-ERROR-'.$locale.'-'.$missing)
                    ->set('bankName', 'Bank')
                    ->set('amount', '100')
                    ->set('allocations', [$usd->id => ['document' => '40'], $ils->id => $row])
                    ->set($key, '')
                    ->call('save')
                    ->assertHasErrors($key)
                    ->assertHasNoErrors('check')
                    ->assertSet('allocations.'.$usd->id.'.document', '40')
                    ->assertNoRedirect();

                $html = new \DOMDocument;
                @$html->loadHTML('<?xml encoding="UTF-8">'.$page->html());
                $inputId = 'check-allocation-'.$ils->id.'-'.$missing;
                $input = $html->getElementById($inputId);
                $this->assertNotNull($input);
                $this->assertSame('true', $input->getAttribute('aria-invalid'));
                $this->assertSame($inputId.'-error', $input->getAttribute('aria-describedby'));
                $error = $html->getElementById($inputId.'-error');
                $this->assertNotNull($error);
                $this->assertSame(__('money.allocation_'.$missing.'_required'), trim($error->textContent));
                $this->assertSame($before, [Check::count(), CustomerPayment::count(), PostingBatch::count(),
                    DB::table('document_sequences')->orderBy('id')->get()->toJson()]);

                $page->set('currency', 'ILS')->assertHasNoErrors($key)->assertSet('allocations', []);
            }
        }
    }

    public function test_aliased_target_ids_cannot_silently_discard_an_allocation(): void
    {
        $invoice = $this->invoice('USD', '3.50', '100');
        $before = [Check::count(), CustomerPayment::count(), CustomerPaymentAllocation::count(), PostingBatch::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()];

        Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $invoice->customer_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'ALIASED-TARGET-001')
            ->set('bankName', 'Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '100')
            ->set('allocations', [
                '0'.$invoice->id => ['document' => '40'],
                $invoice->id => ['document' => '60'],
            ])
            ->call('save')
            ->assertHasErrors('check')
            ->assertNoRedirect();

        $this->assertSame($before, [Check::count(), CustomerPayment::count(), CustomerPaymentAllocation::count(), PostingBatch::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()]);
        $this->assertSame('100.000000', (string) $invoice->fresh()->calculateOutstanding()->toScale(6));
    }

    public function test_same_currency_incoming_check_document_only_succeeds_and_hides_redundant_payment_input(): void
    {
        $invoice = $this->invoice('USD', '3.50', '100');

        $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $invoice->customer_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'IN-SAME-001')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '100')
            ->assertSee($invoice->invoice_number)
            ->assertSeeHtml('wire:model="allocations.'.$invoice->id.'.document"')
            ->set('allocations', [$invoice->id => ['document' => '60']])
            ->call('save')
            ->assertHasNoErrors();

        $page->assertDontSeeHtml('wire:model="allocations.'.$invoice->id.'.payment"');
        $page->assertDontSee(__('money.use_payment'));

        $check = Check::sole();
        $page->assertRedirect(route('money.checks.show', $check->public_id));

        $allocation = CustomerPaymentAllocation::sole();
        $this->assertSame('60.000000', $allocation->allocated_amount);
        $this->assertSame('60.000000', $allocation->payment_currency_amount);
        $this->assertSame('40.000000', CustomerPayment::sole()->unallocated_amount);
        $this->assertSame(2, CustomerPayment::sole()->allocation_version);
        /** @var array<string, mixed> $requestPayload */
        $requestPayload = $check->getAttribute('request_payload');
        $this->assertSame([
            [
                'sales_invoice_id' => $invoice->id,
                'allocated_amount' => '60.000000',
                'payment_currency_amount' => '60.000000',
            ],
        ], $requestPayload['allocations']);

        app(CheckHistory::class)->validate($check->fresh());
        $this->assertAllSixReconciliationsHealthy();
    }

    public function test_same_currency_outgoing_check_document_only_succeeds_and_hides_redundant_payment_input(): void
    {
        $purchase = $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);

        $page = Livewire::test(CheckForm::class, ['direction' => 'outgoing'])
            ->set('partyId', $this->vendor->id)
            ->set('currency', 'USD')
            ->set('bankId', $this->usdBankAccount->id)
            ->set('rate', '3.50')
            ->set('number', 'OUT-SAME-001')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '100')
            ->assertSee($purchase->purchase_number)
            ->assertSeeHtml('wire:model="allocations.'.$purchase->id.'.document"')
            ->set('allocations', [$purchase->id => ['document' => '100']])
            ->call('save')
            ->assertHasNoErrors();

        $page->assertDontSeeHtml('wire:model="allocations.'.$purchase->id.'.payment"');
        $page->assertDontSee(__('money.use_payment'));

        $check = Check::sole();
        $page->assertRedirect(route('money.checks.show', $check->public_id));

        $allocation = VendorPaymentAllocation::sole();
        $this->assertSame('100.000000', $allocation->allocated_amount);
        $this->assertSame('100.000000', $allocation->payment_currency_amount);
        $this->assertSame('0.000000', VendorPayment::sole()->unallocated_amount);
        $this->assertSame(2, VendorPayment::sole()->allocation_version);
        $this->assertTrue($purchase->fresh()->calculateOutstanding()->isZero());

        $this->assertChangedIntentCanRecover($page, 'allocations.'.$purchase->id.'.document', $check);

        app(CheckHistory::class)->validate($check->fresh());
        $this->assertAllSixReconciliationsHealthy();
    }

    public function test_same_currency_jod_three_decimal_precision_preserves_exact_six_decimals_and_rejects_excess_ils_decimals(): void
    {
        $jodInvoice = $this->invoice('JOD', '4.80', '0.005');

        $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $jodInvoice->customer_id)
            ->set('currency', 'JOD')
            ->set('rate', '4.80')
            ->set('number', 'JOD-SAME-001')
            ->set('bankName', 'Arab Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '0.005')
            ->set('allocations', [$jodInvoice->id => ['document' => '0.001']])
            ->call('save')
            ->assertHasNoErrors();

        $check = Check::sole();
        $page->assertRedirect(route('money.checks.show', $check->public_id));

        $allocation = CustomerPaymentAllocation::sole();
        $this->assertSame('0.001000', $allocation->allocated_amount);
        $this->assertSame('0.001000', $allocation->payment_currency_amount);
        $this->assertSame('0.004000', CustomerPayment::sole()->unallocated_amount);

        app(CheckHistory::class)->validate($check->fresh());

        $ilsInvoice = $this->invoice('ILS', '1.00', '100');
        $beforeChecks = Check::count();
        $beforeBatches = PostingBatch::count();

        Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $ilsInvoice->customer_id)
            ->set('currency', 'ILS')
            ->set('number', 'ILS-BAD-SCALE')
            ->set('bankName', 'Arab Bank')
            ->set('amount', '10')
            ->set('allocations', [$ilsInvoice->id => ['document' => '1.001']])
            ->call('save')
            ->assertHasErrors('check');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());
        $this->assertAllSixReconciliationsHealthy();
    }

    public function test_mixed_same_and_cross_currency_targets_require_explicit_cross_currency_and_succeed_when_provided(): void
    {
        $usdInvoice = $this->invoice('USD', '3.50', '100');
        $ilsInvoice = $this->createPostedInvoiceForCustomer((int) $usdInvoice->customer_id, 'ILS', '1.00', '180');

        $beforeChecks = Check::count();
        $beforeBatches = PostingBatch::count();

        $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $usdInvoice->customer_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'IN-MIXED-001')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '150')
            ->assertSeeHtml('wire:model="allocations.'.$usdInvoice->id.'.document"')
            ->assertDontSeeHtml('wire:model="allocations.'.$usdInvoice->id.'.payment"')
            ->assertSeeHtml('wire:model="allocations.'.$ilsInvoice->id.'.document"')
            ->assertSeeHtml('wire:model="allocations.'.$ilsInvoice->id.'.payment"')
            ->set('allocations', [
                $usdInvoice->id => ['document' => '100'],
                $ilsInvoice->id => ['document' => '180'],
            ])
            ->call('save')
            ->assertHasErrors('allocations.'.$ilsInvoice->id.'.payment');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        $page->set('allocations.'.$ilsInvoice->id.'.payment', '50')
            ->call('save')
            ->assertHasNoErrors();

        $check = Check::sole();
        $page->assertRedirect(route('money.checks.show', $check->public_id));

        $allocations = CustomerPaymentAllocation::orderBy('sales_invoice_id')->get()->keyBy('sales_invoice_id');
        $this->assertSame('100.000000', $allocations[$usdInvoice->id]->allocated_amount);
        $this->assertSame('100.000000', $allocations[$usdInvoice->id]->payment_currency_amount);
        $this->assertSame('180.000000', $allocations[$ilsInvoice->id]->allocated_amount);
        $this->assertSame('50.000000', $allocations[$ilsInvoice->id]->payment_currency_amount);
        $this->assertSame('0.000000', CustomerPayment::sole()->unallocated_amount);

        app(CheckHistory::class)->validate($check->fresh());
        $this->assertAllSixReconciliationsHealthy();
    }

    public function test_mixed_outgoing_targets_refuse_missing_cross_currency_and_succeed_with_explicit_value(): void
    {
        $usdPurchase = $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $ilsPurchase = $this->createAndPostPurchase([
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'lines' => [['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '18']],
        ]);

        $beforeChecks = Check::count();
        $beforeBatches = PostingBatch::count();

        $page = Livewire::test(CheckForm::class, ['direction' => 'outgoing'])
            ->set('partyId', $this->vendor->id)
            ->set('currency', 'USD')
            ->set('bankId', $this->usdBankAccount->id)
            ->set('rate', '3.50')
            ->set('number', 'OUT-MIXED-001')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '150')
            ->assertDontSeeHtml('wire:model="allocations.'.$usdPurchase->id.'.payment"')
            ->assertSeeHtml('wire:model="allocations.'.$ilsPurchase->id.'.payment"')
            ->set('allocations', [
                $usdPurchase->id => ['document' => '100'],
                $ilsPurchase->id => ['document' => '180'],
            ])
            ->call('save')
            ->assertHasErrors('allocations.'.$ilsPurchase->id.'.payment');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        $page->set('allocations.'.$ilsPurchase->id.'.payment', '50')
            ->call('save')
            ->assertHasNoErrors();

        $check = Check::sole();
        $allocations = VendorPaymentAllocation::orderBy('purchase_id')->get()->keyBy('purchase_id');
        $this->assertSame('100.000000', $allocations[$usdPurchase->id]->allocated_amount);
        $this->assertSame('100.000000', $allocations[$usdPurchase->id]->payment_currency_amount);
        $this->assertSame('180.000000', $allocations[$ilsPurchase->id]->allocated_amount);
        $this->assertSame('50.000000', $allocations[$ilsPurchase->id]->payment_currency_amount);

        app(CheckHistory::class)->validate($check->fresh());
        $this->assertAllSixReconciliationsHealthy();
    }

    public function test_forged_client_currency_foreign_target_cross_party_and_revoked_permissions_fail_with_zero_effects(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل ١', 'active' => true, 'created_by' => $this->owner->id]);
        $ilsInvoice = $this->createPostedInvoiceForCustomer($customer->id, 'ILS', '1.00', '100');
        $otherCustomerInvoice = $this->invoice('USD', '3.50', '100');

        app(CompanyContext::class)->clear();
        $foreignOwner = User::factory()->create();
        $foreignCompany = app(CreateCompanyAction::class)->execute($foreignOwner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($foreignCompany, $foreignOwner);
        $this->actingAs($foreignOwner);
        setPermissionsTeamId($foreignCompany->id);
        $foreignCustomer = Customer::create(['company_id' => $foreignCompany->id, 'name_ar' => 'عميل أجنبي', 'active' => true, 'created_by' => $foreignOwner->id]);
        $foreignDraft = app(CreateSalesInvoiceDraftAction::class)->execute($foreignCompany, $foreignOwner, [
            'customer_id' => $foreignCustomer->id,
            'currency_code' => 'USD',
            'exchange_rate' => '3.50',
            'issue_date' => '2026-10-01',
            'lines' => [['product_id' => null, 'item_description' => 'Foreign', 'quantity' => '1', 'unit_price' => '100']],
        ]);
        $foreignInvoice = app(PostSalesInvoiceAction::class)->execute($foreignDraft, $foreignOwner);

        $this->activate($this->owner);
        $beforeChecks = Check::count();
        $beforeBatches = PostingBatch::count();

        // 1. Client injects fake 'currency' => 'USD' on an authoritative ILS invoice without payment amount.
        Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $customer->id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'FORGED-CURR-001')
            ->set('bankName', 'Bank')
            ->set('amount', '100')
            ->set('allocations', [$ilsInvoice->id => ['document' => '100', 'currency' => 'USD']])
            ->call('save')
            ->assertHasErrors('check');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        // 2. Client injects a foreign-company invoice ID (both document-only and with explicit payment).
        foreach (
            [
                [$foreignInvoice->id => ['document' => '100']],
                [$foreignInvoice->id => ['document' => '100', 'payment' => '100']],
            ] as $forgedAllocations
        ) {
            Livewire::test(CheckForm::class, ['direction' => 'incoming'])
                ->set('partyId', $customer->id)
                ->set('currency', 'USD')
                ->set('rate', '3.50')
                ->set('number', 'FORGED-FOREIGN-001')
                ->set('bankName', 'Bank')
                ->set('amount', '100')
                ->set('allocations', $forgedAllocations)
                ->call('save')
                ->assertHasErrors('check');

            $this->assertSame($beforeChecks, Check::count());
            $this->assertSame($beforeBatches, PostingBatch::count());
        }

        // 3. Same-company invoice belonging to another customer.
        Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $customer->id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'WRONG-PARTY-001')
            ->set('bankName', 'Bank')
            ->set('amount', '100')
            ->set('allocations', [$otherCustomerInvoice->id => ['document' => '100']])
            ->call('save')
            ->assertHasErrors('check');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        // 4. Forged foreign purchase ID on outgoing check.
        app(CompanyContext::class)->setCompany($foreignCompany, $foreignOwner);
        $this->actingAs($foreignOwner);
        setPermissionsTeamId($foreignCompany->id);
        $foreignVendor = app(VendorCatalogService::class)->save($foreignCompany, $foreignOwner, [
            'name_ar' => 'مورد أجنبي',
            'default_currency_code' => 'USD',
        ]);
        $foreignProduct = app(ProductCatalogService::class)->createProduct($foreignCompany, [
            'name_ar' => 'صنف أجنبي',
            'name_en' => 'Foreign Item',
            'sku' => 'FOR-ITM-01',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'base_unit_id' => Unit::where('code', 'piece')->firstOrFail()->id,
        ], $foreignOwner->id);
        $foreignPurchaseDraft = app(CreatePurchaseDraftAction::class)->execute($foreignCompany, $foreignOwner, [
            'vendor_id' => $foreignVendor->id,
            'warehouse_id' => Warehouse::where('company_id', $foreignCompany->id)->firstOrFail()->id,
            'purchase_date' => '2026-10-01',
            'currency_code' => 'USD',
            'exchange_rate' => '3.50',
            'document_locale' => 'ar',
            'lines' => [['product_id' => $foreignProduct->id, 'quantity' => '1', 'unit_cost' => '100']],
        ]);
        $foreignPurchase = app(PostPurchaseAction::class)->execute($foreignPurchaseDraft, $foreignOwner);

        $this->activate($this->owner);
        Livewire::test(CheckForm::class, ['direction' => 'outgoing'])
            ->set('partyId', $this->vendor->id)
            ->set('currency', 'USD')
            ->set('bankId', $this->usdBankAccount->id)
            ->set('rate', '3.50')
            ->set('number', 'FORGED-OUT-001')
            ->set('bankName', 'Bank')
            ->set('amount', '100')
            ->set('allocations', [$foreignPurchase->id => ['document' => '100', 'payment' => '100']])
            ->call('save')
            ->assertHasErrors('check');

        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        // 5. Revoked permission during active session denies incoming and outgoing saves with zero writes.
        $operator = $this->customActor(['money.check.view', 'money.check.incoming.manage', 'money.receipt.create'], 'CheckCreator');
        $this->activate($operator);
        $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $otherCustomerInvoice->customer_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'REVOKED-001')
            ->set('bankName', 'Bank')
            ->set('amount', '100')
            ->set('allocations', [$otherCustomerInvoice->id => ['document' => '100']]);

        /** @var Role $role */
        $role = $operator->roles()->firstOrFail();
        $role->revokePermissionTo('money.receipt.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $page->call('save')->assertForbidden();
        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($beforeBatches, PostingBatch::count());

        $this->activate($this->owner);
        $purchase = $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $batchesAfterPurchase = PostingBatch::count();
        $outgoingOperator = $this->customActor(['money.check.view', 'money.check.outgoing.manage', 'money.vendor_payment.create', 'purchasing.cost.view'], 'OutgoingCheckCreator');
        $this->activate($outgoingOperator);
        $outPage = Livewire::test(CheckForm::class, ['direction' => 'outgoing'])
            ->set('partyId', $this->vendor->id)
            ->set('currency', 'USD')
            ->set('bankId', $this->usdBankAccount->id)
            ->set('rate', '3.50')
            ->set('number', 'REVOKED-OUT-001')
            ->set('bankName', 'Bank')
            ->set('amount', '100')
            ->set('allocations', [$purchase->id => ['document' => '100']]);

        /** @var Role $outgoingRole */
        $outgoingRole = $outgoingOperator->roles()->firstOrFail();
        $outgoingRole->revokePermissionTo('purchasing.cost.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $outPage->call('save')->assertForbidden();
        $this->assertSame($beforeChecks, Check::count());
        $this->assertSame($batchesAfterPurchase, PostingBatch::count());
    }

    public function test_exact_replay_after_target_fully_paid_altered_intent_conflict_and_clearing_sequence(): void
    {
        $usdInvoice = $this->invoice('USD', '3.50', '100');
        $ilsInvoice = $this->createPostedInvoiceForCustomer((int) $usdInvoice->customer_id, 'ILS', '1.00', '100');

        // 1. Clearing/currency-switch sequence: stale allocations cleared, latest same-currency values succeed.
        $page = Livewire::test(CheckForm::class, ['direction' => 'incoming'])
            ->set('partyId', $usdInvoice->customer_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('allocations', [$ilsInvoice->id => ['document' => '100']])
            ->set('currency', 'ILS')
            ->assertSet('allocations', [])
            ->assertSet('rate', '1')
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'REPLAY-001')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '100')
            ->set('allocations', [$usdInvoice->id => ['document' => '100']])
            ->call('save')
            ->assertHasNoErrors();

        $check = Check::sole();
        $batchesAfterFirstSave = PostingBatch::count();
        $this->assertTrue($usdInvoice->fresh()->calculateOutstanding()->isZero());
        $openTargets = app(SettlementTargetsQuery::class)->forParty($this->company->id, (int) $usdInvoice->customer_id, 'customer');
        $this->assertSame([$ilsInvoice->id], array_column($openTargets, 'id'));

        // 2. Exact replay with same requestKey after target is fully paid (and absent from open targets) returns same check/batch.
        CompanyCurrency::where('company_id', $this->company->id)
            ->where('currency_code', 'USD')->update(['enabled' => false]);
        $replay = $page->call('save');
        $replay->assertHasNoErrors()->assertRedirect(route('money.checks.show', $check->public_id));
        $this->assertSame(1, Check::count());
        $this->assertSame($batchesAfterFirstSave, PostingBatch::count());
        CompanyCurrency::where('company_id', $this->company->id)
            ->where('currency_code', 'USD')->update(['enabled' => true]);

        $this->assertChangedIntentCanRecover($page, 'allocations.'.$usdInvoice->id.'.document', $check);

        // 4. Deposit + clear lifecycle on the created same-currency check completes cleanly and stays reconciled.
        app(TransitionCheckAction::class)->execute($check->fresh(), $this->owner, [
            'event_type' => 'deposit',
            'event_date' => '2026-10-03',
            'money_account_id' => $this->usdBankAccount->id,
            'idempotency_key' => 'replay-deposit-001',
        ]);
        app(TransitionCheckAction::class)->execute($check->fresh(), $this->owner, [
            'event_type' => 'clear',
            'event_date' => '2026-10-03',
            'exchange_rate' => '3.50',
            'idempotency_key' => 'replay-clear-001',
        ]);
        $this->assertSame('cleared', $check->fresh()->status);
        app(CheckHistory::class)->validate($check->fresh());
        $this->assertAllSixReconciliationsHealthy();
    }

    public static function checkDirections(): array
    {
        return ['incoming' => ['incoming'], 'outgoing' => ['outgoing']];
    }

    #[DataProvider('checkDirections')]
    public function test_create_only_operator_sees_success_and_retry_guidance_without_a_detail_link(string $direction): void
    {
        $incoming = $direction === 'incoming';
        $target = $incoming
            ? $this->invoice('USD', '3.50', '100')
            : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $permissions = array_merge(['money.check.'.$direction.'.manage'], $incoming
            ? ['money.receipt.create']
            : ['money.vendor_payment.create', 'purchasing.cost.view']);
        $operator = $this->customActor($permissions, 'CreateOnlyCheckOperator');
        $this->activate($operator);
        $this->assertFalse($operator->hasPermissionTo('money.check.view'));

        $field = 'allocations.'.$target->id.'.document';
        $page = Livewire::test(CheckForm::class, ['direction' => $direction])
            ->set('partyId', $incoming ? $target->customer_id : $target->vendor_id)
            ->set('currency', 'USD')
            ->set('rate', '3.50')
            ->set('number', 'CREATE-ONLY-RETRY')
            ->set('bankName', 'Palestine Bank')
            ->set('date', '2026-10-02')
            ->set('dueDate', '2026-10-03')
            ->set('amount', '100')
            ->set($field, '100');
        if (! $incoming) {
            $page->set('bankId', $this->usdBankAccount->id);
        }
        $requestKey = $page->get('requestKey');
        $newCheckUrl = route('money.checks.create', ['direction' => $direction]);
        $page
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSee(__('money.check_recorded'))
            ->assertSeeHtml('href="'.$newCheckUrl.'"')
            ->assertDontSeeHtml('wire:submit="save"')
            ->assertSet('requestKey', $requestKey);

        $check = Check::sole();
        $this->assertSame($operator->id, $check->created_by);
        $this->assertTrue($target->fresh()->calculateOutstanding()->isZero());
        $batches = PostingBatch::count();
        $page->assertDontSee($check->public_id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSee(__('money.check_recorded'))
            ->assertDontSee($check->public_id)
            ->assertSet('requestKey', $requestKey);

        $page->set($field, '90')->call('save')
            ->assertHasErrors('checkRetryConflict')
            ->assertSee(__('money.check_retry_verify_before_resubmitting'))
            ->assertDontSee(__('money.view_recorded_check'))
            ->assertDontSee($check->public_id)
            ->assertSet('requestKey', $requestKey)
            ->assertNoRedirect();

        $this->assertSame(1, Check::count());
        $this->assertSame($batches, PostingBatch::count());
        $this->get(route('money.checks.show', $check->public_id))->assertForbidden();
        $this->get($newCheckUrl)->assertOk()->assertSee('wire:submit="save"', false);
    }

    private function assertChangedIntentCanRecover(Testable $page, string $field, Check $check): void
    {
        $requestKey = $page->get('requestKey');
        $before = [Check::count(), PostingBatch::count(), CustomerPaymentAllocation::count(), VendorPaymentAllocation::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()];

        $page->set($field, '90')->call('save')
            ->assertHasErrors('checkRetryConflict')
            ->assertSee(__('money.check_retry_conflict'))
            ->assertSee(__('money.view_recorded_check'))
            ->assertSeeHtml('href="'.route('money.checks.show', $check->public_id).'"')
            ->assertDontSee(__('money.check_retry_verify_before_resubmitting'))
            ->assertNoRedirect()
            ->assertSet('requestKey', $requestKey);

        $permissions = ['money.check.view', 'money.check.'.$check->direction.'.manage'];
        $permissions = array_merge($permissions, $check->direction === 'incoming'
            ? ['money.receipt.create']
            : ['money.vendor_payment.create', 'purchasing.cost.view']);
        $this->activate($this->customActor($permissions, 'OtherCheckOperator'));
        $page->call('save')
            ->assertHasErrors('checkRetryConflict')
            ->assertDontSee(__('money.view_recorded_check'))
            ->assertNoRedirect();

        $this->activate($this->owner);
        $page->set($field, '100')->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('money.checks.show', $check->public_id));
        $this->assertSame($before, [Check::count(), PostingBatch::count(), CustomerPaymentAllocation::count(), VendorPaymentAllocation::count(),
            DB::table('document_sequences')->orderBy('id')->get()->toJson()]);
    }

    private function createPostedInvoiceForCustomer(int $customerId, string $currency, string $rate, string $amount): SalesInvoice
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customerId,
            'currency_code' => $currency,
            'exchange_rate' => $rate,
            'issue_date' => '2026-10-01',
            'lines' => [['product_id' => null, 'item_description' => 'Service', 'quantity' => '1', 'unit_price' => $amount]],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    private function assertAllSixReconciliationsHealthy(): void
    {
        $this->assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        $this->assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
    }
}

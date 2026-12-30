<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\CreatePurchaseReturnDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Livewire\GlobalSearch;
use App\Livewire\Pages\Customers\CustomerForm;
use App\Livewire\Pages\Customers\CustomerIndex;
use App\Livewire\Pages\Purchasing\PaymentForm as VendorPaymentForm;
use App\Livewire\Pages\Purchasing\PaymentIndex as VendorPaymentIndex;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\PaymentForm as SalesPaymentForm;
use App\Livewire\Pages\Sales\PaymentIndex as SalesPaymentIndex;
use App\Livewire\Pages\Sales\ReturnForm as SalesReturnForm;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\Unit;
use App\Models\VendorPayment;
use App\Services\Inventory\ProductCatalogService;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class ReturnsAndPaymentsDisclosureTest extends Phase5ETestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل نماذج الإفصاح',
            'name_en' => 'Disclosure Test Customer',
            'default_currency_code' => 'ILS',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);
    }

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_sales_return_collapses_empty_notes_and_auto_opens_on_populated_draft_or_error(string $locale): void
    {
        $this->setUiLocale($locale);
        $this->createAndPostPurchase(['lines' => [['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00']]]);
        $invoice = $this->createPostedInvoice();
        $invoiceLine = $invoice->lines->firstOrFail();

        $createComponent = Livewire::test(SalesReturnForm::class, ['invoice_id' => $invoice->id]);
        $createHtml = $createComponent->html(false);
        $createXpath = $this->xpath($createHtml);

        $this->assertSame(1, $createXpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        $this->assertSame(1, $createXpath->query("//select[@id='sales-return-invoice' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='sales-return-date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='sales-return-reason' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='sales-return-quantity-0' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//details[@id='sales-return-optional-details' and @data-entry-disclosure and @data-auto-open='0' and not(@open)]//textarea[@id='sales-return-notes']")->length);
        $this->assertAccessibleEntryControls($createHtml);

        // Validation errors on visible header/line fields stay linked with aria-invalid + role="alert" without DB writes.
        $beforeReturns = DB::table('sales_returns')->count();
        $invalidHeader = Livewire::test(SalesReturnForm::class, ['invoice_id' => $invoice->id])
            ->set('reason', str_repeat('R', 260))
            ->set('lines.0.return_quantity', '999')
            ->call('save', false)
            ->assertHasErrors(['reason']);
        $this->assertErrorLinked($invalidHeader->html(false), 'sales-return-reason');
        $invalidQuantity = Livewire::test(SalesReturnForm::class, ['invoice_id' => $invoice->id])
            ->set('lines.0.return_quantity', '999')
            ->call('save', false)
            ->assertHasErrors(['lines.0.return_quantity']);
        $this->assertErrorLinked($invalidQuantity->html(false), 'sales-return-quantity-0');
        $this->assertSame($beforeReturns, DB::table('sales_returns')->count());

        // An error on empty notes auto-opens the disclosure and links aria-invalid + role="alert".
        $notesErrorHtml = $this->renderViewWithFieldError('livewire.pages.sales.return-form', [
            'draftPublicId' => null,
            'sales_invoice_id' => $invoice->id,
            'issue_date' => '2026-10-03',
            'reason' => null,
            'notes' => null,
            'lines' => [],
            'currencyCode' => 'ILS',
            'preReturnTotal' => null,
            'returnSubtotal' => null,
            'returnDiscount' => null,
            'returnTax' => null,
            'returnTotal' => null,
            'postReturnTotal' => null,
            'hasReturnQuantities' => false,
            'returnCalculationError' => null,
            'invoices' => collect([$invoice->loadMissing('customer')]),
            'canPost' => true,
        ], 'notes', 'Invalid return note');
        $notesErrorXpath = $this->xpath($notesErrorHtml);
        $this->assertSame(1, $notesErrorXpath->query("//details[@id='sales-return-optional-details' and @data-auto-open='1' and @open]//textarea[@id='sales-return-notes']")->length);
        $this->assertErrorLinked($notesErrorHtml, 'sales-return-notes');

        // Draft edit without notes stays collapsed; draft edit with populated notes auto-opens.
        $emptyNotesDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id,
            'issue_date' => '2026-10-03',
            'reason' => 'Damaged box',
            'notes' => null,
            'lines' => [['sales_invoice_line_id' => $invoiceLine->id, 'quantity' => '1']],
        ]);
        $emptyEditXpath = $this->xpath(Livewire::test(SalesReturnForm::class, ['publicId' => $emptyNotesDraft->public_id])->html(false));
        $this->assertSame(1, $emptyEditXpath->query("//details[@id='sales-return-optional-details' and @data-auto-open='0' and not(@open)]")->length);

        $populatedDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id,
            'issue_date' => '2026-10-03',
            'reason' => 'Damaged box',
            'notes' => 'Customer requested credit note',
            'lines' => [['sales_invoice_line_id' => $invoiceLine->id, 'quantity' => '1']],
        ]);
        $populatedEditXpath = $this->xpath(Livewire::test(SalesReturnForm::class, ['publicId' => $populatedDraft->public_id])->html(false));
        $this->assertSame(1, $populatedEditXpath->query("//details[@id='sales-return-optional-details' and @data-auto-open='1' and @open]//textarea[@id='sales-return-notes']")->length);
    }

    #[DataProvider('locales')]
    public function test_purchase_return_collapses_empty_notes_and_auto_opens_on_populated_draft_or_error(string $locale): void
    {
        $this->setUiLocale($locale);
        $expiryProduct = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صنف صلاحية',
            'name_en' => 'Expiry Return Item',
            'sku' => 'EXP-RET-1',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => true,
            'base_unit_id' => Unit::where('company_id', $this->company->id)->where('code', 'piece')->firstOrFail()->id,
        ], $this->owner->id);

        $purchaseDraft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-10-01',
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'lines' => [[
                'product_id' => $expiryProduct->id,
                'quantity' => '5',
                'unit_cost' => '12.00',
                'lots' => [['product_unit_id' => $expiryProduct->productUnits()->firstOrFail()->id, 'lot_number' => 'LOT-EXP-1', 'expiry_date' => '2027-06-01', 'quantity' => '5']],
            ]],
        ]);
        $purchase = app(PostPurchaseAction::class)->execute($purchaseDraft, $this->owner);
        $purchaseLine = $purchase->lines->firstOrFail();

        $createComponent = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id]);
        $createHtml = $createComponent->html(false);
        $createXpath = $this->xpath($createHtml);

        $this->assertSame(1, $createXpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        $this->assertSame(1, $createXpath->query("//input[@id='return_date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='reason' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='purchase-return-quantity-0' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//input[@id='alloc_qty_0_0' and not(ancestor::details)]")->length);
        $this->assertSame(1, $createXpath->query("//details[@id='purchase-return-optional-details' and @data-entry-disclosure and @data-auto-open='0' and not(@open)]//textarea[@id='notes']")->length);
        $this->assertAccessibleEntryControls($createHtml);

        // Date and lot allocation validation errors link via aria-invalid and role="alert" without DB writes.
        $beforeCount = PurchaseReturn::where('company_id', $this->company->id)->count();
        $dateErr = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('return_date', '2026-09-01')
            ->call('saveDraft')
            ->assertHasErrors(['return_date']);
        $this->assertErrorLinked($dateErr->html(false), 'return_date');

        $lotErr = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('lines.0.return_quantity', '1')
            ->set('lines.0.allocations.0.quantity', 'not-a-number')
            ->call('saveDraft')
            ->assertHasErrors(['lines.0.allocations.0.quantity']);
        $this->assertErrorLinked($lotErr->html(false), 'alloc_qty_0_0');
        $this->assertSame($beforeCount, PurchaseReturn::where('company_id', $this->company->id)->count());

        // An error on empty purchase return notes auto-opens disclosure and links aria-invalid + role="alert".
        $notesErrorHtml = $this->renderViewWithFieldError('livewire.pages.purchasing.purchase-return-form', [
            'mode' => 'create',
            'purchaseId' => $purchase->id,
            'staged' => false,
            'needsTransfer' => false,
            'purchasePublicId' => $purchase->public_id,
            'returnPublicId' => null,
            'purchaseNumber' => $purchase->purchase_number ?? '',
            'vendorName' => $this->vendor->displayName(),
            'purchaseDate' => $purchase->purchase_date->format('Y-m-d'),
            'warehouseName' => $this->warehouse->displayName(),
            'currencyCode' => $purchase->currency_code,
            'return_date' => '2026-10-03',
            'reason' => '',
            'notes' => '',
            'lines' => [],
            'preReturnTotal' => null,
            'returnSubtotal' => null,
            'returnDiscount' => null,
            'returnTax' => null,
            'returnTotal' => null,
            'postReturnTotal' => null,
            'hasReturnQuantities' => false,
            'returnCalculationError' => null,
        ], 'notes', 'Invalid supplier note');
        $notesErrorXpath = $this->xpath($notesErrorHtml);
        $this->assertSame(1, $notesErrorXpath->query("//details[@id='purchase-return-optional-details' and @data-auto-open='1' and @open]//textarea[@id='notes']")->length);
        $this->assertErrorLinked($notesErrorHtml, 'notes');

        // Populated notes on edit draft auto-opens disclosure; empty notes stays collapsed.
        $lotLine = $purchaseLine->lots->firstOrFail();
        $emptyDraft = app(CreatePurchaseReturnDraftAction::class)->execute($this->company, $this->owner, [
            'purchase_id' => $purchase->id,
            'return_date' => '2026-10-03',
            'reason' => 'Short expiry',
            'notes' => null,
            'lines' => [[
                'purchase_line_id' => $purchaseLine->id,
                'quantity' => '1',
                'allocations' => [[
                    'original_stock_movement_id' => $lotLine->stock_movement_id,
                    'purchase_line_lot_id' => $lotLine->id,
                    'inventory_lot_id' => $lotLine->created_inventory_lot_id,
                    'quantity' => '1',
                ]],
            ]],
        ]);
        $emptyEditXpath = $this->xpath(Livewire::test(PurchaseReturnForm::class, ['publicId' => $emptyDraft->public_id])->html(false));
        $this->assertSame(1, $emptyEditXpath->query("//details[@id='purchase-return-optional-details' and @data-auto-open='0' and not(@open)]")->length);

        $populatedDraft = app(CreatePurchaseReturnDraftAction::class)->execute($this->company, $this->owner, [
            'purchase_id' => $purchase->id,
            'return_date' => '2026-10-03',
            'reason' => 'Short expiry',
            'notes' => 'Picked up by supplier driver',
            'lines' => [[
                'purchase_line_id' => $purchaseLine->id,
                'quantity' => '1',
                'allocations' => [[
                    'original_stock_movement_id' => $lotLine->stock_movement_id,
                    'purchase_line_lot_id' => $lotLine->id,
                    'inventory_lot_id' => $lotLine->created_inventory_lot_id,
                    'quantity' => '1',
                ]],
            ]],
        ]);
        $populatedEditXpath = $this->xpath(Livewire::test(PurchaseReturnForm::class, ['publicId' => $populatedDraft->public_id])->html(false));
        $this->assertSame(1, $populatedEditXpath->query("//details[@id='purchase-return-optional-details' and @data-auto-open='1' and @open]//textarea[@id='notes']")->length);
    }

    #[DataProvider('locales')]
    public function test_party_directory_forms_and_global_search_use_the_same_terms(string $locale): void
    {
        $this->setUiLocale($locale);
        $arabic = $locale === 'ar';
        $this->customer->update(['code' => 'PARTY-C']);
        $this->vendor->update(['code' => 'PARTY-S']);

        Livewire::test(CustomerIndex::class)
            ->assertSee($arabic ? 'دليل الزبائن' : 'Customer Directory')
            ->assertSee($arabic ? 'رمز الزبون' : 'Customer Code')
            ->assertDontSee('دليل العملاء');
        Livewire::test(CustomerForm::class)
            ->assertSee($arabic ? 'زبون جديد' : 'New Customer')->assertDontSee('عميل جديد');
        Livewire::test(GlobalSearch::class)->call('open')->set('query', 'PARTY')
            ->assertSeeHtml('<span>'.($arabic ? 'الزبائن' : 'Customers').'</span>')
            ->assertSeeHtml('<span>'.($arabic ? 'الموردون' : 'Suppliers').'</span>')
            ->assertSee('PARTY-C')->assertSee('PARTY-S')
            ->assertDontSeeHtml('<span>Vendors</span>')->assertDontSeeHtml('<span>العملاء</span>');
    }

    #[DataProvider('locales')]
    public function test_payment_search_hints_match_receipt_and_supplier_payment_fields(string $locale): void
    {
        $this->setUiLocale($locale);
        $arabic = $locale === 'ar';
        $cases = [
            [
                SalesPaymentIndex::class,
                $arabic ? 'رقم سند القبض أو المرجع أو اسم الزبون أو رمزه' : 'Receipt number, reference, customer name or code',
                $arabic ? 'اختر الزبون' : 'Select Customer',
            ],
            [
                VendorPaymentIndex::class,
                $arabic ? 'رقم سند الصرف أو المرجع أو اسم المورّد أو رمزه' : 'Payment number, reference, supplier name or code',
                $arabic ? 'اختر المورد' : 'Select supplier',
            ],
        ];

        foreach ($cases as [$index, $hint, $filter]) {
            $xpath = $this->xpath(Livewire::test($index)->html(false));
            $this->assertSame(1, $xpath->query("//input[@placeholder='$hint' and @aria-label='$hint']")->length);
            $this->assertSame(1, $xpath->query("//select[@aria-label='$filter']/option[@value='' and normalize-space(.)='$filter']")->length);
            $this->assertSame(1, $xpath->query("//label[@for=//select[@aria-label='$filter']/@id and normalize-space(.)!='']")->length);
            $this->assertSame(1, $xpath->query("//label[@for=//select[contains(@id,'-account')]/@id and normalize-space(.)!='']")->length);
        }
    }

    public function test_payment_registers_find_party_codes_and_references_but_not_linked_invoice_numbers(): void
    {
        $this->customer->update(['code' => 'CUSTOMER-824']);
        $this->vendor->update(['code' => 'SUPPLIER-315']);
        $purchase = $this->createAndPostPurchase(['vendor_invoice_number' => 'BILL-629']);
        $invoice = $this->createPostedInvoice();
        Livewire::test(SalesPaymentForm::class, ['invoice_id' => $invoice->id])
            ->set('reference_number', 'INCOMING-738')->call('save')->assertHasNoErrors();
        Livewire::test(VendorPaymentForm::class, ['purchase_id' => $purchase->id])
            ->set('reference_number', 'OUTGOING-941')->call('save')->assertHasNoErrors();

        $cases = [
            [SalesPaymentIndex::class, CustomerPayment::sole(), 'CUSTOMER-824', 'INCOMING-738', [$invoice->invoice_number]],
            [VendorPaymentIndex::class, VendorPayment::sole(), 'SUPPLIER-315', 'OUTGOING-941', [$purchase->purchase_number, 'BILL-629']],
        ];
        foreach ($cases as [$index, $payment, $code, $reference, $invoiceNumbers]) {
            $register = Livewire::test($index);
            foreach ([$code, $reference, $payment->payment_number] as $term) {
                $register->set('search', $term)
                    ->assertViewHas('payments', fn ($rows) => $rows->getCollection()->pluck('id')->all() === [$payment->id]);
            }
            foreach ($invoiceNumbers as $number) {
                $register->set('search', $number)->assertViewHas('payments', fn ($rows) => $rows->total() === 0);
            }
        }
    }

    #[DataProvider('locales')]
    public function test_invoice_and_purchase_pickers_keep_the_party_term_in_quick_create(string $locale): void
    {
        $this->setUiLocale($locale);
        $arabic = $locale === 'ar';

        Livewire::test(InvoiceForm::class)
            ->assertSeeHtml('aria-label="'.($arabic ? 'الزبون' : 'Customer').'"')
            ->call('openQuickCustomerModal')
            ->assertSeeHtml('>'.($arabic ? 'زبون جديد' : 'New Customer').'</h3>')
            ->assertSee($arabic ? 'حفظ الزبون' : 'Save Customer');
        Livewire::test(PurchaseForm::class)
            ->assertSeeHtml('aria-label="'.($arabic ? 'المورد' : 'Supplier').'"')
            ->assertSeeHtml('data-placeholder="'.($arabic ? 'اختر المورد' : 'Select supplier').'"')
            ->call('openQuickVendorModal')
            ->assertSeeHtml('>'.($arabic ? 'مورد جديد' : 'New supplier').'</h3>')
            ->assertSee($arabic ? 'حفظ المورد' : 'Save supplier');
    }

    #[DataProvider('locales')]
    public function test_sales_receipt_form_discloses_optional_reference_and_notes_with_accessible_errors_and_locale(string $locale): void
    {
        $this->setUiLocale($locale);
        $this->createAndPostPurchase(['lines' => [['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00']]]);
        $invoice = $this->createPostedInvoice();

        // Standalone create leads with party, amount and account and collapses reference and notes.
        $standalone = Livewire::test(SalesPaymentForm::class);
        $wireId = $standalone->id();
        $html = $standalone->html(false);
        $xpath = $this->xpath($html);

        $this->assertSame(1, $xpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        $party = $locale === 'ar' ? 'الزبون' : 'Customer';
        $hint = $locale === 'ar' ? 'اختر الزبون' : 'Select Customer';
        $field = "sales-payment-{$wireId}-customer_id";
        $this->assertSame($party.' *', $xpath->evaluate("normalize-space(//label[@for='$field'])"));
        $this->assertSame(1, $xpath->query("//input[@id='$field' and @aria-label='$party' and not(ancestor::details)]")->length);
        $this->assertSame($hint, $xpath->evaluate("string(//*[@data-combobox-id='$field']/@data-placeholder)"));
        $this->assertSame(1, $xpath->query("//select[@id='sales-payment-{$wireId}-money_account_id' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='sales-payment-{$wireId}-payment_method' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='sales-payment-{$wireId}-payment_date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='sales-payment-{$wireId}-document_locale' and not(ancestor::details)]")->length);
        $this->assertSame($locale, $standalone->get('document_locale'));
        $this->assertSame(1, $xpath->query("//input[@id='sales-payment-{$wireId}-amount' and not(ancestor::details)]")->length);
        $this->assertPaymentEntryOrder($xpath, "sales-payment-{$wireId}", 'customer_id', 'ILS');
        $this->assertSame(0, $xpath->query("//input[@id='sales-payment-{$wireId}-exchange_rate']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='sales-payment-{$wireId}-optional-details' and @data-entry-disclosure and @data-auto-open='0' and not(@open)]//input[@id='sales-payment-{$wireId}-reference_number']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='sales-payment-{$wireId}-optional-details' and not(@open)]//textarea[@id='sales-payment-{$wireId}-notes']")->length);
        $this->assertAccessibleEntryControls($html);

        // Switching to a USD account reveals exchange rate outside <details>.
        $standalone->set('money_account_id', $this->usdCashAccount->id);
        $usdXpath = $this->xpath($standalone->html(false));
        $this->assertSame(1, $usdXpath->query("//input[@id='sales-payment-{$wireId}-exchange_rate' and not(ancestor::details)]")->length);
        $this->assertPaymentEntryOrder($usdXpath, "sales-payment-{$wireId}", 'customer_id', 'USD');

        // Source-invoice modal context preserves locale, source summary, non-sticky footer, and collapsed optional disclosure.
        $modal = Livewire::test(SalesPaymentForm::class, ['invoice_id' => $invoice->id, 'isModal' => true]);
        $modalId = $modal->id();
        $modalHtml = $modal->html(false);
        $modalXpath = $this->xpath($modalHtml);
        $this->assertSame($locale, $modal->get('document_locale'));
        $this->assertStringNotContainsString('sticky bottom-', $modalHtml);
        $this->assertSame(1, $modalXpath->query("//details[@id='sales-payment-{$modalId}-optional-details' and @data-auto-open='0' and not(@open)]")->length);
        $this->assertStringContainsString($invoice->invoice_number, $modalHtml);
        $this->assertSame(1, $modalXpath->query('//section//p[@data-payment-party and not(ancestor::*[@hidden]) and not(ancestor::details)]')->length);
        $this->assertSame($party.':', $modalXpath->evaluate('normalize-space(//p[@data-payment-party]/span)'));
        $this->assertStringContainsString($this->customer->displayName(), $modalXpath->query('//p[@data-payment-party]')->item(0)->textContent);
        $this->assertPaymentEntryOrder($modalXpath, "sales-payment-{$modalId}", null, 'ILS');
        $this->assertSame(1, $modalXpath->query('//form//input[@inputmode="decimal"]')->length);
        $this->assertStringContainsString(__('sales.cash'), $modalXpath->evaluate("string(//p[@id='sales-payment-{$modalId}-payment_method'])"));
        $this->assertAccessibleEntryControls($modalHtml);

        // Blank customer error marks combobox with data-has-error and accessible alert link.
        $partyErr = Livewire::test(SalesPaymentForm::class)
            ->set('customer_id', null)
            ->set('amount', '10.00')
            ->call('save')
            ->assertHasErrors(['customer_id'])
            ->assertSee($locale === 'ar' ? 'حقل الزبون مطلوب.' : 'The customer field is required.');
        $partyErrHtml = $partyErr->html(false);
        $this->assertSame(1, $this->xpath($partyErrHtml)->query('//*[@data-has-error="1"]')->length);
        $this->assertErrorLinked($partyErrHtml, 'sales-payment-'.$partyErr->id().'-customer_id');

        // Populated reference_number or notes opens the disclosure.
        $populated = Livewire::test(SalesPaymentForm::class)->set('reference_number', 'TR-404');
        $popXpath = $this->xpath($populated->html(false));
        $this->assertSame(1, $popXpath->query("//details[@id='sales-payment-".$populated->id()."-optional-details' and @data-auto-open='1' and @open]")->length);

        // Validation error on collapsed reference_number auto-opens disclosure and links accessible error without DB writes.
        $beforePayments = CustomerPayment::count();
        $refErr = Livewire::test(SalesPaymentForm::class)
            ->set('customer_id', $this->customer->id)
            ->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '0')
            ->set('exchange_rate', '')
            ->set('reference_number', str_repeat('X', 101))
            ->call('save')
            ->assertHasErrors(['amount', 'exchange_rate', 'reference_number']);
        $refErrId = $refErr->id();
        $refErrHtml = $refErr->html(false);
        $refErrXpath = $this->xpath($refErrHtml);
        $this->assertSame(1, $refErrXpath->query("//details[@id='sales-payment-{$refErrId}-optional-details' and @data-auto-open='1' and @open]")->length);
        $this->assertSame("sales-payment-{$refErrId}-amount", $refErrXpath->evaluate('string((//form//*[@aria-invalid="true"])[1]/@id)'));
        $this->assertErrorLinked($refErrHtml, "sales-payment-{$refErrId}-amount");
        $this->assertErrorLinked($refErrHtml, "sales-payment-{$refErrId}-exchange_rate");
        $this->assertErrorLinked($refErrHtml, "sales-payment-{$refErrId}-reference_number");
        $this->assertSame($beforePayments, CustomerPayment::count());
    }

    #[DataProvider('locales')]
    public function test_vendor_payment_form_discloses_optional_reference_and_notes_with_accessible_errors_and_locale(string $locale): void
    {
        $this->setUiLocale($locale);
        $purchase = $this->createAndPostPurchase(['lines' => [['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00']]]);

        $standalone = Livewire::test(VendorPaymentForm::class);
        $wireId = $standalone->id();
        $html = $standalone->html(false);
        $xpath = $this->xpath($html);

        $this->assertSame(1, $xpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        $party = $locale === 'ar' ? 'المورد' : 'Supplier';
        $hint = $locale === 'ar' ? 'اختر المورد' : 'Select supplier';
        $this->assertSame($locale === 'ar' ? 'المرجع' : 'Reference',
            $xpath->evaluate("normalize-space(//label[@for='purchasing-payment-{$wireId}-reference_number'])"));
        $field = "purchasing-payment-{$wireId}-vendor_id";
        $this->assertSame($party.' *', $xpath->evaluate("normalize-space(//label[@for='$field'])"));
        $this->assertSame(1, $xpath->query("//input[@id='$field' and @aria-label='$party' and not(ancestor::details)]")->length);
        $this->assertSame($hint, $xpath->evaluate("string(//*[@data-combobox-id='$field']/@data-placeholder)"));
        $this->assertSame(1, $xpath->query("//select[@id='purchasing-payment-{$wireId}-money_account_id' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='purchasing-payment-{$wireId}-payment_method' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='purchasing-payment-{$wireId}-payment_date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='purchasing-payment-{$wireId}-document_locale' and not(ancestor::details)]")->length);
        $this->assertSame($locale, $standalone->get('document_locale'));
        $this->assertSame(1, $xpath->query("//input[@id='purchasing-payment-{$wireId}-amount' and not(ancestor::details)]")->length);
        $this->assertPaymentEntryOrder($xpath, "purchasing-payment-{$wireId}", 'vendor_id', 'ILS');
        $this->assertSame(0, $xpath->query("//input[@id='purchasing-payment-{$wireId}-exchange_rate']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='purchasing-payment-{$wireId}-optional-details' and @data-entry-disclosure and @data-auto-open='0' and not(@open)]//input[@id='purchasing-payment-{$wireId}-reference_number']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='purchasing-payment-{$wireId}-optional-details' and not(@open)]//textarea[@id='purchasing-payment-{$wireId}-notes']")->length);
        $this->assertAccessibleEntryControls($html);

        // Switching to USD account exposes FX rate outside <details>.
        $standalone->set('money_account_id', $this->usdCashAccount->id);
        $usdXpath = $this->xpath($standalone->html(false));
        $this->assertSame(1, $usdXpath->query("//input[@id='purchasing-payment-{$wireId}-exchange_rate' and not(ancestor::details)]")->length);
        $this->assertPaymentEntryOrder($usdXpath, "purchasing-payment-{$wireId}", 'vendor_id', 'USD');

        // Source-purchase modal handoff preserves locale, summary, non-sticky footer, and collapsed disclosure.
        $modal = Livewire::test(VendorPaymentForm::class, ['purchase_id' => $purchase->id, 'isModal' => true]);
        $modalId = $modal->id();
        $modalHtml = $modal->html(false);
        $modalXpath = $this->xpath($modalHtml);
        $this->assertSame($locale, $modal->get('document_locale'));
        $this->assertStringNotContainsString('sticky bottom-', $modalHtml);
        $this->assertSame(1, $modalXpath->query("//details[@id='purchasing-payment-{$modalId}-optional-details' and @data-auto-open='0' and not(@open)]")->length);
        $this->assertStringContainsString($purchase->purchase_number, $modalHtml);
        $this->assertSame(1, $modalXpath->query('//section//p[@data-payment-party and not(ancestor::*[@hidden]) and not(ancestor::details)]')->length);
        $this->assertSame($party.':', $modalXpath->evaluate('normalize-space(//p[@data-payment-party]/span)'));
        $this->assertStringContainsString($this->vendor->displayName(), $modalXpath->query('//p[@data-payment-party]')->item(0)->textContent);
        $this->assertPaymentEntryOrder($modalXpath, "purchasing-payment-{$modalId}", null, 'ILS');
        $this->assertSame(1, $modalXpath->query('//form//input[@inputmode="decimal"]')->length);
        $this->assertStringContainsString(__('purchasing.cash'), $modalXpath->evaluate("string(//p[@id='purchasing-payment-{$modalId}-payment_method'])"));
        $this->assertAccessibleEntryControls($modalHtml);

        // Blank vendor error marks combobox with data-has-error and accessible alert link.
        $partyErr = Livewire::test(VendorPaymentForm::class)
            ->set('vendor_id', null)
            ->set('amount', '10.00')
            ->call('save')
            ->assertHasErrors(['vendor_id'])
            ->assertSee($locale === 'ar' ? 'حقل المورد مطلوب.' : 'The supplier field is required.');
        $partyErrHtml = $partyErr->html(false);
        $this->assertSame(1, $this->xpath($partyErrHtml)->query('//*[@data-has-error="1"]')->length);
        $this->assertErrorLinked($partyErrHtml, 'purchasing-payment-'.$partyErr->id().'-vendor_id');

        // Populated notes opens disclosure.
        $populated = Livewire::test(VendorPaymentForm::class)->set('notes', 'Settled via courier');
        $popXpath = $this->xpath($populated->html(false));
        $this->assertSame(1, $popXpath->query("//details[@id='purchasing-payment-".$populated->id()."-optional-details' and @data-auto-open='1' and @open]")->length);

        // Validation error on collapsed reference_number auto-opens disclosure and links accessible error without DB writes.
        $beforeVendorPayments = VendorPayment::count();
        $refErr = Livewire::test(VendorPaymentForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '0')
            ->set('exchange_rate', '')
            ->set('reference_number', str_repeat('V', 101))
            ->call('save')
            ->assertHasErrors(['amount', 'exchange_rate', 'reference_number']);
        $refErrId = $refErr->id();
        $refErrHtml = $refErr->html(false);
        $refErrXpath = $this->xpath($refErrHtml);
        $this->assertSame(1, $refErrXpath->query("//details[@id='purchasing-payment-{$refErrId}-optional-details' and @data-auto-open='1' and @open]")->length);
        $this->assertSame("purchasing-payment-{$refErrId}-amount", $refErrXpath->evaluate('string((//form//*[@aria-invalid="true"])[1]/@id)'));
        $this->assertErrorLinked($refErrHtml, "purchasing-payment-{$refErrId}-amount");
        $this->assertErrorLinked($refErrHtml, "purchasing-payment-{$refErrId}-exchange_rate");
        $this->assertErrorLinked($refErrHtml, "purchasing-payment-{$refErrId}-reference_number");
        $this->assertSame($beforeVendorPayments, VendorPayment::count());
    }

    public function test_role_boundaries_and_server_redaction_hold_across_return_and_payment_forms(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00']]]);
        $invoice = $this->createPostedInvoice();
        $invoiceLine = $invoice->lines->firstOrFail();

        // Sales return: user with create-only cannot see Post CTA or post/edit drafts.
        $salesDraftActor = $this->customActor(['sales.return.create', 'sales.invoice.view']);
        $this->activate($salesDraftActor);
        $draftOnlyForm = Livewire::actingAs($salesDraftActor)
            ->test(SalesReturnForm::class, ['invoice_id' => $invoice->id])
            ->assertOk()
            ->assertDontSee(__('sales.post'));
        $draftOnlyForm->set('lines.0.return_quantity', '1')->call('save', true)->assertForbidden();

        $this->activate($this->owner);
        $draftReturn = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id,
            'issue_date' => '2026-10-03',
            'lines' => [['sales_invoice_line_id' => $invoiceLine->id, 'quantity' => '1']],
        ]);
        // Re-activate draft-only actor after owner helper execution.
        $this->activate($salesDraftActor);
        Livewire::actingAs($salesDraftActor)
            ->test(SalesReturnForm::class, ['publicId' => $draftReturn->public_id])
            ->assertForbidden();

        // Purchase return & vendor payment: missing purchasing.cost.view denies access completely.
        $noCostPurchaser = $this->customActor(['purchasing.purchase.view', 'purchasing.return.manage', 'money.vendor_payment.create']);
        $this->activate($noCostPurchaser);
        Livewire::actingAs($noCostPurchaser)
            ->test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->assertForbidden();
        Livewire::actingAs($noCostPurchaser)
            ->test(VendorPaymentForm::class, ['purchase_id' => $purchase->id])
            ->assertForbidden();

        // Receipt form without sales.invoice.view redacts source invoice link while still allowing receipt entry.
        $receiptCashier = $this->customActor(['money.receipt.create', 'money.receipt.allocate']);
        $this->activate($receiptCashier);
        $cashierForm = Livewire::actingAs($receiptCashier)
            ->test(SalesPaymentForm::class, ['invoice_id' => $invoice->id])
            ->assertOk()
            ->assertSet('sourceInvoicePublicId', null)
            ->assertDontSee(route('invoices.show', $invoice->public_id));
        $cashierForm->set('money_account_id', null);
        $cashierXpath = $this->xpath($cashierForm->html(false));
        $this->assertSame(1, $cashierXpath->query('//p[@data-payment-party and not(ancestor::*[@hidden])]')->length);
        $this->assertStringContainsString($this->customer->displayName(), $cashierXpath->query('//p[@data-payment-party]')->item(0)->textContent);
        $cashierForm->assertDontSee($invoice->invoice_number);
    }

    private function createPostedInvoice(): SalesInvoice
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-10-02',
            'lines' => [[
                'product_id' => $this->product->id,
                'item_description' => $this->product->displayName(),
                'quantity' => '5',
                'unit_price' => '25.00',
            ]],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    private function setUiLocale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
        $this->activate($this->owner->fresh());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderViewWithFieldError(string $view, array $data, string $field, string $message): string
    {
        $bag = new ViewErrorBag;
        $bag->put('default', new MessageBag([$field => [$message]]));

        $previousErrors = view()->shared('errors');
        view()->share('errors', $bag);

        try {
            return view($view, $data)->with('errors', $bag)->render();
        } finally {
            view()->share('errors', $previousErrors ?? new ViewErrorBag);
        }
    }

    private function assertPaymentEntryOrder(DOMXPath $xpath, string $prefix, ?string $partyField, string $currency): void
    {
        $fields = $xpath->query('//form//*[(@data-payment-party or ((self::input or self::select) and @id))'
            .' and not(ancestor-or-self::*[@hidden] or ancestor::details or ancestor::template or @type="hidden")]');
        $order = [];
        foreach ($fields as $field) {
            if ($field instanceof DOMElement) {
                $order[] = $field->hasAttribute('data-payment-party') ? 'party' : $field->getAttribute('id');
            }
        }
        $this->assertSame([
            $partyField === null ? 'party' : "{$prefix}-{$partyField}",
            "{$prefix}-amount",
            "{$prefix}-money_account_id",
        ], array_slice($order, 0, 3));
        $this->assertSame($currency, $xpath->evaluate("string(//label[@for='{$prefix}-amount']/bdi[@dir='ltr'])"));
        $this->assertContains("{$prefix}-payment_date", $order);
        $this->assertContains("{$prefix}-document_locale", $order);
        if ($partyField === null) {
            $this->assertSame(1, $xpath->query("//p[@id='{$prefix}-payment_method' and not(ancestor::details or ancestor::*[@hidden])]")->length);
        } else {
            $this->assertContains("{$prefix}-payment_method", $order);
        }
    }

    private function assertAccessibleEntryControls(string $html): void
    {
        $this->assertStringNotContainsString('text-[9px]', $html);
        $this->assertStringNotContainsString('text-[10px]', $html);
        $this->assertStringNotContainsString('text-[11px]', $html);

        $xpath = $this->xpath($html);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            $id = $element->getAttribute('id');
            $this->assertNotContains($id, $ids, 'Duplicate ID: '.$id);
            $ids[] = $id;
        }

        foreach ($xpath->query('//input|//select|//textarea') as $control) {
            if (! $control instanceof DOMElement) {
                continue;
            }
            $bound = false;
            foreach ($control->attributes as $attr) {
                if (str_starts_with($attr->name, 'wire:model')) {
                    $bound = true;
                    break;
                }
            }
            if (! $bound) {
                continue;
            }
            $id = $control->getAttribute('id');
            $this->assertNotSame('', $id);
            $hasLabel = $xpath->query('//label[@for="'.$id.'"]')->length > 0;
            $ariaLabel = trim($control->getAttribute('aria-label'));
            $this->assertTrue($hasLabel || $ariaLabel !== '', 'Control missing accessible name: '.$id);

            $classes = $control->getAttribute('class');
            if ($control->tagName !== 'textarea') {
                $this->assertTrue(
                    str_contains($classes, 'min-h-11') || str_contains($classes, 'min-h-[44px]'),
                    'Missing 44px mobile touch height on '.$id
                );
            }
            if (preg_match('/^(sales|purchasing)-payment-.+-amount$/D', $id)) {
                // The primary amount is intentionally larger than auxiliary fields at both sizes.
                $this->assertContains('text-xl', explode(' ', $classes));
                $this->assertContains('tabular-nums', explode(' ', $classes));

                continue;
            }
            $this->assertStringContainsString('text-base', $classes, 'Missing 16px mobile font floor on '.$id);
            $this->assertStringContainsString('lg:text-sm', $classes, 'Missing 14px desktop font class on '.$id);
        }
    }

    private function assertErrorLinked(string $html, string $controlId): void
    {
        $xpath = $this->xpath($html);
        $control = $xpath->query('//*[@id="'.$controlId.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $control, 'Missing control #'.$controlId);
        $this->assertSame('true', $control->getAttribute('aria-invalid'));
        $this->assertSame($controlId.'-error', $control->getAttribute('aria-describedby'));

        $error = $xpath->query('//*[@id="'.$controlId.'-error"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $error, 'Missing error #'.$controlId.'-error');
        $this->assertSame('alert', $error->getAttribute('role'));
        $this->assertNotSame('', trim($error->textContent));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessWorkflow;

use App\Actions\Sales\CreateQuotationAction;
use App\Livewire\Pages\Sales\QuotationDetail;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Livewire\Pages\Sales\QuotationIndex;
use App\Models\Customer;
use App\Models\ProductBarcode;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Services\Inventory\ProductCatalogService;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

class QuotationWorkflowTest extends Phase5ETestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create([
            'company_id' => $this->company->id, 'code' => 'Q-CUSTOMER',
            'name_ar' => str_repeat('متجر الندى ', 8).'فرع البلد',
            'name_en' => str_repeat('Al Nada Market ', 8).'Old Town',
            'status' => 'active', 'created_by' => $this->owner->id,
        ]);
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_search_is_the_only_initial_product_picker_and_keyboard_save_is_explicit(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);

        $form = Livewire::test(QuotationForm::class);
        $html = $form->html(false);
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//form//*[@data-type="product"]')->length);
        $this->assertSame(1, $xpath->query('//form//input[@id="quotation-product-search" and @role="combobox"]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@id="quotation-scan" and @x-cloak]')->length);
        $this->assertSame(1, $xpath->query('//form//*[@data-mobile-actions]//button[@type="button"]')->length);
        $this->assertSame(0, $xpath->query('//form//button[not(@type) or @type="submit" or @data-mobile-confirm]')->length);
        $this->assertStringContainsString('@submit.prevent=', $html);
        $this->assertStringNotContainsString('@submit.prevent="handleSaveDraft()', $html);
        $this->assertStringContainsString('@keydown.window.prevent.ctrl.s=', $html);
        $this->assertStringContainsString('@keydown.window.prevent.alt.n=', $html);

        $key = $form->get('lines.0.row_key');
        $form->call('addLine', true)->assertCount('lines', 1)->assertSet('descriptionRowKey', $key);
        $this->assertSame(1, $this->xpath($form->html(false))->query("//details[@open]//input[@id='quotation-line-{$key}-description']")->length);
        $form->set('lines.0.item_description', 'خدمة توصيل')->call('addLine', true)
            ->assertCount('lines', 2)->assertSet('lines.0.item_description', 'خدمة توصيل');
        $this->assertDatabaseCount('quotations', 0);
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_selected_pack_survives_validation_quick_customer_and_draft_reopen(): void
    {
        $unit = Unit::create([
            'company_id' => $this->company->id, 'code' => 'quote_pack', 'name_ar' => 'عبوة',
            'name_en' => 'Quote pack', 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true,
        ]);
        $pack = app(ProductCatalogService::class)->addOrUpdateAlternateUnit($this->product, $unit->id, '6', false, false);
        ProductBarcode::create([
            'company_id' => $this->company->id, 'product_id' => $this->product->id,
            'unit_id' => $unit->id, 'barcode' => 'QUOTE-PACK-6', 'type' => 'code128', 'is_primary' => true,
        ]);
        $form = Livewire::test(QuotationForm::class);
        $key = $form->get('lines.0.row_key');
        $form->set('barcodeSearch', 'QUOTE-PACK-6')->call('scanBarcode')
            ->assertSet('lines.0.product_unit_id', $pack->id)->assertSet('lines.0.row_key', $key)
            ->set('lines.0.unit_price', '17.25')->call('incrementQuantity', 0)
            ->set('notes', 'Deliver on Friday')->set('issue_date', '2026-12-20')->set('expiry_date', '2026-12-19')
            ->call('saveDraft')->assertHasErrors(['customer_id', 'expiry_date'])
            ->assertSeeHtml('aria-describedby="quotation-customer-id-error"')
            ->assertSeeHtml('aria-describedby="quotation-expiry-date-error"')
            ->assertSet('lines.0.quantity', '2')->assertSet('lines.0.unit_price', '17.25')
            ->assertSet('notes', 'Deliver on Friday')->assertSet('lines.0.row_key', $key);
        $this->assertSame(1, substr_count($form->html(false), e(__('sales.quotation_date_order'))));
        $form->set('expiry_date', '2026-12-18')->assertHasErrors(['expiry_date'])
            ->set('issue_date', '2026-12-18')->assertHasNoErrors(['expiry_date'])
            ->assertHasErrors(['customer_id'])->assertDontSeeHtml('id="quotation-expiry-date-error"')
            ->set('issue_date', '2026-12-20')->call('saveDraft')->assertHasErrors(['expiry_date'])
            ->set('expiry_date', '2026-12-21')->assertHasNoErrors(['expiry_date'])
            ->assertHasErrors(['customer_id'])->assertDontSeeHtml('aria-describedby="quotation-expiry-date-error"');
        $this->assertDatabaseCount('quotations', 0);

        $form->call('openQuickCustomerModal')->set('quick_customer_name_ar', 'متجر البلد')
            ->set('quick_customer_code', 'QUICK-Q')->call('saveQuickCustomer')->assertSet('showQuickCustomerModal', false);
        $customer = Customer::where('code', 'QUICK-Q')->sole();
        $form->assertSet('customer_id', $customer->id)->assertSet('lines.0.product_unit_id', $pack->id)
            ->set('expiry_date', '2026-12-21')->call('saveDraft')->assertHasNoErrors();
        $quote = Quotation::sole();
        $form->assertRedirect(route('quotations.show', $quote->public_id));
        $this->assertTrue($quote->isDraft());
        $edit = Livewire::test(QuotationForm::class, ['publicId' => $quote->public_id])
            ->assertSet('customer_id', $customer->id)->assertSet('notes', 'Deliver on Friday')
            ->assertSet('lines.0.product_unit_id', $pack->id)->assertSet('previewGrandTotal', '34.50');
        $edit->set('lines.0.product_unit_id', null)->call('saveDraft')->assertHasErrors(['lines.0.product_unit_id'])
            ->call('changeUnit', $edit->get('lines.0.row_key'), $pack->id)->assertHasNoErrors()
            ->assertSet('lines.0.unit_price', '17.25')->assertSet('lines.0.quantity', '2');
        $this->assertSame($pack->id, $quote->lines()->sole()->product_unit_id);
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_quote_viewer_gets_direct_filtered_rows_without_edit_decisions_or_customer_links(): void
    {
        $quote = $this->quote();
        $quote->transition(Quotation::STATUS_SENT, $this->owner);
        $other = $this->quote();
        $this->activate($this->customActor(['sales.quote.view']));
        $index = Livewire::test(QuotationIndex::class)->set('search', 'Q-CUSTOMER')->set('statusFilter', 'sent')
            ->assertSeeHtml('wire:target="resetFilters,statusFilter,customerFilter"')
            ->assertSee($this->customer->displayName())->assertSee($quote->quotation_number)
            ->assertDontSee($other->quotation_number)->assertSee(__('sales.status_sent'))
            ->assertSeeHtml('id="return-quotation-'.$quote->public_id.'"')
            ->assertDontSeeHtml('data-row-details-toggle')->assertDontSeeHtml(route('quotations.create'))
            ->assertDontSeeHtml(route('customers.show', $this->customer->public_id));
        $this->assertSame(1, $this->xpath($index->html(false))->query('//a[@data-row-link and @data-restore-focus]')->length);
        Livewire::test(QuotationDetail::class, ['publicId' => $quote->public_id])
            ->assertSee($this->customer->displayName())->assertDontSeeHtml(route('customers.show', $this->customer->public_id))
            ->assertDontSeeHtml('wire:click="markAsAccepted"')->assertDontSeeHtml('wire:click="markAsRejected"')
            ->assertDontSeeHtml('wire:click="returnToDraft"')->call('markAsAccepted')->assertForbidden();
        $this->assertSame(Quotation::STATUS_SENT, $quote->fresh()->status);
    }

    public function test_only_explicit_conversion_creates_one_linked_draft_and_no_posting_or_stock(): void
    {
        $before = [DB::table('posting_batches')->count(), DB::table('stock_movements')->count()];
        $quote = $this->quote();
        $params = ['publicId' => $quote->public_id];
        $detail = Livewire::test(QuotationDetail::class, $params)
            ->assertDontSeeHtml('wire:click="convertToInvoice"')->call('markAsSent')
            ->assertSeeHtml('wire:click="returnToDraft"')->call('markAsAccepted')
            ->assertSeeHtml('wire:click="convertToInvoice"')->assertSee(__('quotation.convert_hint'));
        $this->assertDatabaseCount('sales_invoices', 0);
        $detail->call('convertToInvoice');
        $invoice = SalesInvoice::where('quotation_id', $quote->id)->sole();
        $detail->assertRedirect(route('invoices.edit', $invoice->public_id));
        $this->assertTrue($invoice->isDraft());
        $this->assertSame($quote->customer_id, $invoice->customer_id);
        Livewire::test(QuotationDetail::class, $params)
            ->assertDontSeeHtml('wire:click="convertToInvoice"')
            ->assertSeeHtml(route('invoices.edit', $invoice->public_id))
            ->call('convertToInvoice')->assertRedirect(route('invoices.edit', $invoice->public_id));
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertSame($before, [DB::table('posting_batches')->count(), DB::table('stock_movements')->count()]);
    }

    public function test_line_tax_is_the_saved_amount_even_if_the_rate_changes(): void
    {
        $rate = TaxRate::create([
            'company_id' => $this->company->id, 'code' => 'QUOTE10', 'name_ar' => 'ضريبة العرض',
            'rate' => '10', 'calculation' => TaxRate::CALC_EXCLUSIVE, 'active' => true,
        ]);
        $quote = $this->quote($rate->id);
        $quote->transition(Quotation::STATUS_SENT, $this->owner);
        $rate->update(['rate' => '12']);
        $html = Livewire::test(QuotationDetail::class, ['publicId' => $quote->public_id])->html(false);
        $this->assertSame('3.45', $this->xpath($html)->evaluate('normalize-space(//tbody/tr[1]/td[6]/bdi)'));
    }

    private function quote(?int $taxRateId = null): Quotation
    {
        return app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'issue_date' => '2026-12-20', 'lines' => [['item_description' => 'خدمة توصيل', 'quantity' => '2', 'unit_price' => '17.25', 'tax_rate_id' => $taxRateId]],
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}

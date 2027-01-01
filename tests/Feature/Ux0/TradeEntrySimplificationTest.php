<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Models\AiCompanyPolicy;
use App\Models\Customer;
use App\Models\ProductUnit;
use DOMDocument;
use DOMXPath;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class TradeEntrySimplificationTest extends Phase5ETestCase
{
    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_invoice_create_keeps_essentials_first_and_collapses_secondary_details_until_needed(string $locale): void
    {
        $this->setUiLocale($locale);

        $component = Livewire::test(InvoiceForm::class);
        $html = $component->html(false);
        $xpath = $this->xpath($html);

        // Essentials and material defaults are visible outside <details>.
        $this->assertSame(1, $xpath->query("//input[@id='invoice-customer-id' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='invoice-issue-date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='invoice-warehouse-id' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='invoice-currency-code' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='invoice-due-date' and not(ancestor::details)]")->length);
        $this->assertSame(0, $xpath->query("//input[@id='invoice-exchange-rate']")->length);
        $this->assertStringNotContainsString('Alt+N', $html);

        $this->assertSame(1, $xpath->query("//label[@for='invoice-issue-date']/bdi[@dir='auto' and @x-text]")->length);
        $this->assertSame(1, $xpath->query("//label[@for='invoice-due-date']/bdi[@dir='auto' and @x-text]")->length);

        // The starter is reserved for selection. Only the authorized top search is shown.
        $this->assertSame(1, $xpath->query("//*[@data-type='product' and @data-combobox-id='invoice-product-search']")->length);
        $this->assertSame(1, $xpath->query("//*[@data-type='product']")->length);
        $this->assertSame(0, $xpath->query('//*[@data-document-row]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-touch-stepper]')->length);
        $this->assertSame(1, $xpath->query("//input[@id='invoice-barcodeSearch']")->length);
        $this->assertStringNotContainsString(__('sales.add_line'), $html);
        $this->assertStringNotContainsString('handleAddLine', $html);
        // Follow the visual order of the invoice header and its first line in both directions.
        $this->assertSame('invoice-customer-id', $xpath->evaluate("string((//input[@role='combobox'])[1]/@id)"));
        $this->assertSame('invoice-product-search', $xpath->evaluate("string((//input[@role='combobox'])[2]/@id)"));

        // Optional terms/notes remain bound even with the disclosure closed.
        $this->assertSame(1, $xpath->query("//details[@id='invoice-optional-details' and not(@open)]")->length);
        $this->assertSame(1, $xpath->query("//details[@id='invoice-optional-details']//textarea[@id='invoice-terms']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='invoice-optional-details']//textarea[@id='invoice-notes']")->length);

        $rowKey = $component->get('lines.0.row_key');
        // Selecting a product keeps description tucked away; switching to foreign currency reveals exchange rate.
        $component->call('quickAddProduct', $this->product->id)
            ->assertReturned(true)
            ->assertCount('lines', 1)
            ->assertSet('lines.0.row_key', $rowKey)
            ->set('currency_code', 'USD');
        $fxXpath = $this->xpath($component->html(false));
        $this->assertSame(1, $fxXpath->query("//input[@id='invoice-exchange-rate' and not(ancestor::details)]")->length);
        $this->assertSame(1, $fxXpath->query("//details[contains(@class,'entry-line-details') and not(@open)]")->length);
        $this->assertSame(1, $fxXpath->query("//details[contains(@class,'entry-line-details') and not(@open)]//input[@id='invoice-line-{$rowKey}-item-description']")->length);
        $this->assertSame(1, $fxXpath->query("//*[@data-document-row='{$rowKey}']//input[@id='invoice-line-{$rowKey}-quantity' and not(ancestor::details)]")->length);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل تجربة',
            'name_en' => 'Test Customer',
            'default_currency_code' => 'ILS',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        // Validation error on line description opens its disclosure automatically.
        $errorComponent = Livewire::test(InvoiceForm::class)
            ->set('customer_id', $customer->id)
            ->set('lines.0.item_description', '')
            ->set('lines.0.unit_price', '10.00')
            ->call('save', false)
            ->assertHasErrors(['lines.0.item_description']);
        $errRowKey = $errorComponent->get('lines.0.row_key');
        $errXpath = $this->xpath($errorComponent->html(false));
        $this->assertSame(1, $errXpath->query("//details[contains(@class,'entry-line-details') and @open]//input[@id='invoice-line-{$errRowKey}-item-description']")->length);
    }

    #[DataProvider('locales')]
    public function test_quotation_create_keeps_locale_visible_and_collapses_secondary_text(string $locale): void
    {
        $this->setUiLocale($locale);

        $component = Livewire::test(QuotationForm::class);
        $html = $component->html(false);
        $xpath = $this->xpath($html);

        $this->assertSame(1, $xpath->query("//input[@id='quotation-customer-id' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='quotation-issue-date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='quotation-expiry-date' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='quotation-currency-code' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query("//input[@type='checkbox' and @*[name()='wire:model' and .='include_product_images'] and not(ancestor::details)]")->length);
        $this->assertSame(0, $xpath->query("//input[@id='quotation-exchange-rate']")->length);
        $this->assertStringNotContainsString('Alt+N', $html);

        $this->assertSame(1, $xpath->query("//details[@id='quotation-optional-details' and not(@open)]")->length);
        $this->assertSame(1, $xpath->query("//select[@id='quotation-document-locale' and not(ancestor::details)]")->length);
        $this->assertSame(1, $xpath->query('//form[@novalidate]')->length);
        $this->assertSame(0, $xpath->query("//details[contains(@class, 'entry-line-details')]//input[@required]")->length);
        $this->assertSame(1, $xpath->query("//details[@id='quotation-optional-details']//textarea[@id='quotation-terms']")->length);
        $this->assertSame(1, $xpath->query("//details[@id='quotation-optional-details']//textarea[@id='quotation-notes']")->length);

        $rowKey = $component->get('lines.0.row_key');
        $this->assertSame(1, $xpath->query("//details[contains(@class,'entry-line-details') and not(@open)]//input[@id='quotation-line-{$rowKey}-description']")->length);

        $component->set('currency_code', 'USD');
        $fxXpath = $this->xpath($component->html(false));
        $this->assertSame(1, $fxXpath->query("//input[@id='quotation-exchange-rate' and not(ancestor::details)]")->length);
    }

    public function test_arabic_purchase_payment_keeps_the_invoice_term_through_confirmation(): void
    {
        $this->setUiLocale('ar');
        $invoice = __('purchasing_documents.invoice');
        $this->assertSame('فاتورة الشراء', $invoice);
        Livewire::test(PurchaseForm::class)->assertSee(__('purchase_settlement.title'));
        foreach (['title', 'correct_fields', 'review', 'atomic_help', 'posted_with_payment'] as $key) {
            $this->assertStringContainsString($invoice, __("purchase_settlement.{$key}"), $key);
        }
    }

    #[DataProvider('locales')]
    public function test_edit_drafts_auto_open_populated_secondary_details_and_purchase_omits_redundant_draft_banner(string $locale): void
    {
        $this->setUiLocale($locale);
        $productUnit = ProductUnit::where('product_id', $this->product->id)->firstOrFail();
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل مسودة',
            'name_en' => 'Draft Customer',
            'default_currency_code' => 'ILS',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        $invoice = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'issue_date' => '2026-12-02',
            'notes' => 'Deliver before noon',
            'lines' => [[
                'product_id' => null,
                'item_description' => 'Custom Delivery Fee',
                'quantity' => '1',
                'unit_price' => '25.00',
            ]],
        ]);

        $invoiceEditXpath = $this->xpath(Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])->html(false));
        $this->assertSame(1, $invoiceEditXpath->query("//details[@id='invoice-optional-details' and @open]")->length);
        $this->assertSame(1, $invoiceEditXpath->query("//details[contains(@class,'entry-line-details') and @open]")->length);

        $quotation = app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'issue_date' => '2026-12-02',
            'terms' => 'Valid for 7 days',
            'lines' => [[
                'product_id' => $this->product->id,
                'product_unit_id' => $productUnit->id,
                'item_description' => $this->product->displayName(),
                'quantity' => '2',
                'unit_price' => '40.00',
            ]],
        ]);

        $quoteEditXpath = $this->xpath(Livewire::test(QuotationForm::class, ['publicId' => $quotation->public_id])->html(false));
        $this->assertSame(1, $quoteEditXpath->query("//details[@id='quotation-optional-details' and @open]")->length);
        $this->assertSame(1, $quoteEditXpath->query("//details[contains(@class,'entry-line-details') and not(@open)]")->length);

        // Purchase create omits redundant draft_notice banner while keeping more_details drawer closed.
        $purchaseCreateHtml = Livewire::test(PurchaseForm::class)->html(false);
        $this->assertStringNotContainsString(__('purchasing.draft_notice'), $purchaseCreateHtml);
        $this->assertMatchesRegularExpression('/id="extendedDetailsDrawer"[^>]*class="[^"]*\bhidden\b/', $purchaseCreateHtml);
        $purchaseXpath = $this->xpath($purchaseCreateHtml);
        $this->assertSame(1, $purchaseXpath->query("//button[@aria-controls='extendedDetailsDrawer']/parent::div[contains(concat(' ',normalize-space(@class),' '),' col-span-12 ')]")->length);

        $this->assertSame(1, $purchaseXpath->query("//label[@for='purchase-purchase_date']/bdi[@dir='auto' and @x-text]")->length);
        $this->assertSame(1, $purchaseXpath->query("//label[@for='purchase-due_date']/bdi[@dir='auto' and @x-text]")->length);

        $purchase = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'purchase_date' => '2026-12-02',
            'vendor_invoice_number' => 'SUP-441',
            'lines' => [[
                'product_id' => $this->product->id,
                'product_unit_id' => $productUnit->id,
                'item_description' => $this->product->displayName(),
                'quantity' => '3',
                'unit_cost' => '15.00',
            ]],
        ]);

        $purchaseEditHtml = Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id])->html(false);
        $this->assertDoesNotMatchRegularExpression('/id="extendedDetailsDrawer"[^>]*class="[^"]*\bhidden\b/', $purchaseEditHtml);
    }

    public function test_assistant_entry_renders_after_form_heading_on_trade_entry_routes(): void
    {
        config(['ai_assistant.enabled' => true]);
        AiCompanyPolicy::create([
            'company_id' => $this->company->id,
            'enabled' => true,
            'settings' => [
                'global_button_enabled' => true,
                'intents' => ['sales' => true, 'purchase' => true],
            ],
        ]);

        $response = $this->actingAs($this->owner)->get(route('invoices.create'));
        $response->assertOk();
        $content = $response->getContent();
        $headingPos = strpos($content, '<h1');
        $assistantPos = strpos($content, 'wire:name="ai.assistant-entry"');
        $this->assertNotFalse($headingPos);
        $this->assertNotFalse($assistantPos);
        $this->assertGreaterThan($headingPos, $assistantPos);
    }

    private function setUiLocale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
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

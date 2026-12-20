<?php

declare(strict_types=1);

namespace Tests\Feature\Phase9;

use App\Domain\Sales\Documents\DocumentData;
use App\Services\Purchasing\PurchasingDocumentRenderer;
use App\Services\Sales\DocumentRenderer;
use App\Services\Sales\PdfRendererService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FinancialDocumentPreviewTest extends TestCase
{
    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_preview_and_print_source_keep_mixed_text_quantities_and_translated_status(string $locale): void
    {
        $description = 'بُنّ عربي / '.str_repeat('Carton-12', 18);
        $name = str_repeat('متجر النور Al Noor ', 8);
        $data = new DocumentData('quotation', $locale, ['name' => $name], ['name' => 'Customer / الزبون'], [
            'number' => 'QT-0028', 'status' => 'accepted', 'currency_code' => 'USD', 'grand_total' => '12.500000',
            'notes' => "السطر الأول\nSecond line <script>alert(1)</script>",
        ], [[
            'item_description' => $description, 'quantity' => '0.1234567890', 'unit_name' => 'كرتون',
            'unit_price' => '101.25', 'total' => '12.500000', 'sku' => 'SKU-01/09',
        ]]);

        $renderer = app(DocumentRenderer::class);
        $source = $renderer->html($data);
        $print = $renderer->html($data, printControls: true);
        $review = $renderer->html($data, reviewOnly: true);
        foreach ([$source, $print, $review] as $html) {
            $this->assertStringContainsString('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $html);
            $this->assertStringContainsString($name, $html);
            $this->assertStringContainsString($description, $html);
            $this->assertStringContainsString('السطر الأول<br', $html);
            $this->assertStringContainsString('Second line &lt;script&gt;', $html);
            $this->assertStringContainsString(__('sales.status_accepted', [], $locale), $html);
            $this->assertStringContainsString('dir="ltr">QT-0028</span>', $html);
            $this->assertStringContainsString('0.123456789', $html);
            $this->assertStringContainsString('12.50 USD', $html);
            $this->assertStringNotContainsString('12.500000', $html);
        }
        $this->assertStringContainsString('window.print()', $print);
        $this->assertStringNotContainsString('<script', $review);
        $this->assertStringNotContainsString('window.print()', $source);
        $this->assertStringStartsWith('%PDF-', app(PdfRendererService::class)->renderDocument($data));
    }

    #[DataProvider('locales')]
    public function test_issued_status_is_historical_and_void_and_draft_invoices_do_not_claim_payment_is_due(string $locale): void
    {
        $render = static fn (string $status, ?string $issuedAt = null): string => app(DocumentRenderer::class)->html(
            new DocumentData('sales_invoice', $locale, ['name' => 'Shop'], ['name' => 'Customer'], [
                'number' => 'INV-001', 'status' => $status, 'payment_status' => 'unpaid',
                'currency_code' => 'ILS', 'grand_total' => '100', 'issued_at' => $issuedAt,
            ])
        );

        $this->assertStringContainsString(__('documents.current_payment_status', [], $locale), $render('posted'));
        $issued = $render('posted', '2026-10-01T10:30:00+00:00');
        $this->assertStringContainsString(__('financial_documents.issued_payment_status', [], $locale), $issued);
        $this->assertStringNotContainsString(__('documents.current_payment_status', [], $locale), $issued);
        foreach (['draft', 'void'] as $status) {
            $html = $render($status);
            $this->assertStringContainsString(__('documents.status_'.$status, [], $locale), $html);
            $this->assertStringNotContainsString(__('documents.unpaid', [], $locale), $html);
        }
    }

    #[DataProvider('locales')]
    public function test_both_statement_directions_use_stored_totals_references_and_aging_labels(string $locale): void
    {
        $group = [
            'opening_balance' => '40.00', 'total_debits' => '0.00', 'total_credits' => '45.00', 'closing_balance' => '-5.00',
            'entries' => [[
                'date' => '2026-10-12', 'number' => 'RC-005', 'type' => 'payment', 'reference' => 'BANK-0004',
                'debit' => '0.00', 'credit' => '45.00', 'balance' => '-5.00',
            ]],
            'aging' => [
                'days_90_plus' => '0', 'days_31_60' => '0', 'days_61_90' => '0', 'days_1_30' => '0',
                'current' => '0', 'total' => '40', 'unspecified' => '40',
            ],
        ];
        $document = ['number' => 'AC-7', 'from_date' => '2026-10-01', 'to_date' => '2026-10-31'];
        $customer = new DocumentData('customer_statement', $locale, ['name' => 'Shop'], ['name' => 'Customer'], $document,
            statement: ['currencies' => ['ILS' => $group]]);
        foreach ([false, true] as $print) {
            $html = app(DocumentRenderer::class)->html($customer, printControls: $print);
            foreach (['sales.statement_type_payment', 'reports.customer_advance', 'purchasing_documents.total_debits', 'purchasing_documents.total_credits'] as $label) {
                $this->assertStringContainsString(__($label, [], $locale), $html);
            }
            $last = 0;
            foreach (['aging_outstanding', 'aging_unspecified', 'aging_current', 'aging_1_30', 'aging_31_60', 'aging_61_90', 'aging_90_plus'] as $label) {
                $position = strpos($html, __('sales.'.$label, [], $locale));
                $this->assertNotFalse($position);
                $this->assertGreaterThan($last, $position);
                $last = $position;
            }
            foreach (['45.00 ILS', '-5.00 ILS', 'dir="ltr">BANK-0004</span>', 'RC-005', '2026-10-31'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
        }

        $group['entries'][0]['type'] = 'purchase';
        $group['entries'][0]['balance'] = $group['closing_balance'] = '85.00';
        $group['aging'] = ['days_31_60' => '85', 'net_payable' => '85'];
        $vendor = app(PurchasingDocumentRenderer::class)->html([
            'type' => 'vendor_statement', 'locale' => $locale, 'with_cost' => true, 'document' => $document,
            'company' => ['name' => 'Shop'], 'vendor' => ['name' => 'Supplier'], 'statement' => ['currencies' => ['ILS' => $group]],
        ], true);
        foreach (['reports.vendor_owes', 'purchasing_documents.purchase', 'purchasing_documents.days_31_60', 'purchasing_documents.net_payable'] as $label) {
            $this->assertStringContainsString(__($label, [], $locale), $vendor);
        }
        $this->assertStringContainsString('85.00 ILS', $vendor);
        $this->assertStringNotContainsString('>purchase<', $vendor);
    }
}

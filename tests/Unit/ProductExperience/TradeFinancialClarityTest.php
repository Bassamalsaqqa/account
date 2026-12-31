<?php

declare(strict_types=1);

namespace Tests\Unit\ProductExperience;

use App\Application\CompanyDataExport\Datasets\ExportDatasetRegistry;
use App\Application\Reporting\Support\CsvCellFormatter;
use App\Domain\Sales\Documents\DocumentData;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class TradeFinancialClarityTest extends TestCase
{
    public function test_payment_account_options_preserve_selection_and_show_the_currency_once(): void
    {
        $this->withViewErrors([]);
        $accounts = [
            (object) ['id' => 1, 'name_ar' => 'الصندوق - ILS', 'name_en' => 'Cash - ILS', 'currency_code' => 'ILS'],
            (object) ['id' => 2, 'name_ar' => 'البنك', 'name_en' => 'Bank', 'currency_code' => 'USD'],
        ];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = Blade::render('<x-payment-money-account id="pay" :accounts="$accounts" :selected="2" label="Account" placeholder="Choose" />', compact('accounts'));
            $this->assertSame(1, substr_count($html, 'ILS'));
            $this->assertSame(1, substr_count($html, 'selected='));
            $this->assertStringContainsString($locale === 'ar' ? 'الصندوق - ILS' : 'Cash - ILS', $html);
            $this->assertMatchesRegularExpression('/<option value="2"[^>]* selected[^>]*>'.($locale === 'ar' ? 'البنك' : 'Bank').' — USD<\/option>/u', $html);
        }
    }

    public function test_payment_badges_have_text_and_an_icon_with_distinct_tones(): void
    {
        foreach (['paid' => 'text-success', 'settled' => 'text-success', 'partially_paid' => 'text-warning', 'unpaid' => '--ij-on-unpaid', 'credit' => 'text-primary'] as $status => $tone) {
            $html = Blade::render('<x-badge :variant="$status">{{ $status }}</x-badge>', compact('status'));
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringContainsString($tone, $html);
            $this->assertSame($status, trim(strip_tags($html)));
        }
    }

    public function test_line_net_exposes_the_allocated_discount_only_when_positive(): void
    {
        $template = '<x-trade-line-amount :discount="$discount" currency="ILS" x-bind:style="previewVisibility"><bdi>98.84</bdi></x-trade-line-amount>';
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = Blade::render($template, ['discount' => '1.160000']);
            foreach (['98.84', '−1.16', 'ILS', __('documents.discount_share'), 'x-bind:style="previewVisibility"'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            foreach ([null, '0.00'] as $discount) {
                $this->assertSame('<bdi>98.84</bdi>', trim(Blade::render($template, compact('discount'))));
            }
        }
    }

    public function test_review_and_print_use_saved_line_amounts_and_only_label_a_discount_when_applied(): void
    {
        $document = ['currency_code' => 'ILS', 'subtotal' => '172.00', 'discount_total' => '2.00', 'tax_total' => '0', 'grand_total' => '170.00'];
        $line = ['item_description' => 'Tea', 'quantity' => '4', 'unit_price' => '25.00', 'discount' => '1.16', 'tax' => '0', 'total' => '98.84'];
        $preview = [
            'invoice' => ['currency_code' => 'ILS', 'exchange_rate' => '1'],
            'totals' => ['subtotal_currency' => '172.00', 'discount_total_currency' => '2.00', 'tax_total_currency' => '0', 'grand_total_currency' => '170.00'],
            'lines' => [$line + ['line_discount' => '1.16', 'line_tax' => '0', 'line_total' => '98.84']],
        ];
        foreach (['en' => 'After discount', 'ar' => 'بعد الخصم'] as $locale => $label) {
            app()->setLocale($locale);
            $data = new DocumentData('sales_invoice', $locale, ['name' => 'Shop'], ['name' => 'Buyer'], $document, [$line]);
            $review = Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview'));
            foreach ([$review, view('pdf.document', compact('data'))->render()] as $html) {
                foreach ([$label, '1.16', '98.84', '172.00', '170.00'] as $text) {
                    $this->assertStringContainsString($text, $html);
                }
            }
        }
        $preview['totals']['discount_total_currency'] = '0';
        $preview['lines'][0]['line_discount'] = '0';
        $this->assertStringNotContainsString(__('documents.after_discount'), Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview')));
    }

    public function test_export_keeps_discount_tax_and_net_as_separate_exact_decimals(): void
    {
        $datasets = array_column(ExportDatasetRegistry::all(), null, 'key');
        foreach (['sales_invoice_lines', 'purchase_lines'] as $key) {
            $types = array_column($datasets[$key]['columns'], 'type', 'key');
            foreach (['line_subtotal' => '100.000000', 'line_discount' => '1.160000', 'line_tax' => '0.005000', 'line_total' => '98.845000'] as $field => $value) {
                $this->assertSame('decimal', $types[$field]);
                $this->assertSame($value, CsvCellFormatter::decimal($value));
            }
        }
    }

    public function test_partial_settlement_reviews_keep_the_server_balance(): void
    {
        $payment = [
            'mode' => 'partial', 'payment_method' => 'cash', 'payment_currency' => 'ILS',
            'account_name_en' => 'Cash', 'account_name_ar' => 'الصندوق', 'unallocated_payment_amount' => '0',
        ];
        $sale = view('livewire.partials.immediate-sale-review', ['review' => $payment + [
            'invoice_currency' => 'ILS', 'received_amount' => '100', 'invoice_amount' => '100', 'outstanding_invoice_amount' => '70',
        ]])->render();
        $purchase = view('livewire.partials.immediate-purchase-review', ['review' => $payment + [
            'purchase_currency' => 'ILS', 'paid_amount' => '100', 'purchase_amount' => '100', 'outstanding_purchase_amount' => '25.30',
        ]])->render();
        $this->assertStringContainsString('70.00 ILS', $sale);
        $this->assertStringContainsString('25.30 ILS', $purchase);
    }

    public function test_purchase_print_keeps_tax_and_discount_inside_cost_visibility(): void
    {
        $data = [
            'locale' => 'en', 'with_cost' => true, 'type' => 'purchase', 'statement' => null,
            'document' => ['currency_code' => 'ILS', 'discount_total' => '2.00', 'grand_total' => '125.30'],
            'lines' => [['item_description' => 'Tea', 'sku' => 'T', 'quantity' => '4', 'unit_cost' => '25.00', 'discount' => '1.16', 'tax' => '0.005', 'total' => '98.845']],
        ];
        $visible = view('pdf.purchasing-document', compact('data'))->render();
        $data['with_cost'] = false;
        $restricted = view('pdf.purchasing-document', compact('data'))->render();
        foreach ([__('documents.after_discount'), '1.16', '0.005', '98.845', '125.30'] as $text) {
            $this->assertStringContainsString($text, $visible);
            $this->assertStringNotContainsString($text, $restricted);
        }
    }
}

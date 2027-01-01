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
            foreach ([__('commands.unit'), __('commands.quantity'), __('commands.unit_price'), $label] as $caption) {
                $this->assertStringContainsString('aria-hidden="true">'.e($caption).'</span>', $review);
            }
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

    public function test_sales_review_pairs_signed_amounts_and_prioritizes_the_server_settlement(): void
    {
        $preview = [
            'invoice' => ['currency_code' => 'ILS', 'exchange_rate' => '1.0000000000', 'due_date' => '2027-01-05'],
            'totals' => ['subtotal_currency' => '172', 'discount_total_currency' => '2', 'tax_total_currency' => '0.005', 'grand_total_currency' => '170.005'],
            'settlement' => [
                'payment_method' => 'cash', 'account_name_en' => 'Cash', 'account_name_ar' => 'الصندوق',
                'payment_currency' => 'USD', 'invoice_currency' => 'ILS', 'received_amount' => '25',
                'invoice_amount' => '100', 'outstanding_invoice_amount' => '70.005', 'unallocated_payment_amount' => '0',
            ],
            'confirmation_token' => 'test',
        ];
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview'));
            $this->assertStringContainsString(__('fin1.atomic_help'), $html);
            $this->assertStringNotContainsString(__('fin1.check_receipt_help'), $html);
            $fx = $preview;
            $fx['base_currency'] = 'ILS';
            $fx['settlement']['exchange_rate'] = '4.0000000001';
            $fx['settlement']['received_amount'] = '35';
            $fx['settlement']['payment_currency_amount'] = '25';
            $fx['settlement']['unallocated_payment_amount'] = '10';
            $fxHtml = Blade::render('<x-sales-command-preview :preview="$fx" />', compact('fx'));
            foreach (['35.00 USD', '25.00 USD', '10.00 USD', '4.0000000001', __('fin1.customer_credit'), '70.005 ILS'] as $expected) {
                $this->assertStringContainsString($expected, $fxHtml);
            }
            $this->assertStringNotContainsString(__('fin1.return_change'), $fxHtml);
            $check = $preview;
            $check['settlement']['payment_method'] = 'check';
            $checkHtml = Blade::render('<x-sales-command-preview :preview="$check" />', compact('check'));
            $this->assertStringContainsString(__('fin1.atomic_help'), $checkHtml);
            $this->assertStringContainsString(__('fin1.check_receipt_help'), $checkHtml);
            foreach (['discount_total' => '-2.00', 'tax_total' => '+0.005'] as $key => $amount) {
                $label = preg_quote(__('commands.'.$key), '~');
                $value = preg_quote($amount, '~');
                $this->assertMatchesRegularExpression('~<dt[^>]*>'.$label.'</dt>\s*<dd[^>]*><bdi dir="ltr"[^>]*>'.$value.'</bdi>~', $html);
            }
            $this->assertStringNotContainsString('max-lg:[@media(min-height:36rem)]:sticky', $html);
            $summary = strstr($html, __('commands.lines_summary'), true);
            $this->assertIsString($summary);
            $this->assertStringNotContainsString(__('commands.exchange_rate'), $summary);
            foreach (['2027-01-05', '170.005 ILS', '25.00 USD', '70.005 ILS'] as $text) {
                $this->assertStringContainsString($text, $summary);
            }
            foreach (['1.0000000000', '100.00 ILS', __('fin1.atomic_help'), 'wire:click="confirmPost"', 'wire:click="cancelPreview"'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
        }

        $preview['settlement']['payment_currency'] = 'ILS';
        $preview['settlement']['received_amount'] = '100';
        $clean = Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview'));
        $this->assertStringContainsString('max-lg:[@media(min-height:36rem)]:sticky', $clean);

        foreach ([$preview['settlement'], null] as $settlement) {
            $foreign = $preview;
            $foreign['invoice']['exchange_rate'] = '1.0000000001';
            $foreign['settlement'] = $settlement;
            $review = Blade::render('<x-sales-command-preview :preview="$foreign" />', compact('foreign'));
            $this->assertStringContainsString('1.0000000001', $review);
            $this->assertStringNotContainsString('max-lg:[@media(min-height:36rem)]:sticky', $review);
        }

        $preview['warnings'] = ['credit_limit_exceeded'];
        $warned = Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview'));
        $this->assertStringContainsString(__('commands.code_credit_limit_exceeded'), $warned);
        $this->assertStringNotContainsString('max-lg:[@media(min-height:36rem)]:sticky', $warned);

        $preview['blockers'] = ['insufficient_stock'];
        $blocked = Blade::render('<x-sales-command-preview :preview="$preview" />', compact('preview'));
        $this->assertStringContainsString(__('commands.code_insufficient_stock'), $blocked);
        $this->assertStringNotContainsString('wire:click="confirmPost"', $blocked);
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

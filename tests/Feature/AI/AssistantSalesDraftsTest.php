<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\UpdateQuotationAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\SalesDrafts;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\PostingBatch;
use App\Models\ProductBarcode;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\TaxRate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantSalesDraftsTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private const LINE = ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_price' => null, 'tax_code' => null];

    private const FORM = ['customer' => 'Al Nada Books', 'document_locale' => 'en', 'lines' => [self::LINE]];

    private function identity(): AssistantIdentity
    {
        $this->assistantSaleFixture();
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());

        return AssistantIdentity::http(request());
    }

    public function test_preparation_uses_line_rounding_and_never_numbers_or_posts(): void
    {
        $who = $this->identity();
        $effects = fn () => [Quotation::count(), SalesInvoice::count(), StockMovement::count(), PostingBatch::count(),
            DocumentSequence::orderBy('id')->pluck('next_number')->all()];
        $before = $effects();
        foreach (['inclusive', 'exclusive'] as $mode) {
            TaxRate::create(['company_id' => $this->company->id, 'code' => $mode, 'name_ar' => $mode,
                'calculation' => $mode, 'active' => true, 'rate' => '16']);
        }
        $form = ['lines' => [
            ['tax_code' => 'inclusive', 'unit_code' => 'test-ream'] + self::LINE,
            ['tax_code' => 'exclusive', 'unit_price' => '1.02'] + self::LINE,
        ]] + self::FORM;
        foreach (['sale.draft' => ['warehouse' => $this->warehouse->code, 'due_date' => null],
            'quotation.draft' => ['expiry_date' => null]] as $action => $extra) {
            $terms = app(SalesDrafts::class)->prepare($who, $action, $form + $extra)['terms'];
            self::assertSame('52.04', $terms['subtotal']);
            self::assertSame('6.90', $terms['lines'][0]['tax_amount']);
            self::assertSame('7.23', $terms['tax_amount']);
            self::assertSame('52.37', $terms['total']);
            self::assertSame(['catalogue', 'manual'], array_column($terms['lines'], 'basis'));
            self::assertSame($action === 'sale.draft' ? $this->warehouse->public_id : null, $terms['warehouse']['id'] ?? null);
            self::assertSame($before, $effects());
        }
    }

    public function test_ordinary_drafts_match_review_until_edited_and_recovery_only_needs_current_views(): void
    {
        $who = $this->identity();
        $service = app(SalesDrafts::class);
        $form = ['customer' => ' Al Nada Books ', 'lines' => [['quantity' => '2.000'] + self::LINE]] + self::FORM;
        $sale = $service->prepare($who, 'sale.draft', $form + ['warehouse' => null, 'due_date' => null]);
        self::assertSame('Al Nada Books', $sale['terms']['form']['customer']);
        self::assertSame('2.000', $sale['terms']['form']['lines'][0]['quantity']);
        $invoice = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, $sale['private']['data']);
        self::assertNull($invoice->invoice_number);
        $saved = ['id' => $invoice->public_id, 'number' => null];
        self::assertSame('draft', $service->lifecycle($who, 'sale.draft', $sale['terms'], $saved, SalesDrafts::receiptEvidence($sale)));
        self::assertSame('unverified', $service->lifecycle($who, 'sale.draft', $sale['terms'], $saved, []));

        $quote = $service->prepare($who, 'quotation.draft', $form + ['expiry_date' => null]);
        $document = app(CreateQuotationAction::class)->execute($this->company, $this->owner, $quote['private']['data']);
        $record = ['id' => $document->public_id, 'number' => $document->quotation_number];
        self::assertNotEmpty($record['number']);
        $status = fn () => $service->lifecycle($who, 'quotation.draft', $quote['terms'], $record, SalesDrafts::receiptEvidence($quote));
        self::assertSame('draft', $status());
        app(UpdateQuotationAction::class)->execute($document, $this->owner, ['notes' => 'Revised']);
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('ai.sales.use');
        self::assertSame('changed', $status());
        $role->revokePermissionTo('sales.quote.view');
        $this->expectException(AuthorizationException::class);
        $status();
    }

    public function test_discovery_requires_each_document_grant_and_does_not_require_post_or_send(): void
    {
        $who = $this->identity();
        $service = app(SalesDrafts::class);
        foreach (['sale.draft' => 'sales.invoice', 'quotation.draft' => 'sales.quote'] as $action => $prefix) {
            $view = ['customers.view', $prefix.'.view'];
            $work = [...$view, 'ai.assistant.use', 'ai.sales.use', $prefix.'.create'];
            self::assertSame([$action], $service->available($who, $view, true));
            self::assertSame([$action], $service->available($who, $work));
            foreach ($work as $grant) {
                self::assertSame([], $service->available($who, array_values(array_diff($work, [$grant]))));
            }
        }
    }

    public function test_manual_price_needs_current_grant_even_for_quotation(): void
    {
        $who = $this->identity();
        $service = app(SalesDrafts::class);
        $form = self::FORM + ['expiry_date' => null];
        $form['lines'][0]['unit_price'] = '24.99';
        self::assertSame('49.98', $service->prepare($who, 'quotation.draft', $form)['terms']['total']);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.change_price');
        self::assertSame('50.00', $service->prepare($who, 'quotation.draft', self::FORM + ['expiry_date' => null])['terms']['total']);
        $this->expectException(AuthorizationException::class);
        $service->prepare($who, 'quotation.draft', $form);
    }

    public function test_exact_barcode_and_dependency_changes_even_when_display_price_is_unchanged(): void
    {
        $who = $this->identity();
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $this->products[0]->id,
            'unit_id' => $this->products[0]->base_unit_id, 'barcode' => '00123']);
        $form = ['customer' => 'الندى', 'document_locale' => 'ar', 'lines' => [['product' => '00123'] + self::LINE],
            'warehouse' => null, 'due_date' => null];
        $prepare = fn () => app(SalesDrafts::class)->prepare($who, 'sale.draft', $form);
        $first = $prepare();
        self::assertSame($first, $prepare());
        self::assertSame('ورق A4', $first['terms']['lines'][0]['product']['label']);
        $this->customer->update(['phone' => '0590000000']);
        $second = $prepare();
        self::assertSame($first['terms'], $second['terms']);
        self::assertNotSame($first['private'], $second['private']);
        $form['lines'][0]['product'] = '123';
        $this->expectException(InvalidArgumentException::class);
        app(SalesDrafts::class)->prepare($who, 'sale.draft', $form);
    }

    public function test_ambiguous_customer_and_product_and_malformed_forms_fail_closed(): void
    {
        $who = $this->identity();
        $this->products[1]->update(['name_en' => 'ST-301']);
        $form = self::FORM + ['expiry_date' => null];
        $valid = ['lines' => [['product' => 'ST-303'] + self::LINE]] + $form;
        foreach ([$form, $valid + ['warehouse' => null], ['expiry_date' => '2030-02-30'] + $valid,
            ['lines' => array_fill(0, 13, $valid['lines'][0])] + $valid,
            ...array_map(fn ($change) => ['lines' => [$change + $valid['lines'][0]]] + $valid, [
                ['quantity' => '0'], ['quantity' => '02'], ['quantity' => '1.5'], ['quantity' => 2], ['unit_price' => '2.1'],
                ['tax_code' => 'missing'], ['product_id' => 1], ['unit_code' => 'test-ream'],
            ])] as $bad) {
            try {
                app(SalesDrafts::class)->prepare($who, 'quotation.draft', $bad);
                self::fail('Unexpectedly accepted invalid draft.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        Customer::create(['company_id' => $this->company->id, 'name_ar' => 'متجر', 'name_en' => 'Al Nada Books',
            'created_by' => $this->owner->id]);
        $this->expectException(InvalidArgumentException::class);
        app(SalesDrafts::class)->prepare($who, 'quotation.draft', $valid);
    }
}

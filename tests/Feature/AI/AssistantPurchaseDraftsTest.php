<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\VoidPurchaseAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\PurchaseDraftForm;
use App\Application\AI\Records\PurchaseDraftMatch;
use App\Application\AI\Records\PurchaseDrafts;
use App\Models\DocumentSequence;
use App\Models\PostingBatch;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Vendor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantPurchaseDraftsTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private const LINE = ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null];

    private const FORM = ['vendor' => 'Paper', 'vendor_invoice_number' => '00023', 'warehouse' => null,
        'document_locale' => 'en', 'due_date' => null, 'lines' => [self::LINE]];

    private function identity(): AssistantIdentity
    {
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.workflows_enabled' => true, 'assistant_platform.records_enabled' => true,
            'assistant_platform.purchases_enabled' => true]);
        Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper', 'name_ar' => 'الورق',
            'status' => 'active', 'created_by' => $this->owner->id]);
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());

        return AssistantIdentity::http(request());
    }

    public function test_form_requires_exact_strings_and_excludes_effects(): void
    {
        self::assertSame('00023', PurchaseDraftForm::normalize(self::FORM)['vendor_invoice_number']);
        $invalid = [['vendor_invoice_number' => ' 00023 '], ['vendor_invoice_number' => "00023\u{00a0}"],
            ['payment' => '1.00'], ['vendor_invoice_number' => '0'], ['vendor_invoice_number' => 23],
            ['vendor_invoice_number' => "a\nb"], ['due_date' => '2026-02-29'], ['due_date' => '2025-01-01'],
            ['lines' => array_fill(0, 13, self::LINE)]];
        foreach ([['lots' => []], ['discount_value' => '0'], ['unit_cost' => null], ['unit_cost' => '00.00'],
            ['unit_cost' => '1.001'], ['unit_cost' => 1], ['quantity' => '0'], ['quantity' => '1.0000001']] as $line) {
            $invalid[] = ['lines' => [$line + self::LINE]];
        }
        foreach ($invalid as $changes) {
            try {
                PurchaseDraftForm::normalize($changes + self::FORM, '2026-01-01');
                self::fail('Invalid purchase form accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_review_matches_saved_economics_without_receiving_or_numbering(): void
    {
        $who = $this->identity();
        $service = app(PurchaseDrafts::class);
        $effects = fn () => [StockMovement::count(), PostingBatch::count(), DocumentSequence::orderBy('id')->pluck('next_number')->all()];
        $before = $effects();
        foreach (['inclusive', 'exclusive'] as $mode) {
            TaxRate::create(['company_id' => $this->company->id, 'code' => $mode, 'name_ar' => $mode,
                'calculation' => $mode, 'active' => true, 'rate' => '16']);
        }
        $form = ['lines' => [['tax_code' => 'inclusive', 'unit_cost' => '25.00'] + self::LINE,
            ['product' => 'ST-302', 'tax_code' => 'exclusive'] + self::LINE,
            ['product' => 'ST-303', 'unit_cost' => '0.00'] + self::LINE]] + self::FORM;
        $quote = $service->prepare($who, 'purchase.draft', $form);
        self::assertSame('52.04', $quote['terms']['subtotal']);
        self::assertSame('7.23', $quote['terms']['tax_amount']);
        self::assertSame('52.37', $quote['terms']['total']);
        self::assertSame(0, Purchase::count());
        $purchase = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, $quote['private']['data']);
        self::assertNull($purchase->purchase_number);
        self::assertSame('00023', $purchase->vendor_invoice_number);
        self::assertSame($before, $effects());
        self::assertFalse($purchase->paymentAllocations()->exists());
        $record = ['id' => $purchase->public_id, 'number' => null];
        $evidence = PurchaseDrafts::receiptEvidence($quote);
        $status = fn () => $service->lifecycle($who, 'purchase.draft', $quote['terms'], $record, $evidence);
        self::assertSame('draft', $status());
        self::assertSame('unverified', $service->lifecycle($who, 'purchase.draft', $quote['terms'], $record, []));
        $this->owner->roles()->firstOrFail()->revokePermissionTo('ai.purchases.use');
        config(['assistant_platform.purchases_enabled' => false]);
        TaxRate::where('code', 'inclusive')->update(['rate' => '12']);
        self::assertSame('draft', $status());
        $purchase->lines()->where('line_number', 1)->update(['line_total_base' => '50.000001']);
        self::assertSame('changed', $status());
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->expectException(AuthorizationException::class);
        $status();
    }

    public function test_existing_draft_blocks_the_same_supplier_reference(): void
    {
        $who = $this->identity();
        $prepare = fn () => app(PurchaseDrafts::class)->prepare($who, 'purchase.draft', self::FORM);
        app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, $prepare()['private']['data']);
        $this->expectException(InvalidArgumentException::class);
        $prepare();
    }

    public function test_voided_purchase_allows_a_replacement_draft_with_the_same_supplier_reference(): void
    {
        $who = $this->identity();
        $drafts = app(PurchaseDrafts::class);
        $quote = $drafts->prepare($who, 'purchase.draft', self::FORM);
        $draft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, $quote['private']['data']);
        $posted = app(PostPurchaseAction::class)->execute($draft, $this->owner);
        $void = app(VoidPurchaseAction::class)->execute($posted, $this->owner, 'Supplier corrected the cost');
        self::assertSame(Purchase::STATUS_VOID, $void->status);

        $corrected = ['lines' => [['unit_cost' => '1.05'] + self::LINE]] + self::FORM;
        $replacement = $drafts->prepare($who, 'purchase.draft', $corrected);
        self::assertSame('00023', $replacement['terms']['form']['vendor_invoice_number']);
        self::assertSame('2.10', $replacement['terms']['total']);
        self::assertSame(1, Purchase::count());
    }

    public function test_repeated_mapping_and_fractional_whole_units_fail_closed(): void
    {
        $who = $this->identity();
        $service = app(PurchaseDrafts::class);
        foreach ([[self::LINE, ['product' => 'ورق A4', 'unit_code' => 'test-ream'] + self::LINE],
            [['quantity' => '0.5'] + self::LINE], [['unit_code' => 'test-box'] + self::LINE]] as $lines) {
            try {
                $service->prepare($who, 'purchase.draft', ['lines' => $lines] + self::FORM);
                self::fail('Invalid product selection accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(0, Purchase::count());
    }

    public function test_revision_can_reorder_lines_but_cannot_change_private_vendor_identity(): void
    {
        $who = $this->identity();
        $service = app(PurchaseDrafts::class);
        $lines = [self::LINE, ['product' => 'ST-302'] + self::LINE];
        $before = $service->prepare($who, 'purchase.draft', ['lines' => $lines] + self::FORM);
        $form = ['lines' => array_reverse($lines)] + self::FORM;
        $after = $service->prepare($who, 'purchase.draft', $form);
        PurchaseDraftMatch::checkSelections($before, $after);
        Vendor::where('name_en', 'Paper')->update(['phone' => '0590000000']);
        $changed = $service->prepare($who, 'purchase.draft', $form);
        self::assertSame($after['terms'], $changed['terms']);
        $this->expectException(AssistantFault::class);
        PurchaseDraftMatch::checkSelections($before, $changed);
    }

    public function test_purchase_default_is_distinct_from_sale_and_barcode_must_agree(): void
    {
        $who = $this->identity();
        $product = $this->products[0];
        ProductUnit::where('product_id', $product->id)->update(['is_default_purchase' => false]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
            'unit_id' => $this->products[2]->base_unit_id, 'is_default_purchase' => true, 'conversion_to_base' => '10']);
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $product->id,
            'unit_id' => $product->base_unit_id, 'barcode' => '00123']);
        $service = app(PurchaseDrafts::class);
        $quote = $service->prepare($who, 'purchase.draft', self::FORM);
        self::assertSame('box', $quote['terms']['lines'][0]['unit']['label']);
        $this->expectException(InvalidArgumentException::class);
        $service->prepare($who, 'purchase.draft', ['lines' => [['product' => '00123'] + self::LINE]] + self::FORM);
    }

    public function test_stale_tax_rejected_even_when_total_is_unchanged(): void
    {
        $who = $this->identity();
        $tax = TaxRate::create(['company_id' => $this->company->id, 'code' => 'T', 'name_ar' => 'T',
            'calculation' => 'exclusive', 'active' => true, 'rate' => '16']);
        $form = ['lines' => [['tax_code' => 'T', 'unit_cost' => '0.00'] + self::LINE]] + self::FORM;
        $prepare = fn () => app(PurchaseDrafts::class)->prepare($who, 'purchase.draft', $form);
        $old = $prepare();
        $tax->update(['rate' => '15']);
        $new = $prepare();
        self::assertSame($old['terms']['total'], $new['terms']['total']);
        $this->expectException(AssistantFault::class);
        PurchaseDraftMatch::checkSelections($old, $new);
    }

    public function test_preparation_requires_current_cost_access_and_all_work_grants(): void
    {
        $who = $this->identity();
        $service = app(PurchaseDrafts::class);
        $view = ['purchasing.purchase.view', 'purchasing.cost.view', 'vendors.view'];
        $work = [...$view, 'ai.assistant.use', 'ai.purchases.use', 'purchasing.purchase.create'];
        self::assertSame(['purchase.draft'], $service->available($who, $view, true));
        self::assertSame(['purchase.draft'], $service->available($who, $work));
        foreach ($work as $grant) {
            self::assertSame([], $service->available($who, array_values(array_diff($work, [$grant]))));
        }
        config(['assistant_platform.purchases_enabled' => false]);
        self::assertSame([], $service->available($who, $work));
        config(['assistant_platform.purchases_enabled' => true]);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->expectException(AuthorizationException::class);
        $service->prepare($who, 'purchase.draft', self::FORM);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Livewire\Pages\Purchasing\PurchaseReturnDetail;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Livewire\Pages\Purchasing\PurchaseReturnIndex;
use App\Livewire\Pages\Sales\ReturnDetail;
use App\Livewire\Pages\Sales\ReturnForm;
use App\Livewire\Pages\Sales\ReturnIndex;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\LedgerAccount;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Unit;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class ReturnWorkflowTest extends Phase5ETestCase
{
    /** @return array<string, array{bool}> */
    public static function returnKinds(): array
    {
        return ['sale' => [true], 'purchase' => [false]];
    }

    #[DataProvider('returnKinds')]
    public function test_original_snapshot_replay_posts_one_partial_return_and_one_set_of_effects(bool $sale): void
    {
        $source = $sale ? $this->invoice() : $this->createAndPostPurchase();
        $this->assertSame('100.000000', $source->grand_total_currency);
        $this->assertSame('ILS', $source->currency_code);
        $this->assertSame($sale ? '5.000000' : '10.000000', $source->lines()->sole()->quantity);
        $form = $sale ? Livewire::test(ReturnForm::class, ['invoice_id' => $source->id])
            : Livewire::test(PurchaseReturnForm::class, ['publicId' => $source->public_id]);
        $form->set('lines.0.return_quantity', '1');
        $snapshot = $form->snapshot;
        $confirm = $sale ? ['save', true] : ['saveAndConfirm'];
        $form->call(...$confirm)->assertHasNoErrors();
        $return = $sale ? SalesReturn::sole() : PurchaseReturn::sole();
        $destination = route($sale ? 'returns.show' : 'purchase-returns.show', $return->public_id);
        $form->assertRedirect($destination);
        $this->assertTrue($return->isPosted());
        $this->assertNotNull($return->return_number);
        $this->assertNotNull($return->posting_batch_id);
        $this->assertSame('1.000000', $return->lines()->sole()->quantity);
        $this->assertSame($sale ? '20.000000' : '10.000000', $return->grand_total_currency);
        $this->assertSame($sale ? '80.000000' : '90.000000', (string) $source->calculateOutstanding());
        $account = LedgerAccount::where('company_id', $this->company->id)
            ->where('system_key', $sale ? 'accounts_receivable' : 'accounts_payable')->sole();
        $entry = $return->postingBatch->lines()->where('ledger_account_id', $account->id)->sole();
        $this->assertSame($sale ? '20.000000' : '10.000000', $sale ? $entry->credit_base : $entry->debit_base);
        $journal = $return->postingBatch->lines();
        $this->assertSame($sale ? '30.000000' : '10.000000', $journal->sum('debit_base'));
        $this->assertSame($journal->sum('debit_base'), $journal->sum('credit_base'));
        $this->assertSame($sale ? '6.000000' : '9.000000', InventoryBalance::where('product_id', $this->product->id)->sole()->quantity_base);
        $this->assertDatabaseCount('posting_batches', $sale ? 3 : 2);
        $this->assertDatabaseCount('stock_movements', $sale ? 3 : 2);
        $this->assertSame($sale ? '1.000000' : '-1.000000', DB::table('stock_movements')->latest('id')->value('quantity_delta_base'));
        $effects = $this->returnEffects();

        // Repeat the same confirmation after a lost response.
        $form->snapshot = $snapshot;
        $form->call(...$confirm)->assertHasNoErrors();
        $this->assertDatabaseCount($return->getTable(), 1);
        $this->assertSame($effects, $this->returnEffects());
        $form->assertRedirect($destination);
    }

    #[DataProvider('returnKinds')]
    public function test_changed_replay_is_rejected_but_a_new_form_can_return_another_unit(bool $sale): void
    {
        $source = $sale ? $this->invoice() : $this->createAndPostPurchase();
        $newForm = fn () => $sale ? Livewire::test(ReturnForm::class, ['invoice_id' => $source->id])
            : Livewire::test(PurchaseReturnForm::class, ['publicId' => $source->public_id]);
        $form = $newForm()->set('lines.0.return_quantity', '1');
        $snapshot = $form->snapshot;
        $confirm = $sale ? ['save', true] : ['saveAndConfirm'];
        $form->call(...$confirm)->assertHasNoErrors();
        $effects = $this->returnEffects();
        $form->snapshot = $snapshot;
        $form->set('lines.0.return_quantity', '2')->call(...$confirm)
            ->assertHasErrors($sale ? 'lines' : 'save')->assertSee(__('platform.retry_changed'));
        $this->assertSame($effects, $this->returnEffects());
        $form->snapshot = $snapshot;
        $form->call(...($sale ? ['save', false] : ['saveDraft']))->assertHasErrors($sale ? 'lines' : 'save');
        $this->assertSame($effects, $this->returnEffects());

        $remaining = $sale ? 'lines.0.max_returnable' : 'lines.0.remaining_quantity';
        $newForm()->assertSet($remaining, $sale ? '4.000000' : '9.000000')
            ->set('lines.0.return_quantity', '1')->call(...$confirm)->assertHasNoErrors();
        $returns = ($sale ? SalesReturn::query() : PurchaseReturn::query())->where('status', 'posted')->get();
        $this->assertCount(2, $returns);
        $this->assertCount(2, $returns->pluck('return_number')->unique());
        $this->assertCount(2, $returns->pluck('posting_batch_id')->unique());
        $this->assertSame(array_fill(0, 2, $sale ? '20.000000' : '10.000000'), $returns->pluck('grand_total_currency')->all());
        $newForm()->assertSet($remaining, $sale ? '3.000000' : '8.000000');
        $this->assertSame($sale ? '7.000000' : '8.000000', InventoryBalance::where('product_id', $this->product->id)->sole()->quantity_base);
        $this->assertDatabaseCount('stock_movements', $sale ? 4 : 3);
        $this->assertDatabaseCount('posting_batches', $sale ? 4 : 3);
        $this->assertSame($sale ? '60.000000' : '80.000000', (string) $source->calculateOutstanding());

        $this->assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        $this->assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
    }

    #[DataProvider('returnKinds')]
    public function test_replay_recovers_the_posted_result_even_when_remaining_quantity_has_fallen_below_the_request(bool $sale): void
    {
        $form = $this->partialReturnForm($sale)->set('lines.0.return_quantity', $sale ? '4' : '8');
        $snapshot = $form->snapshot;
        $confirm = $sale ? ['save', true] : ['saveAndConfirm'];
        $form->call(...$confirm)->assertHasNoErrors();
        $effects = $this->returnEffects();
        $return = $sale ? SalesReturn::sole() : PurchaseReturn::sole();
        $form->snapshot = $snapshot;
        $form->call(...$confirm)->assertHasNoErrors()
            ->assertRedirect(route($sale ? 'returns.show' : 'purchase-returns.show', $return->public_id));
        $this->assertSame($effects, $this->returnEffects());
    }

    #[DataProvider('returnKinds')]
    public function test_old_create_and_edit_snapshots_cannot_overwrite_or_post_a_later_edit(bool $sale): void
    {
        $form = $this->partialReturnForm($sale);
        $original = $form->snapshot;
        $save = $sale ? ['save', false] : ['saveDraft'];
        $confirm = $sale ? ['save', true] : ['saveAndConfirm'];
        $form->call(...$save)->assertHasNoErrors();
        $return = $sale ? SalesReturn::sole() : PurchaseReturn::sole();
        $effects = $this->returnEffects();
        $form->snapshot = $original;
        $form->call(...$save)->assertHasNoErrors();
        $this->assertSame($effects, $this->returnEffects());

        $edit = fn () => Livewire::test($sale ? ReturnForm::class : PurchaseReturnForm::class, ['publicId' => $return->public_id]);
        $stale = $edit();
        $edit()->set('lines.0.return_quantity', '2')->call(...$save)->assertHasNoErrors();
        $effects = $this->returnEffects();
        $form->snapshot = $original;
        $form->call(...$confirm)->assertHasErrors($sale ? 'lines' : 'save');
        $stale->call(...$confirm)->assertHasErrors($sale ? 'lines' : 'save');
        $this->assertSame($effects, $this->returnEffects());
        $this->assertTrue($return->refresh()->isDraft());
        $this->assertSame('2.000000', $return->lines()->sole()->quantity);
    }

    #[DataProvider('returnKinds')]
    public function test_confirming_the_same_saved_partial_return_twice_recovers_the_original_posting(bool $sale): void
    {
        $this->partialReturnForm($sale)->assertSeeHtml('id="document-back"')
            ->assertSee(__('workflow.discard_draft_impact'))
            ->call(...($sale ? ['save', false] : ['saveDraft']))->assertHasNoErrors();
        $return = $sale ? SalesReturn::sole() : PurchaseReturn::sole();
        $edit = Livewire::test($sale ? ReturnForm::class : PurchaseReturnForm::class, ['publicId' => $return->public_id]);
        $edit->assertSeeHtml('id="document-back"')->assertSeeHtml('data-discard-edits')
            ->assertSee(__('workflow.discard_changes_impact'));
        $snapshot = $edit->snapshot;
        $confirm = $sale ? ['save', true] : ['saveAndConfirm'];
        $edit->call(...$confirm)->assertHasNoErrors();
        $this->assertTrue($return->refresh()->isPosted());
        $effects = $this->returnEffects();
        $edit->snapshot = $snapshot;
        $edit->call(...$confirm)->assertHasNoErrors()
            ->assertRedirect(route($sale ? 'returns.show' : 'purchase-returns.show', $return->public_id));
        $this->assertSame($effects, $this->returnEffects());
    }

    /** @return Testable<ReturnForm|PurchaseReturnForm> */
    private function partialReturnForm(bool $sale): Testable
    {
        $form = $sale ? Livewire::test(ReturnForm::class, ['invoice_id' => $this->invoice()->id])
            : Livewire::test(PurchaseReturnForm::class, ['publicId' => $this->createAndPostPurchase()->public_id]);

        return $form->set('lines.0.return_quantity', '1');
    }

    /** @return array<string, string> */
    private function returnEffects(): array
    {
        return collect(['sales_returns', 'sales_return_lines', 'purchase_returns', 'purchase_return_lines',
            'purchase_return_allocations', 'inventory_balances', 'posting_batches', 'posting_lines', 'stock_movements', 'command_receipts', 'document_sequences'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }

    public function test_sales_draft_reopens_with_saved_totals_and_one_prior_return_sum(): void
    {
        $this->partialReturnForm(true)->call('save', false)->assertHasNoErrors();
        $draft = SalesReturn::sole();

        DB::enableQueryLog();
        try {
            $offset = count(DB::getQueryLog());
            $form = Livewire::test(ReturnForm::class, ['publicId' => $draft->public_id]);
            $queries = array_slice(DB::getQueryLog(), $offset);
        } finally {
            DB::disableQueryLog();
        }

        $form->assertHasNoErrors()
            ->assertSet('lines.0.return_quantity', '1.000000')
            ->assertSet('returnTotal', '20.000000')
            ->assertSet('postReturnTotal', '80.000000');
        $this->assertCount(1, array_filter($queries, static fn (array $query): bool => str_contains(strtolower(str_replace('`', '', $query['query'])), 'sum(grand_total_currency) as aggregate from sales_returns')
        ));
    }

    public function test_sales_return_source_changes_only_on_a_deliberate_selection(): void
    {
        $invoice = $this->invoice();
        $form = Livewire::test(ReturnForm::class)
            ->assertDontSeeHtml('wire:model.live="sales_invoice_id"')
            ->call('selectSource', (string) $invoice->id)->assertHasNoErrors()
            ->assertSet('sales_invoice_id', $invoice->id)
            ->set('lines.0.return_quantity', '2')
            ->call('$refresh')
            ->assertSet('lines.0.return_quantity', '2')
            ->call('selectSource', (string) $invoice->id)
            ->assertSet('lines.0.return_quantity', '2')
            ->call('selectSource', '')
            ->assertSet('sales_invoice_id', null)->assertSet('lines', []);
        $form->call('selectSource', '0')->assertHasErrors('sales_invoice_id')
            ->assertSet('lines', []);
        $this->assertSame(0, SalesReturn::count());
    }

    public function test_stale_sale_keeps_input_refreshes_limits_and_retries_on_the_same_invoice(): void
    {
        $invoice = $this->invoice();
        $form = Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->assertSeeHtml('href="'.route('invoices.show', $invoice->public_id).'"')
            ->set('reason', 'Wrong size')
            ->set('lines.0.return_quantity', '4');

        $this->salesReturn($invoice, '3');
        $form->call('save', true)
            ->assertHasErrors('lines.0.return_quantity')
            ->assertSeeHtml('aria-describedby="sales-return-quantity-0-error"')
            ->assertSeeHtml('data-form-attention')
            ->assertSet('reason', 'Wrong size')
            ->assertSet('lines.0.return_quantity', '4')
            ->assertSet('lines.0.max_returnable', '2.000000')
            ->assertSet('lines.0.already_returned_quantity', '3.000000')
            ->assertSet('returnTotal', null)
            ->call('returnFullRemaining', 0)
            ->assertHasNoErrors()
            ->assertSet('returnTotal', '40.000000')
            ->call('save', false)->assertHasNoErrors();

        $draft = SalesReturn::where('sales_invoice_id', $invoice->id)->where('status', 'draft')->sole();
        $this->assertSame('2.000000', $draft->lines()->sole()->quantity);
        Livewire::test(ReturnForm::class, ['publicId' => $draft->public_id])
            ->assertDontSeeHtml('<select id="sales-return-invoice"')
            ->assertSeeHtml('id="sales-return-invoice"')
            ->assertSee($invoice->invoice_number)->assertSee('2026-11-01')
            ->assertSee(__('sales.invoice_total'))->assertSee('100.00 ILS')
            ->assertSeeHtml('href="'.route('returns.show', $draft->public_id).'"');
    }

    public function test_exhausted_sale_line_stays_visible_on_an_older_draft(): void
    {
        $invoice = $this->invoice();
        Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->set('lines.0.return_quantity', '2')->call('save', false)->assertHasNoErrors();
        $draft = SalesReturn::where('sales_invoice_id', $invoice->id)->sole();
        $this->salesReturn($invoice, '5');

        Livewire::test(ReturnForm::class, ['publicId' => $draft->public_id])
            ->assertSet('lines.0.return_quantity', '2.000000')
            ->assertSet('lines.0.max_returnable', '0.000000')
            ->assertHasErrors('lines.0.return_quantity')
            ->call('save', true)->assertHasErrors('lines.0.return_quantity');
        $this->assertTrue($draft->refresh()->isDraft());
    }

    public function test_empty_quantity_has_a_localized_field_error_and_draft_only_clerk_has_a_safe_exit(): void
    {
        $invoice = $this->invoice();
        $this->activate($this->customActor(['sales.invoice.view', 'sales.return.create']));
        $form = Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->assertDontSeeHtml('data-mobile-confirm')
            ->call('save', false)
            ->assertHasErrors('lines.0.return_quantity')
            ->assertSee(__('return_workflow.enter_quantity'))
            ->assertSeeHtml('aria-describedby="sales-return-quantity-0-error"');

        $form->set('lines.0.return_quantity', '1')->call('save', false)
            ->assertHasNoErrors()->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue(SalesReturn::where('sales_invoice_id', $invoice->id)->sole()->isDraft());
    }

    public function test_fractional_zero_value_purchase_has_an_exact_source_limit_and_a_real_zero_preview(): void
    {
        $kg = Unit::where('company_id', $this->company->id)->where('code', 'kg')->sole();
        $product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'بن', 'name_en' => 'Coffee', 'sku' => 'COFFEE-KG',
            'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false,
            'base_unit_id' => $kg->id,
        ], $this->owner->id);
        $purchase = $this->createAndPostPurchase(['lines' => [
            ['product_id' => $product->id, 'quantity' => '2.375', 'unit_cost' => '0'],
        ]]);
        $line = $purchase->lines()->sole();

        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
                ->assertSee('2.375')->assertSee($locale === 'ar' ? $line->unit_name_ar : ($line->unit_name_en ?: $line->unit_name_ar))
                ->assertSee(__('return_workflow.source_line'))
                ->call('returnFullRemaining', 0)->assertSet('returnTotal', '0.000000')
                ->assertSee('0.00 ILS')->assertSee(__('return_workflow.value_basis'));
        }
        $this->assertFalse(PurchaseReturn::where('purchase_id', $purchase->id)->exists());
    }

    public function test_stale_purchase_shows_current_limit_and_retries_without_creating_a_second_draft(): void
    {
        $purchase = $this->createAndPostPurchase();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('notes', 'Keep this')->set('lines.0.return_quantity', '9');
        $this->createAndPostReturn($purchase, ['lines' => [['quantity' => '4']]]);
        $form->call('saveDraft')->assertHasErrors(['save', 'lines.0.return_quantity'])
            ->assertSet('notes', 'Keep this')
            ->assertSet('lines.0.return_quantity', '9')
            ->assertSet('lines.0.remaining_quantity', '6.000000')
            ->assertSet('lines.0.prior_returned_quantity', '4.000000')
            ->assertSet('returnTotal', null)
            ->assertSeeHtml('aria-describedby="purchase-return-quantity-0-error"');
        $this->assertSame(1, substr_count($form->html(false), e(__('purchasing.return_quantity_exceeds_remaining'))));
        $form->call('returnFullRemaining', 0)->assertHasNoErrors()
            ->call('saveDraft')->assertHasNoErrors();
        $draft = PurchaseReturn::where('purchase_id', $purchase->id)->where('status', 'draft')->sole();
        $this->assertSame('6.000000', $draft->lines()->sole()->quantity);
    }

    public function test_stock_shortage_keeps_the_purchase_draft_for_a_corrected_retry(): void
    {
        $purchase = $this->createAndPostPurchase();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('lines.0.return_quantity', '8');

        $original = $form->snapshot;
        $this->invoice(stocked: true);
        $form->call('saveAndConfirm')->assertHasErrors('save')
            ->assertSet('mode', 'edit')->assertSet('lines.0.return_quantity', '8')
            ->assertSet('lines.0.available_quantity', '5.000000')
            ->assertDontSee('Insufficient stock for product');

        $draft = PurchaseReturn::where('purchase_id', $purchase->id)->sole();
        $this->assertTrue($draft->isDraft());
        $retry = $form->snapshot;
        $effects = $this->returnEffects();
        $form->snapshot = $original;
        $form->call('saveAndConfirm')->assertHasErrors('save');
        $this->assertSame($effects, $this->returnEffects());
        $form->snapshot = $retry;
        $form->call('$refresh')->assertSet('returnPublicId', $draft->public_id)
            ->call('returnFullRemaining', 0)->assertHasNoErrors()
            ->call('saveAndConfirm')->assertHasNoErrors();
        $this->assertTrue($draft->refresh()->isPosted());
        $this->assertSame('5.000000', $draft->lines()->sole()->quantity);
        $this->assertSame(1, PurchaseReturn::where('purchase_id', $purchase->id)->count());
    }

    public function test_purchase_void_needs_a_reason_and_remains_findable_without_exposing_costs(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [['unit_cost' => '763.23']]]);
        $return = $this->createAndPostReturn($purchase);
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $return->public_id])
            ->call('openCorrection', 'delete')->set('correctionReason', '  x  ')
            ->call('previewCorrection')->assertHasErrors('reason')
            ->assertSee(__('return_workflow.specific_reason'))->assertSet('correctionPreview', null)
            ->set('correctionReason', 'Wrong shipment')->call('previewCorrection')->assertHasNoErrors()
            ->call('executeCorrection')->assertHasNoErrors();

        $this->activate($this->customActor(['purchasing.purchase.view']));
        $index = Livewire::test(PurchaseReturnIndex::class)
            ->set('search', $purchase->purchase_number)->set('statusFilter', 'void')
            ->assertSee($return->return_number)->assertDontSee('763.23')
            ->assertSeeHtml('data-restore-focus')->assertDontSee(route('vendors.show', $this->vendor->public_id));
        $this->assertSame(1, substr_count($index->html(false), 'data-row-link'));
        $index->set('statusFilter', 'posted')->assertDontSee($return->return_number);
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $return->public_id])
            ->assertSee('Wrong shipment')->assertSee(__('return_workflow.void'))
            ->assertDontSee(__('purchasing.purchase_return_posted_notice'))
            ->assertDontSee('763.23')->assertDontSeeHtml('wire:click="post"');
    }

    public function test_sale_detail_links_to_the_source_and_requires_a_specific_reason_before_review(): void
    {
        $invoice = $this->invoice();
        $return = $this->salesReturn($invoice, '1');
        $register = Livewire::test(ReturnIndex::class)->set('search', $invoice->invoice_number)
            ->assertSeeHtml('data-restore-focus')->assertSee($return->return_number);
        $this->assertSame(1, substr_count($register->html(false), 'data-row-link'));
        Livewire::test(ReturnDetail::class, ['publicId' => $return->public_id])
            ->assertSee(route('invoices.show', $invoice->public_id))
            ->call('openCorrection', 'delete')->set('correctionReason', '  ??? ')
            ->call('previewCorrection')->assertHasErrors('reason')
            ->assertSee(__('return_workflow.specific_reason'))->assertSet('correctionPreview', null);
        $this->assertTrue($return->refresh()->isPosted());
    }

    private function invoice(bool $stocked = false): SalesInvoice
    {
        if (! $stocked) {
            $this->createAndPostPurchase();
        }
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'زبون', 'created_by' => $this->owner->id]);
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id, 'warehouse_id' => $this->warehouse->id, 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'issue_date' => '2026-11-01', 'document_locale' => 'ar',
            'lines' => [['product_id' => $this->product->id, 'product_unit_id' => $this->unit->id, 'item_description' => 'زيت', 'quantity' => '5', 'unit_price' => '20']],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    private function salesReturn(SalesInvoice $invoice, string $quantity): SalesReturn
    {
        $draft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id, 'issue_date' => '2026-11-02',
            'lines' => [['sales_invoice_line_id' => $invoice->lines()->sole()->id, 'quantity' => $quantity]],
        ]);

        return app(PostSalesReturnAction::class)->execute($draft, $this->owner);
    }
}

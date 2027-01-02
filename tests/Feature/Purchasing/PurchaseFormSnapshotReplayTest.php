<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\DeletePurchaseDraftAction;
use App\Actions\Purchasing\EnsureCompanyInTransitWarehouseAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\UpdatePurchaseDraftAction;
use App\Application\Commands\ImmediatePurchaseCommands;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Models\CompanyInventorySettings;
use App\Models\CompanyPurchaseSetting;
use App\Models\Purchase;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseDraftBuilder;
use App\Services\Purchasing\PurchaseFormConfirmation;
use App\Support\Tenancy\CompanyContext;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class PurchaseFormSnapshotReplayTest extends Phase5ETestCase
{
    public static function modes(): array
    {
        return ['new unpaid' => [false, false], 'existing unpaid' => [true, false], 'new paid' => [false, true], 'existing paid' => [true, true]];
    }

    private function form(bool $existing, bool $paid): Testable
    {
        $form = Livewire::test(PurchaseForm::class)->set('vendor_id', $this->vendor->id)
            ->call('selectProduct', 0, $this->product->id)
            ->set('lines.0.quantity', '2')->set('lines.0.unit_cost', '25.125');
        if ($existing) {
            $form->call('saveDraft')->assertHasNoErrors();
            $form = Livewire::test(PurchaseForm::class, ['publicId' => $form->get('savedDraftPublicId')]);
        }
        if ($paid) {
            $form->set('settlement.mode', 'full')->set('settlement.money_account_id', $this->ilsCashAccount->id);
        }

        return $form;
    }

    private function effects(): array
    {
        return collect(['purchases', 'purchase_lines', 'purchase_line_lots', 'vendor_payments', 'vendor_payment_allocations', 'posting_batches', 'posting_lines', 'stock_movements', 'command_receipts', 'purchase_confirmation_receipts'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }

    private function assertReceipts(int $draft, int $settlement): void
    {
        $this->assertDatabaseCount('command_receipts', $draft + $settlement);
        $this->assertSame($draft, DB::table('command_receipts')->where('action', CreatePurchaseDraftAction::MANUAL_CREATE)->count());
        $this->assertSame($settlement, DB::table('command_receipts')->where('action', 'purchasing.purchase.immediate_settlement')->count());
    }

    public function test_manual_draft_replay_does_not_duplicate_resurrect_or_confirm_without_review(): void
    {
        $form = $this->form(false, false);
        $snapshot = $form->snapshot;
        $form->call('saveDraft')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $redirect = route('purchases.show', $purchase->public_id);
        $form->assertRedirect($redirect);
        $effects = $this->effects();
        $form->snapshot = $snapshot;
        $form->call('saveDraft')->assertHasNoErrors()->assertRedirect($redirect);
        $this->assertSame($effects, $this->effects());
        $this->assertDatabaseCount('purchase_lines', 1);
        $this->assertReceipts(1, 0);
        $this->assertSame($purchase->public_id, DB::table('command_receipts')->sole()->idempotency_key);
        $this->assertDatabaseCount('ai_purchase_draft_receipts', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(1, DB::table('audit_events')->where('event_key', 'purchase.draft.created')->count());
        $form->snapshot = $snapshot;
        $form->set('lines.0.quantity', '3')->call('saveDraft')->assertHasErrors(['draft']);
        $form->snapshot = $snapshot;
        $form->call('saveAndConfirm')->assertHasErrors(['draft']);
        $this->assertSame($effects, $this->effects());
        app(DeletePurchaseDraftAction::class)->execute($purchase, $this->owner);
        $this->assertDatabaseCount('purchases', 0);
        $effects = $this->effects();
        $form->snapshot = $snapshot;
        $form->call('saveDraft')->assertHasErrors(['draft']);
        $this->assertSame($effects, $this->effects());
    }

    public function test_manual_save_replay_cannot_rebind_edited_lines_and_confirm_the_old_amount(): void
    {
        $form = $this->form(false, false);
        $snapshot = $form->snapshot;
        $form->call('saveDraft')->assertHasNoErrors();
        $firstResponse = $form->snapshot;
        $purchase = Purchase::sole();
        Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id])
            ->set('lines.0.quantity', '3')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('3.000000', $purchase->lines()->sole()->quantity);
        $effects = $this->effects();
        $form->snapshot = $snapshot;
        $form->call('saveDraft')->assertRedirect(route('purchases.show', $purchase->public_id))->assertHasNoErrors()
            ->assertSet('savedDraftPublicId', null)->assertSet('savedDraftPayloadHash', null);
        $form->call('saveAndConfirm')->assertHasErrors(['draft']);
        $this->assertSame($effects, $this->effects());
        $form->snapshot = $firstResponse;
        $form->call('saveAndConfirm')->assertHasErrors(['draft']);
        $this->assertSame($effects, $this->effects());
    }

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    private function useLocale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
    }

    #[DataProvider('locales')]
    public function test_supplier_becomes_unavailable_before_save_or_after_preview(string $locale): void
    {
        $this->useLocale($locale);
        $message = $locale === 'ar'
            ? 'هذا المورد غير متاح. اختر موردًا نشطًا.'
            : 'This supplier is unavailable. Choose an active supplier.';
        $form = $this->form(false, false);
        $this->vendor->update(['status' => 'inactive']);
        $form->call('saveDraft')->assertHasErrors(['vendor_id'])->assertSee($message)
            ->assertSet('lines.0.quantity', '2');
        $this->assertDatabaseCount('purchases', 0);

        $this->vendor->update(['status' => 'active']);
        $form->set('vendor_id', null)->set('vendor_id', $this->vendor->id)->call('save', true)
            ->assertHasNoErrors()->assertSet('showPreview', true);
        $effects = $this->effects();
        $this->vendor->update(['status' => 'inactive']);
        $form->call('confirmPost')->assertSet('showPreview', false)->assertSet('confirmationToken', null)
            ->assertSet('previewError', $message)->assertSee($message)
            ->assertDontSee(__('commands.code_customer_inactive'));
        $this->assertSame($effects, $this->effects());
    }

    #[DataProvider('locales')]
    public function test_receiving_choices_use_only_valid_direct_defaults_or_request_a_choice(string $locale): void
    {
        $this->useLocale($locale);
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        CompanyPurchaseSetting::where('company_id', $this->company->id)->update(['default_receiving_warehouse_id' => $transit->id]);
        Livewire::test(PurchaseForm::class)->assertSet('warehouse_id', $this->warehouse->id)
            ->assertSeeHtml('<option value="'.$this->warehouse->id.'" selected>'.$this->warehouse->displayName().'</option>')
            ->assertDontSee($transit->displayName());

        CompanyInventorySettings::where('company_id', $this->company->id)->update(['default_warehouse_id' => null]);
        $form = Livewire::test(PurchaseForm::class)->assertSet('warehouse_id', null)
            ->assertSeeHtml('<option value="" disabled selected>'.__('purchasing.select_warehouse').'</option>')
            ->assertSee($this->warehouse->displayName())->assertDontSee($transit->displayName());

        $this->warehouse->update(['active' => false]);
        $form->refresh()->assertSet('warehouse_id', null)->assertDontSee($this->warehouse->displayName())
            ->assertDontSee($transit->displayName())
            ->assertSee($locale === 'ar' ? 'لا يوجد مستودع نشط للاستلام المباشر.' : 'No active warehouse is available for direct receipt.');
    }

    private function assertWarehouseAlternative(Testable $form, Warehouse $available, Warehouse $unavailable): void
    {
        $html = $form->html();
        $this->assertMatchesRegularExpression('/<option value="'.$available->id.'"\s*>'.preg_quote($available->displayName(), '/').'<\/option>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$unavailable->id.'"\s*>'.preg_quote($unavailable->displayName(), '/').'<\/option>/', $html);
    }

    #[DataProvider('locales')]
    public function test_receiving_choices_follow_the_persisted_staged_draft_and_require_explicit_recovery(string $locale): void
    {
        $this->useLocale($locale);
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        $form = $this->form(true, false)->assertDontSee($transit->displayName());
        $draft = Purchase::sole();
        $draft->update(['is_staged' => true]);

        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_contains($query->sql, 'warehouses')) {
                $reads++;
            }
        });
        $form->refresh()->assertSet('warehouse_id', $this->warehouse->id)
            ->assertSeeHtml('<option value="'.$this->warehouse->id.'" disabled selected>'.$this->warehouse->displayName().'</option>')
            ->assertSee(__('purchasing.transit_warehouse_required'));
        $this->assertWarehouseAlternative($form, $transit, $this->warehouse);
        $this->assertSame(1, $reads);

        $transit->update(['active' => false]);
        $form->refresh()->assertSet('warehouse_id', $this->warehouse->id)->assertDontSee($transit->displayName())
            ->assertSee($locale === 'ar' ? 'لا يوجد مستودع نشط للبضائع بالطريق.' : 'No active in-transit warehouse is available.');
        $transit->update(['active' => true]);
        $form->refresh()->set('warehouse_id', $transit->id)->assertDontSee($this->warehouse->displayName())
            ->assertDontSee(__('purchasing.transit_warehouse_required'))->call('saveDraft')->assertHasNoErrors();
        $this->assertSame($transit->id, $draft->refresh()->warehouse_id);
        $this->assertTrue($draft->isStaged());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    #[DataProvider('locales')]
    public function test_receiving_choices_never_resolve_a_foreign_warehouse_label(string $locale): void
    {
        app(CompanyContext::class)->clear();
        $otherOwner = User::factory()->create();
        $this->actingAs($otherOwner);
        $other = app(CreateCompanyAction::class)->execute($otherOwner, ['name_ar' => 'شركة ثانية']);
        app(CompanyContext::class)->setCompany($other, $otherOwner);
        $foreign = Warehouse::sole();
        $foreign->update(['name_en' => 'Private depot', 'name_ar' => 'مستودع خاص']);
        $this->activate($this->owner);
        $this->useLocale($locale);

        $label = $locale === 'ar' ? 'مستودع غير متاح' : 'Unavailable warehouse';
        $form = $this->form(false, false)->set('warehouse_id', $foreign->id)
            ->assertSeeHtml('<option value="'.$foreign->id.'" disabled selected>'.$label.'</option>')
            ->assertSee(__('purchasing.receiving_warehouse_required'))->assertDontSee(__('purchasing.direct_warehouse_required'))
            ->assertDontSeeHtml([$foreign->name_en, $foreign->name_ar, $foreign->public_id]);
        $form->call('saveDraft')->assertHasErrors(['warehouse_id'])->assertSet('warehouse_id', $foreign->id)
            ->assertDontSee($foreign->displayName())->assertSet('lines.0.quantity', '2');
        $this->assertDatabaseCount('purchases', 0);
    }

    #[DataProvider('locales')]
    public function test_direct_purchase_rejects_active_transit_warehouse_without_posting(string $locale): void
    {
        $this->useLocale($locale);
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        $this->assertTrue($transit->active && $transit->is_transit);
        $message = $locale === 'ar'
            ? 'للاستلام المباشر، اختر مستودعًا غير مستودع البضائع بالطريق.'
            : 'For direct receipt, choose a warehouse other than the in-transit warehouse.';
        $form = $this->form(false, true)->set('warehouse_id', $transit->id)
            ->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true);
        $draft = Purchase::sole();
        $this->assertFalse($draft->is_staged);
        $edit = Livewire::test(PurchaseForm::class, ['publicId' => $draft->public_id])
            ->assertSet('warehouse_id', $transit->id)->assertSee($message)
            ->assertSeeHtml('<option value="'.$transit->id.'" disabled selected>'.$transit->displayName().'</option>');
        $this->assertWarehouseAlternative($edit, $this->warehouse, $transit);
        $effects = $this->effects();

        $form->call('confirmPost')->assertHasErrors(['warehouse_id'])
            ->assertSet('showPreview', false)->assertSet('confirmationToken', null)
            ->assertSet('previewError', $message)->assertSee($message)
            ->assertSeeHtml('aria-describedby="purchase-warehouse-error"')
            ->assertDontSee(__('commands.code_warehouse_inactive'))
            ->assertSet('warehouse_id', $transit->id)->assertSet('lines.0.quantity', '2');
        $this->assertSame($effects, $this->effects());

        $form->set('warehouse_id', $this->warehouse->id)->call('save', true)
            ->assertHasNoErrors()->assertSet('showPreview', true)->assertSet('previewError', null);
        $this->assertSame($draft->id, Purchase::sole()->id);
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('vendor_payments', 0);
    }

    private function receivingWarehouse(): Warehouse
    {
        return Warehouse::create([
            'company_id' => $this->company->id, 'code' => 'RECEIVING',
            'name_ar' => 'مستودع الاستلام', 'name_en' => 'Receiving', 'active' => true,
        ]);
    }

    #[DataProvider('locales')]
    public function test_unavailable_receiving_warehouse_before_save_and_after_preview(string $locale): void
    {
        $this->useLocale($locale);
        $warehouse = $this->receivingWarehouse();
        $form = $this->form(false, false)->set('warehouse_id', $warehouse->id);
        $effects = $this->effects();
        $warehouse->update(['active' => false]);
        $form->refresh()->assertSeeHtml('aria-describedby="purchase-warehouse-hint"')
            ->assertSee($locale === 'ar' ? 'قبل أي تعديل' : 'before making changes')
            ->assertSee(__('purchase_entry.retry_unchanged', ['action' => __('mobile.save_draft')]))
            ->assertSee(__('purchase_entry.retry_unchanged', ['action' => __('purchasing.post_purchase')]))
            ->assertSee(__('purchase_entry.check_purchases'))->assertDontSee(__('purchase_entry.ask_to_check'))
            ->assertSee(__('purchasing.receiving_warehouse_required'))->assertDontSee(__('purchasing.direct_warehouse_required'));
        $html = HTMLDocument::createFromString($form->html(false), LIBXML_NOERROR);
        $link = $html->querySelector('#purchase-retry a[target="_blank"][rel~="noopener"]');
        $this->assertSame(route('purchases.index'), $link?->getAttribute('href'));
        $this->assertNull($link?->closest('fieldset'));
        $waiting = '#purchase-retry + [role="alert"] [x-show="waiting"]';
        $sent = $waiting.' [x-show="sentAction"]';
        $lookup = $html->querySelector($sent.' a[target="_blank"][rel~="noopener"][rel~="noreferrer"]');
        $this->assertNotNull($lookup);
        $this->assertSame(route('purchases.index'), $lookup->getAttribute('href'));
        $this->assertSame(__('purchase_entry.check_purchases'), trim($lookup->textContent));
        $this->assertNull($lookup->closest('fieldset'));
        $this->assertSame(__('purchase_entry.save_waiting'), $html->querySelector($sent.' p')?->textContent);
        $this->assertSame(__('purchase_entry.update_waiting'), $html->querySelector($waiting.' [x-show="!sentAction"]')?->textContent);
        $form->assertDontSee(__('mobile.operation_waiting'));
        $cart = $html->querySelector('#line-unit_cost-0')?->closest('fieldset');
        $summary = $html->querySelector('#purchase-settlement-mode-unpaid')?->closest('section > fieldset');
        $this->assertSame('purchase-vendor', $cart?->querySelector('input[role="combobox"]')?->getAttribute('id'));
        $this->assertSame('!!sentAction', $cart?->getAttribute(':disabled'));
        $this->assertSame('!!sentAction', $summary?->getAttribute(':disabled'));
        $this->assertNotNull($cart?->querySelector('#purchase-product-search'));
        $this->assertNotNull($cart?->querySelector('[data-touch-stepper] #line-quantity-0'));
        $this->assertNotNull($cart?->querySelector('#purchase-currency'));
        $this->assertNotNull($summary?->querySelector('#purchase-settlement-mode-unpaid'));
        foreach (['#purchase-retry + [role="alert"] button', '[data-mobile-actions]'] as $selector) {
            $control = $html->querySelector($selector);
            $this->assertNotNull($control, $selector);
            $this->assertNull($control->closest('fieldset'));
        }

        $form->call('saveDraft')->assertHasErrors(['warehouse_id'])
            ->assertSet('warehouse_id', $warehouse->id)
            ->assertSeeHtml('<option value="'.$warehouse->id.'" disabled selected>'.$warehouse->displayName().'</option>')
            ->assertSee(__('purchasing.receiving_warehouse_required'))->assertSet('lines.0.quantity', '2');
        $this->assertSame($effects, $this->effects());

        $warehouse->update(['active' => true]);
        $form->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true);
        $effects = $this->effects();
        $warehouse->update(['active' => false]);
        $form->call('confirmPost')->assertHasErrors(['warehouse_id'])
            ->assertSet('showPreview', false)->assertSet('confirmationToken', null)
            ->assertSet('previewError', __('purchasing.receiving_warehouse_required'));
        $this->assertSame($effects, $this->effects());

        Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole()
            ->revokePermissionTo('purchasing.purchase.view');
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $form->refresh()->assertSee(__('purchase_entry.ask_to_check'))->assertDontSee(__('purchase_entry.check_purchases'));
        $restricted = HTMLDocument::createFromString($form->html(false), LIBXML_NOERROR);
        $this->assertNull($restricted->querySelector('#purchase-retry a'));
        $this->assertNull($restricted->querySelector($waiting.' a'));
        foreach (['#purchase-retry', $sent] as $panel) {
            $notice = $restricted->querySelector($panel);
            $this->assertNotNull($notice);
            $this->assertStringContainsString(__('purchase_entry.ask_to_check'), $notice->textContent);
        }
    }

    /** @return list<array{string, bool}> */
    public static function languageChanges(): array
    {
        return [['ar', false], ['en', false], ['ar', true], ['en', true]];
    }

    #[DataProvider('languageChanges')]
    public function test_disabled_document_language_reopens_details_before_save_and_after_preview(string $locale, bool $afterPreview): void
    {
        $this->useLocale($locale);
        $message = $locale === 'ar'
            ? 'اختر لغة مفعّلة لهذه الفاتورة.'
            : 'Choose an enabled language for this purchase.';
        $form = $this->form(false, true)->set('document_locale', 'en')
            ->assertSeeHtml('aria-expanded="false" aria-controls="extendedDetailsDrawer"');
        if ($afterPreview) {
            $form->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true);
            $this->assertSame('en', Purchase::sole()->document_locale);
        }
        $effects = $this->effects();

        // English can be disabled after the request's interface language was resolved.
        // Arabic remains enabled. Both paths use the real company language check.
        $action = $afterPreview ? ImmediatePurchaseCommands::class : CreatePurchaseDraftAction::class;
        app()->beforeResolving($action, function (): void {
            $this->company->languages()->where('locale', 'en')->where('enabled', true)->update(['enabled' => false]);
        });

        $form->call($afterPreview ? 'confirmPost' : 'saveDraft')->assertHasErrors(['document_locale'])
            ->assertSet('showPreview', false)->assertSet('confirmationToken', null)
            ->assertSet('previewError', $afterPreview ? $message : null)->assertSee($message)
            ->assertDontSee(__('purchasing.invalid_draft'))
            ->assertSeeHtml('aria-expanded="true" aria-controls="extendedDetailsDrawer"')
            ->assertSeeHtml('aria-describedby="purchase-locale-error"')
            ->assertSeeHtml('<option value="en" disabled>')
            ->assertSet('document_locale', 'en')->assertSet('lines.0.quantity', '2');
        $this->assertSame($effects, $this->effects());

        $draftId = $form->get('savedDraftPublicId');
        $form->set('document_locale', 'ar')->call('save', true)
            ->assertHasNoErrors()->assertSet('showPreview', true)->assertSet('previewError', null);
        $draft = Purchase::sole();
        if ($afterPreview) {
            $this->assertSame($draftId, $draft->public_id);
        }
        $this->assertSame('ar', $draft->document_locale);
        $this->assertSame('draft', $draft->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('vendor_payments', 0);
    }

    /** @return list<array{string, string, string}> */
    public static function vendorPaymentErrors(): array
    {
        $language = 'Explicit vendor payment document language must be enabled.';
        $allocation = 'Cannot allocate payment to purchase [987654] belonging to another vendor.';

        return [
            ['ar', $language, 'اختر لغة مفعّلة لسند صرف المورد.'],
            ['en', $language, 'Choose an enabled document language for the supplier payment.'],
            ['ar', $allocation, 'فشل التحقق من صحة بيانات المعاملة.'],
            ['en', $allocation, 'Transaction validation failed.'],
        ];
    }

    #[DataProvider('vendorPaymentErrors')]
    public function test_vendor_payment_failures_do_not_claim_an_inactive_party(string $locale, string $reason, string $message): void
    {
        $this->useLocale($locale);
        $form = $this->form(false, true);
        $this->mock(PostVendorPaymentAction::class, function ($mock) use ($reason): void {
            $mock->shouldReceive('execute')->once()->andThrow(new \InvalidArgumentException($reason));
        });

        $form->call('saveAndConfirm')->assertSet('previewError', $message)->assertSee($message)
            ->assertDontSee($reason)->assertDontSee(__('commands.code_customer_inactive'))
            ->assertDontSee(__('purchasing.vendor_unavailable'))
            ->assertSet('savedDraftPublicId', Purchase::sole()->public_id)
            ->assertSeeHtml('id="document-back" href="'.route('purchases.show', Purchase::sole()->public_id).'"')
            ->assertSee(__('workflow.discard_changes_impact'))
            ->assertDontSee(__('workflow.discard_draft_title'));
        $this->assertSame('draft', Purchase::sole()->status);
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    #[DataProvider('locales')]
    public function test_translated_draft_integrity_error_does_not_blame_the_warehouse_or_supplier(string $locale): void
    {
        $this->useLocale($locale);
        $form = $this->form(false, false);
        // Simulate a mismatched derived total after save, leaving the editable revision intact.
        app()->beforeResolving(ImmediatePurchaseCommands::class, static function (): void {
            DB::table('purchases')->where('id', Purchase::sole()->id)->update(['grand_total_currency' => '51.00']);
        });

        $form->call('save', true)->assertSet('showPreview', false)
            ->assertSet('previewError', __('purchasing.post_integrity_failed'))
            ->assertSee(__('purchasing.post_integrity_failed'))->assertDontSee(__('commands.code_warehouse_inactive'))
            ->assertDontSee(__('purchasing.vendor_unavailable'));
        $this->assertDatabaseCount('posting_batches', 0);
    }

    #[DataProvider('locales')]
    public function test_partial_payment_shows_the_purchase_balance_after_the_amount(string $locale): void
    {
        $this->useLocale($locale);
        $this->form(false, true)
            ->set('settlement.mode', 'partial')
            ->set('settlement.amount', '40')
            ->assertHasNoErrors()
            ->assertSeeHtmlInOrder([
                'id="purchase-settlement-payment_date"',
                'id="settlement-date-help"',
                'id="purchase-settlement-amount"',
                __('purchase_settlement.outstanding_purchase_amount'),
                '10.25 ILS',
            ]);
    }

    public function test_unpaid_direct_preview_reports_the_reviewed_amount_without_assuming_a_payment(): void
    {
        $form = $this->form(false, false);
        $form->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true)
            ->assertSee(__('purchase_settlement.outstanding_purchase_amount'))->assertSee('50.25 ILS');
        $this->assertDatabaseCount('posting_batches', 0);
        $form->call('confirmPost')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue(Purchase::sole()->isPosted());
        $this->assertDatabaseCount('vendor_payments', 0);
    }

    public function test_preview_cannot_bind_to_an_intervening_same_total_edit_before_the_preview_lock(): void
    {
        $form = $this->form(false, true)->set('lines.0.unit_cost', '15');
        $changed = false;
        app()->beforeResolving(ImmediatePurchaseCommands::class, function () use (&$changed): void {
            if ($changed) {
                return;
            }
            $changed = true;
            $current = Purchase::sole();
            $data = app(PurchaseDraftBuilder::class)->editableData($current);
            $data['lines'][0]['quantity'] = '3';
            $data['lines'][0]['unit_cost'] = '10';
            app(UpdatePurchaseDraftAction::class)->execute($current, $this->owner, $data);
        });
        $form->call('save', true);
        $this->assertTrue($changed);
        $this->assertSame('30.000000', Purchase::sole()->grand_total_currency);
        $this->assertSame('3.000000', Purchase::sole()->lines()->sole()->quantity);
        $effects = $this->effects();
        $form->assertSet('showPreview', false)->assertSet('confirmationToken', null);
        $this->assertNotNull($form->get('previewError'));
        $form->call('confirmPost');
        $this->assertSame($effects, $this->effects());
        $this->assertSame('draft', Purchase::sole()->status);
    }

    #[DataProvider('paidModes')]
    public function test_correcting_an_excessive_partial_payment_on_the_same_form_succeeds(bool $existing, bool $paid): void
    {
        $form = $this->form($existing, $paid)->set('lines.0.unit_cost', '45')
            ->set('settlement.mode', 'partial')->set('settlement.amount', '95');
        $effects = $this->effects();
        $beforeId = $form->get('lines.0.public_id');
        $form->call('saveAndConfirm')->assertHasErrors(['settlement.amount']);
        $this->assertSame($effects, $this->effects());
        $form->assertSet('savedDraftPublicId', null)->assertSet('lines.0.public_id', $beforeId);
        $form->set('settlement.amount', '40')->call('saveAndConfirm')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $form->assertRedirect(route('purchases.show', $purchase->public_id));
        $this->assertTrue($purchase->isPosted());
        $this->assertSame('90.000000', $purchase->grand_total_currency);
        $this->assertSame('40.000000', DB::table('vendor_payments')->sole()->amount);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('posting_batches', 2);
        $this->assertReceipts(1, 1);
    }

    public static function draftActions(): array
    {
        return [['saveDraft'], ['saveAndConfirm']];
    }

    #[DataProvider('draftActions')]
    public function test_lost_response_replay_after_receiving_warehouse_deactivation(string $action): void
    {
        $warehouse = $this->receivingWarehouse();
        $form = $this->form(false, false)->set('warehouse_id', $warehouse->id);
        $snapshot = $form->snapshot;
        $form->call($action)->assertHasNoErrors();
        $purchase = Purchase::sole();
        $redirect = route('purchases.show', $purchase->public_id);
        $form->assertRedirect($redirect);
        $this->assertSame($warehouse->id, $purchase->warehouse_id);
        $this->assertSame($action === 'saveAndConfirm', $purchase->isPosted());
        $effects = $this->effects();

        // Queue recovery refreshes the pre-response state before the operator retries.
        $warehouse->update(['active' => false]);
        $form->snapshot = $snapshot;
        $form->refresh()->assertSet('warehouse_id', $warehouse->id)
            ->assertSeeHtml('<option value="'.$warehouse->id.'" disabled selected>'.$warehouse->displayName().'</option>')
            ->assertSee(__('purchasing.receiving_warehouse_required'))
            ->assertSee(__('purchase_entry.retry_unchanged', ['action' => __($action === 'saveDraft' ? 'mobile.save_draft' : 'purchasing.post_purchase')]))
            ->assertSee(__('purchase_entry.check_purchases'))
            ->assertSet('lines.0.quantity', '2')->assertSet('lines.0.unit_cost', '25.125');
        $this->assertSame($effects, $this->effects());
        $form->call($action)->assertHasNoErrors()->assertRedirect($redirect);
        $this->assertSame($effects, $this->effects());

        $form->snapshot = $snapshot;
        $form->set('warehouse_id', $this->warehouse->id)->call($action);
        if ($action === 'saveDraft') {
            $form->assertHasErrors(['draft']);
        } else {
            $form->assertSet('previewError', __('commands.form_changed_repreview_required'));
        }
        $this->assertSame($effects, $this->effects());
    }

    #[DataProvider('draftActions')]
    public function test_replaced_lines_cannot_overwrite_a_newer_draft_from_an_older_snapshot(string $action): void
    {
        $form = $this->form(true, false)->call('removeLine', 0)->call('addLine')
            ->call('selectProduct', 0, $this->product->id)->set('lines.0.quantity', '2')
            ->set('lines.0.unit_cost', '25.125');
        $this->assertNull($form->get('lines.0.public_id'));
        $snapshot = $form->snapshot;
        $form->call('saveDraft')->assertHasNoErrors();
        $purchase = Purchase::sole();
        Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id])
            ->set('lines.0.quantity', '3')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('3.000000', $purchase->lines()->sole()->quantity);
        $effects = $this->effects();
        $updates = DB::table('audit_events')->where('event_key', 'purchase.draft.updated')->count();
        $form->snapshot = $snapshot;
        $form->call($action)->assertHasErrors(['draft'])->assertSee(__('workflow.saved_draft_changed'));
        $this->assertSame($effects, $this->effects());
        $this->assertSame($updates, DB::table('audit_events')->where('event_key', 'purchase.draft.updated')->count());
        $this->assertSame('draft', $purchase->fresh()->status);
    }

    #[DataProvider('modes')]
    public function test_original_pre_success_http_snapshot_replay_resolves_the_same_canonical_result(bool $existing, bool $paid): void
    {
        $form = $this->form($existing, $paid);
        $snapshot = $form->snapshot;
        $this->assertNull($form->get('completedConfirmation'));
        $this->assertNotSame('', $form->get('confirmationRequestIdentity'));
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $form->assertRedirect(route('purchases.show', $purchase->public_id));
        $this->assertTrue($purchase->isPosted());
        $this->assertSame('2.000000', $purchase->lines()->sole()->quantity);
        $this->assertSame('50.250000', $purchase->grand_total_currency);
        $this->assertNotNull($purchase->purchase_number);
        $this->assertSame(1, DB::table('purchases')->whereNotNull('purchase_number')->count());
        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('posting_batches', $paid ? 2 : 1);
        $this->assertReceipts(1, 1);
        $this->assertDatabaseCount('purchase_confirmation_receipts', 1);
        $this->assertDatabaseCount('vendor_payments', $paid ? 1 : 0);
        $effects = $this->effects();
        $form->snapshot = $snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase->public_id));
        $this->assertSame($effects, $this->effects());
    }

    public static function paidModes(): array
    {
        return ['new paid' => [false, true], 'existing paid' => [true, true]];
    }

    #[DataProvider('paidModes')]
    public function test_confirm_post_caught_failure_rolls_back_payment_and_posting_atomically(bool $existing, bool $paid): void
    {
        $form = $this->form($existing, true);
        $this->mock(PostVendorPaymentAction::class, function ($mock): void {
            $mock->shouldReceive('execute')->once()->andReturnUsing(function (): never {
                throw new \RuntimeException('Synthetic vendor payment failure');
            });
        });
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $this->assertNotNull($form->get('previewError'));
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertReceipts(1, 0);
        $this->assertDatabaseCount('purchase_confirmation_receipts', 0);
        $this->assertSame(0, Purchase::where('status', 'posted')->count());
        if ($existing) {
            $this->assertSame('draft', Purchase::sole()->status);
            $this->assertNull(Purchase::sole()->posting_batch_id);
        }
    }

    #[DataProvider('modes')]
    public function test_outer_receipt_insert_failure_causes_complete_atomic_rollback(bool $existing, bool $paid): void
    {
        $form = $this->form($existing, $paid);
        $injected = false;
        DB::listen(function ($query) use (&$injected): void {
            if (! $injected && str_starts_with(strtolower(trim($query->sql)), 'insert into `purchase_confirmation_receipts`')) {
                $injected = true;
                throw new \RuntimeException('Synthetic receipt insert failure');
            }
        });
        try {
            $form->call('saveAndConfirm');
            $this->fail('Expected receipt insert failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic receipt insert failure', $exception->getMessage());
        }
        $this->assertTrue($injected, 'The receipt insert was not reached.');
        $this->assertDatabaseCount('purchase_confirmation_receipts', 0);
        $this->assertReceipts($existing ? 1 : 0, 0);
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(0, Purchase::where('status', 'posted')->count());
        if (! $existing) {
            $this->assertDatabaseCount('purchases', 0);
        } else {
            $this->assertSame('draft', Purchase::sole()->status);
            $this->assertNull(Purchase::sole()->posting_batch_id);
        }
    }

    #[DataProvider('modes')]
    public function test_original_snapshot_with_changed_economics_or_settlement_is_rejected_without_writes(bool $existing, bool $paid): void
    {
        $form = $this->form($existing, $paid);
        $snapshot = $form->snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $effects = $this->effects();
        foreach ([['lines.0.quantity' => '3'], ['settlement.notes' => 'Changed retry']] as $updates) {
            $form->snapshot = $snapshot;
            $form->update(calls: [['method' => 'saveAndConfirm', 'params' => []]], updates: $updates)
                ->assertSet('previewError', __('commands.form_changed_repreview_required'));
            $this->assertSame($effects, $this->effects());
        }
    }

    public static function revokedModes(): array
    {
        $cases = [];
        foreach (self::modes() as $name => [$existing, $paid]) {
            foreach ([$existing ? 'purchasing.purchase.edit_draft' : 'purchasing.purchase.create', 'purchasing.cost.view', 'purchasing.purchase.post', ...($paid ? ['money.vendor_payment.create'] : [])] as $permission) {
                $cases[$name.' '.$permission] = [$existing, $paid, $permission];
            }
        }

        return $cases;
    }

    #[DataProvider('revokedModes')]
    public function test_original_snapshot_replay_rechecks_revoked_permissions(bool $existing, bool $paid, string $permission): void
    {
        $form = $this->form($existing, $paid);
        $snapshot = $form->snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $effects = $this->effects();
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo($permission);
        $form->snapshot = $snapshot;
        $form->call('saveAndConfirm')->assertForbidden();
        $this->assertSame($effects, $this->effects());
    }

    public function test_identity_is_bound_to_actor_company_and_existing_source_before_execution(): void
    {
        $service = app(PurchaseFormConfirmation::class);
        $identity = $service->identity((int) $this->company->id, $this->owner, null);
        $other = User::factory()->create();
        foreach ([[(int) $this->company->id, $other, null], [(int) $this->company->id + 1, $this->owner, null], [(int) $this->company->id, $this->owner, 'different-source']] as [$companyId, $actor, $source]) {
            try {
                $service->execute($companyId, $actor, $source, $identity, str_repeat('a', 64), fn () => $this->fail('A mismatched identity must not execute.'));
                $this->fail('Expected identity rejection.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('purchase_confirmation_receipts', 0);
    }
}

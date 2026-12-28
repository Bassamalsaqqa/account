<?php

declare(strict_types=1);

namespace Tests\Feature\Phase9;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Livewire\FinancialShareManager;
use App\Livewire\Pages\Sales\CustomerStatementView;
use App\Livewire\Pages\Sales\InvoiceDetail;
use App\Livewire\Pages\Sales\ReturnDetail;
use App\Models\Customer;
use App\Models\PublicShare;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Sales\PdfRendererService;
use App\Services\Sales\PublicShareService;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Livewire\Exceptions\EventHandlerDoesNotExist;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Feature\Phase5E\Phase5ETestCase;

class CustomerStatementShareConsolidationTest extends Phase5ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('financial-ip:'.hash('sha256', '127.0.0.1'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    private function createCustomer(string $suffix = 'A', bool $active = true): Customer
    {
        return Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل كشف '.$suffix,
            'name_en' => 'Statement Customer '.$suffix,
            'active' => $active,
            'created_by' => $this->owner->id,
        ]);
    }

    private function createPostedInvoice(Customer $customer, string $issueDate = '2026-03-15'): SalesInvoice
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'issue_date' => $issueDate,
            'lines' => [
                [
                    'item_description' => 'Statement item',
                    'quantity' => '2',
                    'unit_price' => '50',
                ],
            ],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    #[DataProvider('locales')]
    public function test_statement_actions_share_the_validated_range_and_locale_and_clear_on_invalid_input(string $locale): void
    {
        app()->setLocale($locale);
        $this->owner->update(['locale' => $locale]);
        $this->activate($this->owner->fresh());
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);
        $range = ['from' => '2026-03-01', 'to' => '2026-03-31'];
        $params = ['publicId' => $customer->public_id] + $range + ['locale' => $locale];
        $page = Livewire::withQueryParams($range)
            ->test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertSee(__('reports.customer_owes', [], $locale))
            ->assertSee(__('purchasing_documents.total_debits', [], $locale))
            ->assertSee('100.00 ILS')
            ->assertSeeHtml('href="'.e(route('pdf.statement', $params)).'"')
            ->assertSeeHtml('href="'.e(route('pdf.statement', $params + ['format' => 'print'])).'"');

        $page->set('toDate', '2026-02-28')
            ->assertHasErrors('toDate')
            ->assertDontSee(route('pdf.statement', $customer->public_id))
            ->assertDontSee(__('sales.no_statement_data', [], $locale))
            ->set('toDate', '2026-03-31')
            ->assertHasNoErrors()
            ->assertSeeHtml('href="'.e(route('pdf.statement', $params + ['format' => 'print'])).'"');

        $this->activate($this->customActor(['sales.statement.view', 'sales.document.pdf'], 'LimitedStatement'));
        Livewire::withQueryParams($range)
            ->test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertOk()->assertSee('100.00 ILS')
            ->assertDontSee(route('pdf.statement', $customer->public_id))
            ->assertDontSeeHtml('href="'.e(route('customers.show', $customer->public_id)).'"');
    }

    public function test_incomplete_parent_period_cannot_silently_expand_the_share_to_all_history(): void
    {
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);
        $page = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-03-01', 'initialTo' => '2026-03-31',
        ])->set('password', 'selected-period-password');
        $event = 'customer-statement-dates-updated.customer_statement.'.$customer->id;
        $page->dispatch($event, subjectType: 'customer_statement', subjectId: $customer->id, publicId: $customer->public_id,
            fromDate: null, toDate: '2026-03-31')
            ->assertViewHas('preview', null)->assertDontSee('100.00 ILS')
            ->call('create')->assertHasErrors('share')->assertSet('url', null);
        $this->assertSame(0, PublicShare::count());
        $page->dispatch($event, subjectType: 'customer_statement', subjectId: $customer->id, publicId: $customer->public_id,
            fromDate: '2026-03-01', toDate: '2026-03-31')
            ->assertHasNoErrors()->assertSet('password', 'selected-period-password')->assertSee('100.00 ILS');
    }

    public function test_review_uses_the_selected_issued_statement_even_after_the_live_party_and_range_change(): void
    {
        $customer = $this->createCustomer('Frozen');
        $invoice = $this->createPostedInvoice($customer);
        $page = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-03-01', 'initialTo' => '2026-03-31',
        ])->set('locale', 'ar')->assertViewHas('reviewHtml', null)
            ->call('toggleReview')->assertSeeHtml('sandbox=""')
            ->assertViewHas('reviewHtml', fn ($html) => str_contains($html, $invoice->invoice_number) && ! str_contains($html, '<script'))
            ->assertSet('url', null);
        $this->assertSame(0, PublicShare::count());

        $page->set('password', 'approved-password')->call('create')->assertHasNoErrors();
        $id = $page->get('selectedShareId');
        $url = $page->get('url');
        $customer->update(['name_ar' => 'اسم جديد', 'name_en' => 'New party name']);
        $later = $this->createPostedInvoice($customer, '2026-04-05');
        $page->set('locale', 'en')->set('to', '2026-04-30')
            ->assertSet('url', null)->assertViewHas('reviewHtml', null)
            ->call('recover', $id)->call('toggleReview')->assertHasNoErrors()
            ->assertSet('locale', 'en')->assertSet('to', '2026-04-30')
            ->assertViewHas('shareMessage', __('sharing.message', [], 'ar')."\n".$url)
            ->assertViewHas('reviewHtml', function ($html) use ($invoice, $later): bool {
                $this->assertStringContainsString('dir="rtl"', $html);
                $this->assertStringContainsString('عميل كشف Frozen', $html);
                $this->assertStringContainsString('2026-03-31', $html);
                $this->assertStringContainsString('100.00 ILS', $html);
                $this->assertStringContainsString($invoice->invoice_number, $html);
                $this->assertStringNotContainsString($later->invoice_number, $html);
                $this->assertStringNotContainsString('اسم جديد', $html);
                $this->assertStringNotContainsString('approved-password', $html);

                return true;
            });
        $share = PublicShare::where('public_id', $id)->firstOrFail();
        $this->assertSame(0, $share->view_count);
        $share->update(['is_active' => false]);
        $page->call('$refresh')->assertSet('url', null)->assertSet('selectedShareId', null)
            ->assertViewHas('reviewHtml', null)->assertViewHas('shareMessage', null)
            ->assertDontSee('https://wa.me/', false)->assertDontSee($url)
            ->assertSee(__('financial_documents.refresh_preview'))
            ->call('$refresh')->assertSee('200.00 ILS')->assertSet('url', null);
    }

    public static function documentParents(): array
    {
        return [[CustomerStatementView::class], [InvoiceDetail::class], [ReturnDetail::class]];
    }

    #[DataProvider('documentParents')]
    public function test_only_the_review_manager_issues_and_revokes_financial_links(string $component): void
    {
        $reflection = new ReflectionClass($component);
        foreach (['createShareLink', 'revokeShareLink'] as $deadMethod) {
            $this->assertFalse($reflection->hasMethod($deadMethod), "Legacy method {$deadMethod} should be removed.");
        }
        foreach (['shareUrl', 'shareExpiryDays', 'sharePassword', 'showShareModal'] as $deadProperty) {
            $this->assertFalse($reflection->hasProperty($deadProperty), "Legacy property {$deadProperty} should be removed.");
        }
    }

    public function test_legacy_parent_share_bar_and_dead_actions_are_removed_and_all_three_permissions_gate_manager(): void
    {
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);

        $ownerView = Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id]);
        $ownerHtml = $ownerView->html(false);
        $this->assertStringNotContainsString('createShareLink', $ownerHtml);
        $this->assertStringNotContainsString('revokeShareLink', $ownerHtml);
        $this->assertStringNotContainsString('shareExpiryDays', $ownerHtml);
        $this->assertStringNotContainsString('sharePassword', $ownerHtml);
        $this->assertStringContainsString(__('sharing.manage'), $ownerHtml);

        // Missing customers.statement.view: can view statement page, cannot see or mount share manager.
        $noCustomerStatementPerm = $this->customActor(['sales.statement.view', 'sales.document.share'], 'NoCustStmt');
        $this->activate($noCustomerStatementPerm);
        $htmlNoCustPerm = Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertStatus(200)
            ->html(false);
        $this->assertStringNotContainsString(__('sharing.manage'), $htmlNoCustPerm);
        Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])->assertForbidden();

        // Missing sales.document.share: can view statement page, cannot see or mount share manager.
        $noSharePerm = $this->customActor(['sales.statement.view', 'customers.statement.view'], 'NoSharePerm');
        $this->activate($noSharePerm);
        $htmlNoSharePerm = Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertStatus(200)
            ->html(false);
        $this->assertStringNotContainsString(__('sharing.manage'), $htmlNoSharePerm);
        Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])->assertForbidden();

        // Missing sales.statement.view: denied on both statement page and share manager.
        $noSalesStmtPerm = $this->customActor(['sales.document.share', 'customers.statement.view'], 'NoSalesStmt');
        $this->activate($noSalesStmtPerm);
        Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id])->assertForbidden();
        Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])->assertForbidden();

        // Actor with all 3 permissions can mount and see share manager.
        $allThree = $this->customActor(['sales.document.share', 'sales.statement.view', 'customers.statement.view'], 'AllThree');
        $this->activate($allThree);
        $htmlAllThree = Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertStatus(200)
            ->html(false);
        $this->assertStringContainsString(__('sharing.manage'), $htmlAllThree);
    }

    public function test_parent_url_date_initialization_empty_query_fallback_and_scoped_event_updates(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'UTC'));
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer, '2026-03-15');

        // 1. Explicit URL query params initialize both parent and embedded share manager.
        $page = Livewire::withQueryParams(['from' => '2026-03-01', 'to' => '2026-03-31'])
            ->test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertSet('fromDate', '2026-03-01')
            ->assertSet('toDate', '2026-03-31');

        $childSnapshot = $this->extractChildSnapshot($page->html(false), 'financial-share-manager');
        $this->assertNotNull($childSnapshot);
        $this->assertSame('2026-03-01', $childSnapshot['data']['from']);
        $this->assertSame('2026-03-31', $childSnapshot['data']['to']);
        $this->assertSame($customer->public_id, $childSnapshot['data']['subjectPublicId']);

        // 2. Empty query params ?from=&to= normalize to null and default in company timezone.
        Livewire::withQueryParams(['from' => '', 'to' => ''])
            ->test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertSet('fromDate', '2026-01-01')
            ->assertSet('toDate', '2026-06-15');

        // 3. Parent date update keeps child wire:key stable (no remount) and dispatches scoped event.
        $expectedEvent = 'customer-statement-dates-updated.customer_statement.'.$customer->id;
        $page->set('fromDate', '2026-04-01')
            ->assertDispatchedTo(
                FinancialShareManager::class,
                $expectedEvent,
                subjectType: 'customer_statement',
                subjectId: $customer->id,
                publicId: $customer->public_id,
                fromDate: '2026-04-01',
                toDate: '2026-03-31',
            );
        $this->assertStringContainsString('wire:key="financial-share-'.$customer->public_id.'"', $page->html(false));

        // 4. Clearing parent fromDate normalizes '' -> null, shows range error, and dispatches null.
        $page->set('fromDate', '')
            ->assertSetStrict('fromDate', null)
            ->assertHasErrors('fromDate')
            ->assertDispatchedTo(
                FinancialShareManager::class,
                $expectedEvent,
                subjectType: 'customer_statement',
                subjectId: $customer->id,
                publicId: $customer->public_id,
                fromDate: null,
                toDate: '2026-03-31',
            );
    }

    public function test_event_scoping_ignores_mismatched_subjects_and_preserves_manager_state(): void
    {
        $originalUrl = config('app.url');
        config(['app.url' => 'https://accounting.test']);

        try {
            $customerA = $this->createCustomer('A');
            $customerB = $this->createCustomer('B');
            $invoice = $this->createPostedInvoice($customerA, '2026-03-10');

            // Invoice manager does not register statement date listener at all.
            $invoiceManager = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_SALES_INVOICE,
                'subjectId' => $invoice->id,
            ]);
            try {
                $invoiceManager->dispatch(
                    'customer-statement-dates-updated.customer_statement.'.$customerA->id,
                    subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                    subjectId: $customerA->id,
                    publicId: $customerA->public_id,
                    fromDate: '2026-04-01',
                    toDate: '2026-04-30',
                );
                $this->fail('Invoice share manager unexpectedly handled a statement date event.');
            } catch (EventHandlerDoesNotExist) {
                $invoiceManager->assertSetStrict('from', null)->assertSetStrict('to', null);
            }

            // Customer A statement manager ignores mismatched subjectType / subjectId / publicId.
            $managerA = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                'subjectId' => $customerA->id,
                'initialFrom' => '2026-01-01',
                'initialTo' => '2026-03-31',
            ]);

            // Issue a share, generate QR, and hold pending password/open state before scoping checks.
            $managerA->set('password', 'statement-secret-1')
                ->call('create')
                ->assertHasNoErrors()
                ->call('showQr')
                ->assertHasNoErrors()
                ->call('loadHistory', true);

            $issuedUrl = $managerA->get('url');
            $issuedQr = $managerA->get('qr');
            $selectedShareId = $managerA->get('selectedShareId');
            $rotatedRequestKey = $managerA->get('requestKey');
            $this->assertNotNull($issuedUrl);
            $this->assertStringStartsWith('data:image/png;base64,', (string) $issuedQr);

            // Set a pending password, then recover the active link so both url/qr and pending password exist together.
            $managerA->set('password', 'pending-next-password')
                ->assertSet('url', null)
                ->assertSet('qr', null)
                ->assertSet('selectedShareId', null)
                ->call('recover', $selectedShareId)
                ->assertHasNoErrors()
                ->call('showQr')
                ->assertHasNoErrors()
                ->assertSet('url', $issuedUrl)
                ->assertSet('selectedShareId', $selectedShareId)
                ->assertSet('password', 'pending-next-password');

            $eventA = 'customer-statement-dates-updated.customer_statement.'.$customerA->id;

            // Mismatched subjectId (Customer B's ID)
            $managerA->dispatch(
                $eventA,
                subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                subjectId: $customerB->id,
                publicId: $customerA->public_id,
                fromDate: '2026-09-01',
                toDate: '2026-09-30',
            )
                ->assertSet('from', '2026-01-01')
                ->assertSet('to', '2026-03-31')
                ->assertSet('url', $issuedUrl)
                ->assertSet('qr', $issuedQr)
                ->assertSet('selectedShareId', $selectedShareId);

            // Mismatched publicId
            $managerA->dispatch(
                $eventA,
                subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                subjectId: $customerA->id,
                publicId: $customerB->public_id,
                fromDate: '2026-09-01',
                toDate: '2026-09-30',
            )
                ->assertSet('from', '2026-01-01')
                ->assertSet('to', '2026-03-31')
                ->assertSet('url', $issuedUrl)
                ->assertSet('qr', $issuedQr)
                ->assertSet('selectedShareId', $selectedShareId);

            // Mismatched subjectType
            $managerA->dispatch(
                $eventA,
                subjectType: PublicShare::SUBJECT_SALES_INVOICE,
                subjectId: $customerA->id,
                publicId: $customerA->public_id,
                fromDate: '2026-09-01',
                toDate: '2026-09-30',
            )
                ->assertSet('from', '2026-01-01')
                ->assertSet('to', '2026-03-31')
                ->assertSet('url', $issuedUrl)
                ->assertSet('qr', $issuedQr)
                ->assertSet('selectedShareId', $selectedShareId);

            // Matching event with UNCHANGED dates preserves url, qr, selectedShareId, and manager state.
            $managerA->dispatch(
                $eventA,
                subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                subjectId: $customerA->id,
                publicId: $customerA->public_id,
                fromDate: ' 2026-01-01 ',
                toDate: '2026-03-31',
            )
                ->assertSet('from', '2026-01-01')
                ->assertSet('to', '2026-03-31')
                ->assertSet('requestKey', $rotatedRequestKey)
                ->assertSet('password', 'pending-next-password')
                ->assertSet('historyLoaded', true)
                ->assertSet('historyOpen', true)
                ->assertSet('url', $issuedUrl)
                ->assertSet('qr', $issuedQr)
                ->assertSet('selectedShareId', $selectedShareId);

            // Exact matching statement target with CHANGED dates updates from/to, clears displayed url/qr/selectedShareId,
            // retains requestKey, password, historyOpen, historyLoaded, and keeps the issued share active in history.
            $managerA->dispatch(
                $eventA,
                subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                subjectId: $customerA->id,
                publicId: $customerA->public_id,
                fromDate: '2026-02-01',
                toDate: '2026-02-28',
            )
                ->assertSet('from', '2026-02-01')
                ->assertSet('to', '2026-02-28')
                ->assertSet('requestKey', $rotatedRequestKey)
                ->assertSet('password', 'pending-next-password')
                ->assertSet('historyLoaded', true)
                ->assertSet('historyOpen', true)
                ->assertSetStrict('url', null)
                ->assertSetStrict('qr', null)
                ->assertSetStrict('selectedShareId', null);

            $issuedShare = PublicShare::where('company_id', $this->company->id)
                ->where('public_id', $selectedShareId)
                ->firstOrFail();
            $this->assertTrue($issuedShare->is_active);

            // Recovering from history restores the active link and preserves pending form settings.
            $managerA->call('recover', $selectedShareId)
                ->assertHasNoErrors()
                ->assertSet('url', $issuedUrl)
                ->assertSet('selectedShareId', $selectedShareId)
                ->assertSet('password', 'pending-next-password');
        } finally {
            config(['app.url' => $originalUrl]);
        }
    }

    public function test_manual_issuance_settings_changes_clear_displayed_output_without_revoking_while_unchanged_updates_retain_it(): void
    {
        $originalUrl = config('app.url');
        config(['app.url' => 'https://accounting.test']);

        try {
            $customer = $this->createCustomer('Manual');
            $invoice = $this->createPostedInvoice($customer, '2026-03-10');

            // 1. Customer Statement manual edits and no-op updates.
            $statementManager = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                'subjectId' => $customer->id,
                'initialFrom' => '2026-01-01',
                'initialTo' => '2026-03-31',
            ]);

            $html = $statementManager->html(false);
            $this->assertStringContainsString('wire:model.live="from"', $html);
            $this->assertStringContainsString('wire:model.live="to"', $html);

            $statementManager->set('password', 'manual-secret-1')
                ->call('create')
                ->assertHasNoErrors()
                ->call('showQr')
                ->assertHasNoErrors()
                ->call('loadHistory', true);

            $shareId = $statementManager->get('selectedShareId');
            $shareUrl = $statementManager->get('url');
            $shareQr = $statementManager->get('qr');
            $requestKey = $statementManager->get('requestKey');
            $this->assertNotNull($shareId);
            $this->assertNotNull($shareUrl);
            $this->assertStringStartsWith('data:image/png;base64,', (string) $shareQr);

            // Equivalent/unchanged updates and history disclosure toggling must retain displayed output.
            $statementManager
                ->set('from', ' 2026-01-01 ')
                ->set('to', '2026-03-31')
                ->set('locale', $statementManager->get('locale'))
                ->set('expiryDays', (string) $statementManager->get('expiryDays'))
                ->set('password', '')
                ->set('historyOpen', false)
                ->set('historyOpen', true)
                ->assertSet('url', $shareUrl)
                ->assertSet('qr', $shareQr)
                ->assertSet('selectedShareId', $shareId)
                ->assertSet('requestKey', $requestKey)
                ->assertSetStrict('password', null);

            // Manual edits to from, to, locale, expiryDays each clear url/qr/selectedShareId without revoking.
            $statementEdits = [
                ['from', '2026-02-01'],
                ['to', '2026-02-28'],
                ['locale', $statementManager->get('locale') === 'ar' ? 'en' : 'ar'],
                ['expiryDays', 14],
            ];

            foreach ($statementEdits as [$field, $newValue]) {
                $statementManager->set($field, $newValue)
                    ->assertSetStrict('url', null)
                    ->assertSetStrict('qr', null)
                    ->assertSetStrict('selectedShareId', null)
                    ->assertSet('historyLoaded', true)
                    ->assertSet('historyOpen', true)
                    ->assertSet('requestKey', $requestKey);

                $this->assertTrue(PublicShare::where('public_id', $shareId)->firstOrFail()->is_active);

                $statementManager->call('recover', $shareId)
                    ->assertHasNoErrors()
                    ->call('showQr')
                    ->assertHasNoErrors()
                    ->assertSet('url', $shareUrl)
                    ->assertSet('selectedShareId', $shareId);
            }

            // Clearing from to empty clears output; repeating empty when already null retains recovered output.
            $statementManager->set('from', '')
                ->assertSetStrict('from', null)
                ->assertSetStrict('url', null)
                ->assertSetStrict('qr', null)
                ->assertSetStrict('selectedShareId', null)
                ->call('recover', $shareId)
                ->call('showQr')
                ->set('from', '')
                ->assertSet('url', $shareUrl)
                ->assertSet('selectedShareId', $shareId);

            // Editing password to a non-empty value clears output while retaining password/history/requestKey.
            $statementManager->set('password', 'next-manual-pass-99')
                ->assertSetStrict('url', null)
                ->assertSetStrict('qr', null)
                ->assertSetStrict('selectedShareId', null)
                ->assertSet('password', 'next-manual-pass-99')
                ->assertSet('historyLoaded', true)
                ->assertSet('historyOpen', true)
                ->assertSet('requestKey', $requestKey);

            // 2. Non-statement (Invoice) manual edits to locale, expiryDays, and password.
            $invoiceManager = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_SALES_INVOICE,
                'subjectId' => $invoice->id,
            ]);

            $invoiceManager->call('create')
                ->assertHasNoErrors()
                ->call('showQr')
                ->assertHasNoErrors()
                ->call('loadHistory', true);

            $invoiceShareId = $invoiceManager->get('selectedShareId');
            $invoiceShareUrl = $invoiceManager->get('url');
            $invoiceRequestKey = $invoiceManager->get('requestKey');

            foreach ([
                ['locale', $invoiceManager->get('locale') === 'ar' ? 'en' : 'ar'],
                ['expiryDays', 10],
            ] as [$field, $newValue]) {
                $invoiceManager->set($field, $newValue)
                    ->assertSetStrict('url', null)
                    ->assertSetStrict('qr', null)
                    ->assertSetStrict('selectedShareId', null)
                    ->assertSet('historyLoaded', true)
                    ->assertSet('historyOpen', true)
                    ->assertSet('requestKey', $invoiceRequestKey);

                $this->assertTrue(PublicShare::where('public_id', $invoiceShareId)->firstOrFail()->is_active);

                $invoiceManager->call('recover', $invoiceShareId)
                    ->call('showQr')
                    ->assertSet('url', $invoiceShareUrl);
            }

            $invoiceManager->set('password', 'optional-invoice-pass')
                ->assertSetStrict('url', null)
                ->assertSetStrict('qr', null)
                ->assertSetStrict('selectedShareId', null)
                ->assertSet('password', 'optional-invoice-pass')
                ->assertSet('requestKey', $invoiceRequestKey);
        } finally {
            config(['app.url' => $originalUrl]);
        }
    }

    public function test_qr_requires_https_application_url_and_fails_closed_for_loopback_http(): void
    {
        $originalUrl = config('app.url');
        $customer = $this->createCustomer('QrOrigin');
        $this->createPostedInvoice($customer, '2026-03-10');

        try {
            // Loopback HTTP in local/testing allows managed share URL issuance, while QR generation strictly enforces HTTPS.
            config(['app.url' => 'http://127.0.0.1:8088']);

            $manager = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                'subjectId' => $customer->id,
                'initialFrom' => '2026-01-01',
                'initialTo' => '2026-03-31',
            ])
                ->set('password', 'loopback-qr-pass')
                ->call('create')
                ->assertHasNoErrors();

            $httpUrl = $manager->get('url');
            $this->assertStringStartsWith('http://127.0.0.1:8088/share/', (string) $httpUrl);

            $manager->call('showQr')
                ->assertSetStrict('qr', null)
                ->assertSet('url', $httpUrl)
                ->assertHasErrors('share')
                ->assertSee(__('sharing.issuance_unavailable'));

            try {
                app(PdfRendererService::class)->generateQrDataUri((string) $httpUrl);
                $this->fail('Non-HTTPS loopback URL unexpectedly produced a QR data URI.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('QR requires an application-owned HTTPS URL.', $exception->getMessage());
            }

            // Trusted HTTPS origin produces QR cleanly.
            config(['app.url' => 'https://accounting.test']);
            $httpsManager = Livewire::test(FinancialShareManager::class, [
                'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
                'subjectId' => $customer->id,
                'initialFrom' => '2026-01-01',
                'initialTo' => '2026-03-31',
            ])
                ->set('password', 'https-qr-pass')
                ->call('create')
                ->assertHasNoErrors()
                ->call('showQr')
                ->assertHasNoErrors();

            $this->assertStringStartsWith('https://accounting.test/share/', (string) $httpsManager->get('url'));
            $this->assertStringStartsWith('data:image/png;base64,', (string) $httpsManager->get('qr'));
        } finally {
            config(['app.url' => $originalUrl]);
        }
    }

    public function test_standalone_editable_dates_empty_string_normalization_and_expiry_days_clearing(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        Carbon::setTestNow(Carbon::parse('2026-05-10 12:00:00', 'UTC'));
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer, '2026-02-15');
        $this->createPostedInvoice($customer, '2026-04-15');

        $manager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-01-01',
            'initialTo' => '2026-03-31',
        ]);

        // Standalone from/to remain editable (not #[Reactive]-locked) and create uses standalone range.
        $manager->set('from', '2026-02-01')
            ->set('to', '2026-02-28')
            ->set('password', 'standalone-range-pass')
            ->set('locale', 'en')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSetStrict('password', null);

        $firstUrl = $manager->get('url');
        $this->post($firstUrl, ['password' => 'standalone-range-pass'])->assertRedirect();
        $json = $this->get($firstUrl.'?format=json')->assertOk()->json();
        $this->assertSame('2026-02-01', $json['document']['from_date']);
        $this->assertSame('2026-02-28', $json['document']['to_date']);

        // Clearing from & to to '' normalizes to null before validation and service (never literal '').
        $manager->set('from', '')
            ->set('to', '')
            ->assertSetStrict('from', null)
            ->assertSetStrict('to', null)
            ->set('password', 'cleared-dates-pass')
            ->call('create')
            ->assertHasNoErrors();

        $secondUrl = $manager->get('url');
        $this->post($secondUrl, ['password' => 'cleared-dates-pass'])->assertRedirect();
        $secondJson = $this->get($secondUrl.'?format=json')->assertOk()->json();
        $this->assertNull($secondJson['document']['from_date']);
        $this->assertSame('2026-05-10', $secondJson['document']['to_date']);

        // Clearing expiryDays to '' returns clean validation error rather than TypeError 500.
        $manager->set('expiryDays', '')
            ->assertSetStrict('expiryDays', null)
            ->set('password', 'another-pass-123')
            ->call('create')
            ->assertOk()
            ->assertHasErrors(['expiryDays']);
    }

    public function test_idempotency_retry_and_conflict_and_utc_expiry_and_password_clearing(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer, '2026-10-10');
        Carbon::setTestNow(Carbon::parse('2026-10-10 23:59:50', 'Asia/Hebron')->utc());

        $manager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-10-01',
            'initialTo' => '2026-10-10',
        ]);

        $initialKey = $manager->get('requestKey');
        $manager->set('expiryDays', 2)
            ->set('locale', 'en')
            ->set('password', 'retry-secret-pass')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSetStrict('password', null);

        $this->assertNotSame($initialKey, $manager->get('requestKey'));
        $share = PublicShare::where('company_id', $this->company->id)->firstOrFail();
        $this->assertSame($initialKey, $share->request_key);
        $this->assertSame(2 * 86400, $share->expires_at->timestamp - $share->issued_at->timestamp);

        // Retry with same requestKey + identical payload converges to same share without duplication.
        $retryManager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-10-01',
            'initialTo' => '2026-10-10',
        ]);
        $this->setLockedPropertyOnServerSideViaService($customer, $initialKey);

        // Conflicting intent with an already-used requestKey fails cleanly with share error and creates 0 new rows.
        // Simulate a client replaying the prior key via service-compatible state or a second manager hydrated before ack:
        $replay = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $customer->id,
            null,
            'retry-secret-pass',
            $initialKey,
            ['locale' => 'en', 'from' => '2026-10-01', 'to' => '2026-10-10'],
            2,
        );
        $this->assertSame($share->id, $replay['share']->id);
        $this->assertSame(1, PublicShare::where('company_id', $this->company->id)->count());

        // Locked requestKey cannot be tampered by client.
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $retryManager->set('requestKey', $initialKey);
    }

    private function setLockedPropertyOnServerSideViaService(Customer $customer, string $usedKey): void
    {
        // Verify FinancialShareManager refuses conflicting intent for a consumed requestKey when a conflicting call hits create().
        $component = new FinancialShareManager;
        $component->mount(PublicShare::SUBJECT_CUSTOMER_STATEMENT, $customer->id, '2026-10-01', '2026-10-20');
        $component->requestKey = $usedKey;
        $component->expiryDays = 2;
        $component->locale = 'en';
        $component->password = 'retry-secret-pass';
        $component->create();
        $this->assertTrue($component->getErrorBag()->has('share'));
        $this->assertSame(__('sharing.issuance_unavailable'), $component->getErrorBag()->first('share'));
        $this->assertSame(1, PublicShare::where('company_id', $this->company->id)->count());
    }

    public function test_inactive_customer_preserves_history_and_single_share_revoke_while_create_fails_canonically(): void
    {
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);

        $shareOne = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $customer->id,
            password: 'share-one-secret',
            scope: ['locale' => 'ar', 'from' => '2026-01-01', 'to' => '2026-12-31'],
            lifetimeDays: 7,
        )['share'];

        $shareTwo = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $customer->id,
            password: 'share-two-secret',
            scope: ['locale' => 'ar', 'from' => '2026-01-01', 'to' => '2026-12-31'],
            lifetimeDays: 7,
        )['share'];

        // Deactivate customer after issuance.
        $customer->update(['active' => false]);

        // Parent CustomerStatementView still loads and renders FinancialShareManager for authorized user.
        $statementPage = Livewire::test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertStatus(200);
        $this->assertStringContainsString(__('sharing.manage'), $statementPage->html(false));

        // FinancialShareManager shows preview refusal notice, opens history, revokes ONE share only, and refuses create.
        $manager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])
            ->assertViewHas('preview', null)
            ->assertViewHas('previewError', __('sharing.issuance_unavailable'));

        $manager->call('loadHistory')
            ->assertSet('historyLoaded', true)
            ->assertSet('historyOpen', true)
            ->assertSee($shareOne->public_id)
            ->assertSee($shareTwo->public_id);

        // Creating new share on inactive customer fails canonically with 0 new rows.
        $manager->set('password', 'inactive-create-pass')
            ->call('create')
            ->assertHasErrors('share')
            ->assertSet('url', null);
        $this->assertSame(2, PublicShare::where('company_id', $this->company->id)->count());

        // Revoking shareOne revokes ONLY shareOne; shareTwo remains active!
        $manager->call('revoke', $shareOne->public_id)->assertHasNoErrors();
        $this->assertFalse($shareOne->fresh()->is_active);
        $this->assertTrue($shareTwo->fresh()->is_active);
    }

    public function test_active_customer_single_share_revoke_preserves_other_selected_link_and_clears_when_revoking_selected(): void
    {
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);

        $older = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $customer->id,
            password: 'older-secret-pass',
            lifetimeDays: 7,
        )['share'];

        $manager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])
            ->set('password', 'current-secret-pass')
            ->call('create')
            ->assertHasNoErrors();

        $currentUrl = $manager->get('url');
        $currentId = $manager->get('selectedShareId');
        $this->assertNotNull($currentUrl);

        // Revoking the older share leaves the currently displayed share active and visible.
        $manager->call('revoke', $older->public_id)
            ->assertSet('url', $currentUrl)
            ->assertSet('selectedShareId', $currentId);
        $this->assertFalse($older->fresh()->is_active);
        $this->assertTrue(PublicShare::where('public_id', $currentId)->firstOrFail()->is_active);

        // Revoking the selected share clears url/qr/selectedShareId.
        $manager->call('revoke', $currentId)
            ->assertSet('url', null)
            ->assertSet('qr', null)
            ->assertSet('selectedShareId', null);
        $this->assertFalse(PublicShare::where('public_id', $currentId)->firstOrFail()->is_active);
    }

    public function test_permission_revocation_and_cross_tenant_isolation_are_enforced_live(): void
    {
        $customer = $this->createCustomer();
        $this->createPostedInvoice($customer);

        $actor = $this->customActor(['sales.document.share', 'sales.statement.view', 'customers.statement.view'], 'ShareActor');
        $role = $actor->roles()->firstOrFail();
        $this->activate($actor);

        $manager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ])->set('password', 'revoked-perm-pass');

        // Revoke customers.statement.view mid-session: mutations are denied 403.
        $role->revokePermissionTo('customers.statement.view');
        $manager->call('create')->assertForbidden();
        $this->assertSame(0, PublicShare::count());

        $role->givePermissionTo('customers.statement.view');
        $freshManager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ]);
        $role->revokePermissionTo('sales.document.share');
        $freshManager->call('loadHistory')->assertForbidden();

        // Cross-tenant deny: foreign customer / foreign share cannot be mounted or mutated.
        $this->activate($this->owner);
        app(CompanyContext::class)->clear();
        $foreignOwner = User::factory()->create();
        $foreignCompany = app(CreateCompanyAction::class)->execute($foreignOwner, [
            'name_ar' => 'شركة أجنبية',
            'name_en' => 'Foreign Co',
            'base_currency_code' => 'ILS',
        ]);
        $this->actingAs($foreignOwner);
        app(CompanyContext::class)->setCompany($foreignCompany, $foreignOwner);
        $foreignCustomer = Customer::create([
            'company_id' => $foreignCompany->id,
            'name_ar' => 'عميل أجنبي',
            'name_en' => 'Foreign Customer',
            'active' => true,
            'created_by' => $foreignOwner->id,
        ]);
        $foreignShare = app(PublicShareService::class)->createShare(
            $foreignCompany,
            $foreignOwner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $foreignCustomer->id,
            password: 'foreign-secret-pass',
        )['share'];

        $this->activate($this->owner);
        Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $foreignCustomer->id,
        ])->assertNotFound();

        $ownManager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
        ]);
        $ownManager->call('revoke', $foreignShare->public_id)->assertNotFound();
        $this->assertTrue(PublicShare::withoutGlobalScopes()->findOrFail($foreignShare->id)->is_active);
    }

    #[DataProvider('locales')]
    public function test_unique_ids_single_history_rpc_open_state_dedup_errors_and_locale_parity(string $locale): void
    {
        app()->setLocale($locale);
        $this->owner->update(['locale' => $locale]);
        $this->activate($this->owner->fresh());

        $customer = $this->createCustomer();
        $invoice = $this->createPostedInvoice($customer);

        // Full page HTTP render via route verifies layout + CustomerStatementView + FinancialShareManager together.
        $httpHtml = $this->get(route('customers.statement', [
            'publicId' => $customer->public_id,
            'from' => '2026-01-01',
            'to' => '2026-12-31',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"', $httpHtml);
        $this->assertAllElementIdsUnique($httpHtml);

        // Render two different FinancialShareManager instances together (statement + invoice) and verify zero ID collisions.
        $statementManager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            'subjectId' => $customer->id,
            'initialFrom' => '2026-01-01',
            'initialTo' => '2026-12-31',
        ]);
        $invoiceManager = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_SALES_INVOICE,
            'subjectId' => $invoice->id,
        ]);

        $combinedHtml = $statementManager->html(false)."\n".$invoiceManager->html(false);
        $this->assertAllElementIdsUnique($combinedHtml);

        // Single history RPC: <summary> has no wire:click="loadHistory"; only @toggle triggers loadHistory once.
        $initialStatementHtml = $statementManager->html(false);
        $this->assertStringNotContainsString('wire:click="loadHistory"', $initialStatementHtml);
        $this->assertStringContainsString('$wire.loadHistory()', $initialStatementHtml);
        $this->assertStringNotContainsString('sharing.no_shares', $initialStatementHtml);
        $this->assertStringContainsString(__('sharing.no_shares', [], $locale), $initialStatementHtml);

        // Opening history sets historyOpen = true and outputs <details ... open> across morphs.
        $statementManager->call('loadHistory')
            ->assertSet('historyLoaded', true)
            ->assertSet('historyOpen', true);
        $openedXpath = $this->xpath($statementManager->html(false));
        $detailsNode = $openedXpath->query('//details')->item(0);
        $this->assertInstanceOf(DOMElement::class, $detailsNode);
        $this->assertTrue($detailsNode->hasAttribute('open'));

        // Parent event update while open preserves open state in server HTML.
        $statementManager->dispatch(
            'customer-statement-dates-updated.customer_statement.'.$customer->id,
            subjectType: PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            subjectId: $customer->id,
            publicId: $customer->public_id,
            fromDate: '2026-02-01',
            toDate: '2026-12-31',
        );
        $afterSyncXpath = $this->xpath($statementManager->html(false));
        $afterSyncDetails = $afterSyncXpath->query('//details')->item(0);
        $this->assertInstanceOf(DOMElement::class, $afterSyncDetails);
        $this->assertTrue($afterSyncDetails->hasAttribute('open'));

        // Validation error appears ONCE adjacent to field (not duplicated at bottom), with aria-invalid & aria-describedby.
        $statementManager->set('password', 'short')
            ->call('create')
            ->assertHasErrors(['password']);
        $errorBagMessage = $statementManager->errors()->first('password');
        $errorHtml = $statementManager->html(false);
        $this->assertSame(1, substr_count($errorHtml, e($errorBagMessage)));

        $errorXpath = $this->xpath($errorHtml);
        $passwordInput = $errorXpath->query('//input[@autocomplete="new-password"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $passwordInput);
        $this->assertSame('true', $passwordInput->getAttribute('aria-invalid'));
        $describedBy = $passwordInput->getAttribute('aria-describedby');
        $this->assertNotSame('', $describedBy);
        $this->assertNotNull($errorXpath->query('//*[@id="'.$describedBy.'"]')->item(0));
        $passwordId = $passwordInput->getAttribute('id');
        $this->assertNotNull($errorXpath->query('//label[@for="'.$passwordId.'"]')->item(0));
    }

    #[DataProvider('locales')]
    public function test_customer_statement_view_translates_currency_allocation_in_ar_and_en(string $locale): void
    {
        app()->setLocale($locale);
        $this->owner->update(['locale' => $locale]);
        $this->activate($this->owner->fresh());

        $customer = $this->createCustomer('FX-'.$locale);
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'currency_code' => 'USD',
            'exchange_rate' => '3.5',
            'issue_date' => '2026-03-15',
            'lines' => [
                [
                    'item_description' => 'Cross-currency statement item',
                    'quantity' => '2',
                    'unit_price' => '50',
                ],
            ],
        ]);
        $invoice = app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-03-20',
            'payment_method' => 'cash',
            'amount' => '330',
            'exchange_rate' => '1',
            'idempotency_key' => 'stmt-alloc-'.$locale,
            'allocations' => [
                [
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => '100',
                    'payment_currency_amount' => '330',
                ],
            ],
        ]);

        $expectedLabel = $locale === 'ar' ? 'تخصيص عملة' : 'Currency allocation';
        $this->assertSame($expectedLabel, __('sales.statement_type_currency_allocation', [], $locale));

        Livewire::withQueryParams(['from' => '2026-03-01', 'to' => '2026-03-31'])
            ->test(CustomerStatementView::class, ['publicId' => $customer->public_id])
            ->assertOk()
            ->assertSee($expectedLabel)
            ->assertDontSee('sales.statement_type_currency_allocation');

        $this->get(route('customers.statement', [
            'publicId' => $customer->public_id,
            'from' => '2026-03-01',
            'to' => '2026-03-31',
        ]))
            ->assertOk()
            ->assertSee($expectedLabel)
            ->assertDontSee('sales.statement_type_currency_allocation');
    }

    /** @return array<string, mixed>|null */
    private function extractChildSnapshot(string $html, string $componentName): ?array
    {
        if (! preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches)) {
            return null;
        }
        foreach ($matches[1] as $encoded) {
            $decoded = json_decode(htmlspecialchars_decode($encoded, ENT_QUOTES), true);
            if (is_array($decoded) && ($decoded['memo']['name'] ?? null) === $componentName) {
                return $decoded;
            }
        }

        return null;
    }

    private function assertAllElementIdsUnique(string $html): void
    {
        $xpath = $this->xpath($html);
        $seen = [];
        foreach ($xpath->query('//*[@id]') as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            $id = $element->getAttribute('id');
            $this->assertArrayNotHasKey($id, $seen, "Duplicate HTML id [{$id}] found.");
            $seen[$id] = true;
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }
}

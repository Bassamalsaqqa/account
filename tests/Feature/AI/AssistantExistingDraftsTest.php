<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\UpdateQuotationAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\ExistingDrafts;
use App\Application\AI\Records\SalesDrafts;
use App\Application\Commands\SalesInvoiceCommands;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\PostingBatch;
use App\Models\ProductUnit;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantExistingDraftsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['protocol_version' => 1, 'record_version' => 1];

    private const LINE = ['product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => null, 'tax_code' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true]);
    }

    /** @param array<string,mixed> $data */
    private function requestRecord(string $verb, array $data = []): TestResponse
    {
        return $this->api('records/'.$verb, self::VERSION + $data);
    }

    /** @param array<string,mixed>|null $form
     * @return array{review:array<string,mixed>,saved:array<string,mixed>,form:array<string,mixed>} */
    private function commitDraft(string $action, ?array $form = null): array
    {
        $form ??= [
            'customer' => 'Al Nada Books',
            'document_locale' => 'en',
            'lines' => [self::LINE],
        ] + ($action === 'sale.draft' ? ['warehouse' => null, 'due_date' => null] : ['expiry_date' => null]);

        $review = $this->requestRecord('prepare', [
            'action' => $action,
            'form' => $form,
            'request_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('kind', 'record_review')->json();

        $eventData = self::VERSION + [
            'request_key' => (string) Str::uuid(),
            'client_event_id' => (string) Str::uuid(),
        ] + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);
        $event = $eventData + ['payload_digest' => Json::computeDigest($eventData)];

        $saved = $this->requestRecord('confirm', $event)
            ->assertOk()
            ->assertJsonPath('kind', 'record_result')
            ->assertJsonPath('state', 'saved')
            ->json();

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        return compact('review', 'saved', 'form');
    }

    private function identity(?User $actor = null): AssistantIdentity
    {
        $user = $actor ?? $this->owner;
        app(CompanyContext::class)->setCompany($this->company, $user);
        $this->actingAs($user);
        request()->setUserResolver(fn () => $user);
        request()->setLaravelSession(session()->driver());

        return AssistantIdentity::http(request());
    }

    public function test_discovery_requires_create_and_edit_grants_and_view_only_needs_view(): void
    {
        $who = $this->identity();
        $service = app(ExistingDrafts::class);
        foreach ([
            'sale.edit' => ['sales.invoice', 'sales.invoice.edit_draft'],
            'quotation.edit' => ['sales.quote', 'sales.quote.edit'],
        ] as $action => [$prefix, $edit]) {
            $view = ['customers.view', $prefix.'.view'];
            $work = [...$view, 'ai.assistant.use', 'ai.sales.use', $prefix.'.create', $edit];
            self::assertSame([$action], $service->available($who, $view, true));
            self::assertSame([$action], $service->available($who, $work));
            foreach ($work as $grant) {
                self::assertSame([], $service->available($who, array_values(array_diff($work, [$grant]))));
            }
        }
    }

    public function test_open_and_prepare_reuse_sealed_receipt_without_posting_or_numbering(): void
    {
        foreach (['inclusive', 'exclusive'] as $mode) {
            TaxRate::create([
                'company_id' => $this->company->id,
                'code' => $mode,
                'name_ar' => $mode,
                'calculation' => $mode,
                'active' => true,
                'rate' => '16',
            ]);
        }

        $sale = $this->commitDraft('sale.draft');
        $quote = $this->commitDraft('quotation.draft');
        $effects = static fn (): array => [
            Quotation::count(),
            SalesInvoice::count(),
            StockMovement::count(),
            PostingBatch::count(),
            DocumentSequence::orderBy('id')->pluck('next_number')->all(),
        ];
        $before = $effects();

        $who = $this->identity();
        $service = app(ExistingDrafts::class);

        DB::transaction(function () use ($who, $service, $sale, $quote): void {
            $openedSale = $service->open($who, 'sale.edit', $sale['saved']['operation_ref']);
            self::assertSame('sale.edit', $openedSale['action']);
            self::assertSame([
                'id' => $sale['saved']['record']['id'],
                'number' => null,
                'operation_ref' => $sale['saved']['operation_ref'],
            ], $openedSale['source']);
            self::assertSame($sale['review']['terms'], $openedSale['terms']);

            $proposedSale = [
                'lines' => [
                    ['tax_code' => 'inclusive', 'quantity' => '2'] + self::LINE,
                    ['product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => '1.02', 'tax_code' => 'exclusive'],
                ],
                'warehouse' => $this->warehouse->code,
                'due_date' => now($this->company->timezone)->addDays(7)->toDateString(),
            ] + $openedSale['terms']['form'];

            $prepared = $service->prepare($who, 'sale.edit', [
                'source' => $sale['saved']['operation_ref'],
                'proposed' => $proposedSale,
            ]);
            self::assertSame('sale.edit', $prepared['action']);
            self::assertSame($openedSale['source'], $prepared['terms']['source']);
            self::assertSame($sale['review']['terms'], $prepared['terms']['before']);
            self::assertSame('52.04', $prepared['terms']['after']['subtotal']);
            self::assertSame('6.90', $prepared['terms']['after']['lines'][0]['tax_amount']);
            self::assertSame('7.23', $prepared['terms']['after']['tax_amount']);
            self::assertSame('52.37', $prepared['terms']['after']['total']);
            self::assertSame(
                SalesDrafts::receiptEvidence($prepared['private']['proposed']),
                ExistingDrafts::receiptEvidence($prepared),
            );
            self::assertSame($prepared, $service->prepare($who, 'sale.edit', [
                'source' => $sale['saved']['operation_ref'],
                'proposed' => $proposedSale,
            ]));

            $openedQuote = $service->open($who, 'quotation.edit', $quote['saved']['operation_ref']);
            self::assertSame('quotation.edit', $openedQuote['action']);
            self::assertSame($quote['saved']['record']['number'], $openedQuote['source']['number']);
            self::assertSame($quote['review']['terms'], $openedQuote['terms']);

            $proposedQuote = ['document_locale' => 'ar'] + $openedQuote['terms']['form'];
            $preparedQuote = $service->prepare($who, 'quotation.edit', [
                'source' => $quote['saved']['operation_ref'],
                'proposed' => $proposedQuote,
            ]);
            self::assertSame('ar', $preparedQuote['terms']['after']['form']['document_locale']);
            self::assertSame($quote['saved']['record']['number'], $preparedQuote['terms']['source']['number']);
            self::assertNull($preparedQuote['private']['draft_revision']);
        });

        self::assertSame($before, $effects());
    }

    public function test_open_requires_transaction_and_rejects_wrong_scope_and_changed_or_non_draft_records(): void
    {
        $sale = $this->commitDraft('sale.draft');
        $quote = $this->commitDraft('quotation.draft');
        $who = $this->identity();
        $service = app(ExistingDrafts::class);

        // RefreshDatabase wraps the fixture connection. Use a separate connection
        // to verify that the guard rejects a caller with no active transaction.
        $default = DB::getDefaultConnection();
        config(['database.connections.draft_guard' => config('database.connections.'.$default)]);
        DB::setDefaultConnection('draft_guard');
        try {
            self::assertSame(0, DB::transactionLevel());
            $service->open($who, 'sale.edit', $sale['saved']['operation_ref']);
            self::fail('Expected AuthorizationException outside transaction.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('draft_guard');
        }

        // Cross-action family rejected
        DB::transaction(function () use ($who, $service, $sale, $quote): void {
            foreach ([
                ['quotation.edit', $sale['saved']['operation_ref']],
                ['sale.edit', $quote['saved']['operation_ref']],
                ['sale.edit', (string) Str::uuid()],
            ] as [$action, $ref]) {
                try {
                    $service->open($who, $action, $ref);
                    self::fail('Expected AuthorizationException for mismatched or unknown source.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        });

        // Cross-company actor rejected
        app(CompanyContext::class)->clear();
        $otherUser = User::factory()->create(['locale' => 'en']);
        $otherCompany = app(CreateCompanyAction::class)->execute($otherUser, [
            'name_ar' => 'شركة أخرى',
            'name_en' => 'Other company',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($otherCompany, $otherUser);
        $this->actingAs($otherUser);
        request()->setUserResolver(fn () => $otherUser);
        request()->setLaravelSession(session()->driver());
        $otherWho = AssistantIdentity::http(request());
        DB::transaction(function () use ($otherWho, $service, $sale): void {
            try {
                $service->open($otherWho, 'sale.edit', $sale['saved']['operation_ref']);
                self::fail('Expected AuthorizationException for cross-company actor.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        });

        // Manually modified quotation rejected
        $who = $this->identity();
        $quotation = Quotation::where('company_id', $this->company->id)
            ->where('public_id', $quote['saved']['record']['id'])
            ->firstOrFail();
        app(UpdateQuotationAction::class)->execute($quotation, $this->owner, ['notes' => 'Manual edit']);
        DB::transaction(function () use ($who, $service, $quote): void {
            try {
                $service->open($who, 'quotation.edit', $quote['saved']['operation_ref']);
                self::fail('Expected InvalidArgumentException for manually edited quotation.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        // Manually modified sale draft rejected
        $invoice = SalesInvoice::where('company_id', $this->company->id)
            ->where('public_id', $sale['saved']['record']['id'])
            ->firstOrFail();
        app(SalesInvoiceCommands::class)->update($invoice, $this->owner, ['notes' => 'Manual edit'], 'manual-edit-key');
        DB::transaction(function () use ($who, $service, $sale): void {
            try {
                $service->open($who, 'sale.edit', $sale['saved']['operation_ref']);
                self::fail('Expected InvalidArgumentException for manually edited sale draft.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        // Posted sale draft rejected
        $postedSale = $this->commitDraft('sale.draft');
        $postedInvoice = SalesInvoice::where('company_id', $this->company->id)
            ->where('public_id', $postedSale['saved']['record']['id'])
            ->firstOrFail();
        app(PostSalesInvoiceAction::class)->execute($postedInvoice, $this->owner);
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $postedSale): void {
            try {
                $service->open($who, 'sale.edit', $postedSale['saved']['operation_ref']);
                self::fail('Expected InvalidArgumentException for posted sale.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_open_rejects_prior_day_draft_and_revoked_grants(): void
    {
        $sale = $this->commitDraft('sale.draft');
        $quote = $this->commitDraft('quotation.draft');

        $this->travel(1)->days();
        $who = $this->identity();
        $service = app(ExistingDrafts::class);
        DB::transaction(function () use ($who, $service, $sale): void {
            try {
                $service->open($who, 'sale.edit', $sale['saved']['operation_ref']);
                self::fail('Expected stale review for prior-day draft.');
            } catch (AssistantFault $e) {
                self::assertSame(409, $e->status);
                self::assertSame('STALE_REVIEW', $e->reason);
            }
        });

        $this->travelBack();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('sales.invoice.edit_draft');
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $sale): void {
            try {
                $service->open($who, 'sale.edit', $sale['saved']['operation_ref']);
                self::fail('Expected AuthorizationException when edit_draft grant is revoked.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        });

        $role->revokePermissionTo('sales.quote.create');
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $quote): void {
            try {
                $service->open($who, 'quotation.edit', $quote['saved']['operation_ref']);
                self::fail('Expected AuthorizationException when create grant is revoked.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_prepare_forbids_customer_change_sale_locale_change_remapped_selectors_and_malformed_forms(): void
    {
        $sale = $this->commitDraft('sale.draft');
        $otherCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'زبون آخر',
            'name_en' => 'Other Customer',
            'preferred_locale' => 'en',
            'created_by' => $this->owner->id,
        ]);

        $who = $this->identity();
        $service = app(ExistingDrafts::class);
        $base = $sale['review']['terms']['form'];

        DB::transaction(function () use ($who, $service, $sale, $base, $otherCustomer): void {
            foreach ([
                ['source' => 'not-a-uuid', 'proposed' => $base],
                ['source' => $sale['saved']['operation_ref'], 'proposed' => $base, 'extra' => true],
                ['source' => $sale['saved']['operation_ref'], 'proposed' => ['customer' => $otherCustomer->name_en] + $base],
                ['source' => $sale['saved']['operation_ref'], 'proposed' => ['document_locale' => 'ar'] + $base],
                ['source' => $sale['saved']['operation_ref'], 'proposed' => ['lines' => []] + $base],
                ['source' => $sale['saved']['operation_ref'], 'proposed' => ['lines' => array_fill(0, 13, self::LINE)] + $base],
            ] as $bad) {
                try {
                    $service->prepare($who, 'sale.edit', $bad);
                    self::fail('Unexpectedly accepted invalid edit form.');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        });

        // Silent product selector remapping rejected (unit_code null so target product resolves cleanly)
        $nullUnitSale = $this->commitDraft('sale.draft', [
            'customer' => 'Al Nada Books',
            'document_locale' => 'en',
            'warehouse' => null,
            'due_date' => null,
            'lines' => [['unit_code' => null] + self::LINE],
        ]);
        $oldSku = $this->products[0]->sku;
        $this->products[0]->update(['sku' => 'ST-301-OLD']);
        $this->products[1]->update(['sku' => $oldSku]);
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $nullUnitSale): void {
            try {
                $service->prepare($who, 'sale.edit', [
                    'source' => $nullUnitSale['saved']['operation_ref'],
                    'proposed' => $nullUnitSale['review']['terms']['form'],
                ]);
                self::fail('Expected InvalidArgumentException for remapped product SKU.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        // Restore product SKUs and test default warehouse remapping
        $this->products[1]->update(['sku' => 'ST-302']);
        $this->products[0]->update(['sku' => $oldSku]);
        $secondWarehouse = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WH-2',
            'name_ar' => 'مستودع ٢',
            'name_en' => 'Warehouse 2',
            'active' => true,
            'is_default' => false,
            'is_transit' => false,
            'created_by' => $this->owner->id,
        ]);
        DB::table('company_inventory_settings')
            ->where('company_id', $this->company->id)
            ->update(['default_warehouse_id' => $secondWarehouse->id]);
        DB::transaction(function () use ($who, $service, $sale, $base): void {
            try {
                $service->prepare($who, 'sale.edit', [
                    'source' => $sale['saved']['operation_ref'],
                    'proposed' => $base,
                ]);
                self::fail('Expected InvalidArgumentException for remapped default warehouse.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        // Restore default warehouse and test tax code remapping on a new tax-bearing draft
        DB::table('company_inventory_settings')
            ->where('company_id', $this->company->id)
            ->update(['default_warehouse_id' => $this->warehouse->id]);
        $taxA = TaxRate::create([
            'company_id' => $this->company->id,
            'code' => 'VAT-MAP',
            'name_ar' => 'ضريبة أ',
            'calculation' => 'exclusive',
            'active' => true,
            'rate' => '16',
        ]);
        $taxed = $this->commitDraft('sale.draft', [
            'customer' => 'Al Nada Books',
            'document_locale' => 'en',
            'warehouse' => null,
            'due_date' => null,
            'lines' => [['tax_code' => 'VAT-MAP'] + self::LINE],
        ]);
        $taxA->update(['code' => 'VAT-OLD', 'active' => false]);
        TaxRate::create([
            'company_id' => $this->company->id,
            'code' => 'VAT-MAP',
            'name_ar' => 'ضريبة ب',
            'calculation' => 'exclusive',
            'active' => true,
            'rate' => '16',
        ]);
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $taxed): void {
            try {
                $service->prepare($who, 'sale.edit', [
                    'source' => $taxed['saved']['operation_ref'],
                    'proposed' => $taxed['review']['terms']['form'],
                ]);
                self::fail('Expected InvalidArgumentException for remapped tax code.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_same_alternate_unit_cannot_silently_change_the_base_quantity_during_an_edit(): void
    {
        $mapping = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->products[0]->id,
            'unit_id' => $this->products[2]->base_unit_id,
            'is_base' => false, 'is_default_sale' => false, 'is_default_purchase' => false,
            'conversion_to_base' => '12', 'active' => true,
        ]);
        $form = ['customer' => 'Al Nada Books', 'document_locale' => 'en',
            'lines' => [['unit_code' => 'test-box', 'unit_price' => '300.00'] + self::LINE]];
        $drafts = [
            'sale.edit' => $this->commitDraft('sale.draft', $form + ['warehouse' => null, 'due_date' => null]),
            'quotation.edit' => $this->commitDraft('quotation.draft', $form + ['expiry_date' => null]),
        ];
        $who = $this->identity();
        $service = app(ExistingDrafts::class);
        foreach ($drafts as $action => $draft) {
            $field = $action === 'sale.edit' ? 'due_date' : 'expiry_date';
            $proposal = ['source' => $draft['saved']['operation_ref'],
                'proposed' => [$field => now($this->company->timezone)->addDay()->toDateString()] + $draft['form']];
            DB::table('product_units')->where('id', $mapping->id)->update(['conversion_to_base' => '12']);
            self::assertSame($action, $service->prepare($who, $action, $proposal)['action']);
            DB::table('product_units')->where('id', $mapping->id)->update(['conversion_to_base' => '24']);
            try {
                $service->prepare($who, $action, $proposal);
                self::fail('An unchanged unit must retain the reviewed conversion ratio.');
            } catch (AssistantFault $e) {
                self::assertSame('STALE_REVIEW', $e->reason);
            }
        }
    }

    public function test_prepare_forbids_remapped_unit_code_and_manual_price_without_grant(): void
    {
        $sale = $this->commitDraft('sale.draft');
        $oldUnit = Unit::where('company_id', $this->company->id)->where('code', 'test-ream')->firstOrFail();
        $oldUnit->update(['code' => 'test-ream-old', 'active' => false]);
        $newUnit = Unit::create([
            'company_id' => $this->company->id,
            'code' => 'test-ream',
            'name_en' => 'ream',
            'name_ar' => 'رزمة',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);
        $newMapping = ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->products[0]->id,
            'unit_id' => $newUnit->id,
            'is_base' => false,
            'is_default_sale' => false,
            'is_default_purchase' => false,
            'conversion_to_base' => '1',
            'active' => true,
        ]);

        $who = $this->identity();
        $service = app(ExistingDrafts::class);
        $base = $sale['review']['terms']['form'];
        DB::transaction(function () use ($who, $service, $sale, $base): void {
            try {
                $service->prepare($who, 'sale.edit', [
                    'source' => $sale['saved']['operation_ref'],
                    'proposed' => $base,
                ]);
                self::fail('Expected InvalidArgumentException for remapped unit code.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        // Restore unit and verify manual price requires sales.invoice.change_price
        $newMapping->delete();
        $newUnit->delete();
        $oldUnit->update(['code' => 'test-ream', 'active' => true]);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.change_price');
        $who = $this->identity();
        $manualForm = ['lines' => [['unit_price' => '24.99'] + self::LINE]] + $base;
        DB::transaction(function () use ($who, $service, $sale, $manualForm): void {
            try {
                $service->prepare($who, 'sale.edit', [
                    'source' => $sale['saved']['operation_ref'],
                    'proposed' => $manualForm,
                ]);
                self::fail('Expected AuthorizationException for manual price without grant.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_lifecycle_allows_view_only_recovery_and_rejects_mismatched_source_record(): void
    {
        $sale = $this->commitDraft('sale.draft');
        $who = $this->identity();
        $service = app(ExistingDrafts::class);

        $proposal = ['source' => $sale['saved']['operation_ref'], 'proposed' => $sale['review']['terms']['form']];
        $proposal['proposed']['lines'][0]['quantity'] = '3';
        $prepared = DB::transaction(fn () => $service->prepare($who, 'sale.edit', $proposal));
        $evidence = ExistingDrafts::receiptEvidence($prepared);
        config(['assistant_platform.drafts_enabled' => true]);
        $version = ['protocol_version' => 1, 'draft_version' => 1];
        $review = $this->api('drafts/prepare', $version + ['request_key' => (string) Str::uuid(),
            'action' => 'sale.edit', 'form' => $proposal])->assertOk()->json();
        $confirm = $version + ['request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);
        $record = $this->api('drafts/confirm', $confirm + ['payload_digest' => Json::computeDigest($confirm)])->assertOk()->json('record');
        self::assertSame($sale['saved']['record'], $record);
        $this->identity();

        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('ai.sales.use');
        $role->revokePermissionTo('sales.invoice.create');
        $role->revokePermissionTo('sales.invoice.edit_draft');
        $who = $this->identity();

        DB::transaction(function () use ($who, $service, $prepared, $record, $evidence): void {
            self::assertSame('draft', $service->lifecycle($who, 'sale.edit', $prepared['terms'], $record, $evidence));
            try {
                $service->lifecycle($who, 'sale.edit', $prepared['terms'], ['id' => (string) Str::ulid(), 'number' => null], $evidence);
                self::fail('Expected InvalidArgumentException for mismatched record.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });

        $role->revokePermissionTo('sales.invoice.view');
        $who = $this->identity();
        DB::transaction(function () use ($who, $service, $prepared, $record, $evidence): void {
            try {
                $service->lifecycle($who, 'sale.edit', $prepared['terms'], $record, $evidence);
                self::fail('Expected AuthorizationException when view grant is revoked.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        });
    }
}

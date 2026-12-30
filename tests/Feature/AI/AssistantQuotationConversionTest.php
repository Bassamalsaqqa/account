<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\QuotationConversion;
use App\Application\AI\Records\RecordApproval;
use App\Models\CompanyInventorySettings;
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
use App\Support\Tenancy\CompanyScope;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantQuotationConversionTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private function identity(): AssistantIdentity
    {
        $this->assistantSaleFixture();
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());

        return AssistantIdentity::http(request());
    }

    /** @param array<string,mixed> $quote */
    private function approval(AssistantIdentity $who, array $quote, string $key): RecordApproval
    {
        $reflection = new ReflectionClass(RecordApproval::class);
        /** @var RecordApproval $approval */
        $approval = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($approval, $who, $quote, $key);

        return $approval;
    }

    private function channelIdentity(string $channel): AssistantIdentity
    {
        $reflection = new ReflectionClass(AssistantIdentity::class);
        /** @var AssistantIdentity $identity */
        $identity = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($identity, $this->company, $this->owner, $channel, 'test-binding');

        return $identity;
    }

    /** @param array<string,mixed> $overrides */
    private function acceptedQuote(array $overrides = [], bool $accept = true): Quotation
    {
        $today = Carbon::today($this->company->timezone);
        $data = $overrides + [
            'customer_id' => $this->customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'issue_date' => $today->toDateString(),
            'expiry_date' => $today->copy()->addDays(7)->toDateString(),
            'document_locale' => 'en',
            'include_product_images' => false,
            'lines' => [
                [
                    'product_id' => $this->products[0]->id,
                    'product_unit_id' => ProductUnit::where('company_id', $this->company->id)
                        ->where('product_id', $this->products[0]->id)
                        ->where('is_default_sale', true)
                        ->value('id'),
                    'item_description' => 'A4 paper',
                    'quantity' => '2',
                    'unit_price' => '25.00',
                ],
            ],
        ];

        $quotation = app(CreateQuotationAction::class)->execute($this->company, $this->owner, $data);
        if ($accept) {
            $quotation->transition(Quotation::STATUS_SENT, $this->owner);
            $quotation->transition(Quotation::STATUS_ACCEPTED, $this->owner);
        }

        return $quotation->fresh(['lines']);
    }

    public function test_normalize_enforces_strict_keys_types_and_limits(): void
    {
        self::assertSame(
            ['quotation_number' => '00042', 'warehouse' => 'WH-MAIN'],
            QuotationConversion::normalize(['quotation_number' => ' 00042 ', 'warehouse' => ' WH-MAIN '])
        );
        self::assertSame(
            ['quotation_number' => str_repeat('Q', 64), 'warehouse' => null],
            QuotationConversion::normalize(['quotation_number' => str_repeat('Q', 64), 'warehouse' => null])
        );

        foreach ([
            [],
            ['quotation_number' => 'Q-1'],
            ['quotation_number' => 'Q-1', 'warehouse' => null, 'extra' => 'x'],
            ['quotation_number' => '', 'warehouse' => null],
            ['quotation_number' => '   ', 'warehouse' => null],
            ['quotation_number' => 123, 'warehouse' => null],
            ['quotation_number' => "Q-1\n", 'warehouse' => null],
            ['quotation_number' => str_repeat('Q', 65), 'warehouse' => null],
            ['quotation_number' => 'Q-1', 'warehouse' => ''],
            ['quotation_number' => 'Q-1', 'warehouse' => 12],
            ['quotation_number' => 'Q-1', 'warehouse' => str_repeat('W', 201)],
        ] as $invalid) {
            try {
                QuotationConversion::normalize($invalid);
                self::fail('Expected InvalidArgumentException for invalid form.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_discovery_and_authorization_require_exact_work_and_recovery_grants(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $view = ['customers.view', 'sales.quote.view', 'sales.invoice.view'];
        $work = [...$view, 'ai.assistant.use', 'ai.sales.use', 'sales.quote.convert', 'sales.invoice.create'];

        self::assertSame(['quotation.convert'], $service->available($who, $view, true));
        self::assertSame(['quotation.convert'], $service->available($who, $work));
        self::assertSame([], $service->available($this->channelIdentity('messaging'), $work));
        self::assertSame([], $service->available($this->channelIdentity('messaging'), $view, true));

        foreach ($work as $grant) {
            self::assertSame([], $service->available($who, array_values(array_diff($work, [$grant]))));
        }
        foreach ($view as $grant) {
            self::assertSame([], $service->available($who, array_values(array_diff($view, [$grant])), true));
        }

        $quote = $this->acceptedQuote();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('sales.quote.convert');

        try {
            $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
            self::fail('Expected AuthorizationException without sales.quote.convert.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $role->givePermissionTo('sales.quote.convert');
        DB::table('company_user')->where('company_id', $this->company->id)->where('user_id', $this->owner->id)->update(['status' => 'inactive']);
        $this->expectException(AuthorizationException::class);
        $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
    }

    public function test_preview_returns_exact_terms_using_stored_snapshots_with_no_side_effects(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $inclusive = TaxRate::create([
            'company_id' => $this->company->id, 'code' => 'VAT_INC', 'name_ar' => 'شامل',
            'calculation' => TaxRate::CALC_INCLUSIVE, 'active' => true, 'rate' => '16',
        ]);
        $exclusive = TaxRate::create([
            'company_id' => $this->company->id, 'code' => 'VAT_EXC', 'name_ar' => 'غير شامل',
            'calculation' => TaxRate::CALC_EXCLUSIVE, 'active' => true, 'rate' => '16',
        ]);
        $carton = Unit::create([
            'company_id' => $this->company->id, 'code' => 'test-carton', 'name_ar' => 'كرتونة',
            'name_en' => 'Carton', 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true,
        ]);
        $cartonMapping = ProductUnit::create([
            'company_id' => $this->company->id, 'product_id' => $this->products[0]->id, 'unit_id' => $carton->id,
            'conversion_to_base' => '4', 'active' => true,
        ]);
        $notebookMappingId = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $this->products[1]->id)->where('is_default_sale', true)->value('id');

        $quote = $this->acceptedQuote([
            'lines' => [
                [
                    'product_id' => $this->products[0]->id,
                    'product_unit_id' => $cartonMapping->id,
                    'item_description' => 'A4 paper',
                    'quantity' => '1',
                    'unit_price' => '50.00',
                    'tax_rate_id' => $inclusive->id,
                ],
                [
                    'product_id' => $this->products[1]->id,
                    'product_unit_id' => $notebookMappingId,
                    'item_description' => 'College notebook',
                    'quantity' => '2',
                    'unit_price' => '1.02',
                    'tax_rate_id' => $exclusive->id,
                ],
            ],
        ]);

        // Mutate display names after acceptance; preview must keep stored authorized snapshots.
        $this->customer->update(['name_en' => 'Renamed Customer']);
        $this->products[0]->update(['name_en' => 'Renamed Paper']);

        $effects = fn () => [
            SalesInvoice::count(),
            StockMovement::count(),
            PostingBatch::count(),
            DocumentSequence::orderBy('id')->pluck('next_number')->all(),
            Quotation::whereKey($quote->id)->value('status'),
            Quotation::whereKey($quote->id)->value('converted_to_invoice_id'),
        ];
        $before = $effects();

        $prepared = $service->prepare($who, 'quotation.convert', [
            'quotation_number' => ' '.$quote->quotation_number.' ',
            'warehouse' => null,
        ]);

        self::assertSame($before, $effects());
        self::assertSame('quotation.convert', $prepared['action']);
        $today = Carbon::today($this->company->timezone);
        $terms = $prepared['terms'];
        self::assertSame(['quotation_number' => $quote->quotation_number, 'warehouse' => null], $terms['form']);
        self::assertSame([
            'id' => $quote->public_id,
            'issue_date' => $quote->getRawOriginal('issue_date'),
            'expiry_date' => $quote->getRawOriginal('expiry_date'),
        ], $terms['source']);
        self::assertSame(['id' => $this->customer->public_id, 'label' => 'Al Nada Books'], $terms['customer']);
        self::assertSame(['id' => $this->warehouse->public_id, 'label' => $this->warehouse->name_en], $terms['warehouse']);
        self::assertSame('en', $terms['document_locale']);
        self::assertSame($today->toDateString(), $terms['issue_date']);
        self::assertSame($today->copy()->addDays(30)->toDateString(), $terms['due_date']);
        self::assertSame('ILS', $terms['currency']);
        self::assertSame('52.04', $terms['subtotal']);
        self::assertSame('7.23', $terms['tax_amount']);
        self::assertSame('52.37', $terms['total']);
        self::assertSame(['quotation', 'quotation'], array_column($terms['lines'], 'basis'));
        self::assertSame('A4 paper', $terms['lines'][0]['product']['label']);
        self::assertSame('Carton', $terms['lines'][0]['unit']['label']);
        self::assertSame('1', $terms['lines'][0]['quantity']);
        self::assertSame('50.00', $terms['lines'][0]['unit_price']);
        self::assertSame(['code' => 'VAT_INC', 'rate' => '16.000000', 'calculation' => 'inclusive'], $terms['lines'][0]['tax']);
        self::assertSame('6.90', $terms['lines'][0]['tax_amount']);
        self::assertSame('50.00', $terms['lines'][0]['total']);

        $key = 'assistant-record:test-key';
        $approval = $this->approval($who, $prepared, $key);
        $record = $service->save($who, $prepared, $key, $approval);
        self::assertTrue(Str::isUlid($record['id']));
        self::assertNull($record['number']);

        $invoice = SalesInvoice::where('public_id', $record['id'])->firstOrFail();
        self::assertNull($invoice->invoice_number);
        self::assertNull($invoice->posting_batch_id);
        self::assertSame(SalesInvoice::STATUS_DRAFT, $invoice->status);
        self::assertSame($this->warehouse->id, $invoice->warehouse_id);
        self::assertSame($quote->id, $invoice->quotation_id);
        self::assertSame('converted', $quote->fresh()->status);
        self::assertSame($invoice->id, $quote->fresh()->converted_to_invoice_id);
        self::assertSame($before[1], StockMovement::count());
        self::assertSame($before[2], PostingBatch::count());
        self::assertSame($before[3], DocumentSequence::orderBy('id')->pluck('next_number')->all());

        // Already-converted quotation cannot be saved a second time.
        $this->expectException(InvalidArgumentException::class);
        $service->save($who, $prepared, $key, $approval);
    }

    public function test_lifecycle_tracks_draft_changed_posted_cancelled_and_rechecks_quote_provenance(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $quote = $this->acceptedQuote();
        $otherQuote = $this->acceptedQuote();
        $prepared = $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
        $key = 'assistant-record:lifecycle-key';
        $record = $service->save($who, $prepared, $key, $this->approval($who, $prepared, $key));
        $invoice = SalesInvoice::where('public_id', $record['id'])->firstOrFail();

        $status = fn (?array $terms = null, ?array $rec = null) => $service->lifecycle($who, 'quotation.convert', $terms ?? $prepared['terms'], $rec ?? $record);
        self::assertSame('draft', $status());

        // Recovery requires view grants only.
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo(['ai.sales.use', 'sales.quote.convert', 'sales.invoice.create']);
        self::assertSame('draft', $status());

        $role->revokePermissionTo('sales.invoice.view');
        try {
            $status();
            self::fail('Expected AuthorizationException without sales.invoice.view.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $role->givePermissionTo(['sales.invoice.view', 'sales.quote.convert', 'sales.invoice.create']);

        // Tampered draft reports changed.
        $invoice->update(['notes' => 'Edited after conversion']);
        self::assertSame('changed', $status());
        $invoice->update(['notes' => null]);
        self::assertSame('draft', $status());

        // Mismatched quote provenance and non-null invoice number are denied.
        $wrongTerms = $prepared['terms'];
        $wrongTerms['source']['id'] = $otherQuote->public_id;
        try {
            $status($wrongTerms);
            self::fail('Expected AuthorizationException for wrong quotation provenance.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $status(null, ['id' => $record['id'], 'number' => 'INV-9999']);
            self::fail('Expected AuthorizationException for non-null number.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Posted and cancelled transitions preserve provenance checks.
        $posted = app(PostSalesInvoiceAction::class)->execute($invoice->fresh(), $this->owner);
        self::assertSame('posted', $status());

        // Corrupting the quotation link even after posting must report changed.
        DB::table('quotations')->where('id', $quote->id)->update(['converted_to_invoice_id' => null]);
        self::assertSame('changed', $status());
        DB::table('quotations')->where('id', $quote->id)->update(['converted_to_invoice_id' => $posted->id]);

        app(VoidSalesInvoiceAction::class)->execute($posted->fresh(), $this->owner, 'Synthetic void');
        self::assertSame('cancelled', $status());
    }

    public function test_rejects_wrong_state_expiry_and_duplicate_converted_link(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $today = Carbon::today($this->company->timezone);

        $draft = $this->acceptedQuote([], false);
        $sent = $this->acceptedQuote([], false);
        $sent->transition(Quotation::STATUS_SENT, $this->owner);
        $rejected = $this->acceptedQuote([], false);
        $rejected->transition(Quotation::STATUS_SENT, $this->owner);
        $rejected->transition(Quotation::STATUS_REJECTED, $this->owner);
        $expiredState = $this->acceptedQuote([], false);
        $expiredState->transition(Quotation::STATUS_SENT, $this->owner);
        $expiredState->transition(Quotation::STATUS_EXPIRED, $this->owner);
        $pastExpiry = $this->acceptedQuote([
            'issue_date' => $today->copy()->subDays(5)->toDateString(),
            'expiry_date' => $today->copy()->subDay()->toDateString(),
        ]);

        foreach ([$draft, $sent, $rejected, $expiredState, $pastExpiry] as $quote) {
            try {
                $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
                self::fail("Unexpectedly accepted quotation state [{$quote->status}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Expiry today is valid.
        $dueToday = $this->acceptedQuote(['expiry_date' => $today->toDateString()]);
        $prepared = $service->prepare($who, 'quotation.convert', ['quotation_number' => $dueToday->quotation_number, 'warehouse' => null]);
        self::assertSame($dueToday->public_id, $prepared['terms']['source']['id']);

        // Duplicate linked sales invoice blocks conversion even if quote row still says accepted.
        $duplicate = $this->acceptedQuote();
        SalesInvoice::createFromAcceptedQuotation($duplicate, $this->owner, [
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'quotation_id' => $duplicate->id,
            'currency_code' => 'ILS',
            'currency_minor_units' => 2,
            'exchange_rate' => '1',
            'issue_date' => $today->toDateString(),
            'due_date' => $today->copy()->addDays(30)->toDateString(),
            'status' => SalesInvoice::STATUS_DRAFT,
            'created_by' => $this->owner->id,
        ]);
        $this->expectException(InvalidArgumentException::class);
        $service->prepare($who, 'quotation.convert', ['quotation_number' => $duplicate->quotation_number, 'warehouse' => null]);
    }

    public function test_rejects_incorrect_warehouse_and_never_falls_back_to_first_arbitrary(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $quote = $this->acceptedQuote();

        $inactive = Warehouse::create([
            'company_id' => $this->company->id, 'code' => 'WH-OFF', 'name_ar' => 'مغلق', 'name_en' => 'Inactive WH',
            'active' => false, 'is_transit' => false, 'created_by' => $this->owner->id,
        ]);
        $transit = Warehouse::create([
            'company_id' => $this->company->id, 'code' => 'WH-TRN', 'name_ar' => 'ترانزيت', 'name_en' => 'Transit WH',
            'active' => true, 'is_transit' => true, 'created_by' => $this->owner->id,
        ]);

        $otherOwner = User::factory()->create();
        $otherCompany = app(CreateCompanyAction::class)->execute($otherOwner, ['name_ar' => 'أخرى', 'name_en' => 'Other Co', 'base_currency_code' => 'ILS']);
        $otherWh = CompanyScope::executeWithoutScope(fn () => Warehouse::create([
            'company_id' => $otherCompany->id, 'code' => 'WH-OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other WH',
            'active' => true, 'is_transit' => false, 'created_by' => $otherOwner->id,
        ]));

        foreach ([
            ['quotation_number' => $quote->quotation_number, 'warehouse' => $inactive->code],
            ['quotation_number' => $quote->quotation_number, 'warehouse' => $transit->code],
            ['quotation_number' => $quote->quotation_number, 'warehouse' => $otherWh->code],
            ['quotation_number' => $quote->quotation_number, 'warehouse' => strtolower($this->warehouse->code)],
            ['quotation_number' => strtolower($quote->quotation_number), 'warehouse' => $this->warehouse->code],
        ] as $form) {
            try {
                $service->prepare($who, 'quotation.convert', $form);
                self::fail('Unexpectedly accepted invalid warehouse or quotation selector.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Clearing default_warehouse_id must NOT fall back to the first active warehouse.
        CompanyInventorySettings::where('company_id', $this->company->id)->update(['default_warehouse_id' => null]);
        $this->expectException(InvalidArgumentException::class);
        $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
    }

    public function test_rejects_changed_dependency_between_prepare_and_save(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $quote = $this->acceptedQuote();
        $form = ['quotation_number' => $quote->quotation_number, 'warehouse' => null];
        $prepared = $service->prepare($who, 'quotation.convert', $form);

        // Mutate customer metadata invisible in public terms.
        Customer::whereKey($this->customer->id)->update(['phone' => '0599999999']);
        $key = 'assistant-record:stale-key';
        try {
            $service->save($who, $prepared, $key, $this->approval($who, $prepared, $key));
            self::fail('Expected InvalidArgumentException after customer dependency changed.');
        } catch (InvalidArgumentException) {
            self::assertSame(Quotation::STATUS_ACCEPTED, $quote->fresh()->status);
            $this->addToAssertionCount(1);
        }

        // Advance day past midnight so issue_date/due_date change invalidates prior preview.
        $fresh = $service->prepare($who, 'quotation.convert', $form);
        Carbon::setTestNow(Carbon::now($this->company->timezone)->addDay());
        try {
            $dayKey = 'assistant-record:day-key';
            $service->save($who, $fresh, $dayKey, $this->approval($who, $fresh, $dayKey));
            self::fail('Expected InvalidArgumentException after date rolled over.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_rejects_unsupported_quotation_conditions(): void
    {
        $who = $this->identity();
        $service = app(QuotationConversion::class);
        $mappingId = ProductUnit::where('company_id', $this->company->id)
            ->where('product_id', $this->products[0]->id)->where('is_default_sale', true)->value('id');
        $line = [
            'product_id' => $this->products[0]->id,
            'product_unit_id' => $mappingId,
            'item_description' => 'A4 paper',
            'quantity' => '1',
            'unit_price' => '25.00',
        ];

        $quotes = [
            $this->acceptedQuote(['discount_type' => 'fixed', 'discount_value' => '5']),
            $this->acceptedQuote(['notes' => 'Special note']),
            $this->acceptedQuote(['terms' => 'Net 15']),
            $this->acceptedQuote(['include_product_images' => true]),
            $this->acceptedQuote(['pricing_tier' => 'wholesale']),
            $this->acceptedQuote(['currency_code' => 'USD', 'exchange_rate' => '3.50']),
            $this->acceptedQuote(['lines' => [['item_description' => 'Free text', 'quantity' => '1', 'unit_price' => '10.00']]]),
            $this->acceptedQuote(['lines' => [['discount_type' => 'percent', 'discount_value' => '10'] + $line]]),
            $this->acceptedQuote(['lines' => array_fill(0, 13, $line)]),
        ];

        foreach ($quotes as $quote) {
            try {
                $service->prepare($who, 'quotation.convert', ['quotation_number' => $quote->quotation_number, 'warehouse' => null]);
                self::fail('Unexpectedly accepted unsupported quotation condition.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

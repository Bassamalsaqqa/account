<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Actions\Accounting\PostOpeningBalancesAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\PostMoneyTransferAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Domain\Accounting\Exceptions\ImmutableRecordException;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\CompanyMobileSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\LedgerAccount;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MobileShiftClosure;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPayment;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MerchantReportHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private MobileDevice $device;

    private string $token;

    private MoneyAccount $cashAccount;

    private MoneyAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mobile.enabled' => true, 'mobile.merchant_api_enabled' => true]);

        Currency::updateOrCreate(['code' => 'ILS'], ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]);

        $this->owner = User::factory()->create(['name' => 'مالك المتجر']);
        $creator = app(CreateCompanyAction::class);
        $this->company = $creator->execute($this->owner, [
            'name_ar' => 'شركة التقارير المعتمدة',
            'base_currency_code' => 'ILS',
            'timezone' => 'Asia/Hebron',
        ]);

        app(CompanyRoleService::class)->seedCompanyRoles($this->company);
        setPermissionsTeamId($this->company->id);
        $this->owner->assignRole('Owner');
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);

        CompanyCurrency::firstOrCreate(
            ['company_id' => $this->company->id, 'currency_code' => 'ILS'],
            ['enabled' => true, 'is_base' => true]
        );

        $moneyAccountAction = app(CreateMoneyAccountAction::class);
        $this->cashAccount = $moneyAccountAction->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_CASH,
            'currency_code' => 'ILS',
            'name_ar' => 'صندوق المتجر الرئيسي',
            'name_en' => 'Main Cash Box',
        ]);

        $this->bankAccount = $moneyAccountAction->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_BANK,
            'currency_code' => 'ILS',
            'name_ar' => 'حساب البنك الرئيسي',
            'name_en' => 'Main Bank Account',
        ]);

        CompanyMobileSetting::updateOrCreate(
            ['company_id' => $this->company->id],
            [
                'approved_cash_account_id' => $this->cashAccount->id,
            ]
        );

        $deviceId = (string) Str::uuid();
        $this->device = MobileDevice::create([
            'device_id' => $deviceId,
            'device_name' => 'Merchant Test POS',
            'user_id' => $this->owner->id,
        ]);

        $rawToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $rawToken),
            'device_id' => $deviceId,
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $this->owner->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);
        $this->token = $rawToken;
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    public function test_shift_summary_reports_exact_canonical_cash_flows_without_double_counting(): void
    {
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);

        $tz = (string) ($this->company->timezone ?? 'Asia/Hebron');
        $today = now($tz)->toDateString();

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل التقارير',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        // 1. Canonical sales invoice posted today: 150.00 ILS
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => $today,
            'due_date' => $today,
            'lines' => [
                [
                    'product_id' => null,
                    'item_description' => 'بضاعة عامة',
                    'quantity' => '1.000000',
                    'unit_price' => '150.000000',
                    'discount_type' => 'none',
                    'discount_value' => '0.000000',
                    'tax_rate_id' => null,
                ],
            ],
        ]);
        $invoice = app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);

        // 2. Canonical customer cash payment allocated to today's invoice -> cash_sales (150.00)
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'receipt-cash-sale-1',
            'customer_id' => $customer->id,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => $today,
            'payment_method' => 'cash',
            'amount' => '150.000000',
            'exchange_rate' => '1.0000000000',
            'allocations' => [
                [
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => '150.000000',
                ],
            ],
        ]);

        // 3. Canonical customer cash payment unallocated (debt collection) -> cash_collections (50.00)
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'receipt-cash-coll-1',
            'customer_id' => $customer->id,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => $today,
            'payment_method' => 'cash',
            'amount' => '50.000000',
            'exchange_rate' => '1.0000000000',
        ]);

        // 4. Customer payment by bank transfer (must NOT be counted in cash flows)
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'receipt-bank-1',
            'customer_id' => $customer->id,
            'money_account_id' => $this->bankAccount->id,
            'payment_date' => $today,
            'payment_method' => 'bank_transfer',
            'amount' => '300.000000',
            'exchange_rate' => '1.0000000000',
        ]);

        // 5. Vendor payment today in cash: 30.00 ILS -> cash_disbursements
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name_ar' => 'مورد التقارير',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'vpay-test-1',
            'vendor_id' => $vendor->id,
            'money_account_id' => $this->cashAccount->id,
            'payment_date' => $today,
            'payment_method' => VendorPayment::METHOD_CASH,
            'amount' => '30.000000',
            'exchange_rate' => '1.0000000000',
        ]);

        // 6. Cash operating expense today: 20.00 ILS -> operating_expenses
        $parent = LedgerAccount::where('company_id', $this->company->id)
            ->where('system_key', 'operating_expense_parent')
            ->firstOrFail();

        $expenseLedger = LedgerAccount::where('company_id', $this->company->id)
            ->where('parent_id', $parent->id)
            ->where('account_type', 'expense')
            ->where('normal_balance', 'debit')
            ->where('is_control', false)
            ->firstOrFail();

        $category = ExpenseCategory::create([
            'company_id' => $this->company->id,
            'code' => 'EXP-GEN',
            'name_ar' => 'مصروفات عامة',
            'ledger_account_id' => $expenseLedger->id,
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'exp-key-1',
            'expense_date' => $today,
            'classification' => 'operating',
            'category_id' => $category->id,
            'description' => 'شراء ضيافة',
            'currency_code' => 'ILS',
            'payment_method' => 'cash',
            'money_account_id' => $this->cashAccount->id,
            'amount' => '20.000000',
            'exchange_rate' => '1.0000000000',
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary");

        $response->assertOk()
            ->assertJsonPath('sales_count', 1)
            ->assertJsonPath('cash_sales', '150.00')
            ->assertJsonPath('cash_collections', '50.00')
            ->assertJsonPath('cash_disbursements', '30.00')
            ->assertJsonPath('operating_expenses', '20.00')
            ->assertJsonPath('currency', 'ILS')
            ->assertJsonPath('currency_minor_units', 2);

        // Expected cash: opening 0.00 + 150.00 + 50.00 - 30.00 - 20.00 = 150.00
        $response->assertJsonPath('expected_cash', '150.00');

        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);
        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'freight-key',
            'expense_date' => $today,
            'classification' => 'landed_cost',
            'category_id' => $category->id,
            'description' => 'Freight',
            'currency_code' => 'ILS',
            'payment_method' => 'cash',
            'money_account_id' => $this->cashAccount->id,
            'amount' => '30.000000',
            'exchange_rate' => '1.0000000000',
        ]);

        $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary")
            ->assertOk()
            ->assertJsonPath('expected_cash', '120.00')
            ->assertJsonPath('cash_disbursements', '30.00')
            ->assertJsonPath('operating_expenses', '50.00');

        $this->withHeaders($this->authHeader() + ['Idempotency-Key' => 'freight-close'])
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '120.00',
            ])
            ->assertOk()
            ->assertJsonPath('expected_cash', '120.00')
            ->assertJsonPath('variance', '0.00');
    }

    public function test_shift_close_persists_immutable_audited_count_observation(): void
    {
        $idempotencyKey = 'close-key-'.Str::random(12);

        $payload = [
            'counted_cash' => '145.50',
            'notes' => 'إغلاق وردية - نقص طفيف 4.50',
        ];

        $response = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", $payload);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('observation_recorded', true)
            ->assertJsonPath('is_shift_closed', false)
            ->assertJsonPath('counted_cash', '145.50')
            ->assertJsonStructure([
                'success',
                'observation_recorded',
                'is_shift_closed',
                'id',
                'shift_closure_id',
                'shift_date',
                'currency',
                'currency_minor_units',
                'expected_cash',
                'counted_cash',
                'variance',
                'variance_status',
                'closed_at',
            ]);

        $closureId = $response->json('id');
        $this->assertNotNull($closureId);

        // Verify persisted record in database
        $closure = MobileShiftClosure::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('public_id', $closureId)
            ->first();

        $this->assertNotNull($closure);
        $this->assertSame($this->company->id, $closure->company_id);
        $this->assertSame($this->owner->id, $closure->actor_id);
        $this->assertSame($this->device->device_id, $closure->device_id);
        $this->assertSame('145.500000', $closure->counted_cash);
        $this->assertSame($idempotencyKey, $closure->idempotency_key);
        $this->assertSame('إغلاق وردية - نقص طفيف 4.50', $closure->notes);
        $this->assertSame($this->owner->id, $closure->actor_snapshot['id']);
        $this->assertSame('مالك المتجر', $closure->actor_snapshot['name']);

        // Canonical audit event in same transaction
        $this->assertDatabaseHas('audit_events', [
            'company_id' => $this->company->id,
            'actor_user_id' => $this->owner->id,
            'event_key' => 'mobile.shift_closure.recorded',
            'subject_type' => MobileShiftClosure::class,
            'subject_id' => $closure->id,
        ]);
    }

    public function test_shift_close_idempotent_replay_and_conflict_behavior(): void
    {
        $idempotencyKey = 'close-replay-'.Str::random(12);

        $payload = [
            'counted_cash' => '200.00',
            'notes' => 'مطابقة تامة',
        ];

        // 1. Initial successful close
        $firstResponse = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", $payload);

        $firstResponse->assertOk()
            ->assertJsonPath('observation_recorded', true)
            ->assertJsonPath('is_shift_closed', false);
        $firstId = $firstResponse->json('id');
        $firstClosedAt = $firstResponse->json('closed_at');

        // 2. Exact same payload with same idempotency key -> 200 Replay
        $replayResponse = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", $payload);

        $replayResponse->assertOk()
            ->assertJsonPath('observation_recorded', true)
            ->assertJsonPath('is_shift_closed', false)
            ->assertJsonPath('id', $firstId)
            ->assertJsonPath('closed_at', $firstClosedAt);

        // 3. Different payload with same idempotency key -> 409 Conflict
        $conflictPayload = [
            'counted_cash' => '250.00',
            'notes' => 'تعديل مبلغ غير مسموح',
        ];

        $conflictResponse = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", $conflictPayload);

        $conflictResponse->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_shift_review_pins_the_approved_drawer_without_changing_explicit_counts(): void
    {
        $other = $this->otherDrawer();
        app(PostOpeningBalancesAction::class)->execute($this->company, now(), [
            ['account_id' => $this->cashAccount->ledger_account_id, 'amount' => '100'],
            ['account_id' => $other->ledger_account_id, 'amount' => '200'],
        ], postedBy: $this->owner);

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-";
        $this->withHeaders($this->authHeader())->getJson($url.'summary')->assertOk()
            ->assertJsonMissingPath('approved_cash_account_id');
        $this->withHeader('X-Shift-Review', 'v1')->getJson($url.'summary')->assertOk()
            ->assertJsonPath('approved_cash_account_id', $this->cashAccount->public_id)
            ->assertJsonPath('expected_cash', '100.00');
        $a = $this->reviewedCount();
        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $other->id]);
        $summary = $this->getJson($url.'summary')->assertOk()
            ->assertJsonPath('approved_cash_account_id', $other->public_id)
            ->assertJsonPath('expected_cash', '200.00');
        $this->assertContains('X-Shift-Review', $summary->getVary());
        $this->assertTrue($summary->headers->hasCacheControlDirective('no-store'));

        $this->withHeader('Idempotency-Key', 'stale')->postJson($url.'close', $a)->assertOk()
            ->assertJsonPath('status', 'not_recorded');
        $this->assertDatabaseCount('mobile_shift_closures', 0);
        $b = ['cash_account_id' => $summary->json('approved_cash_account_id'), 'reviewed_cash' => '200.00'] + $a;
        $this->withHeader('Idempotency-Key', 'fresh')->postJson($url.'close', $b)->assertOk()
            ->assertJsonPath('expected_cash', '200.00');
        $this->assertDatabaseHas('mobile_shift_closures', ['idempotency_key' => 'fresh', 'cash_account_id' => $other->id]);

        // A deliberate explicit count on A remains valid even though B is mapped.
        $this->withHeader('Idempotency-Key', 'explicit')->postJson($url.'close', [
            'counted_cash' => '100.00', 'cash_account_id' => $this->cashAccount->public_id,
        ])->assertOk()->assertJsonPath('expected_cash', '100.00');
        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $this->cashAccount->id]);
        $this->withHeader('Idempotency-Key', 'stale')->postJson($url.'close', $a)->assertOk()
            ->assertJsonPath('status', 'not_recorded');
        $this->assertDatabaseCount('mobile_shift_closures', 2);
        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => null]);
        $this->getJson($url.'summary')->assertOk()->assertJsonStructure(['approved_cash_account_id'])
            ->assertJsonPath('approved_cash_account_id', null);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_shift_review_after_local_midnight_recovers_only_the_original_or_seals_its_key(bool $reassign): void
    {
        $other = $this->otherDrawer();
        $before = now('Asia/Hebron')->setTime(23, 59);
        $this->travelTo($before);
        $actor = $this->createActorWithPermissions('مراقب', ['reports.financial.view']);
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close";
        $submit = $this->reviewedCount();
        $verify = ['shift_review' => 'verify_v1'] + $submit;
        $legacy = ['counted_cash' => '100.00', 'cash_account_id' => $submit['cash_account_id'], 'notes' => $submit['notes']];
        $this->withHeaders($actor['headers']);
        $original = $this->withHeader('Idempotency-Key', 'recorded')->postJson($url, $submit)->assertOk()->json();
        $old = $this->withHeader('Idempotency-Key', 'legacy')->postJson($url, $legacy)->assertOk()->json();

        $this->travelTo($before->copy()->addMinutes(2));
        $drawer = $reassign ? $other : $this->cashAccount;
        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $drawer->id]);
        $this->withHeader('Idempotency-Key', 'legacy')->postJson($url, $verify)->assertOk()->assertExactJson($old);
        $this->withHeader('Idempotency-Key', 'recorded')->postJson($url, $verify)->assertOk()->assertExactJson($original);
        $this->postJson($url, $submit)->assertOk()->assertExactJson($original);
        foreach ([
            'shift_date' => now('Asia/Hebron')->toDateString(), 'cash_account_id' => $other->public_id,
            'currency' => 'USD', 'currency_minor_units' => 3, 'reviewed_cash' => '100.01', 'notes' => 'changed',
        ] as $field => $value) {
            $this->postJson($url, [$field => $value] + $verify)->assertConflict()
                ->assertJsonMissingPath('expected_cash')->assertJsonMissingPath('notes');
        }
        $this->assertDatabaseCount('native_command_receipts', 0);

        $proof = ['version' => 'v1', 'status' => 'not_recorded', 'company_id' => $this->company->public_id,
            'idempotency_key' => 'missing'] + array_diff_key($submit, ['shift_review' => true]);
        $this->withHeader('Idempotency-Key', 'missing')->postJson($url, $verify)->assertOk()->assertExactJson($proof);
        $this->postJson($url, $verify)->assertOk()->assertExactJson($proof);
        $this->postJson($url, $submit)->assertOk()->assertExactJson($proof);
        $this->postJson($url, ['reviewed_cash' => '99.99'] + $verify)->assertConflict();
        $this->postJson($url, $legacy)->assertConflict();
        $this->postJson($url, ['counted_cash' => '100.00'])->assertConflict();
        $this->withHeader('Idempotency-Key', 'late')->postJson($url, $submit)->assertOk()
            ->assertJsonPath('status', 'not_recorded');
        $this->assertDatabaseCount('mobile_shift_closures', 2);
        $this->assertDatabaseCount('native_command_receipts', 2);

        $new = ['shift_date' => now('Asia/Hebron')->toDateString(), 'cash_account_id' => $drawer->public_id] + $submit;
        $this->withHeader('Idempotency-Key', 'intentional')->postJson($url, $new)->assertOk()
            ->assertJsonPath('shift_date', $new['shift_date']);
        $this->assertDatabaseCount('mobile_shift_closures', 3);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_shift_review_delayed_undated_original_keeps_the_actual_receipt_date(bool $reassign): void
    {
        $other = $this->otherDrawer();
        $before = now('Asia/Hebron')->setTime(23, 59);
        $this->travelTo($before);
        $actor = $this->createActorWithPermissions('مراقب', ['reports.financial.view']);
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close";
        $saved = ['shift_review' => 'verify_legacy_v1'] + $this->reviewedCount();
        $legacy = ['counted_cash' => '100.00', 'cash_account_id' => $saved['cash_account_id'],
            'notes' => "\u{200F}".$saved['notes']."\u{200B}"];
        $this->withHeaders($actor['headers']);

        // Verification wins the race. Even a same-day original on the same drawer must be blocked.
        $this->withHeader('Idempotency-Key', 'check-first')->postJson($url, $saved)->assertOk()
            ->assertJsonPath('status', 'not_recorded')->assertJsonPath('shift_date', $saved['shift_date']);
        $this->postJson($url, $legacy)->assertConflict();

        $this->travelTo($before->copy()->addMinutes(2));
        if ($reassign) {
            CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $other->id]);
        }
        $this->postJson($url, $legacy)->assertConflict();
        $this->postJson($url, ['counted_cash' => '100.00'])->assertConflict();

        $this->withHeader('Idempotency-Key', 'missing-next-day')->postJson($url, $saved)->assertOk()
            ->assertJsonPath('status', 'not_recorded')->assertJsonPath('shift_date', $saved['shift_date']);
        $this->postJson($url, $legacy)->assertConflict();

        // An undated original reaches Account first on D+1. Only legacy verification may accept this date.
        $actual = now('Asia/Hebron')->toDateString();
        $this->assertNotSame($saved['shift_date'], $actual);
        $receipt = $this->withHeader('Idempotency-Key', 'post-first')->postJson($url, $legacy)->assertOk()
            ->assertJsonPath('shift_date', $actual)->json();
        $this->postJson($url, ['shift_review' => 'verify_v1'] + $saved)->assertConflict();
        $this->postJson($url, $saved)->assertOk()->assertExactJson($receipt);
        $this->postJson($url, $saved)->assertOk()->assertExactJson($receipt);
        foreach (['cash_account_id' => $other->public_id, 'reviewed_cash' => '99.00', 'currency' => 'USD',
            'currency_minor_units' => 3, 'notes' => 'different'] as $field => $value) {
            $this->postJson($url, [$field => $value] + $saved)->assertConflict()->assertJsonMissingPath('expected_cash');
        }
        $this->assertDatabaseHas('mobile_shift_closures', [
            'idempotency_key' => 'post-first', 'cash_account_id' => $this->cashAccount->id, 'notes' => $saved['notes'],
        ]);
        $this->assertDatabaseCount('mobile_shift_closures', 1);
        $this->assertDatabaseCount('native_command_receipts', 2);
    }

    public function test_shift_review_canonical_notes_keep_interior_marks_and_match_exact_absence_proof(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close";
        $this->withHeaders($this->authHeader());
        $marks = "\u{200F}\u{200B}\u{00A0}\u{1D173}";
        foreach ([null, "جرد\u{200F} المساء"] as $i => $notes) {
            $submit = ['notes' => $marks.$notes.$marks] + $this->reviewedCount();
            $verify = ['shift_review' => 'verify_v1', 'notes' => $notes] + $submit;
            $receipt = $this->withHeader('Idempotency-Key', 'present-'.$i)->postJson($url, $submit)->assertOk()->json();
            $this->postJson($url, $verify)->assertOk()->assertExactJson($receipt);
            $this->postJson($url, ['shift_review' => 'verify_legacy_v1', 'shift_date' => '2000-01-01'] + $verify)
                ->assertConflict()->assertJsonMissingPath('expected_cash');
            $this->assertDatabaseHas('mobile_shift_closures', ['idempotency_key' => 'present-'.$i, 'notes' => $notes]);

            $proof = $this->withHeader('Idempotency-Key', 'absent-'.$i)
                ->postJson($url, ['shift_review' => 'verify_v1'] + $submit)->assertOk()
                ->assertJsonPath('status', 'not_recorded')->assertJsonStructure(['notes'])->assertJsonPath('notes', $notes)->json();
            $this->postJson($url, $verify)->assertOk()->assertExactJson($proof);
        }
        $this->assertDatabaseCount('mobile_shift_closures', 2);
    }

    public function test_shift_review_only_legacy_verification_can_seal_an_oversized_pending_count(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close";
        $this->withHeaders($this->authHeader())->withHeader('Idempotency-Key', 'oversized');
        $pending = ['shift_review' => 'verify_legacy_v1', 'reviewed_cash' => '100000000000000.00'] + $this->reviewedCount();
        foreach (['submit_v1', 'verify_v1'] as $mode) {
            $this->postJson($url, ['shift_review' => $mode] + $pending)->assertUnprocessable();
        }
        $this->postJson($url, ['counted_cash' => $pending['reviewed_cash']])->assertUnprocessable();
        foreach (['100000000000000.001', '1e14', '-100000000000000.00'] as $invalid) {
            $this->postJson($url, ['reviewed_cash' => $invalid] + $pending)->assertUnprocessable();
        }
        $this->assertDatabaseCount('native_command_receipts', 0);
        $proof = ['version' => 'v1', 'status' => 'not_recorded', 'company_id' => $this->company->public_id,
            'idempotency_key' => 'oversized'] + array_diff_key($pending, ['shift_review' => true]);
        $this->postJson($url, $pending)->assertOk()->assertExactJson($proof);
        $this->postJson($url, $pending)->assertOk()->assertExactJson($proof);
        $this->postJson($url, ['reviewed_cash' => '100000000000000.01'] + $pending)->assertConflict();
        $this->postJson($url, $this->reviewedCount())->assertConflict();
        $this->postJson($url, ['counted_cash' => '100.00'])->assertConflict();
        $this->assertDatabaseCount('native_command_receipts', 1);
        $this->assertDatabaseCount('mobile_shift_closures', 0);
        $this->assertDatabaseMissing('audit_events', ['event_key' => 'mobile.shift_closure.recorded']);
    }

    public function test_shift_review_verification_never_creates_and_is_scoped_to_the_original_actor_and_device(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close";
        $submit = $this->reviewedCount();
        $verify = ['shift_review' => 'verify_v1'] + $submit;
        $this->withHeaders($this->authHeader())->withHeader('Idempotency-Key', 'missing');
        foreach (['shift_review' => 'unknown', 'shift_date' => '2026-02-30', 'currency_minor_units' => '2',
            'cash_account_id' => null, 'counted_cash' => '100.00', 'reviewed_cash' => '1.111'] as $field => $value) {
            $this->postJson($url, [$field => $value] + $verify)->assertUnprocessable();
        }
        $this->assertDatabaseCount('native_command_receipts', 0);
        $this->postJson($url, $verify)->assertOk()->assertJsonPath('status', 'not_recorded');
        $this->postJson($url, $submit)->assertOk()->assertJsonPath('status', 'not_recorded');
        $this->assertDatabaseCount('mobile_shift_closures', 0);
        $this->assertDatabaseMissing('audit_events', ['event_key' => 'mobile.shift_closure.recorded']);
        $this->withHeader('Idempotency-Key', 'recorded')->postJson($url, $submit)->assertOk()
            ->assertJsonPath('observation_recorded', true);

        $foreign = Company::factory()->create(['base_currency_code' => 'ILS', 'status' => 'active']);
        $denied = $this->postJson("/api/mobile/v1/companies/{$foreign->public_id}/reports/shift-close", $verify);
        $this->assertContains($denied->status(), [403, 404]);
        $denied->assertJsonMissingPath('expected_cash')->assertJsonMissingPath('notes');

        $device = MobileDevice::create([
            'device_id' => (string) Str::uuid(), 'device_name' => 'Second device', 'user_id' => $this->owner->id,
        ]);
        $token = 'st_m_'.bin2hex(random_bytes(32));
        $session = MobileAccessToken::where('token_hash', hash('sha256', $this->token))->sole()->replicate();
        $session->fill(['device_id' => $device->device_id, 'token_hash' => hash('sha256', $token)])->save();

        foreach ([
            ['Authorization' => 'Bearer '.$token],
            $this->createActorWithPermissions('مشرف', ['reports.financial.view'])['headers'],
            $this->createActorWithPermissions('أمين', ['money.cash.view'])['headers'],
        ] as $headers) {
            $this->withHeaders($headers);
            foreach (['missing', 'recorded'] as $key) {
                $this->withHeader('Idempotency-Key', $key)->postJson($url, $verify)->assertForbidden()
                    ->assertJsonMissingPath('notes')->assertJsonMissingPath('expected_cash');
                $this->postJson($url, ['shift_review' => 'verify_legacy_v1'] + $verify)->assertForbidden()
                    ->assertJsonMissingPath('notes')->assertJsonMissingPath('expected_cash');
            }
        }
    }

    /** @return array<string, int|string> */
    private function reviewedCount(): array
    {
        return [
            'shift_review' => 'submit_v1', 'reviewed_cash' => '100.00', 'cash_account_id' => $this->cashAccount->public_id,
            'shift_date' => now('Asia/Hebron')->toDateString(), 'currency' => 'ILS', 'currency_minor_units' => 2,
            'notes' => 'جرد المساء',
        ];
    }

    private function otherDrawer(): MoneyAccount
    {
        return MoneyAccount::where('company_id', $this->company->id)
            ->where('account_type', MoneyAccount::TYPE_CASH)->where('currency_code', 'ILS')
            ->whereKeyNot($this->cashAccount->id)->sole();
    }

    public function test_shift_close_requires_idempotency_key_and_valid_counted_cash(): void
    {
        // 1. Missing idempotency key
        $this->withHeaders($this->authHeader())
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => '100.00'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MISSING_IDEMPOTENCY_KEY');

        // 2. Negative counted cash
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-neg']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => '-10.00'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // 3. Foreign / invalid cash account public ID
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-foreign']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
                'cash_account_id' => (string) Str::ulid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_shift_close_rejects_numeric_malformed_and_overprecision_counted_cash(): void
    {
        // Numeric float rejection (must be string, no silent precision loss)
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-num-1']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => 145.50])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Numeric integer rejection
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-num-2']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => 100])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Malformed non-numeric string
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-malformed']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => 'not-a-number'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Overprecision (ILS base currency minor units is 2; 3 decimals must fail)
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-overprecision']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => '145.555'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Key length > 128 characters
        $longKey = str_repeat('k', 129);
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => $longKey]))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => '100.00'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Notes length > 1000 characters
        $longNotes = str_repeat('n', 1001);
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-notes-len']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
                'notes' => $longNotes,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_shift_close_rejects_internal_account_id_and_foreign_currency_account(): void
    {
        // 1. Internal numeric ID string rejection (e.g. "1")
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-internal-id']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
                'cash_account_id' => '1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // 2. Foreign currency cash account rejection
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);

        $usdAccount = $this->createUsdCashAccount();

        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-foreign-curr']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
                'cash_account_id' => $usdAccount->public_id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // 3. Inactive cash account rejection
        $usdAccount->update(['is_active' => false]);
        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-inactive-acc']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
                'cash_account_id' => $usdAccount->public_id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_shift_close_fails_closed_when_no_cash_account_configured(): void
    {
        CompanyMobileSetting::where('company_id', $this->company->id)->update([
            'approved_cash_account_id' => null,
        ]);

        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-no-config']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_home_and_shift_use_only_the_mapped_drawer_and_leave_both_accounts_in_treasury(): void
    {
        // Company creation already provisioned a cash account before the store drawer.
        $other = $this->otherDrawer();
        app(PostOpeningBalancesAction::class)->execute($this->company, now(), [
            ['account_id' => $other->ledger_account_id, 'amount' => '100'],
            ['account_id' => $this->cashAccount->ledger_account_id, 'amount' => '200'],
        ], postedBy: $this->owner);

        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => null]);
        $this->assertDrawerBalance(null);
        $treasury = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertOk()->assertJsonCount(2, 'cash_accounts');
        $balances = collect($treasury->json('cash_accounts'))->pluck('balance_currency', 'public_id');
        $this->assertSame('100.000000', $balances[$other->public_id]);
        $this->assertSame('200.000000', $balances[$this->cashAccount->public_id]);

        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $this->cashAccount->id]);
        $this->assertDrawerBalance('200.00');
    }

    public function test_home_and_shift_distinguish_an_empty_drawer_from_invalid_mappings(): void
    {
        $usd = $this->createUsdCashAccount();
        $inactive = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_CASH, 'currency_code' => 'ILS',
            'name_ar' => 'صندوق غير نشط', 'is_active' => false,
        ]);

        $this->assertDrawerBalance('0.00');
        foreach ([$inactive, $this->bankAccount, $usd] as $invalid) {
            CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $invalid->id]);
            $this->assertDrawerBalance(null);
        }
    }

    public function test_home_and_shift_reject_a_drawer_from_another_company_of_the_same_owner(): void
    {
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        $drawer = MoneyAccount::where('company_id', $other->id)->where('account_type', MoneyAccount::TYPE_CASH)->sole();
        $context->setCompany($this->company, $this->owner);
        CompanyMobileSetting::whereKey($this->company->id)->update(['approved_cash_account_id' => $drawer->id]);

        $this->assertDrawerBalance(null);
    }

    public function test_home_and_shift_reject_an_inactive_drawer_ledger(): void
    {
        $this->cashAccount->ledgerAccount()->update(['active' => false]);
        $this->assertDrawerBalance(null);
    }

    public function test_home_and_shift_leave_the_drawer_null_when_the_balance_read_fails(): void
    {
        $this->cashAccount->ledgerAccount()->update(['normal_balance' => 'credit']);
        $this->assertDrawerBalance(null);
    }

    private function assertDrawerBalance(?string $expected): void
    {
        $base = "/api/mobile/v1/companies/{$this->company->public_id}";
        $this->withHeaders($this->authHeader())->getJson($base.'/home')->assertOk()
            ->assertJsonStructure(['cash_in_drawer'])->assertJsonPath('cash_in_drawer', $expected)
            ->assertJsonPath('business_info.default_currency', 'ILS');
        $this->withHeaders($this->authHeader())->getJson($base.'/reports/shift-summary')->assertOk()
            ->assertJsonStructure(['expected_cash'])->assertJsonPath('expected_cash', $expected);
    }

    public function test_shift_summary_returns_null_metrics_when_no_cash_account_configured(): void
    {
        CompanyMobileSetting::where('company_id', $this->company->id)->update([
            'approved_cash_account_id' => null,
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary");

        $response->assertOk()
            ->assertJsonPath('opening_float', null)
            ->assertJsonPath('expected_cash', null)
            ->assertJsonPath('cash_sales', '0.00')
            ->assertJsonPath('cash_collections', '0.00')
            ->assertJsonPath('cash_disbursements', '0.00')
            ->assertJsonPath('operating_expenses', '0.00');
    }

    public function test_shift_close_fails_closed_when_ledger_balance_unavailable(): void
    {
        // Disable the ledger account under the approved cash account to break ledger provenance
        $this->cashAccount->ledgerAccount()->update(['active' => false]);

        $this->withHeaders(array_merge($this->authHeader(), ['Idempotency-Key' => 'key-ledger-fail']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
                'counted_cash' => '100.00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // Verify no closure row persisted
        $this->assertDatabaseMissing('mobile_shift_closures', [
            'company_id' => $this->company->id,
            'idempotency_key' => 'key-ledger-fail',
        ]);
    }

    public function test_shift_close_revalidates_credentials_and_device_against_revocation_race(): void
    {
        // 1. Revoked device race
        $revokedDevice = MobileDevice::create([
            'device_id' => (string) Str::uuid(),
            'device_name' => 'Revoked Device',
            'user_id' => $this->owner->id,
            'revoked_at' => now(),
        ]);
        $revokedToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $revokedToken),
            'device_id' => $revokedDevice->device_id,
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $this->owner->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer '.$revokedToken,
            'Idempotency-Key' => 'key-revoked-dev',
        ])->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertStatus(401);

        // 2. Changed password race (stale token epoch)
        $staleToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $staleToken),
            'device_id' => $this->device->device_id,
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-stale-000000',
            'expires_at' => now()->addHour(),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer '.$staleToken,
            'Idempotency-Key' => 'key-stale-pass',
        ])->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertStatus(401);
    }

    public function test_shift_close_idempotent_replay_scoped_to_original_actor_and_device(): void
    {
        $idempotencyKey = 'key-cross-actor-'.Str::random(12);

        // First successful close from Owner / Device 1
        $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertOk();

        // Create second user with financial reports permission
        $user2 = User::factory()->create(['name' => 'المشرف الثاني']);
        $this->company->users()->attach($user2->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->company->id);
        $role = Role::findOrCreate('Auditor', 'web');
        $role->syncPermissions(['reports.financial.view', 'money.cash.view']);
        $user2->assignRole($role);

        $device2 = MobileDevice::create([
            'device_id' => (string) Str::uuid(),
            'device_name' => 'Device 2',
            'user_id' => $user2->id,
        ]);
        $token2 = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $token2),
            'device_id' => $device2->device_id,
            'user_id' => $user2->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $user2->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);

        // Second user attempts to replay the same key -> 403 Forbidden
        $this->withHeaders([
            'Authorization' => 'Bearer '.$token2,
            'Idempotency-Key' => $idempotencyKey,
        ])->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_shift_closure_records_are_immutable_and_reject_update_or_delete(): void
    {
        $idempotencyKey = 'key-immutable-'.Str::random(12);

        $response = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '150.00',
        ]);
        $response->assertOk();

        $closure = MobileShiftClosure::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('public_id', $response->json('id'))
            ->firstOrFail();

        // Direct update rejection
        $updateRejected = false;
        try {
            $closure->update(['notes' => 'tampered notes']);
        } catch (ImmutableRecordException) {
            $updateRejected = true;
        }
        $this->assertTrue($updateRejected, 'Expected ImmutableRecordException on update.');

        // Direct delete rejection
        $deleteRejected = false;
        try {
            $closure->delete();
        } catch (ImmutableRecordException) {
            $deleteRejected = true;
        }
        $this->assertTrue($deleteRejected, 'Expected ImmutableRecordException on delete.');
    }

    private function createUsdCashAccount(): MoneyAccount
    {
        Currency::updateOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'minor_units' => 2, 'active' => true]);
        CompanyCurrency::firstOrCreate(
            ['company_id' => $this->company->id, 'currency_code' => 'USD'],
            ['enabled' => true, 'is_base' => false]
        );

        return app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_CASH,
            'currency_code' => 'USD',
            'name_ar' => 'صندوق الدولار',
            'name_en' => 'USD Cash Box',
        ]);
    }

    public function test_treasury_preserves_legacy_base_only_opening_without_inventing_native_balance(): void
    {
        $usd = $this->createUsdCashAccount();
        app(PostOpeningBalancesAction::class)->execute($this->company, now(), [
            ['account_id' => $usd->ledger_account_id, 'amount' => '350'],
        ], postedBy: $this->owner);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertOk();
        $row = collect($response->json('cash_accounts'))->firstWhere('public_id', $usd->public_id);
        $this->assertSame('350.000000', $row['balance_base']);
        $this->assertArrayHasKey('balance_currency', $row);
        $this->assertNull($row['balance_currency']);
        $this->assertFalse($row['currency_balance_available']);
    }

    public function test_treasury_returns_empty_lists_for_no_accounts(): void
    {
        CompanyMobileSetting::where('company_id', $this->company->id)->update(['approved_cash_account_id' => null]);
        MoneyAccount::where('company_id', $this->company->id)->forceDelete();

        $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertOk()
            ->assertJsonPath('cash_accounts', [])
            ->assertJsonPath('bank_accounts', []);
    }

    public function test_treasury_rejects_failed_cash_read(): void
    {
        $this->assertUnavailableTreasury($this->cashAccount);
    }

    public function test_treasury_does_not_return_partial_cash_results_when_bank_read_fails(): void
    {
        $this->assertUnavailableTreasury($this->bankAccount);
    }

    private function assertUnavailableTreasury(MoneyAccount $account): void
    {
        $account->ledgerAccount()->update(['normal_balance' => 'credit']);

        $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'LEDGER_UNAVAILABLE')
            ->assertJsonMissingPath('cash_accounts')
            ->assertJsonMissingPath('bank_accounts')
            ->assertDontSee('provenance');
    }

    public function test_shift_reports_include_canonical_cash_transfers_in_expected_balance(): void
    {
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);

        // Execute canonical transfer from bank to cash account: 250.00 ILS
        app(PostMoneyTransferAction::class)->execute($this->company, $this->owner, [
            'from_money_account_id' => $this->bankAccount->id,
            'to_money_account_id' => $this->cashAccount->id,
            'transfer_date' => now($this->company->timezone)->toDateString(),
            'from_amount' => '250.000000',
            'to_amount' => '250.000000',
            'from_exchange_rate' => '1.0000000000',
            'to_exchange_rate' => '1.0000000000',
            'idempotency_key' => 'transfer-test-'.Str::random(12),
            'notes' => 'Transfer from bank to cashier drawer',
        ]);

        $treasury = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertOk();
        $cash = collect($treasury->json('cash_accounts'))->firstWhere('public_id', $this->cashAccount->public_id);
        $bank = collect($treasury->json('bank_accounts'))->firstWhere('public_id', $this->bankAccount->public_id);
        $this->assertSame('250.000000', $cash['balance_currency']);
        $this->assertSame('-250.000000', $bank['balance_currency']);

        // 1. Shift summary expected_cash reflects the cash transfer
        $summaryResp = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary");
        $summaryResp->assertOk()
            ->assertJsonPath('expected_cash', '250.00');

        // 2. Shift close expected_cash reflects the cash transfer
        $closeResp = $this->withHeaders(array_merge($this->authHeader(), [
            'Idempotency-Key' => 'key-transfer-close-'.Str::random(12),
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '250.00',
        ]);

        $closeResp->assertOk()
            ->assertJsonPath('observation_recorded', true)
            ->assertJsonPath('is_shift_closed', false)
            ->assertJsonPath('expected_cash', '250.00')
            ->assertJsonPath('counted_cash', '250.00')
            ->assertJsonPath('variance', '0.00')
            ->assertJsonPath('variance_status', 'EXACT');
    }

    public function test_reports_permission_denial_for_unauthorized_actor(): void
    {
        // Create cashier without reports or money permissions
        $cashier = User::factory()->create(['name' => 'كاشير محدود']);
        $this->company->users()->attach($cashier->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->company->id);

        $role = Role::findOrCreate('RestrictedCashier', 'web');
        $role->syncPermissions(['sales.invoice.create']);
        $cashier->assignRole($role);

        $deviceId = (string) Str::uuid();
        MobileDevice::create(['device_id' => $deviceId, 'device_name' => 'Cashier Device', 'user_id' => $cashier->id]);
        $cashierToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $cashierToken),
            'device_id' => $deviceId,
            'user_id' => $cashier->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $cashier->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);

        $cashierHeaders = ['Authorization' => 'Bearer '.$cashierToken];

        // Shift summary forbidden
        $this->withHeaders($cashierHeaders)
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary")
            ->assertStatus(403);

        // Shift close forbidden
        $this->withHeaders(array_merge($cashierHeaders, ['Idempotency-Key' => 'cashier-close-1']))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", ['counted_cash' => '100.00'])
            ->assertStatus(403);
    }

    /**
     * @param  list<string>  $permissions
     * @return array{headers: array<string, string>, user: User, device: MobileDevice}
     */
    private function createActorWithPermissions(string $name, array $permissions): array
    {
        $actor = User::factory()->create(['name' => $name]);
        $this->company->users()->attach($actor->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->company->id);

        $role = Role::findOrCreate('Role_'.Str::random(8), 'web');
        $role->syncPermissions($permissions);
        $actor->assignRole($role);

        $deviceId = (string) Str::uuid();
        $device = MobileDevice::create(['device_id' => $deviceId, 'device_name' => $name.' Device', 'user_id' => $actor->id]);
        $rawToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $rawToken),
            'device_id' => $deviceId,
            'user_id' => $actor->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $actor->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);

        return [
            'headers' => ['Authorization' => 'Bearer '.$rawToken],
            'user' => $actor,
            'device' => $device,
        ];
    }

    public function test_shift_summary_and_close_allow_reports_financial_view_only(): void
    {
        $actor = $this->createActorWithPermissions('مراقب مالي', ['reports.financial.view']);

        // 1. Shift summary is allowed
        $summaryResp = $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary");
        $summaryResp->assertOk()
            ->assertJsonStructure([
                'company_id',
                'shift_date',
                'currency',
                'expected_cash',
                'sales_count',
            ]);

        // 2. Shift close is allowed and witnesses cash count observation contract
        $idempotencyKey = 'close-reports-only-'.Str::random(10);
        $closeResp = $this->withHeaders(array_merge($actor['headers'], [
            'Idempotency-Key' => $idempotencyKey,
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
            'notes' => 'عد نقدي بإذن التقارير فقط',
        ]);

        $closeResp->assertOk()
            ->assertJsonPath('observation_recorded', true)
            ->assertJsonPath('is_shift_closed', false)
            ->assertJsonPath('success', true);

        // 3. Treasury is allowed for reports.financial.view
        $treasuryResp = $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury");
        $treasuryResp->assertOk()
            ->assertJsonStructure([
                'company_id',
                'cash_accounts',
                'bank_accounts',
            ]);
    }

    public function test_shift_summary_and_close_forbid_money_cash_view_only(): void
    {
        $actor = $this->createActorWithPermissions('أمين صندوق بلا تقارير', ['money.cash.view']);

        // 1. Shift summary is strictly forbidden (least-privilege reports.financial.view required)
        $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary")
            ->assertStatus(403);

        // 2. Shift close is strictly forbidden
        $this->withHeaders(array_merge($actor['headers'], [
            'Idempotency-Key' => 'close-cash-only-'.Str::random(10),
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertStatus(403);

        // 3. Treasury is strictly forbidden
        $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertStatus(403);
    }

    public function test_shift_summary_and_close_forbid_neither_permission(): void
    {
        $actor = $this->createActorWithPermissions('بائع عادي', ['sales.invoice.view']);

        // 1. Shift summary forbidden
        $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-summary")
            ->assertStatus(403);

        // 2. Shift close forbidden
        $this->withHeaders(array_merge($actor['headers'], [
            'Idempotency-Key' => 'close-neither-'.Str::random(10),
        ]))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/shift-close", [
            'counted_cash' => '100.00',
        ])->assertStatus(403);

        // 3. Treasury is strictly forbidden
        $this->withHeaders($actor['headers'])
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/reports/treasury")
            ->assertStatus(403);
    }

    public function test_home_payables_require_supplier_visibility_and_financial_read_authority(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/home";
        foreach ([
            ['vendors.view'],
            ['vendors.view', 'purchasing.cost.view'],
            ['vendors.view', 'vendors.statement.view'],
            ['purchasing.cost.view', 'vendors.statement.view'],
        ] as $permissions) {
            $actor = $this->createActorWithPermissions('دليل الموردين', $permissions);
            $this->withHeaders($actor['headers'])->getJson($url)->assertOk()
                ->assertJsonPath('total_payables', null)
                ->assertJsonPath('recent_invoices', [])
                ->assertJsonPath('sales_today_count', null)
                ->assertJsonPath('sales_today_total', null);
        }
        $reader = $this->createActorWithPermissions('حسابات الموردين', ['vendors.view', 'purchasing.cost.view', 'vendors.statement.view']);
        $this->withHeaders($reader['headers'])->getJson($url)->assertOk()->assertJsonPath('total_payables', '0.00');
        setPermissionsTeamId($this->company->id);
        $reader['user']->syncRoles([]);
        $this->withHeaders($reader['headers'])->getJson($url)->assertOk()->assertJsonPath('total_payables', null);
    }

    public function test_home_uses_invoice_history_cutoff_and_keeps_each_currency_separate(): void
    {
        $this->createUsdCashAccount();
        $today = now($this->company->timezone);
        $customer = Customer::create([
            'company_id' => $this->company->id, 'name_ar' => 'زبون اليوم', 'name_en' => 'Today',
            'status' => 'active', 'created_by' => $this->owner->id,
        ]);
        foreach ([['USD', '3.5', '100'], ['ILS', '1', '12.37']] as [$currency, $rate, $price]) {
            $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id, 'document_locale' => 'en',
                'currency_code' => $currency, 'exchange_rate' => $rate,
                'issue_date' => $today->toDateString(), 'due_date' => $today->toDateString(),
                'lines' => [['item_description' => 'Service', 'quantity' => '1', 'unit_price' => $price]],
            ]);
            $invoice = app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        }
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'idempotency_key' => 'future-collection', 'customer_id' => $customer->id,
            'money_account_id' => $this->cashAccount->id, 'payment_method' => 'cash',
            'payment_date' => $today->copy()->addDay()->toDateString(),
            'amount' => '12.37', 'exchange_rate' => '1',
            'allocations' => [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '12.37']],
        ]);
        $base = "/api/mobile/v1/companies/{$this->company->public_id}";
        $history = $this->withHeaders($this->authHeader())->getJson($base.'/sales/invoices')->assertOk();
        $recent = $this->withHeaders($this->authHeader())->getJson($base.'/home')->assertOk()
            ->assertJsonPath('sales_today_count', 1)->assertJsonPath('sales_today_total', '12.37')
            ->assertJsonPath('recent_invoices.0.id', $invoice->public_id)
            ->assertJsonPath('recent_invoices.0.paid', '0.00')
            ->assertJsonPath('recent_invoices.0.remaining', '12.37')
            ->assertJsonPath('recent_invoices.0.payment_status', 'ON_CREDIT')
            ->assertJsonPath('recent_invoices.1.currency', 'USD')
            ->json('recent_invoices');
        foreach ($recent as $item) {
            $record = collect($history->json('invoices'))->firstWhere('id', $item['id']);
            foreach ($item as $key => $value) {
                $this->assertSame($record[$key], $value, $key);
            }
        }
    }

    public function test_home_and_product_redact_monetary_metrics_when_unauthorized(): void
    {
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        $cashier = User::factory()->create(['name' => 'كاشير دون أذونات تكلفة']);
        $this->company->users()->attach($cashier->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->company->id);

        // Role with only sales.invoice.view, no cost or money view
        $role = Role::findOrCreate('ViewOnlyCashier', 'web');
        $role->syncPermissions(['sales.invoice.view', 'inventory.stock.view']);
        $cashier->assignRole($role);

        $deviceId = (string) Str::uuid();
        MobileDevice::create(['device_id' => $deviceId, 'device_name' => 'POS 2', 'user_id' => $cashier->id]);
        $cashierToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $cashierToken),
            'device_id' => $deviceId,
            'user_id' => $cashier->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', $cashier->password), 0, 16),
            'expires_at' => now()->addHour(),
        ]);

        // Create test product with secret cost while company context is active
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $unit = Unit::create([
            'company_id' => $this->company->id,
            'code' => 'PCS',
            'name_ar' => 'قطعة',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);
        $product = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'SECRET-COST',
            'name_ar' => 'صنف سري التكلفة',
            'base_unit_id' => $unit->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'default_sale_price_base' => '10.000000',
            'default_purchase_cost_base' => '5.500000',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);
        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'is_default_sale' => true,
            'is_default_purchase' => true,
            'default_sale_price_base' => '10.000000',
            'active' => true,
        ]);

        $headers = ['Authorization' => 'Bearer '.$cashierToken];

        // 1. Home dashboard: cash_in_drawer, total_receivables, total_payables are NULL (not 0.00)
        $homeResp = $this->withHeaders($headers)
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/home");

        $homeResp->assertOk()
            ->assertJsonPath('cash_in_drawer', null)
            ->assertJsonPath('total_receivables', null)
            ->assertJsonPath('total_payables', null);

        // 2. Product detail: purchase_cost is NULL (cost redaction mandatory)
        $prodResp = $this->withHeaders($headers)
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products/{$product->public_id}");

        $prodResp->assertOk()
            ->assertJsonPath('sale_price', '10.000000')
            ->assertJsonPath('purchase_cost', null)
            ->assertJsonPath('cost_ils', null);
    }

    public function test_cross_tenant_access_is_strictly_denied(): void
    {
        $company2 = Company::factory()->create(['base_currency_code' => 'ILS', 'status' => 'active']);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/mobile/v1/companies/{$company2->public_id}/reports/shift-summary");

        // Cross-company access is blocked by tenancy boundary
        $this->assertContains($response->status(), [403, 404]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\PostMoneyTransferAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Workflows\CashWorkflows;
use App\Application\AI\Workflows\ExpenseTransfer;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\ExpenseCategory;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssistantPlatformFixture;
use Tests\TestCase;

final class AssistantExpenseTransferTest extends TestCase
{
    use RefreshDatabase;

    private const EXPENSE = 'Record cash expense 30.25 ILS for "Electricity" from "Cash - ILS" today';

    private const EXPENSE_AR = 'سجّل مصروف نقدي ٣٠٫٢٥ شيكل لفئة "كهرباء" من "الصندوق - ILS" اليوم';

    private const TRANSFER = 'Record internal transfer 50 ILS from "Cash - ILS" to "Main Bank" today';

    private const TRANSFER_AR = 'سجّل تحويل داخلي ٥٠ شيكل من "الصندوق - ILS" إلى "البنك الرئيسي" اليوم';

    private const DEPOSIT = 'حط ٢٠٠ من الصندوق بالبنك';

    private const DELIVERY = 'دفعت ٣٠ توصيل من الدرج';

    private AssistantIdentity $who;

    private ExpenseTransfer $workflow;

    private MoneyAccount $cash;

    private MoneyAccount $bank;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, [
            'name_ar' => 'متجر التجربة', 'name_en' => 'Test Shop', 'base_currency_code' => 'ILS',
        ]);
        $this->who = $this->identity($company, $owner);
        $this->workflow = app(ExpenseTransfer::class);
        $this->cash = MoneyAccount::where('company_id', $company->id)->where('currency_code', 'ILS')->where('account_type', 'cash')->sole();
        $this->category = ExpenseCategory::where('company_id', $company->id)->where('code', 'electricity')->sole();
        $this->bank = app(CreateMoneyAccountAction::class)->execute($company, $owner, [
            'account_type' => 'bank', 'currency_code' => 'ILS', 'name_en' => 'Main Bank', 'name_ar' => 'البنك الرئيسي',
            'account_number' => 'PRIVATE-ACCOUNT', 'iban' => 'PRIVATE-IBAN',
        ]);
    }

    private function identity(Company $company, User $user): AssistantIdentity
    {
        $this->actingAs($user);
        app(CompanyContext::class)->setCompany($company, $user);
        $request = Request::create('/api/assistant/v1/turn', 'POST');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        return AssistantIdentity::http($request);
    }

    private function startWorkflowSession(): void
    {
        $company = $this->who->company;
        $owner = $this->who->actor;
        AssistantPlatformFixture::enable($company);
        config(['assistant_platform.workflows_enabled' => true, 'session.driver' => 'database', 'session.connection' => null]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
        $session = Str::random(40);
        $token = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $session, 'user_id' => $owner->id, 'last_activity' => now()->timestamp,
            'payload' => base64_encode(serialize([
                auth()->guard('web')->getName() => $owner->id, 'password_hash_web' => $owner->getAuthPassword(),
                '_token' => $token, 'active_company_id' => $company->id, 'phase11_session_started_at' => now()->timestamp,
            ])),
        ]);
        $this->withCredentials()->withCookie(config('session.cookie'), $session)->withHeaders([
            'Origin' => 'https://localhost', 'X-CSRF-TOKEN' => $token,
            'X-Assistant-Workspace' => WorkspaceContext::proof($session, $owner->public_id, $company->public_id, ''),
        ]);
    }

    /** @param array<string,mixed> $fields */
    private function work(string $verb, array $fields): TestResponse
    {
        auth()->forgetGuards();

        return $this->postJson('https://localhost/api/assistant/v1/workflows/'.$verb, CashWorkflows::VERSION + $fields);
    }

    /** @return array<string,mixed> */
    private function review(string $text): array
    {
        return $this->work('prepare', ['request_key' => (string) Str::uuid(), 'text' => $text])
            ->assertOk()->assertJsonPath('kind', 'work_review')->assertJsonPath('state', 'awaiting_confirmation')->json();
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    private function approval(array $review): array
    {
        $fields = CashWorkflows::VERSION + ['request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'action_ref', 'review_digest']);

        return $fields + ['payload_digest' => Json::computeDigest($fields)];
    }

    public function test_palestinian_cash_instructions_need_review_and_commit_each_canonical_document_once(): void
    {
        $this->freezeTime();
        $today = now($this->who->company->timezone)->toDateString();
        $delivery = ExpenseCategory::where('company_id', $this->who->company->id)->where('code', 'delivery')->sole();
        $before = DB::table('document_sequences')->orderBy('id')->pluck('next_number', 'id')->all();
        $this->startWorkflowSession();
        $transfer = $this->review(self::DEPOSIT);
        $expense = $this->review(self::DELIVERY);
        self::assertSame('account.transfer', $transfer['action']);
        self::assertSame('expense.cash', $expense['action']);
        foreach ([
            [$transfer, 'transfer', '200.00', $this->bank, 'تحويل داخلي'],
            [$expense, 'out', '30.00', $delivery, $delivery->name_ar],
        ] as [$card, $direction, $amount, $other, $description]) {
            self::assertSame([
                'direction' => $direction, 'amount' => $amount, 'currency' => 'ILS', 'date' => $today,
                'account' => ['id' => $this->cash->public_id, 'label' => $this->cash->name_ar],
                'counterparty' => ['id' => $other->public_id, 'label' => $other->name_ar],
                'description' => $description, 'allocations' => [], 'unallocated' => null,
            ], $card['terms']);
        }
        self::assertStringNotContainsString('PRIVATE-', json_encode([$transfer, $expense], JSON_THROW_ON_ERROR));
        $this->work('prepare', ['request_key' => (string) Str::uuid(), 'text' => 'اعتمد'])->assertStatus(422);
        self::assertSame($before, DB::table('document_sequences')->orderBy('id')->pluck('next_number', 'id')->all());
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('money_transfers', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        foreach ([$transfer, $expense] as $card) {
            $approval = $this->approval($card);
            $receipt = $this->work('confirm', $approval)->assertOk()->assertHeader('X-Assistant-Document-Status', 'posted')
                ->assertJsonPath('state', 'committed')->json();
            self::assertSame($card['terms'], $receipt['terms']);
            $this->work('confirm', $approval)->assertExactJson($receipt);
            $this->work('status', Arr::only($approval, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest'])
                + ['lookup_id' => (string) Str::uuid()])->assertExactJson($receipt);
            $record = ['public_id' => $receipt['document']['id'], 'idempotency_key' => 'assistant-work:'.$approval['request_key']];
            if ($card['action'] === 'account.transfer') {
                $this->assertDatabaseHas('money_transfers', $record + ['transfer_date' => $today,
                    'from_money_account_id' => $this->cash->id, 'to_money_account_id' => $this->bank->id,
                    'from_amount' => '200.00', 'to_amount' => '200.00', 'from_currency_code' => 'ILS', 'to_currency_code' => 'ILS']);
            } else {
                $this->assertDatabaseHas('expenses', $record + ['expense_date' => $today, 'classification' => 'operating',
                    'money_account_id' => $this->cash->id, 'category_id' => $delivery->id, 'payment_method' => 'cash',
                    'amount' => '30.00', 'currency_code' => 'ILS', 'description' => $delivery->name_ar, 'vendor_id' => null]);
            }
        }
        $this->assertDatabaseCount('money_transfers', 1);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('posting_batches', 2);
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    /** @return array<string,array{string,string}|array{string,string,string}> */
    public static function newMatches(): array
    {
        return [
            'second cash drawer' => [self::DELIVERY, 'cash'],
            'second bank' => [self::DEPOSIT, 'bank'],
            'expense drawer in USD' => [self::DELIVERY, 'cash', 'USD'],
            'transfer source in JOD' => [self::DEPOSIT, 'cash', 'JOD'],
            'transfer destination in USD' => [self::DEPOSIT, 'bank', 'USD'],
            'same category in another language' => [self::DELIVERY, 'category'],
        ];
    }

    #[DataProvider('newMatches')]
    public function test_a_new_eligible_match_after_review_prevents_confirmation(string $text, string $change, string $currency = 'ILS'): void
    {
        $this->startWorkflowSession();
        $approval = $this->approval($this->review($text));
        $this->identity($this->who->company, $this->who->actor);
        if ($change === 'category') {
            $this->category->update(['name_en' => 'Delivery']);
        } else {
            app(CreateMoneyAccountAction::class)->execute($this->who->company, $this->who->actor, [
                'account_type' => $change, 'currency_code' => $currency, 'name_ar' => 'حساب آخر', 'name_en' => 'Another account',
            ]);
        }
        $this->work('confirm', $approval)->assertStatus(409)->assertJsonPath('code', 'STALE_REVIEW');
        $this->work('prepare', ['request_key' => (string) Str::uuid(), 'text' => $text])->assertStatus(422);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('money_transfers', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
    }

    public function test_omitting_currency_cannot_hide_another_currency_or_turn_a_foreign_account_into_ils(): void
    {
        $this->freezeTime();
        $transfer = $this->workflow->prepare($this->who, self::DEPOSIT);
        $expense = $this->workflow->prepare($this->who, self::DELIVERY);
        app(CreateMoneyAccountAction::class)->execute($this->who->company, $this->who->actor, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'بنك دولار',
        ]);
        $this->assertInvalidInstruction(self::DEPOSIT);
        self::assertSame($expense, $this->workflow->prepare($this->who, self::DELIVERY));
        app(CreateMoneyAccountAction::class)->execute($this->who->company, $this->who->actor, [
            'account_type' => 'cash', 'currency_code' => 'USD', 'name_ar' => 'صندوق دولار',
        ]);
        $this->assertInvalidInstruction(self::DELIVERY);
        self::assertSame($transfer['terms'], $this->workflow->prepare($this->who, 'حط ٢٠٠ ILS من الصندوق بالبنك')['terms']);
        self::assertSame($expense['terms'], $this->workflow->prepare($this->who, 'دفعت ٣٠ شيكل توصيل من الدرج')['terms']);
        self::assertSame('account.transfer', $this->workflow->prepare($this->who, self::TRANSFER)['kind']);
        $this->bank->update(['is_active' => false]);
        $this->cash->update(['is_active' => false]);
        $this->assertInvalidInstruction(self::DEPOSIT);
        $this->assertInvalidInstruction(self::DELIVERY);
    }

    public function test_generic_accounts_resolve_only_authorized_active_ils_records_and_keep_explicit_names_literal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-02 23:59:59', $this->who->company->timezone));
        $this->cash->update(['name_en' => 'Front register']);
        $this->bank->update(['name_en' => null]);
        $terms = $this->workflow->prepare($this->who, 'Move 200.05 ILS from the cash drawer to the bank')['terms'];
        self::assertSame('200.05', $terms['amount']);
        self::assertSame('2026-10-02', $terms['date']);
        self::assertSame(['id' => $this->cash->public_id, 'label' => 'Front register'], $terms['account']);
        self::assertSame(['id' => $this->bank->public_id, 'label' => $this->bank->name_ar], $terms['counterparty']);
        self::assertSame($terms, $this->workflow->prepare($this->who, 'Put ۲۰۰٫۰۵ from the till into the bank')['terms']);
        $this->travel(2)->seconds();
        $delivery = ExpenseCategory::where('company_id', $this->who->company->id)->where('code', 'delivery')->sole();
        $terms = $this->workflow->prepare($this->who, 'Paid 30.25 for delivery from the drawer')['terms'];
        self::assertSame('2026-10-03', $terms['date']);
        self::assertSame('30.25', $terms['amount']);
        self::assertSame(['id' => $delivery->public_id, 'label' => $delivery->name_en], $terms['counterparty']);
        self::assertSame($delivery->name_en, $terms['description']);
        self::assertSame($terms, $this->workflow->prepare($this->who, 'I paid ٣٠٫٢٥ ILS for delivery from the cash drawer')['terms']);
        $second = app(CreateMoneyAccountAction::class)->execute($this->who->company, $this->who->actor, [
            'account_type' => 'cash', 'currency_code' => 'ILS', 'name_ar' => 'الدرج', 'name_en' => 'Cash - ILS',
        ]);
        $this->assertInvalidInstruction(self::DEPOSIT);
        $this->assertInvalidInstruction(self::DELIVERY);
        self::assertSame($second->public_id, $this->workflow->prepare($this->who, self::EXPENSE)['terms']['account']['id']);
        $second->update(['is_active' => false]);
        self::assertSame($this->cash->public_id, $this->workflow->prepare($this->who, self::DEPOSIT)['terms']['account']['id']);
        $this->bank->update(['is_active' => false]);
        $this->assertInvalidInstruction(self::DEPOSIT);
        self::assertSame('expense.cash', $this->workflow->prepare($this->who, self::DELIVERY)['kind']);
        $this->cash->update(['is_active' => false]);
        $this->assertInvalidInstruction(self::DELIVERY);
    }

    public function test_delivery_needs_an_exact_active_category_and_cannot_mask_excluded_expenses(): void
    {
        $delivery = ExpenseCategory::where('company_id', $this->who->company->id)->where('code', 'delivery')->sole();
        $delivery->update(['name_ar' => 'توصيل خاص', 'name_en' => 'Special delivery']);
        $this->assertInvalidInstruction(self::DELIVERY);
        $delivery->update(['name_ar' => 'توصيل', 'name_en' => 'Delivery']);
        self::assertSame('توصيل', $this->workflow->prepare($this->who, self::DELIVERY)['terms']['description']);
        foreach (['Payroll', 'VAT', 'Bank fees', 'Attachment', 'Landed cost'] as $name) {
            $delivery->update(['name_en' => $name]);
            $this->assertInvalidInstruction(self::DELIVERY);
        }
        $delivery->update(['name_en' => 'Delivery', 'code' => 'landed_cost']);
        $this->assertInvalidInstruction(self::DELIVERY);
        $delivery->update(['code' => 'delivery', 'active' => false]);
        $this->assertInvalidInstruction(self::DELIVERY);
    }

    public function test_short_phrases_do_not_absorb_negations_other_actions_or_supplier_payments(): void
    {
        $supplier = 'دفعت ٢٥ شيكل نقدا للمورد "الورق" من "الصندوق - ILS" اليوم على الحساب';
        self::assertNull($this->workflow->prepare($this->who, $supplier));
        foreach ([
            'ما '.self::DELIVERY, 'لا '.self::DEPOSIT, self::DEPOSIT.' مع عمولة', self::DELIVERY.' وصورت الوصل',
            'دفعت ٣٠ راتب من الدرج', 'دفعت ٣٠ للمورّد من الدرج', 'دفعت ٣٠ توصيل وضريبة من الدرج',
            'دفعت ٣٠ توصيل من البنك', 'حط ٢٠٠ من الصندوق بحساب المورد', 'حط ٢٠٠ دولار من الصندوق بالبنك',
            'دفعت ٣٠٫٠٠١ توصيل من الدرج', 'حط ٠ من الصندوق بالبنك', self::DEPOSIT."\n",
            'Do not move 200 from cash to the bank', 'Put 200 from cash into the bank and send it',
            'Move 200 from cash to an external bank', 'Move 200 USD from cash to the bank',
            'Paid 30 for delivery from the drawer with VAT', 'Paid 30 for delivery from cash as landed cost',
            'Paid 30 to supplier from the drawer', 'Paid 30 for delivery from cash and attach receipt',
            'Paid 3e1 for delivery from cash', 'Paid -30 for delivery from cash', self::DEPOSIT.' و'.self::DELIVERY,
        ] as $text) {
            try {
                self::assertNull($this->workflow->prepare($this->who, $text), $text);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_explicit_bilingual_previews_are_exact_and_read_only(): void
    {
        $this->freezeTime();
        $before = DocumentSequence::orderBy('id')->pluck('next_number', 'id')->all();
        foreach ([
            [self::EXPENSE, 'expense.cash', 'out', '30.25', 'Cash - ILS', $this->category, 'Electricity'],
            [self::EXPENSE_AR, 'expense.cash', 'out', '30.25', 'الصندوق - ILS', $this->category, 'كهرباء'],
            [self::TRANSFER, 'account.transfer', 'transfer', '50.00', 'Cash - ILS', $this->bank, 'Main Bank'],
            [self::TRANSFER_AR, 'account.transfer', 'transfer', '50.00', 'الصندوق - ILS', $this->bank, 'البنك الرئيسي'],
            [str_replace(['٥٠', 'البنك الرئيسي'], ['50.00', 'Main Bank'], self::TRANSFER_AR),
                'account.transfer', 'transfer', '50.00', 'الصندوق - ILS', $this->bank, 'Main Bank'],
        ] as [$text, $kind, $direction, $amount, $label, $other, $otherLabel]) {
            $quote = $this->workflow->prepare($this->who, $text);
            self::assertSame($kind, $quote['kind']);
            self::assertNotEmpty($quote['terms']['description']);
            self::assertSame([
                'direction' => $direction, 'amount' => $amount, 'currency' => 'ILS', 'date' => now($this->who->company->timezone)->toDateString(),
                'account' => ['id' => $this->cash->public_id, 'label' => $label],
                'counterparty' => ['id' => $other->public_id, 'label' => $otherLabel],
                'description' => $quote['terms']['description'], 'allocations' => [], 'unallocated' => null,
            ], $quote['terms']);
            self::assertStringNotContainsString('PRIVATE-', json_encode($quote, JSON_THROW_ON_ERROR));
            self::assertSame($quote, $this->workflow->prepare($this->who, $text));
        }
        foreach ([str_replace('today', 'on 2026-10-02', self::EXPENSE), str_replace('اليوم', 'بتاريخ ٢٠٢٦-١٠-٠٢', self::TRANSFER_AR)] as $text) {
            self::assertSame('2026-10-02', $this->workflow->prepare($this->who, $text)['terms']['date']);
        }
        self::assertSame($before, DocumentSequence::orderBy('id')->pluck('next_number', 'id')->all());
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('money_transfers', 0);
        $this->assertDatabaseCount('posting_batches', 0);
    }

    public function test_rejects_incomplete_inexact_mixed_and_unsupported_instructions(): void
    {
        self::assertNull($this->workflow->prepare($this->who, 'Show expenses this month'));
        self::assertNull($this->workflow->prepare($this->who, 'دفعت للمورد ٥٠ شيكل'));
        foreach ([
            'Do not '.self::EXPENSE, 'لا '.self::TRANSFER_AR, str_replace('internal', 'external', self::TRANSFER),
            str_replace(' today', '', self::EXPENSE), str_replace('today', 'on 2026-02-29', self::TRANSFER),
            str_replace('30.25 ILS', '30.25', self::EXPENSE), str_replace('30.25', '0.00', self::EXPENSE),
            str_replace('50', '-50', self::TRANSFER), str_replace('50', '50.001', self::TRANSFER),
            str_replace('50', '1e2', self::TRANSFER), str_replace('50', '100000000000000', self::TRANSFER),
            str_replace('٥٠', '٥٠٫٠٠٠', self::TRANSFER_AR), str_replace('50 ILS', '50 USD', self::TRANSFER),
            str_replace('Electricity', 'Salary', self::EXPENSE), str_replace('Electricity', 'Elect', self::EXPENSE),
            str_replace('Cash - ILS', 'Main Bank', self::EXPENSE), str_replace('Main Bank', 'Cash - ILS', self::TRANSFER),
            str_replace('Main Bank', 'الصندوق - ILS', self::TRANSFER), str_replace('Main Bank', 'PRIVATE-IBAN', self::TRANSFER),
            self::EXPENSE.' with tax', self::EXPENSE.' attach receipt', self::EXPENSE.' as landed cost',
            self::EXPENSE_AR.' مع ضريبة', self::EXPENSE_AR.' وصورت الوصل', self::TRANSFER_AR.' مع عمولة',
            self::TRANSFER.' plus 1 ILS fee', self::TRANSFER.' by wire', self::TRANSFER.' and '.self::EXPENSE,
            self::TRANSFER."\n", str_replace('Cash', "Ca\u{202E}sh", self::TRANSFER),
        ] as $text) {
            $this->assertInvalidInstruction($text);
        }
    }

    public function test_today_rolls_over_at_company_midnight_and_bank_to_cash_preserves_direction(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-02 23:59:59', $this->who->company->timezone));
        $text = 'Record internal transfer 0.01 ILS from "Main Bank" to "Cash - ILS" today';
        $terms = $this->workflow->prepare($this->who, $text)['terms'];
        self::assertSame('0.01', $terms['amount']);
        self::assertSame('2026-10-02', $terms['date']);
        self::assertSame($this->bank->public_id, $terms['account']['id']);
        self::assertSame($this->cash->public_id, $terms['counterparty']['id']);
        $this->travel(2)->seconds();
        self::assertSame('2026-10-03', $this->workflow->prepare($this->who, $text)['terms']['date']);
        self::assertSame($terms, $this->workflow->prepare($this->who, str_replace('today', 'on 2026-10-02', $text))['terms']);
    }

    private function assertInvalidInstruction(string $text): void
    {
        try {
            $this->workflow->prepare($this->who, $text);
            self::fail('Unexpected instruction accepted: '.$text);
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_ambiguity_retirement_and_other_language_snapshot_changes_block_silent_reuse(): void
    {
        $initial = $this->workflow->prepare($this->who, self::TRANSFER);
        $this->bank->update(['name_ar' => 'بنك جديد']);
        self::assertNotSame($initial, $this->workflow->prepare($this->who, self::TRANSFER));
        $this->bank->update(['name_ar' => 'Cash - ILS']);
        $this->assertInvalidInstruction(self::TRANSFER);
        $this->bank->update(['name_ar' => 'بنك جديد', 'is_active' => false]);
        $this->assertInvalidInstruction(self::TRANSFER);
        $this->category->update(['name_en' => 'Fuel']);
        $this->assertInvalidInstruction(str_replace('Electricity', 'Fuel', self::EXPENSE));
        $this->category->update(['active' => false]);
        $this->assertInvalidInstruction(self::EXPENSE_AR);
    }

    public function test_an_alias_cannot_turn_payroll_fees_or_tax_into_an_ordinary_payment(): void
    {
        foreach (['Bank fees', 'VAT'] as $name) {
            $this->category->update(['name_en' => $name]);
            $this->assertInvalidInstruction(self::EXPENSE_AR);
        }
        $salary = ExpenseCategory::where('company_id', $this->who->company->id)->where('code', 'salary')->sole();
        $this->category->update(['name_en' => 'Electricity', 'ledger_account_id' => $salary->ledger_account_id]);
        $this->assertInvalidInstruction(self::EXPENSE);
    }

    public function test_view_and_create_require_current_source_and_account_grants(): void
    {
        $read = ['money.expense.view', 'money.transfer.view', 'money.cash.view'];
        self::assertSame([], $this->workflow->available($this->who, $read));
        self::assertSame(['expense.cash', 'account.transfer'], $this->workflow->available($this->who, $read, true));
        self::assertSame(['expense.cash'], $this->workflow->available($this->who, [...$read, 'money.expense.manage']));
        self::assertSame([], $this->workflow->available($this->who, ['money.transfer.create', 'money.transfer.view']));
        $clerk = User::factory()->create();
        $this->who->company->users()->attach($clerk->id, ['status' => 'active', 'is_owner' => false]);
        $identity = $this->identity($this->who->company, $clerk);
        $clerk->givePermissionTo([...$read, 'money.transfer.create', 'money.bank.view']);
        self::assertSame('account.transfer', $this->workflow->prepare($identity, self::TRANSFER)['kind']);
        self::assertSame('account.transfer', $this->workflow->prepare($identity, self::DEPOSIT)['kind']);
        $clerk->revokePermissionTo('money.bank.view');
        foreach ([self::TRANSFER, str_replace('Main Bank', 'Unknown Bank', self::TRANSFER), self::EXPENSE, self::DEPOSIT, self::DELIVERY] as $text) {
            try {
                $this->workflow->prepare($identity, $text);
                self::fail('Restricted action accepted.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_identity_must_match_the_active_company_even_with_identically_named_records(): void
    {
        $who = $this->who;
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($who->actor, [
            'name_ar' => 'متجر آخر', 'name_en' => 'Other Shop', 'base_currency_code' => 'ILS',
        ]);
        $this->identity($other, $who->actor);
        $this->expectException(AuthorizationException::class);
        $this->workflow->prepare($who, self::EXPENSE);
    }

    public function test_expense_verification_binds_the_original_category_and_receipt_after_retirement(): void
    {
        $who = $this->who;
        $terms = $this->workflow->prepare($who, self::EXPENSE)['terms'];
        $key = 'assistant-work:'.Str::uuid();
        $expense = app(PostExpenseAction::class)->execute($who->company, $who->actor, [
            'idempotency_key' => $key, 'category_id' => $this->category->id, 'expense_date' => $terms['date'],
            'description' => $terms['description'], 'currency_code' => 'ILS', 'amount' => '30.25', 'exchange_rate' => '1',
            'classification' => 'operating', 'payment_method' => 'cash', 'money_account_id' => $this->cash->id,
        ]);
        $document = ['id' => $expense->public_id, 'number' => $expense->expense_number];
        $this->category->update(['name_en' => 'Renamed', 'active' => false]);
        $this->cash->update(['is_active' => false]);
        $this->workflow->verify($who, 'expense.cash', $terms, $document, $key);
        foreach ([
            [$terms, $document, 'assistant-work:'.Str::uuid()],
            [['amount' => '30.26'] + $terms, $document, $key],
            [['counterparty' => $terms['account']] + $terms, $document, $key],
            [$terms, ['number' => 'EXP-WRONG'] + $document, $key],
        ] as [$review, $receipt, $attempt]) {
            try {
                $this->workflow->verify($who, 'expense.cash', $review, $receipt, $attempt);
                self::fail('Mismatched expense receipt accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('expenses', 1);
        $other = User::factory()->create();
        $who->company->users()->attach($other->id, ['status' => 'active', 'is_owner' => false]);
        $reader = $this->identity($who->company, $other);
        $other->givePermissionTo(['money.expense.view', 'money.cash.view']);
        $this->expectException(InvalidArgumentException::class);
        $this->workflow->verify($reader, 'expense.cash', $terms, $document, $key);
    }

    public function test_transfer_verification_checks_both_legs_and_frozen_names(): void
    {
        $who = $this->who;
        $terms = $this->workflow->prepare($who, self::TRANSFER_AR)['terms'];
        $key = 'assistant-work:'.Str::uuid();
        $transfer = app(PostMoneyTransferAction::class)->execute($who->company, $who->actor, [
            'idempotency_key' => $key, 'transfer_date' => $terms['date'], 'notes' => $terms['description'],
            'from_money_account_id' => $this->cash->id, 'to_money_account_id' => $this->bank->id,
            'from_amount' => '50', 'to_amount' => '50', 'from_exchange_rate' => '1', 'to_exchange_rate' => '1',
        ]);
        $document = ['id' => $transfer->public_id, 'number' => $transfer->transfer_number];
        $this->bank->update(['name_ar' => 'اسم جديد', 'is_active' => false]);
        $this->workflow->verify($who, 'account.transfer', $terms, $document, $key);
        [$terms['account'], $terms['counterparty']] = [$terms['counterparty'], $terms['account']];
        $this->expectException(InvalidArgumentException::class);
        $this->workflow->verify($who, 'account.transfer', $terms, $document, $key);
    }
}

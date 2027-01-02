<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Accounting\ReverseOpeningTradeItemAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\TradeOpeningForm;
use App\Application\AI\Records\TradeOpenings;
use App\Application\Platform\SupportViewContext;
use App\Models\CompanyMobileSetting;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\OpeningTradeItem;
use App\Models\User;
use App\Models\Vendor;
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

final class AssistantTradeOpeningsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.openings_enabled' => true, 'assistant_platform.records_enabled' => true]);
        $this->context();
        $this->customer->update(['code' => '001']);
        Vendor::create(['company_id' => $this->company->id, 'code' => 'م-٠١', 'name_en' => 'Paper', 'name_ar' => 'الورق',
            'status' => 'active', 'created_by' => $this->owner->id]);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,string|null> */
    private function form(): array
    {
        return ['party_code' => '001', 'opening_date' => now($this->company->timezone)->toDateString(),
            'due_date' => null, 'amount' => '120.01', 'original_reference' => '00042'];
    }

    /** @param array<string,mixed> $input */
    private function opening(string $verb, array $input = []): TestResponse
    {
        return $this->api('openings/'.$verb, ['opening_version' => 1] + $input);
    }

    /** @param array<string,mixed> $changes */
    private function reviewOpening(array $changes = [], string $action = 'customer.opening'): TestResponse
    {
        return $this->opening('prepare', ['action' => $action, 'request_key' => (string) Str::uuid(), 'form' => $changes + $this->form()]);
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function event(array $review): array
    {
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $input = ['protocol_version' => 1, 'opening_version' => 1,
            'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event): TestResponse
    {
        return $this->opening('status', ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_support_and_platform_operators_cannot_use_an_existing_identity(): void
    {
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());
        $who = AssistantIdentity::http(request());
        $service = app(TradeOpenings::class);
        $permissions = ['settings.accounting.manage', 'customers.view', 'customers.manage'];
        self::assertSame(['customer.opening'], $service->available($who, $permissions, true));
        app(SupportViewContext::class)->activate([]);
        try {
            self::assertSame([], $service->available($who, $permissions, true));
            $service->prepare($who, 'customer.opening', $this->form());
            self::fail('Support view prepared a receivable');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        } finally {
            app(SupportViewContext::class)->clear();
        }
        DB::table('platform_operator_grants')->insert(['user_id' => $this->owner->id, 'active' => true, 'permissions' => '[]']);
        self::assertSame([], $service->available($who, $permissions, true));
    }

    public function test_current_walk_in_and_accounting_authority_block_pending_approval(): void
    {
        $event = $this->event($this->reviewOpening()->assertOk()->json());
        CompanyMobileSetting::updateOrCreate(['company_id' => $this->company->id], ['walk_in_customer_id' => $this->customer->id]);
        $this->opening('confirm', $event)->assertConflict();
        $this->reviewOpening()->assertUnprocessable();
        $this->context();
        CompanyMobileSetting::where('company_id', $this->company->id)->update(['walk_in_customer_id' => null]);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('settings.accounting.manage');
        $this->opening('confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('opening_trade_items', 0);
    }

    public function test_exact_form_and_calendar_boundaries(): void
    {
        $form = ['amount' => '999999999999.99', 'due_date' => '2024-02-29', 'original_reference' => null] + $this->form();
        self::assertSame($form['amount'], TradeOpeningForm::normalize('customer.opening', $form)['amount']);
        $code = "أ\u{0640}م\u{064e}ل،١";
        self::assertSame($code, TradeOpeningForm::normalize('customer.opening', ['party_code' => $code] + $form)['party_code']);
        foreach ([['party_code' => "a\u{fb50}"], ['original_reference' => "x\u{fe0f}"], ['amount' => 1], ['amount' => '00.01'], ['amount' => '0.00'], ['amount' => '1.0'], ['amount' => '1.001'],
            ['amount' => '1000000000000.00'], ['amount' => '1e2'], ['party_code' => 1], ['party_code' => ' 001'],
            ['party_code' => "00\u{200B}1"], ['opening_date' => '2025-02-29'], ['due_date' => '2026-04-31'],
            ['original_reference' => "e\u{301}"], ['original_reference' => "x\u{202E}y"], ['original_reference' => '<x>'],
            ['original_reference' => str_repeat('a', 101)], ['currency' => 'ILS']] as $change) {
            try {
                TradeOpeningForm::normalize('customer.opening', $change + $form);
                self::fail('Invalid opening accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->reviewOpening(['opening_date' => now($this->company->timezone)->addDay()->toDateString()])->assertUnprocessable();
        $this->reviewOpening(['party_code' => '1'])->assertUnprocessable();
        $this->opening('prepare', ['action' => 'customer.opening', 'request_key' => (string) Str::uuid(),
            'form' => Arr::except($form, 'due_date')])->assertUnprocessable();
    }

    public function test_only_the_latest_review_can_post_and_original_journal_drift_blocks_recovery(): void
    {
        $review = $this->reviewOpening()->assertOk()->json();
        $form = ['amount' => '0.01', 'due_date' => '2031-01-01', 'original_reference' => '0'] + $this->form();
        $revised = $this->opening('revise', ['request_key' => (string) Str::uuid(), 'action' => 'customer.opening',
            'form' => $form] + Arr::only($review, ['operation_ref', 'review_ref', 'revision']))
            ->assertOk()->assertJsonPath('terms.form.original_reference', '0')->assertJsonPath('terms.form.amount', '0.01')->json();
        $this->opening('confirm', $this->event($review))->assertConflict();
        $this->assertDatabaseCount('opening_trade_items', 0);
        $event = $this->event($revised);
        $this->opening('confirm', $event)->assertOk();
        $item = DB::table('opening_trade_items')->sole();
        self::assertSame('0.010000', $item->carrying_value_base);
        self::assertSame('2031-01-01', $item->due_date);
        self::assertSame('0', $item->original_reference);
        DB::table('posting_lines')->where('posting_batch_id', $item->posting_batch_id)
            ->where('line_number', 1)->update(['transaction_amount' => '0.010001']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_approved_receivable_is_gl_only_and_replays_immutable_terms_after_rename_and_reversal(): void
    {
        $this->opening('capabilities')->assertOk()->assertJsonPath('actions', ['customer.opening', 'vendor.opening']);
        $counts = [];
        foreach (['stock_movements', 'customer_payments', 'vendor_payments', 'sales_invoices', 'purchases'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $review = $this->reviewOpening()->assertOk()->assertJsonPath('terms.direction', 'receivable')
            ->assertJsonPath('terms.party.code', '001')->assertJsonPath('terms.party.id', $this->customer->public_id)
            ->assertJsonPath('terms.currency', 'ILS')->assertJsonMissingPath('private')->json();
        $event = $this->event($review);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->assertDatabaseCount('opening_trade_items', 0);
        $receipt = $this->opening('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertDontSee('batch')->json();
        $this->context();
        $item = OpeningTradeItem::where('idempotency_key', 'assistant-record:'.$event['request_key'])->sole();
        self::assertEquals(['id' => $item->public_id, 'number' => null], $receipt['record']);
        self::assertSame('00042', $item->original_reference);
        $this->assertJournal($item, 'accounts_receivable', 'opening_balance_equity');
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->customer->update(['name_en' => 'New name', 'code' => '002']);
        $this->opening('confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->context();
        self::assertSame('001', $item->refresh()->party_snapshot['code']);
        $reversed = app(ReverseOpeningTradeItemAction::class)->execute($item, $this->owner, 'Incorrect prior balance');
        $this->owner->roles()->firstOrFail()->revokePermissionTo('ai.assistant.use');
        config(['assistant_platform.openings_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->lookup($event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'reversed');
        $this->opening('confirm', $event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'reversed');
        DB::table('posting_lines')->where('posting_batch_id', $reversed->reversal_posting_batch_id)
            ->where('line_number', 1)->update(['transaction_amount' => '120.010001']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    private function assertJournal(OpeningTradeItem $item, string $debit, string $credit): void
    {
        $lines = DB::table('posting_lines as l')->join('ledger_accounts as a', 'l.ledger_account_id', '=', 'a.id')
            ->where('posting_batch_id', $item->posting_batch_id)->orderBy('line_number')->get();
        self::assertSame([$debit, $credit], $lines->pluck('system_key')->all());
        self::assertSame(['120.010000', '0.000000'], $lines->pluck('debit_base')->all());
        self::assertSame(['0.000000', '120.010000'], $lines->pluck('credit_base')->all());
    }

    public function test_only_an_economically_verified_reversal_allows_replacement_of_a_prior_amount(): void
    {
        $event = $this->event($this->reviewOpening()->assertOk()->json());
        $this->opening('confirm', $event)->assertOk();
        $this->context();
        $item = OpeningTradeItem::where('idempotency_key', 'assistant-record:'.$event['request_key'])->sole();
        $reversed = app(ReverseOpeningTradeItemAction::class)->execute($item, $this->owner, 'Mistaken amount');
        $candidate = $this->event($this->reviewOpening()->assertOk()->json());
        $batch = DB::table('posting_batches')->where('id', $reversed->reversal_posting_batch_id);
        $effective = $batch->value('posting_date');
        $batch->update(['posting_date' => now($this->company->timezone)->addDay()->toDateString()]);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->reviewOpening()->assertStatus(503)->assertJsonMissingPath('terms');
        $this->opening('confirm', $candidate)->assertStatus(503)->assertJsonMissingPath('record');
        $this->assertDatabaseCount('opening_trade_items', 1);
        $batch->update(['posting_date' => $effective]);
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'reversed');
        foreach ([$item->posting_batch_id, $reversed->reversal_posting_batch_id] as $batch) {
            $line = DB::table('posting_lines')->where('posting_batch_id', $batch)->where('line_number', 1);
            $line->update(['transaction_amount' => '120.010001']);
            $this->reviewOpening()->assertStatus(503)->assertJsonMissingPath('terms');
            $this->opening('confirm', $candidate)->assertStatus(503)->assertJsonMissingPath('record');
            $this->assertDatabaseCount('opening_trade_items', 1);
            $line->update(['transaction_amount' => '120.010000']);
        }
        $this->opening('confirm', $candidate)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('opening_trade_items', 2);
    }

    public function test_an_opening_key_blocks_another_shop_clerks_stock_command(): void
    {
        $this->assertSharedPostingKey('openings', 'corrections');
    }

    public function test_a_stock_key_blocks_another_shop_clerks_opening_command(): void
    {
        $this->assertSharedPostingKey('corrections', 'openings');
    }

    private function assertSharedPostingKey(string $first, string $next): void
    {
        config(['assistant_platform.inventory_enabled' => true, 'assistant_platform.corrections_enabled' => true]);
        $shared = (string) Str::uuid();
        $prepare = function (string $profile) use ($shared): array {
            $version = $profile === 'openings' ? ['opening_version' => 1] : ['correction_version' => 1];
            $input = $profile === 'openings'
                ? ['action' => 'customer.opening', 'form' => $this->form()]
                : ['action' => 'stock.damage', 'form' => [
                    'product' => 'ST-302', 'warehouse' => $this->warehouse->code, 'expiry_date' => null,
                    'unit_code' => 'test-notebook', 'quantity' => '2', 'lot_number' => null,
                    'reason' => 'Damaged carton', 'unit_cost_base' => null,
                ]];
            $review = $this->api($profile.'/prepare', $version + $input + ['request_key' => (string) Str::uuid()])->assertOk()->json();
            $event = $version + ['protocol_version' => 1, 'request_key' => $shared, 'client_event_id' => (string) Str::uuid()]
                + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

            return $event + ['payload_digest' => Json::computeDigest($event)];
        };
        $original = $prepare($first);
        $receipt = $this->api($first.'/confirm', $original)->assertOk()->json();
        $this->context();
        $owner = $this->owner;
        $clerk = User::factory()->create(['locale' => 'en']);
        $this->company->users()->attach($clerk->id, ['status' => 'active', 'is_owner' => false]);
        $clerk->givePermissionTo(['inventory.stock.view', 'inventory.stock.adjust', 'customers.view',
            'customers.manage', 'settings.accounting.manage', 'ai.assistant.use']);
        $this->owner = $clerk;
        $this->startAssistantSession();
        $duplicate = $prepare($next);
        $this->api($next.'/status', ['lookup_id' => (string) Str::uuid()] + Arr::except($duplicate,
            ['revision', 'review_ref', 'action_ref', 'review_digest']))->assertOk()->assertJsonPath('state', 'unknown');
        $this->api($next.'/confirm', $duplicate)->assertConflict()->assertJsonMissingPath('record');
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->owner = $owner;
        $this->startAssistantSession();
        $this->api($first.'/confirm', $original)->assertOk()->assertExactJson($receipt);
    }

    public function test_vendor_direction_and_cost_grant_are_required_even_for_recovery(): void
    {
        $review = $this->reviewOpening(['party_code' => 'م-٠١', 'original_reference' => null], 'vendor.opening')
            ->assertOk()->assertJsonPath('terms.direction', 'payable')->assertJsonPath('terms.party.code', 'م-٠١')->json();
        $event = $this->event($review);
        $this->opening('confirm', $event)->assertOk();
        $this->context();
        $this->assertJournal(OpeningTradeItem::query()->sole(), 'opening_balance_equity', 'accounts_payable');
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->lookup($event)->assertForbidden();
        $this->opening('confirm', $event)->assertForbidden();
        $this->opening('capabilities')->assertOk()->assertJsonPath('actions', ['customer.opening']);
        $this->reviewOpening(['party_code' => 'م-٠١'], 'vendor.opening')->assertForbidden();
    }

    public function test_approval_is_bound_to_locked_party_and_legacy_control_state(): void
    {
        $review = $this->reviewOpening()->assertOk()->json();
        DB::table('customers')->where('id', $this->customer->id)->update(['name_en' => 'Changed', 'name_ar' => 'تعديل']);
        $this->opening('revise', ['request_key' => (string) Str::uuid(), 'action' => 'customer.opening',
            'form' => ['amount' => '1.00'] + $this->form()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision']))->assertConflict();
        $this->opening('confirm', $this->event($review))->assertConflict();
        $event = $this->event($this->reviewOpening()->assertOk()->json());
        DB::table('posting_batches')->where('id', $this->priorInvoice->posting_batch_id)->update(['source_type' => 'opening_balance']);
        $this->opening('confirm', $event)->assertConflict();
        $this->reviewOpening()->assertUnprocessable();
        $this->assertDatabaseCount('opening_trade_items', 0);
    }

    public function test_two_pending_requests_cannot_post_the_same_debt_and_conflicting_evidence_is_unavailable(): void
    {
        $first = $this->event($this->reviewOpening()->assertOk()->json());
        $second = $this->event($this->reviewOpening()->assertOk()->json());
        $this->opening('confirm', $first)->assertOk();
        $this->opening('confirm', $second)->assertConflict();
        $this->reviewOpening(['amount' => '0.01'])->assertUnprocessable();
        $this->reviewOpening(['original_reference' => null])->assertUnprocessable();
        $this->assertDatabaseCount('opening_trade_items', 1);
        DB::table('opening_trade_items')->update(['source_identity' => 'manual']);
        $this->lookup($first)->assertStatus(503)->assertJsonMissingPath('record');
        $this->opening('confirm', $first)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_separate_prior_documents_with_identical_dates_and_values_remain_distinguishable(): void
    {
        $first = $this->event($this->reviewOpening()->assertOk()->json());
        $this->opening('confirm', $first)->assertOk();
        $second = $this->event($this->reviewOpening(['original_reference' => '00043'])->assertOk()->json());
        $this->opening('confirm', $second)->assertOk();
        $this->assertDatabaseCount('opening_trade_items', 2);
        $this->reviewOpening(['original_reference' => null])->assertUnprocessable();
        $this->reviewOpening(['original_reference' => '00043', 'amount' => '2.00'])->assertUnprocessable();
        $this->lookup($first)->assertOk()->assertJsonPath('state', 'saved');
    }

    public function test_failed_delivery_rolls_back_item_journal_and_claim_before_retry(): void
    {
        $event = $this->event($this->reviewOpening()->assertOk()->json());
        $before = DB::table('posting_lines')->count();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->opening('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        $this->assertDatabaseCount('opening_trade_items', 0);
        $this->assertDatabaseCount('posting_lines', $before);
        $this->assertDatabaseMissing('posting_batches', ['source_type' => 'opening_trade_item']);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->opening('confirm', $event)->assertOk();
    }

    public function test_native_confirmation_uses_the_same_approval_and_canonical_journal(): void
    {
        config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true]);
        $device = (string) Str::uuid();
        MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $device,
            'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
        $token = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileAccessToken::create(['token_hash' => hash('sha256', $token), 'device_id' => $device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        auth()->forgetGuards();
        app(CompanyContext::class)->clear(true);
        $url = 'https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/openings/';
        $review = $this->withToken($token)->postJson($url.'prepare', ['protocol_version' => 1, 'opening_version' => 1,
            'request_key' => (string) Str::uuid(), 'action' => 'customer.opening', 'form' => $this->form()])->assertOk()->json();
        $this->withToken($token)->postJson($url.'confirm', $this->event($review))->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('opening_trade_items', 1);
    }
}

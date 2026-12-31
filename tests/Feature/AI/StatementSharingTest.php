<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Messaging\Enrollment;
use App\Application\AI\Messaging\Sender;
use App\Models\AiCompanyPolicy;
use App\Models\PublicShare;
use App\Services\Sales\PublicShareService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\AssistantWebFixture;
use Tests\Support\SyntheticStatementRecipient;
use Tests\TestCase;

final class StatementSharingTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['sharing_version' => 1];

    private const SCOPE = ['channel' => 'synthetic_whatsapp', 'scope' => 'all_currencies'];

    private PublicShare $link;

    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->parse('2026-12-29 10:00:00 UTC'));
        $this->startWebAssistant();
        $this->tenant();
        $this->day = now($this->company->timezone)->toDateString();
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
            'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true]);
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
            'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => ['customers.statement']]]]);
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    public function test_unavailable_by_default(): void
    {
        $this->api('sharing/capabilities', self::VERSION)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    /** @return array<string,mixed> */
    private function selection(): array
    {
        SyntheticStatementRecipient::configure();
        $this->customer->update(['code' => '001', 'whatsapp' => '15550102030']);
        $this->invoice('1.00', '1', 'ILS', ['issue_date' => $this->day]);
        $this->invoice('33.90', '3.50', 'USD', ['issue_date' => $this->day]);
        $this->link = app(PublicShareService::class)->createShare($this->company, $this->owner, PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $this->customer->id, now()->addDay(), 'sample-secret', scope: ['from' => $this->day, 'to' => $this->day, 'locale' => 'en'])['share'];

        return self::VERSION + self::SCOPE + ['request_key' => (string) Str::uuid(), 'party_code' => '001', 'party_id' => $this->customer->public_id, 'from' => $this->day, 'to' => $this->day];
    }

    /** @return array<string,mixed> */
    private function review(): array
    {
        $request = $this->selection();
        SyntheticStatementRecipient::grant($this->link, $this->customer);
        $card = $this->api('sharing/review', $request)->assertOk()->assertJsonPath('recipient', '•••• 2030')
            ->assertJsonPath('currencies.0.currency', 'ILS')->assertJsonPath('currencies.1.currency', 'USD')
            ->assertJsonPath('currencies.1.closing', '33.90')->assertDontSee('15550102030')->assertDontSee('sample-secret')->json();
        self::assertSame(0, DB::table('assistant_statement_reviews')->where('state', 'simulated')->count());

        return self::VERSION + self::SCOPE + ['request_key' => (string) Str::uuid(), 'review_ref' => $request['request_key'], 'review_digest' => $card['review_digest'], 'share_id' => $card['share_id']];
    }

    public function test_only_an_explicit_approval_records_one_simulation_and_lookup_never_sends(): void
    {
        $proof = $this->review();
        $this->api('sharing/approve', $proof)->assertBadRequest();
        $this->api('sharing/approve', $proof + ['approved' => false])->assertBadRequest();
        $this->api('sharing/approve', ['scope' => 'ILS', 'approved' => true] + $proof)->assertBadRequest();
        $this->api('sharing/approve', ['review_digest' => 'sha256:'.str_repeat('0', 64), 'approved' => true] + $proof)->assertConflict();
        $agree = $proof + ['approved' => true];
        $receipt = $this->api('sharing/approve', $agree)->assertOk()->assertJsonPath('state', 'simulated')->json();
        $this->api('sharing/approve', $agree)->assertExactJson($receipt);
        $this->api('sharing/status', $proof)->assertExactJson($receipt);
        $this->api('sharing/approve', ['request_key' => (string) Str::uuid()] + $agree)->assertConflict();
        self::assertSame(1, DB::table('assistant_statement_reviews')->where('state', 'simulated')->count());
        self::assertSame(1, DB::table('public_shares')->count());
        self::assertSame(0, DB::table('assistant_message_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_new_login_can_recover_a_success_without_resending(): void
    {
        $proof = $this->review();
        $receipt = $this->api('sharing/approve', $proof + ['approved' => true])->assertOk()->json();
        $this->startAssistantSession();
        $this->api('sharing/status', $proof)->assertOk()->assertExactJson($receipt);
        self::assertSame(1, DB::table('assistant_statement_simulations')->count());
    }

    public function test_new_login_can_close_but_cannot_approve_an_old_review(): void
    {
        $proof = $this->review();
        $this->startAssistantSession();
        $this->api('sharing/approve', $proof + ['approved' => true])->assertConflict();
        $this->api('sharing/status', $proof)->assertOk()->assertJsonPath('state', 'not_simulated');
        self::assertSame(0, DB::table('assistant_statement_simulations')->count());
    }

    public function test_two_reviews_cannot_simulate_the_same_share_twice(): void
    {
        $proof = $this->review();
        $selection = self::VERSION + self::SCOPE + ['request_key' => (string) Str::uuid(), 'party_code' => '001', 'party_id' => $this->customer->public_id, 'from' => $this->day, 'to' => $this->day];
        $second = $this->api('sharing/review', $selection)->assertOk()->json();
        $this->api('sharing/review', $selection)->assertExactJson($second);
        $other = ['review_ref' => $selection['request_key'], 'review_digest' => $second['review_digest'], 'request_key' => (string) Str::uuid()] + $proof;
        $this->api('sharing/approve', $proof + ['approved' => true])->assertOk();
        $this->api('sharing/approve', $other + ['approved' => true])->assertForbidden();
        $this->api('sharing/status', $other)->assertOk()->assertJsonPath('state', 'not_simulated');
        self::assertSame(1, DB::table('assistant_statement_simulations')->count());
    }

    public function test_lookup_before_arrival_closes_the_review_even_for_a_delayed_approval(): void
    {
        $proof = $this->review();
        $response = $this->api('sharing/status', $proof)->assertOk()->assertJsonPath('state', 'not_simulated')->assertJsonPath('simulated_at', null)->json();
        $this->api('sharing/approve', $proof + ['approved' => true])->assertExactJson($response);
        self::assertSame(0, DB::table('assistant_statement_reviews')->where('state', 'simulated')->count());
    }

    public function test_absent_consent_and_changed_scope_cannot_open_a_review(): void
    {
        $request = $this->selection();
        $this->api('sharing/review', $request)->assertForbidden();
        SyntheticStatementRecipient::grant($this->link, $this->customer);
        $this->api('sharing/review', ['party_id' => (string) Str::ulid()] + $request)->assertForbidden();
        $this->api('sharing/review', ['from' => '2026-12-28'] + $request)->assertForbidden();
        $this->api('sharing/review', ['channel' => 'email'] + $request)->assertBadRequest();
        $this->api('sharing/review', $request + ['recipient' => 'other'])->assertBadRequest();
        self::assertSame(0, DB::table('assistant_statement_reviews')->count());
    }

    /** @return iterable<string,array{string}> */
    public static function changes(): iterable
    {
        foreach (['withdraw', 'epoch', 'shorter_consent', 'stop', 'phone_stop', 'phone', 'revoke', 'expired', 'review_timeout', 'permissions', 'policy'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('changes')]
    public function test_rechecks_before_approval(string $change): void
    {
        $proof = $this->review();
        $this->tenant();
        switch ($change) {
            case 'withdraw': DB::table('assistant_statement_consents')->update(['withdrawn_at' => now()]);
                break;
            case 'epoch':
                DB::table('assistant_statement_consents')->update(['epoch' => (string) Str::uuid()]);
                break;
            case 'shorter_consent':
                DB::table('assistant_statement_consents')->update(['expires_at' => now('UTC')->addHour()]);
                break;
            case 'phone_stop':
                $sender = new Sender(null, '15550102030');
                DB::transaction(fn () => app(Enrollment::class)->suppress($sender->key, null, 'stop'));
                break;
            case 'stop':
                $sender = new Sender('SYNTHETIC_2030', null);
                DB::transaction(fn () => app(Enrollment::class)->suppress($sender->key, null, 'stop'));
                DB::table('assistant_message_suppressions')->delete();
                break;
            case 'phone': $this->customer->update(['whatsapp' => '15550102031']);
                break;
            case 'revoke': app(PublicShareService::class)->revokeShare($this->link, $this->owner);
                break;
            case 'expired': $this->travel(2)->days();
                break;
            case 'review_timeout': $this->travel(5)->minutes();
                break;
            case 'permissions': $role = $this->owner->roles()->firstOrFail();
                self::assertInstanceOf(Role::class, $role);
                $role->revokePermissionTo('sales.document.share');
                break;
            case 'policy': AiCompanyPolicy::where('company_id', $this->company->id)->update(['enabled' => false]);
                break;
        }
        $this->api('sharing/approve', $proof + ['approved' => true])->assertJsonPath('kind', 'exception')->assertJsonMissingPath('currencies');
        self::assertSame(0, DB::table('assistant_statement_reviews')->where('state', 'simulated')->count());
        self::assertSame(0, DB::table('assistant_statement_simulations')->count());
        Http::assertNothingSent();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AI\Messaging\Enrollment;
use App\Application\AI\Messaging\MessageCards;
use App\Application\AI\Messaging\MessageReviews;
use App\Application\AI\Messaging\MessagingAlerts;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Messaging\MessagingWorker;
use App\Application\AI\Messaging\Outbox;
use App\Application\AI\Messaging\SenderAuthority;
use App\Application\AI\Messaging\SyntheticWhatsApp;
use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Platform\SupportViewContext;
use App\Models\AiCompanyPolicy;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Mobile\Contract\CanonicalJsonSerializer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AssistantPlatformFixture;
use Tests\TestCase;

final class AssistantMessagingTest extends TestCase
{
    use RefreshDatabase;

    private const string WEB = '/assistant/whatsapp';

    private const string HOOK = '/webhooks/assistant/whatsapp';

    private const string SENDER = 'PS.123456TEST7788';

    private Company $company;

    private User $actor;

    private SyntheticWhatsApp $transport;

    private AssistantMessagingCommands $commands;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        if (! Route::has('assistant.messaging.index')) {
            require base_path('routes/assistant-messaging.php');
            Route::getRoutes()->refreshNameLookups();
        }
        $this->transport = new SyntheticWhatsApp;
        $this->commands = new AssistantMessagingCommands;
        app()->instance(SyntheticWhatsApp::class, $this->transport);
        app()->instance(AssistantCommands::class, $this->commands);
        app()->instance(MessageReviews::class, $this->commands);
    }

    private function setupShop(): void
    {
        $this->freezeTime();
        config(['assistant_messaging' => [
            'business_id' => '701', 'phone_number_id' => '702', 'app_secret' => 'test-app', 'verify_token' => 'test-token',
            'display_number' => '+000 000', 'enabled' => true, 'support' => 'help@example.test',
            'approved_templates' => ['inventory_digest_en', 'inventory_digest_ar', 'open_assistant_en'],
        ]]);
        $this->actor = User::factory()->create(['locale' => 'en']);
        $this->switchShop();
        AssistantPlatformFixture::providers('delivery');
        config(['assistant_platform.profiles.primary.input' => 8192, 'assistant_platform.profiles.primary.maximum_units' => 3]);
        config(['assistant_platform.profiles.alert' => ['purpose' => 'alert'] + config('assistant_platform.profiles.primary')]);
        DB::table('assistant_provider_routes')->insert(['purpose' => 'alert', 'primary_profile' => 'alert']);
    }

    private function switchShop(): void
    {
        $company = $this->company = Company::factory()->create();
        $company->users()->attach($this->actor->id, ['status' => 'active']);
        $this->actingAs($this->actor)->withSession(['active_company_id' => $company->id, 'locale' => 'en']);
        app(CompanyContext::class)->setCompany($company, $this->actor);
        $company->languages()->create(['enabled' => true, 'locale' => 'en', 'is_default' => false]);
        foreach (['ai.assistant.use', 'reports.inventory.view', 'inventory.stock.view'] as $name) {
            $this->actor->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        AssistantPlatformFixture::enable($company);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function message(array $input, ?string $sender = self::SENDER): array
    {
        return $input + ['id' => 'wamid.'.Str::uuid(), 'timestamp' => (string) now()->timestamp, 'from_user_id' => $sender];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return TestResponse<Response>
     */
    private function webhook(array $input, string $business = '701', string $number = '702', string $field = 'messages'): TestResponse
    {
        return $this->signed(json_encode(['object' => 'whatsapp_business_account',
            'entry' => [['id' => $business, 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $number], $field => [$input],
            ]]]]]], JSON_THROW_ON_ERROR));
    }

    /** @return TestResponse<Response> */
    private function signed(string $raw, string $secret = 'test-app'): TestResponse
    {
        return $this->call('POST', self::HOOK, [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $secret)], $raw);
    }

    private function text(string $text, string $sender = self::SENDER): void
    {
        $this->webhook($this->message(['type' => 'text', 'text' => ['body' => $text]], $sender))->assertOk();
    }

    private function start(): string
    {
        $this->post(self::WEB.'/start', ['company' => $this->company->public_id])->assertRedirect(self::WEB);
        $this->withCookie(config('session.cookie'), session()->getId());
        $html = $this->get(self::WEB)->assertOk()->assertSee('START ')->getContent();
        preg_match('/START ([a-f0-9]{32})/', $html, $m);

        return $m[1];
    }

    private function drain(): void
    {
        app(MessagingWorker::class)->drain();
    }

    /** @return array<string,mixed> */
    private function last(): array
    {
        $this->assertNotEmpty($this->transport->sent);

        return $this->transport->sent[array_key_last($this->transport->sent)];
    }

    private function prove(string $token): string
    {
        $this->text('START '.$token);
        $this->drain();
        $proof = $this->last();
        $this->assertSame(['user_id' => self::SENDER], $proof['destination']);
        preg_match('/([0-9]{6})$/', $proof['message']['body'], $m);

        return $m[1];
    }

    private function link(bool $private = true, bool $alerts = true): object
    {
        $code = $this->prove($this->start());
        $this->post(self::WEB.'/confirm', ['company' => $this->company->public_id, 'code' => $code,
            'private_device' => (int) $private, 'alerts' => (int) $alerts])->assertSessionHas('messaging', 'linked');

        $this->travel(1)->second();

        return DB::table('assistant_message_links')->where('actor_id', $this->actor->id)->firstOrFail();
    }

    /** @param array<string,mixed> $delivery
     * @return array<string,mixed> */
    private function button(array $delivery, string $label, string $sender = self::SENDER): array
    {
        $buttons = $delivery['message']['buttons'];
        $this->assertIsArray($buttons);
        $id = collect($buttons)->firstWhere('label', $label)['id'];

        return $this->message(['type' => 'interactive', 'context' => ['id' => $delivery['id']],
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'untrusted']]], $sender);
    }

    public function test_off_by_default_and_signed_destination_bound_webhook(): void
    {
        $this->get(self::WEB)->assertRedirect(route('login'));
        $this->signed('{}')->assertForbidden();
        $this->setupShop();
        $verify = self::HOOK.'?hub.mode=subscribe&hub.challenge=123&hub.verify_token=';
        $this->get($verify.'bad')->assertForbidden();
        $this->get($verify.'test-token')->assertOk()->assertContent('123');
        $this->signed('{}', 'wrong')->assertForbidden();
        $this->signed('{"object":"x","object":"y"}')->assertBadRequest();
        $event = $this->message(['type' => 'text', 'text' => ['body' => 'unknown sender']]);
        $this->webhook($event, 'wrong')->assertForbidden();
        $this->webhook($event, number: 'wrong')->assertForbidden();
        $this->assertDatabaseCount('assistant_message_inbox', 0);
        $this->webhook($event)->assertOk();
        $this->webhook($event)->assertOk();
        $this->drain();
        $this->assertDatabaseCount('assistant_message_inbox', 1);
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'ignored', 'payload' => null]);
        $this->assertSame([], $this->commands->calls);
        $this->assertSame([], $this->transport->sent);
    }

    public function test_bilingual_enrollment_needs_both_channels_same_session_and_explicit_shop(): void
    {
        $this->setupShop();
        $page = $this->get(self::WEB)->assertOk()->assertSee('Link WhatsApp')->assertSee('dir="ltr"', false);
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($page->headers->hasCacheControlDirective('private'));
        $this->withSession(['locale' => 'ar'])->get(self::WEB)->assertOk()->assertSee('ربط واتساب')->assertSee('dir="rtl"', false);
        $this->post(self::WEB.'/start', ['company' => 'wrong'])->assertConflict();
        $token = $this->start();
        $this->webhook($this->message(['type' => 'text', 'text' => ['body' => 'START '.$token],
            'context' => ['forwarded' => true]]))->assertOk();
        $this->assertDatabaseCount('assistant_message_outbox', 0);
        $code = $this->prove($token);
        $this->get(self::WEB)->assertOk()->assertSee('•••• 7788')->assertDontSee(self::SENDER)->assertDontSee('START '.$token);
        $this->assertFalse(app(Enrollment::class)->confirm($this->company, $this->actor, 'another-session', $token, $code, true, true));
        $data = ['company' => $this->company->public_id];
        $this->post(self::WEB.'/confirm', $data + ['code' => '000000'])->assertSessionHas('messaging', 'invalid');
        $this->assertDatabaseCount('assistant_message_links', 0);
        $this->post(self::WEB.'/confirm', $data + ['code' => $code])->assertSessionHas('messaging', 'linked');
        $this->post(self::WEB.'/confirm', $data + ['code' => $code])->assertSessionHas('messaging', 'invalid');
        $this->assertDatabaseHas('assistant_message_links', ['epoch' => 1, 'alerts' => 0, 'private_device' => 0]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
        $this->text('START '.$token);
        $this->drain();
        $this->assertCount(1, $this->transport->sent);
        $this->assertDatabaseCount('assistant_message_enrollments', 0);
        $this->assertStringNotContainsString(self::SENDER, json_encode(DB::table('assistant_message_links')->first(), JSON_THROW_ON_ERROR));
    }

    public function test_only_exact_server_review_context_and_sender_can_consume_one_human_action(): void
    {
        $this->setupShop();
        $link = $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $review = $this->last();
        $this->assertStringContainsString('172.00', $review['message']['body']);
        $this->assertSame('turn', $this->commands->calls[0]['action']);
        $this->assertSame($link->binding, $this->commands->calls[0]['binding']);
        $this->assertStringNotContainsString('action_ref', json_encode($review, JSON_THROW_ON_ERROR));
        $this->text('نعم');
        $this->text('confirm');
        $this->webhook($this->button($review, 'Confirm sale', 'PS.OTHER1234'))->assertOk();
        $bad = $this->button($review, 'Confirm sale');
        $bad['context']['id'] = 'different';
        $this->webhook($bad)->assertOk();
        $this->drain();
        $this->assertCount(1, $this->commands->calls);
        $this->webhook($this->button($review, 'Use previous price'))->assertOk();
        $this->drain();
        $revised = $this->last();
        $this->assertStringContainsString('168.00', $revised['message']['body']);
        $this->webhook($this->button($review, 'Confirm sale'))->assertOk();
        $tap = $this->button($revised, 'Confirm sale');
        $this->webhook($tap)->assertOk();
        $this->webhook($tap)->assertOk();
        $this->webhook($this->button($revised, 'Cancel'))->assertOk();
        $this->drain();
        $this->drain();
        $this->assertSame(['turn', 'revise', 'confirm'], array_column($this->commands->calls, 'action'));
        $confirm = $this->commands->calls[2]['data'];
        $this->assertSame(2, $confirm['revision']);
        $digest = $confirm['payload_digest'];
        unset($confirm['payload_digest']);
        $this->assertSame(CanonicalJsonSerializer::computeDigest($confirm), $digest);
        $this->assertStringContainsString('EX-2099', $this->last()['message']['body']);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 4]);
        $this->assertFalse(DB::table('assistant_message_inbox')->whereNotNull('payload')->exists());
    }

    public function test_shared_phone_uses_authenticated_exact_operation_handoff_without_approval(): void
    {
        $this->setupShop();
        $this->link(false);
        $this->text('prepare a sale');
        $this->drain();
        $message = $this->last()['message'];
        $this->assertSame([], $message['buttons']);
        $this->assertStringNotContainsString('172.00', json_encode($message, JSON_THROW_ON_ERROR));
        $this->get($message['url'])->assertRedirect('/assistant?operation_ref='.$this->commands->operation);
        $this->switchShop();
        $this->post('/company/switch', ['public_id' => $this->company->public_id])->assertRedirect();
        $this->get($message['url'])->assertNotFound();
        $this->assertCount(1, $this->commands->calls);
    }

    public function test_expiry_support_and_password_change_reject_previous_identity(): void
    {
        $this->setupShop();
        $link = $this->link();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $link->binding);
        app(SenderAuthority::class)->requireCurrent($this->company, $this->actor, $link->binding, true);
        app(SupportViewContext::class)->activate(['operator_id' => 7]);
        try {
            app(SenderAuthority::class)->requireCurrent($this->company, $this->actor, $link->binding);
            $this->fail('Support session entered messaging.');
        } catch (AuthorizationException) {
            $this->assertCount(1, $this->transport->sent);
        } finally {
            app(SupportViewContext::class)->clear();
        }
        $this->text('setup');
        $this->actor->update(['password' => 'changed-password']);
        $this->drain();
        $this->assertSame([], $this->commands->calls);
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'suppressed', 'payload' => null]);
        $this->expectException(AuthorizationException::class);
        app(SenderAuthority::class)->requireCurrent($this->company, $this->actor, $link->binding);
    }

    public function test_reselecting_shop_invalidates_the_previous_epoch_buttons_and_queued_work(): void
    {
        $this->setupShop();
        $prior = $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $review = $this->last();
        $this->switchShop();
        $this->post('/company/switch', ['public_id' => $this->company->public_id])->assertRedirect();
        $token = $this->start();
        $code = $this->prove($token);
        $this->webhook($this->button($review, 'Confirm sale'))->assertOk();
        $this->post(self::WEB.'/confirm', ['company' => $this->company->public_id, 'code' => $code])->assertSessionHas('messaging', 'linked');
        $current = DB::table('assistant_message_links')->sole();
        $this->assertSame(2, $current->epoch);
        $this->assertNotSame($prior->binding, $current->binding);
        $this->assertSame($this->company->id, $current->company_id);
        $this->webhook($this->button($review, 'Confirm sale'))->assertOk();
        $this->drain();
        $this->assertSame(['turn'], array_column($this->commands->calls, 'action'));
        $this->assertDatabaseHas('assistant_message_inbox', ['binding' => $prior->binding, 'state' => 'suppressed', 'payload' => null]);
    }

    /** @return array<string,array{string}> */
    public static function standaloneStops(): array
    {
        return [
            'English' => ["\u{00A0}sToP!?\u{2003}"],
            'Arabic' => ["\u{2003}إِيـقَافْ؟!\u{00A0}"],
            'without hamza' => ['ايـقاف.'],
            'Arabic comma' => ['توقف،'],
            'alternate command' => ['تَـوَقَّفْ…'],
        ];
    }

    #[DataProvider('standaloneStops')]
    public function test_standalone_stop_invalidates_pending_alert_once_with_switches_off_and_zero_budget(string $body): void
    {
        $this->setupShop();
        $link = $this->link();
        $this->inventoryAlert();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'pending']);
        config(['assistant_platform.enabled' => false, 'assistant_messaging.enabled' => false]);
        DB::table('assistant_platform')->update(['ceiling' => 0]);

        $stop = $this->message(['type' => 'text', 'text' => ['body' => $body]]);
        $this->webhook($stop)->assertOk();
        $this->webhook($stop)->assertOk();

        $this->assertDatabaseHas('assistant_message_suppressions', ['sender' => $link->sender, 'reason' => 'stop']);
        $this->assertDatabaseHas('assistant_message_links', ['binding' => $link->binding, 'destination' => null, 'alerts' => 0]);
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'invalidated']);
        $this->assertSame(1, DB::table('assistant_message_events')->where('event', 'stop')->count());
        $this->drain();
        $this->assertCount(1, $this->transport->sent);
        $this->assertDatabaseHas('assistant_platform', ['ceiling' => 0, 'held' => 0, 'settled' => 1]);
    }

    public function test_stop_inside_a_request_or_split_word_does_not_revoke_consent(): void
    {
        $this->setupShop();
        $link = $this->link();
        foreach (['stop payment', 'إيقاف فاتورة', 'STOP! payment', 'تَوَقَّفْ؟ الآن', 's.top', 'إي قاف', 'STOP_'] as $body) {
            $this->text($body);
        }

        $this->assertDatabaseMissing('assistant_message_suppressions', ['sender' => $link->sender]);
        $this->assertDatabaseHas('assistant_message_links', ['binding' => $link->binding, 'revoked_at' => null, 'alerts' => 1]);
    }

    public function test_stop_survives_both_switches_and_budget_exhaustion_and_replays(): void
    {
        $this->setupShop();
        $link = $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        config(['assistant_platform.enabled' => false, 'assistant_messaging.enabled' => false]);
        DB::table('assistant_platform')->update(['ceiling' => 2]);
        $stop = $this->message(['type' => 'text', 'text' => ['body' => ' إيقاف ']]);
        $this->webhook($stop)->assertOk();
        $this->webhook($stop)->assertOk();
        $this->assertDatabaseHas('assistant_message_links', ['binding' => $link->binding, 'destination' => null, 'alerts' => 0]);
        $this->assertDatabaseHas('assistant_message_suppressions', ['sender' => $link->sender, 'reason' => 'stop']);
        $this->assertDatabaseCount('assistant_message_events', 3);
        $this->drain();
        config(['assistant_platform.enabled' => true, 'assistant_messaging.enabled' => true]);
        $this->text('read a balance');
        $this->drain();
        $this->assertSame(['turn'], array_column($this->commands->calls, 'action'));
        $this->assertCount(2, $this->transport->sent);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);
    }

    public function test_revoked_grant_and_spending_stop_block_work_waiting_after_a_real_tap(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        DB::table('assistant_platform')->update(['ceiling' => 2]);
        $this->drain();
        DB::table('assistant_platform')->update(['ceiling' => 90]);
        $this->text('read a balance');
        $this->actor->revokePermissionTo('ai.assistant.use');
        $this->drain();
        $this->assertCount(1, $this->commands->calls);
        $this->assertCount(2, $this->transport->sent);
        $this->assertSame(2, DB::table('assistant_message_inbox')->where('state', 'suppressed')->count());
        $this->post(self::WEB.'/disconnect', ['company' => $this->company->public_id, 'epoch' => 1])->assertSessionHas('messaging', 'disconnected');
    }

    public function test_failed_confirmation_recovers_only_original_status_without_a_second_approval(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->commands->loseResponse = true;
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
        $this->travel(70)->seconds();
        $this->commands->loseLookup = true;
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
        $this->commands->loseLookup = false;
        $this->travel(70)->seconds();
        $this->drain();
        $this->drain();
        $this->assertSame(['turn', 'confirm', 'status', 'status'], array_column($this->commands->calls, 'action'));
        $lookup = $this->commands->calls[2]['data'];
        $this->assertSame($lookup, $this->commands->calls[3]['data']);
        foreach (['operation_ref', 'client_event_id', 'request_key', 'payload_digest'] as $key) {
            $this->assertSame($this->commands->calls[1]['data'][$key], $lookup[$key]);
        }
        $this->assertArrayNotHasKey('action_ref', $lookup);
        $this->assertStringContainsString('EX-2099', $this->last()['message']['body']);
    }

    public function test_paused_lookups_cannot_starve_another_company_and_are_revisited_after_wrap(): void
    {
        $this->setupShop();
        $paused = $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->commands->loseResponse = true;
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->drain();
        $lookup = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
        for ($i = 1; $i < 10; $i++) {
            DB::table('assistant_message_inbox')->insert(['provider_id' => hash('sha256', 'paused-'.$i),
                'binding' => $paused->binding, 'fingerprint' => $lookup->fingerprint, 'state' => 'checking',
                'payload' => $lookup->payload, 'created_at' => $lookup->created_at, 'expires_at' => $lookup->expires_at]);
        }
        DB::table('assistant_entitlements')->where('company_id', $paused->company_id)->update(['paid' => false]);
        $this->actor = User::factory()->create(['locale' => 'en']);
        $this->switchShop();
        $sender = 'PS.OTHER123456';
        $this->text('START '.$this->start(), $sender);
        $this->drain();
        $this->post(self::WEB.'/confirm', ['company' => $this->company->public_id,
            'code' => substr($this->last()['message']['body'], -6), 'private_device' => 1])->assertSessionHas('messaging', 'linked');
        $this->travel(70)->seconds();
        $this->text('prepare a sale', $sender);
        $this->drain();
        $this->drain();
        $this->assertSame(['turn', 'confirm', 'turn'], array_column($this->commands->calls, 'action'));
        $this->assertSame(['user_id' => $sender], $this->last()['destination']);
        $this->assertSame(10, DB::table('assistant_message_inbox')->where('state', 'checking')->where('expires_at', $lookup->expires_at)->count());

        DB::table('assistant_entitlements')->where('company_id', $paused->company_id)->update(['paid' => true]);
        $this->commands->loseLookup = true;
        $this->drain();
        $this->assertSame(array_fill(0, 10, 'status'), array_slice(array_column($this->commands->calls, 'action'), 3));
    }

    public function test_stopped_lookup_expires_at_the_original_deadline_without_reviving_approval(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->commands->loseResponse = true;
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->drain();
        $lookup = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
        config(['assistant_platform.enabled' => false]);
        $this->travel(70)->seconds();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['id' => $lookup->id, 'state' => 'checking',
            'expires_at' => $lookup->expires_at, 'payload' => $lookup->payload]);
        $this->travel(9)->minutes();
        config(['assistant_platform.enabled' => true]);
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['id' => $lookup->id, 'state' => 'expired', 'payload' => null]);
        $this->assertSame(['turn', 'confirm'], array_column($this->commands->calls, 'action'));
        $this->assertCount(2, $this->transport->sent);
        $this->assertDatabaseCount('assistant_charge_attempts', 2);
    }

    public function test_company_stop_after_reservation_blocks_dispatch_without_charging_the_hold(): void
    {
        $this->setupShop();
        $this->link();
        $this->commands->readCard = 'balance';
        DB::listen(function ($query): void {
            if (str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                DB::afterCommit(fn () => DB::table('ai_company_policies')->where('company_id', $this->company->id)
                    ->update(['enabled' => false]));
            }
        });
        $this->text('how much is due?');
        $this->drain();
        $this->assertDatabaseHas('ai_company_policies', ['company_id' => $this->company->id, 'enabled' => false]);
        $this->assertCount(1, $this->transport->sent);
        $this->assertDatabaseHas('assistant_message_outbox', ['state' => 'suppressed', 'payload' => null]);
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'charged' => 0]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
    }

    public function test_epoch_and_permission_changes_after_reservation_prevent_disclosure(): void
    {
        $this->setupShop();
        $this->link();
        $this->commands->readCard = 'balance';
        $changes = 0;
        DB::listen(function ($query) use (&$changes): void {
            if (str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                DB::afterCommit(function () use (&$changes): void {
                    if (++$changes === 1) {
                        DB::table('assistant_message_links')->increment('epoch');
                    } else {
                        $this->actor->revokePermissionTo('ai.assistant.use');
                    }
                });
            }
        });
        foreach ([1, 2] as $index) {
            $this->text('how much is due?');
            $this->drain();
            $this->assertSame($index, $changes);
            $this->assertCount(1, $this->transport->sent);
            $this->assertSame($index, DB::table('assistant_charge_attempts')->where('state', 'failed')->where('charged', 0)->count());
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
        }
        $this->assertSame(2, DB::table('assistant_message_outbox')->where('state', 'suppressed')->whereNull('payload')->count());
    }

    public function test_funding_pause_after_reservation_preserves_only_the_original_lookup(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $pause = true;
        DB::listen(static function ($query) use (&$pause): void {
            if ($pause && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                $pause = false;
                DB::afterCommit(fn () => DB::table('assistant_platform')->update(['enabled' => false]));
            }
        });
        $this->drain();
        $this->assertFalse($pause);
        $this->assertCount(2, $this->transport->sent);
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'charged' => 0]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);
        $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
        $lookup = MessagingChannel::open($event->payload);
        $this->assertSame('status', $lookup['action']);
        $this->assertArrayNotHasKey('action_ref', $lookup['data']);
        $this->assertSame($this->commands->calls[1]['data']['request_key'], $lookup['data']['request_key']);
        $this->travel(70)->seconds();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['id' => $event->id, 'state' => 'checking', 'expires_at' => $event->expires_at]);
        DB::table('assistant_platform')->update(['enabled' => true]);
        $this->drain();
        $this->drain();
        $this->assertSame(['turn', 'confirm', 'status'], array_column($this->commands->calls, 'action'));
        $this->assertCount(3, $this->transport->sent);
        $this->assertSame([], $this->last()['message']['buttons']);
        $this->assertDatabaseHas('assistant_charge_attempts', ['kind' => 'retry', 'state' => 'succeeded', 'charged' => 1]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 3]);
    }

    public function test_route_interruption_after_reservation_recovers_only_by_original_lookup(): void
    {
        $this->assertRouteRecovery(false);
    }

    public function test_route_interruption_during_receipt_revalidation_is_not_charged(): void
    {
        $this->assertRouteRecovery(true);
    }

    private function assertRouteRecovery(bool $duringRevalidation): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $pause = true;
        $heldReads = 0;
        DB::listen(static function ($query) use (&$pause, &$heldReads, $duringRevalidation): void {
            if ($duringRevalidation && str_contains($query->sql, 'from `assistant_charge_attempts` as `charge`')) {
                if (++$heldReads === 2) {
                    $pause = false;
                    config(['assistant_platform.profiles.primary.tested' => false]);
                }
            } elseif (! $duringRevalidation && $pause && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                $pause = false;
                DB::afterCommit(fn () => config(['assistant_platform.profiles.primary.tested' => false]));
            }
        });
        $this->drain();
        $this->assertFalse($pause);
        $this->assertCount(2, $this->transport->sent);
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'charged' => 0]);
        $this->assertDatabaseHas('assistant_message_outbox', ['state' => 'deferred']);
        $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
        $lookup = MessagingChannel::open($event->payload);
        $this->assertSame('status', $lookup['action']);
        $this->assertArrayNotHasKey('action_ref', $lookup['data']);
        $this->assertSame($this->commands->calls[1]['data']['request_key'], $lookup['data']['request_key']);
        $this->travel(70)->seconds();
        config(['assistant_platform.profiles.primary.tested' => true]);
        $this->drain();
        $this->drain();
        $this->assertSame(['turn', 'confirm', 'status'], array_column($this->commands->calls, 'action'));
        $this->assertCount(3, $this->transport->sent);
        $this->assertDatabaseHas('assistant_charge_attempts', ['kind' => 'retry', 'state' => 'succeeded', 'charged' => 1]);
    }

    public function test_non_renderable_sale_numbers_keep_both_the_outcome_and_collection_state(): void
    {
        $this->setupShop();
        $example = json_decode(file_get_contents(base_path('contracts/assistant/v1/examples/sale.json')), true, flags: JSON_THROW_ON_ERROR);
        $recipient = (object) ['last_inbound_at' => now()->toDateTimeString(), 'private_device' => true];
        foreach (['en' => ['Sale confirmed', 'later reversed'], 'ar' => ['تم اعتماد البيع', 'عُكس القبض']] as $locale => [$original, $reversal]) {
            app()->setLocale($locale);
            foreach (['invoice_number', 'payment_receipt_number'] as $number) {
                $card = [$number => 'RCT<A>-2026-1'] + $example['receipt'];
                [$message, $retained] = app(MessageCards::class)->render((object) ['kind' => 'reply'], $recipient, [
                    'card' => $card, 'document_status' => 'reversed',
                ]);
                $this->assertSame([], $retained);
                $this->assertSame([], $message['buttons']);
                $this->assertStringContainsString($original, $message['body']);
                $this->assertStringContainsString($reversal, $message['body']);
                $this->assertStringNotContainsString('RCT<A>', $message['body']);
                $this->assertStringContainsString($card[$number === 'invoice_number' ? 'payment_receipt_number' : 'invoice_number'], $message['body']);
            }
        }
    }

    public function test_non_renderable_document_number_keeps_the_verified_result_without_actions(): void
    {
        $this->setupShop();
        $examples = json_decode(file_get_contents(base_path('contracts/assistant/workflows/v1/examples.json')), true, flags: JSON_THROW_ON_ERROR);
        $card = $examples['confirm'][2]['response'] + ['company' => ['label' => 'Test shop'], 'actor' => ['label' => 'Owner']];
        $card['document']['number'] = 'EXP_A-2026-0001';
        $recipient = (object) ['last_inbound_at' => now()->toDateTimeString(), 'private_device' => true];
        foreach (['en' => ['Original posting', 'reversed'], 'ar' => ['التسجيل الأصلي', 'عُكست']] as $locale => [$original, $reversal]) {
            app()->setLocale($locale);
            foreach (['posted', 'reversed'] as $state) {
                [$message, $retained] = app(MessageCards::class)->render((object) ['kind' => 'reply'], $recipient, [
                    'card' => $card, 'document_status' => $state,
                ]);
                $this->assertSame([], $retained);
                $this->assertSame([], $message['buttons']);
                $this->assertStringContainsString($original, $message['body']);
                $this->assertSame($state === 'reversed', str_contains($message['body'], $reversal));
                $this->assertStringNotContainsString('EXP_A', $message['body']);
                $this->assertStringNotContainsString($card['document']['id'], $message['body']);
            }
        }
    }

    public function test_recurring_underfunded_receipt_does_not_starve_another_shops_proof(): void
    {
        $this->setupShop();
        $paused = $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        DB::table('assistant_entitlements')->where('company_id', $paused->company_id)->update(['ceiling' => 4]);
        $worker = app(MessagingWorker::class);
        $worker->drain(1);
        $deferred = DB::table('assistant_message_outbox')->where('state', 'deferred')->sole();
        $this->actor = User::factory()->create(['locale' => 'en']);
        $this->switchShop();
        $sender = 'PS.OTHER123456';
        $this->text('START '.$this->start(), $sender);
        $this->travel(70)->seconds();
        $worker->drain(1);
        $worker->drain(1);
        $this->assertSame(['user_id' => $sender], $this->last()['destination']);
        $this->assertCount(3, $this->transport->sent);
        $this->assertDatabaseHas('assistant_message_outbox', ['id' => $deferred->id, 'state' => 'deferred']);
        DB::table('assistant_entitlements')->where('company_id', $paused->company_id)->update(['ceiling' => 5]);
        // Continuous enrolment must not push the restored receipt beyond its deadline.
        for ($i = 0; $i < 3; $i++) {
            $this->actor = User::factory()->create(['locale' => 'en']);
            $this->switchShop();
            $this->text('START '.$this->start(), 'PS.OTHER12345'.$i);
            $worker->drain(1);
        }
        $this->assertDatabaseHas('assistant_message_outbox', ['id' => $deferred->id, 'state' => 'sent']);
        $this->assertSame(1, array_count_values(array_column($this->commands->calls, 'action'))['confirm']);
    }

    public function test_a_second_final_policy_interruption_exhausts_delivery_without_replaying_confirmation(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $reads = 0;
        DB::listen(static function ($query) use (&$reads): void {
            if (str_contains($query->sql, '`assistant_charge_attempts` as `charge`') && ++$reads % 2 === 0) {
                throw new RuntimeException('Final policy read interrupted');
            }
        });
        $this->drain();
        $this->travel(70)->seconds();
        $this->drain();
        $this->drain();
        $this->assertSame(4, $reads);
        $this->assertSame(['turn', 'confirm', 'status'], array_column($this->commands->calls, 'action'));
        $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'checking']);
        $this->assertDatabaseHas('assistant_message_outbox', ['state' => 'suppressed', 'payload' => null]);
        $this->assertDatabaseHas('assistant_charge_attempts', ['kind' => 'retry', 'state' => 'failed', 'charged' => 0]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);
        $this->assertCount(2, $this->transport->sent);
    }

    public function test_uncertain_receipt_dispatch_never_reopens_status_or_repeats_the_send(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $adapter = new class extends SyntheticWhatsApp
        {
            public function deliver(array $destination, array $message): array
            {
                parent::deliver($destination, $message);
                throw new RuntimeException('Acknowledgement lost');
            }
        };
        app()->instance(SyntheticWhatsApp::class, $adapter);
        $this->drain();
        $this->travel(70)->seconds();
        $this->drain();
        $this->assertCount(1, $adapter->sent);
        $this->assertStringContainsString('EX-2099', $adapter->sent[0]['message']['body']);
        $this->assertSame(['turn', 'confirm'], array_column($this->commands->calls, 'action'));
        $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'checking']);
        $this->assertDatabaseHas('assistant_message_outbox', ['state' => 'uncertain', 'payload' => null]);
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'uncertain', 'reserved' => 3, 'charged' => null]);
        $this->assertDatabaseHas('assistant_platform', ['held' => 3, 'settled' => 2]);
    }

    public function test_expired_challenges_buttons_and_sender_links_are_inert(): void
    {
        $this->setupShop();
        $token = $this->start();
        $this->travel(6)->minutes();
        $this->text('START '.$token);
        $this->drain();
        $this->assertSame([], $this->transport->sent);
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->travel(4)->minutes();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->drain();
        DB::table('assistant_message_links')->update(['expires_at' => now()]);
        $this->text('new turn');
        $this->drain();
        $this->assertSame(['turn'], array_column($this->commands->calls, 'action'));
        $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'pending']);
    }

    private function inventoryAlert(): Product
    {
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true]);
        AiCompanyPolicy::updateOrCreate(['company_id' => $this->company->id], ['enabled' => true,
            'settings' => ['questions' => ['enabled' => true, 'allowed_reports' => ['inventory.low-stock', 'inventory.expiry']]]]);
        $unit = Unit::create(['company_id' => $this->company->id, 'code' => 'EACH', 'name_ar' => 'حبة']);
        $product = Product::create(['company_id' => $this->company->id, 'base_unit_id' => $unit->id, 'track_stock' => true,
            'name_ar' => 'تفاصيل خاصة', 'sku' => 'PRIVATE', 'created_by' => $this->actor->id]);
        app(MessagingAlerts::class)->collect();

        return $product;
    }

    public function test_daily_alerts_aggregate_use_approved_templates_and_recheck_the_business_condition(): void
    {
        $this->setupShop();
        $this->link();
        $product = $this->inventoryAlert();
        app(MessagingAlerts::class)->collect();
        $this->assertDatabaseCount('assistant_message_outbox', 2);
        $this->drain();
        $this->drain();
        $message = $this->last()['message'];
        $this->assertSame('inventory_digest_en', $message['template']);
        $this->assertStringContainsString('STOP', $message['body']);
        $this->assertStringContainsString('help@example.test', $message['support']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($message, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('assistant_charge_attempts', ['purpose' => 'alert', 'state' => 'succeeded', 'reserved' => 3, 'charged' => 1]);
        $this->assertCount(2, $this->transport->sent);
        $this->travel(25)->hours();
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.profiles.alert.expires_at' => now()->addHour()->timestamp]);
        app(MessagingAlerts::class)->collect();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'pending']);
        $product->update(['track_stock' => false]);
        $this->drain();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'suppressed']);
        $this->assertCount(2, $this->transport->sent);
    }

    public function test_alerts_opt_out_stop_and_block_are_processed_while_waiting(): void
    {
        $this->setupShop();
        $this->link();
        $this->inventoryAlert();
        DB::table('assistant_platform')->update(['enabled' => 0]);
        $this->post(self::WEB.'/alerts/stop', ['company' => $this->company->public_id, 'epoch' => 1])->assertSessionHas('messaging', 'alerts_stopped');
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'invalidated']);
        $this->text('STOP');
        $this->webhook(['id' => 'wamid.block', 'timestamp' => (string) now()->timestamp, 'recipient_user_id' => self::SENDER, 'status' => 'blocked'], field: 'statuses')->assertOk();
        $this->text('تَوَقَّفْ!');
        $this->assertDatabaseHas('assistant_message_suppressions', ['reason' => 'block']);
        $this->drain();
        $this->assertCount(1, $this->transport->sent);
    }

    public function test_owner_alert_switch_is_rechecked_at_dispatch(): void
    {
        $this->setupShop();
        $this->link();
        $this->inventoryAlert();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'pending']);
        DB::table('assistant_platform')->update(['alerts' => 0]);
        $this->drain();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'suppressed']);
        $this->assertCount(1, $this->transport->sent);
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
    }

    public function test_no_alert_consent_no_event_and_no_template_no_send(): void
    {
        $this->setupShop();
        $this->link(alerts: false);
        $this->inventoryAlert();
        $this->assertDatabaseMissing('assistant_message_outbox', ['kind' => 'alert']);
        $this->link();
        app(MessagingAlerts::class)->collect();
        config(['assistant_messaging.approved_templates' => []]);
        $this->drain();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'suppressed']);
        $this->assertDatabaseMissing('assistant_charge_attempts', ['purpose' => 'alert']);
    }

    public function test_uncertain_transport_keeps_the_full_hold_without_retry(): void
    {
        $this->setupShop();
        $this->link();
        app()->instance(SyntheticWhatsApp::class, new class extends SyntheticWhatsApp
        {
            public function deliver(array $destination, array $message): array
            {
                throw new RuntimeException;
            }
        });
        $this->text('prepare a sale');
        $this->drain();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'uncertain', 'payload' => null]);
        $this->assertDatabaseHas('assistant_charge_attempts', ['purpose' => 'delivery', 'state' => 'uncertain', 'reserved' => 3]);
        $this->assertDatabaseCount('assistant_charge_attempts', 2);
        $this->assertDatabaseHas('assistant_platform', ['held' => 3, 'settled' => 1]);
    }

    public function test_phone_alias_reassignment_cannot_reuse_an_older_account_or_button(): void
    {
        $this->setupShop();
        $token = $this->start();
        $phone = '15550101234';
        $this->webhook($this->message(['from' => $phone, 'type' => 'text', 'text' => ['body' => 'START '.$token]], null))->assertOk();
        $this->drain();
        $proof = $this->last();
        $this->assertSame(['wa_id' => $phone], $proof['destination']);
        $this->post(self::WEB.'/confirm', ['company' => $this->company->public_id, 'code' => substr($proof['message']['body'], -6),
            'private_device' => 1])->assertSessionHas('messaging', 'linked');
        $this->travel(1)->second();
        $this->webhook($this->message(['from' => $phone, 'type' => 'text', 'text' => ['body' => 'sale']], null))->assertOk();
        $this->drain();
        $this->assertCount(1, $this->commands->calls);
        $tap = $this->button($this->last(), 'Confirm sale', 'PS.REASSIGNED');
        $this->webhook($tap + ['from' => $phone])->assertOk();
        $this->drain();
        $this->assertCount(1, $this->commands->calls);
        $this->assertDatabaseHas('assistant_message_links', ['destination' => null]);
        $this->assertDatabaseHas('assistant_message_events', ['event' => 'identity_change']);
    }

    public function test_ambiguous_replayed_id_and_delayed_review_do_not_reach_commands(): void
    {
        $this->setupShop();
        $this->link();
        $event = $this->message(['type' => 'text', 'text' => ['body' => 'sale']]);
        $this->webhook($event)->assertOk();
        $event['text']['body'] = 'different amounts';
        $this->webhook($event)->assertOk();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'conflict', 'payload' => null]);
        $this->assertCount(0, $this->commands->calls);
        $this->text('new sale');
        $this->drain();
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->travel(4)->minutes();
        $this->drain();
        $this->assertSame(['turn'], array_column($this->commands->calls, 'action'));
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'expired', 'payload' => null]);
    }

    public function test_private_arabic_review_can_be_cancelled_and_does_not_change_ambient_identity(): void
    {
        $this->setupShop();
        $this->actor->update(['locale' => 'ar']);
        $this->link();
        $this->text('بيع دفاتر');
        $other = User::factory()->create();
        $this->actingAs($other);
        app(CompanyContext::class)->clearSessionless();
        app()->setLocale('en');
        $this->drain();
        $this->assertSame($other->id, auth()->id());
        $this->assertFalse(app(CompanyContext::class)->hasCompany());
        $this->assertNull(getPermissionsTeamId());
        $this->assertSame('en', app()->getLocale());
        $review = $this->last();
        $this->assertStringContainsString('المتبقي', $review['message']['body']);
        $this->webhook($this->button($review, 'إلغاء'))->assertOk();
        $this->webhook($this->button($review, 'اعتماد البيع'))->assertOk();
        $this->drain();
        $this->assertSame(['turn', 'cancel'], array_column($this->commands->calls, 'action'));
        $this->assertStringContainsString('تم إلغاء الطلب', $this->last()['message']['body']);
    }

    public function test_closed_service_window_only_allows_a_neutral_approved_template(): void
    {
        $this->setupShop();
        $link = $this->link();
        $this->text('prepare a sale');
        DB::table('assistant_message_links')->where('binding', $link->binding)->update(['last_inbound_at' => now()->subDay()]);
        $this->drain();
        $message = $this->last()['message'];
        $this->assertSame('open_assistant_en', $message['template']);
        $this->assertSame([], $message['buttons']);
        $this->assertStringNotContainsString('172.00', json_encode($message, JSON_THROW_ON_ERROR));
        $this->get($message['url'])->assertRedirect('/assistant?operation_ref='.$this->commands->operation);
    }

    public function test_mismatched_receipt_never_displays_a_false_success(): void
    {
        $this->setupShop();
        $this->link();
        $this->text('prepare a sale');
        $this->drain();
        $this->commands->reviewed['due'] = '999.99';
        $this->webhook($this->button($this->last(), 'Confirm sale'))->assertOk();
        $this->drain();
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
        $this->travel(70)->seconds();
        $this->drain();
        $this->assertSame(['turn', 'confirm', 'status'], array_column($this->commands->calls, 'action'));
        $this->assertCount(2, $this->transport->sent);
        $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'unavailable']);
    }

    public function test_alert_budget_below_full_reserve_cannot_dispatch_even_with_one_unit_free(): void
    {
        $this->setupShop();
        $this->link();
        $this->inventoryAlert();
        DB::table('assistant_entitlements')->where('company_id', $this->company->id)->update(['ceiling' => 2]);
        $this->drain();
        $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'alert', 'state' => 'suppressed']);
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
    }

    public function test_scheduled_slice_renders_a_scoped_balance_and_an_offered_choice(): void
    {
        $event = collect(Schedule::events())->first(fn ($event) => $event->description === 'assistant-messaging:drain');
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass(app()));
        $this->setupShop();
        $this->assertTrue($event->filtersPass(app()));
        $this->link();
        $this->commands->readCard = 'balance';
        $this->text('how much is due?');
        $event->run(app());
        $answer = $this->last()['message'];
        $this->assertStringContainsString('68.00', $answer['body']);
        $this->assertStringContainsString('Posted ledger', $answer['body']);
        $this->assertSame([], $answer['buttons']);
        $this->commands->readCard = 'choice';
        $this->text('sale to Hassan');
        $event->run(app());
        $this->webhook($this->button($this->last(), 'Choose 2'))->assertOk();
        $event->run(app());
        $this->assertSame(['turn', 'turn', 'revise'], array_column($this->commands->calls, 'action'));
        $this->assertSame('choose', $this->commands->calls[2]['data']['change']['kind']);
        $this->assertSame(str_repeat('A', 43), $this->commands->calls[2]['data']['change']['choice_ref']);
        $this->assertStringContainsString('168.00', $this->last()['message']['body']);
    }
}

final class AssistantMessagingCommands
{
    /** @var list<array{binding:string,action:string,data:array<string,mixed>}> */
    public array $calls = [];

    public string $operation;

    public bool $loseResponse = false;

    public bool $loseLookup = false;

    /** @var array<string,mixed> */
    public array $reviewed = [];

    public ?string $readCard = null;

    // This suite uses example cards without ledger rows. AssistantMessagingSaleTest
    // and AssistantMessagingCashTest exercise the corresponding canonical records.
    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function resolve(AssistantIdentity $who, object $job, array $payload): array
    {
        return $payload;
    }

    /** @param array<string,mixed> $card */
    public function receiptStatus(AssistantIdentity $who, array $card): string
    {
        return 'posted';
    }

    /** @param array<string,mixed> $card */
    public function requireCurrent(Company $company, User $actor, object $job, array $card): void
    {
        if ($job->operation !== $this->operation || $job->revision !== $card['revision']) {
            throw new AuthorizationException;
        }
    }

    private function consumeButton(Company $company, User $actor, string $binding, int $id): void
    {
        $query = DB::table('assistant_message_inbox')->where('binding', $binding)->where('id', $id);
        $event = (clone $query)->sole();
        $command = MessagingChannel::open($event->payload);
        $action = $command['action'];
        $lookup = [];
        if ($action === 'confirm') {
            $command['lookup'] = Outbox::lookup($command['data']);
            $lookup = ['data' => $command['lookup'], 'expected' => $command['expected']];
        }
        if (MessagingChannel::claim($query, $event, $action, $lookup) !== 'checking') {
            return;
        }
        $card = $this->fromMessage($company, $actor, $binding, $action, $command['data']);
        DB::transaction(function () use ($query, $company, $actor, $event, $command, $card) {
            if ($query->where('state', 'checking')->update(['state' => 'done', 'payload' => null]) === 1) {
                Outbox::reply($company, $actor, $event, $command, $card);
            }
        });
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public function fromMessage(Company $company, User $actor, string $binding, string $action, array $data, ?int $claimedEvent = null): array
    {
        app(SenderAuthority::class)->requireCurrent($company, $actor, $binding);
        if ($action === 'sale') {
            $this->consumeButton($company, $actor, $binding, $data['inbox_id']);

            return [];
        }
        $this->calls[] = compact('binding', 'action', 'data');
        $example = json_decode(file_get_contents(base_path('contracts/assistant/v1/examples/sale.json')), true, flags: JSON_THROW_ON_ERROR);
        if ($action === 'turn' && $this->readCard) {
            $other = json_decode(file_get_contents(base_path('contracts/assistant/v1/examples/other.json')), true, flags: JSON_THROW_ON_ERROR);
            $card = $other[$this->readCard];
            $card['company']['id'] = $company->public_id;
            $card['actor']['id'] = $actor->public_id;
            if ($this->readCard === 'choice') {
                $this->operation = $card['operation_ref'];
                $card['expires_at'] = now()->addMinutes(2)->toIso8601String();
            }

            return $card;
        }
        if (($action === 'confirm' && $this->loseResponse) || ($action === 'status' && $this->loseLookup)) {
            throw new RuntimeException;
        }
        if (in_array($action, ['turn', 'revise'], true)) {
            $card = $example[$action === 'turn' ? 'prior' : 'revised'];
            if ($action === 'revise') {
                $card['operation_ref'] = $data['operation_ref'];
            }
            $this->operation = $card['operation_ref'];
            $card['expires_at'] = now()->addMinutes(3)->toIso8601String();
            $card['terms']['company']['id'] = $company->public_id;
            $card['terms']['actor']['id'] = $actor->public_id;
            $card['review_digest'] = CanonicalJsonSerializer::computeDigest($card['terms']);

            $this->reviewed = ['review_digest' => $card['review_digest']] + array_intersect_key($card['terms'], array_flip(['total', 'cash_received', 'due']));

            return $card;
        }
        if ($action === 'cancel') {
            return $example['cancelled'];
        }

        return array_intersect_key($data, array_flip(['request_key', 'client_event_id', 'payload_digest']))
            + ['company_id' => $company->public_id] + $this->reviewed + $example['receipt'];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\AssistantPlatform;

use App\Application\AI\AiGovernance;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\PlatformSessionProof;
use App\Livewire\Pages\SettingsIndex;
use App\Models\PlatformOperatorGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\Phase12\FinalAiFixtures;
use Tests\TestCase;

final class AssistantLegacyCutoverTest extends TestCase
{
    use FinalAiFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->finalAiFixtures();
        if (! Route::has('platform.assistant.index')) {
            Route::middleware(['web', 'auth'])
                ->prefix('platform')
                ->name('platform.')
                ->group(base_path('routes/assistant-platform.php'));
            Route::getRoutes()->refreshNameLookups();
        }
        $grant = new PlatformOperatorGrant;
        $grant->forceFill([
            'user_id' => $this->owner->id,
            'active' => true,
            'revision' => 1,
            'permissions' => ['assistant.manage'],
        ])->save();
        $this->actingAs($this->owner);
        $this->assertTrue(app(PlatformSessionProof::class)->confirmPassword($this->owner, 'synthetic-configuration-only'));
    }

    public function test_cutover_during_a_wait_for_company_authority_stops_legacy_admission(): void
    {
        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false]);
        $this->assertTrue(AiGovernance::legacyEnabled());
        $changed = false;
        DB::listen(static function ($query) use (&$changed): void {
            if (! $changed && str_contains($query->sql, 'from `companies`') && str_contains(strtolower($query->sql), 'for update')) {
                $changed = true;
                DB::table('assistant_platform')->where('id', 1)->update(['legacy_cutover_at' => now()]);
            }
        });
        try {
            app(AiGovernance::class)->authorizeUse($this->company, $this->owner, 'sales');
            self::fail('A legacy request was admitted after cutover.');
        } catch (AssistantUnavailable $e) {
            self::assertSame('disabled', $e->reason);
        }
        self::assertTrue($changed);
        $this->assertDatabaseCount('assistant_requests', 0);
    }

    public function test_initial_disabled_platform_and_pre_activation_drafts_keep_legacy_available(): void
    {
        config(['ai_assistant.enabled' => false, 'assistant_platform.enabled' => false]);
        $this->assertFalse(AiGovernance::legacyEnabled());
        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'revision' => 1, 'enabled' => 0, 'legacy_cutover_at' => null]);

        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false]);
        $this->assertTrue(AiGovernance::legacyEnabled());
        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class, ['activeSection' => 'ai'])
            ->assertSee(__('settings.ai_status_enabled'))
            ->assertSee(__('settings.ai_switch_disable'));

        // Same disabled service no-op and alerts toggle while disabled.
        $this->post('/platform/assistant', ['revision' => 1, 'operation' => 'service', 'enabled' => 0, 'alerts' => 0])->assertRedirect();
        $this->post('/platform/assistant', ['revision' => 2, 'operation' => 'service', 'enabled' => 0, 'alerts' => 1])->assertRedirect();

        // Prepare funding, company entitlement, and provider routes without enabling service.
        config(['assistant_platform.source' => 'synthetic']);
        $this->post('/platform/assistant', [
            'revision' => 3,
            'operation' => 'funding',
            'ceiling' => '500',
            'buffer' => '5',
            'reference' => 'prep-1',
            'verified' => '1',
        ])->assertRedirect();
        $this->post('/platform/assistant', [
            'revision' => 4,
            'operation' => 'company',
            'company' => $this->company->public_id,
            'starts_on' => today()->toDateString(),
            'ends_on' => today()->addDay()->toDateString(),
            'paid' => 1,
            'ceiling' => '100',
        ])->assertRedirect();
        AssistantPlatformFixture::providers();
        $this->post('/platform/assistant', [
            'revision' => 5,
            'operation' => 'provider',
            'purpose' => 'text',
            'primary_profile' => 'primary',
            'fallback_profile' => 'fallback',
        ])->assertRedirect();

        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'revision' => 6, 'enabled' => 0, 'legacy_cutover_at' => null]);
        $this->assertDatabaseCount('assistant_operator_events', 5);
        foreach (DB::table('assistant_operator_events')->get() as $event) {
            $changes = json_decode((string) $event->changes, true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('legacy_cutover_at', $changes);
        }

        $this->assertTrue(AiGovernance::legacyEnabled());
        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class, ['activeSection' => 'ai'])
            ->assertSee(__('settings.ai_status_enabled'))
            ->assertSee(__('settings.ai_switch_disable'));
    }

    public function test_enabling_service_records_durable_cutover_blocks_rollback_and_honors_optimistic_lock(): void
    {
        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false, 'assistant_platform.source' => 'synthetic']);
        $this->post('/platform/assistant', [
            'revision' => 1,
            'operation' => 'funding',
            'ceiling' => '500',
            'buffer' => '5',
            'reference' => 'prep-lock',
            'verified' => '1',
        ])->assertRedirect();

        // Stale revision cannot enable service or mark cutover.
        $this->postJson('/platform/assistant', [
            'revision' => 1,
            'operation' => 'service',
            'enabled' => 1,
            'alerts' => 0,
        ])->assertStatus(409);
        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'revision' => 2, 'enabled' => 0, 'legacy_cutover_at' => null]);
        $this->assertDatabaseCount('assistant_operator_events', 1);
        $this->assertTrue(AiGovernance::legacyEnabled());

        // Current revision enables service and durably stamps cutover + audit evidence.
        $this->post('/platform/assistant', [
            'revision' => 2,
            'operation' => 'service',
            'enabled' => 1,
            'alerts' => 0,
        ])->assertRedirect();
        $pool = DB::table('assistant_platform')->where('id', 1)->firstOrFail();
        $this->assertSame(3, (int) $pool->revision);
        $this->assertSame(3, (int) $pool->authority_revision);
        $this->assertSame(1, (int) $pool->enabled);
        $this->assertNotNull($pool->legacy_cutover_at);
        $cutoverAt = (string) $pool->legacy_cutover_at;

        $enableEvent = DB::table('assistant_operator_events')->where('revision', 3)->firstOrFail();
        $enableChanges = json_decode((string) $enableEvent->changes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($cutoverAt, $enableChanges['legacy_cutover_at'] ?? null);
        $this->assertFalse(AiGovernance::legacyEnabled());

        // Stopping service and rolling back env must never restore legacy unmetered access.
        $this->travel(10)->minutes();
        $this->post('/platform/assistant', [
            'revision' => 3,
            'operation' => 'service',
            'enabled' => 0,
            'alerts' => 0,
        ])->assertRedirect();
        config(['assistant_platform.enabled' => false]);

        $this->assertDatabaseHas('assistant_platform', [
            'id' => 1,
            'revision' => 4,
            'enabled' => 0,
            'legacy_cutover_at' => $cutoverAt,
        ]);
        $stopEvent = DB::table('assistant_operator_events')->where('revision', 4)->firstOrFail();
        $stopChanges = json_decode((string) $stopEvent->changes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('legacy_cutover_at', $stopChanges);
        $this->assertFalse(AiGovernance::legacyEnabled());

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            Livewire::actingAs($this->owner)
                ->test(SettingsIndex::class, ['activeSection' => 'ai'])
                ->assertSee(__('settings.ai_status_globally_disabled'))
                ->assertSee(__('settings.ai_switch_globally_unavailable_notice'))
                ->assertDontSee(__('settings.ai_switch_disable'))
                ->assertDontSee(__('settings.ai_switch_enable'));
        }
    }

    public function test_an_active_platform_still_exposes_the_owner_stop_and_reports_exhaustion(): void
    {
        AssistantPlatformFixture::enable($this->company);
        $access = app(AssistantAccess::class);
        self::assertTrue($access->available($this->company, $this->owner, 'web'));
        $settings = fn () => Livewire::actingAs($this->owner)->test(SettingsIndex::class, ['activeSection' => 'ai']);
        DB::table('assistant_platform')->update(['held' => 1000]);
        $settings()->assertSee(__('settings.ai_status_globally_disabled'))->assertDontSee(__('settings.ai_status_enabled'));
        DB::table('assistant_platform')->update(['held' => 0]);
        $settings()->assertSee(__('settings.ai_status_enabled'))->assertSee(__('settings.ai_switch_disable'))
            ->call('disableCompanyAi', 'synthetic-configuration-only')->assertHasNoErrors();
        self::assertFalse($this->aiPolicy->fresh()->enabled);
        foreach (['web', 'native', 'messaging'] as $channel) {
            self::assertFalse($access->available($this->company, $this->owner, $channel));
        }
        $settings()->assertSee(__('settings.ai_status_disabled'));
    }

    public function test_revision_alone_does_not_infer_cutover_but_historical_enable_event_is_preserved(): void
    {
        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false]);
        DB::table('assistant_platform')->where('id', 1)->update([
            'revision' => 7,
            'source' => 'synthetic',
            'ceiling' => 500,
            'alerts' => 1,
            'enabled' => 0,
            'legacy_cutover_at' => null,
        ]);
        $this->assertTrue(AiGovernance::legacyEnabled());

        $historical = now()->subHour()->toDateTimeString();
        DB::table('assistant_operator_events')->insert([
            'actor_id' => $this->owner->id,
            'grant_revision' => 1,
            'revision' => 7,
            'operation' => 'service',
            'changes' => json_encode(['enabled' => 1, 'alerts' => 0], JSON_THROW_ON_ERROR),
            'created_at' => $historical,
        ]);

        $this->artisan('assistant:check-schema')->assertFailed();
        $migration = require database_path('migrations/2026_12_29_080001_add_legacy_cutover_to_assistant_platform.php');
        $migration->backfill();
        $this->artisan('assistant:check-schema')->assertSuccessful();
        $this->assertFalse(AiGovernance::legacyEnabled());
        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class, ['activeSection' => 'ai'])
            ->assertSee(__('settings.ai_status_globally_disabled'));

        // A later operator edit must preserve the original activation time.
        $this->post('/platform/assistant', [
            'revision' => 7,
            'operation' => 'service',
            'enabled' => 0,
            'alerts' => 0,
        ])->assertRedirect();
        $this->assertDatabaseHas('assistant_platform', [
            'id' => 1,
            'revision' => 8,
            'enabled' => 0,
            'legacy_cutover_at' => $historical,
        ]);
    }

    public function test_preflight_rejects_unmarked_company_usage_even_when_the_pool_is_empty(): void
    {
        DB::table('assistant_entitlements')->insert(['company_id' => $this->company->id, 'starts_on' => today(),
            'ends_on' => today()->addDay(), 'ceiling' => 100, 'held' => 1]);
        $this->artisan('assistant:check-schema')->assertFailed();
        DB::table('assistant_entitlements')->update(['held' => 0, 'settled' => 1]);
        $this->artisan('assistant:check-schema')->assertFailed();
        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'legacy_cutover_at' => null]);
    }

    public function test_real_charge_attempt_blocks_legacy_stamps_cutover_and_migration_refuses_down(): void
    {
        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false]);
        $this->assertDatabaseHas('assistant_platform', ['id' => 1, 'revision' => 1, 'enabled' => 0, 'legacy_cutover_at' => null]);

        $digest = str_repeat('a', 64);
        DB::table('assistant_charge_attempts')->insert([
            'company_id' => $this->company->id,
            'actor_id' => $this->owner->id,
            'channel' => 'web',
            'purpose' => 'text',
            'kind' => 'reserve',
            'job' => $digest,
            'attempt' => str_repeat('b', 64),
            'fingerprint' => str_repeat('c', 64),
            'profile' => 'primary',
            'route_digest' => $digest,
            'attempt_limit' => 2,
            'reserved' => 1,
            'charged' => null,
            'state' => 'held',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_29_080001_add_legacy_cutover_to_assistant_platform.php');
        $migration->backfill();
        $this->assertFalse(AiGovernance::legacyEnabled());
        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class, ['activeSection' => 'ai'])
            ->assertSee(__('settings.ai_status_globally_disabled'));

        $original = DB::table('assistant_platform')->where('id', 1)->value('legacy_cutover_at');
        $this->assertNotNull($original);
        $this->travel(1)->minute();
        $this->post('/platform/assistant', [
            'revision' => 1,
            'operation' => 'service',
            'enabled' => 0,
            'alerts' => 0,
        ])->assertRedirect();
        $cutoverAt = DB::table('assistant_platform')->where('id', 1)->value('legacy_cutover_at');
        $this->assertNotNull($cutoverAt);
        $event = DB::table('assistant_operator_events')->where('revision', 2)->firstOrFail();
        $changes = json_decode((string) $event->changes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($original, $cutoverAt);
        $this->assertArrayNotHasKey('legacy_cutover_at', $changes);

        // Guard throws before any DDL when durable cutover evidence is present.
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_accepted_operation_prevents_legacy_fallback_without_charge_rows(): void
    {
        config(['ai_assistant.enabled' => true, 'assistant_platform.enabled' => false]);
        $digest = str_repeat('d', 64);
        DB::table('assistant_operations')->insert([
            'operation_ref' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'actor_id' => $this->owner->id,
            'channel' => 'web',
            'binding' => $digest,
            'workspace' => $digest,
            'authority' => $digest,
            'state' => 'awaiting_confirmation',
            'review_ref' => (string) Str::uuid(),
            'revision' => 1,
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_29_080001_add_legacy_cutover_to_assistant_platform.php');
        $migration->backfill();
        $this->assertFalse(AiGovernance::legacyEnabled());
        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class, ['activeSection' => 'ai'])
            ->assertSee(__('settings.ai_status_globally_disabled'));
    }
}

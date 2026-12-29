<?php

declare(strict_types=1);

namespace Tests\Feature\AssistantPlatform;

use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Platform\AssistantBudget;
use App\Application\Platform\PlatformSessionProof;
use App\Models\Company;
use App\Models\PlatformOperatorGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AssistantPlatformFixture;
use Tests\TestCase;

final class AssistantPlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_off_until_both_switches_current_funding_and_paid_shop(): void
    {
        $company = Company::factory()->create();
        $actor = User::factory()->create();
        $access = app(AssistantAccess::class);
        $this->assertFalse($access->available($company, $actor, 'web'));
        config(['assistant_platform.enabled' => true]);
        $this->assertFalse($access->available($company, $actor, 'native'));
        AssistantPlatformFixture::enable($company);
        $this->assertTrue($access->alertsAvailable($company, $actor, 'messaging', true));
        $this->assertFalse($access->available(Company::factory()->create(), $actor, 'web'));
        $this->assertFalse($access->available($company, $actor, 'unknown'));
        DB::table('assistant_platform')->update(['alerts' => false]);
        $this->assertFalse($access->alertsAvailable($company, $actor, 'web'));
        $this->assertTrue($access->available($company, $actor, 'web'));
        $this->travel(2)->hours();
        $this->assertFalse($access->available($company, $actor, 'web'));
    }

    public function test_budget_contract(): void
    {
        $budget = app(AssistantBudget::class);
        $actor = User::factory()->create();
        $company = Company::factory()->create();
        $cases = json_decode(file_get_contents(base_path('contracts/assistant/v1/fixtures/budget.json')), true, flags: JSON_THROW_ON_ERROR)['cases'];
        foreach ($cases as $case) {
            DB::beginTransaction();
            AssistantPlatformFixture::enable($company, $case['global'], $case['company'], $case['buffer']);
            AssistantPlatformFixture::providers();
            config(['assistant_platform.attempt_limit' => $case['attempt_limit']]);
            foreach ($case['steps'] as [$event,$id,$units,$expected,$held,$settled,$dispatches]) {
                $actual = match ($event) {
                    'reserve','retry','fallback' => $budget->reserve($company, $actor, 'web', 'text', $case['jobs'][$id], $id, $units, $event, true),
                    'timeout','expire' => $budget->uncertain($company, $id),
                    'release' => $budget->release($company, $id),
                    default => $budget->settle($company, $id, $units, $event === 'settle_failed'),
                };
                $this->assertSame($expected, $actual, $case['name'].' '.$event);
                foreach (['assistant_platform', 'assistant_entitlements'] as $table) {
                    $this->assertDatabaseHas($table, compact('held', 'settled'));
                }
                $this->assertDatabaseCount('assistant_charge_attempts', $dispatches);
            }
            DB::rollBack();
        }
    }

    public function test_operator_requires_explicit_grant_fresh_proof_and_current_revision(): void
    {
        $this->withoutVite();
        if (! Route::has('platform.assistant.index')) {
            Route::middleware(['web', 'auth'])->prefix('platform')->name('platform.')->group(base_path('routes/assistant-platform.php'));
            Route::getRoutes()->refreshNameLookups();
        }
        $actor = User::factory()->create();
        $grant = new PlatformOperatorGrant;
        $grant->forceFill(['user_id' => $actor->id, 'active' => true, 'revision' => 1, 'permissions' => ['subscription.manage']])->save();
        $this->actingAs($actor)->get('/platform/assistant')->assertForbidden();
        $grant->forceFill(['permissions' => ['assistant.manage']])->save();

        foreach (['ar', 'en'] as $language) {
            $this->withSession(['locale' => $language])->get('/platform/assistant')->assertOk()->assertSee(__('assistant_platform.title', [], $language));
        }

        $data = ['revision' => 1, 'operation' => 'service', 'enabled' => 1, 'alerts' => 1];
        $this->postJson('/platform/assistant', $data)->assertStatus(423);
        $this->assertTrue(app(PlatformSessionProof::class)->confirmPassword($actor, 'password'));
        $this->post('/platform/assistant', $data)->assertRedirect();
        $this->assertDatabaseHas('assistant_platform', ['enabled' => 1, 'alerts' => 1, 'revision' => 2]);
        $this->postJson('/platform/assistant', $data)->assertStatus(409);
        $this->assertDatabaseCount('assistant_operator_events', 1);
        $company = Company::factory()->create();
        $shop = ['revision' => 2, 'operation' => 'company', 'company' => $company->public_id, 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDay()->toDateString(), 'paid' => 1, 'ceiling' => '101'];
        $this->post('/platform/assistant', $shop)->assertRedirect();
        $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $company->id, 'paid' => 1, 'ceiling' => 101]);
        $fund = ['revision' => 3, 'operation' => 'funding', 'ceiling' => '500', 'buffer' => '5', 'reference' => 'synthetic', 'verified' => '1'];
        $this->postJson('/platform/assistant', $fund)->assertUnprocessable();
        config(['assistant_platform.source' => 'synthetic', 'assistant_platform.enabled' => true]);
        $this->post('/platform/assistant', $fund)->assertRedirect();
        $this->assertFalse(app(AssistantAccess::class)->available($company, $actor, 'web'));
        AssistantPlatformFixture::companyPolicy($company);
        $this->assertTrue(app(AssistantAccess::class)->available($company, $actor, 'web'));
        $provider = ['revision' => 4, 'operation' => 'provider', 'purpose' => 'text', 'primary_profile' => 'primary', 'fallback_profile' => 'fallback'];
        $this->postJson('/platform/assistant', $provider)->assertUnprocessable();
        AssistantPlatformFixture::providers();
        $this->post('/platform/assistant', $provider)->assertRedirect();
        $this->get('/platform/assistant')->assertOk()->assertSee($company->public_id)->assertDontSee('test-binding');
        $grant->forceFill(['active' => false])->save();
        $this->postJson('/platform/assistant', $data)->assertForbidden();
        $this->assertDatabaseCount('assistant_operator_events', 4);
    }

    public function test_verified_routes_and_consent_are_rechecked_and_late_proof_survives_shutdown(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $actor = User::factory()->create();
        AssistantPlatformFixture::enable($company, 20, 20, 2);
        $budget = app(AssistantBudget::class);
        $reserve = fn ($units, $consent = true) => $budget->reserve($company, $actor, 'web', 'text', 'job', 'try', $units, 'reserve', $consent);
        $this->assertSame('STOPPED', $reserve(5));
        AssistantPlatformFixture::providers();
        $this->assertSame('STOPPED', $reserve(true));
        $this->assertSame('STOPPED', $reserve(5, false));
        config(['assistant_platform.profiles.primary.maximum_units' => 5]);
        $this->assertSame('STOPPED', $reserve(4));
        config(['assistant_platform.profiles.primary.expires_at' => now()->timestamp]);
        $this->assertSame('STOPPED', $reserve(5));
        AssistantPlatformFixture::providers();
        $this->assertSame('HELD', $reserve(5));
        $this->assertSame('NOT_FOUND', $budget->settle($other, 'try', 0));
        $this->assertSame('RECONCILE', $budget->settle($company, 'try', -1));
        config(['assistant_platform.enabled' => false]);
        $this->assertSame('SETTLED', $budget->settle($company, 'try', 3, true));
        config(['assistant_platform.enabled' => true, 'assistant_platform.profiles.fallback.region' => 'different']);
        $this->assertSame('STOPPED', $budget->reserve($company, $actor, 'web', 'text', 'job', 'next', 2, 'fallback', true));
        $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 3]);
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
    }

    public function test_lifetime_limits_are_exact_above_float_range_and_roll_back_together(): void
    {
        $company = Company::factory()->create();
        $actor = User::factory()->create();
        $units = 9007199254740993;
        AssistantPlatformFixture::enable($company, $units + 3, $units, 3);
        AssistantPlatformFixture::providers();
        $budget = app(AssistantBudget::class);
        DB::beginTransaction();
        $this->assertSame('HELD', $budget->reserve($company, $actor, 'native', 'text', 'j', 'a', $units, 'reserve', true));
        $this->assertFalse(app(AssistantAccess::class)->available($company, $actor, 'native'));
        $this->assertDatabaseHas('assistant_platform', ['held' => $units]);
        DB::rollBack();
        $this->assertDatabaseCount('assistant_charge_attempts', 0);
        $this->assertDatabaseHas('assistant_platform', ['held' => 0]);
        $this->assertDatabaseHas('assistant_entitlements', ['held' => 0]);
    }
}

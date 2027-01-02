<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Models\AiCompanyPolicy;
use App\Models\Customer;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantAliasesTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const PROFILE = ['profile_version' => 1];

    private const HEADERS = ['X-Assistant-Aliases' => '1'];

    private const TABLE = 'assistant_customer_aliases';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->startWebAssistant();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->customer->update(['code' => '001']);
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
            'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true, 'assistant_platform.aliases_enabled' => true]);
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
            'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => ['customers.statement']],
        ]]);
    }

    private function consent(bool $allowed = true): string
    {
        $options = $this->api('profiles/capabilities', self::PROFILE)->assertOk()->assertHeaderMissing('X-Assistant-Aliases')->json('consent');
        $this->assertIsArray($options);
        $memory = collect($options)->firstWhere('purpose', 'memory');

        return $this->api('profiles/consent', self::PROFILE + ['allowed' => $allowed, 'request_key' => (string) Str::uuid()] + $memory)->assertOk()->json('revision');
    }

    /** @return array<string,string|int> */
    private function aliasQuery(string $name = 'Shop One'): array
    {
        return ['alias_version' => 1, 'nickname' => $name, 'request_key' => (string) Str::uuid()];
    }

    /** @return array<string,string|int> */
    private function save(string $revision, string $name = 'Shop One'): array
    {
        return $this->aliasQuery($name) + ['party_label' => 'Al Nada Books', 'memory_revision' => $revision, 'party_code' => '001', 'party_id' => $this->customer->public_id];
    }

    public function test_confirmed_statement_customer_replay_and_revision_bound_erasure(): void
    {
        $this->api('profiles/capabilities', self::PROFILE, self::HEADERS)->assertOk()->assertHeaderMissing('X-Assistant-Aliases');
        $this->api('aliases/lookup', $this->aliasQuery())->assertNotFound();
        $grant = $this->consent();
        $this->api('profiles/capabilities', self::PROFILE, self::HEADERS)->assertOk()->assertHeader('X-Assistant-Aliases', '1');
        $today = now($this->company->timezone)->toDateString();
        $this->api('statements/read', ['statement_version' => 1, 'metric' => 'customers.statement', 'request_key' => (string) Str::uuid(), 'currency' => 'ILS', 'page' => 1, 'from' => $today, 'to' => $today, 'party_code' => '001', 'party_id' => null])->assertOk()->assertJsonPath('party.id', $this->customer->public_id);
        $save = $this->save($grant);
        $saved = $this->api('aliases/remember', $save)->assertOk()->assertJsonPath('kind', 'alias_saved')->json();
        $this->api('aliases/remember', $save)->assertExactJson($saved);
        $this->api('aliases/remember', $this->save($grant, 'shop one'))->assertConflict();
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertStringNotContainsString('Shop One', json_encode(DB::table(self::TABLE)->sole(), JSON_THROW_ON_ERROR));
        $revision = $this->api('aliases/lookup', $this->aliasQuery('SHOP ONE'))->assertOk()->assertJsonPath('match.party.id', $this->customer->public_id)->assertJsonPath('match.party_code', '001')->assertJsonPath('match.source', 'web')->assertJsonPath('nickname', 'SHOP ONE')->json('revision');
        $forget = $this->aliasQuery() + ['revision' => $revision];
        $this->api('aliases/forget', $forget)->assertOk()->assertJsonPath('kind', 'alias_forgotten');
        $this->api('aliases/remember', $save)->assertConflict();
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->api('aliases/remember', $this->save($grant))->assertOk();
        $this->api('aliases/forget', $forget)->assertOk();
        $this->api('aliases/forget', $this->aliasQuery() + ['revision' => $revision])->assertConflict();
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->api('profiles/forget', self::PROFILE + ['request_key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_arabic_collision_expiry_and_withdrawal_allow_erasure_without_identity(): void
    {
        $grant = $this->consent();
        $this->api('aliases/remember', $this->save($grant, 'النَّـدى'))->assertOk();
        $this->api('aliases/remember', $this->save($grant, 'الندى'))->assertConflict();
        $lookup = $this->aliasQuery('الندى');
        $revision = $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match.party.id', $this->customer->public_id)->json('revision');
        $this->consent(false);
        $this->api('profiles/capabilities', self::PROFILE, self::HEADERS)->assertOk()->assertHeader('X-Assistant-Aliases', 'erase');
        $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match', null)->assertJsonPath('revision', $revision)->assertDontSee($this->customer->public_id);
        $this->consent();
        $this->api('aliases/lookup', $this->aliasQuery('الندى'))->assertOk()->assertJsonPath('match', null);
        config(['assistant_platform.aliases_enabled' => false, 'assistant_platform.profiles_enabled' => false]);
        $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match', null);
        $this->api('aliases/forget', $this->aliasQuery('الندى') + ['revision' => $revision])->assertOk();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_expired_shortcut_requires_removal_and_fresh_confirmation_after_reconsent(): void
    {
        $grant = $this->consent();
        $this->api('aliases/remember', $this->save($grant))->assertOk();
        $revision = $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->json('revision');
        DB::table('assistant_preferences')->where('purpose', 'memory')->update(['expires_at' => now('UTC')]);
        DB::table(self::TABLE)->update(['expires_at' => now('UTC')]);
        $this->api('profiles/capabilities', self::PROFILE, self::HEADERS)->assertOk()->assertHeader('X-Assistant-Aliases', 'erase');
        $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->assertJsonPath('revision', $revision)->assertJsonPath('match', null);
        $renewed = $this->consent();
        $this->assertNotSame($grant, $renewed);
        $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->assertJsonPath('match', null)->assertDontSee($this->customer->public_id);
        $this->api('aliases/remember', $this->save($renewed))->assertConflict();
        $this->api('aliases/forget', $this->aliasQuery() + ['revision' => $revision])->assertOk();
        $this->api('aliases/remember', $this->save($grant))->assertConflict();
        $this->api('aliases/remember', $this->save($renewed))->assertOk();
        $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->assertJsonPath('match.party.id', $this->customer->public_id);
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_changes_to_identity_access_or_expiry_hide_match_even_on_replay(): void
    {
        $grant = $this->consent();
        $save = $this->save($grant);
        DB::table('customers')->where('id', $this->customer->id)->update(['name_en' => 'Changed']);
        $this->api('aliases/remember', $save)->assertConflict();
        $this->assertDatabaseCount(self::TABLE, 0);
        DB::table('customers')->where('id', $this->customer->id)->update(['name_en' => 'Al Nada Books']);
        $this->api('aliases/remember', ['party_code' => '002'] + $this->save($grant))->assertConflict();
        $this->api('aliases/remember', $this->save($grant))->assertOk();
        $lookup = $this->aliasQuery();
        $revision = $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match.party.id', $this->customer->public_id)->json('revision');
        foreach (['name_ar' => 'آخر', 'name_en' => 'New Name', 'code' => '002', 'status' => 'inactive'] as $key => $value) {
            $row = DB::table('customers')->where('id', $this->customer->id);
            $old = $row->value($key);
            $row->update([$key => $value]);
            $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('revision', $revision)->assertJsonPath('match', null);
            $row->update([$key => $old]);
        }
        config(['assistant_platform.statements_enabled' => false]);
        $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match', null);
        config(['assistant_platform.statements_enabled' => true]);
        DB::table(self::TABLE)->update(['expires_at' => now('UTC')]);
        $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match', null);
    }

    public function test_closed_protocol_rejects_non_nicknames_and_mixed_commands(): void
    {
        $this->consent();
        foreach (['  x', 'a  b', 'x--y', 'Z-', '1test', 'a/b', 'a -c', 'x💵', str_repeat('a', 49), "\u{3164}", "Shop\u{115F}", "Shop\u{1160}", "\u{FFA0}", "Shop\u{FE0F}", "a\u{034F}", "a \u{0301}b", "e\u{0301}"] as $name) {
            $this->api('aliases/lookup', $this->aliasQuery($name))->assertBadRequest();
        }
        $this->api('aliases/lookup', $this->aliasQuery() + ['metric' => 'customers.statement'])->assertBadRequest();
        $this->api('aliases/lookup', $this->aliasQuery(), self::HEADERS)->assertBadRequest();
        $this->api('profiles/capabilities', self::PROFILE, ['X-Assistant-Aliases' => '2'])->assertBadRequest();
        $this->api('aliases/lookup', ['alias_version' => 2] + $this->aliasQuery())->assertUnprocessable();
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_cross_scope_records_stay_private_and_new_name_collision_prevents_selection(): void
    {
        $grant = $this->consent();
        $this->api('aliases/remember', $this->save($grant))->assertOk();
        $first = (array) DB::table(self::TABLE)->sole();
        $other = User::factory()->create();
        $shop = app(CreateCompanyAction::class)->execute($other, ['name_ar' => 'شركة أخرى', 'name_en' => 'Other', 'base_currency_code' => 'ILS']);
        foreach ([['actor_id' => $other->id], ['company_id' => $shop->id]] as $scope) {
            DB::table(self::TABLE)->update($scope);
            $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->assertJsonPath('revision', null)->assertJsonPath('match', null);
            $this->api('aliases/forget', $this->aliasQuery() + ['revision' => $first['revision']])->assertNotFound()->assertJsonMissingPath('revision');
            DB::table(self::TABLE)->update($first);
        }
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        Customer::create(['code' => '002', 'company_id' => $this->company->id,
            'name_ar' => 'عميل آخر', 'name_en' => 'SHOP ONE', 'created_by' => $this->owner->id]);
        $this->api('aliases/lookup', $this->aliasQuery())->assertOk()->assertJsonPath('match', null);
        $this->api('aliases/remember', $this->save($grant, 'عَمِيل آخر'))->assertConflict();
        $this->assertDatabaseCount(self::TABLE, 1);
    }
}

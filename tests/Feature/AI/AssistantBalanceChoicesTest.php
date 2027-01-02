<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Models\Customer;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Vendor;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantBalanceChoicesTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const HEADER = ['X-Assistant-Balance-Choices' => '1'];

    private const CUSTOMER = 'How much does Ahmad owe us?';

    private const VENDOR = 'What do we owe Ahmad?';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.profiles_enabled' => true]);
        $this->tenant();
        foreach ([Customer::class, Vendor::class] as $model) {
            foreach ([1, 2] as $number) {
                $model::create(['company_id' => $this->company->id, 'name_en' => 'Ahmad', 'name_ar' => 'أحمد',
                    'code' => class_basename($model).$number, 'phone' => '555123456']);
            }
        }
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,int|string> */
    private function ask(string $text = self::CUSTOMER): array
    {
        return ['profile_version' => 1, 'request_key' => (string) Str::uuid(), 'text' => $text];
    }

    private const HISTORY = ['X-Assistant-Customer-History' => '1'];

    private const QUESTION = 'قديش إلي عند أحمد؟ وآخر مرة متى دفعلي؟';

    public function test_history_is_negotiated_and_bound_to_the_selected_customer(): void
    {
        $headers = self::HISTORY + self::HEADER;
        $this->api('profiles/capabilities', ['profile_version' => 1], $headers)->assertOk()
            ->assertHeader('X-Assistant-Customer-History', '1')->assertHeader('X-Assistant-Balance-Choices', '1');
        $this->api('turn', [], self::HISTORY)->assertStatus(400);
        $this->api('profiles/ask', $this->ask(), ['X-Assistant-Customer-History' => '0'])->assertStatus(400);
        $this->api('profiles/ask', $this->ask(self::QUESTION), self::HEADER)->assertHeaderMissing('X-Assistant-Last-Payment');
        $this->api('profiles/ask', $this->ask(self::QUESTION), self::HISTORY)->assertStatus(422);
        $choice = $this->api('profiles/ask', $this->ask(self::QUESTION), $headers)->assertOk()
            ->assertHeaderMissing('X-Assistant-Customer-History')->assertHeaderMissing('X-Assistant-Last-Payment')
            ->assertHeaderMissing('X-Assistant-Customer-Code')->assertJsonCount(2, 'choices')->json('choices.0');
        $headers['X-Assistant-Balance-Choice'] = $choice['token'];
        $this->api('profiles/ask', $this->ask(self::QUESTION), $headers)->assertOk()
            ->assertJsonPath('record.id', $choice['id'])->assertHeader('X-Assistant-Last-Payment', 'none')
            ->assertHeader('X-Assistant-Customer-Code', $choice['code'])->assertHeader('X-Assistant-Balance-Role', 'customer');
        $this->tenant();
        $this->assistantOwnerRole()->revokePermissionTo('money.receipt.view');
        $this->api('profiles/capabilities', ['profile_version' => 1], self::HISTORY)->assertOk()
            ->assertHeaderMissing('X-Assistant-Customer-History');
        $this->api('profiles/ask', $this->ask(self::QUESTION), $headers)->assertForbidden()
            ->assertHeaderMissing('X-Assistant-Last-Payment')->assertJsonMissingPath('balance');
    }

    public function test_history_uses_last_live_receipt_and_preserves_the_balance_card(): void
    {
        $this->freezeTime();
        $this->customer->update(['code' => 'AB / 12']);
        $today = now($this->company->timezone);
        $post = fn (int $days) => app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'money_account_id' => $this->cash->id,
            'payment_date' => $today->copy()->subDays($days)->toDateString(), 'payment_method' => 'cash',
            'amount' => '10', 'exchange_rate' => '1', 'idempotency_key' => (string) Str::uuid(), 'allocations' => [],
        ]);
        $post(2);
        app(ReverseCustomerPaymentAction::class)->execute($post(1), $this->owner, reason: 'Synthetic correction');
        $plain = $this->api('profiles/ask', $this->ask('قديش إلنا عند الندى؟'), self::HISTORY + self::HEADER)
            ->assertOk()->assertHeaderMissing('X-Assistant-Customer-History')->assertHeaderMissing('X-Assistant-Last-Payment')
            ->assertHeaderMissing('X-Assistant-Customer-Code')->assertHeaderMissing('X-Assistant-Shop-Date')->json();
        foreach (['قديش إلي عند الندى؟ وآخر مرة متى دفعلي؟', 'كم الي عند الندى ومتى اخر مرة دفع لي؟'] as $text) {
            $this->api('profiles/ask', $this->ask($text), self::HISTORY)->assertOk()->assertExactJson($plain)
                ->assertHeader('X-Assistant-Customer-History', '1')->assertHeader('X-Assistant-Customer-Code', 'AB%20%2F%2012')
                ->assertHeader('X-Assistant-Shop-Date', $today->toDateString())
                ->assertHeader('X-Assistant-Last-Payment', $today->copy()->subDays(2)->toDateString());
        }
    }

    public function test_discovery_and_directional_choices_are_opt_in_and_minimal(): void
    {
        $version = ['profile_version' => 1];
        $this->api('profiles/capabilities', $version)->assertOk()->assertHeaderMissing('X-Assistant-Balance-Choices');
        $this->api('profiles/capabilities', $version, self::HEADER)->assertOk()->assertHeader('X-Assistant-Balance-Choices', '1');
        $this->api('profiles/ask', $this->ask())->assertStatus(422)->assertJsonMissingPath('choices');
        foreach ([self::CUSTOMER => 'customer', self::VENDOR => 'vendor',
            'قديش إلنا عند أحمد؟' => 'customer', 'قديش علينا لأحمد؟' => 'vendor'] as $text => $role) {
            $ask = $this->ask($text);
            $card = $this->api('profiles/ask', $ask, self::HEADER)->assertOk()->assertJsonPath('kind', 'balance_choices')
                ->assertHeaderMissing('X-Assistant-Balance-Role')->assertJsonPath('role', $role)->assertJsonCount(2, 'choices')->assertJsonMissingPath('balance')->json();
            self::assertMatchesRegularExpression('/Z$/', $card['expires_at']);
            foreach ($card['choices'] as $index => $choice) {
                self::assertEqualsCanonicalizing(['id', 'label', 'code', 'token'], array_keys($choice));
                self::assertSame(($role === 'vendor' ? 'VENDOR' : 'Customer').($index + 1), $choice['code']);
            }
            $choice = $card['choices'][1];
            $headers = self::HEADER + ['X-Assistant-Balance-Choice' => $choice['token']];
            $this->api('profiles/ask', $ask, $headers)->assertConflict();
            $this->api('profiles/ask', $this->ask($text), $headers)->assertOk()->assertJsonPath('metric', 'record.balance')
                ->assertHeader('X-Assistant-Balance-Role', $role)->assertJsonMissingPath('role')
                ->assertJsonPath('record.id', $choice['id'])->assertJsonPath('balance', '0.00');
        }
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_unique_balance_role_comes_from_the_authorized_party_only(): void
    {
        Customer::where('code', 'Customer2')->update(['name_en' => 'Other']);
        Vendor::where('code', 'VENDOR2')->update(['name_en' => 'Other']);
        $role = $this->assistantOwnerRole();
        foreach (['customer' => self::CUSTOMER, 'vendor' => self::VENDOR] as $expected => $text) {
            $opposite = $expected === 'customer' ? 'vendors.view' : 'customers.view';
            $role->revokePermissionTo($opposite);
            foreach (['turn', 'profiles/ask'] as $route) {
                $input = $route === 'turn'
                    ? ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => $text]]
                    : $this->ask($text);
                $this->api($route, $input)->assertOk()->assertJsonPath('metric', 'record.balance')
                    ->assertJsonMissingPath('role')->assertHeader('X-Assistant-Balance-Role', $expected);
            }
            $this->api('profiles/ask', $this->ask($expected === 'customer' ? self::VENDOR : self::CUSTOMER))
                ->assertForbidden()->assertHeaderMissing('X-Assistant-Balance-Role');
            $this->tenant();
            $role->givePermissionTo($opposite);
        }
        $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_EN]])
            ->assertOk()->assertHeaderMissing('X-Assistant-Balance-Role');
    }

    public function test_selection_is_bound_to_exact_ask_expiry_and_current_match_set(): void
    {
        $token = $this->api('profiles/ask', $this->ask(), self::HEADER)->assertOk()->json('choices.0.token');
        $selection = ['X-Assistant-Balance-Choice' => $token];
        $this->api('profiles/ask', $this->ask(), $selection)->assertStatus(400);
        $this->api('profiles/capabilities', ['profile_version' => 1], self::HEADER + $selection)->assertStatus(400);
        $this->api('turn', [], self::HEADER)->assertStatus(400);
        $this->api('profiles/ask', $this->ask(), self::HEADER + ['X-Assistant-Balance-Choice' => str_repeat('0', 74)])->assertForbidden();
        foreach ([self::VENDOR, 'How much does Ahmad owe us!', self::SALE_EN] as $text) {
            $this->api('profiles/ask', $this->ask($text), self::HEADER + $selection)->assertForbidden()->assertJsonMissingPath('balance');
        }
        $this->travel(5)->minutes();
        $this->api('profiles/ask', $this->ask(), self::HEADER + $selection)->assertForbidden();
        $this->travelBack();
        $this->tenant();
        Customer::where('code', 'Customer2')->update(['name_en' => 'Other']);
        $this->api('profiles/ask', $this->ask(), self::HEADER + $selection)->assertForbidden()->assertJsonMissingPath('balance');
        $this->api('profiles/ask', $this->ask(), self::HEADER)->assertOk()->assertJsonPath('metric', 'record.balance');
    }

    public function test_native_device_cannot_reuse_web_selection_but_can_make_its_own(): void
    {
        $web = $this->api('profiles/ask', $this->ask(), self::HEADER)->assertOk()->json('choices.0.token');
        $this->tenant();
        config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true, 'mobile.v2_cash_slice_enabled' => true]);
        $device = (string) Str::uuid();
        $bearer = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $device,
            'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
        MobileAccessToken::create(['token_hash' => hash('sha256', $bearer), 'device_id' => $device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        auth()->forgetGuards();
        $this->withCredentials = false;
        app(CompanyContext::class)->clear(true);
        $url = 'https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/profiles/ask';
        $this->withToken($bearer)->postJson($url, $this->ask() + ['protocol_version' => 1],
            self::HEADER + ['X-Assistant-Balance-Choice' => $web])->assertForbidden()->assertJsonMissingPath('balance');
        $choice = $this->postJson($url, $this->ask() + ['protocol_version' => 1], self::HEADER)->assertOk()->json('choices.0');
        $this->postJson($url, $this->ask() + ['protocol_version' => 1], self::HEADER + ['X-Assistant-Balance-Choice' => $choice['token']])
            ->assertOk()->assertHeader('X-Assistant-Balance-Role', 'customer')->assertJsonPath('record.id', $choice['id']);
    }

    public function test_ambiguous_or_inactive_matches_never_disclose_money_or_offer_identical_options(): void
    {
        Customer::where('code', 'Customer2')->update(['status' => 'inactive']);
        $this->api('profiles/ask', $this->ask(), self::HEADER)->assertStatus(422)->assertJsonMissingPath('balance');
        $this->tenant();
        Customer::where('name_en', 'Ahmad')->update(['status' => 'active', 'code' => null]);
        $this->api('profiles/ask', $this->ask(), self::HEADER)->assertStatus(422)->assertJsonMissingPath('choices');
    }

    public function test_growth_past_five_never_selects_a_truncated_match(): void
    {
        $add = fn (int $number) => Customer::create(['company_id' => $this->company->id, 'name_en' => 'Ahmad',
            'name_ar' => 'أحمد', 'code' => 'Customer'.$number]);
        foreach ([3, 4, 5] as $number) {
            $add($number);
        }
        $token = $this->api('profiles/ask', $this->ask(), self::HEADER)->assertOk()->assertJsonCount(5, 'choices')->json('choices.0.token');
        $this->tenant();
        $add(6);
        $this->api('profiles/ask', $this->ask(), self::HEADER)->assertStatus(422)->assertJsonMissingPath('choices');
        $this->api('profiles/ask', $this->ask(), self::HEADER + ['X-Assistant-Balance-Choice' => $token])
            ->assertForbidden()->assertJsonMissingPath('balance');
    }

    public function test_selection_rechecks_live_permission(): void
    {
        $token = $this->api('profiles/ask', $this->ask(), self::HEADER)->assertOk()->json('choices.0.token');
        $this->tenant();
        $role = $this->owner->roles()->firstOrFail();
        self::assertInstanceOf(Role::class, $role);
        $role->revokePermissionTo('reports.sales.view');
        $this->api('profiles/ask', $this->ask(), self::HEADER + ['X-Assistant-Balance-Choice' => $token])
            ->assertForbidden()->assertHeaderMissing('X-Assistant-Balance-Role')->assertJsonMissingPath('balance')->assertJsonMissingPath('choices');
    }
}

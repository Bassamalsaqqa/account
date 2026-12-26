<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\LedgerAccount;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MoneyAccount;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SessionSecurityAndRevalidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $companyA;

    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.enabled' => true]);

        $this->user = User::factory()->create([
            'password' => Hash::make('initial-password'),
        ]);

        $this->companyA = Company::factory()->create(['status' => 'active', 'base_currency_code' => 'ILS']);
        $this->companyB = Company::factory()->create(['status' => 'active', 'base_currency_code' => 'USD']);

        app(CompanyRoleService::class)->ensurePermissionsExist();
        app(CompanyRoleService::class)->seedCompanyRoles($this->companyA);
        app(CompanyRoleService::class)->seedCompanyRoles($this->companyB);

        // User belongs ONLY to Company A
        $this->user->companies()->attach($this->companyA->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->companyA->id);
        $this->user->assignRole('Cashier');

        $this->seedBootstrapData($this->companyA);
    }

    private function seedBootstrapData(Company $company): void
    {
        app(CompanyContext::class)->setCompany($company, $this->user);

        $warehouse = Warehouse::create([
            'company_id' => $company->id,
            'code' => 'WH-MAIN',
            'name_ar' => 'المستودع الرئيسي',
            'name_en' => 'Main Warehouse',
            'active' => true,
            'is_default' => true,
            'created_by' => $this->user->id,
        ]);

        $customer = Customer::create([
            'company_id' => $company->id,
            'code' => 'CUST-WALK-IN',
            'name_ar' => 'عميل نقدي',
            'status' => 'active',
            'created_by' => $this->user->id,
        ]);

        $ledgerAccount = LedgerAccount::create([
            'company_id' => $company->id,
            'code' => '1010',
            'name_ar' => 'النقدية',
            'name_en' => 'Cash',
            'account_type' => LedgerAccount::TYPE_ASSET,
            'normal_balance' => LedgerAccount::BALANCE_DEBIT,
            'is_control' => false,
            'is_system' => false,
            'active' => true,
        ]);

        $cash = MoneyAccount::create([
            'company_id' => $company->id,
            'account_type' => 'cash',
            'name_ar' => 'الصندوق الرئيسي',
            'currency_code' => $company->base_currency_code,
            'ledger_account_id' => $ledgerAccount->id,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $unit = Unit::create([
            'company_id' => $company->id,
            'code' => 'PCS',
            'name_ar' => 'قطعة',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);

        $tax = TaxRate::create([
            'company_id' => $company->id,
            'code' => 'VAT16',
            'name_ar' => 'ضريبة القيمة المضافة',
            'rate' => '16.000000',
            'calculation' => 'exclusive',
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        CompanyMobileSetting::create([
            'company_id' => $company->id,
            'walk_in_customer_id' => $customer->id,
            'approved_cash_account_id' => $cash->id,
            'default_warehouse_id' => $warehouse->id,
            'default_tax_rate_id' => $tax->id,
        ]);

        app(CompanyContext::class)->clear();
    }

    private function issueToken(string $deviceId): string
    {
        $raw = 'st_m_'.bin2hex(random_bytes(32));
        MobileDevice::firstOrCreate(['device_id' => $deviceId], ['device_name' => 'Tablet', 'user_id' => $this->user->id]);

        MobileAccessToken::create([
            'token_hash' => hash('sha256', $raw),
            'device_id' => $deviceId,
            'user_id' => $this->user->id,
            'company_id' => $this->companyA->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $this->user->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);

        return $raw;
    }

    public function test_mobile_sessions_list_is_private_to_the_account_and_excludes_revoked_devices(): void
    {
        config(['mobile.merchant_api_enabled' => true]);
        $current = (string) Str::uuid();
        $token = $this->issueToken($current);
        $second = (string) Str::uuid();
        $this->issueToken($second);
        $revoked = MobileDevice::create([
            'device_id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'device_name' => 'Revoked', 'revoked_at' => now(),
        ]);
        $foreign = MobileDevice::create([
            'device_id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id, 'device_name' => 'Other account',
        ]);

        $url = '/api/mobile/v1/sessions';
        $this->getJson($url)->assertUnauthorized()->assertJsonMissingPath('devices');
        $this->withToken($token)->getJson($url)
            ->assertOk()->assertJsonCount(2, 'devices')
            ->assertJsonPath('devices.0.device_id', $second)->assertJsonPath('devices.0.is_current', false)
            ->assertJsonPath('devices.1.device_id', $current)->assertJsonPath('devices.1.is_current', true)
            ->assertDontSee($foreign->device_id)->assertDontSee($revoked->device_id)
            ->assertJsonMissingPath('devices.1.token_hash')->assertJsonMissingPath('devices.1.password_epoch');
    }

    public function test_mobile_current_session_rechecks_the_bound_company_and_grants(): void
    {
        config(['mobile.merchant_api_enabled' => true]);
        $token = $this->issueToken((string) Str::uuid());
        Currency::firstOrCreate(['code' => 'ILS'], [
            'name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true,
        ]);
        $url = '/api/mobile/v1/session';
        $this->withToken($token)->getJson($url)
            ->assertOk()->assertJsonPath('active_company_id', $this->companyA->public_id)
            ->assertJsonPath('active_company.id', $this->companyA->public_id)
            ->assertJsonPath('active_company.base_currency', 'ILS')
            ->assertJsonPath('active_company.base_currency_minor_units', 2)
            ->assertJsonPath('user.roles', ['Cashier'])
            ->assertJsonPath('user.permissions', fn (array $grants): bool => in_array('sales.invoice.create', $grants, true));
        $this->assertNull(getPermissionsTeamId());
        setPermissionsTeamId($this->companyA->id);
        $this->user->syncRoles([]);
        $this->withToken($token)->getJson($url)
            ->assertOk()->assertJsonPath('user.roles', [])->assertJsonPath('user.permissions', []);

        $this->user->companies()->updateExistingPivot($this->companyA->id, ['status' => 'inactive']);
        $this->withToken($token)->getJson($url)
            ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH')
            ->assertJsonMissingPath('active_company')->assertJsonMissingPath('user');
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_mobile_current_session_never_selects_a_default_company_for_personal_tokens(): void
    {
        config(['mobile.merchant_api_enabled' => true]);
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);
        MobileAccessToken::where('device_id', $deviceId)->update(['company_id' => null]);

        $this->withToken($token)->getJson('/api/mobile/v1/session')
            ->assertOk()->assertJsonPath('user.id', $this->user->public_id)
            ->assertJsonPath('active_company_id', null)->assertJsonPath('active_company', null)
            ->assertJsonPath('user.roles', [])->assertJsonPath('user.permissions', [])
            ->assertDontSee($this->companyA->public_id);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_expired_token_rejected_with_401(): void
    {
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // Fast-forward 8 days past 7-day TTL
        Carbon::setTestNow(now()->addDays(8));

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyA->public_id}/bootstrap");

        $response->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_password_change_invalidates_old_tokens(): void
    {
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // Verify token works initially
        $resp1 = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyA->public_id}/bootstrap");
        $resp1->assertOk();

        // User changes password
        $this->user->update(['password' => Hash::make('new-secure-password')]);

        // Same token now fails with 401 PASSWORD_REVISED
        $resp2 = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyA->public_id}/bootstrap");
        $resp2->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED')
            ->assertJsonPath('error.details.reason', 'PASSWORD_REVISED');
    }

    public function test_membership_revocation_denies_company_access(): void
    {
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // Deactivate user's membership in Company A
        $this->user->companies()->updateExistingPivot($this->companyA->id, ['status' => 'inactive']);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyA->public_id}/bootstrap");

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH');
    }

    public function test_tenant_mismatch_denied_before_lookup(): void
    {
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // User authenticated in Company A attempts to access Company B
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyB->public_id}/bootstrap");

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH')
            ->assertJsonPath('error.details.requested_company_id', $this->companyB->public_id);
    }

    public function test_mobile_token_does_not_forge_browser_session_or_bypass_guard(): void
    {
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // Calling browser command API with Bearer token must fail at Phase11ApiGuard / auth.session
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/session');

        // Phase11 command API requires web session + cookie auth + Phase11ApiGuard, which rejects bearer token
        $this->assertNotEquals(200, $response->getStatusCode());
    }

    public function test_sessionless_clear_resets_context_without_lazy_browser_guard(): void
    {
        $context = app(CompanyContext::class);
        $context->setCompany($this->companyA, $this->user);

        $this->assertTrue($context->hasCompany());
        $this->assertSame($this->companyA->id, $context->companyId());
        $this->assertSame($this->companyA->id, getPermissionsTeamId());
        $this->assertFalse(auth()->guard()->hasUser());

        // clearSessionless resets context without touching browser auth guard
        $context->clearSessionless();

        $this->assertFalse($context->hasCompany());
        $this->assertNull(getPermissionsTeamId());
        $this->assertFalse(auth()->guard()->hasUser());

        // clear(true) also operates sessionless
        $context->setCompany($this->companyA, $this->user);
        $this->assertTrue($context->hasCompany());
        $context->clear(true);
        $this->assertFalse($context->hasCompany());
        $this->assertNull(getPermissionsTeamId());
        $this->assertFalse(auth()->guard()->hasUser());
    }

    public function test_set_company_explicit_user_avoids_browser_guard(): void
    {
        $context = app(CompanyContext::class);
        $this->assertFalse(auth()->guard()->hasUser());

        // Explicit user path must set company without evaluating auth()->user()
        $context->setCompany($this->companyA, $this->user);

        $this->assertTrue($context->hasCompany());
        $this->assertSame($this->companyA->id, $context->companyId());
        $this->assertFalse(auth()->guard()->hasUser());

        $context->clearSessionless();
    }

    public function test_foreign_company_request_cleans_up_stale_context(): void
    {
        $context = app(CompanyContext::class);
        $deviceId = (string) Str::uuid();
        $token = $this->issueToken($deviceId);

        // User authenticated in Company A attempts to access foreign Company B
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->companyB->public_id}/bootstrap");

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH');

        // Verify CompanyContext and team ID were cleaned up completely, leaving no stale tenant context
        $this->assertFalse($context->hasCompany());
        $this->assertNull(getPermissionsTeamId());
        $this->assertFalse(auth()->guard()->hasUser());
    }
}

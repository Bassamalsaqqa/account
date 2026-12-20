<?php

declare(strict_types=1);

namespace Tests\Feature\RefinementA2;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\SettingsIndex;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SettingsTrustTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        app(CompanyRoleService::class)->ensurePermissionsExist();
        $this->owner = User::factory()->create();
        $this->company = $this->createCompany($this->owner);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    private function createCompany(User $owner): Company
    {
        app(CompanyContext::class)->clear();

        return app(CreateCompanyAction::class)->execute($owner, [
            'name_ar' => 'A2 Test Company', 'name_en' => 'A2 Test Company',
            'base_currency_code' => 'ILS', 'default_locale' => 'ar', 'timezone' => 'Asia/Hebron',
        ]);
    }

    public function test_audit_dates_use_the_verified_company_day_for_display_and_both_limits(): void
    {
        foreach ([
            '2026-12-18 21:59:59' => 'just before local day',
            '2026-12-18 22:00:00' => 'local midnight',
            '2026-12-19 21:59:59' => 'last local minute',
            '2026-12-19 22:00:00' => 'following midnight',
        ] as $utc => $summary) {
            AuditEvent::create(['event_key' => 'salary_payment.posted', 'summary' => $summary, 'created_at' => $utc]);
        }

        Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->call('setSection', 'audit')
            ->set('timezone', 'America/New_York')
            ->set('auditFrom', '2026-12-19')->set('auditUntil', '2026-12-19')
            ->call('applyAuditFilters')
            ->assertSee('local midnight')->assertSee('last local minute')
            ->assertSee('2026-12-19 00:00')->assertSee('2026-12-19 23:59')
            ->assertDontSee('just before local day')->assertDontSee('following midnight');
    }

    public function test_audit_labels_help_find_work_without_replacing_the_original_evidence(): void
    {
        AuditEvent::create(['event_key' => 'salary_payment.posted', 'summary' => 'posted specimen']);
        AuditEvent::create(['event_key' => 'salaryXpayment.posted', 'summary' => 'similar spelling']);
        AuditEvent::create(['event_key' => 'salary_payment.reversed', 'summary' => 'reversed specimen']);
        AuditEvent::create(['event_key' => 'older.activity', 'summary' => 'historical specimen']);

        foreach (['ar' => 'صرف راتب', 'en' => 'Salary paid'] as $locale => $label) {
            app()->setLocale($locale);
            $audit = Livewire::actingAs($this->owner)->test(SettingsIndex::class)->call('setSection', 'audit')
                ->assertSee($label)->assertSee('salary_payment.posted')
                ->assertSee('older.activity')->assertSee('historical specimen');
            $audit->set('auditGroup', 'salary_payment')->call('applyAuditFilters')
                ->assertSee('posted specimen')->assertSee('reversed specimen')
                ->assertDontSee('similar spelling')->assertDontSee('historical specimen');
            $audit->set('auditEvent', 'salary_payment.re')->call('applyAuditFilters')
                ->assertSee('reversed specimen')->assertDontSee('posted specimen');
            $audit->set('auditGroup', 'invented')->call('applyAuditFilters')
                ->assertHasErrors('auditGroup')->assertDontSee('reversed specimen');
            $audit->call('clearAuditFilters')->assertHasNoErrors()
                ->assertSee('posted specimen')->assertSee('historical specimen');
        }
    }

    public function test_audit_translations_have_the_same_groups_and_actions(): void
    {
        foreach (['groups', 'actions'] as $key) {
            $ar = trans('audit.'.$key, [], 'ar');
            $en = trans('audit.'.$key, [], 'en');
            $this->assertIsArray($ar);
            $this->assertIsArray($en);
            $this->assertEqualsCanonicalizing(array_keys($ar), array_keys($en));
        }

        foreach (array_keys(trans('audit.actions')) as $action) {
            $this->assertArrayHasKey(explode('.', $action)[0], trans('audit.groups'));
        }
    }

    public function test_assistant_setup_belongs_below_the_settings_heading(): void
    {
        $html = Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->call('setSection', 'ai')->assertSee(__('ai_product.title'))->html();
        $this->assertSame(1, preg_match_all('/<h1\b/i', $html));
    }

    public function test_members_keep_their_actual_role_selected_without_expanding_assignable_choices(): void
    {
        $custom = $this->member(['settings.company.view'], 'Branch leads');
        $missing = $this->member([], 'Unassigned');
        $missing->syncRoles([]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $members = CompanyUser::where('company_id', $this->company->id)->pluck('id', 'user_id');

        foreach (['ar', 'en'] as $locale) {
            $this->withSession(['locale' => $locale]);
            $page = Livewire::actingAs($this->owner)->test(SettingsIndex::class)->call('setSection', 'users');
            $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
            foreach ([$custom, $missing] as $account) {
                $select = $dom->getElementById('member-role-'.$members[$account->id]);
                $this->assertNotNull($select);
                $option = $select->querySelector('option[selected]');
                $this->assertNotNull($option);
                $this->assertTrue($option->hasAttribute('disabled'));
                $this->assertSame($account === $custom ? 'Branch leads' : __('settings.no_role'), trim($option->textContent));
            }
            $this->assertNull($dom->getElementById('member-role-'.$members[$this->owner->id]));
            $this->assertStringNotContainsString('Branch leads', $dom->getElementById('new-user-role')->textContent);
            $this->assertTrue($custom->fresh()->hasRole('Branch leads'));
            $this->assertCount(0, $missing->fresh()->roles);
        }
    }

    #[TestWith(['ar'])]
    #[TestWith(['en'])]
    public function test_team_selectors_use_current_company_grants_and_recover_from_stale_delegation(string $locale): void
    {
        $other = $this->createCompany(User::factory()->create());
        Role::where('company_id', $other->id)->where('name', 'Warehouse')->sole()->givePermissionTo('catalogs.publish');
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $sales = $this->member([], 'Sales');
        $target = $this->member([], 'Warehouse');
        $manager = $this->member(['settings.company.view', 'settings.users.manage']);
        $members = CompanyUser::where('company_id', $this->company->id)->pluck('id', 'user_id');
        app()->setLocale($locale);
        $this->withSession(['locale' => $locale]);
        $page = Livewire::actingAs($manager)->test(SettingsIndex::class)->call('setSection', 'users')
            ->set('new_user_name', 'New colleague')->set('new_user_email', 'colleague@example.com')
            ->set('new_user_password', 'temporary-password')->set('new_user_role', 'Sales');
        $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
        $targetSelector = '#member-role-'.$members[$target->id];
        foreach ([$targetSelector, '#new-user-role'] as $selector) {
            $this->assertNotNull($dom->querySelector($selector.' option[value="Sales"]:not([disabled])'));
        }

        $salesRole = $sales->roles()->sole();
        $salesRole->givePermissionTo('catalogs.publish');
        $denial = __('settings.role_assignment_denied', [], $locale);
        $page->call('updateUserRole', $members[$target->id], 'Sales')
            ->assertSet('errorMessage', $denial)->assertSee($denial)
            ->assertDontSee('Only a current company Owner');
        $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
        $this->assertNotNull($dom->querySelector($targetSelector.'[aria-invalid="true"] option[value="Warehouse"][selected]'));
        $this->assertTrue($target->fresh()->hasRole('Warehouse'));
        $page->call('createUser')->assertHasErrors('new_user_role')
            ->assertSee($denial)->assertSet('new_user_role', 'Sales')->assertSet('new_user_name', 'New colleague');
        $this->assertDatabaseMissing('users', ['email' => 'colleague@example.com']);

        $grantReads = 0;
        DB::listen(static function ($query) use (&$grantReads): void {
            if (str_contains($query->sql, 'role_has_permissions') && in_array('catalogs.publish', $query->bindings, true)) {
                $grantReads++;
            }
        });
        $page->call('$refresh');
        $this->assertSame(1, $grantReads);
        $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
        $salesLabel = __('settings.roles_labels.Sales', [], $locale);
        foreach ([$targetSelector, '#new-user-role'] as $selector) {
            $restricted = $dom->querySelector($selector.' option[value="Sales"][disabled]');
            $this->assertNotNull($restricted);
            $this->assertSame(__('settings.role_owner_only', ['role' => $salesLabel], $locale), trim($restricted->textContent));
            $this->assertNotNull($dom->querySelector($selector.' option[value="Warehouse"]:not([disabled])'));
        }
        $this->assertNotNull($dom->querySelector('#member-role-'.$members[$sales->id].' option[value="Sales"][selected][disabled]'));
        $this->assertNotNull($dom->querySelector('#new-user-role option[value="Sales"][selected][disabled]'));

        $salesRole->revokePermissionTo('catalogs.publish');
        $page->call('createUser')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertTrue(User::where('email', 'colleague@example.com')->sole()->hasRole('Sales'));
    }

    #[TestWith(['ar'])]
    #[TestWith(['en'])]
    public function test_owner_can_still_assign_a_protected_team_role_in_both_forms(string $locale): void
    {
        app()->setLocale($locale);
        $this->withSession(['locale' => $locale]);
        $target = $this->member([], 'Warehouse');
        $membership = CompanyUser::where('company_id', $this->company->id)->where('user_id', $target->id)->sole();
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        Role::where('company_id', $this->company->id)->where('name', 'Sales')->sole()->givePermissionTo('ai.settings.manage');
        $page = Livewire::actingAs($this->owner)->test(SettingsIndex::class)->call('setSection', 'users');
        $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
        foreach (['#member-role-'.$membership->id, '#new-user-role'] as $selector) {
            $option = $dom->querySelector($selector.' option[value="Sales"]:not([disabled])');
            $this->assertNotNull($option);
            $this->assertSame(__('settings.roles_labels.Sales', [], $locale), trim($option->textContent));
        }
        $page->call('updateUserRole', $membership->id, 'Sales')->assertSet('errorMessage', null)
            ->set('new_user_name', 'Sales colleague')->set('new_user_email', 'sales@example.com')
            ->set('new_user_password', 'temporary-password')->set('new_user_role', 'Sales')
            ->call('createUser')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertTrue($target->fresh()->hasRole('Sales'));
        $this->assertTrue(User::where('email', 'sales@example.com')->sole()->hasRole('Sales'));
    }

    public function test_company_reader_sees_values_and_no_edit_actions_on_each_section(): void
    {
        $reader = $this->member(['settings.company.view']);
        foreach (['identity', 'localization', 'currencies', 'security'] as $section) {
            $method = 'save'.ucfirst($section);
            $page = Livewire::actingAs($reader)->test(SettingsIndex::class)->call('setSection', $section)
                ->assertSee(__('settings.view_only'))->assertDontSee(__('settings.save_changes'))
                ->assertDontSeeHtml('wire:submit="'.$method.'"');
            $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
            $this->assertNotNull($dom->querySelector('fieldset[disabled] input, fieldset[disabled] select'));
            $page->call($method)->assertForbidden();
        }
    }

    public function test_settings_manager_keeps_edit_actions_and_loses_them_on_revocation(): void
    {
        $manager = $this->member(['settings.company.view', 'settings.company.manage']);
        $page = Livewire::actingAs($manager)->test(SettingsIndex::class);
        foreach (['identity', 'localization', 'currencies', 'security'] as $section) {
            $page->call('setSection', $section)
                ->assertSeeHtml('wire:submit="save'.ucfirst($section).'"')->assertDontSee(__('settings.view_only'));
        }
        $manager->roles->sole()->revokePermissionTo('settings.company.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $page->call('$refresh')->assertSee(__('settings.view_only'))->assertDontSeeHtml('wire:submit="saveSecurity"');
        $page->call('saveSecurity')->assertForbidden();
    }

    #[TestWith(['ar'])]
    #[TestWith(['en'])]
    public function test_revocation_replaces_unsaved_business_settings_with_persisted_values(string $locale): void
    {
        app()->setLocale($locale);
        $this->withSession(['locale' => $locale]);
        $manager = $this->member(['settings.company.view', 'settings.company.manage']);
        $page = Livewire::actingAs($manager)->test(SettingsIndex::class)
            ->set('name_en', 'Unsaved name')
            ->set('base_currency', 'USD')->set('currencies_enabled.JOD', false)
            ->set('public_share_default_expiry_days', 60)
            ->call('setSection', 'localization')
            ->set('timezone', 'UTC')->set('english_enabled', false)
            ->assertSet('english_enabled', false)->assertSee(__('settings.status_disabled', [], $locale));

        $manager->roles->sole()->revokePermissionTo('settings.company.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $page->call('$refresh')->assertSee(__('settings.view_only', [], $locale))
            ->assertDontSeeHtml('wire:submit="saveLocalization"')
            ->assertSet('english_enabled', true)->assertSet('timezone', 'Asia/Hebron')
            ->assertSee(__('settings.status_enabled', [], $locale))->assertDontSee(__('settings.status_disabled', [], $locale));
        $dom = HTMLDocument::createFromString($page->html(false), LIBXML_NOERROR, 'UTF-8');
        $this->assertNotNull($dom->querySelector('fieldset[disabled] #english_enabled[checked]'));
        $this->assertNotNull($dom->querySelector('#localization-default-locale option[value="en"]'));

        $page->call('setSection', 'identity')->assertSet('name_en', 'A2 Test Company')
            ->call('setSection', 'currencies')->assertSet('base_currency', 'ILS')->assertSet('currencies_enabled.JOD', true)
            ->call('setSection', 'security')->assertSet('public_share_default_expiry_days', 30);
        $this->company->refresh();
        $this->assertTrue($this->company->isLanguageEnabled('en'));
        $this->assertSame('Asia/Hebron', $this->company->timezone);
        $this->assertSame('A2 Test Company', $this->company->name_en);
        $this->assertSame('ILS', $this->company->base_currency_code);
        $this->assertTrue($this->company->companyCurrencies()->where('currency_code', 'JOD')->sole()->enabled);
        $this->assertSame(30, $this->company->securitySettings->public_share_default_expiry_days);
    }

    private function member(array $permissions, string $roleName = 'A2 Restricted'): User
    {
        $user = User::factory()->create(['last_active_company_id' => $this->company->id]);
        CompanyUser::create([
            'company_id' => $this->company->id, 'user_id' => $user->id,
            'status' => 'active', 'is_owner' => false, 'joined_at' => now(),
        ]);
        setPermissionsTeamId($this->company->id);
        $role = Role::firstOrCreate(['company_id' => $this->company->id, 'name' => $roleName, 'guard_name' => 'web']);
        if (! in_array($roleName, ['Sales', 'Warehouse', 'Cashier'], true)) {
            $role->syncPermissions($permissions);
        }
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(CompanyContext::class)->setCompany($this->company, $user);

        return $user;
    }

    public function test_settings_distinguishes_company_preferences_from_personal_enrollment(): void
    {
        Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->assertDontSee('Owner 2FA ON')
            ->assertDontSee(__('settings.system_normal'))
            ->assertDontSee(__('settings.personal_2fa_not_enabled'))
            ->call('setSection', 'security')
            ->assertSee(__('settings.optional_2fa_help'))
            ->assertSee('href="'.route('profile').'"', false)
            ->assertDontSee('wire:model="require_2fa_for_owner"', false)
            ->assertDontSee('wire:model="require_2fa_for_admin"', false);
    }

    public function test_saving_link_expiry_preserves_stored_legacy_mfa_preferences_even_if_client_changes_them(): void
    {
        $security = $this->company->securitySettings()->firstOrFail();
        $security->forceFill(['require_2fa_for_owner' => false, 'require_2fa_for_admin' => true])->save();
        session(['auth.password_confirmed_at' => time()]);
        Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->set('require_2fa_for_owner', true)
            ->set('require_2fa_for_admin', false)
            ->set('public_share_default_expiry_days', 45)
            ->call('saveSecurity')->assertHasNoErrors();
        $security->refresh();
        $this->assertFalse($security->require_2fa_for_owner);
        $this->assertTrue($security->require_2fa_for_admin);
        $this->assertSame(45, $security->public_share_default_expiry_days);
        $this->assertNull($this->owner->fresh()->two_factor_secret);
        $event = AuditEvent::where('company_id', $this->company->id)->where('event_key', 'company.security_updated')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('require_2fa_for_owner', $event->after_json);
        $this->assertArrayNotHasKey('require_2fa_for_admin', $event->after_json);
    }

    public function test_audit_is_paginated_filtered_company_scoped_and_omits_private_payloads(): void
    {
        $foreignOwner = User::factory()->create();
        $foreignCompany = $this->createCompany($foreignOwner);
        app(CompanyContext::class)->setCompany($foreignCompany, $foreignOwner);
        AuditEvent::create(['event_key' => 'a2.sample', 'summary' => 'Foreign company event']);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        for ($i = 0; $i < 55; $i++) {
            AuditEvent::create([
                'event_key' => 'a2.sample', 'summary' => 'Local A2 event '.$i,
                'before_json' => ['secret' => 'A2_PRIVATE_PAYLOAD'],
                'meta_json' => ['credential' => 'A2_PRIVATE_METADATA'],
                'created_at' => '2026-10-19 10:00:00',
            ]);
        }
        $component = Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->call('setSection', 'audit')
            ->set('auditEvent', 'a2.')
            ->set('auditFrom', '2026-10-19')->set('auditUntil', '2026-10-19')
            ->call('applyAuditFilters')
            ->assertViewHas('auditEvents', fn ($events) => $events->perPage() === 50 && $events->count() === 50 && $events->hasMorePages())
            ->assertDontSee('Foreign company event')
            ->assertDontSee('A2_PRIVATE_PAYLOAD')->assertDontSee('A2_PRIVATE_METADATA');
        $component->call('nextPage', 'auditPage')
            ->assertViewHas('auditEvents', fn ($events) => $events->count() === 5 && ! $events->hasMorePages());
        $component->set('perPage', 100)->assertSet('paginators.auditPage', 1)
            ->assertViewHas('auditEvents', fn ($events) => $events->count() === 55 && ! $events->hasMorePages());
        $component->set('auditFrom', '2026-10-20')->set('auditUntil', '2026-10-20')->call('applyAuditFilters')
            ->assertViewHas('auditEvents', fn ($events) => $events->count() === 0);
    }

    public function test_audit_permission_cannot_be_bypassed_with_public_section_or_direct_filter_action(): void
    {
        $user = $this->member(['settings.company.view']);
        Livewire::actingAs($user)->test(SettingsIndex::class)->set('activeSection', 'audit')->assertForbidden();
        Livewire::actingAs($user)->test(SettingsIndex::class)->call('applyAuditFilters')->assertForbidden();
    }

    public function test_revoked_membership_and_permission_are_honored_on_existing_component(): void
    {
        $user = $this->member(['settings.company.view', 'audit.events.view']);
        $component = Livewire::actingAs($user)->test(SettingsIndex::class)->call('setSection', 'audit');
        $user->roles()->firstOrFail()->revokePermissionTo('audit.events.view');
        $component->call('applyAuditFilters')->assertForbidden();

        $component = Livewire::actingAs($this->owner)->test(SettingsIndex::class);
        CompanyUser::where('company_id', $this->company->id)->where('user_id', $this->owner->id)->update(['status' => 'inactive']);
        $component->call('setSection', 'identity')->assertForbidden();
    }

    public function test_inactive_company_is_rejected_even_when_context_model_was_active(): void
    {
        $component = Livewire::actingAs($this->owner)->test(SettingsIndex::class);
        $this->company->update(['status' => 'inactive']);
        $component->call('setSection', 'audit')->assertForbidden();
    }

    public function test_stale_settings_cannot_write_after_active_company_switch(): void
    {
        $component = Livewire::actingAs($this->owner)->test(SettingsIndex::class);
        $other = $this->createCompany($this->owner);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        $component->call('saveIdentity')->assertForbidden();
        $this->assertSame('A2 Test Company', $other->fresh()->name_en);
    }

    public function test_owner_export_preparation_requires_recent_password_confirmation(): void
    {
        Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->call('prepareCompanyDataDownload')
            ->assertRedirect(route('password.confirm'))
            ->assertSet('errorMessage', __('settings.password_confirmation_required'));
        $this->assertSame(route('settings.index', ['section' => 'data']), session('url.intended'));
    }

    public function test_restricted_settings_has_no_privileged_navigation_and_cannot_prepare_owner_export(): void
    {
        $user = $this->member(['settings.company.view']);
        Livewire::actingAs($user)->test(SettingsIndex::class)
            ->assertSee(route('profile'))
            ->assertDontSee(route('warehouses.index'))
            ->assertDontSee(route('settings.taxes'))
            ->assertDontSee('id="company-data-title"', false)
            ->assertDontSee(route('settings.company-data.download'))
            ->call('prepareCompanyDataDownload')->assertForbidden();
    }

    public function test_personal_profile_remains_accessible_to_sales_warehouse_and_cashier_without_settings_permission(): void
    {
        foreach (['Sales', 'Warehouse', 'Cashier'] as $role) {
            $user = $this->member([], $role);
            $this->actingAs($user)->get(route('profile'))->assertOk();
            $this->actingAs($user)->get(route('settings.index'))->assertForbidden();
        }
    }
}

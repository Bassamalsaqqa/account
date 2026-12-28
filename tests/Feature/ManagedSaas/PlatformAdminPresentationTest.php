<?php

declare(strict_types=1);

namespace Tests\Feature\ManagedSaas;

use App\Actions\Company\CreateCompanyAction;
use App\Application\Platform\PlatformAccess;
use App\Application\Platform\PlatformSessionProof;
use App\Models\Company;
use App\Models\PlatformAuditEvent;
use App\Models\PlatformOperatorGrant;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ReviewsSupportOwner;
use Tests\TestCase;

final class PlatformAdminPresentationTest extends TestCase
{
    use RefreshDatabase;
    use ReviewsSupportOwner;

    private User $operator;

    private User $owner;

    private Company $company;

    private PlatformOperatorGrant $grant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Synthetic Test Owner']);
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة الاختبار التجريبية',
            'name_en' => 'Synthetic Test Company',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->clear();

        $this->operator = User::factory()->create(['name' => 'Synthetic Test Operator']);
        $this->grant = new PlatformOperatorGrant;
        $this->grant->forceFill([
            'user_id' => $this->operator->id,
            'active' => true,
            'permissions' => PlatformAccess::PERMISSIONS,
            'revision' => 1,
        ])->save();

        // Durable login as operator with password proof
        $this->post('/login', [
            'email' => $this->operator->email,
            'password' => 'password',
        ])->assertRedirect();
    }

    public function test_platform_layout_renders_sidebar_header_and_mobile_drawer_in_arabic_and_english(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])
                ->get(route('platform.index'))
                ->assertOk();

            // Shell & Sidebar Navigation
            $response->assertSee(__('platform.title'));
            $response->assertSee(__('platform.nav_core'));
            $response->assertSee(__('platform.nav_governance'));
            $response->assertDontSee(__('platform.nav_future'));
            $response->assertDontSee(__('platform.nav_system_health'));
            $response->assertDontSee(__('platform.nav_global_policies'));
            $response->assertDontSee(__('platform.coming_soon'));
            $response->assertSee(__('platform.operator_badge'));
            $response->assertSee(__('platform.tenant_portal'));
            $response->assertSee('id="platform-sidebar"', false);

            // Accessible Mobile Drawer Dialog
            $response->assertSee('id="platform-mobile-drawer"', false);
            $response->assertSee('id="platform-drawer-open"', false);
            $response->assertSee('id="platform-drawer-close"', false);
            $response->assertSee(__('platform.open_menu'));
            $response->assertSee(__('platform.close_menu'));

            // Context Header Breadcrumb
            $response->assertSee('aria-label="'.__('platform.breadcrumb_label').'"', false);
            $response->assertSee('aria-controls="platform-mobile-drawer"', false);
            $response->assertSee('aria-expanded="false"', false);
            $response->assertSee(__('platform.breadcrumb_platform'));
        }
    }

    public function test_operator_can_sign_out_next_to_profile_in_both_navigation_menus_without_company_access(): void
    {
        $this->grant->forceFill(['permissions' => ['support.bug_reports.view']])->save();
        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get(route('platform.bug-reports.index'))->assertOk();
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            foreach (['#platform-sidebar', '#platform-mobile-drawer'] as $menu) {
                $form = $page->querySelector($menu.' a[href="'.route('profile').'"] + form[method="POST"][action="'.route('logout').'"]');
                $this->assertNotNull($form);
                $this->assertSame(csrf_token(), $form->querySelector('input[type="hidden"][name="_token"]')?->getAttribute('value'));
                $this->assertSame(__('app.logout', [], $locale), trim($form->querySelector('button[type="submit"]')->textContent));
            }
        }

        $this->post(route('logout'))->assertRedirect()->assertSessionMissing(PlatformSessionProof::KEY);
        $this->assertGuest();
        $this->get(route('platform.bug-reports.index'))->assertRedirect(route('login'));
    }

    public function test_platform_directory_renders_summary_counts_and_company_rows(): void
    {
        // Add an inactive company to verify counts
        $inactiveCompany = Company::create([
            'public_id' => 'cmp_inactive_test_9999',
            'name_ar' => 'شركة غير نشطة',
            'name_en' => 'Inactive Company',
            'status' => 'inactive',
            'base_currency_code' => 'USD',
            'default_locale' => 'en',
            'timezone' => 'Asia/Hebron',
        ]);

        $response = $this->get(route('platform.index'))->assertOk();

        // Platform-wide totals stay available alongside the directory.
        $response->assertSee(__('platform.summary_companies'));
        $response->assertSee(__('platform.summary_active'));
        $response->assertSee(__('platform.summary_inactive'));
        $response->assertSee(__('platform.summary_health_unmeasured'));

        // Company Rows
        $response->assertSee($this->company->public_id);
        $response->assertSee($inactiveCompany->public_id);
        $response->assertSee(route('platform.companies.show', $this->company->public_id));
        $response->assertSee(route('platform.companies.show', $inactiveCompany->public_id));
        $response->assertSee(__('platform.view'));
    }

    public function test_directory_prioritizes_search_and_opens_each_company_once_in_both_languages(): void
    {
        $other = Company::factory()->create(['name_en' => 'Separate Company', 'name_ar' => 'شركة أخرى']);
        foreach ([['ar', 'الاختبار'], ['en', 'Synthetic'], ['en', $this->company->public_id]] as [$locale, $query]) {
            $response = $this->withSession(['locale' => $locale])
                ->get(route('platform.index', ['q' => $query]))
                ->assertOk()
                ->assertSeeInOrder(['id="platform-search"', __('platform.summary_companies'), $this->company->public_id], false)
                ->assertDontSee($other->public_id)
                ->assertDontSee(route('platform.support.start', $this->company->public_id));
            $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $input = $document->querySelector('main form[role="search"][method="GET"] input[type="search"][name="q"]');
            $this->assertSame($query, $input?->getAttribute('value'));
            $links = $document->querySelectorAll('main a[href^="'.route('platform.companies.show', $this->company->public_id).'"]');
            $this->assertCount(1, $links);
            $this->assertNotNull($document->querySelector('main details:not([open]) summary'));
            $this->assertSame(__('platform.clear_search'), trim($document->querySelector('main a[href="'.route('platform.index').'"]')->textContent));
            $this->get($links->item(0)->getAttribute('href'))->assertOk()
                ->assertSee(route('platform.index', ['q' => $query]).'#company-'.$this->company->public_id);
        }

        $this->get(route('platform.index', ['q' => 'no-such-company-4927']))->assertOk()
            ->assertSeeText(__('platform.empty'))->assertSeeText(__('platform.clear_search'))
            ->assertDontSee($this->company->public_id);
    }

    public function test_company_read_and_legacy_support_grants_do_not_offer_sensitive_actions(): void
    {
        $this->grant->forceFill(['permissions' => ['company.read', 'company.support']])->save();
        $this->get(route('platform.index'))->assertOk()
            ->assertDontSee(route('platform.companies.create'))
            ->assertDontSee(__('subscriptions.summary_title'))
            ->assertDontSee(route('platform.audit'));
        $this->get(route('platform.companies.show', $this->company->public_id))->assertOk()
            ->assertSeeText(__('platform.members'))
            ->assertDontSee(route('platform.companies.subscription.show', $this->company->public_id))
            ->assertDontSee(route('platform.support.start', $this->company->public_id))
            ->assertDontSee('name="owner_review"', false)
            ->assertDontSee('name="current_password"', false)
            ->assertDontSee($this->owner->email);
    }

    public function test_support_requires_a_deliberate_choice_and_reopens_on_error_without_echoing_password(): void
    {
        $companyUrl = route('platform.companies.show', $this->company->public_id);
        $supportUrl = route('platform.support.start', $this->company->public_id);
        $reason = 'Synthetic login investigation';
        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($companyUrl)->assertOk()
                ->assertSeeTextInOrder([__('subscriptions.manage'), __('support.title'), __('support.help'), __('support.start')]);
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $form = $page->querySelector('main details:not([open]) form[method="POST"][action="'.$supportUrl.'"]');
            $this->assertNotNull($form);
            $this->assertStringContainsString($this->company->public_id, $form->textContent);
            $this->assertStringContainsString($this->owner->name, $form->textContent);
            $this->assertNotNull($form->querySelector('input[name="current_password"][type="password"][required]'));

            $this->from($companyUrl)->post($supportUrl, [
                'owner_review' => $form->querySelector('input[name="owner_review"]')?->getAttribute('value'),
                'reason' => $reason, 'current_password' => 'Incorrect-secret-42',
            ])->assertSessionHasErrors('current_password');
            $retry = $this->get($companyUrl)->assertOk()->assertDontSee('Incorrect-secret-42');
            $page = HTMLDocument::createFromString($retry->getContent(), LIBXML_NOERROR, 'UTF-8');
            $this->assertSame($reason, $page->querySelector('details[open] input[name="reason"]')?->getAttribute('value'));
            $this->assertNotNull($page->querySelector('details[open] input[name="current_password"][aria-invalid="true"]'));
        }
        $this->assertDatabaseMissing('platform_audit_events', ['event_key' => 'support.started']);
    }

    public function test_inactive_company_does_not_offer_owner_access_even_with_an_active_owner(): void
    {
        $this->company->forceFill(['status' => 'inactive'])->save();
        $this->get(route('platform.companies.show', $this->company->public_id))->assertOk()
            ->assertSeeText(__('support.inactive'))
            ->assertDontSee(route('platform.support.start', $this->company->public_id));
    }

    public function test_platform_company_show_renders_company_owner_and_impersonation_form(): void
    {
        $response = $this->get(route('platform.companies.show', $this->company->public_id))->assertOk();

        // Identity & Breadcrumbs
        $response->assertSee($this->company->name_ar);
        $response->assertSee($this->company->public_id);
        $response->assertSee(__('platform.back'));

        // Active Owner resolution in Impersonation Card
        $response->assertSee(__('platform.impersonate_target'));
        $response->assertSee(__('platform.impersonate_owner_available'));
        $response->assertSee('Synthetic Test Owner');

        // Impersonation Form
        $response->assertSee(__('support.title'));
        $response->assertSee(route('platform.support.start', $this->company->public_id));
        $response->assertSee('name="reason"', false);
        $response->assertSee('name="current_password"', false);
        $response->assertSee(__('support.start'));

        // No read-only claims in presentation
        $response->assertDontSee('This is a read-only support session');
        $response->assertDontSee('Support view is read-only');
    }

    public function test_platform_company_show_handles_missing_owner_honestly(): void
    {
        // Company without any active owner
        $companyWithoutOwner = Company::create([
            'public_id' => 'cmp_no_owner_test_1111',
            'name_ar' => 'منشأة بدون مالك',
            'name_en' => 'Company Without Owner',
            'status' => 'active',
            'base_currency_code' => 'ILS',
            'default_locale' => 'ar',
            'timezone' => 'Asia/Hebron',
        ]);

        $response = $this->get(route('platform.companies.show', $companyWithoutOwner->public_id))->assertOk();

        // Unambiguous and honest unavailable notice
        $response->assertSee(__('platform.impersonate_owner_missing'));
        $response->assertSee(__('support.owner_unavailable'));

        // Start button must NOT be rendered when owner is unavailable
        $response->assertDontSee(route('platform.support.start', $companyWithoutOwner->public_id));
    }

    public function test_platform_company_create_renders_two_step_review_and_preserves_request_key(): void
    {
        $response = $this->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->get(route('platform.companies.create'))
            ->assertOk();

        $response->assertSee(__('platform.create'));
        $response->assertSee(route('platform.companies.store'));
        $response->assertSee('name="request_key"', false);
        $response->assertSee('name="name_ar"', false);
        $response->assertSee('name="name_en"', false);
        $response->assertSee('name="base_currency_code"', false);
        $response->assertSee('name="owner_name"', false);
        $response->assertSee('name="owner_email"', false);
        $response->assertSee('name="password"', false);
        $response->assertSee('name="password_confirmation"', false);

        // Alpine.js two-step review elements
        $response->assertSee('x-show="review"', false);
        $response->assertSee(__('platform.review'));
        $response->assertSee(__('platform.confirm'));
    }

    public function test_provisioning_retains_safe_input_and_links_selection_errors_before_review(): void
    {
        $url = route('platform.companies.create');
        $key = (string) Str::uuid();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->from($url)->post(route('platform.companies.store'), [
                'request_key' => $key, 'name_ar' => 'شركة جديدة', 'name_en' => 'New company',
                'base_currency_code' => 'EUR', 'default_locale' => 'en', 'timezone' => 'Asia/Gaza',
                'owner_name' => 'New Owner', 'owner_email' => 'new-owner@example.test',
                'password' => 'Sensitive-test-123', 'password_confirmation' => 'Sensitive-test-123',
            ])->assertSessionHasErrors('base_currency_code');
        $response = $this->get($url)->assertOk()
            ->assertSeeTextInOrder([__('platform.name_ar'), __('platform.owner_email'), __('platform.review'), __('platform.create_help'), __('platform.confirm')])
            ->assertDontSee('Sensitive-test-123');
        $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
        $form = $page->querySelector('form[action="'.route('platform.companies.store').'"]');
        $this->assertNotNull($form);
        $this->assertNotNull($form->querySelector('section[x-show="review"] template[x-if="review"]'));
        $this->assertNull($form->querySelector('button[type="submit"]'));
        $this->assertSame($key, $form->querySelector('input[name="request_key"]')?->getAttribute('value'));
        $this->assertSame('new-owner@example.test', $form->querySelector('input[name="owner_email"]')?->getAttribute('value'));
        $this->assertNotNull($form->querySelector('select[name="default_locale"] option[value="en"][selected]'));
        $this->assertNotNull($form->querySelector('select[aria-invalid="true"][aria-describedby="base_currency_code-error"]'));
        $this->assertNotNull($form->querySelector('#base_currency_code-error'));
        $this->assertCount(2, $form->querySelectorAll('input[type="password"][autocomplete="new-password"]'));
        $this->assertDatabaseCount('platform_provisioning_requests', 0);
    }

    public function test_platform_audit_renders_activity_table_and_preserves_event_keys(): void
    {
        // Record test audit event using forceFill with explicit created_at
        $event = new PlatformAuditEvent;
        $event->forceFill([
            'event_key' => 'company.provisioned',
            'actor_user_id' => $this->operator->id,
            'company_id' => $this->company->id,
            'metadata' => json_encode(['source' => 'synthetic_test']),
            'created_at' => now()->toDateTimeString(),
        ])->save();

        $response = $this->get(route('platform.audit'))->assertOk();

        $response->assertSee(__('platform.audit'));
        $response->assertSee('company.provisioned');
        $response->assertSee('#'.$this->operator->id);
        $response->assertSee('#'.$this->company->id);
    }

    public function test_platform_support_banner_renders_operational_impersonation_in_both_locales(): void
    {
        // Start impersonation
        $this->post(route('platform.support.start', $this->company->public_id), [
            'owner_review' => $this->reviewSupportOwner($this->company),
            'reason' => 'Synthetic troubleshooting authorization',
            'current_password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('platform.index'))->assertForbidden()
            ->assertSee('action="'.route('platform.support.end').'"', false)
            ->assertDontSee('action="'.route('logout').'"', false);

        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])
                ->get(route('products.index'))
                ->assertOk();

            // Impersonation banner region
            $response->assertSee('role="region"', false);
            $response->assertSee(__('support.title'));
            $response->assertSeeTextInOrder([$this->company->public_id, 'Synthetic Test Operator', 'Synthetic Test Owner', __('support.until'), __('support.exit')]);
            $response->assertSee('Synthetic Test Operator');
            $response->assertSee('Synthetic Test Owner');
            $response->assertSee(route('platform.support.end'));

            // No false read-only claims in banner
            $response->assertDontSee('Read-only until');
            $response->assertDontSee('للقراءة فقط حتى');
        }
    }
}

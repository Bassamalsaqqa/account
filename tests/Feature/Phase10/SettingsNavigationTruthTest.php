<?php

declare(strict_types=1);

namespace Tests\Feature\Phase10;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\Catalogs\CatalogComposer;
use App\Livewire\Pages\Sales\Settings\DocumentSettingsForm;
use App\Livewire\Pages\SettingsIndex;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SettingsNavigationTruthTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Company $company;

    protected CompanyContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyRoleService::class)->ensurePermissionsExist();

        $this->context = app(CompanyContext::class);
        $this->owner = User::factory()->create([
            'name' => 'Owner User',
            'email' => 'owner@example.com',
            'locale' => 'ar',
        ]);

        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة التاجر التجريبية',
            'name_en' => 'Small Trader Demo Co.',
            'base_currency_code' => 'ILS',
            'default_locale' => 'ar',
            'timezone' => 'Asia/Hebron',
        ]);

        $this->context->setCompany($this->company, $this->owner);
    }

    public function test_editor_pages_keep_sidebar_and_mobile_departures_as_full_navigation(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            foreach (['settings.sequences', 'settings.purchases', 'catalogs.index', 'products.index'] as $route) {
                $response = $this->actingAs($this->owner)->get(route($route));
                $response->assertOk();
                $document = new \DOMDocument;
                $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new \DOMXPath($document);
                foreach (['//aside[@id="app-sidebar"]//a[@href]', '//nav[contains(@class, "mobile-bottom-nav")]//a[@href]'] as $query) {
                    $links = $xpath->query($query);
                    $this->assertNotFalse($links);
                    $this->assertGreaterThan(0, $links->length, $route.' '.$locale);
                    foreach ($links as $link) {
                        $this->assertInstanceOf(\DOMElement::class, $link);
                        $this->assertFalse($link->hasAttribute('wire:navigate'), $route.' '.$locale);
                    }
                }
            }
        }
    }

    public function test_compact_header_keeps_the_active_company_and_account_identifiable_in_both_languages(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale, 'name' => 'Ayah & Noor '.str_repeat('Merchant ', 8).'Sales']);
            app()->setLocale($locale);
            $response = $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();
            $response->assertSeeInOrder([
                'x-data="accountingQuickAdd"',
                '@focusin.outside="close(false)"',
                'x-data="accountingUserMenu"',
                '@focusin.outside="close(false)"',
                'id="account-options" x-show="openUserMenu" :inert="!openUserMenu"',
            ], false);
            $document = new \DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $trigger = $xpath->query('//header//button[@x-ref="userMenuTrigger"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $trigger);
            $this->assertTrue(Lang::hasForLocale('app.account_menu', $locale));
            $this->assertSame(__('app.account_menu', ['name' => $this->owner->name]), $trigger->getAttribute('aria-label'));
            $this->assertSame('account-options', $trigger->getAttribute('aria-controls'));
            $this->assertSame(1, $xpath->query('//header//*[@id="account-options"]//a[@href="'.route('profile').'"]')->length);
            $company = $xpath->query('//header//a[@href="'.route('dashboard').'"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $company);
            $this->assertSame(__('auth.current_company'), $xpath->evaluate('normalize-space(./span[@class="sr-only"])', $company));
            $this->assertSame($this->company->displayName(), $xpath->evaluate('normalize-space(./bdi[1])', $company));
            $this->assertSame($this->company->displayName(), $company->getAttribute('title'));
        }
    }

    public function test_quick_actions_only_offer_authorized_destinations(): void
    {
        $cases = [
            [$this->owner, ['invoices.create', 'purchases.create', 'payments.create', 'vendor-payments.create', 'expenses.create']],
            [$this->createMemberWithPermissions(['money.receipt.create']), ['payments.create']],
            [$this->createMemberWithPermissions(['money.vendor_payment.create']), []],
            [$this->createMemberWithPermissions(['purchasing.cost.view', 'money.vendor_payment.create']), ['vendor-payments.create']],
            [$this->createMemberWithPermissions(['money.expense.manage']), ['expenses.create']],
            [$this->createMemberWithPermissions([]), []],
        ];
        foreach ($cases as [$actor, $expected]) {
            $this->context->setCompany($this->company, $actor);
            $response = $this->actingAs($actor)->get(route('dashboard'))->assertOk();
            $document = HTMLDocument::createFromString($response->getContent(), \Dom\HTML_NO_DEFAULT_NS | LIBXML_NOERROR);
            $xpath = new XPath($document);
            $menu = '//header//details[contains(@class, "app-quick-add")]';
            $this->assertSame($expected === [] ? 0 : 1, $xpath->query($menu)->length);
            $hrefs = [];
            foreach ($xpath->query($menu.'//a') as $link) {
                $hrefs[] = $link->getAttribute('href');
            }
            $this->assertSame(array_map(fn (string $name) => route($name), $expected), $hrefs);
        }
    }

    public function test_sidebar_only_offers_openable_destinations_and_skips_empty_groups(): void
    {
        $cases = [
            'warehouse' => [
                ['inventory.stock.view', 'inventory.product.manage', 'reports.inventory.view'],
                ['dashboard', 'reports.index', 'products.index', 'brands.index', 'inventory.overview', 'inventory.expiry'],
            ],
            'receipts' => [
                ['sales.invoice.view', 'customers.view', 'money.receipt.view', 'money.check.view'],
                ['dashboard', 'invoices.index', 'payments.index', 'customers.index', 'money.overview', 'money.checks.index'],
            ],
            'quotes' => [
                ['sales.quote.view', 'sales.return.view', 'settings.company.view'],
                ['dashboard', 'quotations.index', 'returns.index', 'settings.index'],
            ],
            'purchases without cost' => [
                ['purchasing.purchase.view', 'purchasing.purchase.create', 'vendors.view'],
                ['dashboard', 'purchases.index', 'purchase-returns.index', 'vendors.index'],
            ],
            'transfers' => [
                ['money.transfer.view'],
                ['dashboard', 'money.overview'],
            ],
            'profile only' => [[], ['dashboard']],
        ];

        foreach ($cases as $label => [$permissions, $routes]) {
            $member = $this->createMemberWithPermissions($permissions);
            $this->context->setCompany($this->company, $member);
            $response = $this->actingAs($member)->get(route('dashboard'))->assertOk();
            // HTML4 parsing treats the arrow in Alpine's @click handler as the end of the tag.
            $document = HTMLDocument::createFromString($response->getContent(), \Dom\HTML_NO_DEFAULT_NS | LIBXML_NOERROR);
            $xpath = new XPath($document);
            $links = [];
            foreach ($xpath->query('//aside[@id="app-sidebar"]//a[@href]') as $link) {
                $this->assertInstanceOf(Element::class, $link);
                $links[] = $link->getAttribute('href');
            }
            $this->assertEqualsCanonicalizing(array_map(fn ($route) => route($route), $routes), $links, $label);
            $this->assertSame(0, $xpath->query('//*[starts-with(@id, "sidebar-group-") and not(.//a[@href])]')->length, $label);
            $this->assertSame(0, $xpath->query('//a[@href="'.route('purchases.create').'"]')->length, $label);
            $mobileNav = '//nav[contains(@class, "mobile-bottom-nav")]';
            $this->assertSame(1, $xpath->query($mobileNav.'/button[@aria-controls="app-sidebar"]')->length, $label);
            $this->assertSame(2, $xpath->query($mobileNav.'/button')->length, $label.' scan or search, plus menu');
            foreach (['products.index', 'money.overview', 'invoices.index'] as $route) {
                $mobileLinks = $xpath->query($mobileNav.'//a[@href="'.route($route).'"]');
                $this->assertSame((int) in_array($route, $routes, true), $mobileLinks->length, $label.' '.$route);
            }
        }
    }

    /** @param list<string> $permissions */
    protected function createMemberWithPermissions(array $permissions, string $roleName = 'CustomRole'): User
    {
        $user = User::factory()->create([
            'last_active_company_id' => $this->company->id,
            'locale' => 'ar',
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $role = Role::firstOrCreate([
            'name' => $roleName.'_'.uniqid(),
            'guard_name' => 'web',
            'company_id' => $this->company->id,
        ]);

        if (! empty($permissions)) {
            $role->givePermissionTo($permissions);
        }

        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    protected function createViewer(): User
    {
        $user = User::factory()->create([
            'last_active_company_id' => $this->company->id,
            'locale' => 'ar',
        ]);

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'status' => 'active',
            'is_owner' => false,
            'joined_at' => now(),
        ]);

        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $role = Role::where('company_id', $this->company->id)->where('name', 'Viewer')->first();
        if ($role !== null) {
            $user->assignRole($role);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_owner_sees_active_print_and_sharing_navigation_links(): void
    {
        $response = $this->actingAs($this->owner)->get(route('settings.index'));

        $response->assertOk();
        $response->assertSee(route('settings.index', ['section' => 'documents']));
        $response->assertSee(route('settings.index', ['section' => 'data']));
        $response->assertSee(route('catalogs.index'));
        $response->assertSee(__('documents.title'));
        $response->assertSee(__('catalogs.catalogs'));
        $response->assertSee(__('settings.group_business'));
        $response->assertSee(__('settings.group_documents_printing'));
        $response->assertSee(__('settings.group_integrations_data'));

        Livewire::actingAs($this->owner)
            ->test(SettingsIndex::class)
            ->assertSeeHtml(route('settings.index', ['section' => 'documents']))
            ->assertSeeHtml(route('settings.index', ['section' => 'data']))
            ->assertDontSeeHtml(route('catalogs.index'));
    }

    public function test_bilingual_task_menus_preserve_destinations_and_open_the_members_alias_under_team_access(): void
    {
        $section = static fn (string $name): string => route('settings.index', ['section' => $name]);
        $groups = [
            'group_business' => [$section('identity'), $section('localization'), $section('currencies')],
            'group_team_access' => [$section('users'), $section('roles'), $section('security')],
            'group_documents_printing' => [route('settings.sequences'), $section('documents')],
            'group_inventory_setup' => [route('warehouses.index'), route('units.index'), route('categories.index'), route('brands.index')],
            'group_sales_purchasing' => [route('settings.taxes'), route('settings.purchases')],
            'group_money' => [route('settings.money-accounts'), route('expenses.categories')],
            'group_integrations_data' => [$section('ai'), $section('audit'), $section('data')],
            'group_personal' => [route('profile')],
        ];

        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $direction) {
            $page = $this->actingAs($this->owner)->withSession(['locale' => $locale])
                ->get($section('members'))->assertOk();
            $html = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR, 'UTF-8');
            $this->assertSame($direction, $html->documentElement->getAttribute('dir'));
            $this->assertSame(__('settings.card_users_title', [], $locale), $html->querySelector('#settings-content')->getAttribute('aria-label'));
            $this->assertNotNull($html->querySelector('a[href="#settings-content"]'));
            $this->assertNotNull($html->querySelector('#settings-content a[href="#settings-navigation"]'));
            $this->assertStringContainsString(__('settings.sections', [], $locale), $html->querySelector('[data-settings-menu] > summary')->textContent);

            $menus = $html->querySelectorAll('#settings-navigation nav');
            $this->assertCount(2, $menus);
            foreach ($menus as $menu) {
                $this->assertCount(1, $menu->querySelectorAll('a[aria-current="page"]'));
                $active = $menu->querySelector('details[open] a[aria-current="page"]');
                $this->assertSame($section('users'), $active->getAttribute('href'));
                $this->assertSame(__('settings.card_users_title', [], $locale), trim($active->textContent));

                $tasks = $menu->querySelectorAll('details');
                $this->assertCount(count($groups), $tasks);
                foreach (array_keys($groups) as $index => $key) {
                    $task = $tasks->item($index);
                    $this->assertStringContainsString(__('settings.'.$key, [], $locale), $task->querySelector('summary')->textContent);
                    $links = [];
                    foreach ($task->querySelectorAll('a') as $link) {
                        $links[] = $link->getAttribute('href');
                    }
                    $this->assertSame($groups[$key], $links);
                }
            }
        }
    }

    public function test_standalone_settings_do_not_offer_a_forbidden_company_return_or_section_preview(): void
    {
        $member = $this->createMemberWithPermissions(['settings.taxes.manage', 'settings.users.view', 'audit.events.view']);
        $this->context->setCompany($this->company, $member);
        $this->actingAs($member)->get(route('settings.index'))->assertForbidden();

        foreach (['profile', 'settings.taxes'] as $route) {
            $response = $this->get(route($route))->assertOk()
                ->assertDontSee('href="'.route('settings.index').'"', false)
                ->assertDontSee('href="'.route('settings.index').'?', false);
            $html = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $menu = $html->querySelector('[data-settings-menu] nav');
            $this->assertCount(2, $menu->querySelectorAll('a'));
            $this->assertSame(route($route), $menu->querySelector('[aria-current="page"]')->getAttribute('href'));
            $this->assertStringNotContainsString(__('settings.card_users_title'), $menu->textContent);
            $this->assertStringNotContainsString(__('settings.card_audit_title'), $menu->textContent);
        }
    }

    public function test_profile_validation_keeps_the_current_section_and_input_until_a_successful_retry(): void
    {
        $profile = Livewire::actingAs($this->owner)->test(SettingsIndex::class)
            ->assertSee(__('settings.plan_help'))
            ->assertDontSee(__('settings.plan_name'))
            ->assertDontSee(__('settings.manage_subscription'))
            ->call('saveIdentity')
            ->assertHasNoErrors()
            ->assertSeeText(__('settings.identity_saved_success'));

        $profile->set('name_en', 'New shop name')
            ->set('email', 'invalid')
            ->call('saveIdentity')
            ->assertHasErrors(['email' => 'email'])
            ->assertSet('activeSection', 'identity')
            ->assertSet('name_en', 'New shop name')
            ->assertSet('email', 'invalid')
            ->assertSeeHtml('aria-describedby="company-email-error"')
            ->assertDontSeeText(__('settings.identity_saved_success'));
        $this->assertSame('Small Trader Demo Co.', $this->company->fresh()->name_en);

        $profile->set('email', 'shop@example.com')
            ->call('saveIdentity')
            ->assertHasNoErrors()
            ->assertDontSeeHtml('id="company-email-error"')
            ->assertSeeText(__('settings.identity_saved_success'));
        $this->assertSame('New shop name', $this->company->fresh()->name_en);
    }

    public function test_settings_shortcuts_keep_their_destination_and_other_query_parameters(): void
    {
        $this->actingAs($this->owner);

        foreach (['documents', 'ai'] as $section) {
            foreach (['identity', ['identity']] as $conflict) {
                $this->get(route('settings.'.$section, ['section' => $conflict, 'from' => 'qa']))
                    ->assertStatus(301)
                    ->assertRedirect(route('settings.index', ['section' => $section, 'from' => 'qa']));
            }
        }
    }

    public function test_owner_can_navigate_to_document_settings_and_catalogs(): void
    {
        $docResponse = $this->actingAs($this->owner)->get(route('settings.documents'));
        $docResponse->assertRedirect(route('settings.index', ['section' => 'documents']));

        $canonicalResponse = $this->actingAs($this->owner)->get(route('settings.index', ['section' => 'documents']));
        $canonicalResponse->assertOk();

        Livewire::actingAs($this->owner)
            ->test(DocumentSettingsForm::class)
            ->assertOk();

        $catalogResponse = $this->actingAs($this->owner)->get(route('catalogs.index'));
        $catalogResponse->assertOk();

        Livewire::actingAs($this->owner)
            ->test(CatalogComposer::class)
            ->assertOk();
    }

    public function test_viewer_sees_restricted_cards_and_cannot_access_routes(): void
    {
        $viewer = $this->createViewer();
        $this->context->setCompany($this->company, $viewer);

        $response = $this->actingAs($viewer)->get(route('settings.index'));

        $response->assertOk();
        $response->assertDontSee(route('settings.index', ['section' => 'documents']));
        $response->assertDontSee(route('catalogs.index'));

        $this->actingAs($viewer)->get(route('settings.documents'))->assertForbidden();
        $this->actingAs($viewer)->get(route('catalogs.index'))->assertForbidden();

        Livewire::actingAs($viewer)
            ->test(DocumentSettingsForm::class)
            ->assertForbidden();

        Livewire::actingAs($viewer)
            ->test(CatalogComposer::class)
            ->assertForbidden();
    }

    public function test_user_with_delegated_document_permissions_can_access_print_card(): void
    {
        $docAdmin = $this->createMemberWithPermissions([
            'settings.company.view',
            'settings.documents.manage',
        ]);
        $this->context->setCompany($this->company, $docAdmin);

        $response = $this->actingAs($docAdmin)->get(route('settings.index'));

        $response->assertOk();
        $response->assertSee(route('settings.index', ['section' => 'documents']));
        $response->assertDontSee(route('catalogs.index'));

        $this->actingAs($docAdmin)->get(route('settings.documents'))->assertRedirect(route('settings.index', ['section' => 'documents']));
        $this->actingAs($docAdmin)->get(route('settings.index', ['section' => 'documents']))->assertOk();
        $this->actingAs($docAdmin)->get(route('catalogs.index'))->assertForbidden();
    }

    public function test_user_with_delegated_catalog_permissions_can_access_share_card(): void
    {
        $catalogManager = $this->createMemberWithPermissions([
            'settings.company.view',
            'catalogs.view',
            'inventory.stock.view',
        ]);
        $this->context->setCompany($this->company, $catalogManager);

        $response = $this->actingAs($catalogManager)->get(route('settings.index'));

        $response->assertOk();
        $response->assertSee(route('catalogs.index'));
        $response->assertDontSee(route('settings.index', ['section' => 'documents']));

        Livewire::actingAs($catalogManager)
            ->test(SettingsIndex::class)
            ->assertDontSeeHtml(route('catalogs.index'));

        $this->actingAs($catalogManager)->get(route('catalogs.index'))->assertOk();
        $this->actingAs($catalogManager)->get(route('settings.documents'))->assertForbidden();
    }

    public function test_user_with_only_manage_without_company_view_is_restricted(): void
    {
        $manageOnlyUser = $this->createMemberWithPermissions([
            'settings.documents.manage',
        ]);
        $this->context->setCompany($this->company, $manageOnlyUser);

        // Without settings.company.view, access to settings.index is forbidden by CompanyPolicy
        $this->actingAs($manageOnlyUser)->get(route('settings.index'))->assertForbidden();

        // And direct access to settings.documents is also forbidden
        $this->actingAs($manageOnlyUser)->get(route('settings.documents'))->assertForbidden();
    }

    public function test_catalog_reader_without_product_selection_authority_has_no_dead_navigation_link(): void
    {
        $reader = $this->createMemberWithPermissions(['settings.company.view', 'catalogs.view']);
        $this->context->setCompany($this->company, $reader);

        $this->actingAs($reader)->get(route('settings.index'))->assertOk()->assertDontSee(route('catalogs.index'));
        $this->actingAs($reader)->get(route('catalogs.index'))->assertForbidden();
    }

    public function test_product_manager_catalog_reader_can_use_the_existing_selection_policy_alternative(): void
    {
        $reader = $this->createMemberWithPermissions(['settings.company.view', 'catalogs.view', 'inventory.product.manage']);
        $this->context->setCompany($this->company, $reader);

        $this->actingAs($reader)->get(route('settings.index'))->assertOk()->assertSee(route('catalogs.index'));
        $this->actingAs($reader)->get(route('catalogs.index'))->assertOk();
    }

    public function test_bilingual_navigation_copy_truth_in_arabic_and_english(): void
    {
        // Arabic locale
        app()->setLocale('ar');
        session(['locale' => 'ar']);
        $arResponse = $this->actingAs($this->owner)->get(route('settings.index'));
        $arResponse->assertOk();
        $arResponse->assertSee(__('documents.title', [], 'ar'));
        $arResponse->assertSee(__('catalogs.catalogs', [], 'ar'));
        $arResponse->assertSee(__('settings.group_business', [], 'ar'));
        $arResponse->assertSee(__('settings.identity_name_en', [], 'ar'));
        $arResponse->assertDontSee('Company Name (English)');

        // English locale
        app()->setLocale('en');
        session(['locale' => 'en']);
        $enResponse = $this->actingAs($this->owner)->get(route('settings.index'));
        $enResponse->assertOk();
        $enResponse->assertSee(__('documents.title', [], 'en'));
        $enResponse->assertSee(__('catalogs.catalogs', [], 'en'));
        $enResponse->assertSee(__('settings.group_business', [], 'en'));
        $enResponse->assertSee(__('settings.identity_name_ar', [], 'en'));
        $enResponse->assertDontSee('الاسم التجاري (عربي)');
    }

    public function test_security_section_has_no_duplicate_ai_switch_and_ai_section_has_single_control(): void
    {
        $securityResponse = $this->actingAs($this->owner)
            ->get(route('settings.index', ['section' => 'security']));
        $securityResponse->assertOk();
        $securityResponse->assertDontSee('id="company-ai-control"', false);

        $aiResponse = $this->actingAs($this->owner)
            ->get(route('settings.index', ['section' => 'ai']));
        $aiResponse->assertOk();
        $this->assertSame(1, substr_count($aiResponse->getContent(), 'id="company-ai-control"'));
        $aiResponse->assertSee(__('settings.card_ai_title'));
    }

    public function test_data_export_section_requires_owner_and_renders_download_form(): void
    {
        $unconfirmedOwnerResponse = $this->actingAs($this->owner)
            ->get(route('settings.index', ['section' => 'data']));
        $unconfirmedOwnerResponse->assertOk();
        $unconfirmedOwnerResponse->assertSee('id="company-data-title"', false);
        $unconfirmedOwnerResponse->assertSee('wire:click="prepareCompanyDataDownload"', false);

        $confirmedOwnerResponse = $this->actingAs($this->owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('settings.index', ['section' => 'data']));
        $confirmedOwnerResponse->assertOk();
        $confirmedOwnerResponse->assertSee('id="company-data-title"', false);
        $confirmedOwnerResponse->assertSee(route('settings.company-data.download'));

        $manager = $this->createMemberWithPermissions(['settings.company.view', 'settings.company.manage']);
        $this->context->setCompany($this->company, $manager);

        $this->actingAs($manager)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertDontSee(route('settings.index', ['section' => 'data']));

        $this->actingAs($manager)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('settings.index', ['section' => 'data']))
            ->assertForbidden();
    }

    public function test_export_password_confirmation_returns_owner_to_data_section(): void
    {
        $this->actingAs($this->owner);
        session()->forget('auth.password_confirmed_at');
        Livewire::withQueryParams(['section' => 'data'])->test(SettingsIndex::class)
            ->call('prepareCompanyDataDownload')
            ->assertRedirect(route('password.confirm'));
        $this->assertSame(route('settings.index', ['section' => 'data']), session('url.intended'));
    }

    public function test_sidebar_active_highlights_for_catalogs_labels_and_money_routes(): void
    {
        $routes = [
            'catalogs.index' => route('catalogs.index'),
            'catalogs.create' => route('catalogs.index'),
            'labels.index' => route('labels.index'),
            'money.overview' => route('money.overview'),
            'money.checks.index' => route('money.checks.index'),
        ];

        foreach ($routes as $routeName => $expectedHref) {
            $html = $this->actingAs($this->owner)->get(route($routeName))->assertOk()->getContent();
            $this->assertMatchesRegularExpression(
                '/<a[^>]*href="'.preg_quote($expectedHref, '/').'"[^>]*bg-primary-50[^>]*>/s',
                $html,
                "Expected active highlight on sidebar link [{$expectedHref}] when visiting route [{$routeName}]."
            );
        }
    }
}

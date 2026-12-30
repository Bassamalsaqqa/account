<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Company\UpdateCompanyLocalizationAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\PartyEdits;
use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Models\User;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AssistantPartyEditsTest extends TestCase
{
    use RefreshDatabase;

    private AssistantIdentity $who;

    private PartyEdits $edits;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'المتجر الأول']);
        $this->who = $this->identity($company, $owner);
        $this->edits = app(PartyEdits::class);
    }

    private function identity(Company $company, User $user): AssistantIdentity
    {
        $this->actingAs($user);
        app(CompanyContext::class)->setCompany($company, $user);
        $request = Request::create('/api/assistant/v1/records/prepare', 'POST');
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        return AssistantIdentity::http($request);
    }

    public function test_only_the_corresponding_view_manage_and_assistant_grants_enable_edits(): void
    {
        foreach ([
            'customer.edit' => ['customers.view', 'customers.manage'],
            'vendor.edit' => ['vendors.view', 'vendors.manage'],
        ] as $action => [$view, $manage]) {
            $grants = [$view, $manage, 'ai.assistant.use'];
            self::assertSame([$action], $this->edits->available($this->who, $grants));
            foreach ($grants as $missing) {
                self::assertSame([], $this->edits->available($this->who, array_values(array_diff($grants, [$missing]))));
            }
            self::assertSame([$action], $this->edits->available($this->who, [$view], true));
            self::assertSame([], $this->edits->available($this->who, [$manage, 'ai.assistant.use'], true));
        }
    }

    public function test_a_current_scoped_grant_is_required_even_for_an_already_resolved_identity(): void
    {
        $company = $this->who->company;
        app(CustomerCatalogService::class)->save($company, $this->who->actor, [
            'name_ar' => 'أحمد', 'phone' => '0599000001', 'preferred_locale' => 'ar', 'default_currency_code' => 'ILS',
        ]);
        $clerk = User::factory()->create();
        $company->users()->attach($clerk->id, ['is_owner' => false, 'status' => 'active']);
        $who = $this->identity($company, $clerk);
        $clerk->givePermissionTo(['customers.view', 'customers.manage', 'ai.assistant.use']);
        $form = ['party' => 'أحمد', 'changes' => ['phone' => '0599000002']];
        self::assertSame('0599000002', $this->edits->prepare($who, 'customer.edit', $form)['terms']['after']['phone']);
        $clerk->revokePermissionTo('customers.manage');
        $this->expectException(AuthorizationException::class);
        $this->edits->prepare($who, 'customer.edit', $form);
    }

    public function test_support_view_context_denies_prepare_and_lifecycle(): void
    {
        $customer = app(CustomerCatalogService::class)->save($this->who->company, $this->who->actor, [
            'name_ar' => 'أحمد', 'phone' => '0599000001', 'preferred_locale' => 'ar',
        ]);
        $form = ['party' => 'أحمد', 'changes' => ['phone' => '0599000002']];
        $terms = $this->edits->prepare($this->who, 'customer.edit', $form)['terms'];
        $record = ['id' => $customer->public_id, 'number' => $customer->code];
        $details = [
            'company_id' => $this->who->company->id,
            'target_user_id' => $this->who->actor->id,
            'operator_id' => $this->who->actor->id,
            'access_mode' => 'owner',
            'expires_at' => now()->addMinutes(5)->timestamp,
            'grant_revision' => 1,
            'correlation_id' => 'test-corr',
        ];
        app(SupportViewContext::class)->activate($details);
        try {
            $this->edits->prepare($this->who, 'customer.edit', $form);
            self::fail('Support view prepared a party edit.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        } finally {
            app(SupportViewContext::class)->clear();
        }
        app(SupportViewContext::class)->activate($details);
        try {
            $this->edits->lifecycle($this->who, 'customer.edit', $terms, $record);
            self::fail('Support view loaded party edit lifecycle.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        } finally {
            app(SupportViewContext::class)->clear();
        }
    }

    public function test_normalize_enforces_closed_nonempty_fields_and_canonical_order(): void
    {
        $normalized = PartyEdits::normalize('customer.edit', [
            'changes' => [
                'preferred_locale' => 'en',
                'phone' => ' 00501 ',
                'name_en' => ' Rose Books ',
                'name_ar' => ' مكتبة ',
            ],
            'party' => '  C-01  ',
        ]);
        self::assertSame([
            'party' => 'C-01',
            'changes' => [
                'name_ar' => 'مكتبة',
                'name_en' => 'Rose Books',
                'phone' => '00501',
                'preferred_locale' => 'en',
            ],
        ], $normalized);
        self::assertSame(['name_ar', 'name_en', 'phone', 'preferred_locale'], array_keys($normalized['changes']));

        foreach ([
            ['action' => 'customer.create', 'form' => ['party' => 'A', 'changes' => ['phone' => '05']]],
            ['action' => 'vendor.update', 'form' => ['party' => 'A', 'changes' => ['phone' => '05']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A']],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['phone' => '05'], 'company_id' => 1]],
            ['action' => 'customer.edit', 'form' => ['party' => '', 'changes' => ['phone' => '05']]],
            ['action' => 'customer.edit', 'form' => ['party' => '   ', 'changes' => ['phone' => '05']]],
            ['action' => 'customer.edit', 'form' => ['party' => str_repeat('a', 201), 'changes' => ['phone' => '05']]],
            ['action' => 'customer.edit', 'form' => ['party' => "A\u{202e}", 'changes' => ['phone' => '05']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => []]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_ar']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_ar' => null]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_en' => null]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['phone' => null]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['preferred_locale' => null]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_ar' => '  ']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_en' => str_repeat('b', 201)]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['name_ar' => "X\0"]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['phone' => str_repeat('0', 65)]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['phone' => 501]]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['preferred_locale' => 'EN']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['preferred_locale' => ' ar ']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['preferred_locale' => 'fr']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['code' => 'C-02']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['address' => 'Main St']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['tax_number' => '123']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['currency' => 'USD']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['default_currency_code' => 'USD']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['credit_limit' => '0.00']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['status' => 'inactive']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['email' => 'a@b.test']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['whatsapp' => '0599']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['notes' => 'note']]],
            ['action' => 'customer.edit', 'form' => ['party' => 'A', 'changes' => ['company_id' => 1]]],
            ['action' => 'vendor.edit', 'form' => ['party' => 'V', 'changes' => ['country_code' => 'PS']]],
        ] as $case) {
            try {
                PartyEdits::normalize($case['action'], $case['form']);
                self::fail('Invalid party edit form was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_prepare_builds_exact_terms_without_mutating_or_exposing_sensitive_fields(): void
    {
        app()->setLocale('en');
        $company = $this->who->company;
        $owner = $this->who->actor;
        $customer = app(CustomerCatalogService::class)->save($company, $owner, [
            'name_ar' => 'مكتبة النور',
            'name_en' => 'Al Noor Books',
            'code' => 'ab-04',
            'phone' => '00501',
            'preferred_locale' => 'ar',
            'default_currency_code' => 'ILS',
            'credit_limit' => '750.50',
            'tax_number' => 'TAX-99',
        ]);
        $quote = $this->edits->prepare($this->who, 'customer.edit', [
            'party' => 'ab-04',
            'changes' => ['preferred_locale' => 'en', 'phone' => '00502'],
        ]);
        self::assertSame('customer.edit', $quote['action']);
        self::assertSame(['form', 'party', 'code', 'before', 'after', 'currency'], array_keys($quote['terms']));
        self::assertSame([
            'form' => [
                'party' => 'ab-04',
                'changes' => ['phone' => '00502', 'preferred_locale' => 'en'],
            ],
            'party' => [
                'id' => $customer->public_id,
                'label' => 'مكتبة النور',
            ],
            'code' => 'ab-04',
            'before' => [
                'name_ar' => 'مكتبة النور',
                'name_en' => 'Al Noor Books',
                'phone' => '00501',
                'preferred_locale' => 'ar',
            ],
            'after' => [
                'name_ar' => 'مكتبة النور',
                'name_en' => 'Al Noor Books',
                'phone' => '00502',
                'preferred_locale' => 'en',
            ],
            'currency' => 'ILS',
        ], $quote['terms']);
        self::assertSame(['phone' => '00502', 'preferred_locale' => 'en'], $quote['private']['changed']);
        self::assertStringNotContainsString('750.50', json_encode($quote, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('TAX-99', json_encode($quote, JSON_THROW_ON_ERROR));
        self::assertSame('00501', $customer->fresh()->phone);
        self::assertSame('ar', $customer->fresh()->preferred_locale);

        $englishOnly = app(VendorCatalogService::class)->save($company, $owner, [
            'name_en' => 'Delta Supply',
            'code' => null,
            'phone' => null,
            'preferred_locale' => null,
            'default_currency_code' => null,
        ]);
        $vendorQuote = $this->edits->prepare($this->who, 'vendor.edit', [
            'party' => 'Delta Supply',
            'changes' => ['phone' => '0599123456'],
        ]);
        self::assertSame(['id' => $englishOnly->public_id, 'label' => 'Delta Supply'], $vendorQuote['terms']['party']);
        self::assertNull($vendorQuote['terms']['code']);
        self::assertNull($vendorQuote['terms']['currency']);
        self::assertNull($vendorQuote['terms']['before']['preferred_locale']);
    }

    public function test_prepare_allows_non_ils_company_and_reports_uppercase_party_currency(): void
    {
        $owner = $this->who->actor;
        app(CompanyContext::class)->clear();
        $usdCompany = app(CreateCompanyAction::class)->execute($owner, [
            'name_ar' => 'متجر الدولار',
            'base_currency_code' => 'USD',
        ]);
        $usdWho = $this->identity($usdCompany, $owner);
        self::assertSame(
            ['customer.edit'],
            $this->edits->available($usdWho, ['customers.view', 'customers.manage', 'ai.assistant.use'])
        );
        $customer = app(CustomerCatalogService::class)->save($usdCompany, $owner, [
            'name_en' => 'USD Buyer',
            'default_currency_code' => 'USD',
        ]);
        DB::table('customers')->where('id', $customer->id)->update(['default_currency_code' => 'usd']);
        $quote = $this->edits->prepare($usdWho, 'customer.edit', [
            'party' => 'USD Buyer',
            'changes' => ['phone' => '0599888777'],
        ]);
        self::assertSame('USD', $quote['terms']['currency']);
        self::assertSame($customer->public_id, $quote['terms']['party']['id']);
    }

    public function test_prepare_rejects_noop_ambiguous_case_mismatched_inactive_deleted_and_business_name_selectors(): void
    {
        $company = $this->who->company;
        $owner = $this->who->actor;
        $customer = app(CustomerCatalogService::class)->save($company, $owner, [
            'name_ar' => 'سليم',
            'name_en' => 'Salim',
            'code' => 'C-10',
            'phone' => '0599000010',
            'preferred_locale' => 'ar',
        ]);
        $customer->update(['business_name_en' => 'Salim Trading']);
        $this->assertRejected('customer.edit', ['party' => 'سليم', 'changes' => ['phone' => '0599000010']]);
        $this->assertRejected('customer.edit', ['party' => 'سليم', 'changes' => ['name_ar' => 'سليم', 'preferred_locale' => 'ar']]);
        $this->assertRejected('customer.edit', ['party' => 'salim', 'changes' => ['phone' => '0599000099']]);
        $this->assertRejected('customer.edit', ['party' => 'Salim Trading', 'changes' => ['phone' => '0599000099']]);

        // Mixed noop + actual change is permitted, and private.changed includes only the changed field.
        $mixed = $this->edits->prepare($this->who, 'customer.edit', [
            'party' => 'سليم',
            'changes' => ['phone' => '0599000010', 'name_en' => 'Salim Co'],
        ]);
        self::assertSame(['name_en' => 'Salim Co'], $mixed['private']['changed']);

        // Ambiguous duplicate active name rejects.
        app(CustomerCatalogService::class)->save($company, $owner, ['name_en' => 'Salim', 'code' => 'C-11']);
        $this->assertRejected('customer.edit', ['party' => 'Salim', 'changes' => ['phone' => '0599000099']]);

        // Inactive and soft-deleted parties reject.
        $inactive = app(CustomerCatalogService::class)->save($company, $owner, ['name_en' => 'Sleeping', 'active' => false]);
        $this->assertRejected('customer.edit', ['party' => 'Sleeping', 'changes' => ['phone' => '0599000099']]);
        $inactive->delete();
        $this->assertRejected('customer.edit', ['party' => 'Sleeping', 'changes' => ['phone' => '0599000099']]);
    }

    public function test_new_name_aliases_cannot_collide_with_same_shop_active_or_reserved_names_or_codes(): void
    {
        $company = $this->who->company;
        $owner = $this->who->actor;
        app(CustomerCatalogService::class)->save($company, $owner, [
            'name_ar' => 'العميل الأول',
            'name_en' => 'First Buyer',
            'code' => 'C-01',
            'phone' => '0599111111',
        ]);
        $other = app(CustomerCatalogService::class)->save($company, $owner, [
            'name_en' => 'Second Buyer',
            'code' => 'C-02',
            'active' => false,
        ]);
        $other->update(['business_name_ar' => 'تجارة ثانية', 'business_name_en' => 'Second Trading']);
        $deleted = app(CustomerCatalogService::class)->save($company, $owner, ['name_en' => 'Deleted Buyer', 'code' => 'C-03']);
        $deleted->delete();

        foreach (['Second Buyer', 'C-02', 'تجارة ثانية', 'Second Trading', 'Deleted Buyer', 'C-03'] as $alias) {
            $this->assertRejected('customer.edit', ['party' => 'C-01', 'changes' => ['name_ar' => $alias]]);
            $this->assertRejected('customer.edit', ['party' => 'C-01', 'changes' => ['name_en' => $alias]]);
        }

        // Same-party existing alias is allowed.
        self::assertSame(
            'First Buyer',
            $this->edits->prepare($this->who, 'customer.edit', ['party' => 'C-01', 'changes' => ['name_ar' => 'First Buyer']])['terms']['after']['name_ar']
        );

        // Vendor names live in their own directory.
        app(VendorCatalogService::class)->save($company, $owner, ['name_en' => 'Vendor Only', 'code' => 'V-01']);
        self::assertSame(
            'Vendor Only',
            $this->edits->prepare($this->who, 'customer.edit', ['party' => 'C-01', 'changes' => ['name_en' => 'Vendor Only']])['terms']['after']['name_en']
        );
        $reservedVendor = app(VendorCatalogService::class)->save($company, $owner, ['name_en' => 'Old Vendor', 'code' => 'V-02']);
        $reservedVendor->delete();
        $this->assertRejected('vendor.edit', ['party' => 'V-01', 'changes' => ['name_en' => 'Old Vendor']]);
        $this->assertRejected('vendor.edit', ['party' => 'V-01', 'changes' => ['name_ar' => 'V-02']]);

        // Unrelated phone change does not fail because of legacy duplicate names.
        $other->update(['business_name_ar' => 'العميل الأول']);
        self::assertSame(
            '0599222222',
            $this->edits->prepare($this->who, 'customer.edit', ['party' => 'C-01', 'changes' => ['phone' => '0599222222']])['terms']['after']['phone']
        );
    }

    public function test_dependency_changes_invalidate_private_binding_and_disabled_language_is_rejected(): void
    {
        $company = $this->who->company;
        $owner = $this->who->actor;
        $customer = app(CustomerCatalogService::class)->save($company, $owner, [
            'name_ar' => 'بائع',
            'code' => 'C-20',
            'preferred_locale' => 'ar',
        ]);
        $form = ['party' => 'C-20', 'changes' => ['preferred_locale' => 'en']];
        $original = $this->edits->prepare($this->who, 'customer.edit', $form);

        app(CustomerCatalogService::class)->save($company, $owner, ['credit_limit' => '100.00'], $customer->id);
        $afterCreditChange = $this->edits->prepare($this->who, 'customer.edit', $form);
        self::assertSame($original['terms'], $afterCreditChange['terms']);
        self::assertNotSame($original['private'], $afterCreditChange['private']);

        $settings = app(UpdateCompanyLocalizationAction::class);
        $settings->execute($company, 'en', $company->timezone, true, $owner);
        $afterLocaleChange = $this->edits->prepare($this->who, 'customer.edit', $form);
        self::assertSame($original['terms'], $afterLocaleChange['terms']);
        self::assertNotSame($afterCreditChange['private'], $afterLocaleChange['private']);

        $settings->execute($company, 'ar', $company->timezone, false, $owner);
        $this->assertRejected('customer.edit', $form);
    }

    public function test_lifecycle_and_view_only_recovery_track_active_changed_and_inactive_states(): void
    {
        $who = $this->who;
        $customer = app(CustomerCatalogService::class)->save($who->company, $who->actor, [
            'name_ar' => 'زبون',
            'code' => 'C-30',
            'phone' => '0599000030',
            'preferred_locale' => 'ar',
            'default_currency_code' => 'ILS',
        ]);
        $terms = $this->edits->prepare($who, 'customer.edit', ['party' => 'C-30', 'changes' => ['phone' => '0599000031']])['terms'];
        $record = ['id' => $customer->public_id, 'number' => $terms['code']];

        self::assertSame('changed', $this->edits->lifecycle($who, 'customer.edit', $terms, $record));
        app(CustomerCatalogService::class)->save($who->company, $who->actor, ['phone' => '0599000031'], $customer->id);
        self::assertSame('active', $this->edits->lifecycle($who, 'customer.edit', $terms, $record));

        $role = $who->actor->roles()->firstOrFail();
        $role->revokePermissionTo('customers.manage');
        $role->revokePermissionTo('ai.assistant.use');
        self::assertSame('active', $this->edits->lifecycle($who, 'customer.edit', $terms, $record));

        $role->givePermissionTo('customers.manage');
        app(CustomerCatalogService::class)->save($who->company, $who->actor, ['active' => false], $customer->id);
        $role->revokePermissionTo('customers.manage');
        self::assertSame('inactive', $this->edits->lifecycle($who, 'customer.edit', $terms, $record));

        $role->revokePermissionTo('customers.view');
        $this->expectException(AuthorizationException::class);
        $this->edits->lifecycle($who, 'customer.edit', $terms, $record);
    }

    public function test_company_switch_denies_old_identity_and_isolates_records(): void
    {
        $who = $this->who;
        $vendor = app(VendorCatalogService::class)->save($who->company, $who->actor, [
            'name_ar' => 'مورد مشترك',
            'code' => 'V-99',
            'phone' => '0599000099',
        ]);
        $terms = $this->edits->prepare($who, 'vendor.edit', ['party' => 'V-99', 'changes' => ['phone' => '0599000100']])['terms'];
        $record = ['id' => $vendor->public_id, 'number' => $terms['code']];

        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($who->actor, ['name_ar' => 'المتجر الثاني']);
        $this->who = $this->identity($other, $who->actor);

        $otherVendor = app(VendorCatalogService::class)->save($other, $who->actor, [
            'name_ar' => 'مورد مشترك',
            'code' => 'V-99',
            'phone' => '0599000099',
        ]);
        $otherQuote = $this->edits->prepare($this->who, 'vendor.edit', ['party' => 'V-99', 'changes' => ['phone' => '0599000100']]);
        self::assertSame($otherVendor->public_id, $otherQuote['terms']['party']['id']);

        try {
            $this->edits->lifecycle($this->who, 'vendor.edit', $terms, $record);
            self::fail('A foreign vendor record was accessible.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(AuthorizationException::class);
        $this->edits->prepare($who, 'vendor.edit', ['party' => 'V-99', 'changes' => ['phone' => '0599000100']]);
    }

    /** @param array<string,mixed> $form */
    private function assertRejected(string $action, array $form): void
    {
        try {
            $this->edits->prepare($this->who, $action, $form);
            self::fail('An invalid '.$action.' form produced a review.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

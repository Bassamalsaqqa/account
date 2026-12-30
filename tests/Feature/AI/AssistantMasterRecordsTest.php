<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Company\UpdateCompanyLocalizationAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\MasterRecords;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Support\Tenancy\CompanyContext;
use ArgumentCountError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

final class AssistantMasterRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const PARTY = [
        'name_ar' => 'مكتبة التجربة', 'name_en' => null, 'code' => 'ab-04', 'phone' => '00501',
        'preferred_locale' => 'ar', 'currency' => 'ILS',
    ];

    private const PRODUCT = [
        'name_ar' => null, 'name_en' => 'Blue notebook', 'sku' => 'BK-04', 'unit_code' => 'piece',
        'barcode' => '0034', 'sale_price' => '12.50', 'track_expiry' => true,
    ];

    private AssistantIdentity $who;

    private MasterRecords $records;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'المتجر الأول']);
        $this->who = $this->identity($company, $owner);
        $this->records = app(MasterRecords::class);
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

    public function test_only_the_corresponding_view_manage_and_assistant_grants_enable_creation(): void
    {
        foreach ([
            'customer.create' => ['customers.view', 'customers.manage'],
            'vendor.create' => ['vendors.view', 'vendors.manage'],
            'product.create' => ['inventory.stock.view', 'inventory.product.manage'],
        ] as $action => [$view, $manage]) {
            $grants = [$view, $manage, 'ai.assistant.use'];
            self::assertSame([$action], $this->records->available($this->who, $grants));
            foreach ($grants as $missing) {
                self::assertSame([], $this->records->available($this->who, array_values(array_diff($grants, [$missing]))));
            }
            self::assertSame([$action], $this->records->available($this->who, [$view], true));
            self::assertSame([], $this->records->available($this->who, [$manage, 'ai.assistant.use'], true));
        }
    }

    public function test_a_current_scoped_grant_is_required_even_for_an_already_resolved_identity(): void
    {
        $company = $this->who->company;
        $clerk = User::factory()->create();
        $company->users()->attach($clerk->id, ['is_owner' => false, 'status' => 'active']);
        $who = $this->identity($company, $clerk);
        $clerk->givePermissionTo(['customers.view', 'customers.manage', 'ai.assistant.use']);
        self::assertSame(self::PARTY, $this->records->prepare($who, 'customer.create', self::PARTY)['terms']);
        $clerk->revokePermissionTo('customers.manage');
        $this->expectException(AuthorizationException::class);
        $this->records->prepare($who, 'customer.create', self::PARTY);
    }

    public function test_reviews_normalize_only_the_catalogue_fields_and_do_not_create_parties(): void
    {
        $form = ['name_ar' => '  مكتبة التجربة ', 'code' => ' ab-04 ', 'phone' => ' 00501 '] + self::PARTY;
        foreach (['customer.create' => 'ab-04', 'vendor.create' => 'AB-04'] as $action => $number) {
            $review = $this->records->prepare($this->who, $action, $form);
            self::assertSame($action, $review['action']);
            self::assertSame(array_replace(self::PARTY, ['code' => $number]), $review['terms']);
            self::assertSame($review, $this->records->prepare($this->who, $action, array_reverse($review['terms'])));
        }
        $english = ['name_ar' => null, 'name_en' => 'Rose Books', 'code' => null, 'phone' => null, 'preferred_locale' => 'en'] + self::PARTY;
        self::assertSame(array_replace(self::PARTY, $english), $this->records->prepare($this->who, 'customer.create', $english)['terms']);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('vendors', 0);
    }

    public function test_closed_party_form_rejects_unknown_missing_unsafe_and_unavailable_fields(): void
    {
        foreach ([
            ['company_id' => $this->who->company->id], ['created_by' => $this->who->actor->id], ['credit_limit' => '0.00'],
            ['status' => 'active'], ['address' => null], ['default_currency_code' => 'ILS'], ['name_ar' => null],
            ['name_en' => '  '], ['name_ar' => str_repeat('س', 201)], ['name_ar' => "Test\u{202e}"], ['phone' => 501],
            ['phone' => str_repeat('0', 65)], ['code' => str_repeat('A', 65)], ['code' => ['AB']], ['code' => "AB\n"],
            ['preferred_locale' => null], ['preferred_locale' => 'EN'], ['currency' => 'USD'],
        ] as $invalid) {
            $this->assertRejected('customer.create', $invalid + self::PARTY);
        }
        $this->assertRejected('vendor.create', array_diff_key(self::PARTY, ['phone' => true]));
        $this->assertRejected('vendor.update', self::PARTY);
        $this->assertRejected('vendor.create', ['credit_limit' => null] + self::PARTY);
    }

    public function test_the_review_uses_the_current_shop_defaults_enabled_language_and_base_currency(): void
    {
        $who = $this->who;
        $form = ['preferred_locale' => 'en'] + self::PARTY;
        $original = $this->records->prepare($who, 'vendor.create', $form);
        $settings = app(UpdateCompanyLocalizationAction::class);
        $settings->execute($who->company, 'en', $who->company->timezone, true, $who->actor);
        $current = $this->records->prepare($who, 'vendor.create', $form);
        self::assertSame($original['terms'], $current['terms']);
        self::assertNotSame($original['private'], $current['private']);
        $settings->execute($who->company, 'ar', $who->company->timezone, false, $who->actor);
        $this->assertRejected('vendor.create', $form);
        CompanyCurrency::where('currency_code', 'ILS')->update(['enabled' => false]);
        $this->assertRejected('customer.create', self::PARTY);
        $this->assertRejected('product.create', self::PRODUCT);
    }

    public function test_names_in_either_language_and_reserved_codes_collide_only_in_the_same_directory(): void
    {
        $owner = $this->who->actor;
        $company = $this->who->company;
        $customer = app(CustomerCatalogService::class)->save($company, $owner, [
            'name_en' => 'Rose Books', 'code' => 'C-01', 'active' => false,
        ]);
        $this->assertRejected('customer.create', ['name_ar' => 'Rose Books'] + self::PARTY);
        $customer->delete();
        $this->assertRejected('customer.create', ['code' => 'C-01'] + self::PARTY);
        app(VendorCatalogService::class)->save($company, $owner, ['name_ar' => self::PARTY['name_ar'], 'code' => 'V-04']);
        $this->assertRejected('vendor.create', self::PARTY);
        $this->assertRejected('vendor.create', ['name_ar' => 'بائع', 'code' => 'v-04'] + self::PARTY);
        self::assertSame(self::PARTY, $this->records->prepare($this->who, 'customer.create', self::PARTY)['terms']);
    }

    public function test_customer_names_and_codes_cannot_shadow_existing_business_names(): void
    {
        $customer = app(CustomerCatalogService::class)->save($this->who->company, $this->who->actor, ['name_en' => 'Shop A']);
        $customer->update(['business_name_en' => 'Alpha Trading', 'business_name_ar' => 'تجارة']);
        $this->assertRejected('customer.create', ['name_en' => 'Alpha Trading'] + self::PARTY);
        $this->assertRejected('customer.create', ['name_ar' => 'تجارة'] + self::PARTY);
    }

    public function test_product_review_preserves_leading_zeroes_and_exact_prices_and_resolves_the_local_unit(): void
    {
        $unit = Unit::where('code', 'piece')->sole();
        foreach (['en' => 'Piece', 'ar' => 'قطعة'] as $locale => $label) {
            app()->setLocale($locale);
            foreach (['0.00', '99999999999999.99', null] as $price) {
                $form = array_replace(self::PRODUCT, ['sale_price' => $price]);
                $review = $this->records->prepare($this->who, 'product.create', ['unit_code' => ' piece ', 'barcode' => ' 0034 '] + $form);
                self::assertSame('product.create', $review['action']);
                self::assertSame($form + ['unit' => ['id' => $unit->public_id, 'label' => $label], 'currency' => 'ILS'], $review['terms']);
                self::assertSame($review, $this->records->prepare($this->who, 'product.create', array_reverse($form)));
            }
        }
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_units', 0);
        $this->assertDatabaseCount('product_barcodes', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_product_review_rejects_lossy_money_unknown_fields_and_inexact_unit_codes(): void
    {
        foreach (['', 5, true, '5', '5.0', '05.00', '3.000', '-0.00', '+1.00', '1e2', '1.00 ', '100000000000000.00'] as $price) {
            $this->assertRejected('product.create', ['sale_price' => $price] + self::PRODUCT);
        }
        foreach ([
            ['sku' => str_repeat('a', 65)], ['barcode' => str_repeat('0', 65)], ['barcode' => 34],
            ['unit_code' => 'Piece'], ['unit_code' => 'pc'], ['unit_code' => str_repeat('A', 33)], ['unit_code' => null],
            ['name_en' => null], ['track_expiry' => 1], ['track_expiry' => 'false'], ['name_en' => "X\0"],
            ['track_stock' => false], ['product_type' => 'stock'], ['default_purchase_cost_base' => null],
            ['quantity' => '1'], ['base_unit_id' => 1], ['sku' => self::PRODUCT['barcode']],
        ] as $invalid) {
            $this->assertRejected('product.create', $invalid + self::PRODUCT);
        }
        $this->assertRejected('product.create', array_diff_key(self::PRODUCT, ['sku' => true]));
    }

    public function test_changed_unit_metadata_invalidates_the_quote_even_when_the_visible_label_has_not_changed(): void
    {
        $original = $this->records->prepare($this->who, 'product.create', self::PRODUCT);
        $piece = Unit::where('code', 'piece')->sole();
        $piece->update(['allows_fraction' => true, 'decimal_places' => 2]);
        $current = $this->records->prepare($this->who, 'product.create', self::PRODUCT);
        self::assertSame($original['terms'], $current['terms']);
        self::assertNotSame($original['private'], $current['private']);
        $piece->update(['active' => false]);
        $this->assertRejected('product.create', self::PRODUCT);
    }

    public function test_sku_and_barcode_must_be_unambiguous_across_existing_product_aliases(): void
    {
        $catalog = app(ProductCatalogService::class);
        $unit = Unit::where('code', 'piece')->sole();
        $product = $catalog->createProduct($this->who->company, [
            'name_ar' => 'دفتر', 'sku' => 'BK-05', 'base_unit_id' => $unit->id,
        ], $this->who->actor->id);
        $catalog->addBarcode($product, '0035', $unit->id, true);
        foreach (['0035', 'BK-05', 'دفتر'] as $alias) {
            foreach (['name_en', 'sku', 'barcode'] as $field) {
                $this->assertRejected('product.create', [$field => $alias] + self::PRODUCT);
            }
        }
        $this->assertRejected('product.create', ['sku' => null] + self::PRODUCT);
        $form = array_replace(self::PRODUCT, ['barcode' => '35']);
        self::assertSame('35', $this->records->prepare($this->who, 'product.create', $form)['terms']['barcode']);
    }

    public function test_a_review_and_an_open_transaction_are_insufficient_to_save(): void
    {
        $save = new ReflectionMethod(MasterRecords::class, 'save');
        foreach (['customer.create' => self::PARTY, 'vendor.create' => self::PARTY, 'product.create' => self::PRODUCT] as $action => $form) {
            $review = $this->records->prepare($this->who, $action, $form);
            try {
                $save->invoke($this->records, $this->who, $review, 'assistant-record:'.Str::uuid());
                self::fail('The adapter saved without a human approval.');
            } catch (ArgumentCountError $error) {
                self::assertStringContainsString('MasterRecords::save', $error->getMessage());
            }
        }
        foreach (['customers', 'vendors', 'products', 'product_units', 'product_barcodes', 'stock_movements'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_party_lifecycle_follows_reviewed_fields_and_status_with_current_view_access(): void
    {
        $who = $this->who;
        foreach (['customer.create' => CustomerCatalogService::class, 'vendor.create' => VendorCatalogService::class] as $action => $service) {
            $terms = $this->records->prepare($who, $action, self::PARTY)['terms'];
            $catalog = app($service);
            $party = $catalog->save($who->company, $who->actor, [
                'name_ar' => self::PARTY['name_ar'], 'code' => self::PARTY['code'], 'phone' => self::PARTY['phone'],
                'preferred_locale' => 'ar', 'default_currency_code' => 'ILS',
            ]);
            $record = ['id' => $party->public_id, 'number' => $terms['code']];
            self::assertSame('active', $this->records->lifecycle($who, $action, $terms, $record));
            $catalog->save($who->company, $who->actor, ['phone' => '00502'], $party->id);
            self::assertSame('changed', $this->records->lifecycle($who, $action, $terms, $record));
            $catalog->save($who->company, $who->actor, ['active' => false], $party->id);
            self::assertSame('inactive', $this->records->lifecycle($who, $action, $terms, $record));
        }
    }

    public function test_current_product_compares_exact_price_and_barcode_and_does_not_depend_on_display_locale(): void
    {
        app()->setLocale('ar');
        $who = $this->who;
        // A historic null-SKU receipt stays readable even though new proposals require a code.
        $terms = ['sku' => null] + $this->records->prepare($who, 'product.create', self::PRODUCT)['terms'];
        $catalog = app(ProductCatalogService::class);
        $unit = Unit::where('code', 'piece')->sole();
        $product = $catalog->createProduct($who->company, [
            'name_en' => self::PRODUCT['name_en'], 'base_unit_id' => $unit->id, 'track_expiry' => true,
            'default_sale_price_base' => '12.500000',
        ], $who->actor->id);
        $barcode = $catalog->addBarcode($product, '0034', $unit->id, true);
        $record = ['id' => $product->public_id, 'number' => null];
        app()->setLocale('en');
        self::assertSame('active', $this->records->lifecycle($who, 'product.create', $terms, $record));
        $catalog->updateProduct($product, ['default_sale_price_base' => '12.500001'], $who->actor->id);
        self::assertSame('changed', $this->records->lifecycle($who, 'product.create', $terms, $record));
        $catalog->updateProduct($product, ['default_sale_price_base' => '12.50'], $who->actor->id);
        self::assertSame('active', $this->records->lifecycle($who, 'product.create', $terms, $record));
        $catalog->removeBarcode($product, $barcode->id);
        self::assertSame('changed', $this->records->lifecycle($who, 'product.create', $terms, $record));
        $catalog->updateProduct($product, ['active' => false], $who->actor->id);
        self::assertSame('inactive', $this->records->lifecycle($who, 'product.create', $terms, $record));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_recovery_requires_the_current_view_grant_even_after_manage_and_assistant_grants_are_removed(): void
    {
        $who = $this->who;
        $terms = $this->records->prepare($who, 'customer.create', self::PARTY)['terms'];
        $customer = app(CustomerCatalogService::class)->save($who->company, $who->actor, [
            'name_ar' => self::PARTY['name_ar'], 'code' => self::PARTY['code'],
        ]);
        $record = ['id' => $customer->public_id, 'number' => $customer->code];
        $role = $who->actor->roles()->firstOrFail();
        $role->revokePermissionTo('customers.manage');
        $role->revokePermissionTo('ai.assistant.use');
        self::assertSame('changed', $this->records->lifecycle($who, 'customer.create', $terms, $record));
        $role->revokePermissionTo('customers.view');
        $this->expectException(AuthorizationException::class);
        $this->records->lifecycle($who, 'customer.create', $terms, $record);
    }

    public function test_company_switch_denies_the_old_identity_and_never_exposes_foreign_records_or_units(): void
    {
        $who = $this->who;
        $terms = $this->records->prepare($who, 'customer.create', self::PARTY)['terms'];
        $customer = app(CustomerCatalogService::class)->save($who->company, $who->actor, [
            'name_ar' => self::PARTY['name_ar'], 'code' => self::PARTY['code'],
        ]);
        $record = ['id' => $customer->public_id, 'number' => $customer->code];
        Unit::create(['company_id' => $who->company->id, 'code' => 'foreign', 'name_ar' => 'وحدة']);
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($who->actor, ['name_ar' => 'المتجر الثاني']);
        $this->who = $this->identity($other, $who->actor);
        self::assertSame($terms, $this->records->prepare($this->who, 'customer.create', self::PARTY)['terms']);
        $this->assertRejected('product.create', ['unit_code' => 'foreign'] + self::PRODUCT);
        try {
            $this->records->lifecycle($this->who, 'customer.create', $terms, $record);
            self::fail('A foreign record was accessible.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(AuthorizationException::class);
        $this->records->prepare($who, 'customer.create', self::PARTY);
    }

    /** @param array<string,mixed> $form */
    private function assertRejected(string $action, array $form): void
    {
        try {
            $this->records->prepare($this->who, $action, $form);
            self::fail('An invalid '.$action.' form produced a review.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\ProductEdits;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

final class AssistantProductEditsTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = ['sku' => '007-A', 'changes' => ['name_en' => 'Notebook', 'sale_price' => '0.00']];

    private AssistantIdentity $who;

    private ProductEdits $edits;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'المتجر الأول']);
        $this->who = $this->identity($company, $owner);
        $this->edits = app(ProductEdits::class);
        $this->product = app(ProductCatalogService::class)->createProduct($company, [
            'sku' => '007-A', 'name_ar' => 'دفتر', 'base_unit_id' => Unit::where('code', 'piece')->sole()->id,
            'default_sale_price_base' => '12.500000', 'default_purchase_cost_base' => '8.123456', 'track_expiry' => true,
        ], $owner->id);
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

    public function test_non_ils_shops_keep_receipt_access_without_offering_new_price_edits(): void
    {
        $grants = ['inventory.stock.view', 'inventory.product.manage', 'ai.assistant.use'];
        self::assertSame(['product.edit'], $this->edits->available($this->who, $grants));
        $this->who->company->base_currency_code = 'USD';
        self::assertSame([], $this->edits->available($this->who, $grants));
        self::assertSame(['product.edit'], $this->edits->available($this->who, ['inventory.stock.view'], true));
    }

    public function test_review_is_read_only_exact_and_excludes_cost_even_from_private_values(): void
    {
        $row = $this->product->refresh()->getRawOriginal();
        $quote = $this->edits->prepare($this->who, 'product.edit', self::FORM);
        self::assertSame([
            'form' => self::FORM, 'product' => ['id' => $this->product->public_id, 'label' => 'دفتر'],
            'sku' => '007-A',
            'before' => ['name_ar' => 'دفتر', 'name_en' => null, 'sale_price' => '12.50'],
            'after' => ['name_ar' => 'دفتر', 'name_en' => 'Notebook', 'sale_price' => '0.00'],
            'currency' => 'ILS', 'unit_code' => 'piece',
        ], $quote['terms']);
        self::assertStringNotContainsString('8.123456', json_encode($quote, JSON_THROW_ON_ERROR));
        self::assertSame($row, $this->product->refresh()->getRawOriginal());
    }

    public function test_rejects_aliases_coercion_hidden_fields_and_unchanged_values(): void
    {
        $catalog = app(ProductCatalogService::class);
        $catalog->addBarcode($this->product, '00077', $this->product->base_unit_id, true);
        $catalog->createProduct($this->who->company, [
            'sku' => 'OTHER', 'name_en' => 'Pencil', 'base_unit_id' => $this->product->base_unit_id,
        ], $this->who->actor->id);
        foreach (['007-a', '7-A', ' 007-A', 'دفتر', '00077', 7, null] as $sku) {
            $this->reject(['sku' => $sku] + self::FORM);
        }
        foreach ([[], ['name_ar' => 'دفتر'], ['name_en' => 'Pencil'], ['name_en' => '00077'],
            ['name_ar' => ' '], ['name_ar' => null], ['name_en' => "a\u{202e}b"],
            ['sku' => 'OTHER'], ['track_expiry' => false], ['default_purchase_cost_base' => '1.00'],
            ['default_sale_price_base' => '1.00'], ['unit_code' => 'box']] as $changes) {
            $this->reject(['changes' => $changes] + self::FORM);
        }
        foreach (['12.50', '12.501', '1', '1.0', '-1.00', '1e2', '100000000000000.00', 1, null] as $price) {
            $this->reject(['changes' => ['sale_price' => $price]] + self::FORM);
        }
        $this->reject(['company_id' => 1] + self::FORM);
    }

    public function test_private_revision_tracks_mapping_and_unreviewed_product_changes(): void
    {
        $first = $this->edits->prepare($this->who, 'product.edit', self::FORM);
        $catalog = app(ProductCatalogService::class);
        $catalog->addBarcode($this->product, '00077', $this->product->base_unit_id, true);
        $second = $this->edits->prepare($this->who, 'product.edit', self::FORM);
        self::assertSame($first['terms'], $second['terms']);
        self::assertNotSame($first['private'], $second['private']);
        $catalog->updateProduct($this->product, ['description_ar' => 'الوصف'], $this->who->actor->id);
        $third = $this->edits->prepare($this->who, 'product.edit', self::FORM);
        self::assertSame($second['terms'], $third['terms']);
        self::assertNotSame($second['private'], $third['private']);
        $this->product->productUnits()->update(['default_sale_price_base' => '9.00']);
        $this->reject(self::FORM);
    }

    public function test_lossy_existing_price_and_inactive_product_are_unavailable(): void
    {
        $catalog = app(ProductCatalogService::class);
        $catalog->updateProduct($this->product, ['default_sale_price_base' => '12.500001'], $this->who->actor->id);
        $this->reject(self::FORM);
        $catalog->updateProduct($this->product, ['default_sale_price_base' => null, 'active' => false], $this->who->actor->id);
        $this->reject(self::FORM);
    }

    public function test_switching_shop_never_resolves_a_foreign_sku_or_receipt(): void
    {
        $first = $this->who;
        $terms = $this->edits->prepare($first, 'product.edit', self::FORM)['terms'];
        $record = ['id' => $this->product->public_id, 'number' => '007-A'];
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($first->actor, ['name_ar' => 'المتجر الثاني']);
        $this->who = $this->identity($other, $first->actor);
        $this->reject(self::FORM);
        $local = app(ProductCatalogService::class)->createProduct($other, [
            'sku' => '007-A', 'name_ar' => 'قلم', 'base_unit_id' => Unit::where('company_id', $other->id)->where('code', 'piece')->sole()->id,
        ], $first->actor->id);
        $review = $this->edits->prepare($this->who, 'product.edit', self::FORM);
        self::assertSame($local->public_id, $review['terms']['product']['id']);
        self::assertNull($review['terms']['before']['sale_price']);
        $this->expectException(InvalidArgumentException::class);
        $this->edits->lifecycle($this->who, 'product.edit', $terms, $record);
    }

    public function test_recovery_checks_current_grants_and_reports_later_changes_without_rewriting_terms(): void
    {
        $company = $this->who->company;
        $owner = $this->who->actor;
        $clerk = User::factory()->create();
        $company->users()->attach($clerk->id, ['is_owner' => false, 'status' => 'active']);
        $who = $this->identity($company, $clerk);
        $clerk->givePermissionTo(['inventory.stock.view', 'inventory.product.manage', 'ai.assistant.use']);
        $form = ['sku' => '007-A', 'changes' => ['name_ar' => 'كراس']];
        $terms = $this->edits->prepare($who, 'product.edit', $form)['terms'];
        $record = ['id' => $this->product->public_id, 'number' => '007-A'];
        $catalog = app(ProductCatalogService::class);
        $catalog->updateProduct($this->product, $form['changes'], $clerk->id);
        $clerk->revokePermissionTo('inventory.product.manage');
        self::assertSame('active', $this->edits->lifecycle($who, 'product.edit', $terms, $record));
        try {
            $this->edits->prepare($who, 'product.edit', self::FORM);
            self::fail('Revoked manager could still prepare');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->identity($company, $owner);
        $catalog->updateProduct($this->product, ['name_en' => 'Pad'], $owner->id);
        $this->identity($company, $clerk);
        self::assertSame('changed', $this->edits->lifecycle($who, 'product.edit', $terms, $record));
        $this->identity($company, $owner);
        $catalog->updateProduct($this->product, ['active' => false], $owner->id);
        $this->identity($company, $clerk);
        self::assertSame('inactive', $this->edits->lifecycle($who, 'product.edit', $terms, $record));
        $clerk->revokePermissionTo('inventory.stock.view');
        $this->expectException(AuthorizationException::class);
        $this->edits->lifecycle($who, 'product.edit', $terms, $record);
    }

    /** @param array<string,mixed> $form */
    private function reject(array $form): void
    {
        try {
            $this->edits->prepare($this->who, 'product.edit', $form);
            self::fail('Unexpected product edit');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

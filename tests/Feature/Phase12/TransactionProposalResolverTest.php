<?php

declare(strict_types=1);

namespace Tests\Feature\Phase12;

use App\Actions\Purchasing\EnsureCompanyInTransitWarehouseAction;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\DeterministicTransactionParser;
use App\Application\AI\TransactionProposalResolver;
use App\Application\AI\TransactionProposalSchema;
use App\Models\CompanyUser;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Purchasing\VendorCatalogService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\Phase12\FinalAiFixtures;
use Tests\TestCase;

class TransactionProposalResolverTest extends TestCase
{
    use FinalAiFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->finalAiFixtures();
        Http::preventStrayRequests();
    }

    public function test_sale_resolves_exact_carton_identity_into_unsaved_fields_and_labels_defaults(): void
    {
        $text = 'sell to "Ahmed": 5 "carton" "SOAP-3L" at 80 ILS';
        $result = $this->resolve($text);
        $this->assertSame([], $result['questions']);
        $this->assertSame($this->customer->id, $result['payload']['customer_id']);
        $this->assertSame($this->aiCarton->id, $result['payload']['lines'][0]['product_unit_id']);
        $this->assertSame('5', $result['payload']['lines'][0]['quantity']);
        $this->assertSame('80', $result['payload']['lines'][0]['unit_price']);
        $this->assertSame('canonical_suggestion', $result['origins']['exchange_rate']);
        $this->assertSame('company_default', $result['origins']['issue_date']);
        $this->assertSame('spoken', $result['origins']['lines.0.quantity']);
        $this->assertSame(0, SalesInvoice::count());
        $this->assertSame(0, Purchase::count());
        Http::assertNothingSent();
    }

    public function test_partial_second_line_preserves_first_line_and_asks_only_for_unresolved_product(): void
    {
        $text = 'sell to "Ahmed": 5 "carton" "SOAP-3L" at 80 ILS; 2 "piece" "UNKNOWN" at 3 ILS';
        $result = $this->resolve($text);
        $this->assertSame($this->aiProduct->id, $result['payload']['lines'][0]['product_id']);
        $this->assertSame('80', $result['payload']['lines'][0]['unit_price']);
        $this->assertNull($result['payload']['lines'][1]['product_id']);
        $this->assertSame('lines.1.product', $result['questions'][0]['path']);
        $this->assertSame([], $result['questions'][0]['candidates']);
        $this->assertSame(0, SalesInvoice::count());
    }

    public function test_ambiguous_party_is_bounded_and_explicit_choice_does_not_erase_resolved_lines(): void
    {
        $duplicate = $this->customer->replicate();
        $duplicate->code = 'OTHER-AHMED';
        $duplicate->public_id = (string) Str::ulid();
        $duplicate->save();
        $text = 'sell to "Ahmed": 5 "carton" "SOAP-3L" at 80 ILS';
        $proposal = $this->proposal($text);
        $first = app(TransactionProposalResolver::class)->resolve($this->company, $this->owner, $proposal);
        $this->assertNull($first['payload']['customer_id']);
        $this->assertSame('party', $first['questions'][0]['path']);
        $this->assertCount(2, $first['questions'][0]['candidates']);
        $chosen = app(TransactionProposalResolver::class)->resolve($this->company, $this->owner, $proposal, ['party' => (int) $duplicate->id]);
        $this->assertSame($duplicate->id, $chosen['payload']['customer_id']);
        $this->assertSame([], $chosen['questions']);
        $this->assertSame($first['payload']['lines'], $chosen['payload']['lines']);
        $this->assertSame('resolved_choice', $chosen['origins']['customer_id']);
    }

    public function test_purchase_resolves_canonical_stock_unit_without_inventing_supplier_number_or_lots(): void
    {
        $vendor = app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_ar' => 'مورد', 'name_en' => 'Vendor']);
        $product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صابون مخزون', 'name_en' => 'Stock Soap', 'sku' => 'STOCK-SOAP',
            'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => true,
            'base_unit_id' => $this->aiProduct->base_unit_id, 'default_purchase_cost_base' => '2',
        ], $this->owner->id);
        $unit = ProductUnit::where('company_id', $this->company->id)->where('product_id', $product->id)->where('is_base', true)->firstOrFail();
        $result = $this->resolve('buy from "Vendor": 2 "piece" "STOCK-SOAP" at 2.125 ILS');
        $this->assertSame([], $result['questions']);
        $this->assertSame($vendor->id, $result['payload']['vendor_id']);
        $this->assertSame($unit->id, $result['payload']['lines'][0]['product_unit_id']);
        $this->assertSame('2.125', $result['payload']['lines'][0]['unit_cost']);
        $this->assertNull($result['payload']['vendor_invoice_number']);
        $this->assertSame([], $result['payload']['lines'][0]['lots']);
        $this->assertContains('lines.0.lots', $result['unresolved']);
        $this->assertSame(0, Purchase::count());
        Http::assertNothingSent();
    }

    public function test_direct_purchase_transit_reference_requires_an_eligible_choice_for_a_seller_without_draft_edit(): void
    {
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        $this->aiProduct->update(['product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false]);
        $this->aiCarton->update(['is_default_purchase' => true]);
        app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_en' => 'Supplier']);
        $seller = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $seller->id, 'status' => 'active', 'is_owner' => false]);
        $role = Role::where('company_id', $this->company->id)->where('name', 'Sales')->firstOrFail();
        $role->givePermissionTo(['ai.assistant.use', 'ai.purchases.use', 'purchasing.purchase.view', 'purchasing.cost.view',
            'purchasing.purchase.create', 'purchasing.purchase.post']);
        $seller->assignRole($role);
        $this->actingAs($seller);
        $this->assertTrue($seller->hasPermissionTo('purchasing.purchase.post'));
        $this->assertFalse($seller->hasPermissionTo('purchasing.purchase.edit_draft'));

        $resolver = app(TransactionProposalResolver::class);
        $text = 'buy from "Supplier": 2 "carton" "SOAP-3L" at 2.125 ILS';
        foreach (['WH-TRANSIT', $transit->name_ar] as $reference) {
            $proposal = $this->proposal($text, $reference);
            $first = $resolver->resolve($this->company, $seller, $proposal);
            $this->assertNull($first['payload']['warehouse_id']);
            $this->assertSame(['warehouse'], array_column($first['questions'], 'path'));
            $this->assertSame([$this->aiWarehouse->id], array_column($first['questions'][0]['candidates'], 'value'));
            $refused = $resolver->resolve($this->company, $seller, $proposal, ['warehouse' => $transit->id]);
            $this->assertNull($refused['payload']['warehouse_id']);
            $this->assertSame($first['questions'], $refused['questions']);
            $chosen = $resolver->resolve($this->company, $seller, $proposal, ['warehouse' => $this->aiWarehouse->id]);
            $this->assertSame([], $chosen['questions']);
            $this->assertSame($this->aiWarehouse->id, $chosen['payload']['warehouse_id']);
            $this->assertSame('resolved_choice', $chosen['origins']['warehouse_id']);
            $this->assertSame('2.125', $chosen['payload']['lines'][0]['unit_cost']);
            $this->assertSame($first['payload']['lines'], $chosen['payload']['lines']);
        }
        $this->assertDatabaseCount('assistant_requests', 0);
        $this->assertDatabaseCount('ai_purchase_draft_receipts', 0);
        $this->assertDatabaseCount('purchases', 0);
        $this->assertDatabaseCount('posting_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        Http::assertNothingSent();
    }

    public function test_direct_purchase_named_matches_stay_bounded_to_matching_receiving_warehouses(): void
    {
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        $transit->update(['name_en' => 'Receiving Dock']);
        $this->aiProduct->update(['product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false]);
        $this->aiCarton->update(['is_default_purchase' => true]);
        app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_en' => 'Supplier']);
        $ids = [];
        foreach (['A', 'B'] as $code) {
            $ids[] = Warehouse::create(['company_id' => $this->company->id, 'code' => 'DOCK-'.$code,
                'name_ar' => 'رصيف '.$code, 'name_en' => 'Receiving Dock', 'active' => true])->id;
        }
        $resolver = app(TransactionProposalResolver::class);
        $text = 'buy from "Supplier": 2 "carton" "SOAP-3L" at 2 ILS';
        $proposal = $this->proposal($text, 'Receiving Dock');
        $first = $resolver->resolve($this->company, $this->owner, $proposal);
        $this->assertSame($ids, array_column($first['questions'][0]['candidates'], 'value'));
        $chosen = $resolver->resolve($this->company, $this->owner, $proposal, ['warehouse' => $ids[1]]);
        $this->assertSame($ids[1], $chosen['payload']['warehouse_id']);
        $this->assertSame([], $chosen['questions']);
        $this->assertSame($ids[0], $resolver->resolve($this->company, $this->owner, $this->proposal($text, 'DOCK-A'))['payload']['warehouse_id']);

        $this->aiWarehouse->update(['active' => false]);
        $missing = $resolver->resolve($this->company, $this->owner, $this->proposal($text));
        $this->assertSame($ids, array_column($missing['questions'][0]['candidates'], 'value'));
        $invalid = $resolver->resolve($this->company, $this->owner, $this->proposal($text), ['warehouse' => $transit->id]);
        $this->assertNull($invalid['payload']['warehouse_id']);
        $this->assertSame($missing['questions'], $invalid['questions']);
        Warehouse::where('company_id', $this->company->id)->whereKey($ids[1])->update(['active' => false]);
        try {
            $resolver->resolve($this->company, $this->owner, $proposal, ['warehouse' => $ids[1]]);
            $this->fail('A stale choice must not silently select the other dock.');
        } catch (AssistantUnavailable $e) {
            $this->assertSame('choice_invalid', $e->reason);
        }
        $this->assertSame(0, Purchase::count());
        Http::assertNothingSent();
    }

    public function test_sales_warehouse_lookup_retains_its_existing_active_warehouse_scope(): void
    {
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->owner);
        $proposal = $this->proposal('sell to "Ahmed": 5 "carton" "SOAP-3L" at 80 ILS', $transit->code);
        $result = app(TransactionProposalResolver::class)->resolve($this->company, $this->owner, $proposal);
        $this->assertSame([], $result['questions']);
        $this->assertSame($transit->id, $result['payload']['warehouse_id']);
        $this->assertSame(0, SalesInvoice::count());
        Http::assertNothingSent();
    }

    public function test_nonbase_currency_requires_fx_without_losing_resolved_identity_or_price(): void
    {
        $result = $this->resolve('sell to "Ahmed": 5 "carton" "SOAP-3L" at 80 USD');
        $this->assertSame('USD', $result['payload']['currency_code']);
        $this->assertNull($result['payload']['exchange_rate']);
        $this->assertSame('exchange_rate', $result['questions'][0]['path']);
        $this->assertSame($this->aiProduct->id, $result['payload']['lines'][0]['product_id']);
        $this->assertSame('80', $result['payload']['lines'][0]['unit_price']);
    }

    public function test_purchase_cost_permission_is_rechecked_before_any_suggestion_is_exposed(): void
    {
        $viewer = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $viewer->id, 'status' => 'active', 'is_owner' => false]);
        $role = Role::where('company_id', $this->company->id)->where('name', 'Viewer')->firstOrFail();
        $role->givePermissionTo(['ai.assistant.use', 'ai.purchases.use', 'purchasing.purchase.create']);
        $viewer->assignRole($role);
        $this->actingAs($viewer);
        $this->expectException(AuthorizationException::class);
        $this->resolve('buy from "Vendor": 2 "piece" "SOAP-3L" at 80 ILS', $viewer);
    }

    public function test_sku_barcode_collision_requires_a_choice_instead_of_selecting_a_product(): void
    {
        $other = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'Synthetic alternate product', 'name_en' => 'Other stock', 'sku' => 'OTHER-STOCK',
            'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false,
            'base_unit_id' => $this->aiProduct->base_unit_id, 'default_purchase_cost_base' => '2',
        ], $this->owner->id);
        app(ProductCatalogService::class)->addBarcode($other, 'SOAP-3L', $other->base_unit_id, true);
        $text = 'sell to "Ahmed": 5 "piece" "SOAP-3L" at 80 ILS';
        $result = $this->resolve($text);
        $this->assertNull($result['payload']['lines'][0]['product_id']);
        $question = collect($result['questions'])->firstWhere('path', 'lines.0.product');
        $this->assertIsArray($question);
        $this->assertEqualsCanonicalizing([$this->aiProduct->id, $other->id], array_column($question['candidates'], 'value'));
        foreach ([$this->aiProduct, $other] as $choice) {
            $chosen = app(TransactionProposalResolver::class)->resolve($this->company, $this->owner,
                $this->proposal($text), ['lines.0.product' => (int) $choice->id]);
            $this->assertSame($choice->id, $chosen['payload']['lines'][0]['product_id']);
            $this->assertSame([], $chosen['questions']);
        }
        $this->assertSame(0, SalesInvoice::count());
        Http::assertNothingSent();
    }

    private function proposal(string $text, ?string $warehouse = null): array
    {
        $proposal = app(DeterministicTransactionParser::class)->parse($text);
        if ($warehouse !== null) {
            $proposal['warehouse'] = $warehouse;
            $proposal['evidence']['warehouse'] = $warehouse;
            $text .= ' warehouse '.$warehouse;
        }

        return app(TransactionProposalSchema::class)->validate($proposal, $text, 'auto');
    }

    private function resolve(string $text, ?User $actor = null): array
    {
        return app(TransactionProposalResolver::class)->resolve($this->company, $actor ?? $this->owner, $this->proposal($text));
    }
}

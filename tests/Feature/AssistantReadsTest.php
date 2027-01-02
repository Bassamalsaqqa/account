<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Application\AI\Reads\AssistantReads;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

final class AssistantReadsTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    public function test_selected_customer_balance_uses_posted_position_and_current_identity(): void
    {
        $this->travelTo(now()->parse('2026-12-29 10:00:00 UTC'));
        $this->salesFixtures();
        app()->setLocale('en');
        $this->invoice('100.10');
        $this->receipt('32.09');
        $reads = app(AssistantReads::class);
        $this->assertTrue($reads->available($this->company, $this->owner));
        $actor = ['id' => $this->owner->public_id, 'label' => $this->owner->name];
        $this->owner->name = 'stale';
        $this->company->name_en = 'stale';
        $this->assertSame([
            'protocol_version' => 1, 'kind' => 'answer', 'card_version' => 1,
            'company' => ['id' => $this->company->public_id, 'label' => 'Test company'],
            'actor' => $actor, 'metric' => 'record.balance',
            'record' => ['id' => $this->customer->public_id, 'label' => 'Test customer'],
            'balance' => '68.01', 'direction' => 'owed_to_shop', 'currency' => 'USD',
            'as_of' => '2026-12-29T10:00:00Z', 'basis' => 'posted_ledger',
        ], $reads->answer($this->company, $this->owner, 'How much does the selected customer owe?', [
            'type' => 'customer', 'public_id' => $this->customer->public_id,
        ]));
    }

    public function test_arabic_named_customer_credit_and_zero_are_distinct_from_missing(): void
    {
        $this->salesFixtures();
        app()->setLocale('ar');
        $reads = app(AssistantReads::class);
        $zero = $reads->answer($this->company, $this->owner, 'شو رصيد عميل الاختبار؟');
        $this->assertSame(['0.00', 'settled', 'ILS'], [$zero['balance'], $zero['direction'], $zero['currency']]);
        $this->receipt('7.03');
        $credit = $reads->answer($this->company, $this->owner, 'قديش على عميل الاختبار؟');
        $this->assertSame('عميل الاختبار', $credit['record']['label']);
        $this->assertSame(['7.03', 'owed_by_shop', 'USD'], [$credit['balance'], $credit['direction'], $credit['currency']]);
        $this->expectException(InvalidArgumentException::class);
        $reads->answer($this->company, $this->owner, 'شو رصيد شخص آخر؟');
    }

    public function test_vendor_opening_and_advance_use_opposite_directions(): void
    {
        $this->salesFixtures();
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name_ar' => 'دار الورق', 'name_en' => 'Paper House']);
        app(PostOpeningTradeItemAction::class)->execute($this->company, 'vendor', $vendor->id,
            '2026-09-01', '10.02', 'USD', '3.50', $this->owner, 'opening');
        $reads = app(AssistantReads::class);
        $due = $reads->answer($this->company, $this->owner, 'What do we owe vendor Paper House?');
        $this->assertSame(['10.02', 'owed_by_shop'], [$due['balance'], $due['direction']]);
        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $vendor->id, 'money_account_id' => $this->cash->id, 'payment_date' => '2026-10-05',
            'payment_method' => 'cash', 'amount' => '20.23', 'exchange_rate' => '3.50',
            'idempotency_key' => 'vendor-payment', 'allocations' => [],
        ]);
        $credit = $reads->answer($this->company, $this->owner, 'قديش علينا إله؟', ['type' => 'vendor', 'public_id' => $vendor->public_id]);
        $this->assertSame(['10.21', 'owed_to_shop', 'USD'], [$credit['balance'], $credit['direction'], $credit['currency']]);
    }

    public function test_no_cross_currency_netting(): void
    {
        $this->salesFixtures();
        $this->invoice();
        $this->invoice('5', '1', 'ILS');
        $this->expectException(InvalidArgumentException::class);
        app(AssistantReads::class)->answer($this->company, $this->owner, "What is Test customer's balance?");
    }

    public function test_subcent_history_cannot_be_rounded_into_the_card(): void
    {
        $this->salesFixtures();
        app(PostOpeningTradeItemAction::class)->execute($this->company, 'customer', $this->customer->id,
            '2026-09-01', '10.125', 'JOD', '5', $this->owner, 'opening');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported balance.');
        app(AssistantReads::class)->answer($this->company, $this->owner, "What is Test customer's balance?");
    }

    public function test_ambiguity_stale_selection_and_conflicting_name_never_fall_back(): void
    {
        $this->salesFixtures();
        $duplicate = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'آخر', 'name_en' => 'Test customer']);
        $reads = app(AssistantReads::class);
        $context = ['type' => 'customer', 'public_id' => $this->customer->public_id];
        $this->assertSame($this->customer->public_id, $reads->answer($this->company, $this->owner, 'شو رصيده؟', $context)['record']['id']);
        foreach ([['balance for Test customer', null], ['شو رصيد آخر', $context], ['شو رصيده', null],
            ['balance for Test customer', ['type' => 'customer', 'public_id' => Company::factory()->create()->public_id]]] as [$text, $scope]) {
            try {
                $reads->answer($this->company, $this->owner, $text, $scope);
                $this->fail('Expected neutral clarification.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Select a customer or vendor.', $e->getMessage());
            }
        }
        $duplicate->delete();
        $this->expectException(InvalidArgumentException::class);
        $reads->answer($this->company, $this->owner, 'balance', ['type' => 'customer', 'public_id' => $duplicate->public_id]);
    }

    public function test_permissions_and_current_membership_are_required_on_each_read(): void
    {
        $this->salesFixtures();
        $reader = User::factory()->create();
        $member = CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $reader->id, 'status' => 'active']);
        $reader->givePermissionTo(['ai.assistant.use', 'customers.view', 'reports.sales.view',
            'vendors.view', 'reports.purchases.view', 'vendors.statement.view']);
        $this->actingAs($reader);
        app(CompanyContext::class)->setCompany($this->company, $reader);
        $reads = app(AssistantReads::class);
        $this->assertTrue($reads->available($this->company, $reader));
        $this->assertFalse($reads->available($this->company, $this->owner));
        $this->assertFalse($reads->available(Company::factory()->create(), $reader));
        $this->assertSame('settled', $reads->answer($this->company, $reader, 'balance for Test customer')['direction']);
        try {
            $reads->answer($this->company, $reader, 'balance for vendor Other');
            $this->fail('Missing purchasing cost permission.');
        } catch (AuthorizationException $exception) {
            $this->assertStringNotContainsString('Other', $exception->getMessage());
        }
        $reader->revokePermissionTo('reports.sales.view');
        $this->assertFalse($reads->available($this->company, $reader));
        $reader->givePermissionTo('reports.sales.view');
        $member->update(['status' => 'inactive']);
        $this->assertFalse($reads->available($this->company, $reader));
        $this->expectException(AuthorizationException::class);
        $reads->answer($this->company, $reader, 'balance for Test customer');
    }

    public function test_unrelated_or_negative_collections_do_not_become_balance_questions(): void
    {
        $reads = app(AssistantReads::class);
        foreach (['ما قبضت من حسن', 'ما قبضت شو رصيده؟', 'I did not collect his balance', 'sell 3 pens', 'شو رصيد صندوقي؟', 'cash balance', 'What do we owe customer Ahmad?', 'How much does vendor Ahmad owe us?', 'قديش علينا للزبون أحمد؟', 'قديش علينا لزبون أحمد؟', 'قديش إلنا عند مورد أحمد؟', 'قديش عليه مبارح؟',
            'How much does the selected customer owe as of yesterday?', 'شو آخر فاتورة إله؟'] as $text) {
            $this->assertNull($reads->answer(new Company, new User, $text));
        }
    }

    public function test_directional_questions_resolve_the_right_account_for_identical_names(): void
    {
        $this->salesFixtures();
        $this->customer->update(['name_ar' => 'أحمد', 'name_en' => 'Ahmad']);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name_ar' => 'أحمد', 'name_en' => 'Ahmad']);
        $reads = app(AssistantReads::class);
        foreach (['قديش إلنا عند أحمد؟', 'شو عليه أحمد؟', 'How much does Ahmad owe us?'] as $text) {
            $this->assertSame($this->customer->public_id, $reads->answer($this->company, $this->owner, $text)['record']['id']);
        }
        foreach (['قديش علينا لأحمد؟', 'What do we owe Ahmad?'] as $text) {
            $this->assertSame($vendor->public_id, $reads->answer($this->company, $this->owner, $text)['record']['id']);
        }
        $this->expectException(InvalidArgumentException::class);
        $reads->answer($this->company, $this->owner, 'شو رصيد أحمد؟');
    }

    public function test_foreign_selected_record_is_not_resolved_even_with_identical_names(): void
    {
        $this->salesFixtures();
        $foreign = $this->customer->public_id;
        app(CompanyContext::class)->clear();
        $this->salesFixtures();
        $this->expectException(InvalidArgumentException::class);
        app(AssistantReads::class)->answer($this->company, $this->owner, 'شو رصيده؟', ['type' => 'customer', 'public_id' => $foreign]);
    }
}

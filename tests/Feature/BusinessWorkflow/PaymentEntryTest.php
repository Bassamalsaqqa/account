<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessWorkflow;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Livewire\Pages\Purchasing\PaymentForm as SupplierPayment;
use App\Livewire\Pages\Sales\PaymentForm as Collection;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\VendorPayment;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase6\Phase6TestCase;

final class PaymentEntryTest extends Phase6TestCase
{
    /** @return array<string, array{bool}> */
    public static function sides(): array
    {
        return ['collection' => [true], 'supplier' => [false]];
    }

    #[DataProvider('sides')]
    public function test_method_suggests_a_matching_account_but_an_explicit_choice_wins_in_either_batch_order(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $form = $collection ? Collection::class : SupplierPayment::class;
        $otherBank = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_BANK, 'currency_code' => 'USD', 'name_ar' => 'بنك آخر',
        ]);
        $batch = ['payment_method' => 'bank_transfer', 'money_account_id' => $otherBank->id];

        foreach ([['payment_method' => 'bank_transfer'], $batch, array_reverse($batch, true)] as $update) {
            $page = Livewire::test($form, $params)
                ->set('money_account_id', $this->usdCashAccount->id)
                ->set('amount', '12.40')->set('exchange_rate', '3.6000000000')
                ->set('allocations.0.allocated_amount', '43.920000')
                ->set('allocations.0.payment_currency_amount', '12.200000')
                ->set('reference_number', 'TR-42');
            $key = $page->get('idempotency_key');
            $page->update([], $update)
                ->assertSetStrict('money_account_id', $update['money_account_id'] ?? $this->usdBankAccount->id)
                ->assertSetStrict('payment_method', 'bank_transfer')->assertSetStrict('currency_code', 'USD')
                ->assertSetStrict('amount', '12.40')->assertSetStrict('exchange_rate', '')
                ->assertSetStrict('allocations.0.allocated_amount', '43.920000')
                ->assertSetStrict('allocations.0.payment_currency_amount', '12.200000')
                ->assertSetStrict('unallocatedAmount', '0.20')
                ->assertSetStrict('reference_number', 'TR-42')->assertSetStrict('idempotency_key', $key);
        }

        $otherBank->update(['is_active' => false]);
        Livewire::test($form, $params)->set('amount', '17.00')->update([], $batch)
            ->assertSetStrict('money_account_id', null)->assertSetStrict('amount', '17.00')
            ->call('save')->assertHasErrors('money_account_id');
    }

    #[DataProvider('sides')]
    public function test_linked_amount_and_advance_are_separate_from_the_net_account_before_payment(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $party = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $side = $collection ? 'sales' : 'purchasing';

        Livewire::test($form, $party)->set('amount', '7.25')->call('save')->assertHasNoErrors();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test($form, $link)->set('amount', '75.00')
                ->assertSee(__("payment_entry.$side.amount"))->assertSee(__("payment_entry.$side.submit"))
                ->assertSee(__('payment_entry.this_invoice'))->assertSee('25.00 ILS')
                ->set('showPartyBalance', true)->assertSee(__("payment_entry.$side.due"))->assertSee('92.75 ILS')
                ->set('amount', '114.75')->assertSetStrict('allocatedTotal', '100.00')
                ->assertSetStrict('unallocatedAmount', '14.75')
                ->assertSee(__("payment_entry.$side.advance"))->assertSee('14.75 ILS');
            $this->assertSame(1, substr_count($page->html(false), 'type="submit"'));
        }
        $page->call('save')->assertHasNoErrors()->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 2);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_invalid_links_cannot_turn_into_an_unrelated_advance_or_be_retargeted(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $field = $collection ? 'customer_id' : 'vendor_id';
        $source = $collection ? 'invoice_id' : 'purchase_id';
        $party = $document->getAttribute($field);
        $otherParty = $collection ? $this->invoice('ILS', '1')->customer_id
            : app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_ar' => 'مورد آخر'])->id;

        foreach ([[$field => $otherParty, $source => $document->id], [$field => $party, $source => 999999]] as $params) {
            Livewire::test($form, $params)->assertSee(__('payment_entry.invalid_source'))
                ->assertDontSeeHtml('type="submit"')->set('amount', '22')->call('save')->assertHasErrors('allocations');
        }
        Livewire::test($form, [$source => $document->id])->set($field, $otherParty)->assertForbidden();

        $page = Livewire::test($form, [$field => $party])->set('amount', '12.50')->set('notes', 'Draft')
            ->set('allocations.0.allocated_amount', '10.00')->set('showPartyBalance', true);
        $key = $page->get('idempotency_key');
        $page->set($field, $party)->assertSetStrict('allocations.0.allocated_amount', '10.00')
            ->set($field, $otherParty)->assertSetStrict('showPartyBalance', false)
            ->assertSetStrict('amount', '12.50')->assertSetStrict('notes', 'Draft')
            ->assertSetStrict('idempotency_key', $key);
        $this->assertNotContains($document->id, array_column($page->get('allocations'), $collection ? 'sales_invoice_id' : 'purchase_id'));
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }

    #[DataProvider('sides')]
    public function test_invalid_rate_and_check_method_have_local_errors_and_do_not_post(bool $collection): void
    {
        $document = $collection ? $this->invoice() : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '14.00')
            ->set('exchange_rate', '3x')->assertHasErrors('exchange_rate')->assertSee(__('payment_entry.rate_error'))
            ->set('exchange_rate', '3.5')
            ->update([], ['payment_method' => 'check', 'money_account_id' => $this->usdBankAccount->id])
            ->set('exchange_rate', '3.5')
            ->call('save')->assertHasErrors('payment_method')->assertSee(__('payment_entry.check_error'))
            ->assertSetStrict('amount', '14.00');
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }

    #[DataProvider('sides')]
    public function test_balance_and_fx_are_redacted_then_revoked_entry_access_blocks_submission(bool $collection): void
    {
        $document = $collection ? $this->invoice() : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $permission = $collection ? 'money.receipt.create' : 'money.vendor_payment.create';
        $actor = $this->customActor($collection ? [$permission] : [$permission, 'purchasing.cost.view']);
        $this->activate($actor);
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '25.00')
            ->set('exchange_rate', '3.65')->set('allocations.0.allocated_amount', '25.00')
            ->call('recalculateAllocations')->set('showPartyBalance', true)
            ->assertSetStrict('allocations.0.preview_fx', null)->assertDontSee(__('money.fx_preview'))
            ->assertDontSeeHtml('data-party-balance')->assertViewHas('partyBalances', []);
        $actor->roles->firstOrFail()->revokePermissionTo($permission);
        $page->call('save')->assertForbidden();
        $this->assertSame(0, $collection ? CustomerPayment::count() : VendorPayment::count());
    }

    #[DataProvider('sides')]
    public function test_a_linked_form_cannot_be_submitted_after_switching_company(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params);
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        setPermissionsTeamId($other->id);
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $page->call('save')->assertForbidden();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }
}

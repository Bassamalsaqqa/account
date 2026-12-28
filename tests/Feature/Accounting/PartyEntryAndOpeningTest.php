<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Livewire\Pages\Accounting\OpeningTradeBalanceEntry;
use App\Livewire\Pages\Customers\CustomerDetail;
use App\Livewire\Pages\Customers\CustomerForm;
use App\Livewire\Pages\Customers\CustomerIndex;
use App\Livewire\Pages\Purchasing\VendorDetail;
use App\Livewire\Pages\Purchasing\VendorForm;
use App\Livewire\Pages\Purchasing\VendorIndex;
use App\Models\Customer;
use App\Models\OpeningTradeItem;
use App\Models\Vendor;
use App\Services\Search\GlobalSearch;
use App\Services\Search\SearchableSelectorService;
use App\Support\Tenancy\CompanyContext;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase8\TradeTestCase;

final class PartyEntryAndOpeningTest extends TradeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->activateUser($this->owner);
    }

    /** @return list<array{string, string}> */
    public static function parties(): array
    {
        return [['customer', 'ar'], ['vendor', 'ar'], ['customer', 'en'], ['vendor', 'en']];
    }

    #[DataProvider('parties')]
    public function test_name_alone_saves_and_both_names_and_the_phone_find_the_same_party(string $side, string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session(['locale' => $locale]);
        app()->setLocale($locale);
        $customer = $side === 'customer';
        $name = $locale === 'ar' ? 'أمـل للتجارة' : 'Amal Trading';
        $form = Livewire::test($customer ? CustomerForm::class : VendorForm::class);
        $form->assertSeeInOrder([
            $customer ? "customer-name-{$locale}" : "vendor-name_{$locale}",
            __('parties.mobile_optional'), 'type="submit"', "{$side}-name-translation",
        ], false);
        $this->assertSame(1, substr_count($form->html(false), 'type="submit"'));
        $form->call('save')->assertHasErrors(['name_'.$locale])
            ->set('name_'.$locale, $name)->call('save')->assertHasNoErrors();

        $party = ($customer ? Customer::query() : Vendor::query())->where('name_'.$locale, $name)->sole();
        $this->assertNull($party->phone);
        $form->assertRedirect(route($side.'s.show', $party->public_id));
        $party->update(['name_ar' => 'أمـل للتجارة', 'name_en' => 'Amal Trading', 'phone' => '0591234567']);
        $page = Livewire::test($customer ? CustomerIndex::class : VendorIndex::class)
            ->assertSee(__('parties.search'));
        foreach (['امل', 'Amal', '912345'] as $term) {
            $page->set('search', $term)->assertSee(route($side.'s.show', $party->public_id));
        }
        $page->set('search', '%')->assertDontSee(route($side.'s.show', $party->public_id));
        $party->update(['phone' => '059-123 4567']);
        $page->set('search', '٠٥٩١٢٣٤')->assertSee(route($side.'s.show', $party->public_id));
        $matches = app(GlobalSearch::class)->search('۰۵۹ ۱۲۳-۴۵');
        $this->assertContains($party->public_id, array_column($matches[$side] ?? [], 'public_id'));
        $items = app(SearchableSelectorService::class)->search($this->company, $this->owner, $side, '٠٥٩١٢٣٤');
        $this->assertContains((string) $party->id, array_column($items['items'], 'id'));
        $page->set('search', '05%123')->assertDontSee(route($side.'s.show', $party->public_id));
    }

    #[DataProvider('parties')]
    public function test_linked_opening_returns_to_the_party_and_matches_the_statement_without_a_new_invoice(string $side, string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session(['locale' => $locale]);
        app()->setLocale($locale);
        $customer = $side === 'customer';
        $party = $customer ? $this->defaultCustomer : $this->vendor;
        $detail = $customer ? CustomerDetail::class : VendorDetail::class;
        $params = ['publicId' => $party->public_id];
        $query = [$side => $party->public_id];
        $return = route($side.'s.show', $params);
        Livewire::test($detail, $params)
            ->assertSee(route('accounting.opening-balances.trade', $query))
            ->assertSee(__('parties.'.$side.'_opening'));
        $form = Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
            ->assertSet('side', $side)->assertSet('party_id', $party->id)
            ->assertSee($return)->assertSee($party->displayName())
            ->assertDontSee('party_combobox', false)->assertDontSee('tab-opening-', false)
            ->assertSet('opening_date', '2026-10-15')
            ->assertSeeInOrder(['id="opening-date"', 'id="opening-amount"', '<details'], false);
        $form->set('amount', '47.32')->set('opening_date', '')->call('save')
            ->assertHasErrors(['opening_date'])->assertSet('amount', '47.32');
        $this->assertDatabaseCount('opening_trade_items', 0);
        $key = $form->get('formIdempotencyKey');
        $form->set('opening_date', '2026-01-04')->call('save')->assertHasNoErrors()->assertRedirect($return);
        // A retry after a lost response must return to the same record without adding the balance twice.
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
            ->set('formIdempotencyKey', $key)->set('amount', '47.32')->set('opening_date', '2026-01-04')
            ->call('save')->assertHasNoErrors()->assertRedirect($return);
        $item = OpeningTradeItem::query()->sole();
        $this->assertSame($party->id, $item->getAttribute($side.'_id'));
        $this->assertSame($party->name_ar, $item->party_snapshot['name_ar']);
        $this->assertSame('2026-01-04', $item->opening_date->toDateString());
        $this->assertSame('47.320000', $item->amount_currency);
        $this->assertNotNull($item->posting_batch_id);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('purchases', 0);
        Livewire::test($detail, $params)->assertSee(__('parties.'.$side.'_balance.1'))
            ->assertSee('47.32 ILS')->set('activeTab', 'statement')
            ->assertViewHas('statementData', fn ($data) => $data['currencies']['ILS']['closing_balance'] === '47.32');
    }

    public function test_credits_have_opposite_directions_and_supplier_balances_stay_server_restricted(): void
    {
        $payment = [
            'money_account_id' => $this->ilsCashAccount->id, 'payment_date' => '2026-10-01',
            'payment_method' => 'cash', 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'amount' => '65.43', 'allocations' => [],
        ];
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, $payment + [
            'customer_id' => $this->defaultCustomer->id, 'idempotency_key' => 'customer-advance',
        ]);
        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, $payment + [
            'vendor_id' => $this->vendor->id, 'idempotency_key' => 'vendor-advance',
        ]);
        foreach ([
            [CustomerIndex::class, CustomerDetail::class, $this->defaultCustomer, 'customer'],
            [VendorIndex::class, VendorDetail::class, $this->vendor, 'vendor'],
        ] as [$index, $detail, $party, $side]) {
            foreach ([Livewire::test($index), Livewire::test($detail, ['publicId' => $party->public_id])] as $page) {
                $page->assertSee(__('parties.'.$side.'_balance.-1'))->assertSee('-65.43 ILS');
            }
        }
        $this->activateUser($this->customActor(['vendors.view', 'vendors.manage', 'purchasing.cost.view']));
        Livewire::test(VendorIndex::class)->assertViewHas('currencyBalances', [])->assertDontSee('65.43');
        Livewire::test(VendorDetail::class, ['publicId' => $this->vendor->public_id])
            ->assertDontSee('65.43')->assertDontSee(__('parties.vendor_opening'));
        Livewire::withQueryParams(['vendor' => $this->vendor->public_id])->test(OpeningTradeBalanceEntry::class)
            ->assertForbidden();
    }

    public function test_supplier_link_checks_supplier_permissions_without_requiring_customer_management(): void
    {
        $query = ['vendor' => $this->vendor->public_id];
        $permissions = ['vendors.view', 'vendors.manage', 'settings.accounting.manage'];
        $this->activateUser($this->customActor($permissions));
        Livewire::test(VendorDetail::class, ['publicId' => $this->vendor->public_id])
            ->assertDontSee(__('parties.vendor_opening'));
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)->assertForbidden();
        $this->activateUser($this->customActor([...$permissions, 'purchasing.cost.view']));
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
            ->assertOk()->assertSet('party_id', $this->vendor->id)->assertSet('side', 'vendor');
    }

    public function test_customer_link_is_hidden_without_accounting_access_and_rechecked_before_posting(): void
    {
        $query = ['customer' => $this->defaultCustomer->public_id];
        $member = $this->customActor(['customers.view', 'customers.manage', 'settings.accounting.manage']);
        $this->activateUser($member);
        $form = Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)->set('amount', '12.34');
        $member->roles()->firstOrFail()->revokePermissionTo('settings.accounting.manage');
        $form->call('save')->assertForbidden();
        Livewire::test(CustomerDetail::class, ['publicId' => $this->defaultCustomer->public_id])
            ->assertDontSee(route('accounting.opening-balances.trade', $query));
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)->assertForbidden();
        $this->assertDatabaseCount('opening_trade_items', 0);
    }

    public function test_managers_without_directory_access_return_to_the_same_edit_form(): void
    {
        $this->activateUser($this->customActor(['customers.manage', 'vendors.manage', 'settings.accounting.manage', 'purchasing.cost.view']));
        foreach ([
            ['customer', CustomerForm::class, $this->defaultCustomer],
            ['vendor', VendorForm::class, $this->vendor],
        ] as [$side, $component, $party]) {
            $query = [$side => $party->public_id];
            $return = route($side.'s.edit', $party->public_id);
            Livewire::test($component, ['publicId' => $party->public_id])
                ->assertSee(route('accounting.opening-balances.trade', $query))
                ->assertDontSee(route($side.'s.show', $party->public_id).'"', false)
                ->call('save')->assertHasNoErrors()->assertRedirect($return);
            Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
                ->assertSee($return)->set('amount', '9.12')->call('save')->assertHasNoErrors()->assertRedirect($return);
        }
    }

    public function test_linked_identity_cannot_be_swapped_or_resolved_from_another_company(): void
    {
        $query = ['customer' => $this->defaultCustomer->public_id];
        $other = Customer::create(['company_id' => $this->company->id, 'name_en' => 'Different customer']);
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
            ->set('party_id', $other->id)->assertForbidden();
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)
            ->set('side', 'vendor')->assertForbidden();
        Livewire::withQueryParams($query + ['vendor' => $this->vendor->public_id])
            ->test(OpeningTradeBalanceEntry::class)->assertNotFound();
        $other->update(['active' => false]);
        Livewire::withQueryParams(['customer' => $other->public_id])->test(OpeningTradeBalanceEntry::class)->assertNotFound();

        $form = Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)->set('amount', '10.00');
        app(CompanyContext::class)->clear();
        $foreign = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($foreign, $this->owner);
        session(['active_company_id' => $foreign->id]);
        $form->call('save')->assertForbidden();
        Livewire::withQueryParams($query)->test(OpeningTradeBalanceEntry::class)->assertNotFound();
        Livewire::withQueryParams(['vendor' => $this->vendor->public_id])->test(OpeningTradeBalanceEntry::class)->assertNotFound();
        $this->assertDatabaseCount('opening_trade_items', 0);
    }
}

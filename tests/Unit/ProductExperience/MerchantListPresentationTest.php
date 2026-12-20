<?php

declare(strict_types=1);

namespace Tests\Unit\ProductExperience;

use App\Models\Check;
use App\Models\MoneyAccount;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MerchantListPresentationTest extends TestCase
{
    public static function locales(): array
    {
        return [['en'], ['ar']];
    }

    #[DataProvider('locales')]
    public function test_compact_rows_have_one_labelled_disclosure_and_matching_panel(string $locale): void
    {
        app()->setLocale($locale);
        $template = <<<'BLADE'
            <x-compact-mobile-row :row-id="$rowId" :has-details="$enabled">
                <x-slot:primary><a href="/customer">Customer</a></x-slot:primary>
                <x-slot:subtitle><bdi dir="ltr">C-12345678901234567890</bdi></x-slot:subtitle>
                <x-slot:details>More information</x-slot:details>
            </x-compact-mobile-row>
        BLADE;

        $html = Blade::render($template, ['rowId' => null, 'enabled' => true]);
        $this->assertSame(1, substr_count($html, '<button'));
        $this->assertStringContainsString(__('mobile.view_details'), strip_tags($html));
        $this->assertStringContainsString(':aria-expanded="expanded.toString()"', $html);
        $this->assertStringContainsString(':aria-controls="$id(\'mobile-row-details\')"', $html);
        $this->assertStringContainsString(':id="$id(\'mobile-row-details\')"', $html);
        $this->assertStringContainsString('C-12345678901234567890', $html);

        $fixed = Blade::render($template, ['rowId' => 'party-42', 'enabled' => true]);
        $this->assertStringContainsString('aria-controls="party-42"', $fixed);
        $this->assertStringContainsString('id="party-42"', $fixed);
        $disabled = Blade::render($template, ['rowId' => null, 'enabled' => false]);
        $this->assertStringNotContainsString('<button', $disabled);
        $this->assertStringNotContainsString('More information', $disabled);
    }

    #[DataProvider('locales')]
    public function test_quote_and_return_cells_use_snapshot_units_and_keep_fractional_quantities(string $locale): void
    {
        app()->setLocale($locale);
        $line = (object) [
            'item_description' => 'Sample', 'quantity' => '123.000000123000', 'unit_price' => '1234.50',
            'unit_name_en' => 'box', 'unit_name_ar' => 'صندوق',
        ];
        $quote = Blade::render('<x-sales-line-cells :line="$line" currency="ILS" sku="SKU-12345678901234567890" />', compact('line'));
        $this->assertSame(2, substr_count($quote, '123.000000123&nbsp;'));
        $this->assertSame(2, substr_count($quote, $locale === 'en' ? 'box' : 'صندوق'));
        $this->assertSame(2, substr_count($quote, '1,234.50'));
        $this->assertStringContainsString('SKU-12345678901234567890', $quote);
        $this->assertStringContainsString(__('sales.quantity'), $quote);

        $line->{'unit_name_'.$locale} = null;
        $return = Blade::render('<x-sales-line-cells :line="$line" currency="ILS" returned />', compact('line'));
        $this->assertSame(2, substr_count($return, $locale === 'en' ? 'صندوق' : 'box'));
        $this->assertStringContainsString(__('sales.returned_quantity'), $return);
        $this->assertStringNotContainsString('merchant-line-sku', $return);
    }

    #[DataProvider('locales')]
    public function test_money_lists_keep_one_detail_link_and_explicit_direction_date_and_amounts(string $locale): void
    {
        app()->setLocale($locale);
        $this->stubMoneyNavigation();

        $transfer = (object) [
            'public_id' => 'transfer-1', 'transfer_number' => 'TRF-2026-00000000000000012',
            'transfer_date' => Carbon::parse('2026-12-18'), 'is_reversed' => true,
            'from_amount' => '1250.300000', 'from_currency_code' => 'USD',
            'to_amount' => '4000.000000', 'to_currency_code' => 'ILS',
        ];
        $html = view('livewire.pages.money.transfer-index', [
            'transfers' => new LengthAwarePaginator([$transfer], 1, 50), 'canCreate' => false,
        ])->render();
        $this->assertSame(1, substr_count($html, route('money.transfers.show', 'transfer-1')));
        $this->assertStringContainsString($transfer->transfer_number, $html);
        $this->assertStringContainsString('2026-12-18', $html);
        $this->assertStringContainsString(__('money.reversed'), $html);
        $this->assertStringContainsString(__('refinement_lists.open'), strip_tags($html));
        $this->assertMatchesRegularExpression('/'.__('money.from_amount').'.*1,250\.30 USD.*'.__('money.to_amount').'.*4,000\.00 ILS/s', $html);

        $check = (new Check)->setRawAttributes([
            'public_id' => 'check-1', 'check_number' => 'CHECK-2026-00000000000000012',
            'direction' => 'incoming', 'status' => 'received', 'due_date' => '2026-12-31',
            'party_snapshot' => json_encode(['name' => 'Party <name>']),
            'amount' => '0.00', 'currency_code' => 'JOD',
        ]);
        $html = view('livewire.pages.money.check-index', [
            'checks' => new LengthAwarePaginator([$check], 1, 50), 'errors' => new ViewErrorBag,
            'canIncoming' => false, 'canOutgoing' => false, 'canViewOutgoing' => false,
            'attention' => '', 'direction' => '', 'status' => '', 'search' => '', 'dateFrom' => '', 'dateTo' => '',
        ])->render();
        $this->assertSame(1, substr_count($html, route('money.checks.show', 'check-1')));
        $this->assertStringContainsString($check->check_number, $html);
        $this->assertStringContainsString('Party &lt;name&gt;', $html);
        $this->assertStringContainsString('2026-12-31', $html);
        $this->assertStringContainsString('0.00 JOD', $html);
        $this->assertStringNotContainsString('truncate', str($html)->after('class="money-list-row')->before('</a>')->toString());
    }

    #[DataProvider('locales')]
    public function test_current_balances_show_each_currency_once_and_keep_the_recorded_base_when_native_is_unknown(string $locale): void
    {
        app()->setLocale($locale);
        $account = ['name' => 'Till', 'account_type' => 'cash', 'base_currency_code' => 'ILS', 'is_active' => true];
        $html = $this->moneyOverview(['type' => null, 'accounts' => [
            $account + ['public_id' => 'cash-1', 'currency_code' => 'ILS', 'balance_currency' => '-3225.000000', 'balance_base' => '-3225.00', 'currency_balance_available' => true],
            $account + ['public_id' => 'cash-2', 'currency_code' => 'USD', 'balance_currency' => '0.00', 'balance_base' => '0.00', 'currency_balance_available' => true],
            $account + ['public_id' => 'cash-3', 'currency_code' => 'JOD', 'balance_currency' => null, 'balance_base' => '447.50', 'currency_balance_available' => false],
        ]]);

        $this->assertSame(1, substr_count($html, '-3,225.00 ILS'));
        $this->assertSame(2, substr_count($html, __('money.base_value')));
        $this->assertStringContainsString('0.00 USD', $html);
        $this->assertStringContainsString('0.00 ILS', $html);
        $this->assertStringContainsString('447.50 ILS', $html);
        $this->assertStringContainsString(__('money.native_unavailable'), $html);
        $this->assertStringNotContainsString('0.00 JOD', $html);
        $this->assertStringContainsString(route('money.accounts.show', 'cash-1'), $html);
    }

    #[DataProvider('locales')]
    public function test_daily_row_names_the_closing_balance_before_expansion_and_keeps_restricted_days_private(string $locale): void
    {
        app()->setLocale($locale);
        $day = [
            'name' => 'Till', 'public_id' => 'till', 'currency_code' => 'USD', 'base_currency_code' => 'ILS',
            'is_available' => true, 'currency_available' => true,
            'opening_currency' => '12.000000', 'opening_base' => '42.000000',
            'inflow_currency' => '0.000000', 'inflow_base' => '0.000000',
            'outflow_currency' => '17.000000', 'outflow_base' => '59.500000',
            'closing_currency' => '-5.000000', 'closing_base' => '-17.500000',
        ];
        $html = $this->moneyOverview(['dailySummaries' => [
            $day, ['public_id' => 'restricted', 'is_available' => false, 'closing_base' => '98465.00'] + $day,
        ]]);

        $closing = str($html)->after('<td class="td-end')->before('</td>')->toString();
        $this->assertStringContainsString(__('money.closing_balance'), strip_tags($closing));
        $this->assertStringContainsString('-5.00 USD', $closing);
        $this->assertStringContainsString(__('money.base_value'), $closing);
        $this->assertStringContainsString('-17.50 ILS', $closing);
        $this->assertStringContainsString('data-row-details-toggle', $closing);
        foreach (['opening_balance' => '12.00 USD', 'daily_inflows' => '0.00 USD', 'daily_outflows' => '17.00 USD'] as $key => $amount) {
            $cell = str($html)->after('data-label="'.__('money.'.$key).'"')->before('</td>');
            $this->assertStringContainsString($amount, $cell->toString());
        }
        $this->assertStringContainsString(__('money.daily_activity_restricted'), $html);
        $this->assertStringNotContainsString('98,465.00', $html);
        $this->assertStringNotContainsString('98465', $html);
    }

    #[DataProvider('locales')]
    public function test_recent_money_direction_follows_the_recorded_side_even_for_reversals_and_base_only_lines(string $locale): void
    {
        app()->setLocale($locale);
        $receipt = [
            'account_public_id' => 'till', 'name_ar' => 'الصندوق', 'name_en' => 'Till',
            'posting_date' => '2026-12-17', 'description' => 'Receipt', 'transaction_amount' => '10.000000',
            'transaction_currency_code' => 'ILS', 'debit_base' => '10.00', 'credit_base' => '0.000000',
        ];
        $html = $this->moneyOverview(['sourceLinks' => [1 => '/receipt-1'], 'activity' => [
            (object) (['id' => 1] + $receipt),
            (object) (['id' => 2, 'reversal_of_id' => 1, 'debit_base' => '0.000000', 'credit_base' => '10.00'] + $receipt),
            (object) (['id' => 3, 'transaction_currency_code' => 'USD', 'debit_base' => '35.50'] + $receipt),
            (object) (['id' => 4, 'transaction_currency_code' => null, 'transaction_amount' => null,
                'debit_base' => '0', 'credit_base' => '7.65'] + $receipt),
            (object) (['id' => 5, 'transaction_currency_code' => 'USD', 'transaction_amount' => '0.000000', 'debit_base' => '0.000001'] + $receipt),
            (object) (['id' => 6, 'transaction_currency_code' => null, 'debit_base' => '45.67'] + $receipt),
            (object) (['id' => 7, 'transaction_amount' => null, 'debit_base' => '0.00', 'credit_base' => '0.00'] + $receipt),
            (object) (['id' => 8, 'debit_base' => '10.01'] + $receipt),
        ]]);
        $rows = explode('</article>', str($html)->after('<article')->toString());
        $this->assertStringContainsString($locale === 'ar' ? 'دخل إلى الحساب' : 'Money in', $rows[0]);
        $this->assertStringContainsString($locale === 'ar' ? 'خرج من الحساب' : 'Money out', $rows[1]);
        foreach (['in', 'out', 'in', 'out', 'in', 'in'] as $i => $direction) {
            $this->assertStringContainsString(__('money.'.$direction), strip_tags($rows[$i]));
            $this->assertStringNotContainsString(__('money.'.($direction === 'in' ? 'out' : 'in')), strip_tags($rows[$i]));
            $this->assertStringNotContainsString(' / ', strip_tags($rows[$i]));
        }
        $this->assertStringContainsString('href="/receipt-1"', $rows[0]);
        $this->assertStringContainsString(route('money.accounts.show', 'till'), $rows[0]);
        $this->assertSame(1, substr_count($rows[0], '10.00 ILS'));
        $this->assertSame(1, substr_count($rows[1], '10.00 ILS'));
        $this->assertStringContainsString('10.00 USD', $rows[2]);
        $this->assertStringContainsString(__('money.base_value'), $rows[2]);
        $this->assertStringContainsString('35.50 ILS', $rows[2]);
        $this->assertStringContainsString('7.65 ILS', $rows[3]);
        $this->assertStringContainsString('0.00 USD', $rows[4]);
        $this->assertStringContainsString(__('money.currency_unknown'), $rows[5]);
        $this->assertStringNotContainsString('10.00 ILS', $rows[5]);
        $this->assertStringContainsString('45.67 ILS', $rows[5]);
        $this->assertStringContainsString(__('money.in'), $rows[6]);
        $this->assertStringContainsString(__('money.out'), $rows[6]);
        $this->assertSame(2, substr_count($rows[6], '0.00 ILS'));
        $this->assertStringContainsString(__('money.transaction'), $rows[7]);
        $this->assertStringContainsString('10.00 ILS', $rows[7]);
        $this->assertStringContainsString(__('money.base_value'), $rows[7]);
        $this->assertStringContainsString('10.01 ILS', $rows[7]);
    }

    #[DataProvider('locales')]
    public function test_base_account_shows_current_balance_movement_and_running_balance_once_each(string $locale): void
    {
        app()->setLocale($locale);
        $this->stubMoneyNavigation();
        view()->share('errors', new ViewErrorBag);
        $row = (object) [
            'id' => 1, 'description' => 'Transfer', 'posting_date' => '2026-12-17',
            'transaction_amount' => '12.000000', 'transaction_currency_code' => 'ILS',
            'debit_base' => '0.00', 'credit_base' => '12.00', 'running_base' => '-5.00',
        ];
        $html = view('livewire.pages.money.account-detail', [
            'account' => (new MoneyAccount)->setRawAttributes(['name_ar' => 'الصندوق', 'currency_code' => 'ILS']),
            'balance' => ['balance_base' => '15.000000', 'base_currency_code' => 'ILS', 'balance_currency' => '15.00'],
            'dailySummary' => ['name' => 'Cash', 'currency_code' => 'ILS', 'public_id' => 'account-1', 'is_available' => false],
            'selectedDate' => '2026-12-17', 'today' => '2026-12-18', 'sourceLinks' => [],
            'movements' => new LengthAwarePaginator([$row], 1, 50),
        ])->render();
        foreach (['15.00 ILS', '12.00 ILS', '-5.00 ILS'] as $amount) {
            $this->assertSame(1, substr_count($html, $amount));
            $this->assertMatchesRegularExpression('/<bdi dir="ltr" class="[^"]*tabular-nums[^"]*">'.preg_quote($amount, '/').'<\/bdi>/', $html);
        }
        $this->assertStringContainsString(__('money.out'), str($html)->after(__('money.movements'))->toString());
        $this->assertStringContainsString(__('money.running_balance'), $html);
        $this->assertStringNotContainsString(__('money.source'), $html);
    }

    #[DataProvider('locales')]
    public function test_movement_rows_name_running_balances_without_filling_in_unavailable_values(string $locale): void
    {
        app()->setLocale($locale);
        $this->stubMoneyNavigation();
        view()->share('errors', new ViewErrorBag);
        $movement = [
            'description' => 'Receipt', 'posting_date' => '2026-12-17',
            'transaction_amount' => '10.000000', 'transaction_currency_code' => 'USD',
            'debit_base' => '35.500000', 'credit_base' => '0.000000',
        ];
        $rows = [
            (object) ($movement + ['id' => 1, 'running_base' => null]),
            (object) ($movement + ['id' => 2, 'running_base' => '-23.456000', 'unknown_currency_lines' => 1, 'known_running_currency' => '9999.99']),
            (object) ($movement + ['id' => 3, 'running_base' => '45.000000', 'unknown_currency_lines' => 0, 'known_running_currency' => '15.000000']),
        ];
        $html = view('livewire.pages.money.account-detail', [
            'account' => (new MoneyAccount)->setRawAttributes(['name_ar' => 'الصندوق', 'currency_code' => 'USD']),
            'balance' => ['balance_base' => '45.00', 'base_currency_code' => 'ILS', 'balance_currency' => '15.00'],
            'dailySummary' => ['name' => 'Cash', 'currency_code' => 'USD', 'public_id' => 'account-1', 'is_available' => false],
            'selectedDate' => '2026-12-17', 'today' => '2026-12-17', 'sourceLinks' => [1 => '/receipt-1'],
            'movements' => new LengthAwarePaginator($rows, 101, 50, 2, ['pageName' => 'movements']),
        ])->render();
        $this->assertSame(3, substr_count($html, __('money.running_base')));
        $movements = str($html)->after(__('money.movements'))->toString();
        $this->assertSame(3, substr_count($movements, __('money.in')));
        $this->assertStringNotContainsString(__('money.out'), $movements);
        $this->assertSame(2, substr_count($html, __('money.unavailable').' USD'));
        $this->assertStringNotContainsString('9,999.99', $html);
        $this->assertStringNotContainsString('9999.99', $html);
        $this->assertStringContainsString('-23.46 ILS', $html);
        $this->assertStringContainsString('35.50 ILS', $html);
        $this->assertStringContainsString('href="/receipt-1"', $html);
        $this->assertStringContainsString('aria-controls="movement-details-1"', $html);
        $this->assertStringContainsString('id="movement-details-1"', $html);
        $this->assertStringContainsString("previousPage('movements')", $html);
        $this->assertStringContainsString("nextPage('movements')", $html);
    }

    private function moneyOverview(array $data): string
    {
        $this->stubMoneyNavigation();
        view()->share('errors', new ViewErrorBag);

        return view('livewire.pages.money.overview', $data + [
            'type' => 'cash', 'company' => (object) ['base_currency_code' => 'ILS'],
            'accounts' => [], 'checkSummary' => [], 'dueSoon' => collect(), 'activity' => [], 'sourceLinks' => [],
            'dailySummaries' => [], 'selectedDate' => '2026-12-17', 'today' => '2026-12-18',
        ])->render();
    }

    private function stubMoneyNavigation(): void
    {
        $context = $this->createStub(CompanyContext::class);
        $context->method('companyId')->willReturn(1);
        $this->app->instance(CompanyContext::class, $context);
    }
}

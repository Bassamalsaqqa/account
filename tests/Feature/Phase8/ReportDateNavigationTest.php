<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Application\Reporting\Presentation\ReportRegistry;
use App\Livewire\Pages\Reporting\Dashboard;
use App\Livewire\Pages\Reporting\ReportHub;
use App\Livewire\Pages\Reporting\ReportView;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

final class ReportDateNavigationTest extends Phase8TestCase
{
    private const DATES = ['from' => '2026-12-01', 'to' => '2026-12-20'];

    public function test_home_carries_applied_month_to_date_through_the_directory_and_back_across_midnight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 23:59', $this->company->timezone));
        $home = Livewire::test(Dashboard::class)->set('editingDates', true)->set('from', '2026-12-08');
        $dates = $this->linkQuery($home->html(false), '[data-home-reports]');
        $this->assertSame(self::DATES, $dates);
        $home->call('applyPeriod')->assertHasNoErrors();
        $this->assertSame(['from' => '2026-12-08'] + self::DATES, $this->linkQuery($home->html(false), '[data-home-reports]'));

        $this->travel(2)->minutes();
        $hub = Livewire::withQueryParams($dates)->test(ReportHub::class);
        $hub->assertSee('2026-12-01')->assertSee('2026-12-20');
        $query = $this->linkQuery($hub->html(false), '[data-report="sales.summary"] a');
        $page = Livewire::withQueryParams($query)->test(ReportView::class, ['reportKey' => 'sales.summary'])
            ->assertHasNoErrors()->assertSet('appliedFilters.preset', 'custom')
            ->assertSet('appliedFilters.from', '2026-12-01')->assertSet('appliedFilters.to', '2026-12-20');
        $this->assertSame($dates, $this->linkQuery($page->html(false), '[data-report-directory]'));
        $this->assertSame(['filters' => ['preset' => 'custom'] + $dates], $this->linkQuery($page->html(false), '[data-report-receipts]'));
        $export = $this->linkQuery($page->html(false), '[data-report-export]');
        $this->assertSame('2026-12-20', $export['filters']['to']);
    }

    public function test_directory_maps_each_permitted_report_to_its_date_basis_and_preserves_aliases(): void
    {
        $hub = Livewire::withQueryParams(self::DATES)->test(ReportHub::class);
        $html = HTMLDocument::createFromString($hub->html(false), LIBXML_NOERROR, 'UTF-8');
        $current = ['customers.balances', 'vendors.balances'];
        $cutoffs = [
            'sales.unpaid', 'customers.aging', 'customers.overdue', 'purchases.unpaid', 'vendors.aging',
            'inventory.stock', 'inventory.by-warehouse', 'inventory.valuation', 'inventory.low-stock', 'inventory.expiry',
            'money.balances', 'money.cash', 'money.bank', 'money.checks', 'money.incoming-checks', 'money.outgoing-checks',
            'money.due-checks', 'money.returned-checks', 'payroll.advances', 'payroll.outstanding-advances',
        ];
        $definitions = app(ReportRegistry::class)->visible($this->company);
        $this->assertCount(69, $definitions);
        foreach ($definitions as $key => $definition) {
            $query = $this->linkQuery($html, '[data-report="'.$key.'"] a');
            if (in_array($key, $current, true)) {
                $this->assertArrayNotHasKey('filters', $query, $key);
                $this->assertStringContainsString(__('reports.scope_now'), $html->querySelector('[data-report="'.$key.'"]')->textContent);
            } else {
                $dates = in_array($key, $cutoffs, true) ? ['from' => self::DATES['to'], 'to' => self::DATES['to']] : self::DATES;
                $this->assertSame(['preset' => 'custom'] + $dates, $query['filters'], $key);
                if (in_array($key, $cutoffs, true)) {
                    $this->assertStringContainsString(__('reports.at_period_end'), $html->querySelector('[data-report="'.$key.'"]')->textContent);
                }
            }
            if (in_array($key, ['customers.balances', 'money.cash', 'money.due-checks', 'payroll.unpaid', 'customers.statement'], true)) {
                $page = Livewire::withQueryParams($query)->test(ReportView::class, ['reportKey' => $key])->assertHasNoErrors();
                foreach ($definition['defaults'] as $field => $value) {
                    $page->assertSet('appliedFilters.'.$field, $value);
                }
                $this->assertSame(self::DATES, $this->linkQuery($page->html(false), '[data-report-directory]'), $key);
            }
        }
    }

    public function test_arabic_search_aliases_are_attached_to_their_own_report_links(): void
    {
        app()->setLocale('ar');
        $html = HTMLDocument::createFromString(Livewire::test(ReportHub::class)->html(false), LIBXML_NOERROR, 'UTF-8');
        foreach ([
            'inventory.low-stock' => 'stock_search',
            'customers.balances' => 'customer_balances_search',
            'vendors.balances' => 'vendor_balances_search',
        ] as $key => $alias) {
            $link = $html->querySelector('[data-report="'.$key.'"]');
            $this->assertSame(__('reports.'.$alias), $link?->getAttribute('data-aliases'), $key);
        }
    }

    public function test_invalid_directory_dates_require_a_reset_and_standalone_reports_keep_their_defaults(): void
    {
        foreach ([
            ['from' => '2026-01-01'], ['to' => '2026-12-20'], ['from' => ['bad']] + self::DATES,
            ['to' => '2026-02-30', 'from' => '2026-02-01'], ['from' => '2026-12-21'] + self::DATES,
            ['to' => 'tomorrow'] + self::DATES, ['from' => ''] + self::DATES,
        ] as $query) {
            Livewire::withQueryParams($query)->test(ReportHub::class)
                ->assertSee(__('reports.date_range_error'))->assertSee(route('reports.index'))->assertDontSeeHtml('data-report="');
        }
        $plain = Livewire::withQueryParams([])->test(ReportHub::class);
        $this->assertSame([], $this->linkQuery($plain->html(false), '[data-report="sales.summary"] a'));
        Livewire::test(ReportView::class, ['reportKey' => 'sales.summary'])->assertSet('appliedFilters.preset', 'this_month');
    }

    public function test_an_old_or_malformed_directory_range_never_overrides_the_applied_report_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', $this->company->timezone));
        $cutoff = ['from' => '2026-12-19', 'to' => '2026-12-19'];
        foreach ([self::DATES, 'bad', ['from' => ['bad'], 'to' => '2026-12-19']] as $directory) {
            $page = Livewire::withQueryParams(['directory' => $directory, 'filters' => ['preset' => 'custom'] + $cutoff])
                ->test(ReportView::class, ['reportKey' => 'inventory.low-stock'])->assertHasNoErrors();
            $this->assertSame($cutoff, $this->linkQuery($page->html(false), '[data-report-directory]'));
        }
        $page->set('filters.preset', 'today')->call('applyFilters')->assertHasNoErrors();
        $this->assertStringNotContainsString('2026-12-19', $page->viewData('exportUrl'));
        $this->assertSame([], $this->linkQuery($page->html(false), '[data-report-directory]'));
    }

    public function test_sales_links_only_to_the_authorized_applied_receipts_scope_in_both_languages(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'متجر', 'name_en' => 'Shop',
            'active' => true, 'created_by' => $this->owner->id]);
        $shared = ['preset' => 'custom'] + self::DATES + ['customer_id' => (string) $customer->id, 'currency_code' => 'ILS'];
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $question = __('reports.questions.money_receipts');
            Livewire::test(Dashboard::class)->assertSee($question);
            Livewire::test(ReportHub::class)->assertSee($question)->assertSeeHtml('data-aliases="'.__('reports.receipts_search').'"');
            $sales = Livewire::withQueryParams(['filters' => $shared + ['grouping' => 'daily', 'page' => 2, 'warehouse_id' => $this->warehouse->id]])
                ->test(ReportView::class, ['reportKey' => 'sales.summary'])
                ->assertHasNoErrors()->assertSee(__('reports.same_period_receipts'))
                ->assertSee(__('reports.receipts_all_warehouses'))
                ->assertSee(route('reports.show', 'money.receipts'));
            $query = $this->linkQuery($sales->html(false), '[data-report-receipts]');
            $this->assertEquals(['filters' => $shared], $query);
            Livewire::withQueryParams($query)->test(ReportView::class, ['reportKey' => 'money.receipts'])
                ->assertHasNoErrors()->assertSee($question)->assertSet('appliedFilters.to', self::DATES['to']);
            $sales->set('filters.to', '2026-12-05')->assertDontSeeHtml('data-report-receipts')
                ->call('applyFilters')->assertHasNoErrors();
            $this->assertSame('2026-12-05', $this->linkQuery($sales->html(false), '[data-report-receipts]')['filters']['to']);
            $this->assertSame('2026-12-05', $this->linkQuery($sales->html(false), '[data-report-directory]')['to']);
            $sales->set('filters.to', '2026-11-30')->call('applyFilters')
                ->assertHasErrors('filters.to')->assertDontSeeHtml('data-report-receipts');
            $sales->call('resetFilters')->assertHasNoErrors();
            $this->assertSame([], $this->linkQuery($sales->html(false), '[data-report-directory]'));
        }
    }

    public function test_revoking_either_receipt_permission_removes_the_link_and_search_terms(): void
    {
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        foreach (['money.receipt.view', 'reports.money.view'] as $permission) {
            $sales = Livewire::test(ReportView::class, ['reportKey' => 'sales.summary'])->assertSeeHtml('data-report-receipts');
            $role->revokePermissionTo($permission);
            $sales->call('$refresh')->assertHasNoErrors()->assertDontSeeHtml('data-report-receipts')
                ->assertDontSee(__('reports.same_period_receipts'))->assertDontSee(app(ReportRegistry::class)->title('money.receipts'));
            Livewire::test(ReportHub::class)->assertDontSeeHtml('data-report="money.receipts"')
                ->assertDontSee(__('reports.questions.money_receipts'))->assertDontSee(__('reports.receipts_search'));
            Livewire::test(Dashboard::class)->assertDontSeeHtml('data-home-receipts');
            $role->givePermissionTo($permission);
        }
    }

    /** @return array<string,mixed> */
    private function linkQuery(string|HTMLDocument $html, string $selector): array
    {
        $document = is_string($html) ? HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8') : $html;
        $href = $document->querySelector($selector)?->getAttribute('href');
        $this->assertNotEmpty($href, $selector);
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

        return $query;
    }
}

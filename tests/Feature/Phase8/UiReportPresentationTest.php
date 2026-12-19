<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Payroll\PostSalaryEntryAction;
use App\Application\Reporting\DTO\ReportFilters;
use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Exceptions\InvalidReportFilterException;
use App\Application\Reporting\Presentation\DashboardReports;
use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Livewire\Pages\Reporting\ReportHub;
use App\Livewire\Pages\Reporting\ReportView;
use App\Models\Customer;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

final class UiReportPresentationTest extends Phase8TestCase
{
    public function test_pending_filters_never_export_or_page_the_wrong_selection(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::withQueryParams(['filters' => ['preset' => 'today', 'grouping' => 'daily']])
                ->test(ReportView::class, ['reportKey' => 'sales.summary'])
                ->assertSeeHtml('data-report-scope')
                ->assertSeeHtml('data-report-export');
            $this->assertSame([__('reports.grouping') => __('reports.options.daily')], $page->viewData('scope'));
            $page->set('filters.grouping', 'weekly')->call('goToPage', 2)
                ->assertSet('appliedFilters.grouping', 'daily')->assertDontSeeHtml('data-report-export')
                ->assertSee(__('reports.apply_prompt'));
            $page->call('applyFilters')->assertHasNoErrors()->assertSet('appliedFilters.page', 1);
            parse_str((string) parse_url($page->viewData('exportUrl'), PHP_URL_QUERY), $query);
            $this->assertSame('weekly', $query['filters']['grouping']);
            $this->assertSame('2026-10-20', $query['filters']['from']);
            $this->assertSame('2026-10-20', $query['filters']['to']);
            $page->set('filters.preset', 'custom')->call('applyFilters')
                ->assertHasErrors(['filters.from', 'filters.to'])->assertDontSeeHtml('data-report-export');
            $page->call('resetFilters')->assertHasNoErrors()->assertSet('filters.preset', 'this_month');
            $this->assertSame([], $page->viewData('scope'));
        }
    }

    public function test_statement_requires_a_specific_party_and_shows_the_authorized_applied_name(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'متجر النخيل للفواكه والخضراوات والمواد الغذائية',
            'name_en' => 'Palm Grocery', 'active' => true, 'created_by' => $this->owner->id]);
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(ReportView::class, ['reportKey' => 'customers.statement'])
                ->assertSee(__('reports.select_customer_id'))->assertDontSeeHtml('data-report-export')
                ->set('filters.customer_id', (string) $customer->id)->call('applyFilters')
                ->assertHasNoErrors()->assertSeeHtml('data-report-export')
                ->set('selectorSearch.customer_id', 'absent-9999');
            $this->assertStringContainsString($customer->{'name_'.$locale}, $page->viewData('scope')[__('reports.customer_id')]);
            $page->call('resetFilters')->assertDontSeeHtml('data-report-export')->assertSet('selectorSearch', []);
            $this->assertNull($page->viewData('result'));
        }
    }

    public function test_current_balances_never_show_a_default_month_and_malformed_dates_do_not_export(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        foreach (['customers.balances', 'vendors.balances'] as $key) {
            Livewire::test(ReportView::class, ['reportKey' => $key])->assertSee(__('reports.scope_now'))
                ->assertDontSee('2026-10-01')->assertDontSee('2026-10-31');
        }
        Livewire::withQueryParams(['filters' => ['preset' => 'custom', 'from' => ['bad'], 'to' => '2026-09-09']])
            ->test(ReportView::class, ['reportKey' => 'profit'])->assertHasErrors()->assertDontSeeHtml('data-report-export');
    }

    public function test_return_and_money_headings_preserve_currency_context_in_both_languages(): void
    {
        $presenter = app(ReportPresenter::class);
        foreach ([
            'en' => ['Return events', 'Net returns in base currency', 'Total in document currency', 'Records (USD)', 'Balance in account currency'],
            'ar' => ['عدد حركات المرتجعات', 'صافي المرتجعات بالعملة الأساسية', 'الإجمالي بعملة المستند', 'عدد السجلات (USD)', 'الرصيد بعملة الحساب'],
        ] as $locale => $headings) {
            app()->setLocale($locale);
            $returns = $presenter->totals([
                'return_count' => 2,
                'total_returns_base' => '36.00',
                'currencies' => ['USD' => ['total_currency' => '10.00', 'count' => 2]],
            ], 'ILS');
            $money = $presenter->totals(['currency_balances' => ['JOD' => '5.00']], 'ILS');
            $totals = array_merge($returns, $money);
            $this->assertSame($headings, array_column($totals, 'label'));
            $this->assertSame(['', 'ILS', 'USD', '', 'JOD'], array_column($totals, 'currency'));
        }
    }

    public function test_collapsed_report_amount_keeps_row_currency_context(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $columns = [
                ['key' => 'invoice_number', 'label' => 'Invoice', 'type' => 'text'],
                ['key' => 'currency_code', 'label' => __('reports.columns.currency_code'), 'type' => 'text'],
                ['key' => 'outstanding_currency', 'label' => 'Outstanding', 'type' => 'decimal'],
            ];
            $rendered = view('livewire.pages.reporting.report', [
                'result' => new ReportResult('sales.outstanding', [], [], [
                    ['invoice_number' => 'INV-USD', 'currency_code' => 'USD', 'outstanding_currency' => '12.500000'],
                    ['invoice_number' => 'INV-JOD', 'currency_code' => 'JOD', 'outstanding_currency' => '8.750000'],
                ], ['base_currency_code' => 'ILS']),
                'columns' => $columns, 'totals' => [],
                'definition' => ['current' => true, 'required' => [], 'options' => []],
                'options' => [], 'title' => 'Outstanding', 'exportUrl' => 'http://localhost/test',
                'missing' => false, 'company' => $this->company, 'sourceLinks' => [], 'errors' => new ViewErrorBag,
            ])->render();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$rendered);
            $xpath = new \DOMXPath($dom);
            foreach (['USD', 'JOD'] as $index => $currency) {
                $cell = $xpath->query('//tbody/tr['.($index + 1).']/td[contains(@class,"td-end")]')->item(0);
                $this->assertNotNull($cell);
                $this->assertStringContainsString($currency, $cell->textContent);
                $this->assertSame(1, $xpath->query('.//span[not(@x-show)]/bdi[text()="'.$currency.'"]', $cell)->length);
                $currencyLabel = $xpath->query('.//span/bdi[text()="'.$currency.'"]/parent::span', $cell)->item(0);
                $this->assertStringNotContainsString('lg:hidden', $currencyLabel->getAttribute('class'));
            }
        }
    }

    public function test_hub_discovers_all_required_families_and_variants_in_both_languages(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $component = Livewire::test(ReportHub::class);
            $component->assertSee(__('reports.title'));
            $visible = app(ReportRegistry::class)->visible($this->company);
            $this->assertGreaterThanOrEqual(65, count($visible));
            foreach (['sales.by-period', 'customers.statement', 'purchases.price-history', 'vendors.aging', 'inventory.adjustments', 'money.incoming-checks', 'money.due-checks', 'expenses.trend', 'expenses.fuel', 'payroll.outstanding-advances', 'profit'] as $key) {
                $component->assertSee(app(ReportRegistry::class)->title($key));
                $this->assertArrayHasKey($key, $visible);
            }
        }
    }

    public function test_every_registered_report_renders_without_exception_using_valid_required_selections(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل التقارير', 'name_en' => 'Report Customer', 'active' => true, 'created_by' => $this->owner->id]);
        foreach (app(ReportRegistry::class)->visible($this->company) as $key => $definition) {
            $filters = [];
            foreach ($definition['required'] as $field) {
                $filters[$field] = match ($field) {
                    'customer_id' => $customer->id,'vendor_id' => $this->vendor->id,'employee_id' => $this->employee->id,'money_account_id' => $this->ilsCashAccount->id
                };
            }
            $component = Livewire::withQueryParams(['filters' => $filters])->test(ReportView::class, ['reportKey' => $key]);
            $component->assertStatus(200)->assertSee(app(ReportRegistry::class)->title($key));
            $this->assertFalse($component->instance()->getErrorBag()->has('filters'), 'Unexpected report filter failure: '.$key);
        }
    }

    public function test_current_customer_balance_does_not_display_a_historical_filter(): void
    {
        Livewire::test(ReportView::class, ['reportKey' => 'customers.balances'])->assertDontSee('id="report-preset"', false)->assertHasNoErrors();
    }

    public function test_invalid_filter_is_a_form_error_and_financial_result_is_not_public_state(): void
    {
        $component = Livewire::test(ReportView::class, ['reportKey' => 'sales.summary'])->set('filters.customer_id', 'not-a-number')->call('applyFilters');
        $component->assertHasErrors('filters')->assertSee(__('reports.error'));
        $state = $component->instance()->all();
        $this->assertArrayNotHasKey('result', $state);
        $this->assertArrayNotHasKey('totals', $state);
        $this->assertArrayNotHasKey('rows', $state);
    }

    public function test_permission_revocation_closes_an_open_report_and_csv_access(): void
    {
        $component = Livewire::test(ReportView::class, ['reportKey' => 'profit'])->assertStatus(200);
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo('reports.cost.view');
        $component->call('$refresh')->assertStatus(403);
        $this->get(route('reports.export', ['reportKey' => 'profit']))->assertForbidden();
    }

    public function test_restricted_dashboard_does_not_query_denied_financial_domains(): void
    {
        $reader = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $reader->id, 'status' => 'active', 'is_owner' => false]);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'ReportNavigationOnly', 'guard_name' => 'web']);
        $reader->assignRole($role);
        app(CompanyContext::class)->setCompany($this->company, $reader);
        $this->activateUser($reader);
        DB::enableQueryLog();
        $data = app(DashboardReports::class)->read($this->company, 'this_month');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], $data['activity']);
        $this->assertSame([], $data['positions']);
        $this->assertSame([], $data['alerts']);
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/\b(posting_lines|sales_invoices|salary_entries|expenses|stock_movements|checks|customer_payments|vendor_payments)\b/i', $query['query']);
        }
        Livewire::test(ReportHub::class)->assertSee(__('reports.restricted'));
    }

    public function test_snapshot_locale_fallback_and_exact_decimal_presentation(): void
    {
        $presenter = app(ReportPresenter::class);
        $row = ['product_name_ar' => 'هوية تاريخية', 'product_name_en' => null, 'unit_price' => '12.345678', 'quantity' => '1.234', 'amount' => '0.001'];
        app()->setLocale('en');
        $this->assertSame('هوية تاريخية', $presenter->value($row, 'product_name'));
        foreach (['unit_price' => '12.345678', 'quantity' => '1.234', 'amount' => '0.001'] as $key => $value) {
            $this->assertSame($value, $presenter->value($row, $key));
        }
        $result = new ReportResult('inventory.stock', [], [], [['quantity_on_hand' => '1.000000']], ['base_currency_code' => 'ILS']);
        $columns = $presenter->columns([['key' => 'quantity_on_hand', 'type' => 'decimal'], ['key' => 'value_base', 'type' => 'decimal']], $result);
        $this->assertSame(['quantity_on_hand'], array_column($columns, 'key'));
    }

    public function test_columns_remain_stable_when_field_null_on_page_one_and_populated_on_page_two(): void
    {
        $presenter = app(ReportPresenter::class);
        $schema = [
            ['key' => 'document_number', 'type' => 'text'],
            ['key' => 'customer_code', 'type' => 'text'],
            ['key' => 'gross_sales_base', 'type' => 'decimal'],
        ];

        $page1Result = new ReportResult(
            'sales.summary',
            [],
            [],
            [
                ['document_number' => 'INV-001', 'customer_code' => null, 'gross_sales_base' => '100.000000'],
                ['document_number' => 'INV-002', 'customer_code' => null, 'gross_sales_base' => '200.000000'],
            ],
            ['base_currency_code' => 'ILS'],
            ['current_page' => 1, 'per_page' => 2, 'total' => 4, 'last_page' => 2]
        );

        $columns = $presenter->columns($schema, $page1Result);
        $keys = array_column($columns, 'key');
        $this->assertContains('customer_code', $keys, 'Customer code must not be dropped when null on page 1.');

        $page2Row = ['document_number' => 'INV-003', 'customer_code' => 'CUST-001', 'gross_sales_base' => '150.000000'];
        $exported = $presenter->exportRow($page2Row, $columns);
        $this->assertSame('CUST-001', $exported['customer_code']);
    }

    public function test_quantities_counts_and_percentages_are_not_labelled_as_money(): void
    {
        $presenter = app(ReportPresenter::class);
        $totals = [
            'product_count' => 5,
            'quantity_base' => '10.000000',
            'gross_margin' => '0.2500',
            'sales_revenue_base' => '1000.000000',
        ];

        $presented = $presenter->totals($totals, 'ILS');
        $byValue = [];
        foreach ($presented as $item) {
            $byValue[$item['value']] = $item['currency'];
        }

        $this->assertSame('', $byValue['5'], 'Count must not have a currency.');
        $this->assertSame('', $byValue['10.000000'], 'Quantity must not have a currency.');
        $this->assertSame('', $byValue['0.2500'], 'Margin percentage must not have a currency.');
        $this->assertSame('ILS', $byValue['1000.000000'], 'Monetary base amount must have base currency.');
    }

    public function test_native_currency_summary_preserves_currency_identity(): void
    {
        $totals = app(ReportPresenter::class)->totals([
            'currency_totals' => ['USD' => '100.000000', 'JOD' => '0.001000'],
        ], 'ILS');
        $this->assertSame(['USD', 'JOD'], array_column($totals, 'currency'));
    }

    public function test_dashboard_period_link_can_be_changed_by_report_controls(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $component = Livewire::withQueryParams(['filters' => ['period' => [
            'preset' => 'this_month', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'timezone' => $this->company->timezone,
        ]]])->test(ReportView::class, ['reportKey' => 'sales.summary']);
        $component->set('filters.preset', 'custom')->set('filters.from', '2026-09-01')->set('filters.to', '2026-09-30')->call('applyFilters');
        $result = $component->instance()->render()->getData()['result'];
        $this->assertSame('2026-09-01', $result->filters['period']['start_date']);
        $this->assertSame('2026-09-30', $result->filters['period']['end_date']);
    }

    public function test_custom_period_can_switch_back_to_preset(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $component = Livewire::withQueryParams(['filters' => ['preset' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-30']])
            ->test(ReportView::class, ['reportKey' => 'sales.summary']);
        $component->set('filters.preset', 'this_month')->call('applyFilters');
        $result = $component->instance()->render()->getData()['result'];
        $this->assertSame('2026-10-01', $result->filters['period']['start_date']);
        $this->assertSame('2026-10-31', $result->filters['period']['end_date']);
    }

    public function test_payroll_statement_schema_exposes_actual_event_reference_and_native_amount(): void
    {
        app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'recognition_date' => '2026-09-30',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
            'currency_code' => 'USD', 'exchange_rate' => '3.50', 'base_salary' => '100',
            'bonus' => '0', 'deduction' => '0', 'advances' => [], 'idempotency_key' => 'codex-review-salary-perm',
        ]);
        $registry = app(ReportRegistry::class);
        $result = $registry->execute($this->company, 'payroll.statement', [
            'employee_id' => $this->employee->id, 'from' => '2026-09-01', 'to' => '2026-09-30',
        ]);
        $this->assertCount(1, $result->rows);
        $columns = app(ReportPresenter::class)->columns($registry->definition('payroll.statement')['columns'], $result);
        $keys = array_column($columns, 'key');
        $this->assertContains('reference_number', $keys);
        $this->assertContains('amount', $keys);
        $this->assertContains('source_type', $keys);
    }

    public function test_period_preset_change_clears_stale_dates_in_pagination_and_export_url(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $component = Livewire::withQueryParams(['filters' => ['preset' => 'custom', 'from' => '2026-09-01', 'to' => '2026-09-30']])
            ->test(ReportView::class, ['reportKey' => 'sales.summary']);
        $component->set('filters.preset', 'today')->call('applyFilters');
        $viewData = $component->instance()->render()->getData();
        $this->assertStringNotContainsString('2026-09-01', $viewData['exportUrl']);
        $this->assertStringContainsString('today', $viewData['exportUrl']);
    }

    public function test_nested_native_currency_summary_and_ui_rendering_in_ar_and_en(): void
    {
        $presenter = app(ReportPresenter::class);
        $totals = [
            'base_net_sales' => '1000.000000',
            'total_invoices' => 3,
            'currencies' => [
                'USD' => ['net_sales' => '100.000000', 'invoice_count' => 1],
                'JOD' => ['net_sales' => '50.000000', 'invoice_count' => 2],
            ],
        ];

        $presented = $presenter->totals($totals, 'ILS');
        $this->assertSame('1000.000000', $presented[0]['value']);
        $this->assertSame('ILS', $presented[0]['currency']);
        $this->assertSame('3', $presented[1]['value']);
        $this->assertSame('', $presented[1]['currency']);

        $this->assertSame('100.000000', $presented[2]['value']);
        $this->assertSame('USD', $presented[2]['currency']);
        $this->assertSame('1', $presented[3]['value']);
        $this->assertSame('', $presented[3]['currency']);

        $this->assertSame('50.000000', $presented[4]['value']);
        $this->assertSame('JOD', $presented[4]['currency']);
        $this->assertSame('2', $presented[5]['value']);
        $this->assertSame('', $presented[5]['currency']);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $rendered = view('livewire.pages.reporting.report', [
                'result' => new ReportResult('sales.summary', ['period' => ['start_date' => '2026-10-01', 'end_date' => '2026-10-31']], $totals, [], ['base_currency_code' => 'ILS']),
                'columns' => [],
                'totals' => $presented,
                'definition' => ['current' => false, 'required' => [], 'options' => []],
                'options' => [],
                'title' => 'Test Report',
                'exportUrl' => 'http://localhost/test',
                'missing' => false,
                'company' => $this->company,
                'sourceLinks' => [],
                'errors' => new ViewErrorBag,
            ])->render();

            $this->assertStringContainsString('100.00 USD', $rendered);
            $this->assertStringContainsString('50.00 JOD', $rendered);
            $this->assertStringContainsString('1,000.00 ILS', $rendered);
        }
    }

    public function test_bookmarked_explicit_period_freezes_as_custom_and_preserves_dates(): void
    {
        Carbon::setTestNow('2026-11-15 09:00:00');
        $component = Livewire::withQueryParams(['filters' => ['period' => [
            'preset' => 'this_month', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31',
            'timezone' => $this->company->timezone,
        ]]])->test(ReportView::class, ['reportKey' => 'sales.summary']);

        $result = $component->instance()->render()->getData()['result'];
        $this->assertNotNull($result);
        $this->assertSame('2026-10-01', $result->filters['period']['start_date']);
        $this->assertSame('2026-10-31', $result->filters['period']['end_date']);
        $this->assertSame('custom', $component->get('filters.preset'));
        $this->assertSame('2026-10-01', $component->get('filters.from'));
        $this->assertSame('2026-10-31', $component->get('filters.to'));
    }

    public function test_malformed_nested_period_shows_controlled_error_and_no_result(): void
    {
        $component = Livewire::withQueryParams(['filters' => ['period' => [
            'preset' => 'this_month', 'start_date' => 'bad-date', 'end_date' => '2026-10-31',
        ]]])->test(ReportView::class, ['reportKey' => 'sales.summary']);

        $component->assertHasErrors('filters');
        $data = $component->instance()->render()->getData();
        $this->assertNull($data['result']);
        $this->assertEmpty($data['totals']);
    }

    public function test_explicit_bookmark_matching_initial_clock_normalizes_to_custom_and_preserves_after_clock_advances(): void
    {
        Carbon::setTestNow('2026-10-10 12:00:00');
        $component = Livewire::withQueryParams(['filters' => ['period' => [
            'preset' => 'this_month', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31',
            'timezone' => $this->company->timezone,
        ]]])->test(ReportView::class, ['reportKey' => 'sales.summary']);

        $first = $component->instance()->render()->getData()['result'];
        $this->assertNotNull($first);
        $this->assertSame('2026-10-01', $first->filters['period']['start_date']);
        $this->assertSame('2026-10-31', $first->filters['period']['end_date']);
        $this->assertSame('custom', $component->get('filters.preset'));
        $this->assertSame('2026-10-01', $component->get('filters.from'));
        $this->assertSame('2026-10-31', $component->get('filters.to'));

        $firstExportDecoded = urldecode($component->instance()->render()->getData()['exportUrl']);
        $this->assertStringContainsString('filters[from]=2026-10-01', $firstExportDecoded);
        $this->assertStringContainsString('filters[to]=2026-10-31', $firstExportDecoded);
        $this->assertStringContainsString('filters[preset]=custom', $firstExportDecoded);

        Carbon::setTestNow('2026-11-10 12:00:00');
        $component->call('$refresh');
        $next = $component->instance()->render()->getData()['result'];
        $this->assertNotNull($next);
        $this->assertSame('2026-10-01', $next->filters['period']['start_date']);
        $this->assertSame('2026-10-31', $next->filters['period']['end_date']);
        $this->assertSame('custom', $component->get('filters.preset'));
        $this->assertSame('2026-10-01', $component->get('filters.from'));
        $this->assertSame('2026-10-31', $component->get('filters.to'));

        $nextExportDecoded = urldecode($component->instance()->render()->getData()['exportUrl']);
        $this->assertStringContainsString('filters[from]=2026-10-01', $nextExportDecoded);
        $this->assertStringContainsString('filters[to]=2026-10-31', $nextExportDecoded);
        $this->assertStringContainsString('filters[preset]=custom', $nextExportDecoded);
    }

    public function test_nested_period_timezone_metadata_normalizes_to_company_timezone_without_shifting_dates(): void
    {
        $filters = ReportFilters::fromArray($this->company, ['period' => [
            'preset' => 'custom', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31',
            'timezone' => 'Pacific/Honolulu',
        ]]);

        $this->assertSame($this->company->timezone, $filters->period->timezone);
        $this->assertSame('2026-10-01', $filters->period->startDate);
        $this->assertSame('2026-10-31', $filters->period->endDate);

        $dto = new ReportPeriod('custom', '2026-10-01', '2026-10-31', 'America/New_York');
        $filtersDto = ReportFilters::fromArray($this->company, ['period' => $dto]);
        $this->assertSame($this->company->timezone, $filtersDto->period->timezone);
        $this->assertSame('2026-10-01', $filtersDto->period->startDate);
        $this->assertSame('2026-10-31', $filtersDto->period->endDate);

        $this->expectException(InvalidReportFilterException::class);
        ReportFilters::fromArray($this->company, ['period' => [
            'preset' => 'custom', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31',
            'timezone' => 'Invalid/NonExistentZone',
        ]]);
    }

    public function test_overdue_sort_option_is_translated_in_both_locales(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $translated = __('reports.options.overdue_desc');
            $this->assertNotSame('reports.options.overdue_desc', $translated);
            $this->assertNotSame('', trim($translated));

            $component = Livewire::test(ReportView::class, ['reportKey' => 'customers.overdue']);
            $component->assertSee($translated);
            $component->assertDontSee('reports.options.overdue_desc');
        }
    }

    public function test_screen_totals_prioritize_the_question_without_changing_the_source(): void
    {
        $presenter = app(ReportPresenter::class);
        $source = [
            'gross_sales_base' => '116.000000', 'tax_inclusive_sales_base' => '116.000000',
            'commercial_net_sales_base' => '104.400000', 'revenue_base' => '90.000000',
            'discounts_base' => '0.000000', 'returns_base' => '11.600000', 'net_sales_base' => '90.000000',
            'tax_base' => '14.400000', 'original_invoice_count' => 1, 'average_invoice_base' => '116.000000',
            'currencies' => ['USD' => ['net_sales' => '25.000000', 'invoice_count' => 1]],
        ];
        foreach (['ar', 'en'] as $language) {
            app()->setLocale($language);
            $report = new ReportResult('sales.summary', [], $source, [], ['base_currency_code' => 'ILS']);
            $lines = $presenter->screenTotals($report, 'ILS');
            $this->assertSame($source, $report->totals);
            $this->assertSame(__('reports.sales_answer'), $lines[0]['label']);
            $this->assertSame(['104.400000', '11.600000', '1'], array_slice(array_column($lines, 'value'), 0, 3));
            $this->assertCount(10, $lines);
            $this->assertSame('USD', $lines[8]['currency']);
            $this->assertSame('', $lines[9]['currency']);
            $this->assertNotContains(__('reports.summary'), array_column($lines, 'label'));
            $profit = new ReportResult('profit', [], [
                'gross_profit' => '-2.000000', 'gross_profit_base' => '-2.000000',
                'net_profit' => '-2.000000', 'net_profit_base' => '-2.000000',
            ], [], ['base_currency_code' => 'ILS']);
            $profitLines = $presenter->screenTotals($profit, 'ILS');
            $this->assertCount(2, $profitLines);
            $this->assertSame(__('reports.totals.net_profit'), $profitLines[0]['label']);
            $this->assertSame('-2.000000', $profitLines[0]['value']);
            $this->assertNotSame($profitLines[0]['label'], $profitLines[1]['label']);
            $this->assertNotSame('inventory.stock_quantity', __('inventory.stock_quantity'));
            $this->assertNotSame(__('inventory.stock_status'), __('inventory.stock_quantity'));
        }
    }

    public function test_mobile_sales_row_prefers_revenue_to_tax_and_keeps_both_currencies(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $columns = [
                ['key' => 'document_number', 'label' => 'Document', 'type' => 'text'],
                ['key' => 'currency_code', 'label' => 'Currency', 'type' => 'text'],
                ['key' => 'net_sales_base', 'label' => 'Revenue', 'type' => 'decimal'],
                ['key' => 'tax_base', 'label' => 'Tax', 'type' => 'decimal'],
            ];
            $result = new ReportResult('sales.summary', [], [], [
                ['document_number' => 'INV-1', 'currency_code' => 'USD', 'net_sales_base' => '90.000000', 'tax_base' => '14.400000'],
            ], ['base_currency_code' => 'ILS']);
            $html = view('livewire.pages.reporting.report', [
                'result' => $result, 'columns' => $columns, 'totals' => [], 'filters' => [],
                'definition' => ['current' => false, 'required' => [], 'options' => []],
                'options' => [], 'title' => 'Sales', 'exportUrl' => 'https://example.test/export',
                'missing' => false, 'company' => $this->company, 'sourceLinks' => [], 'errors' => new ViewErrorBag,
            ])->render();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $cell = (new \DOMXPath($dom))->query('//tbody/tr/td[contains(@class,"td-end")]')->item(0);
            $this->assertNotNull($cell);
            $this->assertStringContainsString('90.00', $cell->textContent);
            $this->assertStringNotContainsString('14.40', $cell->textContent);
            $this->assertStringContainsString(__('reports.net_revenue_row'), $cell->textContent);
            $this->assertStringContainsString('14.40', $html);
            $this->assertStringContainsString('USD', $html);
        }
    }

    public function test_every_directory_entry_has_a_named_measure_in_its_schema(): void
    {
        $presenter = app(ReportPresenter::class);
        $registry = app(ReportRegistry::class);
        foreach ($registry->keys() as $key) {
            $metric = $presenter->mainMeasure($key);
            $keys = array_column($registry->definition($key)['columns'], 'key');
            $this->assertContains($metric, $keys, $key);
            foreach (['ar', 'en'] as $locale) {
                foreach ($keys as $column) {
                    $this->assertTrue(Lang::hasForLocale('reports.columns.'.$column, $locale), $key.' / '.$column);
                }
            }
        }
    }
}

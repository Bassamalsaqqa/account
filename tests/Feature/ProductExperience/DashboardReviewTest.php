<?php

declare(strict_types=1);

namespace Tests\Feature\ProductExperience;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\Presentation\DashboardReports;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Livewire\Pages\Reporting\Dashboard;
use App\Models\Customer;
use App\Models\PostingLine;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Phase8\Phase8TestCase;

final class DashboardReviewTest extends Phase8TestCase
{
    public function test_opening_the_assistant_dispatches_without_replacing_the_dashboard(): void
    {
        $page = Livewire::test(Dashboard::class);
        $page->call('openAssistant')->assertDispatched('ai:open-assistant');
        $this->assertArrayNotHasKey('html', $page->effects);
    }

    public function test_home_totals_match_full_reports_without_fetching_discarded_rows_and_recheck_revocation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل',
            'active' => true, 'created_by' => $this->owner->id]);
        $sale = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1', 'issue_date' => '2026-10-10',
            'lines' => [['item_description' => 'Service', 'quantity' => '1', 'unit_price' => '27.25']],
        ]);
        app(PostSalesInvoiceAction::class)->execute($sale, $this->owner);
        $purchase = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-10-10', 'currency_code' => 'ILS', 'exchange_rate' => '1', 'document_locale' => 'ar',
            'lines' => [['product_id' => $this->product->id, 'quantity' => '2', 'unit_cost' => '12.50']],
        ]);
        app(PostPurchaseAction::class)->execute($purchase, $this->owner);
        $registry = app(ReportRegistry::class);
        $filters = ['period' => ReportPeriod::fromPreset('this_month', $this->company)->toArray(), 'per_page' => 1];
        $before = PostingLine::where('company_id', $this->company->id)->orderBy('id')->get()->toJson();
        foreach (['sales.summary' => 'sales.invoice.view', 'purchases.summary' => 'purchasing.cost.view'] as $key => $permission) {
            DB::enableQueryLog();
            try {
                DB::flushQueryLog();
                $full = $registry->execute($this->company, $key, $filters);
                $fullCount = count(DB::getQueryLog());
                DB::flushQueryLog();
                $totals = $registry->executeTotals($this->company, $key, $filters);
                $totalsCount = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertNotEmpty($full->rows);
            $this->assertSame($full->totals, $totals->totals);
            $this->assertSame($full->currency, $totals->currency);
            $this->assertSame($full->filters, $totals->filters);
            $this->assertSame([], $totals->rows);
            $this->assertNull($totals->pagination);
            $this->assertLessThan($fullCount, $totalsCount);
            Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo($permission);
            try {
                $registry->executeTotals($this->company, $key, $filters);
                $this->fail('A previous totals read must not retain revoked source access.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame($before, PostingLine::where('company_id', $this->company->id)->orderBy('id')->get()->toJson());
    }

    public function test_home_check_totals_match_the_register_without_fetching_rows_and_respect_revocation(): void
    {
        $this->check();
        $registry = app(ReportRegistry::class);
        $filters = ['period' => ReportPeriod::fromPreset('today', $this->company)->toArray(),
            'status' => 'received', 'grouping' => 'incoming', 'per_page' => 1];
        $full = $registry->execute($this->company, 'money.checks', $filters);
        $this->assertNotEmpty($full->rows);
        $projection = $registry->executeTotals($this->company, 'money.checks', $filters);
        $this->assertSame($full->totals, $projection->totals);
        $this->assertSame([], $projection->rows);
        $this->assertNull($projection->pagination);

        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo('money.check.view');
        $this->expectException(AuthorizationException::class);
        $registry->executeTotals($this->company, 'money.checks', $filters);
    }

    public function test_date_inputs_are_visible_and_presets_keep_their_values_in_sync(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        Livewire::test(Dashboard::class)
            ->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-15')
            ->assertSeeHtml('id="home-from"')->assertSeeHtml('id="home-to"')
            ->assertDontSeeHtml('<details')
            ->call('choosePeriod', 'today')
            ->assertSet('from', '2026-10-15')->assertSet('to', '2026-10-15')
            ->set('from', '2026-09-01')->set('to', '2026-09-30')
            ->call('applyPeriod')->assertSet('preset', 'custom')
            ->assertViewHas('data', fn ($data) => $data['period']['start_date'] === '2026-09-01'
                && $data['period']['end_date'] === '2026-09-30');
    }

    public function test_dashboard_comparison_uses_posted_values_and_preserves_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00'));
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل اختباري',
            'name_en' => 'Synthetic Customer', 'active' => true, 'created_by' => $this->owner->id]);
        foreach (['2026-10-05' => '800', '2026-09-05' => '450', '2026-10-20' => '9000', '2026-09-20' => '7000'] as $date => $amount) {
            $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1', 'issue_date' => $date,
                'lines' => [['item_description' => 'Synthetic service', 'quantity' => '1', 'unit_price' => $amount]],
            ]);
            app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        }
        $before = PostingLine::where('company_id', $this->company->id)->orderBy('id')->get()->toJson();
        $data = app(DashboardReports::class)->read($this->company, 'this_month');
        $this->assertSame('800.00', $data['comparison']['current_display']);
        $this->assertSame('450.00', $data['comparison']['previous_display']);
        $this->assertSame('350.00', $data['comparison']['difference_display']);
        $this->assertSame('77.78', $data['comparison']['percent']);
        $this->assertSame('2026-09-01', $data['comparison']['previous_period']['start_date']);
        $this->assertSame('2026-09-15', $data['comparison']['previous_period']['end_date']);
        $this->assertSame('2026-10-15', $data['period']['end_date']);
        $this->assertTrue($data['comparison']['month_to_date']);
        $this->assertFalse($data['comparison']['unequal_days']);
        $this->assertSame($before, PostingLine::where('company_id', $this->company->id)->orderBy('id')->get()->toJson());
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(Dashboard::class)->assertSee(__('dashboard.home'))->assertSee('800.00')
                ->assertSee(__('dashboard.sales_total'))
                ->assertDontSee(__('dashboard.month_to_date_notice'));
        }
        $home = app(DashboardReports::class)->readHome($this->company, 'this_month');
        $this->assertSame(['sales.summary', 'purchases.summary'], array_keys($home['activity']));
        $this->assertSame('800.00', $home['activity']['sales.summary']['display']);
        $this->assertArrayNotHasKey('comparison', $home);
        $this->assertArrayNotHasKey('attention', $home);
        $this->assertSame($before, PostingLine::where('company_id', $this->company->id)->orderBy('id')->get()->toJson());
        // Selecting a completed month still means the entire canonical calendar month.
        $lastMonth = app(DashboardReports::class)->read($this->company, 'last_month');
        $this->assertSame('2026-09-30', $lastMonth['period']['end_date']);
        $this->assertSame('7,450.00', $lastMonth['comparison']['current_display']);
        $this->assertFalse($lastMonth['comparison']['month_to_date']);
    }

    public function test_shorter_previous_month_has_explicit_dates_and_no_percentage_growth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2024-03-31 10:00:00', 'Asia/Hebron'));
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'Test',
            'name_en' => 'Test', 'active' => true, 'created_by' => $this->owner->id]);
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1', 'issue_date' => '2024-02-20',
            'lines' => [['item_description' => 'Synthetic service', 'quantity' => '1', 'unit_price' => '100']],
        ]);
        app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        $data = app(DashboardReports::class)->read($this->company, 'this_month');
        $this->assertSame('100.00', $data['comparison']['previous_display']);
        $this->assertSame('2024-02-29', $data['comparison']['previous_period']['end_date']);
        $this->assertSame('2024-03-31', $data['period']['end_date']);
        $this->assertTrue($data['comparison']['unequal_days']);
        $this->assertNull($data['comparison']['percent']);
        Livewire::test(Dashboard::class)->assertSee('2024-03-31')->assertDontSee(__('dashboard.unequal_month_days'));
    }

    public function test_no_percent_is_invented_for_zero_previous_sales_and_denied_profit_is_omitted(): void
    {
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo('reports.cost.view');
        $data = app(DashboardReports::class)->read($this->company, 'this_month');
        $this->assertNull($data['comparison']['percent']);
        $this->assertArrayNotHasKey('profit', $data['activity']);
        $this->assertArrayNotHasKey('inventory.valuation', $data['positions']);
    }

    public function test_previous_period_handles_leap_month_and_equal_custom_ranges(): void
    {
        $february = ReportPeriod::custom('2024-03-01', '2024-03-31', 'Asia/Hebron')->previous();
        $this->assertSame('2024-02-01', $february->startDate);
        $this->assertSame('2024-02-29', $february->endDate);
        $custom = ReportPeriod::custom('2026-10-04', '2026-10-10', 'Asia/Hebron')->previous();
        $this->assertSame('2026-09-27', $custom->startDate);
        $this->assertSame('2026-10-03', $custom->endDate);
    }
}

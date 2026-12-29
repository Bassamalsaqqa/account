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
use App\Livewire\Pages\Reporting\ReportHub;
use App\Models\Customer;
use App\Models\PostingLine;
use App\Models\User;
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

    public function test_home_shows_the_applied_period_separately_from_current_money_in_both_languages(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-09-04', 'to' => '2026-09-12'])
                ->test(Dashboard::class)
                ->assertSet('editingDates', false)
                ->assertSeeHtml('id="home-preset"')->assertSeeHtml('aria-controls="home-dates"')
                ->assertSeeHtmlInOrder([
                    __('dashboard.shop_activity'), '<span class="whitespace-nowrap">2026-09-04</span>',
                    '<wbr> – <span class="whitespace-nowrap">2026-09-12</span>', __('dashboard.activity_scope'),
                    __('dashboard.new_sale'), __('dashboard.new_purchase'), __('dashboard.sales_total'),
                    __('dashboard.purchases_total'), __('dashboard.money_now'), '2026-10-15',
                    __('dashboard.no_checks'), __('dashboard.quick_navigation'),
                ])
                ->assertSee('ILS')->assertSee('USD')->assertSee('JOD')
                ->assertDontSee(__('dashboard.restricted_notice'));
        }
    }

    public function test_home_links_to_receipts_and_recent_documents_for_the_applied_range_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        $invoice = $this->invoice('ILS', '1', '63.25');
        $url = route('invoices.show', $invoice->public_id);
        $page = Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-04'])
            ->test(Dashboard::class)->assertSee($url)
            ->assertSeeHtml('data-home-recent')
            ->assertSeeHtml('data-home-receipts')
            ->assertSeeHtml('wire:click="choosePeriod(\'today\')"');
        $link = $page->viewData('data')['receipts_url'];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(route('reports.show', 'money.receipts'), $link);
        $this->assertSame('2026-10-01', $query['filters']['period']['start_date']);
        $this->assertSame('2026-10-04', $query['filters']['period']['end_date']);
        $page->set('editingDates', true)->set('from', '2026-10-02')->assertSee($url)->assertSee($link)
            ->call('applyPeriod')->assertDontSee($url)->assertDontSee($link)
            ->call('choosePeriod', 'today')->assertHasNoErrors()
            ->assertViewHas('data', fn ($data) => $data['period']['start_date'] === '2026-10-15'
                && $data['period']['end_date'] === '2026-10-15');

        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail();
        $role->revokePermissionTo('sales.invoice.view');
        $role->revokePermissionTo('money.receipt.view');
        $page->call('choosePeriod', 'this_month')
            ->assertDontSee($url)->assertDontSeeHtml('data-home-receipts')
            ->assertViewHas('data', fn ($data) => $data['recent'] === [] && $data['receipts_url'] === null);
    }

    public function test_directory_starts_with_up_to_six_authorized_questions_then_groups_the_remaining_links_once(): void
    {
        $hub = Livewire::test(ReportHub::class);
        $directory = $hub->viewData('directory');
        $common = $hub->viewData('common');
        $this->assertCount(6, $common);
        $this->assertSame(array_slice(array_keys($directory), 0, 6), $common);
        $this->assertContains('money.receipts', $common);
        $this->assertCount(69, $directory);
        $this->assertSame(69, substr_count($hub->html(false), 'data-report="'));
        $later = array_column(array_slice($directory, 6), 'group');
        $runs = array_filter($later, static fn ($group, $i) => $i === 0 || $group !== $later[$i - 1], ARRAY_FILTER_USE_BOTH);
        $this->assertCount(count(array_unique($later)), $runs);
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo('money.receipt.view');
        $hub->call('$refresh')->assertDontSeeHtml('data-report="money.receipts"')
            ->assertViewHas('common', fn ($keys) => count($keys) === 6 && ! in_array('money.receipts', $keys, true));
    }

    public function test_editing_an_applied_range_preserves_the_existing_totals_and_links_until_apply(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        $this->invoice('ILS', '1', '63.25');
        $page = Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-04'])
            ->test(Dashboard::class)->assertSee('63.25');
        $link = $page->viewData('data')['activity']['sales.summary']['url'];

        $page->set('editingDates', true)->set('from', '2026-10-02')
            ->assertSet('appliedFrom', '2026-10-01')
            ->assertSee('63.25')->assertSee($link)
            ->call('applyPeriod')->assertHasNoErrors()
            ->assertSet('editingDates', false)->assertSet('appliedFrom', '2026-10-02')
            ->assertDontSee($link)->assertDontSee('63.25')
            ->assertViewHas('data', fn ($data) => $data['activity']['sales.summary']['display'] === '0.00');
    }

    public function test_invalid_periods_offer_correction_without_misleading_restricted_or_zero_results(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        Livewire::withQueryParams(['preset' => 'unknown'])->test(Dashboard::class)
            ->assertHasErrors('preset')->assertSeeHtml('aria-describedby="home-period-error"')
            ->assertDontSee(__('dashboard.restricted_notice'))
            ->call('choosePeriod', 'today')->assertHasNoErrors()->assertSee(__('dashboard.sales_total'));

        Livewire::withQueryParams(['preset' => 'custom', 'from' => '2026-02-30', 'to' => '2026-10-01'])
            ->test(Dashboard::class)
            ->assertSet('editingDates', true)->assertHasErrors('from')
            ->assertSeeHtml('aria-describedby="home-dates-error"')->assertSee(__('reports.date_range_error'))
            ->assertDontSee(__('dashboard.restricted_notice'))->assertDontSee(__('dashboard.sales_total'))
            ->set('from', '2026-10-03')->call('applyPeriod')
            ->assertHasErrors('to')->assertSet('editingDates', true)->assertSet('from', '2026-10-03')
            ->set('to', '2026-10-03')->call('applyPeriod')->assertHasNoErrors()
            ->assertSet('editingDates', false)->assertSee(__('dashboard.sales_total'));
    }

    public function test_presets_override_stale_bookmarked_dates_and_home_respects_revoked_access(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Hebron'));
        $member = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $member->id, 'status' => 'active', 'is_owner' => false]);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'HomeSales', 'guard_name' => 'web']);
        $role->givePermissionTo(['sales.invoice.view', 'reports.sales.view', 'purchasing.purchase.create']);
        $member->assignRole($role);
        $this->activateUser($member);

        $page = Livewire::withQueryParams(['preset' => 'today', 'from' => '2026-01-01', 'to' => '2026-01-31'])
            ->test(Dashboard::class)
            ->assertSet('from', '2026-10-15')->assertSet('to', '2026-10-15')
            ->assertSet('appliedFrom', null)->assertSet('appliedTo', null)
            ->assertSee(__('dashboard.sales_total'))->assertDontSee(__('dashboard.purchases_total'))
            ->assertDontSee(__('dashboard.money_now'))->assertDontSee(__('dashboard.new_purchase'))
            ->assertDontSee(__('dashboard.new_sale'))->assertDontSee(__('dashboard.restricted_notice'));

        $role->revokePermissionTo('reports.sales.view');
        $page->call('$refresh')->assertSee(__('dashboard.restricted_notice'))
            ->assertDontSee(__('dashboard.sales_total'))->assertDontSeeHtml('id="home-preset"')
            ->assertSee(route('invoices.index'));

        $role->givePermissionTo('purchasing.cost.view');
        $page->call('$refresh')->assertSee(__('dashboard.new_purchase'))
            ->assertSeeHtml('class="home-action home-action-primary"')
            ->assertDontSee(__('dashboard.new_sale'))->assertDontSee(__('dashboard.purchases_total'));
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

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantReportPlan;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Insights\InsightQuestion;
use App\Models\Company;
use Tests\TestCase;

final class AssistantInsightsQuestionTest extends TestCase
{
    public function test_both_languages_use_the_same_canonical_plans(): void
    {
        $examples = [
            'sales.summary' => ['How much did we sell last month after returns?', 'كم بعنا الشهر الماضي بعد المرتجعات؟'],
            'customers.balances' => ['Customer balances', 'شو إلنا عند الزباين؟'],
            'purchases.summary' => ['How much did we buy today?', 'قديش اشترينا اليوم؟'],
            'vendors.balances' => ['Vendor balances', 'قديش علينا للموردين؟'],
            'inventory.low-stock' => ['Low stock', 'شو ناقص بالمحل؟'],
            'inventory.expiry' => ['Expiry report', 'تقرير الصلاحية'],
            'money.balances' => ['Cash and bank balances', 'أرصدة النقد والبنوك'],
            'sales.by-period' => ['Sales by period this month', 'المبيعات حسب الفترة هالشهر'],
            'sales.by-customer' => ['Sales by customer this week', 'المبيعات حسب الزبون هالأسبوع'],
            'sales.by-product' => ['Sales by product last month', 'المبيعات حسب الصنف الشهر الماضي'],
            'sales.unpaid' => ['Unpaid invoices', 'فواتير البيع اللي لسه ما اندفعت'],
            'customers.top' => ['Top customers this month', 'مين أكتر زباين اشتروا هالشهر؟'],
            'customers.aging' => ['Receivables aging', 'أعمار ذمم العملاء'],
            'purchases.by-period' => ['Purchases by period yesterday', 'المشتريات حسب الفترة مبارح'],
            'purchases.by-vendor' => ['Purchases by supplier this year', 'المشتريات حسب المورد هالسنة'],
            'purchases.by-product' => ['Purchases by product this month', 'المشتريات حسب الصنف هالشهر'],
            'purchases.unpaid' => ['Unpaid purchases', 'المشتريات غير المسددة'],
            'vendors.aging' => ['Payables aging', 'أعمار ذمم الموردين'],
            'inventory.stock' => ['Stock on hand', 'شو عندي بالمخزون؟'],
            'inventory.movements' => ['Stock movements yesterday', 'حركة المخزون مبارح'],
            'expenses.summary' => ['How much did we spend today?', 'قديش صرفنا اليوم؟'],
            'expenses.by-period' => ['Expenses by period this year', 'المصاريف حسب الفترة هالسنة'],
            'expenses.by-category' => ['Expenses by category this month', 'المصاريف حسب الفئة هالشهر'],
            'sales.last-invoice' => ['Last invoice for customer Hani', 'شو آخر فاتورة للزبون هاني؟'],
        ];
        $this->assertSame(AssistantReportCatalog::KEYS, array_keys($examples));
        $company = new Company(['timezone' => 'Asia/Hebron']);
        foreach ($examples as $key => [$english, $arabic]) {
            $plans = [];
            foreach ([$english, $arabic] as $text) {
                $plan = app(InsightQuestion::class)->plan($company, $text, null);
                $this->assertInstanceOf(AssistantReportPlan::class, $plan, $text);
                $this->assertSame($key, $plan->reportKey, $text);
                $plans[] = $plan->filters;
            }
            if ($key !== 'sales.last-invoice') {
                $this->assertSame($plans[0], $plans[1], $key);
            }
        }
    }

    public function test_unrelated_writes_negations_and_unsupported_qualifiers_never_become_broad_reports(): void
    {
        $company = new Company(['timezone' => 'Asia/Hebron']);
        $questions = app(InsightQuestion::class);
        foreach (['', 'sell 3 pens', 'ما قبضت من حسن', 'سجّل لحسن مية', 'قديش باقي؟', 'بدي أرباح الشهر',
            'sales today and profit', 'sales today; purchases last month', 'what did we sell without tax today',
            'sales last month except returns', 'latest invoice for customer A; drop table customers',
            'stock on hand below 40', 'sales last month and issue an invoice', 'stock in a different company',
            'شو آخر فاتورة إله وبعدين ادفع', 'كم بعنا مبارح وكمان شو المصاريف اليوم؟'] as $text) {
            $this->assertNull($questions->plan($company, $text, null), $text);
        }
        foreach (['sales today yesterday', 'expense summary', 'vendor balances last month', 'customer balances in USD and JOD',
            'sales from 2026-02-30 to 2026-03-03', 'expenses from 2024-01-01 to 2026-01-01', 'last invoice',
            'stock for this product', 'شو مخزون هالصنف؟', 'stock of @current', 'Compare sales last month with last month'] as $text) {
            try {
                $this->assertNull($questions->plan($company, $text, null), $text);
            } catch (AssistantUnavailable $e) {
                $this->assertContains($e->reason, ['question_invalid', 'question_unsupported', 'entity_missing'], $text);
            }
        }
    }

    public function test_supported_filters_preserve_dates_currency_grouping_and_identifiers(): void
    {
        $company = new Company(['timezone' => 'Asia/Hebron']);
        $questions = app(InsightQuestion::class);
        foreach ([
            ['Sales from 2026-09-01 to 2026-09-30 in USD', 'sales.summary', ['start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'currency_code' => 'USD']],
            ['مصاريف من ٢٠٢٦-٠٩-٠١ إلى ٢٠٢٦-٠٩-٣٠ بالشيكل', 'expenses.summary', ['start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'currency_code' => 'ILS']],
            ['شو عندي من ٠٠٣٤؟', 'inventory.stock', ['preset' => 'today', 'product_name' => '0034']],
            ['Sales this month by customer', 'sales.by-customer', ['preset' => 'this_month']],
            ['المبيعات هالشهر حسب الصنف', 'sales.by-product', ['preset' => 'this_month']],
            ['Weekly purchases this month', 'purchases.by-period', ['preset' => 'this_month', 'grouping' => 'weekly']],
            ['مبيعات شهرية هالسنة', 'sales.by-period', ['preset' => 'this_year', 'grouping' => 'monthly']],
        ] as [$text, $metric, $filters]) {
            $plan = $questions->plan($company, $text, null);
            $this->assertSame($metric, $plan?->reportKey, $text);
            $this->assertEquals($filters, $plan->filters, $text);
        }
    }
}

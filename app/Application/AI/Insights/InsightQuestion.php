<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantDeterministicClassifier;
use App\Application\AI\AssistantIntentScope;
use App\Application\AI\AssistantRecordContext;
use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantReportPlan;
use App\Application\AI\AssistantTurnConstraints;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Reads\BalanceQuestion;
use App\Application\AI\TenantSpeechCandidates;
use App\Models\Company;

/** A single complete request. No partial answers, inferred entities or provider fallback. */
final readonly class InsightQuestion
{
    public const CUTOFF = [
        'inventory.stock', 'inventory.low-stock', 'inventory.expiry', 'customers.aging',
        'vendors.aging', 'sales.unpaid', 'purchases.unpaid',
    ];

    public function __construct(
        private AssistantDeterministicClassifier $classifier,
        private AssistantReportCatalog $catalog,
        private AssistantTurnConstraints $constraints,
    ) {}

    /** Recognize only the whole date-qualified question. A different month requires explicit dates. */
    public function salesMonthToDate(string $text): ?int
    {
        if (mb_strlen($text) > config('ai_assistant.max_text_characters') || preg_match('/[\p{Cc}\p{Cf}]/u', $text) !== 0) {
            return null;
        }
        $question = TenantSpeechCandidates::normalize($text);
        if (! preg_match('/\A(?:sales in ([a-z]+) (?:to date|through today)|(?:(?:كم|قديش) (?:كانت )?)?(?:المبيعات|مبيعاتنا) (?:بشهر|في شهر) ([\p{L} ]+) (?:لليوم|حتي اليوم))[؟?]?\z/u', $question, $m)) {
            return null;
        }

        return match ($m[2] ?? $m[1]) {
            'january', 'كانون الثاني', 'كانون ثاني' => 1,
            'february', 'شباط' => 2,
            'march', 'اذار' => 3,
            'april', 'نيسان' => 4,
            'may', 'ايار' => 5,
            'june', 'حزيران' => 6,
            'july', 'تموز' => 7,
            'august', 'اب' => 8,
            'september', 'ايلول' => 9,
            'october', 'تشرين الاول', 'تشرين اول' => 10,
            'november', 'تشرين الثاني', 'تشرين ثاني' => 11,
            'december', 'كانون الاول', 'كانون اول' => 12,
            default => throw new AssistantUnavailable('question_invalid'),
        };
    }

    public function plan(Company $company, string $text, ?AssistantRecordContext $context): ?AssistantReportPlan
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > config('ai_assistant.max_text_characters') || str_contains($text, '@current')
            || preg_match('/[\p{Cc}\p{Cf};؛]/u', $text) !== 0
            || app(AssistantIntentScope::class)->hasIndependentClauses($text)) {
            return null;
        }
        $text = preg_replace_callback('/[٠-٩۰-۹]+/u', fn ($m) => TenantSpeechCandidates::normalize($m[0]), $text) ?? $text;
        $text = str_replace(' بالمستودع ', ' في المستودع ', $text);
        $proposal = $context?->shortcut($text)[0] ?? null;
        if ($proposal === null) {
            // A price word may belong to an entity name. Only the complete report
            // grammar may claim a reserved catalogue question before price lookup.
            $classification = CataloguePrice::recognizes($text) ? null : $this->classifier->classifyTurn($text);
            if (($classification['kind'] ?? null) === 'plan') {
                $plan = $classification['plan'];
                $key = $plan->reportKey;
                $filters = $plan->filters;
            } else {
                $match = $this->explicit($text, $context);
                if ($match === null) {
                    return null;
                }
                [$key, $filters] = $match;
            }
            $proposal = ['type' => 'report_query', 'version' => 1, 'display' => 'summary',
                'report_key' => $key, 'filters' => $filters];
        }
        $proposal = $context?->bind([$proposal], $text)[0] ?? $proposal;
        if ($context?->filter !== null && isset($proposal['filters'][$context->filter])
            && ! $context->permitsReference($context->filter, $proposal['filters'][$context->filter])) {
            throw new AssistantUnavailable('question_invalid');
        }
        if (in_array('@current', $proposal['filters'], true)) {
            throw new AssistantUnavailable('entity_missing');
        }
        // In an exact grouping title the Arabic column noun is not an entity label.
        $scope = preg_replace('/حسب (?:العميل|الزبون|المورد|الصنف|المنتج|الفئة)\b/u', '', $text) ?? $text;
        $this->constraints->assert($scope, [$proposal], $company, [], $context);

        return AssistantReportPlan::fromArray($proposal);
    }

    /**
     * Registry options the generic intent schema cannot express. Only these literal
     * restrictions can narrow a canonical query, never a user-specified filter key.
     *
     * @return array<string,string>
     */
    public function restrictions(AssistantReportPlan $plan, string $text): array
    {
        $question = TenantSpeechCandidates::normalize($text);

        return match ($plan->reportKey) {
            'money.balances' => match (true) {
                (bool) preg_match('/cash and bank|النقد والبنوك/u', $question) => [],
                (bool) preg_match('/\bcash\b|صندوق|خزينه/u', $question) => ['grouping' => 'cash'],
                (bool) preg_match('/\bbank\b|بنك/u', $question) => ['grouping' => 'bank'],
                default => [],
            },
            'inventory.low-stock' => preg_match('/out of stock|(?:ال)?مخزون (?:ال)?نافد/u', $question) ? ['status' => 'out'] : [],
            'inventory.expiry' => match (true) {
                (bool) preg_match('/expired stock|مخزون (?:ال)?منتهي|بضاعه (?:ال)?منتهيه/u', $question) => ['status' => 'expired'],
                (bool) preg_match('/\bexpiring\b|قربت تنتهي/u', $question) => ['status' => 'soon'],
                default => [],
            },
            default => [],
        };
    }

    /**
     * The shared classifier handles common summary questions. Match the rest by
     * complete report title or a short synonym plus explicitly consumed qualifiers.
     *
     * @return array{string,array<string,string>}|null
     */
    private function explicit(string $text, ?AssistantRecordContext $context): ?array
    {
        $stem = trim(preg_replace('/[؟?!.]+\z/u', '', $text) ?? $text);
        $stem = preg_replace('/\A(?:show(?: me)?|اعرض(?: لي)?|ورجيني) /iu', '', $stem) ?? $stem;
        $filters = [];
        if (preg_match('/\A(?:compare|قارن) (.+) (?:with|to|مع) (yesterday|last (?:week|month|year)|مبارح|أمس|الأسبوع الماضي|الشهر الماضي|السنة الماضية)\z/iu', $stem, $m)) {
            $comparison = $this->classifier->extractPresetFromText($m[2]);
            $stem = $m[1];
        }
        // A period may precede or follow the requested breakdown.
        $stem = preg_replace('/\A(sales|purchases|expenses|المبيعات|المشتريات|المصاريف|المصروفات) (.+) (by (?:period|customer|vendor|supplier|product|item|category)|حسب (?:الفترة|العميل|الزبون|المورد|المنتج|الصنف|الفئة))\z/iu', '$1 $3 $2', $stem) ?? $stem;
        $stem = preg_replace('/ (?:after returns|بعد المرتجعات)\z/iu', '', $stem, 1, $returns) ?? $stem;
        if (preg_match('/ (?:in |ب(?:ال)?)?(ILS|NIS|USD|JOD|EUR|شيكل|دولار|دينار)\z/iu', $stem, $m)) {
            $filters['currency_code'] = $this->classifier->extractCurrencyFromText($m[1]) ?? strtoupper($m[1]);
            $stem = mb_substr($stem, 0, -mb_strlen($m[0]));
        }
        if (preg_match('/ (?:from|من) (\d{4}-\d\d-\d\d) (?:to|through|إلى|الى|لغاية) (\d{4}-\d\d-\d\d)\z/iu', $stem, $m)) {
            $filters += ['start_date' => $m[1], 'end_date' => $m[2]];
            $stem = mb_substr($stem, 0, -mb_strlen($m[0]));
        } elseif (preg_match('/ (?:for |خلال )?(today|yesterday|(?:this|last) (?:week|month|year)|this quarter|اليوم|أمس|امس|ا?مبارح|هال(?:شهر|أسبوع|اسبوع|سنة|ربع)|(?:هذا|هذه) ال(?:شهر|أسبوع|اسبوع|سنة|ربع)|ال(?:شهر|أسبوع|اسبوع|سنة) ال(?:ماضي|سابق|حالي)ة?)\z/iu', $stem, $m)) {
            $filters['preset'] = match (TenantSpeechCandidates::normalize($m[1])) {
                'هالاسبوع' => 'this_week', 'هالسنه' => 'this_year', 'هالربع' => 'this_quarter',
                default => $this->classifier->extractPresetFromText($m[1]) ?? throw new AssistantUnavailable('question_invalid'),
            };
            $stem = mb_substr($stem, 0, -mb_strlen($m[0]));
        }

        if (isset($comparison)) {
            $previous = ['today' => 'yesterday', 'this_week' => 'last_week', 'this_month' => 'last_month', 'this_year' => 'last_year'];
            if (($previous[$filters['preset'] ?? ''] ?? null) !== $comparison) {
                throw new AssistantUnavailable('question_invalid');
            }
            $filters['compare'] = $comparison === 'last_year' ? 'previous_year' : 'previous_period';
        }
        // Keep the noun when it is part of the full warehouse name in either language.
        if (preg_match('/\A(.+?) (?:in|at|في) (المستودع .+|.+ warehouse)\z/iu', $stem, $m)) {
            $filters['warehouse_name'] = $m[2];
            $stem = $m[1];
        }
        if (preg_match('/\A(.+?) (?:for (?:the )?|at |in |ل)(customer|client|vendor|supplier|product|item|warehouse|category|لزبون|لعميل|لمورد|لصنف|لمستودع|لفئة) (.+)\z/iu', $stem, $m)) {
            $field = match (mb_strtolower($m[2])) {
                'customer', 'client', 'لزبون', 'لعميل' => 'customer_name',
                'vendor', 'supplier', 'لمورد' => 'vendor_name',
                'product', 'item', 'لصنف' => 'product_name',
                'warehouse', 'لمستودع' => 'warehouse_name',
                default => 'category_name',
            };
            if (isset($filters[$field])) {
                throw new AssistantUnavailable('question_invalid');
            }
            $filters[$field] = $m[3];
            $stem = $m[1];
        } elseif (preg_match('/\A(.+?) for (?:this|the selected) (customer|vendor|supplier|product)\z/i', $stem, $m)) {
            $filters[(strtolower($m[2]) === 'supplier' ? 'vendor' : strtolower($m[2])).'_name'] = '@current';
            $stem = $m[1];
        } elseif (preg_match('/\A(?:stock (?:of|for)|how much stock of|شو عندي من|قديش باقي من|شو مخزون) (.+)\z/iu', $stem, $m)) {
            $filters['product_name'] = in_array(mb_strtolower($m[1]), ['this product', 'this item', 'هالصنف', 'هالمنتج'], true)
                ? '@current' : $m[1];
            $stem = 'stock on hand';
        } elseif (preg_match('/\A(?:last|latest) (?:sales )?invoice for (.+)\z/iu', $stem, $m)) {
            $filters['customer_name'] = $m[1];
            $stem = 'last invoice';
        }
        if (preg_match('/\A(?:(daily|weekly|monthly) (sales|purchases)|(مبيعات|مشتريات) (يومية|أسبوعية|اسبوعية|شهرية))\z/iu', $stem, $m)) {
            $filters['grouping'] = match (TenantSpeechCandidates::normalize($m[4] ?? $m[1])) {
                'daily', 'يوميه' => 'daily',
                'weekly', 'اسبوعيه' => 'weekly',
                default => 'monthly',
            };
            $stem = in_array(mb_strtolower($m[3] ?? $m[2]), ['sales', 'مبيعات'], true) ? 'sales by period' : 'purchases by period';
        }
        $key = $stem === 'قديش باقي' && isset($filters['warehouse_name']) ? 'inventory.stock'
            : $this->report(TenantSpeechCandidates::normalize($stem));
        if ($key === null && $filters === []) {
            $balance = BalanceQuestion::parse($text);
            $type = $balance->type ?? $context?->type;
            if ($balance !== null && in_array($type, ['customer', 'vendor'], true)) {
                $key = $type === 'customer' ? 'customers.balances' : 'vendors.balances';
                $filters[$type.'_name'] = $balance->name ?? '@current';
            }
        }
        if ($key === null || ($returns && ! in_array($key, ['sales.summary', 'purchases.summary'], true))
            || (isset($filters['compare']) && ! in_array($key, ['sales.summary', 'purchases.summary', 'expenses.summary'], true))) {
            return null;
        }
        if ($key === 'sales.last-invoice' && $context?->filter === 'customer_name') {
            $filters['customer_name'] ??= '@current';
        }
        if (in_array($key, self::CUTOFF, true) && ! isset($filters['start_date'])) {
            $filters['preset'] ??= 'today';
        }

        return [$key, $filters];
    }

    private function report(string $stem): ?string
    {
        foreach (AssistantReportCatalog::KEYS as $key) {
            $definition = $this->catalog->definition($key);
            if ($stem === TenantSpeechCandidates::normalize($definition['name_en'])
                || $stem === TenantSpeechCandidates::normalize($definition['name_ar'])) {
                return $key;
            }
        }

        return match ($stem) {
            'how much did we sell', 'sales', 'total sales', 'مبيعات', 'المبيعات', 'قديش بعنا', 'كم بعنا', 'كم مبيعاتنا' => 'sales.summary',
            'sales by item', 'المبيعات حسب الصنف', 'مبيعات حسب الصنف' => 'sales.by-product',
            'sales by client', 'المبيعات حسب الزبون', 'مبيعات حسب الزبون' => 'sales.by-customer',
            'unpaid sales invoices', 'فواتير البيع اللي لسه ما اندفعت', 'فواتير البيع غير المسدده' => 'sales.unpaid',
            'last invoice', 'latest invoice', 'last sales invoice', 'latest sales invoice', 'شو اخر فاتوره', 'اخر فاتوره' => 'sales.last-invoice',
            'customer aging', 'اعمار ديون الزباين' => 'customers.aging',
            'مين اكتر زباين اشتروا', 'افضل الزباين' => 'customers.top',
            'how much did we buy', 'purchases', 'مشتريات', 'المشتريات', 'قديش اشترينا', 'كم اشترينا' => 'purchases.summary',
            'purchases by supplier', 'مشتريات حسب المورد' => 'purchases.by-vendor',
            'purchases by item', 'المشتريات حسب الصنف', 'مشتريات حسب الصنف' => 'purchases.by-product',
            'unpaid supplier bills', 'فواتير الشراء غير المسدده' => 'purchases.unpaid',
            'vendor aging', 'supplier aging', 'اعمار ديون الموردين' => 'vendors.aging',
            'stock', 'inventory', 'what do we have in stock', 'المخزون', 'شو عندي بالمخزون' => 'inventory.stock',
            'inventory movements', 'حركه المخزون' => 'inventory.movements',
            'low stock', 'out of stock', 'what items are running low', 'المخزون المنخفض', 'شو الاصناف اللي قربت تخلص' => 'inventory.low-stock',
            'expiry', 'inventory expiry', 'expired stock', 'expiring items', 'شو الاصناف اللي قربت تنتهي' => 'inventory.expiry',
            'شو رصيد صندوقي', 'شو رصيد الصندوق', 'شو رصيد البنك', 'how much is in the bank', 'money balances' => 'money.balances',
            'expenses', 'how much did we spend', 'المصاريف', 'المصروفات', 'مصاريف', 'قديش صرفنا', 'كم صرفنا' => 'expenses.summary',
            'المصاريف حسب الفتره' => 'expenses.by-period',
            'المصاريف حسب الفئه' => 'expenses.by-category',
            default => null,
        };
    }
}

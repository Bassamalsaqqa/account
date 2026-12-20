<?php

declare(strict_types=1);

namespace Tests\Unit\AiV22;

use App\Application\AI\AssistantDeterministicClassifier;
use App\Application\AI\AssistantIntentScope;
use App\Application\AI\AssistantTurnConstraints;
use App\Application\AI\AssistantUnavailable;
use App\Models\Company;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pure routing checks. No application boot, tenant, database or network required. */
final class MerchantQuestionCorpusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository(['ai_assistant' => ['max_text_characters' => 4000]]));
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function hits(): array
    {
        return [
            'dialect' => ['قديش بعنا اليوم؟', 'sales.summary', ['preset' => 'today']],
            'marks and punctuation' => ['قَدّيش   بِعْنا اليوم؟!', 'sales.summary', ['preset' => 'today']],
            'currency retained' => ['قديش بعنا اليوم بالدولار؟', 'sales.summary', ['currency_code' => 'USD', 'preset' => 'today']],
            'dialect month' => ['قديش مبيعاتنا هالشهر بالشيكل؟', 'sales.summary', ['currency_code' => 'ILS', 'preset' => 'this_month']],
            'mixed' => ['قديش بعنا مبارح in JOD?', 'sales.summary', ['currency_code' => 'JOD', 'preset' => 'yesterday']],
            'yesterday spelling' => ['قديش بعنا امبارح؟', 'sales.summary', ['preset' => 'yesterday']],
            'English' => ['How much did we sell today?', 'sales.summary', ['preset' => 'today']],
            'English currency' => ['Sales yesterday in USD', 'sales.summary', ['currency_code' => 'USD', 'preset' => 'yesterday']],
            'current money' => ['Cash and bank balances', 'money.balances', []],
            'current Arabic' => ['النقد والبنوك', 'money.balances', []],
        ];
    }

    /** @param array<string, string> $filters */
    #[DataProvider('hits')]
    public function test_hit_preserves_the_report_and_every_filter(string $question, string $key, array $filters): void
    {
        $result = (new AssistantDeterministicClassifier)->classifyTurn($question);
        self::assertSame('plan', $result['kind'] ?? null);
        self::assertSame($key, $result['plan']->reportKey);
        self::assertSame($filters, $result['plan']->filters);
        $proposal = ['version' => 1, 'type' => 'report_query', 'report_key' => $key, 'filters' => $filters, 'display' => 'summary'];
        $scopes = (new AssistantIntentScope)->associate($question, [$proposal]);
        self::assertSame([['text' => $question, 'proposal' => $proposal]], $scopes);
        (new AssistantTurnConstraints)->assert($question, [$proposal], new Company(['timezone' => 'Asia/Hebron']));
    }

    /** @return array<string, array{string, string}> */
    public static function clarifications(): array
    {
        return [
            'missing period' => ['قديش بعنا؟', 'period'],
            'missing period English' => ['How much did we sell?', 'period'],
            'missing period with currency' => ['قديش بعنا بالدينار؟', 'period'],
            'two days' => ['قديش بعنا اليوم ومبارح؟', 'question_invalid'],
            'now and past date' => ['Sales now and yesterday', 'question_invalid'],
            'current and past date' => ['مبيعات أمس والآن', 'question_invalid'],
            'two currencies' => ['Sales today in USD and ILS', 'question_invalid'],
            'branch' => ['قديش بعنا اليوم بفرع نابلس؟', 'question_invalid'],
            'location' => ['Sales today in Hebron', 'question_invalid'],
            'ambiguous party' => ['قديش بعنا اليوم لأحمد؟', 'question_invalid'],
            'ambiguous day' => ['مبيعات يوم', 'question_invalid'],
            'unknown day' => ['Sales last Friday', 'question_invalid'],
            'English extra scope' => ['What were our sales today in Hebron?', 'question_invalid'],
            'unknown date after preset' => ['Show me sales today at 10:00', 'question_invalid'],
            'single ISO date' => ['Sales on 2026-10-01', 'question_invalid'],
            'mixed date' => ['قديش بعنا ٢٠٢٦-12-٠١؟', 'question_invalid'],
            'Arabic typo' => ['قديش بعنا اليووم؟', 'question_invalid'],
            'English typo' => ['How much did we sell todya?', 'question_invalid'],
            'cash vs sales' => ['Cash sales today', 'question_invalid'],
            'cash vs time' => ['Cash balance yesterday', 'question_invalid'],
            'dated balance' => ['رصيد الصندوق مبارح؟', 'question_invalid'],
            'daily grouping on current balance' => ['رصيد الصندوق باليوم', 'question_invalid'],
            'daily grouping and period' => ['مبيعات اليوم باليوم', 'question_invalid'],
            'tax basis' => ['Sales today without tax', 'question_invalid'],
            'tax basis Arabic' => ['قديش بعنا اليوم قبل الضريبة؟', 'question_invalid'],
        ];
    }

    #[DataProvider('clarifications')]
    public function test_clarify_ambiguous_or_incomplete_scope_locally(string $question, string $reason): void
    {
        self::assertSame(['kind' => 'clarification', 'reason' => $reason], (new AssistantDeterministicClassifier)->classifyTurn($question));
    }

    /** @return array<string, array{string}> */
    public static function deniedMeasures(): array
    {
        return [
            'receipts' => ['قديش قبضنا اليوم؟'],
            'receipts without date' => ['قديش قبضنا؟'],
            'formal collections' => ['مجموع التحصيل اليوم؟'],
            'collections' => ['How much did we collect today?'],
            'cash receipts' => ['Cash receipts today'],
            'two questions' => ['قديش بعنا اليوم وقديش قبضنا؟'],
            'two measures' => ['Sales and collections today'],
            'profit' => ['صافي الربح اليوم؟'],
            'loss' => ['شو صافي الخسارة هالشهر؟'],
            'dialect profit and loss' => ['ربحنا ولا خسرنا اليوم؟'],
            'profit or loss' => ['Did we make a net profit or loss this month?'],
            'net income' => ['Net income yesterday'],
            'adjustments' => ['Signed stock adjustments today'],
            'adjustments Arabic' => ['تسويات المخزون بالزيادة والنقصان اليوم'],
        ];
    }

    #[DataProvider('deniedMeasures')]
    public function test_deny_unsupported_measures_instead_of_substituting_an_allowed_report(string $question): void
    {
        self::assertSame(['kind' => 'clarification', 'reason' => 'unsupported'], (new AssistantDeterministicClassifier)->classifyTurn($question));
    }

    public function test_legitimate_richer_turns_still_need_their_own_validated_proposals(): void
    {
        $classifier = new AssistantDeterministicClassifier;
        foreach ([
            'Sales from 2026-09-01 to 2026-09-30 in ILS',
            'Sales for customer Luna this month',
            'Sales this month and purchases last month',
            'Sales this month; Balance for customer Luna',
            'قارن مبيعات هالشهر بالشهر الماضي.',
            'قديش على أحمد دين؟ وشو آخر فاتورة إله؟',
        ] as $question) {
            self::assertNull($classifier->classifyTurn($question), $question);
        }
        self::assertSame('transaction', $classifier->classifyTurn('Create an invoice for Luna')['kind']);
        self::assertNull($classifier->extractPresetFromText('يوم'));
    }

    /** @return array<string, array{string, string}> */
    public static function changedPeriods(): array
    {
        return [
            'Arabic question mark' => ['قديش بعنا اليوم؟', 'yesterday'],
            'yesterday before full stop' => ['مبيعات مبارح.', 'today'],
            'trailing comma' => ['مبيعات أمس،', 'today'],
            'contradictory Arabic days' => ['مبيعات اليوم وأمس؟', 'today'],
            'unknown numeric date' => ['Sales 12/01/2026', 'today'],
            'unsupported weekday' => ['Tell me about sales last Friday', 'today'],
            'extra time' => ['Sales today at 10:00', 'today'],
            'mixed numerals' => ['مبيعات ٢٠٢٦-12-٠١', 'today'],
            'ambiguous day' => ['مبيعات يوم', 'today'],
        ];
    }

    #[DataProvider('changedPeriods')]
    public function test_deny_a_proposal_that_guesses_or_changes_the_day(string $question, string $preset): void
    {
        $this->expectException(AssistantUnavailable::class);
        (new AssistantTurnConstraints)->assert($question, [[
            'version' => 1, 'type' => 'report_query', 'report_key' => 'sales.summary',
            'filters' => ['preset' => $preset], 'display' => 'summary',
        ]], new Company(['timezone' => 'Asia/Hebron']));
    }
}

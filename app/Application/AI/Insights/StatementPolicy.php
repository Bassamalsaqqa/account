<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\ResolvesRecord;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Models\AiCompanyPolicy;
use Illuminate\Support\Facades\DB;

final class StatementPolicy
{
    use ResolvesRecord;

    public const TRADE_KEYS = ['customers.statement', 'vendors.statement'];

    public const STAFF_KEY = 'payroll.statement';

    public const KEYS = [...self::TRADE_KEYS, self::STAFF_KEY];

    public function __construct(
        private readonly ReportRegistry $registry,
        private readonly AssistantReportCatalog $catalog,
    ) {}

    /** Statement choices visible after checking the shared activation gate.
     * @return list<string> */
    public static function choices(): array
    {
        return config('assistant_platform.staff_reports_enabled') === true ? self::KEYS : self::TRADE_KEYS;
    }

    public static function staffActive(bool $lock = false): bool
    {
        return config('assistant_platform.staff_reports_enabled') === true && self::active($lock);
    }

    public static function requireChannel(AssistantIdentity $who, bool $staff = false): void
    {
        if (! ($staff ? self::staffActive() : self::active()) || ! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
    }

    /** @return array<string,mixed> */
    public static function scope(AssistantIdentity $who, bool $staff = false): array
    {
        $company = $who->company->public_id;
        $actor = $who->actor->public_id;
        $who->company->refresh();
        $who->actor->refresh();
        self::requireId($who->company->public_id);
        self::requireId($who->actor->public_id);
        if ($who->company->public_id === $who->actor->public_id
            || ($staff && ($company !== $who->company->public_id || $actor !== $who->actor->public_id))) {
            throw AssistantFault::denied();
        }

        $version = $staff ? 'staff_report_version' : 'statement_version';

        return ['protocol_version' => 1, $version => 1] + $who->labels();
    }

    public static function staffReference(mixed $value, int $limit): bool
    {
        return self::reference($value, $limit) && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) === 0;
    }

    public static function active(bool $lock = false): bool
    {
        return config('assistant_platform.enabled') === true
            && config('assistant_platform.profiles_enabled') === true
            && config('assistant_platform.statements_enabled') === true
            && DB::table('assistant_platform')->where('id', 1)->where('enabled', true)
                ->whereNotNull('legacy_cutover_at')->when($lock, fn ($query) => $query->sharedLock())->first(['id']) !== null;
    }

    public static function reference(mixed $value, int $limit): bool
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= $limit
            && ! preg_match('/\A\s|\s\z|[\x00-\x1f\x7f-\x{009f}\x{061c}\x{200e}\x{200f}\x{2028}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', $value);
    }

    /** @return list<string> */
    public static function selection(mixed $questions): array
    {
        if (! is_array($questions)) {
            throw new AssistantUnavailable('policy_invalid');
        }
        if (! array_key_exists('statement_reports', $questions)) {
            return [];
        }
        $keys = $questions['statement_reports'];
        if (! is_array($keys) || ! array_is_list($keys) || count($keys) > count(self::KEYS)) {
            throw new AssistantUnavailable('policy_invalid');
        }
        $seen = [];
        foreach ($keys as $key) {
            if (! is_string($key) || ! in_array($key, self::KEYS, true) || isset($seen[$key])) {
                throw new AssistantUnavailable('policy_invalid');
            }
            $seen[$key] = true;
        }

        return $keys;
    }

    /** @return list<string> */
    public function permitted(AssistantIdentity $who, bool $staff = false): array
    {
        $grants = $who->lock(true);
        if (! ($staff ? self::staffActive(lock: true) : self::active(lock: true)) || config('ai_assistant.enabled') !== true
            || config('ai_assistant.questions.enabled') !== true) {
            return [];
        }
        $policy = AiCompanyPolicy::where('company_id', $who->company->id)->lockForUpdate()->first();
        $questions = $policy?->settings['questions'] ?? [];
        if (! $policy?->enabled || ! is_array($questions) || ($questions['enabled'] ?? false) !== true
            || ! $this->catalog->validAllowlist($questions['allowed_reports'] ?? [])) {
            return [];
        }

        $selected = self::selection($questions);
        $metrics = [];
        foreach ($staff ? [self::STAFF_KEY] : self::TRADE_KEYS as $key) {
            $required = match ($key) {
                'customers.statement' => ['customers.view'],
                'vendors.statement' => ['vendors.view', 'purchasing.cost.view'],
                self::STAFF_KEY => ['employees.view', 'payroll.salary.view', 'reports.payroll.view'],
            };
            if (in_array($key, $selected, true) && ! array_diff($required, $grants) && $this->registry->allows($who->company, $key)) {
                $metrics[] = $key;
            }
        }

        return $metrics;
    }
}

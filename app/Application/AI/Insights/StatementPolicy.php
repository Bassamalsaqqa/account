<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantUnavailable;
use Illuminate\Support\Facades\DB;

final class StatementPolicy
{
    public const KEYS = ['customers.statement', 'vendors.statement'];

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
}

<?php

declare(strict_types=1);

namespace App\Support\Diagnostics;

use App\Models\BugReport;
use App\Support\TablePageSize;
use Illuminate\Http\Request;

final class BugReportList
{
    /** @return array<string, list<string>> */
    public static function filterRules(): array
    {
        return [
            'status' => ['nullable', 'in:'.implode(',', BugReport::STATUSES)],
            'category' => ['nullable', 'in:'.implode(',', BugReport::CATEGORIES)],
            'release' => ['nullable', 'string', 'max:64'],
            'company' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Keep navigation separate from the triage fields. Never forward a caller-supplied URL.
     *
     * @return array{list?: array<string, mixed>}
     */
    public static function context(Request $request): array
    {
        $list = $request->query('list');
        if (! is_array($list)) {
            return [];
        }

        $validator = validator($list, self::filterRules() + [
            'page' => ['integer', 'min:1', 'max:2147483647'],
            'per_page' => ['integer', 'in:'.implode(',', TablePageSize::OPTIONS)],
            'layout' => ['required', 'in:table,card'],
        ]);

        return $validator->fails() ? [] : ['list' => $validator->validated()];
    }
}

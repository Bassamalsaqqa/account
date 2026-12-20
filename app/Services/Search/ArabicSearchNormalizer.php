<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Shared conservative Arabic search normalizer and safe LIKE helper.
 *
 * Ensures SQL column expressions and user search queries apply identical folding
 * for Arabic diacritics/tashkeel, tatweel, alef variants, taa marbuta, and alef maqsura.
 */
final class ArabicSearchNormalizer
{
    /** @var list<array{0: string, 1: string}> */
    private const array CHAR_REPLACEMENTS = [
        ['أ', 'ا'],
        ['إ', 'ا'],
        ['آ', 'ا'],
        ['ٱ', 'ا'],
        ['ة', 'ه'],
        ['ى', 'ي'],
    ];

    /** Strippable Arabic harakat / tatweel codepoints for SQLite fallback where REGEXP_REPLACE is absent. */
    private const array STRIPPABLE_CODEPOINTS = [
        "\u{0640}",
        "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}",
        "\u{0650}", "\u{0651}", "\u{0652}", "\u{0653}", "\u{0654}",
        "\u{0655}", "\u{0656}", "\u{0657}", "\u{0658}", "\u{0659}",
        "\u{065A}", "\u{065B}", "\u{065C}", "\u{065D}", "\u{065E}",
        "\u{065F}", "\u{0670}",
    ];

    public static function containsArabic(string $text): bool
    {
        return preg_match('/(?=\p{Arabic})\p{L}/u', $text) === 1;
    }

    public static function fold(string $text): string
    {
        $stripped = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;

        return strtr($stripped, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);
    }

    public static function shouldApplyFolding(string $term): bool
    {
        $folded = self::fold($term);

        return trim($folded) !== '' && ($folded !== $term || self::containsArabic($folded));
    }

    public static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Add phone matching inside an existing OR group. Keep the stored number
     * and the original literal match. Only phone-shaped queries need this work.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $group
     */
    public static function orWherePhoneDigits(Builder $group, string $term, bool $prefixOnly = false): void
    {
        $comparison = self::phoneComparison($term);
        if ($comparison === null) {
            return;
        }
        [$phone, $digits] = $comparison;
        $prefix = $prefixOnly || str_starts_with($term, '+');
        $group->orWhereRaw("{$phone} LIKE ?", [($prefix ? '' : '%').$digits.'%']);
    }

    /**
     * Keep exact codes and phone numbers inside the first page of limited results.
     * The mobile customer endpoint uses an ID cursor and keeps its ID order.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function prioritizePartyMatches(Builder $query, string $term): void
    {
        $comparison = self::phoneComparison($term);
        if ($comparison === null) {
            // A short code or one containing letters still needs to survive the page limit.
            $query->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$term]);
        } else {
            [$phone, $digits] = $comparison;
            $query->orderByRaw("CASE WHEN code = ? THEN 0 WHEN {$phone} = ? THEN 1 ELSE 2 END", [$term, $digits]);
        }
    }

    /** @return array{string, string}|null Fixed phone expression and bound digits. */
    private static function phoneComparison(string $term): ?array
    {
        if (! preg_match('/\A\+?[0-9٠-٩۰-۹ ().-]+\z/u', $term)) {
            return null;
        }

        $separators = [' ', '+', '-', '.', '(', ')'];
        $equivalents = array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), str_split('01234567890123456789'));
        $digits = strtr(str_replace($separators, '', $term), $equivalents);
        if (strlen($digits) < 3) {
            return null;
        }

        // All expression fragments are fixed. Only the bound pattern comes from input.
        $phone = 'phone';
        foreach ($separators as $separator) {
            $phone = "REPLACE({$phone}, '{$separator}', '')";
        }
        foreach ($equivalents as $from => $to) {
            if (str_contains($digits, $to)) {
                $phone = "REPLACE({$phone}, '{$from}', '{$to}')";
            }
        }

        return [$phone, $digits];
    }

    public static function sqlFoldColumn(string $column, ?string $driver = null): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?$/D', $column) !== 1) {
            throw new \InvalidArgumentException("Unsafe SQL column identifier [{$column}].");
        }

        $driver ??= DB::connection()->getDriverName();
        $expr = "COALESCE({$column}, '')";

        if ($driver === 'sqlite') {
            foreach (self::STRIPPABLE_CODEPOINTS as $char) {
                $expr = "REPLACE({$expr}, '{$char}', '')";
            }
        } else {
            // MariaDB 10.4+/11.x & MySQL 8+ UTF-8 regex class matching PHP fold()
            $expr = "REGEXP_REPLACE({$expr}, '[\u{064B}-\u{065F}\u{0670}\u{0640}]', '')";
        }

        foreach (self::CHAR_REPLACEMENTS as [$from, $to]) {
            $expr = "REPLACE({$expr}, '{$from}', '{$to}')";
        }

        return $expr;
    }

    /**
     * Apply wildcard-escaped filtering. Party directories rank exact numeric matches first.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $plainCols
     * @param  list<string>  $arabicFoldCols
     * @param  (\Closure(Builder<TModel>): mixed)|null  $extraClause
     */
    public static function applySearchTerms(
        Builder $query,
        string $term,
        array $plainCols,
        array $arabicFoldCols = [],
        ?\Closure $extraClause = null
    ): void {
        $rawLike = '%'.self::escapeLike($term).'%';
        $folded = $arabicFoldCols !== [] ? self::fold($term) : '';
        // A search containing only marks must not turn into a match-all LIKE.
        $useArabicFold = trim($folded) !== '' && ($folded !== $term || self::containsArabic($term));
        $foldedLike = $useArabicFold ? '%'.self::escapeLike($folded).'%' : $rawLike;
        $foldedSqlCols = $useArabicFold
            ? array_map(static fn (string $col): string => self::sqlFoldColumn($col), $arabicFoldCols)
            : [];

        if (in_array('phone', $plainCols, true) && in_array('code', $plainCols, true)) {
            self::prioritizePartyMatches($query, $term);
        }

        $query->where(function (Builder $q) use ($term, $rawLike, $plainCols, $useArabicFold, $foldedLike, $foldedSqlCols, $extraClause): void {
            foreach ($plainCols as $index => $col) {
                if (preg_match('/^[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?$/D', $col) !== 1) {
                    throw new \InvalidArgumentException("Unsafe SQL column identifier [{$col}].");
                }
                $pattern = $col === 'phone' && str_starts_with($term, '+') ? substr($rawLike, 1) : $rawLike;
                $q->where($col, 'like', $pattern, $index === 0 ? 'and' : 'or');
            }

            if (in_array('phone', $plainCols, true)) {
                self::orWherePhoneDigits($q, $term);
            }
            if ($useArabicFold) {
                foreach ($foldedSqlCols as $expr) {
                    $q->orWhereRaw("{$expr} LIKE ?", [$foldedLike]);
                }
            }

            if ($extraClause !== null) {
                $extraClause($q);
            }
        });
    }
}

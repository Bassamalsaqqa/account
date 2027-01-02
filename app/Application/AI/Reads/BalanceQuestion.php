<?php

declare(strict_types=1);

namespace App\Application\AI\Reads;

use Illuminate\Support\Str;

/** Only whole current-position questions. A missing name requires a selected record. */
final readonly class BalanceQuestion
{
    private function __construct(public ?string $type, public ?string $name = null) {}

    public static function customerHistory(string $text): ?self
    {
        $text = Str::rtrim(Str::squish($text), '?.!؟');
        $when = '(?:متى|إيمتى|ايمتى|إمتى|امتى|إيمتا|ايمتا|إمتا|امتا)';
        $last = '[آا]خر مر[ةه]';
        $pattern = '~^(?:قديش|أديش|اديش|كم) (?:إلي|الي|لي|إلنا|النا) (?:عند|على) (.+?)'
            ."(?: ?[؟?،,.] ?| )و? ?(?:$last $when|$when $last) دفع ?(?:لي|لنا)$~uD";
        if (! preg_match($pattern, $text, $match)) {
            return null;
        }

        // Apply the same name, direction and temporal exclusions as a simple balance.
        $question = self::parse('قديش إلنا عند '.$match[1]);

        return $question?->name !== null ? $question : null;
    }

    public static function parse(string $text): ?self
    {
        $text = Str::rtrim(Str::squish($text), '?.!؟');
        if (preg_match('/\b(?:paid|collected|received|didn[’\x27]t|not|قبضت|دفعت|استلمت|ما|مش)\b/iu', $text)) {
            return null;
        }
        if (preg_match('/\b(?:yesterday|last month|as of|مبارح|امبارح|أمس|قبل|بتاريخ|الماضي)\b/iu', $text)) {
            return null;
        }
        if (in_array(strtolower($text), [
            'balance', 'what is the balance', 'what is his balance', 'what is her balance', 'how much does he owe', 'how much does she owe',
            'what do we owe him', 'what do we owe her', 'شو رصيده', 'شو رصيدها', 'كم عليه', 'قديش عليه',
            'قديش عليه دين', 'قديش عليها', 'قديش إلنا عليه', 'قديش علينا إله', 'قديش إله', 'كم له', 'قديش علينا اله', 'شو عليه', 'شو إله',
        ], true)) {
            return new self(null);
        }

        $patterns = [
            '~^(?:how much|what) does (.+) owe(?: us)?$~iu' => 'customer',
            '~^(?:how much|what) do we owe (.+)$~iu' => 'vendor',
            '~^(?:(?:what is|what[’\x27]s|show) )?(.+?)(?:[’\x27]s)? balance$~iu' => null,
            '~^(?:(?:what is|show) (?:the )?)?balance (?:of|for) (.+)$~iu' => null,
            '~^(?:(?:قديش|كم|شو) )?رصيد (.+)$~u' => null,
            '~^(?:قديش|كم|شو) (?:إلنا |النا )?(?:على|عليه|عند) (.+)$~u' => 'customer',
            '~^(?:قديش|كم) (.+) عليه$~u' => 'customer',
            '~^(?:قديش|كم) (.+) (?:إله|اله|له)$~u' => 'vendor',
            '~^(?:قديش|كم) علينا ل(.+)$~u' => 'vendor',
        ];
        foreach ($patterns as $pattern => $defaultType) {
            if (preg_match($pattern, $text, $match)) {
                return self::party($match[1], $defaultType);
            }
        }

        return null;
    }

    private static function party(string $value, ?string $type): ?self
    {
        if (preg_match('~^(?:(?:the |this )?(?:cash|bank|invoice|stock|account)|(?:ال)?(?:صندوقي|صندوق|بنك|فاتورة|حساب|مخزون)|هالفاتورة)\b~iu', $value)) {
            return null;
        }
        // Indefinite role words can be part of a registered name. Keep them
        // intact for exact matching, but never accept a conflicting direction.
        if (($type === 'vendor' && preg_match('~^(?:عميل|زبون)\b~u', $value))
            || ($type === 'customer' && preg_match('~^مورد\b~u', $value))) {
            return null;
        }
        if (preg_match('~^(?:(?:the selected|selected|this|the) )?(customer|vendor|supplier|الزبون|لزبون|لعميل|هالزبون|العميل|المورد|هالمورد|لمورد)(?: (.+))?$~iu', $value, $match)) {
            $explicit = in_array(strtolower($match[1]), ['customer', 'الزبون', 'لزبون', 'لعميل', 'هالزبون', 'العميل'], true) ? 'customer' : 'vendor';
            if ($type !== null && $explicit !== $type) {
                return null;
            }
            $type = $explicit;
            if (! isset($match[2])) {
                return new self($type);
            }
            $value = $match[2];
        }

        return preg_match("~^[\\p{L}\\p{N}][\\p{L}\\p{M}\\p{N} .'’&_-]{0,149}$~uD", $value)
            ? new self($type, $value) : null;
    }
}

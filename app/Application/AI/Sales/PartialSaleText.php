<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Parse the entire instruction. Free text slots still require exact company evidence. */
final class PartialSaleText
{
    private const WORDS = [
        'واحد' => '1', 'واحدة' => '1', 'وحدة' => '1', 'تنين' => '2', 'اتنين' => '2', 'اثنين' => '2', 'ثنتين' => '2',
        'ثلاث' => '3', 'ثلاثة' => '3', 'تلات' => '3', 'تلاتة' => '3', 'أربع' => '4', 'اربع' => '4', 'أربعة' => '4', 'اربعة' => '4',
        'خمس' => '5', 'خمسة' => '5', 'ست' => '6', 'ستة' => '6', 'سبع' => '7', 'سبعة' => '7', 'ثمان' => '8', 'ثمانية' => '8',
        'تمان' => '8', 'تمانية' => '8', 'تسع' => '9', 'تسعة' => '9', 'عشر' => '10', 'عشرة' => '10', 'عشرين' => '20',
        'ثلاثين' => '30', 'أربعين' => '40', 'خمسين' => '50', 'ستين' => '60', 'سبعين' => '70', 'ثمانين' => '80', 'تسعين' => '90', 'مية' => '100', 'مئة' => '100', 'ميتين' => '200',
    ];

    private const DUAL = [
        'علبتين' => 'علبة', 'رزمتين' => 'رزمة', 'قطعتين' => 'قطعة', 'حبتين' => 'حبة', 'كرتونتين' => 'كرتونة',
        'كيلوين' => 'كيلو', 'لترين' => 'لتر', 'صندوقين' => 'صندوق', 'كيسين' => 'كيس', 'بكيتين' => 'بكيت',
    ];

    private const UNITS = [
        ['ream', 'reams', 'رزمة', 'رزم'], ['box', 'boxes', 'علبة', 'علب'], ['piece', 'pieces', 'قطعة', 'قطع', 'حبة', 'حبات'],
        ['carton', 'cartons', 'كرتونة', 'كراتين'], ['kg', 'kilogram', 'kilograms', 'كيلو', 'كيلوغرام'],
        ['litre', 'liter', 'litres', 'liters', 'لتر', 'لترات'], ['صندوق', 'صناديق'], ['كيس', 'أكياس'], ['بكيت', 'بكيتات'],
    ];

    private static function normalize(string $text): string
    {
        return Str::squish(strtr($text, array_combine(
            mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫،'), str_split('01234567890123456789.,')
        )));
    }

    /**
     * Only a reply to a specific private review supplies these lines. Reject
     * ambiguous units even when the old quantity would appear to disambiguate.
     *
     * @param  list<array{line_ref:string,quantity:string,unit:string}>  $lines
     * @return array<string,string>|null
     */
    public static function correction(string $text, array $lines): ?array
    {
        if (mb_strlen($text) > 128 || preg_match('/[\p{Cf}\p{Cc}]/u', $text) !== 0) {
            return null;
        }
        $text = self::normalize($text);
        if (preg_match('/^(?:قبضت|cash received) ((?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,2})?)(?: ILS| شيكل)?$/iuD', $text, $match)) {
            $cash = BigDecimal::of($match[1])->toScale(2);

            return $cash->isPositive() ? ['kind' => 'set_cash_received', 'cash_received' => (string) $cash] : null;
        }
        if (! preg_match('/^(?:قصدي|I meant) ([\p{L}0-9]+) ([\p{L}]+) (?:مش|not) ([\p{L}0-9]+)$/iuD', $text, $match)) {
            return null;
        }
        $next = self::WORDS[$match[1]] ?? $match[1];
        $previous = self::WORDS[$match[3]] ?? $match[3];
        if (! preg_match('/^[1-9][0-9]{0,13}$/D', $next) || ! preg_match('/^[1-9][0-9]{0,13}$/D', $previous)
            || $next === $previous) {
            return null;
        }
        $units = self::units($match[2]);
        $matches = array_values(array_filter($lines, static fn ($line) => in_array(strtolower($line['unit']), $units, true)));
        if (count($matches) !== 1 || ! BigDecimal::of($matches[0]['quantity'])->isEqualTo($previous)) {
            return null;
        }

        return ['kind' => 'set_quantity', 'line_ref' => $matches[0]['line_ref'], 'quantity' => $next];
    }

    /** @return array<string,mixed> */
    public function parse(string $text): array
    {
        if (mb_strlen($text) > 4096 || preg_match('/[\p{Cf}\p{Cc}]/u', $text) !== 0) {
            throw new InvalidArgumentException('Invalid sale text.');
        }
        $text = self::normalize($text);
        $number = '(?:[1-9][0-9]{0,13}|0)';
        $words = implode('|', array_keys(self::WORDS));
        $quantity = "$number(?:[.][0-9]{1,6})?|$words|".implode('|', array_keys(self::DUAL));
        $money = "$number(?:[.][0-9]{1,2})?|$words";
        $label = '[\p{L}0-9][\p{L}\p{M}0-9 ._\'-]{0,199}';
        $separator = ' ?[,.] ?';
        if (preg_match("~^sell (.+?) to ($label)$separator(?:ILS |₪ ?)?($money) cash received[.]?$~iuD", $text, $m)) {
            $locale = 'en';
            [, $items, $customer, $cash] = $m;
            $customers = [trim($customer)];
            $split = '~ ?, ?(?:and )?| and ~iu';
        } elseif (preg_match("~^(?:بيع |بعت )?ل ?($label?) (?=(?:$quantity) )(.+?)$separator(?:و ?)?قبضت ($money)(?: شيكل| شواكل| ILS| ?₪)?(?: كاش| نقدي| نقدا)?(?: والباقي (?:عليه|عليها|عليهم))?[.]?$~iuD", $text, $m)) {
            $locale = 'ar';
            [, $customer, $items, $cash] = $m;
            $customers = [$customer];
            if (str_starts_with($customer, 'ل')) {
                $customers[] = 'ا'.$customer;
            }
            $split = "~ ?, ?(?:و ?(?=(?:$quantity) ))?| و ?(?=(?:$quantity) )~u";
        } else {
            throw new InvalidArgumentException('Specify the sale items, customer and cash received.');
        }
        $cash = self::WORDS[$cash] ?? $cash;
        $parts = preg_split($split, $items, 101);
        if (! $parts || count($parts) > 100 || ! preg_match('/[1-9]/', $cash)) {
            throw new InvalidArgumentException('Specify 1–100 items and positive cash received.');
        }
        $lines = [];
        foreach ($parts as $part) {
            if (! preg_match("~^($quantity) ($label)$~uD", trim($part), $match)) {
                throw new InvalidArgumentException('Specify a quantity and item.');
            }
            [, $amount, $name] = $match;
            $dual = self::DUAL[$amount] ?? null;
            $amount = $dual ? '2' : (self::WORDS[$amount] ?? $amount);
            if (! preg_match('/[1-9]/', $amount)) {
                throw new InvalidArgumentException('Quantity must be positive.');
            }
            $lines[] = ['line_ref' => (string) Str::uuid(), 'quantity' => $amount, 'names' => [$name],
                'unit' => $dual ? self::units($dual) : [], 'basis' => ['kind' => 'catalogue']];
        }

        return ['locale' => $locale, 'customer' => $customers, 'lines' => $lines, 'cash' => $cash];
    }

    /** @return list<string> */
    public static function units(string $name): array
    {
        foreach (self::UNITS as $aliases) {
            if (in_array(strtolower($name), $aliases, true)) {
                return $aliases;
            }
        }

        return [$name];
    }
}

<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Match the whole request. Unrecognized payment instructions must never be discarded. */
final class PartialSaleText
{
    /** @return array<string,mixed> */
    public function parse(string $text): array
    {
        $text = Str::squish(strtr($text, array_combine(
            mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫،'), str_split('01234567890123456789.,')
        )));
        $quantity = '([1-9][0-9]{0,13}(?:\.[0-9]{1,6})?|0\.[0-9]{1,6})';
        $cash = '([0-9]{1,14}(?:\.[0-9]{1,2})?)';
        $item = $quantity.' (?:(reams?|boxes|box|pieces?) )?([a-z0-9][a-z0-9._-]{0,63})';
        if (preg_match("~^sell $item, $item,? and $item to ([^,]{1,150}), (?:ILS )?$cash cash received\.?$~iuD", $text, $m)) {
            $lines = [];
            foreach ([1, 4, 7] as $i) {
                $lines[] = $this->line($m[$i], [$m[$i + 2]], strtolower($m[$i + 1]));
            }

            return ['locale' => 'en', 'customer' => [$m[10]], 'lines' => $lines, 'cash' => $m[11]];
        }
        if (preg_match("~^(?:بيع |بعت )?ل([\\p{Arabic} ]{2,80}?) $quantity رزم(?:ة)? ورق A4 و ?$quantity دفاتر (جامعية|ملاحظات) و ?(?:علبتين|$quantity علب) (حبر أقلام|أقلام زرق)[.,] قبضت $cash(?: شيكل)?(?: نقدي)?(?: والباقي عليهم)?\\.?$~iuD", $text, $m)) {
            $customer = str_starts_with($m[1], 'ل') ? 'ا'.$m[1] : $m[1];
            $book = $m[4] === 'جامعية' ? 'دفتر جامعي' : 'دفتر ملاحظات';

            return ['locale' => 'ar', 'customer' => [$customer, 'مكتبة '.$customer], 'cash' => $m[7], 'lines' => [
                $this->line($m[2], ['ورق A4', 'ورق أبيض A4', 'ورق A4 أبيض'], 'ream'),
                $this->line($m[3], [$book, 'دفاتر '.$m[4]], ''),
                $this->line($m[5] ?: '2', [$m[6]], 'box'),
            ]];
        }
        throw new InvalidArgumentException('Specify the sale items, customer and cash received.');
    }

    /** @param list<string> $names
     * @return array<string,mixed>
     */
    private function line(string $quantity, array $names, string $unit): array
    {
        return ['line_ref' => (string) Str::uuid(), 'quantity' => $quantity, 'names' => $names, 'unit' => match ($unit) {
            'reams', 'ream' => ['ream', 'رزمة'],
            'boxes', 'box' => ['box', 'علبة'],
            'pieces', 'piece' => ['piece', 'قطعة'],
            default => [],
        }, 'basis' => ['kind' => 'catalogue']];
    }
}

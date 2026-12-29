<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

final readonly class PartyPaymentInput
{
    private const FORMS = [
        'Receive %s ILS cash from customer %s into %s today (?:unallocated|invoice %s)' => 'customer.receipt',
        'Pay %s ILS cash to supplier %s from %s today (?:unallocated|invoice %s)' => 'vendor.payment',
        'قبضت %s شيكل نقدا من العميل %s في %s اليوم (?:على الحساب|لفاتورة %s)' => 'customer.receipt',
        'دفعت %s شيكل نقدا للمورد %s من %s اليوم (?:على الحساب|لفاتورة %s)' => 'vendor.payment',
    ];

    private function __construct(
        public string $kind,
        public string $amount,
        public string $party,
        public string $account,
        public ?string $invoice,
        public bool $arabic,
    ) {}

    public static function parse(string $text): ?self
    {
        $text = trim($text, ' ');
        if (! preg_match('/\A(?:Receive|Pay|قبضت|دفعت)(?:\s|$)/iu', $text)) {
            return null;
        }

        $name = '"([^"\p{C}<>]{1,120})"';
        foreach (self::FORMS as $form => $kind) {
            $pattern = sprintf($form, '([0-9٠-٩]{1,12}(?:[.٫][0-9٠-٩]{1,2})?)', $name, $name, $name);
            if (! preg_match('/\A'.$pattern.'\z/iu', $text, $matches)) {
                continue;
            }
            $amount = BigDecimal::of(strtr($matches[1], [
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.',
            ]));
            foreach (array_slice($matches, 2) as $label) {
                if (trim($label) !== $label || ! preg_match('/[\p{L}\p{N}]/u', $label)) {
                    throw new InvalidArgumentException;
                }
            }
            if (! $amount->isPositive()) {
                throw new InvalidArgumentException;
            }

            return new self($kind, (string) $amount->toScale(2), $matches[2], $matches[3],
                $matches[4] ?? null, str_contains($form, 'اليوم'));
        }

        throw new InvalidArgumentException;
    }
}

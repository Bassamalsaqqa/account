<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use App\Services\Money\MoneyValues;
use Brick\Math\Exception\MathException;
use Closure;
use InvalidArgumentException;

trait CheckTransferValues
{
    protected function amountRule(string $currency): Closure
    {
        return static function (string $attribute, string $value, Closure $fail) use ($currency): void {
            try {
                MoneyValues::amount($value, $currency);
            } catch (InvalidArgumentException|MathException) {
                $fail(__('check_transfer.invalid_amount', ['currency' => $currency]));
            }
        };
    }

    protected function rateRule(string $currency, string $baseCurrency): Closure
    {
        return static function (string $attribute, string $value, Closure $fail) use ($currency, $baseCurrency): void {
            try {
                MoneyValues::rate($value, $currency, $baseCurrency);
            } catch (InvalidArgumentException|MathException) {
                $fail(__('check_transfer.invalid_rate'));
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Rules;

use App\Domain\Money\ValueObjects\ExchangeRate;
use Brick\Math\Exception\MathException;
use Brick\Math\Exception\RoundingNecessaryException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final class PayrollExchangeRate implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            // MoneyValues accepts leading fractions without an integer part.
            if (is_string($value) && str_starts_with($value, '.')) {
                $value = '0'.$value;
            }
            $rate = PositiveExactDecimal::parse($value, ExchangeRate::DEFAULT_SCALE);
            if ($rate->isGreaterThan(ExchangeRate::MAX_MAGNITUDE)) {
                $fail(__('payroll.rate_max', ['max' => ExchangeRate::MAX_MAGNITUDE]));
            }
        } catch (RoundingNecessaryException) {
            $fail(__('payroll.rate_precision', ['scale' => ExchangeRate::DEFAULT_SCALE]));
        } catch (InvalidArgumentException|MathException) {
            $fail(__('payroll.rate_positive'));
        }
    }
}

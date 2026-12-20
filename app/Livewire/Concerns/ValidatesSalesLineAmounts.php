<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Support\QuantityStep;
use App\Support\SalesLineInput;

trait ValidatesSalesLineAmounts
{
    /** Recheck preview syntax without dismissing stock, lot or posting errors. */
    private function salesLineAmountsAreExact(bool $editing = false): bool
    {
        $errors = $this->getErrorBag();
        $message = __('commands.exact_string_required');
        $valid = true;

        foreach ($this->lines as $index => $line) {
            foreach (['quantity', 'unit_price', 'discount_value'] as $field) {
                $key = "lines.{$index}.{$field}";
                $value = $line[$field];
                if (! is_string($value) || preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value) !== 1) {
                    if (! $editing || $field === 'discount_value' || ! SalesLineInput::incomplete($value)) {
                        $this->addError($key, $message);
                    }
                    $valid = false;

                    continue;
                }

                if (! $errors->has($key)) {
                    continue;
                }

                $previous = $errors->get($key);
                if (in_array($message, $previous, true)) {
                    // A refused step can share this error with a malformed decimal.
                    // Validate the selected unit before retiring either warning.
                    if ($field === 'quantity' && ! empty($line['product_id'])) {
                        [$unit, $unitError] = $this->resolveDocumentLineUnit($line);
                        if ($unitError !== null || ! QuantityStep::fitsUnitPrecision($value, $unit)) {
                            $valid = false;

                            continue;
                        }
                    }

                    $errors->forget($key);
                    foreach ($previous as $error) {
                        if ($error !== $message) {
                            $errors->add($key, $error);
                        }
                    }
                }
            }
        }

        return $valid;
    }
}

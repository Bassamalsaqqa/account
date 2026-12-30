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
        $prompts = [
            'quantity' => __('sales.finish_quantity'),
            'unit_price' => __('sales.finish_unit_price'),
        ];
        $valid = true;

        foreach ($this->lines as $index => $line) {
            foreach (['quantity', 'unit_price', 'discount_value'] as $field) {
                $key = "lines.{$index}.{$field}";
                $value = $line[$field];
                if (! is_string($value) || preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value) !== 1) {
                    $incomplete = isset($prompts[$field]) && SalesLineInput::incomplete($value);
                    if (! $editing || ! $incomplete) {
                        $this->addError($key, $incomplete ? $prompts[$field] : $message);
                    }
                    $valid = false;

                    continue;
                }

                if (! $errors->has($key)) {
                    continue;
                }

                $previous = $errors->get($key);
                $syntaxErrors = [$message, $prompts[$field] ?? $message];
                if (array_intersect($syntaxErrors, $previous)) {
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
                        if (! in_array($error, $syntaxErrors, true)) {
                            $errors->add($key, $error);
                        }
                    }
                }
            }
        }

        return $valid;
    }
}

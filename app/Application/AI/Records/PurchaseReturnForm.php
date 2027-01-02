<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use InvalidArgumentException;

final class PurchaseReturnForm
{
    /**
     * @param  array<string,mixed>  $form
     * @return array{purchase_number:string,sku:string,quantity:string,reason:string}
     */
    public static function normalize(array $form): array
    {
        if (count($form) !== 4) {
            throw new InvalidArgumentException;
        }

        return [
            'purchase_number' => TradeOpeningForm::text($form['purchase_number'] ?? null, 100),
            'sku' => TradeOpeningForm::text($form['sku'] ?? null, 100),
            'quantity' => StockTransferForm::quantity($form['quantity'] ?? null),
            'reason' => TradeOpeningForm::text($form['reason'] ?? null, 200),
        ];
    }
}

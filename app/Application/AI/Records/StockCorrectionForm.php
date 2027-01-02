<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use InvalidArgumentException;

final class StockCorrectionForm
{
    private const FIELDS = ['product', 'warehouse', 'unit_code', 'quantity', 'lot_number', 'expiry_date', 'unit_cost_base', 'reason'];

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(string $action, array $form): array
    {
        if (! in_array($action, [...StockCorrections::ACTIONS, StockCorrections::OPENING], true) || count($form) !== count(self::FIELDS)
            || array_diff(self::FIELDS, array_keys($form))) {
            throw new InvalidArgumentException;
        }
        $price = $form['unit_cost_base'];
        $expiry = $form['expiry_date'];
        $warehouse = StockTransferForm::text($form['warehouse'], 100);
        if (strcasecmp($warehouse, 'WH-TRANSIT') === 0
            || (in_array($action, ['stock.increase_priced', StockCorrections::OPENING], true) !== ($price !== null))
            || ($action === StockCorrections::OPENING && (($form['lot_number'] === null) !== ($expiry === null)))
            || ($price !== null && (! is_string($price) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $price)))
            || ($expiry !== null && ($form['lot_number'] === null || ! self::validDate($expiry)
                || ! in_array($action, ['stock.increase', 'stock.increase_priced', StockCorrections::OPENING], true)))
            || ($action === 'stock.dispose' && $form['lot_number'] === null)) {
            throw new InvalidArgumentException;
        }

        return [
            'product' => StockTransferForm::text($form['product'], 100),
            'warehouse' => $warehouse,
            'unit_code' => StockTransferForm::text($form['unit_code'], 32),
            'quantity' => StockTransferForm::quantity($form['quantity']),
            'lot_number' => $form['lot_number'] === null ? null : StockTransferForm::text($form['lot_number'], 100),
            'expiry_date' => $expiry,
            'unit_cost_base' => $price,
            'reason' => StockTransferForm::text($form['reason'], 200),
        ];
    }

    public static function validDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}

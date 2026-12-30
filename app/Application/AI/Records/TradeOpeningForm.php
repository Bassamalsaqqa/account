<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use InvalidArgumentException;
use Normalizer;

final class TradeOpeningForm
{
    private const FIELDS = ['party_code', 'opening_date', 'due_date', 'amount', 'original_reference'];

    /**
     * @param  array<string,mixed>  $form
     * @return array{party_code:string,opening_date:string,due_date:?string,amount:string,original_reference:?string}
     */
    public static function normalize(string $action, array $form): array
    {
        if (! in_array($action, TradeOpenings::ACTIONS, true) || count($form) !== count(self::FIELDS)
            || array_diff(self::FIELDS, array_keys($form))) {
            throw new InvalidArgumentException;
        }
        $code = self::text($form['party_code'], 64);
        $amount = $form['amount'];
        if (! preg_match('/\A[\x20-\x7e\x{0606}-\x{061b}\x{061d}-\x{06dc}\x{06de}-\x{06ff}\x{0750}-\x{077f}\x{08a0}-\x{08e1}\x{08e3}-\x{08ff}]+\z/u', $code)
            || ! is_string($amount) || ! preg_match('/\A(?:0|[1-9][0-9]{0,11})\.[0-9]{2}\z/', $amount) || $amount === '0.00') {
            throw new InvalidArgumentException;
        }

        return [
            'party_code' => $code,
            'opening_date' => self::date($form['opening_date']),
            'due_date' => $form['due_date'] === null ? null : self::date($form['due_date']),
            'amount' => $amount,
            'original_reference' => $form['original_reference'] === null ? null : self::text($form['original_reference'], 100),
        ];
    }

    private static function date(mixed $date): string
    {
        if (! is_string($date) || ! StockCorrectionForm::validDate($date) || $date < '1000-01-01') {
            throw new InvalidArgumentException;
        }

        return $date;
    }

    public static function text(mixed $value, int $limit): string
    {
        $value = StockTransferForm::text($value, $limit);
        if (! Normalizer::isNormalized($value) || preg_match('/[<>\p{C}\p{Zl}\p{Zp}\x{034f}\x{115f}\x{1160}\x{17b4}\x{17b5}\x{180b}-\x{180d}\x{180f}\x{2800}\x{3164}\x{ffa0}\x{fe00}-\x{fe0f}\x{e0100}-\x{e01ef}]/u', $value)) {
            throw new InvalidArgumentException;
        }

        return $value;
    }
}

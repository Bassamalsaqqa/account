<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Application\AI\SalesProposalSchema;
use App\Services\Sales\SalesDocumentRules;
use InvalidArgumentException;

/** Only monetary and date tokens are normalized. Quoted company names remain literal. */
final readonly class ExpenseTransferText
{
    private function __construct(
        public string $kind,
        public string $amount,
        public string $currency,
        public string $account,
        public string $counterparty,
        public ?string $date,
        public string $locale,
    ) {}

    public static function parse(string $text): ?self
    {
        $text = trim($text, ' ');
        $english = "(?:do not |don't )?(?:record |paid )?(?:cash |bank |internal |external )?(?:expense|transfer)";
        $arabic = '(?:لا |ما )?(?:(?:سجّ?ل |تسجّ?ل |دفعت )?(?:مصروف|تحويل)|حوّ?ل)';
        if (! preg_match("~\A(?:$english|$arabic)(?= |\z)~iu", $text)) {
            return null;
        }
        if (mb_strlen($text) > 4096 || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $text) !== 0) {
            throw new InvalidArgumentException;
        }

        $money = '(?<amount>\S{1,17}) (?<currency>[A-Z]{3}|شيكل|شواكل|₪)';
        $account = '"(?<account>[^"<>]{1,120})"';
        $other = '"(?<other>[^"<>]{1,120})"';
        $when = '(?:today|on (?<date>\S{10}))';
        $whenAr = '(?:اليوم|بتاريخ (?<date>\S{10}))';
        if (preg_match("~\A(?:(?:record|paid) )?cash expense $money for $other from $account $when\z~iu", $text, $parts)) {
            $kind = 'expense.cash';
            $locale = 'en';
        } elseif (preg_match("~\A(?:سجّ?ل |دفعت )?مصروف نقدي $money لفئة $other من $account $whenAr\z~iu", $text, $parts)) {
            $kind = 'expense.cash';
            $locale = 'ar';
        } elseif (preg_match("~\A(?:record )?internal transfer $money from $account to $other $when\z~iu", $text, $parts)) {
            $kind = 'account.transfer';
            $locale = 'en';
        } elseif (preg_match("~\A(?:سجّ?ل )?تحويل داخلي $money من $account (?:إلى|الى) $other $whenAr\z~iu", $text, $parts)) {
            $kind = 'account.transfer';
            $locale = 'ar';
        } else {
            throw new InvalidArgumentException;
        }

        $digits = app(SalesProposalSchema::class);
        $amount = $digits->normalizeDigits($parts['amount']);
        if (! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,2})?\z/', $amount)) {
            throw new InvalidArgumentException;
        }
        $date = isset($parts['date']) ? $digits->normalizeDigits($parts['date']) : null;
        if ($date !== null) {
            app(SalesDocumentRules::class)->date($date);
            if ($date < '1000-01-01') {
                throw new InvalidArgumentException;
            }
        }
        $currency = match ($parts['currency']) {
            'شيكل', 'شواكل', '₪' => 'ILS',
            default => strtoupper($parts['currency']),
        };

        return new self($kind, $amount, $currency, $parts['account'], $parts['other'], $date, $locale);
    }
}

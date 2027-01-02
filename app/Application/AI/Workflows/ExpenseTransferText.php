<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Application\AI\SalesProposalSchema;
use App\Models\MoneyAccount;
use App\Services\Sales\SalesDocumentRules;
use InvalidArgumentException;

/** Only monetary and date tokens are normalized. Quoted company names remain literal. */
final readonly class ExpenseTransferText
{
    private function __construct(
        public string $kind,
        public string $amount,
        public ?string $currency,
        public string $account,
        public string $counterparty,
        public ?string $date,
        public string $locale,
        public bool $genericAccounts = false,
    ) {}

    public static function parse(string $text): ?self
    {
        $text = trim($text, ' ');
        $short = self::shortForm($text);
        if ($short !== null) {
            return $short;
        }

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

        $amount = self::amount($parts['amount']);
        $date = isset($parts['date']) ? app(SalesProposalSchema::class)->normalizeDigits($parts['date']) : null;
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

    private static function shortForm(string $text): ?self
    {
        $money = '(?<amount>[0-9٠-٩۰-۹.٫]{1,17})(?: (?<currency>ILS|شيكل|شواكل|₪))?';
        $cash = '(?:the )?(?:cash(?: drawer| box)?|cashbox|drawer|till)';
        $cashAr = '(?:الصندوق|الدرج)';
        // Only claim the complete delivery phrase. Other دفعت instructions may be supplier payments.
        foreach ([
            "حطّ? $money من $cashAr (?:بالبنك|للبنك|إلى البنك|الى البنك)(?: اليوم)?" => ['account.transfer', 'ar', MoneyAccount::TYPE_BANK],
            "(?:put|move|transfer) $money from $cash (?:in|into|to) (?:the )?bank(?: account)?(?: today)?" => ['account.transfer', 'en', MoneyAccount::TYPE_BANK],
            "دفعت $money توصيل من $cashAr(?: اليوم)?" => ['expense.cash', 'ar', 'توصيل'],
            "(?:I )?paid $money (?:for )?delivery from $cash(?: today)?" => ['expense.cash', 'en', 'Delivery'],
        ] as $pattern => [$kind, $locale, $other]) {
            if (preg_match("~\A$pattern\z~iu", $text, $parts)) {
                $currency = ($parts['currency'] ?? '') === '' ? null : 'ILS';

                return new self($kind, self::amount($parts['amount']), $currency, MoneyAccount::TYPE_CASH, $other, null, $locale, true);
            }
        }

        return null;
    }

    private static function amount(string $token): string
    {
        $amount = app(SalesProposalSchema::class)->normalizeDigits($token);
        if (! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,2})?\z/', $amount)) {
            throw new InvalidArgumentException;
        }

        return $amount;
    }
}

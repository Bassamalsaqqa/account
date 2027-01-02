<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class TradeRegisterReturn
{
    public static function sales(string $id): string
    {
        return self::target('invoices.index', $id, ['customer'], ['draft', 'posted', 'void', 'outstanding', 'partial']);
    }

    public static function purchases(string $id): string
    {
        return self::target('purchases.index', $id, ['vendor'], ['draft', 'posted', 'void']);
    }

    public static function receipts(string $id): string
    {
        return self::target('payments.index', $id, ['customer', 'account']);
    }

    public static function vendorPayments(string $id): string
    {
        return self::target('vendor-payments.index', $id, ['vendor', 'account']);
    }

    /**
     * Rebuild a named local route. Never redirect to a supplied address or forward unknown parameters.
     *
     * @param  list<string>  $filterIds
     * @param  list<string>  $states
     */
    private static function target(string $route, string $id, array $filterIds, array $states = []): string
    {
        $list = route($route);
        $previous = (string) request()->headers->get('referer');
        if (Str::before($previous, '?') !== $list) {
            return $list;
        }

        parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
        $filters = [];
        if (is_string($query['q'] ?? null)) {
            $filters['q'] = $query['q'];
        }
        if (in_array($query['status'] ?? null, $states, true)) {
            $filters['status'] = $query['status'];
        }
        if ($route === 'invoices.index' && is_string($query['date'] ?? null)
            && validator(['date' => $query['date']], ['date' => 'required|date_format:Y-m-d'])->passes()) {
            $filters['date'] = $query['date'];
        }
        foreach ([...$filterIds, 'per_page', 'page'] as $key) {
            $value = $query[$key] ?? null;
            if (! is_string($value) || ! ctype_digit($value) || (int) $value < 1) {
                continue;
            }
            $filters[$key] = $key === 'per_page' ? TablePageSize::resolve($value) : (int) $value;
        }

        return route($route, $filters).'#return-trade-'.rawurlencode($id);
    }
}

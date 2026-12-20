<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class TradeRegisterReturn
{
    public static function sales(string $id): string
    {
        return self::target('invoices.index', 'customer', $id);
    }

    public static function purchases(string $id): string
    {
        return self::target('purchases.index', 'vendor', $id);
    }

    /** Rebuild a named local route. Never redirect to a supplied address or forward unknown parameters. */
    private static function target(string $route, string $party, string $id): string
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
        $states = ['draft', 'posted', 'void'];
        if ($party === 'customer') {
            $states[] = 'outstanding';
        }
        if (in_array($query['status'] ?? null, $states, true)) {
            $filters['status'] = $query['status'];
        }
        foreach ([$party, 'per_page', 'page'] as $key) {
            $value = $query[$key] ?? null;
            if (! is_string($value) || ! ctype_digit($value) || (int) $value < 1) {
                continue;
            }
            $filters[$key] = $key === 'per_page' ? TablePageSize::resolve($value) : (int) $value;
        }

        return route($route, $filters).'#return-trade-'.rawurlencode($id);
    }
}

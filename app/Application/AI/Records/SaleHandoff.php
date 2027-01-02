<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\Unit;
use Brick\Math\BigDecimal;

/** Translate a locked, freshly rechecked partial sale into the ordinary editable draft form. */
final class SaleHandoff
{
    /** @param array<string,mixed> $sale
     * @return array<string,mixed> */
    public static function form(AssistantIdentity $who, array $sale): array
    {
        $terms = $sale['terms'];
        $private = $sale['private'];
        $units = Unit::where('company_id', $who->company->id)->where('active', true)
            ->whereIn('public_id', array_column(array_column($terms['lines'], 'unit'), 'id'))
            ->lockForUpdate()->pluck('code', 'public_id');
        $lines = [];
        foreach ($terms['lines'] as $line) {
            $lines[] = ['product' => $line['product']['label'], 'quantity' => $line['quantity'],
                'unit_code' => $units->get($line['unit']['id']) ?? throw AssistantFault::stale(),
                'tax_code' => null, 'unit_price' => match ($line['basis']['kind']) {
                    'catalogue' => null,
                    'manual', 'selected_prior' => $line['unit_price'],
                    default => throw AssistantFault::stale(),
                }];
        }

        return SalesDraftForm::normalize(['customer' => $terms['customer']['label'], 'warehouse' => $terms['warehouse']['label'],
            'document_locale' => $private['document_locale'], 'due_date' => $private['due_date'], 'lines' => $lines], true);
    }

    /**
     * Only the server can supply these identities, from the rechecked cash review.
     *
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $form
     * @return array<string,array{string,string}>
     */
    public static function selections(array $terms, array $form): array
    {
        $pins = [];
        foreach (['customer', 'warehouse'] as $field) {
            $pins[$field] = [$form[$field], $terms[$field]['id']];
        }
        foreach ($form['lines'] as $i => $line) {
            $pins['product'.$i] = [$line['product'], $terms['lines'][$i]['product']['id']];
        }

        return $pins;
    }

    /** @param array<string,mixed> $sale
     * @param array<string,mixed> $draft */
    public static function verify(array $sale, array $draft): void
    {
        $before = $sale['terms'];
        $after = $draft['terms'];
        $source = $sale['private'];
        $data = $draft['private']['data'];
        if ($before['intent'] !== 'sale.cash.partial' || $draft['action'] !== 'sale.draft'
            || ! BigDecimal::of($before['cash_received'])->isPositive() || ! BigDecimal::of($before['due'])->isPositive()
            || $before['currency'] !== 'ILS' || $before['minor_units'] !== 2 || $after['currency'] !== $before['currency']
            || $data['exchange_rate'] !== '1' || $data['currency_code'] !== $after['currency']
            || $before['business_date'] !== $after['issue_date'] || $source['issue_date'] !== $data['issue_date']
            || $source['document_locale'] !== $data['document_locale'] || $source['due_date'] !== null || $data['due_date'] !== null
            || $before['customer']['id'] !== $after['customer']['id'] || $source['customer_id'] !== $data['customer_id']
            || $before['warehouse']['id'] !== $after['warehouse']['id'] || $source['warehouse_id'] !== $data['warehouse_id']
            || $before['discount'] !== '0.00' || $before['tax'] !== '0.00' || $after['tax_amount'] !== $before['tax']
            || $after['subtotal'] !== $before['total'] || $after['total'] !== $before['total']
            || count($before['lines']) !== count($after['lines']) || count($data['lines']) !== count($before['lines'])) {
            throw AssistantFault::stale();
        }
        foreach ($before['lines'] as $i => $line) {
            $next = $after['lines'][$i];
            $detail = $source['lines'][$i];
            $saved = $data['lines'][$i];
            if (! $detail['track_stock'] || $detail['product_id'] !== $saved['product_id']
                || $detail['product_unit_id'] !== $saved['product_unit_id']
                || $line['product']['id'] !== $next['product']['id'] || $line['unit']['id'] !== $next['unit']['id']
                || ! BigDecimal::of($line['conversion'])->isEqualTo($draft['private']['ratios'][$i])
                || $line['quantity'] !== $next['quantity'] || $line['quantity'] !== $saved['quantity']
                || $line['unit_price'] !== $next['unit_price'] || $line['unit_price'] !== $saved['unit_price']
                || $next['basis'] !== ($line['basis']['kind'] === 'catalogue' ? 'catalogue' : 'manual')
                || $line['discount'] !== '0.00' || $line['tax_rate'] !== '0' || $line['tax_inclusive'] !== false
                || $detail['tax_rate_id'] !== null || $saved['tax_rate_id'] !== null || $next['tax'] !== null
                || $line['tax'] !== '0.00' || $next['tax_amount'] !== $line['tax'] || $next['total'] !== $line['line_total']) {
                throw AssistantFault::stale();
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use App\Models\Customer;
use App\Models\ProductUnit;
use App\Models\Unit;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** CustomerLastPriceQuery ordering with eligibility applied before ranking. */
final class PreviousSalePrice
{
    /** @return array<string,string>|null */
    public function find(Customer $customer, ProductUnit $selection, Unit $unit, string $date, string $locale): ?array
    {
        $row = DB::table('sales_invoice_lines as l')->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')
            ->where('l.company_id', $customer->company_id)->where('i.company_id', $customer->company_id)
            ->where('i.customer_id', $customer->id)->where('i.status', 'posted')->whereNotNull('i.posting_batch_id')
            ->where('i.currency_code', 'ILS')->where('i.exchange_rate', '1')->where('i.issue_date', '<=', $date)
            ->where('l.product_id', $selection->product_id)->where('l.product_unit_id', $selection->id)
            ->where('l.unit_conversion_ratio', $selection->conversion_to_base)
            ->whereNull('l.tax_rate_id')->whereNull('l.tax_rate_snapshot')->where('l.tax_inclusive', false)
            ->where('l.line_tax', '0')->where('l.line_discount', '0')
            ->orderByDesc('i.issue_date')->orderByDesc('i.id')->orderByDesc('l.line_number')->orderByDesc('l.id')
            ->lockForUpdate()->first(['i.public_id', 'i.invoice_number', 'i.issue_date', 'l.public_id as line_id',
                'l.unit_name_en', 'l.unit_name_ar', 'l.quantity', 'l.unit_price', 'l.unit_conversion_ratio']);
        if (! $row || BigDecimal::of($row->unit_price)->strippedOfTrailingZeros()->getScale() > 2) {
            return null;
        }

        return ['line_id' => $row->line_id, 'source_invoice_id' => $row->public_id, 'source_number' => $row->invoice_number,
            'source_date' => $row->issue_date, 'customer_id' => $customer->public_id, 'product_id' => $selection->product->public_id,
            'unit_id' => $unit->public_id, 'unit_label' => $row->{'unit_name_'.$locale} ?: ($row->unit_name_ar ?: $row->unit_name_en),
            'conversion' => (string) BigDecimal::of($row->unit_conversion_ratio)->strippedOfTrailingZeros(),
            'currency' => 'ILS', 'unit_price' => (string) BigDecimal::of($row->unit_price)->toScale(2),
            'prior_quantity' => (string) BigDecimal::of($row->quantity)->strippedOfTrailingZeros()];
    }
}

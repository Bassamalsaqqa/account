<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Money\PaymentAllocationPreview;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentAllocationPreviewTest extends TestCase
{
    public function test_cumulative_base_amounts_follow_the_typed_posting_order_even_across_a_digit_boundary(): void
    {
        $rate = BigDecimal::of('0.00004');
        foreach (PaymentAllocationPreview::cases() as $service) {
            $receipt = $service === PaymentAllocationPreview::Receipt;
            $kind = $receipt ? 'sales_invoice' : 'purchase';
            $key = $kind.'_id';
            $rows = [
                ['kind' => $kind, $key => 9, 'allocated_amount' => '0.03'],
                ['kind' => $kind, $key => 10, 'allocated_amount' => '0.01'],
            ];
            // Posting visits #10 first. Its 0.01 rounds to zero despite a positive whole payment.
            self::assertFalse($service->canSettle($rows, BigDecimal::zero(), $rate));
            $rows[0]['allocated_amount'] = '0.01';
            $rows[1]['allocated_amount'] = '0.03';
            self::assertTrue($service->canSettle($rows, BigDecimal::zero(), $rate));
            $rows[1]['payment_currency_amount'] = '0.01';
            $rows[0]['payment_currency_amount'] = '0.03';
            self::assertFalse($service->canSettle($rows, BigDecimal::zero(), $rate));
        }
    }

    public static function bills(): iterable
    {
        foreach (['JOD', 'KWD', 'BHD', 'OMR'] as $currency) {
            foreach (['1.234', '1.236'] as $exact) {
                foreach (PaymentAllocationPreview::cases() as $service) {
                    yield [$service, $service === PaymentAllocationPreview::Receipt ? 'invoice_exchange_rate' : 'purchase_exchange_rate', $currency, $exact];
                }
            }
        }
    }

    #[DataProvider('bills')]
    public function test_exact_payment_units_survive_invoice_and_opening_allocations(PaymentAllocationPreview $service, string $key, string $currency, string $amount): void
    {
        foreach ([false, true] as $opening) {
            $row = ['is_opening' => $opening, 'allocated_amount' => $amount.'000', $key => '2.102000'];
            $preview = $service->calculate($amount, '', [$row], $currency);
            self::assertSame($amount, $preview['allocated']);
            self::assertSame('0.000', $preview['unallocated']);
            $row['document_currency_code'] = 'USD';
            $row['payment_currency_amount'] = '1.233999';
            $mixed = $service->calculate('1.234', '1', [$row], $currency);
            self::assertSame('1.233999', $mixed['allocated']);
            self::assertSame('0.000001', $mixed['unallocated']);
        }
    }
}

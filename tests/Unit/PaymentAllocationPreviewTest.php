<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Purchasing\VendorPaymentPreview;
use App\Services\Sales\ReceiptPreview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentAllocationPreviewTest extends TestCase
{
    public static function bills(): iterable
    {
        foreach (['JOD', 'KWD', 'BHD', 'OMR'] as $currency) {
            foreach (['1.234', '1.236'] as $exact) {
                foreach ([ReceiptPreview::class => 'invoice_exchange_rate', VendorPaymentPreview::class => 'purchase_exchange_rate'] as $service => $key) {
                    yield [$service, $key, $currency, $exact];
                }
            }
        }
    }

    #[DataProvider('bills')]
    public function test_exact_payment_units_survive_invoice_and_opening_allocations(string $service, string $key, string $currency, string $amount): void
    {
        foreach ([false, true] as $opening) {
            $row = ['is_opening' => $opening, 'allocated_amount' => $amount.'000', $key => '2.102000'];
            $preview = (new $service)->calculate($amount, '', [$row], $currency);
            self::assertSame($amount, $preview['allocated']);
            self::assertSame('0.000', $preview['unallocated']);
            $row['document_currency_code'] = 'USD';
            $row['payment_currency_amount'] = '1.233999';
            $mixed = (new $service)->calculate('1.234', '1', [$row], $currency);
            self::assertSame('1.233999', $mixed['allocated']);
            self::assertSame('0.000001', $mixed['unallocated']);
        }
    }
}

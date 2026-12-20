<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Services\Purchasing\VendorFinancialRead;
use PHPUnit\Framework\TestCase;

final class VendorFinancialPermissionTest extends TestCase
{
    public function test_cost_and_any_one_payment_or_statement_grant_are_required(): void
    {
        $grants = ['money.vendor_payment.create', 'money.vendor_payment.allocate', 'money.vendor_payment.reverse', 'vendors.statement.view'];
        $cost = 'purchasing.cost.view';
        $allows = static fn (array $names): bool => VendorFinancialRead::matchesPermissions(
            static fn (string $permission): bool => in_array($permission, $names, true)
        );

        $this->assertFalse($allows([$cost, 'money.cash.view', 'money.check.view', 'vendors.view']));
        $this->assertFalse($allows($grants));
        foreach ($grants as $grant) {
            $this->assertTrue($allows([$cost, $grant]), $grant);
        }
    }
}

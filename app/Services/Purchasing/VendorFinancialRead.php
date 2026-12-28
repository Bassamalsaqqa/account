<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Support\Tenancy\CompanyContext;

/** Shared Phase 5E financial-read policy, including fresh role and membership checks. */
final class VendorFinancialRead
{
    public const array PAYMENT_OR_STATEMENT_PERMISSIONS = [
        'money.vendor_payment.create',
        'money.vendor_payment.allocate',
        'money.vendor_payment.reverse',
        'vendors.statement.view',
    ];

    public function allows(int $companyId): bool
    {
        $context = app(CompanyContext::class);
        $user = auth()->user();
        if ($user === null || ! $context->hasCompany() || (int) $context->companyId() !== $companyId
            || ! $user->fresh()?->belongsToCompany($companyId)) {
            return false;
        }
        setPermissionsTeamId($companyId);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        return self::matchesPermissions($user->hasPermissionTo(...));
    }

    /** @param callable(string): bool $hasPermission */
    public static function matchesPermissions(callable $hasPermission): bool
    {
        return $hasPermission('purchasing.cost.view')
            && array_any(self::PAYMENT_OR_STATEMENT_PERMISSIONS, static fn (string $permission): bool => $hasPermission($permission));
    }
}

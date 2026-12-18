<?php

declare(strict_types=1);

namespace App\Actions\Purchasing;

final class StagedPurchaseRequestHash
{
    /** @param array<mixed> $lines */
    public static function digest(
        int $actorId,
        string $deviceId,
        string $supplierId,
        ?string $billNumber,
        ?string $paidNow,
        array $lines,
        bool $bindAccount = false,
        ?string $accountId = null,
    ): string {
        // Preserve the exact field order and decimal strings used before account binding.
        $payload = [
            'actor_id' => $actorId,
            'device_id' => $deviceId,
            'supplier_id' => $supplierId,
            'bill_number' => $billNumber,
            'paid_now' => $paidNow,
            'lines' => $lines,
        ];
        if ($bindAccount) {
            // Null means automatic selection. A retry must not depend on today's default.
            $payload['cash_account_id'] = $accountId;
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}

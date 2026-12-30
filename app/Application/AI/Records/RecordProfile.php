<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;

enum RecordProfile: string
{
    case Records = 'records';
    case Updates = 'updates';

    /** @param array<string,mixed> $input */
    public static function of(array $input): self
    {
        return match (true) {
            ($input['record_version'] ?? null) === 1 && ! array_key_exists('update_version', $input) => self::Records,
            ($input['update_version'] ?? null) === 1 && ! array_key_exists('record_version', $input) => self::Updates,
            default => throw new AssistantFault,
        };
    }

    public static function forAction(string $action): self
    {
        return match ($action) {
            'customer.create', 'vendor.create', 'product.create', 'sale.draft', 'quotation.draft' => self::Records,
            'quotation.convert', 'customer.edit', 'vendor.edit' => self::Updates,
            default => throw new AssistantFault,
        };
    }

    /** @return array<string,int> */
    public function version(): array
    {
        return ['protocol_version' => 1, ($this === self::Updates ? 'update_version' : 'record_version') => 1];
    }
}

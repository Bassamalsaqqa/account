<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Payroll\Concerns;

use Brick\Math\BigDecimal;

trait PreviewsAllocations
{
    private function previewAmount(mixed $amount): ?BigDecimal
    {
        if ($amount === '') {
            return BigDecimal::zero();
        }

        return is_string($amount) && preg_match('/^(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D', $amount)
            ? BigDecimal::of($amount)
            : null;
    }

    /**
     * Only total a draft when every allocation still has a matching open balance.
     *
     * @param  array<int, array<string, mixed>>  $positions
     * @param  array<int, string>  $allocations
     * @return array{list<array<string, mixed>>, ?BigDecimal}
     */
    private function previewAllocations(array $positions, array $allocations, string $record, string $remaining): array
    {
        $rows = [];
        $total = BigDecimal::zero();
        foreach ($positions as $position) {
            $id = $position[$record]->id;
            $amount = $this->previewAmount($allocations[$id] ?? '');
            unset($allocations[$id]);
            $position['overpaid'] = $amount?->isGreaterThan($position[$remaining]) ?? false;
            $position['after_payment'] = null;
            if ($amount === null || $position['overpaid']) {
                $total = null;
            } else {
                $position['after_payment'] = (string) BigDecimal::of($position[$remaining])->minus($amount);
                $total = $total?->plus($amount);
            }
            $rows[] = $position;
        }

        return [$rows, array_filter($allocations) ? null : $total];
    }
}

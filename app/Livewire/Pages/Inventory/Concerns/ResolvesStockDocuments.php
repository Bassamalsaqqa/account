<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory\Concerns;

use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait ResolvesStockDocuments
{
    /**
     * Resolve only the visible page's document identities. A receipt belongs to
     * a purchase, but the two IDs are independent. Other stock operations have
     * no document route, even when their source ID matches an invoice.
     *
     * @param  array<int, StockMovement>  $movements
     * @return array{0: array<int, array{url: string, number: string}>, 1: array<int, string>}
     */
    private function stockDocuments(array $movements, int $companyId, User $user): array
    {
        $definitions = [
            'sales_invoice' => ['sales_invoices', 'invoice_number', 'invoices.show', 'sales.invoice.view'],
            'sales_return' => ['sales_returns', 'return_number', 'returns.show', 'sales.return.view'],
            'purchase' => ['purchases', 'purchase_number', 'purchases.show', 'purchasing.purchase.view'],
            'purchase_return' => ['purchase_returns', 'return_number', 'purchase-returns.show', 'purchasing.purchase.view'],
            'goods_receipt' => ['purchases', 'purchase_number', 'purchases.show', 'purchasing.purchase.view'],
        ];
        $groups = [];
        $links = [];
        $reasons = [];
        $documentRows = [];
        foreach ($movements as $movement) {
            abort_unless((int) $movement->company_id === $companyId, 403);
            $type = match ($movement->source_type) {
                'sales_invoice_void', 'sales_return_void', 'purchase_void', 'purchase_return_void' => substr($movement->source_type, 0, -5),
                default => $movement->source_type,
            };
            if (isset($definitions[$type])) {
                // A document-generated reason may itself contain the document number.
                $documentRows[$movement->id] = true;
                $groups[$type][$movement->id] = $movement->source_id;
            }
        }

        foreach ($groups as $type => $sourceIds) {
            [$table, $number, $route, $permission] = $definitions[$type];
            if (! $user->hasPermissionTo($permission)) {
                continue;
            }

            $query = DB::table($table)->where($table.'.company_id', $companyId);
            $key = $table.'.id';
            if ($type === 'goods_receipt') {
                $query->join('goods_receipt_notes', 'goods_receipt_notes.purchase_id', '=', 'purchases.id')
                    ->where('goods_receipt_notes.company_id', $companyId);
                $key = 'goods_receipt_notes.id';
            }
            $documents = $query->whereIn($key, array_unique($sourceIds))
                ->get([$key.' as source_id', $table.'.public_id', $table.'.'.$number.' as document_number'])
                ->keyBy('source_id');
            foreach ($sourceIds as $id => $sourceId) {
                $document = $documents->get($sourceId);
                if ($document !== null) {
                    $links[$id] = [
                        'url' => route($route, ['publicId' => $document->public_id]),
                        'number' => (string) $document->document_number,
                    ];
                }
            }
        }

        foreach ($movements as $movement) {
            if ($movement->reason && (isset($links[$movement->id]) || ! isset($documentRows[$movement->id]))) {
                $reasons[$movement->id] = $movement->reason;
            }
        }

        return [$links, $reasons];
    }
}

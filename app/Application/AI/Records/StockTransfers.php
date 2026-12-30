<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Company;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\InventoryLot;
use App\Models\InventoryLotBalance;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class StockTransfers
{
    public const ACTIONS = ['stock.transfer'];

    private const GRANTS = ['inventory.stock.view', 'inventory.stock.transfer', 'ai.assistant.use'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || array_diff($viewOnly ? [self::GRANTS[0]] : self::GRANTS, $permissions)
            || (! $viewOnly && ! RecordProfile::forAction('stock.transfer')->enabled())) {
            return [];
        }

        return self::ACTIONS;
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, self::GRANTS);
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
            app(TenantWriteAccess::class)->assertWritable($company->id);
        }

        return $company;
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return T
     */
    private static function exact(Builder $query, string $field, string $value): Model
    {
        $rows = $query->where($field, $value)->limit(2)->lockForUpdate()->get();
        $row = $rows->first();
        if (! $row || $rows->count() !== 1 || $row->getAttribute($field) !== $value) {
            throw new InvalidArgumentException;
        }

        return $row;
    }

    private static function balanceAfter(?string $current, BigDecimal $delta): string
    {
        $before = BigDecimal::of($current ?? '0');
        if ($before->isNegative()) {
            throw new InvalidArgumentException;
        }

        return self::decimal($before->plus($delta));
    }

    private static function decimal(BigDecimal $number): string
    {
        if ($number->isNegative() || $number->isGreaterThan('99999999999999.999999')) {
            throw new InvalidArgumentException;
        }

        return (string) $number->toScale(6);
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = StockTransferForm::normalize($form);
        $date = now($company->timezone)->toDateString();
        $product = self::exact(Product::where('company_id', $company->id)->where('active', true), 'sku', $form['product']);
        if (! $product->track_stock || $product->product_type !== Product::TYPE_STOCK
            || $product->track_expiry !== ($form['lot_number'] !== null)) {
            throw new InvalidArgumentException;
        }
        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)->where('is_transit', false);
        $source = self::exact(clone $warehouses, 'code', $form['source']);
        $destination = self::exact($warehouses, 'code', $form['destination']);
        $unit = self::exact(Unit::where('company_id', $company->id)->where('active', true), 'code', $form['unit_code']);
        $mapping = ProductUnit::where('company_id', $company->id)->where('product_id', $product->id)
            ->where('unit_id', $unit->id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
        $mapping->setRelation('product', $product)->setRelation('unit', $unit);
        try {
            $conversion = app(UnitConversionService::class);
            $baseMapping = $conversion->getHealthyBaseUnitWithLockedDeclaredUnit($product);
            $base = $baseMapping->unit ?? throw new InvalidArgumentException;
            $ratio = self::decimal(BigDecimal::of($mapping->conversion_to_base));
            $quantity = BigDecimal::of($form['quantity'])->multipliedBy($ratio);
            $amount = self::decimal($quantity);
            $converted = $conversion->toBase($form['quantity'], $mapping);
            $converted->validateUnitConstraints($base);
            if (! $converted->isEqualTo($quantity)) {
                throw new InvalidArgumentException;
            }
        } catch (InvalidQuantityException|InvalidUnitConversionException|MathException) {
            throw new InvalidArgumentException;
        }

        // The canonical transfer snapshots company quantity and average cost on
        // both legs. Reject an inconsistent source before offering approval.
        $state = InventoryCostState::where('company_id', $company->id)->where('product_id', $product->id)
            ->lockForUpdate()->first();
        if (! $state || BigDecimal::of($state->quantity_base)->isLessThan($quantity)
            || BigDecimal::of($state->average_cost_base)->isNegative()) {
            throw new InvalidArgumentException;
        }
        $terms = ['form' => $form, 'movement_date' => $date];
        $ids = [];
        $versions = [];
        foreach (compact('product', 'source', 'destination', 'unit') + ['base_unit' => $base] as $field => $row) {
            $terms[$field] = SaleCandidates::named($row, app()->getLocale());
            self::requireId($row->public_id);
            $ids[$field] = $row->id;
            $versions[$field] = self::version($row);
        }
        $versions['mapping'] = self::version($mapping);
        $versions['base_mapping'] = self::version($baseMapping);
        $terms += ['conversion_to_base' => $ratio, 'quantity_base' => $amount];
        $lot = null;
        if ($product->track_expiry) {
            $lot = self::exact(InventoryLot::where('company_id', $company->id)->where('product_id', $product->id),
                'lot_number', $form['lot_number']);
            self::requireId($lot->public_id);
            $expiry = $lot->getRawOriginal('expiry_date');
            if (! is_string($expiry) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $expiry, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $expiry < $date) {
                throw new InvalidArgumentException;
            }
            $versions['lot'] = self::version($lot);
        }
        $ids['lot'] = $lot?->id;
        $after = [];
        foreach (['source' => $quantity->negated(), 'destination' => $quantity] as $side => $delta) {
            $where = ['company_id' => $company->id, 'product_id' => $product->id, 'warehouse_id' => $ids[$side]];
            $balance = InventoryBalance::where($where)->lockForUpdate()->first();
            $versions[$side.'_stock'] = self::version($balance);
            $terms[$side.'_after'] = self::balanceAfter($balance?->quantity_base, $delta);
            if ($lot) {
                $lotBalance = InventoryLotBalance::where($where + ['lot_id' => $lot->id])->lockForUpdate()->first();
                $versions[$side.'_lot'] = self::version($lotBalance);
                $after[$side] = self::balanceAfter($lotBalance?->quantity_base, $delta);
            }
        }
        $terms['lot'] = $lot ? ['id' => $lot->public_id, 'number' => $lot->lot_number, 'expiry_date' => $lot->getRawOriginal('expiry_date')] : null;

        $entities = [$product->public_id, $source->public_id, $destination->public_id, $unit->public_id];
        if ($unit->id !== $base->id) {
            $entities[] = $base->public_id;
        }
        if ($lot) {
            $entities[] = $lot->public_id;
        }
        if (count(array_unique($entities)) !== count($entities)) {
            throw new InvalidArgumentException;
        }

        return ['action' => $action, 'terms' => $terms, 'private' => ['company' => $company->id] + compact('ids', 'versions', 'after')];
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return InventoryOperation::where('company_id', $company)->where('idempotency_key', $key)->lockForUpdate()->first() !== null
            || StockMovement::where('company_id', $company)->whereIn('idempotency_key', [$key, $key.':out', $key.':in'])
                ->lockForUpdate()->first() !== null;
    }

    private static function requireId(mixed $id): void
    {
        if (! is_string($id) || ! preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $id)) {
            throw new InvalidArgumentException;
        }
    }

    private static function version(?Model $model): ?string
    {
        return $model ? hash('sha256', json_encode($model->getRawOriginal(), JSON_THROW_ON_ERROR)) : null;
    }

    /**
     * @param  array<string,mixed>  $oldQuote
     * @param  array<string,mixed>  $newQuote
     */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        $old = $oldQuote['terms']['form'];
        $new = $newQuote['terms']['form'];
        $before = $oldQuote['private']['versions'];
        $after = $newQuote['private']['versions'];
        $sameProduct = $old['product'] === $new['product'];
        $sameUnit = $old['unit_code'] === $new['unit_code'];
        $sameLot = $sameProduct && $old['lot_number'] === $new['lot_number'];
        if ($oldQuote['private']['company'] !== $newQuote['private']['company']
            || $oldQuote['terms']['movement_date'] !== $newQuote['terms']['movement_date']
            || ($sameProduct && ($before['product'] !== $after['product'] || $before['base_unit'] !== $after['base_unit']
                || $before['base_mapping'] !== $after['base_mapping']))
            || ($sameUnit && ($before['unit'] !== $after['unit'] || ($sameProduct && $before['mapping'] !== $after['mapping'])))
            || ($sameLot && ($before['lot'] ?? null) !== ($after['lot'] ?? null))) {
            throw AssistantFault::stale();
        }
        foreach (['source', 'destination'] as $from) {
            foreach (['source', 'destination'] as $to) {
                if ($old[$from] === $new[$to] && ($before[$from] !== $after[$to]
                    || ($sameProduct && $before[$from.'_stock'] !== $after[$to.'_stock'])
                    || ($sameLot && ($before[$from.'_lot'] ?? null) !== ($after[$to.'_lot'] ?? null)))) {
                    throw AssistantFault::stale();
                }
            }
        }
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $ids
     */
    private static function command(AssistantIdentity $who, array $terms, array $ids, string $key): StockTransferCommand
    {
        $line = new StockTransferLineCommand($ids['product'], Quantity::of($terms['form']['quantity']), $ids['unit'], $ids['lot']);

        return new StockTransferCommand($who->company->id, $ids['source'], $ids['destination'], $terms['movement_date'],
            [$line], $key, $who->actor->id, reason: $terms['form']['reason']);
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,incoming_id:string,number:null}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        // Approval is bound to the freshly recomputed, locked quote in RecordApproval::confirm.
        $approval->consumeTransfer($who, $quote, $key);
        $company = $who->company->id;
        $terms = $quote['terms'];
        $ids = $quote['private']['ids'];
        $command = self::command($who, $terms, $ids, $key);
        [$out, $in] = app(InventoryMovementService::class)->transfer($command, [
            'base_unit_id' => $ids['base_unit'], 'conversion_to_base' => $terms['conversion_to_base'],
        ]);
        foreach (['source', 'destination'] as $side) {
            $where = ['company_id' => $company, 'product_id' => $ids['product'], 'warehouse_id' => $ids[$side]];
            if (InventoryBalance::where($where)->lockForUpdate()->value('quantity_base') !== $terms[$side.'_after']
                || ($ids['lot'] !== null && InventoryLotBalance::where($where + ['lot_id' => $ids['lot']])
                    ->lockForUpdate()->value('quantity_base') !== $quote['private']['after'][$side])) {
                throw AssistantFault::unavailable();
            }
        }

        return ['id' => $out->public_id, 'incoming_id' => $in->public_id, 'number' => null];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        $company = $this->authorize($who, $action, true);
        try {
            self::requireId($record['id'] ?? null);
            self::requireId($record['incoming_id'] ?? null);
            if (count($record) !== 3 || ! array_key_exists('number', $record) || $record['number'] !== null
                || $record['id'] === $record['incoming_id']) {
                throw AssistantFault::unavailable();
            }
            $entities = [$company->public_id, $who->actor->public_id, $terms['product']['id'], $terms['source']['id'],
                $terms['destination']['id'], $terms['unit']['id'], $terms['base_unit']['id'], $terms['lot']['id'] ?? null];
            if (in_array($record['id'], $entities, true) || in_array($record['incoming_id'], $entities, true)) {
                throw AssistantFault::unavailable();
            }
            // Historical identity survives renames, deactivation and soft deletion.
            $warehouses = Warehouse::withTrashed()->where('company_id', $company->id);
            $ids = [
                'product' => self::exact(Product::withTrashed()->where('company_id', $company->id), 'public_id', $terms['product']['id'])->id,
                'source' => self::exact(clone $warehouses, 'public_id', $terms['source']['id'])->id,
                'destination' => self::exact($warehouses, 'public_id', $terms['destination']['id'])->id,
                'unit' => self::exact(Unit::where('company_id', $company->id), 'public_id', $terms['unit']['id'])->id,
                'lot' => null,
            ];
            if ($terms['lot'] !== null) {
                $lot = self::exact(InventoryLot::where('company_id', $company->id)->where('product_id', $ids['product']),
                    'public_id', $terms['lot']['id']);
                if ($lot->lot_number !== $terms['lot']['number'] || $lot->getRawOriginal('expiry_date') !== $terms['lot']['expiry_date']) {
                    throw AssistantFault::unavailable();
                }
                $ids['lot'] = $lot->id;
            }
            $command = self::command($who, $terms, $ids, $key);
            StockTransferMatch::verify($command, $terms, $record);
        } catch (InvalidArgumentException|InvalidQuantityException|MathException) {
            throw AssistantFault::unavailable();
        }

        return 'posted';
    }
}

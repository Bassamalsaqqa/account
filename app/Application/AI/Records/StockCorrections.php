<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Inventory\AdjustStockAction;
use App\Actions\Inventory\DisposeExpiredStockAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Company;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\InventoryLot;
use App\Models\InventoryLotBalance;
use App\Models\LedgerAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class StockCorrections implements PostedRecord
{
    use ResolvesStock;

    public const ACTIONS = ['stock.increase', 'stock.increase_priced', 'stock.decrease', 'stock.damage', 'stock.dispose'];

    public const OPENING = 'stock.opening';

    private const GRANTS = ['inventory.stock.view', 'inventory.stock.adjust', 'ai.assistant.use'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || array_diff($viewOnly ? [self::GRANTS[0]] : self::GRANTS, $permissions)
            || (! $viewOnly && $who->company->base_currency_code !== 'ILS')) {
            return [];
        }

        $cost = in_array('inventory.cost.view', $permissions, true);
        $actions = [];
        if ($viewOnly || RecordProfile::Corrections->enabled()) {
            $actions = $viewOnly || $cost ? self::ACTIONS : array_values(array_diff(self::ACTIONS, ['stock.increase_priced']));
        }
        if ($cost && ($viewOnly || RecordProfile::StockOpenings->enabled())) {
            $actions[] = self::OPENING;
        }

        return $actions;
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, [...self::GRANTS, 'inventory.cost.view']);
        if ((! $viewOnly && $company->base_currency_code !== 'ILS') || ! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
            app(TenantWriteAccess::class)->assertWritable($company->id);
        }

        return $company;
    }

    public static function increases(string $type): bool
    {
        return in_array($type, [StockMovement::TYPE_OPENING_BALANCE, StockMovement::TYPE_ADJUSTMENT_INCREASE], true);
    }

    public static function source(string $action): string
    {
        return match ($action) {
            self::OPENING => 'opening_stock',
            'stock.dispose' => 'expiry_disposal',
            default => 'stock_adjustment',
        };
    }

    public static function offset(string $type): string
    {
        return match ($type) {
            StockMovement::TYPE_OPENING_BALANCE => 'opening_balance_equity',
            StockMovement::TYPE_EXPIRY_DISPOSAL => 'expiry_loss',
            default => 'inventory_loss',
        };
    }

    public static function type(string $action): string
    {
        return match ($action) {
            self::OPENING => StockMovement::TYPE_OPENING_BALANCE,
            'stock.increase', 'stock.increase_priced' => StockMovement::TYPE_ADJUSTMENT_INCREASE,
            'stock.decrease' => StockMovement::TYPE_ADJUSTMENT_DECREASE,
            'stock.damage' => StockMovement::TYPE_DAMAGE_OR_LOSS,
            'stock.dispose' => StockMovement::TYPE_EXPIRY_DISPOSAL,
            default => throw new InvalidArgumentException,
        };
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = StockCorrectionForm::normalize($action, $form);
        $date = now($company->timezone)->toDateString();
        $product = self::exact(Product::where('company_id', $company->id)->where('active', true), 'sku', $form['product']);
        if (! $product->track_stock || $product->product_type !== Product::TYPE_STOCK
            || $product->track_expiry !== ($form['lot_number'] !== null)) {
            throw new InvalidArgumentException;
        }
        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)->where('is_transit', false);
        $warehouse = self::exact($warehouses, 'code', $form['warehouse']);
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

        $scope = ['company_id' => $company->id, 'product_id' => $product->id];
        $where = $scope + ['warehouse_id' => $warehouse->id];
        $state = InventoryCostState::where($scope)->lockForUpdate()->first();
        $balance = InventoryBalance::where($where)->lockForUpdate()->first();
        $lot = null;
        $lotBalance = null;
        $expiry = $form['expiry_date'];
        if ($product->track_expiry) {
            $lots = InventoryLot::where($scope);
            if ($expiry === null) {
                $lot = self::exact($lots, 'lot_number', $form['lot_number']);
                self::requireId($lot->public_id);
                $expiry = $lot->getRawOriginal('expiry_date');
                $lotBalance = InventoryLotBalance::where('company_id', $company->id)->where('warehouse_id', $warehouse->id)
                    ->where('lot_id', $lot->id)->lockForUpdate()->first();
                if ($lotBalance && $lotBalance->product_id !== $product->id) {
                    throw new InvalidArgumentException;
                }
            } elseif ($lots->where('lot_number', $form['lot_number'])->lockForUpdate()->first()) {
                throw new InvalidArgumentException;
            }
            if (! StockCorrectionForm::validDate($expiry) || ($expiry < $date) !== ($action === 'stock.dispose')) {
                throw new InvalidArgumentException;
            }
        }

        $history = StockCorrectionValue::history($company->id, $product->id, $warehouse->id, $lot?->id);
        if (($state?->getRawOriginal('quantity_base') ?? '0.000000') !== $history['quantity']
            || ($state?->getRawOriginal('average_cost_base') ?? '0.000000') !== $history['average']
            || ($state?->getRawOriginal('inventory_value_base') ?? '0.000000') !== $history['value']
            || ($balance?->getRawOriginal('quantity_base') ?? '0.000000') !== $history['stock']
            || ($lotBalance?->getRawOriginal('quantity_base') ?? '0.000000') !== $history['tracked']) {
            throw new InvalidArgumentException;
        }
        // Depleting or reversing prior inventory never reopens the warehouse for another opening.
        if ($action === self::OPENING && ! $history['first_in_warehouse']) {
            throw new InvalidArgumentException;
        }
        $delta = self::increases(self::type($action)) ? $quantity : $quantity->negated();
        $expected = StockCorrectionValue::expected($history, $delta, $form['unit_cost_base']);
        $terms = ['form' => $form, 'movement_date' => $date];
        $ids = ['lot' => $lot?->id];
        $versions = [];
        foreach (compact('product', 'warehouse', 'unit') + ['base_unit' => $base] as $field => $row) {
            $terms[$field] = SaleCandidates::named($row, app()->getLocale());
            self::requireId($row->public_id);
            $ids[$field] = $row->id;
            $versions[$field] = self::version($row);
        }
        $entities = [$company->public_id, $who->actor->public_id, $product->public_id, $warehouse->public_id, $unit->public_id];
        if ($unit->id !== $base->id) {
            $entities[] = $base->public_id;
        }
        if ($lot) {
            $entities[] = $lot->public_id;
        }
        if (count(array_unique($entities)) !== count($entities)) {
            throw new InvalidArgumentException;
        }
        $versions += ['mapping' => self::version($mapping), 'base_mapping' => self::version($baseMapping),
            'lot' => self::version($lot), 'balance' => self::version($balance), 'lot_balance' => self::version($lotBalance),
            'state' => self::version($state), 'last' => $history['last']];
        if ($expected['value_delta_base'] !== '0.000000') {
            foreach (['inventory', self::offset(self::type($action))] as $account) {
                $ledger = self::exact(LedgerAccount::where('company_id', $company->id)->where('active', true), 'system_key', $account);
                $versions[$account] = self::version($ledger);
            }
        }
        $terms += ['conversion_to_base' => $ratio, 'quantity_base' => $amount,
            'warehouse_after' => self::balanceAfter($balance?->getRawOriginal('quantity_base'), $delta),
            'lot' => $product->track_expiry ? ['id' => $lot?->public_id, 'number' => $form['lot_number'], 'expiry_date' => $expiry] : null,
            'lot_after' => $product->track_expiry ? self::balanceAfter($lotBalance?->getRawOriginal('quantity_base'), $delta) : null,
            'currency' => 'ILS'];

        return ['action' => $action, 'terms' => $terms, 'private' => ['company' => $company->id] + compact('ids', 'versions', 'expected')];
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
        $sameWarehouse = $old['warehouse'] === $new['warehouse'];
        $sameLot = $sameProduct && $old['lot_number'] === $new['lot_number'];
        if ($oldQuote['action'] !== $newQuote['action'] || $oldQuote['private']['company'] !== $newQuote['private']['company']
            || $oldQuote['terms']['movement_date'] !== $newQuote['terms']['movement_date']
            || ($sameProduct && ($before['product'] !== $after['product'] || $before['base_unit'] !== $after['base_unit']
                || $before['base_mapping'] !== $after['base_mapping'] || $before['state'] !== $after['state'] || $before['last'] !== $after['last']))
            || ($sameUnit && ($before['unit'] !== $after['unit'] || ($sameProduct && $before['mapping'] !== $after['mapping'])))
            || ($sameWarehouse && ($before['warehouse'] !== $after['warehouse'] || ($sameProduct && $before['balance'] !== $after['balance'])))
            || ($sameLot && ($before['lot'] !== $after['lot'] || ($sameWarehouse && $before['lot_balance'] !== $after['lot_balance'])))) {
            throw AssistantFault::stale();
        }
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:null}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::forAction($quote['action']));
        $company = $who->company;
        $terms = $quote['terms'];
        $ids = $quote['private']['ids'];
        $form = $terms['form'];
        $product = Product::where('company_id', $company->id)->whereKey($ids['product'])->lockForUpdate()->firstOrFail();
        $warehouse = Warehouse::where('company_id', $company->id)->whereKey($ids['warehouse'])->lockForUpdate()->firstOrFail();
        $quantity = Quantity::of($form['quantity']);
        if (now($company->timezone)->toDateString() !== $terms['movement_date']) {
            throw AssistantFault::stale();
        }
        $unit = ['base_unit_id' => $ids['base_unit'], 'conversion_to_base' => $terms['conversion_to_base']];
        $result = match ($quote['action']) {
            self::OPENING => app(PostOpeningStockAction::class)->execute(
                $company, $product, $warehouse, $quantity, $form['unit_cost_base'], $who->actor, $key, $ids['unit'],
                $form['lot_number'], $form['expiry_date'], $terms['movement_date'], $form['reason'], $unit,
            ),
            'stock.dispose' => app(DisposeExpiredStockAction::class)->execute($company, $product, $warehouse, $ids['lot'], $quantity,
                $form['reason'], $who->actor, $key, $ids['unit'], $terms['movement_date']),
            default => app(AdjustStockAction::class)->execute($company, $product, $warehouse, self::type($quote['action']), $quantity,
                $form['reason'], $who->actor, $key, $form['unit_cost_base'], $ids['unit'], $ids['lot'],
                $form['expiry_date'] === null ? null : $form['lot_number'], $form['expiry_date'], $terms['movement_date'], $unit),
        };
        $movement = $result['movement'];
        $expected = $quote['private']['expected'];
        $scope = ['company_id' => $company->id, 'product_id' => $product->id];
        $where = $scope + ['warehouse_id' => $warehouse->id];
        $state = InventoryCostState::where($scope)->lockForUpdate()->first();
        if (! $state || $state->getRawOriginal('quantity_base') !== $expected['quantity_after_product_company']
            || $state->getRawOriginal('average_cost_base') !== $expected['average_cost_after'] || $state->getRawOriginal('inventory_value_base') !== $expected['inventory_value_base']
            || $movement->getRawOriginal('unit_cost_base') !== $expected['unit_cost_base'] || $movement->getRawOriginal('value_delta_base') !== $expected['value_delta_base']
            || ($result['batch'] === null) !== ($expected['value_delta_base'] === '0.000000')
            || InventoryBalance::where($where)->lockForUpdate()->value('quantity_base') !== $terms['warehouse_after']
            || ($terms['lot'] !== null && InventoryLotBalance::where($where + ['lot_id' => $movement->lot_id])
                ->lockForUpdate()->value('quantity_base') !== $terms['lot_after'])) {
            throw AssistantFault::unavailable();
        }

        return ['id' => $movement->public_id, 'number' => null];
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
            if (count($record) !== 2 || ! array_key_exists('number', $record) || $record['number'] !== null) {
                throw AssistantFault::unavailable();
            }
            $product = self::exact(Product::withTrashed()->where('company_id', $company->id), 'public_id', $terms['product']['id']);
            $warehouse = self::exact(Warehouse::withTrashed()->where('company_id', $company->id), 'public_id', $terms['warehouse']['id']);
            $unit = self::exact(Unit::where('company_id', $company->id), 'public_id', $terms['unit']['id']);
            $entities = [$company->public_id, $who->actor->public_id, $product->public_id, $warehouse->public_id,
                $unit->public_id, $terms['base_unit']['id']];
            $lot = null;
            if ($terms['lot'] !== null) {
                $new = $terms['lot']['id'] === null;
                $lots = InventoryLot::where('company_id', $company->id)->where('product_id', $product->id);
                if ($new) {
                    // A later receipt may use the same printed lot number.
                    $lotId = StockMovement::where('company_id', $company->id)->where('public_id', $record['id'])
                        ->where('idempotency_key', $key.':inv')->lockForUpdate()->value('lot_id');
                    $lots->whereKey($lotId ?? throw AssistantFault::unavailable());
                }
                $lot = self::exact($lots, $new ? 'lot_number' : 'public_id', $new ? $terms['lot']['number'] : $terms['lot']['id']);
                self::requireId($lot->public_id);
                if (in_array($lot->public_id, $entities, true) || $lot->lot_number !== $terms['lot']['number']
                    || $lot->getRawOriginal('expiry_date') !== $terms['lot']['expiry_date']
                    || ($new && ($lot->source_type !== self::source($action) || $lot->source_id !== $company->id
                        || $lot->source_line_id !== null || $lot->getRawOriginal('received_date') !== $terms['movement_date']))) {
                    throw AssistantFault::unavailable();
                }
                $entities[] = $lot->public_id;
            }
            if (in_array($record['id'], $entities, true)) {
                throw AssistantFault::unavailable();
            }
            StockCorrectionMatch::verify($who, $action, $terms, $record['id'], $key, $product->id, $warehouse->id, $unit->id, $lot?->id);
        } catch (InvalidArgumentException|InvalidQuantityException|MathException) {
            throw AssistantFault::unavailable();
        }

        return 'posted';
    }
}

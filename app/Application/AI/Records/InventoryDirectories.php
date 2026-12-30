<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Models\Company;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class InventoryDirectories
{
    public const ACTIONS = ['unit.create', 'unit.edit', 'warehouse.create', 'warehouse.edit'];

    private const GRANTS = ['inventory.stock.view', 'inventory.product.manage', 'ai.assistant.use'];

    private const PUBLIC_ID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        $required = $viewOnly ? [self::GRANTS[0]] : self::GRANTS;

        return in_array($who->channel, ['web', 'native'], true) && ! array_diff($required, $permissions)
            ? self::ACTIONS : [];
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, self::GRANTS);
        if (! $this->available($who, $permissions, $viewOnly)) {
            throw new AuthorizationException;
        }

        return $company;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || Str::trim($value) !== $value) {
            throw new InvalidArgumentException;
        }

        return SaleCandidates::label($value, $limit);
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(string $action, array $form): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException;
        }
        $code = self::text($form['code'] ?? null, 32);
        $unit = str_starts_with($action, 'unit.');
        $limit = $unit ? 128 : 255;
        if (! $unit && strcasecmp($code, 'WH-TRANSIT') === 0) {
            throw new InvalidArgumentException;
        }
        if (str_ends_with($action, '.edit')) {
            $raw = $form['changes'] ?? null;
            if (count($form) !== 2 || ! is_array($raw) || ! $raw || array_diff(array_keys($raw), ['name_ar', 'name_en'])) {
                throw new InvalidArgumentException;
            }
            $changes = [];
            foreach (['name_ar', 'name_en'] as $field) {
                if (array_key_exists($field, $raw)) {
                    $changes[$field] = self::text($raw[$field], $limit);
                }
            }

            return ['code' => $code, 'changes' => $changes];
        }
        if (count($form) !== ($unit ? 5 : 3) || ! array_key_exists('name_en', $form)) {
            throw new InvalidArgumentException;
        }
        $normalized = [
            'code' => $code,
            'name_ar' => self::text($form['name_ar'] ?? null, $limit),
            'name_en' => $form['name_en'] === null ? null : self::text($form['name_en'], $limit),
        ];
        if ($unit) {
            $fraction = $form['allows_fraction'] ?? null;
            $places = $form['decimal_places'] ?? null;
            if (! is_bool($fraction) || ! is_int($places) || $places < 0 || $places > ($fraction ? 6 : 0)) {
                throw new InvalidArgumentException;
            }
            $normalized += ['allows_fraction' => $fraction, 'decimal_places' => $places];
        }

        return $normalized;
    }

    /** @return array<string,mixed> */
    private function snapshot(Unit|Warehouse $row): array
    {
        $names = ['name_ar' => $row->name_ar, 'name_en' => $row->name_en];

        return $row instanceof Unit
            ? $names + ['allows_fraction' => $row->allows_fraction, 'decimal_places' => $row->decimal_places]
            : $names;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = self::normalize($action, $form);
        $code = $form['code'];
        $query = str_starts_with($action, 'unit.') ? Unit::query() : Warehouse::withTrashed();
        $query->where('company_id', $company->id)->lockForUpdate();
        $row = null;
        $before = null;
        $after = Arr::except($form, 'code');
        if (isset($form['changes'])) {
            $row = (clone $query)->where('code', $code)->first();
            // The catalog writer also synchronizes inventory settings for a default warehouse.
            if (! $row || $row->code !== $code || ! $row->active || ! preg_match(self::PUBLIC_ID, $row->public_id)
                || ($row instanceof Warehouse && ($row->trashed() || $row->is_transit || $row->is_default))) {
                throw new InvalidArgumentException;
            }
            $snapshot = $this->snapshot($row);
            self::normalize($row instanceof Unit ? 'unit.create' : 'warehouse.create', ['code' => $code] + $snapshot);
            $before = ['id' => $row->public_id] + $snapshot;
            foreach ($form['changes'] as $field => $value) {
                if ($value === $snapshot[$field]) {
                    throw new InvalidArgumentException;
                }
            }
            $after = array_replace($snapshot, $form['changes']);
            $query->where('id', '!=', $row->id);
        }
        $aliases = array_values(array_filter([$code, $after['name_ar'], $after['name_en']], static fn ($v) => $v !== null));
        if ($query->where(fn ($q) => $q->whereIn('code', $aliases)->orWhereIn('name_ar', $aliases)->orWhereIn('name_en', $aliases)
            ->when(str_starts_with($action, 'unit.'), fn ($units) => $units->orWhereIn('symbol_ar', $aliases)->orWhereIn('symbol_en', $aliases)))
            ->first(['id'])) {
            throw new InvalidArgumentException;
        }

        return [
            'action' => $action,
            'terms' => compact('form', 'code', 'before', 'after'),
            'private' => [
                'company_id' => (int) $company->id,
                'source' => hash('sha256', json_encode($row?->getRawOriginal(), JSON_THROW_ON_ERROR)),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $action = $quote['action'] ?? null;
        $form = $quote['terms']['form'] ?? null;
        if (! is_string($action) || ! is_array($form) || $quote !== $this->prepare($who, $action, $form)) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $company = $who->company;
        app(TenantWriteAccess::class)->assertWritable($company->id);
        $terms = $quote['terms'];
        $before = null;
        if ($terms['before'] === null) {
            // Same creation boundary as UnitIndex and WarehouseIndex, with fixed safe defaults.
            $data = ['company_id' => $company->id, 'code' => $terms['code'], 'active' => true] + $terms['after'];
            $saved = $action === 'unit.create'
                ? Unit::create($data)
                : Warehouse::create($data + ['created_by' => $who->actor->id, 'is_default' => false, 'is_transit' => false]);
        } else {
            $row = $this->load($company, $action, $terms['before']['id']);
            $before = $row->getRawOriginal();
            $catalog = app(ProductCatalogService::class);
            $saved = $row instanceof Unit
                ? $catalog->updateUnit($company, $row, $form['changes'])
                : $catalog->updateWarehouse($company, $row, $form['changes']);
        }
        $current = $this->load($company, $action, $saved->public_id);
        if (! $current->active || $current->code !== $terms['code'] || $this->snapshot($current) !== $terms['after']
            || ($current instanceof Warehouse && ($current->is_default || $current->is_transit))
            || ($before !== null && Arr::except($before, ['name_ar', 'name_en', 'updated_at'])
                !== Arr::except($current->getRawOriginal(), ['name_ar', 'name_en', 'updated_at']))) {
            throw new InvalidArgumentException;
        }

        return ['id' => $current->public_id, 'number' => $current->code];
    }

    private function load(Company $company, string $action, mixed $id, bool $history = false): Unit|Warehouse
    {
        if (! is_string($id) || ! preg_match(self::PUBLIC_ID, $id)) {
            throw new InvalidArgumentException;
        }
        $query = str_starts_with($action, 'unit.') ? Unit::query()
            : ($history ? Warehouse::withTrashed() : Warehouse::query());
        $row = $query->where('company_id', $company->id)->where('public_id', $id)->lockForUpdate()->first();
        if (! $row || $row->public_id !== $id) {
            throw new InvalidArgumentException;
        }

        return $row;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record): string
    {
        $company = $this->authorize($who, $action, true);
        $row = $this->load($company, $action, $record['id'] ?? null, true);
        if (! is_string($terms['code'] ?? null) || ($record['number'] ?? null) !== $terms['code']
            || ! is_array($terms['after'] ?? null)
            || (str_ends_with($action, '.edit') && ($terms['before']['id'] ?? null) !== $row->public_id)) {
            throw new InvalidArgumentException;
        }
        if (! $row->active || ($row instanceof Warehouse && $row->trashed())) {
            return 'inactive';
        }

        return $row->code === $terms['code'] && $this->snapshot($row) === $terms['after']
            && ! ($row instanceof Warehouse && $row->is_transit) ? 'active' : 'changed';
    }
}

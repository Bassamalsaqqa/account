<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Payroll\CreateEmployeeAction;
use App\Actions\Payroll\UpdateEmployeeAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Models\Company;
use App\Models\Employee;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StaffDirectory
{
    public const ACTIONS = ['employee.create', 'employee.edit'];

    private const GRANTS = ['employees.view', 'employees.manage', 'ai.assistant.use'];

    private const PUBLIC_ID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    private const LIMITS = ['name' => 255, 'phone' => 64, 'job_title' => 255, 'hire_date' => 10];

    private const COLUMNS = [
        'id', 'public_id', 'company_id', 'code', 'name', 'phone', 'job_title', 'hire_date',
        'active', 'created_at', 'updated_at', 'deleted_at',
    ];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        $required = $viewOnly ? [self::GRANTS[0]] : self::GRANTS;

        return ($viewOnly || config('assistant_platform.staff_enabled', false) === true)
            && $who->company->status === 'active'
            && in_array($who->channel, ['web', 'native'], true) && ! array_diff($required, $permissions)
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
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $limit || Str::trim($value) !== $value
            || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value)) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(string $action, array $form): array
    {
        $code = self::text($form['code'] ?? null, 32);
        $edit = $action === 'employee.edit';
        $fields = $edit ? ($form['changes'] ?? null) : Arr::except($form, 'code');
        if (! in_array($action, self::ACTIONS, true) || count($form) !== ($edit ? 2 : 5)
            || ! is_array($fields) || ! $fields || array_diff_key($fields, self::LIMITS)) {
            throw new InvalidArgumentException;
        }

        $values = [];
        foreach (self::LIMITS as $field => $limit) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }
            $value = $fields[$field];
            if ($field !== 'name' && $value === null) {
                $values[$field] = null;

                continue;
            }
            $values[$field] = self::text($value, $limit);
            if ($field === 'hire_date' && (! preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $values[$field], $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                throw new InvalidArgumentException;
            }
        }

        return ['code' => $code] + ($edit ? ['changes' => $values] : $values);
    }

    /** @return array<string,mixed> */
    private function snapshot(Employee $row): array
    {
        return array_intersect_key($row->getRawOriginal(), self::LIMITS);
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form, ?string $expectedSource = null): array
    {
        $company = $this->authorize($who, $action);
        $form = self::normalize($action, $form);
        $code = $form['code'];
        $query = Employee::withTrashed()->where('company_id', $company->id)->lockForUpdate();
        $before = null;
        $after = Arr::except($form, 'code');
        $row = $action === 'employee.edit' ? (clone $query)->where('code', $code)->first(self::COLUMNS) : null;
        $source = hash('sha256', json_encode($row?->getRawOriginal(), JSON_THROW_ON_ERROR));
        // A reassigned code or changed employee invalidates the review before field or alias checks.
        if ($expectedSource !== null && $source !== $expectedSource) {
            throw AssistantFault::stale();
        }
        if ($action === 'employee.edit') {
            if (! $row || $row->code !== $code || ! $row->active || $row->trashed()
                || ! preg_match(self::PUBLIC_ID, $row->public_id)) {
                throw new InvalidArgumentException;
            }
            $snapshot = $this->snapshot($row);
            self::normalize('employee.create', ['code' => $code] + $snapshot);
            $before = ['id' => $row->public_id] + $snapshot;
            foreach ($form['changes'] as $field => $value) {
                if ($value === $snapshot[$field]) {
                    throw new InvalidArgumentException;
                }
            }
            $after = array_replace($snapshot, $form['changes']);
            $query->where('id', '!=', $row->id);
        }
        // Names may repeat. Keep codes unique and unambiguous against other employees' names.
        if ($query->where(fn ($q) => $q->whereIn('code', [$code, $after['name']])->orWhere('name', $code))->first(['id'])) {
            throw new InvalidArgumentException;
        }

        return [
            'action' => $action,
            'terms' => compact('form', 'code', 'before', 'after'),
            'private' => [
                'company_id' => (int) $company->id,
                'source' => $source,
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
        try {
            $saved = $action === 'employee.create'
                ? app(CreateEmployeeAction::class)->execute($company, $who->actor, $form)
                : app(UpdateEmployeeAction::class)->execute(
                    $this->load($company, $terms['before']['id']), $who->actor, $form['changes']
                );
        } catch (InvalidArgumentException) {
            // Domain validation can include private company settings.
            throw new InvalidArgumentException;
        }
        $record = ['id' => $saved->public_id, 'number' => $terms['code']];
        if ($this->lifecycle($who, $action, $terms, $record) !== 'active') {
            throw new InvalidArgumentException;
        }

        return $record;
    }

    private function load(Company $company, mixed $id): Employee
    {
        if (! is_string($id) || ! preg_match(self::PUBLIC_ID, $id)) {
            throw new InvalidArgumentException;
        }
        $row = Employee::withTrashed()->where('company_id', $company->id)->where('public_id', $id)
            ->lockForUpdate()->first(self::COLUMNS);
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
        $row = $this->load($company, $record['id'] ?? null);
        if (! is_string($terms['code'] ?? null) || ($record['number'] ?? null) !== $terms['code']
            || ! is_array($terms['after'] ?? null)
            || ($action === 'employee.edit' && ($terms['before']['id'] ?? null) !== $row->public_id)) {
            throw new InvalidArgumentException;
        }
        if (! $row->active || $row->trashed()) {
            return 'inactive';
        }

        return $row->code === $terms['code'] && $this->snapshot($row) === $terms['after'] ? 'active' : 'changed';
    }
}

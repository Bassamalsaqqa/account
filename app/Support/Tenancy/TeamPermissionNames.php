<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/** Read only after the caller has established matching active membership. */
final class TeamPermissionNames
{
    /** Fresh team-aware direct and role permissions in one SQL union, never a cached grant.
     * @param  list<string>|null  $requested
     * @return list<string>
     */
    public function forActor(User $actor, ?array $requested = null): array
    {
        $context = app(CompanyContext::class);
        if (! $context->hasCompany() || ! auth()->check() || (int) auth()->id() !== (int) $actor->id) {
            throw new AuthorizationException('Matching company actor required.');
        }
        setPermissionsTeamId($context->companyId());
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        // Use Spatie's relationships themselves: morph type, team pivots and
        // global/current-team role semantics remain owned by the installed package.
        $direct = $actor->permissions()->where('guard_name', 'web')->reorder()->select('permissions.name');
        $roleIds = $actor->roles()->reorder()->select('roles.id');
        $viaRoles = Permission::query()->where('guard_name', 'web')->whereIn('id',
            DB::table('role_has_permissions')->whereIn('role_id', $roleIds->getQuery())->select('permission_id'))
            ->select('permissions.name');

        if ($requested !== null) {
            $direct->whereIn('permissions.name', $requested);
            $viaRoles->whereIn('permissions.name', $requested);
        }
        $names = $direct->union($viaRoles)->pluck('name')->all();
        // Authority snapshots compare effective permission names deterministically.
        sort($names, SORT_STRING);

        return $names;
    }
}

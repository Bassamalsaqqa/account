<?php

declare(strict_types=1);

namespace App\Domain\Money\Queries;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Money\MoneyActorGuard;
use App\Services\Sales\SalesDocumentRules;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class MoneyBalanceQuery
{
    use ReadsMoneyAccounts;

    /** @return list<array<string, mixed>> */
    public function forType(Company $company, string $type, ?string $asOf = null): array
    {
        return $this->forTypes($company, [$type], $asOf);
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    public function forTypes(Company $company, array $types, ?string $asOf = null): array
    {
        if ($types === []) {
            return [];
        }
        app(MoneyActorGuard::class)->authorizeAccountTypes((int) $company->id, $types);

        return $this->executeBalanceQuery($company, $types, $asOf);
    }

    /** @return list<array<string, mixed>> */
    public function forReport(Company $company, string $type, ?string $asOf = null): array
    {
        if (! in_array($type, ['cash', 'bank'], true)) {
            throw new InvalidArgumentException('Unsupported money account type.');
        }

        $context = app(CompanyContext::class);
        $actor = auth()->user();
        if (! $actor instanceof User || ! $context->hasCompany()
            || (int) $context->companyId() !== (int) $company->id
            || (int) $context->user()?->id !== (int) $actor->id
            || ! Company::whereKey($company->id)->where('status', 'active')->exists()
            || ! CompanyUser::where('company_id', $company->id)->where('user_id', $actor->id)->where('status', 'active')->exists()) {
            throw new AuthorizationException('Active matching company membership is required.');
        }
        setPermissionsTeamId((int) $company->id);
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        if (! $actor->hasPermissionTo('reports.financial.view')) {
            throw new AuthorizationException('Reports financial permission is required.');
        }

        return $this->executeBalanceQuery($company, [$type], $asOf);
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function executeBalanceQuery(Company $company, array $types, ?string $asOf = null): array
    {
        if ($asOf !== null) {
            app(SalesDocumentRules::class)->date($asOf);
        }

        return $this->balanceRows($company, $this->accountsForTypes($company, $types), $asOf);
    }
}

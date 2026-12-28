<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Application\Platform\TenantWriteAccess;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Attributes\Locked;

trait AuthorizesCatalogManagement
{
    #[Locked]
    public int $lockedCompanyId;

    public function mount(CompanyContext $context): void
    {
        abort_unless($context->hasCompany(), 403);
        $this->lockedCompanyId = (int) $context->companyId();
        $this->authorizeCatalogPage();
    }

    public function hydrate(): void
    {
        $this->authorizeCatalogPage();
    }

    private function authorizeCatalogPage(): void
    {
        abort_unless(auth()->check() && isset($this->lockedCompanyId), 403);
        try {
            app(SalesActorGuard::class)->authorizeReadOnly($this->lockedCompanyId, auth()->user(), 'inventory.product.manage');
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function catalogTransaction(Closure $write): mixed
    {
        return app(TenantWriteAccess::class)->transaction($this->lockedCompanyId, function () use ($write) {
            app(SalesActorGuard::class)->lockAndAuthorize($this->lockedCompanyId, auth()->user(), 'inventory.product.manage');

            return $write();
        });
    }
}

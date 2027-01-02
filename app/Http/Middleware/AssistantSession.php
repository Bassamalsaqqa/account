<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\AI\Operations\AssistantFault;
use App\Application\Platform\SupportViewContext;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AssistantSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $company = $request->session()->get('active_company_id');
        $csrf = $request->header('X-CSRF-TOKEN');
        if (! $actor instanceof User || app(SupportViewContext::class)->active()
            || ! is_string($csrf) || ! hash_equals($request->session()->token(), $csrf)
            || ! is_numeric($company)) {
            throw AssistantFault::denied();
        }
        // An assistant request never auto-selects a different shop.
        $active = $actor->activeCompanies()->where('companies.id', $company)->first();
        $proof = $request->header('X-Assistant-Workspace');
        if ($active === null || ! is_string($proof)
            || ! hash_equals(WorkspaceContext::proof($request->session()->getId(), $actor->public_id, $active->public_id,
                (string) $request->session()->get('assistant_company_generation')), $proof)) {
            throw AssistantFault::denied();
        }
        app(CompanyContext::class)->setCompany($active, $actor);

        return $next($request);
    }
}

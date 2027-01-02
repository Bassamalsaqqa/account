<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Platform\PlatformAccess;
use App\Application\Platform\PlatformAudit;
use App\Application\Platform\PlatformReauthenticationRequired;
use App\Support\Diagnostics\BugReportList;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePlatformAccess
{
    public const string UNSAVED_TRIAGE = 'platform.unsaved_triage';

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $access = app(PlatformAccess::class);
        try {
            $grant = $request->isMethodSafe()
                ? $access->authorizeRead($permission)
                : $access->authorize($permission);
            $request->attributes->set('platform_permissions', $grant->permissions);
        } catch (PlatformReauthenticationRequired $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('platform.password_required')], 423);
            }
            if ($request->routeIs('platform.bug-reports.triage')) {
                $ref = $request->route('publicRef');
                abort_unless(Str::isUlid($ref), 404);

                // Return to the separately authorized GET. Never retain diagnostic text or replay a write.
                $destination = route('platform.bug-reports.show', ['publicRef' => $ref] + BugReportList::context($request));
                $request->session()->put(self::UNSAVED_TRIAGE, [
                    'actor' => $request->user()->getAuthIdentifier(), 'ref' => $ref,
                ]);
            } elseif ($request->routeIs('platform.companies.store') && ! in_array('company.read', $access->authorizeRead($permission)->getAttribute('permissions'), true)) {
                $destination = route('platform.companies.create');
            } else {
                $destination = $request->isMethod('GET') ? $request->fullUrl() : route('platform.index');
            }
            $request->session()->put('url.intended', $destination);

            return redirect()->route('password.confirm');
        } catch (AuthorizationException $e) {
            app(PlatformAudit::class)->record('access.denied', $request->user()?->id);

            return response()->view('platform.denied', [], 403);
        }

        return $next($request);
    }
}

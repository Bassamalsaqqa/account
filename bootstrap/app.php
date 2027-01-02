<?php

use App\Http\Middleware\ApplicationSecurityHeaders;
use App\Http\Middleware\ApplySupportView;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AssistantBoundary;
use App\Http\Middleware\EnsureCompanyContext;
use App\Http\Middleware\EnsurePlatformAccess;
use App\Http\Middleware\Phase11ApiBoundary;
use App\Http\Middleware\Phase12Boundary;
use App\Http\Middleware\PublicDocumentHeaders;
use App\Http\Middleware\SetCompanyContext;
use App\Http\Middleware\SetLocale;
use App\Support\Diagnostics\RequestId;
use App\Support\Diagnostics\SafeErrorLogger;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(Phase12Boundary::class);
        $middleware->prepend(Phase11ApiBoundary::class);
        $middleware->prepend(AssistantBoundary::class);
        $middleware->prepend(ApplicationSecurityHeaders::class);
        $middleware->prepend(AssignRequestId::class);
        $middleware->web(prepend: [PublicDocumentHeaders::class]);
        $middleware->web(append: [
            ApplySupportView::class,
            SetCompanyContext::class,
            SetLocale::class,
        ]);

        $middleware->alias([
            'company.ensure' => EnsureCompanyContext::class,
            'platform' => EnsurePlatformAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'provider_secret', 'password', 'password_confirmation', 'code', 'recovery_code']);

        $exceptions->render(static function (Throwable $exception, Request $request): ?Response {
            return AssistantBoundary::matches($request) ? AssistantBoundary::failure($request, $exception) : null;
        });
        $exceptions->reportable(static function (Throwable $exception): ?bool {
            try {
                $request = app()->bound('request') ? app('request') : null;
                if (app()->runningInConsole() && ! ($request instanceof Request && $request->attributes->has(RequestId::ATTRIBUTE))) {
                    $request = null;
                }
                if ($request instanceof Request && ($request->is('api/v1') || $request->is('api/v1/*'))) {
                    return null;
                }

                SafeErrorLogger::report($exception, $request instanceof Request ? $request : null);
            } catch (Throwable) {
                // Never propagate context-assembly or diagnostic reporting failures into HTTP handling.
            }

            return false;
        });

        // Unmatched URLs skip the web middleware. Read only the existing language
        // preference without saving the session or consuming flash messages.
        $exceptions->render(static function (NotFoundHttpException $exception, Request $request): ?Response {
            if ($request->route() !== null || ! $request->isMethod('GET') || $request->expectsJson()
                || $request->is('api', 'api/*') || ! $request->hasCookie(config('session.cookie'))) {
                return null;
            }

            try {
                return app(EncryptCookies::class)->handle(clone $request, static function (Request $browser): Response {
                    $session = app(StartSession::class)->getSession($browser);
                    $session->start();
                    $locale = $session->get('locale');
                    if (in_array($locale, ['ar', 'en'], true)) {
                        app()->setLocale($locale);
                    }

                    return response()->view('errors.404', [], 404);
                });
            } catch (Throwable) {
                return null;
            }
        });

        $exceptions->respond(static function (Response $response, Throwable $exception, Request $request): Response {
            try {
                if (! RequestId::isApiBoundaryRequest($request)) {
                    $response->headers->set(RequestId::HEADER, RequestId::forRequest($request));
                    if (! $response->headers->has('X-Content-Type-Options')) {
                        $response->headers->set('X-Content-Type-Options', 'nosniff');
                    }
                }
            } catch (Throwable) {
                // Preserve original HTTP response when diagnostic header attachment fails.
            }

            return $response;
        });
    })->create();

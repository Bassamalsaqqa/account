<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Media\MediaUnavailable;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Platform\AssistantStopped;
use App\Application\AI\Sales\StaleQuote;
use App\Support\Mobile\Receipt\Exceptions as Mobile;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AssistantBoundary
{
    private const CODES = [
        400 => 'INVALID_REQUEST', 401 => 'UNAUTHENTICATED', 403 => 'DENIED_WITHOUT_DATA', 404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED', 406 => 'NOT_ACCEPTABLE', 409 => 'CONFLICT', 413 => 'TOO_LARGE',
        415 => 'UNSUPPORTED_MEDIA_TYPE', 422 => 'CANNOT_PREPARE', 429 => 'RATE_LIMITED', 500 => 'UNAVAILABLE', 503 => 'UNAVAILABLE',
    ];

    public static function matches(Request $request): bool
    {
        return $request->is('api/assistant', 'api/assistant/*', 'api/mobile/assistant', 'api/mobile/assistant/*');
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::matches($request)) {
            return $next($request);
        }
        $started = now()->utc()->format('Y-m-d\TH:i:s\Z');
        try {
            $this->validateTransport($request);
            $response = $next($request);
            if (! $response->isSuccessful() && ! $request->attributes->get('assistant_fault')) {
                $response = self::error($request, $response->getStatusCode());
            }
        } catch (Throwable $exception) {
            $response = self::failure($request, $exception);
        } finally {
            app(CompanyContext::class)->clear(true);
            $request->attributes->remove('phase11_api_session');
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Assistant-Started-At', $started);
        $response->headers->set('X-Assistant-Time', now()->utc()->format('Y-m-d\TH:i:s\Z'));

        return $response;
    }

    private function validateTransport(Request $request): void
    {
        $native = $request->is('api/mobile/assistant/*');
        if (! $request->isSecure() || $request->getQueryString() !== null || $request->headers->has('X-HTTP-Method-Override')
            || $request->headers->has('Content-Encoding') || $request->headers->has('Transfer-Encoding')) {
            throw new AssistantFault;
        }
        if ($request->getRealMethod() !== 'POST' || ! $request->isMethod('POST')) {
            throw new AssistantFault(405, 'METHOD_NOT_ALLOWED');
        }
        if (! in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            throw new AssistantFault(406, 'NOT_ACCEPTABLE');
        }
        $transfer = $request->is('*/media/transfer');
        if (! $transfer && ! preg_match('/^application\/json(?:\s*;\s*charset=utf-8)?$/iD', (string) $request->header('Content-Type'))) {
            throw new AssistantFault(415, 'UNSUPPORTED_MEDIA_TYPE');
        }
        $limit = $transfer ? 2097152 : ($native ? 1048576 : 65536);
        $length = $request->headers->all('Content-Length');
        if (count($length) !== 1 || ! preg_match('/^[1-9][0-9]*$/D', (string) $length[0])) {
            throw new AssistantFault;
        }
        if ((int) $length[0] > $limit) {
            throw new AssistantFault(413, 'TOO_LARGE');
        }
        if ($native && (! config('mobile.enabled') || ! config('mobile.v2_enabled'))) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
        if (($native && ($request->cookies->count() || $request->headers->has('Cookie') || $request->headers->has('X-CSRF-TOKEN')))
            || (! $native && ($request->headers->has('Authorization') || ! $request->cookies->has((string) config('session.cookie'))))) {
            throw new AssistantFault(401, 'UNAUTHENTICATED');
        }
        if (! $native && $request->header('Origin') !== $request->getSchemeAndHttpHost()) {
            throw AssistantFault::denied();
        }
        $key = 'assistant:ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, 180)) {
            throw new AssistantFault(429, 'RATE_LIMITED');
        }
        RateLimiter::hit($key, 60);
    }

    /** Read after channel authentication. Reject size mismatches before JSON decoding. */
    public static function message(Request $request): string
    {
        $length = (int) $request->header('Content-Length');
        $raw = stream_get_contents($request->getContent(true), $length + 1);
        if (! is_string($raw) || strlen($raw) !== $length) {
            throw new AssistantFault;
        }

        return $raw;
    }

    public static function failure(Request $request, Throwable $error): JsonResponse
    {
        return match (true) {
            $error instanceof AssistantFault => self::error($request, $error->status, $error->reason),
            $error instanceof AssistantStopped => self::error($request, 503, 'STOPPED'),
            $error instanceof Mobile\MobileEventDuplicatePayloadException => self::error($request, 409),
            $error instanceof Mobile\MobileEventTenantDeniedException, $error instanceof Mobile\MobileEventForeignScopeException,
            $error instanceof Mobile\FinancialExecutionDeniedException, $error instanceof Mobile\SalePermissionDeniedException => self::error($request, 403),
            $error instanceof Mobile\MobileEventAuthenticationException, $error instanceof AuthenticationException => self::error($request, 401),
            $error instanceof AssistantUnavailable && $error->reason === 'output_limit_exceeded' => self::error($request, 422),
            $error instanceof AssistantUnavailable, $error instanceof AuthorizationException, $error instanceof TokenMismatchException => self::error($request, 403),
            $error instanceof StaleQuote => self::error($request, 409, 'STALE_REVIEW'),
            $error instanceof MediaUnavailable, $error instanceof InvalidArgumentException => self::error($request, 422),
            $error instanceof HttpExceptionInterface => self::error($request, $error->getStatusCode()),
            default => self::error($request, 500),
        };
    }

    private static function error(Request $request, int $status, ?string $code = null): JsonResponse
    {
        if (in_array($status, [419, 302], true)) {
            $status = 403;
        }
        if (! isset(self::CODES[$status])) {
            $status = 500;
        }
        $request->attributes->set('assistant_fault', true);

        return response()->json(['protocol_version' => 1, 'kind' => 'exception', 'code' => $code ?? self::CODES[$status]], $status);
    }
}

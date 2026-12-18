<?php

namespace App\Http\Middleware;

use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function __construct(
        protected CompanyContext $context
    ) {}

    public static function preferredLocale(Request $request): string
    {
        $locale = $request->session()->get('locale') ?: $request->user()?->locale ?: config('app.locale', 'ar');

        return in_array($locale, ['ar', 'en'], true) ? $locale : 'ar';
    }

    public static function effectiveLocale(Request $request, ?Company $company, mixed $supportLocale): string
    {
        $locale = in_array($supportLocale, ['ar', 'en'], true) ? $supportLocale : self::preferredLocale($request);
        if ($locale === 'en' && $company !== null && ! $company->isLanguageEnabled('en')) {
            return $company->default_locale ?: 'ar';
        }

        return $locale;
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $effectiveLocale = self::effectiveLocale(
            $request,
            $this->context->hasCompany() ? $this->context->company() : null,
            app(SupportViewContext::class)->details()['locale'] ?? null,
        );
        app()->setLocale($effectiveLocale);

        return $next($request);
    }
}

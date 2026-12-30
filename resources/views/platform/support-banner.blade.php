@php
    $supportDetails = app(\App\Application\Platform\SupportViewContext::class)->details();
    $supportCompany = app(\App\Support\Tenancy\CompanyContext::class)->company();
@endphp
<aside role="region" aria-label="{{ __('support.title') }}" class="mb-4 rounded-card border border-warning bg-surface p-4">
    <x-native-submit-status />
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0 wrap-anywhere">
            <h2 class="flex flex-wrap items-center gap-2 font-bold">
                <x-badge variant="warning">{{ __('support.title') }}</x-badge>
                <bdi>{{ $supportCompany->displayName() }}</bdi>
                <bdi dir="ltr" class="font-mono text-xs text-text-secondary">{{ $supportCompany->public_id }}</bdi>
            </h2>
            <p class="mt-1 text-sm leading-relaxed text-text-secondary">
                <bdi>{{ $supportDetails['operator_name'] }}</bdi>
                {{ __('support.acting_as') }} <strong><bdi>{{ $supportDetails['target_name'] }}</bdi></strong>
                {{ __('support.until') }}
                <bdi class="font-mono tabular-nums" dir="ltr">{{ \Carbon\Carbon::createFromTimestamp($supportDetails['expires_at'])->setTimezone($supportCompany->timezone)->format('H:i') }}</bdi>
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($englishEnabled || app()->getLocale() !== 'ar')
            <form method="POST" action="{{ route('platform.support.locale') }}">
                @csrf
                <input type="hidden" name="locale" value="{{ app()->getLocale() === 'ar' ? 'en' : 'ar' }}">
                <button class="min-h-11 min-w-11 rounded-control border border-border bg-surface px-3 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer" type="submit" aria-label="{{ __('app.switch_language') }}">
                    {{ app()->getLocale() === 'ar' ? 'EN' : 'العربية' }}
                </button>
            </form>
            @endif
            <form method="POST" action="{{ route('platform.support.end') }}">
                @csrf
                <button class="min-h-11 rounded-control bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-hover transition-colors cursor-pointer" type="submit">
                    {{ __('support.exit') }}
                </button>
            </form>
        </div>
    </div>
</aside>

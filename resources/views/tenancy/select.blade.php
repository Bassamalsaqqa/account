<x-guest-layout>
    {{-- activeCompanies checks the membership. Switching also requires an active company. --}}
    @php
        $companies = auth()->user()->activeCompanies->whereStrict('status', 'active');
        $choiceKey = static fn ($company) => implode('|', [
            \Illuminate\Support\Str::squish($company->displayName()),
            $company->base_currency_code,
            $company->timezone,
        ]);
        $idSuffix = static fn ($company) => substr($company->public_id, -6);
        $choiceCounts = $companies->countBy($choiceKey);
        $suffixCounts = $companies->countBy($idSuffix);
    @endphp
    <h1 class="text-xl font-bold text-text-primary">
        {{ $companies->isEmpty() ? __('settings.no_active_company') : __('auth.choose_company') }}
    </h1>

    <div class="mt-4 divide-y divide-border">
        @forelse ($companies as $company)
            <form method="POST" action="{{ route('company.switch') }}">
                @csrf
                <input type="hidden" name="public_id" value="{{ $company->public_id }}" />
                <button type="submit" class="group flex w-full cursor-pointer items-center justify-between gap-3 rounded-control px-2 py-3 text-start hover:bg-surface-soft focus-visible:bg-surface-soft">
                    <span class="min-w-0 [overflow-wrap:anywhere]">
                        <bdi class="font-bold text-text-primary group-hover:text-primary">{{ $company->displayName() }}</bdi>
                        <span class="mt-1 block text-sm text-text-secondary">
                            <bdi dir="ltr">{{ $company->base_currency_code }}</bdi> · <bdi dir="ltr">{{ $company->timezone }}</bdi>
                        </span>
                        @if ($choiceCounts[$choiceKey($company)] > 1)
                            @php($suffix = $idSuffix($company))
                            <span class="mt-1 block text-sm text-text-secondary">
                                {{ __('auth.company_id') }}
                                <bdi dir="ltr" class="font-mono tabular-nums">{{ $suffixCounts[$suffix] > 1 ? $company->public_id : '…'.$suffix }}</bdi>
                            </span>
                        @endif
                    </span>
                    <span class="inline-flex shrink-0 items-center gap-1 text-sm font-semibold text-primary">
                        {{ __('auth.open_company') }}
                        <x-icon name="arrow-right" class="size-4 rtl:rotate-180" aria-hidden="true" />
                    </span>
                </button>
            </form>
        @empty
            <p class="text-base leading-relaxed text-text-secondary">{{ __('auth.no_company') }}</p>
        @endforelse
    </div>

    <form method="POST" action="{{ route('logout') }}" class="mt-3 border-t border-border pt-2 text-center">
        @csrf
        <button type="submit" class="min-h-11 cursor-pointer rounded-control px-3 text-sm font-semibold text-text-secondary underline underline-offset-4 hover:text-danger">
            {{ __('settings.sign_out') }}
        </button>
    </form>
</x-guest-layout>

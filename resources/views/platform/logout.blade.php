@if(auth()->check() && ! session()->has(\App\Application\Platform\SupportViewSession::KEY))
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="flex w-full min-h-11 lg:pointer-fine:min-h-9.5 items-center gap-3 lg:gap-2.5 px-3 lg:px-2.5 py-2 rounded-control text-start text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer">
            <x-icon name="arrow-right" class="size-5 lg:size-4 shrink-0 text-text-muted rtl:rotate-180" aria-hidden="true" />
            <span>{{ __('app.logout') }}</span>
        </button>
    </form>
@endif

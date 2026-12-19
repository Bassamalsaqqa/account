@props(['groupedSections', 'activeSection'])

<nav class="space-y-3 text-sm" aria-label="{{ __('settings.title') }}">
    @foreach ($groupedSections as $group)
        <div class="space-y-0.5">
            <div class="px-3 pt-1 pb-1 text-sm font-bold text-text-secondary">
                {{ $group['label'] }}
            </div>
            @foreach ($group['items'] as $sec)
                @php
                    $isActive = $activeSection === $sec['key'];
                    $activeClass = $isActive
                        ? 'bg-primary-50 text-primary font-bold shadow-[inset_3px_0_0_#255fd6] rtl:shadow-[inset_-3px_0_0_#255fd6]'
                        : 'text-text-secondary font-semibold hover:bg-surface-soft hover:text-text-primary';
                @endphp
                <a href="{{ $sec['url'] }}"
                   wire:navigate
                   @if ($isActive) aria-current="page" @endif
                   class="w-full min-h-11 lg:min-h-9.5 flex items-center gap-2.5 px-3 py-2 rounded-control transition-colors cursor-pointer text-start {{ $activeClass }}">
                    <x-icon name="{{ $sec['icon'] }}" class="w-4.5 h-4.5 shrink-0 {{ $isActive ? 'text-primary' : 'text-text-muted' }}" />
                    <span class="min-w-0 break-words leading-snug">{{ $sec['label'] }}</span>
                </a>
            @endforeach
        </div>
    @endforeach
</nav>

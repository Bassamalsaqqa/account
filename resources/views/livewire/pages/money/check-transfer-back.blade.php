<a href="{{ $canView ? route('money.'.$register.'.index', $registerQuery).(isset($publicId) ? '#money-'.$publicId : '') : route('dashboard') }}"
   class="touch-action gap-1.5 text-sm font-semibold text-primary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
    <x-icon name="arrow-right" class="size-4 ltr:rotate-180" />
    {{ $canView ? __('check_transfer.back_'.$register) : __('check_transfer.back_home') }}
</a>

<div class="space-y-4" x-data x-init="$nextTick(() => {
    const row = document.getElementById(location.hash.slice(1));
    if (row?.matches('[data-catalog-row]')) row.focus();
    else if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) document.getElementById('catalog-search').focus({ preventScroll: true });
})">
    <x-page-heading :title="__('catalogs.catalogs')">
        @if($canManage)
            <a href="{{ route('catalogs.create', $filters) }}" class="touch-action bg-primary text-sm text-white hover:bg-primary-hover">
                <x-icon name="plus" /> {{ __('catalogs.new_catalog') }}
            </a>
        @endif
    </x-page-heading>

    <x-card padding="p-0">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border p-3 sm:px-4">
            <div class="w-full max-w-lg">
                @include('livewire.pages.catalogs.search', ['searchId' => 'catalog-search', 'field' => 'catalogSearch', 'hint' => __('catalog_workflow.catalog_search')])
            </div>
            <span role="status" class="text-sm text-text-secondary">
                {{ __('catalogs.catalogs') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $catalogs->total() }}</bdi>
            </span>
        </div>

        <ul class="divide-y divide-border" wire:loading.class="opacity-60" wire:target="catalogSearch">
            @forelse($catalogs as $catalog)
                @php($unavailable = in_array($catalog->id, $restricted, true))
                <li wire:key="catalog-{{ $catalog->public_id }}">
                    <a id="catalog-{{ $catalog->public_id }}" data-catalog-row
                       @unless($unavailable) href="{{ route('catalogs.edit', ['publicId' => $catalog->public_id, ...$filters]) }}" @endunless
                       class="flex min-h-11 scroll-mt-24 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 hover:bg-surface-soft">
                        <span class="flex min-w-0 flex-1 basis-32 flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <bdi class="min-w-0 font-semibold wrap-anywhere">{{ \App\Services\Sales\DocumentDescription::choose(null, $catalog->name_ar, $catalog->name_en, app()->getLocale()) }}</bdi>
                            <span class="text-sm text-text-secondary">
                                {{ __('catalog_workflow.updated') }}
                                <bdi dir="ltr" class="font-mono tabular-nums">{{ $catalog->updated_at?->timezone($timezone)->format('Y-m-d') }}</bdi>
                            </span>
                        </span>
                        @include('livewire.pages.catalogs.status', ['state' => $catalog->status])
                        @if($unavailable)
                            <span class="text-sm text-text-secondary">{{ __('catalog_workflow.restricted') }}</span>
                        @else
                            <x-icon name="chevron" class="size-5 shrink-0 text-primary ltr:rotate-180" />
                        @endif
                    </a>
                </li>
            @empty
                <li class="px-4 py-8 text-center text-text-secondary" role="status">
                    {{ trim($catalogSearch) === '' ? __('catalogs.no_catalogs') : __('catalog_workflow.no_catalogs') }}
                </li>
            @endforelse
        </ul>
        @if($catalogs->count() || $catalogs->currentPage() > 1)
            <div class="border-t border-border p-3"><x-table-pagination :paginator="$catalogs" /></div>
        @endif
    </x-card>
</div>

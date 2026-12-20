@php
    $locale = app()->getLocale();
    $priced = $canShowPrices && $headers['show_prices'];
    $canReview = $canPublish && $catalogId && $items && ! $hasUnsavedChanges;
    $hasPublication = $catalogId && $publishedRevision > 0;
    $title = \App\Services\Sales\DocumentDescription::choose(null, $headers['name_ar'], $headers['name_en'], $locale);
@endphp
<div class="min-w-0 space-y-4" x-data="{ editing: false }"
     x-on:catalog-created="history.replaceState(history.state, '', $event.detail.href)"
     x-on:catalog-saved="editing = false"
     x-on:beforeunload.window="if (editing || $wire.hasUnsavedChanges) { $event.preventDefault(); $event.returnValue = true }"
     x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $nextTick(() => document.getElementById('catalog-name-ar')?.focus({ preventScroll: true }))">
    <a href="{{ route('catalogs.index', $returnFilters) }}{{ $publicId ? '#catalog-'.$publicId : '' }}"
       class="inline-flex min-h-11 items-center gap-2 rounded-control text-sm font-semibold text-primary hover:underline lg:min-h-9">
        <x-icon name="arrow-right" class="size-5 ltr:rotate-180" /> {{ __('catalogs.back_to_catalogs') }}
    </a>

    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0 flex-1 basis-64 space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-bold wrap-anywhere sm:text-2xl"><bdi>{{ $title ?: __('catalogs.new_catalog') }}</bdi></h1>
                @include('livewire.pages.catalogs.status', ['state' => $status])
                @if($hasUnsavedChanges)
                    <x-badge variant="warning">{{ __('catalogs.unsaved_changes') }}</x-badge>
                @endif
            </div>
            @if($publishedAt)
                @php($publishedDate = \Carbon\CarbonImmutable::parse($publishedAt)->timezone($companyTimezone)->format('Y-m-d H:i'))
                <p class="text-sm text-text-secondary" title="{{ __('catalogs.published_at', ['date' => $publishedDate]) }}">
                    {{ __('catalogs.published_at', ['date' => '']) }}
                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $publishedDate }}</bdi>
                </p>
            @endif
        </div>
        @if($hasPublication && $status === 'active' && $canShare)
            <x-secondary-button id="catalog-share-trigger" wire:click="openShare" wire:loading.attr="disabled">
                <x-icon name="share" /> {{ __('catalog_workflow.share_published') }}
            </x-secondary-button>
        @endif
    </header>

    @if(session('success'))
        <p role="status" class="font-semibold text-success">{{ session('success') }}</p>
    @endif
    @unless($showPreviewModal || $showShareModal || $showNewLinkModal)
        <x-form-attention />
    @endunless

    @if($hasPublication)
        <details class="border-y border-border text-sm">
            <summary class="cursor-pointer py-3 font-semibold text-text-secondary hover:text-primary">
                {{ __('catalog_workflow.access') }}
                @if($canShare && $status === 'active')
                    · {{ $browserShareUrl ? __('catalog_workflow.active_link') : ($hasExistingShare ? __('catalog_workflow.inactive_link') : __('catalog_workflow.no_link')) }}
                @endif
            </summary>
            <div class="space-y-3 pb-3">
                <p>{{ __('catalog_workflow.public_changes') }}</p>
                <p>{{ __('catalog_workflow.photos') }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    @if($status === 'active' && $canRevoke)
                        <x-secondary-button wire:click="manageState('paused')" wire:loading.attr="disabled">{{ __('catalogs.pause') }}</x-secondary-button>
                    @elseif($status === 'paused' && $canPublish)
                        <x-secondary-button wire:click="manageState('active')" wire:loading.attr="disabled">{{ __('catalogs.resume') }}</x-secondary-button>
                    @endif
                    @if($canShare && $canPublish && in_array($status, ['active', 'revoked'], true))
                        <x-secondary-button id="catalog-new-link-trigger-0" wire:click="openNewLink" wire:loading.attr="disabled">
                            {{ __('catalogs.issue_new_link') }}
                        </x-secondary-button>
                    @endif
                    @if($status !== 'revoked' && $canRevoke)
                        <button type="button" class="touch-action cursor-pointer text-danger hover:bg-danger-bg"
                                wire:click="manageState('revoked')" wire:confirm="{{ __('catalog_workflow.revoke') }}" wire:loading.attr="disabled">
                            {{ __('catalogs.revoke') }}
                        </button>
                    @endif
                </div>
            </div>
        </details>
    @endif

    <div class="space-y-4" x-on:input="if ($event.target.id.startsWith('catalog-') && $event.target.id !== 'catalog-product-search') editing = true">
        @include('livewire.pages.catalogs.details')
        @include('livewire.pages.catalogs.products')
    </div>

    <x-card id="catalog-actions" tabindex="-1" class="flex scroll-mt-24 flex-wrap items-center justify-between gap-3">
        <div class="min-w-0 flex-1 basis-56 space-y-1">
            <p class="font-semibold" role="status">{{ __('catalogs.selected_count', ['count' => count($items), 'max' => \App\Services\Catalogs\CatalogService::MAX_ITEMS]) }}</p>
            <p class="text-sm text-text-secondary">
                {{ $hasPublication ? __('catalog_workflow.public_changes') : __('catalog_workflow.private_draft') }}
            </p>
        </div>
        @if($canReview)
            <x-primary-button type="button" id="catalog-preview-trigger" wire:click="previewPublication" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="previewPublication">{{ __('catalog_workflow.review') }}</span>
                <span wire:loading wire:target="previewPublication">{{ __('labels.loading') }}</span>
            </x-primary-button>
        @elseif($canManage)
            <x-primary-button type="button" wire:click="saveDraft" wire:loading.attr="disabled" :disabled="$catalogId && ! $hasUnsavedChanges">
                <span wire:loading.remove wire:target="saveDraft">{{ __('catalogs.save_draft') }}</span>
                <span wire:loading wire:target="saveDraft">{{ __('catalogs.saving') }}</span>
            </x-primary-button>
        @else
            <span class="text-sm text-text-secondary">{{ __('catalog_workflow.read_only') }}</span>
        @endif
    </x-card>

    @if($showPreviewModal && $previewPayload && $canPublish)
        @include('livewire.pages.catalogs.review')
    @elseif($showNewLinkModal && $canShare && $canPublish)
        @include('livewire.pages.catalogs.new-link')
    @elseif($showShareModal && $canShare)
        @include('livewire.pages.catalogs.share')
    @endif
</div>

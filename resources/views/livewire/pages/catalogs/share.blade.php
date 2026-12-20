<x-dialog-shell :title="__('catalogs.share_title')" title-id="catalog-share-title" max-width="max-w-lg"
                wire:key="catalog-share-{{ $editingLinkAccess ? 'edit' : 'view' }}"
                close-action="closeShare" :save-target="$editingLinkAccess ? 'updateLinkAccess' : 'createOrRecoverLink'">
    <x-form-attention />
    <p x-ref="firstInput" tabindex="-1" class="text-sm text-text-secondary">{{ __('catalog_workflow.published_only') }}</p>
    @if($editingLinkAccess || ($url && $linkSummary))
        @php
            $protected = $editingLinkAccess ? $hasPassword : $linkSummary['has_password'];
            $legacy = $editingLinkAccess ? $legacyExpiry : $linkSummary['legacy_expiry'];
            $date = $editingLinkAccess ? $currentExpires : $linkSummary['expires'];
            $instant = $editingLinkAccess ? $currentExpiresAt : $linkSummary['expires_at'];
            $zone = $editingLinkAccess ? $companyTimezone : $linkSummary['timezone'];
        @endphp
        <div class="space-y-1 rounded-control bg-surface-soft p-3 text-sm">
            <strong>{{ $protected ? __('catalogs.status_password_protected') : __('catalogs.status_no_password') }}</strong>
            @if($legacy && $instant)
                <p>{{ __('catalog_workflow.exact_expiry') }} <bdi dir="ltr" class="tabular-nums">{{ \Carbon\CarbonImmutable::parse($instant)->format('Y-m-d H:i:s P') }} ({{ $zone }})</bdi></p>
                @if($editingLinkAccess)
                    <p>{{ __('catalog_workflow.keep_expiry') }}</p>
                @endif
            @elseif($date)
                <p>{{ __('catalog_workflow.expires') }} <bdi dir="ltr" class="tabular-nums">{{ $date }} ({{ $zone }})</bdi></p>
            @else
                <p>{{ __('catalogs.no_expiry') }}</p>
            @endif
        </div>
    @endif

    @if($editingLinkAccess)
        @include('livewire.pages.catalogs.access-fields', ['prefix' => 'linkAccess', 'group' => 'link-access'])
        <div class="flex flex-wrap justify-end gap-2">
            <x-secondary-button wire:click="closeLinkAccess" wire:loading.attr="disabled">{{ __('catalogs.back_to_link') }}</x-secondary-button>
            <x-primary-button type="button" wire:click="updateLinkAccess" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="updateLinkAccess">{{ __('catalogs.save_link_access') }}</span>
                <span wire:loading wire:target="updateLinkAccess">{{ __('catalogs.saving') }}</span>
            </x-primary-button>
        </div>
    @elseif($url && $browserShareUrl !== null && hash_equals($browserShareUrl, $url) && $linkSummary)
        <div class="space-y-3" x-data="{ copied: false, failed: false }" wire:key="share-{{ hash('sha256', $browserShareUrl) }}">
            <a href="{{ $browserShareUrl }}" x-ref="publishedLink" target="_blank" rel="noopener noreferrer" dir="ltr"
               class="block min-h-11 select-all break-all rounded-control border border-border p-3 font-mono text-sm text-primary underline"
               aria-label="{{ __('catalogs.share_url') }}">{{ $browserShareUrl }}</a>
            <div class="flex flex-wrap gap-2">
                <x-primary-button type="button" class="grow"
                    x-on:click="failed = false; copied = false; if (!navigator.clipboard) { failed = true; return }
                        navigator.clipboard.writeText($refs.publishedLink.getAttribute('href')).then(() => { copied = true; setTimeout(() => copied = false, 2500) }).catch(() => failed = true)">
                    {{ __('catalogs.copy_link') }}
                </x-primary-button>
                <x-secondary-button id="catalog-qr-trigger" wire:click="showQr" wire:loading.attr="disabled">{{ __('catalogs.show_qr') }}</x-secondary-button>
            </div>
            <p x-cloak x-show="copied" class="text-sm font-semibold text-success" role="status">{{ __('catalogs.link_copied') }}</p>
            <p x-cloak x-show="failed" class="text-sm text-danger" role="alert">{{ __('catalog_workflow.copy_error') }}</p>
            @if($showQrModal && $qr)
                <figure class="space-y-1 text-center">
                    <img src="{{ $qr }}" alt="{{ __('catalogs.qr_code') }}" class="mx-auto size-48 max-w-full object-contain">
                    <figcaption class="text-sm">{{ __('catalogs.scan_qr_instruction') }}</figcaption>
                </figure>
            @endif
            <div class="flex flex-wrap gap-2 text-sm">
                <a class="touch-action hover:bg-surface-soft" target="_blank" rel="noopener noreferrer"
                   href="https://api.whatsapp.com/send?text={{ rawurlencode(__('catalogs.public_catalog_message').' '.$browserShareUrl) }}">{{ __('catalogs.share_whatsapp') }}</a>
                <a class="touch-action hover:bg-surface-soft" href="mailto:?subject={{ rawurlencode(__('catalogs.public_catalog_message')) }}&body={{ rawurlencode($browserShareUrl) }}">{{ __('catalogs.share_email') }}</a>
                <button type="button" class="touch-action cursor-pointer hover:bg-surface-soft" x-cloak x-show="typeof navigator.share === 'function'"
                    x-on:click="failed = false; navigator.share({title: @js(__('catalogs.public_catalog_message')), url: @js($browserShareUrl)}).catch(e => { if (e.name !== 'AbortError') failed = true })">
                    {{ __('catalogs.native_share') }}
                </button>
            </div>
            <p class="text-sm text-text-secondary">{{ __('catalog_workflow.send_help') }}</p>
        </div>
        <x-secondary-button wire:click="openLinkAccess" wire:loading.attr="disabled">{{ __('catalogs.edit_link_access') }}</x-secondary-button>
    @elseif($hasExistingShare)
        @if(! $browserShareUrl)
            <p role="status" class="text-sm text-warning">{{ __('catalogs.link_expired_notice') }}</p>
        @endif
        @if($displayedLinkState === null)
            <p role="alert" class="text-sm text-warning">{{ __('catalog_workflow.changed_link') }}</p>
            <x-primary-button type="button" wire:click="openShare" wire:loading.attr="disabled">{{ __('catalog_workflow.reopen') }}</x-primary-button>
        @else
            <x-primary-button type="button" wire:click="openLinkAccess" wire:loading.attr="disabled">{{ __('catalogs.renew_link_access') }}</x-primary-button>
        @endif
    @else
        @include('livewire.pages.catalogs.access-fields', ['prefix' => 'share', 'group' => 'catalog-share'])
        <x-primary-button type="button" class="w-full whitespace-normal!" wire:click="createOrRecoverLink" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="createOrRecoverLink">{{ __('catalogs.create_link') }}</span>
            <span wire:loading wire:target="createOrRecoverLink">{{ __('catalogs.saving') }}</span>
        </x-primary-button>
    @endif
    @if(! $editingLinkAccess && $canPublish && ($hasExistingShare || $errors->has('share')))
        <div class="border-t border-border pt-2">
            <button type="button" id="catalog-new-link-trigger-1" wire:click="openNewLink" wire:loading.attr="disabled"
                    class="min-h-11 cursor-pointer rounded-control text-sm font-semibold text-danger hover:underline">
                {{ __('catalogs.issue_new_link') }}
            </button>
        </div>
    @endif
</x-dialog-shell>

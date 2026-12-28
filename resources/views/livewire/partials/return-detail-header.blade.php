@php
    $route = $sales ? 'returns' : 'purchase-returns';
    $family = $sales ? 'sales_return' : 'purchase_return';
    $history = $this->correctionHistory;
@endphp
@if ($correctionOpen)
    <x-correction-preview :correction-mode="$correctionMode" :correction-preview="$correctionPreview" />
@elseif (!$showingVoid)
    <x-form-attention />
@endif
@if (session('error'))<p role="alert" class="text-sm font-semibold text-danger">{{ session('error') }}</p>@endif
@if (session('success'))<p role="status" class="text-sm font-semibold text-success">{{ session('success') }}</p>@endif
<header class="space-y-3 rounded-card border border-border bg-surface p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="min-w-0 wrap-anywhere text-xl font-bold">
            {{ __($sales ? 'sales.sales_return' : 'purchasing.purchase_return') }}
            @if ($number)<bdi dir="ltr" class="tabular-nums">{{ $number }}</bdi>@endif
        </h1>
        <a href="{{ route($route.'.index') }}" class="touch-action text-sm font-semibold hover:underline"
           x-data x-init="if (document.referrer) {
               const from = new URL(document.referrer);
               if (from.origin === location.origin && from.pathname === $el.pathname) {
                   $el.search = from.search;
                   $el.hash = 'return-{{ $publicId }}';
               }
           }">{{ __('sales.back') }}</a>
    </div>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 space-y-1 wrap-anywhere">
            <div class="flex flex-wrap items-center gap-x-3 text-sm">
                <strong class="{{ $status === 'void' ? 'text-danger' : 'text-text-primary' }}">{{ __('return_workflow.'.$status) }}</strong>
                <bdi dir="ltr" class="tabular-nums text-text-secondary">{{ $date }}</bdi>
            </div>
            @if ($partyHref)
                <a href="{{ $partyHref }}" class="inline-flex min-h-11 items-center font-semibold hover:underline lg:min-h-9"><bdi>{{ $name }}</bdi></a>
            @else
                <p class="font-semibold"><bdi>{{ $name }}</bdi></p>
            @endif
            <div class="text-sm">
                {{ __($sales ? 'sales.original_invoice' : 'purchasing.purchase_number') }}
                @if ($sourceHref)
                    <a href="{{ $sourceHref }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline lg:min-h-9">
                        <bdi dir="ltr" class="tabular-nums">{{ $sourceNumber }}</bdi>
                    </a>
                @else
                    <bdi dir="ltr" class="tabular-nums">{{ $sourceNumber ?: '—' }}</bdi>
                @endif
            </div>
            @if (!$sales)
                @if ($status === 'posted' && $document['posted_at'])
                    <p class="text-sm">{{ __('purchasing_documents.posted_at') }} <bdi dir="ltr" class="tabular-nums">{{ $document['posted_at'] }}</bdi></p>
                @endif
                @isset($document['origin_receipt'])
                    <p class="text-sm">{{ __('return_origin.physical') }} <bdi>{{ $document['origin_warehouse'] }}</bdi> · <bdi dir="ltr" class="tabular-nums">{{ $document['origin_receipt'] }}</bdi></p>
                @else
                    <p class="text-sm">{{ __('staged_return.warehouse') }} <bdi>{{ $document['warehouse_name'] }}</bdi></p>
                @endisset
            @endif
        </div>
        @if ($withCost)
            <dl class="min-w-0 wrap-anywhere">
                <dt class="text-sm text-text-secondary">{{ __('return_workflow.total') }}</dt>
                <dd class="text-2xl font-bold"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($total, $currency) }} {{ $currency }}</bdi></dd>
            </dl>
        @else
            <p class="text-sm text-text-secondary"><bdi dir="ltr">{{ $currency }}</bdi> · {{ __('purchasing.cost_restricted') }}</p>
        @endif
    </div>
    @if ($status === 'draft')
        <p class="text-sm text-text-secondary">{{ $needsTransfer ? __('staged_return.handoff') : __('return_workflow.draft_only') }}</p>
    @elseif ($status === 'void')
        <p class="wrap-anywhere text-sm"><strong>{{ __('sales.void_reason') }}</strong> <bdi>{{ $voidReason ?: '—' }}</bdi> <bdi dir="ltr" class="tabular-nums">{{ $voidDate }}</bdi></p>
    @endif
    <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
        @if ($canPost)
            <x-primary-button type="button" wire:click="{{ $sales ? 'postReturn' : 'post' }}" wire:loading.attr="disabled"
                              wire:confirm="{{ __($sales ? 'return_workflow.confirm_sale' : 'return_workflow.confirm_purchase') }}">
                {{ __('return_workflow.confirm') }}
            </x-primary-button>
        @endif
        @if ($canEdit)
            <a href="{{ route($route.'.edit', $publicId) }}" class="touch-action rounded-control border border-border-control px-3 text-sm font-semibold hover:bg-surface-soft">{{ __('corrections.edit') }}</a>
        @endif
        @if ($sales)
            <x-document-actions route-name="pdf.return" :parameters="['publicId' => $publicId]" :permissions="['sales.document.pdf', 'sales.return.view']" />
        @else
            <x-document-actions route-name="pdf.purchase-return" :parameters="['publicId' => $publicId]" :permissions="['purchasing.document.pdf', 'purchasing.purchase.view']" />
        @endif
        @foreach ($history as $link)
            <a href="{{ $link['url'] }}" class="touch-action text-sm underline">{{ $link['label'] }}</a>
        @endforeach
        @if ($canVoid || ($canDiscard && !$history))
            <details class="ms-auto text-sm" x-data @keydown.escape.stop="$el.open = false; $el.querySelector('summary').focus()">
                <summary class="min-h-11 cursor-pointer content-center rounded-control px-3 font-semibold hover:bg-surface-soft lg:min-h-9.5">{{ __('return_workflow.options') }}</summary>
                <div class="flex flex-wrap items-center gap-2 py-1">
                    @if ($canVoid)
                        <x-correction-shortcuts :family="$family" :public-id="$publicId" :status="$status" :detail="true" />
                        <p class="max-w-xs text-text-secondary">{{ __('corrections.retained') }}</p>
                    @else
                        <x-row-action wire:click="deleteReturnDraft" wire:confirm="{{ __('sales.delete_draft_confirm') }}" wire:loading.attr="disabled" :label="__('sales.delete_draft')" icon="trash" tone="danger" />
                    @endif
                </div>
            </details>
        @endif
    </div>
    <p wire:loading role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>
</header>

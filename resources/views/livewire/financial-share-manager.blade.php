@php
    $shareScope = 'share-'.preg_replace('/[^A-Za-z0-9_-]/', '', $this->getId());
    $fieldErrorKeys = ['password', 'from', 'to', 'locale', 'expiryDays'];
    $generalErrors = collect($errors->getMessages())
        ->except($fieldErrorKeys)
        ->flatten()
        ->unique()
        ->values();
    if ($reviewRequired && ! $generalErrors->contains(__('financial_documents.review_changed'))) {
        $generalErrors->prepend(__('financial_documents.review_changed'));
    }
@endphp
<section class="rounded-card border border-border bg-surface p-4 sm:p-5 space-y-4 shadow-xs" x-data="financialShareControls($wire)">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-lg font-bold text-text-primary">{{ __('sharing.manage') }}</h2>
        @if($preview)
            <button type="button" wire:click="toggleReview" wire:loading.attr="disabled"
                    aria-expanded="{{ $reviewing ? 'true' : 'false' }}" aria-controls="{{ $shareScope }}-preview"
                    class="touch-action inline-flex items-center justify-center min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-surface hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-sm font-semibold text-primary disabled:opacity-50">
                {{ $reviewRequired ? __('financial_documents.review_updated') : ($reviewing ? __('financial_documents.close_review') : __('financial_documents.review')) }}
            </button>
        @elseif($previewError)
            <button type="button" wire:click="$refresh" wire:loading.attr="disabled"
                    class="touch-action inline-flex items-center min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-surface hover:bg-surface-soft text-sm font-semibold text-primary">
                {{ __('financial_documents.refresh_preview') }}
            </button>
        @endif
    </div>

    @if(! $preview && $previewError && ! $generalErrors->contains($previewError))
        <p id="{{ $shareScope }}-preview-error" role="alert" aria-live="assertive" class="rounded-control border border-danger/25 bg-danger-bg px-3 py-2 text-xs font-semibold text-danger">{{ $previewError }}</p>
    @endif

    @if($generalErrors->isNotEmpty())
        <div id="{{ $shareScope }}-general-errors" role="alert" aria-live="assertive" class="rounded-control border border-danger/25 bg-danger-bg px-3 py-2 text-xs font-semibold text-danger space-y-1">
            @foreach($generalErrors as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if($preview)
        <div class="space-y-2 text-sm text-text-secondary [overflow-wrap:anywhere]" wire:dirty.remove wire:target="from,to,locale">
            @if($selected)
                <h3 class="font-semibold text-text-primary">{{ __('financial_documents.issued_copy') }}</h3>
            @endif
            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                <span class="font-semibold text-text-primary">{{ __('documents.'.$preview->type) }} <bdi dir="ltr" class="tabular-nums">{{ $preview->document['number'] ?? '' }}</bdi></span>
                <bdi>{{ $preview->customer['name'] }}</bdi>
                <bdi lang="{{ $preview->locale }}">{{ $preview->locale === 'en' ? 'English' : 'العربية' }}</bdi>
                @if(isset($preview->document['grand_total']))
                    <bdi dir="ltr" class="tabular-nums font-bold text-base text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($preview->document['grand_total'], $preview->document['currency_code']) }} {{ $preview->document['currency_code'] }}</bdi>
                @endif
            </div>
            @if($preview->statement !== null)
                <p>
                    @if($preview->document['from_date'])
                        {{ __('documents.from_date') }} <bdi dir="ltr" class="tabular-nums">{{ $preview->document['from_date'] }}</bdi>
                    @else
                        {{ __('financial_documents.from_start') }}
                    @endif
                    {{ __('documents.to_date') }} <bdi dir="ltr" class="tabular-nums">{{ $preview->document['to_date'] }}</bdi>
                </p>
                @forelse($preview->statement['currencies'] as $currency => $group)
                    <p class="flex flex-wrap gap-x-2">
                        {{ \App\Services\Sales\StatementPresentation::balanceLabel($group['closing_balance']) }}
                        <bdi dir="ltr" class="tabular-nums font-bold text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($group['closing_balance'], $currency) }} {{ $currency }}</bdi>
                    </p>
                @empty
                    <p>{{ __('sales.no_transactions') }}</p>
                @endforelse
            @elseif($preview->type === 'customer_payment')
                <p>{{ __('sharing.preview_scope') }}</p>
            @endif
        </div>
        <div id="{{ $shareScope }}-preview" wire:dirty.remove wire:target="from,to,locale">
            <p wire:loading wire:target="toggleReview" role="status" class="text-sm text-text-secondary">{{ __('sharing.loading') }}</p>
            @if($reviewHtml !== null)
                <iframe title="{{ __('financial_documents.review') }}" sandbox="" referrerpolicy="no-referrer"
                        class="block w-full h-[65vh] rounded-control border border-border-control bg-surface"
                        srcdoc="{{ $reviewHtml }}"></iframe>
            @endif
        </div>
    @endif

    {{-- Issued Active Link Container --}}
    @if($url && $selected)
        <div wire:key="issued-{{ $selected->public_id }}" wire:dirty.remove wire:target="from,to,locale,expiryDays,password"
             class="space-y-3 border-y border-border py-3 text-sm text-text-secondary [overflow-wrap:anywhere]">
            <div class="space-y-1">
                <p>{{ $selected->access_profile === null ? __('sharing.legacy') : __('financial_documents.review_note') }}</p>
                <p class="font-semibold text-text-primary">{{ $selected->password_hash === null ? __('financial_documents.password_free') : __('financial_documents.password_required') }}</p>
                @if($selected->expires_at)
                    <p>{{ __('financial_documents.expires') }} <bdi dir="ltr" class="tabular-nums">{{ app(\App\Services\Sales\ShareExpiry::class)->displayInstant($selected->expires_at, $companyTimezone) }}</bdi></p>
                @endif
            </div>
            <div>
                <p class="font-semibold text-text-primary">{{ __('financial_documents.share_message') }}</p>
                <p dir="auto" lang="{{ $preview?->locale ?? app()->getLocale() }}">{{ $shareText }}</p>
            </div>
            <div>
                <label for="{{ $shareScope }}-link" class="block text-sm font-bold text-text-primary mb-1.5">{{ __('sharing.link') }}</label>
                <div class="flex flex-col sm:flex-row gap-2" wire:loading.attr="inert">
                    <input id="{{ $shareScope }}-link" x-ref="link" readonly value="{{ $url }}" dir="ltr"
                           class="min-h-11 w-full min-w-0 sm:flex-1 rounded-control border border-border-control px-3 text-sm bg-surface font-mono select-all text-text-primary">
                    <button type="button" @click="await copy($wire.url); if (feedback === 'copy-failed' && $refs.link) { $refs.link.focus(); $refs.link.select(); }" :disabled="busy"
                            class="min-h-11 px-4 rounded-control bg-primary text-white hover:bg-primary-hover font-bold text-sm transition cursor-pointer disabled:opacity-50 inline-flex items-center justify-center gap-1.5 shrink-0">
                        <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="9" y="9" width="13" height="13" rx="2" />
                            <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                        </svg>
                        <span>{{ __('sharing.copy') }}</span>
                    </button>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 pt-1" wire:loading.attr="inert">
                <button type="button" wire:click="showQr" aria-label="{{ __('sharing.qr_alt') }}"
                        class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-surface hover:bg-surface-soft px-3 text-sm font-semibold text-text-primary transition cursor-pointer">
                    QR
                </button>
                <a href="https://wa.me/?text={{ rawurlencode($shareMessage) }}" target="_blank" rel="noopener noreferrer"
                   class="inline-flex min-h-11 lg:min-h-9.5 items-center justify-center rounded-control border border-border-control bg-surface hover:bg-surface-soft px-3 text-sm font-semibold text-text-primary transition">
                    WhatsApp
                </a>
                <a href="mailto:?body={{ rawurlencode($shareMessage) }}"
                   class="inline-flex min-h-11 lg:min-h-9.5 items-center justify-center rounded-control border border-border-control bg-surface hover:bg-surface-soft px-3 text-sm font-semibold text-text-primary transition">
                    {{ __('sharing.email') }}
                </a>
                <button type="button" x-show="typeof navigator.share === 'function'" x-cloak
                        @click="share({title:@js(__('sharing.neutral_title')), text:@js($shareText), url:$wire.url})" :disabled="busy"
                        class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-surface hover:bg-surface-soft px-3 text-sm font-semibold text-text-primary transition cursor-pointer">
                    {{ __('sharing.native_share') }}
                </button>
            </div>
            <p x-show="feedback === 'copied'" x-cloak role="status" aria-live="polite" class="text-xs text-success font-bold">{{ __('sharing.copied') }}</p>
            <p x-show="feedback === 'shared'" x-cloak role="status" aria-live="polite" class="text-xs text-success font-bold">{{ __('sharing.shared') }}</p>
            <p x-show="feedback === 'copy-failed'" x-cloak role="alert" class="text-xs text-danger font-bold">{{ __('sharing.copy_failed') }}</p>
            <p x-show="feedback === 'share-failed'" x-cloak role="alert" class="text-xs text-danger font-bold">{{ __('sharing.share_failed') }}</p>
            @if($qr)
                <div class="pt-2">
                    <img src="{{ $qr }}" alt="{{ __('sharing.qr_alt') }}" width="180" height="180" class="rounded-lg border border-border bg-surface p-2 max-w-full h-auto">
                </div>
            @endif
        </div>
    @endif

    {{-- Quick Action / Issuance Form --}}
    @if($subjectType === \App\Models\PublicShare::SUBJECT_CUSTOMER_STATEMENT)
        {{-- Statement Sharing requires password and optional dates --}}
        <form wire:submit="create" class="grid gap-3 sm:grid-cols-2 bg-surface-soft/50 p-3.5 rounded-control border border-border">
            @if($selected)<h3 class="sm:col-span-2 font-bold text-text-primary">{{ __('financial_documents.new_link') }}</h3>@endif
            <p class="sm:col-span-2 text-sm text-text-secondary">{{ __('sharing.statement_notice') }}</p>
            <div class="sm:col-span-2 min-w-0">
                <label for="{{ $shareScope }}-password" class="block text-sm font-bold text-text-primary mb-1">
                    {{ __('sharing.password') }} <span class="text-danger">*</span>
                </label>
                <x-password-input id="{{ $shareScope }}-password"
                                  wire:model="password" required
                                  autocomplete="new-password"
                                  minlength="8"
                                  maxlength="128"
                                  placeholder="••••••••"
                                  aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                                  :aria-describedby="$errors->has('password') ? $shareScope.'-password-error' : null" />
                @error('password')<p id="{{ $shareScope }}-password-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="min-w-0">
                <label for="{{ $shareScope }}-from" class="block text-sm font-bold text-text-primary mb-1">{{ __('documents.from_date') }}</label>
                <input id="{{ $shareScope }}-from"
                       type="date"
                       dir="ltr"
                       wire:model.live="from"
                       aria-invalid="{{ $errors->has('from') ? 'true' : 'false' }}"
                       @error('from') aria-describedby="{{ $shareScope }}-from-error" @enderror
                       class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary aria-invalid:border-danger">
                @error('from')<p id="{{ $shareScope }}-from-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="min-w-0">
                <label for="{{ $shareScope }}-to" class="block text-sm font-bold text-text-primary mb-1">{{ __('documents.to_date') }}</label>
                <input id="{{ $shareScope }}-to"
                       type="date"
                       dir="ltr"
                       wire:model.live="to"
                       aria-invalid="{{ $errors->has('to') ? 'true' : 'false' }}"
                       @error('to') aria-describedby="{{ $shareScope }}-to-error" @enderror
                       class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary aria-invalid:border-danger">
                @error('to')<p id="{{ $shareScope }}-to-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="min-w-0">
                <label for="{{ $shareScope }}-locale" class="block text-sm font-bold text-text-primary mb-1">{{ __('sharing.language') }}</label>
                <select id="{{ $shareScope }}-locale"
                        wire:model.live="locale"
                        aria-invalid="{{ $errors->has('locale') ? 'true' : 'false' }}"
                        @error('locale') aria-describedby="{{ $shareScope }}-locale-error" @enderror
                        class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary aria-invalid:border-danger">
                    <option value="ar">العربية</option>
                    <option value="en">English</option>
                </select>
                @error('locale')<p id="{{ $shareScope }}-locale-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="min-w-0">
                <label for="{{ $shareScope }}-expiry-days" class="block text-sm font-bold text-text-primary mb-1">{{ __('sharing.expiry_days') }}</label>
                <input id="{{ $shareScope }}-expiry-days"
                       type="number"
                       min="1"
                       max="30"
                       inputmode="numeric"
                       dir="ltr"
                       wire:model.live="expiryDays"
                       aria-invalid="{{ $errors->has('expiryDays') ? 'true' : 'false' }}"
                       @error('expiryDays') aria-describedby="{{ $shareScope }}-expiry-days-error" @enderror
                       class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm font-mono tabular-nums text-text-primary focus:border-primary focus:ring-1 focus:ring-primary aria-invalid:border-danger">
                @error('expiryDays')<p id="{{ $shareScope }}-expiry-days-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
            </div>
            <div class="sm:col-span-2 flex flex-wrap items-center gap-3 pt-1">
                <button type="submit" wire:loading.attr="disabled" @disabled($reviewRequired || (!$preview && !$selected)) class="min-h-11 lg:min-h-10 px-5 rounded-control bg-primary hover:bg-primary-hover font-bold text-white text-sm shadow-xs transition disabled:opacity-50 cursor-pointer">
                    {{ __('sharing.create') }}
                </button>
                <span role="status" aria-live="polite" wire:loading wire:target="create" class="text-xs text-text-secondary font-medium flex items-center gap-1.5">
                    <span class="inline-block w-3.5 h-3.5 border-2 border-primary/30 border-t-primary rounded-full animate-spin"></span>
                    <span>{{ __('sharing.loading') }}</span>
                </span>
            </div>
        </form>
    @else
        {{-- Standard Documents: One-click Quick Action --}}
        @if(! $url)
            <div class="flex flex-wrap items-center justify-between gap-3 py-3.5 px-[min(0.875rem,14px)] rounded-control bg-surface-soft border border-border wrap-anywhere">
                <div class="space-y-0.5 min-w-0">
                    <p class="text-sm font-semibold text-text-primary">{{ filled($password) ? __('financial_documents.password_required') : __('financial_documents.password_free') }}</p>
                    <div class="text-xs text-text-muted flex flex-wrap items-center gap-2">
                        <span>{{ __('sharing.expiry_days') }}: <bdi dir="ltr" class="font-mono font-bold">{{ $expiryDays }}</bdi> {{ __('dashboard.days') }}</span>
                        <span aria-hidden="true">&bull;</span>
                        <span>{{ $locale === 'en' ? 'English' : 'العربية' }}</span>
                    </div>
                </div>
                <button type="button" wire:click="create" wire:loading.attr="disabled" @disabled($reviewRequired || !$preview)
                        class="min-h-11 lg:min-h-10 min-w-0 max-w-full px-[min(1rem,10%)] rounded-control bg-primary hover:bg-primary-hover font-bold text-white text-sm shadow-xs transition flex flex-wrap items-center justify-center gap-2 cursor-pointer disabled:opacity-50">
                    <x-icon name="plus" class="w-4 h-4" aria-hidden="true" wire:loading.remove wire:target="create" />
                    <span wire:loading wire:target="create" class="inline-block w-3.5 h-3.5 border-2 border-white/30 border-t-white rounded-full animate-spin"></span>
                    <span>{{ __('sharing.create') }}</span>
                </button>
            </div>
        @endif
    @endif

    {{-- Advanced Options & Sharing History (Collapsible) --}}
    <details id="{{ $shareScope }}-history"
             class="text-xs border-t border-border pt-2 text-text-secondary"
             @if($historyOpen) open @endif
             @toggle="$wire.historyOpen = $el.open; if ($el.open && !$wire.historyLoaded) { $wire.loadHistory(); }">
        <summary class="min-h-11 lg:min-h-9.5 cursor-pointer font-bold py-1.5 hover:text-text-primary select-none flex flex-wrap items-center justify-between gap-2">
            <span>{{ $subjectType === \App\Models\PublicShare::SUBJECT_CUSTOMER_STATEMENT ? __('sharing.history_list') : __('sharing.history') }}</span>
            <span class="text-xs font-normal text-text-muted">
                @if($historyLoaded)
                    (<bdi dir="ltr" class="tabular-nums">{{ $shares->count() }}</bdi>)
                @else
                    ({{ __('sharing.show_history') }})
                @endif
            </span>
        </summary>
        <div class="space-y-4 pt-3">
            @if($subjectType !== \App\Models\PublicShare::SUBJECT_CUSTOMER_STATEMENT)
                <form wire:submit="create" class="grid gap-3 sm:grid-cols-2 p-3 rounded-control bg-surface-soft border border-border">
                    <div class="min-w-0">
                        <label for="{{ $shareScope }}-locale" class="block text-sm font-bold text-text-primary mb-1">{{ __('sharing.language') }}</label>
                        <select id="{{ $shareScope }}-locale"
                                wire:model.live="locale"
                                aria-invalid="{{ $errors->has('locale') ? 'true' : 'false' }}"
                                @error('locale') aria-describedby="{{ $shareScope }}-locale-error" @enderror
                                class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm text-text-primary aria-invalid:border-danger">
                            <option value="ar">العربية</option>
                            <option value="en">English</option>
                        </select>
                        @error('locale')<p id="{{ $shareScope }}-locale-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
                    </div>
                    <div class="min-w-0">
                        <label for="{{ $shareScope }}-expiry-days" class="block text-sm font-bold text-text-primary mb-1">{{ __('sharing.expiry_days') }}</label>
                        <input id="{{ $shareScope }}-expiry-days"
                               type="number"
                               min="1"
                               max="365"
                               inputmode="numeric"
                               dir="ltr"
                               wire:model.live="expiryDays"
                               aria-invalid="{{ $errors->has('expiryDays') ? 'true' : 'false' }}"
                               @error('expiryDays') aria-describedby="{{ $shareScope }}-expiry-days-error" @enderror
                               class="min-h-11 lg:min-h-9.5 w-full min-w-0 rounded-control border border-border-control px-3 py-1.5 bg-surface text-base md:text-sm font-mono tabular-nums text-text-primary aria-invalid:border-danger">
                        @error('expiryDays')<p id="{{ $shareScope }}-expiry-days-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2 min-w-0">
                        <label for="{{ $shareScope }}-password" class="block text-sm font-bold text-text-primary mb-1">{{ __('sharing.password') }} ({{ __('app.optional') }})</label>
                        <x-password-input id="{{ $shareScope }}-password"
                                          wire:model="password"
                                          autocomplete="new-password"
                                          minlength="8"
                                          maxlength="128"
                                          placeholder="••••••••"
                                          aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                                          :aria-describedby="$errors->has('password') ? $shareScope.'-password-error' : null" />
                        @error('password')<p id="{{ $shareScope }}-password-error" role="alert" aria-live="assertive" class="text-xs font-semibold text-danger mt-1">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2 flex items-center gap-3 pt-1">
                        <button type="submit" wire:loading.attr="disabled" @disabled($reviewRequired || (!$preview && !$selected)) class="min-h-11 lg:min-h-9.5 px-4 rounded-control bg-surface hover:bg-surface-soft border border-border-control font-bold text-text-primary text-sm transition disabled:opacity-50 cursor-pointer">
                            {{ __('sharing.create') }}
                        </button>
                    </div>
                </form>
            @endif

            {{-- Previous Shares List --}}
            <ul class="divide-y divide-border">
                @forelse($shares as $share)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-2.5 text-xs" wire:key="share-{{ $share->public_id }}">
                        <div class="flex flex-wrap items-center gap-2 min-w-0">
                            <span class="font-bold text-text-primary">{{ $share->access_profile ? __('sharing.issued') : __('sharing.legacy') }}</span>
                            <span class="px-2 py-0.5 rounded-full text-xs font-bold {{ ($available[$share->public_id] ?? false) ? 'bg-success-bg text-success border border-success/25' : 'bg-surface-soft text-text-secondary border border-border' }}">
                                {{ ! $share->is_active ? __('sharing.revoked') : ($share->isExpired() ? __('sharing.expired') : (($available[$share->public_id] ?? false) ? __('sharing.active') : __('sharing.unavailable'))) }}
                            </span>
                            <bdi dir="ltr" class="text-text-muted font-mono tabular-nums break-all">
                                @if($share->expires_at)
                                    {{ app(\App\Services\Sales\ShareExpiry::class)->displayInstant($share->expires_at, $companyTimezone) }}
                                @else
                                    {{ __('sharing.no_expiry') }}
                                @endif
                            </bdi>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 shrink-0">
                            @if($available[$share->public_id] ?? false)
                                <button type="button" wire:click="recover('{{ $share->public_id }}')" wire:loading.attr="disabled" wire:target="recover('{{ $share->public_id }}')" aria-label="{{ __('sharing.recover') }} ({{ $share->public_id }})" class="min-h-11 lg:min-h-9 rounded-control border border-border-control bg-surface hover:bg-surface-soft px-3 font-semibold text-text-primary transition disabled:opacity-50 cursor-pointer">
                                    {{ __('sharing.recover') }}
                                </button>
                            @endif
                            @if($share->is_active)
                                <button type="button" wire:click="revoke('{{ $share->public_id }}')" wire:confirm="{{ __('sharing.revoke_confirm') }}" wire:loading.attr="disabled" wire:target="revoke('{{ $share->public_id }}')" aria-label="{{ __('sharing.revoke') }} ({{ $share->public_id }})" class="min-h-11 lg:min-h-9 rounded-control border border-danger/25 bg-danger-bg hover:bg-danger-bg px-3 font-semibold text-danger transition disabled:opacity-50 cursor-pointer">
                                    {{ __('sharing.revoke') }}
                                </button>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="py-2 text-text-muted italic">{{ __('sharing.no_shares') }}</li>
                @endforelse
            </ul>
        </div>
    </details>
</section>

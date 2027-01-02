<div data-entry-form data-document-save-review class="space-y-4 pb-4"
      :class="{ 'purchase-preview-stale': renderedRevision !== previewRevision || quantityPending || failedUnits.length > 0 }"
      x-data="{
          saving: false, documentBusy: false, documentBlocked: false, documentRecovering: false,
          sentAction: null, retryAction: null,
          edited: false, discardOnce: false, lastField: null,
          failedUnits: [], previewFailed: false, quantityPending: false, previewTimer: null, previewRevision: 0, renderedRevision: 0, previewPending: false, removePreviewInterceptor: null,
          init() {
              this.edited = Boolean($wire.aiFormToken);
              this.removePreviewInterceptor = $wire.$interceptMessage(({ message, onSend, onSuccess, onFailure, onError, onCancel }) => {
                  const rev = this.previewRevision;
                  const unitChanges = () => [...message.actions].filter(action => action.name === 'changeUnit');
                  const failed = () => {
                      // Unit changes are commands, not model updates. A refresh cannot replay them.
                      for (const { params: [key] } of unitChanges()) {
                          if (!this.failedUnits.includes(key)) this.failedUnits.push(key);
                      }
                      this.resetFailedUnits();
                      if (rev === this.previewRevision && rev !== this.renderedRevision) this.previewFailed = true;
                  };
                  onFailure?.(failed);
                  onError?.(failed);
                  onCancel?.(failed);
                  onSuccess?.(({ payload, onRender, onMorphed }) => {
                      // A lookup can sync the input without replacing the calculated amounts.
                      if (payload.effects?.html) onMorphed(() => {
                          if (this.failedUnits.length) {
                              // A validation refusal also returns HTML. Only accept the unit the server retained.
                              this.failedUnits = this.failedUnits.filter(key => {
                                  const change = unitChanges().findLast(action => action.params[0] === key);
                                  const line = $wire.lines.find(row => row.row_key === key);
                                  return !change || String(line?.product_unit_id) !== String(change.params[1]);
                              });
                              this.resetFailedUnits();
                          }
                          this.renderedRevision = rev;
                          this.previewFailed = rev !== this.previewRevision && !this.previewPending && !this.documentBusy;
                      });
                      if (payload.effects?.redirect) this.edited = false;
                      else if ([...message.actions].some(action => action.name === 'saveQuickVendor')) {
                          onRender(() => { if (!$wire.showQuickVendorModal) this.edited = true; });
                      }
                  });
                  onSend(() => {
                      // A failed quantity step can stop a queued save before it is sent.
                      const write = [...message.actions].find(action => ['saveDraft', 'saveAndConfirm'].includes(action.name));
                      if (write && !this.sentAction) this.sentAction = write.name;
                      // A renderless lookup can carry edits but cannot redraw their totals.
                      if ([...message.actions].some(action => action.name === 'searchSelector')) return;
                      if (this.previewRevision === rev) {
                          this.previewFailed = false;
                          clearTimeout(this.previewTimer);
                          this.previewPending = false;
                      }
                  });
              });
          },
          resetFailedUnits(focus = false) {
              if (!this.failedUnits.length) return;
              const rows = [...$wire.$el.querySelectorAll('[data-document-row]')];
              this.failedUnits = this.failedUnits.filter(key => {
                  const select = rows.find(row => row.dataset.documentRow === key)?.querySelector('.line-unit select');
                  if (!select || select.options.length < 2) return false;
                  select.value = '';
                  if (focus) {
                      select.focus();
                      focus = false;
                  }
                  return true;
              });
          },
          retryPurchasePreview() {
              if (this.failedUnits.length || !this.previewFailed || this.retryAction || this.documentBusy || !this.canEdit()) return;
              this.previewFailed = false;
              this.previewPending = true;
              this.flushPendingPreview();
          },
          schedulePurchasePreview() {
              this.previewFailed = false;
              this.previewRevision++;
              this.previewPending = true;
              clearTimeout(this.previewTimer);
              this.previewTimer = setTimeout(() => this.flushPendingPreview(), 350);
          },
          flushPendingPreview() {
              if (this.previewPending && !this.saving && !this.documentBusy && $wire.$el?.dataset?.rowMutationBusy !== 'true') {
                  this.previewPending = false;
                  clearTimeout(this.previewTimer);
                  $wire.$commit();
              }
          },
          destroy() {
              clearTimeout(this.previewTimer);
              this.previewPending = false;
              this.removePreviewInterceptor?.();
          },
          canEdit() {
              if (this.saving || window.isDocumentBlocked($wire) || $wire.showQuickVendorModal || $wire.showQuickProductModal) return false;
              if ([...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length)) return false;
              if ($wire.$el?.dataset?.rowMutationBusy !== 'true') return true;
              this.showLineRetry();
              return false;
          },
          showLineRetry() {
              const status = $wire.$el.querySelector('[data-row-mutation-status]');
              if (status) status.textContent = status.dataset.retryLabel;
          },
          handleSaveDraft() {
              this.submitPurchase('saveDraft');
          },
          purchaseBlocked(action) {
              return this.failedUnits.length > 0 || this.saving || this.documentBlocked || (!!this.retryAction && this.retryAction !== action);
          },
          purchaseQueueState(detail) {
              if (detail.id !== $wire.$id) return;
              // Stepper taps change the displayed quantity without a native input event.
              if (detail.quantityStep) {
                  this.previewRevision++;
                  this.quantityPending = true;
                  this.previewFailed = false;
              }
              if (!detail.busy && !detail.blocked) this.quantityPending = false;
              const reviewed = this.documentBlocked && !detail.blocked && this.retryAction;
              const quantityStopped = !this.sentAction && this.documentBusy && !detail.busy && detail.blocked && detail.failedTargets?.length;
              if (detail.busy || detail.blocked) this.edited = true;
              this.documentBusy = detail.busy;
              this.documentBlocked = detail.blocked;
              this.documentRecovering = detail.recovering;
              this.flushPendingPreview();
              if (reviewed || quantityStopped) this.showPurchaseRecovery();
          },
          showPurchaseRecovery() {
              // Alpine reveals x-show on the first frame. Measure after that frame and any Livewire morph.
              requestAnimationFrame(() => requestAnimationFrame(() => {
                  if (this.saving || this.documentBusy || (!this.retryAction && !this.documentBlocked)) return;
                  const panel = $wire.$el.querySelector(this.retryAction ? '#purchase-retry' : '#purchase-retry + [role=alert]');
                  if (!panel?.getClientRects().length) return;
                  if (this.retryAction) panel.focus({ preventScroll: true });
                  panel.scrollIntoView({ block: 'center', behavior: 'instant' });
              }));
          },
          submitPurchase(action) {
              if (this.purchaseBlocked(action) || !this.canEdit()) return;
              clearTimeout(this.previewTimer);
              this.previewPending = false;
              this.saving = true;
              window.enqueueDocumentOperation($wire, action)
                  .then(() => { this.sentAction = this.retryAction = null; })
                  .catch(() => {
                      this.retryAction = this.sentAction;
                      if (this.retryAction) this.showPurchaseRecovery();
                      else if (!this.documentBlocked) this.showLineRetry();
                  })
                  .finally(() => { this.saving = false; this.flushPendingPreview(); });
          }
      }"
      @change.capture="if ($event.target.hasAttribute('data-purchase-preview-change')) previewRevision++"
      @input="if (!$event.target.closest('[role=dialog], [role=combobox], #purchase-barcodeSearch')) edited = true;
              if ($event.target.hasAttribute('data-purchase-preview-input')) schedulePurchasePreview()"
      @click="if ($event.target.closest('[data-touch-stepper] button, [data-purchase-discount]')) edited = true"
      @combobox-selected="edited = true" @combobox-cleared="edited = true"
      @purchase-lot-edit="$nextTick(() => {
          if (document.activeElement === document.body || document.activeElement.matches('[data-lot-start]')) {
              document.getElementById($event.detail.field)?.focus();
          }
      })"
      @document-row-mutation-settled.window="if ($event.detail.id === $wire.$id) { edited = true; flushPendingPreview(); }"
      @document-operation-state.window="purchaseQueueState($event.detail)"
      @focusin="if (!$event.target.closest('[role=dialog]')) lastField = $event.target.closest('[data-document-row]') ? $event.target : null"
      @pageshow.window="if ($event.persisted && document.activeElement === document.body && lastField?.isConnected) lastField.focus({ preventScroll: true })"
      @beforeunload.window="if (discardOnce) { discardOnce = false; } else if (edited || $wire.$el.dataset.rowMutationBusy === 'true' || $wire.showQuickProductModal || $wire.showQuickVendorModal) { $event.preventDefault(); $event.returnValue = true; }"
      @keydown.window.prevent.ctrl.s="if (!$event.repeat) handleSaveDraft()"
      @keydown.window.prevent.meta.s="if (!$event.repeat) handleSaveDraft()"
      @mobile-camera-open.window.capture="if (sentAction) $event.stopImmediatePropagation()"
      @keydown.window.prevent.alt.n="if (!$event.repeat && !sentAction && canEdit()) document.getElementById('purchase-product-search')?.focus()">
    <header class="flex items-center justify-between gap-3">
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight">{{ __($publicId ? 'purchasing.edit_purchase' : 'purchasing.new_purchase') }}</h1>
        @php
            $backDraft = $publicId ?? $savedDraftPublicId;
        @endphp
        <x-document-back :href="$backDraft && auth()->user()->can('purchasing.purchase.view') ? route('purchases.show', $backDraft) : route('purchases.index')"
                         :editing="$backDraft !== null" />
    </header>

    <div id="purchase-retry" x-cloak x-show="saving || documentRecovering ? null : retryAction" tabindex="-1" role="alert"
         class="rounded-control border border-warning/30 bg-warning-bg p-3 text-sm text-warning">
        <p x-show="retryAction === 'saveDraft'">{{ __('purchase_entry.retry_unchanged', ['action' => __('mobile.save_draft')]) }}</p>
        <p x-show="retryAction === 'saveAndConfirm'">{{ __('purchase_entry.retry_unchanged', ['action' => __('purchasing.post_purchase')]) }}</p>
        @include('livewire.pages.purchasing.partials.purchase-lookup')
    </div>
    <x-draft-operation-feedback>
        <x-slot:waiting>
            <div x-show="sentAction">
                <p>{{ __('purchase_entry.save_waiting') }}</p>
                @include('livewire.pages.purchasing.partials.purchase-lookup')
            </div>
            <p x-show="!sentAction">{{ __('purchase_entry.update_waiting') }}</p>
        </x-slot:waiting>
    </x-draft-operation-feedback>
    @include('livewire.ai.unsaved-notice', ['aiNoticeWhen' => '!saving && !retryAction'])
    @php
        $paymentCurrency = $canPay ? $this->settlementPaymentCurrency() : null;
    @endphp
    @php
        $inlinePaymentErrors = [];
        if ($canPay && ($settlement['mode'] ?? 'unpaid') !== 'unpaid') {
            $inlinePaymentErrors = ['settlement.payment_method', 'settlement.money_account_id', 'settlement.payment_date', 'settlement.amount'];
            if ($paymentCurrency !== $currency_code) {
                $inlinePaymentErrors[] = 'settlement.payment_currency_amount';
                if ($settlement['mode'] === 'partial') $inlinePaymentErrors[] = 'settlement.purchase_amount';
            }
            if ($paymentCurrency !== $baseCurrencyCode) $inlinePaymentErrors[] = 'settlement.exchange_rate';
            if (($settlement['payment_method'] ?? null) === 'check') {
                array_push($inlinePaymentErrors, 'settlement.check_number', 'settlement.bank_name', 'settlement.drawer', 'settlement.due_date');
            }
        }
    @endphp
    <x-form-attention x-show="!retryAction" :focus="$focusFormErrors" wire:key="purchase-form-attention-{{ (int) $focusFormErrors }}"
                      :inline-fields="$inlinePaymentErrors" :summarize-fields="['lines.*.quantity']" :quick-create-open="$showQuickVendorModal || $showQuickProductModal" />
    @if($duplicateWarning)<p role="status" class="p-3 bg-warning-bg text-warning text-sm rounded-control">{{ __('purchasing.duplicate_vendor_invoice') }}</p>@endif
    @if ($receivingStock)
        <p role="status" class="text-sm text-text-secondary">{{ __('quick_product.receive_help') }}</p>
    @endif

    @if ($previewError && ! in_array($previewError, $errors->all(), true))
        <div x-show="!retryAction" role="alert" tabindex="-1" @if (! $errors->any()) data-form-attention @endif class="p-3 text-sm text-danger bg-danger-bg border border-danger/20 rounded-control">
            {{ $previewError }}
        </div>
    @endif
    @if ($errors->has('draft') && ($publicId || $savedDraftPublicId) && auth()->user()->can('purchasing.purchase.view'))
        <a href="{{ route('purchases.show', $publicId ?? $savedDraftPublicId) }}" class="inline-flex min-h-11 items-center font-semibold text-primary underline">
            {{ __('purchase_entry.open_saved') }}
        </a>
    @endif

    @php
        $cartEmpty = $hideStarter || ! $lines;
        $displayTotal = $documentTotalsValid && ! $cartEmpty
            ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($totals['total'] ?? null)
            : '—';
    @endphp
    <div wire:key="purchase-workspace" class="document-workspace grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(22rem,35%)]">
        <section wire:key="purchase-cart" aria-label="{{ __('purchasing.purchase_lines') }}"
                 class="trade-cart min-w-0
                        [&_#purchase-scan_[data-row-mutation-action]]:border [&_#purchase-scan_[data-row-mutation-action]]:border-border-control
                        [&_#purchase-scan_[data-row-mutation-action]]:bg-surface [&_#purchase-scan_[data-row-mutation-action]]:text-primary">
            {{-- Keep the sent values locked through review, but allow recovery of a step that failed before dispatch. --}}
            <fieldset wire:ignore.self :disabled="!!sentAction" class="min-w-0 space-y-3">
                <div class="trade-panel trade-party">
                    <div>
                        @php
                            $vendorLabel = $selectedVendor?->displayName() ?? '';
                        @endphp
                        <div class="flex flex-wrap items-baseline gap-x-2 mb-1">
                            <label for="purchase-vendor" class="text-sm font-bold text-text-primary">
                                {{ __('purchasing.vendor') }} <span class="text-danger">*</span>
                            </label>
                        </div>
                        <div class="party-picker">
                            <x-searchable-combobox
                                id="purchase-vendor"
                                type="vendor"
                                context="purchasing"
                                wire-model="vendor_id"
                                :selected-id="$vendor_id"
                                :selected-label="$vendorLabel"
                                :placeholder="__('purchasing.select_vendor')"
                                :aria-label="__('purchasing.vendor')"
                                :has-error="$errors->has('vendor_id')"
                                required
                            />
                            @if ($canManageVendors)
                                <button type="button" id="purchase-create-vendor" wire:click="openQuickVendorModal" class="party-create-button" aria-haspopup="dialog" wire:loading.attr="disabled" wire:target="openQuickVendorModal" :disabled="documentBusy || saving">
                                    <span aria-hidden="true">+</span> <span class="party-create-label">{{ __('workflow.quick_vendor') }}</span>
                                </button>
                            @endif
                        </div>
                        @error('vendor_id') <span id="purchase-vendor-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    @include('livewire.pages.purchasing.partials.purchase-details')
                </div>
                <div class="trade-panel">
                    @include('livewire.partials.trade-item-search', [
                        'prefix' => 'purchase',
                        'context' => 'purchasing',
                        'searchHint' => __('purchasing.search_products'),
                        'searchLabel' => __('sales.search_products'),
                        'entryCount' => $hideStarter ? 0 : count($lines),
                    ])

                    <p data-row-mutation-status data-retry-label="{{ __('workflow.retry_after_line_update') }}" data-busy-label="{{ __('workflow.updating_lines') }}"
                       wire:loading.attr="aria-busy" wire:target="selectProduct,quickAddProduct,saveQuickProduct,scanCameraBarcode"
                       role="status" class="text-sm text-text-secondary empty:hidden"></p>
                    <div class="purchase-lines @container" @if ($hideStarter) hidden @endif>
                        @include('livewire.pages.purchasing.partials.purchase-lines')
                    </div>
                    @include('livewire.pages.purchasing.partials.purchase-discount')
                </div>
            </fieldset>
        </section>

        <div wire:key="purchase-summary"
                 class="trade-summary min-w-0 rounded-card bg-surface wrap-anywhere">
            <section class="trade-summary-body space-y-3" aria-label="{{ __('purchasing.purchase_summary') }}">
                <fieldset wire:ignore.self :disabled="!!sentAction" class="min-w-0 space-y-3">
                    @include('livewire.pages.purchasing.partials.purchase-totals')

                    @if ($canPay)
                        @include('livewire.partials.immediate-purchase-settlement')
                    @endif
                </fieldset>
                @if ($showPreview && ! empty($previewData['settlement']))
                    @include('livewire.partials.immediate-purchase-review', ['review' => $previewData['settlement']])
                @endif
                @if ($canPost && ! $cartEmpty)
                    <p id="purchase-confirm-hint" x-show="!retryAction" class="text-sm leading-normal text-text-primary">{{ __('purchase_entry.confirm_hint') }}</p>
                @endif
            </section>

            {{-- One action bar. Both commands must flush queued steps and resume deferred purchase previews on failure. --}}
            <footer data-mobile-actions="purchase" class="mobile-document-actions inset-x-0 z-30 border-t border-border-control bg-surface px-3 py-2 lg:static lg:px-0 lg:pb-0">
                <p wire:loading.delay wire:target="saveDraft" role="status" class="text-sm text-text-secondary">{{ __('purchase_entry.saving') }}</p>
                <p wire:loading.delay wire:target="saveAndConfirm" role="status" class="text-sm text-text-secondary">{{ __('purchase_entry.confirming') }}</p>
                <x-secondary-button type="button" x-cloak x-show="failedUnits.length" x-on:click="resetFailedUnits(true)">
                    {{ __('purchase_entry.reselect_unit') }}
                </x-secondary-button>
                <x-secondary-button type="button" data-retry-purchase-preview x-cloak
                    x-show="!failedUnits.length && previewFailed && !saving && !documentBusy && !documentBlocked && !retryAction"
                    x-on:click="retryPurchasePreview()">
                    {{ __('purchase_entry.retry_preview') }}
                </x-secondary-button>
                <div class="mx-auto flex max-w-lg flex-wrap items-center justify-between gap-2">
                    <div data-mobile-total class="min-w-20 flex-1 lg:hidden">
                        @if ($cartEmpty)
                            <span class="text-sm font-semibold">{{ __('purchase_entry.choose_product') }}</span>
                        @elseif ($documentTotalsValid)
                            <span class="block text-xs text-text-secondary">{{ __('mobile.grand_total') }}</span>
                            <bdi dir="ltr" class="block wrap-anywhere tabular-nums text-xl font-bold">{{ $displayTotal }} {{ $currency_code }}</bdi>
                        @else
                            <span role="status" class="text-sm text-text-secondary">{{ __('mobile.total_unavailable_short') }}</span>
                        @endif
                    </div>
                    <div class="flex max-w-full flex-wrap gap-2 lg:w-full [&_button]:min-h-11 [&_button]:max-w-full [&_button]:px-2 [&_button]:whitespace-normal! [&_button]:wrap-anywhere lg:[&_button]:flex-1 lg:[&_button]:min-h-9.5">
                        <x-dynamic-component :component="$canPost ? 'secondary-button' : 'primary-button'"
                            type="button" data-row-mutation-action x-on:click="handleSaveDraft()" aria-keyshortcuts="Control+s Meta+s"
                            x-bind:disabled="purchaseBlocked('saveDraft')">
                            {{ __('mobile.save_draft') }}
                        </x-dynamic-component>
                        @if ($canPost)
                            <x-primary-button type="button" data-mobile-confirm data-row-mutation-action x-on:click="submitPurchase('saveAndConfirm')"
                                x-bind:aria-describedby="retryAction || {{ $cartEmpty ? 'true' : 'false' }} ? null : 'purchase-confirm-hint'"
                                x-bind:disabled="purchaseBlocked('saveAndConfirm')">
                                {{ __('purchasing.post_purchase') }}
                            </x-primary-button>
                        @endif
                    </div>
                </div>
            </footer>
        </div>
    </div>

    @include('livewire.partials.quick-vendor-modal')
    @include('livewire.partials.quick-product-modal')
</div>

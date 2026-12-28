<form {{ $attributes }} wire:submit="save" novalidate class="space-y-4 rounded-card border border-border bg-surface p-4 sm:p-5"
      x-data="{
          revision: 0, calculation: 'ready', stopListening: null, returnFocus: null,
          updates: new Set(), protectedRequests: 0, recoveryTimer: null, stalled: false, submitBlocked: false,
          init() {
              this.stopListening = $wire.$interceptMessage(({ message, cancel, onSuccess, onFinish }) => {
                  // A sibling may share this transport with a Save, upload or discard.
                  const isUpdate = call => ['$commit', '$refresh', '$set'].includes(call.method);
                  const safe = [...message.request.messages].every(part => part.calls.every(isUpdate));
                  if (safe) this.updates.add(cancel);
                  else this.protectedRequests++;

                  const revision = message.calls.some(isUpdate) ? ++this.revision : null;
                  let morphed = false;
                  onFinish(() => {
                      if (safe) this.updates.delete(cancel);
                      else this.protectedRequests--;
                      // Finish also runs on failure and cancellation. An older response
                      // can still morph, but only the latest preview can release Save.
                      if (revision === this.revision && !morphed) {
                          this.resetRecovery();
                          this.calculation = 'failed';
                      } else if (this.calculation === 'ready' && !this.updates.size && !this.protectedRequests) {
                          this.resetRecovery();
                      }
                  });
                  if (revision === null) return;

                  // Keep typing available during normal salary and allocation previews.
                  if (this.calculation === 'failed') this.calculation = 'pending';
                  this.watchUpdate();
                  onSuccess(({ onMorphed }) => onMorphed(() => {
                      if (revision !== this.revision) return;
                      morphed = true;
                      this.updates.delete(cancel);
                      this.cancelUpdates();
                      if (this.calculation !== 'pending') return;
                      this.resetRecovery();
                      this.calculation = 'ready';
                      $nextTick(() => {
                          if (this.returnFocus && document.activeElement === document.body) {
                              document.getElementById(this.returnFocus)?.focus({ preventScroll: true });
                          }
                      });
                  }));
              });
          },
          watchUpdate() {
              // A selection can be deferred before its message exists, or lose its response body.
              this.resetRecovery();
              this.recoveryTimer = setTimeout(() => { this.stalled = true; }, 5000);
          },
          resetRecovery() {
              clearTimeout(this.recoveryTimer);
              this.stalled = false;
          },
          cancelUpdates() {
              for (const cancel of [...this.updates]) cancel();
          },
          get canRetry() {
              return !this.protectedRequests && (this.stalled || this.calculation === 'failed');
          },
          retry() {
              if (!this.canRetry) return;
              this.revision++;
              this.calculation = 'pending';
              this.watchUpdate();
              this.cancelUpdates();
              $wire.$refresh();
          },
          destroy() {
              this.revision++;
              this.resetRecovery();
              this.stopListening?.();
          }
      }"
      x-on:change.capture="if (['employeeId', 'currencyCode', 'paymentMethod', 'drawnMoneyAccountId'].includes($event.target.getAttribute('wire:model.live'))) {
          returnFocus = document.activeElement === $event.target ? $event.target.id : null;
          revision++;
          calculation = 'pending';
          watchUpdate();
      }"
      x-on:submit.capture="if (calculation !== 'ready' || updates.size || protectedRequests) {
          $event.preventDefault();
          $event.stopImmediatePropagation();
          if (!protectedRequests) submitBlocked = true;
          if (calculation === 'ready' && updates.size) {
              returnFocus = null;
              calculation = 'pending';
          }
      } else {
          submitBlocked = false;
      }">
    <fieldset wire:ignore.self x-bind:disabled="calculation !== 'ready'" class="min-w-0 space-y-4">
        {{ $slot }}
    </fieldset>
    <span x-cloak x-show="calculation === 'pending' && !stalled" role="status" class="text-sm text-text-secondary">
        {{ __('refinement.updating_balance') }}
    </span>
    <span x-cloak x-show="submitBlocked && calculation === 'ready' && !updates.size && !protectedRequests" role="status" class="text-sm text-text-secondary">
        {{ __('payroll.review_before_submit') }}
    </span>
    <span x-cloak x-show="stalled && protectedRequests" role="status" class="text-sm text-text-secondary">
        {{ __('payroll.wait_for_request') }}
    </span>
    <span x-cloak x-show="canRetry" role="alert" class="text-sm text-warning">
        {{ __('payroll.calculation_incomplete') }}
    </span>
    <x-secondary-button type="button" x-cloak x-show="canRetry" x-on:click="retry()" class="min-h-11">
        {{ __('payroll.retry_calculation') }}
    </x-secondary-button>
</form>

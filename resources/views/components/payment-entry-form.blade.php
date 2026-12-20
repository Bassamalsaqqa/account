<form {{ $attributes }} wire:submit="save" novalidate class="space-y-4 rounded-card border border-border bg-surface p-4 sm:p-5"
      x-data="{
          revision: 0, calculation: 'ready', stopListening: null, returnFocus: null,
          init() {
              this.stopListening = $wire.$interceptMessage(({ onSuccess, onFinish }) => {
                  if (this.calculation === 'ready') return;

                  // A debounced edit can carry the same selection and supersede its request.
                  const revision = ++this.revision;
                  this.calculation = 'pending';
                  onSuccess(({ onMorphed }) => onMorphed(() => {
                      if (revision !== this.revision) return;
                      this.calculation = 'ready';
                      $nextTick(() => {
                          if (this.returnFocus && document.activeElement === document.body) {
                              document.getElementById(this.returnFocus)?.focus({ preventScroll: true });
                          }
                      });
                  }));
                  onFinish(() => {
                      if (revision === this.revision && this.calculation === 'pending') this.calculation = 'failed';
                  });
              });
          },
          destroy() { this.stopListening?.(); }
      }"
      x-on:change.capture="if (['employeeId', 'currencyCode', 'paymentMethod'].includes($event.target.getAttribute('wire:model.live'))) {
          returnFocus = document.activeElement === $event.target ? $event.target.id : null;
          revision++;
          calculation = 'pending';
      }"
      x-on:submit.capture="if (calculation !== 'ready') { $event.preventDefault(); $event.stopImmediatePropagation(); }">
    <fieldset wire:ignore.self x-bind:disabled="calculation !== 'ready'" class="min-w-0 space-y-4">
        {{ $slot }}
    </fieldset>
    <span x-cloak x-show="calculation === 'pending'" role="status" class="text-sm text-text-secondary">
        {{ __('refinement.updating_balance') }}
    </span>
    <x-secondary-button x-cloak x-show="calculation === 'failed'" wire:click="$refresh" class="min-h-11">
        {{ __('payroll.retry_calculation') }}
    </x-secondary-button>
</form>

<form {{ $attributes }} wire:submit="save" novalidate class="space-y-4 rounded-card border border-border bg-surface p-4 sm:p-5"
      x-data="{
          revision: 0, calculation: 'ready', stopListening: null,
          init() {
              this.stopListening = $wire.$interceptMessage(({ onSuccess, onFinish }) => {
                  if (this.calculation === 'ready') return;

                  // A debounced edit can carry the same selection and supersede its request.
                  const revision = ++this.revision;
                  this.calculation = 'pending';
                  onSuccess(({ onMorphed }) => onMorphed(() => {
                      if (revision === this.revision) this.calculation = 'ready';
                  }));
                  onFinish(() => {
                      if (revision === this.revision && this.calculation === 'pending') this.calculation = 'failed';
                  });
              });
          },
          destroy() { this.stopListening?.(); }
      }"
      x-on:change.capture="if (['employeeId', 'currencyCode'].includes($event.target.getAttribute('wire:model.live'))) {
          revision++;
          calculation = 'pending';
      }"
      x-on:submit.capture="if (calculation !== 'ready') { $event.preventDefault(); $event.stopImmediatePropagation(); }">
    {{ $slot }}
</form>

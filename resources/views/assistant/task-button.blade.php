<x-secondary-button @click="openTask(task)"
    x-bind:data-record-action="task.kind === 'record' ? task.action : null"
    x-bind:data-assistant-task="task.action"
    x-bind:disabled="!!busy || !!message.trim() || media.loading || media.recording || !!media.file">
    <span x-text="taskLabel(task)"></span>
</x-secondary-button>

@props(['routeName', 'parameters' => [], 'permissions' => ['sales.document.pdf']])
@if(collect($permissions)->every(fn ($permission) => auth()->user()?->can($permission)))
    @php
        $documentParameters = array_merge($parameters, ['locale' => app()->getLocale()]);
    @endphp
    @foreach(['print' => 'financial_documents.preview_print', 'pdf' => 'documents.view_pdf'] as $format => $label)
        <a href="{{ route($routeName, $format === 'print' ? array_merge($documentParameters, ['format' => 'print']) : $documentParameters) }}"
           target="_blank" rel="noopener noreferrer"
           class="touch-action inline-flex min-h-11 lg:min-h-9.5 items-center justify-center gap-1.5 rounded-control border border-border-control bg-surface px-3 text-sm font-semibold text-primary hover:bg-surface-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
            <x-icon :name="$format" class="h-4 w-4" aria-hidden="true" />
            <span>{{ __($label) }}</span>
        </a>
    @endforeach
@endif

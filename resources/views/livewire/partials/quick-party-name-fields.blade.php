@php
    $uiLocale = app()->getLocale() === 'en' ? 'en' : 'ar';
    $primaryLocale = $uiLocale;
    $secondaryLocale = $primaryLocale === 'en' ? 'ar' : 'en';
    $fields = [
        'ar' => [
            'property' => "quick_{$kind}_name_ar",
            'id' => "quick-{$kind}-name-ar",
            'errorId' => "quick-{$kind}-name-ar-error",
            'value' => $nameAr,
            'label' => $primaryLocale === 'ar' ? __('workflow.name') : __("workflow.{$kind}_name_ar"),
            'dir' => 'rtl',
        ],
        'en' => [
            'property' => "quick_{$kind}_name_en",
            'id' => "quick-{$kind}-name-en",
            'errorId' => "quick-{$kind}-name-en-error",
            'value' => $nameEn,
            'label' => $primaryLocale === 'en' ? __('workflow.name') : __("workflow.{$kind}_name_en"),
            'dir' => 'ltr',
        ],
    ];
    $primaryField = $fields[$primaryLocale];
    $secondaryField = $fields[$secondaryLocale];
    $showTranslation = $errors->has($secondaryField['property'])
        || ($secondaryField['value'] !== null && trim((string) $secondaryField['value']) !== '');
    $toggleLabel = $secondaryLocale === 'en' ? __('workflow.add_english_name') : __('workflow.add_arabic_name');
    $disabledExpr = "isSaving || (typeof documentBusy !== 'undefined' && documentBusy) || (typeof saving !== 'undefined' && saving)";
@endphp

@include('livewire.partials.party-name-input', [
    'field' => $primaryField,
    'isFirstInput' => true,
    'maxlength' => 255,
    'disabledExpr' => $disabledExpr,
])

<details id="quick-{{ $kind }}-name-translation" class="entry-options" @if ($showTranslation) open @endif>
    <summary class="min-h-11 py-2.5 cursor-pointer text-sm font-semibold">{{ $toggleLabel }}</summary>
    <div class="pt-3">
        @include('livewire.partials.party-name-input', [
            'field' => $secondaryField,
            'isFirstInput' => false,
            'maxlength' => 255,
            'disabledExpr' => $disabledExpr,
        ])
    </div>
</details>

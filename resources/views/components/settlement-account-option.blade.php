@props(['account'])
@php
    $name = trim(app()->getLocale() === 'ar' ? ($account->name_ar ?: $account->name_en) : ($account->name_en ?: $account->name_ar));
    $currency = $account->currency_code;
    $hasCurrency = $name === $currency || str_ends_with($name, ' '.$currency) || str_ends_with($name, '('.$currency.')');
@endphp
<option value="{{ $account->id }}" {{ $attributes }}>{{ $hasCurrency ? $name : $name.' — '.$currency }}</option>

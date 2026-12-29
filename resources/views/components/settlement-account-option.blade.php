@props(['account'])
@php
    $name = trim(app()->getLocale() === 'ar' ? ($account->name_ar ?: $account->name_en) : ($account->name_en ?: $account->name_ar));
    $currency = $account->currency_code;
@endphp
<option value="{{ $account->id }}">{{ str_ends_with($name, ' '.$currency) ? $name : $name.' — '.$currency }}</option>

@php
    $ar = app()->getLocale() === 'ar';
    $status = session('messaging');
    $title = $ar ? 'ربط واتساب' : 'Link WhatsApp';
@endphp
<x-app-layout>
    <x-slot name="title">{{ $title }}</x-slot>
    <div class="mx-auto w-full max-w-2xl space-y-4 wrap-anywhere">
        <x-page-heading :title="$title">
            <x-slot name="description"><bdi>{{ $company->displayName() }}</bdi> · <bdi>{{ $actor->name }}</bdi></x-slot>
        </x-page-heading>
        <section class="space-y-4 rounded-card bg-surface p-4 sm:p-6"
                 x-data="{ busy: false }" x-on:submit="busy = true" x-bind:aria-busy="busy">
            <p role="status" x-cloak x-show="busy">{{ $ar ? 'لحظة من فضلك…' : 'Working…' }}</p>
            @if (in_array($status, ['linked', 'disconnected', 'alerts_stopped'], true))
                <p role="status" class="font-semibold text-success">{{ match ($status) {
                    'linked' => $ar ? 'تم ربط واتساب بهذا المحل.' : 'WhatsApp linked to this shop.',
                    'alerts_stopped' => $ar ? 'تم إيقاف التنبيهات.' : 'Alerts stopped.',
                    default => $ar ? 'تم فصل واتساب.' : 'WhatsApp disconnected.',
                } }}</p>
            @endif
            @if (! $available)
                <p role="status">{{ $ar ? 'الربط غير متاح حالياً. يمكنك متابعة عملك كالمعتاد.' : 'Linking is unavailable. You can keep working as usual.' }}</p>
            @endif
            @if ($link)
                <p class="font-semibold">
                    {{ $active ? ($ar ? 'مرتبط' : 'Linked') : ($ar ? 'الاتصال متوقف' : 'Connection paused') }}
                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $link->masked }}</bdi>
                </p>
                <p>{{ $ar ? 'قد تبقى الرسائل السابقة على الجهاز بعد الفصل.' : 'Previously delivered messages may stay on the phone after disconnecting.' }}</p>
                <div class="flex flex-wrap gap-3">
                    @if ($link->alerts)
                        <form method="post" action="{{ route('assistant.messaging.alerts.stop') }}">
                            @csrf
                            <input type="hidden" name="company" value="{{ $company->public_id }}">
                            <input type="hidden" name="epoch" value="{{ $link->epoch }}">
                            <x-secondary-button type="submit" x-bind:disabled="busy">{{ $ar ? 'إيقاف التنبيهات' : 'Stop alerts' }}</x-secondary-button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('assistant.messaging.disconnect') }}">
                        @csrf
                        <input type="hidden" name="company" value="{{ $company->public_id }}">
                        <input type="hidden" name="epoch" value="{{ $link->epoch }}">
                        <x-danger-button x-bind:disabled="busy">{{ $ar ? 'فصل واتساب' : 'Disconnect WhatsApp' }}</x-danger-button>
                    </form>
                </div>
            @endif
            @if ($available)
                @if ($pending && $proofSent)
                    <form method="post" action="{{ route('assistant.messaging.confirm') }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="company" value="{{ $company->public_id }}">
                        <p>{{ $ar ? 'تأكد أن حساب واتساب هذا لك' : 'Check this is your WhatsApp account' }}
                            <bdi dir="ltr" class="font-mono tabular-nums">{{ $pending->masked }}</bdi>
                        </p>
                        <div>
                            <x-input-label for="code">{{ $ar ? 'رمز الربط من واتساب' : 'Linking code from WhatsApp' }}</x-input-label>
                            <x-text-input id="code" name="code" dir="ltr" type="text" inputmode="numeric" maxlength="6"
                                autocomplete="one-time-code" required class="mt-1 w-full font-mono tabular-nums"
                                aria-describedby="code-help" aria-invalid="{{ $status === 'invalid' ? 'true' : 'false' }}" autofocus />
                            <div id="code-help">
                                @if ($status === 'invalid')
                                    <x-input-error :messages="[$ar ? 'تأكد من الرمز أو اطلب رمزاً جديداً.' : 'Check the code or request a new one.']" />
                                @else
                                    <p class="mt-1 text-sm text-text-secondary">{{ $ar ? 'لا تشارك الرمز مع أحد.' : 'Never share this code.' }}</p>
                                @endif
                            </div>
                        </div>
                        <label class="flex min-h-12 cursor-pointer items-center gap-3">
                            <x-checkbox name="private_device" value="1" :checked="old('private_device')" />
                            {{ $ar ? 'هذا هاتفي الخاص. أريد عرض التفاصيل واعتماد العمليات عليه.' : 'Only I use this phone. Show details and let me approve transactions on it.' }}
                        </label>
                        <label class="flex min-h-12 cursor-pointer items-center gap-3">
                            <x-checkbox name="alerts" value="1" :checked="old('alerts')" />
                            {{ $ar ? 'أرغب بتنبيهات المخزون على واتساب.' : 'Send me inventory alerts on WhatsApp.' }}
                        </label>
                        <p>{{ $ar ? 'سيحل هذا الربط محل أي ربط سابق لحسابك. قد تبقى الرسائل على الهاتف. أرسل إيقاف في أي وقت.' : 'This replaces your previous link, including other shops. Messages may remain on the phone. Reply STOP at any time.' }}</p>
                        <x-primary-button x-bind:disabled="busy">{{ $ar ? 'ربط بهذا المحل' : 'Link to this shop' }}</x-primary-button>
                    </form>
                @elseif ($pending)
                    <p>{{ $ar ? 'أرسل هذه الرسالة من واتساب خلال خمس دقائق إلى رقم التاجر الصغير' : 'Within five minutes, send this message from WhatsApp to Small Trader at' }}
                        <bdi dir="ltr" class="font-mono tabular-nums">{{ config('assistant_messaging.display_number') }}</bdi>
                    </p>
                    <p class="select-all rounded-control bg-surface-soft p-3"><bdi dir="ltr" class="font-mono tabular-nums">START {{ $token }}</bdi></p>
                    <p>{{ $ar ? 'لا تحوّل الرسالة لأحد. بعد استلام الرمز ارجع إلى هنا.' : 'Do not forward the message. Come back here when you receive your code.' }}</p>
                    <a href="{{ route('assistant.messaging.index') }}" class="app-button inline-flex min-h-12 items-center rounded-control bg-primary px-4 font-semibold text-white hover:bg-primary-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
                        {{ $ar ? 'وصلني الرمز' : 'I have my code' }}
                    </a>
                @else
                    @if ($token || $status === 'invalid')
                        <p role="alert">{{ $ar ? 'انتهى طلب الربط. ابدأ من جديد.' : 'This request ended. Start again.' }}</p>
                    @endif
                    <p>{{ $ar ? 'اربط واتساب بمحل واحد فقط. ستستلم رمزاً للتحقق قبل إتمام الربط.' : 'Link WhatsApp to one shop at a time. You’ll receive a code to verify the link.' }}</p>
                @endif
                <form method="post" action="{{ route('assistant.messaging.start') }}">
                    @csrf
                    <input type="hidden" name="company" value="{{ $company->public_id }}">
                    @if ($link || $pending)
                        <x-secondary-button type="submit" x-bind:disabled="busy">{{ $pending ? ($ar ? 'طلب رمز جديد' : 'Request new code') : ($ar ? 'تجديد الربط أو تغييره' : 'Renew or change link') }}</x-secondary-button>
                    @else
                        <x-primary-button x-bind:disabled="busy">{{ $ar ? 'بدء الربط' : 'Start linking' }}</x-primary-button>
                    @endif
                </form>
                <p class="text-sm text-text-secondary">{{ $ar ? 'للمساعدة تواصل مع' : 'Contact support at' }} <bdi>{{ config('assistant_messaging.support') }}</bdi></p>
            @endif
        </section>
    </div>
</x-app-layout>

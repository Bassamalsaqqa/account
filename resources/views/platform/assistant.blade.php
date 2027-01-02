@extends('layouts.platform')

@section('breadcrumb')
    <span aria-hidden="true">/</span> {{ __('assistant_platform.title') }}
@endsection

@section('content')
<div class="space-y-5 text-base text-text-primary">
    <h1 class="text-2xl font-bold">{{ __('assistant_platform.title') }}</h1>
    @if(config('assistant_platform.enabled') !== true)
        <p class="font-semibold">{{ __('assistant_platform.off') }}</p>
    @endif
    <x-input-error :messages="$errors->all()" />
    <p>{{ __('assistant_platform.units') }}</p>
    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach(['held'=>$pool->held, 'settled'=>$pool->settled, 'free'=>max(0,$pool->ceiling-$pool->held-$pool->settled-$pool->buffer), 'failures'=>$failures, 'uncertain'=>$uncertain, 'verified_at'=>$pool->verified_at ?? '—'] as $key=>$number)
            <div>
                <dt class="text-text-secondary">{{ __('assistant_platform.'.$key) }}</dt>
                <dd class="font-semibold tabular-nums break-all"><bdi dir="ltr">{{ $number }}</bdi></dd>
            </div>
        @endforeach
    </dl>
    <form method="POST" action="{{ route('platform.assistant.update') }}" class="space-y-2">
        @csrf
        <input type="hidden" name="revision" value="{{ $pool->revision }}">
        <input type="hidden" name="operation" value="service">
        <h2 class="text-lg font-bold">{{ __('assistant_platform.service') }}</h2>
        @foreach(['enabled','alerts'] as $key)
            <input type="hidden" name="{{ $key }}" value="0">
            <label class="flex items-center gap-3 min-h-12">
                <input type="checkbox" class="size-5" name="{{ $key }}" value="1" @checked($pool->$key)>
                {{ __('assistant_platform.'.$key) }}
            </label>
        @endforeach
        <x-primary-button>{{ __('assistant_platform.save') }}</x-primary-button>
    </form>
    <section class="space-y-3 border-t border-border-control pt-4">
        <h2 class="text-lg font-bold">{{ __('assistant_platform.funding') }}</h2>
        @if(!config('assistant_platform.source'))
            <p>{{ __('assistant_platform.no_source') }}</p>
        @else
            <form method="POST" action="{{ route('platform.assistant.update') }}" class="grid gap-3 md:grid-cols-3">
                @csrf
                <input type="hidden" name="revision" value="{{ $pool->revision }}">
                <input type="hidden" name="operation" value="funding">
                @foreach(['ceiling','buffer','reference'] as $key)
                    <label>{{ __('assistant_platform.'.$key) }}
                        <x-text-input dir="ltr" class="w-full tabular-nums" name="{{ $key }}" required
                            :inputmode="$key==='reference'?'text':'numeric'"
                            :value="old('operation')==='funding'?old($key):($pool->$key??'')" />
                    </label>
                @endforeach
                <label class="flex items-center gap-3 min-h-12 md:col-span-3">
                    <input type="checkbox" class="size-5 shrink-0" name="verified" value="1" required>
                    {{ __('assistant_platform.verified') }}
                </label>
                <x-primary-button>{{ __('assistant_platform.save') }}</x-primary-button>
            </form>
        @endif
    </section>
    <section class="space-y-3 border-t border-border-control pt-4">
        <h2 class="text-lg font-bold">{{ __('assistant_platform.company') }}</h2>
        <form method="GET" class="flex items-end gap-2">
            <label class="min-w-0">{{ __('assistant_platform.search') }}
                <x-text-input type="search" class="w-full" name="q" maxlength="100" dir="auto" :value="$search" />
            </label>
            <x-primary-button>{{ __('platform.find') }}</x-primary-button>
        </form>
        @forelse($companies as $company)
            @php($restore = old('company') === $company->public_id)
            <details @if($restore) open @endif>
                <summary class="min-h-12 py-3 cursor-pointer font-semibold">
                    <bdi>{{ app()->getLocale()==='en' ? ($company->name_en ?: $company->name_ar) : $company->name_ar }}</bdi>
                    · {{ __('assistant_platform.'.($company->paid?'paid':'none')) }}
                    <bdi dir="ltr" class="text-sm break-all">{{ $company->public_id }}</bdi>
                </summary>
                <p class="tabular-nums">
                    {{ __('assistant_platform.held') }} <bdi dir="ltr">{{ $company->held ?? 0 }}</bdi>
                    · {{ __('assistant_platform.settled') }} <bdi dir="ltr">{{ $company->settled ?? 0 }}</bdi>
                    · {{ __('assistant_platform.free') }} <bdi dir="ltr">{{ max(0,$company->ceiling-$company->held-$company->settled) }}</bdi>
                </p>
                <form method="POST" action="{{ route('platform.assistant.update') }}" class="grid gap-3 md:grid-cols-3">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $pool->revision }}">
                    <input type="hidden" name="operation" value="company">
                    <input type="hidden" name="company" value="{{ $company->public_id }}">
                    <input type="hidden" name="paid" value="0">
                    <label class="flex items-center min-h-12 gap-3 md:col-span-3">
                        <input type="checkbox" class="size-5" name="paid" value="1" @checked($restore?old('paid'):$company->paid)>
                        {{ __('assistant_platform.paid') }}
                    </label>
                    @foreach(['starts_on','ends_on','ceiling'] as $field)
                        <label class="min-w-0">{{ __('assistant_platform.'.$field) }}
                            <x-text-input dir="ltr" class="w-full tabular-nums" name="{{ $field }}" required
                                :type="$field==='ceiling'?'text':'date'" inputmode="numeric"
                                :value="$restore?old($field):$company->$field" />
                        </label>
                    @endforeach
                    <x-primary-button>{{ __('assistant_platform.save') }}</x-primary-button>
                </form>
            </details>
        @empty
            <p>{{ __('assistant_platform.no_results') }}</p>
        @endforelse
        {{ $companies->links() }}
    </section>
    <section class="space-y-3 border-t border-border-control pt-4">
        <h2 class="text-lg font-bold">{{ __('assistant_platform.provider') }}</h2>
        @foreach($choices as $purpose=>$profiles)
            <h3 class="font-semibold">{{ __('assistant_platform.'.$purpose) }}</h3>
            @if(!$profiles)
                <p>{{ __('assistant_platform.empty') }}</p>
            @endif
            @if($profiles || isset($routes[$purpose]))
                <form method="POST" action="{{ route('platform.assistant.update') }}" class="grid items-end gap-3 md:grid-cols-3">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $pool->revision }}">
                    <input type="hidden" name="operation" value="provider">
                    <input type="hidden" name="purpose" value="{{ $purpose }}">
                    @foreach(['primary_profile','fallback_profile'] as $field)
                        <label class="min-w-0">{{ __('assistant_platform.'.$field) }}
                            <select class="w-full min-h-12 rounded-control" name="{{ $field }}">
                                <option value="">{{ __('assistant_platform.none') }}</option>
                                @foreach($profiles as $id=>$profile)
                                    <option dir="ltr" value="{{ $id }}" @selected((old('purpose')===$purpose ? old($field) : ($routes[$purpose]->$field??null))===$id)>
                                        {{ $profile['provider'] }} · {{ $profile['model'] }} · {{ $id }} · {{ date('Y-m-d H:i',$profile['verified_at']) }}
                                    </option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                    <x-primary-button>{{ __('assistant_platform.save') }}</x-primary-button>
                </form>
            @endif
        @endforeach
    </section>
</div>
@endsection

<!DOCTYPE html>
@php
    $locale = $result['status'] === 'success' ? ($result['data']['document_locale'] ?? 'ar') : app()->getLocale();
    $isRtl = $locale === 'ar';
@endphp
<html lang="{{ $locale }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('sales.public_share') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    @vite(['resources/css/app.css'])
</head>
<body class="bg-canvas min-h-screen text-text-primary wrap-anywhere font-sans p-4 sm:p-6 lg:p-10 flex flex-col justify-between">
    <div class="max-w-4xl mx-auto w-full space-y-6">
        @if ($result['status'] === 'password_required')
            <div class="bg-surface rounded-card p-4 sm:p-6 max-w-md mx-auto text-center space-y-4">
                <h1 class="text-xl font-bold text-text-primary">
                    {{ __('sales.password_protected') }}
                </h1>
                <label for="share-password" class="block text-sm text-text-secondary">{{ __('sales.enter_password') }}</label>

                @if (! empty($result['error']))
                    <div role="alert" id="share-password-error" class="p-2.5 rounded-lg bg-danger-bg text-danger text-xs font-bold">
                        {{ __('sales.incorrect_password') }}
                    </div>
                @endif

                <x-native-submit-status />
                <form method="POST" action="{{ url('/share/' . $token) }}" class="space-y-3">
                    @csrf
                    <x-text-input type="password" id="share-password" autocomplete="current-password"
                                  :aria-invalid="! empty($result['error']) ? 'true' : null"
                                  :aria-describedby="! empty($result['error']) ? 'share-password-error' : null"
                                  name="password"
                                  required
                                  autofocus
                                  placeholder="••••••••"
                                  class="w-full text-center tracking-widest" />
                    <button type="submit"
                            class="w-full min-h-11 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors">
                        {{ __('sales.submit_password') }}
                    </button>
                </form>
            </div>

        @elseif ($result['status'] === 'expired')
            <div class="bg-surface rounded-card p-4 sm:p-6 max-w-md mx-auto text-center space-y-3">
                <h1 class="text-xl font-bold text-text-primary">{{ __('sales.link_expired') }}</h1>
            </div>

        @elseif ($result['status'] === 'revoked')
            <div class="bg-surface rounded-card p-4 sm:p-6 max-w-md mx-auto text-center space-y-3">
                <h1 class="text-xl font-bold text-text-primary">{{ __('sales.link_revoked') }}</h1>
            </div>

        @elseif ($result['status'] === 'not_found' || $result['status'] === 'invalid')
            <div class="bg-surface rounded-card p-4 sm:p-6 max-w-md mx-auto text-center space-y-3">
                <h1 class="text-xl font-bold text-text-primary">{{ __('sales.link_invalid_or_revoked') }}</h1>
            </div>

        @elseif ($result['status'] === 'success')
            @php
                $data = $result['data'] ?? [];
                $docType = $data['type'] ?? ($result['type'] ?? 'document');
                $company = $data['company'] ?? [];
                $customer = $data['customer'] ?? [];
                $doc = $data['document'] ?? $data;
                $lines = $data['lines'] ?? [];
            @endphp
            <div class="bg-surface rounded-card p-4 sm:p-6 space-y-6">
                <!-- Top Brand & QR Code -->
                <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-6 pb-6 border-b border-border">
                    <div class="space-y-1">
                        <h1 class="text-2xl font-extrabold text-text-primary">
                            {{ $company['name'] ?? ($company['name_ar'] ?? ($company['name_en'] ?? '')) }}
                        </h1>
                        <p class="text-xs text-text-secondary">
                            {{ $company['phone'] ?? '' }} | {{ $company['email'] ?? '' }}
                        </p>
                    </div>

                    <div class="flex items-center gap-4">
                        @if (! empty($result['qr_code_data_uri']))
                            <img src="{{ $result['qr_code_data_uri'] }}" alt="QR Code" class="w-20 h-20 border border-border rounded-lg p-1 bg-surface" />
                        @endif
                        <div class="text-end">
                            <span class="inline-block px-3 py-1 rounded-full text-xs font-extrabold bg-info-bg text-info">
                                {{ __('sales.'.$docType) }}
                            </span>
                            <div class="font-mono font-bold text-base text-text-primary mt-1" dir="ltr">
                                {{ $doc['number'] ?? ($doc['document_number'] ?? '') }}
                            </div>
                            <div class="text-xs text-text-secondary" dir="ltr">
                                {{ $doc['issue_date'] ?? ($doc['date'] ?? '') }}
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Customer Details -->
                <div class="bg-surface-soft rounded-xl p-4 border border-border/80 text-xs">
                    <div class="font-bold text-text-primary text-sm mb-1">
                        {{ $customer['name'] ?? ($customer['name_ar'] ?? ($customer['name_en'] ?? __('sales.customer'))) }}
                    </div>
                    @if (! empty($customer['business_name']))
                        <div class="text-text-secondary">{{ $customer['business_name'] }}</div>
                    @endif
                    <div class="text-text-secondary mt-1" dir="ltr">
                        {{ $customer['phone'] ?? '' }} {{ !empty($customer['email']) ? '| ' . $customer['email'] : '' }}
                    </div>
                </div>

                @if ($docType === 'customer_statement')
                    @foreach ($data['statement']['currencies'] as $currency => $group)
                        <h2 class="font-bold">{{ $currency }}</h2>
                        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('sales.public_share') }}"><table class="w-full text-sm text-start tabular-nums"><thead><tr><th>{{ __('sales.date') }}</th><th>{{ __('sales.number') }}</th><th>{{ __('sales.debit') }}</th><th>{{ __('sales.credit') }}</th><th>{{ __('sales.running_balance') }}</th></tr></thead><tbody>
                        @foreach ($group['entries'] as $entry)<tr class="border-b border-border"><td class="p-2 whitespace-nowrap" dir="ltr">{{ $entry['date'] }}</td><td class="p-2 whitespace-nowrap" dir="ltr">{{ $entry['number'] }}</td><td class="p-2 whitespace-nowrap" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($entry['debit']) }}</td><td class="p-2 whitespace-nowrap" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($entry['credit']) }}</td><td class="p-2 whitespace-nowrap" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($entry['balance']) }}</td></tr>@endforeach
                        </tbody></table></div>
                        <p>{{ __('sales.closing_balance') }}: <span class="inline-block max-w-full overflow-x-auto whitespace-nowrap align-bottom tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($group['closing_balance']) }} {{ $currency }}</span></p>
                    @endforeach
                @else
                <!-- Lines Table -->
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('sales.public_share') }}">
                    <table class="w-full text-start text-sm tabular-nums border-collapse">
                        <thead>
                            <tr class="border-b border-border bg-surface-soft text-text-secondary font-bold text-xs uppercase">
                                <th class="py-2.5 px-3 text-start">#</th>
                                <th class="py-2.5 px-3 text-start">{{ __('sales.product') }}</th>
                                <th class="py-2.5 px-3 text-start">{{ __('sales.quantity') }}</th>
                                <th class="py-2.5 px-3 text-start">{{ __('sales.unit_price') }}</th>
                                <th class="py-2.5 px-3 text-start">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($doc['discount_total'] ?? null) ? __('documents.discount_share') : __('sales.discount') }}</th>
                                <th class="py-2.5 px-3 text-start">{{ __('sales.tax') }}</th>
                                <th class="py-2.5 px-3 text-end">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($doc['discount_total'] ?? null) ? __('documents.after_discount') : __('sales.total') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($lines as $idx => $line)
                                <tr>
                                    <td class="py-2.5 px-3 text-text-secondary">{{ $idx + 1 }}</td>
                                    <td class="py-2.5 px-3 min-w-36 font-bold text-text-primary">
                                        @if(isset($line['image']))
                                            <img src="{{ $line['image'] }}" alt="" class="h-16 w-16 object-contain" />
                                        @endif
                                        {{ $line['item_description'] }}
                                    </td>
                                    <td class="py-2.5 px-3 whitespace-nowrap font-mono" dir="ltr">
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['quantity']) }}
                                    </td>
                                    <td class="py-2.5 px-3 whitespace-nowrap font-mono" dir="ltr">
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['unit_price']) }}
                                    </td>
                                    <td class="py-2.5 px-3 whitespace-nowrap font-mono text-text-primary" dir="ltr">
                                        @php
                                            $disc = $line['discount'] ?? ($line['discount_amount'] ?? '0');
                                        @endphp
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($disc) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($disc) : '—' }}
                                    </td>
                                    <td class="py-2.5 px-3 whitespace-nowrap font-mono" dir="ltr">
                                        @php
                                            $tax = $line['tax'] ?? ($line['tax_amount'] ?? '0');
                                        @endphp
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($tax) ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($tax) : '—' }}
                                    </td>
                                    <td class="py-2.5 px-3 whitespace-nowrap font-mono font-bold text-end" dir="ltr">
                                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['total'] ?? ($line['line_total'] ?? '0')) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <!-- Totals Section -->
                <div class="flex justify-end pt-4 border-t border-border">
                    <div class="w-full sm:w-64 space-y-2 text-xs">
                        <div class="flex flex-wrap gap-x-2 justify-between py-1 border-b border-slate-100">
                            <span class="text-text-secondary">{{ __('sales.subtotal') }}:</span>
                            <span class="max-w-full overflow-x-auto whitespace-nowrap font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($doc['subtotal']) }} {{ $doc['currency_code'] }}</span>
                        </div>
                        <div class="flex flex-wrap gap-x-2 justify-between py-1 border-b border-slate-100">
                            <span class="text-text-secondary">{{ __('sales.discount') }}:</span>
                            <span class="max-w-full overflow-x-auto whitespace-nowrap font-mono text-text-primary font-bold" dir="ltr">-{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($doc['discount_total']) }} {{ $doc['currency_code'] }}</span>
                        </div>
                        <div class="flex flex-wrap gap-x-2 justify-between py-1 border-b border-slate-100">
                            <span class="text-text-secondary">{{ __('sales.tax') }}:</span>
                            <span class="max-w-full overflow-x-auto whitespace-nowrap font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($doc['tax_total']) }} {{ $doc['currency_code'] }}</span>
                        </div>
                        <div class="flex flex-wrap gap-x-2 justify-between py-2 border-t border-border text-base font-extrabold text-text-primary">
                            <span>{{ __('sales.grand_total') }}:</span>
                            <span class="max-w-full overflow-x-auto whitespace-nowrap font-mono text-info" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($doc['grand_total']) }} {{ $doc['currency_code'] }}</span>
                        </div>
                    </div>
                </div>

                @endif

                @if (! empty($doc['terms']) || ! empty($doc['notes']))
                    <div class="p-4 bg-surface-soft rounded-xl border border-border text-xs space-y-2">
                        @if (! empty($doc['terms']))
                            <div>
                                <span class="font-bold text-text-primary block">{{ __('sales.terms') }}:</span>
                                <p class="text-text-secondary whitespace-pre-line">{{ $doc['terms'] }}</p>
                            </div>
                        @endif
                        @if (! empty($doc['notes']))
                            <div>
                                <span class="font-bold text-text-primary block">{{ __('sales.notes') }}:</span>
                                <p class="text-text-secondary whitespace-pre-line">{{ $doc['notes'] }}</p>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @endif
    </div>

    <!-- Public Footer -->
    <div class="text-center text-xs text-text-secondary mt-8">
        {{ __('app.app_name') }} &copy; {{ date('Y') }}
    </div>
</body>
</html>

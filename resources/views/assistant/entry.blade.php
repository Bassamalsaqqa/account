@php
    $workspace['locale'] = app()->getLocale();
    $company = app(\App\Support\Tenancy\CompanyContext::class)->company();
    $workspace['timezone'] = $company->timezone;
    $workspace['recordLocales'] = $workspace['records'] && $workspace['enabled'] && $company->isLanguageEnabled('en') ? ['ar', 'en'] : ['ar'];
    if (($workspace['statements'] ?? false) && auth()->user()->can(
        app(\App\Services\Sales\FinancialSharePolicy::class)->permissions(\App\Models\PublicShare::SUBJECT_CUSTOMER_STATEMENT)
    )) {
        if (\App\Application\AI\Insights\StatementSharing::enabled()) {
            $workspace['sharing'] = true;
        }
        $workspace['statementReview'] = route('customers.statement', 'RECORD_ID', false);
    }
    $workspace['recordRoutes'] = [
        'customer.edit' => route('customers.show', 'RECORD_ID', false),
        'vendor.edit' => route('vendors.show', 'RECORD_ID', false),
        'quotation.convert' => route('invoices.show', 'RECORD_ID', false),
        'customer.create' => route('customers.show', 'RECORD_ID', false),
        'vendor.create' => route('vendors.show', 'RECORD_ID', false),
        'product.create' => route('products.show', 'RECORD_ID', false),
        'product.edit' => route('products.show', 'RECORD_ID', false),
        'quotation.draft' => route('quotations.show', 'RECORD_ID', false),
        'quotation.edit' => route('quotations.show', 'RECORD_ID', false),
        'purchase.draft' => route('purchases.show', 'RECORD_ID', false),
        'purchase.receive_unpaid' => route('purchases.show', 'RECORD_ID', false),
        'purchase.edit' => route('purchases.show', 'RECORD_ID', false),
        'sale.draft' => route('invoices.show', 'RECORD_ID', false),
        'sale.post_credit' => route('invoices.show', 'RECORD_ID', false),
        'sale.edit' => route('invoices.show', 'RECORD_ID', false),
    ];
    $workspace['labels'] = __('assistant_workspace.dynamic');
    $stock = __('assistant_workspace.records');
    $workspace['labels']['stockFields'] = [
        'product' => $stock['sku'], 'unit' => $stock['unit_code'], 'warehouse' => $stock['warehouse_code'],
        ...array_intersect_key($stock, array_flip(['source', 'destination', 'source_after', 'destination_after', 'warehouse_after'])),
    ];
    $workspace['labels']['recordValues'] = array_intersect_key(__('assistant_workspace.records'), array_flip([
        'issue_date', 'purchase_date', 'unit_cost', 'before', 'after', 'yes', 'no', 'en', 'ar', 'automatic', 'none', 'catalogue', 'manual', 'quotation', 'inclusive', 'exclusive',
    ]));
    $workspace['labels']['state'] += array_intersect_key(__('assistant_workspace.records'), array_flip([
        'recordPending', 'recordAbsent', 'recordStale', 'recordUnreadable', 'recordSaved', 'recordCancelled', 'recordRejected',
        'recordPaused', 'recordInterrupted',
    ]));
    $shop = $company->displayName();
@endphp
<div class="aw-root" x-data="assistantWorkspace(@js($workspace))"
     @ai-open-assistant.window="launch($event.target)" @pagehide.window="invalidate()"
     @offline.window="if (statementMetrics.length || phase === 'statement') resetStatements()"
     @pageshow.window="if ($event.persisted && open) start()"
     @visibilitychange.document="if (document.hidden && (media.recording || media.loading)) media.clear()">
    @if ($workspace['full'])
        <div class="aw-page">
            <header class="aw-page-heading">
                <h1>{{ __('assistant_workspace.title') }}</h1>
                <a class="aw-link" href="{{ route('dashboard') }}" @click="goBack($event)">
                    <x-icon name="arrow-right" class="aw-back" aria-hidden="true" />
                    {{ __('assistant_workspace.back') }}
                </a>
            </header>
            <noscript>{{ __('assistant_workspace.script') }}</noscript>
            @include('assistant.conversation')
        </div>
    @else
        <template x-if="open">
            <x-dialog-shell :title="__('assistant_workspace.title')" title-id="aw-title" max-width="aw-dialog"
                            padding="aw-dialog-padding" data-aw-dialog x-on:close.stop="close()">
                @include('assistant.conversation')
            </x-dialog-shell>
        </template>
    @endif
</div>

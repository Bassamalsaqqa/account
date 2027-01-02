@php($r = __('assistant_workspace.records'))
@php($p = $r['payroll'])
<template x-if="inRecords && busy !== 'capabilities'">
    <section class="aw-history aw-records" :aria-busy="!!busy">
        <h2 x-ref="recordTitle" tabindex="-1" x-text="labels.records[recordAction || recordCard?.action] || stockLabel(phase) || labels.state[phase]"></h2>
        <p role="status" aria-live="polite" aria-atomic="true" x-text="receiptHasEffect ? stockLabel('recordSaved') : ''"></p>
        @if ($workspace['records'] ?? false)
        <template x-if="phase === 'recordEdit'">
            @include('assistant.record-form')
        </template>
        <template x-for="review in (phase === 'recordReview' ? [recordCard] : [])" :key="review.review_ref">
            <div class="aw-record-details">
                <p><bdi x-text="review.company.label"></bdi> · <span x-show="review.payroll_reversal_version">{{ $p['operator'] }}</span> <bdi x-text="review.actor.label"></bdi></p>
                <p>{{ __('assistant_workspace.expires') }} <time :datetime="review.expires_at"><bdi x-text="shopTime(review.expires_at)"></bdi></time></p>
                @if (($workspace['payroll'] ?? false) || ($workspace['payrollReversals'] ?? false))
                @include('assistant.payroll-review')
                @endif
                @if (($workspace['inventory'] ?? false) || ($workspace['corrections'] ?? false) || ($workspace['stockOpenings'] ?? false))
                <template x-if="review.inventory_version || review.correction_version || review.stock_opening_version">
                    <div>
                        <div class="aw-between"><span x-show="review.inventory_version">{{ $r['movement_date'] }}</span>
                            <span x-show="review.stock_opening_version">{{ $r['stock_opening_date'] }}</span>
                            <span x-show="review.correction_version">{{ $r['correction_date'] }}</span> <bdi dir="ltr" class="tabular-nums" x-text="review.terms.movement_date"></bdi></div>
                        <template x-for="key in (review.correction_version || review.stock_opening_version ? ['product', 'unit', 'warehouse'] : ['product', 'unit', 'source', 'destination'])" :key="key">
                            <div>
                                <div class="aw-between">
                                    <span><span x-text="labels.stockFields[key]"></span>
                                        <bdi x-text="review.terms.form[key === 'unit' ? 'unit_code' : key]"></bdi>
                                    </span>
                                    <strong><bdi x-text="review.terms[key].label"></bdi></strong>
                                </div>
                                <template x-if="review.terms[key + '_after']">
                                    <div class="aw-between">
                                        <span x-show="review.stock_opening_version">{{ $r['stock_opening_warehouse'] }}</span>
                                        <span x-show="!review.stock_opening_version" x-text="labels.stockFields[key + '_after']"></span>
                                        <span><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(review.terms[key + '_after'])"></bdi>
                                            <bdi x-text="review.terms.base_unit.label"></bdi></span>
                                    </div>
                                </template>
                            </div>
                        </template>
                        @foreach (['quantity', 'conversion_to_base', 'quantity_base'] as $key)
                            <div class="aw-between">
                                @if ($key === 'quantity_base')
                                    <span x-show="review.inventory_version">{{ $r[$key] }}</span>
                                    <span x-show="review.stock_opening_version">{{ $r['stock_opening_base'] }}</span>
                                    <span x-show="review.correction_version">{{ $r['correction_base'] }}</span>
                                @else
                                    {{ $r[$key] }}
                                @endif
                                <span><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(review.terms.{{ $key === 'quantity' ? 'form.quantity' : $key }})"></bdi>
                                    <bdi x-text="review.terms.{{ $key === 'quantity' ? 'unit' : 'base_unit' }}.label"></bdi></span>
                            </div>
                        @endforeach
                        <div class="aw-between">{{ $r['lot_number'] }} <bdi x-text="review.terms.lot?.number ?? labels.recordValues.none"></bdi></div>
                        <div class="aw-between" x-show="review.terms.lot">{{ $r['lot_expiry'] }}
                            <bdi dir="ltr" class="tabular-nums" x-text="review.terms.lot?.expiry_date"></bdi>
                        </div>
                        <template x-if="(review.correction_version || review.stock_opening_version) && review.terms.lot">
                            <div class="aw-between">
                                <span x-show="review.terms.lot.id">{{ $r['existing_lot_after'] }}</span>
                                <span x-show="review.stock_opening_version">{{ $r['stock_opening_lot'] }}</span>
                                <span x-show="!review.stock_opening_version && !review.terms.lot.id">{{ $r['new_lot_after'] }}</span>
                                <span><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(review.terms.lot_after)"></bdi>
                                    <bdi x-text="review.terms.base_unit.label"></bdi></span>
                            </div>
                        </template>
                        <template x-if="review.stock_opening_version || review.action === 'stock.increase_priced'">
                            <div class="aw-between">{{ $r['base_cost'] }}
                                <bdi dir="ltr" class="tabular-nums" x-text="review.terms.form.unit_cost_base"></bdi>
                            </div>
                        </template>
                        <div class="aw-between">
                            <span x-show="review.inventory_version">{{ $r['reason'] }}</span>
                            <span x-show="review.stock_opening_version">{{ $r['stock_opening_reason'] }}</span>
                            <span x-show="review.correction_version">{{ $r['correction_reason'] }}</span>
                            <bdi x-text="review.terms.form.reason"></bdi>
                        </div>
                        <p x-show="review.inventory_version">{{ $r['transfer_effect'] }}</p>
                        <template x-if="review.stock_opening_version">
                            <div>
                                <p x-show="!stockOpeningPosts(review.terms)">{{ $r['stock_opening_zero'] }}</p>
                                <p x-show="stockOpeningPosts(review.terms)">{{ $r['stock_opening_effect'] }}</p>
                            </div>
                        </template>
                        <p x-show="review.correction_version">{{ $r['correction_effect'] }}</p>
                    </div>
                </template>
                @endif
                @if (($workspace['returns'] ?? false))
                <template x-if="review.return_version">
                    <div>
                        <template x-if="isPurchaseReturn(review.action)">
                            <div>
                                <div class="aw-between">{{ $r['purchase_number'] }} <bdi dir="ltr" x-text="review.terms.purchase.number"></bdi></div>
                                <div class="aw-between">{{ $r['purchase_date'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.purchase.date"></bdi></div>
                                <div class="aw-between">{{ __('assistant_workspace.supplier') }} <bdi x-text="review.terms.vendor.label"></bdi></div>
                            </div>
                        </template>
                        <template x-if="!isPurchaseReturn(review.action)">
                            <div>
                                <div class="aw-between">{{ $r['invoice_number'] }} <bdi dir="ltr" x-text="review.terms.invoice.number"></bdi></div>
                                <div class="aw-between">{{ $r['issue_date'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.invoice.date"></bdi></div>
                                <div class="aw-between">{{ $r['quote_customer'] }} <bdi x-text="review.terms.customer.label"></bdi></div>
                            </div>
                        </template>
                        <div class="aw-between">{{ $r['return_date'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.return_date"></bdi></div>
                        <div class="aw-between">{{ $r['sku'] }} <bdi x-text="review.terms.form.sku"></bdi></div>
                        <div class="aw-between">{{ $r['product'] }} <bdi x-text="review.terms.product.label"></bdi></div>
                        <div class="aw-between">{{ $r['return_reason'] }} <bdi x-text="review.terms.form.reason"></bdi></div>
                        <div class="aw-between">
                            <span x-show="isPurchaseReturn(review.action)">{{ $r['purchased'] }}</span>
                            <span x-show="!isPurchaseReturn(review.action)">{{ $r['sold'] }}</span>
                            <span><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(isPurchaseReturn(review.action) ? review.terms.purchased : review.terms.sold)"></bdi>
                                <bdi x-text="review.terms.unit_label"></bdi></span>
                        </div>
                        @foreach (['returned', 'return_quantity', 'remaining'] as $key)
                            <div class="aw-between">{{ $r[$key] }}
                                <span><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(review.terms.{{ $key === 'return_quantity' ? 'form.quantity' : $key }})"></bdi>
                                    <bdi x-text="review.terms.unit_label"></bdi></span>
                            </div>
                        @endforeach
                        <div class="aw-between">
                            <span x-show="isPurchaseReturn(review.action)">{{ $r['purchase_return_warehouse'] }}</span>
                            <span x-show="!isPurchaseReturn(review.action)">{{ $r['return_warehouse'] }}</span>
                            <strong><bdi x-text="review.terms.warehouse.label"></bdi></strong></div>
                        <div class="aw-between">
                            <span x-show="isPurchaseReturn(review.action)">{{ $r['purchase_return_base'] }}</span>
                            <span x-show="!isPurchaseReturn(review.action)">{{ $r['return_base'] }}</span>
                            <bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(review.terms.quantity_base)"></bdi></div>
                        @foreach (['subtotal', 'discount', 'tax', 'total', 'outstanding_before', 'outstanding_after'] as $key)
                            <div class="aw-between">
                                @if (in_array($key, ['outstanding_before', 'outstanding_after'], true))
                                    <span x-show="isPurchaseReturn(review.action)">{{ $r['purchase_'.$key] }}</span>
                                    <span x-show="!isPurchaseReturn(review.action)">{{ $r[$key] }}</span>
                                @else
                                    {{ $r[$key === 'tax' ? 'tax_amount' : $key] }}
                                @endif
                                <bdi dir="ltr" class="tabular-nums" x-text="review.terms.{{ $key }} + ' ILS'"></bdi>
                            </div>
                        @endforeach
                        <p x-show="isPurchaseReturn(review.action)"><strong>{{ $r['purchase_return_effect'] }}</strong></p>
                        <p x-show="!isPurchaseReturn(review.action)"><strong>{{ $r['return_effect'] }}</strong></p>
                    </div>
                </template>
                @endif
                @if (($workspace['openings'] ?? false))
                <template x-if="review.opening_version">
                    <div>
                        <div class="aw-between">{{ $r['resolved'] }} <strong><bdi class="break-all" x-text="review.terms.party.label"></bdi></strong></div>
                        <div class="aw-between">{{ $r['party_code'] }} <bdi class="break-all tabular-nums" x-text="review.terms.party.code"></bdi></div>
                        <div class="aw-between">
                            <strong x-text="labels.openingDirection[review.action]"></strong>
                            <strong><bdi dir="ltr" class="tabular-nums" x-text="review.terms.form.amount + ' ILS'"></bdi></strong>
                        </div>
                        @foreach (['opening_date', 'due_date', 'original_reference'] as $key)
                            <div class="aw-between">{{ $r[$key] }}
                                <bdi dir="{{ $key === 'original_reference' ? 'auto' : 'ltr' }}" class="tabular-nums break-all whitespace-pre-wrap"
                                    x-text="review.terms.form.{{ $key }} ?? @js($r['none'])"></bdi>
                            </div>
                        @endforeach
                        <p>{{ $r['opening_effect'] }}</p>
                    </div>
                </template>
                @endif
                <template x-if="(review.terms.party && !review.opening_version) || review.catalog_version">
                    <div>
                        <div class="aw-between">{{ $r['resolved'] }} <strong><bdi x-text="(review.terms.party ?? review.terms.product).label"></bdi></strong></div>
                        <p x-show="review.terms.party">{{ $r['contact_effect'] }}</p>
                        <p x-show="review.terms.product">{{ $r['product_effect'] }}</p>
                        @foreach (['name_ar', 'name_en', 'phone', 'preferred_locale', 'sale_price'] as $key)
                            <div x-show="'{{ $key }}' in review.terms.before">
                                <strong>{{ $r[$key] }}</strong>
                                @foreach (['before', 'after'] as $when)
                                    <div class="aw-between">
                                        <span>{{ $r[$when] }}</span>
                                        @if ($key === 'preferred_locale')
                                            <bdi x-text="labels.recordValues[review.terms.{{ $when }}.preferred_locale] ?? labels.recordValues.none"></bdi>
                                        @else
                                            <bdi dir="{{ in_array($key, ['phone', 'sale_price'], true) ? 'ltr' : 'auto' }}" x-text="review.terms.{{ $when }}.{{ $key }} ?? labels.recordValues.none"></bdi>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                </template>
                @if (($workspace['quotes'] ?? false))
                <template x-if="review.quote_version">
                    <div>
                        <div class="aw-between">{{ $r['quotation_number'] }} <bdi dir="ltr" x-text="review.terms.form.quotation_number"></bdi></div>
                        <div class="aw-between">{{ $r['quote_customer'] }} <bdi x-text="review.terms.customer.label"></bdi></div>
                        @foreach (['issue_date', 'expiry_date'] as $key)
                            <div class="aw-between">{{ $r[$key] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.source.{{ $key }} ?? labels.recordValues.none"></bdi></div>
                        @endforeach
                        <div class="aw-between">{{ $r['total'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.total + ' ILS'"></bdi></div>
                        @foreach (['before', 'after'] as $when)
                            <div class="aw-between">{{ $r[$when] }} <strong x-text="labels.recordStatus[review.terms.{{ $when }}_status]"></strong></div>
                        @endforeach
                    </div>
                </template>
                @endif
                <template x-if="!review.receiving_version && !review.posting_version && !review.return_version && !review.opening_version && !review.inventory_version && !review.correction_version && !review.stock_opening_version && !review.terms.lines && !review.quote_version && !review.payroll_version && !review.payroll_reversal_version && !review.staff_version">
                    <div>
                        @foreach (['name_ar', 'name_en', 'code', 'phone', 'sku', 'barcode', 'unit_code', 'sale_price', 'currency'] as $key)
                            <template x-if="review.terms.{{ $key }} != null">
                                <div class="aw-between">
                                    <span>{{ $r[$key] }}</span>
                                    <bdi dir="{{ str_starts_with($key, 'name_') ? 'auto' : 'ltr' }}" x-text="review.terms.{{ $key }}"></bdi>
                                </div>
                            </template>
                        @endforeach
                        <template x-if="review.terms.unit">
                            <div>
                                <div class="aw-between">{{ $r['unit'] }} <bdi x-text="review.terms.unit.label"></bdi></div>
                                <div class="aw-between">{{ $r['track_expiry'] }}
                                    <bdi x-text="review.terms.track_expiry ? labels.recordValues.yes : labels.recordValues.no"></bdi>
                                </div>
                                <p>{{ $r['empty'] }}</p>
                            </div>
                        </template>
                        <template x-if="review.terms.preferred_locale">
                            <div class="aw-between">{{ $r['preferred_locale'] }} <bdi x-text="labels.recordValues[review.terms.preferred_locale]"></bdi></div>
                        </template>
                    </div>
                </template>
                @if (($workspace['staff'] ?? false))
                <template x-if="review.staff_version">
                    <div>
                        <div class="aw-between">{{ $r['staff_code'] }}
                            <bdi dir="ltr" class="tabular-nums whitespace-pre-wrap break-all" x-text="review.terms.code"></bdi>
                        </div>
                        @foreach (['name', 'phone', 'job_title', 'hire_date'] as $key)
                            <strong>{{ $r[$key] }}</strong>
                            @foreach (['before', 'after'] as $when)
                                <div class="aw-between" x-show="review.terms.{{ $when }}">
                                    <span>{{ $r[$when] }}</span>
                                    <bdi dir="{{ in_array($key, ['phone', 'hire_date'], true) ? 'ltr' : 'auto' }}"
                                         class="tabular-nums whitespace-pre-wrap break-words" x-text="review.terms.{{ $when }}?.{{ $key }} ?? labels.recordValues.none"></bdi>
                                </div>
                            @endforeach
                        @endforeach
                        <p>{{ $r['staff_effect'] }}</p>
                    </div>
                </template>
                @endif
                @if (($workspace['directories'] ?? false))
                <template x-if="review.directory_version">
                    <div>
                        @foreach (['name_ar', 'name_en'] as $key)
                            <strong>{{ $r[$key] }}</strong>
                            <div class="aw-between" x-show="review.terms.before">
                                <span>{{ $r['before'] }}</span>
                                <bdi x-text="review.terms.before?.{{ $key }} ?? labels.recordValues.none"></bdi>
                            </div>
                            <div class="aw-between">
                                <span x-show="review.terms.before">{{ $r['after'] }}</span>
                                <bdi x-text="review.terms.after.{{ $key }} ?? labels.recordValues.none"></bdi>
                            </div>
                        @endforeach
                        <template x-if="review.action.startsWith('unit.')">
                            <div>
                                <div class="aw-between">{{ $r['allows_fraction'] }}
                                    <bdi x-text="review.terms.after.allows_fraction ? labels.recordValues.yes : labels.recordValues.no"></bdi>
                                </div>
                                <div class="aw-between">{{ $r['decimal_places'] }}
                                    <bdi dir="ltr" class="tabular-nums" x-text="review.terms.after.decimal_places"></bdi>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
                @endif
                @if (($workspace['drafts'] ?? false) || ($workspace['amendments'] ?? false))
                <template x-if="isDraftEdit()">
                    <div>
                        <div class="aw-between">{{ $r['source_draft'] }}
                            <bdi dir="ltr" x-text="review.terms.source.number ?? review.terms.source.id"></bdi>
                        </div>
                        <p x-show="review.draft_version">{{ $r['draft_effect'] }}</p>
                    </div>
                </template>
                @endif
                <template x-for="(snapshot, side) in (review.receiving_version || review.posting_version ? [review.terms.invoice] : isDraftEdit() ? [review.terms.before, review.terms.after] : review.terms.lines ? [review.terms] : [])" :key="side">
                    <div>
                        <h3 x-show="isDraftEdit()" x-text="side === 0 ? labels.recordValues.before : labels.recordValues.after"></h3>
                        <template x-if="snapshot.source">
                            <div>
                                <div class="aw-between">{{ $r['quotation_number'] }} <bdi dir="ltr" x-text="snapshot.form.quotation_number"></bdi></div>
                                <div class="aw-between">{{ $r['source_date'] }} <bdi dir="ltr" x-text="snapshot.source.issue_date"></bdi></div>
                                <div class="aw-between">{{ $r['expiry_date'] }} <bdi dir="ltr" x-text="snapshot.source.expiry_date ?? labels.recordValues.none"></bdi></div>
                                <div class="aw-between">{{ $r['due_date'] }} <bdi dir="ltr" x-text="snapshot.due_date"></bdi></div>
                            </div>
                        </template>
                        @foreach (['customer', 'vendor', 'warehouse'] as $key)
                            <template x-if="snapshot.{{ $key }}">
                                <div class="aw-between">
                                    <span>{{ $r[$key] }} <bdi x-text="snapshot.form.{{ $key }} ?? (snapshot.source && '{{ $key }}' === 'customer' ? '' : labels.recordValues.automatic)"></bdi></span>
                                    <span>{{ $r['resolved'] }} <strong><bdi x-text="snapshot.{{ $key }}.label"></bdi>@if ($key === 'customer')<bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="review.action.startsWith('sale.') ? snapshot.customer.id : ''"></bdi>@endif</strong></span>
                                </div>
                            </template>
                        @endforeach
                        <div class="aw-between">{{ $r['document_locale'] }} <bdi x-text="labels.recordValues[snapshot.document_locale ?? snapshot.form.document_locale]"></bdi></div>
                        <template x-if="isPurchase()">
                            <div class="aw-between">{{ $r['vendor_invoice_number'] }} <bdi dir="ltr" class="tabular-nums" x-text="snapshot.form.vendor_invoice_number"></bdi></div>
                        </template>
                        <div class="aw-between">
                            <span x-text="labels.recordValues[isPurchase() ? 'purchase_date' : 'issue_date']"></span>
                            <bdi dir="ltr" class="tabular-nums" x-text="snapshot.purchase_date ?? snapshot.issue_date"></bdi>
                        </div>
                        @foreach (['expiry_date', 'due_date'] as $key)
                            <template x-if="'{{ $key }}' in snapshot.form">
                                <div class="aw-between">{{ $r[$key] }} <bdi dir="ltr" class="tabular-nums" x-text="snapshot.form.{{ $key }} ?? labels.recordValues.none"></bdi></div>
                            </template>
                        @endforeach
                        <ol class="aw-items">
                            <template x-for="(line, i) in snapshot.lines" :key="i">
                                <li>
                                    <div class="aw-between">
                                        <span>{{ $r['product'] }} <bdi x-text="snapshot.form.lines?.[i].product ?? ''"></bdi></span>
                                        <span>{{ $r['resolved'] }} <strong><bdi x-text="line.product.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="review.action.startsWith('sale.') ? line.product.id : ''"></bdi></strong></span>
                                    </div>
                                    <div class="aw-between">
                                        <span>{{ $r['unit'] }} <bdi x-text="snapshot.form.lines?.[i].unit_code ?? (snapshot.source ? '' : labels.recordValues.automatic)"></bdi></span>
                                        <bdi x-text="line.unit.label"></bdi>
                                    </div>
                                    <div class="aw-between">
                                        <span x-text="labels.recordValues[isPurchase() ? 'unit_cost' : line.basis]"></span>
                                        <bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(line.quantity) + ' × ' + (line.unit_cost ?? line.unit_price) + ' ILS'"></bdi>
                                    </div>
                                    <template x-if="review.receiving_version || review.posting_version">
                                        <div class="aw-between">
                                            <span>
                                                <span x-show="review.posting_version">{{ $r['credit_stock'] }}</span>
                                                <span x-show="review.receiving_version">{{ $r['receive_stock'] }}</span>
                                                <bdi x-text="snapshot.warehouse.label"></bdi>
                                            </span>
                                            <strong><bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(line.quantity)"></bdi>
                                                <bdi x-text="line.unit.label"></bdi></strong>
                                        </div>
                                    </template>
                                    <p x-show="line.unit_cost === '0.00'">{{ $r['zero_cost'] }}</p>
                                    <p x-show="line.unit_price === '0.00'">{{ $r['free'] }}</p>
                                    <div class="aw-between">
                                        <span>{{ $r['tax_amount'] }}
                                            <template x-if="line.tax">
                                                <span>
                                                    <bdi x-text="line.tax.code"></bdi>
                                                    <bdi dir="ltr" class="tabular-nums" x-text="quantityLabel(line.tax.rate) + '%'"></bdi>
                                                    <span x-text="labels.recordValues[line.tax.calculation]"></span>
                                                </span>
                                            </template>
                                            <span x-show="!line.tax">{{ $r['none'] }}</span>
                                        </span>
                                        <bdi dir="ltr" class="tabular-nums" x-text="line.tax_amount + ' ILS'"></bdi>
                                    </div>
                                    <div class="aw-between">{{ $r['total'] }} <bdi dir="ltr" class="tabular-nums" x-text="line.total + ' ILS'"></bdi></div>
                                </li>
                            </template>
                        </ol>
                        @foreach (['subtotal', 'tax_amount', 'total'] as $key)
                            <div class="aw-between">{{ $r[$key] }} <bdi dir="ltr" class="tabular-nums" x-text="snapshot.{{ $key }} + ' ILS'"></bdi></div>
                        @endforeach
                        <p x-show="!review.receiving_version && !review.posting_version && !isDraftEdit() && !isPurchase()">{{ $r['draft'] }}
                            <span x-show="review.action === 'quotation.draft'">{{ $r['quote'] }}</span>
                            <span x-show="snapshot.source">{{ $r['convert_effect'] }}</span>
                            <span x-show="review.action === 'sale.draft'">{{ $r['sale'] }}</span>
                        </p>
                    </div>
                </template>
                @if (($workspace['receiving'] ?? false))
                <template x-if="review.receiving_version">
                    <div>
                        <div class="aw-between">
                            <strong>{{ $r['receive_due'] }} <bdi x-text="review.terms.invoice.vendor.label"></bdi></strong>
                            <strong><bdi dir="ltr" class="tabular-nums" x-text="review.terms.amount_due + ' ' + review.terms.invoice.currency"></bdi></strong>
                        </div>
                        <p>{{ $r['receive_effect'] }}</p>
                    </div>
                </template>
                @endif
                @if (($workspace['posting'] ?? false))
                <template x-if="review.posting_version">
                    <div>
                        <div class="aw-between">{{ $r['credit_paid'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.paid + ' ILS'"></bdi></div>
                        <div class="aw-between">
                            <strong>{{ $r['credit_due'] }} <bdi x-text="review.terms.invoice.customer.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="review.terms.invoice.customer.id"></bdi></strong>
                            <strong><bdi dir="ltr" class="tabular-nums" x-text="review.terms.amount_due + ' ILS'"></bdi></strong>
                        </div>
                        <p>{{ $r['credit_effect'] }}</p>
                        <template x-for="warning in review.terms.warnings" :key="warning">
                            <p class="aw-error" x-text="labels.posting[warning]"></p>
                        </template>
                    </div>
                </template>
                @endif
                <p x-show="review.quote_version">{{ $r['quote_effect'] }}</p>
                <p x-show="review.purchase_version">{{ $r['purchase_effect'] }}</p>
                <p x-show="review.amendment_version">{{ $r['amendment_effect'] }}</p>
                <p x-show="!review.receiving_version && !review.posting_version && !review.return_version && !review.opening_version && !review.inventory_version && !review.correction_version && !review.stock_opening_version && !review.quote_version && !isPurchase() && !review.payroll_version && !review.payroll_reversal_version && !review.staff_version">{{ $r['effect'] }}</p>
                <div class="aw-actions">
                    <x-primary-button type="button" x-bind:disabled="!!busy || !storageReady" @click="saveRecord(review.review_ref, $event)"
                                      @keydown.enter="if (review.staff_version || review.payroll_version) $event.preventDefault()"
                                      @keyup.enter="if (review.staff_version || review.payroll_version) $event.preventDefault()">
                        <span x-show="review.payroll_version || review.payroll_reversal_version" x-text="labels.approvePayroll[review.action]"></span>
                        <span x-show="review.staff_version">{{ $r['staff_save'] }}</span>
                        <span x-show="review.receiving_version">{{ $r['receive_confirm'] }}</span>
                        <span x-show="review.posting_version">{{ $r['credit_confirm'] }}</span>
                        <span x-show="!review.receiving_version && !review.posting_version && !review.return_version && !review.opening_version && !review.inventory_version && !review.correction_version && !review.stock_opening_version && !review.terms.lines && !review.quote_version && !isDraftEdit() && !review.catalog_version && !review.payroll_version && !review.payroll_reversal_version && !review.staff_version && !(review.directory_version && review.terms.before)">{{ $r['save'] }}</span>
                        <span x-show="review.return_version && isPurchaseReturn(review.action)">{{ $r['purchase_return_confirm'] }}</span>
                        <span x-show="review.return_version && !isPurchaseReturn(review.action)">{{ $r['return_confirm'] }}</span>
                        <span x-show="review.opening_version" x-text="labels.approveOpening[review.action]"></span>
                        <span x-show="review.inventory_version">{{ $r['transfer'] }}</span>
                        <span x-show="review.stock_opening_version">{{ $r['stock_opening_confirm'] }}</span>
                        <span x-show="review.correction_version" x-text="labels.approveCorrection[review.action]"></span>
                        <span x-show="review.quote_version">{{ $r['quote_save'] }}</span>
                        <span x-show="review.terms.lines && !review.terms.source">{{ $r['save_draft'] }}</span>
                        <span x-show="isDraftEdit() || review.catalog_version || (review.directory_version && review.terms.before)">{{ $r['save_changes'] }}</span>
                        <span x-show="review.update_version && review.terms.source">{{ $r['convert'] }}</span>
                    </x-primary-button>
                    <x-secondary-button x-show="!review.receiving_version && !review.posting_version && !review.quote_version" @click="editRecord()" x-bind:disabled="!!busy">{{ __('assistant_workspace.work_edit') }}</x-secondary-button>
                </div>
            </div>
        </template>
        @endif
        <template x-if="phase === 'recordSaved'">
            <div class="aw-record-details">
                <template x-if="recordCard.opening_version">
                    <div class="aw-between">{{ $r['opening_ref'] }}
                        <bdi dir="ltr" class="break-all tabular-nums" x-text="recordCard.record.id"></bdi>
                    </div>
                </template>
                <template x-if="recordCard.correction_version || recordCard.stock_opening_version">
                    <div class="aw-between">{{ $r['movement_ref'] }}
                        <bdi dir="ltr" class="break-all tabular-nums" x-text="recordCard.record.id"></bdi>
                    </div>
                </template>
                <template x-if="recordCard.inventory_version">
                    <div>
                        @foreach (['id' => 'outgoing', 'incoming_id' => 'incoming'] as $key => $label)
                            <div class="aw-between">{{ $r[$label] }} <bdi dir="ltr" class="break-all tabular-nums" x-text="recordCard.record.{{ $key }}"></bdi></div>
                        @endforeach
                    </div>
                </template>
                <div class="aw-between">
                    <span x-show="recordCard.inventory_version">{{ $r['transferred_at'] }}</span>
                    <span x-show="!recordCard.inventory_version">{{ $r['saved_at'] }}</span>
                    <time :datetime="recordCard.saved_at"><bdi x-text="shopTime(recordCard.saved_at)"></bdi></time></div>
                <div class="aw-between" x-show="recordCard.record.number">
                    <span x-show="recordCard.payroll_reversal_version">{{ $p['original_number'] }}</span>
                    <span x-show="!recordCard.payroll_reversal_version">{{ $r['number'] }}</span>
                    <bdi dir="ltr" class="whitespace-pre-wrap break-all" x-text="recordCard.record.number"></bdi>
                </div>
                <p x-show="recordCard.quote_version">{{ $r['quote_effect'] }}</p>
                <p x-show="recordCard.purchase_version && recordStatus !== 'removed'">{{ $r['purchase_effect'] }}</p>
                <p x-show="recordCard.amendment_version">{{ $r['amendment_saved'] }}</p>
                <p x-show="recordStatus !== 'removed' && !recordCard.receiving_version && !recordCard.posting_version && !recordCard.return_version && !recordCard.opening_version && !recordCard.inventory_version && !recordCard.correction_version && !recordCard.stock_opening_version && !recordCard.quote_version && !recordCard.purchase_version && !recordCard.amendment_version && !recordCard.payroll_version && !recordCard.payroll_reversal_version && !recordCard.staff_version">{{ $r['effect'] }}</p>
                <p x-show="recordCard.staff_version">{{ $r['staff_effect'] }}</p>
                <p x-show="recordCard.receiving_version && recordStatus === 'posted'">{{ $r['receive_receipt'] }}</p>
                <p x-show="recordCard.posting_version && recordStatus === 'posted'">{{ $r['credit_receipt'] }}</p>
                <div class="aw-between" x-show="!recordCard.receiving_version && !recordCard.posting_version">
                    <span x-show="recordCard.payroll_reversal_version">{{ $p['reversal_status'] }}</span>
                    <span x-show="!recordCard.payroll_reversal_version">{{ $r['status'] }}</span>
                    <strong x-text="labels.recordStatus[recordStatus]"></strong></div>
                <template x-if="canReceive()">
                    <div>
                        <p>{{ $r['receive_prompt'] }} <strong><bdi x-text="receiptWarehouse"></bdi></strong></p>
                        <x-primary-button type="button" @click="receiveGoods($event)" x-bind:disabled="!!busy">
                            {{ $r['receive_ack'] }}
                        </x-primary-button>
                    </div>
                </template>
                <x-primary-button type="button" x-show="canReviewCredit()" @click="reviewCredit()" x-bind:disabled="!!busy">
                    {{ $r['credit_review'] }}
                </x-primary-button>
                <x-primary-button type="button" x-show="reopenAction()" @click="openDraft()" x-bind:disabled="!!busy">
                    <span x-text="labels.records[reopenAction()]"></span>
                </x-primary-button>
                <a class="aw-link" x-show="savedRecordUrl()" :href="savedRecordUrl()"
                   x-text="labels.openRecord[recordCard.action]"></a>
            </div>
        </template>
        <div class="aw-actions">
            <x-primary-button type="button" x-show="phase === 'recordPending'" @click="checkRecord()" x-bind:disabled="!!busy">
                <span x-show="isInventory()">{{ $r['check_transfer'] }}</span>
                <span x-show="isStockOpening()">{{ $r['check_stock_opening'] }}</span>
                <span x-show="isCorrection()">{{ $r['check_correction'] }}</span>
                <span x-show="isReturn()">{{ $r['check_return'] }}</span>
                <span x-show="isPayrollReversal()">{{ $p['check_reversal'] }}</span>
                <span x-show="isPayroll() && !isPayrollReversal()">{{ $p['check'] }}</span>
                <span x-show="isOpening()">{{ $r['check_opening'] }}</span>
                <span x-show="isReceiving()">{{ $r['receive_check'] }}</span>
                <span x-show="isPosting()">{{ $r['credit_check'] }}</span>
                <span x-show="!isReceiving() && !isPosting() && !isReturn() && !isPayroll() && !isOpening() && !isInventory() && !isCorrection() && !isStockOpening()">{{ $r['check'] }}</span>
            </x-primary-button>
            <x-primary-button type="button" x-show="phase === 'recordInterrupted'" @click="retryRecord()" x-bind:disabled="!!busy">{{ $r['retry'] }}</x-primary-button>
            <x-secondary-button type="button" x-show="phase === 'recordInterrupted'" @click="leaveRecordEdit()" x-bind:disabled="!!busy">{{ $r['leave_edit'] }}</x-secondary-button>
            <p x-show="phase === 'recordStale' && !isReceiving() && !isPosting() && !isPayroll() && !canEditRecord()">{{ __('assistant_workspace.dynamic.error.record_draft_unavailable') }}</p>
            <x-secondary-button x-show="phase === 'recordStale' && canEditRecord()" @click="editRecord()" x-bind:disabled="!!busy">
                <span x-show="isQuoteStatus()">{{ $r['quote_refresh'] }}</span>
                <span x-show="!isQuoteStatus()">{{ __('assistant_workspace.work_edit') }}</span>
            </x-secondary-button>
            <button type="button" class="aw-cancel" x-show="['recordReview','recordStale','recordAbsent','recordPaused'].includes(phase)"
                @click="cancelRecord()" :disabled="!!busy">{{ $r['cancel'] }}</button>
        </div>
    </section>
</template>

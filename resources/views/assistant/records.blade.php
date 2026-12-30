@php($r = __('assistant_workspace.records'))
<template x-if="inRecords && busy !== 'capabilities'">
    <section class="aw-history aw-records" :aria-busy="!!busy">
        <h2 x-ref="recordTitle" tabindex="-1" x-text="labels.records[recordAction || recordCard?.action] || labels.state[phase]"></h2>
        <template x-if="phase === 'recordEdit'">
            @include('assistant.record-form')
        </template>
        <template x-for="review in (phase === 'recordReview' ? [recordCard] : [])" :key="review.review_ref">
            <div class="aw-record-details">
                <p><bdi x-text="review.company.label"></bdi> · <bdi x-text="review.actor.label"></bdi></p>
                <p>{{ __('assistant_workspace.expires') }} <time :datetime="review.expires_at"><bdi x-text="shopTime(review.expires_at)"></bdi></time></p>
                <template x-if="review.terms.party">
                    <div>
                        <div class="aw-between">{{ $r['resolved'] }} <strong><bdi x-text="review.terms.party.label"></bdi></strong></div>
                        <p>{{ $r['contact_effect'] }}</p>
                        @foreach (['name_ar', 'name_en', 'phone', 'preferred_locale'] as $key)
                            <div>
                                <strong>{{ $r[$key] }}</strong>
                                @foreach (['before', 'after'] as $when)
                                    <div class="aw-between">
                                        <span>{{ $r[$when] }}</span>
                                        @if ($key === 'preferred_locale')
                                            <bdi x-text="labels.recordValues[review.terms.{{ $when }}.preferred_locale] ?? labels.recordValues.none"></bdi>
                                        @else
                                            <bdi dir="{{ $key === 'phone' ? 'ltr' : 'auto' }}" x-text="review.terms.{{ $when }}.{{ $key }} ?? labels.recordValues.none"></bdi>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                </template>
                <template x-if="!review.terms.lines">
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
                <template x-if="review.terms.lines">
                    <div>
                        <template x-if="review.terms.source">
                            <div>
                                <div class="aw-between">{{ $r['quotation_number'] }} <bdi dir="ltr" x-text="review.terms.form.quotation_number"></bdi></div>
                                <div class="aw-between">{{ $r['source_date'] }} <bdi dir="ltr" x-text="review.terms.source.issue_date"></bdi></div>
                                <div class="aw-between">{{ $r['expiry_date'] }} <bdi dir="ltr" x-text="review.terms.source.expiry_date ?? labels.recordValues.none"></bdi></div>
                                <div class="aw-between">{{ $r['due_date'] }} <bdi dir="ltr" x-text="review.terms.due_date"></bdi></div>
                            </div>
                        </template>
                        @foreach (['customer', 'warehouse'] as $key)
                            <template x-if="review.terms.{{ $key }}">
                                <div class="aw-between">
                                    <span>{{ $r[$key] }} <bdi x-text="review.terms.form.{{ $key }} ?? (review.terms.source && '{{ $key }}' === 'customer' ? '' : labels.recordValues.automatic)"></bdi></span>
                                    <span>{{ $r['resolved'] }} <strong><bdi x-text="review.terms.{{ $key }}.label"></bdi></strong></span>
                                </div>
                            </template>
                        @endforeach
                        <div class="aw-between">{{ $r['document_locale'] }} <bdi x-text="labels.recordValues[review.terms.document_locale ?? review.terms.form.document_locale]"></bdi></div>
                        <div class="aw-between">{{ $r['issue_date'] }} <bdi dir="ltr" x-text="review.terms.issue_date"></bdi></div>
                        @foreach (['expiry_date', 'due_date'] as $key)
                            <template x-if="'{{ $key }}' in review.terms.form">
                                <div class="aw-between">{{ $r[$key] }} <bdi dir="ltr" x-text="review.terms.form.{{ $key }} ?? labels.recordValues.none"></bdi></div>
                            </template>
                        @endforeach
                        <ol class="aw-items">
                            <template x-for="(line, i) in review.terms.lines" :key="i">
                                <li>
                                    <div class="aw-between">
                                        <span>{{ $r['product'] }} <bdi x-text="review.terms.form.lines?.[i].product ?? ''"></bdi></span>
                                        <span>{{ $r['resolved'] }} <strong><bdi x-text="line.product.label"></bdi></strong></span>
                                    </div>
                                    <div class="aw-between">
                                        <span>{{ $r['unit'] }} <bdi x-text="review.terms.form.lines?.[i].unit_code ?? (review.terms.source ? '' : labels.recordValues.automatic)"></bdi></span>
                                        <bdi x-text="line.unit.label"></bdi>
                                    </div>
                                    <div class="aw-between">
                                        <span x-text="labels.recordValues[line.basis]"></span>
                                        <bdi dir="ltr" x-text="quantityLabel(line.quantity) + ' × ' + line.unit_price + ' ILS'"></bdi>
                                    </div>
                                    <p x-show="line.unit_price === '0.00'">{{ $r['free'] }}</p>
                                    <div class="aw-between">
                                        <span>{{ $r['tax_amount'] }}
                                            <template x-if="line.tax">
                                                <span>
                                                    <bdi x-text="line.tax.code"></bdi>
                                                    <bdi dir="ltr" x-text="quantityLabel(line.tax.rate) + '%'"></bdi>
                                                    <span x-text="labels.recordValues[line.tax.calculation]"></span>
                                                </span>
                                            </template>
                                            <span x-show="!line.tax">{{ $r['none'] }}</span>
                                        </span>
                                        <bdi dir="ltr" x-text="line.tax_amount + ' ILS'"></bdi>
                                    </div>
                                    <div class="aw-between">{{ $r['total'] }} <bdi dir="ltr" x-text="line.total + ' ILS'"></bdi></div>
                                </li>
                            </template>
                        </ol>
                        @foreach (['subtotal', 'tax_amount', 'total'] as $key)
                            <div class="aw-between">{{ $r[$key] }} <bdi dir="ltr" x-text="review.terms.{{ $key }} + ' ILS'"></bdi></div>
                        @endforeach
                        <p>{{ $r['draft'] }}
                            <span x-show="review.action === 'quotation.draft'">{{ $r['quote'] }}</span>
                            <span x-show="review.terms.source">{{ $r['convert_effect'] }}</span>
                            <span x-show="review.action === 'sale.draft'">{{ $r['sale'] }}</span>
                        </p>
                    </div>
                </template>
                <p>{{ $r['effect'] }}</p>
                <div class="aw-actions">
                    <x-primary-button type="button" x-bind:disabled="!!busy || !storageReady" @click="saveRecord(review.review_ref)">
                        <span x-show="!review.terms.lines">{{ $r['save'] }}</span>
                        <span x-show="review.terms.lines && !review.terms.source">{{ $r['save_draft'] }}</span>
                        <span x-show="review.terms.source">{{ $r['convert'] }}</span>
                    </x-primary-button>
                    <x-secondary-button @click="editRecord()" x-bind:disabled="!!busy">{{ __('assistant_workspace.work_edit') }}</x-secondary-button>
                </div>
            </div>
        </template>
        <template x-if="phase === 'recordSaved'">
            <div class="aw-record-details">
                <div class="aw-between">{{ $r['saved_at'] }} <time :datetime="recordCard.saved_at"><bdi x-text="shopTime(recordCard.saved_at)"></bdi></time></div>
                <div class="aw-between" x-show="recordCard.record.number">{{ $r['number'] }} <bdi dir="ltr" x-text="recordCard.record.number"></bdi></div>
                <p>{{ $r['effect'] }}</p>
                <div class="aw-between">{{ $r['status'] }} <strong x-text="labels.recordStatus[recordStatus]"></strong></div>
                <a class="aw-link" x-show="savedRecordUrl()" :href="savedRecordUrl()"
                   x-text="labels.openRecord[recordCard.action]"></a>
            </div>
        </template>
        <div class="aw-actions">
            <x-primary-button type="button" x-show="phase === 'recordPending'" @click="checkRecord()" x-bind:disabled="!!busy">{{ $r['check'] }}</x-primary-button>
            <x-primary-button type="button" x-show="phase === 'recordInterrupted'" @click="retryRecord()" x-bind:disabled="!!busy">{{ $r['retry'] }}</x-primary-button>
            <x-secondary-button type="button" x-show="phase === 'recordInterrupted'" @click="leaveRecordEdit()" x-bind:disabled="!!busy">{{ $r['leave_edit'] }}</x-secondary-button>
            <x-secondary-button x-show="phase === 'recordStale'" @click="editRecord()" x-bind:disabled="!!busy">{{ __('assistant_workspace.work_edit') }}</x-secondary-button>
            <button type="button" class="aw-cancel" x-show="['recordReview','recordStale','recordAbsent','recordPaused'].includes(phase)"
                @click="cancelRecord()" :disabled="!!busy">{{ $r['cancel'] }}</button>
        </div>
    </section>
</template>

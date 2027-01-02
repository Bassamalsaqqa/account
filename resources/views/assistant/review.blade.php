<template x-if="!workAction && isWide && busy !== 'capabilities'">
    <section class="aw-record" :aria-busy="!!busy" aria-labelledby="aw-sale-heading">
        <header class="aw-total">
            <div>
                <h2 id="aw-sale-heading">
                    <x-icon name="receipt" aria-hidden="true" />
                    {{ __('assistant_workspace.invoice') }}
                </h2>
                <bdi>{{ $shop }}</bdi>
            </div>
            <bdi dir="ltr" x-text="(card.terms ?? card).total + ' ' + (card.terms ?? card).currency"></bdi>
        </header>
        <div class="aw-details" tabindex="0" aria-label="{{ __('assistant_workspace.details') }}">
            <template x-if="hasReview">
                <div>
                    <div class="aw-party">
                        <div>
                            <small>{{ __('assistant_workspace.customer') }}</small>
                            <strong><bdi x-text="card.terms.customer.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="card.terms.customer.id"></bdi></strong>
                        </div>
                        <span class="aw-waiting">{{ __('assistant_workspace.proposal') }}</span>
                    </div>
                    <div class="aw-meta">
                        <bdi dir="ltr" x-text="card.terms.business_date"></bdi>
                        <span>{{ __('assistant_workspace.warehouse') }} <bdi x-text="card.terms.warehouse.label"></bdi></span>
                        <span>{{ __('assistant_workspace.cash_account') }} <bdi x-text="card.terms.cash_account.label"></bdi></span>
                    </div>
                    <button type="button" class="aw-link" x-show="phase === 'review'" :disabled="!!busy || !!edit"
                            @click="beginEdit('correction')">{{ __('assistant_workspace.dynamic.edit.correction') }}</button>
                    <ol class="aw-items">
                        <template x-for="line in card.terms.lines" :key="line.line_ref">
                            <li>
                                <div class="aw-between">
                                    <strong><bdi x-text="line.product.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="line.product.id"></bdi></strong>
                                    <bdi dir="ltr" x-text="line.line_total"></bdi>
                                </div>
                                <div class="aw-line-values">
                                    <button type="button" class="aw-link" @click="beginEdit('quantity', line)" :disabled="!canEdit || !!edit">
                                        <span class="sr-only">{{ __('assistant_workspace.quantity') }} <bdi x-text="line.product.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="line.product.id"></bdi></span>
                                        <bdi dir="ltr" x-text="quantityLabel(line.quantity)"></bdi>
                                        <bdi x-text="line.unit.label"></bdi>
                                        <x-icon name="edit" aria-hidden="true" />
                                    </button>
                                    <span aria-hidden="true">×</span>
                                    @if ($workspace['canChangePrice'])
                                        <button type="button" class="aw-link" @click="beginEdit('unit_price', line)" :disabled="!canEdit || !!edit">
                                            <span class="sr-only">{{ __('assistant_workspace.unit_price') }} <bdi x-text="line.product.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="line.product.id"></bdi></span>
                                            <bdi dir="ltr" x-text="line.unit_price"></bdi>
                                            <x-icon name="edit" aria-hidden="true" />
                                        </button>
                                    @else
                                        <bdi dir="ltr" x-text="line.unit_price"></bdi>
                                    @endif
                                    <small x-show="line.basis.kind === 'manual'">{{ __('assistant_workspace.manual') }}</small>
                                </div>
                                <p class="aw-meta" x-show="line.tax_rate !== '0'">
                                    <span x-text="line.tax_inclusive ? labels.tax_included : labels.tax_added"></span>
                                    <bdi dir="ltr" x-text="quantityLabel(line.tax_rate) + '%'"></bdi>
                                    <bdi dir="ltr" x-text="line.tax + ' ' + card.terms.currency"></bdi>
                                </p>
                                <template x-if="line.offer || line.basis.source">
                                    <div class="aw-price">
                                        <div class="aw-between">
                                            <strong x-text="line.basis.source ? labels.selected : labels.prior"></strong>
                                            <bdi dir="ltr" x-text="(line.basis.source ?? line.offer.source).unit_price + ' ' + card.terms.currency"></bdi>
                                        </div>
                                        <p>
                                            <bdi x-text="card.terms.customer.label"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="card.terms.customer.id"></bdi> ·
                                            <bdi dir="ltr" x-text="quantityLabel((line.basis.source ?? line.offer.source).prior_quantity)"></bdi>
                                            <bdi x-text="line.unit.label"></bdi> ·
                                            <bdi dir="ltr" x-text="(line.basis.source ?? line.offer.source).source_number"></bdi> ·
                                            <bdi dir="ltr" x-text="(line.basis.source ?? line.offer.source).source_date"></bdi>
                                        </p>
                                        @if ($workspace['canChangePrice'])
                                            <button type="button" class="aw-link" x-show="line.offer && !line.basis.source && phase === 'review'"
                                                    @click="revise({ kind: 'choose', choice_ref: line.offer.choice_ref })" :disabled="!!busy || !!edit">
                                                <x-icon name="clock" aria-hidden="true" />
                                                {{ __('assistant_workspace.use_price') }}
                                            </button>
                                        @endif
                                    </div>
                                </template>
                            </li>
                        </template>
                    </ol>
                    <div class="aw-between aw-row" x-show="card.terms.tax !== '0.00'">
                        <span>{{ __('assistant_workspace.tax') }}</span>
                        <bdi dir="ltr" x-text="card.terms.tax"></bdi>
                    </div>
                </div>
            </template>
            <template x-if="phase === 'committed'">
                <div class="aw-receipt">
                    <h3 x-show="!paymentReversed"><x-icon name="check-circle" aria-hidden="true" /> {{ __('assistant_workspace.issued') }}</h3>
                    <strong id="aw-payment-reversed" x-show="paymentReversed" role="status">{{ __('assistant_workspace.payment_reversed') }}</strong>
                    <time :datetime="card.posted_at"><bdi x-text="shopTime(card.posted_at)"></bdi></time>
                    <div class="aw-between">
                        <span>{{ __('assistant_workspace.invoice') }}</span>
                        <bdi dir="ltr" x-text="card.invoice_number"></bdi>
                    </div>
                    <div class="aw-between">
                        <span>{{ __('assistant_workspace.receipt') }}</span>
                        <bdi dir="ltr" x-text="card.payment_receipt_number"></bdi>
                    </div>
                </div>
            </template>
            <div class="aw-between aw-row">
                <span>{{ __('assistant_workspace.received') }}</span>
                <button type="button" x-show="phase === 'review'" class="aw-link" @click="beginEdit('cash_received')" :disabled="!!busy || !!edit">
                    <span class="sr-only">{{ __('assistant_workspace.dynamic.edit.cash_received') }}</span>
                    <bdi dir="ltr" x-text="card.terms?.cash_received"></bdi>
                    <x-icon name="edit" aria-hidden="true" />
                </button>
                <bdi x-show="phase !== 'review'" dir="ltr" x-text="(card.terms ?? card).cash_received"></bdi>
            </div>
            <div class="aw-between aw-due">
                <strong>{{ __('assistant_workspace.due') }}</strong>
                <bdi dir="ltr" x-text="(card.terms ?? card).due + ' ' + (card.terms ?? card).currency"></bdi>
            </div>
        </div>
        <template x-if="edit">
            <form @submit.prevent="applyEdit()" class="aw-editor" @keydown.escape.stop.prevent="edit = null; error = ''">
                <label for="aw-amount">
                    <span x-text="labels.edit[edit.field]"></span>
                    <bdi x-text="edit.field === 'correction' ? '' : (edit.line?.product.label ?? card.terms.currency)"></bdi> <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="edit.field === 'correction' ? '' : (edit.line?.product.id ?? card.terms.customer.id)"></bdi>
                </label>
                <x-text-input x-bind:dir="edit.field === 'correction' ? 'auto' : 'ltr'" x-bind:inputmode="edit.field === 'correction' ? 'text' : 'decimal'" id="aw-amount" autocomplete="off"
                              x-ref="amount" x-model="edit.value" @input="error = ''" x-bind:disabled="!!busy"
                              x-bind:aria-invalid="!!error" aria-describedby="aw-amount-error" />
                <p id="aw-amount-error" class="aw-error" role="alert" x-show="error" x-text="labels.error[error]"></p>
                <div class="aw-actions">
                    <button type="button" class="aw-link" x-show="error === 'sale_credit_offer'" :disabled="!!busy" @click="switchCredit($event)">{{ __('assistant_workspace.credit_switch') }}</button>
                    <button type="button" class="aw-cancel" x-show="['sale_credit_offer', 'sale_credit_review'].includes(error)" :disabled="!!busy" @click="cancel()">{{ __('assistant_workspace.cancel_proposal') }}</button>
                    <x-primary-button x-show="!['sale_credit_offer', 'sale_credit_review'].includes(error)" type="submit"  x-bind:disabled="!!busy">{{ __('assistant_workspace.apply') }}</x-primary-button>
                    <button type="button" class="aw-link" @click="edit = null; error = ''" :disabled="!!busy">{{ __('assistant_workspace.undo') }}</button>
                </div>
            </form>
        </template>
        <footer class="aw-actions" x-show="!edit">
            <template x-for="reviewRef in (canReview ? [card.review_ref] : [])" :key="reviewRef">
                <x-primary-button type="button" @click="approve(reviewRef)" @keydown.enter.prevent="void 0" @keyup.enter.prevent="void 0" x-bind:disabled="!ready">
                    <x-icon name="check-circle" aria-hidden="true" />
                    <span x-text="phase === 'retry' ? labels.retry : labels.approve"></span>
                </x-primary-button>
            </template>
            <button type="button" class="aw-cancel" x-show="canCancel" @click="cancel()" :disabled="!!busy">{{ __('assistant_workspace.cancel') }}</button>
            <template x-if="phase === 'committed'">
                <div class="aw-documents">
                    @can('sales.invoice.view')
                        <a class="aw-link" data-url="{{ route('invoices.show', ['publicId' => '__document__'], false) }}"
                           :href="$el.dataset.url.replace('__document__', card.invoice_id)" @unless($workspace['full']) target="_blank" rel="noopener noreferrer" @endunless>
                            {{ __('assistant_workspace.open_invoice') }}
                        </a>
                    @endcan
                    @can('money.receipt.view')
                        <a class="aw-link" data-url="{{ route('payments.show', ['publicId' => '__document__'], false) }}"
                           :href="$el.dataset.url.replace('__document__', card.payment_id)" @unless($workspace['full']) target="_blank" rel="noopener noreferrer" @endunless>
                            {{ __('assistant_workspace.open_receipt') }}
                        </a>
                    @endcan
                </div>
            </template>
        </footer>
    </section>
</template>

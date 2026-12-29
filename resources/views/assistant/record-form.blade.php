<form class="aw-record-form" autocomplete="off" @submit.prevent="prepareRecord()" :aria-busy="!!busy">
    <fieldset :disabled="!!busy">
        <template x-if="!recordForm.lines">
            <div>
                <p>{{ $r['names'] }}</p>
                <div class="aw-fields">
                    @foreach (['ar', 'en'] as $language)
                        <label>{{ $r['name_'.$language] }}
                            <x-text-input maxlength="200" dir="{{ $language === 'ar' ? 'rtl' : 'ltr' }}"
                                x-model="recordForm.name_{{ $language }}" x-bind:required="!recordForm.name_{{ $language === 'ar' ? 'en' : 'ar' }}?.trim()" />
                        </label>
                    @endforeach
                </div>
                <template x-if="recordAction !== 'product.create'">
                    <div class="aw-fields">
                        <label>{{ $r['code'] }} <small>({{ $r['optional'] }})</small>
                            <x-text-input dir="ltr" maxlength="64" x-model="recordForm.code" />
                        </label>
                        <label>{{ $r['phone'] }} <small>({{ $r['optional'] }})</small>
                            <x-text-input dir="ltr" type="tel" maxlength="64" x-model="recordForm.phone" />
                        </label>
                        <label>{{ $r['preferred_locale'] }}
                            <x-select-input x-model="recordForm.preferred_locale">
                                <option value="ar">{{ $r['ar'] }}</option>
                                <option value="en">{{ $r['en'] }}</option>
                            </x-select-input>
                        </label>
                        <p>{{ $r['currency'] }} <bdi dir="ltr">ILS</bdi></p>
                    </div>
                </template>
                <template x-if="recordAction === 'product.create'">
                    <div class="aw-fields">
                        <label>{{ $r['unit_code'] }}
                            <x-text-input required maxlength="32" dir="auto" x-model="recordForm.unit_code" />
                        </label>
                        @foreach (['sku', 'barcode', 'sale_price'] as $key)
                            <label>{{ $r[$key] }} <small>({{ $r['optional'] }})</small>
                                <x-text-input dir="ltr" maxlength="{{ $key === 'sale_price' ? 17 : 64 }}"
                                    inputmode="{{ $key === 'sale_price' ? 'decimal' : 'text' }}" x-model="recordForm.{{ $key }}" />
                            </label>
                        @endforeach
                        <label class="aw-permission"><x-checkbox x-model="recordForm.track_expiry" /> {{ $r['track_expiry'] }}</label>
                    </div>
                </template>
            </div>
        </template>
        <template x-if="recordForm.lines">
            <div x-ref="recordLines">
                <p>{{ $r['issue_date'] }} <bdi dir="ltr" x-text="recordDate"></bdi></p>
                <div class="aw-fields">
                    <label>{{ $r['customer'] }}
                        <x-text-input required maxlength="200" dir="auto" x-model="recordForm.customer" />
                    </label>
                    <label>{{ $r['document_locale'] }}
                        <x-select-input x-model="recordForm.document_locale">
                            <option value="ar">{{ $r['ar'] }}</option>
                            <option value="en">{{ $r['en'] }}</option>
                        </x-select-input>
                    </label>
                    <template x-if="recordAction === 'sale.draft'">
                        <label>{{ $r['warehouse'] }} <small>({{ $r['optional'] }})</small>
                            <x-text-input maxlength="200" dir="auto" x-model="recordForm.warehouse" />
                        </label>
                    </template>
                    @foreach (['expiry_date', 'due_date'] as $key)
                        <template x-if="'{{ $key }}' in recordForm">
                            <label>{{ $r[$key] }} <small>({{ $r['optional'] }})</small>
                                <x-text-input type="date" dir="ltr" x-bind:min="recordDate" x-model="recordForm.{{ $key }}" />
                            </label>
                        </template>
                    @endforeach
                </div>
                <p>{{ $r['defaults'] }}</p>
                <template x-for="(line, i) in recordForm.lines" :key="i">
                    <fieldset class="aw-row">
                        <legend>{{ $r['line'] }} <bdi dir="ltr" x-text="i + 1"></bdi></legend>
                        <div class="aw-fields">
                            <label>{{ $r['product'] }}
                                <x-text-input required maxlength="200" dir="auto" x-model="line.product" />
                            </label>
                            <label>{{ $r['quantity'] }}
                                <x-text-input required inputmode="decimal" dir="ltr" maxlength="21" x-model="line.quantity" />
                            </label>
                            <label>{{ $r['unit_code'] }}
                                <x-text-input maxlength="32" dir="auto" x-model="line.unit_code" placeholder="{{ $r['automatic'] }}" />
                            </label>
                            <label>{{ $r['unit_price'] }}
                                <x-text-input inputmode="decimal" dir="ltr" maxlength="17" x-model="line.unit_price" placeholder="{{ $r['catalogue'] }}" />
                            </label>
                            <label>{{ $r['tax_code'] }}
                                <x-text-input maxlength="32" dir="auto" x-model="line.tax_code" placeholder="{{ $r['none'] }}" />
                            </label>
                            <button type="button" class="aw-cancel" x-show="recordForm.lines.length > 1" @click="changeRecordLine(i)">
                                {{ $r['remove'] }} <bdi dir="ltr" x-text="i + 1"></bdi>
                            </button>
                        </div>
                    </fieldset>
                </template>
                <x-secondary-button @click="changeRecordLine()" x-bind:disabled="recordForm.lines.length >= 12">{{ $r['add'] }}</x-secondary-button>
            </div>
        </template>
        <div class="aw-actions">
            <x-primary-button type="submit">{{ $r['review'] }}</x-primary-button>
            <button type="button" class="aw-cancel" @click="cancelRecord()">
                <span x-show="recordParent">{{ $r['cancel'] }}</span>
                <span x-show="!recordParent">{{ __('assistant_workspace.back') }}</span>
            </button>
        </div>
    </fieldset>
</form>

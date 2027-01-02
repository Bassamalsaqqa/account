<form class="aw-record-form" x-ref="recordFields" x-id="['record-error']" autocomplete="off" @invalid.capture.prevent="invalidRecordField($event.target)" @submit.prevent="prepareRecord()" :aria-busy="!!busy">
    <fieldset :disabled="!!busy" @paste="guardRecordPaste($event)" @drop="guardRecordPaste($event)">
        @if (($workspace['payroll'] ?? false))
        @include('assistant.payroll-form')
        @endif
        @if (($workspace['returns'] ?? false))
        <template x-if="isReturn()">
            <div>
                <p x-show="!recordParent && !isPurchaseReturn()">{{ $r['return_hint'] }}</p>
                <p x-show="!recordParent && isPurchaseReturn()">{{ $r['purchase_return_hint'] }}</p>
                <p x-show="recordParent">{{ $r['return_correct'] }}</p>
                <div class="aw-fields">
                    @foreach (['invoice_number', 'purchase_number'] as $key)
                        <template x-if="{{ $key === 'purchase_number' ? 'isPurchaseReturn()' : '!isPurchaseReturn()' }}">
                            <label>{{ $r[$key] }}
                                <x-assistant.record-input :field="$key" required dir="auto" autocapitalize="off"
                                    spellcheck="false" x-bind:readonly="recordParent" />
                            </label>
                        </template>
                    @endforeach
                    <label>{{ $r['sku'] }}
                        <x-assistant.record-input field="sku" required dir="auto" autocapitalize="off"
                            spellcheck="false" x-bind:readonly="recordParent" />
                    </label>
                    <label>{{ $r['return_quantity'] }}
                        <x-assistant.record-input field="quantity" required dir="ltr" inputmode="decimal" class="tabular-nums" />
                    </label>
                    <label>{{ $r['return_reason'] }}
                        <x-assistant.record-input field="reason" required dir="auto" />
                    </label>
                </div>
            </div>
        </template>
        @endif
        @if (($workspace['openings'] ?? false))
        <template x-if="isOpening()">
            <div>
                <p>{{ $r['opening_effect'] }}</p>
                <div class="aw-fields">
                    <label>{{ $r['party_code'] }}
                        <x-assistant.record-input field="party_code" required dir="auto" autocapitalize="off"
                            spellcheck="false" x-bind:readonly="recordParent" />
                    </label>
                    <label><span x-text="labels.openingDirection[recordAction]"></span> <bdi dir="ltr">ILS</bdi>
                        <x-assistant.record-input field="amount" required dir="ltr" inputmode="decimal" placeholder="125.00" class="tabular-nums" />
                    </label>
                    <label>{{ $r['opening_date'] }}
                        <x-assistant.record-input field="opening_date" type="date" required dir="ltr" x-bind:max="recordDate" />
                    </label>
                    <label>{{ $r['due_date'] }} <small>({{ $r['optional'] }})</small>
                        <x-assistant.record-input field="due_date" type="date" dir="ltr" />
                    </label>
                    <label>{{ $r['original_reference'] }} <small>({{ $r['optional'] }})</small>
                        <x-assistant.record-input field="original_reference" dir="auto" autocapitalize="off" spellcheck="false" />
                    </label>
                </div>
            </div>
        </template>
        @endif
        @if (($workspace['inventory'] ?? false))
        <template x-if="isInventory() || isCorrection() || isStockOpening()">
            <div>
                <p x-show="isInventory()">{{ $r['transfer_hint'] }}</p>
                <p x-show="isStockOpening()">{{ $r['stock_opening_hint'] }}</p>
                <p x-show="isCorrection()">{{ $r['correction_hint'] }}</p>
                <p x-show="recordAction === 'stock.increase'">{{ $r['average_hint'] }}</p>
                <p x-show="recordAction === 'stock.dispose'">{{ $r['dispose_hint'] }}</p>
                <div class="aw-fields">
                    @foreach (['product', 'unit_code'] as $key)
                        <label>{{ $r[$key === 'product' ? 'sku' : $key] }}
                            <x-assistant.record-input :field="$key" required dir="auto" autocapitalize="off" spellcheck="false" />
                        </label>
                    @endforeach
                    @foreach (['source', 'destination', 'warehouse'] as $key)
                        <template x-if="{{ $key === 'warehouse' ? 'isCorrection() || isStockOpening()' : 'isInventory()' }}">
                            <label>{{ $r[$key === 'warehouse' ? 'warehouse_code' : $key] }}
                                <x-assistant.record-input :field="$key" required dir="auto" autocapitalize="off" spellcheck="false" />
                            </label>
                        </template>
                    @endforeach
                    <label>{{ $r['quantity'] }}
                        <x-assistant.record-input field="quantity" required dir="ltr" class="tabular-nums" inputmode="decimal" />
                    </label>
                    <label>{{ $r['lot_number'] }}
                        <x-assistant.record-input field="lot_number" x-bind:required="recordAction === 'stock.dispose' || !!recordForm.expiry_date" dir="auto" autocapitalize="off" spellcheck="false" />
                    </label>
                    <template x-if="isIncrease()">
                        <label>{{ $r['new_expiry'] }}
                            <x-assistant.record-input field="expiry_date" type="date" dir="ltr" x-bind:min="recordDate" x-bind:required="isStockOpening() && !!recordForm.lot_number" />
                        </label>
                    </template>
                    <template x-if="isStockOpening() || recordAction === 'stock.increase_priced'">
                        <label>{{ $r['base_cost'] }}
                            <x-assistant.record-input field="unit_cost_base" required dir="ltr" class="tabular-nums" inputmode="decimal" />
                        </label>
                    </template>
                </div>
                <div class="aw-fields">
                    <label><span x-show="isInventory()">{{ $r['reason'] }}</span>
                        <span x-show="isStockOpening()">{{ $r['stock_opening_reason'] }}</span>
                        <span x-show="isCorrection()">{{ $r['correction_reason'] }}</span>
                        <x-assistant.record-input field="reason" required dir="auto" />
                    </label>
                </div>
            </div>
        </template>
        @endif
        @if (($workspace['quotes'] ?? false) || ($workspace['updates'] ?? false))
        <template x-if="isQuoteStatus() || recordAction === 'quotation.convert'">
            <div>
                <p x-show="!isQuoteStatus()">{{ $r['accepted_quote'] }}</p>
                <p x-show="isQuoteStatus()">{{ $r['quote_effect'] }}</p>
                <div class="aw-fields">
                    <label>{{ $r['quotation_number'] }}
                        <x-assistant.record-input field="quotation_number" required x-bind:maxlength="isQuoteStatus() ? null : 64" dir="ltr" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
                    </label>
                    <template x-if="!isQuoteStatus()">
                        <label>{{ $r['warehouse'] }} <small>({{ $r['optional'] }})</small>
                            <x-assistant.record-input field="warehouse" maxlength="200" dir="auto" />
                        </label>
                    </template>
                </div>
            </div>
        </template>
        @endif
        @if (($workspace['directories'] ?? false) || ($workspace['staff'] ?? false))
        <template x-if="isDirectory()">
            <div>
                <label>{{ $r['code'] }}
                    <x-assistant.record-input field="code" required maxlength="32" dir="ltr" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
                </label>
                <p x-show="recordAction === 'warehouse.edit'">{{ $r['warehouse_limit'] }}</p>
                <p x-show="recordAction === 'unit.edit'">{{ $r['unit_limit'] }}</p>
            </div>
        </template>
        @foreach ([false, true] as $edit)
            <template x-if="recordAction === 'employee.{{ $edit ? 'edit' : 'create' }}'">
                <div>
                    <p>{{ $r['staff_access'] }}</p>
                    @if ($edit)
                        <p>{{ $r['staff_edit'] }}</p>
                    @endif
                    <div class="aw-fields">
                        <label>{{ $r['staff_code'] }}
                            <x-assistant.record-input field="code" required dir="ltr" autocapitalize="off"
                                spellcheck="false" class="tabular-nums" x-bind:readonly="recordParent" />
                        </label>
                        @foreach (['name', 'phone', 'job_title', 'hire_date'] as $key)
                            <div>
                                <label>{{ $r[$key] }}
                                    @if (!$edit && $key !== 'name')
                                        <small>({{ $r['optional'] }})</small>
                                    @endif
                                    <x-assistant.record-input :field="$key" :change="$edit"
                                        :type="match ($key) { 'hire_date' => 'date', 'phone' => 'tel', default => 'text' }"
                                        :required="!$edit && $key === 'name'"
                                        dir="{{ in_array($key, ['phone', 'hire_date'], true) ? 'ltr' : 'auto' }}"
                                        class="tabular-nums" x-bind:disabled="{{ $edit ? 'recordForm.changes.'.$key.' === null' : 'false' }}" />
                                </label>
                                @if ($edit && $key !== 'name')
                                    <label class="aw-permission min-h-11">
                                        <x-checkbox x-bind:checked="recordForm.changes.{{ $key }} === null"
                                            @change="recordForm.changes.{{ $key }} = $event.target.checked ? null : ''; clearRecordProblem('{{ $key }}')" />
                                        {{ $r['clear_'.$key] }}
                                    </label>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </template>
        @endforeach
        @endif
        @if (($workspace['updates'] ?? false) || ($workspace['catalog'] ?? false) || ($workspace['directories'] ?? false))
        <template x-if="recordForm.changes && !isStaff()">
            <div>
                <template x-if="recordAction === 'product.edit'">
                    <label>{{ $r['sku'] }}
                        <x-assistant.record-input field="sku" required maxlength="64" dir="ltr" x-bind:readonly="recordParent" />
                    </label>
                </template>
                <template x-if="recordAction !== 'product.edit' && !isDirectory()">
                    <label>{{ $r['party'] }}
                        <x-assistant.record-input field="party" required maxlength="200" dir="auto" x-bind:readonly="recordParent" />
                    </label>
                </template>
                <p>{{ $r['change_hint'] }}</p>
                <div class="aw-fields">
                    @foreach (['ar', 'en'] as $language)
                        <label>{{ $r['name_'.$language] }}
                            <x-assistant.record-input field="name_{{ $language }}" :change="true" x-bind:maxlength="isDirectory() ? (recordAction.startsWith('unit.') ? 128 : 255) : 200" dir="{{ $language === 'ar' ? 'rtl' : 'ltr' }}" />
                        </label>
                    @endforeach
                    <template x-if="recordAction === 'product.edit'">
                        <label>{{ $r['sale_price'] }}
                            <x-assistant.record-input field="sale_price" :change="true" dir="ltr" inputmode="decimal" />
                        </label>
                    </template>
                    <template x-if="recordAction !== 'product.edit' && !isDirectory()">
                        <label>{{ $r['phone'] }}
                            <x-assistant.record-input field="phone" :change="true" dir="ltr" type="tel" maxlength="64" />
                        </label>
                    </template>
                    <template x-if="recordAction !== 'product.edit' && !isDirectory()">
                        <label>{{ $r['preferred_locale'] }}
                            <x-select-input x-model="recordForm.changes.preferred_locale" @change="clearRecordProblem(recordProblem)">
                                <option value="">{{ $r['keep'] }}</option>
                                @foreach ($workspace['recordLocales'] as $locale)
                                    <option value="{{ $locale }}">{{ $r[$locale] }}</option>
                                @endforeach
                            </x-select-input>
                        </label>
                    </template>
                </div>
            </div>
        </template>
        @endif
        <template x-if="recordAction.endsWith('.create') && !isStaff()">
            <div>
                <p x-show="!isDirectory()">{{ $r['names'] }}</p>
                <div class="aw-fields">
                    @foreach (['ar', 'en'] as $language)
                        <label>{{ $r['name_'.$language] }}
                            @if ($language === 'en')
                                <small x-show="isDirectory()">({{ $r['optional'] }})</small>
                            @endif
                            <x-assistant.record-input field="name_{{ $language }}" x-bind:maxlength="isDirectory() ? (recordAction.startsWith('unit.') ? 128 : 255) : 200" dir="{{ $language === 'ar' ? 'rtl' : 'ltr' }}"
                                x-bind:required="isDirectory() ? '{{ $language }}' === 'ar' : !recordForm.name_{{ $language === 'ar' ? 'en' : 'ar' }}?.trim()" />
                        </label>
                    @endforeach
                </div>
                <template x-if="recordAction === 'unit.create'">
                    <div class="aw-fields">
                        <label>{{ $r['allows_fraction'] }}
                            <x-select-input x-model.boolean="recordForm.allows_fraction" @change="if ($event.target.value === 'false') recordForm.decimal_places = 0">
                                <option value="false">{{ $r['no'] }}</option>
                                <option value="true">{{ $r['yes'] }}</option>
                            </x-select-input>
                        </label>
                        <label x-show="recordForm.allows_fraction">{{ $r['decimal_places'] }}
                            <x-select-input x-model.number="recordForm.decimal_places" dir="ltr" class="tabular-nums">
                                @foreach (range(0, 6) as $places)
                                    <option value="{{ $places }}">{{ $places }}</option>
                                @endforeach
                            </x-select-input>
                        </label>
                    </div>
                </template>
                <template x-if="recordAction !== 'product.create' && !isDirectory()">
                    <div class="aw-fields">
                        <label>{{ $r['code'] }} <small>({{ $r['optional'] }})</small>
                            <x-assistant.record-input field="code" dir="ltr" maxlength="64" />
                        </label>
                        <label>{{ $r['phone'] }} <small>({{ $r['optional'] }})</small>
                            <x-assistant.record-input field="phone" dir="ltr" type="tel" maxlength="64" />
                        </label>
                        <label>{{ $r['preferred_locale'] }}
                            <x-select-input x-model="recordForm.preferred_locale">
                                @foreach ($workspace['recordLocales'] as $locale)
                                    <option value="{{ $locale }}">{{ $r[$locale] }}</option>
                                @endforeach
                            </x-select-input>
                        </label>
                        <p>{{ $r['currency'] }} <bdi dir="ltr">ILS</bdi></p>
                    </div>
                </template>
                <template x-if="recordAction === 'product.create'">
                    <div class="aw-fields">
                        <label>{{ $r['unit_code'] }}
                            <x-assistant.record-input field="unit_code" required maxlength="32" dir="auto" />
                        </label>
                        <label>{{ $r['sku'] }}
                            <x-assistant.record-input field="sku" required maxlength="64" dir="ltr" />
                        </label>
                        @foreach (['barcode', 'sale_price'] as $key)
                            <label>{{ $r[$key] }} <small>({{ $r['optional'] }})</small>
                                <x-assistant.record-input field="{{ $key }}" dir="ltr" :maxlength="$key === 'barcode' ? 64 : null"
                                    inputmode="{{ $key === 'sale_price' ? 'decimal' : 'text' }}" />
                            </label>
                        @endforeach
                        <label class="aw-permission"><x-checkbox x-model="recordForm.track_expiry" /> {{ $r['track_expiry'] }}</label>
                    </div>
                </template>
            </div>
        </template>
        <template x-if="recordForm.lines">
            <div>
                <p role="status" x-show="buyerPricesCleared">{{ $r['buyer_prices_cleared'] }}</p>
                <p><span x-text="labels.recordValues[isPurchase() ? 'purchase_date' : 'issue_date']"></span> <bdi dir="ltr" class="tabular-nums" x-text="recordDate"></bdi></p>
                <div class="aw-fields">
                    <template x-if="'customer' in recordForm">
                        <label @input="customerChanged()">{{ $r['customer'] }}
                            <x-assistant.record-input field="customer" x-bind:readonly="isDraftEdit()" required maxlength="200" dir="auto" />
                            <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="saleEditReference()"></bdi>
                        </label>
                    </template>
                    <template x-if="isPurchase()">
                        <label>{{ $r['vendor'] }}
                            <x-assistant.record-input field="vendor" x-bind:readonly="isDraftEdit()" required maxlength="200" dir="auto" />
                        </label>
                    </template>
                    <template x-if="isPurchase()">
                        <label>{{ $r['vendor_invoice_number'] }}
                            <x-assistant.record-input field="vendor_invoice_number" required maxlength="128" dir="auto" />
                        </label>
                    </template>
                    <label>{{ $r['document_locale'] }}
                        <x-select-input x-model="recordForm.document_locale" x-bind:disabled="recordAction === 'sale.edit' || recordAction === 'purchase.edit'">
                            @foreach ($workspace['recordLocales'] as $locale)
                                <option value="{{ $locale }}">{{ $r[$locale] }}</option>
                            @endforeach
                        </x-select-input>
                    </label>
                    <template x-if="'warehouse' in recordForm">
                        <label>{{ $r['warehouse'] }} <small>({{ $r['optional'] }})</small>
                            <x-assistant.record-input field="warehouse" maxlength="200" dir="auto" />
                        </label>
                    </template>
                    @foreach (['expiry_date', 'due_date'] as $key)
                        <template x-if="'{{ $key }}' in recordForm">
                            <label>{{ $r[$key] }} <small>({{ $r['optional'] }})</small>
                                <x-assistant.record-input field="{{ $key }}" type="date" dir="ltr" x-bind:min="recordDate" />
                            </label>
                        </template>
                    @endforeach
                </div>
                <p x-show="isPurchase() && !isDraftEdit()">{{ $r['purchase_defaults'] }}</p>
                <p x-show="recordAction === 'purchase.edit'">{{ $r['amendment_hint'] }}</p>
                <p x-show="!isPurchase()">{{ $r[$workspace['canChangePrice'] ? 'defaults' : 'restricted_defaults'] }}</p>
                <template x-for="(line, i) in recordForm.lines" :key="i">
                    <fieldset class="aw-row">
                        <legend>{{ $r['line'] }} <bdi dir="ltr" x-text="i + 1"></bdi></legend>
                        <div class="aw-fields">
                            <label @input="editSaleProduct(i)">{{ $r['product'] }}
                                <x-assistant.record-input field="product" :line="true" required maxlength="200" dir="auto" />
                            <bdi dir="ltr" class="block break-all tabular-nums text-sm" x-text="saleEditReference(i)"></bdi>
                            </label>
                            <label>{{ $r['quantity'] }}
                                <x-assistant.record-input field="quantity" class="tabular-nums" :line="true" required inputmode="decimal" dir="ltr" />
                            </label>
                            <label>{{ $r['unit_code'] }}
                                <x-assistant.record-input field="unit_code" :line="true" maxlength="32" dir="auto" placeholder="{{ $r['automatic'] }}" />
                            </label>
                            <template x-if="isPurchase()">
                                <label>{{ $r['unit_cost'] }}
                                    <x-assistant.record-input field="unit_cost" class="tabular-nums" :line="true" required inputmode="decimal" dir="ltr" />
                                </label>
                            </template>
                            @if ($workspace['canChangePrice'])
                                <template x-if="!isPurchase()">
                                    <label>{{ $r['unit_price'] }}
                                        <x-assistant.record-input field="unit_price" :line="true" inputmode="decimal" dir="ltr" placeholder="{{ $r['catalogue'] }}" />
                                    </label>
                                </template>
                            @endif
                            <label>{{ $r['tax_code'] }}
                                <x-assistant.record-input field="tax_code" :line="true" maxlength="32" dir="auto" placeholder="{{ $r['none'] }}" />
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

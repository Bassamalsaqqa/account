const queues = new Map();
const allowed = new Set(['scanCameraBarcode', 'incrementQuantity', 'decrementQuantity', 'stepQuantity', 'addLine', 'saveDraft', 'saveAndConfirm', 'save', 'stepInventoryQuantity', 'stepReturnQuantity', 'selectSource', 'returnFullRemaining', 'payRemaining', 'useFullBalance']);
const identityFields = ['row_key', 'id', 'product_id', 'product_unit_id', 'item_description', 'unit_price', 'unit_cost', 'discount_type', 'discount_value', 'tax_rate_id', 'tax_inclusive', 'lot_id', 'lots', 'lot_allocations', 'warehouse_id', 'purchase_line_id', 'sales_invoice_line_id'];
const keyFor = wire => wire.$id || wire.id || wire;
const copy = value => JSON.parse(JSON.stringify(value));
const linesFor = wire => wire.lines ?? wire.$get?.('lines') ?? wire.get?.('lines');
const lineFor = (wire, index) => {
    const all = linesFor(wire);
    return Array.isArray(all) ? all[index] : (wire.$get?.(`lines.${index}`) ?? wire.get?.(`lines.${index}`));
};
const resolveLiveLineIndex = (wire, fallbackIndex, rowKey = null) => {
    if (rowKey !== null && rowKey !== undefined && rowKey !== '') {
        const all = linesFor(wire);
        if (Array.isArray(all)) {
            return all.findIndex(line => line && String(line.row_key ?? '') === String(rowKey));
        }
    }
    return fallbackIndex;
};
const identityFor = line => Object.fromEntries(identityFields.map(key => [key, line?.[key] ?? null]));
const same = (first, second) => JSON.stringify(first) === JSON.stringify(second);
const error = message => new Error(message);
function stateFor(wire) {
    const key = keyFor(wire);
    if (!queues.has(key)) queues.set(key, {wire, jobs: [], active: null, open: null, blocked: false, failed: [], recoveryOwner: null, recoveryPromise: null, confirmed: new Map()});
    return queues.get(key);
}
function failedTargets(state) {
    return (state.failed || [])
        .filter(job => job.kind === 'quantity')
        .map(job => ({
            rowKey: job.identity?.row_key ?? null,
            index: job.index,
            field: job.field ?? 'quantity',
        }));
}
function announce(state, quantityStep = false) {
    if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent('document-operation-state', {detail: {id: state.wire.$id, quantityStep, busy: isDocumentBusy(state.wire), blocked: state.blocked, recovering: Boolean(state.recoveryPromise), failedTargets: failedTargets(state)}}));
}
export function isDocumentBusy(wire) {
    const state = queues.get(keyFor(wire));
    return Boolean(state && (state.active || state.jobs.length));
}
export function isDocumentBlocked(wire) { return Boolean(queues.get(keyFor(wire))?.blocked); }
// A queue can outlive its modal after a transport failure.
export function hasUnresolvedDocumentOperations(scope = null) {
    for (const state of queues.values()) {
        if (scope && !scope.contains(state.wire.$el)) continue;
        if (state.active || state.jobs.length || state.blocked || state.recoveryPromise) return true;
    }
    return false;
}
function seal(state) {
    const job = state.open;
    if (!job) return;
    clearTimeout(job.timer);
    job.ready = true;
    state.open = null;
}
function settle(job, method, result) { for (const deferred of job.waiters) deferred[method](result); }
function focusSubmissionError(wire) {
    if (typeof window === 'undefined' || !window.requestAnimationFrame) return;
    // Livewire morphing and the caller's saving=false must finish before focus.
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
        const root = wire.$el;
        if (!root?.isConnected) return;
        const field = [...root.querySelectorAll('[aria-invalid=true]')].find(el => el.getClientRects().length && !el.disabled);
        const target = field ?? root.querySelector('[data-form-attention], [data-payment-error]');
        if (target) {
            target.focus();
            target.scrollIntoView({block: 'center', behavior: 'instant'});
            return;
        }
        // A rejected one-step sale moves the sticky footer back into the form.
        const actions = root.querySelector('#invoice-review-error')?.closest('#invoice-actions');
        if (!actions) return;
        const review = actions.querySelector('[data-mobile-confirm]');
        const {activeElement, body} = root.ownerDocument;
        if (activeElement !== body && activeElement !== review) return;
        (review && !review.disabled ? review : actions).focus();
        actions.scrollIntoView({block: 'center', behavior: 'instant'});
    }));
}
function quarantine(state, job, failure) {
    state.blocked = true;
    state.failed = [job];
    seal(state);
    for (const queued of state.jobs.splice(0)) {
        if (queued.kind === 'quantity') state.failed.push(queued);
        settle(queued, 'reject', error('Document operation blocked; review pending quantity changes'));
    }
    settle(job, 'reject', failure);
    announce(state);
}
async function drain(state) {
    if (state.active || state.blocked || !state.jobs[0]?.ready) return;
    const job = state.jobs.shift();
    state.active = job;
    announce(state);
    try {
        let result;
        if (job.kind === 'quantity') {
            const current = lineFor(state.wire, job.index);
            if (!current || !same(identityFor(current), job.identity)) throw error('Line changed; review pending quantity changes');
            const confirmedKey = `${job.identity?.row_key || job.index}:${job.field || 'quantity'}`;
            const confirmed = state.confirmed.get(confirmedKey);
            const expected = confirmed && same(confirmed.identity, job.identity) ? confirmed.quantity : job.expected;
            // A timeout is an ambiguous outcome, not permission to cancel/replay the edit.
            // Keep the actual request active so a late response cannot race recovery.
            job.timeout = setTimeout(() => {
                job.timedOut = true;
                quarantine(state, job, error('Quantity confirmation timed out; wait for the current request before reviewing'));
            }, job.timeoutMs);
            result = await state.wire.batchStepQuantity(job.index, expected, job.identity, [...job.directions], job.field || 'quantity');
            if (!result?.ok || typeof result.quantity !== 'string') throw error(result?.message || 'Quantity change refused; review the line');
            state.confirmed.set(confirmedKey, {identity: job.identity, quantity: result.quantity});
        } else {
            result = await state.wire[job.method](...job.args);
            state.confirmed.clear();
        }
        // Structural mutations resolve their action before Livewire's render
        // callback. Keep FIFO sealed until the keyed rows finish moving.
        if (state.wire.$el?.dataset?.rowMutationBusy === 'true') {
            await new Promise(resolve => state.wire.$el.addEventListener('document-row-mutation-settled', resolve, {once: true}));
        }
        settle(job, 'resolve', result);
    } catch (failure) {
        if (!job.timedOut) quarantine(state, job, failure);
        else settle(job, 'reject', failure);
    } finally {
        clearTimeout(job.timeout);
        state.active = null;
        announce(state);
        if (job.kind !== 'quantity' && ['save', 'saveDraft', 'saveAndConfirm'].includes(job.method)) focusSubmissionError(state.wire);
        if (!state.blocked && !state.jobs.length) queues.delete(keyFor(state.wire));
        else void drain(state);
    }
}
function waiter(job) { return new Promise((resolve, reject) => job.waiters.push({resolve, reject})); }
export function stepExactString(str, direction, quantum = '1', min = '0', max = null) {
    if (typeof quantum === 'boolean') {
        quantum = quantum ? '0.01' : '1';
    }
    str = String(str ?? '').trim();
    if (!str) str = '0';

    const cleanNumber = s => {
        s = String(s ?? '').trim();
        return s === '' ? '0' : s;
    };

    const qStr = cleanNumber(quantum);
    const minStr = cleanNumber(min);
    const maxStr = max !== null && max !== undefined && String(max).trim() !== '' ? cleanNumber(max) : null;

    const getDecimals = s => {
        const dot = s.indexOf('.');
        return dot === -1 ? 0 : s.length - dot - 1;
    };

    const scale = Math.max(getDecimals(str), getDecimals(qStr), getDecimals(minStr), maxStr ? getDecimals(maxStr) : 0);

    const toBigIntScaled = (s, targetScale) => {
        const isNeg = s.startsWith('-');
        if (isNeg) s = s.slice(1);
        const dot = s.indexOf('.');
        let whole = dot === -1 ? s : s.slice(0, dot);
        let frac = dot === -1 ? '' : s.slice(dot + 1);
        if (frac.length < targetScale) {
            frac = frac.padEnd(targetScale, '0');
        } else if (frac.length > targetScale) {
            frac = frac.slice(0, targetScale);
        }
        const combined = (whole || '0') + frac;
        try {
            const b = BigInt(combined);
            return isNeg ? -b : b;
        } catch {
            return 0n;
        }
    };

    const currentVal = toBigIntScaled(str, scale);
    const stepVal = toBigIntScaled(qStr, scale);
    const minVal = toBigIntScaled(minStr, scale);
    const maxVal = maxStr !== null ? toBigIntScaled(maxStr, scale) : null;

    let nextVal = direction === 'up' ? currentVal + stepVal : currentVal - stepVal;
    if (nextVal < minVal) {
        nextVal = minVal;
    }
    if (maxVal !== null && nextVal > maxVal) {
        nextVal = maxVal;
    }

    if (scale === 0) {
        return nextVal.toString();
    }

    const isNeg = nextVal < 0n;
    const absVal = isNeg ? -nextVal : nextVal;
    const padded = absVal.toString().padStart(scale + 1, '0');
    const wholePart = padded.slice(0, padded.length - scale);
    const fracPart = padded.slice(padded.length - scale);
    return `${isNeg ? '-' : ''}${wholePart}.${fracPart}`;
}

export function flushQuantityBatch(wire) {
    const state = queues.get(keyFor(wire));
    if (state) { seal(state); void drain(state); }
}
export function enqueueQuantityStep(wire, index, direction, options = {}) {
    if (wire?.$el?.dataset?.rowMutationBusy === 'true') {
        const status = wire.$el.querySelector('[data-row-mutation-status]');
        if (status) status.textContent = status.dataset.retryLabel;
        return Promise.reject(error('Items are updating; retry after the current change finishes'));
    }
    const requestedIndex = Number.isInteger(index) ? index : Number(index ?? -1);
    const liveIndex = resolveLiveLineIndex(wire, requestedIndex, options.rowKey ?? null);
    if (!wire || !Number.isSafeInteger(liveIndex) || liveIndex < 0 || !['up', 'down'].includes(direction)) return Promise.reject(error('Invalid quantity operation'));
    const state = stateFor(wire);
    if (state.blocked) return Promise.reject(error('Document operation blocked; review pending quantity changes'));
    const line = lineFor(wire, liveIndex);
    const field = options.field || 'quantity';
    const currentQty = line?.[field];
    if (!line || typeof currentQty !== 'string') return Promise.reject(error('Invalid quantity line'));
    const identity = copy(identityFor(line));
    let job = state.open;
    if (!job || job.index !== liveIndex || job.field !== field || !same(job.identity, identity) || job.directions.length >= 100) {
        if (state.jobs.length >= 10) return Promise.reject(error('Document queue full'));
        seal(state);
        job = {kind: 'quantity', field, index: liveIndex, expected: currentQty, identity, directions: [], waiters: [], ready: false, timer: null, created: Date.now(), timeoutMs: Math.min(30000, Math.max(1, Number(options.timeoutMs) || 30000))};
        state.jobs.push(job);
        state.open = job;
    }
    job.directions.push(direction);
    const promise = waiter(job);
    clearTimeout(job.timer);
    const delay = Math.min(150, Math.max(0, options.debounceMs ?? 100), Math.max(0, 300 - (Date.now() - job.created)));
    if (job.directions.length === 100) seal(state);
    else job.timer = setTimeout(() => { if (state.open === job) seal(state); void drain(state); }, delay);
    announce(state, true);
    void drain(state);
    return promise;
}
export function enqueueDocumentOperation(wire, method, args = []) {
    if (wire?.$el?.dataset?.rowMutationBusy === 'true') {
        const status = wire.$el.querySelector('[data-row-mutation-status]');
        if (status) status.textContent = status.dataset.retryLabel;
        return Promise.reject(error('Items are updating; retry after the current change finishes'));
    }
    if (!wire || !allowed.has(method)) return Promise.reject(error('Invalid document operation'));
    const state = stateFor(wire);
    if (state.blocked) return Promise.reject(error('Document operation blocked; review pending quantity changes'));
    if (state.jobs.length >= 10) return Promise.reject(error('Document queue full'));
    seal(state);
    const job = {kind: 'operation', method, args, waiters: [], ready: true};
    const promise = waiter(job);
    state.jobs.push(job);
    announce(state);
    void drain(state);
    return promise;
}
// Explicit recovery never automatically replays an ambiguous request or a queued Save.
// The user first reviews the still-visible confirmed quantity and chooses to discard unconfirmed taps.
export async function resyncDocumentQueue(wire, refreshOnly = false) {
    const state = queues.get(keyFor(wire));
    if (!state?.blocked) return;
    if (state.active || state.jobs.length) throw error('Wait for the current request to finish');
    if (state.recoveryPromise) return state.recoveryPromise;
    // Assign before invoking Livewire so every controller shares the same admission.
    state.recoveryPromise = Promise.resolve().then(async () => {
        if (refreshOnly) await wire.$refresh();
        else await wire.recalculate();
        state.failed = [];
        state.confirmed.clear();
        state.blocked = false;
        state.recoveryOwner = null;
        queues.delete(keyFor(wire));
    }).finally(() => {
        state.recoveryPromise = null;
        announce(state);
    });
    announce(state);
    return state.recoveryPromise;
}
function readStepperMeta(refs, fallback) {
    const dataset = refs?.stepperMeta?.dataset;
    const hasMeta = dataset !== undefined && dataset !== null;
    const quantum = hasMeta && dataset.quantum !== undefined && dataset.quantum !== ''
        ? dataset.quantum
        : fallback.quantum;
    const min = hasMeta && dataset.min !== undefined && dataset.min !== ''
        ? dataset.min
        : fallback.min;
    const max = hasMeta && Object.prototype.hasOwnProperty.call(dataset, 'max')
        ? (dataset.max !== '' ? dataset.max : null)
        : fallback.max;
    const lineIndex = hasMeta && dataset.lineIndex !== undefined && dataset.lineIndex !== '' && Number.isInteger(Number(dataset.lineIndex))
        ? Number(dataset.lineIndex)
        : fallback.index;
    const rowKey = hasMeta && Object.prototype.hasOwnProperty.call(dataset, 'rowKey')
        ? (dataset.rowKey || null)
        : (fallback.rowKey || null);

    return {
        quantum,
        min,
        max,
        lineIndex,
        rowKey,
        signature: `${rowKey ?? ''}|${quantum}|${min}|${max ?? ''}`,
    };
}
export function touchQuantityStepper(wire, config = {}) {
    const fallback = {
        index: Number.isInteger(config.index) ? config.index : Number(config.index ?? 0),
        rowKey: config.rowKey ?? null,
        quantum: config.quantum ?? '1',
        min: config.min ?? '0',
        max: config.max ?? null,
    };
    const field = config.field || 'quantity';
    const baseOptions = { field };
    if (config.debounceMs !== undefined) baseOptions.debounceMs = config.debounceMs;
    if (config.timeoutMs !== undefined) baseOptions.timeoutMs = config.timeoutMs;
    if (fallback.rowKey !== null && fallback.rowKey !== undefined && fallback.rowKey !== '') {
        baseOptions.rowKey = fallback.rowKey;
    }

    return {
        pending: 0,
        failed: false,
        ownFailed: false,
        primaryRecovery: false,
        waitingForRequest: false,
        recovering: false,
        optimisticQty: null,
        confirmedQty: null,
        batchEpoch: 0,
        lastMetaSignature: `${fallback.rowKey ?? ''}|${fallback.quantum}|${fallback.min}|${fallback.max ?? ''}`,
        syncMeta() {
            const meta = readStepperMeta(this.$refs, fallback);
            if (meta.signature !== this.lastMetaSignature) {
                this.lastMetaSignature = meta.signature;
                if (this.pending === 0) {
                    this.optimisticQty = null;
                    this.confirmedQty = null;
                }
            }

            return meta;
        },
        shouldShowRecoveryCard() {
            if (!this.failed || this.waitingForRequest) return false;
            const state = stateFor(wire);
            const meta = this.syncMeta();
            const key = target => JSON.stringify([target.rowKey || Number(target.index), target.field || 'quantity']);
            const first = failedTargets(state)[0];
            const ownKey = key({rowKey: meta.rowKey, index: meta.lineIndex, field});
            state.recoveryOwner ??= first ? key(first) : ownKey;
            return state.recoveryOwner === ownKey;
        },
        tap(direction) {
            if (this.failed || this.recovering) return Promise.resolve();
            if (wire?.$el?.dataset?.rowMutationBusy === 'true') return;
            const input = this.$refs?.qtyInput;
            const meta = this.syncMeta();
            const targetIndex = resolveLiveLineIndex(wire, meta.lineIndex, meta.rowKey || null);
            if (!Number.isSafeInteger(targetIndex) || targetIndex < 0) {
                this.failed = true;
                this.ownFailed = true;
                this.primaryRecovery = true;
                return Promise.reject(error('Line changed; review pending quantity changes'));
            }
            const stepOptions = meta.rowKey ? { ...baseOptions, rowKey: meta.rowKey } : baseOptions;
            this.batchEpoch = (this.batchEpoch || 0) + 1;
            const currentEpoch = this.batchEpoch;
            if (!this.optimisticQty) {
                const currentValue = input ? input.value : '';
                this.optimisticQty = currentValue;
                this.confirmedQty = currentValue;
            }
            this.optimisticQty = stepExactString(
                this.optimisticQty,
                direction,
                meta.quantum,
                meta.min,
                meta.max
            );
            if (input) {
                input.value = this.optimisticQty;
            }
            this.pending++;
            return enqueueQuantityStep(wire, targetIndex, direction, stepOptions)
                .then(result => {
                    if (this.batchEpoch !== currentEpoch) return;
                    if (result && typeof result.quantity === 'string') {
                        this.confirmedQty = result.quantity;
                    }
                })
                .catch(() => {
                    if (this.batchEpoch !== currentEpoch) return;
                    this.failed = true;
                    this.ownFailed = true;
                    this.primaryRecovery = true;
                    if (this.confirmedQty !== null && input) {
                        input.value = this.confirmedQty;
                    }
                })
                .finally(() => {
                    this.pending--;
                    if (this.pending === 0 && this.batchEpoch === currentEpoch) {
                        if (!this.failed && this.confirmedQty !== null && input) {
                            input.value = this.confirmedQty;
                        }
                        this.optimisticQty = null;
                    }
                });
        },
        onInputFocus() {
            if (this.pending > 0) {
                flushQuantityBatch(wire);
            }
        },
        onInputTyped() {
            this.batchEpoch = (this.batchEpoch || 0) + 1;
            this.optimisticQty = null;
            this.confirmedQty = null;
        },
        onOperationState(detail) {
            if (!detail || detail.id == null || detail.id !== wire?.$id) return;
            const meta = this.syncMeta();
            this.waitingForRequest = Boolean(detail.busy);
            this.recovering = Boolean(detail.recovering);
            if (detail.blocked) {
                const targets = Array.isArray(detail.failedTargets) ? detail.failedTargets : [];
                const method = queues.get(keyFor(wire))?.failed[0]?.method;
                // A failed form action locks the stepper without claiming that quantity taps were lost.
                if (!targets.length && ['save', 'saveDraft', 'saveAndConfirm', 'selectSource', 'returnFullRemaining'].includes(method)
                    && wire.$el?.hasAttribute?.('data-document-save-review')) {
                    this.recovering = true;
                    return;
                }
                this.failed = true;
                const matched = targets.some(target => {
                    if ((target.field || 'quantity') !== field) return false;
                    if (meta.rowKey && target.rowKey) return target.rowKey === meta.rowKey;
                    return Number(target.index) === Number(meta.lineIndex);
                });
                if (matched) {
                    this.ownFailed = true;
                }
                if (this.ownFailed) {
                    this.primaryRecovery = true;
                } else if (targets.length === 0) {
                    const scope = wire?.$el && typeof wire.$el.querySelector === 'function'
                        ? wire.$el
                        : (typeof document !== 'undefined' ? document : null);
                    const first = scope?.querySelector?.('[data-touch-stepper]') ?? null;
                    this.primaryRecovery = first === null || this.$el === first || Number(meta.lineIndex) === 0;
                } else {
                    this.primaryRecovery = false;
                }
            } else if (!detail.busy) {
                this.failed = false;
                this.ownFailed = false;
                this.primaryRecovery = false;
            }
        },
        async resync() {
            this.recovering = true;
            try {
                await resyncDocumentQueue(wire);
                this.failed = false;
                this.ownFailed = false;
                this.primaryRecovery = false;
            } catch {
                this.failed = true;
            } finally {
                this.recovering = false;
            }
        },
    };
}
// Livewire 4.4.13 catches fetch failures but reads the body outside that catch.
// Cancel only the affected document request so pending actions reject normally.
export function guardDocumentResponse({ request, onResponse }) {
    if (![...request.messages].some(({ component }) => queues.has(component.id))) return;
    onResponse(({ response }) => {
        if (response.headers.has('X-Livewire-Stream')) return;
        const read = response.text.bind(response);
        response.text = async () => {
            try { return await read(); }
            catch {
                request.cancel();
                return ''; // Livewire checks cancellation immediately after reading.
            }
        };
    });
}

if (typeof window !== 'undefined') {
    const guardRequests = () => window.Livewire?.interceptRequest?.(guardDocumentResponse);
    if (window.Livewire) guardRequests();
    else if (typeof document !== 'undefined') document.addEventListener('livewire:init', guardRequests, { once: true });
    Object.assign(window, {hasUnresolvedDocumentOperations, enqueueDocumentOperation, enqueueQuantityStep, isDocumentBusy, isDocumentBlocked, resyncDocumentQueue, flushQuantityBatch, stepExactString, touchQuantityStepper});
    const register = () => {
        if (window.Alpine && typeof window.Alpine.data === 'function') {
            window.Alpine.data('touchQuantityStepper', touchQuantityStepper);
        }
    };
    if (window.Alpine && typeof window.Alpine.data === 'function') register();
    else if (typeof document !== 'undefined') document.addEventListener('alpine:init', register, { once: true });
}

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { enqueueDocumentOperation, enqueueQuantityStep, isDocumentBlocked, resyncDocumentQueue, touchQuantityStepper } from '../../resources/js/document-operations.js';

const template = readFileSync(new URL('../../resources/views/livewire/pages/purchasing/purchase-form.blade.php', import.meta.url), 'utf8');
const details = readFileSync(new URL('../../resources/views/livewire/pages/purchasing/partials/purchase-details.blade.php', import.meta.url), 'utf8');
const expression = template.match(/x-data="([\s\S]*?)"\n/)[1];

test('shared warehouse summary survives remounts and follows the selection before a commit', () => {
    const defaults = readFileSync(new URL('../../resources/views/components/trade-defaults.blade.php', import.meta.url), 'utf8');
    const label = new vm.Script(defaults.match(/x-text="([^"]+)"/)[1]);
    const state = { $wire: { warehouse_id: 1 }, $el: { dataset: {warehouse: '1', label: 'Store'}, textContent: 'Store' }, $refs: {} };
    assert.equal(label.runInNewContext(state), 'Store');
    state.$refs.location = {
        selectedIndex: 0,
        options: [{ value: '', textContent: 'Select Warehouse' }, { value: '1', textContent: 'Store' }, { value: '2', textContent: '  المخزن  ' }],
    };
    assert.equal(label.runInNewContext(state), 'Store');
    state.$wire.warehouse_id = '2';
    assert.equal(label.runInNewContext(state), 'المخزن');
    state.$el.textContent = 'المخزن';
    state.$wire.warehouse_id = '3';
    assert.equal(label.runInNewContext(state), '');
    state.$wire.warehouse_id = null;
    assert.equal(label.runInNewContext(state), '');
});

function mount() {
    let finishSave;
    let interceptor;
    let commits = 0;
    const timers = new Map();
    const context = {
        $wire: {
            $commit: () => commits++,
            $interceptMessage: (callback) => { interceptor = callback; return () => {}; },
        },
        document: { querySelectorAll: () => [] },
        window: {
            isDocumentBlocked: () => false,
            enqueueDocumentOperation: () => new Promise((resolve) => { finishSave = resolve; }),
        },
        setTimeout: (fn) => { const id = Symbol(); timers.set(id, fn); return id; },
        clearTimeout: (id) => timers.delete(id),
    };
    const state = vm.runInNewContext(`(${expression})`, context);
    state.init();
    return {
        state, context,
        get commits() { return commits; },
        finishSave: () => finishSave(),
        runTimers: () => { for (const fn of [...timers.values()]) fn(); timers.clear(); },
        messageCreated: (...actions) => {
            let send = () => {};
            let success, failure;
            interceptor({ message: { actions: actions.map(name => typeof name === 'string' ? { name } : name) },
                onFailure: fn => { failure = fn; }, onSend: fn => { send = fn; }, onSuccess: fn => { success = fn; } });
            send.fail = () => failure();
            send.respond = effects => {
                let morph = () => {};
                success({ payload: { effects }, onMorphed: fn => { morph = fn; } });
                return morph;
            };
            return send;
        },
    };
}

for (const action of ['draft', 'confirm']) {
    test(`an edit during ${action} save refreshes once after the save becomes idle`, async () => {
        const form = mount();
        if (action === 'draft') form.state.handleSaveDraft();
        else {
            const confirm = template.match(/data-mobile-confirm\b[^>]*x-on:click="([^"]*)"/g) ?? [];
            assert.equal(confirm.length, 1, 'one confirmation control must drive the purchase queue');
            const handler = confirm[0].match(/x-on:click="([^"]*)"/)[1];
            assert.equal(handler, "submitPurchase('saveAndConfirm')");
            vm.runInNewContext(`with (state) { ${handler} }`, { ...form.context, state: form.state });
        }
        form.state.documentBusy = true;
        form.state.schedulePurchasePreview();
        form.runTimers();
        assert.equal(form.commits, 0);
        // The queue announces idle before the caller's promise finally handler.
        form.state.documentBusy = false;
        form.state.flushPendingPreview();
        assert.equal(form.commits, 0);
        form.finishSave();
        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(form.state.saving, false);
        assert.equal(form.state.previewPending, false);
        assert.equal(form.commits, 1);
    });
}

test('waiting offers purchase lookup only for a dispatched save until its reply arrives', async () => {
    const { state, messageCreated, finishSave } = mount();
    const feedback = readFileSync(new URL('../../resources/views/components/draft-operation-feedback.blade.php', import.meta.url), 'utf8');
    const slot = template.match(/<x-draft-operation-feedback>\s*<x-slot:waiting>([\s\S]*?)<\/x-slot:waiting>\s*<\/x-draft-operation-feedback>/)?.[1];
    assert.ok(slot, 'purchase-specific delayed guidance');
    assert.match(feedback, /<div x-show="waiting">\{\{ \$waiting \?\? __\('mobile\.operation_waiting'\) \}\}<\/div>/);
    const partial = readFileSync(new URL('../../resources/views/livewire/pages/purchasing/partials/purchase-lookup.blade.php', import.meta.url), 'utf8');
    assert.match(partial, /@can\('purchasing\.purchase\.view'\)[\s\S]*?route\('purchases\.index'\)[\s\S]*?purchase_entry\.check_purchases[\s\S]*?@else[\s\S]*?purchase_entry\.ask_to_check/);
    const lookup = slot.match(/<div x-show="([^"]+)">[\s\S]*?purchase_entry\.save_waiting[\s\S]*?purchase-lookup/)[1];
    const pending = slot.match(/<p x-show="([^"]+)">.*purchase_entry\.update_waiting/)[1];
    const shown = () => [lookup, pending].map(expr => !!vm.runInNewContext(expr, state));

    state.handleSaveDraft();
    messageCreated('batchStepQuantity')();
    const send = messageCreated('saveDraft');
    assert.deepEqual(shown(), [false, true], 'a queued save has not been sent');
    send();
    assert.deepEqual(shown(), [true, false]);
    assert.equal(state.purchaseBlocked('saveDraft'), true);
    assert.equal(state.purchaseBlocked('saveAndConfirm'), true);
    finishSave();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(state.sentAction, null);
    assert.equal(state.saving, false);
});

for (const [control, action, binding] of [
    ['Save Draft', 'saveDraft', /x-on:click="([^"]+)" aria-keyshortcuts="Control\+s Meta\+s"/],
    ['Ctrl+S', 'saveDraft', /@keydown\.window\.prevent\.ctrl\.s="([^"]+)"/],
    ['Cmd+S', 'saveDraft', /@keydown\.window\.prevent\.meta\.s="([^"]+)"/],
    ['Confirm', 'saveAndConfirm', /data-mobile-confirm\b[^>]*x-on:click="([^"]+)"/],
]) {
    test(control + ' retries the original warehouse after recovery disables its option', async t => {
        const { state, context, messageCreated } = mount();
        const wire = context.$wire;
        let cameraStops = 0;
        const evaluate = (source, detail = {}) => vm.runInNewContext('with (state) { ' + source + ' }',
            { ...context, state, $event: { repeat: false, detail, stopImmediatePropagation: () => cameraStops++ } });
        const warehouse = details.match(/<select id="purchase-warehouse"[\s\S]*?<\/select>/)[0];
        const disabled = warehouse.match(/:disabled="([^"]+)"/)[1];
        const hint = details.match(/id="purchase-warehouse-hint"[^>]*x-show="([^"]+)"/)[1].replace('@js($warehouse_id)', '42');
        const notice = template.match(/id="purchase-retry"[^>]*x-show="([^"]+)"/)?.[1] ?? 'null';
        const aiNotice = readFileSync(new URL('../../resources/views/livewire/ai/unsaved-notice.blade.php', import.meta.url), 'utf8');
        const visibleWhen = template.match(/@include\('livewire\.ai\.unsaved-notice', \['aiNoticeWhen' => '([^']+)'\]\)/)?.[1];
        assert.match(aiNotice, /x-show="\{\{ \$aiNoticeWhen \}\}"/);
        const assistantHidden = () => !evaluate(visibleWhen ?? 'true');
        assert.match(template, /id="purchase-retry"[^>]*>[\s\S]*?@include\('livewire\.pages\.purchasing\.partials\.purchase-lookup'\)\s*<\/div>\s*<x-draft-operation-feedback>/);
        assert.doesNotMatch(template, /camera\.network_error/);
        const locks = [...template.matchAll(/<fieldset\b[^>]*:disabled="([^"]+)"/g)].map(match => match[1]);
        const assertEditorsLocked = locked => assert.deepEqual(locks.map(expr => evaluate(expr)), [locked, locked]);
        const camera = template.match(/@mobile-camera-open\.window\.capture="([^"]+)"/)?.[1] ?? 'undefined';
        const addProduct = template.match(/@keydown\.window\.prevent\.alt\.n="([^"]+)"/)[1];
        let productFocus = 0;
        context.document.getElementById = () => ({ focus: () => productFocus++ });
        const queueState = template.match(/@document-operation-state\.window="([^"]+)"/)[1];
        const other = action === 'saveDraft' ? 'saveAndConfirm' : 'saveDraft';
        const [draftDisabled, confirmDisabled] = [...template.matchAll(/x-bind:disabled="([^"]+)"/g)].map(match => match[1]);
        const calls = [];
        const frames = [];
        const recovery = [];
        context.requestAnimationFrame = fn => frames.push(fn);
        let shown = false;
        const panel = name => ({
            getClientRects: () => shown ? [{}] : [],
            focus: () => recovery.push('focus ' + name),
            scrollIntoView: ({ block, behavior }) => recovery.push([name, block, behavior]),
        });
        const checkRecovery = name => {
            shown = false;
            frames.splice(0).forEach(fn => fn());
            shown = true; // Alpine's x-show has now run.
            frames.splice(0).forEach(fn => fn());
            const expected = name === 'retry' ? ['focus retry'] : [];
            if (name) expected.push([name, 'center', 'instant']);
            assert.deepEqual(recovery.splice(0), expected);
        };
        const lineStatus = { dataset: { retryLabel: 'Wait for items' }, textContent: '' };
        const option = { disabled: false };
        const select = { value: '42', selectedOptions: [option], focus() {}, reportValidity() {} };
        let reviewUnavailable = true;
        Object.assign(context.window, { enqueueDocumentOperation, isDocumentBlocked });
        Object.assign(wire, {
            $id: control, warehouse_id: 42, lines: [{ quantity: '2' }],
            $el: {
                querySelector: selector => ({
                    '#purchase-warehouse': select,
                    '#purchase-retry': panel('retry'),
                    '#purchase-retry + [role=alert]': panel('review'),
                    '[data-row-mutation-status]': lineStatus,
                })[selector] ?? null,
                hasAttribute: name => template.split('x-data=')[0].includes(name),
            },
            async [action]() {
                messageCreated(action)();
                calls.push(this.warehouse_id);
                if (calls.length < 3) throw new Error('Response lost');
                return null; // Known validation response without a redirect.
            },
            async [other]() { calls.push(other); },
            async $refresh() {
                messageCreated('$refresh')();
                if (reviewUnavailable) throw new Error('Form no longer available');
                option.disabled = true;
            },
            async batchStepQuantity() { throw new Error('Quantity rejected'); },
        });
        const stepper = touchQuantityStepper(wire, { index: 0 });
        const previousWindow = globalThis.window;
        t.after(() => {
            if (previousWindow === undefined) delete globalThis.window;
            else globalThis.window = previousWindow;
        });
        globalThis.window = {
            dispatchEvent({ detail }) {
                evaluate(queueState, detail);
                stepper.onOperationState(detail);
            },
        };
        const submit = async () => {
            evaluate(template.match(binding)[1]);
            assert.equal(assistantHidden(), true, 'hide the unsaved claim and corrections during submission or recovery');
            await new Promise(resolve => setImmediate(resolve));
        };

        assert.equal(assistantHidden(), false);
        assertEditorsLocked(false);
        const pending = submit();
        assert.equal(state.sentAction, action);
        assert.equal(evaluate(notice), null);
        assertEditorsLocked(true);
        await pending;
        checkRecovery('retry');
        assertEditorsLocked(true);
        assert.equal(isDocumentBlocked(wire), true);
        assert.equal(evaluate(notice), action);
        assert.equal(assistantHidden(), true);
        assert.equal(evaluate(disabled), true);
        assert.equal(stepper.failed, false);
        assert.equal(stepper.shouldShowRecoveryCard(), false);
        assert.equal(stepper.recovering, true);
        const review = assert.rejects(resyncDocumentQueue(wire, true), /no longer available/);
        const noticeDuringReview = evaluate(notice);
        await review;
        assert.equal(noticeDuringReview, null, 'do not suggest retry while reviewing');
        checkRecovery();
        assert.equal(evaluate(notice), action, 'check purchases even if the review cannot refresh');
        assertEditorsLocked(true);
        assert.equal(evaluate(draftDisabled), true);
        assert.equal(evaluate(confirmDisabled), true);
        await submit();
        assert.deepEqual(calls, [42]);

        reviewUnavailable = false;
        await resyncDocumentQueue(wire, true);
        checkRecovery('retry');
        evaluate(queueState, { id: wire.$id, busy: false, blocked: false });
        checkRecovery();
        assert.equal(assistantHidden(), true, 'refresh cannot resolve an unknown purchase result');
        assert.equal(evaluate(notice), action);
        assertEditorsLocked(true);
        evaluate(addProduct);
        evaluate(camera);
        assert.equal(cameraStops, 1, 'mobile scan cannot reopen the camera after review');
        assert.equal(productFocus, 0, 'Alt+N cannot reopen search after review');
        assert.equal(option.disabled, true);
        assert.equal(evaluate(disabled), true);
        assert.equal(evaluate(hint), false);
        assert.equal(evaluate(draftDisabled), action !== 'saveDraft');
        assert.equal(evaluate(confirmDisabled), action !== 'saveAndConfirm');
        if (action === 'saveAndConfirm') {
            evaluate(template.match(/@keydown\.window\.prevent\.ctrl\.s="([^"]+)"/)[1]);
            evaluate(template.match(/@keydown\.window\.prevent\.meta\.s="([^"]+)"/)[1]);
        } else {
            evaluate(template.match(/data-mobile-confirm\b[^>]*x-on:click="([^"]+)"/)[1]);
        }
        assert.deepEqual(calls, [42], 'review and the other action must not resubmit');

        const retry = submit();
        assert.equal(evaluate(notice), null, 'do not suggest retry while resubmitting');
        await retry;
        assert.equal(evaluate(notice), action, 'a second interruption keeps the original action');
        checkRecovery('retry');
        await resyncDocumentQueue(wire, true);
        checkRecovery('retry');
        assert.equal(evaluate(disabled), true);
        await submit();
        checkRecovery();
        assert.deepEqual(calls, [42, 42, 42]);
        assert.equal(state.sentAction, null);
        assertEditorsLocked(false);
        evaluate(addProduct);
        evaluate(camera);
        assert.equal(cameraStops, 1, 'known validation permits scanning again');
        assert.equal(productFocus, 1, 'known validation permits editing again');
        assert.equal(assistantHidden(), false, 'validation leaves the assistant available for corrections');
        assert.equal(evaluate(notice), null);
        assert.equal(evaluate(disabled), false);
        assert.equal(evaluate(hint), true);
        assert.equal(state.purchaseBlocked(other), false);

        // Creating a message is not sending it. A failed earlier step rejects the queued save.
        messageCreated(action);
        const refused = assert.rejects(enqueueQuantityStep(wire, 0, 'up'), /Quantity rejected/);
        const queued = submit();
        assertEditorsLocked(false);
        await queued;
        await refused;
        checkRecovery('review');
        assert.equal(state.documentBlocked, true);
        assert.equal(assistantHidden(), false, 'a refused step never sent the purchase');
        assert.equal(evaluate(notice), null);
        assert.equal(stepper.shouldShowRecoveryCard(), true);
        assertEditorsLocked(false);
        assert.deepEqual(calls, [42, 42, 42]);
        await resyncDocumentQueue(wire, true);
        assert.equal(state.documentBlocked, false);
        assert.equal(stepper.shouldShowRecoveryCard(), false);
        assert.equal(evaluate(notice), null);
        assert.equal(lineStatus.textContent, '', 'no stale retry alert after quantity review');
        assert.deepEqual(calls, [42, 42, 42], 'review must not replay the queued save');

        context.window.enqueueDocumentOperation = async () => { throw new Error('Document queue full'); };
        await submit();
        checkRecovery();
        assert.equal(lineStatus.textContent, lineStatus.dataset.retryLabel);
        assert.equal(evaluate(notice), null);
        assert.equal(assistantHidden(), false);
    });
}

test('purchase amounts stay hidden through debounce, lookup, older replies and failed requests', () => {
    const { state, messageCreated, runTimers } = mount();
    const stale = () => vm.runInNewContext('(' + template.match(/:class="([^"]*purchase-preview-stale[^"]*)"/)[1] + ')', state)['purchase-preview-stale'];
    assert.equal(stale(), false);
    state.schedulePurchasePreview();
    assert.equal(stale(), true);
    messageCreated('searchSelector').respond({})();
    runTimers();
    const first = messageCreated();
    first();
    assert.equal(stale(), true);
    state.schedulePurchasePreview();
    first.respond({html: 'older'})();
    assert.equal(stale(), true);
    runTimers();
    const failed = messageCreated();
    failed();
    failed.fail();
    assert.equal(state.previewFailed, true);
    const trigger = template.match(/data-retry-purchase-preview[^>]*x-on:click="([^"]+)"/)[1];
    vm.runInNewContext('with (state) { ' + trigger + ' }', {state});
    assert.equal(state.previewFailed, false);
    assert.equal(stale(), true);
    const retry = messageCreated('$refresh');
    retry();
    const render = retry.respond({html: 'latest'});
    assert.equal(stale(), true);
    render();
    assert.equal(stale(), false);
});

test('live purchase choices invalidate amounts before dispatch without scheduling another commit', () => {
    const form = mount();
    const { state, messageCreated, runTimers } = form;
    const change = template.match(/@change\.capture="([^"]+)"/)[1];
    const select = marked => vm.runInNewContext('with (state) { ' + change + ' }', {
        state, $event: { target: { hasAttribute: name => marked && name === 'data-purchase-preview-change' } },
    });
    select(false);
    assert.equal(state.previewRevision, 0);
    select(true);
    const send = messageCreated();
    send();
    assert.notEqual(state.previewRevision, state.renderedRevision);
    runTimers();
    assert.equal(form.commits, 0);
    send.respond({html: 'recalculated'})();
    assert.equal(state.previewRevision, state.renderedRevision);
});

test('an older outgoing message does not discard a newer pending edit', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    const send = form.messageCreated();
    form.state.schedulePurchasePreview();
    send();
    form.runTimers();
    assert.equal(form.commits, 1);
});

test('a renderless vendor or product lookup cannot cancel the pending price preview', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    form.messageCreated('searchSelector')();
    form.runTimers();
    assert.equal(form.commits, 1);
    assert.equal(form.state.previewPending, false);
});

test('a product selection rendering the current price still consumes the pending preview', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    form.messageCreated('quickAddProduct')();
    form.runTimers();
    assert.equal(form.commits, 0);
    assert.equal(form.state.previewPending, false);
});

test('each optimistic purchase step hides old amounts until the final batch morph', () => {
    const { state, messageCreated } = mount();
    const stale = () => vm.runInNewContext('(' + template.match(/:class="([^"]*purchase-preview-stale[^"]*)"/)[1] + ')', state)['purchase-preview-stale'];
    const step = () => state.purchaseQueueState({ busy: true, blocked: false, quantityStep: true });
    step();
    assert.equal(stale(), true);
    const first = messageCreated('batchStepQuantity');
    first();
    step();
    first.respond({html: 'intermediate'})();
    assert.equal(stale(), true);
    const last = messageCreated('batchStepQuantity');
    last();
    state.purchaseQueueState({busy: false, blocked: false});
    assert.equal(stale(), true);
    last.respond({html: 'final'})();
    assert.equal(stale(), false);
    first.fail();
    assert.equal(state.previewFailed, false);
});

test('failed unit commands require explicit reselection, even after a different preview renders', () => {
    const form = mount();
    const { state, messageCreated, context } = form;
    const select = { options: ['', '1', '2'], value: '2' };
    const row = { dataset: { documentRow: 'row-A' }, querySelector: () => select };
    context.$wire.$el = { querySelectorAll: () => [row] };
    context.$wire.lines = [{ row_key: 'row-A', product_unit_id: 1 }];
    const unit = { name: 'changeUnit', params: ['row-A', '2'] };
    state.previewRevision++;
    messageCreated(unit).fail();
    assert.equal(select.value, '');
    assert.equal(state.purchaseBlocked('saveDraft'), true);
    state.retryPurchasePreview();
    assert.equal(form.commits, 0);
    select.value = '1';
    messageCreated('$refresh').respond({html: 'old unit'})();
    assert.equal(select.value, '');
    assert.equal(state.purchaseBlocked('saveAndConfirm'), true);
    select.value = '2';
    state.previewRevision++;
    messageCreated(unit).respond({html: 'exchange rate missing'})();
    assert.equal(select.value, '');
    assert.equal(state.purchaseBlocked('saveAndConfirm'), true);
    select.value = '2';
    context.$wire.lines[0].product_unit_id = 2;
    messageCreated(unit).respond({html: 'unit two'})();
    assert.equal(select.value, '2');
    assert.equal(state.purchaseBlocked('saveAndConfirm'), false);
});

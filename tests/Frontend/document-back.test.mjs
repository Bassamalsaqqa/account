import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const view = path => readFileSync(new URL('../../resources/views/' + path + '.blade.php', import.meta.url), 'utf8');
const back = view('components/document-back');
const click = back.match(/@click="([^"]+)"/)[1];

function editor(page, aiFormToken = null) {
    const purchase = page === 'purchase';
    const returning = page === 'return';
    const source = returning ? view('components/return-editor') : view('livewire/pages/' + (purchase ? 'purchasing/purchase-form' : 'sales/invoice-form'));
    // A populated invoice uses the stepper recovery card. Purchases have a form-level review.
    const recovery = purchase ? view('components/draft-operation-feedback')
        : view('components/touch-quantity-stepper').split('data-stepper-recovery-card')[1];
    let intercept, timeout;
    const status = { dataset: { retryLabel: 'Retry' } };
    const focused = [];
    const wire = {
        $id: 'current', aiFormToken,
        $el: {
            dataset: {},
            querySelector(selector) {
                if (selector === '[data-row-mutation-status]') return status;
                if (selector === '[data-operation-review]' && !/<button[^>]*\bdata-operation-review\b/.test(recovery)) return null;
                if (selector !== '[data-operation-review]' && !(purchase && selector === '#purchase-retry')) return null;
                return { focus: () => focused.push(selector), getClientRects: () => [1], scrollIntoView() {} };
            },
        },
        $interceptMessage(handler) { intercept = handler; return () => {}; },
    };
    const scope = {
        $wire: wire, document: { querySelectorAll: () => [] }, reviewExit: false,
        window: { hasUnresolvedDocumentOperations: () => scope.blocked, isDocumentBlocked: () => scope.blocked },
        requestAnimationFrame: callback => callback(),
        setTimeout: callback => { timeout = callback; },
    };
    const run = code => vm.runInNewContext(code, scope);
    Object.assign(scope, run('(' + source.match(/x-data="([^"]+)"/)[1].replaceAll('&amp;', '&') + ')'));
    scope.init();
    function event(code, extra) {
        scope.$event = { button: 0, preventDefault() { this.defaultPrevented = true; }, ...extra };
        run(code);
        return Boolean(scope.$event.defaultPrevented);
    }
    const handler = name => source.split('@' + name + '="')[1].split('"')[0];
    return {
        scope, focused, status,
        expireDiscard: () => timeout(),
        input: () => event(handler('input')),
        discard: () => event(back.split('data-discard-edits')[1].match(/@click="([^"]+)"/)[1]),
        back: extra => event(click, extra),
        unload: () => event(handler('beforeunload.window')),
        queue(detail) {
            scope.blocked = !!detail.blocked;
            event(handler('document-operation-state.window'), { detail: { id: wire.$id, ...detail } });
        },
        renderAction(name) {
            let render;
            intercept({ message: { actions: [{ name }] }, onSuccess(fn) {
                fn({ payload: { effects: {} }, onRender(callback) { render = callback; } });
            } });
            return () => render?.();
        },
        redirect() {
            intercept({ message: { actions: [] }, onSend() {}, onSuccess(fn) { fn({ payload: { effects: { redirect: '/saved' } } }); } });
        },
    };
}

for (const page of ['sale', 'purchase']) {
    test(page + ' protects adopted Assistant lines before typing and permits a successful redirect', () => {
        assert.equal(editor(page).back(), false);
        const form = editor(page, 'adopted');
        assert.equal(form.back({ ctrlKey: true }), false);
        assert.equal(form.back(), true);
        assert.equal(form.scope.reviewExit, true);
        assert.equal(form.unload(), true);
        form.redirect();
        assert.equal(form.unload(), false);
    });

    test(page + ' blocks Back during row changes and directs interrupted saves to review', () => {
        const form = editor(page);
        form.scope.$wire.$el.dataset.rowMutationBusy = 'true';
        assert.equal(form.back(), true);
        assert.equal(form.unload(), true);
        assert.equal(form.status.textContent, 'Retry');
        delete form.scope.$wire.$el.dataset.rowMutationBusy;
        form.queue({ busy: true });
        assert.equal(form.back(), true);
        assert.equal(form.unload(), true);
        form.queue({ busy: false, blocked: true });
        assert.equal(form.back(), true);
        assert.deepEqual(form.focused, ['[data-operation-review]']);
        assert.equal(form.scope.reviewExit, false);
        assert.equal(form.unload(), true);
        form.queue({ busy: false, blocked: false });
        assert.equal(form.back(), true);
        assert.equal(form.scope.reviewExit, true);
    });
}

test('purchase keeps a failed unchanged submission available after queue review', () => {
    const form = editor('purchase');
    form.queue({ busy: true });
    form.scope.retryAction = 'saveAndConfirm';
    form.queue({ busy: false, blocked: false });
    assert.equal(form.back(), true);
    assert.equal(form.scope.reviewExit, false);
    assert.deepEqual(form.focused, ['#purchase-retry']);
    assert.equal(form.unload(), true);
    form.redirect();
    assert.equal(form.unload(), false);
});

test('return Back reviews edits and explicit discard bypasses only one unload', () => {
    const form = editor('return');
    assert.equal(form.back(), false);
    assert.equal(form.unload(), false);
    form.input();
    assert.equal(form.back(), true);
    assert.equal(form.scope.reviewExit, true);
    assert.equal(form.unload(), true);
    assert.equal(form.discard(), false);
    form.expireDiscard();
    assert.equal(form.unload(), true);
    assert.equal(form.discard(), false);
    assert.equal(form.unload(), false);
    assert.equal(form.unload(), true);
});

test('return quantity operations protect unsaved work through recovery until redirect', () => {
    const form = editor('return');
    form.queue({ busy: true });
    assert.equal(form.back(), true);
    assert.equal(form.scope.reviewExit, false);
    form.queue({ busy: false, blocked: true });
    assert.equal(form.back(), true);
    assert.deepEqual(form.focused, ['[data-operation-review]']);
    assert.equal(form.discard(), true);
    assert.equal(form.unload(), true);
    form.queue({ busy: false, blocked: false });
    assert.equal(form.back(), true);
    assert.equal(form.scope.reviewExit, true);
    form.redirect();
    assert.equal(form.unload(), false);
});

test('interrupted return source locks both selectors until review, without claiming a failed save', async () => {
    const form = editor('return');
    const { scope } = form;
    const requests = [];
    scope.window.enqueueDocumentOperation = async (_wire, name) => {
        requests.push(name);
        form.queue({ busy: false, blocked: true, recovering: false });
        throw Error('lost response');
    };
    const fields = [
        view('livewire/pages/sales/return-form').split('id="sales-return-invoice"')[2].match(/:disabled="([^"]+)"/)[1],
        view('livewire/pages/purchasing/purchase-return-form').split('id="return-source"')[1].match(/x-bind:disabled="([^"]+)"/)[1],
        view('livewire/partials/return-summary').match(/:disabled="([^"]+)"/)[1],
    ];
    scope.$el = { options: [{}, {}] };
    const locked = expected => {
        for (const expression of fields) assert.equal(Boolean(vm.runInNewContext(expression, scope)), expected, expression);
    };
    locked(false);
    scope.run('selectSource', ['transit'], true);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(scope.saving, false);
    assert.equal(scope.operationFailed, false);
    // The queue is outside Alpine. Disablement must survive a refresh of the
    // rendered controls and observe the final event even if busy stays false.
    scope.window.isDocumentBlocked = () => false;
    for (const recovering of [true, false, true]) {
        form.queue({ busy: false, blocked: true, recovering });
        locked(true);
    }
    form.queue({ busy: false, blocked: false, recovering: false });
    locked(false);
    assert.deepEqual(requests, ['selectSource']);
    assert.equal(form.unload(), true);
    scope.run('saveDraft', [], true);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(scope.operationFailed, true);
});

test('sale cancel focuses the restored action after rendering without stealing focus from edits', () => {
    const {scope, renderAction, focused} = editor('sale');
    const render = renderAction('cancelPreview');
    assert.deepEqual(focused, []);
    scope.document.activeElement = scope.document.body = {};
    scope.$wire.$el.querySelector = selector => selector === '#invoice-actions [data-mobile-confirm]'
        ? { focus: () => focused.push('review') } : null;
    render();
    assert.deepEqual(focused, ['review']);
    renderAction('saveDraft')();
    scope.document.activeElement = {tagName: 'INPUT'};
    renderAction('cancelPreview')();
    assert.deepEqual(focused, ['review']);
});

test('a rejected confirmation restores focus only if the preview closes and focus was lost', () => {
    const {scope, renderAction, focused} = editor('sale');
    scope.document.activeElement = scope.document.body = {};
    scope.$wire.$el.querySelector = selector => selector === '#invoice-actions [data-mobile-confirm]'
        ? { focus: () => focused.push('review') } : null;
    scope.$wire.showPreview = true;
    renderAction('confirmPost')();
    assert.deepEqual(focused, []);
    const render = renderAction('confirmPost');
    scope.$wire.showPreview = false;
    render();
    assert.deepEqual(focused, ['review']);
    scope.document.activeElement = {tagName: 'INPUT'};
    renderAction('confirmPost')();
    assert.deepEqual(focused, ['review']);
});

test('rejected review brings the reason and review button into view together', () => {
    const {scope, renderAction, focused} = editor('sale');
    scope.document.activeElement = scope.document.body = {};
    const events = [];
    scope.$wire.$el.querySelector = selector => ({
        '#invoice-actions [data-mobile-confirm]': {focus: () => focused.push('review')},
        '#invoice-review-error': {},
        '#invoice-actions': {scrollIntoView: options => events.push(options.block)},
    })[selector];
    renderAction('confirmPost')();
    assert.deepEqual(focused, ['review']);
    assert.deepEqual(events, ['center']);
    scope.document.activeElement = {tagName: 'INPUT'};
    renderAction('confirmPost')();
    assert.deepEqual(events, ['center']);
});

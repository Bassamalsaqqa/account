import test from 'node:test';
import assert from 'node:assert/strict';
import {captureDialogReturnTarget, restoreDialogReturnTarget, rememberDialogTrigger, watchDialogClose} from '../../resources/js/dialog-focus.js';

function fixture() {
    let calls = 0;
    const trigger = {id: 'preview', isConnected: true, disabled: false, getAttribute: () => null, closest: () => null, getClientRects: () => [1], focus() {calls++; doc.activeElement = this;}};
    const root = {isConnected: true, contains: candidate => candidate === trigger || candidate === replacement};
    const replacement = {...trigger};
    const doc = {body: {}, activeElement: trigger, location: {href: '/catalogs/one'}, getElementById: () => replacement};
    const dialog = {contains: () => false, closest: () => root};
    const saved = captureDialogReturnTarget(dialog, doc);
    doc.activeElement = doc.body;
    const frames = [];
    const frame = callback => frames.push(callback);
    return {doc, trigger, replacement, root, saved, frame, flush: () => {while (frames.length) frames.shift()();}, calls: () => calls};
}

test('dialog focus waits through teardown and finds the stable replacement trigger', () => {
    const f = fixture();
    f.trigger.isConnected = false;
    restoreDialogReturnTarget(f.saved, f.doc, f.frame);
    assert.equal(f.calls(), 0);
    f.flush();
    assert.equal(f.calls(), 1);
    assert.equal(f.doc.activeElement, f.replacement);
});

test('dialog return never steals deliberate focus or crosses navigation/component boundaries', () => {
    for (const change of [f => {f.doc.activeElement = {};}, f => {f.doc.location.href = '/other';}, f => {f.root.isConnected = false;}]) {
        const f = fixture();
        restoreDialogReturnTarget(f.saved, f.doc, f.frame);
        change(f);
        f.flush();
        assert.equal(f.calls(), 0);
    }
});

test('hidden, disabled, inert and removed triggers are not focused', () => {
    for (const change of [f => {f.replacement.disabled = true;}, f => {f.replacement.isConnected = false;}, f => {f.replacement.getClientRects = () => [];}, f => {f.replacement.closest = () => ({});}]) {
        const f = fixture();
        change(f);
        restoreDialogReturnTarget(f.saved, f.doc, f.frame);
        f.flush();
        assert.equal(f.calls(), 0);
    }
});


test('opener captured before loading survives disabled-button blur and initial trap focus', () => {
    for (const trapHasFocus of [false, true]) {
        const f = fixture();
        f.trigger.closest = () => f.root;
        rememberDialogTrigger(f.trigger, f.doc);
        const modalField = {};
        f.doc.activeElement = trapHasFocus ? modalField : f.doc.body;
        const saved = captureDialogReturnTarget({closest: () => f.root, contains: node => node === modalField}, f.doc);
        assert.equal(saved.trigger, f.trigger);
        assert.equal(saved.id, 'preview');
    }
});

test('settlement returns focus to the document balance when Pay disappears', () => {
    const f = fixture();
    f.trigger.dataset = {dialogFallback: 'payment-summary'};
    f.doc.getElementById = id => id === 'payment-summary' ? f.replacement : null;
    restoreDialogReturnTarget(f.saved, f.doc, f.frame);
    f.flush();
    assert.equal(f.doc.activeElement, f.replacement);
});

test('settling the last outstanding row returns focus to the register search', () => {
    const f = fixture();
    f.trigger.dataset = {dialogFallback: 'return-trade-1', dialogEmpty: 'invoices-search'};
    f.doc.getElementById = id => id === 'invoices-search' ? f.replacement : null;
    restoreDialogReturnTarget(f.saved, f.doc, f.frame);
    f.flush();
    assert.equal(f.doc.activeElement, f.replacement);
});

test('return to the updated row before falling back to a register control', () => {
    const f = fixture();
    f.trigger.dataset = {dialogFallback: 'return-trade-1', dialogEmpty: 'invoices-search'};
    f.doc.getElementById = id => id === 'return-trade-1' ? f.replacement : null;
    restoreDialogReturnTarget(f.saved, f.doc, f.frame);
    f.flush();
    assert.equal(f.doc.activeElement, f.replacement);
});

test('a register returning to its last page can focus search after Livewire updates the URL', () => {
    for (const [from, to, page] of [['&page=2', '', '1'], ['&page=2', '&page=1', '1'], ['&page=3', '&page=2', '2']]) {
        const f = fixture();
        const register = 'https://shop.test/invoices?status=outstanding&q=A+B&customer=7';
        f.saved.href = register + from;
        f.doc.location.href = register + to;
        f.root.dataset = {tradePage: page, tradeClampedFrom: new URL(f.saved.href).searchParams.get('page')};
        f.trigger.dataset = {dialogFallback: 'return-trade-1', dialogEmpty: 'invoices-search'};
        f.replacement.id = 'invoices-search';
        f.doc.getElementById = id => id === f.replacement.id ? f.replacement : null;
        restoreDialogReturnTarget(f.saved, f.doc, f.frame);
        f.flush();
        assert.equal(f.doc.activeElement, f.replacement);
    }
});

test('dialog return still respects register navigation, filters, fragments and intentional focus', () => {
    for (const destination of ['/purchases?q=B', '/invoices?q=C', '/invoices?q=B#other', '/invoices?q=B&page=3', '/invoices?q=B']) {
        const f = fixture();
        f.saved.href = 'https://shop.test/invoices?q=B&page=2';
        f.doc.location.href = 'https://shop.test' + destination;
        f.root.dataset = {tradePage: '1', tradeClampedFrom: '2'};
        f.trigger.dataset = {dialogFallback: 'return-trade-1', dialogEmpty: 'invoices-search'};
        if (destination === '/invoices?q=B') f.doc.activeElement = {};
        restoreDialogReturnTarget(f.saved, f.doc, f.frame);
        f.flush();
        assert.equal(f.calls(), 0);
    }
});

test('platform Back uses the normal dialog guard again after a blocked close', () => {
    let watcher, attempts = 0;
    class CloseRequest extends EventTarget {
        constructor() { super(); watcher = this; }
        destroy() { this.destroyed = true; }
    }
    const dialog = {isConnected: true};
    const stop = watchDialogClose(dialog, () => {
        attempts++;
        if (attempts === 3) dialog.isConnected = false;
        return attempts > 1;
    }, CloseRequest);
    const first = watcher;
    first.dispatchEvent(new Event('close'));
    assert.notEqual(watcher, first);
    const second = watcher;
    second.dispatchEvent(new Event('close'));
    // A close request can be accepted but fail on the server. Back must
    // still be handled by the dialog while it is mounted.
    assert.notEqual(watcher, second);
    const third = watcher;
    third.dispatchEvent(new Event('close'));
    assert.equal(watcher, third);
    stop();
    assert.ok(third.destroyed);
    assert.equal(attempts, 3);
    assert.equal(watchDialogClose(dialog, () => {}, null), undefined);
});

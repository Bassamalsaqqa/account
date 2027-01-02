import test from 'node:test';
import assert from 'node:assert/strict';
import {captureRowBindings, captureRowFocus, restoreRowFocus, syncReindexedRowBindings} from '../../resources/js/document-row-focus.js';

function fixture() {
    const row = {contains: el => el === field};
    const root = {contains: el => el === row};
    const doc = {body: {}, activeElement: null};
    const field = {isConnected: true, selectionStart: 2, selectionEnd: 4, selectionDirection: 'backward',
        closest: () => row, focus: () => {doc.activeElement = field;},
        setSelectionRange: (...args) => {field.range = args;}};
    doc.activeElement = field;
    return {row, root, doc, field};
}
test('retained row moved by morph restores active child and selection', () => {
    const {root, doc, field} = fixture();
    const saved = captureRowFocus(root, doc);
    doc.activeElement = doc.body;
    restoreRowFocus(saved, root, doc);
    assert.equal(doc.activeElement, field);
    assert.deepEqual(field.range, [2, 4, 'backward']);
});
test('removed child and deliberate focus elsewhere are left alone', () => {
    const {root, doc, field} = fixture();
    const saved = captureRowFocus(root, doc);
    field.isConnected = false;
    doc.activeElement = doc.body;
    restoreRowFocus(saved, root, doc);
    assert.equal(doc.activeElement, doc.body);
    field.isConnected = true;
    const other = {};
    doc.activeElement = other;
    restoreRowFocus(saved, root, doc);
    assert.equal(doc.activeElement, other);
});
test('newer model edit keeps its value and never restores stale selection', () => {
    const {root, doc, field} = fixture();
    field.value = 'old';
    const saved = captureRowFocus(root, doc);
    field.value = 'newer';
    field._x_model = {get: () => 'newer'};
    restoreRowFocus(saved, root, doc);
    assert.equal(field.value, 'newer');
    assert.equal(field.range, undefined);
});
test('transient blank display recovers only an unchanged final bound string', () => {
    const {root, doc, field} = fixture();
    field.value = 'exact 1.000';
    const saved = captureRowFocus(root, doc);
    field.value = '';
    field._x_model = {get: () => 'exact 1.000'};
    restoreRowFocus(saved, root, doc);
    assert.equal(field.value, 'exact 1.000');
    assert.deepEqual(field.range, [2, 4, 'backward']);
});

test('capture reads each binding and row once, then checks the live binding after render', () => {
    const {root, row, field} = fixture();
    row.dataset = {documentRow: 'retained'};
    let reads = 0;
    let lookups = 0;
    const model = {name: 'wire:model.change', value: 'lines.1.quantity'};
    Object.defineProperty(field, 'attributes', {get() { reads++; return [{name: 'id'}, model]; }});
    field.closest = () => { lookups++; return row; };
    field.value = '12.';
    field._x_model = {get: () => '12.000000000000001'};
    root.querySelectorAll = () => [{attributes: [{name: 'wire:change'}]}, field];
    const saved = captureRowBindings(root);
    assert.equal(saved.length, 1);
    assert.equal(reads, 1);
    assert.equal(lookups, 1);
    syncReindexedRowBindings(saved, root);
    assert.equal(field.value, '12.', 'unchanged binding preserves partial input');
    model.value = 'lines.0.quantity';
    field.value = '';
    syncReindexedRowBindings(saved, root);
    assert.equal(field.value, '12.000000000000001');
    row.dataset.documentRow = 'replacement';
    field.value = 'new';
    syncReindexedRowBindings(saved, root);
    assert.equal(field.value, 'new');
});

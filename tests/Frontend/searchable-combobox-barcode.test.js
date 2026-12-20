import test from 'node:test';
import assert from 'node:assert/strict';
import { searchableCombobox } from '../../resources/js/searchable-combobox.js';

function productPicker(onSelect = 'quickAddProduct') {
    const picker = searchableCombobox({
        type: 'product',
        onSelect,
        extraArgs: onSelect === 'selectProduct' ? ['row-1'] : [],
        resetAfterSelect: onSelect === 'quickAddProduct',
    });
    const calls = [];
    const events = [];
    picker.$dispatch = name => events.push(name);
    picker.$wire = {
        [onSelect]: async (...args) => { calls.push(args); return true; },
    };
    return { picker, calls, events };
}

test('Enter cannot quick-add an unresolved carton barcode as the default piece', async () => {
    const { picker, calls, events } = productPicker();
    const meta = { matched_barcode: 'BOX', matched_unit_id: 9, matched_product_unit_id: null };
    picker.$wire.searchSelector = async () => ({ items: [{ id: '7', label: 'Soap', meta }] });
    picker.query = 'BOX';
    await picker.performSearch();
    picker.handleKeydown({ key: 'Enter', preventDefault() {} });

    assert.deepEqual(calls, []);
    assert.deepEqual(events, []);
    assert.equal(picker.selectedId, null);
    assert.equal(picker.query, 'BOX');
    assert.equal(picker.syncing, false);
    assert.equal(picker.searchFailed, true);

    picker.$wire.searchSelector = async () => ({
        items: [{ id: '7', label: 'Soap', meta: { ...meta, matched_product_unit_id: 17 } }],
    });
    await picker.performSearch();
    assert.equal(picker.searchFailed, false);
    picker.handleKeydown({ key: 'Enter', preventDefault() {} });
    assert.deepEqual(calls, [[7, 17]]);
    assert.deepEqual(events, ['combobox-selected']);
    picker.destroy();
});

test('a stale tap for the same product cannot replace a barcode unit with the default or vice versa', async () => {
    const { picker, calls, events } = productPicker();
    const ordinary = { id: '7', label: 'Soap', meta: {} };
    const carton = { ...ordinary, meta: { matched_barcode: 'BOX', matched_unit_id: 9, matched_product_unit_id: 17 } };
    picker.items = [carton];
    await picker.selectItem(ordinary);
    picker.items = [ordinary];
    await picker.selectItem(carton);
    assert.deepEqual(calls, []);
    assert.deepEqual(events, []);
    picker.destroy();
});

test('line selection refuses incomplete unit mappings before changing the existing row', async () => {
    const { picker, calls, events } = productPicker('selectProduct');
    picker.selectedId = '4';
    picker.selectedLabel = 'Tea';
    picker.query = 'BOX';
    for (const productUnitId of [null, undefined, 0, -1, 1.5]) {
        const meta = { matched_barcode: 'BOX', matched_unit_id: 9, matched_product_unit_id: productUnitId };
        picker.items = [{ id: '7', label: 'Soap', meta }];
        await picker.selectItem(picker.items[0]);
    }
    assert.deepEqual(calls, []);
    assert.deepEqual(events, []);
    assert.equal(picker.selectedId, '4');
    assert.equal(picker.selectedLabel, 'Tea');
    assert.equal(picker.query, 'BOX');
    picker.destroy();
});

test('line selection sends the exact package or permits defaults for bare barcodes and ordinary results', async () => {
    const { picker, calls } = productPicker('selectProduct');
    for (const meta of [
        { matched_barcode: 'BOX', matched_unit_id: 9, matched_product_unit_id: 17 },
        { matched_barcode: 'BARE', matched_unit_id: null, matched_product_unit_id: null },
        { sku: 'SOAP' },
    ]) {
        picker.items = [{ id: '7', label: 'Soap', meta }];
        await picker.selectItem(picker.items[0]);
    }
    assert.deepEqual(calls, [['row-1', 7, 17], ['row-1', 7, null], ['row-1', 7, null]]);
    picker.destroy();
});

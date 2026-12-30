import test from 'node:test';
import assert from 'node:assert/strict';
import { searchableCombobox } from '../../resources/js/searchable-combobox.js';
import { enqueueDocumentOperation, isDocumentBusy, isDocumentBlocked } from '../../resources/js/document-operations.js';

function deferred() {
    let resolve, reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

function createComponent(config = {}) {
    const component = searchableCombobox(config);
    component.$dispatch = () => {};
    component.$nextTick = (fn) => { if (fn) fn(); };
    component.$refs = { searchInput: { focus() {} } };
    component.$watch = () => {};
    if (component.init) {
        component.init();
    }
    return component;
}

test('old first-page response arriving after new input during debounce is discarded', async () => {
    const d1 = deferred();
    const d2 = deferred();
    let callCount = 0;

    const comp = createComponent({
        type: 'customer',
    });

    comp.$wire = {
        searchSelector: async (type, query, selectedId, options) => {
            callCount++;
            if (query === 'first') {
                return d1.promise;
            }
            if (query === 'second') {
                return d2.promise;
            }
            throw new Error(`Unexpected query: ${query}`);
        },
    };

    // User types 'first'
    comp.query = 'first';
    comp.handleInput();

    // Trigger performSearch directly with the generation captured for 'first'
    const firstSearchPromise = comp.performSearch(1, 'first');

    // While first search is pending in-flight, user types 'second'
    comp.query = 'second';
    comp.handleInput();

    // Second search is triggered
    const secondSearchPromise = comp.performSearch(2, 'second');

    // Old first search resolves late with stale items
    d1.resolve({
        generation: 1,
        items: [{ id: 101, label: 'Customer Stale' }],
        has_more: false,
        next_cursor: null,
    });
    await firstSearchPromise;

    // Component must NOT show stale first search items
    assert.deepEqual(comp.items, []);

    // New second search resolves
    d2.resolve({
        generation: 2,
        items: [{ id: 202, label: 'Customer Fresh' }],
        has_more: false,
        next_cursor: null,
    });
    await secondSearchPromise;

    // Component state reflects fresh search
    assert.equal(comp.items.length, 1);
    assert.equal(comp.items[0].id, 202);
    assert.equal(comp.items[0].label, 'Customer Fresh');
    assert.equal(comp.open, true);
});

test('old paging response arriving during debounce and clear is discarded and does not reopen', async () => {
    const dPage2 = deferred();

    const comp = createComponent({
        type: 'product',
        options: [{ id: 1, label: 'Product 1' }],
    });

    comp.hasMore = true;
    comp.nextCursor = 'valid-cursor-token';
    comp.open = true;

    comp.$wire = {
        searchSelector: async (type, query, selectedId, options) => {
            if (options.cursor) {
                return dPage2.promise;
            }
            return { generation: options.generation, items: [], has_more: false };
        },
    };

    // Start loading second page (in flight)
    const loadMorePromise = comp.loadMore();
    assert.equal(comp.loadingMore, true);

    // User types into input during debounce, then clicks clear
    comp.query = 'prod';
    comp.handleInput();
    await comp.clear();

    // After clear, state must be cleanly reset
    assert.deepEqual(comp.items, []);
    assert.equal(comp.open, false);
    assert.equal(comp.selectedId, null);
    assert.equal(comp.hasMore, false);
    assert.equal(comp.nextCursor, null);

    // In-flight paging resolves late
    dPage2.resolve({
        generation: 0,
        items: [{ id: 2, label: 'Product 2' }],
        has_more: false,
        next_cursor: null,
    });
    await loadMorePromise;

    // Component state must remain cleared and closed; no stale items resurrected
    assert.deepEqual(comp.items, []);
    assert.equal(comp.open, false);
    assert.equal(comp.hasMore, false);
    assert.equal(comp.loadingMore, false);
});

test('second page append deduplicates existing items and preserves pagination order', async () => {
    const dPage2 = deferred();

    const comp = createComponent({
        type: 'product',
    });

    comp.items = [
        { id: 10, label: 'Widget A' },
        { id: 20, label: 'Widget B' },
    ];
    comp.hasMore = true;
    comp.nextCursor = 'token-page-2';
    comp.open = true;

    comp.$wire = {
        searchSelector: async (type, query, selectedId, options) => {
            assert.equal(options.cursor, 'token-page-2');
            return dPage2.promise;
        },
    };

    const loadMorePromise = comp.loadMore();

    // Page 2 returns an overlapping record (id 20) and a new record (id 30)
    dPage2.resolve({
        generation: 0,
        items: [
            { id: 20, label: 'Widget B' },
            { id: 30, label: 'Widget C' },
        ],
        has_more: true,
        next_cursor: 'token-page-3',
    });

    await loadMorePromise;

    // Duplicate item 20 must NOT be appended twice
    assert.equal(comp.items.length, 3);
    assert.deepEqual(comp.items.map(i => i.id), [10, 20, 30]);
    assert.equal(comp.hasMore, true);
    assert.equal(comp.nextCursor, 'token-page-3');
    assert.equal(comp.loadingMore, false);
});

test('company scope change invalidates generation and discards previous results', async () => {
    const dSearch = deferred();

    const comp = createComponent({
        type: 'customer',
    });
    comp.currentCompanyId = 1;

    comp.$wire = {
        searchSelector: async () => dSearch.promise,
    };

    comp.query = 'Acme';
    comp.handleInput();
    const searchPromise = comp.performSearch(1, 'Acme');

    // Switch company while search is pending
    comp.setCompany(2);

    assert.deepEqual(comp.items, []);
    assert.equal(comp.open, false);

    // Stale company search resolves
    dSearch.resolve({
        generation: 1,
        company_id: 1,
        items: [{ id: 99, label: 'Acme Old Company' }],
        has_more: false,
    });
    await searchPromise;

    // Results rejected because company/generation changed
    assert.deepEqual(comp.items, []);
    assert.equal(comp.open, false);
});

test('changed query immediately removes old rows and refuses stale selection', async () => {
    let selections = 0;
    const oldItem = { id: 123, label: 'Old query customer' };
    const comp = createComponent({ type: 'customer', onSelect: 'choose' });
    comp.$wire = { choose: async () => { selections++; } };
    comp.items = [oldItem];
    comp.activeIndex = 0;
    comp.hasMore = true;
    comp.query = 'new query';
    comp.handleInput();
    assert.deepEqual(comp.items, []);
    assert.equal(comp.activeIndex, -1);
    assert.equal(comp.hasMore, false);
    await comp.selectItem(oldItem);
    assert.equal(selections, 0);
    assert.equal(comp.selectedId, null);
    comp.setCompany(null); // Cancels the pending debounce without starting a request.
});

test('Livewire absent-property function proxies do not block search; real busy flags do', () => {
    const comp = createComponent();
    comp.$wire = { documentBusy: () => {}, saving: () => {} };
    assert.equal(comp.isBlocked(), false);
    comp.$wire.documentBusy = true;
    assert.equal(comp.isBlocked(), true);
    comp.$wire.documentBusy = false;
    comp.$wire.saving = true;
    assert.equal(comp.isBlocked(), true);
});

test('selectItem immediately sets truthful label, closes listbox, and marks syncing before server resolution', async () => {
    const dServer = deferred();
    const item = { id: 42, label: 'Widget Super', meta: { matched_product_unit_id: 7 } };
    let dispatched = [];

    const comp = createComponent({
        type: 'product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item],
    });
    comp.$dispatch = (event, detail) => { dispatched.push({ event, detail }); };
    comp.$wire = {
        selectProduct: async (lineIndex, productId, unitId) => {
            assert.equal(lineIndex, 0);
            assert.equal(productId, 42);
            assert.equal(unitId, 7);
            return dServer.promise;
        },
    };

    comp.open = true;
    comp.query = 'wid';

    // Call selectItem - MUST NOT await yet!
    const selectPromise = comp.selectItem(item);

    // Immediate truthful state check: 0ms presentation before server finishes
    assert.equal(comp.selectedId, '42');
    assert.equal(comp.selectedLabel, 'Widget Super');
    assert.equal(comp.query, 'Widget Super');
    assert.equal(comp.open, false);
    assert.equal(comp.syncing, true);
    assert.equal(dispatched.length, 1);
    assert.equal(dispatched[0].event, 'combobox-selected');
    assert.equal(dispatched[0].detail.value, 42);

    // Server finishes with success
    dServer.resolve(true);
    await selectPromise;

    // State confirmed, syncing cleared
    assert.equal(comp.selectedId, '42');
    assert.equal(comp.selectedLabel, 'Widget Super');
    assert.equal(comp.query, 'Widget Super');
    assert.equal(comp.syncing, false);
    assert.equal(comp.failed, false);
});

test('selectItem rolls back to previous truthful state if server rejects with false', async () => {
    const dServer = deferred();
    const item = { id: 88, label: 'Rejected Product' };

    const comp = createComponent({
        type: 'product',
        value: '10',
        label: 'Initial Product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item, { id: 10, label: 'Initial Product' }],
    });
    comp.$wire = {
        selectProduct: async () => dServer.promise,
    };

    comp.open = true;
    const selectPromise = comp.selectItem(item);

    // Immediate optimistic presentation
    assert.equal(comp.selectedId, '88');
    assert.equal(comp.selectedLabel, 'Rejected Product');
    assert.equal(comp.open, false);

    // Server rejects
    dServer.resolve(false);
    await selectPromise;

    // State cleanly rolled back to previous truthful value
    assert.equal(comp.selectedId, '10');
    assert.equal(comp.selectedLabel, 'Initial Product');
    assert.equal(comp.query, 'Initial Product');
    assert.equal(comp.failed, true);
    assert.equal(comp.syncing, false);
});

test('selectItem rolls back to previous truthful state if server throws error', async () => {
    const dServer = deferred();
    const item = { id: 99, label: 'Error Product' };

    const comp = createComponent({
        type: 'product',
        value: '5',
        label: 'Safe Product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item],
    });
    comp.$wire = {
        selectProduct: async () => dServer.promise,
    };

    const selectPromise = comp.selectItem(item);
    assert.equal(comp.selectedId, '99');

    // Server network error
    dServer.reject(new Error('Network disconnect'));
    await selectPromise;

    // Rolled back
    assert.equal(comp.selectedId, '5');
    assert.equal(comp.selectedLabel, 'Safe Product');
    assert.equal(comp.query, 'Safe Product');
    assert.equal(comp.failed, true);
    assert.equal(comp.syncing, false);
});

test('clear immediately blanks query and resets selection, rolling back if server rejects', async () => {
    const dServer = deferred();
    let clearEvents = 0;

    const comp = createComponent({
        type: 'customer',
        value: '50',
        label: 'Customer Fifty',
        onSelect: 'selectCustomer',
        extraArgs: [],
    });
    comp.$dispatch = (event) => { if (event === 'combobox-cleared') clearEvents++; };
    comp.$wire = {
        selectCustomer: async () => dServer.promise,
    };

    const clearPromise = comp.clear();

    // Immediate clear
    assert.equal(comp.selectedId, null);
    assert.equal(comp.selectedLabel, '');
    assert.equal(comp.query, '');
    assert.equal(comp.syncing, true);
    assert.equal(clearEvents, 1);

    // Server rejects clear
    dServer.resolve(false);
    await clearPromise;

    // Rolled back to Customer Fifty
    assert.equal(comp.selectedId, '50');
    assert.equal(comp.selectedLabel, 'Customer Fifty');
    assert.equal(comp.query, 'Customer Fifty');
    assert.equal(comp.failed, true);
    assert.equal(comp.syncing, false);
});

test('pending selection serializes clicks and rejection restores only the confirmed choice', async () => {
    const request = deferred();
    const first = { id: 1, label: 'First' };
    const second = { id: 2, label: 'Second' };
    const comp = createComponent({ type: 'product', value: '9', label: 'Confirmed', onSelect: 'selectProduct', options: [first, second] });
    let calls = 0;
    comp.$wire = { selectProduct: () => { calls++; return request.promise; } };
    const pending = comp.selectItem(first);
    await comp.selectItem(second);
    await comp.clear();
    assert.equal(calls, 1);
    assert.equal(comp.selectedId, '1');
    request.resolve(false);
    await pending;
    assert.equal(comp.selectedId, '9');
    assert.equal(comp.selectedLabel, 'Confirmed');
    assert.equal(comp.syncing, false);
    assert.equal(comp.failed, true);
});

test('after selection confirmation another choice can dispatch normally', async () => {
    const first = { id: 10, label: 'First' };
    const second = { id: 20, label: 'Second' };
    const comp = createComponent({ type: 'product', onSelect: 'selectProduct', options: [first, second] });
    const calls = [];
    comp.$wire = { selectProduct: async (...args) => { calls.push(args); return true; } };
    await comp.selectItem(first);
    await comp.selectItem(second);
    assert.equal(calls.length, 2);
    assert.equal(comp.selectedId, '20');
    assert.equal(comp.syncing, false);
});

test('clear focus return suppresses accidental search; intentional focus still searches without stranding syncing', async () => {
    const dServer = deferred();
    const dSearch = deferred();

    const comp = createComponent({
        type: 'customer',
        value: '50',
        label: 'Customer Fifty',
        onSelect: 'selectCustomer',
        extraArgs: [],
    });

    let searchCount = 0;
    comp.$wire = {
        selectCustomer: async () => dServer.promise,
        searchSelector: async () => {
            searchCount++;
            return dSearch.promise;
        },
    };

    // When clear() focuses searchInput, simulate @focus -> handleFocus()
    comp.$refs.searchInput.focus = () => {
        comp.handleFocus();
    };

    const clearPromise = comp.clear();

    assert.equal(comp.selectedId, null);
    assert.equal(comp.syncing, true);
    assert.equal(comp.searching, false);
    assert.equal(searchCount, 0);
    assert.equal(comp.open, false);

    // A subsequent deliberate user focus may browse while clear is in flight.
    comp.handleFocus();
    assert.equal(comp.searching, true);
    assert.equal(searchCount, 1);

    // Server clears selection successfully
    dServer.resolve(true);
    await clearPromise;

    // Syncing MUST be cleared to false even though handleFocus/performSearch incremented search generation
    assert.equal(comp.syncing, false);
    assert.equal(comp.selectedId, null);
    assert.equal(comp.selectedLabel, '');

    dSearch.resolve({ generation: 1, items: [{ id: 100, label: 'Customer Hundred' }] });
    await Promise.resolve();

    assert.equal(comp.syncing, false);
});

test('search while selectionpending: performSearch does not overwrite pending selection label and resolves syncing cleanly', async () => {
    const dSelect = deferred();
    const dSearch = deferred();
    const item = { id: 42, label: 'Widget Super', meta: { matched_product_unit_id: 7 } };

    const comp = createComponent({
        type: 'product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item],
    });

    comp.$wire = {
        selectProduct: async () => dSelect.promise,
        searchSelector: async () => dSearch.promise,
    };

    // User selects item
    const selectPromise = comp.selectItem(item);
    assert.equal(comp.selectedId, '42');
    assert.equal(comp.selectedLabel, 'Widget Super');
    assert.equal(comp.syncing, true);

    // While selection is pending, performSearch runs (e.g. user input / focus)
    const searchPromise = comp.performSearch();
    assert.equal(comp.searching, true);
    assert.equal(comp.syncing, true);

    // Search resolves with a different selected_item
    dSearch.resolve({
        generation: 2,
        items: [{ id: 42, label: 'Outdated Server Name' }],
        selected_item: { id: 42, label: 'Outdated Server Name' },
    });
    await searchPromise;

    // Pending selection label must NOT be overwritten while syncing!
    assert.equal(comp.selectedLabel, 'Widget Super');

    // Server selection completes
    dSelect.resolve(true);
    await selectPromise;

    assert.equal(comp.selectedId, '42');
    assert.equal(comp.selectedLabel, 'Widget Super');
    assert.equal(comp.syncing, false);
    assert.equal(comp.failed, false);
});

test('stale modelwatch while selectionpending: incoming wireModel watch does not revert newer choice', async () => {
    const dSelect = deferred();
    const item1 = { id: 10, label: 'Old Product' };
    const item2 = { id: 20, label: 'New Choice' };

    let wireWatchHandler = null;
    const comp = searchableCombobox({
        type: 'product',
        wireModel: 'product_id',
        value: '10',
        label: 'Old Product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item1, item2],
    });

    comp.$dispatch = () => {};
    comp.$nextTick = (fn) => { if (fn) fn(); };
    comp.$refs = { searchInput: { focus() {} } };
    comp.$watch = () => {};
    comp.$wire = {
        get: () => '10',
        set: () => {},
        $set: async () => {},
        $watch: (prop, handler) => {
            if (prop === 'product_id') wireWatchHandler = handler;
        },
        selectProduct: async () => dSelect.promise,
    };
    comp.init();

    assert.equal(comp.selectedId, '10');

    // User clicks New Choice
    const selectPromise = comp.selectItem(item2);
    assert.equal(comp.selectedId, '20');
    assert.equal(comp.selectedLabel, 'New Choice');
    assert.equal(comp.syncing, true);

    // Livewire emits an older model value while selection is in flight
    assert.ok(wireWatchHandler);
    wireWatchHandler('10');

    // Choice must NOT be reverted
    assert.equal(comp.selectedId, '20');
    assert.equal(comp.selectedLabel, 'New Choice');

    // Server resolves
    dSelect.resolve(true);
    await selectPromise;

    assert.equal(comp.selectedId, '20');
    assert.equal(comp.selectedLabel, 'New Choice');
    assert.equal(comp.syncing, false);
});

test('initwatch/focus interleaving: fallback search on initwatch does not invalidate concurrent focus search', async () => {
    const dLookup = deferred();
    const dFocusSearch = deferred();

    let wireWatchHandler = null;
    const comp = searchableCombobox({
        type: 'customer',
        wireModel: 'customer_id',
        value: '77',
        label: '',
        options: [],
    });

    comp.$dispatch = () => {};
    comp.$nextTick = (fn) => { if (fn) fn(); };
    comp.$refs = { searchInput: { focus() {} } };
    comp.$watch = () => {};
    comp.$wire = {
        get: () => '77',
        set: () => {},
        $watch: (prop, handler) => {
            if (prop === 'customer_id') wireWatchHandler = handler;
        },
        searchSelector: async (type, query, selectedId, options) => {
            if (options && options.limit === 1) {
                return dLookup.promise;
            }
            return dFocusSearch.promise;
        },
    };
    comp.init();

    // Trigger initwatch
    if (wireWatchHandler) {
        wireWatchHandler('77');
    }

    // Concurrently trigger focus search
    comp.handleFocus();
    assert.equal(comp.open, true);
    assert.equal(comp.searching, true);

    // Lookup resolves
    dLookup.resolve({
        generation: 0,
        selected_item: { id: 77, label: 'Customer Seventy Seven' },
    });
    await new Promise(r => setTimeout(r, 0));

    assert.equal(comp.selectedLabel, 'Customer Seventy Seven');

    // Focus search resolves
    dFocusSearch.resolve({
        generation: 1,
        items: [{ id: 77, label: 'Customer Seventy Seven' }, { id: 78, label: 'Customer 78' }],
    });
    await new Promise(r => setTimeout(r, 0));

    assert.equal(comp.items.length, 2);
    assert.equal(comp.selectedLabel, 'Customer Seventy Seven');
    assert.equal(comp.syncing, false);
    assert.equal(comp.failed, false);
});

test('scopechange invalidates pending selection and prevents stale rollback across companies', async () => {
    const dSelect = deferred();
    const item = { id: 99, label: 'Company A Item' };

    const comp = createComponent({
        type: 'product',
        onSelect: 'selectProduct',
        extraArgs: [0],
        options: [item],
    });

    comp.$wire = {
        selectProduct: async () => dSelect.promise,
    };

    // User selects item
    const selectPromise = comp.selectItem(item);
    assert.equal(comp.selectedId, '99');
    assert.equal(comp.syncing, true);

    // Company switches before server responds
    comp.setCompany(2);
    assert.equal(comp.currentCompanyId, 2);
    assert.equal(comp.syncing, false);

    // Late rejection arrives from old company
    dSelect.resolve(false);
    await selectPromise;

    // Discarded; does not trigger rollback or failed state for new company
    assert.equal(comp.failed, false);
    assert.equal(comp.syncing, false);
});

test('one typed quick-add match takes Enter without an arrow, never IME confirmation or stale input', async () => {
    const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct', resetAfterSelect: true });
    const calls = [];
    picker.$wire = {
        searchSelector: async () => ({ items: [{ id: '7', label: 'صابون', meta: {} }], has_more: false }),
        quickAddProduct: async id => { calls.push(String(id)); return true; },
    };
    picker.query = 'صابون';
    await picker.performSearch();
    assert.equal(picker.activeId, picker.optionId(picker.items[0]));
    const enter = { key: 'Enter', preventDefault() {} };
    picker.handleKeydown({ ...enter, isComposing: true });
    picker.handleKeydown({ ...enter, keyCode: 229 });
    picker.query = 'Soap';
    picker.handleInput();
    picker.handleKeydown(enter);
    assert.deepEqual(calls, []);
    await picker.performSearch();
    picker.handleKeydown(enter);
    assert.deepEqual(calls, ['7']);
});

test('browse, paged results, ambiguous matches and ordinary selectors require explicit selection', async () => {
    for (const [query, count, more, action] of [
        ['', 1, false, 'quickAddProduct'], ['a', 1, true, 'quickAddProduct'],
        ['a', 2, false, 'quickAddProduct'], ['a', 1, false, 'selectProduct'],
    ]) {
        const picker = createComponent({ type: 'product', onSelect: action });
        picker.$wire = { searchSelector: async () => ({
            items: Array.from({ length: count }, (_, i) => ({ id: String(i), label: 'Item ' + i })), has_more: more,
        }) };
        picker.query = query;
        await picker.performSearch();
        assert.equal(picker.activeIndex, -1);
        assert.equal(picker.activeId, null);
        picker.closeOverlay();
    }
});

test('pasting a code replaces pending typing with one immediate lookup', async () => {
    const picker = createComponent({ type: 'product' });
    const terms = [];
    picker.$wire = {
        searchSelector: async (_, term) => {
            terms.push(term);
            return { items: [{ id: '7', label: term }] };
        },
    };
    picker.query = 'P';
    picker.handleInput({ inputType: 'insertText' });
    assert.deepEqual(terms, []);
    picker.query = 'PRD-OIL-01';
    await picker.handleInput({ inputType: 'insertFromPaste' });
    assert.deepEqual(terms, ['PRD-OIL-01']);
    assert.equal(picker.items[0].label, picker.query);
    assert.equal(picker.pendingDebounce, false);
    picker.closeOverlay();
});

test('desktop Tab and Shift+Tab never add even a deliberately highlighted product', async () => {
    for (const shiftKey of [false, true]) {
        const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct', resetAfterSelect: true });
        const added = [];
        picker.$wire = {
            searchSelector: async () => ({ items: [{ id: '7', label: 'Soap' }], has_more: false }),
            quickAddProduct: async id => { added.push(String(id)); return true; },
        };
        picker.query = 'Soap';
        await picker.performSearch();
        assert.equal(picker.activeIndex, 0);
        picker.handleKeydown({ key: 'Tab', shiftKey, preventDefault() { assert.fail('Leave native focus movement intact'); } });
        assert.equal(picker.open, false);
        assert.deepEqual(added, []);

        picker.query = 'Soap';
        await picker.performSearch();
        picker.handleKeydown({ key: 'ArrowDown', preventDefault() {} });
        assert.equal(picker.automaticHighlight, false);
        picker.handleKeydown({ key: 'Tab', shiftKey, preventDefault() { assert.fail('Tab must move focus'); } });
        assert.deepEqual(added, []);
        assert.equal(picker.open, false);

        picker.query = 'Soap';
        await picker.performSearch();
        if (shiftKey) picker.handleKeydown({ key: 'ArrowDown', preventDefault() {} });
        picker.handleKeydown({ key: 'Enter', preventDefault() {} });
        assert.deepEqual(added, ['7']);
    }
});

test('quick-add resumes only the latest focused search after a row clears, without adding', async () => {
    const root = new EventTarget();
    root.dataset = { rowMutationBusy: 'true' };
    const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct' });
    const input = picker.$refs.searchInput;
    input.ownerDocument = { activeElement: input };
    const calls = [];
    picker.$wire = {
        $el: root,
        searchSelector: async (_, query) => { calls.push(query); return { items: [{ id: 1, label: 'Oil' }] }; },
        quickAddProduct: () => assert.fail('selection requires an explicit action'),
    };
    picker.items = [{ id: 2, label: 'Old' }];
    for (const query of ['PRD', 'PRD-OIL']) {
        picker.query = query;
        picker.handleInput({ target: input });
    }
    assert.deepEqual(picker.items, []);
    assert.deepEqual(calls, []);
    delete root.dataset.rowMutationBusy;
    root.dispatchEvent(new Event('document-row-mutation-settled'));
    await new Promise(resolve => setTimeout(resolve, 200));
    assert.deepEqual(calls, ['PRD-OIL']);
    assert.equal(picker.open, true);
    assert.equal(picker.selectedId, null);
    picker.destroy();
});

test('a deferred quick-add search cannot reopen after blur, scope change or teardown', () => {
    for (const cancel of ['blur', 'company', 'destroy']) {
        const root = new EventTarget();
        root.dataset = { rowMutationBusy: 'true' };
        const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct' });
        picker.$wire = { $el: root };
        const input = picker.$refs.searchInput;
        input.ownerDocument = { activeElement: input };
        picker.query = 'Oil';
        picker.handleInput({ target: input });
        if (cancel === 'blur') input.ownerDocument.activeElement = null;
        if (cancel === 'company') picker.setCompany(2);
        if (cancel === 'destroy') picker.destroy();
        delete root.dataset.rowMutationBusy;
        root.dispatchEvent(new Event('document-row-mutation-settled'));
        assert.equal(picker.open, false);
        assert.equal(picker.pendingDebounce, false);
        if (cancel !== 'destroy') picker.destroy();
    }
});

test('quick-add initial input replaces empty browse; keyboard browsing and dismissal still work', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    for (const action of ['type', 'paste', 'escape', 'browse', 'destroy']) {
        const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct', resetAfterSelect: true });
        const terms = [];
        picker.$wire = {
            searchSelector: async (_, term) => {
                terms.push(term);
                return { items: [{ id: '7', label: 'ST-301' }] };
            },
        };
        const key = key => picker.handleKeydown({ key, preventDefault() {} });
        if (action === 'browse') key('ArrowDown');
        else picker.handleFocus();
        assert.equal(picker.open, true);
        if (action === 'type' || action === 'paste') {
            picker.query = 'ST-301';
            await picker.handleInput({ inputType: action === 'type' ? 'insertText' : 'insertFromPaste' });
            assert.deepEqual(terms, action === 'type' ? [] : ['ST-301']);
        } else if (action === 'escape') key('Escape');
        else if (action === 'destroy') picker.destroy();
        t.mock.timers.tick(200);
        await Promise.resolve();
        assert.deepEqual(terms, { type: ['ST-301'], paste: ['ST-301'], browse: [''] }[action] ?? [], action);
        assert.equal(picker.pendingDebounce, false);
        if (action !== 'destroy') picker.closeOverlay();
    }
});

test('reopening a blank quick-add never offers a carton from the previous code', async () => {
    const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct', resetAfterSelect: true });
    const adds = [];
    picker.$wire = {
        searchSelector: async (_, term) => term
            ? { items: [{ id: 7, label: 'Carton', unit_id: 17 }], has_more: true, next_cursor: 'old' }
            : { items: [] },
        quickAddProduct: async (...args) => { adds.push(args); return true; },
    };
    picker.query = 'CARTON-7';
    await picker.performSearch();
    assert.equal(picker.items.length, 1);
    picker.closeOverlay();
    picker.handleFocus();
    for (const key of ['ArrowDown', 'Enter']) picker.handleKeydown({ key, preventDefault() {} });
    assert.deepEqual(adds, []);
    assert.deepEqual(picker.items, []);
    assert.equal(picker.hasMore, false);
    assert.equal(picker.nextCursor, null);
    picker.destroy();
});

test('only a still-open quick-add resumes an initial browse after a row mutation', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    for (const action of ['resume', 'close', 'scope', 'destroy']) {
        const root = new EventTarget();
        root.dataset = {};
        const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct' });
        const terms = [];
        picker.$wire = { $el: root, searchSelector: async (_, term) => { terms.push(term); return { items: [] }; } };
        picker.handleFocus();
        root.dataset.rowMutationBusy = 'true';
        t.mock.timers.tick(100);
        assert.deepEqual(terms, []);
        if (action === 'close') picker.closeOverlay();
        if (action === 'scope') picker.setCompany(2);
        if (action === 'destroy') picker.destroy();
        delete root.dataset.rowMutationBusy;
        root.dispatchEvent(new Event('document-row-mutation-settled'));
        assert.deepEqual(terms, action === 'resume' ? [''] : [], action);
        if (action !== 'destroy') picker.destroy();
    }
});

test('fresh browse waits for its document queue even after the row lock clears', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const previous = globalThis.window;
    globalThis.window = Object.assign(new EventTarget(), { isDocumentBusy, isDocumentBlocked });
    t.after(() => { if (previous === undefined) delete globalThis.window; else globalThis.window = previous; });
    for (const method of ['addLine', 'saveDraft']) {
        const root = Object.assign(new EventTarget(), { dataset: {} });
        const picker = createComponent({ type: 'product', onSelect: 'quickAddProduct' });
        const terms = [];
        const job = deferred();
        const wire = picker.$wire = {
            $id: 'browse-' + method, $el: root,
            [method]: () => job.promise,
            searchSelector: async (_, term) => { terms.push(term); return { items: [] }; },
        };
        picker.handleFocus();
        const completion = enqueueDocumentOperation(wire, method);
        if (method === 'addLine') root.dataset.rowMutationBusy = 'true';
        t.mock.timers.tick(100);
        assert.deepEqual(terms, []);
        window.dispatchEvent(new CustomEvent('document-operation-state', { detail: { id: 'other', busy: false } }));
        assert.deepEqual(terms, []);
        job.resolve();
        await Promise.resolve();
        if (method === 'addLine') {
            delete root.dataset.rowMutationBusy;
            root.dispatchEvent(new Event('document-row-mutation-settled'));
            assert.deepEqual(terms, []);
        }
        await completion;
        assert.deepEqual(terms, [''], method);
        picker.destroy();
    }
});

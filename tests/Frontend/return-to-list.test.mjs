import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const script = readFileSync(new URL('../../resources/js/table-navigation.js', import.meta.url), 'utf8');

test('clear search uses the normal input update and returns focus without resetting secondary filters', () => {
    const template = readFileSync(new URL('../../resources/views/components/list-search.blade.php', import.meta.url), 'utf8');
    const state = { search: 'INV', customerFilter: 7, statusFilter: 'outstanding' };
    const query = {
        value: state.search, focused: false,
        dispatchEvent(event) {
            assert.equal(event.type, 'input');
            assert.equal(event.bubbles, true);
            runInNewContext(template.match(/@input="([^"]+)"/)[1], scope);
            state.search = this.value;
        },
        focus() { this.focused = true; },
    };
    const scope = { $wire: state, $refs: {query}, Event };
    runInNewContext(template.match(/x-effect="([^"]+)"/)[1], scope);
    const visible = () => runInNewContext(template.match(/x-show="([^"]+)"/)[1], scope);
    assert.equal(visible(), true);
    // A keystroke updates visibility even before the server-bound debounce runs.
    query.value = '';
    runInNewContext(template.match(/@input="([^"]+)"/)[1], scope);
    assert.equal(visible(), false);
    query.value = 'INV';
    runInNewContext(template.match(/@input="([^"]+)"/)[1], scope);
    assert.equal(visible(), true);
    runInNewContext(template.match(/@click="([^"]+)"/)[1], scope);
    assert.equal(visible(), false);
    assert.equal(query.focused, true);
    assert.deepEqual(state, { search: '', customerFilter: 7, statusFilter: 'outstanding' });
});

function list({ type = 'back_forward', blocked = false, visible = true, registerPage, from, missing = false, hash = '' } = {}) {
    const listeners = {};
    const addEventListener = (event, listener) => (listeners[event] ??= []).push(listener);
    const fire = (event, data) => listeners[event]?.forEach(listener => listener(data));
    let focus = 0;
    let position = null;
    const location = new URL('https://shop.test/invoices?status=outstanding&q=A+B&customer=7&per_page=50');
    if (from) location.searchParams.set('page', from);
    location.hash = hash;
    const history = {
        state: { alpine: { page: {value: from ?? 3}, status: {value: 'outstanding'} }, other: true },
        replaceState(state, title, url) {
            if (blocked) throw new Error('Storage unavailable');
            this.state = state;
            if (url) location.href = url;
        },
    };
    class Element {}
    const link = Object.assign(new Element(), {
        id: 'return-trade-01K9JTT', href: 'https://shop.test/document?secret=hidden',
        closest: selector => selector.includes('a') ? link : null,
        hasAttribute: name => name === 'data-restore-focus',
        getClientRects: () => visible ? [1] : [],
        focus: options => { if (!hash) assert.equal(options.preventScroll, true); focus++; },
    });
    const search = { getClientRects: () => [1], focus: () => { document.activeElement = search; } };
    const register = registerPage ? {
        dataset: {tradePage: registerPage, tradeClampedFrom: from}, isConnected: true,
        contains: el => el === search || el === link,
        querySelector: selector => selector.includes('search') ? search : null,
    } : null;
    const document = {
        addEventListener, body: {}, getElementById: id => !missing && id === link.id ? link : null,
        querySelector: selector => selector === '[data-trade-page]' ? register : null,
    };
    document.activeElement = document.body;
    const window = {
        history, addEventListener, getSelection: () => null, scrollY: 820,
        scrollTo: options => { position = options.top; },
        Livewire: {hook: addEventListener},
    };
    runInNewContext(script, {
        document, window, history, location, Element, URL, requestAnimationFrame: fn => fn(),
        performance: { getEntriesByType: () => [{ type }] },
    });
    return {
        click: options => fire('click', { button: 0, target: link, ...options }),
        show: persisted => fire('pageshow', { persisted }),
        result: () => ({ focus, position }),
        history, location, document, search,
        morph: () => fire('morphed', {el: register}),
    };
}

test('Back restores the exact row and scroll without retaining the URL, search or form data', () => {
    const page = list();
    page.click();
    assert.deepEqual(page.history.state.alpine, { page: {value: 3}, status: {value: 'outstanding'} });
    assert.doesNotMatch(JSON.stringify(page.history.state), /secret|customer|https/u);
    page.show(false);
    assert.deepEqual(page.result(), { focus: 1, position: 820 });
});

test('detail Back keeps the exact trade row when present and recovers search when it left the filter', () => {
    const hash = '#return-trade-01K9JTT';
    const present = list({type: 'navigate', registerPage: '2', hash});
    present.show(false);
    assert.equal(present.result().focus, 1);
    const missing = list({type: 'navigate', registerPage: '1', hash, missing: true, from: '2'});
    missing.show(false);
    assert.equal(missing.document.activeElement, missing.search);
    assert.equal(missing.location.hash, '');
    assert.equal(missing.location.searchParams.get('page'), '1');
    assert.equal(missing.history.state.alpine.page.value, 1);
    assert.equal(missing.history.state.alpine.status.value, 'outstanding');
    assert.equal(missing.history.state.other, true);
    assert.equal(missing.location.searchParams.get('q'), 'A B');
    assert.equal(missing.location.searchParams.get('customer'), '7');
    assert.equal(missing.location.searchParams.get('per_page'), '50');
});

test('a missing saved row or fragment focuses search even without a page correction or writable history', () => {
    const back = list({registerPage: '1', missing: true});
    back.click();
    back.show(false);
    assert.equal(back.document.activeElement, back.search);
    assert.equal(back.result().position, null);
    const direct = list({type: 'navigate', registerPage: '1', hash: '#return-trade-01K9JTT', missing: true, blocked: true});
    direct.show(false);
    assert.equal(direct.document.activeElement, direct.search);
});

test('a stale history page is replaced after a Livewire morph without stealing focus or changing other filters', () => {
    const page = list({registerPage: '2', from: '4', hash: '#other'});
    page.morph();
    assert.equal(page.location.searchParams.get('page'), '2');
    assert.equal(page.history.state.alpine.page.value, 2);
    assert.equal(page.location.hash, '#other');
    assert.equal(page.document.activeElement, page.document.body);
    page.location.searchParams.set('page', '3');
    page.morph();
    assert.equal(page.location.searchParams.get('page'), '3');
});

test('trade return respects deliberate focus, unrelated fragments and ordinary register visits', () => {
    for (const hash of ['', '#other', '#return-trade-01K9JTT']) {
        const page = list({type: 'navigate', registerPage: '1', hash, missing: true});
        if (hash.startsWith('#return-trade-')) page.document.activeElement = {};
        const prior = page.document.activeElement;
        page.show(false);
        assert.equal(page.document.activeElement, prior);
    }
});

test('a page restored from cache refocuses but ordinary loads and hidden links do not', () => {
    for (const [type, persisted, visible, expected] of [
        ['navigate', true, true, 1], ['reload', false, true, 0], ['back_forward', false, false, 0],
    ]) {
        const page = list({ type, visible });
        page.click();
        page.show(persisted);
        assert.equal(page.result().focus, expected);
    }
});

test('modified clicks, canceled navigation and unavailable history leave normal navigation intact', () => {
    for (const options of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { defaultPrevented: true }, { button: 1 }]) {
        const page = list();
        page.click(options);
        page.show(true);
        assert.equal(page.result().focus, 0);
    }
    assert.doesNotThrow(() => list({ blocked: true }).click());
});

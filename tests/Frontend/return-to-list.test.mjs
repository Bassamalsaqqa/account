import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const script = readFileSync(new URL('../../resources/js/table-navigation.js', import.meta.url), 'utf8');

function list({ type = 'back_forward', blocked = false, visible = true } = {}) {
    const listeners = {};
    const addEventListener = (event, listener) => (listeners[event] ??= []).push(listener);
    const fire = (event, data) => listeners[event]?.forEach(listener => listener(data));
    let focus = 0;
    let position = null;
    const history = {
        state: { alpine: { page: 3 } },
        replaceState(state) {
            if (blocked) throw new Error('Storage unavailable');
            this.state = state;
        },
    };
    class Element {}
    const link = Object.assign(new Element(), {
        id: 'return-trade-01K9JTT', href: 'https://shop.test/document?secret=hidden',
        closest: selector => selector.includes('a') ? link : null,
        hasAttribute: name => name === 'data-restore-focus',
        getClientRects: () => visible ? [1] : [],
        focus: options => { assert.equal(options.preventScroll, true); focus++; },
    });
    const document = { addEventListener, getElementById: id => id === link.id ? link : null };
    const window = {
        history, addEventListener, getSelection: () => null, scrollY: 820,
        scrollTo: options => { position = options.top; },
    };
    const location = new URL('https://shop.test/invoices?search=customer');
    runInNewContext(script, {
        document, window, history, location, Element, URL, requestAnimationFrame: fn => fn(),
        performance: { getEntriesByType: () => [{ type }] },
    });
    return {
        click: options => fire('click', { button: 0, target: link, ...options }),
        show: persisted => fire('pageshow', { persisted }),
        result: () => ({ focus, position }),
        history,
    };
}

test('Back restores the exact row and scroll without retaining the URL, search or form data', () => {
    const page = list();
    page.click();
    assert.deepEqual(page.history.state.alpine, { page: 3 });
    assert.doesNotMatch(JSON.stringify(page.history.state), /secret|customer|https/u);
    page.show(false);
    assert.deepEqual(page.result(), { focus: 1, position: 820 });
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

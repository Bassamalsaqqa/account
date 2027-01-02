import test from 'node:test';
import assert from 'node:assert/strict';
import {focusScrollDelta, mobileActionFocus} from '../../resources/js/mobile-action-focus.js';

function fixture({width = 390, barHeight = 125, keyboardHeight = 0, offsetTop = 0, modal = false, insideBar = false, fieldHeight = 44, direction = 'ltr'} = {}) {
    const listeners = new Map();
    const frames = new Map();
    const properties = new Map();
    const classes = new Set();
    let nextFrame = 0;
    let scroll = 85.5;
    const listen = prefix => ({
        addEventListener: (key, fn) => listeners.set(`${prefix}:${key}`, fn),
        removeEventListener: key => listeners.delete(`${prefix}:${key}`),
    });
    const field = {
        matches: () => true,
        closest: () => modal,
        getClientRects: () => [1],
        getBoundingClientRect: () => ({top: 761.3125 - scroll, bottom: 761.3125 - scroll + fieldHeight, height: fieldHeight, left: 33, right: 357}),
    };
    const bar = {
        position: 'sticky',
        getClientRects: () => [1],
        contains: () => insideBar,
        getBoundingClientRect: () => {
            const inset = parseFloat(properties.get('--mobile-viewport-inset') ?? 0);
            return {top: 900 - inset - 72 - barHeight, bottom: 900 - inset - 72, height: barHeight, left: 16, right: 374};
        },
    };
    const main = {contains: () => true};
    const nav = {getClientRects: () => [1], getBoundingClientRect: () => ({top: 828, bottom: 900, height: 72})};
    const header = {getBoundingClientRect: () => ({bottom: 64})};
    const page = {
        ...listen('page'), activeElement: field,
        documentElement: {
            dir: direction,
            style: {setProperty: (key, value) => properties.set(key, value), removeProperty: key => properties.delete(key)},
            classList: {remove: key => classes.delete(key), toggle: (key, value) => value ? classes.add(key) : classes.delete(key)},
        },
        querySelector: selector => ({'#app-main': main, '.mobile-bottom-nav': nav, '.app-topbar': header})[selector],
        querySelectorAll: () => [bar],
    };
    let disconnected = 0;
    const browser = {
        ...listen('window'), innerWidth: width, innerHeight: 900,
        visualViewport: {...listen('viewport'), height: 900 - keyboardHeight - offsetTop, offsetTop},
        getComputedStyle: element => ({position: element.position}),
        scrollBy: options => { scroll += options.top; },
        requestAnimationFrame: fn => { frames.set(++nextFrame, fn); return nextFrame; },
        cancelAnimationFrame: id => frames.delete(id),
        ResizeObserver: class {observe() {} unobserve() {} disconnect() {disconnected++;}},
        MutationObserver: class {observe() {} disconnect() {disconnected++;}},
    };
    const controller = mobileActionFocus(browser, page);
    return {browser, page, bar, field, properties, classes, listeners, controller,
        scroll: () => scroll,
        disconnected: () => disconnected,
        flush: () => {const pending = [...frames.values()]; frames.clear(); pending.forEach(fn => fn());},
        emit: name => listeners.get(name)?.(),
    };
}

function salesButton({direction, keyboard = true, sales = true, container = ''} = {}) {
    const f = fixture({barHeight: 45, direction});
    f.field.matches = selector => keyboard && selector === 'button:focus-visible';
    f.field.closest = selector => selector.split(', ').some(part =>
        (sales && part === '[data-preview-rate]') || part === container);
    const start = f.scroll();
    let top = 623;
    f.field.getBoundingClientRect = () => {
        const y = top - (f.scroll() - start);
        return {top: y, bottom: y + 44, height: 44, left: 33, right: 357};
    };
    f.flush();
    assert.equal(f.scroll(), start);
    return {...f, showReview(height) {
        top += height;
        f.controller.schedule();
        f.flush();
    }};
}

test('a current price review keeps keyboard focus on Add discount above the mobile actions', () => {
    for (const [direction, height] of [['rtl', 132], ['ltr', 171]]) {
        const f = salesButton({direction});
        f.showReview(height);
        assert.equal(f.page.activeElement, f.field);
        assert.equal(f.field.getBoundingClientRect().bottom, f.bar.getBoundingClientRect().top - 8);
        const settled = f.scroll();
        f.showReview(0);
        assert.equal(f.scroll(), settled);
    }
});

test('pointer, other pages, navigation, actions and overlay buttons do not scroll the page', () => {
    for (const options of [{keyboard: false}, {sales: false},
        ...['nav', '.mobile-bottom-nav', '[data-mobile-actions]', 'dialog', '[role="dialog"]', '[popover]', '[data-combobox-overlay]']
            .map(container => ({container}))]) {
        const f = salesButton(options);
        const start = f.scroll();
        f.showReview(171);
        assert.equal(f.scroll(), start);
    }
});

test('Tab to the reported date geometry clears a wrapped 125px bar fully', () => {
    const f = fixture();
    f.flush();
    const field = f.field.getBoundingClientRect();
    assert.ok(field.bottom <= f.bar.getBoundingClientRect().top - 8);
    assert.ok(field.top >= 72);
    assert.equal(f.properties.get('--mobile-action-clearance'), '197px');
    assert.equal(f.page.activeElement, f.field);
});

test('focus clearance follows wrapping changes instead of a fixed footer allowance', () => {
    for (const height of [69, 125, 181, 237]) {
        const f = fixture({barHeight: height});
        f.flush();
        assert.ok(f.field.getBoundingClientRect().bottom <= f.bar.getBoundingClientRect().top - 8);
        assert.equal(f.properties.get('--mobile-action-clearance'), `${height + 72}px`);
    }
});

test('visual viewport resize and pan keep the edited field above keyboard and actions', () => {
    const f = fixture();
    f.flush();
    f.browser.visualViewport.height = 500;
    f.browser.visualViewport.offsetTop = 45;
    f.emit('viewport:resize');
    f.emit('viewport:scroll');
    f.flush();
    assert.equal(f.properties.get('--mobile-viewport-inset'), '355px');
    assert.ok(f.field.getBoundingClientRect().bottom <= f.bar.getBoundingClientRect().top - 8);
    assert.ok(f.field.getBoundingClientRect().top >= 64 + 8);
});

test('cramped keyboards move actions into flow so editing retains usable space', () => {
    const f = fixture({keyboardHeight: 650, barHeight: 181});
    f.flush();
    assert.equal(f.classes.has('mobile-actions-inline'), true);
    assert.equal(f.properties.get('--mobile-action-clearance'), '722px');
    assert.ok(f.field.getBoundingClientRect().bottom <= 242);
});

test('a wrapped action bar leaves room to review the net and deduction together without focus', () => {
    const f = fixture({barHeight: 674, direction: 'rtl'});
    f.page.activeElement = null;
    const query = f.page.querySelector;
    f.page.querySelector = selector => selector === '.line-total .line-net'
        ? {getBoundingClientRect: () => ({height: 83})} : query(selector);
    f.flush();
    assert.equal(f.classes.has('mobile-actions-inline'), true);
});

test('visible controls do not jump; tall controls do not oscillate between edges', () => {
    assert.equal(focusScrollDelta({top: 80, bottom: 124, height: 44}, 64, 600), 0);
    assert.equal(focusScrollDelta({top: 50, bottom: 750, height: 700}, 64, 600), -22);
    assert.equal(focusScrollDelta({top: 72, bottom: 772, height: 700}, 64, 600), 0);
    assert.equal(focusScrollDelta({top: 50, bottom: 94, height: 44}, 64, 600), -22);
});

test('AR/EN tall Notes fields use flow fallback even when the slot exceeds 60px', () => {
    for (const direction of ['rtl', 'ltr']) {
        // Sticky slot: 350 - 64 - 72 - 125 = 89px; textarea needs 116px.
        const f = fixture({keyboardHeight: 550, fieldHeight: 100, direction});
        f.flush();
        assert.equal(f.classes.has('mobile-actions-inline'), true);
        assert.ok(f.field.getBoundingClientRect().top >= 72);
        assert.ok(f.field.getBoundingClientRect().bottom <= 342);
        const settled = f.scroll();
        f.emit('viewport:resize');
        f.flush();
        assert.equal(f.scroll(), settled);
    }
});

test('oversized textarea retains a stable visible entry edge when flow still cannot fit it', () => {
    const f = fixture({keyboardHeight: 650, fieldHeight: 300});
    f.flush();
    assert.equal(f.classes.has('mobile-actions-inline'), true);
    assert.equal(f.field.getBoundingClientRect().top, 72);
    const settled = f.scroll();
    f.emit('viewport:scroll');
    f.flush();
    assert.equal(f.scroll(), settled);
});

test('desktop and top-layer dialogs retain their own scroll behavior', () => {
    for (const options of [{width: 1280}, {modal: true}]) {
        const f = fixture(options);
        f.flush();
        assert.equal(f.scroll(), 85.5);
    }
});

test('in-flow tablet bars do not reserve footer space or cover fields', () => {
    const f = fixture({width: 800});
    f.bar.position = 'static';
    f.flush();
    assert.equal(f.properties.get('--mobile-action-clearance'), '72px');
    assert.equal(f.scroll(), 85.5);
});

test('missing visualViewport still corrects native keyboard Tab focus without a keyboard', () => {
    const f = fixture();
    f.browser.visualViewport = null;
    f.flush();
    assert.ok(f.field.getBoundingClientRect().bottom <= f.bar.getBoundingClientRect().top - 8);
});

test('focused controls inside an action bar are not scrolled above their own bar', () => {
    const f = fixture({insideBar: true});
    f.flush();
    assert.equal(f.scroll(), 85.5);
});

test('document actions reserve space at 1024px when enlarged text keeps the mobile layout', () => {
    const f = fixture({width: 1024, keyboardHeight: 240});
    f.browser.matchMedia = query => ({ matches: query === '(width < 64rem)' });
    f.bar.position = 'fixed';
    f.flush();
    assert.equal(f.properties.get('--mobile-action-clearance'), '437px');
    assert.equal(f.properties.get('--mobile-viewport-inset'), '240px');
    assert.ok(f.field.getBoundingClientRect().bottom <= f.bar.getBoundingClientRect().top - 8);
});

test('shell teardown disconnects observers and pending focus work', () => {
    const f = fixture();
    f.controller.destroy();
    f.flush();
    assert.equal(f.scroll(), 85.5);
    assert.equal(f.listeners.size, 0);
    assert.equal(f.disconnected(), 2);
    assert.equal(f.properties.size, 0);
});

test('focused partial payment keeps its remaining amount above wrapped actions in both directions', () => {
    for (const [id, direction] of [['settlement-amount', 'rtl'], ['purchase-settlement-amount', 'ltr']]) {
        const f = fixture({barHeight: 296, direction, fieldHeight: 72});
        f.field.id = id;
        const amount = {getBoundingClientRect: () => ({
            bottom: f.field.getBoundingClientRect().bottom + 122, height: 24,
        })};
        f.field.closest = selector => selector === '.trade-summary' ? {querySelector: () => amount} : null;
        f.flush();
        assert.equal(amount.getBoundingClientRect().bottom, f.bar.getBoundingClientRect().top - 8);
        const settled = f.scroll();
        f.controller.schedule();
        f.flush();
        assert.equal(f.scroll(), settled);
        f.browser.visualViewport.height = 220;
        f.controller.schedule();
        f.flush();
        assert.ok(f.field.getBoundingClientRect().top >= 72);
        assert.ok(f.field.getBoundingClientRect().bottom <= 212);
    }
});

test('a read-only full payment does not move the footer for the balance', () => {
    const f = fixture({barHeight: 296});
    f.field.id = 'purchase-settlement-amount';
    f.field.readOnly = true;
    f.field.closest = selector => selector === '.trade-summary' ? {querySelector: () => {
        throw new Error('full payment should not group the balance');
    }} : null;
    f.flush();
    assert.equal(f.classes.has('mobile-actions-inline'), false);
    assert.equal(f.field.getBoundingClientRect().bottom, f.bar.getBoundingClientRect().top - 8);
});

test('oversized purchase actions move inline before focus and float again when space returns', () => {
    for (const direction of ['ltr', 'rtl']) {
        const f = fixture({width: 320, direction, barHeight: 264});
        f.bar.dataset = {mobileActions: 'purchase'};
        f.page.activeElement = null;
        const start = f.scroll();
        for (const [height, inline] of [[720, true], [792, false], [720, true], [900, false]]) {
            f.browser.visualViewport.height = height;
            f.emit('viewport:resize');
            f.flush();
            assert.equal(f.classes.has('mobile-actions-inline'), inline);
            assert.equal(f.properties.get('--mobile-action-clearance'), (900 - height + 72 + (inline ? 0 : 264)) + 'px');
            assert.equal(f.scroll(), start);
        }
    }
});

test('a keyboard-focused purchase action stays in view when the footer moves inline', () => {
    const f = fixture({width: 320, barHeight: 264, insideBar: true});
    f.bar.dataset = {mobileActions: 'purchase'};
    f.field.matches = selector => selector === 'button:focus-visible';
    f.field.closest = () => null;
    const start = f.scroll();
    f.flush();
    assert.equal(f.scroll(), start);
    f.browser.visualViewport.height = 720;
    f.emit('viewport:resize');
    f.flush();
    assert.equal(f.classes.has('mobile-actions-inline'), true);
    assert.equal(f.field.getBoundingClientRect().bottom, 712);
    assert.equal(f.page.activeElement, f.field);
});

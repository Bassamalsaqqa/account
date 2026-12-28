import { readFileSync } from 'node:fs';
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const page = readFileSync(new URL('../../resources/views/platform/bug-reports/show.blade.php', import.meta.url), 'utf8');
const script = page.match(/<script>([\s\S]*?)<\/script>/)[1];

function mount(response) {
    const writes = [];
    const button = {
        isConnected: true,
        dataset: { briefUrl: '/brief', copiedLabel: 'Copied', copyFailedLabel: 'Use download' },
        textContent: 'Copy',
    };
    const doc = {
        readyState: 'complete',
        getElementById: () => button,
        addEventListener() { /* DOMContentLoaded already fired. */ },
    };
    vm.runInNewContext(script, {
        document: doc,
        setTimeout() {}, clearTimeout,
        navigator: { clipboard: { writeText: text => writes.push(text) } },
        fetch: async (url, settings) => {
            assert.equal(url, '/brief');
            assert.equal(settings.cache, 'no-store');
            assert.equal(settings.redirect, 'error');
            assert.equal(settings.credentials, 'same-origin');
            return response;
        },
    });
    return { button, writes };
}

test('a brief opened after password confirmation copies the authorized plain text', async () => {
    const { button, writes } = mount(new Response('Verified text', { headers: { 'Content-Type': 'text/plain; charset=utf-8' } }));
    await button.onclick();
    assert.deepEqual(writes, ['Verified text']);
    assert.equal(button.textContent, 'Copied');
});

test('a failed or obsolete request never replaces the clipboard', async () => {
    for (const response of [new Response('Denied', { status: 403 }), new Response('Login', { headers: { 'Content-Type': 'text/html' } })]) {
        const { button, writes } = mount(response);
        await button.onclick();
        assert.deepEqual(writes, []);
        assert.equal(button.textContent, 'Use download');
    }
    const { button, writes } = mount(new Response('Previous report'));
    const click = button.onclick();
    button.isConnected = false;
    await click;
    assert.deepEqual(writes, []);
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = name => readFileSync(new URL(`../../resources/views/${name}.blade.php`, import.meta.url), 'utf8');
const payroll = name => view(`livewire/pages/payroll/${name}`);

function mount(client) {
    const form = view('components/payment-entry-form');
    const actions = payroll('partials/notes-and-save');
    const attribute = (html, name) => html.split(name + '="')[1].split('"')[0];
    const fields = form.match(/<fieldset[^>]*>([\s\S]*?)<\/fieldset>/);
    assert.match(fields[1], /\{\{ \$slot \}\}/);
    const retry = form.match(/<x-secondary-button[^>]*>/)[0];
    assert.match(retry, /type="button"/);
    assert.ok(form.indexOf(retry) > form.indexOf('</fieldset>'));
    const body = {};
    const document = { body, activeElement: body, getElementById: () => null };
    let intercept;
    const timers = new Set();
    const events = [];
    const $wire = client ?? {
        $refresh() { events.push('refresh'); },
        $interceptMessage(callback) {
            intercept = callback;
            return () => { intercept = null; };
        },
    };
    const state = vm.runInNewContext(`(${attribute(form, 'x-data')})`, {
        $wire, document, $nextTick: callback => callback(),
        setTimeout(fn) { timers.add(fn); return fn; },
        clearTimeout(fn) { timers.delete(fn); },
    });
    state.init();
    const run = (code, $event) => vm.runInNewContext(`with (state) { ${code} }`, { state, $event, document });
    const queued = [];
    return {
        get totalsVisible() {
            const totals = payroll('salary-entry-form').match(/<dl[^>]*>/)[0];
            return run(attribute(totals, 'x-show'));
        },
        get reviewVisible() {
            const notice = form.match(/<span [^>]+>\s*{{ __\('payroll.review_before_submit'\)/);
            assert.ok(notice);
            return run(attribute(notice[0], 'x-show'));
        },
        get editable() { return !run(attribute(fields[0], 'x-bind:disabled')); },
        get retryVisible() { return run(attribute(retry, 'x-show')); },
        events,
        stall() {
            for (const fn of [...timers]) {
                timers.delete(fn);
                fn();
            }
        },
        retry() { run(attribute(retry, 'x-on:click')); },
        select(field) {
            const target = {
                id: field,
                focus() { document.activeElement = target; },
                getAttribute: name => name === 'wire:model.live' ? field : null,
            };
            document.activeElement = target;
            document.getElementById = id => id === field ? target : null;
            run(attribute(form, 'x-on:change.capture'), {
                target,
            });
            document.activeElement = document.body;
        },
        focused() {
            return document.activeElement.id;
        },
        // Hold each response independently, including the interval before DOM morph.
        send(...methods) {
            let success, finish, morph;
            const message = { calls: (methods.length ? methods : ['$commit']).map(method => ({ method })) };
            message.request = { messages: new Set([message]) };
            intercept({
                message,
                cancel() { events.push('cancel'); finish?.(); },
                onSuccess: fn => { success = fn; },
                onFinish: fn => { finish = fn; },
            });
            return {
                respond() { success?.({ onMorphed: fn => { morph = fn; } }); },
                finish() { morph?.(); finish?.(); },
            };
        },
        submit(submitter) {
            let prevented = false, stopped = false;
            run(attribute(form, 'x-on:submit.capture'), {
                submitter,
                preventDefault() { prevented = true; },
                stopImmediatePropagation() { stopped = true; },
            });
            assert.equal(prevented, stopped);
            if (!stopped) {
                queued.push('save');
                client?.save();
            }
            return !stopped;
        },
        blocked() {
            assert.equal(run(attribute(fields[0], 'x-bind:disabled')), true);
            assert.equal(run(attribute(actions, 'x-bind:disabled')), true);
            this.submit({ type: 'submit' });
            this.submit(null);
            assert.deepEqual(queued, []);
        },
        reviewed() {
            assert.equal(run(attribute(fields[0], 'x-bind:disabled')), false);
            assert.equal(run(attribute(actions, 'x-bind:disabled')), false);
            assert.deepEqual(queued, []);
            this.submit(null);
            assert.deepEqual(queued, ['save']);
            if (client) return;
            state.destroy();
            assert.equal(intercept, null);
        },
    };
}

test('all payroll posting forms guard their shared submit button', () => {
    for (const name of ['salary-entry', 'salary-payment', 'employee-advance']) {
        const page = payroll(name + '-form');
        assert.match(page, /<x-payment-entry-form\b/);
        assert.match(page, /payroll\.partials\.notes-and-save/);
    }
    assert.match(view('components/payment-entry-form'), /wire:submit="save"/);
});

for (const field of ['employeeId', 'currencyCode', 'paymentMethod', 'drawnMoneyAccountId']) {
    test(`no Save can be queued before the ${field} response is displayed`, () => {
        const form = mount();
        const salary = form.send();
        form.select(field);
        form.blocked();
        const change = form.send();
        salary.respond();
        salary.finish();
        form.blocked();
        change.respond();
        form.blocked();
        change.finish();
        assert.equal(form.focused(), field);
        form.reviewed();
    });
}

test('dependent balances, allocations and account choices stay hidden until review', () => {
    const guarded = (html, marker) => {
        const tag = html.match(marker)?.[0];
        assert.ok(tag, String(marker));
        const condition = tag.match(/x-show="([^"]+)"/)[1];
        for (const calculation of ['pending', 'failed', 'ready']) {
            assert.equal(vm.runInNewContext(condition, { calculation }), calculation === 'ready');
        }
    };
    guarded(payroll('salary-entry-form'), /<dl[^>]*>/);
    guarded(payroll('salary-payment-form'), /<div[^>]*aria-atomic="true"[^>]*>/);
    guarded(payroll('partials/allocations'), /<div[^>]*overflow-x-auto[^>]*>/);
    const outgoing = view('livewire/pages/expenses/partials/outgoing-payment');
    guarded(outgoing, /<div wire:key="\{\{ \$accountId[^>]*>/);
    guarded(outgoing, /<fieldset wire:key="[^>]*-check"[^>]*>/);
    guarded(view('livewire/pages/expenses/partials/currency'), /<div wire:key="[^>]*-rate-[^>]*>/);
});

test('expense payment changes share the guard without bypassing upload recovery', () => {
    const expense = view('livewire/pages/expenses/expense-form');
    assert.match(expense, /<x-payment-entry-form\b/);
    assert.match(expense, /expenses\.partials\.outgoing-payment/);
    for (const event of ['error', 'cancel']) {
        assert.match(expense, new RegExp('x-on:livewire-upload-' + event + '="[^"]*uploadFailed = true; \\$refs.attachmentDetails.open = true'));
    }
    // A hidden error must not trigger the shared disclosure's server-error heuristic.
    assert.match(expense, /:role="uploadFailed \? 'alert' : null"/);
    const paymentFields = expense.match(/<fieldset[^>]*x-bind:disabled="([^"]+)"[^>]*>([\s\S]*?)<\/fieldset>/);
    assert.match(paymentFields[2], /expenses\.partials\.currency/);
    assert.match(paymentFields[2], /expenses\.partials\.outgoing-payment/);
    assert.doesNotMatch(paymentFields[2], /expense-attachment/);
    const capture = expense.split('x-on:submit.capture="')[1].split('"')[0];
    const disabled = expense.match(/<x-primary-button x-bind:disabled="([^"]+)"/)[1];
    for (const flag of ['uploading', 'uploadFailed', 'discardingUpload', 'calculation', 'none']) {
        const state = { uploading: false, uploadFailed: false, discardingUpload: false, calculation: 'ready' };
        state[flag] = flag === 'calculation' ? 'pending' : true;
        let stopped = false;
        vm.runInNewContext(capture, { ...state, $event: {
            preventDefault() {}, stopImmediatePropagation() { stopped = true; },
        } });
        assert.equal(vm.runInNewContext(paymentFields[1], state), ['uploading', 'discardingUpload'].includes(flag));
        assert.equal(stopped, flag !== 'none' && flag !== 'calculation');
        assert.equal(vm.runInNewContext(disabled, state), flag !== 'none');
    }
});

test('rapid reselection and a bundled salary edit wait for the latest response', () => {
    const form = mount();
    form.select('currencyCode');
    const first = form.send();
    form.select('currencyCode');
    first.respond();
    first.finish();
    form.blocked();
    const second = form.send();
    const debounced = form.send();
    second.respond();
    second.finish();
    form.blocked();
    debounced.respond();
    debounced.finish();
    form.reviewed();
});

test('a late superseded finish cannot undo a newer review', () => {
    const form = mount();
    form.select('employeeId');
    const old = form.send();
    form.select('currencyCode');
    const current = form.send();
    current.respond();
    current.finish();
    old.finish();
    form.reviewed();
});

test('a failed update needs a successful refresh before submission', () => {
    const form = mount();
    form.select('paymentMethod');
    form.send().finish();
    form.blocked();
    assert.equal(form.retryVisible, true);
    form.retry();
    assert.deepEqual(form.events, ['refresh']);
    const retry = form.send('$refresh');
    form.blocked();
    assert.equal(form.retryVisible, false);
    retry.respond();
    retry.finish();
    form.reviewed();
});

test('a stalled body can be cancelled and refreshed without posting or accepting a late morph', () => {
    const form = mount();
    form.select('paymentMethod');
    const interrupted = form.send();
    form.stall(); // Headers received, no success, failure or finish.
    form.blocked();
    assert.deepEqual(form.events, []);
    assert.equal(form.retryVisible, true);
    form.retry();
    form.retry();
    assert.deepEqual(form.events, ['cancel', 'refresh']);
    form.blocked();
    const retry = form.send('$refresh');
    interrupted.respond();
    interrupted.finish();
    form.blocked();
    form.stall();
    assert.equal(form.retryVisible, true);
    form.retry();
    assert.deepEqual(form.events, ['cancel', 'refresh', 'cancel', 'refresh']);
    const latest = form.send('$refresh');
    retry.respond();
    retry.finish();
    form.blocked();
    latest.respond();
    form.blocked();
    latest.finish();
    form.stall();
    assert.equal(form.retryVisible, false);
    form.reviewed();
});

test('retry releases earlier stalled model edits but never cancels a post or attachment action', () => {
    const form = mount();
    const previous = form.send();
    form.select('currencyCode');
    form.send();
    for (const method of ['save', '_startUpload', '_finishUpload', 'discardAttachment']) {
        const unrelated = form.send(method);
        unrelated.respond();
        unrelated.finish();
        form.blocked();
    }
    form.stall();
    form.retry();
    assert.deepEqual(form.events, ['cancel', 'cancel', 'refresh']);
    previous.respond();
    previous.finish();
    form.blocked();
    const retry = form.send('$refresh');
    retry.respond();
    retry.finish();
    form.reviewed();
});

// Use the installed coordinator, including its 5ms batching, deferred actions and
// snapshot diffs. A transport can return headers and hold the body indefinitely.
function livewire({ failRequest } = {}) {
    const source = readFileSync(new URL('../../vendor/livewire/livewire/dist/livewire.js', import.meta.url), 'utf8');
    const section = (start, end) => {
        const from = source.indexOf(start);
        const to = source.indexOf(end, from);
        assert.ok(from >= 0 && to > from, start);
        return source.slice(from, to);
    };
    const batches = [], requests = [];
    const context = vm.createContext({
        AbortController, TextEncoder, window: { btoa },
        wireProperty(name, factory) { context[name] = factory; },
        getCsrfToken: () => 'test', getUpdateUri: () => '/test',
        Alpine: { transaction: callback => callback() },
        queueMicrotask: callback => callback(), requestAnimationFrame: callback => callback(),
        setTimeout: callback => batches.push(callback),
        fetch: async (_, { signal, body }) => {
            const { components } = JSON.parse(body);
            let releaseBody;
            const response = new Promise(resolve => { releaseBody = resolve; });
            requests.push({
                components, signal,
                release() {
                    releaseBody(JSON.stringify({ components: components.map(({ snapshot, updates }) => {
                        const data = JSON.parse(snapshot);
                        for (const [key, value] of Object.entries(updates)) context.dataSet(data.data, key, value);
                        return { snapshot: JSON.stringify(data), effects: {} };
                    }) }));
                },
            });
            if (requests.length === failRequest) throw new TypeError('Network unavailable');
            return { ok: true, headers: new Map(), text: () => response };
        },
    });
    vm.runInContext([
        section('var WeakBag = class', 'function getCsrfToken('),
        section('function contentIsFromDump(', 'function splitDumpFromContent('),
        section('// js/hooks.js', '// js/request/legacy.js'),
        section('// js/request/index.js', 'registerLegacyEventSupport(interceptRequest,'),
        section('wireProperty("$set",', 'wireProperty("$refs",'),
        section('var Component = class', '// js/fragment.js'),
    ].join('\n'), context);
    const component = id => {
        const data = { currencyCode: 'ILS', paymentMethod: 'cash', baseSalary: '', entryAllocations: {}, notes: '' };
        const reactive = structuredClone(data);
        const snapshot = { memo: { id }, data };
        return Object.assign(Object.create(context.Component.prototype), {
            id, snapshot, reactive, ephemeral: reactive, canonical: data, queuedUpdates: {},
            getEncodedSnapshotWithLatestChildrenMergedIn() { return JSON.stringify(this.snapshot); },
            getDeepChildrenWithBindings() {},
        });
    };
    const page = component('payment'), sibling = component('other');
    const fire = (name, target = page) => context.fireAction(target, name);
    let cancelLatest;
    context.interceptComponentMessage(page, ({ cancel }) => { cancelLatest = cancel; });
    const form = mount({
        $interceptMessage: callback => context.interceptComponentMessage(page, callback),
        $refresh: () => fire('$refresh'),
        save: () => fire('save'),
    });
    return {
        form, requests, fire, sibling, draft: page.reactive,
        cancel() { cancelLatest(); },
        get acceptedSalary() { return page.canonical.baseSalary; },
        edit(key, value) {
            page.reactive[key] = value;
            context.fireAction(page, '$commit', [], { type: 'model.live' });
        },
        fullBalance() {
            context.$set(page)('entryAllocations.7', '80.03');
        },
        async flush() {
            await new Promise(resolve => setImmediate(resolve));
            for (const callback of batches.splice(0)) callback();
            await new Promise(resolve => setImmediate(resolve));
        },
    };
}

test('Full Balance can stall before the currency message exists and recover without a delayed Save', async () => {
    const { form, fullBalance, edit, flush, requests, draft } = livewire();
    fullBalance();
    await flush();
    form.select('currencyCode');
    edit('currencyCode', 'USD');
    await flush();
    assert.equal(requests.length, 1, 'the currency action is deferred');
    form.stall();
    form.blocked();
    assert.equal(form.retryVisible, true);
    form.retry();
    await flush();
    assert.equal(requests[0].signal.aborted, true);
    assert.equal(requests.length, 2);
    assert.equal(requests[1].components[0].updates.currencyCode, 'USD');
    requests[0].release();
    await flush();
    form.blocked();
    requests[1].release();
    await flush();
    assert.equal(draft.currencyCode, 'USD');
    form.reviewed();
    await flush();
    assert.deepEqual(requests.flatMap(r => r.components[0].calls.map(c => c.method)),
        ['$set', '$commit', '$refresh', 'save']);
});

test('releasing a held salary edit cannot submit a click or Enter that happened during the hold', async () => {
    const { form, edit, flush, requests } = livewire();
    edit('baseSalary', '88.03');
    await flush();
    form.submit({ type: 'submit' });
    form.submit(null);
    requests[0].release();
    await flush();
    assert.equal(requests.length, 1, 'no deferred post');
    assert.equal(form.reviewVisible, true);
    form.stall();
    assert.equal(form.retryVisible, false);
    form.reviewed();
    assert.equal(form.reviewVisible, false);
    await flush();
    assert.deepEqual(requests[1].components[0].calls.map(c => c.method), ['save']);
});

for (const action of ['salary', 'Full Balance']) {
    test('retrying a stalled ' + action + ' edit preserves later typing and requires a fresh Save', async () => {
        const { form, edit, fullBalance, flush, requests, draft } = livewire();
        if (action === 'salary') edit('baseSalary', '88.03');
        else fullBalance();
        await flush();
        draft.notes = 'دفعة ٤';
        if (action === 'salary') draft.baseSalary = '98.07';
        else draft.entryAllocations[7] = '65.01';
        form.submit(null);
        form.stall();
        assert.equal(form.retryVisible, true);
        form.blocked();
        form.retry();
        form.retry();
        await flush();
        assert.equal(requests[0].signal.aborted, true);
        assert.equal(requests.length, 2);
        const retry = requests[1].components[0];
        assert.deepEqual(retry.calls.map(c => c.method), ['$refresh']);
        assert.equal(retry.updates.notes, 'دفعة ٤');
        if (action === 'salary') assert.equal(retry.updates.baseSalary, '98.07');
        else assert.equal(retry.updates.entryAllocations[7], '65.01');
        requests[1].release();
        requests[0].release();
        await flush();
        assert.equal(requests.length, 2);
        form.reviewed();
        await flush();
        assert.deepEqual(requests[2].components[0].calls.map(c => c.method), ['save']);
    });
}

test('a newer successful live edit clears an older hold before ordinary submission', async () => {
    const { form, edit, flush, requests } = livewire();
    edit('baseSalary', '88.03');
    await flush();
    edit('baseSalary', '98.07');
    await flush();
    requests[1].release();
    await flush();
    form.reviewed();
    await flush();
    assert.equal(requests.length, 3);
    assert.deepEqual(requests[2].components[0].calls.map(c => c.method), ['save']);
    requests[0].release();
    await flush();
    assert.equal(requests.length, 3);
});

for (const bundled of ['same message', 'same transport']) {
    test('protected actions in the ' + bundled + ' survive a stalled selection without cancellation or replay', async () => {
        for (const action of ['save', '_startUpload', '_finishUpload', 'discardAttachment', 'otherAction']) {
            const { form, edit, fire, sibling, flush, requests } = livewire();
            form.select('paymentMethod');
            edit('paymentMethod', 'check');
            fire(action, bundled === 'same message' ? undefined : sibling);
            await flush();
            assert.equal(requests.length, 1);
            assert.equal(requests[0].components.length, bundled === 'same message' ? 1 : 2);
            form.stall();
            form.blocked();
            form.retry();
            await flush();
            assert.equal(form.retryVisible, false);
            assert.equal(requests[0].signal.aborted, false);
            assert.equal(requests.length, 1);
            requests[0].release();
            await flush();
            assert.equal(requests.length, 1, 'no retry queued behind ' + action);
            form.reviewed();
            await flush();
            assert.deepEqual(requests[1].components[0].calls.map(c => c.method), ['save']);
        }
    });
}

test('a held shared edit cannot queue Save or release it when the other action finishes', async () => {
    const { form, edit, fire, sibling, flush, requests } = livewire();
    edit('baseSalary', '88.03');
    fire('save', sibling);
    await flush();
    form.submit(null);
    form.stall();
    form.retry();
    requests[0].release();
    await flush();
    assert.equal(requests.length, 1);
    form.reviewed();
    await flush();
    assert.deepEqual(requests[1].components[0].calls.map(c => c.method), ['save']);
});

test('expense classification changes the hint locally without putting an edit ahead of attachment actions', () => {
    const expense = view('livewire/pages/expenses/expense-form');
    assert.match(expense, /wire:model="classification"/);
    assert.doesNotMatch(expense, /wire:model\.live="classification"/);
    for (const type of ['operating', 'landed_cost']) {
        assert.ok(expense.includes(`x-show="$wire.classification === '${type}'"`));
        assert.ok(expense.includes(`__('expenses.${type}_hint')`));
    }
});

test('a long-running preview offers recovery before Save without locking typing', async () => {
    const { form, edit, flush, requests } = livewire();
    edit('baseSalary', '88.03');
    await flush();
    form.stall();
    assert.equal(form.retryVisible, true);
    assert.equal(form.editable, true);
    requests[0].release();
    await flush();
    assert.equal(form.retryVisible, false);
    assert.equal(requests.length, 1);
    form.reviewed();
});

test('a held Full Balance can finish normally while the deferred selection still needs review', async () => {
    const { form, fullBalance, edit, flush, requests } = livewire();
    fullBalance();
    await flush();
    form.select('currencyCode');
    edit('currencyCode', 'USD');
    form.stall();
    assert.equal(form.retryVisible, true);
    requests[0].release();
    await flush();
    assert.equal(requests.length, 2);
    form.blocked();
    assert.deepEqual(requests[1].components[0].calls.map(c => c.method), ['$commit']);
    requests[1].release();
    await flush();
    assert.equal(requests.length, 2);
    form.reviewed();
});

test('an ordinary Save sends the draft once and is never a recovery target', async () => {
    const { form, flush, requests, draft } = livewire();
    draft.baseSalary = '91.09';
    form.reviewed();
    await flush();
    form.stall();
    form.retry();
    assert.equal(form.retryVisible, false);
    assert.equal(form.submit(null), false);
    assert.equal(requests[0].signal.aborted, false);
    requests[0].release();
    await flush();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].components[0].updates.baseSalary, '91.09');
    assert.deepEqual(requests[0].components[0].calls.map(c => c.method), ['save']);
});

test('a failed later edit cannot leave a prior hold without a recovery timer', () => {
    const form = mount();
    form.send();
    form.send().finish();
    form.submit(null);
    form.stall();
    assert.equal(form.retryVisible, true);
    form.retry();
    assert.deepEqual(form.events, ['cancel', 'refresh']);
    const retry = form.send('$refresh');
    retry.respond();
    retry.finish();
    form.reviewed();
});

for (const outcome of ['failure', 'cancellation']) {
    for (const held of [false, true]) {
        test(`salary preview ${outcome}${held ? ' followed by an older success' : ''} requires Retry and fresh Save`, async () => {
            const count = held ? 2 : 1;
            const client = livewire({ failRequest: outcome === 'failure' ? count : undefined });
            const { form, edit, flush, requests, draft } = client;
            if (held) {
                edit('baseSalary', '88.03');
                await flush();
                assert.equal(form.editable, true);
            }
            edit('baseSalary', '98.07');
            await flush();
            assert.equal(requests.length, count);
            if (outcome === 'cancellation') {
                client.cancel();
                await flush();
                assert.equal(requests.at(-1).signal.aborted, true);
                requests.at(-1).release();
            }
            if (held) requests[0].release();
            await flush();
            assert.equal(client.acceptedSalary, held ? '88.03' : '');
            assert.equal(draft.baseSalary, '98.07');
            assert.equal(form.totalsVisible, false);
            assert.equal(form.retryVisible, true);
            form.blocked();
            form.retry();
            await flush();
            assert.equal(requests.length, count + 1);
            const retry = requests.at(-1);
            assert.deepEqual(retry.components[0].calls.map(c => c.method), ['$refresh']);
            assert.equal(retry.components[0].updates.baseSalary, '98.07');
            form.blocked();
            retry.release();
            await flush();
            assert.equal(client.acceptedSalary, '98.07');
            assert.equal(form.totalsVisible, true);
            assert.equal(form.retryVisible, false);
            assert.equal(form.reviewVisible, true);
            assert.equal(requests.length, count + 1, 'no queued Save');
            form.reviewed();
            await flush();
            assert.equal(requests.length, count + 2);
            const save = requests.at(-1).components[0];
            assert.deepEqual(save.calls.map(c => c.method), ['save']);
            assert.equal(JSON.parse(save.snapshot).data.baseSalary, '98.07');
            assert.deepEqual(save.updates, {});
        });
    }
}

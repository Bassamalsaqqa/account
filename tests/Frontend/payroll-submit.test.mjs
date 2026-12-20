import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = name => readFileSync(new URL(`../../resources/views/${name}.blade.php`, import.meta.url), 'utf8');
const payroll = name => view(`livewire/pages/payroll/${name}`);

function mount() {
    const form = view('components/payment-entry-form');
    const actions = payroll('partials/notes-and-save');
    const attribute = (html, name) => html.split(name + '="')[1].split('"')[0];
    const fields = form.match(/<fieldset[^>]*>([\s\S]*?)<\/fieldset>/);
    assert.match(fields[1], /\{\{ \$slot \}\}/);
    assert.ok(form.indexOf('wire:click="$refresh"') > form.indexOf('</fieldset>'));
    const body = {};
    const document = { body, activeElement: body, getElementById: () => null };
    let intercept;
    const $wire = {
        $interceptMessage(callback) {
            intercept = callback;
            return () => { intercept = null; };
        },
    };
    const state = vm.runInNewContext(`(${attribute(form, 'x-data')})`, { $wire, document, $nextTick: callback => callback() });
    state.init();
    const run = (code, $event) => vm.runInNewContext(`with (state) { ${code} }`, { state, $event, document });
    const retry = form.match(/<x-secondary-button[^>]*wire:click="\$refresh"[^>]*>/)[0];
    const queued = [];
    return {
        get retryVisible() { return run(attribute(retry, 'x-show')); },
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
        send() {
            let success, finish, morph;
            intercept({ onSuccess: fn => { success = fn; }, onFinish: fn => { finish = fn; } });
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
            if (!stopped) queued.push('save');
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

for (const field of ['employeeId', 'currencyCode', 'paymentMethod']) {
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
    const capture = expense.split('x-on:submit.capture="')[1].split('"')[0];
    const disabled = expense.match(/<x-primary-button x-bind:disabled="([^"]+)"/)[1];
    for (const flag of ['uploading', 'uploadFailed', 'discardingUpload', 'calculation', 'none']) {
        const state = { uploading: false, uploadFailed: false, discardingUpload: false, calculation: 'ready' };
        state[flag] = flag === 'calculation' ? 'pending' : true;
        let stopped = false;
        vm.runInNewContext(capture, { ...state, $event: {
            preventDefault() {}, stopImmediatePropagation() { stopped = true; },
        } });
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
    const retry = form.send();
    form.blocked();
    assert.equal(form.retryVisible, false);
    retry.respond();
    retry.finish();
    form.reviewed();
});

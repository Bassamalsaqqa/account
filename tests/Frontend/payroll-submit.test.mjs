import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = name => readFileSync(new URL(`../../resources/views/${name}.blade.php`, import.meta.url), 'utf8');
const payroll = name => view(`livewire/pages/payroll/${name}`);

function mount() {
    const form = view('components/payroll-form');
    const actions = payroll('partials/notes-and-save');
    const attribute = (html, name) => html.split(name + '="')[1].split('"')[0];
    let intercept;
    const $wire = {
        $interceptMessage(callback) {
            intercept = callback;
            return () => { intercept = null; };
        },
    };
    const state = vm.runInNewContext(`(${attribute(form, 'x-data')})`, { $wire });
    state.init();
    const run = (code, $event) => vm.runInNewContext(`with (state) { ${code} }`, { state, $event });
    const retry = actions.match(/<x-secondary-button[^>]*wire:click="\$refresh"[^>]*>/)[0];
    const queued = [];
    return {
        get retryVisible() { return run(attribute(retry, 'x-show')); },
        select(field) {
            run(attribute(form, 'x-on:change.capture'), {
                target: { getAttribute: name => name === 'wire:model.live' ? field : null },
            });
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
            assert.equal(run(attribute(actions, 'x-bind:disabled')), true);
            this.submit({ type: 'submit' });
            this.submit(null);
            assert.deepEqual(queued, []);
        },
        reviewed() {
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
        assert.match(page, /<x-payroll-form\b/);
        assert.match(page, /payroll\.partials\.notes-and-save/);
    }
    assert.match(view('components/payroll-form'), /wire:submit="save"/);
});

for (const field of ['employeeId', 'currencyCode']) {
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
        form.reviewed();
    });
}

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
    form.select('employeeId');
    form.send().finish();
    form.blocked();
    assert.equal(form.retryVisible, true);
    const retry = form.send();
    assert.equal(form.retryVisible, false);
    retry.respond();
    retry.finish();
    form.reviewed();
});

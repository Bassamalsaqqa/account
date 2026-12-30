import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/views/components/native-submit-status.blade.php', import.meta.url), 'utf8');
const script = source.slice(source.indexOf('    (() =>'), source.indexOf('</script>'));

function setup() {
    const form = new EventTarget();
    const button = { classList: new Set() };
    button.classList.remove = button.classList.delete;
    for (const element of [form, button]) {
        const attrs = new Map();
        element.getAttribute = key => attrs.get(key);
        element.setAttribute = (key, value) => attrs.set(key, value);
        element.removeAttribute = key => attrs.delete(key);
    }
    const status = { dataset: { progressLabel: 'Processing' }, parentElement: form, textContent: '' };
    const window = new EventTarget();
    window.navigation = new EventTarget();
    const document = { currentScript: { previousElementSibling: status } };
    vm.runInNewContext(script, { window, document, CustomEvent: Event });
    function submit(prevent = false) {
        const event = new Event('submit', { cancelable: true });
        event.submitter = button;
        if (prevent) event.preventDefault();
        return form.dispatchEvent(event);
    }
    return { form, button, status, window, submit };
}

for (const reason of ['pageshow', 'navigateerror']) {
    test('native form preserves the submitter and permits a retry after ' + reason, () => {
        const { form, button, status, window, submit } = setup();
        assert.equal(submit(true), false);
        assert.equal(status.textContent, '');
        let resets = 0;
        form.addEventListener('native-submit-restored', () => resets++);
        assert.ok(submit());
        assert.equal(form.getAttribute('aria-busy'), 'true');
        assert.equal(button.getAttribute('aria-disabled'), 'true');
        assert.equal(button.disabled, undefined);
        assert.ok(button.classList.has('native-submit-pending'));
        assert.equal(status.textContent, 'Processing');
        assert.equal(submit(), false);
        (reason === 'pageshow' ? window : window.navigation).dispatchEvent(new Event(reason));
        window.dispatchEvent(new Event('pageshow'));
        assert.equal(resets, 1);
        assert.equal(form.getAttribute('aria-busy'), undefined);
        assert.equal(button.getAttribute('aria-disabled'), undefined);
        assert.equal(button.classList.size, 0);
        assert.equal(status.textContent, '');
        assert.ok(submit());
    });
}

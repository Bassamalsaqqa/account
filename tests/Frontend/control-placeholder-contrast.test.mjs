import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const token = name => {
    const hex = css.match(new RegExp(`--(?:color|ij)-${name}:\\s*#([a-f0-9]{6})`, 'i'))?.[1];
    assert.ok(hex, `resolved ${name} semantic token`);
    return [0, 2, 4].map(offset => parseInt(hex.slice(offset, offset + 2), 16));
};
const luminance = rgb => rgb.map(v => {
    const s = v / 255;
    return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
}).reduce((sum, value, i) => sum + value * [0.2126, 0.7152, 0.0722][i], 0);

test('control edges, labels and actions remain distinguishable across neutral grounds', () => {
    for (const ground of ['canvas', 'surface', 'surface-soft']) {
        for (const ink of ['border-control', 'text-primary', 'text-secondary', 'text-muted', 'primary', 'danger', 'success', 'warning']) {
            const minimum = ink === 'border-control' ? 3 : 4.5;
            const ratio = (luminance(token(ground)) + 0.05) / (luminance(token(ink)) + 0.05);
            assert.ok(ratio >= minimum, `${ink} on ${ground}: ${ratio.toFixed(3)}:1 must meet ${minimum}:1`);
        }
    }
});

test('filled field cues meet AA in every interaction state', () => {
    for (const [ground, ...inks] of [
        ['field', 'field-ink', 'placeholder'], ['field-hover', 'field-ink', 'placeholder'],
        ['field-focus', 'on-field-focus', 'field-focus-hint', 'field-focus-icon', 'caret'],
        ['error', 'on-error'], ['field-disabled', 'on-field-disabled'],
    ]) {
        for (const ink of inks) {
            const [dark, light] = [ground, ink].map(name => luminance(token(name))).sort((a, b) => a - b);
            assert.ok((light + .05) / (dark + .05) >= 4.5, ink + ' on ' + ground);
        }
    }
    assert.match(css, /&::placeholder\s*\{ color: var\(--field-hint\); opacity: 1;/);
    assert.match(css, /&:focus\s*\{\s*--field-bg: var\(--ij-field-focus\)/);
    assert.match(css, /&\[aria-invalid="true"\]\s*\{\s*--field-bg: var\(--ij-error\)/);
    assert.match(css, /forced-colors: active[^}]*&:focus \{ outline: 2px solid Highlight/);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const token = name => {
    const hex = css.match(new RegExp(`--color-${name}:\\s*#([a-f0-9]{6})`, 'i'))?.[1];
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

test('enabled shared input/textarea hints meet AA on actual field surface tokens', () => {
    // Read the shared control rule rather than assuming the intended hint palette.
    const rule = css.match(/:is\(input, textarea\):enabled::placeholder\s*\{([^}]+)\}/)?.[1];
    assert.ok(rule, 'shared enabled-control placeholder rule');
    const colorToken = rule.match(/color:\s*var\(--color-([\w-]+)\)/)?.[1];
    const opacity = Number(rule.match(/opacity:\s*([\d.]+)/)?.[1]);
    const foreground = token(colorToken);
    for (const name of ['canvas', 'surface', 'surface-soft']) {
        const background = token(name);
        const rendered = foreground.map((channel, i) => channel * opacity + background[i] * (1 - opacity));
        const levels = [luminance(rendered), luminance(background)].sort((a, b) => a - b);
        const ratio = (levels[1] + 0.05) / (levels[0] + 0.05);
        assert.ok(ratio >= 4.5, `${name}: ${ratio.toFixed(3)}:1 must meet normal-text AA`);
    }
});

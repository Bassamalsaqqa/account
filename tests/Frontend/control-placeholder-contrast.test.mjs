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

test('increased contrast applies to search hint, action icons and whole-fill focus', () => {
    const more = css.slice(css.indexOf('@media (prefers-contrast: more)'), css.indexOf('@theme'));
    const color = name => {
        const hex = more.match(new RegExp('--ij-' + name + ':\\s*#([a-f0-9]{6})', 'i'))?.[1];
        assert.ok(hex, name);
        return luminance([0, 2, 4].map(i => parseInt(hex.slice(i, i + 2), 16)));
    };
    for (const bg of ['field', 'field-hover', 'field-focus']) {
        for (const fg of bg === 'field-focus' ? ['field-focus-icon', 'field-focus-hint'] : ['placeholder', 'field-icon']) {
            const [dark, light] = [color(bg), color(fg)].sort((a, b) => a - b);
            assert.ok((light + .05) / (dark + .05) >= 4.5, fg + ' on ' + bg);
        }
    }
    assert.match(css, /\.global-search-trigger\s*\{\s*color: var\(--ij-placeholder\)/);
    assert.match(css, /\.field-actions :is\(button, button:hover, button svg\) \{ color: var\(--ij-field-icon\)/);
});

test('standalone document gates use shared focus fills without merchant scripts or competing field styles', () => {
    const field = readFileSync(new URL('../../resources/views/components/public-password-field.blade.php', import.meta.url), 'utf8');
    assert.match(field, /<x-text-input\s[^>]*type="password"[^>]*required/);
    assert.match(field, /role="alert"[^>]*id="password-error"/);
    assert.match(field, /field\.setAttribute\('aria-describedby', error\.id\)/);
    for (const file of ['sales/share-landing', 'catalogs/public']) {
        const markup = readFileSync(new URL(`../../resources/views/${file}.blade.php`, import.meta.url), 'utf8');
        assert.match(markup, /@vite\(\['resources\/css\/app\.css'\]\)/);
        assert.doesNotMatch(markup + field, /resources\/js\/app\.js|@livewireScripts/);
        assert.match(markup, /<x-public-password-field\s/);
        assert.doesNotMatch(markup, /<(?:x-text-)?input\s[^>]*type="password"/);
        assert.doesNotMatch(markup + field, /\binput\b[^{<>]*\{[^}]*\b(?:border|outline|box-shadow)\s*:/);
    }
});

import assert from 'node:assert/strict';
import test from 'node:test';
import examples from '../../contracts/assistant/aliases/v1/examples.json' with { type: 'json' };
import { post } from '../../resources/js/assistant/protocol.js';

const now = '2026-12-31T12:01:00Z';
const reply = card => Response.json(card, { headers: { 'Cache-Control': 'private, no-store',
    'X-Assistant-Time': now, 'X-Assistant-Started-At': now } });

test('the shortcut examples round trip with no additional user or company identifiers', async () => {
    for (const [verb, cases] of Object.entries(examples)) {
        for (const { request, response } of cases) {
            const result = await post('aliases/' + verb, request, 'csrf', async (path, options) => {
                assert.equal(path, '/api/assistant/v1/aliases/' + verb);
                assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
                assert.equal(options.headers['X-Assistant-Aliases'], undefined);
                assert.deepEqual(JSON.parse(options.body), request);
                return reply(response);
            });
            assert.deepEqual(result.card, response);
        }
    }
});

test('a lookup requires matching key, nickname, distinct identities and a live revision', async () => {
    const { request, response } = examples.lookup[0];
    const { match } = response;
    for (const patch of [{ nickname: 'Other' }, { request_key: response.revision }, { revision: null },
        { actor: response.company }, { extra: true }, { match: { ...match, party: response.actor } },
        { match: { ...match, expires_at: now } }, { match: { ...match, confirmed_at: match.expires_at } }]) {
        await assert.rejects(post('aliases/lookup', request, 'csrf', async () => reply({ ...response, ...patch })), /UNVERIFIED/);
    }
    for (const patch of [{ nickname: 'A  B' }, { nickname: '\u3164' }, { nickname: 'Shop\u115F' }, { nickname: 'A-́B' }, { party_id: match.party.id }, { alias_version: 2 }]) {
        await assert.rejects(post('aliases/lookup', { ...request, ...patch }, 'csrf', assert.fail), /INVALID_REQUEST/);
    }
});

test('the shortcut contract pins the closed request and response shapes', async () => {
    const { createHash } = await import('node:crypto');
    const { readFile } = await import('node:fs/promises');
    const { valid } = await import('../../resources/js/assistant/protocol.js');
    const base = new URL('../../contracts/assistant/aliases/v1/', import.meta.url);
    const digest = bytes => createHash('sha256').update(bytes).digest('hex');
    const manifest = await readFile(new URL('manifest.sha256', base), 'utf8');
    assert.equal(digest(manifest), '0b7da4e91314fae8d0888bf7384bc61c8fcd8846e2dfa23cb374554f3f95e48f');
    for (const file of ['README.md', 'aliases.json', 'examples.json']) {
        assert.ok(manifest.split('\n').includes(digest(await readFile(new URL(file, base))) + '  ' + file));
    }
    const schema = JSON.parse(await readFile(new URL('aliases.json', base), 'utf8'));
    assert.deepEqual(Object.keys(schema['x-operations']).sort(), ['forget', 'lookup', 'remember']);
    for (const [verb, sides] of Object.entries(schema['x-operations'])) {
        for (const example of examples[verb]) {
            for (const side of ['request', 'response']) {
                const body = example[side];
                const accepts = value => valid(value, sides[side], schema.$defs);
                assert.ok(accepts(body));
                assert.equal(accepts({ ...body, extra: 1 }), false);
                for (const key of Object.keys(body)) {
                    const changed = { ...body };
                    delete changed[key];
                    assert.equal(accepts(changed), false);
                }
            }
        }
    }
});

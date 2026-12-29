import extension from '../../../contracts/assistant/profiles/v1/profiles.json' with { type: 'json' };
import api from '../../../contracts/assistant/v1/openapi.json' with { type: 'json' };

const profiles = extension['x-operations'];

export function check(condition, code = 'UNVERIFIED') {
    if (!condition) throw new Error(code);
}

const { schemas, requestBodies, responses } = api.components;
const refName = node => node.$ref.split('/').at(-1);
const encoder = new TextEncoder();

// Only the closed schema vocabulary of the pinned v1 protocol is supported.
export function valid(value, rule) {
    if (typeof rule === 'string') rule = schemas[rule];
    if (rule.$ref) return valid(value, rule.$ref.startsWith('#/$defs/') ? extension.$defs[refName(rule)] : refName(rule));
    if (rule.oneOf) return rule.oneOf.filter(branch => valid(value, branch)).length === 1;
    if ('const' in rule) return value === rule.const;
    if (rule.enum) return rule.enum.includes(value);

    switch (rule.type) {
    case 'object':
        return value !== null && typeof value === 'object' && !Array.isArray(value)
            && rule.required.every(key => Object.hasOwn(value, key))
            && Object.keys(value).every(key => Object.hasOwn(rule.properties, key) && valid(value[key], rule.properties[key]));
    case 'array':
        return Array.isArray(value) && value.length >= rule.minItems && value.length <= rule.maxItems
            && (!rule.uniqueItems || new Set(value).size === value.length)
            && value.every(item => valid(item, rule.items));
    case 'integer':
        return Number.isSafeInteger(value) && value >= rule.minimum && value <= rule.maximum;
    case 'null':
        return value === null;
    case 'boolean':
        return typeof value === 'boolean';
    case 'string':
        if (typeof value !== 'string' || /[\ud800-\udfff]/u.test(value)
            || (rule.maxLength && [...value].length > rule.maxLength)
            || (rule.pattern && !new RegExp(rule.pattern, 'u').test(value))) return false;
        if (rule.format === 'date' || rule.format === 'date-time') {
            const iso = rule.format === 'date' ? value + 'T00:00:00Z' : value;
            return !iso.startsWith('0000') && Number.isFinite(Date.parse(iso))
                && new Date(iso).toISOString() === iso.slice(0, -1) + '.000Z';
        }
        return true;
    default:
        return false;
    }
}

// JSON.parse alone loses duplicate keys and numeric spelling. Check the lexical
// constraints before handing the grammar and escaping to the native parser.
export function parseWire(text) {
    const containers = [];
    for (const [token, colon] of text.matchAll(/"(?:[^"\\]|\\.)*"([ \n\r\t]*:)?|[{}[\]]|-?[0-9][0-9eE+.-]*/g)) {
        if (token[0] === '"') {
            const value = JSON.parse(colon ? token.slice(0, -colon.length) : token);
            check(value.length <= 65536 && !/[\ud800-\udfff]/u.test(value));
            if (colon) {
                const keys = containers.at(-1);
                check(keys && !keys.has(value));
                keys.add(value);
            }
        } else if (token === '{' || token === '[') {
            check(containers.length < 32);
            containers.push(new Set());
        } else if (token === '}' || token === ']') {
            containers.pop();
        } else {
            check(Number.isSafeInteger(Number(token)) && String(Number(token)) === token);
        }
    }
    const parsed = JSON.parse(text);
    check(parsed !== null && typeof parsed === 'object');
    return parsed;
}

async function readBody(response) {
    const reader = response.body.getReader();
    const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
    let size = 0;
    let text = '';
    try {
        for (;;) {
            const { done, value } = await reader.read();
            if (done) return parseWire(text + decoder.decode());
            size += value.byteLength;
            check(size <= 1048576);
            text += decoder.decode(value, { stream: true });
        }
    } finally {
        await reader.cancel();
    }
}

const schema = definition => definition.content['application/json'].schema;

export async function post(action, request, csrf, send = fetch) {
    const path = '/api/assistant/v1/' + action;
    const operation = api.paths[path]?.post;
    const verb = action.startsWith('profiles/') ? action.slice(9) : '';
    const profile = Object.hasOwn(profiles, verb) ? profiles[verb] : null;
    const body = JSON.stringify(request);
    check(csrf && (profile || operation) && encoder.encode(body).length <= 65536
        && valid(request, profile?.request ?? schema(requestBodies[refName(operation.requestBody)])), 'INVALID_REQUEST');

    const result = await exchange(send, path, csrf, body, { 'Content-Type': 'application/json' });
    const expected = operation?.responses[result.status];
    const rule = profile
        ? (result.status === 200 ? profile.response : schemas['Error' + result.status])
        : expected && schema(responses[refName(expected)]);
    check(rule && valid(result.card, rule));
    if (result.status !== 200) throw new Error(result.card.code);
    return { card: result.card, started: result.started, time: result.time };
}

async function exchange(send, path, csrf, body, headers) {
    const response = await send(path, {
        method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store',
        headers: { ...headers, Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body, signal: AbortSignal.timeout(30000),
    });
    // Clear visibility even if the session boundary returned an HTML denial.
    check(![401, 403, 419].includes(response.status), 'DENIED_WITHOUT_DATA');
    const time = response.headers.get('X-Assistant-Time');
    const started = response.headers.get('X-Assistant-Started-At');
    check(valid(time, 'Instant') && valid(started, 'Instant') && started <= time
        && /^application\/json(?:\s*;\s*charset=utf-8)?$/i.test(response.headers.get('Content-Type'))
        && /(?:^|,)\s*no-store\s*(?:,|$)/i.test(response.headers.get('Cache-Control')));
    return { status: response.status, card: await readBody(response), started, time };
}

export async function digest(value) {
    const canonical = JSON.stringify(value, (_, item) => item && typeof item === 'object' && !Array.isArray(item)
        ? Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]])) : item);
    const bytes = await crypto.subtle.digest('SHA-256', encoder.encode(canonical));
    return 'sha256:' + Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');
}

export async function transfer(file, permit, csrf, send = fetch) {
    check(csrf && valid(permit, 'MediaPermit') && permit.content_type === file.type
        && file.size > 0 && file.size <= Math.min(2097152, permit.byte_limit), 'media_invalid');
    // A Blob lets the browser set an exact Content-Length, without filenames,
    // form fields, data URLs or a multipart envelope.
    const { card, status, started, time } = await exchange(send, '/api/assistant/v1/media/transfer', csrf, file, {
        'Content-Type': file.type, 'X-Assistant-Operation': permit.operation_ref, 'X-Assistant-Upload': permit.upload_ref,
    });
    if (status !== 200 && schemas['Error' + status] && valid(card, 'Error' + status)) throw Error(card.code);
    check(status === 200 && started < permit.expires_at && card.protocol_version === 1
        && card.operation_ref === permit.operation_ref && valid(card.media_ref, 'OpaqueToken')
        && valid(card.expires_at, 'Instant') && card.expires_at > time && Object.keys(card).length === 4);
    return { kind: 'media', operation_ref: card.operation_ref, media_ref: card.media_ref };
}

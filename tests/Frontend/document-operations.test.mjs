import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {flushQuantityBatch, enqueueDocumentOperation, enqueueQuantityStep, isDocumentBusy, isDocumentBlocked, resyncDocumentQueue, stepExactString, touchQuantityStepper} from '../../resources/js/document-operations.js';
import {barcodeEntry} from '../../resources/js/barcode-entry.js';
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

test('an inline-only error receives focus after saving without a duplicate alert summary', async t => {
    const previous = globalThis.window;
    t.after(() => { if (previous === undefined) delete globalThis.window; else globalThis.window = previous; });
    const frames = [];
    globalThis.window = {requestAnimationFrame: fn => frames.push(fn), dispatchEvent() {}};
    const calls = [];
    const expiry = {
        getClientRects: () => [{}],
        focus: () => calls.push('focus'),
        scrollIntoView: options => calls.push(options.block),
    };
    const wire = {
        $id: 'inline-expiry',
        $el: {isConnected: true, querySelector: () => null, querySelectorAll: () => [expiry]},
        async saveDraft() {},
    };
    await enqueueDocumentOperation(wire, 'saveDraft');
    assert.deepEqual(calls, []);
    while (frames.length) frames.shift()();
    assert.deepEqual(calls, ['focus', 'center']);
});

test('failed secondary helper stops queued Save and requires explicit review without replay', async () => {
    const calls = [];
    const wire = {$id: 'secondary-failure',
        async stepInventoryQuantity() { calls.push('step'); await wait(10); throw new Error('Disconnected'); },
        async save() { calls.push('save'); },
        async $refresh() { calls.push('refresh'); },
    };
    const step = enqueueDocumentOperation(wire, 'stepInventoryQuantity', ['up']);
    const save = enqueueDocumentOperation(wire, 'save');
    const results = await Promise.allSettled([step, save]);
    assert.deepEqual(results.map(result => result.status), ['rejected', 'rejected']);
    assert.deepEqual(calls, ['step']);
    assert.equal(isDocumentBlocked(wire), true);
    await resyncDocumentQueue(wire, true);
    assert.deepEqual(calls, ['step', 'refresh']);
    assert.equal(isDocumentBlocked(wire), false);
    await enqueueDocumentOperation(wire, 'save');
    assert.deepEqual(calls, ['step', 'refresh', 'save']);
});
function fixture(id, latency = 0) {
    const calls = [];
    const wire = {$id:id, lines:[{quantity:'1', product_id:10, product_unit_id:20, unit_price:'2.00', lots:[]}],
        async batchStepQuantity(index, expected, identity, directions) {
            calls.push({method:'quantity', expected, identity, directions:[...directions]});
            await wait(latency);
            // Test double uses integer-only BigInt; fractional arithmetic is tested on PHP/MariaDB.
            let quantity=BigInt(expected);
            for(const direction of directions) { const next=quantity+(direction==='up'?1n:-1n); if(next>0n) quantity=next; }
            wire.lines[index].quantity=String(quantity);
            return {ok:true,quantity:String(quantity)};
        },
        async saveDraft(){calls.push({method:'save',quantity:wire.lines[0].quantity});},
        async addLine(){calls.push({method:'add'});},
        async scanCameraBarcode(code){calls.push({method:'scan',code,quantity:wire.lines[0].quantity});return {ok:true};},
        async recalculate(){calls.push({method:'recalculate'});},
    };
    return {wire,calls};
}
test('20 taps coalesce to one request; no optimistic quantity; exact ordered intent retained', async()=>{
    const {wire,calls}=fixture('twenty',80);
    const taps=Array.from({length:20},()=>enqueueQuantityStep(wire,0,'up',{debounceMs:20}));
    assert.equal(wire.lines[0].quantity,'1'); assert.equal(isDocumentBusy(wire),true);
    await Promise.all(taps);
    assert.equal(calls.length,1); assert.deepEqual(calls[0].directions,Array(20).fill('up'));
    assert.equal(wire.lines[0].quantity,'21');assert.equal(isDocumentBusy(wire),false);
});
test('mixed directions preserve intermediate minimum rather than netting taps',async()=>{
    const {wire,calls}=fixture('mixed');
    await Promise.all(['down','down','up','up'].map(direction=>enqueueQuantityStep(wire,0,direction,{debounceMs:5})));
    assert.deepEqual(calls[0].directions,['down','down','up','up']);assert.equal(wire.lines[0].quantity,'3');
});
test('fractional strings delegated intact with no client decimal calculation',async()=>{
    const {wire}=fixture('fraction');wire.lines[0].quantity='1.250';
    wire.batchStepQuantity=async(index,expected,identity,directions)=>{
        assert.equal(expected,'1.250');assert.deepEqual(directions,['up','up']);return{ok:true,quantity:'1.27'};
    };
    const results=await Promise.all([enqueueQuantityStep(wire,0,'up'),enqueueQuantityStep(wire,0,'up')]);
    assert.equal(results[0].quantity,'1.27');assert.equal(wire.lines[0].quantity,'1.250');
});
test('Save Scan and Add flush a pending batch and wait behind it',async()=>{
    for(const method of ['saveDraft','scanCameraBarcode','addLine']){
        const {wire,calls}=fixture(`flush-${method}`,10);
        const taps=Array.from({length:20},()=>enqueueQuantityStep(wire,0,'up'));
        const operation=enqueueDocumentOperation(wire,method,['CODE']);
        await Promise.all([...taps,operation]);
        assert.deepEqual(calls.map(call=>call.method),['quantity',method==='saveDraft'?'save':method==='addLine'?'add':'scan']);
        if(method!=='addLine') assert.equal(calls[1].quantity,'21');
    }
});

test('one-step Confirm reaches the server after pending quantity changes', async () => {
    const {wire, calls} = fixture('confirm-after-quantity', 5);
    wire.saveAndConfirm = async () => calls.push({method: 'confirm', quantity: wire.lines[0].quantity});
    const tap = enqueueQuantityStep(wire, 0, 'up');
    const confirm = enqueueDocumentOperation(wire, 'saveAndConfirm');
    await Promise.all([tap, confirm]);
    assert.deepEqual(calls.map(call => call.method), ['quantity', 'confirm']);
    assert.equal(calls[1].quantity, '2');
    assert.equal(isDocumentBlocked(wire), false);
});
test('taps during an in-flight batch reserve FIFO before immediate Save and Scan',async()=>{
    const {wire,calls}=fixture('inflight',40);
    const first=enqueueQuantityStep(wire,0,'up',{debounceMs:0});await wait(5);
    const second=enqueueQuantityStep(wire,0,'up',{debounceMs:100});
    const third=enqueueQuantityStep(wire,0,'up',{debounceMs:100});
    const save=enqueueDocumentOperation(wire,'saveDraft');const scan=enqueueDocumentOperation(wire,'scanCameraBarcode',['NEXT']);
    await Promise.all([first,second,third,save,scan]);
    assert.deepEqual(calls.map(call=>call.method),['quantity','quantity','save','scan']);
    assert.deepEqual(calls.slice(0,2).map(call=>call.expected),['1','2']);assert.equal(calls[2].quantity,'4');
});
test('alternating row batches preserve global FIFO and bounded payloads',async()=>{
    const {wire,calls}=fixture('rows');wire.lines.push({...wire.lines[0],product_id:11});
    const pending=[enqueueQuantityStep(wire,0,'up'),enqueueQuantityStep(wire,1,'up'),enqueueQuantityStep(wire,0,'down')];
    await Promise.all(pending);assert.deepEqual(calls.map(call=>call.identity.product_id),[10,11,10]);
    const next=fixture('bounded');await Promise.all(Array.from({length:201},()=>enqueueQuantityStep(next.wire,0,'up',{debounceMs:1})));
    assert.deepEqual(next.calls.map(call=>call.directions.length),[100,100,1]);assert.equal(next.wire.lines[0].quantity,'202');
});
test('ambiguous quantity failure quarantines subsequent quantities and every queued operation; no replay',async()=>{
    const {wire,calls}=fixture('failure');let requests=0;
    wire.batchStepQuantity=async()=>{requests++;await wait(5);throw Error('network timeout');};
    const first=enqueueQuantityStep(wire,0,'up',{debounceMs:0});
    const save=enqueueDocumentOperation(wire,'saveDraft');const scan=enqueueDocumentOperation(wire,'scanCameraBarcode',['NEXT']);
    const outcomes=await Promise.allSettled([first,save,scan]);assert.ok(outcomes.every(result=>result.status==='rejected'));
    assert.equal(requests,1);assert.equal(calls.length,0);assert.equal(isDocumentBlocked(wire),true);
    await assert.rejects(enqueueDocumentOperation(wire,'saveDraft'),/blocked/);await wait(20);assert.equal(requests,1);
    await resyncDocumentQueue(wire);assert.equal(isDocumentBlocked(wire),false);assert.equal(requests,1);
    assert.deepEqual(calls.map(call=>call.method),['recalculate']);
    await enqueueDocumentOperation(wire,'saveDraft');assert.equal(calls.at(-1).quantity,'1');
});
test('server refusal and changed lots quarantine without applying or saving the wrong row',async()=>{
    for(const refusal of [false,true]){
        const {wire,calls}=fixture(`stale-${refusal}`);
        if(refusal)wire.batchStepQuantity=async()=>({ok:false,message:'stale quantity'});
        const tap=enqueueQuantityStep(wire,0,'up');if(!refusal)wire.lines[0].lots=[{lot_id:55,quantity:'1'}];
        const save=enqueueDocumentOperation(wire,'saveDraft');await Promise.all([assert.rejects(tap),assert.rejects(save)]);
        assert.equal(calls.length,0);assert.equal(wire.lines[0].quantity,'1');await resyncDocumentQueue(wire);
    }
});
test('recovery cannot start during an unresolved request and failed recovery remains quarantined',async()=>{
    const {wire}=fixture('recovery');let finish;wire.batchStepQuantity=()=>new Promise((resolve,reject)=>{finish=()=>reject(Error('timeout'));});
    const tap=enqueueQuantityStep(wire,0,'up',{debounceMs:0});await wait(5);
    await resyncDocumentQueue(wire);assert.equal(isDocumentBusy(wire),true);
    finish();await assert.rejects(tap);wire.recalculate=async()=>{throw Error('still offline');};
    await assert.rejects(resyncDocumentQueue(wire));assert.equal(isDocumentBlocked(wire),true);
});
test('an unresolved save shows guidance without releasing the queue or triggering another request', async t => {
    const template = readFileSync(new URL('../../resources/views/components/draft-operation-feedback.blade.php', import.meta.url), 'utf8');
    const mount = new Function('$wire', 'window', 'setTimeout', 'clearTimeout', 'return (' + template.match(/x-data="([^"]+)"/)[1] + ')');
    const {wire, calls} = fixture('unresolved-save');
    let finish, timeout;
    wire.saveDraft = () => new Promise(resolve => { calls.push('saveDraft'); finish = resolve; });
    const previous = globalThis.window;
    t.after(() => { if (previous === undefined) delete globalThis.window; else globalThis.window = previous; });
    globalThis.window = {isDocumentBusy, isDocumentBlocked, dispatchEvent: event => panel.queueState(event.detail)};
    const panel = mount(wire, window, (fn, ms) => {
        assert.equal(ms, 30000);
        assert.equal(timeout, undefined);
        timeout = fn;
        return 1;
    }, () => { timeout = undefined; });
    const ticks = [], frames = [], scrolls = [];
    let laidOut = false;
    panel.$nextTick = fn => ticks.push(fn);
    window.requestAnimationFrame = fn => frames.push(fn);
    panel.$el = {
        isConnected: true,
        getClientRects: () => laidOut ? [{}] : [],
        scrollIntoView: options => scrolls.push(options),
    };
    panel.init();
    const save = enqueueDocumentOperation(wire, 'saveDraft');
    assert.equal(panel.waiting, false);
    panel.queueState({id: 'another', busy: false});
    timeout();
    assert.equal(panel.waiting, true);
    // The tick can run while x-show still has display:none. Scrolling then has no effect.
    assert.equal(frames.length, 0);
    ticks.shift()();
    assert.deepEqual(scrolls, []);
    laidOut = true;
    assert.equal(frames.length, 1);
    frames.shift()();
    assert.deepEqual(scrolls, [{block: 'center', behavior: 'instant'}]);
    assert.equal(isDocumentBusy(wire), true);
    assert.equal(isDocumentBlocked(wire), false);
    assert.deepEqual(calls, ['saveDraft']);
    finish();
    await save;
    assert.equal(panel.waiting, false);
    assert.equal(timeout, undefined);
    assert.deepEqual(calls, ['saveDraft']);

    // Recovery may settle before Alpine hides the panel, or the form may disappear.
    const recovery = recovering => panel.queueState({id: wire.$id, busy: false, blocked: true, recovering});
    for (const race of ['settled', 'hidden', 'detached']) {
        recovery(true);
        timeout();
        ticks.shift()();
        if (race === 'settled') recovery(false);
        laidOut = race !== 'hidden';
        panel.$el.isConnected = race !== 'detached';
        frames.shift()();
        assert.equal(scrolls.length, 1, race);
        recovery(false);
    }
});
test('payment recovery focuses only a visible action for a still-blocked operation', () => {
    const template = readFileSync(new URL('../../resources/views/components/draft-operation-feedback.blade.php', import.meta.url), 'utf8');
    const mount = new Function('$wire', 'window', 'return (' + template.match(/x-data="([^"]+)"/)[1] + ')');
    const frames = [];
    const panel = mount({$id: 'payment'}, {
        isDocumentBusy: () => false, isDocumentBlocked: () => false,
        requestAnimationFrame: fn => frames.push(fn),
    });
    let focused = 0;
    panel.$nextTick = fn => fn();
    panel.$refs = {review: {isConnected: true, disabled: false, getClientRects: () => [{}], focus: () => focused++}};
    const state = blocked => panel.queueState({id: 'payment', blocked, busy: false, recovering: false});
    state(true);
    state(false);
    frames.shift()();
    assert.equal(focused, 0);
    state(true);
    frames.shift()();
    assert.equal(focused, 1);
    panel.$refs.review.isConnected = false;
    state(true);
    frames.shift()();
    assert.equal(focused, 1);
});
test('unresolved request times out truthfully; recovery waits for its late response and never replays',async()=>{
    const {wire,calls}=fixture('never-settles');let finish;let requests=0;
    const {controller} = createStepperController(wire);
    wire.batchStepQuantity=()=>{requests++;return new Promise(resolve=>{finish=()=>{wire.lines[0].quantity='2';resolve({ok:true,quantity:'2'});};});};
    const tap=enqueueQuantityStep(wire,0,'up',{debounceMs:0,timeoutMs:10});
    const save=enqueueDocumentOperation(wire,'saveDraft');
    const outcomes=await Promise.allSettled([tap,save]);
    assert.ok(outcomes.every(result=>result.status==='rejected'));
    assert.equal(isDocumentBlocked(wire),true);assert.equal(isDocumentBusy(wire),true);
    controller.onOperationState({id: wire.$id, blocked: true, busy: isDocumentBusy(wire), failedTargets: [{index: 0, field: 'quantity'}]});
    assert.equal(controller.shouldShowRecoveryCard(), false);
    await assert.rejects(resyncDocumentQueue(wire),/Wait/);assert.equal(calls.length,0);
    finish();await wait(1);assert.equal(isDocumentBusy(wire),false);assert.equal(isDocumentBlocked(wire),true);
    controller.onOperationState({id: wire.$id, blocked: true, busy: isDocumentBusy(wire), failedTargets: [{index: 0, field: 'quantity'}]});
    assert.equal(controller.shouldShowRecoveryCard(), true);
    await resyncDocumentQueue(wire);assert.equal(wire.lines[0].quantity,'2');assert.equal(requests,1);
    assert.deepEqual(calls.map(call=>call.method),['recalculate']);
});
test('legacy generic FIFO stays serialized and independent documents remain independent',async()=>{
    const trace=[];let active=0,max=0;
    const perform=async name=>{active++;max=Math.max(max,active);await wait(5);trace.push(name);active--;if(name==='fail')throw Error('refused');};
    const wire={$id:'legacy',scanCameraBarcode:code=>perform(code),incrementQuantity:()=>perform('quantity'),saveDraft:()=>perform('save')};
    await Promise.all([enqueueDocumentOperation(wire,'scanCameraBarcode',['first']),enqueueDocumentOperation(wire,'incrementQuantity'),enqueueDocumentOperation(wire,'scanCameraBarcode',['fail']).catch(()=>false),enqueueDocumentOperation(wire,'saveDraft').catch(()=>false)]);
    assert.deepEqual(trace,['first','quantity','fail']);assert.equal(isDocumentBlocked(wire),true);assert.equal(max,1);assert.equal(isDocumentBusy(wire),false);
    await assert.rejects(enqueueDocumentOperation(wire,'post'));const other=fixture('separate');await enqueueDocumentOperation(other.wire,'saveDraft');
});
test('the scan panel stays open while the item is being added and review feedback arrives', async () => {
    const template = readFileSync(new URL('../../resources/views/livewire/partials/trade-item-search.blade.php', import.meta.url), 'utf8');
    const toggle = template.match(/<button[^>]*aria-controls="[^"]*-scan"[^>]*>/)?.[0];
    assert.ok(toggle);
    const disabled = toggle.match(/:disabled="([^"]+)"/)?.[1];
    assert.ok(disabled);
    const canClose = new Function('scanOpen', 'documentBusy', 'return !(' + disabled + ')');
    const wire = {$id: 'pending-review', async scanCameraBarcode() {
        await wait(5);
        return {ok: true, requiresReview: true, message: 'Item added. Check the other quantity.'};
    }};
    const scanner = barcodeEntry(wire);
    scanner.entry = 'ALREADY-ADDED';
    const result = scanner.submit();
    assert.equal(canClose(true, isDocumentBusy(wire)), false);
    assert.equal(canClose(false, isDocumentBusy(wire)), true);
    await result;
    assert.equal(scanner.feedback, 'Item added. Check the other quantity.');
    assert.equal(scanner.entry, '');
    assert.equal(canClose(true, isDocumentBusy(wire)), true);
});
test('corrected totals retire review warnings without clearing rejected scans', async () => {
    const wire = {$id: 'review-corrected', scanCameraBarcode: async code => code === 'OK'
        ? {ok:true, requiresReview:true, message:'Fix the other lines'}
        : {ok:false, message:'Unknown barcode'}};
    const entry = barcodeEntry(wire);
    entry.entry = 'OK';
    await entry.submit();
    entry.resolveReview(false);
    assert.equal(entry.feedback, 'Fix the other lines');
    entry.resolveReview(true);
    assert.equal(entry.feedback, '');
    assert.equal(entry.entry, '');
    entry.entry = 'UNKNOWN';
    await entry.submit();
    entry.resolveReview(true);
    assert.equal(entry.feedback, 'Unknown barcode');
    assert.equal(entry.entry, 'UNKNOWN');
});
test('hardware strings remain intact and review-required scan never restores already-added code',async()=>{
    const received=[];const wire={$id:'hardware',scanCameraBarcode:async code=>{received.push(code);await wait(5);return {ok:true};}};
    const entry=barcodeEntry(wire);entry.$el={dataset:{networkError:'offline'}};entry.entry='A';const a=entry.submit();entry.entry='B';const b=entry.submit();entry.entry='typing';
    await Promise.all([a,b]);assert.deepEqual(received,['A','B']);assert.equal(entry.entry,'typing');
    wire.scanCameraBarcode=async()=>({ok:true,requiresReview:true,message:'Review other lines'});entry.entry='ALREADY-ADDED';await entry.submit();
    assert.equal(entry.entry,'');assert.equal(entry.scanned,false);assert.equal(entry.feedback,'Review other lines');
});
test('custom quantity field like return_quantity steps properly with coalesced batch', async () => {
    const calls = [];
    const wire = {
        $id: 'return-qty',
        lines: [{return_quantity: '0', sales_invoice_line_id: 101, unit_price: '5.00'}],
        async batchStepQuantity(index, expected, identity, directions, field) {
            calls.push({index, expected, identity, directions: [...directions], field});
            let qty = BigInt(expected);
            for (const dir of directions) {
                if (dir === 'up') qty += 1n;
                else if (dir === 'down' && qty > 0n) qty -= 1n;
            }
            wire.lines[index].return_quantity = String(qty);
            return {ok: true, quantity: String(qty)};
        },
    };
    const taps = Array.from({length: 5}, () => enqueueQuantityStep(wire, 0, 'up', {field: 'return_quantity', debounceMs: 10}));
    await Promise.all(taps);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].field, 'return_quantity');
    assert.equal(calls[0].expected, '0');
    assert.deepEqual(calls[0].directions, Array(5).fill('up'));
    assert.equal(wire.lines[0].return_quantity, '5');
});
test('stepExactString performs exact arithmetic with no floating point errors', () => {
    // Integer mode
    assert.equal(stepExactString('0', 'up', '1'), '1');
    assert.equal(stepExactString('1', 'up', '1'), '2');
    assert.equal(stepExactString('2', 'down', '1'), '1');
    assert.equal(stepExactString('1', 'down', '1'), '0');
    assert.equal(stepExactString('0', 'down', '1'), '0');
    assert.equal(stepExactString('999999999999999999', 'up', '1'), '1000000000000000000');

    // Fractional quantum mode (matching PHP unit decimal quantum)
    assert.equal(stepExactString('1.50', 'up', '0.01'), '1.51');
    assert.equal(stepExactString('1.51', 'down', '0.01'), '1.50');
    assert.equal(stepExactString('1.5', 'up', '0.1'), '1.6');
    assert.equal(stepExactString('1.5', 'down', '0.1'), '1.4');
    assert.equal(stepExactString('1.000000', 'up', '0.000001'), '1.000001');
    assert.equal(stepExactString('1.000001', 'down', '0.000001'), '1.000000');
    assert.equal(stepExactString('0.005', 'down', '0.01', '0'), '0.000');

    // Clamping min and max
    assert.equal(stepExactString('0', 'down', '1', '0'), '0');
    assert.equal(stepExactString('10', 'up', '1', '0', '10'), '10');
    assert.equal(stepExactString('5.5', 'up', '1', '0', '6'), '6.0');

    // Backward-compatibility boolean flags
    assert.equal(stepExactString('1.50', 'up', true), '1.51');
    assert.equal(stepExactString('2', 'up', false), '3');

    // Malformed/empty edge cases
    assert.equal(stepExactString('', 'up', '1'), '1');
    assert.equal(stepExactString(null, 'up', '1'), '1');
    assert.equal(stepExactString(undefined, 'up', '1'), '1');
});

for (const reviewFirst of [false, true]) {
    test(`actual mobile ${reviewFirst ? 'Review' : 'Confirm'} handler flushes pending quantity edits and suppresses double clicks`, async () => {
        const {readFileSync} = await import('node:fs');
        const template = readFileSync(new URL('../../resources/views/components/document-mobile-actions.blade.php', import.meta.url), 'utf8');
        const source = template.match(/data-mobile-confirm @click="([^"]+)"/)[1];
        const handler = source.replace("{{ $reviewFirst ? '[true]' : '[]' }}", reviewFirst ? '[true]' : '[]');
        const {wire, calls} = fixture('mobile-confirm-' + reviewFirst, 10);
        wire.saveAndConfirm = async (...args) => calls.push({method: 'confirm', args, quantity: wire.lines[0].quantity});
        const state = {saving: false, operationFailed: false};
        const click = new Function('window', '$wire', 'document', `with (this) { ${handler} }`);
        const browser = {enqueueDocumentOperation, isDocumentBlocked};
        const document = {querySelectorAll: () => []};
        const pending = enqueueQuantityStep(wire, 0, 'up', {debounceMs: 50});
        click.call(state, browser, wire, document);
        click.call(state, browser, wire, document);
        assert.equal(state.saving, true);
        await pending;
        await wait(25);
        assert.deepEqual(calls.map(call => call.method), ['quantity', 'confirm']);
        assert.equal(calls[1].quantity, '2');
        assert.deepEqual(calls[1].args, reviewFirst ? [true] : []);
        assert.equal(state.saving, false);
    });
}

function createStepperController(wire, config = {}, initialValue = '1') {
    const qtyInput = { value: initialValue };
    const controller = touchQuantityStepper(wire, config);
    controller.$refs = { qtyInput };
    return { controller, qtyInput };
}

test('touchQuantityStepper pending, optimistic clamp, coalesced commit, and custom field lifecycle', async () => {
    const calls = [];
    const wire = {
        $id: 'stepper-lifecycle',
        lines: [{ return_quantity: '1.00', product_id: 10 }],
        async batchStepQuantity(index, expected, identity, directions, field) {
            calls.push({ index, expected, directions: [...directions], field });
            await wait(15);
            let current = expected;
            for (const dir of directions) {
                current = stepExactString(current, dir, '0.01', '0', '1.02');
            }
            wire.lines[index][field] = current;
            return { ok: true, quantity: current };
        },
    };
    const { controller, qtyInput } = createStepperController(wire, {
        index: 0,
        quantum: '0.01',
        min: '0',
        max: '1.02',
        field: 'return_quantity',
        debounceMs: 10,
    }, '1.00');

    const p1 = controller.tap('up');
    const p2 = controller.tap('up');
    const p3 = controller.tap('up');
    assert.equal(controller.pending, 3);
    assert.equal(controller.failed, false);
    assert.equal(qtyInput.value, '1.02');
    assert.equal(controller.optimisticQty, '1.02');

    await Promise.all([p1, p2, p3]);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].field, 'return_quantity');
    assert.deepEqual(calls[0].directions, ['up', 'up', 'up']);
    assert.equal(controller.pending, 0);
    assert.equal(controller.confirmedQty, '1.02');
    assert.equal(controller.optimisticQty, null);
    assert.equal(qtyInput.value, '1.02');
});

test('touchQuantityStepper ignores stale epoch responses after manual typing on both resolve and reject', async () => {
    let finishFirst;
    const wireResolve = {
        $id: 'stepper-epoch-resolve',
        lines: [{ quantity: '1', product_id: 10 }],
        batchStepQuantity() {
            return new Promise(resolve => { finishFirst = () => resolve({ ok: true, quantity: '2' }); });
        },
    };
    const { controller: c1, qtyInput: input1 } = createStepperController(wireResolve, { index: 0, debounceMs: 0 }, '1');
    const staleSuccess = c1.tap('up');
    await wait(5);
    assert.equal(c1.pending, 1);
    assert.equal(input1.value, '2');

    // User manually types before in-flight batch settles
    input1.value = '7';
    c1.onInputTyped();
    assert.equal(c1.optimisticQty, null);
    assert.equal(c1.confirmedQty, null);

    finishFirst();
    await staleSuccess;
    assert.equal(c1.pending, 0);
    assert.equal(c1.failed, false);
    assert.equal(c1.confirmedQty, null);
    assert.equal(input1.value, '7');

    // Stale rejection must also not clobber typed value or flag failure
    let failFirst;
    const wireReject = {
        $id: 'stepper-epoch-reject',
        lines: [{ quantity: '1', product_id: 10 }],
        batchStepQuantity() {
            return new Promise((_, reject) => { failFirst = () => reject(new Error('network error')); });
        },
    };
    const { controller: c2, qtyInput: input2 } = createStepperController(wireReject, { index: 0, debounceMs: 0 }, '1');
    const staleFailure = c2.tap('up');
    await wait(5);
    input2.value = '9';
    c2.onInputTyped();

    failFirst();
    await staleFailure;
    assert.equal(c2.pending, 0);
    assert.equal(c2.failed, false);
    assert.equal(input2.value, '9');
});

test('touchQuantityStepper newer tap supersedes earlier in-flight tap epoch until latest settles', async () => {
    let resolveFirst;
    let resolveSecond;
    let callNum = 0;
    const wire = {
        $id: 'stepper-overlapping-batches',
        lines: [{ quantity: '1', product_id: 10 }],
        batchStepQuantity(index, expected, identity, directions) {
            callNum++;
            if (callNum === 1) {
                return new Promise(resolve => { resolveFirst = () => { wire.lines[0].quantity = '2'; resolve({ ok: true, quantity: '2' }); }; });
            }
            return new Promise(resolve => { resolveSecond = () => { wire.lines[0].quantity = '3'; resolve({ ok: true, quantity: '3' }); }; });
        },
    };
    const { controller, qtyInput } = createStepperController(wire, { index: 0, debounceMs: 0 }, '1');
    const first = controller.tap('up');
    await wait(5);
    const second = controller.tap('up');
    assert.equal(controller.pending, 2);
    assert.equal(qtyInput.value, '3');

    resolveFirst();
    await first;
    assert.equal(controller.pending, 1);
    assert.equal(qtyInput.value, '3');
    assert.equal(controller.optimisticQty, '3');

    await wait(5);
    resolveSecond();
    await second;
    assert.equal(controller.pending, 0);
    assert.equal(controller.confirmedQty, '3');
    assert.equal(controller.optimisticQty, null);
    assert.equal(qtyInput.value, '3');
});

test('touchQuantityStepper focus flushes pending batch, failure rolls back display, and resync recovers', async () => {
    let shouldFail = true;
    let calls = 0;
    const wire = {
        $id: 'stepper-resync',
        lines: [{ quantity: '4', product_id: 10 }],
        async batchStepQuantity() {
            calls++;
            throw new Error('Disconnected');
        },
        async recalculate() {
            if (shouldFail) throw new Error('Still offline');
            wire.lines[0].quantity = '4';
        },
    };
    const { controller, qtyInput } = createStepperController(wire, { index: 0, debounceMs: 120 }, '4');
    const pendingTap = controller.tap('up');
    assert.equal(controller.pending, 1);
    assert.equal(qtyInput.value, '5');

    // Focus flushes immediately instead of waiting 120ms debounce
    controller.onInputFocus();
    await pendingTap;
    assert.equal(calls, 1);
    assert.equal(controller.pending, 0);
    assert.equal(controller.failed, true);
    assert.equal(qtyInput.value, '4');

    // Foreign document-operation-state event is ignored; matching event updates failed flag
    controller.onOperationState({ id: 'other-doc', blocked: false, busy: false });
    assert.equal(controller.failed, true);
    controller.onOperationState({ id: wire.$id, blocked: false, busy: false });
    assert.equal(controller.failed, false);
    controller.onOperationState({ id: wire.$id, blocked: true, busy: false });
    assert.equal(controller.failed, true);

    // Failed resync preserves failed=true and clears recovering
    await controller.resync();
    assert.equal(controller.recovering, false);
    assert.equal(controller.failed, true);

    // Successful resync clears failed and unblocks queue
    shouldFail = false;
    await controller.resync();
    assert.equal(controller.recovering, false);
    assert.equal(controller.failed, false);
    assert.equal(isDocumentBlocked(wire), false);
});

test('touchQuantityStepper registers on window and Alpine.data safely before or at alpine:init', async () => {
    const { readFileSync } = await import('node:fs');
    const sourceUrl = new URL('../../resources/js/document-operations.js', import.meta.url).href;
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;
    try {
        // Case A: window.Alpine already present before module import
        const registeredA = new Map();
        globalThis.window = {
            Alpine: { data(name, fn) { registeredA.set(name, fn); } },
            dispatchEvent() {},
        };
        globalThis.document = { addEventListener() {} };
        await import(`${sourceUrl}?case=pre-alpine`);
        assert.equal(typeof globalThis.window.touchQuantityStepper, 'function');
        assert.equal(registeredA.get('touchQuantityStepper'), globalThis.window.touchQuantityStepper);

        // Case B: window.Alpine arrives on alpine:init after module import
        const registeredB = new Map();
        const listeners = new Map();
        globalThis.window = { dispatchEvent() {} };
        globalThis.document = {
            addEventListener(type, fn) { listeners.set(type, fn); },
        };
        await import(`${sourceUrl}?case=deferred-alpine`);
        assert.equal(typeof globalThis.window.touchQuantityStepper, 'function');
        assert.equal(typeof listeners.get('alpine:init'), 'function');
        globalThis.window.Alpine = { data(name, fn) { registeredB.set(name, fn); } };
        listeners.get('alpine:init')();
        assert.equal(registeredB.get('touchQuantityStepper'), globalThis.window.touchQuantityStepper);
    } finally {
        if (prevWindow === undefined) delete globalThis.window;
        else globalThis.window = prevWindow;
        if (prevDocument === undefined) delete globalThis.document;
        else globalThis.document = prevDocument;
    }

    const template = readFileSync(new URL('../../resources/views/components/touch-quantity-stepper.blade.php', import.meta.url), 'utf8');
    assert.match(template, /x-data="touchQuantityStepper\(\$wire,/);
    assert.match(template, /data-quantum="\{\{\s*\$quantum\s*\}\}"/);
    assert.match(template, /data-min="\{\{\s*\$minVal\s*\}\}"/);
    assert.match(template, /data-max="\{\{\s*\$maxVal \?\? ''\s*\}\}"/);
    assert.doesNotMatch(template, /optimisticQty|confirmedQty|batchEpoch/);
});

test('touchQuantityStepper reads dynamic quantum, min, and max from stepperMeta across unit and product switches on a retained row', async () => {
    let activeUnitId = 10;
    const wire = {
        $id: 'wire-unit-switch',
        lines: [{row_key: 'row-1', product_id: 7, product_unit_id: 10, item_description: 'Sugar', quantity: '1'}],
        $get(path) {
            if (path === 'lines') return this.lines;
            return undefined;
        },
        async batchStepQuantity(index, expectedQty, identity, directions) {
            assert.equal(identity.product_unit_id, activeUnitId);
            const meta = controller.$refs.stepperMeta.dataset;
            let next = expectedQty;
            for (const d of directions) {
                next = stepExactString(next, d, meta.quantum, meta.min, meta.max === '' ? null : meta.max);
            }
            this.lines[index].quantity = next;
            return { ok: true, quantity: next, documentTotalsValid: false };
        },
    };

    const controller = touchQuantityStepper(wire, {
        index: 0,
        rowKey: 'row-1',
        quantum: '1',
        min: '0',
        max: '2',
        field: 'quantity',
        debounceMs: 5,
    });
    const stepperMeta = {
        dataset: {
            lineIndex: '0',
            rowKey: 'row-1',
            quantum: '1',
            min: '0',
            max: '2',
        },
    };
    const qtyInput = { value: '1' };
    controller.$refs = { qtyInput, stepperMeta };

    await controller.tap('up');
    assert.equal(qtyInput.value, '2');

    // Switch retained row to a fractional unit with min 0.25, step 0.25, and no max bound (data-max="")
    activeUnitId = 20;
    wire.lines[0].product_unit_id = 20;
    wire.lines[0].quantity = '1';
    qtyInput.value = '1';
    stepperMeta.dataset.quantum = '0.25';
    stepperMeta.dataset.min = '0.25';
    stepperMeta.dataset.max = '';
    controller.onOperationState({ id: wire.$id, busy: false, blocked: false });

    await controller.tap('up');
    assert.equal(qtyInput.value, '1.25');
    await controller.tap('up');
    await controller.tap('up');
    await controller.tap('up');
    assert.equal(qtyInput.value, '2.00');
    await controller.tap('up');
    assert.equal(qtyInput.value, '2.25');

    // Switch retained row again to a capped product with quantum 0.5, min 0.5, max 1.5
    activeUnitId = 30;
    wire.lines[0].product_id = 8;
    wire.lines[0].product_unit_id = 30;
    wire.lines[0].quantity = '1';
    qtyInput.value = '1';
    stepperMeta.dataset.quantum = '0.5';
    stepperMeta.dataset.min = '0.5';
    stepperMeta.dataset.max = '1.5';

    await controller.tap('up');
    await controller.tap('up');
    assert.equal(qtyInput.value, '1.5');
    await controller.tap('down');
    await controller.tap('down');
    await controller.tap('down');
    assert.equal(qtyInput.value, '0.5');
});

test('touchQuantityStepper feedback uses permanent reserved slot and shows recovery card only for failing row', async () => {
    const { readFileSync } = await import('node:fs');
    const template = readFileSync(new URL('../../resources/views/components/touch-quantity-stepper.blade.php', import.meta.url), 'utf8');
    assert.match(template, /data-stepper-feedback[\s\S]*role="status"[\s\S]*aria-live="polite"/);
    assert.match(template, /h-6 min-h-6 max-h-6/);
    assert.doesNotMatch(template, /x-show="pending \|\| failed"/);
    assert.match(template, /<template x-if="shouldShowRecoveryCard\(\)">/);

    const listeners = [];
    const prevWindow = globalThis.window;
    try {
        globalThis.window = {
            dispatchEvent(event) {
                for (const fn of listeners) fn(event.detail);
            },
        };
        const wire = {
            $id: 'stepper-reserved-slot-doc',
            lines: [
                { row_key: 'row-a', quantity: '1' },
                { row_key: 'row-b', quantity: '2' },
            ],
            async batchStepQuantity() {
                throw new Error('Offline');
            },
            async recalculate() {},
        };

        const rowA = touchQuantityStepper(wire, { index: 0, rowKey: 'row-a', debounceMs: 5 });
        const rowB = touchQuantityStepper(wire, { index: 1, rowKey: 'row-b', debounceMs: 5 });
        rowA.$refs = { qtyInput: { value: '1' }, stepperMeta: { dataset: { lineIndex: '0', rowKey: 'row-a', quantum: '1', min: '0', max: '' } } };
        rowB.$refs = { qtyInput: { value: '2' }, stepperMeta: { dataset: { lineIndex: '1', rowKey: 'row-b', quantum: '1', min: '0', max: '' } } };
        listeners.push(detail => rowA.onOperationState(detail), detail => rowB.onOperationState(detail));

        await rowA.tap('up');
        assert.equal(rowA.failed, true);
        assert.equal(rowA.shouldShowRecoveryCard(), true);
        assert.equal(rowB.failed, true);
        assert.equal(rowB.shouldShowRecoveryCard(), false);

        await rowA.resync();
        assert.equal(rowA.failed, false);
        assert.equal(rowA.shouldShowRecoveryCard(), false);
        assert.equal(rowB.failed, false);
        assert.equal(rowB.shouldShowRecoveryCard(), false);
    } finally {
        if (prevWindow === undefined) delete globalThis.window;
        else globalThis.window = prevWindow;
    }
});

test('two quarantined rows elect one recovery card and share recovery admission', async () => {
    const previous = globalThis.window;
    const controllers = [];
    globalThis.window = {dispatchEvent: event => controllers.forEach(row => row.onOperationState(event.detail))};
    let rejectStep;
    let finishRecovery;
    let recoveryCalls = 0;
    const wire = {
        $id: 'two-row-shared-recovery',
        lines: [{row_key: 'a', return_quantity: '1'}, {row_key: 'b', return_quantity: '2'}],
        batchStepQuantity: () => new Promise((resolve, reject) => { rejectStep = reject; }),
        recalculate: () => { recoveryCalls++; return new Promise(resolve => { finishRecovery = resolve; }); },
    };
    try {
        for (const [index, rowKey] of ['a', 'b'].entries()) {
            controllers.push(createStepperController(wire, {index, rowKey, field: 'return_quantity', debounceMs: 0}, String(index + 1)).controller);
        }
        const first = controllers[0].tap('up');
        flushQuantityBatch(wire);
        const second = controllers[1].tap('up');
        rejectStep(Error('offline'));
        await Promise.all([first, second]);
        assert.deepEqual(controllers.map(row => row.shouldShowRecoveryCard()), [true, false]);
        const recoveryA = controllers[0].resync();
        const recoveryB = controllers[1].resync();
        await Promise.resolve();
        assert.equal(recoveryCalls, 1);
        assert.deepEqual(controllers.map(row => row.recovering), [true, true]);
        finishRecovery();
        await Promise.all([recoveryA, recoveryB]);
        assert.equal(isDocumentBlocked(wire), false);
        assert.deepEqual(controllers.map(row => row.shouldShowRecoveryCard()), [false, false]);
        assert.deepEqual(controllers.map(row => row.recovering), [false, false]);
    } finally {
        if (previous === undefined) delete globalThis.window;
        else globalThis.window = previous;
    }
});

test('switching return source with rows uses form recovery, never a quantity alert or automatic replay', async t => {
    const previous = globalThis.window;
    t.after(() => { if (previous === undefined) delete globalThis.window; else globalThis.window = previous; });
    let attempts = 0;
    const wire = {
        $id: 'return-change-with-items',
        $el: {hasAttribute: name => name === 'data-document-save-review'},
        lines: [{return_quantity: '3'}],
        async selectSource() { attempts++; throw Error('body interrupted'); },
        async $refresh() {},
    };
    const row = touchQuantityStepper(wire, {index: 0, field: 'return_quantity'});
    row.$refs = {qtyInput: {value: '3'}};
    globalThis.window = {dispatchEvent(event) { row.onOperationState(event.detail); }};
    await assert.rejects(enqueueDocumentOperation(wire, 'selectSource', ['7']), /interrupted/);
    assert.equal(row.recovering, true);
    assert.equal(row.failed, false);
    assert.equal(row.shouldShowRecoveryCard(), false);
    await resyncDocumentQueue(wire, true);
    assert.equal(row.recovering, false);
    assert.equal(attempts, 1);
    assert.equal(row.$refs.qtyInput.value, '3');
});

test('direct confirmation refusal centers the inline explanation and retry without stealing editing focus', async t => {
    const previous = globalThis.window;
    t.after(() => { if (previous === undefined) delete globalThis.window; else globalThis.window = previous; });
    const frames = [];
    globalThis.window = {requestAnimationFrame: fn => frames.push(fn), dispatchEvent() {}};
    const calls = [];
    const review = {focus: () => calls.push('review')};
    const actions = {querySelector: () => review, scrollIntoView: options => calls.push(options.block)};
    const ownerDocument = {body: {}};
    const wire = {
        $id: 'direct-refusal',
        $el: {
            isConnected: true, ownerDocument, querySelectorAll: () => [],
            querySelector: selector => selector === '#invoice-review-error' ? {closest: () => actions} : null,
        },
        async saveAndConfirm() {},
    };
    for (const active of [ownerDocument.body, review, {tagName: 'INPUT'}]) {
        ownerDocument.activeElement = active;
        await enqueueDocumentOperation(wire, 'saveAndConfirm');
        while (frames.length) frames.shift()();
    }
    assert.deepEqual(calls, ['review', 'center', 'review', 'center']);
});

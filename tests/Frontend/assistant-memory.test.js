import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';

const token='11111111-1111-4111-8111-111111111111';
async function fixture(url, prior=null, navigationApi=true) {
    const stored=new Map(prior ? [['accounting-assistant-form',JSON.stringify(prior)]] : []);
    const events=new Map(), navigation=new Map(), lifecycle=new Map(), sent=[];
    const window={
        location:new URL(url),
        navigation:{addEventListener:(name,fn)=>navigation.set(name,fn)},
        addEventListener:(name,fn)=>lifecycle.set(name,fn),
    };
    if (!navigationApi) delete window.navigation;
    const document={querySelector:()=>({content:'synthetic-csrf'}),addEventListener:(name,fn)=>events.set(name,fn)};
    const sessionStorage={getItem:key=>stored.get(key),setItem:(key,value)=>stored.set(key,value),removeItem:key=>stored.delete(key)};
    const navigator={sendBeacon:(url,body)=>{sent.push({url,body});return true;}};
    vm.runInNewContext(await fs.readFile(new URL('../../resources/js/assistant-memory.js',import.meta.url),'utf8'),
        {window,document,sessionStorage,navigator,URL,FormData,fetch:()=>{throw Error('Unexpected fallback');}});
    return {stored,events,navigation,lifecycle,sent,window};
}
test('reload and language submission retain only random token and pathname',async()=>{
    const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token,{token,path:'/invoices/create'});
    const formData=new FormData(); formData.append('locale','ar');
    f.navigation.get('navigate')({destination:{url:'http://127.0.0.1/locale'},formData});
    f.lifecycle.get('pagehide')();
    f.navigation.get('navigate')({destination:{url:f.window.location.href}});
    f.lifecycle.get('pagehide')();
    assert.equal(f.sent.length,0);
    assert.deepEqual(JSON.parse(f.stored.get('accounting-assistant-form')),{token,path:'/invoices/create'});
});
test('locale-looking ordinary or foreign navigation still discards assistant memory',async()=>{
    for (const url of ['http://127.0.0.1/locale','https://example.test/locale']) {
        const f=await fixture('http://127.0.0.1/purchases/create?assistant='+token);
        const formData=new FormData(); formData.append('locale','en');
        f.navigation.get('navigate')({destination:{url},formData:url.startsWith('https')?formData:null});
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,1); assert.equal(f.stored.size,0);
    }
});
test('leaving through ordinary navigation sends only the owned token and CSRF to the local cleanup endpoint',async()=>{
    const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token);
    f.navigation.get('navigate')({destination:{url:'http://127.0.0.1/dashboard'}});
    assert.equal(f.sent.length,0);
    f.lifecycle.get('pagehide')();
    assert.equal(f.stored.size,0);assert.equal(f.sent.length,1);
    assert.equal(f.sent[0].url,'/assistant/memory/discard');
    assert.deepEqual([...f.sent[0].body.entries()],[['token',token],['_token','synthetic-csrf']]);
});
test('fallback page initialization expires a prior form before remembering a new form',async()=>{
    const next='22222222-2222-4222-8222-222222222222';
    const f=await fixture('http://127.0.0.1/purchases/create?assistant='+next,{token,path:'/invoices/create'});
    assert.equal(f.sent.length,1);
    assert.deepEqual(JSON.parse(f.stored.get('accounting-assistant-form')),{token:next,path:'/purchases/create'});
});
test('committed company switch and logout discard memory',async()=>{
    for (const action of ['company/switch','logout']) {
        const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token);
        f.navigation.get('navigate')({destination:{url:'http://127.0.0.1/'+action}});
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,1);assert.equal(f.stored.size,0);
    }
});
test('canceled navigation retains the active form even if cancellation follows the navigate listener',async()=>{
    for (const cancel of [event=>{event.defaultPrevented=true;},event=>{event.signal.aborted=true;}]) {
        const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token);
        const event={destination:{url:'http://127.0.0.1/dashboard'},signal:{aborted:false}};
        f.navigation.get('navigate')(event);
        cancel(event);
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,0);
        assert.deepEqual(JSON.parse(f.stored.get('accounting-assistant-form')),{token,path:'/invoices/create'});
    }
});
test('committed Livewire navigation discards without waiting for pagehide',async()=>{
    const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token);
    f.window.location=new URL('http://127.0.0.1/dashboard');
    f.events.get('livewire:navigated')();
    assert.equal(f.sent.length,1);assert.equal(f.stored.size,0);
});

test('without Navigation API external departure discards only after an uncanceled pagehide',async()=>{
    for (const canceled of [false,true]) {
        const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token,null,false);
        const link={href:'https://example.test/help',target:'',hasAttribute:()=>false};
        const event={button:0,target:{closest:()=>link},defaultPrevented:false};
        f.events.get('click')(event);
        assert.equal(f.sent.length,0);
        event.defaultPrevented=canceled;
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,canceled?0:1);
    }
});
test('without Navigation API logout and company switch retain cancellation and departure behavior',async()=>{
    for (const action of ['/logout','/company/switch']) for (const canceled of [false,true]) {
        const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token,null,false);
        const event={target:{action,method:'post'},defaultPrevented:false};
        f.events.get('submit')(event);
        assert.equal(f.sent.length,0);
        event.defaultPrevented=canceled;
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,canceled?0:1);
    }
});
test('without Navigation API same-form reload, locale POST and new-tab links preserve memory',async()=>{
    const url='http://127.0.0.1/invoices/create?assistant='+token;
    const cases=[f=>f.events.get('click')({button:0,target:{closest:()=>({href:url,target:'',hasAttribute:()=>false})}}),
        f=>f.events.get('click')({button:0,target:{closest:()=>({href:'https://example.test/',target:'_blank',hasAttribute:()=>false})}}),
        f=>f.events.get('submit')({target:{action:'/locale',method:'post',querySelector:()=>({value:'ar'})}})];
    for (const act of cases) {
        const f=await fixture(url,null,false);act(f);f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,0);assert.equal(f.stored.size,1);
    }
});

test('fallback browser leave prompts never discard a form on the later reload',async()=>{
    const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token,null,false);
    const link={href:'https://example.test/help',target:'',hasAttribute:()=>false};
    f.events.get('click')({button:0,target:{closest:()=>link},defaultPrevented:false});
    const prompt={defaultPrevented:false,returnValue:''};
    f.lifecycle.get('beforeunload')(prompt);
    prompt.defaultPrevented=true;prompt.returnValue='Unsaved changes';
    // User cancels: no pagehide. A later reload has no link intent.
    f.lifecycle.get('beforeunload')({defaultPrevented:false,returnValue:''});
    f.lifecycle.get('pagehide')();
    assert.equal(f.sent.length,0);assert.equal(f.stored.size,1);
});
test('fallback ambiguous accepted leave prompt conservatively uses the server TTL',async()=>{
    const f=await fixture('http://127.0.0.1/invoices/create?assistant='+token,null,false);
    f.events.get('submit')({target:{action:'/logout',method:'post'},defaultPrevented:false});
    const prompt={defaultPrevented:false,returnValue:''};
    f.lifecycle.get('beforeunload')(prompt);prompt.returnValue='Unsaved changes';
    f.lifecycle.get('pagehide')();
    assert.equal(f.sent.length,0);assert.equal(f.stored.size,1);
});

test('fallback ordinary submit buttons use the form action, not the default formAction getter',async()=>{
    for (const action of ['/logout','/company/switch']) {
        const url='http://127.0.0.1/invoices/create?assistant='+token;
        const f=await fixture(url,null,false);
        f.events.get('submit')({target:{action,method:'post'},defaultPrevented:false,
            submitter:{formAction:url,formMethod:'get',hasAttribute:()=>false}});
        f.lifecycle.get('pagehide')();
        assert.equal(f.sent.length,1);assert.equal(f.stored.size,0);
    }
});
test('fallback explicit submitter action overrides remain effective',async()=>{
    const url='http://127.0.0.1/invoices/create?assistant='+token;
    const f=await fixture(url,null,false);
    f.events.get('submit')({target:{action:url,method:'get'},defaultPrevented:false,
        submitter:{formAction:'http://127.0.0.1/logout',formMethod:'post',hasAttribute:name=>['formaction','formmethod'].includes(name)}});
    f.lifecycle.get('pagehide')();
    assert.equal(f.sent.length,1);assert.equal(f.stored.size,0);
});

'use strict'
const fs=require('fs'), assert=require('node:assert/strict'), {execFileSync}=require('child_process')
process.chdir(__dirname)
const log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],state=log.match(/STATE_DIR: (.*)/)[1]
assert.equal(url,'http://127.0.0.1:8096'); assert(state.startsWith(__dirname+'/release_ui_'))
const owner=require(state+'/credentials.json'),reader=require(state+'/reader.json'),sha=fs.readFileSync('head.txt','utf8').trim()
const out=process.argv[2];fs.mkdirSync(out)
const results={sha,checks:[],offset:Number(process.env.OFFSET||0),viewports:{ar:'390x844 touch',en:'1363x936 keyboard'}}
function record(name,data){results.checks.push({name,...data});fs.writeFileSync(out+'/results.json',JSON.stringify(results,null,2));console.log(name,JSON.stringify(data))}
// Only SQL reads may be retried, and only if the OS could not start the child.
function ledger(n) {
 for (let i=0; ;i++) {
  try {
   const row=JSON.parse(execFileSync('bash',['ledger',String(n)],{encoding:'utf8'}))
   // MariaDB versions differ on the JSON type of COUNT subqueries. Never coerce economic fields.
   for(const key of ['allocations','batches','receipts']){
    const value=row[key]
    if(typeof value==='string' && /^(0|[1-9][0-9]*)$/.test(value)) row[key]=Number(value)
    assert(Number.isSafeInteger(row[key]) && row[key]>=0)
   }
   return row
  }
  catch(err) {if(err.code!=='EAGAIN'||i>=8)throw err;Atomics.wait(new Int32Array(new SharedArrayBuffer(4)),0,0,500)}
 }
}
;(async()=>{
const b=await require('./browser.cjs')()
try{
for(const lang of ['ar','en']){
 const n=(lang==='ar'?1048:1049)+Number(process.env.OFFSET||0);let detail=url+'/invoices/'+reader.refs[n]
 const vp=lang==='ar'?{width:390,height:844}:{width:1363,height:936}
 for(const role of (process.env.MANUAL||process.env.RECOVERY)?['owner']:['reader','owner']){
 const p=await b.newPage({viewport:vp,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',reducedMotion:'reduce',hasTouch:lang==='ar'})
 p.setDefaultTimeout(36000)
 const L=s=>p.locator(s),settle=async()=>{await p.waitForTimeout(500);await p.waitForFunction(()=>!document.querySelector('[data-entry-form][aria-busy=true]')&&![...document.querySelectorAll('[wire\\:loading]')].some(x=>x.getClientRects().length&&x.getAttribute('role')==='status'));await p.waitForTimeout(200);await p.evaluate(()=>document.fonts.ready)}
 const snap=async key=>{await p.screenshot({path:out+'/'+lang+'-'+key+'.png',animations:'disabled',})}
 const run=async(name,fn)=>{try{await fn()}catch(e){await snap(name+'-failed');record(lang+'-'+name,{failed:e.message.split('\n')[0],line:e.stack.split('\n').find(x=>x.includes('journeys.cjs'))?.replace(__dirname,'QA')});process.exitCode=1}}
 await p.goto(url+'/login')
 await L('#email').fill(role==='reader'?reader.email:owner.email);await L('#password').fill(owner.password)
 await L('form:has(#email) button[type=submit]').click();await p.waitForURL(u=>u.pathname!='/login');await settle()
 if(await L('html').getAttribute('lang')!==lang){await L('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
 const trigger=L('a[href*="/payments/create"][href*="invoice_id"]')
 if(!reader.refs[n]){
 await p.goto(url+'/invoices?q=INV-'+n);await settle()
 detail=await L('[data-row-link]').filter({hasText:'INV-'+n}).first().evaluate(e=>e.href)
 }
 if(role==='reader'){
 await run('grants',async()=>{
 const before=ledger(n),opened=(await p.goto(detail)).status();await settle()
 const actions=await trigger.count(),readable=(await L('main').innerText()).includes('INV-'+n)
 await snap('reader')
 const denied=(await p.goto(url+'/payments/create')).status(),unchanged=JSON.stringify(before)===JSON.stringify(ledger(n))
 record(lang+'-grants',{opened,readable,actions,denied,unchanged});assert(opened===200&&readable&&!actions&&denied===403&&unchanged)
 });await p.close();continue}
 if(!process.env.MANUAL&&!process.env.RECOVERY)await run('J14',async()=>{
 await p.goto(url+'/invoices');await settle()
 const search=L('#invoices-search'),customer=L('#invoices-customerFilter')
 await search.fill('INV');await settle()
 if(!await customer.isVisible())await L('button[aria-controls*="filter-panel"]').first().click()
 await customer.selectOption(String(reader.customer));await settle()
 const date=L('#invoices-dateFilter')
 await date.fill(reader.date);await date.press('Tab');await settle()
 const status=L('button[wire\\:click*="partial"]')
 const options=await L('button[wire\\:click*="statusFilter"]').allTextContents(),dates=await L('main input[type=date]').count()
 await status.click();await settle();await L('button[wire\\:click^="nextPage"]').click();await settle()
 const row=L('#return-trade-'+reader.refs[1048]);await row.scrollIntoViewIfNeeded();await row.focus()
 const state=()=>p.evaluate(id=>{let r=document.getElementById(id);return {page:document.querySelector('[data-trade-page]')?.dataset.tradePage,date:document.querySelector('#invoices-dateFilter')?.value,query:document.querySelector('#invoices-search')?.value,customer:document.querySelector('#invoices-customerFilter')?.value,status:document.querySelector('main button[aria-pressed=true]')?.innerText,focus:r===document.activeElement,scroll:scrollY,row:r?.innerText,url:location.search}},'return-trade-'+reader.refs[1048])
 const before=await state();await snap('list')
 if(lang==='ar')await row.tap();else await p.keyboard.press('Enter')
 await p.waitForURL(url+'/invoices/'+reader.refs[1048]);await settle();await p.goBack();await settle()
 const back=await state();await snap('back');await p.goForward();await settle()
 const forward=p.url()===url+'/invoices/'+reader.refs[1048]
 record(lang+'-J14',{options:options.map(x=>x.trim()),dates,before,back,forward})
 assert(before.date===reader.date&&before.url.includes('status=partial')&&before.url.includes('date='+reader.date)&&before.page==='2'&&before.customer===String(reader.customer)&&before.query==='INV'&&before.scroll>0&&before.focus&&forward);assert.deepEqual(back,before)
 })
 const amount=L('[data-payment-amount]'),submit=L('[data-entry-form] button[type=submit]')
 async function change(field,value){await field.fill(value);await field.press('Tab');await settle()}
 async function arabic(field){await field.focus();await p.keyboard.press('Control+a');await p.keyboard.insertText('١٠٠٫٥٠');const raw=await field.inputValue();await p.keyboard.press('Tab');await settle();return {raw,value:await field.inputValue()}}
 if(process.env.CANCEL){
 await run('J15',async()=>{
  p.on('dialog',dialog=>dialog.type()==='beforeunload'?dialog.accept():dialog.dismiss())
  await p.goto(detail);await settle()
  const previous=await L('#payment-summary').innerText()
  assert(previous.includes('480.00')&&previous.includes('800.00'))
  const before=ledger(n);assert(/^480[.]0+$/.test(before.due))
  await trigger.first().click();await amount.waitFor();await settle()
  await change(amount,'100.00')
  await L('[data-entry-form]').getByText(/380[.]00/).first().waitFor({timeout:12000})
  await snap('preview-100')
  const during=ledger(n);assert.deepEqual(before,during)
  const dialog=L('[role=dialog]:visible').filter({has:amount})
  const close=dialog.locator('[data-entry-form] button[type=button]').filter({hasText:/^(إغلاق|Close)$/i}).last()
  await close.click({timeout:9000})
  await dialog.waitFor({state:'hidden'});await settle()
  assert((await L('#payment-summary').innerText()).includes('480.00'))
  const cancelled=ledger(n);assert.deepEqual(before,cancelled)
  await p.goto(detail);await settle()
  assert((await L('#payment-summary').innerText()).includes('480.00'))
  await snap('cancelled-100')
  await trigger.first().click();await amount.waitFor();await settle()
  await change(amount,'100.00')
  await L('[data-entry-form]').getByText(/380[.]00/).first().waitFor({timeout:12000})
  await submit.click();await amount.waitFor({state:'hidden'});await p.waitForLoadState('domcontentloaded');await settle()
  await p.goto(detail);await settle()
  const final=ledger(n),after=await L('#payment-summary').innerText()
  assert(final.receipts===before.receipts+1&&final.allocations===before.allocations+1&&final.batches===before.batches+1&&/^380[.]0+$/.test(final.due)&&after.includes('380.00'))
  record(lang+'-J15',{before,previous,during,cancelled,final,after});await snap('paid-100')
 })
 await p.close();continue
 }
 if(process.env.RECOVERY){
 await run('lost-reply',async()=>{
 const before=ledger(n);assert(/^500[.]0+$/.test(before.due))
 await p.goto(detail);await settle();await trigger.first().click();await amount.waitFor();await settle()
 await change(amount,'100.50');await L('[data-entry-form]').getByText(/399[.]50/).first().waitFor()
 let dropped=false,serverStatus
 await p.route(url+'/**',async route=>{
  const req=route.request()
  if(dropped||req.method()!=='POST'||!('x-livewire' in req.headers())||!req.postData()?.includes('"method":"save"'))return route.continue()
  const response=await route.fetch({maxRetries:0,maxRedirects:0})
  serverStatus=response.status();dropped=true
  await route.abort('connectionreset')
 })
 await submit.click()
 const review=L('[data-entry-form] [data-operation-review]')
 await review.waitFor({timeout:10000}).catch(()=>{})
 await p.waitForFunction(()=>document.activeElement?.matches('[data-operation-review]'),null,{timeout:2000}).catch(()=>{})
 const posted=ledger(n)
 const visible=await review.isVisible(),focused=visible&&await review.evaluate(e=>e===document.activeElement)
 await snap('lost-reply')
 record(lang+'-lost-reply',{before,posted,dropped,serverStatus,visible,focused})
 assert(dropped&&serverStatus===200&&posted.receipts===before.receipts+1&&posted.batches===before.batches+1&&Number(posted.correct)===1)
 if(visible){await review.click();await settle();await snap('review')}
 await p.goto(detail);await settle()
 const final=ledger(n),summary=await L('#payment-summary').innerText()
 record(lang+'-recovered',{final,summary});await snap('recovered')
 assert.deepEqual(posted,final);assert(summary.includes('399.50')&&visible)
 })
 await p.close();continue
 }
 await run('allocation',async()=>{
 if(!reader.refs[n]){
 await p.goto(detail);await settle();await trigger.first().click();await amount.waitFor();await settle()
 if((await amount.inputValue()).match(/^500([.]0+)?$/)){await change(amount,'20.00');await submit.click();await amount.waitFor({state:'hidden'});await settle()}
 }
 const before=ledger(n);assert(/^480\.0+$/.test(before.due))
 await p.goto(url+'/payments/create?customer_id='+reader.customer);await settle()
 const row=L('fieldset').filter({has:L('legend').filter({hasText:'INV-'+n})})
 const field=row.locator('input[id$=allocated_amount]')
 await change(amount,'500.00');await change(field,'500.00');await submit.click();await L('[data-entry-form] [role=alert]:visible').first().waitFor();await settle()
 const rejection=await field.evaluate(e=>{const a=[...document.querySelectorAll('[data-entry-form] [role=alert]')].filter(x=>x.getClientRects().length&&x.innerText.trim());return {value:e.value,focused:document.activeElement===e,invalid:e.ariaInvalid,adjacent:a.some(x=>e.closest('fieldset').contains(x)),messages:a.map(x=>x.innerText),described:e.getAttribute('aria-describedby')}})
 await snap('rejected');const after=ledger(n);record(lang+'-allocation',{before,after,rejection});assert.deepEqual(before,after);assert(rejection.messages.length)
 await field.scrollIntoViewIfNeeded();await snap('rejected-row')
 const correction=await arabic(field)
 const receiptCorrection=await arabic(amount)
 if(!/^(100[.]50?|١٠٠٫٥٠)$/.test(receiptCorrection.value))await change(amount,'100.50')
 await field.scrollIntoViewIfNeeded();await snap('manual-correction')
 record(lang+'-manual-correction',{correction,receiptCorrection,afterBlur:await field.inputValue(),preserved:await amount.inputValue()})
 if(process.env.MANUAL){
 await submit.click()
 await p.waitForURL(u=>/[/]payments[/](?!create)/.test(u.pathname))
 await p.waitForLoadState('domcontentloaded')
 await settle()
 const arabicResult=ledger(n)
 const rejected=JSON.stringify(arabicResult)===JSON.stringify(before)
 record(lang+'-same-form',{before,arabicResult,rejected,alerts:await L('[data-entry-form] [role=alert]:visible').allInnerTexts()})
 if(rejected){
 await field.scrollIntoViewIfNeeded();await snap('arabic-retry')
 await change(field,'100.50');await submit.dblclick({delay:35});await settle()
 }
 await p.waitForURL(u=>/[/]payments[/](?!create)/.test(u.pathname))
 await p.goto(detail);await settle();await p.reload();await settle()
 const final=ledger(n),summary=await L('#payment-summary').innerText()
 record(lang+'-same-form-persisted',{before,final,summary});await snap('same-form-persisted')
 assert(summary.includes('379.50')&&/^379[.]50*$/.test(final.due)&&final.receipts===before.receipts+1&&final.allocations===before.allocations+1&&final.batches===before.batches+1&&Number(final.correct)===1)
 }
 })
 if(!process.env.MANUAL)await run('payment',async()=>{
 const before=ledger(n);assert(/^480\.0+$/.test(before.due))
 await p.goto(detail);await settle();await trigger.first().click();await amount.waitFor();await settle()
 await change(amount,'500.00');await L('[data-entry-form] dl').getByText(/480[.]00/).first().waitFor();const preview=await L('[data-entry-form]').innerText();await snap('linked-excess')
 const typed=await arabic(amount);await snap('arabic-input')
 const fallback=!/^(100\.5[0]?|١٠٠٫٥٠)$/.test(typed.value)
 if(fallback)await change(amount,'100.50')
 await L('[data-entry-form]').getByText(/379[.]50/).first().waitFor();const previewCorrect=(await L('[data-entry-form]').innerText()).includes('379.50')
 record(lang+'-preview',{preview,typed,fallback,previewCorrect});await snap('corrected')
 assert(previewCorrect);assert.deepEqual(ledger(n),before)
 await submit.dblclick({delay:35});await settle();await amount.waitFor({state:'hidden'});await p.reload();await settle()
 const after=ledger(n),summary=await L('#payment-summary').innerText()
 await snap('persisted');record(lang+'-posted',{before,after,summary})
 assert(summary.includes('379.50')&&/^379\.50*$/.test(after.due)&&after.receipts===before.receipts+1&&after.allocations===before.allocations+1&&after.batches===before.batches+1&&Number(after.correct)===1)
 })
 await p.close()
 }
}
}finally{await b.close()}
})().catch(e=>{console.error(e.message.split('\n')[0]);process.exitCode=1})

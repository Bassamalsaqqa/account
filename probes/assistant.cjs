'use strict'
const fs=require('node:fs'),assert=require('node:assert/strict'),out=process.argv[2]
const log=fs.readFileSync('serve.log','utf8')
const url='https://127.0.0.1:8443'
assert.equal(log.match(/URL: (.*)/)[1],'http://127.0.0.1:8088')
assert(!fs.existsSync('app/.env')&&!fs.existsSync('app/.git'))
const creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
assert(creds.email.endsWith('@example.test'))
fs.mkdirSync(out)
const results={candidate:process.env.CANDIDATE,runs:[]}
const flush=()=>fs.writeFileSync(out+'/results.json',JSON.stringify(results,null,2))
async function run(browser,lang,width,height,large=false){
 const report={lang,width,height,large,checks:[],geometry:[],captures:[],errors:0,blocked:0,http:[],stage:'login'}
 results.runs.push(report)
 const p=await browser.newPage({viewport:{width,height},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce',serviceWorkers:'block',hasTouch:width<760})
 p.setDefaultTimeout(15000)
 p.on('pageerror',()=>report.errors++)
 p.on('response',r=>{if(r.status()>=400)report.http.push(r.status())})
 await p.route('**/*',route=>{if(new URL(route.request().url()).origin===url)return route.continue();report.blocked++;return route.abort()})
 const check=(name,value)=>{report.checks.push({name,pass:!!value});flush()}
 const phase=stage=>{report.stage=stage;flush()}
 const box=p.locator('[data-aw-dialog]:visible,.aw-page:visible').first()
 async function snap(scene){
  assert.equal(new URL(p.url()).origin,url)
  assert(await box.isVisible())
  await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
  const badge=p.locator('[aria-controls=account-options] [title]').filter({hasText:creds.email})
  await p.waitForTimeout(100)
  const body=await p.locator('body').innerText()
  assert(!body.includes('5550000000'))
  assert(!/@example\.test|dev_ui_tester_/i.test(body.replace(creds.email,'')))
  assert.equal(await p.locator('input[type=password]:visible').count(),0)
  if(large)assert.equal(await p.locator('html').evaluate(el=>getComputedStyle(el).fontSize),'32px')
  if(body.includes(creds.email))assert.equal(await badge.count(),1)
  assert(!body.includes(creds.password)&&!/APP_KEY|SQLSTATE|Exception|Stack trace|Bearer /i.test(body))
  const metrics=await box.evaluate(root=>{
   const elements=s=>[...root.querySelectorAll(s)].filter(n=>n.getClientRects().length)
   const buttons=elements('button,input,select,textarea,a[href]')
   const active=document.activeElement
   const r=active?.getBoundingClientRect()
   return {dir:getComputedStyle(root).direction,pageOverflow:document.documentElement.scrollWidth-innerWidth,rootOverflow:root.scrollWidth-root.clientWidth,
    large:parseFloat(getComputedStyle(document.documentElement).fontSize),focused:root.contains(active),focusVisible:!!r&&r.bottom>0&&r.top<innerHeight,
    headingActive:!!active?.matches('.aw-records h2'),
    headingClear:!!r && r.width>0 && r.height>0 && r.top>=0 && r.bottom<=innerHeight && active.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2)),
    checkboxes:elements('input[type=checkbox]').map(e=>{
      const label=e.labels?.[0]?.getBoundingClientRect()
      return {width:label?.width||0,height:label?.height||0}
    }),
    expiry:elements('.aw-records time').map(e=>({visible:e.innerText.trim(),instant:e.getAttribute('datetime')})),
    controls:buttons.length,small:buttons.map((el,i)=>[i,el.tagName,...['width','height'].map(k=>Math.round(el.getBoundingClientRect()[k]))]).filter(([,t,w,h])=>w<44||h<44),
    forms:elements('input,select,textarea').map(el=>({label:!!(el.labels?.length||el.getAttribute('aria-label')||el.getAttribute('aria-labelledby')),border:getComputedStyle(el).borderTopWidth})),
    clipped:elements('.aw-history,.aw-record-form,.aw-actions,button').filter(el=>el.scrollWidth>el.clientWidth+2).length}
  })
  const file=scene+'__'+lang+'__'+width+'x'+height+'.png'
  const png=await p.screenshot({mask:[badge],animations:'disabled',caret:'hide'})
  fs.writeFileSync(out+'/'+file,png,{flag:'wx'})
  report.captures.push({file,...metrics})
  if(["review","saved"].includes(scene)){
    check(scene+' visible record title focus',metrics.headingActive&&metrics.focused&&metrics.focusVisible&&metrics.headingClear)
    if(scene!=='saved')check(scene+' local review expiry',metrics.expiry.length===1&&metrics.expiry.every(x=>x.visible&&x.instant&&x.visible!==x.instant&&!isNaN(Date.parse(x.instant))))
  }
  if(metrics.checkboxes.length)check(scene+' checkbox label target',metrics.checkboxes.every(x=>x.width>=44&&x.height>=44))
  check(scene+' direction and page width',metrics.dir===(lang==='ar'?'rtl':'ltr')&&metrics.pageOverflow<=1)
 }
 try {
  await p.goto(url+'/login')
  await p.fill('#email',creds.email);await p.fill('#password',creds.password)
  await p.locator('form:has(#email) button[type=submit]').click()
  await p.waitForURL(u=>u.origin===url&&!u.pathname.endsWith('/login'))
  await p.goto(url+'/dashboard')
  if(await p.locator('html').getAttribute('lang')!==lang){
   await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click())
   await p.waitForSelector('html[lang='+lang+']')
  }
  phase('workspace')
  if(large)await p.addInitScript(()=>{if(location.pathname==='/assistant')new MutationObserver((_,o)=>{if(document.documentElement){document.documentElement.style.setProperty('font-size','200%','important');o.disconnect()}}).observe(document,{childList:true})})
  const res=await p.goto(url+'/assistant')
  assert(res.ok())

  await p.waitForSelector('.aw-page')
  if(large)assert.equal(await p.locator('html').evaluate(el=>getComputedStyle(el).fontSize),'32px')
  const key=lang+width, f=cases[key], ar=lang==='ar'
  const details=box.locator('.aw-record-details:visible')
  const form=box.locator('form.aw-record-form:visible')
  const submit=form.locator('button[type=submit]')
  const reason=ar?'رزم مغلقة':'Unopened reams'
  const saved=ar?'رُحّل مرتجع الشراء وخُصمت البضاعة من المخزون وانخفض المبلغ المستحق للمورّد دون دفع أو استرداد نقدي.':'Purchase return posted. Stock and the amount owed to the supplier decreased. No cash was paid or refunded.'
  const effect=ar?'الترحيل يخصم البضاعة من مخزون المستودع الأصلي ويخفّض المبلغ المستحق للمورّد. لن يُدفع أو يُستردّ أي مبلغ نقدًا.':'Posting removes goods from the original warehouse and reduces what you owe the supplier. No cash is paid or refunded.'
  const approve=details.getByRole('button',{name:ar?'ترحيل المرتجع للمورّد وخصم الكمية من المخزون':'Post supplier return and remove stock',exact:true})
  const requests={confirm:0,payment:0}
  p.on('request',r=>{
   const path=new URL(r.url()).pathname
   if(path.endsWith('/returns/confirm'))requests.confirm++
   if(path.endsWith('/workflows/confirm'))requests.payment++
  })
  async function task(action){
   const button=box.locator('[data-assistant-task="'+action+'"]')
   await button.waitFor({state:'attached'})
   if(!await button.isVisible())await box.locator('.aw-record-choices button[aria-expanded=false]:visible').click()
   await button.click()
  }
  async function clearTarget(el,name){
   await p.waitForTimeout(100)
   const m=await el.evaluate(e=>{
    const r=e.getBoundingClientRect()
    const nav=document.querySelector('.mobile-bottom-nav')?.getBoundingClientRect()
    const bottom=nav?.height?Math.min(nav.top,innerHeight):innerHeight
    const clear=[.1,.5,.9].every(y=>[.1,.5,.9].every(x=>e.contains(document.elementFromPoint(r.x+x*r.width,r.y+y*r.height))))
    return {top:r.top,bottom:r.bottom,limit:bottom,clear,width:r.width,height:r.height,inside:r.left>=0&&r.right<=innerWidth}
   })
   report.geometry.push({name,...m})
   check(name+' visible and clear of navigation',m.clear&&m.inside&&m.top>=0&&m.bottom<=m.limit+0.5)
   if(await el.evaluate(e=>e.matches('button,input,select')))check(name+' touch size',m.width>=44&&m.height>=44)
  }
  async function tab(el,name){
   await el.waitFor()
   for(let i=0;i<18&&!await el.evaluate(e=>document.activeElement===e);i++)await p.keyboard.press('Tab')
   assert(await el.evaluate(e=>document.activeElement===e))
   await clearTarget(el,name)
  }
  async function exchange(path){
   const [r]=await Promise.all([p.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/'+path)&&r.request().method()==='POST'),p.keyboard.press('Space')])
   assert.equal(r.status(),200)
   const card=await r.json()
   assert(!/5550000000|"(?:private|cost|cogs|profit|phone|reference|unit_cost|password)"\s*:/i.test(JSON.stringify(card)))
   if(path.startsWith('returns/'))assert(!/"description"\s*:/i.test(JSON.stringify(card)))
   return {card,request:r.request().postDataJSON(),status:r.headers()['x-assistant-record-status']}
  }
  const economic=(counts,qty,value,returned,receipt=null)=>({counts,stock:qty,movementStock:qty,stateStock:qty,movementValue:value,stateValue:value,
   paid:zero,returned,due:value,base:value,payments:0,receipt})
  phase('return-input')
  await task('purchase.return')
  await form.waitFor()
  await snap('input')
  for(const [name,value] of Object.entries({purchase_number:f.number,sku:f.sku,quantity:'1',reason})){
   const el=form.locator('[data-record-field="'+name+'"]')
   await tab(el,name)
   await p.keyboard.insertText(value)
   assert.equal(await el.inputValue(),value)
  }
  await tab(submit,'review button')
  await snap('filled')
  const before=await observe(key)
  assert.deepEqual(before,economic(before.counts,'6.000000','26.220000',zero))
  phase('review')
  const {card:initial}=await exchange('returns/prepare')
  assert.deepEqual([initial.terms.total,initial.terms.outstanding_after,initial.terms.remaining],['4.37','21.85','5.000000'])
  await details.getByText('21.85 ILS',{exact:true}).waitFor()
  await snap('initial')
  assert.deepEqual(await observe(key),before)
  phase('return-edit')
  await tab(details.getByRole('button',{name:ar?'تعديل التفاصيل':'Edit details',exact:true}),'edit return')
  await p.keyboard.press('Space')
  await form.waitFor()
  const field=name=>form.locator('[data-record-field="'+name+'"]')
  for(const [name,value] of Object.entries({purchase_number:f.number,sku:f.sku,quantity:'1',reason})){
   assert.equal(await field(name).inputValue(),value)
   assert.equal(await field(name).evaluate(e=>e.readOnly),['purchase_number','sku'].includes(name))
  }
  await tab(field('quantity'),'revised quantity')
  await p.keyboard.press('Control+a')
  await p.keyboard.insertText(ar?'٢':'2')
  await tab(submit,'revise return')
  await snap('return-edit')
  const {card:review}=await exchange('returns/revise')
  assert.deepEqual([review.operation_ref,initial.revision,review.revision],[initial.operation_ref,1,2])
  assert.notEqual(review.review_ref,initial.review_ref)
  check('return edit retains locked source, SKU and reason and replaces the first review',true)
  phase('revised-review')
  const t=review.terms
  assert.equal(review.action,'purchase.return')
  assert.deepEqual(t.form,{purchase_number:f.number,sku:f.sku,quantity:'2',reason})
  assert.deepEqual([t.purchase.id,t.purchase.number,t.vendor.id,t.vendor.label,t.product.id,t.warehouse.id],[f.bill,f.number,f.party,f.vendor,f.item,f.location])
  assert.deepEqual([t.currency,t.disposition,t.purchased,t.returned,t.remaining,t.quantity_base,t.subtotal,t.discount,t.tax,t.total,t.outstanding_before,t.outstanding_after],
   ['ILS','supplier_return','6.000000',zero,'4.000000','2.000000','8.74','0.00','0.00','8.74','26.22','17.48'])
  const warning=details.getByText(effect,{exact:true})
  await warning.waitFor()
  await snap('review')
  for(const token of [f.number,f.vendor,f.sku,reason,t.product.label,t.warehouse.label])await details.getByText(token,{exact:true}).first().waitFor()
  assert.deepEqual(await details.locator('bdi[dir=ltr]:visible').allTextContents().then(a=>a.filter(v=>v.endsWith(' ILS'))),
   ['8.74 ILS','0.00 ILS','0.00 ILS','8.74 ILS','26.22 ILS','17.48 ILS'])
  for(const [field,n] of Object.entries({purchased:'6',returned:'0','form.quantity':'2',remaining:'4',quantity_base:'2'})){
   const el=details.locator('bdi[x-text*="review.terms.'+field+'"]:visible').first()
   assert.equal(await el.textContent(),n)
   assert.equal(await el.getAttribute('dir'),'ltr')
  }
  check('correct source, supplier, warehouse, quantities and exact credit in review',true)
  await warning.evaluate(e=>e.scrollIntoView({block:'center'}))
  await snap('review-effect')
  await tab(approve,'approve')
  await snap('approval')
  assert.deepEqual(await observe(key),before)
  assert.deepEqual(requests,{confirm:0,payment:0})
  check('review has no economic effects',true)
  phase('approve')
  const confirmation=await exchange('returns/confirm')
  assert.equal(confirmation.status,'posted')
  for(const field of ['operation_ref','review_ref','revision','action_ref','review_digest'])assert.equal(confirmation.request[field],review[field])
  const record=confirmation.card.record
  assert(record.number&&record.id)
  await box.locator(".aw-records > p[role=status]").filter({hasText:saved}).waitFor()
  await details.getByText(record.number,{exact:true}).waitFor()
  await snap('saved')
  await details.getByText(record.number,{exact:true}).evaluate(e=>e.scrollIntoView({block:'center'}))
  await snap('receipt')
  const posted=await observe(key)
  const counts={...before.counts}
  for(const k of ['posting_batches','purchase_returns','purchase_return_lines','stock_movements'])counts[k]++
  counts.posting_lines+=2
  assert.deepEqual(posted,economic(counts,'4.000000','17.480000','8.740000',{
   number:record.number,id:record.id,status:'posted',sameVendor:true,batch:'posted',reason,total:'8.740000',units:'2.000000',cost:'4.370000',
   quantity:'-2.000000',value:'-8.740000',journal:{accounts_payable:['8.740000',zero],inventory:[zero,'8.740000']}}))
  check('one posted supplier return, -2 stock, -8.74 value, 8.74 ILS AP debit, unpaid 17.48, no cash',true)
  phase('reload')
  await p.reload()
  await box.locator('[data-assistant-task="purchase.return"]').waitFor({state:'attached'})
  assert.deepEqual(await observe(key),posted)
  assert.deepEqual(requests,{confirm:1,payment:0})
  check('reload preserves the single return, balances, reason and journal',true)
  phase('guided-cash')
  await task('vendor.payment')
  const cash=name=>box.locator('#aw-cash-'+name)
  const cashSubmit=box.locator('fieldset[x-ref=cashForm] button[type=submit]')
  const work=box.locator('section[aria-labelledby=aw-work-title]')
  await cash('amount').waitFor()
  for(const name of ['amount','account','other','allocation'])assert.equal(await cash(name).inputValue(),'')
  assert(!await cash('invoice').isVisible())
  await snap('cash-empty')
  for(const [name,value] of Object.entries({amount:ar?'٣٫١٧':'3.17',account:f.cash,other:f.vendor})){
   await tab(cash(name),'cash '+name)
   await p.keyboard.insertText(value)
   assert.equal(await cash(name).inputValue(),value)
  }
  await tab(cash('allocation'),'allocation')
  await p.keyboard.press('End')
  assert.equal(await cash('allocation').inputValue(),'invoice')
  await tab(cash('invoice'),'invoice')
  await p.keyboard.insertText(f.number)
  await tab(cashSubmit,'cash review')
  await snap('cash-filled')
  async function paymentReview(verb,amount){
   const {card}=await exchange('workflows/'+verb)
   const x=card.terms
   assert.deepEqual([card.kind,card.action,x.direction,x.amount,x.currency,x.unallocated],['work_review','vendor.payment','out',amount,'ILS','0.00'])
   assert.deepEqual(x.allocations,[{id:f.bill,label:f.number,amount,outstanding:'17.48'}])
   assert.deepEqual(x.account,{id:f.account,label:f.cash})
   assert.deepEqual(x.counterparty,{id:f.party,label:f.vendor})
   await work.getByText(amount+' ILS',{exact:true}).first().waitFor()
   for(const token of [f.cash,f.vendor,f.number,'17.48 ILS'])await work.getByText(token,{exact:true}).first().waitFor()
   await work.getByText('17.48 ILS',{exact:true}).evaluate(e=>e.scrollIntoView({block:'center'}))
   await snap('cash-'+verb)
   assert.deepEqual(await observe(key),posted)
   return card
  }
  phase('cash-review')
  const first=await paymentReview('prepare','3.17')
  const edit=work.getByRole('button',{name:ar?'تعديل التفاصيل':'Edit details',exact:true})
  await tab(edit,'edit payment')
  await p.keyboard.press('Space')
  await cash('amount').waitFor()
  for(const [name,value] of Object.entries({amount:'3.17',other:f.vendor,account:f.cash,allocation:'invoice',invoice:f.number}))assert.equal(await cash(name).inputValue(),value)
  check('guided edit retains allocation, account, supplier, exact amount and purchase',true)
  await tab(cash('amount'),'revised amount')
  await p.keyboard.press('Control+a')
  await p.keyboard.insertText(ar?'٣٫١٩':'3.19')
  await tab(cashSubmit,'revise payment')
  phase('cash-revision')
  const revised=await paymentReview('revise','3.19')
  assert.equal(revised.operation_ref,first.operation_ref)
  assert.notEqual(revised.review_ref,first.review_ref)
  assert.deepEqual([first.revision,revised.revision],[1,2])
  check('payment reviews show reduced payable and leave all economic effects unchanged',true)
  phase('cancel')
  await tab(work.getByRole('button',{name:ar?'إلغاء الحركة':'Cancel transaction',exact:true}),'cancel payment')
  await snap('cash-cancel')
  const {card:cancelled}=await exchange('workflows/cancel')
  assert.deepEqual([cancelled.state,cancelled.operation_ref,cancelled.review_ref,cancelled.revision],['cancelled',first.operation_ref,revised.review_ref,2])
  const feedback=box.locator('.aw-feedback')
  await feedback.getByText(ar?'تم إلغاء الحركة.':'Transaction cancelled.',{exact:true}).waitFor()
  await clearTarget(feedback,'cancelled result')
  await snap('cancelled')
  assert.equal(await work.count(),0)
  assert.deepEqual(await observe(key),posted)
  await p.reload()
  await box.locator('[data-assistant-task="vendor.payment"]').waitFor({state:'attached'})
  assert.deepEqual(await observe(key),posted)
  assert.deepEqual(requests,{confirm:1,payment:0})
  check('cancel and reload preserve only the return, with no payment approval or allocation',true)
  phase('done')
 } catch(e) {
  report.failure={type:e.name,line:Number(e.stack.match(/assistant\.cjs:(\d+)/)?.[1]||0)}
  if(await box.isVisible())await snap('stopped').catch(()=>{})
 } finally {await p.close();flush()}
}
const zero='0.000000'
const cases=require(log.match(/STATE_DIR: (.*)/)[1]+'/state.json').fixtures.cases
async function observe(key){
 const signal='observe.request',done=signal+'.done'
 assert(!fs.existsSync(signal)&&!fs.existsSync(done))
 fs.writeFileSync(signal+'.new',key,{flag:'wx'})
 fs.renameSync(signal+'.new',signal)
 for(let i=0;i<200&&!fs.existsSync(done);i++)await new Promise(resolve=>setTimeout(resolve,100))
 const result=JSON.parse(fs.readFileSync(done,'utf8'))
 fs.unlinkSync(done)
 assert(result.counts)
 return result
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.http.length||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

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
 const report={lang,width,height,large,checks:[],captures:[],errors:0,blocked:0,http:[],stage:'login'}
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
  await p.screenshot({mask:[badge],path:out+'/'+file,animations:'disabled',caret:'hide'})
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
  async function revealTask(task) {
   const target=box.locator('[data-assistant-task="'+task+'"]:visible')
   const toggle=box.locator('button[aria-controls^="aw-more"]:visible')
   await Promise.race([target.waitFor(),toggle.waitFor()])
   if(!await target.count()){
    assert.equal(await toggle.getAttribute('aria-expanded'),'false')
    await toggle.press('Enter')
    await target.waitFor()
    assert.equal(await toggle.getAttribute('aria-expanded'),'true')
    check('expanded task belongs to the labelled list',await target.evaluate(el=>el.closest('[id^="aw-more"]')?.id)===await toggle.getAttribute('aria-controls'))
   }
   assert.equal(await target.count(),1)
   return target
  }
  const statement=box.locator('[data-assistant-task="customers.statement"]:visible')
  const field=name=>form.locator('[x-ref="'+name+'"]')
  const direction=ar?'الرصيد الموجب لنا والسالب للزبون.':'A positive balance is owed to us. A negative balance is owed to the customer.'
  const saved=ar?'رُحّل مرتجع البيع وأُعيدت البضاعة إلى المخزون دون ردّ مبلغ نقدي.':'Sales return posted. Goods returned to stock without a cash refund.'
  const effect=ar?'الترحيل يعيد البضاعة إلى المخزون ويخفّض المبلغ المتبقي على الفاتورة. لن يُردّ أي مبلغ نقدًا.':'Posting puts these goods back in stock and reduces the invoice balance. No cash will be refunded.'
  async function exchange(button,path){
   const [r]=await Promise.all([p.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/'+path)&&r.request().method()==='POST'),(path==='returns/confirm'&&report.approval.focused ? p.keyboard.press('Enter') : button.click())])
   assert.equal(r.status(),200)
   const card=await r.json()
   assert(!/5550000000|"(?:private|cost|cogs|profit|phone|reference|description)"\s*:/i.test(JSON.stringify(card)))
   return {card,request:r.request().postDataJSON(),status:r.headers()['x-assistant-record-status']}
  }
  phase('return-input')
  await (await revealTask('sale.return')).press('Enter')
  for(const [name,value] of Object.entries({invoice_number:f.invoice,sku:f.sku,quantity:'2',reason:ar?'رزم مغلقة':'Unopened reams'})){
   await form.locator('[data-record-field="'+name+'"]').fill(value)
  }
  const before=await observe(key)
  assert.deepEqual({...before,counts:null},{counts:null,stock:'44.000000',movementStock:'44.000000',paid:zero,credit:zero,outstanding:'144.000000',payments:0,receipt:null})
  phase('review')
  const {card:review}=await exchange(submit,'returns/prepare')
  const t=review.terms
  assert.equal(t.invoice.number,f.invoice)
  assert.equal(t.customer.id,f.party)
  assert.deepEqual([t.disposition,t.sold,t.returned,t.remaining,t.quantity_base,t.total,t.outstanding_before,t.outstanding_after],
   ['restock','6.000000',zero,'4.000000','2.000000','48.00','144.00','96.00'])
  await details.getByText(effect,{exact:true}).waitFor()
  const text=(await details.innerText()).replace(/\s+/g,' ')
  for(const token of [f.invoice,f.sku,'144.00 ILS','48.00 ILS','96.00 ILS'])assert(text.includes(token))
  await snap('review')
  await details.getByText(effect,{exact:true}).scrollIntoViewIfNeeded()
  await snap('review-effect')
  assert.deepEqual(await observe(key),before)
  check('review has no economic effects',true)
  phase('approve')
  const approval=details.getByRole('button',{name:ar?'ترحيل المرتجع وإعادة البضاعة للمخزون':'Post return and restock',exact:true})
  await box.locator('.aw-records h2:visible').first().focus()
  for(let i=0;i<8&&!await approval.evaluate(el=>el===document.activeElement);i++)await p.keyboard.press('Tab')
  await p.waitForTimeout(225)
  const hit=await approval.evaluate(el=>{
   const r=el.getBoundingClientRect(), x=r.left+r.width/2
   return {focused:el===document.activeElement,top:r.top,bottom:r.bottom,height:r.height,clear:[r.top+3,r.bottom-3].every(y=>el.contains(document.elementFromPoint(x,y)))}
  })
  report.approval=hit
  await snap('approval-focus')
  check('keyboard focus reaches the whole approval above navigation',hit.focused&&hit.clear&&hit.height>=44)
  const confirmation=await exchange(approval,'returns/confirm')
  assert.equal(confirmation.status,'posted')
  const record=confirmation.card.record
  const announcement=box.locator('.aw-records > [role="status"][aria-live="polite"][aria-atomic="true"]:visible')
  await announcement.waitFor()
  assert.equal((await announcement.innerText()).trim(),saved)
  assert((await details.innerText()).includes(record.number))
  const posted=await observe(key)
  const counts={...before.counts}
  for(const k of Object.keys(counts))counts[k]+=k==='posting_lines'?4:k==='customer_payments'?0:1
  assert.deepEqual(posted,{counts,stock:'46.000000',movementStock:'46.000000',paid:zero,credit:'48.000000',outstanding:'96.000000',payments:0,
   receipt:{number:record.number,id:record.id,status:'posted',sameCustomer:true,batch:'posted',quantity:'2.000000',value:'8.000000',
    journal:{sales_returns:['48.000000',zero],accounts_receivable:[zero,'48.000000'],inventory:['8.000000',zero],cogs:[zero,'8.000000']}}})
  check('one posted return, +2 stock, +8 value, 48 ILS AR credit, unpaid 96, no cash',true)
  check('saved message appears once',await box.getByText(saved,{exact:true}).count()===1)
  await snap('saved')
  phase('reload')
  await p.reload()
  await revealTask('customers.statement')
  assert.deepEqual(await observe(key),posted)
  check('reload preserves stock, credit, journal and document counts',true)
  await (await revealTask('customers.statement')).press('Enter')
  assert.equal(await field('party_code').inputValue(),'')
  await field('party_code').fill(f.code)
  await field('from').fill(f.date)
  assert.equal(await field('to').inputValue(),f.date)
  assert.equal(await field('currency').inputValue(),'ILS')
  const rows=f.numbers.map((number,i)=>['invoice',number,'1.0'+(i+1),'0.00',['145.01','146.03','147.06','148.10','149.15','150.21'][i]])
  rows.push(['return',record.number,'0.00','48.00','102.21'])
  const buttons=details.locator('button:visible')
  for(const page of [1,2]){
   phase('statement-'+page)
   const {card,request}=await exchange(page===1?submit:buttons.last(),'statements/read')
   assert.deepEqual([request.page,request.party_id,card.party.id,card.party_code,card.currency,card.from,card.to,card.page,card.total],
    [page,page===1?null:f.party,f.party,f.code,'ILS',f.date,f.date,page,7])
   assert.deepEqual(card.summary,{opening:'144.00',debits:'6.21',credits:'48.00',closing:'102.21'})
   const expected=page===1?rows.slice(0,5):rows.slice(5)
   assert.deepEqual(card.rows.map(r=>[r.type,r.number,r.debit,r.credit,r.balance]),expected)
   await details.getByText(expected[0][1],{exact:true}).waitFor()
   await details.getByText(direction,{exact:true}).waitFor()
   assert.equal(await details.locator('h3 bdi').nth(1).textContent(),f.code)
   assert.deepEqual(await details.locator('dd strong bdi').allTextContents(),['144.00','6.21','48.00','102.21'])
   const rendered=await details.locator('ol li').evaluateAll(items=>items.map(li=>[li.querySelector('bdi').textContent,...Array.from(li.querySelectorAll('dd bdi'),b=>b.textContent)]))
   assert.deepEqual(rendered,expected.map(row=>row.slice(1)))
   assert.equal(await buttons.first().isDisabled(),page===1)
   assert.equal(await buttons.last().isDisabled(),page===2)
   if(page===2){
    await details.getByText(ar?'مرتجع مبيعات':'Sales return',{exact:true}).waitFor()
    await details.locator('ol li').last().scrollIntoViewIfNeeded()
   }
   check('page '+page+' exact rows, balances, customer direction and navigation',true)
   await snap(page===1?'statement-first':'statement-next')
  }
  phase('statement-reset')
  const other=Object.values(cases).find(c=>c.code!==f.code)
  await field('party_code').fill(other.code)
  await details.waitFor({state:'detached'})
  assert(!(await box.innerText()).includes(record.number))
  await field('currency').fill('USD')
  const empty=await exchange(submit,'statements/read')
  assert.deepEqual([empty.request.page,empty.request.party_id,empty.card.party.id,empty.card.party_code,empty.card.currency,empty.card.summary,empty.card.rows],
   [1,null,other.party,other.code,'USD',null,[]])
  await details.getByText(other.code,{exact:true}).waitFor()
  assert.equal(await details.locator('dd,ol li,button:visible').count(),0)
  assert(!(await details.innerText()).includes(record.number))
  await snap('statement-empty')
  await box.locator('.aw-records button.aw-link:visible').click()
  await (await revealTask('customers.statement')).press('Enter')
  assert.equal(await field('party_code').inputValue(),'')
  assert.equal(await details.count(),0)
  check('different customer and USD reset page, party binding, balances and rows',true)
  assert.equal(await field('currency').inputValue(),'ILS')
  assert.equal(await field('from').inputValue(),f.date.slice(0,8)+'01')
  assert.deepEqual(await observe(key),posted)
  check('editing clears results, re-entry resets filters, statement reads preserve postings',true)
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
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

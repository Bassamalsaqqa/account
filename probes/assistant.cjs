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
  if(/-(review|saved)$/.test(scene)){
    check(scene+' visible record title focus',metrics.headingActive&&metrics.focused&&metrics.focusVisible&&metrics.headingClear)
    if(scene.endsWith("-review"))check(scene+' local review expiry',metrics.expiry.length===1&&metrics.expiry.every(x=>x.visible&&x.instant&&x.visible!==x.instant&&!isNaN(Date.parse(x.instant))))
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
  const reason=ar?'خطأ في الإدخال':'Entry error'
  const requests=[]
  p.on('request',r=>{
   const path=new URL(r.url()).pathname
   if(r.method()==='POST'&&/\/(prepare|revise|confirm|cancel|send|messages)$/.test(path))requests.push(path.split('/').slice(-2).join('/'))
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
   return {card,request:r.request().postDataJSON(),status:r.headers()['x-assistant-record-status']}
  }
  const field=name=>form.locator('[data-record-field="'+name+'"]')
  const expected=[]
  const unchanged=async state=>{
   assert.deepEqual(await observe(key),state)
   assert.deepEqual(requests,expected)
  }
  async function send(path){
   expected.push(path)
   const result=await exchange(path)
   assert.deepEqual(requests,expected)
   return result
  }
  assert(/^\d{4}-\d{2}-\d{2}$/.test(f.today))
  const copy=ar?{
   'salary.entry':['سجّل الراتب دون دفع','سيُسجّل الراتب المستحق دون صرف أي مبلغ من الصندوق.','سُجّل الراتب دون دفع نقدي.'],
   'salary.payment':['ادفع المبلغ من الراتب','ستُصرف الدفعة من الصندوق للراتب المحدد فقط.','سُجّلت الدفعة وانخفض رصيد الصندوق والراتب المستحق.'],
   'salary.payment.reverse':['أكّد عكس دفعة الراتب','سيزيد رصيد الصندوق في السجلات بقيمة الدفعة الأصلية وسيعود المبلغ مستحقًا للموظف.','سُجّل عكس دفعة الراتب دون تحويل أموال.'],
   'salary.entry.reverse':['أكّد عكس استحقاق الراتب','سيُلغى استحقاق راتب هذه الفترة وصافي المبلغ المستحق للموظف دون تغيير رصيد الصندوق.','سُجّل عكس استحقاق الراتب دون تحويل أموال.']
  }:{
   'salary.entry':['Record salary without payment','Record what the employee earned. No cash leaves the account.','Salary recorded. No cash was paid.'],
   'salary.payment':['Pay this salary amount','Cash leaves this account to pay only the salary entry shown.','Payment recorded. Cash and the salary owed decreased.'],
   'salary.payment.reverse':['Confirm salary payment reversal','The recorded cash balance increases by the original payment. That amount is owed to the employee again.','Salary payment reversal recorded. No money was transferred.'],
   'salary.entry.reverse':['Confirm salary entry reversal','This removes the salary earned for this period and the net amount owed. Cash stays the same.','Salary entry reversal recorded. No money was transferred.']
  }
  const visible=token=>details.getByText(token,{exact:true}).first().waitFor()
  const receipts={}
  let state={entries:0,payments:0,entry:'none',payment:'none',allocations:0,reversed:0,inverse:0,healthy:true}
  async function step(action,values,changes){
   const prefix=action.slice(7).replace('.','-'), reversing=action.endsWith('.reverse')
   const payment=action.startsWith('salary.payment'), amount=payment?'20.01':'100.00'
   const api=reversing?'payroll_reversals/':'payroll/'
   const [name,effect,message]=copy[action]
   phase(prefix+'-input')
   await task(action)
   await form.waitFor()
   for(const [key,value] of Object.entries(values)){
    if(value===null)continue
    const el=field(key)
    await tab(el,key)
    if(['bonus','deduction'].includes(key))assert.equal(await el.inputValue(),'0.00')
    else {
     assert.equal(await el.inputValue(),'')
     if(key.startsWith('period_'))await el.fill(value)
     else await p.keyboard.insertText(value)
    }
    assert.equal(await el.inputValue(),value)
   }
   if(action==='salary.entry')assert(!await form.locator('input[type=checkbox]').isChecked())
   await tab(submit,'prepare')
   await snap(prefix+'-input')
   phase(prefix+'-review')
   const {card}=await send(api+'prepare')
   const t=card.terms
   assert.equal(card.action,action)
   assert.equal(card[reversing?'payroll_reversal_version':'payroll_version'],1)
   assert.deepEqual(t.form,values)
   assert.deepEqual([t.date,t.currency,t.employee.code,t.employee.label],[f.today,'ILS',f.employee,f.employeeName])
   if(payment){
    assert.equal(t.account.label,f.cash)
    await visible(f.cash)
    await visible(receipts.entry.number)
   }else{
    assert.equal(t.account,null)
    await visible(ar?'لم تُخصم أي سلفة.':'No advance deducted.')
   }
   if(reversing){
    const original=payment?receipts.payment:receipts.entry
    assert.deepEqual(t.source,{...original,date:f.today})
    assert.equal(t.amount,amount)
    assert.deepEqual(t.period,payment?null:{start:f.today,end:f.today,earned:'100.00'})
    assert.deepEqual(t.allocation,payment?{...receipts.entry,amount}:null)
    await visible(original.number)
    await visible(reason)
    await visible(ar?'هذا تصحيح في السجلات فقط، ولن يتم تحويل أي أموال. لا يمكنك التراجع عن العكس.':'This permanently corrects the books. No money is transferred. You cannot undo this reversal.')
   }else{
    assert.equal(t.advance,null)
    if(payment){
     assert.deepEqual(t.salary,{...receipts.entry,outstanding:'100.00',remaining:'79.99'})
     await visible('100.00 ILS')
     await visible('79.99 ILS')
    }else assert.deepEqual([t.earned,t.net,t.salary],['100.00','100.00',null])
   }
   for(const token of [f.employee,f.employeeName,f.today,effect])await visible(token)
   assert.deepEqual(await details.locator('.aw-total bdi[dir=ltr]:visible').allTextContents(),[amount+' ILS'])
   await snap(prefix+'-review')
   await details.getByText(effect,{exact:true}).evaluate(e=>e.scrollIntoView({block:'center'}))
   await snap(prefix+'-effect')
   phase(prefix+'-approval')
   const button=details.getByRole('button',{name,exact:true})
   await tab(button,name)
   await p.keyboard.press('Enter')
   await unchanged(state)
   assert(await button.evaluate(e=>document.activeElement===e))
   await snap(prefix+'-approval')
   const result=await send(api+'confirm')
   assert.equal(result.status,'posted')
   for(const k of ['operation_ref','review_ref','revision','action_ref','review_digest'])assert.equal(result.request[k],card[k])
   const saved=result.card.record
   assert(saved.id&&saved.number)
   assert(!Object.values(receipts).some(r=>r.id===saved.id))
   if(reversing)assert.equal(saved.number,values.number)
   receipts[prefix]=saved
   phase(prefix+'-saved')
   await box.locator('.aw-records > p[role=status]').filter({hasText:message}).waitFor()
   await visible(saved.number)
   await visible(ar?'مُرحّل':'Posted')
   if(reversing)await visible(ar?'حالة عملية العكس':'Reversal status')
   await snap(prefix+'-saved')
   await details.getByText(saved.number,{exact:true}).evaluate(e=>e.scrollIntoView({block:'center'}))
   await snap(prefix+'-receipt')
   state={...state,...changes}
   await unchanged(state)
   phase(prefix+'-reload')
   await p.reload()
   await box.locator('[data-assistant-task="'+action+'"]').waitFor({state:'attached'})
   await unchanged(state)
   check(action+' explicit approval, receipt and persisted state without extra sends',true)
  }
  await step('salary.entry',{employee_code:f.employee,period_start:f.today,period_end:f.today,base_salary:'100.00',bonus:'0.00',deduction:'0.00',advance_number:null,advance_amount:null},{entries:1,entry:'posted'})
  await step('salary.payment',{employee_code:f.employee,account:f.cash,salary_number:receipts.entry.number,amount:'20.01'},{payments:1,payment:'posted',allocations:1})
  await step('salary.payment.reverse',{number:receipts.payment.number,reason},{payment:'reversed',allocations:0,reversed:1,inverse:1})
  await step('salary.entry.reverse',{number:receipts.entry.number,reason},{entry:'reversed',inverse:2})
  phase('done')
 } catch(e) {
  report.failure={type:e.name,line:Number(e.stack.match(/(?:salary|assistant)\.cjs:(\d+)/)?.[1]||0)}
  if(await box.isVisible())await snap('stopped').catch(()=>{})
 } finally {await p.close();flush()}
}
const cases=require(log.match(/STATE_DIR: (.*)/)[1]+'/state.json').fixtures.cases
assert.equal(Object.keys(cases).length,4)
flush()
async function observe(key){
 const signal='observe.request',done=signal+'.done'
 assert(!fs.existsSync(signal)&&!fs.existsSync(done))
 fs.writeFileSync(signal+'.new',key,{flag:'wx'})
 fs.renameSync(signal+'.new',signal)
 for(let i=0;i<200&&!fs.existsSync(done);i++)await new Promise(resolve=>setTimeout(resolve,100))
 const result=JSON.parse(fs.readFileSync(done,'utf8'))
 fs.unlinkSync(done)
 assert(result.healthy===true)
 return result
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.http.length||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

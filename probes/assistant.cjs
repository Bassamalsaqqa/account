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
  if(["advance-review","advance-saved","initial","review","saved"].includes(scene)){
    check(scene+' visible record title focus',metrics.headingActive&&metrics.focused&&metrics.focusVisible&&metrics.headingClear)
    if(["review","initial","advance-review"].includes(scene))check(scene+' local review expiry',metrics.expiry.length===1&&metrics.expiry.every(x=>x.visible&&x.instant&&x.visible!==x.instant&&!isNaN(Date.parse(x.instant))))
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
  const advance='employee.advance',reverse=advance+'.reverse'
  const reason=ar?'خطأ في الإدخال':'Entry error'
  const corrected=ar?'لم تُصرف السلفة':'Advance was never paid'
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
  async function fill(values){
   await form.waitFor()
   for(const [name,value] of Object.entries(values)){
    await tab(field(name),name)
    assert.equal(await field(name).inputValue(),'')
    await p.keyboard.insertText(value)
    assert.equal(await field(name).inputValue(),value)
   }
   await tab(submit,'prepare')
  }
  const visible=token=>details.getByText(token,{exact:true}).first().waitFor()
  async function review(path,values,scene){
   const {card}=await send(path)
   const t=card.terms, reversing=!!values.number
   assert.equal(card.action,reversing?reverse:advance)
   assert.equal(card[reversing?'payroll_reversal_version':'payroll_version'],1)
   assert.deepEqual(t.form,values)
   assert.deepEqual([t.currency,t.employee.code,t.employee.label,t.account.label],['ILS',f.employee,f.employeeName,f.cash])
   if(reversing){
    assert.deepEqual(t.source,{...record,date:original.terms.date})
    assert.deepEqual(t.employee,original.terms.employee)
    assert.deepEqual(t.account,original.terms.account)
    assert.deepEqual([t.amount,t.period,t.allocation],['20.01',null,null])
    await visible(values.number)
    await visible(values.reason)
   }
   for(const token of [f.employee,f.employeeName,f.cash])await visible(token)
   await details.locator('.aw-total bdi[dir=ltr]:visible').filter({hasText:/^20\.01 ILS$/}).waitFor()
   await snap(scene)
   return card
  }
  async function confirm(card,state,reversing){
   const name=reversing?(ar?'أكّد عكس السلفة':'Confirm advance reversal'):(ar?'اصرف السلفة':'Pay the advance')
   const button=details.getByRole('button',{name,exact:true})
   await tab(button,name)
   await p.keyboard.press('Enter')
   await unchanged(state)
   assert(await button.evaluate(e=>document.activeElement===e))
   if(reversing)await snap('approval')
   const result=await send((reversing?'payroll_reversals':'payroll')+'/confirm')
   assert.equal(result.status,'posted')
   for(const k of ['operation_ref','review_ref','revision','action_ref','review_digest'])assert.equal(result.request[k],card[k])
   const saved=result.card.record
   assert(saved.id&&saved.number)
   const message=reversing?(ar?'سُجّل عكس السلفة دون تحويل أموال.':'Advance reversal recorded. No money was transferred.')
    :(ar?'سُجّلت السلفة وانخفض رصيد الصندوق. على الموظف تسديد السلفة.':'Advance recorded. Cash decreased and the employee owes the advance.')
   await box.locator('.aw-records > p[role=status]').filter({hasText:message}).waitFor()
   await visible(saved.number)
   await visible(ar?'مُرحّل':'Posted')
   await snap(reversing?'saved':'advance-saved')
   return saved
  }
  phase('advance-input')
  await task(advance)
  await form.waitFor()
  await snap('advance-input')
  const values={employee_code:f.employee,account:f.cash,amount:'20.01'}
  await fill(values)
  phase('advance-review')
  const original=await review('payroll/prepare',values,'advance-review')
  const before={count:0,state:'none',number:null,amount:'0.000000',inverse:0,healthy:true}
  const record=await confirm(original,before,false)
  const posted={count:1,state:'posted',number:record.number,amount:'20.010000',inverse:0,healthy:true}
  await unchanged(posted)
  check('explicit approval posts one healthy advance',true)
  phase('cancel')
  await p.reload()
  await task(reverse)
  await form.waitFor()
  await snap('input')
  await tab(form.locator('button.aw-cancel:visible'),'cancel input')
  await p.keyboard.press('Space')
  const opener=box.locator('[data-record-action="'+reverse+'"]')
  await opener.waitFor()
  assert(await opener.evaluate(e=>document.activeElement===e))
  await clearTarget(opener,'returned reversal focus')
  await snap('cancelled')
  await unchanged(posted)
  check('cancel restores task focus without sending',true)
  phase('prepare')
  await p.keyboard.press('Space')
  const source={number:record.number,reason}
  await fill(source)
  await snap('filled')
  const first=await review('payroll_reversals/prepare',source,'initial')
  await unchanged(posted)
  phase('edit')
  await tab(details.getByRole('button',{name:ar?'تعديل التفاصيل':'Edit details',exact:true}),'edit reason')
  await p.keyboard.press('Space')
  await form.waitFor()
  assert.equal(await field('number').inputValue(),source.number)
  assert(await field('number').evaluate(e=>e.readOnly))
  assert.equal(await field('reason').inputValue(),reason)
  await tab(field('reason'),'correct reason')
  await p.keyboard.press('Control+a')
  await p.keyboard.insertText(corrected)
  await tab(submit,'revise')
  await snap('edit')
  phase('review')
  const revised=await review('payroll_reversals/revise',{...source,reason:corrected},'review')
  assert.deepEqual([first.revision,revised.revision,revised.operation_ref],[1,2,first.operation_ref])
  assert.notEqual(first.review_ref,revised.review_ref)
  assert.deepEqual(revised.terms,{...first.terms,form:{...source,reason:corrected}})
  await visible(ar?'سيزيد رصيد الصندوق في السجلات بقيمة الدفعة الأصلية ولن تبقى هذه السلفة على الموظف.':'The recorded cash balance increases by the original payment and the employee no longer owes this advance.')
  const warning=details.getByText(ar?'هذا تصحيح في السجلات فقط، ولن يتم تحويل أي أموال. لا يمكنك التراجع عن العكس.':'This permanently corrects the books. No money is transferred. You cannot undo this reversal.',{exact:true})
  await warning.evaluate(e=>e.scrollIntoView({block:'center'}))
  await snap('review-effect')
  check('only reason changes and permanent correction warning is shown',true)
  phase('approve')
  const inverse=await confirm(revised,posted,true)
  assert.equal(inverse.number,record.number)
  assert.notEqual(inverse.id,record.id)
  await visible(ar?'حالة عملية العكس':'Reversal status')
  await details.getByText(record.number,{exact:true}).evaluate(e=>e.scrollIntoView({block:'center'}))
  await snap('receipt')
  const reversed={...posted,state:'reversed',inverse:1}
  await unchanged(reversed)
  phase('reload')
  await p.reload()
  await box.locator('[data-assistant-task="'+reverse+'"]').waitFor({state:'attached'})
  await unchanged(reversed)
  check('no automatic send or duplicate approval, single healthy inverse persists',true)
  phase('done')
 } catch(e) {
  report.failure={type:e.name,line:Number(e.stack.match(/assistant\.cjs:(\d+)/)?.[1]||0)}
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

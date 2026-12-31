'use strict'
const fs=require('node:fs'),assert=require('node:assert/strict'),out=process.argv[2]
const log=fs.readFileSync('serve.log','utf8')
const url='https://127.0.0.1:8443'
assert.equal(log.match(/URL: (.*)/)[1],'http://127.0.0.1:8088')
assert(!fs.existsSync('app/.env')&&!fs.existsSync('app/.git'))
const creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
assert(creds.email.endsWith('@example.test'))
fs.mkdirSync(out)
const mode=fs.readFileSync('mode','utf8'); assert(['enabled','disabled'].includes(mode))
const results={mode,candidate:process.env.CANDIDATE,runs:[]}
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
 let box=p.locator('[data-aw-dialog]:visible,.aw-page:visible').first()
 async function snap(scene){
  assert.equal(new URL(p.url()).origin,url)
  assert(await box.isVisible())
  await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
  const badge=p.locator('[aria-controls=account-options] [title]').filter({hasText:creds.email})
  await p.waitForTimeout(100)
  const body=await p.locator('body').innerText()
  assert(!/5550000000|15550102030|SYNTHETIC_2030/.test(body))
  assert(!/@example\.test|dev_ui_tester_/i.test(body.replace(creds.email,'')))
  const passwords=p.locator('input[type=password]:visible')
  assert.equal(await passwords.count(),0)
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
    clipped:elements('.aw-history,.aw-record-form,.aw-actions,.aw-record-details,.aw-link,button').filter(el=>el.scrollWidth>el.clientWidth+2).length}
  })
  const file=scene+'__'+lang+'__'+width+'x'+height+'.png'
  const png=await p.screenshot({mask:[badge,passwords],animations:'disabled',caret:'hide'})
  fs.writeFileSync(out+'/'+file,png,{flag:'wx'})
  report.captures.push({file,...metrics})
  check(scene+' direction and page width',metrics.dir===(lang==='ar'?'rtl':'ltr')&&metrics.pageOverflow<=1&&metrics.rootOverflow<=1&&!metrics.clipped)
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
  phase('dashboard bytes')
  if(large)await p.addInitScript(()=>new MutationObserver((_,o)=>{if(document.documentElement){document.documentElement.style.setProperty('font-size','200%','important');o.disconnect()}}).observe(document,{childList:true}))
  const dashboard=await p.goto(url+'/dashboard',{waitUntil:'networkidle'})
  assert(dashboard.ok()&&p.url()===url+'/dashboard')
  const file=require('./app/public/build/manifest.json')['resources/js/assistant/workspace.js'].file
  const bytes=fs.readFileSync('app/public/build/'+file)
  report.asset={file,raw:bytes.length,gzip9:require('node:zlib').gzipSync(bytes,{level:9}).length}
  report.transfer=await p.evaluate(path=>{
   const entries=['navigation','resource'].flatMap(t=>performance.getEntriesByType(t))
   const workspace=entries.filter(e=>new URL(e.name).pathname===path)
   const total=list=>list.reduce((n,e)=>n+e.transferSize,0)
   return {workspace:total(workspace),page:total(entries),requests:entries.length,workspaceRequests:workspace.length,
    zeroTransfer:entries.filter(e=>!e.transferSize).length,workspaceDecoded:workspace.reduce((n,e)=>n+e.decodedBodySize,0)}
  },'/build/'+file)
  check('dashboard workspace transfer',mode==='enabled'?report.transfer.workspace>0&&report.transfer.workspaceDecoded===bytes.length:report.transfer.workspaceRequests===0)
  check('dashboard transfer recorded',report.transfer.page>0)
  if(mode==='disabled'){phase('done');return}
  phase('workspace')
  const res=await p.goto(url+'/assistant',{waitUntil:'networkidle'})
  assert(res.ok())

  await p.waitForSelector('.aw-page')
  if(large)assert.equal(await p.locator('html').evaluate(el=>getComputedStyle(el).fontSize),'32px')
  const key=lang+width, f=cases[key], ar=lang==='ar'
  const details=box.locator('.aw-record-details:visible')
  const form=box.locator('form.aw-record-form:visible')
  const submit=form.locator('button[type=submit]')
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
   if(await el.evaluate(e=>e.matches('button,input,select,a')))check(name+' touch size',m.width>=44&&m.height>=44)
  }
  async function tab(el,name){
   await el.waitFor()
   for(let i=0;i<18&&!await el.evaluate(e=>document.activeElement===e);i++)await p.keyboard.press('Tab')
   assert(await el.evaluate(e=>document.activeElement===e))
   await clearTarget(el,name)
  }
  const composer=p.locator('#aw-message')
  const send=async text=>{await composer.fill(text);await composer.press('Enter')}
  const code=form.locator('[x-ref=party_code]')
  const marker='probe749'
  const writes=[]
  report.observations=[]
  const prior=results.runs.length-1
  async function observeStage(reviews=0,terminal=0){
   const counts=await observe(key)
   report.observations.push(counts)
   assert.deepEqual(counts,{reviews,pending:reviews-terminal,terminal,captures:terminal,
    allReviews:prior+reviews,allCaptures:prior+terminal,shares:4,outbox:0,events:0,jobs:0})
   check('expected simulation counts and no delivery '+report.stage,true)
  }
  async function action(path,press){
   const [response]=await Promise.all([p.waitForResponse(r=>r.url().endsWith('/sharing/'+path)),press()])
   assert.equal(response.status(),200)
   const card=await response.json()
   assert(!/15550102030|SYNTHETIC_2030/.test(JSON.stringify(card)))
   return [response.request().postDataJSON(),card]
  }
  await composer.waitFor()
  await observeStage()
  report.forwarded=0
  p.on('request',req=>{
   const data=[req.url(),req.postData()||'',JSON.stringify(req.headers())].join(' ')
   if(data.toLowerCase().includes(marker))report.forwarded++
   if(req.method()!=='GET'||['fetch','xhr'].includes(req.resourceType()))writes.push(new URL(req.url()).pathname.split('/').slice(-2).join('/'))
  })
  const allowed=['sharing/capabilities','statements/read','sharing/review','sharing/approve']
  let next=0,approvalArmed=false
  await p.route('**/*',route=>{
   const req=route.request(),u=new URL(req.url())
   if(u.origin===url&&req.method()==='GET'&&u.pathname.startsWith('/build/')&&['font','stylesheet','script','image'].includes(req.resourceType()))return route.continue()
   if((next!==3||approvalArmed)&&u.origin===url&&req.method()==='POST'&&u.pathname==='/api/assistant/v1/'+allowed[next]&&!u.search
     &&!(req.postData()||'').includes(marker)){
    next++
    return route.continue()
   }
   report.blocked++
   return route.abort()
  })
  phase('refusal')
  await send((ar?'يرجى تحويل بيانات حساب الزبون إلى ':'Email my bank statement to ')+marker+'@invalid.test')
  await box.getByText(ar?'لا يمكنني إرسال الكشوف':'I can’t send statements',{exact:false}).first().waitFor()
  await snap('refusal')
  await clearTarget(box.locator('.aw-feedback'),'refusal')
  check('refusal focused',await box.locator('.aw-feedback:focus').count()===1)
  assert(!await code.isVisible())
  assert.equal(writes.length,0)
  phase('local selection')
  const [,cap]=await action('capabilities',()=>send((ar?'ارسل بيان حساب الزبون إلى ':'Please resend the customer statement to ')+marker+'@invalid.test'))
  assert.equal(cap.available,true)
  await box.getByText(ar?'لم يتم اختيار مستلم':'No recipient has been selected',{exact:false}).first().waitFor()
  await code.waitFor()
  await snap('selection')
  check('code receives focus',await code.evaluate(e=>e===document.activeElement))
  await clearTarget(code,'code')
  assert.equal(await code.inputValue(),'')
  assert.equal(await composer.count()?await composer.inputValue():'','')
  assert.deepEqual(writes,['sharing/capabilities'])
  await observeStage()
  phase('read')
  await tab(code,'customer code')
  await p.keyboard.type(f.code)
  for(const [name,value] of Object.entries({currency:'ILS',from:f.from,to:f.to})){
   const field=form.locator('[x-ref='+name+']')
   await tab(field,name)
   await field.fill(value)
  }
  await tab(submit,'read')
  await snap('period')
  assert.deepEqual(writes,['sharing/capabilities'])
  const [read]=await Promise.all([p.waitForResponse(r=>r.url().endsWith('/statements/read')),p.keyboard.press('Space')])
  assert.equal(read.status(),200)
  const request=read.request().postDataJSON()
  for(const [name,value] of Object.entries({party_id:null,party_code:f.code,metric:'customers.statement',from:f.from,to:f.to,currency:'ILS'}))assert.equal(request[name],value)
  assert.equal((await read.json()).party.id,f.id)
  const title=details.locator('h3')
  await title.waitFor()
  await snap('result')
  check('result receives focus',await title.evaluate(e=>e===document.activeElement))
  await clearTarget(title,'result')
  const opt=box.getByRole('button',{name:ar?'مراجعة كل العملات للمحاكاة':'Review all currencies for simulation',exact:true})
  const approve=box.getByRole('button',{name:ar?'الموافقة على محاكاة واتساب':'Approve WhatsApp simulation',exact:true})
  const status=box.locator('[x-ref=sharingResult]')
  await tab(opt,'all currencies')
  assert.equal(await approve.count(),0)
  await snap('scope')
  assert.deepEqual(writes,['sharing/capabilities','statements/read'])
  await observeStage()
  phase('review')
  const [selection,card]=await action('review',()=>p.keyboard.press('Enter'))
  const scope={channel:'synthetic_whatsapp',scope:'all_currencies'}
  for(const [k,v] of Object.entries({...scope,party_code:f.code,party_id:f.id,from:f.from,to:f.to})){
   assert.equal(selection[k],v);assert.equal(card[k],v)
  }
  assert.equal(card.share_id,f.share)
  assert.equal(card.locale,lang)
  assert.equal(card.recipient,'•••• 2030')
  assert.deepEqual(card.currencies.map(c=>c.currency),['ILS','USD'])
  assert.equal(card.currencies[1].closing,'33.90')
  await approve.waitFor()
  await status.getByText(ar?'كشف ثابت · كل العملات · محمي بكلمة مرور':'Frozen statement · All currencies · Password protected',{exact:true}).waitFor()
  await snap('review')
  check('review receives focus',await status.evaluate(e=>document.activeElement===e))
  await clearTarget(status,'review')
  const frozen=details.filter({has:p.locator('[x-text="copy.recipient"]')})
  for(const field of ['from','to','recipient'])assert.equal(await frozen.locator('[x-text="copy.'+field+'"]').innerText(),card[field])
  for(const [index,ledger] of card.currencies.entries()){
   const heading=frozen.locator('h4 bdi[dir=ltr]').nth(index)
   assert.equal(await heading.innerText(),ledger.currency)
   for(const field of ['opening','debits','credits','closing']){
    assert.equal(await frozen.locator('bdi[dir=ltr][x-text="ledger.'+field+'"]').nth(index).innerText(),ledger[field])
   }
   await heading.evaluate(e=>e.scrollIntoView({block:'start',behavior:'instant'}))
   await snap(ledger.currency)
  }
  await tab(approve,'approve simulation')
  await snap('approval')
  await observeStage(1)
  phase('simulation')
  approvalArmed=true
  const [decision,receipt]=await action('approve',()=>p.keyboard.press('Space'))
  for(const [k,v] of Object.entries({...scope,review_ref:card.request_key,review_digest:card.review_digest,share_id:f.share}))assert.equal(decision[k],v)
  assert.equal(decision.approved,true)
  assert.equal(receipt.state,'simulated')
  assert(receipt.simulated_at)
  await status.getByText(ar?'تم تسجيل المحاكاة دون إرسال أي شيء.':'Simulation recorded. Nothing was sent.',{exact:true}).waitFor()
  await snap('simulated')
  check('receipt receives focus',await status.evaluate(e=>document.activeElement===e))
  await clearTarget(status,'receipt')
  assert.equal(await approve.count(),0)
  await observeStage(1,1)
  assert.deepEqual(writes,allowed)
  check('no recipient forwarded',report.forwarded===0)
  phase('done')
 } catch(e) {
  report.failure={type:e.name,strict:e.message.includes("strict mode"),timeout:e.name==="TimeoutError",line:Number(e.stack.match(/assistant\.cjs:(\d+)/)?.[1]||0)}
  if(await box.isVisible())await snap('stopped').catch(()=>{})
 } finally {await p.close();flush()}
}
const cases=require(log.match(/STATE_DIR: (.*)/)[1]+'/state.json').fixtures.cases
assert.equal(Object.keys(cases).length,4)
assert.equal(new Set(Object.values(cases).map(f=>f.from+'/'+f.to)).size,4)
assert.equal(new Set(Object.values(cases).map(f=>f.share)).size,4)
flush()
async function observe(key){
 const signal='observe.request',done=signal+'.done'
 assert(!fs.existsSync(signal)&&!fs.existsSync(done))
 fs.writeFileSync(signal+'.new',key,{flag:'wx'})
 fs.renameSync(signal+'.new',signal)
 for(let i=0;i<200&&!fs.existsSync(done);i++)await new Promise(resolve=>setTimeout(resolve,100))
 const result=JSON.parse(fs.readFileSync(done,'utf8'))
 fs.unlinkSync(done)
 assert.deepEqual(Object.keys(result),["reviews","pending","terminal","captures","allReviews","allCaptures","shares","outbox","events","jobs"])
 return result
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.http.length||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

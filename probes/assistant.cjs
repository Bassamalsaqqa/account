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
  assert(!body.includes('5550000000'))
  assert(!/@example\.test|dev_ui_tester_/i.test(body.replace(creds.email,'')))
  const passwords=p.locator('input[type=password]:visible')
  assert.equal(await passwords.count(),['handoff','issuance'].includes(scene)?1:0)
  if(['handoff','issuance'].includes(scene)) {assert(await passwords.evaluate(e=>e.id.startsWith('share-')&&e.id.endsWith('-password')&&!e.value&&e.autocomplete==='new-password'))}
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
  async function zero(){
   const counts=await observe(key)
   report.observations.push(counts)
   check('zero issuance and delivery '+report.stage,Object.values(counts).every(n=>n===0))
  }
  await composer.waitFor()
  await zero()
  report.forwarded=0
  p.on('request',req=>{
   const data=[req.url(),req.postData()||'',JSON.stringify(req.headers())].join(' ')
   if(data.toLowerCase().includes(marker))report.forwarded++
   if(req.method()!=='GET'||['fetch','xhr'].includes(req.resourceType()))writes.push(new URL(req.url()).pathname.split('/').slice(-2).join('/'))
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
  await send((ar?'ارسل بيان حساب الزبون إلى ':'Please resend the customer statement to ')+marker+'@invalid.test')
  await box.getByText(ar?'لم يتم اختيار مستلم':'No recipient has been selected',{exact:false}).first().waitFor()
  await code.waitFor()
  await snap('selection')
  check('code receives focus',await code.evaluate(e=>e===document.activeElement))
  await clearTarget(code,'code')
  assert.equal(await code.inputValue(),'')
  assert.equal(await composer.count()?await composer.inputValue():'','')
  assert.equal(writes.length,0)
  await zero()
  phase('read')
  await code.fill(f.code)
  for(const [name,value] of Object.entries({currency:'ILS',from:f.from,to:f.to})){
   const field=form.locator('[x-ref='+name+']')
   await tab(field,name)
   await field.fill(value)
  }
  await tab(submit,'read')
  await snap('period')
  assert.equal(writes.length,0)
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
  const review=details.locator('a.aw-link')
  await tab(review,'review')
  await details.getByText(ar?'لم يُنشأ رابط ولم يُرسل شيء':'Nothing has been created or sent',{exact:false}).first().waitFor()
  await snap('review')
  const target=url+'/customers/'+f.id+'/statement?from='+f.from+'&to='+f.to
  assert.equal(new URL(await review.getAttribute('href'),url).href,target)
  assert.deepEqual(writes,['statements/read'])
  await zero()
  phase('handoff')
  const [nav]=await Promise.all([p.waitForResponse(r=>r.request().isNavigationRequest()&&r.url()===target),p.keyboard.press('Enter')])
  assert.equal(nav.status(),200)
  await p.waitForURL(target,{waitUntil:'networkidle'})
  box=p.locator('body')
  assert.equal(await p.locator('h1 + p bdi').last().innerText(),f.code)
  for(const name of ['from','to'])assert.equal(await p.locator('input[type=date][id^="customer-statement-"][id$="-'+name+'"]').inputValue(),f[name])
  await snap('handoff')
  const issue=p.locator('button[type=submit]').filter({hasText:ar?'إنشاء الرابط المعتمد':'Create approved link'}).first()
  await issue.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}));await clearTarget(issue,'issue');await snap('issuance')
  await zero()
  check('no recipient forwarded',report.forwarded===0)
  check('only statement read before navigation and capabilities after',writes[0]==='statements/read'&&writes.slice(1).every(x=>x.endsWith('/capabilities')))
  phase('done')
 } catch(e) {
  report.failure={type:e.name,strict:e.message.includes("strict mode"),timeout:e.name==="TimeoutError",line:Number(e.stack.match(/assistant\.cjs:(\d+)/)?.[1]||0)}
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
 assert.deepEqual(Object.keys(result),["shares","outbox","events","jobs"])
 return result
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.http.length||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

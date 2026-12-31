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
  const composer=p.locator('#aw-message')
  const first=ar?'كم بعنا هالشهر USD؟':'Sales this month in USD'
  const next=ar?'نفس الشي الشهر الماضي بعد المرتجعات؟':'Same as last month but after returns'
  const resolved=ar?'كم بعنا الشهر الماضي USD بعد المرتجعات؟':'Sales last month in USD after returns'
  const writes=[]
  await composer.waitFor()
  const before=await observe(key)
  await p.route('**/*',route=>{
   const req=route.request(),u=new URL(req.url())
   if(u.origin===url&&req.method()==='GET'&&u.pathname.startsWith('/build/')&&['font','stylesheet','script','image'].includes(req.resourceType()))return route.continue()
   if(u.origin===url&&req.method()==='POST'&&u.pathname==='/api/assistant/v1/profiles/ask'&&!u.search&&writes.length<3){
    writes.push(req.postDataJSON().text)
    return route.continue()
   }
   report.blocked++
   return route.abort()
  })
  for(const [text,expected,scene] of [[first,first,'sales'],[next,resolved,'follow']]){
   phase(scene)
   await composer.fill(text)
   const [r]=await Promise.all([p.waitForResponse(r=>r.url().endsWith('/profiles/ask')),composer.press('Enter')])
   const req=r.request(), card=await r.json()
   check(scene+' request',req.postDataJSON().text===expected&&Object.keys(req.postDataJSON()).length===4)
   check(scene+' opt-in',req.headers()['x-assistant-follow-up']===(scene==='sales'?undefined:'1'))
   check(scene+' fresh result',r.status()===200&&card.kind==='insight'&&card.metric==='sales.summary'&&card.rows.some(row=>row.value==='USD'))
   await box.locator('.aw-sent').getByText(expected,{exact:true}).or(box.locator('.aw-sent').filter({hasText:expected})).first().waitFor()
   const sent=box.locator('.aw-sent:visible').last()
   await sent.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}))
   check(scene+' displayed question',await sent.innerText()===expected)
   await snap(scene)
  }
  phase('guidance')
  await composer.fill(next)
  await composer.press('Enter')
  await box.locator('.aw-feedback .aw-error:visible').waitFor()
  check('retains unanswered input',await composer.inputValue()===next)
  await box.locator('.aw-feedback:focus').waitFor({state:'visible',timeout:1000})
  check('guidance focused',await box.locator('.aw-feedback').evaluate(e=>e===document.activeElement))
  await p.waitForTimeout(100)
  check('guidance unobscured',await box.locator('.aw-feedback .aw-error:visible').evaluate(e=>{
   const r=e.getBoundingClientRect()
   return [r.top+1,r.bottom-1].every(y=>e.contains(document.elementFromPoint(r.left+r.width/2,y)))
  }))
  await snap('guidance')
  assert.deepEqual(writes,[first,resolved])
  phase('edit')
  await composer.tap()
  await composer.press('Control+a')
  await p.keyboard.insertText(first)
  await p.waitForTimeout(150)
  check('edited input and caret visible',await composer.evaluate((e,text)=>{
   const r=e.getBoundingClientRect(),style=getComputedStyle(e)
   const y=r.bottom-parseFloat(style.paddingBottom)-parseFloat(style.lineHeight)/2
   return e===document.activeElement&&e.value===text&&e.selectionStart===text.length&&e.selectionEnd===text.length&&document.elementFromPoint(r.left+r.width/2,y)===e
  },first))
  await snap('edit')
  phase('touch')
  const send=box.locator('.aw-compose-row button[type=submit]')
  const touch=await p.context().newCDPSession(p)
  for(let i=0;i<6;i++){
   const r=await send.boundingBox()
   if(r.y+r.height<height*.78)break
   const x=Math.round(width*.56),y=Math.round(height*.53)
   await touch.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x,y}]})
   for(let j=1;j<=8;j++){
    await touch.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x,y:y-18*j}]})
    await p.waitForTimeout(35)
   }
   await touch.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]})
   await p.waitForTimeout(350)
  }
  const sr=await send.boundingBox()
  const sx=sr.x+sr.width/2,sy=sr.y+sr.height/2
  check('touch reachable',sr.width>=44&&sr.height>=44&&await send.evaluate((e,[x,y])=>e.contains(document.elementFromPoint(x,y)),[sx,sy]))
  await snap('send')
  const [again]=await Promise.all([p.waitForResponse(r=>r.url().endsWith('/profiles/ask')),p.touchscreen.tap(sx,sy)])
  check('fresh submission by touch',again.status()===200&&!again.request().headers()['x-assistant-follow-up']&&(await again.json()).metric==='sales.summary')
  assert.deepEqual(writes,[first,resolved,first])
  const nickname=(ar?'الندى':'Al Nada')+' '+width
  const trace=[]
  await p.route('**/api/assistant/v1/**',route=>{
   const req=route.request(),u=new URL(req.url()),action=u.pathname.slice('/api/assistant/v1/'.length)
   if(u.origin!==url||req.method()!=='POST'||u.search||!['profiles/consent','profiles/capabilities','aliases/remember','aliases/lookup','aliases/forget','statements/read','statements/capabilities'].includes(action)){
    report.blocked++;return route.abort()
   }
   trace.push(action)
   return route.continue()
  })
  const request=async (verb,fn)=>{
    const [r]=await Promise.all([p.waitForResponse(r=>r.url().endsWith('/'+verb)),fn()])
    assert.equal(r.status(),200)
    return r.request().postDataJSON()
  }
  phase('memory')
  const privacy=box.locator('details[x-ref=aliasPrivacy]')
  await privacy.locator('summary').tap()
  const memory=privacy.locator('label').filter({hasText:ar?'تذكّر تفضيلاتي':'Remember my preferences'}).locator('input')
  if(!await memory.isChecked())await request('profiles/consent',()=>memory.tap())
  await privacy.locator('input[x-ref=aliasInput]').waitFor()
  await privacy.locator('summary').tap()
  const code=box.locator('input[x-ref=party_code]')
  const form=box.locator('form:has(input[x-ref=party_code])')
  const alias=box.locator('input[x-ref=aliasInput]:visible')
  const submit=box.locator('form:has(input[x-ref=aliasInput]):visible button[type=submit]')
  const leave=box.locator('section.aw-records .aw-between button').first()
  async function open(){
   const choice=box.locator('[data-assistant-task="customers.statement"]')
   await choice.waitFor()
   await choice.tap()
   await code.waitFor()
  }
  phase('statement')
  await open()
  await code.fill(f.code)
  for(const [name,value] of Object.entries({currency:'ILS',from:f.from,to:f.to}))await form.locator('[x-ref='+name+']').fill(value)
  await request('statements/read',()=>form.locator('button[type=submit]').tap())
  await box.locator('[x-ref=statementResult]').waitFor()
  phase('remember')
  await alias.fill(nickname)
  const save=await request('aliases/remember',()=>submit.tap())
  check('confirmed statement only',save.party_id===f.id&&save.party_code===f.code&&save.nickname===nickname)
  check('one shortcut stored',(await observe(key)).aliases===1)
  await snap('saved')
  await leave.tap();await composer.waitFor()
  await open()
  phase('lookup')
  await alias.fill(nickname)
  const lookup=await request('aliases/lookup',()=>submit.tap())
  const select=box.locator('form:has(input[x-ref=aliasInput]) .aw-answer button:visible')
  await select.waitFor()
  check('no automatic selection',await code.inputValue()==='')
  await select.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}))
  check('single line customer code',await select.locator('bdi').last().evaluate(e=>{
   const range=document.createRange();range.selectNodeContents(e)
   return e.innerText==='001'&&range.getClientRects().length===1&&getComputedStyle(e).direction==='ltr'
  }))
  await snap('match')
  const fresh=await request('aliases/lookup',()=>select.tap())
  check('fresh request',fresh.request_key!==lookup.request_key)
  await p.waitForFunction(()=>document.querySelector('input[x-ref=party_code]')?.value==='001')
  const read=await request('statements/read',()=>form.locator('button[type=submit]').tap())
  check('pinned selection',read.party_code===f.code&&read.party_id===f.id)
  await box.locator('[x-ref=statementResult]').waitFor()
  await snap('pinned')
  await leave.tap();await composer.waitFor()
  phase('forget')
  await composer.fill((ar?'انسَ اختصار ':'Forget shortcut ')+nickname)
  await request('aliases/lookup',()=>composer.press('Enter'))
  await request('aliases/forget',()=>privacy.locator('.aw-cancel:visible').filter({hasText:nickname}).tap())
  await snap('forgotten')
  assert.deepEqual(await observe(key),before)
  check('no remaining alias, operation or delivery',before.aliases===0&&before.allReviews===0&&before.outbox===0&&before.jobs===0&&before.operations===0)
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
 assert.deepEqual(Object.keys(result),["reviews","pending","terminal","captures","allReviews","allCaptures","shares","outbox","events","jobs","aliases","operations"])
 return result
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.length!==4||results.runs.some(r=>r.stage!=='done'||r.failure||r.errors||r.http.length||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{process.exitCode=1})

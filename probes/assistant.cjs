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
  const visible=token=>details.getByText(token,{exact:true}).first().waitFor()
  const composer=p.locator('#aw-message')
  const sendText=async text=>{await composer.fill(text);await composer.press('Enter')}
  phase('price')
  await box.locator('[data-assistant-task="employee.advance"]').waitFor({state:'attached'})
  const [r]=await Promise.all([
   p.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/profiles/ask')),
   sendText(ar?'طلّعلي سعر زيت زيتون ممتاز من غير فاتورة':'Show me the price of Extra Virgin Olive Oil without an invoice')
  ])
  assert.equal(r.status(),200)
  const insight=await r.json()
  assert.equal(insight.metric,'catalogue.sale-price')
  assert.equal(insight.rows[2].value,'12.50')
  assert.equal(insight.rows[2].currency,'ILS')
  await box.locator('.aw-answer').filter({hasText:'12.50'}).waitFor()
  await snap('price')
  check('catalogue suggestion without document',true)
  phase('expiry')
  const asks=[]
  p.on('request',req=>{if(new URL(req.url()).pathname.endsWith('/profiles/ask'))asks.push('ask')})
  await sendText(ar?'قديش قرب ينتهي؟':'What expires soon?')
  const prompt=box.locator('.aw-feedback .aw-error:visible').filter({hasText:ar?'٣٠':'30'})
  await prompt.waitFor()
  assert.deepEqual(asks,[])
  await snap('clarify')
  check('first line of clarification reachable above fixed navigation',await prompt.evaluate(el=>{
    const r=el.getBoundingClientRect()
    return el.parentElement===document.activeElement && r.top>=0 && el.contains(document.elementFromPoint(r.left+r.width/2,r.top+28))
  }))
  const [expiry]=await Promise.all([p.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/profiles/ask')),sendText(ar?'تقرير الصلاحية':'Expiry report')])
  assert.equal(expiry.status(),200)
  const answer=await expiry.json()
  assert.equal(answer.metric,'inventory.expiry')
  assert.deepEqual(asks,['ask'])
  await box.locator('.aw-answer').filter({hasText:ar?'الثلاثين':'30 days'}).waitFor()
  await snap('expiry')
  check('expiry clarification before scoped report',true)
  phase('cheque')
  const cheque=ar?'شيك آجل على الندى':'Postdated cheque for Al Nada'
  await sendText(cheque)
  const register=box.locator('[data-assistant-checks]:visible')
  await register.waitFor()
  const target=new URL(await register.getAttribute('href'),url)
  assert.equal(target.href,url+'/money/checks')
  assert.equal(await composer.inputValue(),cheque)
  assert.deepEqual(asks,['ask'])
  await snap('cheque')
  await tab(register,'register')
  await snap('register')
  check('register link has no inferred terms or submitted cheque',true)
  phase('shortcut')
  const posted=[]
  p.on('request',q=>{if(q.method()==='POST')posted.push(new URL(q.url()).pathname.split('/').at(-1))})
  await sendText(ar?'سلفة لسامر ٥٠٠':'Advance 500 to Samer')
  await form.waitFor()
  assert.equal(await field('amount').inputValue(),'500.00')
  assert.equal(await field('employee_code').inputValue(),'')
  assert.equal(await field('account').inputValue(),'')
  assert.deepEqual(posted,[])
  await snap('shortcut')
  check('no payroll message sent and no employee inferred',true)
  await field('employee_code').fill(f.employee)
  await field('account').fill(f.cash)
  await tab(submit,'prepare')
  phase('advance-review')
  const prepared=await exchange('payroll/prepare')
  assert.equal(prepared.card.terms.employee.label,f.employeeName)
  assert.equal(prepared.card.terms.form.amount,'500.00')
  await visible(f.employeeName)
  await visible('500.00 ILS')
  await snap('advance-review')
  assert.deepEqual(posted,['prepare'])
  assert.deepEqual(await observe(key),{count:0,state:'none',number:null,amount:'0.000000',inverse:0,healthy:true})
  check('advance is still unsaved at review',true)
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

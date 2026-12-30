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
 p.setDefaultTimeout(8000)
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
  if(['review','revised','saved'].includes(scene)){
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
  phase('dialog')
  const launcher=p.locator('button.aw-trigger:visible').first()
  check('dashboard launcher',await launcher.count())
  if(await launcher.count()){
   await launcher.focus();await p.keyboard.press('Enter')
   await p.locator('[data-aw-dialog]:visible').first().waitFor()
   await p.waitForTimeout(500)
   await snap('dashboard-dialog')
   await p.keyboard.press('Escape')
   await p.locator('[data-aw-dialog]:visible').first().waitFor({state:'hidden'})
   await p.waitForTimeout(300)
   check('escape restores trigger',await launcher.evaluate(el=>el===document.activeElement))
  }
  phase('workspace')
  if(large)await p.addInitScript(()=>{if(location.pathname==='/assistant')new MutationObserver((_,o)=>{if(document.documentElement){document.documentElement.style.setProperty('font-size','200%','important');o.disconnect()}}).observe(document,{childList:true})})
  const res=await p.goto(url+'/assistant')
  assert(res.ok())

  await p.waitForSelector('.aw-page')
  if(large)assert.equal(await p.locator('html').evaluate(el=>getComputedStyle(el).fontSize),'32px')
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
  const customer=await revealTask('customer.create')
  await snap('workspace')
  check('visible keyboard skip target is not clipped into dashboard',await p.locator('.app-skip-link').first().evaluate(a=>a===document.activeElement||a.getBoundingClientRect().bottom<=0))
  const items=await p.locator('.mobile-bottom-nav > :is(a,button):visible').evaluateAll(list=>list.map(e=>({width:e.offsetWidth,height:e.offsetHeight,lines:Math.round(e.querySelector('span').offsetHeight/parseFloat(getComputedStyle(e).lineHeight))})))
  report.nav=items
  check('readable phone navigation',items.every(x=>x.width>=44&&x.height>=44&&x.lines<=1))
  check('customer action',await customer.count()===1)
  phase('customer')
  await customer.click()
  const form=p.locator('form.aw-record-form')
  const submit=form.locator('button[type=submit]')
  await form.waitFor()
  await submit.click()
  const invalid=form.locator('[aria-invalid=true]').first()
  await invalid.waitFor({timeout:2000}).catch(()=>{})
  await p.waitForTimeout(250)
  report.blank=await invalid.count()?await invalid.evaluate(el=>({focus:el===document.activeElement,field:el.dataset.recordField,described:!!el.getAttribute('aria-describedby'),linked:!!document.getElementById(el.getAttribute('aria-describedby'))?.textContent.trim(),inline:!!el.closest('label')?.querySelector('small.aw-error')?.textContent.trim()})):null
  check('blank submission marked and focused',await invalid.count()&&await invalid.evaluate(el=>el===document.activeElement&&!!document.getElementById(el.getAttribute('aria-describedby'))?.textContent.trim()))
  await snap('required')
  const code='DEMO-'+lang.toUpperCase()+'-'+width
  await form.locator('[data-record-field=name_ar]').fill('زبون تجريبي '+(lang==='ar'?'القمر ':'النور ')+width)
  await form.locator('[data-record-field=name_en]').fill('Sample Customer '+lang+' '+width)
  await form.locator('[data-record-field=code]').fill(code)
  await snap('filled')
  phase('prepare')
  await submit.click()
  const review=p.locator('.aw-record-details:visible')
  await review.waitFor()
  check('code in review',(await review.innerText()).includes(code))
  await snap('review')
  phase('revise')
  await review.locator('.aw-actions button').last().click()
  const codeField=form.locator('[data-record-field=code]')
  await codeField.waitFor()
  await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))))
  check('edit returns to heading',await p.evaluate(()=>document.activeElement.matches('.aw-records h2')))
  check('editing retains data',await codeField.inputValue()===code)
  await codeField.fill(code+'-R')
  await submit.click()
  await review.waitFor()
  const revised=(await review.innerText()).includes(code+'-R')
  check('correction in review',revised)
  assert(revised)
  await snap('revised')
  if(large){
   phase('cancel')
   await p.locator('.aw-records button.aw-cancel:visible').first().click()
   await review.waitFor({state:'hidden'})
   check('review dismissed',!await review.count())
  } else {
   phase('save')
   await review.locator('.aw-actions button').first().click()
   const saved=p.locator('.aw-records a.aw-link[href]:visible').first()
   await saved.waitFor()
   await snap('saved')
   phase('open')
   const link=new URL(await saved.getAttribute('href'),url)
   assert(link.origin===url && link.pathname.includes('/customers/'))
   await saved.click();await p.waitForURL(link.href);await p.reload()
   check('revised code persists on real customer page',(await p.locator('main').innerText()).includes(code+'-R'))
  }
  phase('done')
 } catch(e) {
  report.failure={type:e.name,line:Number(e.stack.match(/assistant\.cjs:(\d+)/)?.[1]||0)}
  if(await box.isVisible())await snap('stopped').catch(()=>{})
 } finally {await p.close();flush()}
}
;(async()=>{
 const b=await require('./browser.cjs')()
 try{for(const lang of ['en','ar'])for(const size of [[1363,936],[390,844],[320,740,true]])await run(b,lang,...size)}
 finally{await b.close()}
 if(results.runs.some(r=>r.failure||r.errors||r.blocked||r.checks.some(c=>!c.pass)))process.exitCode=1
})().catch(()=>{console.log('WARNING synthetic assistant setup failed');process.exitCode=1})

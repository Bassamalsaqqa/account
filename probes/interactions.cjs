const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(url!=="http://127.0.0.1:8088")throw Error("isolated session required")
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of ['ar','en']){
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(30000)
async function snap(name){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
p.setDefaultTimeout(14000)
const {strict:assert}=require('node:assert'),L=s=>p.locator(s), delay=ms=>p.waitForTimeout(ms??450)
const result=[]
const run=async (id,fn)=>{
 try{const facts=await fn(); result.push({id,lang,status:"observed",...facts});console.log(id,lang,'observed',JSON.stringify(facts))}
 catch(error){result.push({id,lang,status:"open",error:error.name}); console.log('GAP',id,lang,error.message.split('\n')[0].slice(0,110));await snap(id+'-observe')}
}
for(const [width,height] of [[1363,936],[390,844]]){
 await p.setViewportSize({width,height})
 await run('J04-'+width,async()=>{
  await p.goto(url+'/dashboard');await delay()
  const rail=L('#app-sidebar'), mobile=width<1091, toggle=L('header [aria-controls=app-sidebar]'), group=L('[aria-controls=sidebar-group-sales]'), invoices=rail.locator('a[href$="/invoices"]')
  if(mobile){assert(await rail.evaluate(e=>e.inert));await toggle.click();await delay()}
  if(!await invoices.isVisible()){await group.click();await delay()}
  assert.equal(await invoices.count(),1)
  await invoices.focus();await p.keyboard.press('Enter')
  await p.waitForURL('**/invoices');await L('#invoices-search').waitFor();await delay()
  if(mobile){assert(await rail.evaluate(e=>e.inert));await toggle.click();await delay()}
  assert(await invoices.isVisible())
  assert.equal(await invoices.getAttribute('aria-current'),'page')
  assert.equal(await group.getAttribute('aria-expanded'),'true')
  assert.equal(await rail.locator('a[aria-current=page]').count(),1)
  await snap('active-invoices')
  if(mobile){await p.keyboard.press('Escape');await delay();assert(await rail.evaluate(e=>e.inert))}
  await p.goBack(); await L('.home-range').waitFor();await delay()
  assert.equal(await rail.locator('a[aria-current=page]').count(),1)
  assert.equal(new URL(await rail.locator('a[aria-current=page]').getAttribute('href')).pathname,'/dashboard')
  if(mobile)assert(await rail.evaluate(e=>e.inert))
  await snap('active-home')
  return {mobile,activeLinks:1,expanded:true,back:true,inertWhenClosed:mobile?true:null}
 })
 await run('J03-'+width,async()=>{
  await p.goto(url+'/dashboard');await delay()
  const dates=L('.home-range'), preset=L('#home-preset')
  await preset.selectOption('today');await delay(850)
  const initial=(await dates.innerText()).trim()
  const check=()=>p.evaluate(()=>{const r=document.querySelector('[data-home-recent]'),b=document.querySelector('#home-balances');return {recent:!!r,balances:!!b,before:!!(r&&b&&r.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING),amounts:[...(b?.closest('section')?.querySelectorAll('bdi')??[])].map(e=>e.textContent.trim())}})
  const before=await check()
  await preset.selectOption('this_month')
  await p.waitForFunction(prev=>document.querySelector('.home-range').innerText.trim()!==prev,initial)
  await delay()
  const updated=(await dates.innerText()).trim(),after=await check()
  await snap('period-month'); assert.notEqual(initial,updated); assert.equal(await preset.inputValue(),'this_month')
  assert(after.balances&&after.before)
  assert.deepEqual(before.amounts,after.amounts)
  await dates.click();await L('#home-dates').waitFor();await p.keyboard.press('Escape');await L('#home-dates').waitFor({state:'hidden'})
  await delay()
  const restored=await dates.evaluate(e=>e===document.activeElement)
  await dates.click()
  const panel=L('#home-dates[role=dialog]')
  await panel.waitFor()
  const item=panel.locator('button[aria-pressed=false]').first()
  const icon=item.locator('svg')
  const sign=await icon.evaluate(e=>{const s=getComputedStyle(e);return s.rotate==='180deg'?-1:s.transform==='none'?1:Math.sign(new DOMMatrix(s.transform).a)})
  assert.equal(sign,lang==='ar'?1:-1)
  await item.focus()
  await p.keyboard.press('Escape')
  await panel.waitFor({state:'hidden'})
  await delay()
  assert(await dates.evaluate(e=>e===document.activeElement))
  await dates.click()
  await panel.waitFor()
  await panel.locator('button[aria-label]').first().click()
  await panel.waitFor({state:'hidden'})
  await delay()
  assert(await dates.evaluate(e=>e===document.activeElement))
  const facts={before,after,initial,updated,restored,sign,buttonRestored:true}
  assert(restored)
  return facts
 })
 await run('J39-'+width,async()=>{
  await p.goto(url+'/dashboard'); await delay()
  await p.keyboard.press('Control+k')
  const dialog=L('#global-search-dialog[open]'),term=dialog.locator('[role=combobox]'),list=dialog.locator('[role=listbox]:visible')
  if(width===390)await p.setViewportSize({width:320,height:720})
  await term.waitFor()
  await term.evaluate(async e=>{
   await document.fonts.ready
   const s=getComputedStyle(e),c=document.createElement('canvas').getContext('2d')
   c.font=s.fontWeight+' '+s.fontSize+' '+s.fontFamily
   if(c.measureText(e.placeholder).width>e.clientWidth-parseFloat(s.paddingLeft)-parseFloat(s.paddingRight)) throw Error('placeholder clipped')
  })
  if(width===390)await p.setViewportSize({width,height})
  await term.fill('ST-301');await delay(275);await term.fill('ZZ-NONE-541');await delay(1000)
  await list.waitFor();assert.equal(await list.locator('[role=option]').count(),0)
  await snap('no-result')
  await term.fill('ST-302');await delay(290);await term.fill('ST-303')
  await list.locator('[role=option]').first().waitFor()
  await delay(450)
  const text=await list.innerText()
  await snap('latest-result')
  assert(!/ST-30[12]/i.test(text))
  assert.equal(await term.inputValue(),'ST-303');assert(await term.evaluate(e=>document.activeElement===e))
  const first=await list.locator('[role=option]').first().innerText()
  await p.keyboard.press('Escape');await dialog.waitFor({state:'hidden'})
  return {empty:true,query:'ST-303',first,focused:true}
 })
}
fs.writeFileSync(out+'/results-'+lang+'.json',JSON.stringify(result,null,2))
await p.close()
}
}finally{await b.close()}})()

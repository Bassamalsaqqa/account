const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(!/^http:\/\/127\.0\.0\.1:8088$/.test(url))throw Error("isolated endpoint required")
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of (process.argv[3]?[process.argv[3]]:['ar','en'])){
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(36000)
async function snap(name,verify){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
// Retain all evidence even when a first-row visibility assertion fails.
try { await require('./check-entry.cjs')(p,name,lang) }
catch (error) { console.error('ENTRY-FAIL', name,lang,error.message); process.exitCode=1 }
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
if(name==='purchase'||name==='purchase-expanded'||name==='purchase-share'){
 const warning=await p.evaluate(()=>{
   const button=document.querySelector('[data-mobile-confirm]'),hint=document.getElementById('purchase-confirm-hint')
   if(!hint||!button)return {missing:true}
   const note=hint.getBoundingClientRect(),act=button.getBoundingClientRect()
   return {linked:button.getAttribute('aria-describedby')===hint.id,adjacent:hint.closest('[data-mobile-actions]')===button.closest('[data-mobile-actions]') && !!button.closest('[data-mobile-actions]'),visible:note.top>=0&&note.height>0&&note.bottom<=innerHeight&&note.bottom<=act.top,top:Math.round(note.top),bottom:Math.round(note.bottom),buttonTop:Math.round(act.top)}
 })
 console.log('WARNING',JSON.stringify({name,lang,width,height,...warning}))
}
if(name==="purchase-expanded"&&width===390&&height===844){
 console.log('expanded-cart',lang,JSON.stringify(await p.evaluate(()=>{
   const row=document.querySelector('[data-document-row]'),bar=document.querySelector('[data-mobile-actions]')
   const bottom=row.getBoundingClientRect().bottom,top=bar.getBoundingClientRect().top
   return {bottom,top,clearance:top-bottom,items:[...document.querySelectorAll('[data-document-row]')].filter(el=>el.getBoundingClientRect().bottom<=top).length}
 })))
}
if(name==="sale"||name==="purchase"){
 console.log('GEOMETRY',JSON.stringify(await p.evaluate(key=>{
 const areas=['[data-document-row]','.line-unit select','.line-quantity input','.line-price input','.line-total bdi','#settlement-amount,#purchase-settlement-amount','.settlement-balance','[data-mobile-confirm]']
 if(key.includes('purchase__'))areas.push('#purchase-confirm-hint')
 const result={key}
 for(const a of areas)result[a]=[...document.querySelectorAll(a)].filter(x=>x.getClientRects().length).map(x=>{let r=x.getBoundingClientRect(),c=x.closest('.trade-summary-body')?.getBoundingClientRect();return {top:Math.round(r.top),bottom:Math.round(r.bottom),w:Math.round(r.width),fullyVisible:r.y>=0&&r.bottom<=innerHeight&&(!c||r.bottom<=c.bottom+1&&r.top>=c.top-1),overflow:x.scrollWidth>x.clientWidth+1}})
 return result},key)))
 const action=await p.locator("[data-mobile-actions]").evaluate(e=>{let t=e.querySelector("[data-mobile-total] bdi")
 return [getComputedStyle(e).position,getComputedStyle(e).backgroundColor,t&&getComputedStyle(t).color,t&&t.getBoundingClientRect().width,e.querySelector("button").getBoundingClientRect().height]})
 console.log("action",key,JSON.stringify(action))
 if([320,360,390,1363].includes(width)){
  const proof=await p.evaluate(()=>{
   const rows=[...document.querySelectorAll('[data-document-row]')]
   return rows.map(row=>{
    const el=row.querySelector('.line-total [data-line-discount] > [dir=ltr]')
    const box=el?.getBoundingClientRect()
    return {net:row.querySelector('.line-total bdi')?.innerText.trim(),share:el?.firstChild.textContent.trim(),visible:!!box?.width && getComputedStyle(el).visibility==='visible' && el.scrollWidth<=el.clientWidth+1,closed:!row.querySelector('.line-product details[open]')}
   })
  })
  console.log('SHARE',key,JSON.stringify(proof))
  if(proof.length!==3||proof.some(r=>!r.closed||!r.visible)||proof[0].net!==(name==='sale'?'98.84':'75.59')||proof[0].share!==(name==='sale'?'−1.16':'−1.21'))throw Error('missing net explanation '+key)
 }
 if (width === 390 && height === 844) console.log('ABOVE_BAR',JSON.stringify(await p.evaluate(key=>{
   const rows=[...document.querySelectorAll('[data-document-row]')].map(e=>e.getBoundingClientRect())
   const bar=document.querySelector('[data-mobile-actions]').getBoundingClientRect()
   return {key,top:bar.top,bottoms:rows.map(r=>r.bottom),starts:rows.map(r=>r.top),complete:rows.filter(r=>r.top>=0 && r.bottom<=bar.top).length}
 },key)))
}
if(verify&&!await p.evaluate(verify))throw Error('focus obscured after layout '+key)
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const delay=()=>p.waitForTimeout(1100)
async function shots(name){
 let widths=require('./checks/scenes.json').viewports
 if(['sale','purchase'].includes(name))widths=[...widths,...[719,720,721,855,856,857,1089,1090,1091,1249,1250,1251,1260,1261,1280,1320,1321].map(w=>[w,900])]
 for(const [width,height] of widths){
  await p.setViewportSize({width,height});await p.waitForTimeout(125);
  if(name.endsWith('focus'))await p.locator('#settlement-amount,#purchase-settlement-amount').evaluate(x=>x.scrollIntoView({block:'center'}))
  else if(name.endsWith('review'))await p.locator('#sales-command-preview-panel').evaluate(x=>x.scrollIntoView({block:'start'}))
  else await p.evaluate(()=>{window.scrollTo(0,0);document.querySelectorAll('.trade-summary-body').forEach(e=>e.scrollTop=0)})
  await snap(name)
 }
 await p.setViewportSize({width:1363,height:936})
}
async function choose(id,term,scene){await p.fill('#'+id,term);const option=p.locator('[role=option]:visible').first();await option.waitFor();await snap(scene);await option.click();await delay()}
if(!/^http:\/\/127\.0\.0\.1:8088$/.test(url))throw Error('isolated UI endpoint missing')
const fixture=require('./fixture.json')
async function enter(selector,value){
 const entry=p.locator(selector)
 await entry.fill(value);await entry.press('Tab');await p.waitForTimeout(700)
 if(!await entry.inputValue())throw Error('empty '+selector)
}
for(const quotation of fixture.drafts.slice(0,2)){
 const buy=quotation.kind==='buy'
 const name=buy?'purchase':'sale'
 if(!buy)continue
 const prefix=buy?'purchase':'invoice'
 const hook=buy?'purchase-':''
 await p.goto(url+(buy?'/purchases/create':'/invoices/create'))
 try{
 await choose(buy?'purchase-vendor':'invoice-customer-id',buy?'الورّاق':'الندى',name+'-party')
 if(buy) {
   if(!await p.inputValue('#purchase-warehouse')){await p.selectOption('#purchase-warehouse',{index:1});await delay()}
   await p.locator('button[aria-controls=extendedDetailsDrawer][aria-expanded=false]').click()
   await delay()
 }
 if(!buy&&!(await p.locator('#invoice-due-date').isVisible()))await p.click('.trade-date-summary')
 await enter(buy?'#purchase-due_date':'#invoice-due-date',fixture.dueDate)
 if(buy)await enter('#supplier-number','IJ-'+lang.toUpperCase()+'-'+out.slice(-5))
 for(const [i,it] of quotation.items.entries()){
   await choose(prefix+'-product-search',it.code,name+'-item-'+i)
   const selector=buy?'#line-quantity-'+i:'input[id^="invoice-line-"][id$="-quantity"]'
   const qty=buy?p.locator(selector):p.locator(selector).nth(i)
   await qty.fill(it.qty);await qty.press('Tab');await p.waitForTimeout(600)
   const price=buy?p.locator('#line-unit_cost-'+i):p.locator('input[id^="invoice-line-"][id$="-unit-price"]').nth(i)
   await price.fill(it.unit);await price.press('Tab');await p.waitForTimeout(900)
   console.log('line',lang,it.code,await qty.inputValue(),await price.inputValue())
 }
 const discount=buy?'#purchase-discount':'#sales-discount'
 await p.locator('button[wire\\:click=toggleDiscountControl]').click()
 await p.selectOption(discount+'-type','fixed')
 await enter(discount+'-value',quotation.discount)
 await p.locator('[data-document-total]').filter({hasText:quotation.total}).first().waitFor()
 const amount='#'+hook+'settlement-amount'

 await p.check('#'+hook+'settlement-mode-partial');await delay()
 await enter(amount,quotation.paid);await delay()
 const balance=buy?'.settlement-balance > div:first-child dd bdi':'#settlement-prospective-summary span[dir=ltr]'
 async function checkBalance(remaining=quotation.remaining){
   await p.waitForFunction(({balance,expected})=>{
     const el=document.querySelector(balance)
     return el && el.innerText.trim().replace(/\s+/g,' ')===expected && getComputedStyle(el).visibility==='visible'
   },{balance,expected:remaining+' '+fixture.currency},{timeout:5000})
 }
 await checkBalance()
 await p.setViewportSize({width:320,height:720})
 const selector='#line-unit-0', unit=p.locator(selector)
 const original=await unit.inputValue()
 const other=await unit.evaluate(el=>Array.from(el.options).find(o=>o.value&&o.value!==el.value)?.value)
 if(!original||!other)throw Error('missing units')
 const calls=[]
 await p.route('**/*',async route=>{
   const request=route.request()
   if(!request.headers()['x-livewire'])return route.fallback()
   const actions=request.postDataJSON().components.flatMap(c=>c.calls)
   for(const c of actions){
     calls.push(c.method)
     if(c.method!=='changeUnit')return route.abort('failed')
   }
   if(calls.length===1)return route.abort('failed')
   await route.continue()
 })
 await unit.selectOption(other)
 const recover=p.locator('[data-mobile-actions] button[x-show="failedUnits.length"]')
 await recover.waitFor({state:'visible',timeout:8000})
 const buttons=p.locator('[data-mobile-actions] button[data-row-mutation-action]')
 if(await unit.inputValue()!==''||!(await buttons.evaluateAll(es=>es.length===2&&es.every(el=>el.disabled)))||await p.locator('[data-retry-purchase-preview]').isVisible())throw Error('unit failure unguarded')
 if(await p.locator(balance).isVisible())throw Error('stale balance after unit failure')
 await p.screenshot({path:out+'/'+lang+'-blocked.png'})
 await recover.click()
 if(!await unit.evaluate(el=>el===document.activeElement))throw Error('unit focus lost')
 await unit.selectOption(other)
 await recover.waitFor({state:'hidden',timeout:8000})
 await p.waitForFunction(()=>!document.querySelector('[data-entry-form]').classList.contains('purchase-preview-stale'))
 const retained=await p.locator('[data-entry-form]').evaluate(el=>window.Livewire.find(el.getAttribute('wire:id')).lines[0].product_unit_id)
 if(String(retained)!==other||await unit.inputValue()!==other||calls.join()!=='changeUnit,changeUnit'||!(await buttons.evaluateAll(es=>es.length===2&&es.every(el=>!el.disabled))))throw Error('unit not reconciled '+calls.join())
 await p.screenshot({path:out+'/'+lang+'-restored.png'})
 console.log('PREVIEW',lang,'unit failure blocked both writes, focus restored and reselection confirmed')
 }catch(err){console.log('diagnostic',name,lang,err.message.slice(0,260));process.exitCode=1}
}
await p.close()}
}finally{await b.close()}})()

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
 if(process.argv[4]&&process.argv[4]!==name)continue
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
 console.log('balanced',lang,name,quotation.total,await p.locator(amount).inputValue(),quotation.remaining)
 await p.evaluate(()=>{document.activeElement.blur();window.scrollTo(0,0)})
 if(buy){await shots('purchase-expanded');await p.click('button[aria-controls=extendedDetailsDrawer]');await delay()}
 await shots(name)
 for(const width of [320,360,390])for(const scale of [100,200]){
   await p.setViewportSize({width,height:720})
   const bounds=await p.evaluate(async scale=>{
     document.documentElement.style.fontSize=scale+'%'
     await document.fonts.ready
     const button=document.querySelector('.trade-date-summary')
     const box=button.getBoundingClientRect(), icon=button.querySelector('svg').getBoundingClientRect()
     const dates=[...button.querySelectorAll('bdi')].filter(el=>el.getClientRects().length)
     const safe=dates.every(el=>[...el.getClientRects()].every(r=>r.left>=box.left-1 && r.right<=box.right+1 && (r.right<=icon.left || r.left>=icon.right)))
     const intact=dates.every(el=>{
       const range=document.createRange()
       range.selectNodeContents(el)
       const lines=[...range.getClientRects()].map(rect=>rect.top)
       return lines.length>0 && Math.max(...lines)-Math.min(...lines)<1
     })
     return {intact,height:box.height,centered:Math.abs(icon.top+icon.height/2-box.top-box.height/2)<1,safe,count:dates.length,overflow:button.scrollWidth-button.clientWidth}
   },scale)
   console.log('DATE_SUMMARY',lang,name,width,scale,JSON.stringify(bounds))
   if(!bounds.intact || !bounds.safe || !bounds.centered || bounds.count!==(buy?1:2) || bounds.height<44 || bounds.overflow>1)throw Error('mobile date layout')
 }
 await p.setViewportSize({width:320,height:720})
 for(const percent of [100,150,200]){
   await p.evaluate(scale=>document.documentElement.style.fontSize=scale+'%',percent)
   await checkBalance()
   await require('./check-entry.cjs').reach(p,{amount,balance,buy,percent,lang})
 }
 await p.evaluate(()=>document.documentElement.style.removeProperty('font-size'))
 await p.setViewportSize({width:1363,height:936})
 const back=p.locator('#document-back'),modal=p.locator('[role=dialog][aria-labelledby=discard-title]')
 const original=await p.inputValue(amount)
 await back.focus()
 await p.keyboard.press('Enter')
 await modal.waitFor({timeout:5000})
 await p.waitForFunction(()=>document.activeElement?.innerText?.trim()===(document.documentElement.lang==='ar'?'إلغاء':'Cancel'),null,{timeout:3500})
 if (await modal.locator('[data-discard-edits]').count()!==1) throw Error('missing discard')
 await shots(name+'-discard')
 await p.keyboard.press('Escape')
 await modal.waitFor({state:'hidden',timeout:4000})
 await p.waitForFunction(()=>document.activeElement?.id==='document-back',null,{timeout:3500})
 await back.click()
 await modal.getByRole('button',{name:lang==='ar'?'إلغاء':'Cancel',exact:true}).click()
 await modal.waitFor({state:'hidden',timeout:4000})
 if (await p.inputValue(amount)!==original || await p.locator('[data-document-row]').count()!==3) throw Error('lost draft edits')
 console.log('VERIFY',name,lang,'dismissed discard twice with rows, tender and focus restored')
 console.log('bounds',name,await p.locator('[data-document-row], [data-mobile-confirm], [data-payment-amount], #settlement-amount, #purchase-settlement-amount,.settlement-balance').evaluateAll(es=>es.map(e=>[e.tagName,Math.round(e.getBoundingClientRect().top),Math.round(e.getBoundingClientRect().bottom)])))
 const first=p.locator('[data-document-row]').first()
 await first.locator('.line-product summary').first().click()
 console.log('SHARE',lang,name,(await first.innerText()).includes(buy?'1.21':'1.16'))
 await snap(name+'-share')
 await first.locator('.line-product summary').first().click()
 for(const width of [390,768,1363]){
  await p.setViewportSize({width,height:844})
  const unit=first.locator('.line-unit select')
  if(await unit.count() && await unit.isEnabled()){
    await unit.focus()
    const steps=[]
    for(const key of ['Tab','Tab','Tab','Tab','Shift+Tab','Shift+Tab','Shift+Tab','Shift+Tab']){
     await p.keyboard.press(key);steps.push(await p.evaluate(()=>[document.activeElement.tagName,document.activeElement.closest('.line-quantity,.line-price,.line-unit')?.className?.match(/line-\w+/)?.[0]]))
    }
    console.log('KEYS',JSON.stringify({name,lang,width,steps,options:await unit.locator('option').count()}))
  }
 }
 {
   await p.setViewportSize({width:320,height:720})
   const price=p.locator('.line-price input').first()
   if(buy){
     let release,seen
     let modeRequests=0
     const delayDiscount=async route=>{
       if(!route.request().headers()["x-livewire"] && !route.request().postData()?.includes("discount_type"))return route.fallback()
       const body=route.request().postDataJSON()
       if(!body?.components?.some(c=>c.updates?.discount_type==='none'))return route.fallback()
       modeRequests++
       const result=await route.fetch()
       await check('discount-in-flight')
       await route.fulfill({response:result})
     }
     const gate=new Promise(resolve=>release=resolve),waiting=new Promise(resolve=>seen=resolve)
     const hold=async route=>{
       if(!route.request().postData()?.includes('12345.67'))return route.fallback()
       const response=await route.fetch()
       seen()
       await gate
       await route.fulfill({response})
     }
     const check=async phase=>{
       // At the high test price the entire 2.00 discount belongs to the first row.
       const counts=await p.evaluate(()=>['.line-total bdi','.line-total [data-line-discount]','[data-document-total]','[data-mobile-total] bdi'].map(q=>{
         const elements=[...document.querySelectorAll(q)]
         return [elements.length,elements.filter(el=>getComputedStyle(el).visibility!=='hidden').length]
       }))
       const discounts=['discount-in-flight','failed'].includes(phase)?3:1
       console.log('PREVIEW',lang,phase,'counts and visible',JSON.stringify(counts))
       const hidden=counts.every(([total,visible],i)=>total===[3,discounts,1,1][i]&&visible===0)
       console.log('PREVIEW',lang,phase,hidden)
       const balanceHidden=await p.locator(balance).evaluate(el=>getComputedStyle(el).visibility==='hidden')
       if(!balanceHidden)throw Error('stale purchase balance visible '+phase)
       if(!hidden)throw Error('stale amounts visible '+phase)
     }
     await p.route('**/*',delayDiscount)
     await p.selectOption('#purchase-discount-type','none')
     await p.waitForFunction(()=>document.querySelector('[data-document-total]')?.textContent.includes('127.30')&&!document.querySelector('.line-total [data-line-discount]'))
     await p.unroute('**/*',delayDiscount)
     if(modeRequests!==1)throw Error('discount update count '+modeRequests)
     await p.selectOption('#purchase-discount-type','fixed')
     await enter('#purchase-discount-value',quotation.discount)
     await p.locator('[data-document-total]').filter({hasText:quotation.total}).first().waitFor()
     const retry=p.locator('[data-retry-purchase-preview]')
     let attempts=0,clicked=false,unsafeRetry=false
     const failOnce=async route=>{
       const req=route.request()
       if(!req.postData()?.includes('12345.66')&&!req.headers()['x-livewire'])return route.fallback()
       const components=req.postDataJSON()?.components??[]
       if(components.some(c=>c.calls?.some(call=>!['$refresh','$commit','recalculate'].includes(call.method))))
         {unsafeRetry=true;return route.abort('failed')}
       if(!req.postData()?.includes('12345.66'))return route.fallback()
       attempts++
       if(!clicked||attempts!==2)return route.abort('failed')
       return route.continue()
     }
     await p.route('**/*',failOnce)
     try{
       await price.fill('12345.66')
       await price.press('Tab')
       await retry.waitFor({state:'visible',timeout:12000})
       await check('failed')
       if(await price.inputValue()!=='12345.66'||await retry.evaluate(el=>el.type)!=='button')throw Error('unsafe retry or lost price')
       clicked=true
       await retry.click()
       await checkBalance('49,331.14')
       await retry.waitFor({state:'hidden'})
       if(unsafeRetry||attempts!==2||(await first.locator('.line-total bdi').innerText()).trim()!=='49,380.64')throw Error('incorrect retry result')
       console.log('PREVIEW',lang,'manual retry restored net and balance')
     }finally{await p.unroute('**/*',failOnce)}
     await p.route('**/*',hold)
     try{
       await price.fill('12345.67')
       await check('debounce')
       await price.press('Tab')
       await Promise.race([waiting,p.waitForTimeout(12000).then(()=>{throw Error('no price response')})])
       await check('in-flight')
     }finally{release()}
     await p.waitForFunction(()=>{const el=document.querySelector('[data-mobile-total] bdi');return el?.textContent.includes('49,431.18')&&getComputedStyle(el).visibility==='visible'})
     await p.unroute('**/*',hold)
     await checkBalance('49,331.18')
     if((await first.locator('.line-total bdi').innerText()).trim()!=='49,380.68'||(await first.locator('[data-line-discount] > [dir=ltr]').evaluate(el=>el.firstChild.textContent.trim()))!=='−2.00')throw Error('incorrect refreshed net or deduction')
     console.log('PREVIEW',lang,'refreshed',await first.locator('.line-total').innerText())
     const stepper=first.locator('[data-touch-stepper]')
     const qty=stepper.locator('input')
     const startQty=await qty.inputValue()
     const latch=()=>{let open;const wait=new Promise(resolve=>open=resolve);return {open,wait}}
     const batches=[0,1].map(()=>({seen:latch(),release:latch()}))
     const directions=[]
     const holdSteps=async route=>{
       if(!route.request().postData()?.includes('batchStepQuantity'))return route.fallback()
       const call=route.request().postDataJSON().components.flatMap(c=>c.calls).find(c=>c.method==='batchStepQuantity')
       const batch=batches[directions.length]
       directions.push(...call.params[3])
       if(batch){batch.seen.open();await batch.release.wait}
       await route.continue()
     }
     const pendingBatch=async index=>Promise.race([batches[index].seen.wait,p.waitForTimeout(8000).then(()=>{throw Error('missing step batch '+index)})])
     const tapStep=async sign=>{
       const before=await qty.inputValue()
       await stepper.locator('button').filter({hasText:sign}).click()
       if(await qty.inputValue()===before)throw Error('no optimistic change '+sign)
       await check('optimistic '+sign)
     }
     await p.route('**/*',holdSteps)
     try{
       await tapStep('+')
       await pendingBatch(0)
       await tapStep('+')
       await tapStep('−')
       await tapStep('−')
       batches[0].release.open()
       await pendingBatch(1)
       await check('intermediate step response')
       batches[1].release.open()
       await p.waitForFunction(()=>!document.querySelector('[data-document-row] [data-touch-stepper] input').readOnly)
       await checkBalance('49,331.18')
       if(directions.join()!=='up,up,down,down'||await qty.inputValue()!==startQty)throw Error('step reconciliation mismatch')
       for(const selector of ['[data-document-total]','[data-mobile-total] bdi']){
         await p.locator(selector).filter({hasText:'49,431.18'}).first().waitFor()
       }
       const net=first.locator('.line-total bdi')
       if(!await net.isVisible()||(await net.innerText()).trim()!=='49,380.68')throw Error('step net not restored')
       console.log('PREVIEW',lang,'reconciled repeated steps',directions)
     }finally{
       batches.forEach(batch=>batch.release.open())
       await p.unroute('**/*',holdSteps)
     }
   }else{await price.fill('12345.67');await price.press('Tab');await delay()}
   for(const percent of [100,150,200]){
     await p.evaluate(percent=>document.documentElement.style.fontSize=percent+'%',percent)
     await p.locator('.line-total').first().evaluate(el=>el.scrollIntoView({block:'center'}))
     const geometry=await p.locator('.line-total bdi,[data-mobile-total] bdi').evaluateAll(items=>items.filter(el=>el.getBoundingClientRect().width).map(el=>{
       const range=document.createRange();range.selectNodeContents(el)
       const rect=range.getBoundingClientRect(),parent=el.closest('output')||el
       return {text:el.textContent.trim(),lines:range.getClientRects().length,clipped:rect.width>parent.clientWidth+1}
     }))
     console.log('currency',name,lang,percent,JSON.stringify(geometry))
     console.log('quantity',lang,percent,await p.locator('.line-quantity input').evaluateAll(els=>els.map(el=>[el.getBoundingClientRect().width,el.getBoundingClientRect().height])))
     await snap(name+'-quantity-'+percent)
     if(percent===200){
       await price.focus()
       await p.keyboard.press('Shift+Tab')
       await p.keyboard.press('Tab')
       await p.waitForTimeout(250)
       const focused=await price.evaluate(el=>{
         const r=el.getBoundingClientRect()
         return document.activeElement===el&&r.top>=document.querySelector('.app-topbar').getBoundingClientRect().bottom&&r.bottom<=innerHeight&&document.elementFromPoint(r.x+r.width/2,r.y+r.height/2)===el
       })
       console.log('KEYBOARD-PRICE',name,lang,focused)
       if(!focused)throw Error('price focus obscured')
       await price.blur()
       const reach=await first.locator('.line-net').evaluate(async el=>{
         await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))
         const header=document.querySelector('.app-topbar').getBoundingClientRect().bottom
         const bar=document.querySelector('[data-mobile-actions]')
         const bottom=getComputedStyle(bar).position==='fixed'?bar.getBoundingClientRect().top:innerHeight
         window.scrollBy({top:el.getBoundingClientRect().top-header-8,behavior:'instant'})
         await new Promise(r=>requestAnimationFrame(r))
         const box=el.getBoundingClientRect()
         return {top:box.top,bottom:box.bottom,header,limit:bottom,visible:box.top>=header&&box.bottom<=bottom&&[box.top+2,box.bottom-2].every(y=>el.contains(document.elementFromPoint(box.x+box.width/2,y)))}
       })
       console.log('NET-REACH',lang,name,JSON.stringify(reach))
       if(!reach.visible)throw Error('net cannot be reached at 200%')
       await snap(name+'-net-200')
       await p.locator('[data-mobile-total] bdi').first().evaluate(el=>el.scrollIntoView({block:'center'}))
       await p.waitForTimeout(150)
       console.log('summary-visible',name,lang,JSON.stringify(await p.locator('[data-mobile-total] bdi').first().evaluate(el=>{
         const box=el.getBoundingClientRect()
         const range=document.createRange();range.selectNodeContents(el)
         return {value:el.textContent.trim(),width:el.clientWidth,textWidth:el.scrollWidth,
           wrapped:range.getClientRects().length>1,visible:box.top>=0&&box.bottom<=innerHeight&&box.left>=-1&&box.right<=innerWidth+1,
           unobscured:document.elementFromPoint(box.left+box.width/2,box.top+box.height/2)===el}
       })))
       await snap(name+'-total-200')
     }
   }
   // Keep the original amount and price captures independent of this traversal.
   const quantity=first.locator('.line-quantity input')
   for(const field of [quantity,price]){
     const label=first.locator('label[for="'+await field.getAttribute('id')+'"]')
     await label.click()
     if(!await field.evaluate(el=>document.activeElement===el))throw Error('label did not focus its field')
   }
   const visibleQuantity=()=>{
     const el=document.querySelector('[data-document-row] .line-quantity input')
     if(!el||document.activeElement!==el||!el.matches(':focus-visible'))return false
     const style=getComputedStyle(el)
     if(style.backgroundColor!=='rgb(21, 63, 112)'||style.color!=='rgb(255, 255, 255)')return false
     const r=el.getBoundingClientRect()
     const top=document.querySelector('.app-topbar').getBoundingClientRect().bottom
     const bars=[...document.querySelectorAll('[data-mobile-actions],.mobile-bottom-nav')]
       .filter(b=>b.getClientRects().length&&['fixed','sticky'].includes(getComputedStyle(b).position))
     const bottom=Math.min(innerHeight,...bars.map(b=>b.getBoundingClientRect().top))
     if(r.width<44||r.height<44||r.left<0||r.right>innerWidth||r.top<top||r.bottom>bottom)return false
     // Check both edges and the center while staying inside rounded corners.
     return [[.5,.05],[.5,.95],[.05,.5],[.95,.5],[.5,.5],[.2,.2],[.8,.2],[.2,.8],[.8,.8]]
       .every(([x,y])=>document.elementFromPoint(r.left+x*r.width,r.top+y*r.height)===el)
   }
   for(const percent of [100,150,200]){
     await p.evaluate(scale=>document.documentElement.style.fontSize=scale+'%',percent)
     await price.focus()
     for(let n=0;n<3;n++){
       await p.keyboard.press('Shift+Tab')
       if(await quantity.evaluate(el=>document.activeElement===el))break
     }
     await p.waitForFunction(visibleQuantity,null,{timeout:3000})
     const scene=name+'-quantity-focus-'+percent
     await snap(scene,visibleQuantity)
     if(!await p.evaluate(visibleQuantity))throw Error('quantity moved during capture '+scene)
     await quantity.blur()
   }
   await p.evaluate(()=>document.documentElement.style.removeProperty('font-size'))
   await price.fill(quotation.items[0].unit);await price.press('Tab');await delay()
   await p.setViewportSize({width:1363,height:936})
 }
 await p.locator(amount).focus()
 await shots(name+'-focus')
 await p.evaluate(()=>document.activeElement.blur())

 if(!buy){
   await p.check('#settlement-mode-full');await delay()
   await enter('#settlement-amount','200.00');await delay()
   await p.check('[name=cash-excess][value=credit]');await delay()
   await p.locator('[data-mobile-confirm]').click()
   await p.locator('#sales-command-preview-panel').waitFor({timeout:18000})
   await shots('sale-review')
   if(!(await p.locator('#sales-command-preview-panel').innerText()).includes(lang==='ar'?'حصة الصنف من الخصم':'Discount share'))throw Error('unexpected allocation label in preview')
   console.log('REVIEW',lang,await p.locator('#sales-command-preview-panel').evaluate(el=>['1.16','98.84','170.00'].map(x=>el.innerText.includes(x))))
   await p.locator('#sales-command-preview-panel button[wire\\:click=cancelPreview]').click()
   await delay()
   await p.check('#settlement-mode-partial');await delay()
   await enter('#settlement-amount','100.00');await delay()
   await back.click()
   await modal.waitFor({timeout:5000})
   const savedHref=await modal.locator('[data-discard-edits]').getAttribute('href')
   const savedImpact=await modal.locator('#discard-impact').innerText()
   if(!savedImpact.includes(lang==='ar'?'المسودة المحفوظة':'saved draft') || !/\/invoices\/[a-zA-Z0-9-]{12,}$/.test(savedHref) || savedHref!==await back.getAttribute('href')) throw Error('stale saved draft exit')
   await p.keyboard.press('Escape')
   await modal.waitFor({state:'hidden',timeout:4000})
   await p.waitForFunction(()=>document.activeElement?.id==='document-back',null,{timeout:3500})
   console.log('VERIFY',name,lang,'saved draft and return destination retained after preview')
 }
 await p.locator('[data-document-total]').filter({hasText:quotation.total}).first().waitFor()
 await checkBalance()
 if(process.env.GROUP==='partial'){
   // Supplement only. save(true) prepares the draft review on both forms.
   // Only the original timed workflow below may confirm it.
   const reviewDir=out+'-partial-review-final'
   fs.mkdirSync(reviewDir,{recursive:true})
   const form=p.locator('[data-entry-form]')
   const originalURL=p.url()
   await form.evaluate(el=>window.Livewire.find(el.getAttribute('wire:id')).save(true))
   const settlement=p.locator('section[aria-labelledby="'+hook+'settlement-review-heading"]')
   await settlement.waitFor()
   const lines=buy?first.locator('.line-net'):p.locator('#sales-command-preview-panel h3').filter({hasText:lang==='ar'?'بنود الفاتورة':'Invoice Lines'}).locator('..')
   await lines.waitFor()
   for(const width of [320,390])for(const height of [568,720])for(const scale of [100,200]){
     await p.setViewportSize({width,height})
     await p.evaluate(n=>document.documentElement.style.fontSize=n+'%',scale)
     for(const [part,region] of [['settlement',settlement],['lines',lines]]){
       const key=reviewDir+'/'+name+'-'+lang+'-'+width+'x'+height+'-'+scale+'-'+part
       const result=await region.evaluate(async (root,{part,buy,lang,remaining})=>{
         await document.fonts.ready
         root.scrollIntoView({block:'start',behavior:'instant'})
         window.scrollBy(0,-(document.querySelector('.app-topbar').getBoundingClientRect().bottom+8))
         await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))
         const errors=[]
         if(document.documentElement.scrollWidth>document.documentElement.clientWidth)errors.push('document overflow')
         const text=root.innerText.replace(/\s+/g,' ')
         const expected=part==='settlement'?['100.00',remaining]:buy?['75.59','1.21']:['25.00','12.00','18.00','1.16','98.84',lang==='ar'?'بعد الخصم':'After discount',lang==='ar'?'حصة الصنف من الخصم':'Discount share']
         for(const value of expected)if(!text.includes(value))errors.push('missing '+value)
         const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT)
         const range=document.createRange()
         for(let node;node=walker.nextNode();){
           const el=node.parentElement
           if(!node.data.trim()||!el.getClientRects().length||el.closest('.sr-only,script,style')||el.closest('thead')?.offsetWidth===1)continue
           for(const match of node.data.matchAll(/\d+\.\d{2}|\p{L}+/gu)){
             range.setStart(node,match.index)
             range.setEnd(node,match.index+match[0].length)
             const rects=[...range.getClientRects()]
             if((/^\d/.test(match[0])||el.matches('.review-caption'))&&new Set(rects.map(r=>Math.round(r.top))).size>1)errors.push('split '+match[0])
             for(const r of rects){
               if(r.left< -1||r.right>innerWidth+1||!r.width||!r.height||getComputedStyle(el).visibility!=='visible')errors.push('unreadable '+match[0])
               for(let a=el;a&&a!==document.body;a=a.parentElement){
                 const box=a.getBoundingClientRect(),css=getComputedStyle(a)
                 if(css.overflowX!=='visible'&&(r.left<box.left-1||r.right>box.right+1))errors.push('clipped '+match[0])
               }
             }
           }
         }
         return {height:root.getBoundingClientRect().height,text,errors:[...new Set(errors)]}
       },{part,buy,lang,remaining:quotation.remaining})
       // Require every line of visible text to be reachable between fixed bars, including double text.
       const pending=new Set()
       result.windows=[]
       let count=0
       for(let pass=0;pass<80;pass++){
         const sample=await region.evaluate(async(root,position)=>{
           const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT), parts=[]
           const header=document.querySelector('.app-topbar')
           const bounds=()=>{
             const bars=[...document.querySelectorAll('[data-mobile-actions],.mobile-bottom-nav')].filter(el=>el.getClientRects().length&&getComputedStyle(el).position==='fixed')
             return [Math.max(0,header.getBoundingClientRect().bottom),Math.min(innerHeight,...bars.map(el=>el.getBoundingClientRect().top))]
           }
           for(let node;node=walker.nextNode();){
             const el=node.parentElement
             if(!node.data.trim()||!el.getClientRects().length||el.closest('.sr-only,script,style')||el.closest('thead')?.offsetWidth===1)continue
             const range=document.createRange();range.selectNodeContents(node)
             for(const r of range.getClientRects())if(r.width>1&&r.height>1)parts.push({el,x:r.x+r.width/2,top:r.top+scrollY,bottom:r.bottom+scrollY})
           }
           if(!parts.length||!parts[position])throw Error('no text for scroll proof')
           window.scrollTo({top:parts[position].top-bounds()[0]-10,behavior:'instant'})
           await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))
           const [a,b]=bounds(),seen=[]
           parts.forEach(({el,x,top,bottom},i)=>{
             const y=(top+bottom)/2-scrollY
             if(top-scrollY>=a-1&&bottom-scrollY<=b+1&&el.contains(document.elementFromPoint(x,y)))seen.push(i)
           })
           return {count:parts.length,seen,top:a,bottom:b,y:scrollY}
         },pending.size?pending.values().next().value:0)
         if(!pass){count=sample.count;for(let i=0;i<count;i++)pending.add(i)}
         const before=pending.size
         for(const i of sample.seen)pending.delete(i)
         result.windows.push(sample)
         await p.screenshot({path:key+'-window-'+pass+'.png',animations:'disabled',caret:'hide'})
         if(!pending.size||pending.size===before||sample.count!==count)break
       }
       result.unreachable=[...pending]
       if(pending.size)result.errors.push('unreachable text rectangles '+[...pending].join(','))
       fs.writeFileSync(key+'.json',JSON.stringify(result))
       if(result.errors.length||p.url()!==originalURL)throw Error(key+' '+JSON.stringify(result.errors))
     }
   }
   await p.evaluate(()=>document.documentElement.style.removeProperty('font-size'))
   await p.setViewportSize({width:1363,height:936})
   await form.evaluate(el=>window.Livewire.find(el.getAttribute('wire:id')).cancelPreview())
   await settlement.waitFor({state:'hidden'})
   await checkBalance()
 }
 const started=performance.now()
 await p.locator('[data-mobile-confirm]').click()
 await p.waitForURL(u=>u.origin===url && new RegExp('^/'+(buy?'purchases':'invoices')+'/[a-zA-Z0-9-]{12,}$').test(u.pathname),{timeout:21000})
 const painted=async()=>p.evaluate(async()=>{
   await document.fonts.ready
   await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))
 })
 await painted()
 const postedMs=performance.now()-started
 await p.reload()
 await painted()
 const reloadMs=performance.now()-started
 const values=[quotation.remaining,quotation.total,quotation.paid,buy?'75.59':'98.84',buy?'1.21':'1.16']
 const amounts = text=>text.match(/(?<![\d.])\d+[.]\d{2}(?!\d)/g)||[]
 const posted=amounts(await p.locator('body').innerText())
 console.log('POSTED',lang,name,values,values.map(v=>posted.includes(v)))
 if(!values.every(v=>posted.includes(v))) throw Error('posted amount missing')
 await shots(name+'-posted')
 const documentKey=new URL(p.url()).pathname.split('/').pop()
 const persisted=JSON.parse(require('node:child_process').execFileSync('bash',['document-proof',name,documentKey],{encoding:'utf8'}))
 fs.writeFileSync(out+'/posting-'+lang+'-'+name+'.json',JSON.stringify(persisted,null,2))
 console.log('PERSISTED',lang,name,JSON.stringify(persisted))
 fs.writeFileSync(out+'/confirm-'+lang+'-'+name+'.json',JSON.stringify({
   lang,name,viewport:p.viewportSize(),postedMs,reloadMs,
   scope:'Single synthetic confirmation through document load and two frames, then cumulative through reload. Separate persistence check.'
 },null,2))
 const doc=url+'/pdf/'+(buy?'purchase':'invoice')+'/'+new URL(p.url()).pathname.split('/').pop()+'?locale='+lang+'&format='
 const pdf=await p.context().request.get(doc+'pdf')
 const bytes=await pdf.body()
 console.log('PDF',lang,name,pdf.status(),bytes.length,bytes.slice(0,4).toString()==='%PDF')
 if(bytes.slice(0,4).toString()==='%PDF')fs.writeFileSync(out+'/'+name+'-'+lang+'.pdf',bytes)
 await p.emulateMedia({media:'print'})
 await p.goto(doc+'print')
 await p.evaluate(()=>document.fonts.ready)
 const text=await p.locator('body').innerText()
 if(!text.replace(/\s+/g,' ').includes(lang==='ar'?'حصة الصنف من الخصم':'Discount share'))throw Error('unexpected allocation label in print')
 const printAmounts=amounts(text)
 const printed={afterDiscount:text.includes(lang==='ar'?'بعد الخصم':'After discount'),
   subtotal:printAmounts.includes(buy?'127.30':'172.00'),discount:printAmounts.includes('2.00'),total:printAmounts.includes(quotation.total),
   line:printAmounts.includes(values[3]),share:printAmounts.includes(values[4])}
 console.log('PRINT',lang,name,JSON.stringify({printed,paidPresent:printAmounts.includes(quotation.paid),duePresent:printAmounts.includes(quotation.remaining)}))
 if(!Object.values(printed).every(Boolean))throw Error('discounted print column or amount missing')
 await p.screenshot({path:out+'/'+name+'-print-'+lang+'.png',fullPage:true})
 await p.pdf({path:out+'/'+name+'-print-'+lang+'.pdf',format:'A4',printBackground:false})
 await p.emulateMedia({media:'screen'})
 }catch(err){
 await snap(name+'-error')
 console.log('diagnostic',name,err.message.slice(0,300),await p.locator('[aria-invalid=true]:visible').evaluateAll(x=>x.map(el=>el.id)))
 fs.writeFileSync(out+'/'+name+'-'+lang+'-diagnostic.txt',await p.locator('body').innerText())
 process.exitCode=1
 }
}
for(const kind of ['sale','purchase'])for(const scale of [100,150,200]){
 const base=out+'/'+kind+'-quantity-focus-'+scale+'__'+lang+'__320x720'
 if(!fs.statSync(base+'.png').size||!JSON.parse(fs.readFileSync(base+'.json','utf8')).fields.some(f=>f.focus))
   throw Error('missing keyboard evidence '+base)
}
await p.close()}
}finally{await b.close()}})()

const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(!/^http:\/\/127\.0\.0\.1:8088$/.test(url))throw Error("isolated endpoint required")
if(url !== 'http://127.0.0.1:8088')throw Error('Use a disposable ReleaseUi session on loopback');
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of (process.argv[3]?[process.argv[3]]:['ar','en'])){
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(24000)
async function snap(name){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
if(name==="sale"||name==="purchase"){
 console.log('GEOMETRY',JSON.stringify(await p.evaluate(key=>{
 const areas=['[data-document-row]','.line-unit select','.line-quantity input','.line-price input','.line-total bdi','#settlement-amount,#purchase-settlement-amount','.settlement-balance','[data-mobile-confirm]']
 const result={key}
 for(const a of areas)result[a]=[...document.querySelectorAll(a)].filter(x=>x.getClientRects().length).map(x=>{let r=x.getBoundingClientRect(),c=x.closest('.trade-summary-body')?.getBoundingClientRect();return {top:Math.round(r.top),bottom:Math.round(r.bottom),w:Math.round(r.width),fullyVisible:r.y>=0&&r.bottom<=innerHeight&&(!c||r.bottom<=c.bottom+1&&r.top>=c.top-1),overflow:x.scrollWidth>x.clientWidth+1}})
 return result},key)))
 const action=await p.locator("[data-mobile-actions]").evaluate(e=>{let t=e.querySelector("[data-mobile-total] bdi")
 return [getComputedStyle(e).position,getComputedStyle(e).backgroundColor,t&&getComputedStyle(t).color,t&&t.getBoundingClientRect().width,e.querySelector("button").getBoundingClientRect().height]})
 console.log("action",key,JSON.stringify(action))
}
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const delay=()=>p.waitForTimeout(1100)
async function shots(name){
 let widths=require('./checks/scenes.json').viewports
 if(['sale','purchase'].includes(name))widths=[...widths,...[719,720,721,855,856,857,1089,1090,1091,1249,1250,1251].map(w=>[w,900])]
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

 await p.goto(url+'/invoices/create')
 async function checkWarehouse(phase){
   const match=await p.evaluate(()=>{
     const w=document.getElementById('invoice-warehouse-id')
     return !!w.value && w.selectedOptions[0].textContent.trim()===document.querySelector('.trade-defaults-toggle bdi').textContent.trim()
   })
   capture('location-'+phase,match)
   if (!match) throw Error('warehouse mismatch')
 }
 const capture=(kind,status)=>console.log('DRAFT',lang,kind,status)
 await checkWarehouse('initial')
 await choose('invoice-customer-id','الندى','draft-party')
 await choose('invoice-product-search','ST-301','draft-item')
 const price=p.locator('.line-price input').first()
 await enter('.line-price input','25.00')
 await delay()
 await p.click('#invoice-product-search')
 p.once('dialog',async d=>{capture('exit',d.type());await d.dismiss()})
 await p.reload({timeout:5000}).catch(()=>{})
 await delay()
 capture('retained',await price.inputValue())
 await p.locator('[data-mobile-actions] button:not([data-mobile-confirm])').first().click()
 await p.waitForURL(u=>/^\/invoices\/[a-zA-Z0-9-]{12,}$/.test(u.pathname),{timeout:13000})
 await snap('saved-draft')
 const detail=p.url()
 await p.locator('a[href$="/edit"]').first().click()
 await price.waitFor({timeout:10000})
 capture('resumed',await price.inputValue())
 await snap('resumed-draft')
 await checkWarehouse('resumed')
 await p.goto(detail)
 const remove=p.locator('button[wire\\:click=deleteDraft]')
 await remove.locator('xpath=ancestor::details[1]/summary').click()
 await remove.focus()
 await shots('discard-trigger')
 if(!await remove.isVisible())await remove.locator('xpath=ancestor::details[1]/summary').click()
 p.once('dialog',async d=>{capture('cancel',d.type());await d.dismiss()})
 await remove.click()
 await delay()
 capture('cancelled',await remove.isVisible())
 p.once('dialog',async d=>{capture('confirm',d.type());await d.accept()})
 await remove.click()
 await delay()
 capture('returned',new URL(p.url()).pathname==='/invoices')
 const res=await p.context().request.get(detail)
 capture('discarded-status',res.status())
 await p.close()
}
}finally{await b.close()}})()
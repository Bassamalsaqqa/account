const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(url !== 'http://127.0.0.1:8088')throw Error('Use a disposable ReleaseUi session on loopback');
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of ['ar','en']){
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(45000)
async function snap(name){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const delay=()=>p.waitForTimeout(700)
async function shots(name){for(const [width,height] of [[1363,936],[390,844]]){await p.setViewportSize({width,height});await p.waitForTimeout(150);await snap(name)}await p.setViewportSize({width:1363,height:936})}
await p.goto(url+'/invoices');await p.waitForSelector('#invoices-search')
const s=p.locator('#invoices-search');await s.fill('INV');await delay();console.log(lang,'filter retains focus',await s.evaluate(e=>e===document.activeElement))
const link=p.locator('a[data-row-link]').first();const mark=await link.getAttribute('id')
await link.click();await p.waitForURL('**/invoices/*');await delay()
await p.goBack();await delay();console.log(lang,'back',await s.inputValue(),await p.evaluate(id=>document.activeElement.id===id,mark));await shots('list-back')
await p.goto(url+'/invoices');const source=p.locator('[id^=collect-trade-]:visible').first()
const sourceId=await source.getAttribute('id')
await source.click()
const field=p.locator('[role=dialog]:visible [data-payment-amount]').first();await field.waitFor();const initial=await field.inputValue();await field.fill('0');await field.press('Tab');await delay()
await p.locator('[role=dialog]:visible button[type=submit]').first().click({timeout:5000}).catch(()=>{})
await delay();console.log(lang,'invalid-focus',await field.evaluate(e=>e===document.activeElement));console.log(lang,'invalid',await field.getAttribute('aria-invalid'),await p.locator('[role=dialog]:visible [role=alert]:visible').count())
if(await field.getAttribute('aria-invalid')==='true'){for(const [width,height] of require('./checks/scenes.json').viewports){await p.setViewportSize({width,height});await p.waitForTimeout(150);await snap('payment-invalid')}}
await p.setViewportSize({width:390,height:844})
const invalid=await field.getAttribute('aria-invalid')==='true'
const linked=await field.evaluate(el=>!!document.getElementById(el.getAttribute('aria-describedby'))?.innerText.trim())
await field.fill(initial);await field.press('Tab');await delay()
const recovery={invalid,linked,corrected:await field.inputValue()===initial,cleared:await field.getAttribute('aria-invalid')!=='true',alerts:await p.locator('[role=dialog]:visible [role=alert]:visible').count()}
await snap('payment-corrected')
await field.focus();await p.keyboard.press('Escape');await delay()
recovery.dismissed=await p.locator('[role=dialog]:visible').count()===0
recovery.focus=await p.evaluate(id=>document.activeElement.id===id,sourceId)
console.log('payment-recovery',lang,JSON.stringify(recovery))
await snap('payment-dismissed')
for(const route of ['payments','vendor-payments']){
 await p.setViewportSize({width:390,height:844})
 await p.goto(url+'/'+route+'/create')
 const submit=p.locator('form [data-mobile-actions] > button[type=submit]')
 await submit.waitFor()
 await delay()
 for(const fraction of [0,0.5,1]){
  await p.evaluate(f=>window.scrollTo({top:document.documentElement.scrollHeight*f,behavior:'instant'}),fraction)
  await p.waitForTimeout(180)
  if(!await submit.evaluate(el=>{
    const r=el.getBoundingClientRect()
    return getComputedStyle(el.parentElement).position==='sticky' && r.top>=0 && r.bottom<=innerHeight &&
      [r.left+4,r.right-4].every(x=>[r.top+4,r.bottom-4].every(y=>el.contains(document.elementFromPoint(x,y))))
  })) throw Error('unexpected payment geometry '+lang+' '+route+' '+fraction)
  await snap(route+'-position-'+fraction*100)
 }
}
await p.close()}
}finally{await b.close()}})()

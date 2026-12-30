const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(url !== 'http://127.0.0.1:8088')throw Error('Use a disposable ReleaseUi session on loopback');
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

await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const delay=()=>p.waitForTimeout(700)

const toggle = p.locator("header [aria-controls=app-sidebar]")
const trigger = p.locator('.app-quick-add-trigger')
const checks=[]
for (const [width,height] of require('./checks/scenes.json').viewports){
 if(width>720)continue
 await p.setViewportSize({width,height})
 await p.waitForFunction(()=>document.getElementById('app-sidebar').inert)
 await toggle.click()
 await p.waitForFunction(()=>!document.getElementById('app-sidebar').inert&&document.querySelector('header [aria-controls=app-sidebar]').getAttribute('aria-expanded')==='true')
 await delay()
 await snap('drawer')
 await p.keyboard.press('Escape')
 await p.waitForFunction(()=>document.getElementById('app-sidebar').inert)
 await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))))
 checks.push({width,focus:await toggle.evaluate(n=>document.activeElement===n),closed:true})
}
const bottom=p.locator('.mobile-bottom-nav [aria-controls=app-sidebar]')
await p.setViewportSize({width:390,height:844})
await bottom.click()
await p.waitForFunction(()=>!document.getElementById('app-sidebar').inert)
await delay()
const scrim=await p.evaluate(()=>{
 const cover=document.querySelector('[class*="ij-scrim"][class*="inset-0"]')
 const nav=document.querySelector('.mobile-bottom-nav')
 return {cover:Number(getComputedStyle(cover).zIndex),nav:Number(getComputedStyle(nav).zIndex)}
})
await p.setViewportSize({width:1024,height:768})
await bottom.waitFor({state:'hidden'})
await delay()
await p.keyboard.press('Escape')
await p.waitForFunction(()=>document.activeElement===document.querySelector('header [aria-controls=app-sidebar]'))
const fallback=await toggle.evaluate(el=>el.getAttribute('aria-expanded')==='false'&&el.getClientRects().length>0)
if(!fallback||scrim.cover<=scrim.nav)throw Error('Drawer stacking or focus lost across resize')
const state=()=>p.evaluate(()=>({
 open:document.querySelector('.app-quick-add').open,
 role:document.querySelector('.app-quick-actions').getAttribute('role'),
 focus:document.activeElement.tagName,
 within:!!document.activeElement.closest('.app-quick-add'),
 inert:!!document.querySelector('header [aria-controls=app-sidebar]').closest('[inert]')}))
await p.setViewportSize({width:390,height:844})
await trigger.click()
await delay()
const sheet=await state()
await p.keyboard.press('Escape')
await p.waitForFunction(()=>!document.querySelector('.app-quick-add').open&&document.activeElement===document.querySelector('.app-quick-add-trigger'))
const returned=await state()
if(returned.inert)throw Error('Focus left on inert quickadd')
await trigger.click()
await delay()
await p.setViewportSize({width:1363,height:936})
await delay()
const desktop=await state()
await p.keyboard.press('Escape')
await delay()
const escaped=await state()
await p.setViewportSize({width:390,height:844})
await delay()
const restored=await state()
const result={lang,commit:process.env.CANDIDATE,checks,scrim,fallback,sheet,returned,desktop,escaped,restored}
fs.writeFileSync(out+'/behavior-'+lang+'.json',JSON.stringify(result,null,2))
if(!sheet.open||!sheet.within||!desktop.within||escaped.open||restored.open||restored.inert||checks.length!==4||checks.some(c=>!c.focus))process.exitCode=1
await p.close()}
}finally{await b.close()}})()

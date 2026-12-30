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
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const delay=()=>p.waitForTimeout(700)
if(new URL(p.url()).pathname!=='/dashboard')throw Error('not on home')
p.setDefaultTimeout(9500)
for(const [width,height] of [[390,844],[320,720],[1363,936]]){
 await p.setViewportSize({width,height})
 const trigger=p.locator('.app-quick-add-trigger')
 await trigger.click()
 await delay()
 const card=p.locator('.app-quick-actions')
 const info=await card.evaluate(x=>({role:x.getAttribute('role'),count:x.querySelectorAll('a').length,colors:[...x.querySelectorAll('a')].map(e=>getComputedStyle(e).color),top:x.getBoundingClientRect().top,bottom:x.getBoundingClientRect().bottom,focus:x.contains(document.activeElement)}))
 console.log('SHEET',lang,width,JSON.stringify(info))
 await snap('actions')
 await p.keyboard.press('Escape');await delay()
 console.log('RETURN',lang,width,await trigger.evaluate(x=>document.activeElement===x))
 await p.locator('.home-range').click()
 await delay()
 await snap('period');await p.keyboard.press('Escape');await delay()
 await p.keyboard.press('Control+k');await delay()
 await snap('search');await p.keyboard.press('Escape');await delay()
 await p.goto(url+'/expenses/create');await delay()
 await snap('expense-form');await p.goto(url+'/dashboard');await delay()
}
await p.close()
}
}finally{await b.close()}})()

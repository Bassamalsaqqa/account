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
await p.goto(url+'/reports')
const links=await p.locator('a[id^=return-report-]').evaluateAll(es=>es.map(e=>e.href));console.log('reports',links.length)
for(const href of new Set(links)){
const u=new URL(href);if(u.origin!==url||!/^\/reports\/[a-z0-9.-]+$/.test(u.pathname))continue
const r=await p.goto(href);const name=u.pathname.substring(9).replaceAll('.','-');if(r.status()===200&&new URL(p.url()).pathname===u.pathname){await shots('report-'+name)}else console.log('report gap',name,r.status(),new URL(p.url()).pathname)}
for(const name of ['platform','platform/audit','platform/bug-reports','platform/companies/create','missing-jade-page']){const r=await p.goto(url+'/'+name);console.log(lang,name,r.status());await shots('access-'+name.replaceAll('/','-'))}
await p.goto(url+'/invoices');await p.waitForSelector('#invoices-search')
const s=p.locator('#invoices-search');await s.fill('INV');await delay();console.log(lang,'filter retains focus',await s.evaluate(e=>e===document.activeElement))
const link=p.locator('a[data-row-link]').first();const mark=await link.getAttribute('id')
await link.click();await p.waitForURL('**/invoices/*');await delay()
await p.goBack();await delay();console.log(lang,'back',await s.inputValue(),await p.evaluate(id=>document.activeElement.id===id,mark));await shots('list-back')
await p.goto(url+'/invoices');await p.locator('[id^=collect-trade-]:visible').first().click()
const field=p.locator('[role=dialog]:visible [data-payment-amount]').first();await field.waitFor();await field.fill('0');await field.press('Tab');await delay()
await p.locator('[role=dialog]:visible button[type=submit]').first().click({timeout:5000}).catch(()=>{})
await delay();console.log(lang,'invalid',await field.getAttribute('aria-invalid'),await p.locator('[role=dialog]:visible [role=alert]').count())
if(await field.getAttribute('aria-invalid')==='true'){for(const [width,height] of require('./checks/scenes.json').viewports){await p.setViewportSize({width,height});await p.waitForTimeout(150);await snap('payment-invalid')}}
await p.close()}
}finally{await b.close()}})()

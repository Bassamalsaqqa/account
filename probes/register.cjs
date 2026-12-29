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
async function shots(name,phone=false){for(const [width,height] of require('./checks/scenes.json').viewports){if(phone&&width>720)continue;await p.setViewportSize({width,height});await p.waitForTimeout(150);await snap(name)}await p.setViewportSize({width:1363,height:936})}
for(const [name,path] of Object.entries({home:'dashboard',sales:'invoices',purchases:'purchases',customers:'customers',suppliers:'vendors',money:'money','sale-empty':'invoices/create',purchase:'purchases/create',products:'products',reports:'reports',settings:'settings',expenses:'expenses','expense-form':'expenses/create'})) {
try {
await p.setViewportSize({width:1363,height:936});const r=await p.goto(url+'/'+path);if(r.status()!=200||p.url()!=url+'/'+path)throw Error('route '+r.status())
await shots(name)
if(name==='home'){
await p.locator('.home-range').click();await delay();await shots('period');await p.keyboard.press('Escape');await delay()
await p.keyboard.press('Control+k');await delay();if(await p.locator('#global-search-dialog[open]').count())await shots('search');await p.keyboard.press('Escape')
await p.setViewportSize({width:390,height:844});await p.click('.app-quick-add-trigger');await shots('actions',true)
await p.locator('.app-quick-actions[role="group"]').waitFor()
await p.waitForFunction(()=>document.activeElement.closest('.app-quick-add'))
await p.keyboard.press('Escape')
await p.locator('.app-quick-add[open]').waitFor({state:'detached'})
await p.setViewportSize({width:390,height:844});await p.click('header [aria-controls=app-sidebar]');await delay();await shots('drawer',true);await p.keyboard.press('Escape')}
if(['sales','purchases','customers','suppliers'].includes(name)){
const link=p.locator('main a[data-row-link]').first()
let href=await link.getAttribute('href',{timeout:5000})
if(name==='sales'||name==='purchases'){
const collect=p.locator('[id^=collect-trade-]:visible').first()
if(await collect.count()){await collect.click();await p.locator('[role=dialog]:visible [data-payment-amount]').first().waitFor({timeout:7000});await shots(name==='sales'?'payment':'supplier-payment');await p.keyboard.press('Escape');await delay()}}
if(new URL(href).origin===url){const detail=await p.goto(href);if(detail.status()!==200)throw Error('detail '+detail.status());await shots(({sales:'sale-detail',purchases:'purchase-detail',customers:'customer',suppliers:'supplier'})[name])}}
if(name==='sale-empty'){
await p.locator('#invoice-create-customer').click();await p.waitForSelector('#quick-customer-phone');await shots('sale-customer')
await p.click('button[wire\\:click=saveQuickCustomer]');await delay();await shots('form-error');await p.keyboard.press('Escape');await p.locator('#quick-customer-phone').waitFor({state:'hidden',timeout:25000});await delay()
await p.fill('#invoice-product-search','ST-301');await p.locator('[role=option]:visible').first().waitFor({timeout:30000});await shots('sale-lookup')
}
}catch(err){console.log('GAP',lang,name,err.message.split('\n')[0])}}
await p.close()}
}finally{await b.close()}})()

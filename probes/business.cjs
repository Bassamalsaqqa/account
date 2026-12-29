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
async function shots(name,phone=false){for(const [width,height] of require('./checks/scenes.json').viewports){if(phone&&width>720)continue;await p.setViewportSize({width,height});await p.waitForTimeout(150);await snap(name)}await p.setViewportSize({width:1363,height:936})}
await p.goto(url+'/expenses/create');await shots('expense-form');
for (const path of 'accounting/opening-balances/trade barcode-labels brands catalogs catalogs/create categories companies/select confirm-password customers/create employees employees/create inventory inventory/adjustments/create inventory/expiry inventory/movements inventory/opening-stock/create inventory/transfers/create money money/bank money/cash money/checks money/transfers money/transfers/create payments payments/create payroll/advances/create payroll/salary-entries/create payroll/salary-payments/create products/create profile purchase-returns quotations quotations/create returns returns/create settings/ai settings/documents settings/expense-categories settings/money-accounts settings/purchases settings/sequences settings/taxes units vendor-payments vendor-payments/create vendors/create warehouses'.split(' ')){
let r=await p.goto(url+'/'+path);if(r.status()!=200||p.url()!=url+'/'+path){console.log('skip',path,r.status());continue}
for(const [width,height] of [[1363,936],[390,844],[320,720]]){await p.setViewportSize({width,height});await p.waitForTimeout(140);await snap(path.replaceAll('/','-'))}}
await p.close()}}finally{await b.close()}})()

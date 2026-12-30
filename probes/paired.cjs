const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2]
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of ['ar','en']){
const hosts={}
for (const variant of ['baseline','candidate']){
 const root=variant==='baseline'?'base/':''
 const log=fs.readFileSync(root+'serve.log','utf8'),url=log.match(/URL: (.*)/)[1]
 const expected=variant==='baseline'?8096:8088
 if(url!=='http://127.0.0.1:'+expected||fs.existsSync(root+'app/.env')||fs.existsSync(root+'app/.git'))throw Error('Disposable app only')
 const creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(45000)
async function snap(name){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
const cdp=await p.context().newCDPSession(p)
await cdp.send('Network.enable')
 hosts[variant]={p,cdp,url,snap}
}
for(const [width,height] of [[1363,936],[390,844]]){
 for(const {p} of Object.values(hosts))await p.setViewportSize({width,height})
 for(let k=-2;k<40;k++){
  const trial=k<0?-1:Math.floor(k/2)
  const variant=(k<0?k===-2:(trial%2===k%2))?'baseline':'candidate'
  const cold=trial>=0
  const {p,cdp,url,snap}=hosts[variant]
  await p.bringToFront()
  if(cold)await cdp.send('Network.clearBrowserCache')
  await cdp.send('Network.setCacheDisabled',{cacheDisabled:false})
  const r=await p.goto(url+'/invoices/create')
  if(!r.ok())throw Error('invoice '+r.status())
  await p.locator('#invoice-product-search').waitFor()
  await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
  const metrics=await p.evaluate(()=>{
   const records=[...performance.getEntriesByType('navigation'),...performance.getEntriesByType('resource')]
   return {ready:Math.round(performance.now()),locale:document.documentElement.lang,resources:records.map(e=>({name:new URL(e.name).pathname.split('/').pop(),transfer:e.transferSize,encoded:e.encodedBodySize,decoded:e.decodedBodySize,duration:Math.round(e.duration)}))}
  })
  if (!!await p.locator('.trade-defaults').count() !== (variant==='candidate')) throw Error('unexpected layout for '+variant)
  if(metrics.locale!==lang)throw Error('wrong locale')
  if(trial>=0)console.log('TRIAL',JSON.stringify({lang,width,variant,trial,cold,...metrics}))
  if(width===390&&lang==='ar'||width===1363&&lang==='en'){
    const term=trial%2?'ST-303':'ST-301'
    const start=performance.now()
    await p.fill('#invoice-product-search',term)
    await p.locator('[role=option]:visible').filter({hasText:term}).first().waitFor({timeout:10000})
    if(trial>=0)console.log('SEARCH',JSON.stringify({lang,width,variant,trial,ms:Math.round(performance.now()-start)}))
    await p.keyboard.press('Escape')
  }
  if(trial===0)await snap(variant)
  // Separate warm navigations follow the same variant's first navigation.
  if(trial>=0) {
    await p.goto(url+'/invoices/create')
    await p.locator('#invoice-product-search').waitFor()
    await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
    const warm=await p.evaluate(()=>{const e=[...performance.getEntriesByType('navigation'),...performance.getEntriesByType('resource')]
      return {ready:Math.round(performance.now()),requests:e.length,transfer:e.reduce((t,n)=>t+n.transferSize,0),encoded:e.reduce((t,n)=>t+n.encodedBodySize,0),decoded:e.reduce((t,n)=>t+n.decodedBodySize,0),cache:e.filter(x=>x.transferSize===0).length}})
    console.log('WARM',JSON.stringify({lang,width,variant,trial,...warm}))
  }
 }
}
for(const {p} of Object.values(hosts))await p.close()
}
}finally{await b.close()}})()

'use strict'
const fs=require('node:fs'),{execFileSync}=require('node:child_process')
const assert=require('node:assert/strict')
const {chromium}=require('./checks/node_modules/playwright')
const text=fs.readFileSync('serve.log','utf-8')
const url=text.match(/URL: (.*)/)[1],out=process.argv[2]
assert.equal(url,'http://127.0.0.1:8088')
assert.equal(process.env.GITHUB_ACTIONS,'true')
assert.ok(/^:\d+/.test(process.env.DISPLAY))
assert.equal(process.env.GROUP,'zoom')
const creds=require(text.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
fs.mkdirSync(out)
const data={sha:process.env.CANDIDATE,checks:[]}
function record(result){data.checks.push(result);fs.writeFileSync(out+'/results.json',JSON.stringify(data,null,2))}
const x=(...args)=>execFileSync('xdotool',args,{encoding:'utf8',timeout:6000}).trim()
let step='launch'
;(async()=>{
 const b=await chromium.launch({chromiumSandbox:true,headless:false,executablePath:process.env.CHROME_BIN,args:['--window-size=1430,1000','--disable-gpu','--force-device-scale-factor=1']})
 try{
 for(const lang of ['ar','en']){
  const p=await b.newPage({viewport:null,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
  p.setDefaultTimeout(16000)
  const l=s=>p.locator(s)
  const delay=(n=1000)=>p.waitForTimeout(n)
  step='login'
  await p.goto(url+'/login')
  await p.fill('#email',creds.email);await p.fill('#password',creds.password);await l('form:has(#email) button[type=submit]').click()
  await delay(1400);await p.goto(url+'/dashboard')
  for(const target of [lang==='ar'?'en':'ar',lang]){
   if(await l('html').getAttribute('lang')!==target){await l('form.app-locale-switch:has(input[value='+target+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+target+']')}
  }
  step='entry';await p.goto(url+'/invoices/create');await p.bringToFront()
  const entry=l('#invoice-product-search'),last=l('.line-price input').last()
  for(const [i,code] of ['ST-301','ST-302','ST-303'].entries()){
   await entry.fill(code)
   await l('[role=option]:visible').filter({hasText:code}).first().click()
   await delay()
   await last.fill(['25.00','12.00','12308.67'][i]);await last.press('Tab');await delay()
  }
  await l('.document-total [data-document-total]').filter({hasText:'12,345.67'}).first().waitFor({state:'attached'})
  const cdp=await p.context().newCDPSession(p);step='real browser zoom';await p.bringToFront()
  const id=x('search','--onlyvisible','--class','google-chrome').split('\n').pop()
  assert.match(id,/^\d+$/);x('windowfocus','--sync',id);x('key','ctrl+0');await delay(500)
  const base=await p.evaluate(()=>window.devicePixelRatio)
  for(const target of [1,1.5,2,3]){
   for(let hop=0;hop<10;hop++){
    const scale=await p.evaluate(()=>devicePixelRatio)/base
    if(scale>=target-.02)break
    x('key','ctrl+equal');await delay(280)
   }
   await delay(1400)
   step='last line'
   await last.focus()
   await p.keyboard.press('Shift+Tab')
   const previous=await p.evaluate(()=>document.activeElement.closest('[data-touch-stepper]')!==null)
   await p.keyboard.press('Tab');await delay(420)
   const metrics=await last.evaluate(el=>{
     const r=el.getBoundingClientRect(),probe=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2)
     const amounts=[...document.querySelectorAll('[data-document-total]')].filter(n=>n.getClientRects().length)
     const css=getComputedStyle(el),ctx=document.createElement('canvas').getContext('2d')
     ctx.font=css.fontWeight+' '+css.fontSize+' '+css.fontFamily
     // Chrome may report the content width on a numeric input. Start at the actual border box.
     const padding=parseFloat(css.paddingLeft)+parseFloat(css.paddingRight)
     const borders=parseFloat(css.borderLeftWidth)+parseFloat(css.borderRightWidth)
     const measured=ctx.measureText(el.value).width
     const price={text:el.value,width:Math.ceil(measured),expectedPixels:Math.floor(measured*devicePixelRatio),
       borderBox:r.width,borders,padding,clientWidth:el.clientWidth,
       available:Math.floor(r.width-padding-borders),offscreen:el.scrollWidth>el.clientWidth+1}
     return {price,width:innerWidth,height:innerHeight,scale:devicePixelRatio,lang:document.documentElement.lang,dir:document.dir,focused:document.activeElement===el,visible:probe===el,overflow:document.documentElement.scrollWidth>innerWidth+1,rows:document.querySelectorAll('[data-document-row]').length,totals:amounts.map(n=>({value:n.textContent.trim(),direction:getComputedStyle(n).direction,clipped:n.scrollWidth>n.clientWidth+1}))}
   })
   const shot=async label=>{
    const result=await cdp.send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false,fromSurface:true})
    if(label==='price'){
     // The focus selection must be visible for the entire numeral in the captured pixels.
     const {PNG}=require('./checks/node_modules/pngjs')
     const png=PNG.sync.read(Buffer.from(result.data,'base64'))
     let min=png.width,max=-1
     for(let i=0;i<png.data.length;i+=4){
       if(png.data[i]===255&&png.data[i+1]===220&&png.data[i+2]===134){
         const x=(i/4)%png.width
         min=Math.min(min,x);max=Math.max(max,x)
       }
     }
     metrics.price.selectionPixels=max-min+1
    }
    fs.writeFileSync(out+'/'+label+'-'+lang+'-'+target*100+'.png',Buffer.from(result.data,'base64'))
   }
   await shot('price')
   const confirm=l('[data-mobile-confirm]')
   await confirm.focus();await delay(400)
   const button=await confirm.evaluate(el=>{const r=el.getBoundingClientRect();return {focused:document.activeElement===el,visible:el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2)),size:[r.width,r.height]}})
   await shot('confirm')
   const pass=previous&&metrics.price.selectionPixels>=metrics.price.expectedPixels&&metrics.price.text==='12308.67'&&metrics.price.width<=metrics.price.available&&!metrics.price.offscreen&&Math.abs(metrics.scale/base-target)<.02&&metrics.rows===3&&metrics.lang===lang&&metrics.focused&&metrics.visible&&!metrics.overflow&&metrics.totals.length>0&&metrics.totals.every(t=>t.value.includes('12,345.67')&&t.value.includes('ILS')&&!t.clipped&&t.direction==='ltr')&&button.focused&&button.visible
   record({lang,target,base,...metrics,button,previous,pass})
  }
  await p.close()
 }
 }finally{await b.close()}
 if(!data.checks.every(x=>x.pass))process.exitCode=1
})().catch(e=>{record({step,error:e.name,pass:false});process.exitCode=1})

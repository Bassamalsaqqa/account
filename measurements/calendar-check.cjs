const assert=require('node:assert/strict'),fs=require('node:fs')
const {PNG}=require('../tools/checks/node_modules/pngjs')
const build=process.argv[2]+'/public/build/'
const css=build+JSON.parse(fs.readFileSync(build+'manifest.json','utf8'))['resources/css/app.css'].file
const channel=x=>x<=0.04045?x/12.92:((x+0.055)/1.055)**2.4
const l=(r,g,b)=>0.2126*channel(r/255)+0.7152*channel(g/255)+0.0722*channel(b/255)
const contrast=(a,b)=>(Math.max(a,b)+0.05)/(Math.min(a,b)+0.05)
;(async()=>{
 const b=await require('../tools/browser.cjs')()
 const samples=[]
 try{
 const p=await b.newPage({viewport:{width:390,height:844},reducedMotion:'reduce'})
 for(const dir of ['ltr','rtl'])for(const more of [false,true]){
  await p.emulateMedia({contrast:more?'more':'no-preference'})
  await p.setContent('<html dir="'+dir+'"><body class="business-app"><main id="app-main"><label>Day<input type=date style="width:340px" value="2026-12-30" dir=ltr></label></main></body></html>')
  await p.addStyleTag({path:css})
  const field=p.locator('input')
  for (const mode of ['idle','invalid','focus','blur','focus-valid','disabled']){
   await field.evaluate((el,mode)=>{
    if(mode==='invalid')el.setAttribute('aria-invalid','true')
    if(mode==='focus')el.focus()
    if(mode==='blur')el.blur()
    if(mode==='focus-valid'){el.removeAttribute('aria-invalid');el.focus()}
    if(mode==='disabled')el.disabled=true
   },mode)
   const bytes=await field.screenshot({animations:'disabled'})
   const {data,width,height}=PNG.sync.read(bytes)
   const lum=(x,y)=>l(...data.subarray((y*width+x)*4,(y*width+x)*4+3))
   const base=lum(width-45,Math.floor(height/2))
   let strong=0,max=1
   for(let x=width-40;x<width-4;x++)for(let y=Math.floor(height/2)-10;y<Math.floor(height/2)+10;y++){
    const c=contrast(lum(x,y),base)
    if(c>=3)strong++
    if(c>max)max=c
   }
   const style=await field.evaluate(el=>{const s=getComputedStyle(el);return [s.colorScheme,s.backgroundColor,s.borderTopWidth,s.boxShadow]})
   if(mode==='focus'&&dir==='ltr')fs.writeFileSync('calendar-'+process.argv[3]+'-'+more+'.png',bytes)
   samples.push({dir,more,mode,max:+max.toFixed(2),strong,style})
   assert.equal(style[2],'0px');assert.equal(style[3],'none')
  }
 }
 }finally{await b.close()}
 const bad=samples.filter(x=>x.mode!=='disabled' && x.strong<12)
 fs.writeFileSync('calendar-'+process.argv[3]+'.json',JSON.stringify(samples,null,2))
 console.log(samples.length,'cases. Failures',bad.map(x=>[x.dir,x.more,x.mode,x.max,x.strong]))
 assert.equal(bad.length,0)
})()

const assert=require('node:assert/strict'),fs=require('node:fs')
const build=process.argv[2]+'/public/build/'
const css=build+JSON.parse(fs.readFileSync(build+'manifest.json','utf8'))['resources/css/app.css'].file
;(async()=>{
 const b=await require('../tools/browser.cjs')()
 const log=[]
 try{
 const p=await b.newPage({viewport:{width:320,height:740},reducedMotion:'reduce'})
 for(const dir of ['ltr','rtl']){
 const en=dir==='ltr'
 for(const links of [5,4])for(const profile of [false,true]){
 const labels=en?['Home','Sales','Scan',profile?'Profile':'Money','Menu']:['الرئيسية','المبيعات','مسح',profile?'ملفي':'الأموال','القائمة']
 if(links===4)labels.splice(1,1)
 await p.setContent('<!doctype html><html dir="'+dir+'"><body class="business-app"><a href="#app-main" class="app-skip-link">'+(en?'Skip to main content':'انتقل إلى المحتوى الرئيسي')+'</a><main id="app-main" tabindex="-1"></main><nav class="mobile-bottom-nav lg:hidden">'+labels.map((l,i)=>'<a href="#'+i+'"><svg viewBox="0 0 22 22"><circle cx="11" cy="11" r="8" stroke="currentColor" fill="none"/></svg><span>'+l+'</span></a>').join('')+'<section hidden style="position:fixed;inset:0"></section></nav></body></html>')
 await p.addStyleTag({path:css})
 for(const width of [320,390,768])for(const size of [16,20,24,32]){
  await p.setViewportSize({width,height:740})
  const data=await p.evaluate(size=>{
   document.documentElement.style.fontSize=size+'px'
   const link=document.querySelector('.app-skip-link'),nav=document.querySelector('nav'),rect=e=>e.getBoundingClientRect()
   const hidden=rect(link).bottom<=0
   link.focus(); const focused=rect(link).top>=0&&rect(link).bottom<innerHeight
   link.blur()
   const modal=nav.querySelector('section')
   modal.hidden=false;const covers=rect(modal).height===innerHeight;modal.hidden=true
   const rows=[...nav.querySelectorAll('a')].map(a=>{
     const s=a.querySelector('span'),r=rect(a),t=rect(s)
     return {x:r.x,y:r.y,w:r.width,h:r.height,label:s.innerText,lines:Math.round(t.height/parseFloat(getComputedStyle(s).lineHeight)),
      fit:r.width>=44&&r.height>=44&&t.bottom<=innerHeight&&t.top>=rect(nav).top&&r.bottom<=innerHeight&&t.left>=r.left-1&&t.right<=r.right+1}
   })
   return {hidden,focused,covers,rows}
  },size)
  log.push({width,dir,size,links,profile,...data})
  if(width===320 && size===32 && links===5)await p.screenshot({path:'nav-'+process.argv[3]+'-'+dir+'-'+profile+'.png'})
 }
 }
 }
 }finally{await b.close()}
 fs.writeFileSync('nav-'+process.argv[3]+'.json',JSON.stringify(log))
 const errs=log.filter(x=>!x.hidden||!x.focused||!x.covers||x.rows.some(r=>!r.fit||r.lines>1))
 console.log(log.length,'cases. Failures',errs.length,'skip',log.filter(x=>!x.hidden).length,'coverage',log.filter(x=>!x.covers).length,'wrapped',log.filter(x=>x.rows.some(r=>r.lines>1)).length)
 assert.equal(errs.length,0)
})()

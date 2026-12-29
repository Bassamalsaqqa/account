const fs=require('node:fs'), assert=require('node:assert/strict'), path=require('node:path')
const out=process.argv[2], origin='http://127.0.0.1:8088'
const log=fs.readFileSync('serve.log','utf8')
assert.equal(out,'gates-final')
assert.equal(log.match(/^URL: (.+)$/m)?.[1],origin)
const dir=fs.realpathSync(log.match(/^STATE_DIR: (.+)$/m)[1])
assert(dir.startsWith(fs.realpathSync(__dirname)+path.sep))
const {fixtures:f}=require(dir+'/state.json')
const creds=require(dir+'/credentials.json')
assert.match(f.links.catalog,/^\/catalog\/[A-Za-z0-9_-]+$/)
assert.match(process.env.CANDIDATE,/^[a-f0-9]{40}$/)
fs.mkdirSync(out)
const result={sha:process.env.CANDIDATE,checks:[]}
const flush=()=>fs.writeFileSync(out+'/results.json',JSON.stringify(result,null,2))
async function run() {
 const browser=await require('./browser.cjs')()
 try {
  for(const lang of ['ar','en']){
   const viewport={width:1250,height:900}
   const p=await browser.newPage({viewport,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
   p.setDefaultTimeout(8000)
   await p.route('**/*',route=>new URL(route.request().url()).origin===origin ? route.continue():route.abort())
   const $=s=>p.locator(s)
   const load=async dest=>{assert(dest.startsWith('/')&&!dest.startsWith('//'));return await p.goto(origin+dest)}
   let stage
   const test=async (id,work)=>{
    const entry={lang,id,frames:[]}
    result.checks.push(entry)
    stage='setup'
    try{await work(entry);entry.pass=true}
    catch(e){entry.pass=false;entry.stage=stage;entry.line=String(e.stack).match(/gates.cjs:(\d+)/)?.[1];entry.kind=e.name;process.exitCode=1}
    flush()
   }
   const ready=()=>p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
   const snap=async(entry,name,guest=true)=>{
    await ready()
    const text=await $('body').innerText()
    assert(![f.phrase,creds.password,...Object.values(f.links)].some(key=>text.includes(key)))
    assert(!/\/(?:share|catalog)\/[A-Za-z0-9_-]{20}/.test(text))
    assert(!/APP_KEY|DB_PASSWORD|stack trace|csrf.token/i.test(text))
    if(guest)assert(!await $('.app-topbar, .app-sidebar, [data-assistant], [data-entry-form]').count())
    const box=await p.evaluate(()=>[document.documentElement.lang,document.dir,document.documentElement.scrollWidth>innerWidth+1])
    assert.deepEqual(box,[lang,lang==='ar'?'rtl':'ltr',false])
    const {width,height}=p.viewportSize()
    const file=entry.id+'-'+name+'__'+lang+'__'+width+'x'+height+'.png'
    await p.screenshot({path:out+'/'+file,animations:'disabled',caret:'hide'})
    entry.frames.push(file)
   }
   const guestHeaders=async (res,code)=>{
    assert.equal(res.status(),code)
    const h=res.headers()
    assert.match(h['cache-control'],/no-store/)
    assert.equal(h['referrer-policy'],'no-referrer')
    assert.match(h['content-security-policy'],/frame-ancestors 'none'/)
    assert.match(h['x-robots-tag'],/noindex/)
   }
   await load('/login')
   if(await $('html').getAttribute('lang')!==lang) {
    await $('form:has(input[name=locale]) button').first().click()
    await $('html[lang='+lang+']').waitFor()
   }
   for(const key of ['expired','revoked'])await test('W120',async record=>{
     stage=key
     const route='/share/'+f.links[key]
     await guestHeaders(await load(route),404)
     assert.equal(await $('form').count(),0)
     assert(!(await $('body').innerText()).includes(f.sales_invoice.number))
     await snap(record,key)
     await guestHeaders(await load(route+'?format=json'),404)
   })
   for(const kind of ['share','catalog'])await test(kind==='share'?'W121':'W123',async record=>{
     await load('/login')
     if(await $('html').getAttribute('lang')!==lang) {
       await $('form:has(input[name=locale]) button').first().click()
       await $('html[lang='+lang+']').waitFor()
     }
     stage='protected landing'
     const route=kind==='share'?'/share/'+f.links[lang]:f.links.catalog
     await p.setViewportSize(viewport)
     await p.mouse.move(1,1)
     await guestHeaders(await load(route),200)
     const field=$('input[type=password]')
     await field.waitFor()
     const checkState=async focus=>{
      await ready()
      const style=await field.evaluate(e=>{
       const s=getComputedStyle(e)
       return {borders:['Top','Right','Bottom','Left'].map(side=>s['border'+side+'Width']),outline:s.outlineStyle,shadow:s.boxShadow,fill:s.backgroundColor,label:e.labels.length,focus:document.activeElement===e}
      })
      assert.deepEqual(style.borders,['0px','0px','0px','0px'])
      assert.equal(style.outline,'none');assert.equal(style.shadow,'none')
      assert.equal(style.label,1);assert.equal(style.focus,focus)
      assert.equal(style.fill,focus?'rgb(21, 63, 112)':'rgb(228, 237, 248)')
      return style
     }
     assert(!(await $('body').innerText()).includes(f.sales_invoice.number))
     record.rest=await checkState(false)
     await snap(record,'entry')
     await p.setViewportSize({width:320,height:720})
     await p.keyboard.press('Tab')
     record.focus=await checkState(true)
     await snap(record,'focus')
     stage='deliberate open'
     await field.fill(f.phrase)
     await Promise.all([p.waitForEvent('domcontentloaded'),$('form button[type=submit]').click()])
     if(kind==='catalog')await guestHeaders(await load(route+'?locale='+lang),200)
     assert.equal(await field.count(),0)
     const text=await $('body').innerText()
     if(kind==='share')assert(text.includes(f.sales_invoice.number))
     else {
      assert(await $('article').count()===1)
      assert.equal(await $('.amount').count(),0)
      assert(!/([0-9]+\.\d{2}) *ILS/.test(text))
     }
     stage='authorized content'
     await snap(record,'opened')
     await p.setViewportSize(viewport)
     await snap(record,'desktop')
     stage='new session remains protected'
     await p.context().clearCookies()
     await guestHeaders(await load(route),200)
     await field.waitFor()
   })
   await p.setViewportSize(viewport)
   await load('/login')
   await $('#email').fill(creds.email)
   await $('#password').fill(creds.password)
   await $('form:has(#email) button[type=submit]').click()
   await p.waitForURL(u=>u.pathname!=='/login')
   await load('/dashboard')
   if(await $('html').getAttribute('lang')!==lang){
     await $('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click())
     await $('html[lang='+lang+']').waitFor()
   }
   for(const [id,route] of Object.entries({W052:'/quotations/'+f.quoteKey+'/edit',W053:'/quotations/'+f.quoteKey,W073:'/catalogs/'+f.catalogKey,W023:'/settings/ai',W069:'/settings/documents'})){
     await test(id,async record=>{
       stage='authenticated'
       const res=await load(route)
       assert.equal(res.status(),200)
       if(id==='W023'||id==='W069')assert.equal(new URL(p.url()).pathname,'/settings')
       else assert.equal(p.url(),origin+route)
       await snap(record,'desktop',false)
       await p.setViewportSize({width:390,height:844})
       await snap(record,'phone',false)
     })
     await p.setViewportSize(viewport)
   }
   await test('W115',async record=>{
     stage='quotation output'
     const pdf=await p.request.get(origin+'/pdf/quotation/'+f.quoteKey,{maxRedirects:0})
     assert(pdf.ok());const buf=await pdf.body();assert.equal(buf.subarray(0,5).toString(),'%PDF-')
     fs.writeFileSync(out+'/W115-'+lang+'.pdf',buf)
     record.bytes=buf.length
   })
   await p.close()
  }
 }finally{await browser.close()}
}
run().catch(e=>{result.stopped=e.name;result.line=String(e.stack).match(/gates.cjs:(\d+)/)?.[1];flush();process.exitCode=1})

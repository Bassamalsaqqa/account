const fs=require('node:fs'), assert=require('node:assert/strict'), path=require('node:path'), crypto=require('node:crypto')
const out=process.argv[2], origin='http://127.0.0.1:8088'
const log=fs.readFileSync('serve.log','utf8')
assert.equal(out,'gates-final')
assert.equal(log.match(/^URL: (.+)$/m)?.[1],origin)
const dir=fs.realpathSync(log.match(/^STATE_DIR: (.+)$/m)[1])
assert(dir.startsWith(fs.realpathSync(__dirname)+path.sep))
const {fixtures:f}=require(dir+'/state.json')
const creds=require(dir+'/credentials.json')
const catalogPathRe=/^\/catalog\/[A-Za-z0-9]{40}$/
const shareTokenRe=/^[A-Za-z0-9]{40}$/
for(const key of ['ar','en','open_ar','open_en','revoked','expired'])assert.match(f.links[key],shareTokenRe)
for(const key of ['catalog','catalog_open','catalog_expired','catalog_revoked','catalog_paused'])assert.match(f.links[key],catalogPathRe)
assert(f.catalogTitles&&f.productSku)
assert.match(process.env.CANDIDATE,/^[a-f0-9]{40}$/)

// Runtime-only synthetic negative values; never written to results.json, logs, or screenshots.
const alnum='ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
const randomToken=()=>Array.from(crypto.randomBytes(40),b=>alnum[b%alnum.length]).join('')
const unknownShareToken=randomToken()
const unknownCatalogToken=randomToken()
assert(![f.links.ar,f.links.en,f.links.open_ar,f.links.open_en,f.links.revoked,f.links.expired].includes(unknownShareToken))
assert(![f.links.catalog,f.links.catalog_open,f.links.catalog_expired,f.links.catalog_revoked,f.links.catalog_paused].includes('/catalog/'+unknownCatalogToken))
const wrongCode=crypto.randomBytes(9).toString('hex')
const shortCode=crypto.randomBytes(2).toString('hex')
assert(wrongCode!==f.phrase&&wrongCode.length>=12&&wrongCode.length<=128)
assert(shortCode.length<8)

const bareLinkTokens=Object.values(f.links).map(v=>v.startsWith('/catalog/')?v.slice('/catalog/'.length):v)
const secretValues=[f.phrase,creds.password,wrongCode,unknownShareToken,unknownCatalogToken,...Object.values(f.links),...bareLinkTokens]
const allCatalogTitleStrings=Object.values(f.catalogTitles).flatMap(t=>[t.ar,t.en]).filter(Boolean)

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
   const test=async (id,work,state)=>{
    const entry={lang,id,frames:[]}
    if(state)entry.state=state
    result.checks.push(entry)
    stage=state||'setup'
    try{await work(entry);entry.pass=true}
    catch(e){entry.pass=false;entry.stage=stage;entry.line=String(e.stack).match(/gates.cjs:(\d+)/)?.[1];entry.kind=e.name;entry.probe=String(e.stack).match(/capture.cjs:(\d+)/)?.[1];process.exitCode=1}
    flush()
   }
   const ready=()=>p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
   const assertNoSecrets=text=>{
    assert(!secretValues.some(key=>key&&text.includes(key)))
    assert(!/\/(?:share|catalog)\/[A-Za-z0-9_-]{20}/.test(text))
    assert(!/APP_KEY|DB_PASSWORD|stack trace|csrf.token/i.test(text))
   }
   const assertNoCatalogLeak=text=>{
    assert(!allCatalogTitleStrings.some(t=>text.includes(t)))
    assert(!text.includes(f.productSku))
   }
   const snap=async(entry,name,guest=true)=>{
    await ready()
    const text=await $('body').innerText()
    assertNoSecrets(text)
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
    assert.match(h['cache-control']||'',/no-store/)
    assert.equal(h['referrer-policy'],'no-referrer')
    assert.match(h['content-security-policy']||'',/frame-ancestors 'none'/)
    assert.match(h['x-robots-tag']||'',/noindex/)
    assert.equal(h['x-content-type-options'],'nosniff')
   }
   const setGuestLocale=async()=>{
    await load('/login')
    if(await $('html').getAttribute('lang')!==lang) {
     await $('form:has(input[name=locale]) button').first().click()
     await $('html[lang='+lang+']').waitFor()
    }
   }
   const checkUnavailableShare=async(record,route,snapName,formats)=>{
    await p.setViewportSize(viewport)
    await guestHeaders(await load(route),404)
    assert.equal(await $('form').count(),0)
    assert.equal(await $('[role=alert]').count(),1)
    assert(!(await $('body').innerText()).includes(f.sales_invoice.number))
    await snap(record,snapName)
    record.formats={}
    for(const fmt of formats){
     const res=await p.request.get(origin+route+'?format='+fmt,{maxRedirects:0})
     await guestHeaders(res,404)
     const body=await res.text()
     assert(!body.includes(f.sales_invoice.number))
     assertNoSecrets(body)
     record.formats[fmt]=res.status()
    }
   }
   const checkUnavailableCatalog=async(record,route,snapName,formats)=>{
    await p.setViewportSize(viewport)
    await guestHeaders(await load(route),404)
    assert.equal(await $('form').count(),0)
    assert.equal(await $('[role=alert]').count(),1)
    assertNoCatalogLeak(await $('body').innerText())
    await snap(record,snapName)
    record.formats={}
    for(const fmt of formats){
     const res=await p.request.get(origin+route+'?format='+fmt,{maxRedirects:0})
     await guestHeaders(res,404)
     const body=await res.text()
     assert(!allCatalogTitleStrings.some(t=>body.includes(t)))
     assert(!body.includes(f.productSku))
     assertNoSecrets(body)
     record.formats[fmt]=res.status()
    }
   }
   const checkPreUnlockFormats=async(record,route,isShare)=>{
    record.preUnlockFormats={}
    for(const fmt of ['json','pdf','print']){
     const res=await p.request.get(origin+route+'?format='+fmt,{maxRedirects:0})
     await guestHeaders(res,200)
     assert.match(res.headers()['content-type']||'',/text\/html/i)
     const body=await res.text()
     assert(!body.startsWith('%PDF-'))
     assert(/type=["']password["']/i.test(body))
     if(isShare)assert(!body.includes(f.sales_invoice.number))
     else assertNoCatalogLeak(body)
     // Only the form action should contain the current, required path.
     const form = await p.evaluate(raw=>{
       const parsed=new DOMParser().parseFromString(raw,'text/html')
       const action=parsed.querySelector('form[method="POST" i]')?.getAttribute('action')
       return { action, total:parsed.querySelectorAll('form').length }
     },body)
     assert.equal(form.total,1)
     assert.equal(new URL(form.action, origin).href, origin+route)
     assertNoSecrets(body.replace('action="'+form.action+'"','action=""'))
     record.preUnlockFormats[fmt]=res.status()
    }
   }
   let observed
   await p.exposeFunction('reportPendingState', state=>{observed=state})
   await p.addInitScript(()=>{
    document.addEventListener('submit',event=>{
     const button=event.submitter
     const form=event.target
     if(!form.querySelector('input[type=password]')||!button)return
     setTimeout(()=>{
      const bar=getComputedStyle(button,'::after')
      const label=document.querySelector('[data-progress-label]')
      window.reportPendingState({
       inFlightObserved:true,
       buttonDisabled:button.matches(':disabled,[aria-disabled=true]'),
       formAriaBusy:form.getAttribute('aria-busy'),
       statusRendered:!!label?.innerText.trim(),
       indicator:bar.content!=='none' && parseFloat(bar.height)>0
      })
     },80)
    },true)
   })
   const submitWithPendingObservation=async(record,route,snapName,isShare)=>{
    observed=null
    let held=false
    const handler=async r=>{
     if(r.request().method()==='POST'){
      held=true
      await new Promise(resolve=>setTimeout(resolve,425))
     }
     await r.fallback()
    }
    await p.route(origin+route,handler)
    try{
     const [postRes,getRes]=await Promise.all([
      p.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===route),
      p.waitForResponse(r=>r.request().method()==='GET'&&new URL(r.url()).pathname===route),
      p.waitForEvent('domcontentloaded'),
      $('form button[type=submit]').click()
     ])
     record.pendingObserved=observed
     assert(held && observed?.indicator && observed.statusRendered && observed.buttonDisabled && observed.formAriaBusy==='true')
     assert.equal(postRes.status(),302)
     assert.match(postRes.headers()['cache-control']||'',/no-store/)
     assert.equal(postRes.headers()['referrer-policy'],'no-referrer')
     await guestHeaders(getRes,200)
     if(isShare)assert.match(getRes.headers()['content-type']||'',/text\/html/i)
    }finally{await p.unroute(origin+route,handler)}
   }

   await setGuestLocale()

   // W120 negative states: expired, revoked, unavailable (unknown 40-char), malformed
   for(const key of ['expired','revoked'])await test('W120',async record=>{
    await checkUnavailableShare(record,'/share/'+f.links[key],key,['json','pdf','print'])
   },key)
   await test('W120',async record=>{
    await checkUnavailableShare(record,'/share/'+unknownShareToken,'unavailable',['json','pdf','print'])
   },'unavailable')
   await test('W120',async record=>{
    await checkUnavailableShare(record,'/share/not-a-valid-token','malformed',[])
   },'malformed')

   // W120 allowed state: no-code deliberate view share
   await test('W120',async record=>{
    await setGuestLocale()
    await p.setViewportSize(viewport)
    const route='/share/'+f.links['open_'+lang]
    stage='allowed landing'
    await guestHeaders(await load(route),200)
    assert.equal(await $('input[type=password]').count(),0)
    assert.equal(await $('form button[type=submit]').count(),1)
    assert(!(await $('body').innerText()).includes(f.sales_invoice.number))
    await snap(record,'allowed_entry')
    stage='allowed deliberate open'
    const [postRes,getRes]=await Promise.all([
     p.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===route),
     p.waitForResponse(r=>r.request().method()==='GET'&&new URL(r.url()).pathname===route),
     p.waitForEvent('domcontentloaded'),
     $('form button[type=submit]').click(),
    ])
    assert.equal(postRes.status(),302)
    await guestHeaders(getRes,200)
    assert((await $('body').innerText()).includes(f.sales_invoice.number))
    await snap(record,'allowed_opened')
    stage='allowed new session remains gated'
    await p.context().clearCookies()
    await guestHeaders(await load(route),200)
    assert.equal(await $('form button[type=submit]').count(),1)
    assert(!(await $('body').innerText()).includes(f.sales_invoice.number))
   },'allowed')

   // W123 negative states: expired, revoked, paused, unavailable, malformed
   // The preceding share isolation test discarded the guest locale cookie.
   await setGuestLocale()
   for(const key of ['catalog_expired','catalog_revoked'])await test('W123',async record=>{
    const short=key.replace('catalog_','')
    await checkUnavailableCatalog(record,f.links[key],short,['json','pdf','print'])
   },key.replace('catalog_',''))
   await test('W123',async record=>{
    await checkUnavailableCatalog(record,f.links.catalog_paused,'paused',['json','pdf','print'])
   },'paused')
   await test('W123',async record=>{
    await checkUnavailableCatalog(record,'/catalog/'+unknownCatalogToken,'unavailable',['json','pdf','print'])
   },'unavailable')
   await test('W123',async record=>{
    await checkUnavailableCatalog(record,'/catalog/not-a-valid-token','malformed',[])
   },'malformed')

   // W123 allowed state: no-code active catalog
   await test('W123',async record=>{
    await setGuestLocale()
    await p.setViewportSize(viewport)
    const route=f.links.catalog_open
    stage='allowed catalog'
    await guestHeaders(await load(route+'?locale='+lang),200)
    assert.equal(await $('input[type=password]').count(),0)
    assert.equal(await $('article').count(),1)
    assert.equal(await $('.amount').count(),0)
    const text=await $('body').innerText()
    assert(text.includes(f.catalogTitles.open[lang]))
    assert(!/([0-9]+\.\d{2}) *ILS/.test(text))
    await snap(record,'allowed_desktop')
   },'allowed')

   // W121 (protected share) & W123 (protected catalog): landing, validation, failure, safe return, pending, correction, session isolation
   for(const kind of ['share','catalog'])await test(kind==='share'?'W121':'W123',async record=>{
    const isShare=kind==='share'
    await setGuestLocale()
    stage='protected landing'
    const route=isShare?'/share/'+f.links[lang]:f.links.catalog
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
    const landingText=await $('body').innerText()
    if(isShare)assert(!landingText.includes(f.sales_invoice.number))
    else assertNoCatalogLeak(landingText)
    record.rest=await checkState(false)
    await snap(record,'entry')
    await p.setViewportSize({width:320,height:720})
    await p.keyboard.press('Tab')
    record.focus=await checkState(true)
    await snap(record,'focus')

    stage='pre-unlock format gating'
    await checkPreUnlockFormats(record,route,isShare)

    stage='required-code validation'
    await p.setViewportSize(viewport)
    await field.fill('')
    let posts=0
    const countPost=req=>{if(req.method()==='POST'&&new URL(req.url()).pathname===route)posts++}
    p.on('request',countPost)
    try{
     await $('form button[type=submit]').click()
     await ready()
     const reqCheck=await field.evaluate(e=>({
      required:e.required,
      maxLength:e.maxLength,
      minLength:e.minLength,
      valueMissing:e.validity.valueMissing,
      checkValidity:e.checkValidity(),
      hasValidationMessage:e.validationMessage.length>0,
      matchesInvalid:e.matches(':invalid'),
      focused:document.activeElement===e,
     }))
     assert.equal(reqCheck.required,true)
     assert.equal(reqCheck.maxLength,128)
     assert.equal(reqCheck.valueMissing,true)
     assert.equal(reqCheck.checkValidity,false)
     assert.equal(reqCheck.hasValidationMessage,true)
     assert.equal(reqCheck.matchesInvalid,true)
     assert.equal(reqCheck.focused,true)
     assert.equal(await field.getAttribute('aria-invalid'),'true')
     assert.equal(await field.getAttribute('aria-describedby'),'password-error')
     assert.equal(await $('#password-error[role=alert]').isVisible(),true)
     assert.equal(/[؀-ۿ]/.test(await $('#password-error').innerText()),lang==='ar')
     assert((await $('#password-error').innerText()).length>8)
     reqCheck.localizedInlineError=true
     assert.equal(posts,0)
     reqCheck.postRequestsSent=posts
     record.requiredCheck=reqCheck
     await snap(record,'required')

     if(!isShare){
      stage='minimum-length validation'
      await field.fill(shortCode)
      assert.equal(await $('#password-error').isVisible(),false)
      assert.equal(await field.getAttribute('aria-invalid'),null)
      await $('form button[type=submit]').click()
      await ready()
      const shortCheck=await field.evaluate(e=>({
       minLength:e.minLength,
       tooShort:e.validity.tooShort,
       checkValidity:e.checkValidity(),
       hasValidationMessage:e.validationMessage.length>0,
       matchesInvalid:e.matches(':invalid'),
       focused:document.activeElement===e,
      }))
      assert.equal(shortCheck.minLength,8)
      assert.equal(shortCheck.tooShort,true)
      assert.equal(shortCheck.checkValidity,false)
      assert.equal(shortCheck.hasValidationMessage,true)
      assert.equal(shortCheck.matchesInvalid,true)
      assert.equal(shortCheck.focused,true)
     assert.equal(await field.getAttribute('aria-invalid'),'true')
     assert.equal(await field.getAttribute('aria-describedby'),'password-error')
     assert.equal(await $('#password-error[role=alert]').isVisible(),true)
     assert.equal(/[؀-ۿ]/.test(await $('#password-error').innerText()),lang==='ar')
     assert((await $('#password-error').innerText()).length>8)
     shortCheck.localizedInlineError=true
      assert.equal(posts,0)
      shortCheck.postRequestsSent=posts
      record.shortCheck=shortCheck
      await snap(record,'short')
     }
    }finally{
     p.off('request',countPost)
    }

    stage='wrong-code rejection'
    await field.fill(wrongCode)
    const [wrongRes]=await Promise.all([
     p.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname===route),
     p.waitForEvent('domcontentloaded'),
     $('form button[type=submit]').click(),
    ])
    await guestHeaders(wrongRes,404)
    assert.equal(await $('form').count(),0)
    assert.equal(await $('[role=alert]').count(),1)
    const wrongText=await $('body').innerText()
    if(isShare)assert(!wrongText.includes(f.sales_invoice.number))
    else assertNoCatalogLeak(wrongText)
    record.wrongAttempt={status:wrongRes.status(),formCount:0,alertCount:1}
    await snap(record,'wrong')

    stage='safe browser Back to entry form'
    const backResponse=await p.goBack({waitUntil:'domcontentloaded'})
    if(backResponse)await guestHeaders(backResponse,200)
    assert.equal(new URL(p.url()).pathname,route)
    await field.waitFor()
    assert.equal(await field.inputValue(),'')
    assert.equal(await $('form[aria-busy=true],button[aria-disabled=true],button:disabled').count(),0)
    await snap(record,'back')
    const returnText=await $('body').innerText()
    if(isShare)assert(!returnText.includes(f.sales_invoice.number))
    else assertNoCatalogLeak(returnText)
    record.safeReturn={navigation:'browser Back',status:backResponse?.status()??null,inputEmpty:true,enabled:true}

    stage='deliberate open with pending check'
    await field.fill(f.phrase)
    await submitWithPendingObservation(record,route,'pending',isShare)
    if(!isShare)await guestHeaders(await load(route+'?locale='+lang),200)
    assert.equal(await field.count(),0)
    const text=await $('body').innerText()
    if(isShare){
     assert(text.includes(f.sales_invoice.number))
     stage='post-unlock format checks'
     const pdfRes=await p.request.get(origin+route+'?format=pdf',{maxRedirects:0})
     await guestHeaders(pdfRes,200)
     assert.match(pdfRes.headers()['content-type']||'',/application\/pdf/i)
     const buf=await pdfRes.body()
     assert.equal(buf.subarray(0,5).toString(),'%PDF-')
     record.postUnlockPdfBytes=buf.length
     const bogusRes=await p.request.get(origin+route+'?format=unsupported',{maxRedirects:0})
     await guestHeaders(bogusRes,404)
     record.unsupportedFormatStatus=bogusRes.status()
    }else{
     assert.equal(await $('article').count(),1)
     assert.equal(await $('.amount').count(),0)
     assert(text.includes(f.catalogTitles.active[lang]))
     assert(!/([0-9]+\.\d{2}) *ILS/.test(text))
    }
    stage='authorized content'
    await p.setViewportSize({width:320,height:720})
    await snap(record,'opened')
    await p.setViewportSize(viewport)
    await snap(record,'desktop')
    stage='new session remains protected'
    await p.context().clearCookies()
    await guestHeaders(await load(route),200)
    await field.waitFor()
    record.sessionReset=true
   },'protected_flow')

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
    const pdf=await p.request.get(origin+'/pdf/quotation/'+f.quoteKey+'?locale='+lang,{maxRedirects:0})
    assert(pdf.ok());const buf=await pdf.body();assert.equal(buf.subarray(0,5).toString(),'%PDF-')
    fs.writeFileSync(out+'/W115-'+lang+'.pdf',buf)
    record.bytes=buf.length
    stage='explicit language, receipt widths and page breaks'
    await require('./capture.cjs')(p,origin,f,lang,'printcheck-final')
   })
   await p.close()
  }
 }finally{await browser.close()}
}
run()
 .then(()=>{
  const serialized=JSON.stringify(result,null,2)
  assert(!/(password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40})/i.test(serialized),'artifact sanitizer failed')
  assert(!secretValues.some(k=>k&&serialized.includes(k)),'secret leaked into results.json')
 })
 .catch(e=>{result.stopped=e.name;result.line=String(e.stack).match(/gates.cjs:(\d+)/)?.[1];flush();process.exitCode=1})

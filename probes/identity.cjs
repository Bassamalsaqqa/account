'use strict'

// Run once in the copied hosted probes after the base and identity fixture patches.
// Neither the private supervisor files nor any browser/network dump is evidence.
const fs = require('node:fs')
const path = require('node:path')
const { randomBytes } = require('node:crypto')
const { execFileSync } = require('node:child_process')
const origin = 'http://127.0.0.1:8088'
const sha = 'b00fcda6f9598a62d33bb5f2cf640fd08ba172b2'
const desktop = {width:1363, height:936}
const sizes = [desktop,{width:390,height:844},{width:320,height:720}]
const ids = ['J01','J02','J43','W001','W016','W019','W020','W021',
  ...Array.from({length:24}, (_,i) => 'W'+(124+i))]
const protectedRoutes = {
  W132:['DELETE','/user/two-factor-authentication'],
  W134:['GET','/user/confirmed-password-status'],
  W135:['GET','/user/two-factor-qr-code'],
  W136:['GET','/user/two-factor-recovery-codes'],
  W137:['GET','/user/two-factor-secret-key'],
  W138:['POST','/confirm-password'],
  W143:['POST','/user/confirmed-two-factor-authentication'],
  W144:['POST','/user/two-factor-authentication'],
  W145:['POST','/user/two-factor-recovery-codes'],
  W146:['PUT','/user/password'],
  W147:['PUT','/user/profile-information']
}
const protectedMfa = ['W132','W135','W136','W137','W143','W144','W145']
const read = f => fs.readFileSync(f,'utf8')
const must = ok => { if (!ok) throw Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
const validId = x => /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(x)
const wire = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const native = ['/login','/two-factor-challenge','/company/switch','/locale','/logout']
const paths = {'/forgot-password':'sendPasswordResetLink', '/confirm-password':'confirmPassword', '/verify-email':'sendVerification'}
const heading = {403:['غير مسموح بالوصول','Access denied'],404:['الصفحة غير موجودة','Page not found'],419:['انتهت صلاحية الجلسة','Session expired']}
const noDetails = /(?:stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|@example\.test|https?:\/\/)/i

function session() {
  const log = read('serve.log')
  function value(k) {
    const hits = [...log.matchAll(new RegExp('^'+k+': (.+)$','gm'))]
    must(hits.length === 1)
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && value('URL') === origin)
  const dir = value('STATE_DIR'), root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)))
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir)
  function owned(f) {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077))
    return s
  }
  must(owned(dir).isDirectory())
  function privateFile(f) {
    must(owned(dir+'/'+f).isFile())
    return JSON.parse(read(dir+'/'+f))
  }
  const state = privateFile('state.json'), pid = value('SERVER_PID'), db = value('SCHEMA')
  must(state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === dir+'/credentials.json' && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid))
  function verify() {
    must(fs.realpathSync('/proc/'+pid+'/cwd') === __dirname+'/app/public')
    must(read('/proc/'+pid+'/cmdline').split('\0').slice(1,4).join(' ') ===
      '-S 127.0.0.1:8088 '+__dirname+'/app/tests/Support/ReleaseUi/router.php')
  }
  verify()
  const user = privateFile('credentials.json'), q = state.fixtures.identity_qa
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email)
  must(validId(q.primary) && validId(q.pending))
  for (const lang of ['ar','en']) {
    const u = user.identity[lang], v = new URL(u.verify)
    must(u.chooser === 'chooser.'+lang+'.'+user.email && u.unassigned === 'unassigned.'+lang+'.'+user.email)
    must(local(v) && /^\/verify-email\/\d+\/[a-f0-9]{40}$/.test(v.pathname) && v.searchParams.has('signature'))
    must(/^[a-f0-9]{64}$/.test(u.reset) && u.once && u.initial)
  }
  // Read-only checks through the private, owned MariaDB socket. No TCP database client.
  function sql(query) {
    verify()
    const base = process.env.MARIADB_ROOT
    must(path.isAbsolute(base) && fs.lstatSync(root+'/socket').isSocket() && !query.includes(';'))
    return execFileSync(path.join(base,'bin/mariadb'), ['--no-defaults','--protocol=SOCKET',
      '--socket='+root+'/socket','-NB',db,'-e','START TRANSACTION READ ONLY; SELECT '+query+'; ROLLBACK'],
      {encoding:'utf8',timeout:10000,stdio:['ignore','pipe','pipe'],
        env:{...process.env,LD_LIBRARY_PATH:base+'/lib/x86_64-linux-gnu'}}).trimEnd()
  }
  must(sql('@@datadir,@@port,DATABASE()') === root+'/data/\t3342\t'+db)
  function counts() {
    const tables = ['sales_invoices','sales_invoice_lines','posting_batches','stock_movements','customer_payments']
    const data = sql(tables.map(t => '(SELECT COUNT(*) FROM '+t+')').join(',')+
      ",(SELECT COUNT(*) FROM sales_invoices i JOIN sales_invoice_lines l ON i.id=l.sales_invoice_id AND i.company_id=l.company_id "+
      "JOIN companies c ON c.id=i.company_id JOIN users u ON u.id=i.created_by "+
      "WHERE i.public_id='"+q.pending+"' AND c.public_id='"+q.primary+"' AND u.email='"+user.email+"' "+
      "AND i.status='draft' AND i.posting_batch_id IS NULL AND l.product_sku='PRD-OIL-01' "+
      "AND l.quantity=2 AND l.unit_price=37 AND l.stock_movement_id IS NULL)").split('\t')
    must(data.pop() === '1' && data.length === tables.length && data.every(n => /^\d+$/.test(n)))
    return Object.fromEntries(tables.map((t,i) => [t,Number(data[i])]))
  }
  return {verify, user, q, counts}
}

async function localeRun(browser,s,lang,results,flush) {
  const english = lang === 'en', ix = +english
  const fixture = s.user.identity[lang]
  const output = results.locales[lang]
  const edit = '/invoices/'+s.q.pending+'/edit'
  const other = english ? 'ar' : 'en'
  let targets, stage, p, ctx, allow, blocked, runtimeErrors
  const $ = sel => p.locator(sel)
  const here = () => { const u = new URL(p.url()); must(local(u)); return u.pathname }
  function step(keys, label) {
    targets = keys.split(' ')
    stage = label
  }
  function check(ok, label, evidence={}) {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({stage,check:label,ok:!!ok,...evidence})
      if (!ok) row.status = 'FAIL'
    }
    must(ok)
  }
  function end(keys, status='PASS', reason) {
    for (const key of keys.split(' ')) {
      const row = output[key]
      if (row.status !== 'FAIL') row.status = status
      if (reason) row.exceptions.push(reason)
    }
  }
  function allowed(request) {
    const u = new URL(request.url()), verb = request.method()
    if (!local(u)) return false
    if (verb === 'GET' && !u.pathname.startsWith('/user/')) return true
    if (allow && verb === allow[0] && u.pathname === allow[1]) return true
    if (verb !== 'POST') return false
    const at = here()
    if (native.includes(u.pathname)) {
      return u.pathname === at || u.pathname === '/locale' ||
        (u.pathname === '/company/switch' && at === '/companies/select') ||
        (u.pathname === '/logout' && ['/companies/select','/companies/setup'].includes(at))
    }
    if (!wire.test(u.pathname)) return false
    const expected = at.startsWith('/reset-password/') ? 'resetPassword' : paths[at]
    const calls = request.postDataJSON().components.flatMap(c => c.calls)
    return !!expected && calls.length === 1 && calls[0].method === expected
  }
  async function run(keys,label,fn) {
    step(keys,label)
    blocked = runtimeErrors = 0
    try {
      s.verify()
      ctx = await browser.newContext({viewport:desktop,deviceScaleFactor:1,locale:english?'en-GB':'ar-PS',
        timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce',serviceWorkers:'block',acceptDownloads:false})
      await ctx.route('**/*', async route => {
        let ok = false
        try { ok = allowed(route.request()) } catch {}
        if (!ok) blocked++
        await (ok ? route.continue() : route.abort()).catch(()=>{})
      })
      await ctx.routeWebSocket('**/*', socket => {blocked++; socket.close()})
      p = await ctx.newPage()
      p.setDefaultTimeout(10000)
      p.setDefaultNavigationTimeout(18000)
      p.on('pageerror', () => runtimeErrors++)
      await fn()
    } catch (err) {
      const line = Number(/identity\.cjs:(\d+):/.exec(err.stack || '')?.[1]) || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({stage,line,reason:err.name === 'TimeoutError' ? 'timeout' : 'workflow stopped'})
      }
    } finally {
      if (ctx) await ctx.close().catch(()=>{})
      ctx = p = allow = null
      output.runs.push({name:label,blocked,runtimeErrors})
      flush()
    }
  }
  async function go(url, status=200, dest=url) {
    const target = new URL(url, origin)
    must(local(target))
    const res = await p.goto(target.href,{waitUntil:'domcontentloaded'})
    check(res.status() === status && here() === dest,'Expected destination and response',{http:res.status()})
    return res
  }
  async function localized(expected=lang) {
    const match = await p.evaluate(([l,d]) => document.documentElement.lang === l &&
      document.documentElement.dir === d && getComputedStyle(document.documentElement).direction === d,
      [expected,expected === 'ar'?'rtl':'ltr'])
    check(match,'Page language and computed direction',{locale:expected})
  }
  async function post(selector, endpoint, dest, status=302) {
    const button = $(selector)
    await button.waitFor()
    await button.evaluate(b => {
      sessionStorage.removeItem('qa-submit')
      b.form.addEventListener('submit', () => queueMicrotask(() => {
        sessionStorage.setItem('qa-submit', b.disabled || !!b.closest('[aria-busy=true]') ? 'busy' : 'native')
      }), {once:true})
    })
    const [response] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),button.click()
    ])
    const pending = await p.evaluate(() => sessionStorage.getItem('qa-submit'))
    check(response.status() === status && here() === dest,'Native submit and destination',
      {http:response.status(),pending:pending==='busy'?'busy indicator':pending==='native'?'native navigation only':'not observed'})
  }
  const localeForm = l => 'form[action$="/locale"]:has(input[value="'+l+'"]) button[type=submit]'
  async function language(l=lang) {
    if (await $('html').getAttribute('lang') !== l) await post(localeForm(l),'/locale',here())
    await localized(l)
  }
  const start = async () => {await go('/login'); await language()}
  async function ready() {
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await p.evaluate(async () => {await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
  }
  async function login(email=s.user.email, secret=s.user.password, dest='/dashboard') {
    await ready()
    await $('#email').fill(email)
    await $('#password').fill(secret)
    await post('form:has(#email) button[type=submit]','/login',dest)
    await localized()
  }
  async function dashboard(name, actor) {
    await $('.app-company').first().waitFor({state:'attached'})
    check(await $('.app-company').first().getAttribute('title') === name &&
      (await $('button[aria-controls="account-options"]').getAttribute('aria-label')).includes(actor) &&
      !await $('a[href$="/platform"]').count(), 'Expected actor, active company and no platform entry')
  }
  async function linked(id) {
    const el = $('#'+id)
    await $('#'+id+'-error[role=alert]').waitFor()
    check(await el.evaluate((e,ar) => {
      const msg = document.getElementById(e.id+'-error')
      return e.getAttribute('aria-invalid') === 'true' && e.getAttribute('aria-describedby') === msg.id &&
        !!msg.innerText.trim() && /[\u0600-\u06ff]/.test(msg.innerText) === ar
    },!english),'Localized field alert linked to invalid control')
  }
  // Filter before taking a screenshot. No populated guest fields, account menu, setup,
  // challenge, reset, verification or confirmation form, raw reference, URL or payload.
  async function shot(name, draft=false) {
    const at = here()
    must(draft ? at===edit : ['/login','/forgot-password','/companies/setup','/companies/select',
      '/register','/identity-missing','/company/switch'].includes(at))
    await localized()
    const area = draft ? $('[data-document-row]').first() : $('body')
    for (const size of (draft ? [desktop] : sizes)) {
      await p.setViewportSize(size)
      await p.evaluate(async () => {await document.fonts.ready; await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
      const safe = await area.evaluate((e,draft) => {
        const text = e.innerText
        return !/@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|exception|\.php:\d|SQLSTATE|dev_ui_tester/i.test(text) &&
          !e.querySelector('canvas,iframe,#account-options,#code,#recovery_code,[autocomplete=new-password]') &&
          (draft || ![...e.querySelectorAll('input:not([type=hidden]),textarea')].some(n=>n.value && !['checkbox','radio'].includes(n.type)))
      },draft)
      must(safe)
      const metrics = await p.evaluate(() => ({
        overflow:Math.max(0,document.documentElement.scrollWidth-innerWidth),
        minButtonHeight:Math.min(...[...document.querySelectorAll('form button[type=submit],main a[href="/"]')]
          .filter(e=>e.getClientRects().length).map(e=>Math.floor(e.getBoundingClientRect().height)),999)
      }))
      const file = name+'__'+lang+'__'+size.width+'x'+size.height+'.png'
      const options = {path:'identity-final/'+file,animations:'disabled',caret:'hide'}
      if (draft) await area.screenshot(options)
      else await p.screenshot({...options,mask:[$('.ref-box code')]})
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = {...size,...metrics,region:draft?'saved item only':'viewport'}
      if (metrics.minButtonHeight===999) delete output.frames[file].minButtonHeight
      if (metrics.overflow || (size.width < 768 && metrics.minButtonHeight < 44)) {
        for (const key of targets) output[key].exceptions.push('Review geometry in '+file)
      }
    }
    await p.setViewportSize(desktop)
  }
  async function errorShell(status, name, dest) {
    await localized()
    const text = await $('body').innerText()
    check(await $('#error-title').innerText() === heading[status][ix] &&
      (await $('main .status bdi').innerText()).trim() === String(status) &&
      await $('main a[href="/"]').count() === 1 && !noDetails.test(text) &&
      !await $('form,aside,script,pre,[data-report-problem-trigger]').count(),
      'Localized error with a single home action and no stack or account UI')
    if (name) await shot(name)
    await Promise.all([p.waitForURL(u=>u.pathname===dest),$('main a[href="/"]').click()])
    await localized()
    check(here()===dest,'Home recovers to the expected session state')
  }
  // For provider-only routes retain status and allowlisted booleans, never response data.
  async function api(id, expected, value, confirmed) {
    const pair = protectedRoutes[id] || ({W124:['POST','/register'],W139:['POST','/forgot-password'],W141:['POST','/reset-password']})[id]
    allow = pair
    try {
      const result = await p.evaluate(async ([method,route,value,readState]) => {
        const headers = {'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}
        const options = {method,headers,redirect:'manual',credentials:'same-origin'}
        if (method !== 'GET') {
          headers['Content-Type'] = 'application/json'
          options.body = JSON.stringify(value)
        }
        const response = await fetch(route,options)
        const status = response.status
        if (status===200 && readState) {
          const state = (await response.json()).confirmed
          return {status,confirmed:typeof state==='boolean' ? state : null}
        }
        await response.body?.cancel()
        return {status}
      },[...pair,value || {},id==='W134'])
      check(result.status === expected && (confirmed===undefined || result.confirmed===confirmed),
        'Provider '+pair[0]+' access or validation',{http:result.status,...(confirmed===undefined?{}:{confirmed:result.confirmed===true})})
    } finally { allow = null }
  }

  await run('W001 W016 W125 J43','Guest entry and recovery',async () => {
    const entry = await go('/',200,'/login')
    const chain = []
    for (let r=entry.request(); r; r=r.redirectedFrom()) chain.unshift(new URL(r.url()).pathname)
    check(chain.join('|') === '/|/dashboard|/login','Root passes through protected dashboard to sign-in')
    await language(other)
    await language()
    await $('form[action$="/locale"] input[name=locale]').evaluate(n=>{n.value='unsupported'})
    await post('form[action$="/locale"] button','/locale','/login')
    await localized()
    end('W016','PASS','Native busy state sampled at submit. No claim of a separate loading indicator.')
    step('W125 W124','Guest sign-in screen')
    await ready()
    check(!await $('a[href$="/register"],[data-report-problem-trigger],aside').count() &&
      await $('form:has(#email) button[type=submit]').count()===1 &&
      await $('#email[dir=ltr][autocomplete=username]').isVisible() &&
      await $('#password[type=password][autocomplete=current-password]').isVisible(),'One sign-in action, labeled fields and no signup or reporter')
    await shot('login')
    await $('#email').focus()
    await p.keyboard.press('Tab')
    check(await $('#password').evaluate(e=>e===document.activeElement),'Tab moves from identifier to sign-in secret')
    step('W124','Registration disabled')
    await api('W124',404)
    await go('/register',404)
    await errorShell(404,'registration-disabled','/login')
    end('W124','DISABLED','Registration is off. Both verbs return 404. No feature flag changed.')
    step('J43 W001','Guest missing route')
    await go('/identity-missing',404)
    await errorShell(404,'guest-missing','/login')
    step('W125 W140','Invalid sign-in and correction')
    await login(s.user.email,randomBytes(18).toString('hex'),'/login')
    await linked('email')
    check(await $('#email').inputValue()===s.user.email && !await $('#password').inputValue(),
      'Identifier retained and secret cleared on rejection')
    await login()
    await dashboard(['شركة الأفق للاختبار','Horizon Test Trading'][ix],'UI Release Tester')
    end('W125 W140')
    step('W001','Authenticated root')
    await go('/',200,'/dashboard')
    await localized()
    end('W001')
  })

  await run('W126 W139 W141','Guest assistance',async () => {
    await start()
    for (const id of ['W139','W141']) {
      step(id,'Invalid empty provider request')
      await api(id,422)
      end(id,'PARTIAL','Direct route validation only. The interactive form uses Livewire.')
    }
    step('W126','Request help without account disclosure')
    await $('a[href$="/forgot-password"]').click()
    await p.waitForURL(origin+'/forgot-password')
    await ready()
    await shot('request-help')
    const submit = $('form:has(#email) button[type=submit]')
    await $('#email').fill('invalid')
    await submit.click()
    check(await $('#email').evaluate(e=>e.validity.typeMismatch),'Invalid address rejected in browser')
    await $('#email').fill('unknown.'+s.user.email)
    await submit.click()
    await $('[role=status] p').waitFor()
    check((await $('[role=status] p').innerText()).includes(['إذا كان بريدك مسجّل','If this email is registered'][ix]),
      'Unknown address receives generic acknowledgement without sending mail')
    await $('a[href$="/login"]').click()
    await p.waitForURL(origin+'/login')
    end('W126','PASS','No delivery service used. The valid synthetic reset was issued privately by the test broker.')
  })

  await run('W127','Reset, retry and access without a membership',async () => {
    await start()
    const secret = 'Aa!7'+randomBytes(20).toString('hex')
    async function reset(token, ok) {
      await go('/reset-password/'+token)
      await ready()
      await localized()
      await $('#email').fill(fixture.unassigned)
      await $('#password').fill(secret)
      await $('#password_confirmation').fill(secret)
      await $('form:has(#email) button[type=submit]').click()
      if (ok) {
        await p.waitForURL(origin+'/login')
        await $('[role=status]').first().waitFor()
        check(here()==='/login','Valid broker grant returns to sign-in with acknowledgement')
      } else {
        await linked('email')
        check(await $('#email').inputValue()===fixture.unassigned &&
          await $('a[href$="/forgot-password"]').isVisible(),'Failed grant retains address and offers a fresh request')
      }
    }
    await reset('invalid-fixture',false)
    await reset(fixture.reset,true)
    await reset(fixture.reset,false)
    await $('a[href$="/forgot-password"]').click()
    await p.waitForURL(origin+'/forgot-password')
    await start()
    await login(fixture.unassigned,secret,'/companies/setup')
    end('W127','PASS','Invalid, valid and consumed broker grants exercised. No image of the reset surface.')
    step('W019','Signed in without any eligible company')
    check(await $('form[action$="/logout"] button').isVisible() &&
      !await $('form[action$="/company/switch"],a[href*="/platform"],aside').count() &&
      (await $('body').innerText()).includes(['اطلب من المسؤول','Ask your administrator'][ix]),
      'Actionable no-company state without operator privileges')
    await shot('unassigned')
    await go('/dashboard',200,'/companies/setup')
    end('W019')
    step('W128','Verification notice')
    await go('/verify-email')
    await localized()
    await ready()
    check(await $('button[wire\\:click="sendVerification"]').isVisible() &&
      await $('button[wire\\:click="logout"]').isVisible(),'Verification notice offers resend and exit')
    end('W128','PARTIAL','No email sent. The already verified action is tested separately.')
    step('W129','Invalid verification signature and valid private verification')
    await go('/verify-email/0/invalid',403)
    await errorShell(403,null,'/companies/setup')
    const response = await go(fixture.verify,200,'/companies/setup')
    const via = new URL(response.request().redirectedFrom().url())
    check(via.pathname==='/dashboard' && via.searchParams.get('verified')==='1',
      'Account-bound signature succeeds then returns to the unassigned state')
    end('W129')
    step('W131','Explicit logout and protected return')
    await post('form[action$="/logout"] button','/logout','/login')
    await go('/dashboard',200,'/login')
    check(await $('#email').isVisible() && !await $('.app-company').count(),'Old workspace is unavailable after sign-out')
    end('W131','PASS','Native navigation. The guest sign-in page may return to the installation language after logout.')
  })

  await run('J01 W133 W142','Opt-in challenge and scoped company choice',async () => {
    await start()
    await go('/two-factor-challenge',200,'/login')
    await login(fixture.chooser,fixture.initial,'/two-factor-challenge')
    await ctx.clearCookies()
    await go('/two-factor-challenge',200,'/login')
    await language()
    await login(fixture.chooser,fixture.initial,'/two-factor-challenge')
    await ready()
    check(await $('#code[dir=ltr][autocomplete=one-time-code]').isVisible() &&
      await $('#recovery_code').isDisabled() && !await $('.app-company,aside').count(),
      'Lost challenge returns to sign-in. Fresh challenge has one enabled input and no tenant UI')
    const submit = 'form:has(#code) button[type=submit]'
    await $('#code').fill('bad-code')
    await post(submit,'/two-factor-challenge','/two-factor-challenge')
    await linked('code')
    await ready()
    await $('form:has(#code) button[type=button]').click()
    await $('#recovery_code').waitFor()
    await p.waitForFunction(()=>document.activeElement?.id==='recovery_code')
    check(await $('#code').isDisabled() && await $('#recovery_code').isEnabled() &&
      await $('#recovery_code').evaluate(e=>document.activeElement===e),'Alternative challenge has exclusive focus')
    await $('#recovery_code').fill(fixture.once)
    await post(submit,'/two-factor-challenge','/companies/select')
    await localized()
    end('W133 W142','PASS','Session loss and invalid authenticator input followed by a one-use alternative. No challenge images.')
    step('J01 W020 W021','Exactly two eligible companies')
    const names = [['فرع الشمال','فرع الجنوب'],['North Branch','South Branch']][ix]
    const buttons = $('form[action$="/company/switch"] button[type=submit]')
    check(await buttons.count()===2 && (await buttons.allInnerTexts()).every(t=>names.some(n=>t.includes(n))) &&
      !await $('input[value="'+s.q.primary+'"],a[href*="/platform"],.app-company').count(),
      'Only eligible companies appear before selection')
    await shot('choose-company')
    for (const [i,name] of names.entries()) {
      if (i) {
        await $('a[href$="/companies/select"]:visible').first().click()
        await p.waitForURL(origin+'/companies/select')
      }
      const selected = buttons.filter({hasText:name})
      check(await selected.count()===1,'Unique visible choice')
      await post('form[action$="/company/switch"] button:has-text("'+name+'")','/company/switch','/dashboard')
      await dashboard(name,'Chooser')
      await go('/dashboard')
      await dashboard(name,'Chooser')
    }
    end('W020')
    step('J01 W021 J43','Foreign membership rejected by the actual switch handler')
    await go('/companies/select')
    await $('form[action$="/company/switch"] input[name=public_id]').first().evaluate((el,key)=>{el.value=key},s.q.primary)
    await post('form[action$="/company/switch"]:first-of-type button','/company/switch','/company/switch',403)
    await errorShell(403,'denied-switch','/dashboard')
    await dashboard(names[1],'Chooser')
    end('W021','PASS','Both authorized choices persisted. An ineligible synthetic identifier was submitted as a negative check.')
    end('J01','PASS','Web only. MFA is opt-in for the chooser. No enrollment, platform grant or Android test.')
  })

  await run('W134','Guest and unconfirmed access boundaries',async () => {
    await start()
    for (const id of Object.keys(protectedRoutes)) {
      step(id,'Unauthenticated provider access')
      await api(id,401)
      end(id,'PARTIAL','Guest gate only until the corresponding authenticated checks complete.')
    }
    step('W134','Confirmation initially absent')
    await login()
    await api('W134',200,undefined,false)
    for (const id of protectedMfa) {
      step(id,'No recent confirmation')
      await api(id,423)
      output[id].exceptions = ['Guest and recent-confirmation gates only. No enrollment, material retrieval or settings changes.']
    }
    for (const id of ['W146','W147']) {
      step(id,'Empty update rejected')
      await api(id,422)
      output[id].exceptions = ['Unauthenticated access and invalid update only. No successful profile mutation requested.']
    }
    step('W138 W134','Separate provider confirmation')
    await api('W138',422,{password:randomBytes(16).toString('hex')})
    await api('W138',201,{password:s.user.password})
    await api('W134',200,undefined,true)
    for (const id of ['W134','W138']) output[id].exceptions = []
    end('W138 W134')
  })

  await run('W130','Interactive confirmation and verified notice',async () => {
    await start()
    await login()
    await go('/confirm-password')
    await ready()
    await localized()
    await $('#password').fill(randomBytes(16).toString('hex'))
    const submit = $('form:has(#password) button[type=submit]')
    await submit.click()
    await linked('password')
    await $('#password').fill(s.user.password)
    await submit.click()
    await p.waitForURL(origin+'/dashboard')
    await api('W134',200,undefined,true)
    end('W130')
    step('W128','Verified account continues without sending mail')
    await go('/verify-email')
    await ready()
    await $('button[wire\\:click="sendVerification"]').click()
    await p.waitForURL(origin+'/dashboard')
    check(here()==='/dashboard','Already verified actor returns to dashboard')
  })

  await run('J43','Authenticated missing route and operator denial',async () => {
    await start()
    await login()
    await go('/identity-missing',404)
    await errorShell(404,'authenticated-missing','/dashboard')
    await go('/platform',403)
    await localized()
    check((await $('h1').allInnerTexts()).some(t=>t.includes(['دخول المنصة غير متاح','unavailable'][ix])) &&
      !await $('a[href$="/platform/companies/create"],a[href$="/platform/audit"]').count(),
      'Company owner denied operator access with no privileged actions')
    await $('a[href$="/dashboard"]:visible').last().click()
    await p.waitForURL(origin+'/dashboard')
    check(here()==='/dashboard','Operator denial returns to business')
  })

  await run('J43','Expired form and clean retry',async () => {
    await start()
    const stale = await $('form[action$="/locale"] input[name="_token"]').inputValue()
    must(stale.length > 0)
    await ctx.clearCookies()
    // Laravel 13 accepts same-origin Fetch Metadata. Use a direct stale form request
    // without that header to hit the real pre-locale CSRF failure, with no replay.
    const response = await ctx.request.post(origin+'/locale',{maxRedirects:0,headers:{'Accept-Language':english?'en-GB,en;q=0.9':'ar-PS,ar;q=0.9'},form:{locale:english?'ar':'en',_token:stale}})
    try {
      check(response.status()===419,'Expired form rejected before locale selection',{http:response.status()})
      const screen = await p.evaluate(html => {
        const doc = new DOMParser().parseFromString(html,'text/html')
        return {lang:doc.documentElement.lang,dir:doc.documentElement.dir,title:doc.querySelector('#error-title')?.textContent,
          home:!!doc.querySelector('main a[href="/"]'),details:!!doc.querySelector('script,pre,form,aside') ||
            /exception|stack trace|SQLSTATE|\.php:\d/i.test(doc.body.innerText)}
      },await response.text())
      const ar = screen.lang==='ar'
      check((ar || screen.lang==='en') && screen.dir===(ar?'rtl':'ltr') && screen.home && !screen.details &&
        screen.title===heading[419][ar?0:1],'Safe 419 response and recovery action',{rendered:ar?'ar':'en'})
      check(screen.lang===lang,'Expired session follows supported browser locale, independent of rejected input')
    } finally { await response.dispose() }
    await go('/',200,'/login')
    await language()
    await login()
    end('J43','PARTIAL','419 inspected as a direct response, then recovered through the browser. Guest protected pages lead to sign-in. 403 checked for authenticated users.')
  })

  await run('J02','Saved draft during browser session loss',async () => {
    const before = s.counts()
    await start()
    await login()
    await go(edit)
    const row = $('[data-document-row]')
    async function identity() {
      await ready()
      await row.first().waitFor()
      const name = ['شركة التجارة الحديثة','Modern Trade Customer'][ix]
      const proof = await p.evaluate(() => {
        const rows = Array.from(document.querySelectorAll('article.invoice-line[data-document-row]'))
        const line = rows[0], value = sel => line?.querySelector(sel)?.value
        return [
          document.querySelector('#invoice-customer-id')?.value,
          document.querySelector('input[name=customer_id]')?.value,
          line?.querySelector('.line-product > details[data-entry-disclosure] > summary')?.innerText,
          value('.line-quantity input[id$="-quantity"]'),
          value('.line-price input[id$="-unit-price"]'),
          line?.querySelector('.line-total bdi')?.innerText,
          rows.length
        ]
      })
      check(here()===edit && proof[6]===1,'One saved invoice line on its edit route',{rows:proof[6]})
      check(proof[0]?.includes(name) && !!proof[1], 'Original customer and server identifier')
      check(proof[2]?.includes('PRD-OIL-01'),'Original product SKU')
      check(proof[3]==='2','Saved quantity')
      check(proof[4]==='37.00','Saved unit price')
      check(proof[5]?.includes('74.00'),'Saved line total')
      return JSON.stringify(proof)
    }
    const original = await identity()
    await shot('pending-item',true)
    await ctx.clearCookies()
    await go(edit,200,'/login')
    check(!await row.count() && !(await $('body').innerText()).includes('PRD-OIL-01'),
      'Session loss removes draft from the protected response')
    await language()
    await login(s.user.email,s.user.password,edit)
    check(await identity()===original,'Sign-in returns to the exact scoped draft and saved values')
    await shot('recovered-item',true)
    const after = s.counts()
    check(JSON.stringify(before)===JSON.stringify(after) && !blocked,'Draft still unposted. No new document, journal, payment or stock movement',{before,after})
    end('J02','PASS','Web only. Cleared browser session with a saved draft open. No unsaved-edit, offline outbox or idle timer claim.')
  })
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length===3 && process.argv[2]==='identity-final')
  const out = 'identity-final'
  fs.mkdirSync(out,{mode:0o700})
  const results = {candidate:process.env.CANDIDATE===sha?sha:null,scope:'Web only',desktop,sizes,
    roles:['guest','synthetic owner','unassigned','opt-in MFA owner of two companies'],
    safety:'Only synthetic data. Error reference masked. Saved item cropped. Other sensitive surfaces are assertion-only.',
    theme:'light',deviceScaleFactor:1,timezone:'Asia/Hebron',motion:'reduce',locales:{},executedWithoutErrors:false}
  for (const lang of ['ar','en']) {
    const rows = results.locales[lang] = {direction:lang==='ar'?'rtl':'ltr',runs:[],frames:{}}
    for (const key of ids) rows[key]={status:'NOT_RUN',assertions:[],screenshots:[],exceptions:[]}
  }
  function flush() {
    const data = JSON.stringify(results,null,2)+'\n'
    must(!/password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i.test(data))
    fs.writeFileSync(out+'/results.json',data,{mode:0o600})
  }
  flush()
  let browser
  try {
    must(results.candidate)
    const s = session()
    browser = await require('./browser.cjs')()
    for (const lang of ['ar','en']) await localeRun(browser,s,lang,results,flush)
    const rows = Object.values(results.locales).flatMap(locale=>ids.map(id=>locale[id]))
    results.totals = {assertions:rows.reduce((acc,r)=>acc+r.assertions.length,0),
      failures:rows.filter(r=>r.status==='FAIL').length,unrun:rows.filter(r=>r.status==='NOT_RUN').length,
      partial:rows.filter(r=>r.status==='PARTIAL').length,disabled:rows.filter(r=>r.status==='DISABLED').length}
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(locale=>locale.runs.every(run=>!run.blocked&&!run.runtimeErrors))
  } catch (err) {
    results.stopped = {reason:'Candidate, isolated session or runtime check failed',
      line:Number(/identity\.cjs:(\d+):/.exec(err.stack || '')?.[1])||null}
  } finally {
    if (browser) await browser.close()
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode=1
}
main().catch(()=>{process.exitCode=1})

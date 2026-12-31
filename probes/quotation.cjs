'use strict'
// J21. Hosted disposable ReleaseUi session only, synthetic then quotation fixture patches.
// CANDIDATE=<pinned revision> node quotation.cjs quotation-final
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J21','W050','W051','W052','W053']
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const sha40 = /^[0-9a-f]{40}$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = ok => { if (!ok) throw Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    must(hits.length === 1)
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin)
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)))
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir)
  const owned = f => {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077))
    return s
  }
  must(owned(dir).isDirectory())
  const privateJson = f => {
    must(owned(f).isFile())
    return JSON.parse(read(f))
  }
  const state = privateJson(path.join(dir, 'state.json'))
  const pid = get('SERVER_PID')
  const db = get('SCHEMA')
  must(state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === path.join(dir, 'credentials.json') && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid))

  const verifyServer = () => {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === path.join(__dirname, 'app/public'))
    must(read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php'))
  }
  verifyServer()

  const user = privateJson(state.credential_file)
  const companyId = Number(state.fixtures.company_id)
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email)
  must(Number.isInteger(companyId) && companyId > 0)
  must(user.reader.email === 'quote.' + user.email && user.reader.password.length > 16)
  must(user.viewOnly.email === 'view.' + user.email && user.viewOnly.password.length > 16)
  const base = process.env.MARIADB_ROOT
  must(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket())
  const sql = query => {
    verifyServer()
    must(/^\s*SELECT\b/i.test(query) && !query.includes(';'))
    return execFileSync(path.join(base, 'bin/mariadb'), [
      '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', db,
      '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'
    ], {
      encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
      env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') }
    }).trimEnd()
  }

  must(sql('SELECT @@datadir,@@port,DATABASE()') === path.join(root, 'data') + '/\t3342\t' + db)

  return {verifyServer, user, companyId, sql}
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const spec = {browserLocale: lang === 'ar' ? 'ar-PS' : 'en-GB'}
  const output = results.locales[lang]
  let targets = [], stage = 'setup'
  const {sql, companyId: co} = session
  const economic = () => sql('SELECT '+['stock_movements','inventory_lots','inventory_lot_balances','inventory_balances','posting_batches','posting_lines'].map(t=>`(SELECT COUNT(*) FROM ${t} WHERE company_id=${co})`).join(','))
  let quote, armed, armedShare, busyGate = null, shareHistoryAllowed = false, reader = false
  const step = (keys, label) => {
    targets = keys.split(' ')
    stage = label
  }
  const check = (ok, label, evidence = {}) => {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({ stage, check: label, ok: !!ok, ...evidence })
      if (!ok) row.status = 'FAIL'
    }
    must(ok)
  }
  const end = (keys, status = 'PASS', reason = null) => {
    for (const key of keys.split(' ')) {
      const row = output[key]
      if (row.status !== 'FAIL') row.status = status
      if (reason) row.exceptions.push(reason)
    }
  }

  function makeContextOptions() {
    return {
      viewport: desktop,
      deviceScaleFactor: 1,
      locale: spec.browserLocale,
      timezoneId: 'Asia/Hebron',
      colorScheme: 'light',
      reducedMotion: 'reduce',
      acceptDownloads: false
    }
  }

  async function withContext(label, keys, fn) {
    step(keys, label)
    let blocked = 0, firstBlocked = null
    let runtimeErrors = 0
    let ctx
    let p
    try {
      session.verifyServer()
      // Start empty and reject worker registration at the network boundary. Playwright's
      // register stub reads navigator.serviceWorker even in an opaque sandboxed srcdoc.
      ctx = await browser.newContext(makeContextOptions())
      must(ctx.serviceWorkers().length === 0)
      ctx.on('serviceworker', () => { blocked++ })
      let setup = true
      let loginSent = false
      await ctx.route('**/*', async route => {
        const req = route.request()
        try {
          session.verifyServer()
          const u = new URL(req.url())
          must(local(u) && !req.serviceWorker() && u.pathname !== '/sw.js' &&
            req.headers()['service-worker'] !== 'script')
          if (req.method() === 'GET') {
            if (req.isNavigationRequest()) {
              const pdfPath = quote ? '/pdf/quotation/' + quote.slice('/quotations/'.length) : null
              if (pdfPath && u.pathname === pdfPath) {
                must(u.search === '?locale=' + lang + '&format=print' || u.search === '?locale=' + lang)
              } else {
                must(/^\/(login|dashboard|quotations(?:\/(?:create|[0-9A-Z]{26}(?:\/edit)?))?|invoices\/[0-9A-Z]{26}\/edit)$/.test(u.pathname))
              }
            }
            return await route.continue()
          }
          must(req.method() === 'POST' && !blocked)
          if (setup && ['/locale','/login'].includes(u.pathname)) {
            must(here(p) === '/login' || (here(p) === '/dashboard' && u.pathname === '/locale'))
            must(req.isNavigationRequest() && !u.search)
            if (u.pathname === '/login') {
              must(!loginSent)
              loginSent = true
            }
            return await route.continue()
          }
          must(!setup && !reader && wireUpdate.test(u.pathname))
          const components = req.postDataJSON().components
          must(components.length === 1)
          const [{snapshot, calls, updates}] = components
          const memo = JSON.parse(snapshot).memo
          const routePath = here(p)
          must(memo.origin === origin && '/' + memo.path === routePath)
          const form = routePath === '/quotations/create' || (quote && routePath === quote+'/edit')
          const detail = quote && routePath === quote
          const list = routePath === '/quotations'
          // The invoice editor may resolve its preselected customer on mount.
          if (/^\/invoices\/[0-9A-Z]{26}\/edit$/.test(routePath)) {
            must(memo.name.endsWith('invoice-form') && !Object.keys(updates).length &&
              calls.length === 1 && calls[0].method === 'searchSelector' && calls[0].params[0] === 'customer')
            return await route.continue()
          }
          // Read-only share preview and link history checks only. Never permit share creation, recovery, revocation or QR.
          if (detail && memo.name === 'financial-share-manager') {
            const updateKeys = Object.keys(updates)
            must(shareHistoryAllowed
              ? updateKeys.every(k => k === 'historyOpen' && typeof updates[k] === 'boolean')
              : updateKeys.length === 0)
            for (const {method, params} of calls) {
              if (['$commit', '$refresh'].includes(method) && !params.length) continue
              must(['toggleReview', 'loadHistory'].includes(method) && !params.length && armedShare === method)
              armedShare = null
            }
            must(calls.some(({method}) => ['toggleReview', 'loadHistory'].includes(method)) ||
              (shareHistoryAllowed && updateKeys.length === 1 && updateKeys[0] === 'historyOpen' && !calls.length))
            return await route.continue()
          }
          must((form || detail || list) && memo.name.endsWith('quotation-'+(form?'form':detail?'detail':'index')))
          for (const key of Object.keys(updates)) {
            if (list) {
              if (key === 'search') continue
              if (key === 'statusFilter') {
                must(/^(all|draft|sent|accepted|converted|rejected|expired)$/.test(updates[key]))
                continue
              }
              if (key === 'customerFilter') {
                must(updates[key] === null || updates[key] === '' || String(updates[key]) === customer)
                continue
              }
              must(false)
            }
            if (key === 'customer_id') must(form && String(updates[key]) === customer)
            else must(form && /^(customer_id|currency_code|exchange_rate|document_locale|issue_date|expiry_date|lines\.0\.(item_description|quantity|unit_price|tax_rate_id))$/.test(key))
          }
          for (const {method,params} of calls) {
            if (['$commit','$refresh'].includes(method) && !params.length) continue
            if (list && method === 'nextPage' && calls.length === 1 && armed === method &&
              JSON.stringify(params) === '["page"]' && !Object.keys(updates).length) {
              armed = null
              continue
            }
            if (form && method === 'searchSelector' && ['customer','product'].includes(params[0])) continue
            // Livewire 4 queues the property in updates and fires a parameterless $set.
            if (form && method === '$set' && !params.length && String(updates.customer_id) === customer) continue
            if (form && method === 'recalculate' && !params.length) continue
            if (form && method === 'addLine' && JSON.stringify(params)==='[true]') continue
            must(calls.length === 1 && !params.length && armed === method)
            must((form && method === 'saveDraft') ||
              (detail && ['markAsSent','markAsAccepted','convertToInvoice'].includes(method)))
            armed = null
          }
          if (list && busyGate && !busyGate.hit && String(updates[busyGate.field || 'search']) === busyGate.term) {
            busyGate.hit = true
            busyGate.onSeen()
            let timer
            await Promise.race([
              busyGate.release,
              new Promise(resolve => { timer = setTimeout(resolve, 5000) })
            ])
            clearTimeout(timer)
          }
          return await route.continue()
        } catch (err) {
          // Only static stage names and source line numbers leave the request guard.
          firstBlocked ??= {stage,line:Number(/quotation\.cjs:(\d+):/.exec(err.stack||'')?.[1])||null}
          blocked++
          await route.abort().catch(()=>{})
        }
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(12000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { runtimeErrors++ })
      await fn(p, () => { setup = false })
      session.verifyServer()
      must(!blocked && !runtimeErrors && ctx.serviceWorkers().length === 0)
    } catch (err) {
      const line = Array.from((err.stack||'').matchAll(/quotation\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>70)[0]||null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({
          stage,
          line,
          reason: err.name === 'TimeoutError' ? 'timeout' : 'workflow stopped'
        })
      }
      console.log(`WARNING ${lang} ${stage.replace(/\s+/g, '_')} line=${line ?? 0}`)
    } finally {
      if (ctx) await ctx.close().catch(() => {})
      output.runs.push({ name: label, blocked, runtimeErrors, firstBlocked })
      flush()
    }
  }

  const here = p => {
    const u = new URL(p.url())
    must(local(u))
    return u.pathname
  }
  const go = async (p, route, status = 200, dest = route) => {
    const target = new URL(route, origin)
    must(local(target))
    const res = await p.goto(target.href, { waitUntil: 'domcontentloaded' })
    check(res.status() === status && here(p) === dest, 'Expected destination and HTTP status', { http: res.status() })
    return res
  }
  const localized = async (p, expected = lang) => {
    const ok = await p.evaluate(([l, d]) =>
      document.documentElement.lang === l &&
      document.documentElement.dir === d &&
      getComputedStyle(document.documentElement).direction === d,
    [expected, expected === 'ar' ? 'rtl' : 'ltr'])
    check(ok, 'Page language and computed direction', { locale: expected })
  }
  const ready = async p => {
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await p.evaluate(async () => {
      await document.fonts.ready
      await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
    })
  }
  const postNative = async (p, selector, endpoint, dest, status = 302) => {
    const button = p.locator(selector)
    await button.waitFor()
    const [response] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),
      button.click()
    ])
    check(response.status() === status && here(p) === dest, 'Native submit and destination', { http: response.status() })
  }
  const ensureLocale = async p => {
    if (await p.locator('html').getAttribute('lang') !== lang) {
      await postNative(p, `form[action$="/locale"]:has(input[value="${lang}"]) button[type="submit"]`, '/locale', here(p))
    }
    await localized(p)
  }
  const login = async (p, email = session.user.email, secret = session.user.password, dest = '/dashboard') => {
    await go(p, '/login')
    await ensureLocale(p)
    await ready(p)
    await p.locator('#email').fill(email)
    await p.locator('#password').fill(secret)
    await postNative(p, 'form:has(#email) button[type="submit"]', '/login', dest)
    await ensureLocale(p)
  }
  const capture = async (p,name) => {
    await localized(p)
    const main = p.locator('main#app-main')
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      const text = await main.innerText()
      must(!pageLeakScan.test(text) && !/UI Release Tester|Synthetic Reader/.test(text))
      must(!await main.locator('canvas,iframe,#account-options').count())
      const values = await main.locator('input:visible,textarea:visible').evaluateAll(els=>els.map(e=>e.value).join(' '))
      must(!pageLeakScan.test(values) && !await main.locator('input[type=password]:visible').count())
      const audit = await p.evaluate(auditFn)
      if (audit.overflow > 1) {
        for (const k of targets) {
          output[k].status = 'FAIL'
          output[k].exceptions.push({stage, width:size.width, reason:'Horizontal page overflow'})
        }
      }
      check(audit.fields.every(f=>!f.problems.length),'Captured fields pass existing audit',{width:size.width,fields:audit.fields.length})
      const file = name+'__'+lang+'__'+size.width+'x'+size.height+'.png'
      await main.screenshot({path:path.join(outDir,file), animations:'disabled',caret:'hide'})
      for (const k of targets) output[k].screenshots.push(file)
      output.frames[file] = {...size,region:'main#app-main',overflow:audit.overflow,
        fieldCount:audit.fields.length,fieldProblems:audit.fields.filter(f=>f.problems.length).length}
    }
    await p.setViewportSize(desktop)
    await ready(p)
  }
  const clickLink = async (p, link, dest) => {
    await Promise.all([p.waitForURL(u=>local(u) && u.pathname===dest),link.click()])
    await ready(p)
    await localized(p)
  }
  const tag = 'IJ-J21-'+lang
  const doc = lang === 'ar' ? 'en' : 'ar'
  const [issue, invalid, expiry, extended] = sql('SELECT CURDATE()-INTERVAL 1 DAY,CURDATE()-INTERVAL 2 DAY,CURDATE()+INTERVAL 14 DAY,CURDATE()+INTERVAL 21 DAY').split('\t')
  must([issue,invalid,expiry,extended].every(d=>/^\d{4}-\d\d-\d\d$/.test(d)))
  const customer = sql(`SELECT id FROM customers WHERE company_id=${co} AND code='CUST-BASE'`)
  const tax = sql(`SELECT id FROM tax_rates WHERE company_id=${co} AND code='IJQ10' AND rate=10 AND active=1`)
  must([customer,tax].every(x=>/^[1-9]\d*$/.test(x)))
  const count = table => Number(sql(`SELECT COUNT(*) FROM ${table} WHERE company_id=${co}`))
  const initial = count('quotations'), invoices = count('sales_invoices'), baseline = economic()
  const source = `FROM quotations q JOIN quotation_lines l ON l.quotation_id=q.id AND l.company_id=q.company_id
    WHERE q.company_id=${co} AND l.item_description='${tag}'`
  const identity = () => sql('SELECT q.public_id '+source)
  let id, number, nonDraftChecked=false, ownerComplete = false, longComplete = false, viewerComplete = false, stockComplete = false
  const persisted = (status, edited) => {
    const [price,subtotal,vat,total,base] = edited ? ['25','50','5','55','192.5'] : ['20','40','4','44','154']
    check(count('quotations')===initial+1 && identity()===id && sql(`SELECT COUNT(*) ${source}
      AND q.status='${status}' AND q.customer_id=${customer} AND q.issue_date='${issue}'
      AND q.expiry_date='${edited?extended:expiry}' AND q.document_locale='${doc}'
      AND q.currency_code='USD' AND q.exchange_rate=3.5 AND q.subtotal_currency=${subtotal}
      AND q.tax_total_currency=${vat} AND q.grand_total_currency=${total} AND q.grand_total_base=${base}
      AND l.quantity=2 AND l.unit_price=${price} AND l.tax_rate_id=${tax} AND l.tax_rate_snapshot=10
      AND l.line_tax=${vat} AND l.line_total=${total} AND l.line_total_base=${base}
      AND (SELECT COUNT(*) FROM quotation_lines WHERE quotation_id=q.id)=1
      AND JSON_VALUE(q.customer_snapshot,'$.name_en')='Modern Trade Customer'
      AND JSON_VALUE(q.company_snapshot,'$.name_en')='Horizon Test Trading'`) === '1',
      'One quotation, exact amounts, dates, document language and party and tax snapshots',
      {status, subtotal, vat, total, base, currency:'USD', documentLocale:doc})
  }
  const wire = async (p, action, match, navigate=false) => {
    const [res] = await Promise.all([p.waitForResponse(r=>r.request().method()==='POST' &&
      wireUpdate.test(new URL(r.url()).pathname) && r.request().postDataJSON().components.some(match)),action()])
    must(res.status()===200)
    if (!navigate) {
      must(!await res.finished())
      await ready(p)
      await p.waitForFunction(()=>!document.querySelector('[data-row-mutation-busy=true], [data-entry-form] form[aria-busy=true]'))
    }
  }
  const invoke = async (p,method,act,navigate=false) => {
    armed = method
    await wire(p,act,c=>c.calls.some(call=>call.method===method),navigate)
    must(armed===null)
  }
  const nav = async (p,dest) => {
    await p.waitForURL(u=>local(u) && u.pathname===dest)
    await ready(p)
    await localized(p)
  }
  const field = key => '#quotation-'+key
  const save = '[data-mobile-actions] button[data-row-mutation-action]'
  const price = 'input[id^=quotation-line-][id$="-price"]'
  const qty = 'input[id^=quote-line-][id$="-quantity"]'
  const desc = 'input[id^=quotation-line-][id$="-description"]'
  const rate = 'select[id^=quotation-line-][id$="-tax"]'
  const change = async (p,selector,value,key) => {
    await wire(p,async ()=>{
      await p.fill(selector,value)
      await p.press(selector,'Tab')
    },c=>Object.hasOwn(c.updates,key))
  }
  const invokeShare = async (p, method, act) => {
    armedShare = method
    await wire(p, act, c => c.calls.some(call => call.method === method))
    must(armedShare === null)
  }
  const waitFrames = p => p.evaluate(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))
  const mobileSave = async (p, total) => {
    await p.setViewportSize(mobile)
    await ready(p)
    const bar = p.locator('[data-mobile-actions]')
    const action = p.locator(save)
    await bar.locator('[data-document-total]').waitFor()
    check(await action.count() === 1 && !await bar.locator('[data-mobile-confirm]').count() &&
      (await action.innerText()).trim() === (lang === 'ar' ? 'حفظ كمسودة' : 'Save Draft') &&
      (await bar.locator('[data-document-total]').innerText()).trim() === total+' USD' &&
      await bar.locator('[data-document-total]').getAttribute('dir') === 'ltr',
      'Only Save Draft and the corrected LTR total appear in the mobile action bar', { total })
    let start
    for (const position of ['top','line','bottom']) {
      await p.evaluate(([position,selector]) => {
        if (position === 'line') document.querySelector(selector).scrollIntoView({block:'center',behavior:'instant'})
        else window.scrollTo({top:position==='top'?0:document.documentElement.scrollHeight,behavior:'instant'})
      }, [position,price])
      await waitFrames(p)
      const m = await action.evaluate((el,selector) => {
        const bar = el.closest('[data-mobile-actions]')
        const a = el.getBoundingClientRect(), b = bar.getBoundingClientRect()
        const field = document.querySelector(selector), f = field.getBoundingClientRect()
        const hit = (node,r) => node.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2))
        return {y:scrollY,top:b.top,bottom:b.bottom,width:a.width,height:a.height,
          fixed:getComputedStyle(bar).position==='fixed',onScreen:a.left>=0 && a.right<=innerWidth &&
            a.top>=b.top && a.bottom<=innerHeight && Math.abs(innerHeight-b.bottom)<=1,
          reachable:!el.disabled && hit(el,a),lineClear:f.top>=0 && f.bottom<=b.top && hit(field,f)}
      },price)
      start ??= m
      check(m.fixed && m.onScreen && m.reachable && m.width>=44 && m.height>=44 &&
        Math.abs(start.bottom-m.bottom)<=1 && (position!=='line'||m.lineClear) &&
        (position!=='bottom'||m.y-start.y>100), 'Fixed mobile action and unobstructed price during scrolling', {position,...m})
    }
  }
  const validate = async (p,original) => {
    await p.fill(field('expiry-date'),invalid)
    await invoke(p,'saveDraft',()=>p.keyboard.press('Control+s'))
    await p.locator('#quotation-expiry-date-error').waitFor()
    await p.waitForFunction(() => document.activeElement.id === 'quotation-expiry-date')
    const validation = (await p.locator('#quotation-expiry-date-error').innerText()).trim()
    check(validation===(lang==='ar'?'اختر في «صالح حتى» تاريخ عرض السعر أو تاريخًا لاحقًا.':'Valid Until must be on or after the quotation date.'),
      'Exact localized date correction guidance')
    check((await p.locator('main').innerText()).split(validation).length === 2 && validation.includes(lang === 'ar' ? 'صالح حتى' : 'Valid Until'), 'Expiry message matches the visible label and appears only once')
    check(await p.getAttribute(field('expiry-date'),'aria-invalid')==='true' &&
      await p.getAttribute(field('expiry-date'),'aria-describedby')==='quotation-expiry-date-error' &&
      await p.getAttribute('#quotation-expiry-date-error','role')==='alert' &&
      count('quotations')===initial+Number(original) && count('sales_invoices')===invoices,
      'Invalid expiry rejected with a linked alert field error and no creation')
    const linked = await p.locator(field('expiry-date')).evaluate(el => {
      const id = el.getAttribute('aria-describedby')
      const nodes = document.querySelectorAll('#'+CSS.escape(id))
      const error = nodes[0]
      return {unique:nodes.length===1, visible:!!error?.getClientRects().length &&
        getComputedStyle(error).visibility==='visible', focused:document.activeElement===el,
        messageLength:error?.innerText.trim().length || 0}
    })
    check(linked.unique && linked.visible && linked.focused && linked.messageLength>0 &&
      await p.inputValue(desc)===tag && await p.inputValue(rate)===tax &&
      await p.inputValue(field('document-locale'))===doc && await p.inputValue(field('expiry-date'))===invalid,
      'Focused expiry has one visible linked error and retains the rejected date and unrelated edits',linked)
    if (original) persisted('draft',false)
    await capture(p,original?'W052-invalid':'W051-invalid')
  }
  const verifyDetail = async (p,edited) => {
    const content = await p.locator('main#app-main').innerText()
    const decimals = await p.locator('main dl dd bdi[dir=ltr]').evaluateAll(nodes=>nodes.map(n=>n.innerText.trim()))
    check((edited?['50.00','5.00','55.00']:['40.00','4.00','44.00']).every(v=>decimals.includes(v+' USD')),
      'Detail shows isolated LTR subtotal, tax and total with currency')
    check([number,tag,issue,edited?extended:expiry,'USD',edited?'55.00':'44.00'].every(t=>content.includes(t)),
      'Detail displays the saved number, line, dates, currency and total')
  }
  await withContext('Quotation owner','J21 W050',async (p,finishSetup)=>{
    await login(p)
    finishSetup()
    check(!identity(),'Unused locale-specific description')
    await go(p,'/quotations')
    await ready(p)
    await clickLink(p,p.locator('main a[href$="/quotations/create"]'),'/quotations/create')
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    check(count('quotations')===initial,'Back from untouched form created no record')
    step('J21 W051','Empty create keyboard validation and clean exit')
    await clickLink(p,p.locator('main a[href$="/quotations/create"]'),'/quotations/create')
    await p.locator('#quotation-product-search').waitFor()
    await invoke(p,'saveDraft',()=>p.keyboard.press('Control+s'))
    await p.locator('[data-form-attention][role="alert"]').waitFor()
    await p.locator('#quotation-customer-id-error[role="alert"]').waitFor()
    await p.waitForFunction(() => document.activeElement?.getAttribute('aria-invalid') === 'true')
    const emptyFocus = await p.evaluate(() => ({
      id: document.activeElement?.id || '',
      invalid: document.activeElement?.getAttribute('aria-invalid') === 'true',
      matchesExpected: !!document.activeElement?.matches('#quotation-customer-id, input[id^="quotation-line-"][id$="-description"]')
    }))
    check(emptyFocus.invalid && emptyFocus.matchesExpected &&
      await p.getAttribute('#quotation-customer-id','aria-invalid') === 'true' &&
      await p.getAttribute('#quotation-customer-id','aria-describedby') === 'quotation-customer-id-error' &&
      await p.locator('[data-form-attention][role="alert"]').isVisible() &&
      count('quotations') === initial,
      'Empty Ctrl+s shows alert summary, links customer error, focuses first invalid field and creates nothing',
      { focusId: emptyFocus.id })
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    check(count('quotations')===initial,'Leaving untouched form with validation errors created no record')
    await clickLink(p,p.locator('main a[href$="/quotations/create"]'),'/quotations/create')
    step('W051','Discard changed create form')
    await p.locator('#quotation-product-search').waitFor()
    await p.locator(field('expiry-date')).click()
    await p.fill(field('expiry-date'),extended)
    check(await p.inputValue(field('expiry-date'))===extended,'Changed date before discard')
    let discarded = false
    p.once('dialog',async d=>{ discarded=d.type()==='beforeunload'; await d.accept() })
    await Promise.all([nav(p,'/quotations'),p.locator('main a[data-list]').click()])
    check(discarded && count('quotations')===initial && !identity(),'Discarding a changed create form leaves no quotation')
    await clickLink(p,p.locator('main a[href$="/quotations/create"]'),'/quotations/create')
    check(await p.inputValue(field('expiry-date'))!==extended,'Reopening create does not restore the discarded date')
    step('J21 W051','Create from keyboard and recover from invalid expiry')
    await p.locator('#quotation-product-search').waitFor()
    await p.keyboard.press('Alt+n')
    check(await p.locator('#quotation-product-search').evaluate(el=>el===document.activeElement),'Product shortcut focuses search')
    await p.keyboard.press('Escape')
    step('J21 W051','Choose synthetic customer')
    const picker = p.locator(field('customer-id'))
    await picker.fill('CUST-BASE')
    await p.locator('#quotation-customer-id[aria-expanded=true]:not([aria-busy=true])').waitFor()
    const option = p.locator('[data-combobox-overlay="quotation-customer-id"]:visible [role=option]:visible').filter({hasText:lang==='ar'?'التجارة الحديثة':'Modern Trade'})
    await option.waitFor()
    await wire(p,()=>option.click(),c=>String(c.updates.customer_id)===customer && c.calls.some(a=>a.method==='$set'))
    await p.locator('#quotation-customer-id[aria-expanded=false]:not([aria-busy=true])').waitFor()
    check(await p.inputValue('input[name=customer_id]')===customer,'Selected base customer')
    check(await p.inputValue(field('currency-code'))==='ILS' && await p.inputValue(field('document-locale'))===lang,
      'Initial currency and document language')
    step('J21 W051','Change currency')
    await wire(p,()=>p.selectOption(field('currency-code'),'USD'),c=>c.updates.currency_code==='USD')
    step('J21 W051','Enter exchange rate')
    await change(p,field('exchange-rate'),'3.5','exchange_rate')
    await p.selectOption(field('document-locale'),doc)
    await p.fill(field('issue-date'),issue)
    step('J21 W051','Add description line')
    await wire(p,()=>p.locator('button[\\@click="describeItem()"]').click(),c=>c.calls.some(a=>a.method==='addLine'))
    await p.waitForFunction(sel=>document.activeElement.matches(sel),desc)
    await p.fill(desc,tag)
    step('J21 W051','Enter quantity')
    await change(p,qty,'2','lines.0.quantity')
    step('J21 W051','Enter unit price')
    await change(p,price,'20','lines.0.unit_price')
    step('J21 W051','Choose exclusive tax')
    await wire(p,()=>p.selectOption(rate,tax),c=>Object.hasOwn(c.updates,'lines.0.tax_rate_id'))
    step('J21 W051','Invalid expiry on create')
    await validate(p,false)
    step('J21 W051','Cancel unsaved create exit and save corrected quotation twice')
    await wire(p, () => p.fill(field('expiry-date'),expiry), c=>Object.hasOwn(c.updates,'expiry_date'))
    await p.locator('#quotation-expiry-date-error').waitFor({state:'detached'})
    check(!await p.getAttribute(field('expiry-date'),'aria-invalid') && !await p.getAttribute(field('expiry-date'),'aria-describedby'),
      'Correction clears quotation date error before saving')
    await p.press(field('expiry-date'),'Tab')
    let createDismissed = false
    p.once('dialog', async d => {
      createDismissed = d.type() === 'beforeunload'
      await d.dismiss()
    })
    await p.locator('main a[data-list]').click()
    await waitFrames(p)
    check(createDismissed && here(p) === '/quotations/create' &&
      await p.inputValue(desc) === tag &&
      await p.inputValue('input[name=customer_id]') === customer &&
      await p.inputValue(field('expiry-date')) === expiry &&
      count('quotations') === initial,
      'Dismissing leave prompt on edited create keeps form state and creates no record')
    await p.setViewportSize(mobile)
    await ready(p)
    await mobileSave(p,'44.00')
    await p.locator(save).scrollIntoViewIfNeeded()
    check((await p.locator(save).boundingBox()).height>=44,'Mobile save target at least 44 pixels high')
    // Two synchronous activations exercise the form's saving lock before the response.
    await invoke(p,'saveDraft',()=>p.locator(save).evaluate(el=>{el.click(); el.click()}),true)
    id = identity()
    must(ulid.test(id))
    quote = '/quotations/'+id
    await nav(p,quote)
    persisted('draft',false)
    number = sql('SELECT q.quotation_number '+source)
    must(number && !pageLeakScan.test(number))
    step('J21 W053','Initial detail')
    await verifyDetail(p,false)
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    await p.setViewportSize(desktop)
    step('J21 W050','Visible busy search, empty recovery, filters, row PDF action and Back/focus')
    const missing = 'IJ-NO-MATCH-'+lang
    const find = value=>wire(p,()=>p.fill('#quotations-search',value),c=>c.updates.search===value)
    const busyEl = p.locator('section:has(#quotations-search) .scanner-field [role="status"]')
    const searchIcon = p.locator('section:has(#quotations-search) .scanner-field > svg')
    let releaseBusy, seenBusy
    const seenPromise = new Promise(resolve => { seenBusy = resolve })
    const releasePromise = new Promise(resolve => { releaseBusy = resolve })
    busyGate = { term: missing, hit: false, onSeen: seenBusy, release: releasePromise }
    try {
      const busyResPromise = p.waitForResponse(r => r.request().method() === 'POST' &&
        wireUpdate.test(new URL(r.url()).pathname) &&
        r.request().postDataJSON().components.some(c => c.updates.search === missing))
      await p.fill('#quotations-search', missing)
      await Promise.race([seenPromise,busyResPromise.then(()=>must(false))])
      await busyEl.waitFor({ state: 'visible', timeout: 3000 })
      const busyBox = await busyEl.boundingBox()
      const busyText = (await busyEl.textContent() || '').trim()
      const expectedBusy = lang === 'ar' ? 'جاري البحث...' : 'Searching...'
      check(await busyEl.isVisible() && busyBox && busyBox.width > 0 && busyBox.height > 0 &&
        busyText === expectedBusy && !await searchIcon.isVisible(),
        'Search shows localized visible busy indicator while request is pending',
        { busyText })
      releaseBusy()
      const busyRes = await busyResPromise
      must(busyRes.status() === 200 && !await busyRes.finished())
    } finally {
      releaseBusy()
      busyGate = null
    }
    await ready(p)
    check(!await busyEl.isVisible(), 'Search busy indicator clears after response settles')
    await p.locator('main tbody td[colspan]').waitFor()
    const emptyText = (await p.locator('main tbody td[colspan]').innerText()).trim()
    check(!await p.locator('main [data-row-link]').count() &&
      emptyText === (lang === 'ar' ? 'لم يتم العثور على عروض أسعار' : 'No quotations found'),
      'No rows and localized empty message for missing number')
    await capture(p,'W050-empty')
    const clearSearch = p.locator('section:has(#quotations-search) button[aria-label="' + (lang === 'ar' ? 'مسح البحث' : 'Clear search') + '"]')
    const row = p.locator('#return-quotation-'+id)
    await clearSearch.waitFor()
    await wire(p, () => clearSearch.click(), c => c.updates.search === '')
    await row.waitFor()
    check(await p.inputValue('#quotations-search') === '' &&
      await p.evaluate(() => document.activeElement?.id === 'quotations-search') &&
      await row.isVisible(),
      'Clear search recovers list and returns focus to search input')
    const pendingFilter = async (selector, field, term) => {
      let release
      const hold = new Promise(r => { release = r })
      let seen
      const requested = new Promise(r=>{ seen=r })
      busyGate = { field, term, hit: false, onSeen: seen, release: hold }
      const response = wire(p, () => p.selectOption(selector,term), c => String(c.updates[field]) === term)
      const active = p.locator('section:has(#quotations-search) > [role="status"]')
      try {
        await Promise.race([requested,response.then(()=>must(false))])
        await active.waitFor({ state: 'visible', timeout: 3500 })
        check(busyGate.hit && (await active.innerText()).trim() === (lang === 'ar' ? 'جارٍ التنفيذ…' : 'Working…'),
          'Pending quotation filter is visible and localized: ' + field, {pending:busyGate.hit})
      } finally {
        release()
        busyGate = null
        await response
      }
      check(!await active.isVisible(), 'Quotation filter pending state clears: ' + field)
    }
    await pendingFilter('#quotations-status','statusFilter','expired')
    await p.locator('main tbody td[colspan]').waitFor()
    check(!await p.locator('main [data-row-link]').count(), 'Status filter shows empty state with no rows')
    await wire(p, () => p.selectOption('#quotations-status', 'draft'), c => c.updates.statusFilter === 'draft')
    await row.waitFor()
    check(await row.isVisible(), 'Status filter recovers matching draft row')
    await wire(p, () => p.selectOption('#quotations-status', 'all'), c => c.updates.statusFilter === 'all')
    const filtersToggle = p.locator('section:has(#quotations-search) button[aria-controls]')
    await filtersToggle.click()
    await p.locator('#quotations-customer').waitFor({ state: 'visible' })
    check(await filtersToggle.getAttribute('aria-expanded') === 'true', 'Secondary filter panel opens')
    await pendingFilter('#quotations-customer','customerFilter',customer)
    await row.waitFor()
    check(await row.isVisible(), 'Customer filter retains matching row')
    await wire(p, () => p.selectOption('#quotations-customer', ''), c => c.updates.customerFilter === null || c.updates.customerFilter === '')
    await row.waitFor()
    await filtersToggle.click()
    check(await filtersToggle.getAttribute('aria-expanded') === 'false', 'Secondary filter panel closes cleanly')
    await find(number)
    await row.waitFor()
    const rowPdf = p.locator('main tr[data-row-surface]:has(#return-quotation-'+id+') a[href*="/pdf/quotation/'+id+'"]')
    check(await rowPdf.count() === 1 && await rowPdf.isVisible() &&
      await rowPdf.evaluate(a => a.href) === origin + '/pdf/quotation/' + id + '?locale=' + lang &&
      await rowPdf.getAttribute('target') === '_blank' &&
      (await rowPdf.getAttribute('rel') || '').includes('noopener'),
      'Filtered row exposes localized PDF action in a new tab')
    await capture(p,'W050-filtered')
    await clickLink(p,row,quote)
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    check(await p.inputValue('#quotations-search')===number && await row.isVisible() &&
      new URL(p.url()).hash==='#return-quotation-'+id,'Back restores search and row anchor')
    await clickLink(p,row,quote)
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/quotations'), p.goBack()])
    await ready(p)
    await localized(p)
    await waitFrames(p)
    const rowBackFocus = await p.evaluate(() => document.activeElement?.id || '')
    check(await p.inputValue('#quotations-search') === number && await row.isVisible() &&
      rowBackFocus === 'return-quotation-' + id,
      'Browser Back from detail restores search, row visibility and keyboard focus',
      { focusId: rowBackFocus })
    const edit = p.locator('#edit-quotation-'+id)
    await clickLink(p,edit,quote+'/edit')
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/quotations'), p.goBack()])
    await ready(p)
    await localized(p)
    await waitFrames(p)
    const editBackFocus = await p.evaluate(() => document.activeElement?.id || '')
    check(await p.inputValue('#quotations-search') === number && await edit.isVisible() &&
      editBackFocus === 'edit-quotation-' + id,
      'Browser Back from edit restores search, edit action visibility and keyboard focus',
      { focusId: editBackFocus })
    await clickLink(p,edit,quote+'/edit')
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    persisted('draft',false)
    step('J21 W052','Discard unsaved edit via leave prompt')
    await clickLink(p,edit,quote+'/edit')
    await p.fill(field('expiry-date'),extended)
    let editAccepted = false
    p.once('dialog', async d => {
      editAccepted = d.type() === 'beforeunload'
      await d.accept()
    })
    await Promise.all([nav(p,'/quotations'), p.locator('main a[data-list]').click()])
    check(editAccepted,'Accepting leave prompt discards unsaved edit and returns to list')
    persisted('draft',false)
    await clickLink(p,edit,quote+'/edit')
    step('J21 W052','Edit persisted quotation')
    check(await p.inputValue(desc)===tag && await p.inputValue(rate)===tax &&
      await p.inputValue(field('document-locale'))===doc && await p.inputValue(field('expiry-date'))===expiry &&
      await p.inputValue(field('currency-code'))==='USD','Draft fields reloaded')
    await validate(p,true)
    await wire(p, () => p.fill(field('expiry-date'),extended), c=>Object.hasOwn(c.updates,'expiry_date'))
    await p.locator('#quotation-expiry-date-error').waitFor({state:'detached'})
    check(!await p.getAttribute(field('expiry-date'),'aria-invalid') && !await p.getAttribute(field('expiry-date'),'aria-describedby'),
      'Correction clears quotation date error before saving')
    await change(p,price,'25','lines.0.unit_price')
    let editDismissed = false
    p.once('dialog', async d => {
      editDismissed = d.type() === 'beforeunload'
      await d.dismiss()
    })
    await p.locator('main a[data-list]').click()
    await waitFrames(p)
    check(editDismissed && here(p) === quote + '/edit' &&
      await p.inputValue(field('expiry-date')) === extended &&
      await p.inputValue(price) === '25',
      'Dismissing leave prompt on edited draft keeps form values intact')
    persisted('draft',false)
    await capture(p,'W052-edited')
    await mobileSave(p,'55.00')
    await p.setViewportSize(desktop)
    await ready(p)
    await invoke(p,'saveDraft',()=>p.keyboard.press('Control+s'),true)
    await nav(p,quote)
    persisted('draft',true)
    step('J21 W053','Verify detail, print/PDF output, share visibility, send, accept and convert once')
    await verifyDetail(p,true)
    const shareManageText = lang === 'ar' ? 'المشاركة الآمنة' : 'Secure sharing'
    const shareHistoryText = lang === 'ar' ? 'سجل الروابط والخيارات المتقدمة' : 'Link history and advanced options'
    const noSharesText = lang === 'ar' ? 'لا توجد روابط سابقة.' : 'No previous share links.'
    const sharesBefore = count('public_shares')
    const printPath = '/pdf/quotation/'+id
    const printUrl = origin + printPath + '?locale=' + lang + '&format=print'
    const pdfUrl = origin + printPath + '?locale=' + lang
    const checkDocActions = async () => {
      const printLink = p.locator('main a[href*="' + printPath + '"][href*="format=print"]')
      const pdfLink = p.locator('main a[href="' + pdfUrl + '"]')
      check(await printLink.count() === 1 && await printLink.isVisible() &&
        await printLink.evaluate(a => a.href) === printUrl &&
        await printLink.getAttribute('target') === '_blank' &&
        (await printLink.getAttribute('rel') || '').includes('noopener') &&
        await pdfLink.count() === 1 && await pdfLink.isVisible() &&
        await pdfLink.getAttribute('target') === '_blank' &&
        (await pdfLink.getAttribute('rel') || '').includes('noopener'),
        'Localized print and PDF actions target this quotation in a new tab')
      return printLink
    }
    const draftPrintLink = await checkDocActions()
    check(!await p.locator('button[wire\\:click="toggleReview"]').count() &&
      !await p.locator('main section h2', { hasText: shareManageText }).count(),
      'Share manager is hidden while quotation is draft')
    const [tab, printRes] = await Promise.all([
      p.waitForEvent('popup'),
      p.context().waitForEvent('response', { predicate: r => r.url() === printUrl && r.request().isNavigationRequest(), timeout: 15000 }),
      draftPrintLink.click()
    ])
    try {
      await tab.waitForLoadState('domcontentloaded')
      const printHeaders = printRes.headers()
      const printBody = await tab.locator('body').innerText()
      check(tab.url() === printUrl && printRes.status() === 200 &&
        /private/.test(printHeaders['cache-control'] || '') &&
        /no-store/.test(printHeaders['cache-control'] || '') &&
        printHeaders['referrer-policy'] === 'no-referrer' &&
        printHeaders['x-content-type-options'] === 'nosniff' &&
        /noindex/.test(printHeaders['x-robots-tag'] || ''),
        'Authorized print preview is successful, private, non-cacheable and non-indexed')
      check(await tab.locator('html[lang="' + lang + '"][dir="' + (lang === 'ar' ? 'rtl' : 'ltr') + '"] #document-print').isVisible() &&
        [number, tag, 'USD', '55.00'].every(t => printBody.includes(t)) &&
        !pageLeakScan.test(printBody),
        'Authorized print preview shows localized control, quotation identity, amount and no leaks')
      const print = tab.locator('#document-print')
      check((await print.innerText()).trim()===(lang==='ar'?'طباعة':'Print'),'Localized print command')
      await tab.evaluate(()=>{
        window.__quotationPrintEvents = 0
        window.addEventListener('beforeprint',()=>window.__quotationPrintEvents++)
      })
      await print.click()
      await tab.waitForFunction(()=>window.__quotationPrintEvents>0)
      check(await tab.evaluate(()=>window.__quotationPrintEvents===1) && tab.url()===printUrl,
        'One click triggers the local browser beforeprint event for this document')
    } finally {
      await tab.close()
    }
    must(local(new URL(pdfUrl)))
    const pdfRes = await p.request.get(pdfUrl, { maxRedirects: 0 })
    const pdfBuf = await pdfRes.body()
    const pdfHeaders = pdfRes.headers()
    check(pdfRes.status() === 200 &&
      /application\/pdf/i.test(pdfHeaders['content-type'] || '') &&
      /^inline;/i.test(pdfHeaders['content-disposition'] || '') &&
      /private/.test(pdfHeaders['cache-control'] || '') &&
      /no-store/.test(pdfHeaders['cache-control'] || '') &&
      pdfHeaders['referrer-policy'] === 'no-referrer' &&
      pdfHeaders['x-content-type-options'] === 'nosniff' &&
      pdfBuf.length > 100 && pdfBuf.subarray(0, 5).toString() === '%PDF-',
      'Authorized PDF response is private inline PDF with valid magic header',
      { bytes: pdfBuf.length })
    await capture(p,'W053-draft')
    const button = method=>p.locator('button[wire\\:click="'+method+'"]')
    const transition = async (method,status,next) => {
      step('J21 W053','Transition to '+status)
      if (method!=='markAsSent') p.once('dialog',d=>d.type()==='confirm'?d.accept():d.dismiss())
      await invoke(p,method,()=>button(method).click(),!next)
      if (next) await button(next).waitFor()
      persisted(status,true)
    }
    check(!await button('convertToInvoice').count(),'Draft cannot convert')
    await transition('markAsSent','sent','markAsAccepted')
    await transition('markAsAccepted','accepted','convertToInvoice')
    const snapshots = ()=>sql('SELECT q.customer_snapshot,q.company_snapshot '+source)
    const accepted = snapshots()
    step('J21 W053','Read-only share visibility and preview without creating a link')
    const reviewBtn = p.locator('button[wire\\:click="toggleReview"]')
    const createShareBtn = p.locator('button[wire\\:click="create"]')
    const shareSection = p.locator('main section:has(button[wire\\:click="toggleReview"])')
    check(await shareSection.locator('h2', { hasText: shareManageText }).isVisible() &&
      await reviewBtn.isVisible() && await createShareBtn.isVisible() &&
      !await p.locator('main a[href^="mailto:"], main a[href*="wa.me"]').count(),
      'Accepted quotation shows share controls with no external messaging links')
    await invokeShare(p, 'toggleReview', () => reviewBtn.click())
    const reviewFrame = shareSection.locator('iframe[sandbox=""][referrerpolicy="no-referrer"]')
    await reviewFrame.waitFor({ state: 'visible' })
    const srcdoc = await reviewFrame.getAttribute('srcdoc') || ''
    check(!/<script(?:\s|>)/i.test(srcdoc) && [number, '55.00', 'USD'].every(t => srcdoc.includes(t)) &&
      !/dev_ui_tester|SQLSTATE|APP_DEBUG|Whoops|stack trace|\/(?:home|tmp|var|vendor)\/|\.php:\d/i.test(srcdoc),
      'Read-only share preview renders sandboxed iframe with matching quotation data and no leaks')
    await invokeShare(p, 'toggleReview', () => reviewBtn.click())
    check(!await shareSection.locator('iframe').count(), 'Closing share preview removes sandboxed iframe')
    const shareDetails = shareSection.locator('details[id$="-history"]')
    const historySummary = shareDetails.locator('> summary')
    check((await historySummary.innerText()).includes(shareHistoryText), 'Share history toggle matches locale')
    armedShare = 'loadHistory'
    shareHistoryAllowed = true
    try {
      await wire(p, () => historySummary.click(), c => c.calls.some(a => a.method === 'loadHistory'))
      await shareSection.getByText(noSharesText).waitFor()
      check(await shareSection.getByText(noSharesText).isVisible(), 'Share history opens read-only with no prior links')
      await historySummary.click()
      check(!await shareDetails.evaluate(el => el.open), 'Share history closes cleanly')
    } finally {
      shareHistoryAllowed = false
      armedShare = null
    }
    check(count('public_shares') === sharesBefore, 'Read-only share checks created no public share record')
    await capture(p,'W053-accepted')
    p.once('dialog',d=>d.dismiss())
    await button('convertToInvoice').click()
    check(count('sales_invoices')===invoices && await button('convertToInvoice').isVisible(),
      'Cancelled confirmation created no invoice')
    await transition('convertToInvoice','converted')
    const linked = `FROM sales_invoices i JOIN quotations q ON q.id=i.quotation_id AND q.company_id=i.company_id
      WHERE q.company_id=${co} AND q.public_id='${id}'`
    const invoice = sql('SELECT i.public_id '+linked)
    must(ulid.test(invoice))
    await nav(p,'/invoices/'+invoice+'/edit')
    await go(p,quote)
    await ready(p)
    check(count('sales_invoices')===invoices+1 && snapshots()===accepted && sql(`SELECT COUNT(*) ${linked}
      AND q.converted_to_invoice_id=i.id AND i.status='draft' AND i.invoice_number IS NULL
      AND i.customer_id=q.customer_id AND i.document_locale=q.document_locale AND i.currency_code=q.currency_code
      AND i.exchange_rate=q.exchange_rate AND i.grand_total_currency=55 AND i.grand_total_base=192.5
      AND i.customer_snapshot=q.customer_snapshot AND i.company_snapshot=q.company_snapshot
      AND (SELECT COUNT(*) FROM sales_invoice_lines WHERE sales_invoice_id=i.id)=1
      AND EXISTS (SELECT 1 FROM sales_invoice_lines WHERE sales_invoice_id=i.id AND company_id=${co}
        AND item_description='${tag}' AND quantity=2 AND unit_price=25 AND tax_rate_snapshot=10 AND line_tax=5 AND line_total=55)`)==='1',
      'Single linked unnumbered invoice draft with accepted snapshots and exact economics')
    await checkDocActions()
    check(await shareSection.isVisible() && count('public_shares') === sharesBefore,
      'Converted quotation retains print, PDF and share controls with zero new shares')
    check(!await button('convertToInvoice').count() && await p.locator('main a[href$="/invoices/'+invoice+'"]').count()>0 &&
      baseline===economic(),'Reload links invoice without repeat conversion, stock movements or journals')
    await capture(p,'W053-converted')
    ownerComplete = true
    step('W052','Converted quotation cannot reopen for editing')
    await go(p,quote+'/edit',400)
    check(!await p.locator(field('customer-id')).count(),'Converted quotation has no editable form')
    persisted('converted',true)
    nonDraftChecked = true
  })

  const drafts = sql(`SELECT public_id,quotation_number FROM quotations WHERE company_id=${co}
    AND customer_id=${customer} AND status='draft' ORDER BY created_at DESC,id DESC`).split('\n')
  const [deepId,deepNumber] = (drafts[69]||'').split('\t')
  await withContext('Filtered long register','W050 W053',async (p,finishSetup)=>{
    await login(p)
    finishSetup()
    step('W050','Second page with combined filters')
    check(drafts.length===80 && ulid.test(deepId) && !!deepNumber,'Expected eighty canonical customer drafts')
    const search = '?q=CUST-BASE&status=draft&customer='+customer
    await go(p,'/quotations'+search,200,'/quotations')
    await ready(p)
    const rows = p.locator('main tbody [data-row-link]')
    const deep = p.locator('#return-quotation-'+deepId)
    check(await rows.count()===50 && !await deep.count(),'First page excludes selected second-page quotation')
    const next = p.locator('.table-pagination button[wire\\:click^="nextPage"]')
    await invoke(p,'nextPage',()=>next.click())
    await deep.waitFor()
    const filtered = async () => {
      const query = new URL(p.url()).searchParams
      check(query.get('page')==='2' && query.get('q')==='CUST-BASE' && query.get('status')==='draft' &&
        query.get('customer')===customer && await p.inputValue('#quotations-search')==='CUST-BASE' &&
        await p.inputValue('#quotations-status')==='draft' && await p.inputValue('#quotations-customer')===customer &&
        await rows.count()===30 && await rows.nth(19).getAttribute('id')==='return-quotation-'+deepId &&
        (await deep.innerText()).includes(deepNumber),'Combined filter values, page and exact row match database order')
    }
    await filtered()
    const position = () => deep.evaluate(el=>{
      const r = el.getBoundingClientRect()
      return {y:scrollY,top:r.top,focused:document.activeElement===el,
        clear:r.top>=0 && r.bottom<=innerHeight && el.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2))}
    })
    await deep.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}))
    await waitFrames(p)
    const before = await position()
    check(before.y>300 && before.clear,'Deep row starts visible after substantial scroll',before)
    step('W050 W053','Browser Back to deep filtered result')
    const dest = '/quotations/'+deepId
    await clickLink(p,deep,dest)
    check((await p.locator('main h1').innerText()).includes(deepNumber),'Deep row opens the corresponding detail')
    await Promise.all([nav(p,'/quotations'),p.goBack()])
    await waitFrames(p)
    await filtered()
    const after = await position()
    check(after.clear && after.focused && Math.abs(after.y-before.y)<=2 && Math.abs(after.top-before.top)<=2,
      'Browser Back restores keyboard focus and scroll within two CSS pixels',{before,after})
    step('W050 W053','In-app Back to deep filtered result')
    await clickLink(p,deep,dest)
    await clickLink(p,p.locator('main a[data-list]'),'/quotations')
    await waitFrames(p)
    await filtered()
    const anchor = await position()
    check(new URL(p.url()).hash==='#return-quotation-'+deepId && anchor.clear && anchor.y>300,
      'In-app Back lands on the unobscured originating quotation',anchor)
    longComplete = true
  })

  reader = true
  await withContext('Quote view only','W050 W051 W052 W053',async (p,finishSetup)=>{
    await login(p,session.user.viewOnly.email,session.user.viewOnly.password)
    finishSetup()
    must(ulid.test(deepId) && ulid.test(id) && !!number)
    step('W050','Quote viewer list actions')
    await go(p,'/quotations?status=draft&page=2',200,'/quotations')
    await ready(p)
    await localized(p)
    const link = p.locator('#return-quotation-'+deepId)
    check(await link.isVisible() && !await p.locator('main a[href$="/quotations/create"], main a[href$="/edit"], main a[href*="/pdf/quotation/"], main a[href*="/customers/"]').count(),
      'Viewer sees draft rows without create, edit, PDF or customer navigation')
    step('W053','Quote viewer draft and converted detail')
    await clickLink(p,link,'/quotations/'+deepId)
    const restricted = async () => check(!await p.locator('main a[href$="/edit"],main a[href*="/pdf/quotation/"],main a[href*="/invoices/"],main a[href*="/customers/"],main button[wire\\:click],main [wire\\:snapshot*="financial-share-manager"]').count(),
      'No edit, lifecycle, invoice, party, private document or share controls')
    check((await p.locator('main h1').innerText()).includes(deepNumber),'View-only draft identity')
    await restricted()
    await go(p,quote)
    await ready(p)
    await localized(p)
    await verifyDetail(p,true)
    await restricted()
    for (const [key,path] of [['W051','/quotations/create'],['W052','/quotations/'+deepId+'/edit']]) {
      step(key,'View permission alone denies form')
      await go(p,path,403)
      check(!await p.locator(field('customer-id')).count() && !(await p.content()).includes(deepNumber),
        'Direct form access denied with no editor or draft identity')
    }
    step('W053','View permission alone denies print and PDF')
    for (const suffix of ['&format=print','']) {
      const url = new URL('/pdf/quotation/'+id+'?locale='+lang+suffix,origin)
      must(local(url))
      const res = await p.request.get(url.href,{maxRedirects:0})
      const bytes = await res.body()
      check(res.status()===403 && bytes.subarray(0,5).toString()!=='%PDF-' &&
        ![tag,number,'55.00','192.50','document-print'].some(t=>bytes.includes(t)),
        'View-only role receives no document content',{http:res.status(),format:suffix?'print':'pdf'})
    }
    persisted('converted',true)
    viewerComplete = true
  })
  await withContext('Stock-only user','J21 W050 W051 W052 W053',async (p,finishSetup)=>{
    await login(p,session.user.reader.email,session.user.reader.password)
    finishSetup()
    const routes = [['W050','/quotations'],['W051','/quotations/create']]
    if (quote && number) routes.push(['W052',quote+'/edit'],['W053',quote])
    else for (const key of ['W052','W053']) {
      output[key].exceptions.push('Restricted record checks unavailable because owner did not establish a quotation.')
      output[key].status = 'FAIL'
    }
    for (const [key,url] of routes) {
      step('J21 '+key,'Restricted role '+key)
      await go(p,url,403)
      const body = await p.content()
      check(!body.includes(tag) && (!number || !body.includes(number)) &&
        !await p.locator('#quotation-customer-id').count(),'No quotation content or form returned')
    }
    if (quote && number && id) {
      step('J21 W053','Restricted role print denial')
      const deniedPrint = '/pdf/quotation/'+id+'?locale='+lang+'&format=print'
      await go(p, deniedPrint, 403, '/pdf/quotation/'+id)
      const printDeniedBody = await p.content()
      check(!printDeniedBody.includes(tag) && !printDeniedBody.includes(number) &&
        !printDeniedBody.includes('55.00') && !printDeniedBody.includes('192.50') &&
        !await p.locator('#document-print').count(),
        'Restricted role print preview denied with no quotation content')
      step('J21 W053','Restricted role PDF denial')
      const deniedPdfUrl = origin + '/pdf/quotation/'+id+'?locale='+lang
      must(local(new URL(deniedPdfUrl)))
      const deniedPdf = await p.request.get(deniedPdfUrl, { maxRedirects: 0 })
      const deniedPdfBuf = await deniedPdf.body()
      const deniedPdfText = deniedPdfBuf.toString('utf8')
      check(deniedPdf.status() === 403 &&
        deniedPdfBuf.subarray(0, 5).toString() !== '%PDF-' &&
        !deniedPdfText.includes(tag) && !deniedPdfText.includes(number) &&
        !deniedPdfText.includes('55.00') && !deniedPdfText.includes('192.50'),
        'Restricted role PDF denied with no document bytes or quotation content')
      stockComplete = true
    }
  })
  const clean = output.runs.length===4 && output.runs.every(r=>!r.blocked && !r.runtimeErrors)
  const full = clean && ownerComplete && stockComplete
  end('J21',full?'PASS':'PARTIAL','Double activation and one linked draft checked on completion. No simultaneous request or lost-response replay.')
  end('W050 W053',full && longComplete && viewerComplete?'PASS':'PARTIAL')
  end('W051',full && viewerComplete?'PASS':'PARTIAL')
  end('W052',full && viewerComplete && nonDraftChecked?'PASS':'PARTIAL')
  output.coverage = {nonDraftChecked,ownerComplete,longComplete,viewerComplete,stockComplete,clean}
  flush()
}
async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'quotation-final')
  const outDir = 'quotation-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) && candidate === '521f43c069cb157e7d5a8aae00843eb814bcb091' ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J21 quotation',
    desktop,
    mobile,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    authFixturesApplied: false,
    safety: 'Synthetic disposable ReleaseUi data only. Only sanitized assertions and main regions exported.',
    locales: {},
    executedWithoutErrors: false
  }
  for (const lang of ['ar', 'en']) {
    const row = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', runs: [], frames: {} }
    for (const key of ids) row[key] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
  }
  const flush = () => {
    const payload = JSON.stringify(results, null, 2) + '\n'
    must(!secretScan.test(payload))
    fs.writeFileSync(path.join(outDir, 'results.json'), payload, { mode: 0o600 })
  }
  flush()

  let browser
  try {
    must(validCandidate !== null)
    const session = loadSession()
    results.authFixturesApplied = true
    const auditFn = require('./checks/audit.cjs')
    browser = await require('./browser.cjs')()
    for (const lang of ['ar', 'en']) {
      await runLocale(browser, session, auditFn, lang, outDir, results, flush)
    }
    const allRows = Object.values(results.locales).flatMap(l => ids.map(id => l[id]))
    results.totals = {
      assertions: allRows.reduce((acc, r) => acc + r.assertions.length, 0),
      failures: allRows.filter(r => r.status === 'FAIL').length,
      unrun: allRows.filter(r => r.status === 'NOT_RUN').length,
      partial: allRows.filter(r => r.status === 'PARTIAL').length
    }
    results.executedWithoutErrors = !results.totals.partial && !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(l => l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    const line = Array.from((err.stack||'').matchAll(/quotation\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>1)[0]||null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

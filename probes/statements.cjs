'use strict'

// Independent scoped verification harness for web #152 Ink & Jade:
// - J22: Historical trade debt (authorized opening item for customer & vendor,
//        statement inspection, correct direction & dates, zero sales/expense/stock effect)
// - J23: Multi-currency customer & supplier statements, collection/payment with partial
//        allocation + unallocated credit/advance, separate currencies, invoice remainder
//        and account balance shown independently.
//
// Run on a disposable ReleaseUi loopback session after synthetic-fixtures.patch
// and statements-fixtures.patch are applied:
//   CANDIDATE=<40-hex-sha> node statements.cjs statements-final
// Never point at a shared or hosted environment.

const fs = require('node:fs')
const path = require('node:path')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1250, height: 900 }
const phone = { width: 390, height: 844 }
const sizes = [desktop, phone]
const sha40 = /^[0-9a-f]{40}$/
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const isoDate = /^\d{4}-\d\d-\d\d$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const readOnlyWire = new Set(['$set', '$commit', '$refresh', '$toggle'])
const openingWire = new Set([...readOnlyWire, 'addAdditionalLine', 'removeAdditionalLine', 'save', 'postOpeningBalance'])
const paymentWire = new Set([...readOnlyWire, 'recalculateAllocations', 'autoAllocate', 'payRemaining', 'useFullBalance', 'save'])
const authPosts = new Set(['/login', '/logout', '/locale'])
const errHeading = {
  403: { ar: 'غير مسموح بالوصول', en: 'Access denied' },
  404: { ar: 'الصفحة غير موجودة', en: 'Page not found' }
}

const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}|dev_ui_tester|AgyRel!|StmtQa!/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester|AgyRel!|StmtQa!/i

const read = file => fs.readFileSync(file, 'utf8')
const must = ok => { if (!ok) throw new Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
const clean = s => String(s || '').trim().replace(/\s+/g, ' ')
const sqlStr = v => "'" + String(v).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'"
const exact = s => {
  const str = String(s).trim()
  assert.match(str, /^-?\d+(?:\.\d+)?$/)
  return str.includes('.') ? str.replace(/0+$/, '').replace(/\.$/, '') : str
}
const shiftIsoDate = (dateStr, days) => {
  assert.match(dateStr, isoDate)
  const [y, m, d] = dateStr.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + days))
  return dt.toISOString().slice(0, 10)
}

const localeSpecs = {
  ar: {
    dir: 'rtl',
    browserLocale: 'ar-PS',
    j22CustomerAmount: '245.50',
    j22VendorAmount: '120.00',
    j22VendorCarrying: '444.00',
    j22CustomerRef: 'HIST-AR-C22',
    j22VendorRef: 'HIST-AR-V22',
    j22CustomerNote: 'دين سابق تجريبي J22 للزبون',
    j22VendorNote: 'دين سابق تجريبي J22 للمورد',
    customerOwesCard: 'لنا على الزبون',
    vendorOwesCard: 'علينا للمورّد',
    customerOwesStmt: 'لنا عند العميل',
    vendorOwesStmt: 'علينا للمورّد',
    openingType: 'رصيد افتتاحي',
    customerOpeningLink: 'تسجيل دين سابق على الزبون',
    vendorOpeningLink: 'تسجيل دين سابق علينا للمورّد'
  },
  en: {
    dir: 'ltr',
    browserLocale: 'en-GB',
    j22CustomerAmount: '265.75',
    j22VendorAmount: '135.00',
    j22VendorCarrying: '499.50',
    j22CustomerRef: 'HIST-EN-C22',
    j22VendorRef: 'HIST-EN-V22',
    j22CustomerNote: 'Synthetic J22 customer opening debt',
    j22VendorNote: 'Synthetic J22 supplier opening debt',
    customerOwesCard: 'Customer owes us',
    vendorOwesCard: 'We owe the supplier',
    customerOwesStmt: 'This customer owes us',
    vendorOwesStmt: 'We owe the supplier',
    openingType: 'Opening balance',
    customerOpeningLink: 'Record what the customer already owes',
    vendorOpeningLink: 'Record what we already owe the supplier'
  }
}

function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    assert.equal(hits.length, 1)
    return hits[0][1]
  }
  assert(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin)
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  assert.equal(path.dirname(root), __dirname)
  assert.match(path.basename(root), /^session\.[a-zA-Z0-9]{8}$/)
  assert.match(path.basename(dir), /^release_ui_[a-f0-9]{16}$/)
  assert.equal(fs.realpathSync(dir), dir)
  const owned = file => {
    const stat = fs.lstatSync(file)
    assert.equal(stat.uid, process.getuid())
    assert.equal(stat.mode & 0o077, 0)
    return stat
  }
  assert(owned(dir).isDirectory())
  const privateJSON = file => {
    assert(owned(file).isFile())
    return JSON.parse(read(file))
  }
  const state = privateJSON(path.join(dir, 'state.json'))
  const schema = get('SCHEMA')
  assert.match(schema, /^accounting_p8_tmp_[a-f0-9]{12}$/)
  assert.equal(state.app_url, origin)
  assert.equal(state.port, 8088)
  assert.equal(state.schema, schema)
  assert.equal(state.state_dir, dir)
  assert.equal(state.credential_file, path.join(dir, 'credentials.json'))
  const pid = get('SERVER_PID')
  assert(/^[1-9]\d*$/.test(pid) && pid === String(state.server_pid))

  const verifyServer = () => {
    assert.equal(fs.realpathSync(`/proc/${pid}/cwd`), path.join(__dirname, 'app/public'))
    assert.deepEqual(
      read(`/proc/${pid}/cmdline`).split('\0').slice(1, 4),
      ['-S', '127.0.0.1:8088', path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php')]
    )
  }
  verifyServer()

  const creds = privateJSON(state.credential_file)
  assert(creds.email === state.user_email && /^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(creds.email))
  const restricted = creds.statements_qa?.restricted
  assert(restricted && typeof restricted.email === 'string' && restricted.email.endsWith('@example.test'))
  assert(typeof restricted.secret === 'string' && restricted.secret.length >= 16)

  const company = Number(state.fixtures.company_id)
  assert(Number.isInteger(company) && company > 0)
  const q = state.fixtures.statements_qa
  assert(q && q.has_restricted === true && q.locales?.ar && q.locales?.en)
  for (const id of [q.ils_cash_id, q.usd_cash_id, q.product_id, q.warehouse_id]) {
    assert(/^[1-9]\d*$/.test(String(id)))
  }
  assert.match(q.doc_date, isoDate)
  assert.match(q.due_date, isoDate)
  assert.equal(exact(q.usd_rate), '3.7')
  for (const lang of ['ar', 'en']) {
    const l = q.locales[lang]
    assert.match(l.j22_customer.public_id, ulid)
    assert.match(l.j22_vendor.public_id, ulid)
    assert.match(l.j23_customer.public_id, ulid)
    assert.match(l.j23_vendor.public_id, ulid)
    assert.match(l.j23_customer.ils_invoice.public_id, ulid)
    assert.match(l.j23_customer.usd_invoice.public_id, ulid)
    assert.match(l.j23_vendor.ils_purchase.public_id, ulid)
    assert.match(l.j23_vendor.usd_purchase.public_id, ulid)
  }

  const base = process.env.MARIADB_ROOT
  assert(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket())
  const sql = query => {
    verifyServer()
    assert(/^\s*SELECT\b/i.test(query) && !query.includes(';'))
    return execFileSync(
      path.join(base, 'bin/mariadb'),
      [
        '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', schema,
        '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'
      ],
      {
        encoding: 'utf8',
        timeout: 12000,
        stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') }
      }
    ).trimEnd()
  }

  const verifyDb = () => {
    assert.equal(sql('SELECT @@datadir,@@port,DATABASE()'), `${root}/data/\t3342\t${schema}`)
    assert.equal(
      sql(`SELECT COUNT(*) FROM money_accounts WHERE company_id=${company} AND id=${q.usd_cash_id} AND currency_code='USD' AND is_active=1`),
      '1'
    )
    assert.equal(
      sql(`SELECT COUNT(*) FROM money_accounts WHERE company_id=${company} AND id=${q.ils_cash_id} AND currency_code='ILS' AND is_active=1`),
      '1'
    )
  }
  verifyDb()

  const counts = () => {
    const tables = [
      'opening_trade_items',
      'sales_invoices',
      'sales_invoice_lines',
      'purchases',
      'purchase_lines',
      'expenses',
      'stock_movements',
      'customer_payments',
      'customer_payment_allocations',
      'vendor_payments',
      'vendor_payment_allocations',
      'posting_batches',
      'posting_lines'
    ]
    const values = sql('SELECT ' + tables.map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${company})`).join(',')).split('\t')
    assert.equal(values.length, tables.length)
    return Object.fromEntries(tables.map((t, i) => {
      assert.match(values[i], /^\d+$/)
      return [t, Number(values[i])]
    }))
  }

  const diffCounts = (before, after) =>
    Object.fromEntries(Object.keys(before).map(k => [k, after[k] - before[k]]))

  return { company, creds, restricted, q, sql, verifyServer, verifyDb, counts, diffCounts }
}

function mayRequest(request, pageUrl, gate) {
  const u = new URL(request.url())
  if (!local(u)) return false
  if (['GET', 'HEAD'].includes(request.method())) return true
  if (request.method() !== 'POST') return false
  const page = new URL(pageUrl)
  if (!local(page)) return false
  if (authPosts.has(u.pathname)) {
    return gate.allowAuth === true
  }
  if (!wireUpdate.test(u.pathname)) return false
  let body
  try { body = request.postDataJSON() } catch { return false }
  const components = body?.components
  if (!Array.isArray(components) || !components.length) return false
  const calls = components.flatMap(c => (c.calls || []).map(call => call.method))

  if (gate.mode === 'readonly') {
    if (calls.length === 1 && calls[0] === '__dispatch' && components.length === 1) {
      const component = components[0]
      const [event, payload] = component.calls[0].params
      // Updating the customer statement range notifies the scoped share preview.
      return JSON.parse(component.snapshot).memo.name === 'financial-share-manager' &&
        Object.keys(component.updates).length === 0 && payload.subjectType === 'customer_statement' &&
        ulid.test(payload.publicId) && page.pathname === '/customers/' + payload.publicId + '/statement' &&
        /^[1-9][0-9]*$/.test(String(payload.subjectId)) &&
        event === 'customer-statement-dates-updated.customer_statement.' + payload.subjectId &&
        isoDate.test(payload.fromDate) && isoDate.test(payload.toDate)
    }
    return calls.every(m => readOnlyWire.has(m))
  }
  if (gate.mode === 'opening') {
    if (page.pathname !== '/accounting/opening-balances/trade') return false
    if (!calls.includes('save') && !calls.includes('postOpeningBalance')) {
      return calls.every(m => openingWire.has(m))
    }
    if (components.length !== 1 || calls.length !== 1) return false
    if (gate.allowInvalid) {
      gate.allowInvalid = false
      return true
    }
    if (!gate.armed || gate.sent || gate.blocked) return false
    gate.sent = true
    gate.armed = false
    return true
  }
  if (gate.mode === 'payment') {
    if (page.pathname !== gate.expectedPath) return false
    if (!calls.includes('save')) {
      return calls.every(m => paymentWire.has(m))
    }
    if (!gate.armed || gate.sent || gate.blocked || components.length !== 1 || calls.filter(m=>m==='save').length !== 1 || !calls.every(m=>m==='save'||readOnlyWire.has(m))) return false
    gate.sent = true
    gate.armed = false
    return true
  }
  return false
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const ar = lang === 'ar'
  const spec = localeSpecs[lang]
  const fx = session.q.locales[lang]
  const out = results.locales[lang]
  const gate = { mode: 'readonly', allowAuth: true, allowInvalid: false, armed: false, sent: false, blocked: 0, expectedPath: '' }
  let stage = 'init'
  let faults = 0
  const receiptIds = []
  const vendorPaymentIds = []
  let currentJourney = 'J22'

  const recordCheck = (ok, label, meta = {}) => {
    out[currentJourney].assertions.push({ stage, check: label, ok: !!ok, ...meta })
    if (!ok) out[currentJourney].status = 'FAIL'
    must(ok)
  }

  const newContext = () => browser.newContext({
    viewport: desktop,
    hasTouch: true,
    deviceScaleFactor: 1,
    locale: spec.browserLocale,
    timezoneId: 'Asia/Hebron',
    colorScheme: 'light',
    reducedMotion: 'reduce',
    serviceWorkers: 'block',
    acceptDownloads: false
  })

  async function withContext(label, fn) {
    stage = label
    let ctx
    let p
    const startBlocked = gate.blocked
    const startFaults = faults
    try {
      session.verifyServer()
      session.verifyDb()
      ctx = await newContext()
      p = await ctx.newPage()
      p.setDefaultTimeout(20000)
      p.setDefaultNavigationTimeout(25000)
      await ctx.route('**/*', async route => {
        try {
          const req = route.request()
          if (mayRequest(req, p.url(), gate)) {
            if (req.method() === 'POST') session.verifyServer()
            return await route.continue()
          }
        } catch {}
        // Record operation labels only, without form data, URLs, IDs or headers.
        const rejected = route.request()
        const event = { stage, mode:gate.mode, armed:gate.armed, sent:gate.sent, wire:wireUpdate.test(new URL(rejected.url()).pathname), expected:new URL(p.url()).pathname === gate.expectedPath }
        if(event.wire)try{
          const components = rejected.postDataJSON().components
          event.components=components.length
          event.methods=components.flatMap(c=>c.calls.map(k=>/^[a-zA-Z_$]{1,32}$/.test(k.method)?k.method:'other'))
        }catch{}
        ;(out.denied ||= []).push(event)
        gate.blocked++
        return route.abort('blockedbyclient').catch(() => {})
      })
      await ctx.routeWebSocket('**/*', ws => { gate.blocked++; ws.close() })
      p.on('pageerror', () => { faults++ })
      p.on('dialog', async d => {
        if (d.type() === 'beforeunload') return d.accept()
        faults++
        return d.dismiss()
      })
      await fn(p)
      recordCheck(gate.blocked === startBlocked && faults === startFaults, 'Zero blocked requests and page errors', {
        blockedDelta: gate.blocked - startBlocked,
        pageErrorsDelta: faults - startFaults
      })
    } catch (error) {
      const line = /statements\.cjs:(\d+):/.exec(error.stack || '')?.[1] || null
      out[currentJourney].status = 'FAIL'
      out.errors.push({
        journey: currentJourney,
        stage,
        line: line ? Number(line) : null,
        blocked: gate.blocked - startBlocked,
        pageErrors: faults - startFaults,
        reason: error.name === 'TimeoutError' ? 'timeout' : error.name === 'AssertionError' ? 'mismatch' : 'step failed'
      })
      console.log(`WARNING ${lang} ${currentJourney} ${stage.replace(/\s+/g, '_')} line=${line ?? 0}`)
      process.exitCode = 1
    } finally {
      gate.armed = false
      gate.allowInvalid = false
      if (ctx) await ctx.close().catch(() => {})
      flush()
    }
  }

  const here = p => {
    const u = new URL(p.url())
    assert(local(u))
    return u.pathname
  }
  const frames = async p => {
    await p.evaluate(async () => {
      await document.fonts.ready
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => done())))
    })
  }
  const mounted = async (p, checkLocale = true) => {
    if (checkLocale) {
      await p.locator(`html[lang="${lang}"][dir="${spec.dir}"]`).waitFor()
    }
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await frames(p)
  }
  const goto = async (p, route, status = 200, expectedPath = route.split('?')[0], checkLocale = true) => {
    const res = await p.goto(origin + route, { waitUntil: 'domcontentloaded' })
    assert.equal(res.status(), status)
    assert.equal(here(p), expectedPath)
    if (status === 200) await mounted(p, checkLocale)
    return res
  }
  const ensureLocale = async p => {
    if (await p.locator('html').getAttribute('lang') !== lang) {
      const btn = p.locator(`form.app-locale-switch:has(input[value="${lang}"]) button[type="submit"], form[action$="/locale"]:has(input[value="${lang}"]) button[type="submit"]`).first()
      await btn.waitFor()
      const [response] = await Promise.all([
        p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/locale'),
        p.waitForEvent('domcontentloaded'),
        btn.click()
      ])
      assert.equal(response.status(), 302)
    }
    await p.locator(`html[lang="${lang}"][dir="${spec.dir}"]`).waitFor()
    await frames(p)
  }
  const loginAs = async (p, email, secret) => {
    gate.allowAuth = true
    gate.mode = 'readonly'
    await goto(p, '/login', 200, '/login', false)
    await ensureLocale(p)
    const form = p.locator('form:has(#email)')
    assert.equal(await form.evaluate(f => f.action), origin + '/login')
    await p.locator('#email').fill(email)
    await p.locator('#password').fill(secret)
    await Promise.all([
      p.waitForURL(u => local(u) && u.pathname !== '/login'),
      form.locator('button[type="submit"]').click()
    ])
    await goto(p, '/dashboard', 200, '/dashboard', false)
    await ensureLocale(p)
    await mounted(p)
    gate.allowAuth = false
  }
  const entrySubmit = async p => {
    const btn = p.locator('[data-entry-form] form button[type="submit"]')
    assert.equal(await btn.count(), 1)
    return btn
  }
  const selectAccount = async (p, accountId) => {
    const sel = p.locator('[data-entry-form] select[id$="-money_account_id"]')
    assert.equal(await sel.count(), 1)
    const target = String(accountId)
    if (await sel.inputValue() !== target) {
      await syncWire(p, async () => {
        await sel.selectOption(target)
      }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'money_account_id')))
    }
    assert.equal(await sel.inputValue(), target)
  }
  const syncWire = async (p, action, matchFn) => {
    const [response] = await Promise.all([
      p.waitForResponse(r => {
        const req = r.request()
        if (req.method() !== 'POST' || !wireUpdate.test(new URL(req.url()).pathname)) return false
        try {
          const components = req.postDataJSON()?.components || []
          return matchFn(components)
        } catch { return false }
      }),
      action()
    ])
    assert.equal(response.status(), 200)
    await frames(p)
  }
  const errorShell = async (p, status) => {
    await p.locator(`html[lang="${lang}"][dir="${spec.dir}"]`).waitFor()
    const bodyText = await p.locator('body').innerText()
    recordCheck(!pageLeakScan.test(bodyText), 'Error shell contains no leaked paths, credentials, or diagnostics', { http: status })
    recordCheck(
      clean(await p.locator('#error-title').innerText()) === errHeading[status][lang] &&
      clean(await p.locator('main .status bdi').innerText()) === String(status) &&
      await p.locator('main a[href="/"]').count() === 1,
      'Localized error shell matches expected status',
      { http: status }
    )
  }
  const capture = async (p, name) => {
    await mounted(p)
    for (const size of sizes) {
      await p.setViewportSize(size)
      await frames(p)
      const safety = await p.evaluate(leakSrc => {
        const re = new RegExp(leakSrc, 'i')
        const main = document.querySelector('main#app-main')
        if (!main) return { ok: false, reason: 'no_main' }
        const text = main.innerText
        if (re.test(text)) return { ok: false, reason: 'leak_text' }
        if (document.querySelector('main#app-main :is(#email,#password,iframe,canvas,#account-options)')) {
          return { ok: false, reason: 'forbidden_node' }
        }
        return { ok: true }
      }, pageLeakScan.source)
      recordCheck(safety.ok, 'Screenshot DOM passed safety filter', { scene: name, width: size.width })
      const metrics = await p.evaluate(auditFn)
      const fieldProblems = metrics.fields.filter(f => f.problems.length).length
      const file = `${name}__${lang}__${size.width}x${size.height}.png`
      await p.locator('main#app-main').screenshot({
        path: path.join(outDir, file),
        animations: 'disabled',
        caret: 'hide'
      })
      out[currentJourney].screenshots.push(file)
      out.frames[file] = {
        region: 'main#app-main',
        width: size.width,
        height: size.height,
        overflow: metrics.overflow,
        fieldCount: metrics.fields.length,
        fieldProblems,
        dir: metrics.dir
      }
      if (metrics.overflow > 0) {
        out.frames[file].overflowWarning = true
        out[currentJourney].exceptions.push(`Horizontal overflow in ${file}: ${metrics.overflow}px`)
      }
      console.log(`GEOMETRY ${file} overflow=${metrics.overflow} fieldProblems=${fieldProblems}`)
    }
    await p.setViewportSize(desktop)
    await frames(p)
  }
  const setDateInput = async (p, selector, targetDate) => {
    const input = p.locator(selector)
    assert.equal(await input.count(), 1)
    const current = await input.inputValue()
    if (current !== targetDate) {
      await syncWire(p, async () => {
        await input.fill(targetDate)
      }, comps => comps.some(c => Object.keys(c.updates || {}).some(k => /from/i.test(k))))
    }
    assert.equal(await input.inputValue(), targetDate)
  }

  // 1. Guest authorization gates (J22 & J23)
  currentJourney = 'J22'
  await withContext('Guest authorization gates', async p => {
    gate.allowAuth = true
    await goto(p, '/login', 200, '/login', false)
    await ensureLocale(p)
    gate.allowAuth = false
    for (const route of [
      '/accounting/opening-balances/trade',
      `/customers/${fx.j22_customer.public_id}/statement`,
      `/vendors/${fx.j22_vendor.public_id}`,
      '/payments/create',
      '/vendor-payments/create'
    ]) {
      await goto(p, route, 200, '/login')
      recordCheck(await p.locator('#email').isVisible(), 'Guest redirected to sign-in', { route: route.split('/')[1] })
    }
  })

  // 2. Restricted actor authorization gates (customers.view only)
  await withContext('Restricted actor denied opening balance and statement actions', async p => {
    const before = session.counts()
    await loginAs(p, session.restricted.email, session.restricted.secret)

    await goto(p, `/customers/${fx.j22_customer.public_id}`)
    recordCheck(
      await p.locator('a[href*="/accounting/opening-balances/trade"]').count() === 0 &&
      await p.locator('#tab-customer-statement').count() === 0 &&
      await p.locator('a[href*="/payments/create"]').count() === 0,
      'Restricted clerk sees no opening-balance, statement, or receipt links'
    )
    for (const route of [
      '/accounting/opening-balances/trade',
      `/accounting/opening-balances/trade?customer=${fx.j22_customer.public_id}`,
      `/accounting/opening-balances/trade?vendor=${fx.j22_vendor.public_id}`,
      `/customers/${fx.j22_customer.public_id}/statement`,
      `/vendors/${fx.j22_vendor.public_id}`,
      '/payments/create',
      '/vendor-payments/create'
    ]) {
      await goto(p, route, 403, route.split('?')[0])
      await errorShell(p, 403)
    }
    recordCheck(JSON.stringify(session.counts()) === JSON.stringify(before), 'Denied actor created zero DB rows')
  })

  // 3. Owner J22: Historical opening debt (Customer ILS + Vendor USD) with zero sales/expense/stock side effects
  currentJourney = 'J22'
  await withContext('Owner J22 historical opening debt', async p => {
    await loginAs(p, session.creds.email, session.creds.password)

    // --- J22 Customer (ILS, overdue 1-30 days) ---
    stage = 'J22 customer linked opening form'
    const c22Before = session.counts()
    await goto(p, `/customers/${fx.j22_customer.public_id}`)
    const openingLink = p.locator(`a[href*="/accounting/opening-balances/trade?customer=${fx.j22_customer.public_id}"]`)
    recordCheck(await openingLink.count() === 1, 'Customer detail shows authorized opening balance link')
    await Promise.all([
      p.waitForURL(u => local(u) && u.pathname === '/accounting/opening-balances/trade' && u.searchParams.get('customer') === fx.j22_customer.public_id),
      openingLink.click()
    ])
    await mounted(p)
    recordCheck(
      await p.locator('#party_combobox').count() === 0 &&
      await p.locator('[id^="tab-opening-"]').count() === 0,
      'Linked customer opening form locks party and hides side switcher'
    )
    const today = await p.locator('#opening-date').inputValue()
    assert.match(today, isoDate)
    const openingDate = shiftIsoDate(today, -30)
    const overdueDueDate = shiftIsoDate(today, -5)
    const currentDueDate = shiftIsoDate(today, 15)

    // Open optional details disclosure and enter historical metadata
    gate.mode = 'opening'
    await p.locator('details[data-entry-disclosure] > summary').click()
    await p.locator('#opening-reference').fill(spec.j22CustomerRef)
    await p.locator('#opening-due-date').fill(overdueDueDate)
    await p.locator('#opening-notes').fill(spec.j22CustomerNote)
    await syncWire(p, async () => {
      await p.locator('#opening-amount').fill(spec.j22CustomerAmount)
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    await capture(p, 'J22-customer-opening-form')

    // Negative check 1: blank opening_date blocked by native required constraint, zero network/DB effect
    stage = 'J22 customer invalid blank opening date'
    const submitBtn = await entrySubmit(p)
    await p.locator('#opening-date').fill('')
    const missingDate = await p.locator('#opening-date').evaluate(el => !el.checkValidity() && el.validity.valueMissing)
    await submitBtn.click()
    recordCheck(
      missingDate &&
      here(p) === '/accounting/opening-balances/trade' &&
      await p.locator('#opening-amount').inputValue() === spec.j22CustomerAmount,
      'Blank opening date blocked by required constraint with amount retained'
    )
    recordCheck(JSON.stringify(session.counts()) === JSON.stringify(c22Before), 'Blank opening date created zero DB rows')

    // Negative check 2: server-side Livewire rejection of negative amount with fields retained
    stage = 'J22 customer invalid negative opening amount'
    await p.locator('#opening-date').fill(openingDate)
    await syncWire(p, async () => {
      await p.locator('#opening-amount').fill('-10.00')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    gate.allowInvalid = true
    await syncWire(p, async () => {
      await submitBtn.click()
    }, comps => comps.some(c => (c.calls || []).some(call => call.method === 'save' || call.method === 'postOpeningBalance')))
    recordCheck(
      here(p) === '/accounting/opening-balances/trade' &&
      await p.locator('#opening-amount').getAttribute('aria-invalid') === 'true' &&
      await p.locator('#opening-date').inputValue() === openingDate &&
      await p.locator('#opening-reference').inputValue() === spec.j22CustomerRef &&
      await p.locator('#opening-due-date').inputValue() === overdueDueDate &&
      await p.locator('#opening-notes').inputValue() === spec.j22CustomerNote,
      'Server rejected negative opening amount with entered metadata retained'
    )
    recordCheck(JSON.stringify(session.counts()) === JSON.stringify(c22Before), 'Invalid opening submit created zero DB rows')

    // Valid single post
    stage = 'J22 customer post opening debt'
    await syncWire(p, async () => {
      await p.locator('#opening-amount').fill(spec.j22CustomerAmount)
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    await p.locator('#opening-date').fill(openingDate)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(origin + `/customers/${fx.j22_customer.public_id}`),
      submitBtn.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const c22CardText = clean(await p.locator('main').innerText())
    recordCheck(
      c22CardText.includes(spec.customerOwesCard) && c22CardText.includes(`${spec.j22CustomerAmount} ILS`),
      'Customer detail displays correct receivable direction and amount'
    )

    // SQL proof: exact opening item + balanced DR AR / CR OBE + ZERO sales/expense/stock/purchase/payment delta
    const c22After = session.counts()
    const c22Delta = session.diffCounts(c22Before, c22After)
    assert.deepEqual(c22Delta, {
      opening_trade_items: 1,
      sales_invoices: 0,
      sales_invoice_lines: 0,
      purchases: 0,
      purchase_lines: 0,
      expenses: 0,
      stock_movements: 0,
      customer_payments: 0,
      customer_payment_allocations: 0,
      vendor_payments: 0,
      vendor_payment_allocations: 0,
      posting_batches: 1,
      posting_lines: 2
    })
    const c22Row = JSON.parse(session.sql(
      `SELECT JSON_OBJECT('side',o.side,'customer_id',o.customer_id,'vendor_id',o.vendor_id,` +
      `'opening_date',DATE_FORMAT(o.opening_date,'%Y-%m-%d'),'due_date',DATE_FORMAT(o.due_date,'%Y-%m-%d'),` +
      `'ref',o.original_reference,'currency',o.currency_code,'amount',CAST(o.amount_currency AS CHAR),` +
      `'rate',CAST(o.exchange_rate AS CHAR),'base',CAST(o.carrying_value_base AS CHAR),` +
      `'status',o.status,'source',o.source_identity,` +
      `'batch_ok',(SELECT COUNT(*) FROM posting_batches b WHERE b.id=o.posting_batch_id AND b.company_id=o.company_id AND b.source_type='opening_trade_item' AND b.source_id=o.id AND b.status='posted' AND DATE_FORMAT(b.posting_date,'%Y-%m-%d')=DATE_FORMAT(o.opening_date,'%Y-%m-%d')),` +
      `'ar_debit',CAST((SELECT SUM(pl.debit_base) FROM posting_lines pl JOIN ledger_accounts la ON la.id=pl.ledger_account_id WHERE pl.posting_batch_id=o.posting_batch_id AND la.system_key='accounts_receivable') AS CHAR),` +
      `'obe_credit',CAST((SELECT SUM(pl.credit_base) FROM posting_lines pl JOIN ledger_accounts la ON la.id=pl.ledger_account_id WHERE pl.posting_batch_id=o.posting_batch_id AND la.system_key='opening_balance_equity') AS CHAR)` +
      `) FROM opening_trade_items o WHERE o.company_id=${session.company} AND o.original_reference=${sqlStr(spec.j22CustomerRef)}`
    ))
    recordCheck(c22Row.side === 'customer', 'Check customer opening side')
    recordCheck(String(c22Row.customer_id) === String(fx.j22_customer.id), 'Check customer opening customer')
    recordCheck(c22Row.vendor_id === null, 'Check customer opening vendor')
    recordCheck(c22Row.opening_date === openingDate, 'Check customer opening date')
    recordCheck(c22Row.due_date === overdueDueDate, 'Check customer opening due')
    recordCheck(c22Row.currency === 'ILS', 'Check customer opening currency')
    recordCheck(exact(c22Row.amount) === exact(spec.j22CustomerAmount), 'Check customer opening amount')
    recordCheck(exact(c22Row.rate) === '1', 'Check customer opening rate')
    recordCheck(exact(c22Row.base) === exact(spec.j22CustomerAmount), 'Check customer opening base')
    recordCheck(c22Row.status === 'posted', 'Check customer opening status')
    recordCheck(String(c22Row.batch_ok) === '1', 'Check customer opening posting')
    recordCheck(exact(c22Row.ar_debit) === exact(spec.j22CustomerAmount), 'Check customer opening debit')
    recordCheck(exact(c22Row.obe_credit) === exact(spec.j22CustomerAmount), 'Check customer opening credit')
    recordCheck(Object.values(c22Delta).reduce((a,b)=>a+b,0) === 4,
      'SQL proves customer opening trade item posts DR AR / CR OBE with zero sales/expense/stock effects'
    )

    // Inspect Customer Statement
    stage = 'J22 customer statement inspection'
    await goto(p, `/customers/${fx.j22_customer.public_id}/statement`)
    await setDateInput(p, 'input[id^="customer-statement-"][id$="-from"]', openingDate)
    const c22Stmt = p.locator('section:has([data-aging-currency="ILS"])')
    await c22Stmt.waitFor()
    const c22StmtText = clean(await c22Stmt.innerText())
    recordCheck(
      c22StmtText.includes(spec.customerOwesStmt) &&
      c22StmtText.includes(`${spec.j22CustomerAmount} ILS`) &&
      c22StmtText.includes(openingDate) &&
      c22StmtText.includes(spec.j22CustomerRef) &&
      c22StmtText.includes(spec.openingType),
      'Customer statement displays opening balance direction, date, reference, and amount'
    )
    const c22AgingOverdue = clean(await c22Stmt.locator('[data-aging="days_1_30"] dd').innerText())
    const c22AgingTotal = clean(await c22Stmt.locator('[data-aging="total"] dd').innerText())
    recordCheck(
      c22AgingOverdue === `${spec.j22CustomerAmount} ILS` &&
      c22AgingTotal === `${spec.j22CustomerAmount} ILS`,
      'Customer statement places overdue opening debt in days_1_30 bucket'
    )
    await capture(p, 'J22-customer-statement')

    // --- J22 Vendor (USD foreign currency, current) ---
    stage = 'J22 vendor linked USD opening form'
    const v22Before = session.counts()
    await goto(p, `/vendors/${fx.j22_vendor.public_id}`)
    const vOpeningLink = p.locator(`a[href*="/accounting/opening-balances/trade?vendor=${fx.j22_vendor.public_id}"]`)
    recordCheck(await vOpeningLink.count() === 1, 'Vendor detail shows authorized opening balance link')
    await Promise.all([
      p.waitForURL(u => local(u) && u.pathname === '/accounting/opening-balances/trade' && u.searchParams.get('vendor') === fx.j22_vendor.public_id),
      vOpeningLink.click()
    ])
    await mounted(p)
    gate.mode = 'opening'
    await syncWire(p, async () => {
      await p.locator('#opening-currency').selectOption('USD')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'currency_code')))
    await p.locator('#opening-exchange-rate').waitFor()
    await syncWire(p, async () => {
      await p.locator('#opening-exchange-rate').fill(session.q.usd_rate)
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'exchange_rate')))
    await syncWire(p, async () => {
      await p.locator('#opening-amount').fill(spec.j22VendorAmount)
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    await p.locator(`text=≈ ${spec.j22VendorCarrying} ILS`).waitFor()
    await p.locator('#opening-date').fill(openingDate)
    await p.locator('details[data-entry-disclosure] > summary').click()
    await p.locator('#opening-reference').fill(spec.j22VendorRef)
    await p.locator('#opening-due-date').fill(currentDueDate)
    await p.locator('#opening-notes').fill(spec.j22VendorNote)
    await capture(p, 'J22-vendor-opening-form')

    stage = 'J22 vendor post opening debt'
    const vSubmitBtn = await entrySubmit(p)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(origin + `/vendors/${fx.j22_vendor.public_id}`),
      vSubmitBtn.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const v22CardText = clean(await p.locator('main').innerText())
    recordCheck(
      v22CardText.includes(spec.vendorOwesCard) && v22CardText.includes(`${spec.j22VendorAmount} USD`),
      'Vendor detail displays correct payable direction and USD amount'
    )

    // SQL proof for vendor USD opening debt + ZERO side effects
    const v22After = session.counts()
    const v22Delta = session.diffCounts(v22Before, v22After)
    assert.deepEqual(v22Delta, {
      opening_trade_items: 1,
      sales_invoices: 0,
      sales_invoice_lines: 0,
      purchases: 0,
      purchase_lines: 0,
      expenses: 0,
      stock_movements: 0,
      customer_payments: 0,
      customer_payment_allocations: 0,
      vendor_payments: 0,
      vendor_payment_allocations: 0,
      posting_batches: 1,
      posting_lines: 2
    })
    const v22Row = JSON.parse(session.sql(
      `SELECT JSON_OBJECT('side',o.side,'customer_id',o.customer_id,'vendor_id',o.vendor_id,` +
      `'opening_date',DATE_FORMAT(o.opening_date,'%Y-%m-%d'),'due_date',DATE_FORMAT(o.due_date,'%Y-%m-%d'),` +
      `'ref',o.original_reference,'currency',o.currency_code,'amount',CAST(o.amount_currency AS CHAR),` +
      `'rate',CAST(o.exchange_rate AS CHAR),'base',CAST(o.carrying_value_base AS CHAR),` +
      `'status',o.status,` +
      `'batch_ok',(SELECT COUNT(*) FROM posting_batches b WHERE b.id=o.posting_batch_id AND b.company_id=o.company_id AND b.source_type='opening_trade_item' AND b.source_id=o.id AND b.status='posted' AND DATE_FORMAT(b.posting_date,'%Y-%m-%d')=DATE_FORMAT(o.opening_date,'%Y-%m-%d')),` +
      `'obe_debit',CAST((SELECT SUM(pl.debit_base) FROM posting_lines pl JOIN ledger_accounts la ON la.id=pl.ledger_account_id WHERE pl.posting_batch_id=o.posting_batch_id AND la.system_key='opening_balance_equity') AS CHAR),` +
      `'ap_credit',CAST((SELECT SUM(pl.credit_base) FROM posting_lines pl JOIN ledger_accounts la ON la.id=pl.ledger_account_id WHERE pl.posting_batch_id=o.posting_batch_id AND la.system_key='accounts_payable') AS CHAR)` +
      `) FROM opening_trade_items o WHERE o.company_id=${session.company} AND o.original_reference=${sqlStr(spec.j22VendorRef)}`
    ))
    recordCheck(v22Row.side === 'vendor', 'Check vendor opening side')
    recordCheck(v22Row.customer_id === null, 'Check vendor opening customer')
    recordCheck(String(v22Row.vendor_id) === String(fx.j22_vendor.id), 'Check vendor opening vendor')
    recordCheck(v22Row.opening_date === openingDate, 'Check vendor opening date')
    recordCheck(v22Row.due_date === currentDueDate, 'Check vendor opening due')
    recordCheck(v22Row.currency === 'USD', 'Check vendor opening currency')
    recordCheck(exact(v22Row.amount) === exact(spec.j22VendorAmount), 'Check vendor opening amount')
    recordCheck(exact(v22Row.rate) === '3.7', 'Check vendor opening rate')
    recordCheck(exact(v22Row.base) === exact(spec.j22VendorCarrying), 'Check vendor opening base')
    recordCheck(v22Row.status === 'posted', 'Check vendor opening status')
    recordCheck(String(v22Row.batch_ok) === '1', 'Check vendor opening posting')
    recordCheck(exact(v22Row.obe_debit) === exact(spec.j22VendorCarrying), 'Check vendor opening debit')
    recordCheck(exact(v22Row.ap_credit) === exact(spec.j22VendorCarrying), 'Check vendor opening credit')
    recordCheck(Object.values(v22Delta).reduce((a,b)=>a+b,0) === 4,
      'SQL proves vendor USD opening trade item posts DR OBE / CR AP at exact carrying value with zero side effects'
    )

    // Inspect Vendor Statement Tab
    stage = 'J22 vendor statement inspection'
    await syncWire(p, async () => {
      await p.locator('#tab-vendor-statement').click()
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'activeTab')))
    await setDateInput(p, '#statement-from', openingDate)
    const v22UsdBlock = p.locator('#panel-vendor > div > div').filter({ has: p.locator('h2', { hasText: '(USD)' }) })
    assert.equal(await v22UsdBlock.count(), 1)
    const v22StmtText = clean(await v22UsdBlock.innerText())
    recordCheck(
      v22StmtText.includes('(USD)') &&
      !v22StmtText.includes('ILS') &&
      v22StmtText.includes(spec.vendorOwesStmt) &&
      v22StmtText.includes(`${spec.j22VendorAmount} USD`) &&
      v22StmtText.includes(openingDate) &&
      v22StmtText.includes(spec.j22VendorRef),
      'Vendor statement displays USD opening balance direction, date, reference, and amount'
    )
    recordCheck(v22StmtText.includes((lang==='ar'?'رصيد افتتاحي':'Opening Balance')+' #'+spec.j22VendorRef),
      'Opening balance description and reference are in the selected language')
    await capture(p, 'J22-vendor-statement')

    out.J22.deltas = { customer: c22Delta, vendor: v22Delta }
    out.J22.status = out.J22.status === 'FAIL' ? 'FAIL' : 'PASS'
  })

  // 4. Owner J23: Multi-currency Customer & Supplier statements, collection/payment, credit vs remainder vs balance
  currentJourney = 'J23'
  await withContext('Owner J23 multicurrency statements and settlements', async p => {
    await loginAs(p, session.creds.email, session.creds.password)
    const docDate = session.q.doc_date

    // --- J23 Customer BEFORE ---
    stage = 'J23 customer multicurrency statement before'
    await goto(p, `/customers/${fx.j23_customer.public_id}`)
    const c23BeforeText = clean(await p.locator('main').innerText())
    recordCheck(
      c23BeforeText.includes('500.00 ILS') && c23BeforeText.includes('100.00 USD'),
      'Customer detail separates ILS and USD balances'
    )
    await goto(p, `/customers/${fx.j23_customer.public_id}/statement`)
    await setDateInput(p, 'input[id^="customer-statement-"][id$="-from"]', docDate)
    const cIlsBefore = clean(await p.locator('section:has([data-aging-currency="ILS"])').innerText())
    const cUsdBefore = clean(await p.locator('section:has([data-aging-currency="USD"])').innerText())
    recordCheck(
      cIlsBefore.includes('500.00 ILS') && cUsdBefore.includes('100.00 USD') &&
      !cIlsBefore.includes('USD') && !cUsdBefore.includes('ILS'),
      'Customer statement separates ILS and USD currency sections before collection'
    )
    await capture(p, 'J23-customer-statement-before')

    // --- J23 Customer Collection #1: 150.00 ILS (120.00 allocated + 30.00 unallocated credit) ---
    stage = 'J23 customer ILS partial collection with unallocated credit'
    const cPayBefore = session.counts()
    const cPayPath = '/payments/create'
    await goto(p, `${cPayPath}?customer_id=${fx.j23_customer.id}`)
    gate.mode = 'payment'
    gate.expectedPath = cPayPath
    await selectAccount(p, session.q.ils_cash_id)
    await syncWire(p, async () => {
      const amt = p.locator('[data-entry-form] input[data-payment-amount]')
      assert.equal(await amt.count(), 1)
      await amt.fill('150.00')
      await amt.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    const cIlsRow = p.locator('[data-entry-form] fieldset').filter({ hasText: fx.j23_customer.ils_invoice.number })
    await cIlsRow.waitFor()
    assert.equal(await cIlsRow.count(), 1)
    await syncWire(p, async () => {
      const alloc = cIlsRow.locator('input[id$="-allocated_amount"]')
      assert.equal(await alloc.count(), 1)
      await alloc.fill('120.00')
      await alloc.press('Tab')
    }, comps => comps.some(c => (c.calls || []).some(call => call.method === 'recalculateAllocations') || Object.keys(c.updates || {}).some(k => k.startsWith('allocations.'))))
    await p.locator('[data-entry-form] [role="status"]').filter({ hasText: '30.00 ILS' }).waitFor()
    // Toggle party balance disclosure and confirm separate currencies
    await syncWire(p, async () => {
      const toggle = p.locator('[data-entry-form] [data-party-balance] button')
      assert.equal(await toggle.count(), 1)
      await toggle.click()
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'showPartyBalance') || (c.calls || []).some(call => call.method === '$toggle' || call.method === '$set')))
    const balText = clean(await p.locator('[data-entry-form] [data-party-balance]').innerText())
    recordCheck(
      balText.includes('500.00 ILS') && balText.includes('100.00 USD'),
      'Receipt form shows separate pre-receipt ILS and USD balances'
    )
    await capture(p, 'J23-customer-collect-form')

    const cPay1Submit = await entrySubmit(p)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(u => local(u) && /^\/payments\/[A-Z0-9]{26}$/.test(u.pathname)),
      cPay1Submit.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const cPay1Id = here(p).split('/').pop()
    assert.match(cPay1Id, ulid)
    receiptIds.push(cPay1Id)
    const cPay1Cards = (await p.locator('.document-summary-card .num bdi').allInnerTexts()).slice(0, 3).map(clean)
    recordCheck(
      cPay1Cards.join('|') === '150.00|120.00|30.00',
      'Customer receipt detail separates received 150.00, allocated 120.00, and credit 30.00 ILS',
      { cards: cPay1Cards }
    )
    recordCheck(clean(await p.locator('main').innerText()).includes((lang==='ar'?'المبلغ المقبوض':'Received Amount')+': 150.00 ILS'),
      'Footer labels full 150.00 ILS with payment direction rather than allocation total')
    await capture(p, 'J23-customer-receipt-credit')

    // --- J23 Customer Collection #2: 40.00 USD (allocated 40.00 USD @ 3.70) ---
    stage = 'J23 customer USD collection'
    await goto(p, `${cPayPath}?customer_id=${fx.j23_customer.id}`)
    gate.mode = 'payment'
    gate.expectedPath = cPayPath
    await selectAccount(p, session.q.usd_cash_id)
    const cUsdFx = p.locator('[data-entry-form] input[id$="-exchange_rate"]')
    await cUsdFx.waitFor()
    assert.equal(await cUsdFx.count(), 1)
    await syncWire(p, async () => {
      await cUsdFx.fill(session.q.usd_rate)
      await cUsdFx.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'exchange_rate')))
    await syncWire(p, async () => {
      const amt = p.locator('[data-entry-form] input[data-payment-amount]')
      assert.equal(await amt.count(), 1)
      await amt.fill('40.00')
      await amt.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    const cUsdRow = p.locator('[data-entry-form] fieldset').filter({ hasText: fx.j23_customer.usd_invoice.number })
    await cUsdRow.waitFor()
    assert.equal(await cUsdRow.count(), 1)
    await syncWire(p, async () => {
      const alloc = cUsdRow.locator('input[id$="-allocated_amount"]')
      assert.equal(await alloc.count(), 1)
      await alloc.fill('40.00')
      await alloc.press('Tab')
    }, comps => comps.some(c => (c.calls || []).some(call => call.method === 'recalculateAllocations') || Object.keys(c.updates || {}).some(k => k.startsWith('allocations.'))))
    const cPay2Submit = await entrySubmit(p)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(u => local(u) && /^\/payments\/[A-Z0-9]{26}$/.test(u.pathname)),
      cPay2Submit.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const cPay2Id = here(p).split('/').pop()
    assert.match(cPay2Id, ulid)
    receiptIds.push(cPay2Id)
    assert.notEqual(cPay1Id, cPay2Id)

    // Verify invoice remainders != account balance != unallocated credit!
    stage = 'J23 customer invoice remainders vs statement balance'
    await goto(p, `/invoices/${fx.j23_customer.ils_invoice.public_id}`)
    const invIlsCards = await p.locator('#payment-summary .document-summary-card .num bdi').allInnerTexts()
    recordCheck(
      invIlsCards.slice(0, 3).map(clean).join('|') === '500.00|120.00|380.00',
      'ILS invoice remainder is 380.00 (distinct from 350.00 account balance)',
      { cards: invIlsCards.slice(0, 3).map(clean) }
    )
    await goto(p, `/invoices/${fx.j23_customer.usd_invoice.public_id}`)
    const invUsdCards = await p.locator('#payment-summary .document-summary-card .num bdi').allInnerTexts()
    recordCheck(
      invUsdCards.slice(0, 3).map(clean).join('|') === '100.00|40.00|60.00',
      'USD invoice remainder is 60.00',
      { cards: invUsdCards.slice(0, 3).map(clean) }
    )
    await goto(p, `/customers/${fx.j23_customer.public_id}`)
    const c23AfterCard = clean(await p.locator('main').innerText())
    recordCheck(
      c23AfterCard.includes('350.00 ILS') && c23AfterCard.includes('60.00 USD'),
      'Customer card shows net account balances 350.00 ILS and 60.00 USD separately'
    )
    await goto(p, `/customers/${fx.j23_customer.public_id}/statement`)
    await setDateInput(p, 'input[id^="customer-statement-"][id$="-from"]', docDate)
    const cIlsAfter = p.locator('section:has([data-aging-currency="ILS"])')
    const cUsdAfter = p.locator('section:has([data-aging-currency="USD"])')
    recordCheck(
      clean(await cIlsAfter.innerText()).includes('350.00 ILS') &&
      clean(await cIlsAfter.locator('[data-aging="total"] dd').innerText()) === '380.00 ILS' &&
      clean(await cUsdAfter.innerText()).includes('60.00 USD') &&
      clean(await cUsdAfter.locator('[data-aging="total"] dd').innerText()) === '60.00 USD',
      'Customer statement separates ILS closing 350.00 from open invoice aging 380.00 and USD closing 60.00'
    )
    recordCheck(
      clean(await cIlsAfter.locator('[data-aging="unapplied_credit"] dd').innerText()) === '30.00 ILS' &&
      clean(await cIlsAfter.locator('[data-aging="net_due"] dd').innerText()) === '350.00 ILS' &&
      clean(await cUsdAfter.locator('[data-aging="unapplied_credit"] dd').innerText()) === '0.00 USD',
      'Aging explains the ILS difference and isolates USD'
    )
    await capture(p, 'J23-customer-statement-after')

    const cPayAfter = session.counts()
    const cPayDelta = session.diffCounts(cPayBefore, cPayAfter)
    out.J23.cPayCounts = cPayDelta
    assert.deepEqual(cPayDelta, {
      opening_trade_items: 0,
      sales_invoices: 0,
      sales_invoice_lines: 0,
      purchases: 0,
      purchase_lines: 0,
      expenses: 0,
      stock_movements: 0,
      customer_payments: 2,
      customer_payment_allocations: 2,
      vendor_payments: 0,
      vendor_payment_allocations: 0,
      posting_batches: 2,
      // ILS has separate allocated and unallocated legs. USD is fully applied.
      posting_lines: 5
    })

    // --- J23 Vendor BEFORE ---
    stage = 'J23 vendor multicurrency statement before'
    await goto(p, `/vendors/${fx.j23_vendor.public_id}`)
    const v23BeforeCard = clean(await p.locator('main').innerText())
    recordCheck(
      v23BeforeCard.includes('400.00 ILS') && v23BeforeCard.includes('80.00 USD'),
      'Vendor detail separates ILS and USD balances'
    )
    await syncWire(p, async () => {
      await p.locator('#tab-vendor-statement').click()
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'activeTab')))
    await setDateInput(p, '#statement-from', docDate)
    const vIlsBeforeBlock = p.locator('#panel-vendor > div > div').filter({ has: p.locator('h2', { hasText: '(ILS)' }) })
    const vUsdBeforeBlock = p.locator('#panel-vendor > div > div').filter({ has: p.locator('h2', { hasText: '(USD)' }) })
    assert.equal(await vIlsBeforeBlock.count(), 1)
    assert.equal(await vUsdBeforeBlock.count(), 1)
    const vIlsBeforeText = clean(await vIlsBeforeBlock.innerText())
    const vUsdBeforeText = clean(await vUsdBeforeBlock.innerText())
    recordCheck(
      vIlsBeforeText.includes('400.00 ILS') && !vIlsBeforeText.includes('USD') &&
      vUsdBeforeText.includes('80.00 USD') && !vUsdBeforeText.includes('ILS'),
      'Vendor statement displays ILS and USD sections separately before payment'
    )
    await capture(p, 'J23-vendor-statement-before')

    // --- J23 Vendor Payment #1: 130.00 ILS (100.00 allocated + 30.00 advance/credit) ---
    stage = 'J23 vendor ILS partial payment with unallocated advance'
    const vPayBefore = session.counts()
    const vPayPath = '/vendor-payments/create'
    await goto(p, `${vPayPath}?vendor_id=${fx.j23_vendor.id}`)
    gate.mode = 'payment'
    gate.expectedPath = vPayPath
    await selectAccount(p, session.q.ils_cash_id)
    await syncWire(p, async () => {
      const amt = p.locator('[data-entry-form] input[data-payment-amount]')
      assert.equal(await amt.count(), 1)
      await amt.fill('130.00')
      await amt.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    const vIlsRow = p.locator('[data-entry-form] fieldset').filter({ hasText: fx.j23_vendor.ils_purchase.number })
    await vIlsRow.waitFor()
    assert.equal(await vIlsRow.count(), 1)
    await syncWire(p, async () => {
      const alloc = vIlsRow.locator('input[id$="-allocated_amount"]')
      assert.equal(await alloc.count(), 1)
      await alloc.fill('100.00')
      await alloc.press('Tab')
    }, comps => comps.some(c => (c.calls || []).some(call => call.method === 'recalculateAllocations') || Object.keys(c.updates || {}).some(k => k.startsWith('allocations.'))))
    await p.locator('[data-entry-form] [role="status"]').filter({ hasText: '30.00 ILS' }).waitFor()
    await capture(p, 'J23-vendor-pay-form')

    const vPay1Submit = await entrySubmit(p)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(u => local(u) && /^\/vendor-payments\/[A-Z0-9]{26}$/.test(u.pathname)),
      vPay1Submit.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const vPay1Id = here(p).split('/').pop()
    assert.match(vPay1Id, ulid)
    vendorPaymentIds.push(vPay1Id)
    const vPay1Cards = (await p.locator('.document-summary-card .num bdi').allInnerTexts()).slice(0, 3).map(clean)
    recordCheck(
      vPay1Cards.join('|') === '130.00|100.00|30.00',
      'Vendor payment detail separates paid 130.00, allocated 100.00, and unallocated advance 30.00 ILS',
      { cards: vPay1Cards }
    )
    recordCheck(clean(await p.locator('main').innerText()).includes((lang==='ar'?'المبلغ المدفوع':'Paid Amount')+': 130.00 ILS'),
      'Footer labels full 130.00 ILS with payment direction rather than allocation total')
    await capture(p, 'J23-vendor-payment-credit')

    // --- J23 Vendor Payment #2: 25.00 USD (allocated 25.00 USD @ 3.70) ---
    stage = 'J23 vendor USD payment'
    await goto(p, `${vPayPath}?vendor_id=${fx.j23_vendor.id}`)
    gate.mode = 'payment'
    gate.expectedPath = vPayPath
    await selectAccount(p, session.q.usd_cash_id)
    const vUsdFx = p.locator('[data-entry-form] input[id$="-exchange_rate"]')
    await vUsdFx.waitFor()
    assert.equal(await vUsdFx.count(), 1)
    await syncWire(p, async () => {
      await vUsdFx.fill(session.q.usd_rate)
      await vUsdFx.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'exchange_rate')))
    await syncWire(p, async () => {
      const amt = p.locator('[data-entry-form] input[data-payment-amount]')
      assert.equal(await amt.count(), 1)
      await amt.fill('25.00')
      await amt.press('Tab')
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'amount')))
    const vUsdRow = p.locator('[data-entry-form] fieldset').filter({ hasText: fx.j23_vendor.usd_purchase.number })
    await vUsdRow.waitFor()
    assert.equal(await vUsdRow.count(), 1)
    await syncWire(p, async () => {
      const alloc = vUsdRow.locator('input[id$="-allocated_amount"]')
      assert.equal(await alloc.count(), 1)
      await alloc.fill('25.00')
      await alloc.press('Tab')
    }, comps => comps.some(c => (c.calls || []).some(call => call.method === 'recalculateAllocations') || Object.keys(c.updates || {}).some(k => k.startsWith('allocations.'))))
    const vPay2Submit = await entrySubmit(p)
    gate.armed = true
    gate.sent = false
    await Promise.all([
      p.waitForURL(u => local(u) && /^\/vendor-payments\/[A-Z0-9]{26}$/.test(u.pathname)),
      vPay2Submit.click()
    ])
    assert(gate.sent)
    gate.mode = 'readonly'
    await mounted(p)
    const vPay2Id = here(p).split('/').pop()
    assert.match(vPay2Id, ulid)
    vendorPaymentIds.push(vPay2Id)
    assert.notEqual(vPay1Id, vPay2Id)

    // Verify purchase remainders != vendor balance != unapplied credit!
    stage = 'J23 vendor purchase remainders vs statement balance'
    await goto(p, `/purchases/${fx.j23_vendor.ils_purchase.public_id}`)
    const purIlsCards = await p.locator('#payment-summary .document-summary-card .num bdi').allInnerTexts()
    recordCheck(
      purIlsCards.slice(0, 3).map(clean).join('|') === '400.00|100.00|300.00',
      'ILS purchase remainder is 300.00 (distinct from 270.00 vendor balance)',
      { cards: purIlsCards.slice(0, 3).map(clean) }
    )
    await goto(p, `/purchases/${fx.j23_vendor.usd_purchase.public_id}`)
    const purUsdCards = await p.locator('#payment-summary .document-summary-card .num bdi').allInnerTexts()
    recordCheck(
      purUsdCards.slice(0, 3).map(clean).join('|') === '80.00|25.00|55.00',
      'USD purchase remainder is 55.00',
      { cards: purUsdCards.slice(0, 3).map(clean) }
    )
    await goto(p, `/vendors/${fx.j23_vendor.public_id}`)
    const v23AfterCard = clean(await p.locator('main').innerText())
    recordCheck(
      v23AfterCard.includes('270.00 ILS') && v23AfterCard.includes('55.00 USD'),
      'Vendor card shows net account balances 270.00 ILS and 55.00 USD separately'
    )
    await syncWire(p, async () => {
      await p.locator('#tab-vendor-statement').click()
    }, comps => comps.some(c => Object.hasOwn(c.updates || {}, 'activeTab')))
    await setDateInput(p, '#statement-from', docDate)
    const vIlsAfterBlock = p.locator('#panel-vendor > div > div').filter({ has: p.locator('h2', { hasText: '(ILS)' }) })
    const vUsdAfterBlock = p.locator('#panel-vendor > div > div').filter({ has: p.locator('h2', { hasText: '(USD)' }) })
    assert.equal(await vIlsAfterBlock.count(), 1)
    assert.equal(await vUsdAfterBlock.count(), 1)
    const vIlsAfterText = clean(await vIlsAfterBlock.innerText())
    const vUsdAfterText = clean(await vUsdAfterBlock.innerText())
    recordCheck(
      vIlsAfterText.includes('270.00 ILS') &&
      vIlsAfterText.includes('300.00') &&
      vIlsAfterText.includes('30.00') &&
      !vIlsAfterText.includes('USD') &&
      vUsdAfterText.includes('55.00 USD') &&
      !vUsdAfterText.includes('ILS'),
      'Vendor statement separates ILS closing 270.00, gross open 300.00, unapplied credit 30.00, and USD closing 55.00'
    )
    await capture(p, 'J23-vendor-statement-after')

    const vPayAfter = session.counts()
    const vPayDelta = session.diffCounts(vPayBefore, vPayAfter)
    out.J23.vPayCounts = vPayDelta
    assert.deepEqual(vPayDelta, {
      opening_trade_items: 0,
      sales_invoices: 0,
      sales_invoice_lines: 0,
      purchases: 0,
      purchase_lines: 0,
      expenses: 0,
      stock_movements: 0,
      customer_payments: 0,
      customer_payment_allocations: 0,
      vendor_payments: 2,
      vendor_payment_allocations: 2,
      posting_batches: 2,
      // ILS has separate allocated and unallocated legs. USD is fully applied.
      posting_lines: 5
    })

    // Read-only SQL check: every new payment posting batch is strictly balanced
    const unbalanced = session.sql(
      `SELECT COUNT(*) FROM posting_batches b WHERE b.company_id=${session.company} ` +
      `AND b.source_type IN ('customer_payment','vendor_payment','opening_trade_item') ` +
      `AND (SELECT COALESCE(SUM(l.debit_base),0) - COALESCE(SUM(l.credit_base),0) FROM posting_lines l WHERE l.posting_batch_id=b.id) <> 0`
    )
    recordCheck(unbalanced === '0', 'All opening trade and payment posting batches balance to zero base variance')

    out.J23.deltas = { customerPayments: cPayDelta, vendorPayments: vPayDelta }
    out.J23.status = out.J23.status === 'FAIL' ? 'FAIL' : 'PASS'
  })

  // Read-only follow-up. Keep observations independent of the original posting checks.
  const invoice = fx.j23_customer.ils_invoice
  const purchase = fx.j23_vendor.ils_purchase
  let vendorPaymentNumber = ''
  const beforeReads = session.counts()
  const observe = (ok, check) => {
    out.J23.assertions.push({ stage, check, ok: Boolean(ok) })
    if (!ok) {
      out.J23.status = 'FAIL'
      process.exitCode = 1
    }
    flush()
  }
  const update = (p, key, action) => syncWire(p, action,
    components => components.some(c => Object.hasOwn(c.updates || {}, key)))
  const updateStatus = (p, value, button) => syncWire(p, () => button.click(),
    components => components.some(c => c.updates?.statusFilter === value || (c.calls || []).some(call =>
      call.method === '$set' && call.params?.[0] === 'statusFilter' && call.params?.[1] === value)))
  const waitBusySearch = async (p, inputSel, query, action, label) => {
    let sampled = false
    const inspect = async route => {
      try {
        const req = route.request()
        if (req.method() === 'POST' && wireUpdate.test(new URL(req.url()).pathname) &&
            req.postDataJSON().components.some(c => c.updates?.search === query)) {
          await p.waitForTimeout(450)
          sampled = true
          observe(
            await p.locator('.scanner-field:has(' + inputSel + ') [role=status]:visible').count() === 1 &&
            await p.locator('.scanner-field:has(' + inputSel + ') [role=status]:visible svg').isVisible(),
            label
          )
        }
      } finally { await route.fallback() }
    }
    await p.route('**/*', inspect)
    try {
      await update(p, 'search', action)
    } finally { await p.unroute('**/*', inspect) }
    assert(sampled)
  }
  const openDetail = async (p, link, target) => {
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === target), link.click()])
    await mounted(p)
  }
  const preview = async (p, kind, id, number, amount) => {
    const path = '/pdf/' + kind + '/' + id
    const link = p.locator('main a[href*="' + path + '"][href*="format=print"]')
    const expected = origin + path + '?locale=' + lang + '&format=print'
    recordCheck(await link.count() === 1 && await link.isVisible() &&
      await link.evaluate(a => a.href) === expected && await link.getAttribute('target') === '_blank',
      'Localized print action targets this document in a new tab')
    const [tab, response] = await Promise.all([
      p.waitForEvent('popup'),
      p.context().waitForEvent('response', {predicate: r => r.url() === expected && r.request().isNavigationRequest(), timeout: 15000}),
      link.click()
    ])
    try {
      await tab.waitForLoadState('domcontentloaded')
      assert.equal(tab.url(), expected)
      const headers = response.headers()
      observe(response.status() === 200 && /private/.test(headers['cache-control']) &&
        /no-store/.test(headers['cache-control']) && headers['referrer-policy'] === 'no-referrer',
        'Print response is successful, private and non-cacheable')
      const body = clean(await tab.locator('body').innerText())
      observe(await tab.locator('html[lang="' + lang + '"][dir="' + spec.dir + '"] #document-print').isVisible() &&
        body.includes(number) && body.includes(amount) && body.includes('ILS') && !pageLeakScan.test(body),
        'Authorized preview has localized print control, matching number, amount and currency')
    } finally { await tab.close() }
  }
  if (receiptIds.length === 2) {
    await withContext('W062 receipt filters and recovery', async p => {
      await loginAs(p, session.creds.email, session.creds.password)
      await p.setViewportSize({ width: 390, height: 844 })
      await goto(p, '/payments')
      const search = p.locator('#receipts-search')
      const customer = p.locator('select[wire\\:model\\.live="customerFilter"]')
      const account = p.locator('select[wire\\:model\\.live="accountFilter"]')
      const rows = p.locator('main tbody tr[data-row-surface]')
      const link = id => p.locator('main td.td-primary a[href$="/payments/' + id + '"]')
      await p.locator('section:has(#receipts-search) button[aria-controls]').click()
      await update(p, 'customerFilter', () => customer.selectOption(String(fx.j23_customer.id)))
      await link(receiptIds[1]).waitFor()
      recordCheck(await rows.count() === 2 && await link(receiptIds[0]).isVisible(),
        'Customer filter isolates both posted receipts')
      const number = clean(await link(receiptIds[0]).innerText())
      assert(number.length > 0)
      await update(p, 'accountFilter', () => account.selectOption(String(session.q.ils_cash_id)))
      await link(receiptIds[1]).waitFor({ state: 'detached' })
      recordCheck(await rows.count() === 1 && clean(await rows.locator('.td-end bdi').innerText()) === '150.00 ILS',
        'Cash account filter excludes USD and keeps exact ILS amount')
      stage = 'W062 delayed real search'
      // Pause only the matching read. fallback always passes through the original context gate.
      let sampled = false
      const inspect = async route => {
        try {
          const req = route.request()
          if (req.method() === 'POST' && wireUpdate.test(new URL(req.url()).pathname) &&
              req.postDataJSON().components.some(c => c.updates?.search === 'NO-MATCH-J23-RECEIPT')) {
            await p.waitForTimeout(450)
            sampled = true
            observe(await p.locator('.scanner-field:has(#receipts-search) [role=status]:visible').count() === 1 && await p.locator('.scanner-field:has(#receipts-search) [role=status]:visible svg').isVisible(),
              'Visible busy or status indication while receipt search is pending')
          }
        } finally { await route.fallback() }
      }
      await p.route('**/*', inspect)
      try {
        await update(p, 'search', () => search.fill('NO-MATCH-J23-RECEIPT'))
      } finally { await p.unroute('**/*', inspect) }
      assert(sampled)
      const empty = p.locator('main tbody td[colspan="8"] p')
      await empty.waitFor()
      recordCheck(await rows.count() === 0 && clean(await empty.innerText()) ===
        (ar ? 'لم يتم العثور على سندات قبض' : 'No customer receipts found'), 'Localized empty result replaces all rows')
      await update(p, 'search', () => p.locator('.scanner-field:has(#receipts-search) button').click())
      await link(receiptIds[0]).waitFor()
      observe(await search.evaluate(e => e.value === '' && e === document.activeElement) && await rows.count() === 1 &&
        await account.inputValue() === String(session.q.ils_cash_id), 'Clear recovers filtered receipt and search focus')
      await update(p, 'search', () => search.fill(number))
      await p.waitForURL(u => u.searchParams.get('q') === number)
      stage = 'W064 receipt detail and Back'
      await openDetail(p, link(receiptIds[0]), '/payments/' + receiptIds[0])
      observe(clean(await p.locator('main h1').first().innerText()) === number &&
        clean(await p.locator('main').innerText()).includes(invoice.number), 'Opened register number and allocated invoice agree')
      await openDetail(p, p.locator('main a[href*="/payments"]').filter({hasText: ar ? 'رجوع' : 'Back'}), '/payments')
      observe(await search.inputValue() === number && await customer.inputValue() === String(fx.j23_customer.id) &&
        await account.inputValue() === String(session.q.ils_cash_id) && await rows.count() === 1 &&
        await link(receiptIds[0]).isVisible() && await link(receiptIds[0]).evaluate(el=>document.activeElement===el), 'Receipt Back restores search, customer, cash account and selected row')
    })
    await withContext('W064 authorized receipt preview', async p => {
      await loginAs(p, session.creds.email, session.creds.password)
      await goto(p, '/payments/' + receiptIds[0])
      await preview(p, 'payment', receiptIds[0], clean(await p.locator('main h1').first().innerText()), '150.00')
    })
  } else observe(false, 'Both receipt fixtures reached the register checks')
  await withContext('W054 W057 invoice search and Back', async p => {
    await loginAs(p, session.creds.email, session.creds.password)
    await goto(p, '/invoices')
    const search = p.locator('#invoices-search')
    const customer = p.locator('#invoices-customerFilter')
    const dateInput = p.locator('#invoices-dateFilter')
    const statusPosted = p.locator('section:has(#invoices-search) [role="group"] button[wire\\:click*="posted"]')
    const statusPartial = p.locator('section:has(#invoices-search) [role="group"] button[wire\\:click*="partial"]')
    const statusAll = p.locator('section:has(#invoices-search) [role="group"] button[wire\\:click*="all"]')
    const filterToggle = p.locator('section:has(#invoices-search) button[aria-controls]')
    const rows = p.locator('main tbody tr[data-row-surface]')
    const row = p.locator('#return-trade-' + invoice.public_id)
    const emptyCell = p.locator('main tbody td[colspan="5"]')
    const emptyText = ar ? 'لم يتم العثور على فواتير' : 'No sales invoices found'

    stage = 'W054 invoice filters, empty, busy and reset'
    await filterToggle.click()
    await update(p, 'customerFilter', () => customer.selectOption(String(fx.j23_customer.id)))
    await updateStatus(p, 'posted', statusPosted)
    await row.waitFor()
    observe(await statusPosted.getAttribute('aria-pressed') === 'true' && await row.isVisible(),
      'Invoice customer and posted status filters keep posted invoice visible')
    // Check date filter empty result and reset before testing Back with the seeded issue date.
    stage = 'W054 change issue date without a second action'
    await update(p, 'dateFilter', () => dateInput.fill('2099-01-01'))
    await emptyCell.waitFor()
    observe(await rows.count() === 0 && clean(await emptyCell.innerText()) === emptyText,
      'Invoice date filter produces localized empty result with zero rows')
    await update(p, 'dateFilter', () => dateInput.fill(''))
    await row.waitFor()
    observe(await dateInput.inputValue() === '' && await row.isVisible(),
      'Clearing invoice date filter restores matching posted invoice')
    await waitBusySearch(p, '#invoices-search', 'NO-MATCH-W054-INVOICE',
      () => search.fill('NO-MATCH-W054-INVOICE'),
      'Visible busy or status indication while invoice search is pending')
    await emptyCell.waitFor()
    recordCheck(await rows.count() === 0 && clean(await emptyCell.innerText()) === emptyText,
      'Localized invoice empty result replaces all rows')
    await capture(p, 'W054-invoices-empty')
    await update(p, 'search', () => p.locator('.scanner-field:has(#invoices-search) button').click())
    await row.waitFor()
    observe(await search.evaluate(e => e.value === '' && e === document.activeElement) &&
      await customer.inputValue() === String(fx.j23_customer.id) &&
      await statusPosted.getAttribute('aria-pressed') === 'true',
      'Clearing invoice search restores focus and keeps customer and status filters')
    await updateStatus(p, 'all', statusAll)
    await update(p, 'customerFilter', () => customer.selectOption(''))
    observe(await statusAll.getAttribute('aria-pressed') === 'true' &&
      await customer.inputValue() === '' &&
      await filterToggle.locator('span.rounded-full').count() === 0,
      'Resetting invoice status and customer clears active filter count badge')

    stage = 'W054 W057 invoice search and Back'
    await p.waitForFunction(() => document.querySelector('#invoices-customerFilter')?.value === '' && !new URL(location.href).searchParams.get('customer'))
    await update(p, 'customerFilter', () => customer.selectOption(String(fx.j23_customer.id)))
    stage = 'W054 restore posted status after resetting customer'
    await updateStatus(p, 'posted', statusPosted)
    stage = 'W054 query by exact document number'
    await update(p, 'search', () => search.fill(invoice.number))
    stage = 'W054 verify route query'
    await p.waitForURL(u => u.searchParams.get('q') === invoice.number &&
      u.searchParams.get('customer') === String(fx.j23_customer.id) &&
      u.searchParams.get('status') === 'posted')
    recordCheck(await row.isVisible() && await p.locator('main a[data-restore-focus][data-row-link]').count() === 1,
      'Exact invoice search isolates the posted invoice')
    const issueDate = session.q.doc_date
    await update(p, 'dateFilter', () => dateInput.fill(issueDate))
    // Earlier J23 collection applies 120.00 of 500.00, so this posted invoice is also partially paid.
    for (const [status, button] of [['posted', statusPosted], ['partial', statusPartial]]) {
      stage = 'W054 W057 dated invoice search and Back (' + status + ')'
      if (status === 'partial') await updateStatus(p, status, button)
      const matchesFilters = u => u.searchParams.get('q') === invoice.number &&
        u.searchParams.get('customer') === String(fx.j23_customer.id) &&
        u.searchParams.get('date') === issueDate && u.searchParams.get('status') === status
      await p.waitForURL(matchesFilters)
      await row.waitFor()
      recordCheck(await row.isVisible() && await p.locator('main a[data-restore-focus][data-row-link]').count() === 1 &&
        await button.getAttribute('aria-pressed') === 'true' && await dateInput.inputValue() === issueDate,
        'Exact invoice search with issue date isolates the ' + status + ' invoice')
      if (status === 'posted') await capture(p, 'W054-invoices-populated')
      await openDetail(p, row, '/invoices/' + invoice.public_id)
      observe(clean(await p.locator('main').innerText()).includes(invoice.number), 'Detail matches invoice number')
      await openDetail(p, p.locator('main a[href*="/invoices"]').filter({ hasText: ar ? 'رجوع' : 'Back' }).first(), '/invoices')
      await row.waitFor()
      await p.waitForLoadState('load')
      await frames(p)
      observe(matchesFilters(new URL(p.url())) && await search.inputValue() === invoice.number &&
        await customer.inputValue() === String(fx.j23_customer.id) &&
        await dateInput.isVisible() && await dateInput.inputValue() === issueDate &&
        await button.getAttribute('aria-pressed') === 'true' && await rows.count() === 1 &&
        await row.evaluate(e => location.hash === '#' + e.id && document.activeElement === e &&
          e.getBoundingClientRect().bottom > 0 && e.getBoundingClientRect().top < innerHeight),
        'Invoice Back restores query, customer, issue date, ' + status + ' status, visible row and keyboard focus')
    }
  })
  await withContext('W057 authorized invoice preview', async p => {
    await loginAs(p, session.creds.email, session.creds.password)
    await goto(p, '/invoices/' + invoice.public_id)
    await preview(p, 'invoice', invoice.public_id, invoice.number, '500.00')
  })
  if (vendorPaymentIds.length === 2) {
    await withContext('W086 vendor payment filters and recovery', async p => {
      await loginAs(p, session.creds.email, session.creds.password)
      await p.setViewportSize({ width: 390, height: 844 })
      await goto(p, '/vendor-payments')
      const search = p.locator('#supplier-payments-search')
      const vendor = p.locator('select[wire\\:model\\.live="vendorFilter"]')
      const account = p.locator('select[wire\\:model\\.live="accountFilter"]')
      const rows = p.locator('main tbody tr[data-row-surface]')
      const link = id => p.locator('main td.td-primary a[href$="/vendor-payments/' + id + '"]')
      await p.locator('section:has(#supplier-payments-search) button[aria-controls]').click()
      await update(p, 'vendorFilter', () => vendor.selectOption(String(fx.j23_vendor.id)))
      await link(vendorPaymentIds[1]).waitFor()
      recordCheck(await rows.count() === 2 && await link(vendorPaymentIds[0]).isVisible(),
        'Vendor filter isolates both posted vendor payments')
      vendorPaymentNumber = clean(await link(vendorPaymentIds[0]).innerText())
      assert(vendorPaymentNumber.length > 0)
      await update(p, 'accountFilter', () => account.selectOption(String(session.q.ils_cash_id)))
      await link(vendorPaymentIds[1]).waitFor({ state: 'detached' })
      recordCheck(await rows.count() === 1 && clean(await rows.locator('.td-end bdi').innerText()) === '130.00 ILS',
        'Cash account filter excludes USD and keeps exact ILS vendor payment amount')
      stage = 'W086 delayed real search'
      await waitBusySearch(p, '#supplier-payments-search', 'NO-MATCH-J23-VPAY',
        () => search.fill('NO-MATCH-J23-VPAY'),
        'Visible busy or status indication while vendor payment search is pending')
      const empty = p.locator('main tbody td[colspan="10"] p')
      await empty.waitFor()
      recordCheck(await rows.count() === 0 && clean(await empty.innerText()) ===
        (ar ? 'لا توجد سندات صرف.' : 'No supplier payments found.'),
        'Localized vendor payment empty result replaces all rows')
      await update(p, 'search', () => p.locator('.scanner-field:has(#supplier-payments-search) button').click())
      await link(vendorPaymentIds[0]).waitFor()
      observe(await search.evaluate(e => e.value === '' && e === document.activeElement) && await rows.count() === 1 &&
        await account.inputValue() === String(session.q.ils_cash_id),
        'Clear recovers filtered vendor payment and search focus')
      await update(p, 'search', () => search.fill(vendorPaymentNumber))
      await p.waitForURL(u => u.searchParams.get('q') === vendorPaymentNumber)
      stage = 'W088 vendor payment detail and Back'
      await openDetail(p, link(vendorPaymentIds[0]), '/vendor-payments/' + vendorPaymentIds[0])
      const vPayCards = (await p.locator('.document-summary-card .num bdi').allInnerTexts()).slice(0, 3).map(clean)
      const vPayBody = clean(await p.locator('main').innerText())
      observe(clean(await p.locator('main h1').first().innerText()) === vendorPaymentNumber &&
        vPayCards.join('|') === '130.00|100.00|30.00' &&
        vPayBody.includes(purchase.number) &&
        vPayBody.includes((ar ? 'المبلغ المدفوع' : 'Paid Amount') + ': 130.00 ILS'),
        'Opened vendor payment number, amounts and allocated purchase agree')
      await openDetail(p, p.locator('main a[href*="/vendor-payments"]').filter({ hasText: ar ? 'رجوع' : 'Back' }), '/vendor-payments')
      await link(vendorPaymentIds[0]).waitFor()
      await p.waitForLoadState('load')
      await frames(p)
      observe(await search.inputValue() === vendorPaymentNumber &&
        await vendor.inputValue() === String(fx.j23_vendor.id) &&
        await account.inputValue() === String(session.q.ils_cash_id) &&
        await rows.count() === 1 &&
        await link(vendorPaymentIds[0]).isVisible() &&
        await link(vendorPaymentIds[0]).evaluate(el => location.hash === '#' + el.id &&
          document.activeElement === el && el.getBoundingClientRect().bottom > 0 &&
          el.getBoundingClientRect().top < innerHeight),
        'Vendor payment Back restores search, vendor, cash account, visible row and focus')
      await capture(p, 'W086-vendor-payments-return')
    })
    await withContext('W088 authorized vendor payment preview', async p => {
      await loginAs(p, session.creds.email, session.creds.password)
      await goto(p, '/vendor-payments/' + vendorPaymentIds[0])
      await capture(p, 'W088-vendor-payment-detail')
      await preview(p, 'vendor-payment', vendorPaymentIds[0], clean(await p.locator('main h1').first().innerText()), '130.00')
    })
  } else observe(false, 'Both vendor payment fixtures reached the register checks')
  await withContext('W074 W077 purchase search and Back', async p => {
    await loginAs(p, session.creds.email, session.creds.password)
    await goto(p, '/purchases')
    const search = p.locator('#purchases-search')
    const vendor = p.locator('#purchases-vendorFilter')
    const statusPosted = p.locator('section:has(#purchases-search) [role="group"] button[wire\\:click*="posted"]')
    const statusAll = p.locator('section:has(#purchases-search) [role="group"] button[wire\\:click*="all"]')
    const filterToggle = p.locator('section:has(#purchases-search) button[aria-controls]')
    const rows = p.locator('main tbody tr[data-row-surface]')
    const row = p.locator('#return-trade-' + purchase.public_id)
    const emptyCell = p.locator('main tbody td[colspan="5"]')
    const emptyText = ar ? 'لا توجد فواتير شراء.' : 'No purchases found.'

    stage = 'W074 purchase filters, empty, busy and reset'
    await filterToggle.click()
    const vendorLabel = p.locator('label[for="purchases-vendorFilter"]')
    await vendor.waitFor()
    observe(await vendorLabel.isVisible() && clean(await vendorLabel.innerText()) === (ar ? 'المورد' : 'Supplier') &&
      await vendorLabel.evaluate(label => label.control === document.getElementById('purchases-vendorFilter')),
      'Purchase vendor selector has a visible, associated localized label')
    await update(p, 'vendorFilter', () => vendor.selectOption(String(fx.j23_vendor.id)))
    await updateStatus(p, 'posted', statusPosted)
    await row.waitFor()
    observe(await statusPosted.getAttribute('aria-pressed') === 'true' && await row.isVisible(),
      'Purchase vendor and posted status filters keep posted purchase visible')
    await waitBusySearch(p, '#purchases-search', 'NO-MATCH-W074-PURCHASE',
      () => search.fill('NO-MATCH-W074-PURCHASE'),
      'Visible busy or status indication while purchase search is pending')
    await emptyCell.waitFor()
    recordCheck(await rows.count() === 0 && clean(await emptyCell.innerText()) === emptyText,
      'Localized purchase empty result replaces all rows')
    await capture(p, 'W074-purchases-empty')
    await update(p, 'search', () => p.locator('.scanner-field:has(#purchases-search) button').click())
    await row.waitFor()
    observe(await search.evaluate(e => e.value === '' && e === document.activeElement) &&
      await vendor.inputValue() === String(fx.j23_vendor.id),
      'Clearing purchase search restores focus and keeps vendor filter')
    await updateStatus(p, 'all', statusAll)
    await update(p, 'vendorFilter', () => vendor.selectOption(''))
    observe(await statusAll.getAttribute('aria-pressed') === 'true' &&
      await vendor.inputValue() === '' &&
      await filterToggle.locator('span.rounded-full').count() === 0,
      'Resetting purchase status and vendor clears active filter count badge')

    stage = 'W074 W077 purchase search and Back'
    await p.waitForFunction(() => document.querySelector('#purchases-vendorFilter')?.value === '' && !new URL(location.href).searchParams.get('vendor'))
    await update(p, 'vendorFilter', () => vendor.selectOption(String(fx.j23_vendor.id)))
    stage = 'W074 restore posted status after resetting vendor'
    await updateStatus(p, 'posted', statusPosted)
    stage = 'W074 query by exact document number'
    await update(p, 'search', () => search.fill(purchase.number))
    stage = 'W074 verify route query'
    await p.waitForURL(u => u.searchParams.get('q') === purchase.number &&
      u.searchParams.get('vendor') === String(fx.j23_vendor.id) &&
      u.searchParams.get('status') === 'posted')
    recordCheck(await row.isVisible() && await p.locator('main a[data-restore-focus][data-row-link]').count() === 1,
      'Exact purchase search isolates the posted purchase')
    await openDetail(p, row, '/purchases/' + purchase.public_id)
    const purCards = (await p.locator('#payment-summary .document-summary-card .num bdi').allInnerTexts()).slice(0, 3).map(clean)
    observe(clean(await p.locator('main h1').first().innerText()) === purchase.number &&
      purCards.join('|') === '400.00|100.00|300.00',
      'Purchase detail matches number, total, paid and remaining amounts')
    await capture(p, 'W077-purchase-detail')
    await openDetail(p, p.locator('main a[href*="/purchases"]').filter({ hasText: ar ? 'رجوع' : 'Back' }).first(), '/purchases')
    await row.waitFor()
    await p.waitForLoadState('load')
    await frames(p)
    observe(await search.inputValue() === purchase.number &&
      await vendor.inputValue() === String(fx.j23_vendor.id) &&
      await statusPosted.getAttribute('aria-pressed') === 'true' &&
      await row.evaluate(e => location.hash === '#' + e.id && document.activeElement === e &&
        e.getBoundingClientRect().bottom > 0 && e.getBoundingClientRect().top < innerHeight),
      'Purchase Back restores query, vendor, status, visible row and keyboard focus')
    await capture(p, 'W074-purchases-return')
  })
  await withContext('W077 authorized purchase preview', async p => {
    await loginAs(p, session.creds.email, session.creds.password)
    await goto(p, '/purchases/' + purchase.public_id)
    await preview(p, 'purchase', purchase.public_id, purchase.number, '400.00')
  })
  await withContext('W062 W064 W057 W074 W077 W086 W088 restricted clerk', async p => {
    await loginAs(p, session.restricted.email, session.restricted.secret)
    const routes = [
      '/payments',
      '/invoices/' + invoice.public_id,
      '/pdf/invoice/' + invoice.public_id + '?locale=' + lang + '&format=print',
      '/vendor-payments',
      '/purchases',
      '/purchases/' + purchase.public_id,
      '/pdf/purchase/' + purchase.public_id + '?locale=' + lang + '&format=print'
    ]
    if (receiptIds.length) routes.push('/payments/' + receiptIds[0], '/pdf/payment/' + receiptIds[0] + '?locale=' + lang + '&format=print')
    if (vendorPaymentIds.length) routes.push('/vendor-payments/' + vendorPaymentIds[0], '/pdf/vendor-payment/' + vendorPaymentIds[0] + '?locale=' + lang + '&format=print')
    for (const route of routes) {
      stage = 'Restricted ' + (route.startsWith('/pdf/') ? 'print ' + route.split('/')[2] : route === '/payments' || route === '/vendor-payments' || route === '/purchases' ? route.slice(1) + ' register' : route.split('/')[1] + ' detail')
      const response = await p.goto(origin + route, { waitUntil: 'domcontentloaded' })
      const body = await p.locator('body').innerText()
      observe(response.status() === 403 && here(p) === route.split('?')[0] && !pageLeakScan.test(body) &&
        !body.includes(invoice.number) && !body.includes(purchase.number) &&
        (!vendorPaymentNumber || !body.includes(vendorPaymentNumber)) &&
        !body.includes('150.00') && !body.includes('500.00') &&
        !body.includes('130.00') && !body.includes('400.00') &&
        await p.locator('#document-print, #receipts-search, #supplier-payments-search, #purchases-search, #payment-summary').count() === 0,
        'Direct access denied without document content')
    }
  })
  stage = 'J23 register read effects'
  observe(require('node:util').isDeepStrictEqual(beforeReads, session.counts()), 'Register and preview visits leave tracked business counts unchanged')

}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  const outDir = process.argv[2]
  assert.match(outDir || '', /^[a-zA-Z0-9][a-zA-Z0-9_-]{0,60}$/)
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J22 opening debt, J23 multicurrency statements/settlements, W054/W057/W062/W064/W074/W077/W086/W088 registers and details',
    desktop,
    phone,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    limitations: [
      'Synthetic disposable loopback MariaDB ReleaseUi session only; no hosted/live data or provider calls.',
      'J22 covers customer ILS overdue opening debt and vendor USD opening debt at FX 3.70, guest/restricted 403 gates, invalid empty date rejection, statement inspection, and zero sales/expense/stock side effects.',
      'J23 covers ILS and USD statements separately with partial allocation + unallocated credit/advance (distinct from invoice/purchase remainder and net account balance) and zero stock effects from payments.',
      'Read-only follow-up extends W054 (invoices), W062/W064 (receipts), W074/W077 (purchases), and W086/W088 (vendor payments) with filters, empty/busy states, reset, Back focus restore, authorized print preview, and restricted 403 checks.',
      'Invoice return checks verify q, customer, and status=posted; dateFilter and status=partial are not preserved by TradeRegisterReturn::sales and are checked before navigation.',
      'Does not cover Android native flows, cross-currency settlement FX gains/losses from paying an ILS invoice with a USD account, payment reversals, public share unlock, or PDF binary print layout.'
    ],
    locales: {},
    executedWithoutErrors: false
  }
  for (const lang of ['ar', 'en']) {
    results.locales[lang] = {
      direction: lang === 'ar' ? 'rtl' : 'ltr',
      J22: { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] },
      J23: { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] },
      frames: {},
      errors: []
    }
  }
  const flush = () => {
    const payload = JSON.stringify(results, null, 2) + '\n'
    must(!secretScan.test(payload))
    fs.writeFileSync(path.join(outDir, 'results.json'), payload, { mode: 0o600 })
  }
  flush()

  let browser
  try {
    assert(validCandidate, 'CANDIDATE env var must be a 40-char hex SHA')
    const session = loadSession()
    const auditFn = require('./checks/audit.cjs')
    browser = await require('./browser.cjs')()
    for (const lang of ['ar', 'en']) {
      await runLocale(browser, session, auditFn, lang, outDir, results, flush)
    }
    const statuses = Object.values(results.locales).flatMap(l => [l.J22.status, l.J23.status])
    results.executedWithoutErrors = statuses.every(s => s === 'PASS') &&
      Object.values(results.locales).every(l => l.errors.length === 0)
  } catch (error) {
    process.exitCode = 1
    const line = /statements\.cjs:(\d+):/.exec(error.stack || '')?.[1] || null
    results.stopped = {
      reason: 'Candidate, disposable session, or runtime verification failed',
      line: line ? Number(line) : null
    }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

if (require.main === module) {
  main().catch(() => {
    console.error('Statements probe stopped before completion.')
    process.exitCode = 1
  })
}

module.exports = { exact, mayRequest, shiftIsoDate }

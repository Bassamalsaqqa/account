'use strict'

// Run once in the copied hosted probes after synthetic-fixtures.patch and operator-fixtures.patch.
// Usage: node operator.cjs operator-final
// Neither the private supervisor files nor any browser/network dump is evidence.
const fs = require('node:fs')
const path = require('node:path')
const { randomBytes } = require('node:crypto')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const sha = 'f0a202272304f42e74d099414c77447b38f80be2'
const desktop = { width: 1363, height: 936 }
const tablet = { width: 1024, height: 768 }
const phone = { width: 390, height: 844 }
const narrow = { width: 320, height: 720 }
const sizes = [desktop, tablet, phone, narrow]
const ids = ['J31', ...Array.from({ length: 14 }, (_, i) => 'W' + String(i + 2).padStart(3, '0'))]

const read = f => fs.readFileSync(f, 'utf8')
const must = (ok, msg = 'check failed') => { if (!ok) throw new Error(msg) }
const local = u => u.origin === origin && !u.username && !u.password
const validId = x => typeof x === 'string' && /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(x)
const validInt = x => Number.isInteger(x) && x > 0
const validUuid = x => typeof x === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(x)
const wire = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const forbiddenOutput = /(?:password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32})/i
const noDomDetails = /(?:stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|@example\.test|https?:\/\/)/i

const L = {
  ar: {
    denied: 'دخول المنصة غير متاح',
    supportDenied: 'أنهِ جلسة الدعم للعودة إلى حسابك في المنصة.',
    supportTitle: 'الدعم باسم المالك',
    supportExit: 'إنهاء جلسة الدعم',
    supportInactive: 'لا يمكن الدخول باسم المالك ما دامت الشركة غير نشطة.',
    supportOwnerMissing: 'الدخول باسم المالك غير متاح',
    unknownHealth: 'لا توجد نتيجة فحص',
    healthyHealth: 'المجالات الستة سليمة وقت الفحص المسجل',
    attentionHealth: 'الفحص المسجل يحتاج مراجعة',
    staleHealth: 'مضى أكثر من 24 ساعة على الفحص السابق',
    emptySearch: 'لا توجد نتائج. جرّب جزءًا من اسم الشركة أو معرّفها الكامل.',
    clearSearch: 'مسح البحث',
    matches: 'النتائج',
    billingSummary: 'مواعيد تجديد كل الشركات',
    created: 'تم إنشاء الشركة وحساب المالك',
    emailUnavailable: 'لا يمكن استخدام هذا البريد لمالك جديد',
    unmanaged: 'لم تُحدَّد خطة بعد',
    platformOff: 'هذا الإعداد معطّل على مستوى المنصة.',
    configuredOk: 'تم حفظ شروط الاشتراك بنجاح.',
    renewedOk: 'تم تجديد الاشتراك بنجاح',
    paymentOk: 'تم تسجيل الدفعة بنجاح.',
    overpayment: 'تتجاوز الدفعة المبلغ المتبقي',
    reviewTitle: 'مراجعة البيانات',
    editDetails: 'تعديل البيانات',
    saveTerms: 'حفظ شروط الاشتراك',
    renewButton: 'تسجيل التجديد',
    recordPayment: 'تسجيل الدفعة',
    triageUpdated: 'تم تحديث حالة البلاغ.',
    bugReportsEmpty: 'لا توجد بلاغات تطابق التصفية الحالية.',
    primaryName: 'شركة الأفق للاختبار',
    ownerName: 'UI Release Tester',
    copyOk: 'تم النسخ',
    copyFailed: 'تعذّر النسخ. استخدم التنزيل.',
    reviewOwner: 'لم تبدأ جلسة الدعم',
    subStoreName: 'متجر الاشتراك التجريبي ع',
    inactiveName: 'شركة موقوفة تجريبية',
    noOwnerName: 'شركة بلا مالك نشط',
  },
  en: {
    denied: 'Platform access is unavailable',
    supportDenied: 'End the support session to return to your platform account.',
    supportTitle: 'Support as owner',
    supportExit: 'End support session',
    supportInactive: 'Support as owner is unavailable while this company is inactive.',
    supportOwnerMissing: 'Owner access unavailable',
    unknownHealth: 'No check available',
    healthyHealth: 'Six domains healthy at recorded check',
    attentionHealth: 'Recorded check needs review',
    staleHealth: 'Previous check is over 24 hours old',
    emptySearch: 'No matches. Try part of the company name or its full ID.',
    clearSearch: 'Clear search',
    matches: 'Results',
    billingSummary: 'Renewals across all companies',
    created: 'Company and owner account created',
    emailUnavailable: 'This email cannot be used for a new Owner',
    unmanaged: 'No plan yet',
    platformOff: 'This setting is off for the platform.',
    configuredOk: 'Subscription terms saved successfully.',
    renewedOk: 'Subscription renewed successfully',
    paymentOk: 'Payment receipt recorded successfully.',
    overpayment: 'The payment exceeds the outstanding amount',
    reviewTitle: 'Review details',
    editDetails: 'Edit details',
    saveTerms: 'Save subscription terms',
    renewButton: 'Record renewal',
    recordPayment: 'Record payment',
    triageUpdated: 'Bug report triage status updated.',
    bugReportsEmpty: 'No bug reports match the current filters.',
    primaryName: 'Horizon Test Trading',
    ownerName: 'UI Release Tester',
    copyOk: 'Copied',
    copyFailed: 'Copy failed. Use Download.',
    reviewOwner: 'Support did not start',
    subStoreName: 'Synthetic Subscription Store EN',
    inactiveName: 'Synthetic Inactive Company',
    noOwnerName: 'Synthetic No-Owner Company',
  },
}

function session() {
  const log = read('serve.log')
  function value(k) {
    const hits = [...log.matchAll(new RegExp('^' + k + ': (.+)$', 'gm'))]
    must(hits.length === 1, 'unique serve log key')
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && value('URL') === origin, 'server started on loopback')
  const dir = value('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)), 'isolated session root')
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir, 'private state dir')
  function owned(f) {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077), 'private ownership and mode')
    return s
  }
  must(owned(dir).isDirectory(), 'state dir exists')
  function privateFile(f) {
    must(owned(dir + '/' + f).isFile(), 'private file')
    return JSON.parse(read(dir + '/' + f))
  }
  const state = privateFile('state.json')
  const pid = value('SERVER_PID')
  const db = value('SCHEMA')
  must(
    state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === dir + '/credentials.json' && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid),
    'supervisor state integrity'
  )
  function verify() {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === __dirname + '/app/public', 'server cwd')
    must(
      read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + __dirname + '/app/tests/Support/ReleaseUi/router.php',
      'server cmdline'
    )
  }
  verify()
  const user = privateFile('credentials.json')
  const q = state.fixtures.operator_qa
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email, 'base tester email')
  must(validId(q.primary) && validId(q.inactive) && validId(q.no_owner), 'shared company ids')
  must(validInt(q.primary_id) && validInt(q.owner_id), 'shared numeric ids')
  for (const lang of ['ar', 'en']) {
    const creds = user.operator[lang]
    const lq = q.locales[lang]
    must(creds.email === 'operator.' + lang + '.' + user.email && creds.secret, 'operator creds')
    must(creds.restricted_email === 'restricted.' + lang + '.' + user.email && creds.restricted_secret, 'restricted creds')
    must(validInt(lq.operator_id) && validInt(lq.restricted_id) && validInt(lq.sub_target_id), 'locale numeric ids')
    must(validId(lq.sub_target) && validId(lq.primary_report) && validId(lq.dup_report), 'locale ulids')
    must(/^SYNTH_UNTRUSTED_NOTE_(?:AR|EN)_01$/.test(lq.note_sentinel), 'sentinel token')
  }

  // Read-only checks through the private, owned MariaDB socket. No TCP database client.
  function sql(query) {
    verify()
    const base = process.env.MARIADB_ROOT
    must(path.isAbsolute(base) && fs.lstatSync(root + '/socket').isSocket() && !query.includes(';'), 'mariadb socket')
    return execFileSync(
      path.join(base, 'bin/mariadb'),
      ['--no-defaults', '--protocol=SOCKET', '--socket=' + root + '/socket', '-NB', db,
        '-e', 'START TRANSACTION READ ONLY; SELECT ' + query + '; ROLLBACK'],
      {
        encoding: 'utf8',
        timeout: 10000,
        stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, LD_LIBRARY_PATH: base + '/lib/x86_64-linux-gnu' },
      }
    ).trimEnd()
  }
  must(sql('@@datadir,@@port,DATABASE()') === root + '/data/\t3342\t' + db, 'disposable socket schema')

  function counts() {
    const tables = ['sales_invoices', 'sales_invoice_lines', 'posting_batches', 'stock_movements', 'customer_payments']
    const row = sql(tables.map(t => '(SELECT COUNT(*) FROM ' + t + ')').join(',')).split('\t')
    must(row.length === tables.length && row.every(n => /^\d+$/.test(n)), 'economic table counts')
    return Object.fromEntries(tables.map((t, i) => [t, Number(row[i])]))
  }

  function scalarInt(expr) {
    const out = sql(expr)
    must(/^\d+$/.test(out), 'scalar integer sql')
    return Number(out)
  }

  function auditCount(eventKey, actorId = null, companyId = null) {
    must(/^[a-z][a-z0-9._]+$/.test(eventKey), 'event key')
    const clauses = ["event_key='" + eventKey + "'"]
    if (actorId !== null) { must(validInt(actorId)); clauses.push('actor_user_id=' + actorId) }
    if (companyId !== null) { must(validInt(companyId)); clauses.push('company_id=' + companyId) }
    return scalarInt('COUNT(*) FROM platform_audit_events WHERE ' + clauses.join(' AND '))
  }

  function latestSupportPair(actorId, companyId) {
    must(validInt(actorId) && validInt(companyId), 'support pair ids')
    const raw = sql(
      "event_key, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.correlation_id')),''), " +
      "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.owner_user_id')),''), " +
      "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata,'$.exit_reason')),'') " +
      "FROM platform_audit_events WHERE actor_user_id=" + actorId +
      ' AND company_id=' + companyId + " AND event_key IN ('support.started','support.ended') " +
      'ORDER BY id DESC LIMIT 2'
    )
    if (!raw) return []
    return raw.split('\n').map(line => line.split('\t'))
  }

  function userLocale(userId) {
    must(validInt(userId), 'user id')
    return sql('locale FROM users WHERE id=' + userId)
  }

  function companyCount() {
    return scalarInt('COUNT(*) FROM companies')
  }

  function subscriptionState(companyId) {
    must(validInt(companyId), 'company id')
    const raw = sql(
      "CONCAT(revision,'|',enforcement_enabled,'|',renews_on,'|'," +
      '(SELECT COUNT(*) FROM platform_subscription_charges WHERE company_id=' + companyId + "),'|'," +
      '(SELECT COUNT(*) FROM platform_subscription_payments WHERE company_id=' + companyId + ")) " +
      'FROM platform_subscriptions WHERE company_id=' + companyId
    )
    if (!raw) return null
    const [revision, enforcement, renewsOn, charges, payments] = raw.split('|')
    return {
      revision: Number(revision),
      enforcement: Number(enforcement),
      renewsOn,
      charges: Number(charges),
      payments: Number(payments),
    }
  }

  function latestPaymentAmount(companyId) {
    must(validInt(companyId), 'company id')
    return sql('amount FROM platform_subscription_payments WHERE company_id=' + companyId + ' ORDER BY id DESC LIMIT 1')
  }

  function bugReportState(publicRef) {
    must(validId(publicRef), 'bug report ref')
    const raw = sql(
      "CONCAT(status,'|',COALESCE(duplicate_of_id,0),'|',COALESCE(fixed_release_sha,''),'|',COALESCE(verified_by_user_id,0)) " +
      "FROM bug_reports WHERE public_ref='" + publicRef + "'"
    )
    const [status, dupId, fixedSha, verifiedBy] = raw.split('|')
    return { status, dupId: Number(dupId), fixedSha, verifiedBy: Number(verifiedBy) }
  }

  function reportId(publicRef) {
    must(validId(publicRef), 'bug report ref')
    return scalarInt("id FROM bug_reports WHERE public_ref='" + publicRef + "'")
  }

  function provisionedCompany(publicId) {
    must(validId(publicId), 'provisioned public id')
    const raw = sql(
      "CONCAT(c.status,'|',COALESCE((SELECT enabled FROM ai_company_policies WHERE company_id=c.id LIMIT 1),0),'|'," +
      "(SELECT COUNT(*) FROM platform_provisioning_requests WHERE company_id=c.id),'|'," +
      "(SELECT COUNT(*) FROM platform_audit_events WHERE company_id=c.id AND event_key='company.provisioned')) " +
      "FROM companies c WHERE c.public_id='" + publicId + "'"
    )
    const [status, aiEnabled, provReqs, auditRows] = raw.split('|')
    return { status, aiEnabled: Number(aiEnabled), provReqs: Number(provReqs), auditRows: Number(auditRows) }
  }

  return {
    verify, user, q, counts, auditCount, latestSupportPair, userLocale,
    companyCount, subscriptionState, latestPaymentAmount, bugReportState, reportId, provisionedCompany,
  }
}

async function localeRun(browser, s, lang, results, flush) {
  const english = lang === 'en'
  const text = L[lang]
  const other = english ? 'ar' : 'en'
  const creds = s.user.operator[lang]
  const lq = s.q.locales[lang]
  const output = results.locales[lang]
  const subUrl = '/platform/companies/' + lq.sub_target + '/subscription'
  const primaryUrl = '/platform/companies/' + s.q.primary
  const reportUrl = '/platform/bug-reports/' + lq.primary_report
  const briefUrl = reportUrl + '/brief'

  let targets = []
  let stage = ''
  let p = null
  let ctx = null
  let allow = null
  let inSupport = false
  let blocked = 0
  let runtimeErrors = 0

  const $ = sel => p.locator(sel)
  const here = () => { const u = new URL(p.url()); must(local(u), 'loopback url'); return u.pathname }

  // Keep collecting downstream evidence even if a visual condition fails.
  function observe(id, ok, label, evidence = {}) {
    output[id].assertions.push({ stage, check: label, ok: !!ok, ...evidence })
    if (!ok) output[id].status = 'FAIL'
  }

  let planned = null
  async function submitObserved(id, selector, method, endpoint, fail = false) {
    must(!planned, 'one pending observation')
    const operation = endpoint.split('/').pop()
    const item = planned = { selector, method, endpoint, fail }
    try {
      await $(selector).click()
      check(item.seen, 'Expected native navigation intercepted once')
      if (!fail) {
        const state = item.state || {}
        observe(id, state.disabled || state.busy || state.status,
          'Pending form exposes disabled control, busy state or visible status', { operation, ...state })
      }
    } finally {
      planned = null
    }
  }

  async function failureThenBack(id, selector, method, endpoint) {
    const previous = p.url()
    const [response] = await Promise.all([
      p.waitForResponse(r => r.request().method() === method && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),
      submitObserved(id, selector, method, endpoint, true),
    ])
    check(response.status() === 503 && here() === endpoint, 'Synthetic pre-dispatch failure reached from real control')
    await p.goBack({waitUntil:'domcontentloaded'})
    check(p.url() === previous, 'Browser Back recovers original screen after synthetic failure')
    await localized()
    await $(selector).waitFor()
  }

  async function returned(id, selector) {
    await ready()
    const metrics = await $(selector).evaluate(el => {
      const r = el.getBoundingClientRect()
      const top = document.querySelector('header')?.getBoundingClientRect().bottom || 0
      const y = (Math.max(top,r.top) + Math.min(innerHeight,r.bottom)) / 2
      return { visible: y >= top && y < innerHeight && el.contains(document.elementFromPoint(r.left+r.width/2,y)),
        scrolled: scrollY > 0, focused: el.contains(document.activeElement) }
    })
    observe(id, metrics.visible, 'Returned row is on screen and unobstructed before further interaction', metrics)
    return metrics
  }

  function step(keys, label) {
    targets = keys.split(' ')
    stage = label
  }

  function check(ok, label, evidence = {}) {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({ stage, check: label, ok: !!ok, ...evidence })
      if (!ok) row.status = 'FAIL'
    }
    must(ok, label)
  }

  function end(keys, status = 'PASS', reason = null) {
    for (const key of keys.split(' ')) {
      const row = output[key]
      if (row.status !== 'FAIL') row.status = status
      if (reason && !row.exceptions.includes(reason)) row.exceptions.push(reason)
    }
  }

  function allowed(request) {
    const u = new URL(request.url())
    const verb = request.method()
    if (!local(u)) return false
    if (allow && verb === allow[0] && u.pathname === allow[1]) return true
    if (verb === 'GET' && !u.pathname.startsWith('/user/')) return true
    if (verb !== 'POST') return false
    const at = here()
    if (u.pathname === '/login' && at === '/login') return true
    if (u.pathname === '/locale') return true
    if (u.pathname === '/logout') return true
    if (u.pathname === '/platform/companies' && at === '/platform/companies/create') return true
    if (/^\/platform\/companies\/[0-7][0-9A-HJKMNP-TV-Z]{25}\/subscription\/(?:configure|renew|payment)$/.test(u.pathname) &&
      at === u.pathname.replace(/\/(?:configure|renew|payment)$/, '')) return true
    if (/^\/platform\/companies\/[0-7][0-9A-HJKMNP-TV-Z]{25}\/support$/.test(u.pathname) &&
      at === u.pathname.replace(/\/support$/, '')) return true
    if (u.pathname === '/platform/support/end' && inSupport) return true
    if (u.pathname === '/platform/support/locale' && inSupport) return true
    if (/^\/platform\/bug-reports\/[0-7][0-9A-HJKMNP-TV-Z]{25}\/triage$/.test(u.pathname) &&
      at === u.pathname.replace(/\/triage$/, '')) return true
    if (wire.test(u.pathname) && at === '/confirm-password') {
      const calls = request.postDataJSON()?.components?.flatMap(c => c.calls) || []
      return calls.length === 1 && calls[0].method === 'confirmPassword'
    }
    return false
  }

  async function run(keys, label, fn) {
    step(keys, label)
    blocked = 0
    runtimeErrors = 0
    inSupport = false
    allow = null
    try {
      s.verify()
      ctx = await browser.newContext({
        hasTouch: true,
        viewport: desktop,
        deviceScaleFactor: 1,
        locale: english ? 'en-GB' : 'ar-PS',
        timezoneId: 'Asia/Hebron',
        colorScheme: 'light',
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
        acceptDownloads: true,
      })
      await ctx.route('**/*', async route => {
        let ok = false
        try { ok = allowed(route.request()) } catch {}
        if (!ok) blocked++
        const item = planned
        const req = route.request()
        if (ok && item && req.isNavigationRequest() && req.frame() === p.mainFrame() &&
            req.method() === item.method && new URL(req.url()).pathname === item.endpoint) {
          if (item.seen) { blocked++; return route.abort() }
          item.seen = true
          if (item.fail) return route.fulfill({status:503, contentType:'text/plain', body:'Synthetic service unavailable'})
          await new Promise(resolve => setTimeout(resolve, 350))

        }
        await (ok ? route.continue() : route.abort()).catch(() => {})
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      await ctx.exposeFunction('observeOnSubmit', state => {
        if (planned && planned.endpoint === state.endpoint) planned.state = state
      })
      await ctx.addInitScript(() => {
        window.addEventListener('submit', event => {
          const button = event.submitter
          const form = event.target
          if (!button) return
          setTimeout(() => window.observeOnSubmit({
            endpoint: new URL(form.action).pathname,
            disabled: button.matches(':disabled,[aria-disabled=true]'),
            busy: !!button.closest('[aria-busy=true]'),
            status: Array.from(form.querySelectorAll('[role=status]')).some(el =>
              el.getClientRects().length && el.innerText.trim().length > 0),
          }), 75)
        }, true)
      })
      p = await ctx.newPage()
      p.setDefaultTimeout(10000)
      p.setDefaultNavigationTimeout(18000)
      p.on('pageerror', () => runtimeErrors++)
      await fn()
    } catch (err) {
      const line = Number(/operator\.cjs:(\d+):/.exec(err.stack || '')?.[1]) || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({
          stage,
          line,
          reason: err.name === 'TimeoutError' ? 'timeout' : 'workflow stopped',
        })
      }
    } finally {
      if (ctx) await ctx.close().catch(() => {})
      planned = null
      ctx = p = allow = null
      inSupport = false
      output.runs.push({ name: label, blocked, runtimeErrors })
      flush()
    }
  }

  async function go(url, status = 200, dest = url.split('?')[0]) {
    const target = new URL(url, origin)
    must(local(target), 'local target')
    const res = await p.goto(target.href, { waitUntil: 'domcontentloaded' })
    check(res.status() === status && here() === dest, 'Expected destination and HTTP status', { http: res.status() })
    return res
  }

  async function localized(expected = lang) {
    const match = await p.evaluate(([l, d]) => (
      document.documentElement.lang === l &&
      document.documentElement.dir === d &&
      getComputedStyle(document.documentElement).direction === d
    ), [expected, expected === 'ar' ? 'rtl' : 'ltr'])
    check(match, 'Page language and computed direction', { locale: expected })
  }

  async function ready() {
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await p.evaluate(async () => {
      await document.fonts.ready
      await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
    })
  }

  async function postClick(selector, endpoint, expectedDest, expectedStatus = 302) {
    const button = $(selector)
    await button.waitFor()
    const [response] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),
      endpoint.startsWith('/platform/') ? submitObserved(endpoint === '/platform/companies' ? 'W004' : endpoint.startsWith(subUrl + '/') ? 'W007' : targets.find(k => k.startsWith('W')), selector, 'POST', endpoint) : button.click(),
    ])
    check(response.status() === expectedStatus && here() === expectedDest, 'Native POST and destination', {
      http: response.status(),
    })
    return response
  }

  async function ensureLanguage(targetLang = lang) {
    if (await $('html').getAttribute('lang') !== targetLang) {
      await postClick('form[action$="/locale"]:has(input[value="' + targetLang + '"]) button[type=submit]', '/locale', here())
    }
    await localized(targetLang)
  }

  async function loginAs(email, secret, expectedDest) {
    await go('/login')
    await ensureLanguage(lang)
    await ready()
    await $('#email').fill(email)
    await $('#password').fill(secret)
    await postClick('form:has(#email) button[type=submit]', '/login', expectedDest)
    await localized(lang)
  }

  async function confirmPasswordFlow(secret, expectedDest) {
    check(here() === '/confirm-password', 'Redirected to credential reconfirmation')
    await ready()
    await localized(lang)
    // Wrong credential first
    await $('#password').fill('Wrong-' + randomBytes(12).toString('hex'))
    await $('form:has(#password) button[type=submit]').click()
    await $('#password-error[role=alert]').waitFor()
    check(await $('#password').getAttribute('aria-invalid') === 'true', 'Rejected reconfirmation linked error')
    // Valid credential
    await $('#password').fill(secret)
    await Promise.all([
      p.waitForURL(u => u.pathname === expectedDest),
      $('form:has(#password) button[type=submit]').click(),
    ])
    await localized(lang)
    check(here() === expectedDest, 'Reconfirmation returns to intended route')
  }

  async function probePostDenied(routePath, expectedStatus = 403, body = {}) {
    allow = ['POST', routePath]
    try {
      const status = await p.evaluate(async ([route, payload]) => {
        const token = document.querySelector('meta[name=csrf-token]')?.content || ''
        const response = await fetch(route, {
          method: 'POST',
          headers: {
            'Accept': 'text/html',
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-CSRF-TOKEN': token,
          },
          redirect: 'manual',
          credentials: 'same-origin',
          body: new URLSearchParams(payload).toString(),
        })
        await response.body?.cancel()
        return response.status
      }, [routePath, body])
      check(status === expectedStatus, 'Direct POST rejected as expected', { http: status })
    } finally {
      allow = null
    }
  }

  async function linkedError(id) {
    const el = $('#' + id)
    await $('#' + id + '-error').waitFor()
    const ok = await el.evaluate(e => {
      const err = document.getElementById(e.id + '-error')
      return e.getAttribute('aria-invalid') === 'true' &&
        (e.getAttribute('aria-describedby') || '').split(/\s+/).includes(err.id) &&
        !!err.innerText.trim()
    })
    check(ok, 'Invalid field linked to localized inline error')
  }

  async function shot(name, viewports = [desktop, phone, narrow], opts = {}) {
    const at = here()
    must(
      at !== '/login' && at !== '/confirm-password',
      'Never capture credential or auth screens'
    )
    await localized(opts.locale || lang)
    for (const size of viewports) {
      await p.setViewportSize(size)
      await p.evaluate(async () => {
        await document.fonts.ready
        await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
      })
      const safe = await p.evaluate(([candidateSha, allowPopulated]) => {
        const bodyText = document.body.innerText.replaceAll(candidateSha, '')
        if (/@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|exception|\.php:\d|SQLSTATE|dev_ui_tester|operator\.|restricted\.|sub\.owner|inactive\.owner|former\.owner|APP_KEY|eyJ|OpQA!|RoQA!/i.test(bodyText)) {
          return false
        }
        if ([...document.querySelectorAll('input[type=password]')].some(n => !!n.value)) {
          return false
        }
        if (!allowPopulated && [...document.querySelectorAll('form[action$="/platform/companies"] input:not([type=hidden]):not([type=checkbox]):not([type=radio])')].some(n => !!n.value)) {
          return false
        }
        return true
      }, [sha, !!opts.allowPopulated])
      must(safe, 'Screenshot hygiene check failed on ' + name)
      const metrics = await p.evaluate(() => {
        const selector = [
          'a[href]', 'button', 'input:not([type=hidden])', 'select', 'textarea', 'summary',
          '[contenteditable=true]', '[tabindex]:not([tabindex="-1"])', '[onclick]',
          ...'button link checkbox radio switch combobox option tab menuitem menuitemcheckbox menuitemradio slider spinbutton'.split(' ').map(role => '[role="' + role + '"]'),
        ].join(',')
        const modal = document.querySelector('dialog:modal')
        const visible = el => (!modal || modal.contains(el)) && !el.closest('[inert]') &&
          !el.matches('.app-skip-link:not(:focus)') &&
          el.checkVisibility({opacityProperty:true, visibilityProperty:true}) &&
          getComputedStyle(el).pointerEvents !== 'none' &&
          [...el.getClientRects()].some(r => r.width > 0 && r.height > 0)
        const shortTargets = []
        let touchCount = 0, inlineLinks = 0, minTouchHeight = Infinity, minTouchWidth = Infinity
        for (const el of document.querySelectorAll(selector)) {
          if (!visible(el)) continue
          // Only exempt links embedded in running prose, never navigation or row actions.
          if (el.matches('a[href]:not([role]):not([data-row-link])') &&
              !el.closest('nav, [role=navigation], tr, [role=row]') &&
              getComputedStyle(el).display === 'inline' && el.parentElement.matches('p, span, small, li, dd, label') &&
              [...el.parentElement.childNodes].some(n => n.nodeType === Node.TEXT_NODE && /\p{L}/u.test(n.textContent))) {
            inlineLinks++
            continue
          }
          let box = el.getBoundingClientRect()
          // A wrapping check/radio label is itself a native activation surface.
          if (el.matches('input[type=checkbox], input[type=radio]')) {
            const label = el.closest('label')
            if (label?.control === el && visible(label) && label.getClientRects().length === 1) {
              const r = label.getBoundingClientRect()
              if (r.width >= box.width && r.height >= box.height) box = r
            }
          }
          const {width, height} = box
          touchCount++
          minTouchHeight = Math.min(minTouchHeight, height)
          minTouchWidth = Math.min(minTouchWidth, width)
          if (width >= 44 && height >= 44) continue
          const region = ['dialog','nav','header','aside','form','main','footer'].find(tag => el.closest(tag)) || 'other'
          const kind = ['a','button','input','select','textarea','summary'].find(tag => el.matches(tag)) || 'custom'
          shortTargets.push({region, kind, ordinal:touchCount, width, height})
        }
        return {overflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
          touchCount, inlineLinks, shortTargets, minTouchHeight:touchCount ? minTouchHeight : null,
          minTouchWidth:touchCount ? minTouchWidth : null}
      })
      const file = name + '__' + lang + '__' + size.width + 'x' + size.height + '.png'
      await p.screenshot({ path: 'operator-final/' + file, animations: 'disabled', caret: 'hide' })
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = { ...size, ...metrics }
      output.frames[file].coarse = await p.evaluate(()=>matchMedia('(pointer: coarse)').matches)
      check(output.frames[file].coarse,'Coarse pointer mode enabled')
      const sized = metrics.touchCount > 0 && !metrics.shortTargets.length
      // Record failures without losing subsequent viewport or journey evidence.
      for (const key of targets) observe(key, sized, 'Standalone coarse targets at least 44 by 44 CSS pixels',
        {frame:file, measured:metrics.touchCount, short:metrics.shortTargets.length})
      if (metrics.overflow > 1 || !sized) {
        for (const key of targets) output[key].exceptions.push('Review geometry in ' + file)
      }
    }
    await p.setViewportSize(opts.returnSize || desktop)
  }

  // Run 1: Business owner has zero platform access (J31, W002-W015 denial).
  await run('J31 W002 W003 W004 W005 W006 W007 W008 W009 W010 W011 W012 W013 W014 W015', 'Business owner denial', async () => {
    const deniedBefore = s.auditCount('access.denied', s.q.owner_id)
    await loginAs(s.user.email, s.user.password, '/dashboard')
    check(!await $('a[href$="/platform"]').count(), 'Owner sidebar omits platform entry')
    for (const route of [
      '/platform',
      '/platform/companies/create',
      primaryUrl,
      subUrl,
      '/platform/audit',
      '/platform/bug-reports',
      reportUrl,
    ]) {
      await go(route, 403)
      await localized(lang)
      check(
        (await $('h1').innerText()).includes(text.denied) &&
        !await $('a[href$="/platform/companies/create"], a[href$="/platform/audit"], form[action$="/support"]').count(),
        'Owner denied platform view without privileged controls'
      )
      if (route === '/platform') {
        check(!await $('#platform-sidebar p').filter({hasText: /^(Platform operator|مسؤول المنصة)$/}).count(), 'Denied owner has no operator badge')
        await shot('platform-denied', [desktop, phone, narrow])
      }
    }
    await go(briefUrl, 403)
    await probePostDenied('/platform/companies', 403)
    await probePostDenied(subUrl + '/configure', 403)
    await probePostDenied(primaryUrl + '/support', 403)
    await probePostDenied(reportUrl + '/triage', 403)
    await probePostDenied('/platform/support/locale', 403, { locale: other })
    const deniedAfter = s.auditCount('access.denied', s.q.owner_id)
    check(deniedAfter > deniedBefore, 'Owner denial events recorded in audit log', { delta: deniedAfter - deniedBefore })
  })

  // Run 2: Restricted operator comparison (company.read + support.bug_reports.view only).
  await run('W002 W003 W004 W005 W006 W007 W008 W009 W012 W013 W014 W015', 'Restricted operator comparison', async () => {
    const deniedBefore = s.auditCount('access.denied', lq.restricted_id)
    await loginAs(creds.restricted_email, creds.restricted_secret, '/companies/setup')
    await $('a[href$="/platform"]').click()
    await p.waitForURL(origin + '/platform')
    await localized(lang)
    check(
      await $('#platform-sidebar a[href$="/platform"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform/bug-reports"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform/companies/create"]').count() === 0 &&
      await $('#platform-sidebar a[href$="/platform/audit"]').count() === 0,
      'Restricted desktop sidebar shows only permitted links'
    )
    // Open summary and confirm billing summary is absent
    await $('main details summary').first().click()
    check(!(await $('main details').first().innerText()).includes(text.billingSummary), 'Restricted summary omits billing counts')
    // Mobile drawer check for restricted operator
    await p.setViewportSize(phone)
    await $('#platform-drawer-open').click()
    await $('#platform-mobile-drawer[open]').waitFor()
    check(
      await $('#platform-mobile-drawer a[href$="/platform/companies/create"]').count() === 0 &&
      await $('#platform-mobile-drawer a[href$="/platform/audit"]').count() === 0 &&
      await $('#platform-mobile-drawer a[href$="/platform/bug-reports"]').count() === 1,
      'Restricted mobile drawer omits ungranted links'
    )
    await shot('platform-restricted-drawer', [phone])
    await p.keyboard.press('Escape')
    await p.setViewportSize(desktop)
    // Company read allowed, subscription & support absent
    await go(primaryUrl, 200)
    check(
      !await $('a[href$="/subscription"]').count() &&
      !await $('form[action$="/support"]').count(),
      'Restricted company detail omits subscription and support actions'
    )
    // Bug report read and brief allowed, triage form absent
    await go('/platform/bug-reports', 200)
    await go(reportUrl, 200)
    check(!await $('#triage').count(), 'Restricted bug report omits triage form')
    const briefStatus = await p.evaluate(async url => {
      const r = await fetch(url, { credentials: 'same-origin' })
      const ok = r.ok && (r.headers.get('content-type') || '').startsWith('text/plain')
      await r.body?.cancel()
      return { status: r.status, ok }
    }, briefUrl)
    check(briefStatus.status === 200 && briefStatus.ok, 'Restricted operator can download sanitized brief', briefStatus)
    // Ungranted GET & POST denied
    for (const deniedRoute of ['/platform/companies/create', subUrl, '/platform/audit']) {
      await go(deniedRoute, 403)
      check((await $('h1').innerText()).includes(text.denied), 'Restricted operator denied ungranted route')
    }
    await probePostDenied('/platform/companies', 403)
    await probePostDenied(subUrl + '/configure', 403)
    await probePostDenied(primaryUrl + '/support', 403)
    await probePostDenied(reportUrl + '/triage', 403)
    const deniedAfter = s.auditCount('access.denied', lq.restricted_id)
    check(deniedAfter > deniedBefore, 'Restricted denial events recorded in audit log', { delta: deniedAfter - deniedBefore })
  })

  // Run 3: Full operator directory (W002), health states, search, pagination, return position, drawer & company reads (W005).
  await run('W002 W005', 'Operator directory, drawer and company read views', async () => {
    await loginAs(creds.email, creds.secret, '/companies/setup')
    await $('a[href$="/platform"]').click()
    await p.waitForURL(origin + '/platform')
    await localized(lang)
    check(
      await $('#platform-sidebar a[href$="/platform"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform/companies/create"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform/audit"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform/bug-reports"]').count() === 1 &&
      await $('#platform-sidebar a[href$="/platform"]').getAttribute('aria-current') === 'page',
      'Full operator sidebar shows all four links with active marker'
    )
    await $('main details summary').first().click()
    const summaryText = await $('main details').first().innerText()
    check(summaryText.includes(text.billingSummary), 'Full operator summary includes billing renewal section')
    const listText = await $('main ul[aria-label]').innerText()
    check(
      listText.includes(text.unknownHealth) &&
      listText.includes(text.healthyHealth) &&
      listText.includes(text.attentionHealth) &&
      listText.includes(text.staleHealth),
      'All four health snapshot states render accurately in directory'
    )
    await shot('platform-directory', sizes)


    await p.setViewportSize(narrow)
    const last = $('main a[id^="company-"]').last()
    const rowId = await last.getAttribute('id')
    await last.scrollIntoViewIfNeeded()
    check(await p.evaluate(() => scrollY > 0), 'Directory scrolled before opening final company')
    await Promise.all([p.waitForEvent('domcontentloaded'), last.click()])
    await Promise.all([p.waitForEvent('domcontentloaded'), $('main a[href$="#'+rowId+'"]').click()])
    const position = await returned('W002', '#'+rowId)
    observe('W002', position.scrolled && new URL(p.url()).hash === '#'+rowId, 'Deep company anchor restores scroll')
    await p.setViewportSize(desktop)
    // Search by exact public_id & return position preservation
    await $('#platform-search').fill(lq.sub_target)
    await Promise.all([
      p.waitForURL(u => u.pathname === '/platform' && u.searchParams.get('q') === lq.sub_target),
      submitObserved('W002', 'form[role="search"] button[type=submit]', 'GET', '/platform'),
    ])
    check(await $('main ul[aria-label] li').count() === 1, 'Exact company ID search yields single match')
    check((await $('main').innerText()).includes(text.matches), 'Filtered result count shown')
    await $('#company-' + lq.sub_target).click()
    await p.waitForURL(u => u.pathname === '/platform/companies/' + lq.sub_target)
    const backHref = await $('main a').first().getAttribute('href')
    check(backHref.includes('q=' + lq.sub_target) && backHref.endsWith('#company-' + lq.sub_target), 'Back link preserves search and anchor')
    await $('main a').first().click()
    await p.waitForURL(u => u.pathname === '/platform' && u.searchParams.get('q') === lq.sub_target)
    // Clear search
    await $('main a:has-text("' + text.clearSearch + '")').click()
    await p.waitForURL(u => u.pathname === '/platform' && !u.searchParams.has('q'))
    // Empty search match
    await $('#platform-search').fill('NO_MATCH_COMPANY_ZZZZ')
    await Promise.all([
      p.waitForURL(u => u.pathname === '/platform' && u.searchParams.get('q') === 'NO_MATCH_COMPANY_ZZZZ'),
      $('form[role="search"] button[type=submit]').click(),
    ])
    check((await $('main').innerText()).includes(text.emptySearch), 'Empty search displays localized empty state')
    await $('main a:has-text("' + text.clearSearch + '")').click()
    await p.waitForURL(u => u.pathname === '/platform' && !u.searchParams.has('q'), {waitUntil:'domcontentloaded'})
    await $('main a[id^="company-"]').first().waitFor({state:'visible'})
    check(await $('main a[id^="company-"]').count() > 0 && !await $('#platform-search').inputValue(), 'Clear restores companies after no matches')
    await go('/platform?page=999', 200)
    const firstPage = $('main ul[aria-label] a[href*="page=1"]')
    await firstPage.click()
    await p.waitForURL(u => u.pathname === '/platform' && u.searchParams.get('page') === '1', {waitUntil:'domcontentloaded'})
    await $('main a[id^="company-"]').first().waitFor({state:'visible'})
    check(await $('main a[id^="company-"]').count() > 0, 'Empty page recovery link restores companies')
    // Validation error (>100 chars)
    await go('/platform', 200)
    await $('#platform-search').evaluate(el => el.removeAttribute('maxlength'))
    await $('#platform-search').fill('X'.repeat(101))
    await Promise.all([
      p.waitForEvent('domcontentloaded'),
      $('form[role="search"] button[type=submit]').click(),
    ])
    await linkedError('platform-search')
    // Page-size selector
    await go('/platform', 200)
    await Promise.all([
      p.waitForURL(u => u.pathname === '/platform' && u.searchParams.get('per_page') === '100'),
      $('#table-page-size-page').selectOption('100'),
    ])
    check(await $('#table-page-size-page').inputValue() === '100', 'Page size control persists selection')

    // Platform drawer lifecycle across tablet/phone/narrow + auto-close on resize to desktop
    await p.setViewportSize(tablet)
    check(await $('#platform-drawer-open').isVisible() && !await $('#platform-sidebar').isVisible(), 'Tablet shows drawer trigger')
    await p.setViewportSize(phone)
    const openBtn = $('#platform-drawer-open')
    const drawerBox = await openBtn.boundingBox()
    check(drawerBox && drawerBox.height >= 44 && drawerBox.width >= 44, 'Mobile drawer trigger meets 44px touch target')
    await openBtn.click()
    await $('#platform-mobile-drawer[open]').waitFor()
    check(
      await openBtn.getAttribute('aria-expanded') === 'true' &&
      await $('#platform-drawer-close').evaluate(e => document.activeElement === e),
      'Drawer opens modal and focuses close control'
    )
    check(
      await $('#platform-mobile-drawer a[href$="/platform"]').count() === 1 &&
      await $('#platform-mobile-drawer a[href$="/platform/companies/create"]').count() === 1 &&
      await $('#platform-mobile-drawer a[href$="/platform/audit"]').count() === 1 &&
      await $('#platform-mobile-drawer a[href$="/platform/bug-reports"]').count() === 1,
      'Mobile drawer lists all four operator links'
    )
    await shot('platform-drawer', [phone, narrow], {returnSize: phone})
    check(await $('#platform-mobile-drawer[open]').isVisible(),'Mobile drawer remains open until Escape')
    // Close via Escape
    await p.keyboard.press('Escape')
    await p.waitForFunction(() => !document.getElementById('platform-mobile-drawer')?.open && document.getElementById('platform-drawer-open').getAttribute('aria-expanded')==='false')
    check(
      await openBtn.getAttribute('aria-expanded') === 'false' &&
      await openBtn.evaluate(e => document.activeElement === e),
      'Escape closes drawer and restores focus to trigger'
    )
    // Close via backdrop click
    await openBtn.click()
    await $('#platform-mobile-drawer[open]').waitFor()
    await p.mouse.click(english ? phone.width - 6 : 6, 40)
    await p.waitForFunction(() => !document.getElementById('platform-mobile-drawer')?.open)
    // Auto-close when resizing to desktop
    await openBtn.click()
    await $('#platform-mobile-drawer[open]').waitFor()
    await p.setViewportSize(desktop)
    await p.waitForFunction(() => !document.getElementById('platform-mobile-drawer')?.open)
    check(await $('#platform-sidebar').isVisible(), 'Resize to desktop closes drawer and shows rail')

    // W005 company detail variants
    step('W005', 'Company detail views and support eligibility states')
    await go(primaryUrl, 200)
    check(
      (await $('#company-title').innerText()).includes(text.primaryName) &&
      await $('a[href$="/subscription"]').isVisible() &&
      await $('form[action$="/support"]').count() === 1,
      'Primary active company shows subscription action and support form'
    )
    observe('W005', (await $('section[aria-labelledby="company-title"]').innerText()).includes(s.q.primary),
      'Company header identifies selected tenant by public ID')
    await shot('platform-company', [desktop, phone, narrow])

    await go('/platform/companies/' + lq.sub_target, 200)
    check(
      (await $('#company-title').innerText()).includes(text.subStoreName) &&
      (await $('main').innerText()).includes(text.healthyHealth),
      'Healthy company detail renders checked status'
    )

    await go('/platform/companies/' + s.q.inactive, 200)
    check(
      (await $('#company-title').innerText()).includes(text.inactiveName) &&
      (await $('main').innerText()).includes(text.supportInactive) &&
      (await $('main').innerText()).includes(text.attentionHealth) &&
      !await $('form[action$="/support"]').count(),
      'Inactive company blocks support start and shows attention health'
    )

    await go('/platform/companies/' + s.q.no_owner, 200)
    check(
      (await $('#company-title').innerText()).includes(text.noOwnerName) &&
      (await $('main').innerText()).includes(text.supportOwnerMissing) &&
      (await $('main').innerText()).includes(text.staleHealth) &&
      !await $('form[action$="/support"]').count(),
      'Company without active owner blocks support start and shows stale health'
    )

    await go('/platform/companies/01AAAAAAAAAAAAAAAAAAAAAAAA', 404)
    end('W002', 'PASS', 'Populated synthetic directory verified; empty-database initial state not run.')
    end('W005')
  })

  // Run 4: Provisioning form (W003) and creation with credential reconfirmation (W004).
  await run('W003 W004', 'Company provisioning form, review step, reconfirmation and create', async () => {
    await loginAs(creds.email, creds.secret, '/companies/setup')
    await go('/platform/companies/create', 200)
    await ready()
    await shot('platform-create', [desktop, phone, narrow])
    await p.setViewportSize(narrow)
    const reviewButton = $('button:has-text("' + text.reviewTitle + '")')
    await reviewButton.scrollIntoViewIfNeeded()
    await p.evaluate(() => window.scrollTo(0,0))
    await ready()
    observe('W003', await reviewButton.evaluate(el => {
      const r = el.getBoundingClientRect()
      return r.top >= 0 && r.bottom <= innerHeight
    }), 'Review action remains visible at top of long mobile form')
    await p.setViewportSize(desktop)
    // Back link before editing
    await $('main a[href$="/platform"]').last().click()
    await p.waitForURL(origin + '/platform')
    await go('/platform/companies/create', 200)
    await ready()

    // Dismiss the browser's leave prompt while the draft has only a synthetic company name.
    await $('#name_ar').fill('QA draft')
    let dismissed = false
    p.once('dialog', async dialog => {
      dismissed = dialog.type() === 'beforeunload'
      await dialog.dismiss()
    })
    await $('main a[href$="/platform"]').last().click()
    check(dismissed && here() === '/platform/companies/create' && await $('#name_ar').inputValue() === 'QA draft',
      'Cancelling navigation preserves the edited company draft')
    await $('#name_ar').fill('')

    // Empty review click rejected by browser validity
    await $('button:has-text("' + text.reviewTitle + '")').click()
    check(!await $('button[type=submit]:has-text("' + text.editDetails + '")').isVisible() &&
      await $('#name_ar').isVisible(), 'Empty form stays on edit step')

    observe('W003', await $('#name_ar').evaluate(el => el.validity.valueMissing && document.activeElement === el),
      'Empty review focuses the first missing required field')
    const freshTag = lang.toUpperCase() + '-' + randomBytes(3).toString('hex').toUpperCase()
    const freshEmail = 'synth.prov.' + lang + '.' + randomBytes(4).toString('hex') + '@example.test'
    const freshSecret = 'Prov!' + randomBytes(12).toString('hex')
    const countBefore = s.companyCount()

    async function fillProvisionForm(ownerEmail) {
      await $('#name_ar').fill('متجر منشأ ' + freshTag)
      await $('#name_en').fill('Provisioned Shop ' + freshTag)
      await $('#base_currency_code').selectOption('ILS')
      await $('#default_locale').selectOption(lang)
      await $('#timezone').selectOption('Asia/Hebron')
      await $('#owner_name').fill('New Owner ' + freshTag)
      await $('#owner_email').fill(ownerEmail)
      await $('#password').fill(freshSecret)
      await $('#password_confirmation').fill(freshSecret)
    }

    await fillProvisionForm(freshEmail)
    await $('button:has-text("' + text.reviewTitle + '")').click()
    await $('h2:has-text("' + text.reviewTitle + '")').waitFor()
    // The component schedules focus after Alpine's DOM update and an animation frame.
    await p.waitForFunction(() => document.activeElement?.getAttribute('x-ref') === 'reviewHeading', null, {timeout: 1500})
    check(await $('h2:has-text("' + text.reviewTitle + '")').evaluate(e => document.activeElement === e),
      'Review step moves focus to review heading')
    await $('button:has-text("' + text.editDetails + '")').click()
    await p.waitForFunction(() => document.activeElement?.id === 'name_ar')
    check(true, 'Edit details returns focus to Arabic company name')
    end('W003')

    // Step 1: Without recent credential confirmation -> redirects to /confirm-password, NO company created
    step('W004', 'Provisioning requires recent credential confirmation')
    await $('button:has-text("' + text.reviewTitle + '")').click()
    await $('section button[type=submit]').waitFor()
    await postClick('section button[type=submit]', '/platform/companies', '/confirm-password', 302)
    check(s.companyCount() === countBefore, 'No company created before reconfirmation')
    await confirmPasswordFlow(creds.secret, '/platform/companies/create')

    // Step 2: Existing email rejected safely
    await go('/platform/companies/create', 200)
    await ready()
    const failedBefore = s.auditCount('company.provision_failed', lq.operator_id)
    await fillProvisionForm(s.user.email)
    await $('button:has-text("' + text.reviewTitle + '")').click()
    await $('section button[type=submit]').waitFor()
    await postClick('section button[type=submit]', '/platform/companies', '/platform/companies/create', 302)
    await linkedError('owner_email')
    check((await $('main').innerText()).includes(text.emailUnavailable), 'Duplicate email error is localized')
    check(s.auditCount('company.provision_failed', lq.operator_id) > failedBefore, 'Failed provision audited')
    check(s.companyCount() === countBefore, 'Failed provision leaves company count unchanged')

    // Step 3: Valid creation commits company with AI off and audit event
    await go('/platform/companies/create', 200)
    await ready()
    await fillProvisionForm(freshEmail)
    await $('button:has-text("' + text.reviewTitle + '")').click()
    await $('section button[type=submit]').waitFor()
    const [res] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === '/platform/companies'),
      p.waitForEvent('domcontentloaded'),
      submitObserved('W004', 'section button[type=submit]', 'POST', '/platform/companies'),
    ])
    const createdPath = here()
    const match = /^\/platform\/companies\/([0-7][0-9A-HJKMNP-TV-Z]{25})$/.exec(createdPath)
    check(res.status() === 302 && !!match, 'Provision redirects to new company detail', { http: res.status() })
    check((await $('[role=status]').innerText()).includes(text.created), 'Provision success message displayed')
    const created = s.provisionedCompany(match[1])
    check(created.status === 'active' && created.aiEnabled === 0 && created.provReqs === 1 && created.auditRows === 1,
      'Provisioned company is active with AI off and audited', created)
    await shot('platform-created-company', [desktop, phone])
    end('W004')
  })

  // Run 5: Subscription read (W006), billing reconfirmation draft restore, configure, renew & partial payment (W007).
  await run('W006 W007', 'Subscription lifecycle with global enforcement kept off', async () => {
    await loginAs(creds.email, creds.secret, '/companies/setup')
    await go(subUrl, 200)
    await ready()
    check(
      (await $('main').innerText()).includes(text.unmanaged) &&
      (await $('main').innerText()).includes(text.platformOff),
      'Unmanaged subscription displays global enforcement off notice'
    )
    observe('W006', (await $('main').innerText()).includes(lq.sub_target) &&
      (await $('main').innerText()).includes(text.subStoreName), 'Subscription identifies selected company by name and public ID')
    check(s.subscriptionState(lq.sub_target_id) === null, 'Subscription target starts unmanaged')
    await shot('platform-subscription-unmanaged', [desktop, phone])
    end('W006')

    const cfgForm = $('form[action$="/subscription/configure"]')
    const draftPlan = 'QA Synth Plan ' + lang.toUpperCase()
    await $('#term_plan').fill(draftPlan)
    await $('#term_fee').fill('100.00')
    await $('#term_currency').selectOption('ILS')
    await $('#term_grace_days').fill('7')
    await $('#term_reminder_days').fill('14, 7, 1')
    await $('#term_enforcement').selectOption('0')
    await cfgForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await cfgForm.locator('[role=group]').waitFor({ state: 'visible' })
    // Submit without recent credential confirmation -> draft stored, redirected to /confirm-password, NO write
    await postClick('form[action$="/subscription/configure"] button[type=submit]', subUrl + '/configure', '/confirm-password', 302)
    check(s.subscriptionState(lq.sub_target_id) === null, 'No subscription written before billing reconfirmation')
    await confirmPasswordFlow(creds.secret, subUrl)
    await ready()
    check(await $('#term_plan').inputValue() === draftPlan && s.subscriptionState(lq.sub_target_id) === null,
      'Draft restored on GET after reconfirmation without auto-posting')

    // Negative configure validation
    await $('#term_reminder_days').fill('14oops, 0')
    await cfgForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await cfgForm.locator('[role=group]').waitFor({ state: 'visible' })
    await postClick('form[action$="/subscription/configure"] button[type=submit]', subUrl + '/configure', subUrl, 302)
    await linkedError('term_reminder_days')
    check(s.subscriptionState(lq.sub_target_id) === null, 'Invalid reminder days rejected without write')

    // Valid configure (enforcement_enabled = 0, preview only)
    await $('#term_plan').fill(draftPlan)
    await $('#term_fee').fill('100.00')
    await $('#term_reminder_days').fill('14, 7, 1')
    await $('#term_enforcement').selectOption('0')
    await cfgForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await cfgForm.locator('[role=group]').waitFor({ state: 'visible' })
    await postClick('form[action$="/subscription/configure"] button[type=submit]', subUrl + '/configure', subUrl, 302)
    check((await $('[role=status]').innerText()).includes(text.configuredOk), 'Configure success notice displayed')
    let st = s.subscriptionState(lq.sub_target_id)
    check(st && st.revision === 1 && st.enforcement === 0 && st.charges === 1 && st.payments === 0,
      'Configured subscription stored as preview revision 1 with first charge', st)
    check(s.auditCount('subscription.configured', lq.operator_id, lq.sub_target_id) === 1, 'Configure audited')

    // Renew
    const renewForm = $('form[action$="/subscription/renew"]')
    await renewForm.locator('xpath=ancestor::details[1]/summary').click()
    await renewForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await renewForm.locator('[role=group]').waitFor({ state: 'visible' })
    await postClick('form[action$="/subscription/renew"] button[type=submit]', subUrl + '/renew', subUrl, 302)
    check((await $('[role=status]').innerText()).includes(text.renewedOk), 'Renew success notice displayed')
    st = s.subscriptionState(lq.sub_target_id)
    check(st && st.revision === 2 && st.charges === 2 && st.payments === 0,
      'Renew advances revision to 2 and adds second charge', st)
    check(s.auditCount('subscription.renewed', lq.operator_id, lq.sub_target_id) === 1, 'Renew audited')

    // Negative overpayment
    const payForm = $('form[action$="/subscription/payment"]')
    await payForm.locator('xpath=ancestor::details[1]/summary').click()
    await $('#pay_amount').fill('110.00')
    await payForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await payForm.locator('[role=group]').waitFor({ state: 'visible' })
    await postClick('form[action$="/subscription/payment"] button[type=submit]', subUrl + '/payment', subUrl, 302)
    await linkedError('pay_amount')
    check((await $('main').innerText()).includes(text.overpayment), 'Overpayment validation message shown')
    st = s.subscriptionState(lq.sub_target_id)
    check(st && st.revision === 2 && st.payments === 0, 'Overpayment leaves revision and receipts unchanged', st)

    // Valid partial payment (40.00 of 100.00)
    await $('#pay_amount').fill('40.00')
    await $('#pay_ref').fill('QA-RCPT-' + lang.toUpperCase())
    await payForm.locator('button[type=button]:has-text("' + text.reviewTitle + '")').click()
    await payForm.locator('[role=group]').waitFor({ state: 'visible' })
    await postClick('form[action$="/subscription/payment"] button[type=submit]', subUrl + '/payment', subUrl, 302)
    check((await $('[role=status]').innerText()).includes(text.paymentOk), 'Payment success notice displayed')
    st = s.subscriptionState(lq.sub_target_id)
    check(st && st.revision === 3 && st.charges === 2 && st.payments === 1 && s.latestPaymentAmount(lq.sub_target_id) === '40.000000',
      'Partial payment stored with exact decimal amount and revision 3', st)
    check(s.auditCount('subscription.payment_recorded', lq.operator_id, lq.sub_target_id) === 1, 'Payment audited')
    check((await $('#charges').innerText()).includes('60.00 ILS'), 'Updated outstanding balance displayed')
    await shot('platform-subscription-active', [desktop, phone, narrow])

    // Invalid operation returns 404
    await probePostDenied(subUrl + '/bogus', 404)
    await go('/platform/companies/01AAAAAAAAAAAAAAAAAAAAAAAA/subscription', 404)
    end('W007', 'PASS', 'Global and company subscription enforcement remained off (preview only).')
  })

  // Run 6: Audited temporary support session (J31, W009, W010, W011).
  await run('J31 W009 W010 W011', 'Support session start, distinction, locale toggle and audited exit', async () => {
    const bizBefore = s.counts()
    const opLocaleBefore = s.userLocale(lq.operator_id)
    const ownerLocaleBefore = s.userLocale(s.q.owner_id)
    const startsBefore = s.auditCount('support.started', lq.operator_id, s.q.primary_id)

    await loginAs(creds.email, creds.secret, '/companies/setup')
    await go(primaryUrl, 200)
    const openSupport = async () => {
      const details = $('form[action$="/support"]').locator('xpath=ancestor::details[1]')
      if (!await details.evaluate(el => el.open)) await details.locator('summary').click()
    }

    // Negative 1: short reason rejected server-side
    await openSupport()
    await $('#support-reason').evaluate(el => el.removeAttribute('minlength'))
    await $('#support-reason').fill('abc')
    await $('#support-password').fill(creds.secret)
    await postClick('form[action$="/support"] button[type=submit]', primaryUrl + '/support', primaryUrl, 302)
    await linkedError('support-reason')
    check(s.auditCount('support.started', lq.operator_id, s.q.primary_id) === startsBefore, 'Short reason does not start support')

    // Negative 2: wrong credential rejected
    await openSupport()
    await $('#support-reason').fill('Valid QA support reason ' + lang.toUpperCase())
    await $('#support-password').fill('Wrong-' + randomBytes(12).toString('hex'))
    await postClick('form[action$="/support"] button[type=submit]', primaryUrl + '/support', primaryUrl, 302)
    await linkedError('support-password')
    check(s.auditCount('support.started', lq.operator_id, s.q.primary_id) === startsBefore, 'Wrong credential does not start support')

    // Negative 3: tampered owner_review rejected
    await openSupport()
    await $('form[action$="/support"] input[name="owner_review"]').evaluate(el => { el.value = '0'.repeat(64) })
    await $('#support-reason').fill('Tampered review check ' + lang.toUpperCase())
    await $('#support-password').fill(creds.secret)
    await postClick('form[action$="/support"] button[type=submit]', primaryUrl + '/support', primaryUrl, 302)
    check((await $('form[action$="/support"] [role=alert]').innerText()).includes(text.reviewOwner), 'Tampered owner review rejected')
    check(s.auditCount('support.started', lq.operator_id, s.q.primary_id) === startsBefore, 'Tampered review does not start support')

    // Valid start
    await go(primaryUrl, 200)
    await openSupport()
    const reasonText = 'Synthetic QA support verification ' + lang.toUpperCase()
    await $('#support-reason').fill(reasonText)
    await $('#support-password').fill(creds.secret)
    inSupport = true
    const startRes = await postClick('form[action$="/support"] button[type=submit]', primaryUrl + '/support', '/dashboard', 302)
    void startRes
    await localized(lang)
    const banner = $('aside[role="region"][aria-label="' + text.supportTitle + '"]')
    await banner.waitFor()
    const bannerText = await banner.innerText()
    check(
      bannerText.includes(text.supportTitle) &&
      bannerText.includes(text.primaryName) &&
      bannerText.includes(s.q.primary) &&
      bannerText.includes('Platform Operator ' + lang.toUpperCase()) &&
      bannerText.includes(text.ownerName) &&
      await banner.locator('form[action$="/platform/support/end"] button[type=submit]').isVisible(),
      'Support banner clearly distinguishes operator, tenant, owner and exit control'
    )
    check(!await $('a[href$="/platform"]').count(), 'Platform link absent from tenant sidebar during support mode')

    const dashRes = await go('/dashboard', 200)
    const dh = dashRes.headers()
    check(
      (dh['cache-control'] || '').includes('no-store') && dh['referrer-policy'] === 'same-origin',
      'Support session sets no-store cache and same-origin referrer headers'
    )
    await shot('support-banner-dashboard', [desktop, phone, narrow])

    // Read-only navigation inside tenant workspace preserves banner
    const invRes = await go('/invoices', 200)
    check(
      (invRes.headers()['cache-control'] || '').includes('no-store') &&
      await $('aside[role="region"][aria-label="' + text.supportTitle + '"]').isVisible(),
      'Support banner persists on tenant invoice list'
    )

    // Platform & account routes denied during active support session
    for (const blockedRoute of ['/platform', '/platform/audit', '/platform/companies/create', '/platform/bug-reports', '/profile', '/companies/select', '/companies/setup']) {
      const bRes = await go(blockedRoute, 403)
      check(
        (bRes.headers()['cache-control'] || '').includes('no-store') &&
        (await $('main').innerText()).includes(text.supportDenied) &&
        await $('main form[action$="/platform/support/end"] button[type=submit]').isVisible(),
        'Blocked route shows support-denied notice and exit control'
      )
      if (blockedRoute === '/platform') await shot('support-denied', [desktop, phone])
    }

    // W011: support-only locale toggle does not mutate operator or owner user locale
    step('W011', 'Support session locale toggle is session-scoped')
    await go('/platform', 403)
    check(await $('header form[action$="/platform/support/locale"]').count()===1 && !await $('a[href$="/profile"],form[action$="/logout"]').count(),
      'Denied support screen retains scoped locale switch and no forbidden account links')
    await failureThenBack('W011', 'form[action$="/platform/support/locale"] button[type=submit]', 'POST', '/platform/support/locale')
    check(s.userLocale(lq.operator_id) === opLocaleBefore && s.userLocale(s.q.owner_id) === ownerLocaleBefore,
      'Failed locale switch leaves stored preferences unchanged')
    await postClick('form[action$="/platform/support/locale"] button[type=submit]', '/platform/support/locale', '/dashboard', 302)
    await localized(other)
    check(
      s.userLocale(lq.operator_id) === opLocaleBefore && s.userLocale(s.q.owner_id) === ownerLocaleBefore,
      'Support locale toggle leaves operator and owner DB preferences unchanged'
    )
    await postClick('form[action$="/platform/support/locale"] button[type=submit]', '/platform/support/locale', '/dashboard', 302)
    await localized(lang)
    end('W011')

    // W010: audited exit returns to platform console and revokes support locale endpoint
    step('W010 J31', 'Support exit restores operator console and records audit pair')
    const exitsBefore = s.auditCount('support.ended', lq.operator_id, s.q.primary_id)
    await failureThenBack('W010', 'form[action$="/platform/support/end"] button[type=submit]', 'POST', '/platform/support/end')
    check(await banner.isVisible() && s.auditCount('support.ended', lq.operator_id, s.q.primary_id) === exitsBefore,
      'Failed exit retains support banner without recording an exit')
    await postClick('form[action$="/platform/support/end"] button[type=submit]', '/platform/support/end', '/platform', 302)
    inSupport = false
    await localized(lang)
    check(!await $('aside[role="region"][aria-label="' + text.supportTitle + '"]').count(), 'Support banner removed after exit')
    const pair = s.latestSupportPair(lq.operator_id, s.q.primary_id)
    check(
      pair.length === 2 &&
      pair[0][0] === 'support.ended' && pair[1][0] === 'support.started' &&
      validUuid(pair[0][1]) && pair[0][1] === pair[1][1] &&
      pair[0][2] === String(s.q.owner_id) && pair[1][2] === String(s.q.owner_id) &&
      pair[0][3] === 'operator_exit',
      'Matched support.started and support.ended audit events with identical correlation ID'
    )
    // Support locale endpoint denied once support session ended
    await probePostDenied('/platform/support/locale', 403, { locale: other })
    const bizAfter = s.counts()
    check(JSON.stringify(bizBefore) === JSON.stringify(bizAfter), 'Zero tenant economic mutations during support session')
    end('W009 W010 J31')
  })

  // Run 7: Bug reports list (W012), detail (W013), sanitized brief download (W014) and triage (W015).
  await run('W012 W013 W014 W015', 'Bug report filtering, detail, sanitized brief export and triage', async () => {
    await loginAs(creds.email, creds.secret, '/companies/setup')
    await go('/platform/bug-reports', 200)
    await localized(lang)
    const bodyText = await $('main').innerText()
    check(bodyText.includes(lq.primary_report) && bodyText.includes(lq.dup_report), 'Bug reports list shows seeded entries')
    await shot('platform-bug-reports', [desktop, phone, narrow])


    // Filters
    for(const [size,layout] of [[desktop,'table'],[narrow,'card']]){
      await p.setViewportSize(size)
      await go('/platform/bug-reports?per_page=100')
      await $('#br-q').fill(lq.primary_report)
      await $('#br-status').selectOption('new')
      await $('#br-category').selectOption('ui_layout')
      await $('#br-release').fill('qa-synth')
      await $('#br-company').fill(s.q.primary)
      await Promise.all([p.waitForEvent('domcontentloaded'),submitObserved('W012', 'main form:has(#br-q) button[type=submit]', 'GET', '/platform/bug-reports')])
      const row='report-'+layout+'-'+lq.primary_report
      const link=$('#'+row+' a[href*="/platform/bug-reports/"]')
      await link.waitFor()
      await Promise.all([p.waitForEvent('domcontentloaded'),link.click()])
      check(here()===reportUrl,'Open filtered report from '+layout)
      const back=$('main a[href*="#'+row+'"]')
      await back.waitFor()
      await Promise.all([p.waitForEvent('domcontentloaded'),back.click()])
      const u=new URL(p.url())
      await $('#'+row).waitFor()
      check(u.hash==='#'+row && u.searchParams.get('per_page')==='100' &&
        u.searchParams.get('q')===lq.primary_report && await $('#br-status').inputValue()==='new' &&
        await $('#br-category').inputValue()==='ui_layout' && await $('#br-release').inputValue()==='qa-synth' &&
        await $('#br-company').inputValue()===s.q.primary,'Restored all list filters and original '+layout+' anchor')
      await returned('W012', '#'+row)
      await shot('platform-report-return',[size])
    }
    check(
      (await $('main').innerText()).includes(lq.primary_report) &&
      !(await $('main').innerText()).includes(lq.dup_report),
      'Combined bug report filters narrow to expected report'
    )
    await go('/platform/bug-reports?q=NO_MATCH_0000000000000000', 200)
    check((await $('main').innerText()).includes(text.bugReportsEmpty), 'Non-matching filter shows localized empty state')
    await $('main form:has(#br-q) a[href$="/platform/bug-reports"]').click()
    check(!await $('#br-q').inputValue() && (await $('main').innerText()).includes(lq.primary_report),
      'Reset restores report rows from empty results')
    end('W012')

    // W013 detail view
    step('W013', 'Bug report detail separates untrusted note from sanitized brief')
    const viewedBefore = s.auditCount('bug_report.viewed', lq.operator_id, s.q.primary_id)
    await go(reportUrl, 200)
    check(
      (await $('main').innerText()).includes(lq.note_sentinel) &&
      !(await $('#agent-brief-preview').innerText()).includes(lq.note_sentinel),
      'Untrusted note appears in warning box and is omitted from sanitized brief preview'
    )
    check(s.auditCount('bug_report.viewed', lq.operator_id, s.q.primary_id) > viewedBefore, 'Bug report view audited')
    check((await $('main').innerText()).includes(s.q.primary), 'Authorized detail identifies the reported company')
    await shot('platform-bug-report-detail', [desktop, phone, narrow])
    await go('/platform/bug-reports/not-a-ulid', 404)
    await go('/platform/bug-reports/01AAAAAAAAAAAAAAAAAAAAAAAA', 404)
    end('W013')

    // W014 sanitized brief download
    step('W014', 'Brief download returns attachment with no-store and omits untrusted note')
    await go(reportUrl, 200)
    const exportedBefore = s.auditCount('bug_report.brief_exported', lq.operator_id, s.q.primary_id)
    const dlHref = await $('a[href$="/brief"]').getAttribute('href')
    const dlPath = new URL(dlHref, origin).pathname
    check(dlPath === briefUrl, 'Download control targets canonical brief endpoint')
    await p.setViewportSize(narrow)
    await $('a[href$="/brief"]').scrollIntoViewIfNeeded()
    const briefRect = await $('a[href$="/brief"]').boundingBox()
    check(briefRect.x >=0 && briefRect.x+briefRect.width <= narrow.width && briefRect.height>=44, 'Brief download fits a 320px phone')
    await shot('platform-brief-action',[narrow])
    await p.setViewportSize(narrow)
    await failureThenBack('W014', 'a[href$="/brief"]', 'GET', briefUrl)
    check(s.auditCount('bug_report.brief_exported', lq.operator_id, s.q.primary_id) === exportedBefore,
      'Synthetic failure produces no export audit before retry')
    const [attachment] = await Promise.all([p.waitForEvent('download'), $('a[href$="/brief"]').click()])
    try {
      const stream = await attachment.createReadStream()
      const chunks = []
      for await (const part of stream) chunks.push(part)
      const text = Buffer.concat(chunks).toString('utf8')
      check(!await attachment.failure() && attachment.suggestedFilename()==='brief-'+lq.primary_report+'.txt' &&
          text.includes('public_ref: '+lq.primary_report) && text.includes('free_text: OMITTED') && !text.includes(lq.note_sentinel),
          'Download click produces the correct sanitized report')
    } finally {
      await attachment.delete()
    }
    const briefCheck = await p.evaluate(async url => {
      const r = await fetch(url, { credentials: 'same-origin', redirect: 'error' })
      const body = await r.text()
      return {
        status: r.status,
        contentType: r.headers.get('content-type') || '',
        disposition: r.headers.get('content-disposition') || '',
        cacheControl: r.headers.get('cache-control') || '',
        nosniff: r.headers.get('x-content-type-options') || '',
        body,
      }
    }, dlPath)
    check(
      briefCheck.status === 200 &&
      briefCheck.contentType.startsWith('text/plain') &&
      briefCheck.disposition === 'attachment; filename="brief-' + lq.primary_report + '.txt"' &&
      briefCheck.cacheControl.includes('no-store') &&
      briefCheck.cacheControl.includes('private') &&
      briefCheck.nosniff === 'nosniff' &&
      briefCheck.body.includes('=== SANITIZED DIAGNOSTIC BRIEF') &&
      briefCheck.body.includes('public_ref: ' + lq.primary_report) &&
      briefCheck.body.includes('free_text: OMITTED') &&
      !briefCheck.body.includes(lq.note_sentinel),
      'Brief download headers and sanitized content verified',
      { http: briefCheck.status }
    )
    check(s.auditCount('bug_report.brief_exported', lq.operator_id, s.q.primary_id) > exportedBefore, 'Brief export audited')
    // Exercise copy button safely (handles clipboard unavailability in headless mode)
    await $('#copy-agent-brief-btn').click()
    await p.waitForFunction(([okLabel, failLabel]) => {
      const t = document.getElementById('copy-agent-brief-btn')?.textContent || ''
      return t.includes(okLabel) || t.includes(failLabel)
    }, [text.copyOk, text.copyFailed])
    check(true, 'Copy brief button updates live feedback label without error')
    await p.setViewportSize(desktop)
    await go('/platform/bug-reports/not-a-ulid/brief', 404)
    end('W014')

    // W015 triage validations & transitions
    step('W015', 'Bug report triage validation and audited transitions')
    await go('/platform/bug-reports?per_page=100&status=new&q='+lq.primary_report)
    const sourceRow='report-table-'+lq.primary_report
    await Promise.all([p.waitForEvent('domcontentloaded'),$('#'+sourceRow+' a[href*="/platform/bug-reports/"]').click()])
    check(here()===reportUrl,'Enter triage from filtered list')
    const triageBefore = s.auditCount('bug_report.status_updated', lq.operator_id, s.q.primary_id)
    // Negative 1: fixed without SHA/evidence/verified
    await $('#triage-status').selectOption('fixed')
    await postClick('#triage button[type=submit]', reportUrl + '/triage', reportUrl, 302)
    check(await $('#triage [role=alert]').isVisible() && s.bugReportState(lq.primary_report).status === 'new',
      'Incomplete fixed triage rejected without mutating status')
    // Negative 2: self-duplicate cycle
    await $('#triage-status').selectOption('duplicate')
    await $('#triage-dup').fill(lq.primary_report)
    await postClick('#triage button[type=submit]', reportUrl + '/triage', reportUrl, 302)
    check(await $('#triage [role=alert]').isVisible() && s.bugReportState(lq.primary_report).status === 'new',
      'Self-duplicate triage rejected without mutating status')
    // Valid 1: triaged
    await $('#triage-status').selectOption('triaged')
    await $('#triage-dup').fill('')
    await $('#triage-note').fill('Triaged in synthetic QA run.')
    await postClick('#triage button[type=submit]', reportUrl + '/triage', reportUrl, 302)
    check(
      (await $('[role=status]').innerText()).includes(text.triageUpdated) &&
      s.bugReportState(lq.primary_report).status === 'triaged',
      'Triaged transition persisted'
    )
    // Valid 2: duplicate pointing to dup_report
    await $('#triage-status').selectOption('duplicate')
    await $('#triage-dup').fill(lq.dup_report)
    await postClick('#triage button[type=submit]', reportUrl + '/triage', reportUrl, 302)
    const dupState = s.bugReportState(lq.primary_report)
    check(dupState.status === 'duplicate' && dupState.dupId === s.reportId(lq.dup_report),
      'Duplicate transition links target report')
    // Valid 3: fixed with deployed SHA, evidence and verification checkbox
    await $('#triage-status').selectOption('fixed')
    await $('#triage-dup').fill('')
    await $('#triage-sha').fill(sha)
    await $('#triage-evidence').fill('Verified in isolated synthetic browser harness.')
    await $('input[name=verified]').check()
    await postClick('#triage button[type=submit]', reportUrl + '/triage', reportUrl, 302)
    check(!await $('input[name=verified]').isChecked(),'A previous verification is never preselected on the next form')
    const returnLink = $('main a[href*="#'+sourceRow+'"]')
    const returnUrl = new URL(await returnLink.getAttribute('href'), origin)
    check(returnUrl.pathname==='/platform/bug-reports' && returnUrl.hash==='#'+sourceRow &&
      returnUrl.searchParams.get('per_page')==='100' && returnUrl.searchParams.get('q')===lq.primary_report,
      'Return context survived errors and confirmed status transitions')
    const fixedState = s.bugReportState(lq.primary_report)
    check(
      fixedState.status === 'fixed' &&
      fixedState.fixedSha === sha &&
      fixedState.dupId === 0 &&
      fixedState.verifiedBy === lq.operator_id,
      'Fixed transition stores SHA, clears duplicate link and records verifier'
    )
    check(s.auditCount('bug_report.status_updated', lq.operator_id, s.q.primary_id) - triageBefore === 3,
      'All three triage transitions recorded in audit log')
    await p.setViewportSize(narrow)
    await Promise.all([p.waitForEvent('domcontentloaded'),returnLink.click()])
    await p.waitForFunction(()=>document.activeElement?.id==='report-list-heading')
    check(await $('#br-status').inputValue()==='new' && await $('#br-q').inputValue()===lq.primary_report &&
      (await $('main').innerText()).includes(text.bugReportsEmpty),'Triage removed the match without losing filters or keyboard focus')
    await shot('platform-report-after-triage',[narrow])
    await p.setViewportSize(desktop)
    await go('/platform/bug-reports?q='+lq.primary_report)
    await Promise.all([p.waitForEvent('domcontentloaded'),$('#'+sourceRow+' a[href*="/platform/bug-reports/"]').click()])
    await p.setViewportSize(narrow)
    await Promise.all([p.waitForEvent('domcontentloaded'),$('main a[href*="#'+sourceRow+'"]').click()])
    await p.waitForFunction(ref=>document.activeElement?.id==='report-card-'+ref,lq.primary_report)
    check(await $('#report-card-'+lq.primary_report).isVisible(),'Resize returns focus to the visible card for the original record')
    await p.setViewportSize(desktop)
    end('W015')
  })

  // Run 8: Audit log view (W008) after all operator actions.
  await run('W008', 'Platform audit log displays events and support metadata', async () => {
    await loginAs(creds.email, creds.secret, '/companies/setup')
    await go('/platform/audit?per_page=100', 200, '/platform/audit')
    await localized(lang)
    const auditText = await $('main').innerText()
    const requiredEvents = [
      'access.denied',
      'company.provisioned',
      'subscription.configured',
      'subscription.renewed',
      'subscription.payment_recorded',
      'support.started',
      'support.ended',
      'bug_report.viewed',
      'bug_report.brief_exported',
      'bug_report.status_updated',
    ]
    const missing = requiredEvents.filter(ev => !auditText.includes(ev))
    check(missing.length === 0, 'Audit log renders every exercised event key', { missing })
    const linked = await $('main tbody tr').evaluateAll((rows, [actor,company]) =>
      ['support.started','support.ended'].every(key => rows.some(row =>
        row.cells[0].innerText.includes(key) && row.cells[1].innerText.trim() === '#'+actor &&
        row.cells[2].innerText.trim() === '#'+company)), [lq.operator_id,s.q.primary_id])
    observe('W008', linked, 'Both support events identify this operator and company on the same row')
    check(auditText.includes('exit: operator_exit'), 'Support exit reason rendered in audit metadata')
    check(!noDomDetails.test(auditText), 'Audit log contains no stack traces or email addresses')
    check(await $('#table-page-size-page').isVisible(), 'Audit log pagination control visible')
    await shot('platform-audit', [desktop, phone, narrow])
    end('W008')
  })
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'operator-final', 'expected operator-final arg')
  const out = 'operator-final'
  fs.mkdirSync(out, { mode: 0o700 })
  const results = {
    candidate: process.env.CANDIDATE === sha ? sha : null,
    scope: 'Web only',
    desktop,
    sizes,
    roles: ['synthetic owner (denied)', 'restricted operator', 'full synthetic operator', 'audited owner support view'],
    safety: 'Only synthetic disposable data. No real accounts, no global enforcement, no credential captures.',
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    locales: {},
    executedWithoutErrors: false,
  }
  for (const lang of ['ar', 'en']) {
    const rows = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', runs: [], frames: {} }
    for (const key of ids) rows[key] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
  }
  function flush() {
    const data = JSON.stringify(results, null, 2) + '\n'
    must(!forbiddenOutput.test(data), 'output hygiene check')
    fs.writeFileSync(out + '/results.json', data, { mode: 0o600 })
  }
  flush()
  let browser
  try {
    must(results.candidate, 'candidate sha mismatch')
    const s = session()
    browser = await require('./browser.cjs')()
    for (const lang of ['ar', 'en']) await localeRun(browser, s, lang, results, flush)
    const rows = Object.values(results.locales).flatMap(locale => ids.map(id => locale[id]))
    results.totals = {
      assertions: rows.reduce((acc, r) => acc + r.assertions.length, 0),
      failures: rows.filter(r => r.status === 'FAIL').length,
      unrun: rows.filter(r => r.status === 'NOT_RUN').length,
      partial: rows.filter(r => r.status === 'PARTIAL').length,
    }
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(locale => locale.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    results.stopped = {
      reason: 'Candidate, isolated session or runtime check failed',
      line: Number(/operator\.cjs:(\d+):/.exec(err.stack || '')?.[1]) || null,
    }
  } finally {
    if (browser) await browser.close()
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

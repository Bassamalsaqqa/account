'use strict'

// Independent scoped verification harness for J27 (web expense recording & correction)
// and routes W099-W103 on a disposable ReleaseUi loopback session after synthetic-fixtures.patch.
// Optionally exercises authenticated non-owner / cross-company authorization when
// expense-fixtures.patch is also applied. Never point at a shared or hosted environment.
const fs = require('node:fs')
const path = require('node:path')
const assert = require('node:assert/strict')
const { createHash } = require('node:crypto')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J27', 'W099', 'W100', 'W101', 'W102', 'W103']
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const sha40 = /^[0-9a-f]{40}$/
const isoDate = /^\d{4}-\d\d-\d\d$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const wireUpload = /^\/livewire(?:-[a-f0-9]{8})?\/upload-file$/
const allowedWireMethods = new Set([
  '$set', '$commit', '$refresh', 'save', 'createCategory',
  '_startUpload', '_finishUpload', '_uploadErrored', '_removeUpload', 'discardAttachment'
])
const nativePosts = new Set(['/login', '/logout', '/locale'])
const errHeading = {
  403: ['غير مسموح بالوصول', 'Access denied'],
  404: ['الصفحة غير موجودة', 'Page not found']
}
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const missingUlid = '01ARZ3NDEKTSV4RRFFQ69G5FAV'
const read = f => fs.readFileSync(f, 'utf8')
const must = ok => { if (!ok) throw Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
const sha256 = buf => createHash('sha256').update(buf).digest('hex')
const sqlStr = v => "'" + String(v).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'"
const clean = s => String(s || '').trim().replace(/\s+/g, ' ')
const exact = s => {
  assert.match(String(s), /^-?\d+(?:\.\d+)?$/)
  const str = String(s)
  return str.includes('.') ? str.replace(/0+$/, '').replace(/\.$/, '') : str
}
const shiftIsoDate = (dateStr, days) => {
  assert.match(dateStr, isoDate)
  const [y, m, d] = dateStr.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + days))
  return dt.toISOString().slice(0, 10)
}
const makeSyntheticPdf = lang => Buffer.from(
  `%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%SYNTHETIC-J27-${lang.toUpperCase()}-RECEIPT\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n`,
  'ascii'
)

const localeSpecs = {
  ar: {
    ix: 0,
    dir: 'rtl',
    browserLocale: 'ar-PS',
    companyName: 'شركة الأفق للاختبار',
    actorName: 'UI Release Tester',
    invalidAmount: '-12.50',
    amount: '42.50',
    categoryCode: 'maintenance',
    categoryLabel: 'صيانة',
    description: 'مصروف صيانة تجريبي J27',
    payee: 'ورشة النور التجريبية',
    notes: 'ملاحظة إيصال اصطناعي J27',
    bankLabel: 'بنك الأفق التجاري',
    vendorLabel: 'مورد التوريدات الشاملة',
    postedBadge: 'مسجّل',
    fileName: 'j27-receipt-ar.pdf'
  },
  en: {
    ix: 1,
    dir: 'ltr',
    browserLocale: 'en-GB',
    companyName: 'Horizon Test Trading',
    actorName: 'UI Release Tester',
    invalidAmount: '-12.50',
    amount: '53.75',
    categoryCode: 'maintenance',
    categoryLabel: 'Maintenance',
    description: 'Synthetic J27 maintenance expense',
    payee: 'Synthetic Noor Workshop',
    notes: 'Synthetic J27 receipt note',
    bankLabel: 'Horizon Commercial Bank',
    vendorLabel: 'Global Supplies Vendor',
    postedBadge: 'Recorded',
    fileName: 'j27-receipt-en.pdf'
  }
}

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
  const seededExpensePublicId = state.fixtures.expense?.public_id
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email)
  must(Number.isInteger(companyId) && companyId > 0)
  must(ulid.test(seededExpensePublicId))

  const hasAuthFixtures = Boolean(state.fixtures.expense_qa && user.expense_qa)
  if (hasAuthFixtures) {
    for (const role of ['restricted', 'viewer', 'foreign_owner']) {
      const a = user.expense_qa[role]
      must(a && typeof a.email === 'string' && a.email.endsWith('@example.test') &&
        typeof a.secret === 'string' && a.secret.length >= 16)
    }
    must(ulid.test(state.fixtures.expense_qa.other_company_public_id))
  }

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

  const counts = () => {
    const tables = ['expenses', 'posting_batches', 'posting_lines', 'checks']
    const parts = tables.map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${companyId})`)
    const row = sql('SELECT ' + parts.join(',')).split('\t')
    must(row.length === tables.length && row.every(n => /^\d+$/.test(n)))
    return Object.fromEntries(tables.map((t, i) => [t, Number(row[i])]))
  }

  const expenseRecord = publicId => {
    must(ulid.test(publicId))
    const raw = sql(
      `SELECT JSON_OBJECT(` +
      `'id',e.id,'public_id',e.public_id,'expense_number',e.expense_number,` +
      `'expense_date',DATE_FORMAT(e.expense_date,'%Y-%m-%d'),` +
      `'category_id',e.category_id,'category_code',c.code,` +
      `'vendor_id',e.vendor_id,'payee_name',e.payee_name,` +
      `'classification',e.classification,'description',e.description,'notes',e.notes,` +
      `'currency_code',e.currency_code,'amount',CAST(e.amount AS CHAR),` +
      `'exchange_rate',CAST(e.exchange_rate AS CHAR),'base_amount',CAST(e.base_amount AS CHAR),` +
      `'payment_method',e.payment_method,'money_account_id',e.money_account_id,` +
      `'check_id',e.check_id,'status',e.status,'posting_batch_id',e.posting_batch_id,` +
      `'attachment_path',e.attachment_path,'attachment_name',e.attachment_name,` +
      `'attachment_mime',e.attachment_mime,'attachment_size',e.attachment_size,` +
      `'batch_lines',(SELECT COUNT(*) FROM posting_lines l WHERE l.posting_batch_id=e.posting_batch_id AND l.company_id=e.company_id),` +
      `'batch_debit',CAST((SELECT SUM(l.debit_base) FROM posting_lines l WHERE l.posting_batch_id=e.posting_batch_id AND l.company_id=e.company_id) AS CHAR),` +
      `'batch_credit',CAST((SELECT SUM(l.credit_base) FROM posting_lines l WHERE l.posting_batch_id=e.posting_batch_id AND l.company_id=e.company_id) AS CHAR),` +
      `'batch_source_ok',(SELECT COUNT(*) FROM posting_batches b WHERE b.id=e.posting_batch_id AND b.company_id=e.company_id AND b.source_type='expense' AND b.source_id=e.id)` +
      `) FROM expenses e JOIN expense_categories c ON c.id=e.category_id AND c.company_id=e.company_id ` +
      `WHERE e.company_id=${companyId} AND e.public_id=${sqlStr(publicId)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const countByDescription = description => {
    const raw = sql(
      `SELECT COUNT(*) FROM expenses WHERE company_id=${companyId} AND description=${sqlStr(description)}`
    )
    must(/^\d+$/.test(raw))
    return Number(raw)
  }

  const categoryIdByCode = code => {
    const raw = sql(
      `SELECT id FROM expense_categories WHERE company_id=${companyId} AND code=${sqlStr(code)} AND active=1 AND deleted_at IS NULL`
    )
    must(/^[1-9]\d*$/.test(raw))
    return raw
  }

  return { verifyServer, user, companyId, seededExpensePublicId, hasAuthFixtures, sql, counts, expenseRecord, countByDescription, categoryIdByCode }
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const spec = localeSpecs[lang]
  const output = results.locales[lang]
  const pdf = makeSyntheticPdf(lang)
  const pdfHash = sha256(pdf)
  let targets = ['J27']
  let stage = 'init'
  let postedPublicId = null
  let postedNumber = null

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
      serviceWorkers: 'block',
      acceptDownloads: false
    }
  }

  async function withContext(label, keys, fn) {
    step(keys, label)
    let blocked = 0
    let runtimeErrors = 0
    let ctx
    let p
    const allowRequest = req => {
      const u = new URL(req.url())
      const verb = req.method()
      if (!local(u)) return false
      if (verb === 'GET') return true
      if (verb !== 'POST') return false
      if (nativePosts.has(u.pathname)) return true
      if (wireUpload.test(u.pathname)) return true
      if (!wireUpdate.test(u.pathname)) return false
      let body
      try { body = req.postDataJSON() } catch { return false }
      const calls = (body?.components || []).flatMap(c => c.calls || [])
      return calls.every(c => allowedWireMethods.has(c.method))
    }
    try {
      session.verifyServer()
      ctx = await browser.newContext(makeContextOptions())
      await ctx.route('**/*', async route => {
        let ok = false
        try { ok = allowRequest(route.request()) } catch {}
        if (!ok) blocked++
        await (ok ? route.continue() : route.abort()).catch(() => {})
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(12000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { runtimeErrors++ })
      await fn(p, ctx)
    } catch (err) {
      const line = Array.from((err.stack||'').matchAll(/expense\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>320)[0]||null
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
      output.runs.push({ name: label, blocked, runtimeErrors })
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
    await localized(p)
  }
  const waitFormReady = async p => {
    await ready(p)
    await p.waitForFunction(() => {
      const form = document.querySelector('form[data-entry-start="amount"]')
      if (!form) return false
      const outer = form.querySelector(':scope > fieldset')
      const submit = form.querySelector('button[type="submit"]')
      const uploadingProgress = form.querySelector('progress')
      const progressVisible = uploadingProgress && uploadingProgress.getClientRects().length > 0
      return (!outer || !outer.disabled) && submit && !submit.disabled && !progressVisible
    })
  }
  const errorShell = async (p, status, forbiddenTokens = []) => {
    await localized(p)
    const bodyText = await p.locator('body').innerText()
    const hasLeak = pageLeakScan.test(bodyText) || forbiddenTokens.some(t => t && bodyText.includes(t))
    check(
      (await p.locator('#error-title').innerText()).trim() === errHeading[status][spec.ix] &&
      (await p.locator('main .status bdi').innerText()).trim() === String(status) &&
      await p.locator('main a[href="/"]').count() === 1 &&
      !hasLeak &&
      !await p.locator('form,aside,script,pre,[data-report-problem-trigger]').count(),
      'Localized safe error shell without diagnostics or leaked data',
      { http: status }
    )
  }
  const fetchBinaryCheck = async (p, route, expectOk, expectedFile = null) => {
    const res = await p.evaluate(async url => {
      const r = await fetch(url, { credentials: 'same-origin', redirect: 'manual' })
      const bytes = new Uint8Array(await r.arrayBuffer())
      let binary = ''
      for (const b of bytes) binary += String.fromCharCode(b)
      return {
        status: r.status,
        nosniff: r.headers.get('x-content-type-options') === 'nosniff',
        disposition: r.headers.get('content-disposition') || '',
        hasPdfHeader: binary.startsWith('%PDF-1.4'),
        size: bytes.length,
        b64: btoa(binary)
      }
    }, route)
    if (expectOk) {
      const receivedHash = sha256(Buffer.from(res.b64, 'base64'))
      const fileMatch = expectedFile ? res.disposition.includes(expectedFile) : true
      check(
        res.status === 200 && res.nosniff && res.disposition.toLowerCase().includes('attachment') &&
        fileMatch && res.size === pdf.length && receivedHash === pdfHash,
        'Attachment download authorized with exact bytes and nosniff',
        { http: res.status, size: res.size, byteMatch: receivedHash === pdfHash, nosniff: res.nosniff }
      )
    } else {
      check(
        res.status !== 200 && !res.disposition && !res.hasPdfHeader,
        'Denied attachment response omits Content-Disposition and PDF bytes',
        { http: res.status }
      )
    }
  }
  const capture = async (p, name) => {
    await localized(p)
    for (const size of sizes) {
      await p.setViewportSize(size)
      await p.evaluate(async () => {
        await document.fonts.ready
        await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
      })
      const safety = await p.evaluate(leakSource => {
        const leakRe = new RegExp(leakSource, 'i')
        const text = document.querySelector("main#app-main").innerText
        return {
          safeText: !leakRe.test(text),
          noForbiddenNode: !document.querySelector('main#app-main :is(canvas,iframe,#account-options)') && !document.querySelector('#account-options')?.getClientRects().length
        }
      }, pageLeakScan.source)
      check(safety.safeText && safety.noForbiddenNode, 'Screenshot DOM passed safety filter', { scene: name, width: size.width })
      const metrics = await p.evaluate(auditFn)
      const minActionHeight = await p.evaluate(() => {
        const nodes = [...document.querySelectorAll('form[data-entry-start="amount"] button[type="submit"], form[data-entry-start="amount"] a, main a.touch-action, main button.min-h-11')]
          .filter(e => e.getClientRects().length)
        return nodes.length ? Math.min(...nodes.map(e => Math.floor(e.getBoundingClientRect().height))) : 999
      })
      const fieldProblems = metrics.fields.filter(f => f.problems.length).length
      const file = `${name}__${lang}__${size.width}x${size.height}.png`
      await p.locator('main#app-main').screenshot({
        path: path.join(outDir, file),
        animations: 'disabled',
        caret: 'hide'
      })
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = {
        region: 'main#app-main',
        width: size.width,
        height: size.height,
        overflow: metrics.overflow,
        fieldCount: metrics.fields.length,
        fieldProblems,
        minActionHeight: minActionHeight === 999 ? null : minActionHeight,
        dir: metrics.dir
      }
      if (metrics.overflow > 0) {
        output.frames[file].overflowWarning = true
        for (const key of targets) output[key].exceptions.push(`Horizontal overflow in ${file}: ${metrics.overflow}px`)
      }
      if (size.width < 768 && minActionHeight < 44) {
        output.frames[file].touchWarning = true
        for (const key of targets) output[key].exceptions.push(`Mobile target below 44px in ${file}: ${minActionHeight}px`)
      }
      if (fieldProblems > 0) {
        output.frames[file].problemFields = metrics.fields
          .filter(f => f.problems.length)
          .map(f => ({ tag: f.tag, invalid: f.invalid, problems: f.problems }))
      }
      console.log(`GEOMETRY ${file} overflow=${metrics.overflow} fieldProblems=${fieldProblems} minAction=${minActionHeight === 999 ? 'na' : minActionHeight}`)
    }
    await p.setViewportSize(desktop)
  }

  const focusIs = async (p, id) => {
    await p.waitForFunction(id => document.activeElement?.id === id, id)
    check(await p.locator('#' + id).isVisible(), 'Visible keyboard focus on ' + id)
  }
  const enterLink = async (p, link, dest) => {
    await link.focus()
    check(await link.evaluate(el => el === document.activeElement && !!el.innerText.trim()), 'Named link takes keyboard focus')
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === dest), p.keyboard.press('Enter')])
    await ready(p)
    await localized(p)
  }
  // Hold only the intended real request, then fall through to the original
  // context allowlist. Never fulfill a response or mutate the component.
  const duringUpdate = async (p, matches, trigger, inspect) => {
    const update = u => local(u) && wireUpdate.test(u.pathname)
    const relevant = req => req.method() === 'POST' && update(new URL(req.url())) &&
      req.postDataJSON().components.some(matches)
    let release
    const gate = new Promise(resolve => { release = resolve })
    const pause = async route => {
      if (relevant(route.request())) await gate
      await route.fallback()
    }
    await p.route(update, pause)
    try {
      const [req] = await Promise.all([p.waitForRequest(relevant), trigger()])
      try { await inspect() } finally { release() }
      const res = await req.response()
      check(res?.status() === 200, 'Observed update completed successfully')
    } finally {
      release()
      await p.unroute(update, pause)
    }
  }
  const busySubmit = async button => {
    const status = button.locator('[role=status]')
    await status.waitFor()
    const disabled = await button.isDisabled()
    check(disabled && !!clean(await status.innerText()), 'Pending submit disabled with visible saving status')
    return disabled
  }
  const mobileDetails = async (p, row, detail) => {
    await p.setViewportSize(mobile)
    const toggle = row.locator('[data-row-details-toggle]')
    await toggle.waitFor()
    const size = await toggle.boundingBox()
    check(size.width >= 44 && size.height >= 44 && !!await toggle.getAttribute('aria-label') &&
      await toggle.getAttribute('aria-expanded') === 'false' && !await detail.isVisible(), 'Collapsed mobile details with labelled touch target')
    await toggle.press('Space')
    await detail.waitFor()
    check(await toggle.getAttribute('aria-expanded') === 'true' && await toggle.evaluate(el => el === document.activeElement), 'Space reveals details and retains focus')
    await toggle.press('Enter')
    await detail.waitFor({ state: 'hidden' })
    check(await toggle.getAttribute('aria-expanded') === 'false', 'Enter collapses details')
    await p.setViewportSize(desktop)
  }

  // 1. Guest authorization boundaries before posting
  await withContext('Guest authorization gates', 'W099 W100 W101 W102 W103', async (p, ctx) => {
    for (const [key, route] of [
      ['W099', '/expenses'],
      ['W100', '/expenses/create'],
      ['W101', '/expenses/' + session.seededExpensePublicId],
      ['W102', '/settings/expense-categories']
    ]) {
      step(key, 'Guest redirect to sign-in')
      await go(p, route, 200, '/login')
      check(await p.locator('#email').isVisible(), 'Guest lands on sign-in without expense chrome')
    }
    step('W103', 'Guest attachment request denied without bytes')
    const res = await ctx.request.get(origin + '/attachments/expenses/' + session.seededExpensePublicId, { maxRedirects: 0 })
    try {
      const loc = res.headers()['location'] || ''
      check(
        res.status() === 302 && new URL(loc, origin).pathname === '/login' &&
        !res.headers()['content-disposition'],
        'Guest attachment redirects to login without Content-Disposition',
        { http: res.status() }
      )
    } finally {
      await res.dispose()
    }
  })

  let ownerCompleted = false
  // 2. Owner J27 end-to-end: clean form -> invalid submit -> retention -> correction -> single genuine post -> persistence -> download
  await withContext('Owner J27 invalid expense correction and post', 'J27 W099 W100 W101 W102 W103', async (p, ctx) => {
    const before = session.counts()
    const beforeDescCount = session.countByDescription(spec.description)
    check(beforeDescCount === 0, 'Synthetic description not yet present')

    await login(p)
    await p.locator('.app-company').first().waitFor({ state: 'attached' })
    check(await p.locator('.app-company').first().getAttribute('title') === spec.companyName, 'Active company matches expected fixture')

    step('W102', 'Owner expense categories page')
    await go(p, '/settings/expense-categories')
    await ready(p)
    check(
      await p.locator('#category-nameAr').isVisible() &&
      await p.locator('#category-ledger').isVisible() &&
      (await p.locator('table').innerText()).includes(spec.categoryCode),
      'Categories page renders form and maintenance category'
    )

    step('J27 W100', 'Open expense creation form')
    await go(p, '/expenses/create')
    await waitFormReady(p)
    check(
      await p.locator('form[data-entry-start="amount"][novalidate]').count() === 1 &&
      await p.locator('#expense-optional-details').getAttribute('open') === null,
      'Create form uses server validation and collapses empty optional details'
    )
    check(await p.locator('#expense-category option').count() > 2 && await p.locator('#expense-category').inputValue() === '', 'Multiple categories require deliberate selection')
    await capture(p, 'expense-form')

    // Populate non-default category, switch to bank payment, non-default date, optional payee/vendor/notes + synthetic PDF
    const chosenCategoryId = session.categoryIdByCode(spec.categoryCode)
    await p.locator('#expense-category').selectOption(chosenCategoryId)
    check(await p.locator('#expense-category').inputValue() === chosenCategoryId, 'Non-default category selected')

    const initialDate = await p.locator('#expense-date').inputValue()
    const chosenDate = shiftIsoDate(initialDate, -1)
    await p.locator('#expense-date').fill(chosenDate)
    check(await p.locator('#expense-date').inputValue() === chosenDate, 'Non-default expense date set')

    // Switch payment method to bank (triggers wire:model.live and auto-selects the single ILS bank account)
    await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && wireUpdate.test(new URL(r.url()).pathname)),
      p.locator('#expense-method-bank').check()
    ])
    await waitFormReady(p)
    await p.waitForFunction(account => document.querySelector('#expense-money-account option:checked')?.textContent.includes(account), spec.bankLabel)
    const selectedAccountId = await p.locator('#expense-money-account').inputValue()
    const accountLabels = await p.locator('#expense-money-account option').allTextContents()
    check(accountLabels.every(t => !/\b([A-Z]{3})\s*\(\1\)\s*$/.test(t)), 'No duplicated currency suffix on expense accounts')
    const selectedAccountText = clean(await p.locator('#expense-money-account option:checked').innerText())
    check(
      /^[1-9]\d*$/.test(selectedAccountId) && selectedAccountText.includes(spec.bankLabel),
      'Bank method selected and matching bank account populated'
    )

    // Open optional details and fill vendor, payee, notes, and harmless synthetic PDF attachment
    const wasOpen = await p.locator('#expense-optional-details').evaluate(n=>n.open)
    check(!wasOpen,'Bank selection leaves unused optional details closed')
    await p.locator('#expense-optional-details > summary').click()
    await p.waitForFunction(() => document.querySelector('#expense-optional-details')?.hasAttribute('open'))
    const vendorOptionValue = await p.evaluate(label => {
      const sel = document.querySelector('#expense-vendor')
      const opt = [...sel.options].find(o => o.value && o.textContent.includes(label))
      return opt ? opt.value : ''
    }, spec.vendorLabel)
    check(/^[1-9]\d*$/.test(vendorOptionValue), 'Synthetic vendor option located')
    await p.locator('#expense-vendor').selectOption(vendorOptionValue)
    await p.locator('#expense-payee-name').fill(spec.payee)
    await p.locator('#expense-notes').fill(spec.notes)

    // Upload harmless synthetic PDF via Livewire temporary file upload
    const uploadWait = p.waitForResponse(r => r.request().method() === 'POST' && wireUpload.test(new URL(r.url()).pathname) && r.status() === 200)
    const finishWait = p.waitForResponse(r => {
      if (r.request().method() !== 'POST' || !wireUpdate.test(new URL(r.url()).pathname)) return false
      try {
        const calls = (r.request().postDataJSON()?.components || []).flatMap(c => c.calls || [])
        return calls.some(c => c.method === '_finishUpload')
      } catch { return false }
    })
    await p.locator('#expense-attachment').setInputFiles({
      name: spec.fileName,
      mimeType: 'application/pdf',
      buffer: pdf
    })
    const [uploadRes, finishRes] = await Promise.all([uploadWait, finishWait])
    check(uploadRes.status() === 200 && finishRes.status() === 200, 'Synthetic PDF uploaded via Livewire', { uploadHttp: uploadRes.status(), finishHttp: finishRes.status() })
    await waitFormReady(p)

    const hasTempAttachment = () => p.evaluate(() => {
      const form = document.querySelector('[data-entry-form]')
      const node = form.closest('[wire\\:id]')
      if (!node) return false
      return window.Livewire.find(node.getAttribute('wire:id')).$get('attachment') != null
    })
    check(await hasTempAttachment(), 'Temporary attachment stored in Livewire component state')

    // Submit INVALID expense: negative amount + empty description (server-side validation via novalidate)
    await p.locator('#expense-amount').fill(spec.invalidAmount)
    await p.locator('#expense-description').fill('')
    const submitBtn = p.locator('form[data-entry-start="amount"] button[type="submit"]')
    const [invalidSaveRes] = await Promise.all([
      p.waitForResponse(r => {
        if (r.request().method() !== 'POST' || !wireUpdate.test(new URL(r.url()).pathname)) return false
        try {
          const calls = (r.request().postDataJSON()?.components || []).flatMap(c => c.calls || [])
          return calls.some(c => c.method === 'save')
        } catch { return false }
      }),
      submitBtn.click()
    ])
    check(invalidSaveRes.status() === 200 && here(p) === '/expenses/create', 'Invalid submit rejected without leaving form', { http: invalidSaveRes.status() })
    await waitFormReady(p)

    // Verify field-linked localized errors, attention banner, and focus placement
    await p.locator('[data-form-attention][role="alert"]').waitFor()
    for (const fieldId of ['expense-amount', 'expense-description']) {
      await p.locator(`#${fieldId}-error[role="alert"]`).waitFor()
      const errState = await p.evaluate(([id, isAr]) => {
        const el = document.getElementById(id)
        const err = document.getElementById(id + '-error')
        const text = err?.innerText?.trim() || ''
        return {
          invalid: el?.getAttribute('aria-invalid') === 'true',
          linked: (el?.getAttribute('aria-describedby') || '').split(/\s+/).includes(id + '-error'),
          nonEmpty: text.length > 0,
          localeMatch: /[\u0600-\u06ff]/.test(text) === isAr
        }
      }, [fieldId, lang === 'ar'])
      check(errState.invalid && errState.linked && errState.nonEmpty && errState.localeMatch, 'Field error linked and localized', { field: fieldId })
    }
    await p.waitForFunction(() => document.activeElement?.id === 'expense-amount',null,{timeout:3000}).catch(()=>{})
    const focusMovedToInvalid = await p.evaluate(() => document.activeElement?.id === 'expense-amount')
    check(focusMovedToInvalid, 'Validation moved focus to first invalid visible control')

    // Verify ZERO DB side effects on invalid submit
    const afterInvalid = session.counts()
    check(JSON.stringify(before) === JSON.stringify(afterInvalid), 'Invalid submit created zero DB records', { before, afterInvalid })

    // Verify FULL field retention after invalid submit (without re-entering anything!)
    const retained = {
      amount: await p.locator('#expense-amount').inputValue() === spec.invalidAmount,
      category: await p.locator('#expense-category').inputValue() === chosenCategoryId,
      methodBank: await p.locator('#expense-method-bank').isChecked(),
      account: await p.locator('#expense-money-account').inputValue() === selectedAccountId,
      date: await p.locator('#expense-date').inputValue() === chosenDate,
      currency: await p.locator('#expense-currency').inputValue() === 'ILS',
      classification: await p.locator('#expense-operating').isChecked(),
      detailsOpen: await p.locator('#expense-optional-details').getAttribute('open') !== null,
      vendor: await p.locator('#expense-vendor').inputValue() === vendorOptionValue,
      payee: await p.locator('#expense-payee-name').inputValue() === spec.payee,
      notes: await p.locator('#expense-notes').inputValue() === spec.notes,
      attachmentState: await hasTempAttachment(),
      noAttachmentError: await p.locator('#expense-attachment-error').count() === 0
    }
    check(Object.values(retained).every(Boolean), 'All entered fields and attachment retained after validation error', retained)

    await capture(p, 'expense-form-error')

    // CORRECT ONLY amount and description; rely on retained category, account, date, vendor, payee, notes, attachment
    await p.locator('#expense-amount').fill(spec.amount)
    await p.locator('#expense-description').fill(spec.description)

    // Submit once and immediately check loading disabled state (no duplicate post)
    let secondClickDisabled
    await duringUpdate(p, c => c.calls.some(call => call.method === 'save'),
      () => submitBtn.press('Enter'), async () => { secondClickDisabled = await busySubmit(submitBtn) })
    await p.waitForURL(u => /^\/expenses\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })

    postedPublicId = here(p).split('/')[2]
    check(ulid.test(postedPublicId), 'Genuine post navigated to created expense detail', { secondClickDisabled })
    end('W100', 'PASS')

    // Verify MariaDB authoritative state: exactly ONE expense, balanced posting batch, exact snapshots & attachment metadata
    const afterPost = session.counts()
    const descCount = session.countByDescription(spec.description)
    const rec = session.expenseRecord(postedPublicId)
    postedNumber = rec.expense_number
    check(
      afterPost.expenses === before.expenses + 1 &&
      afterPost.posting_batches === before.posting_batches + 1 &&
      afterPost.posting_lines === before.posting_lines + 2 &&
      afterPost.checks === before.checks &&
      descCount === 1,
      'Exactly one expense and one balanced posting batch created',
      { expensesDelta: afterPost.expenses - before.expenses, batchesDelta: afterPost.posting_batches - before.posting_batches, linesDelta: afterPost.posting_lines - before.posting_lines, descCount }
    )
    check(
      rec.status === 'posted' &&
      rec.classification === 'operating' &&
      rec.payment_method === 'bank' &&
      String(rec.category_id) === chosenCategoryId &&
      rec.category_code === spec.categoryCode &&
      String(rec.money_account_id) === selectedAccountId &&
      String(rec.vendor_id) === vendorOptionValue &&
      rec.payee_name === spec.payee &&
      rec.description === spec.description &&
      rec.notes === spec.notes &&
      rec.expense_date === chosenDate &&
      rec.currency_code === 'ILS' &&
      exact(rec.amount) === exact(spec.amount) &&
      exact(rec.exchange_rate) === '1' &&
      exact(rec.base_amount) === exact(spec.amount) &&
      rec.check_id === null &&
      String(rec.batch_source_ok) === '1' &&
      String(rec.batch_lines) === '2' &&
      exact(rec.batch_debit) === exact(spec.amount) &&
      exact(rec.batch_credit) === exact(spec.amount),
      'Persisted expense row and journal match corrected inputs'
    )
    check(session.sql(`SELECT COUNT(*) FROM expenses e
      JOIN expense_categories c ON c.company_id=e.company_id AND c.id=e.category_id
      JOIN money_accounts m ON m.company_id=e.company_id AND m.id=e.money_account_id
      JOIN posting_lines l ON l.company_id=e.company_id AND l.posting_batch_id=e.posting_batch_id
      WHERE e.company_id=${session.companyId} AND e.public_id=${sqlStr(postedPublicId)}
      AND ((l.ledger_account_id=c.ledger_account_id AND l.debit_base=e.base_amount AND l.credit_base=0)
        OR (l.ledger_account_id=m.ledger_account_id AND l.credit_base=e.base_amount AND l.debit_base=0))`) === '2',
    'Exact debit to category ledger and credit to selected bank ledger')
    const pathRe = new RegExp(`^expenses/${session.companyId}/[A-Za-z0-9_-]+\\.pdf$`)
    check(
      pathRe.test(rec.attachment_path || '') &&
      rec.attachment_name === spec.fileName &&
      rec.attachment_mime === 'application/pdf' &&
      Number(rec.attachment_size) === pdf.length,
      'Persisted attachment path, MIME, name, and byte size match',
      { size: Number(rec.attachment_size), mime: rec.attachment_mime }
    )
    console.log(`POSTED ${lang} expense=${rec.expense_number} amount=${spec.amount} balanced=true`)

    // Verify rendered detail view, reload persistence, and attachment download
    step('W101', 'Expense detail rendering and reload persistence')
    const assertDetailView = async () => {
      await ready(p)
      const mainText = await p.locator('main').innerText()
      const fields=await p.locator('main dl > div').evaluateAll(nodes=>nodes.map(n=>[n.querySelector('dt')?.innerText.trim(),n.querySelector('dd')?.innerText.trim()]))
      check(fields.some(([k,v])=>k===(lang==='ar'?'المورد':'Supplier')&&v===spec.vendorLabel)&&
            fields.some(([k,v])=>k===(lang==='ar'?'الجهة المستفيدة':'Payee')&&v===spec.payee),'Distinct saved supplier and payment recipient labels')
      check(
        mainText.includes(postedNumber) &&
        mainText.includes(`${spec.amount} ILS`) &&
        mainText.includes(spec.postedBadge) &&
        mainText.includes(chosenDate) &&
        mainText.includes(spec.categoryLabel) &&
        mainText.includes(spec.bankLabel) &&
        mainText.includes(spec.vendorLabel) &&
        mainText.includes(spec.payee) &&
        mainText.includes(spec.description) &&
        mainText.includes(spec.notes) &&
        await p.locator(`a[href$="/attachments/expenses/${postedPublicId}"]`).count() === 1 &&
        (await p.locator(`a[href$="/attachments/expenses/${postedPublicId}"]`).innerText()).includes(spec.fileName),
        'Expense detail displays all persisted fields and receipt link'
      )
    }
    await assertDetailView()
    await capture(p, 'expense-detail')

    await p.reload({ waitUntil: 'domcontentloaded' })
    await assertDetailView()
    console.log(`PERSISTED ${lang} expense=${postedNumber} reload=ok`)

    // Attachment download positive & negative (missing/nonexistent) checks
    step('W103', 'Authorized attachment download and missing-file 404 checks')
    await fetchBinaryCheck(p, '/attachments/expenses/' + postedPublicId, true, spec.fileName)
    await fetchBinaryCheck(p, '/attachments/expenses/' + session.seededExpensePublicId, false)
    await fetchBinaryCheck(p, '/attachments/expenses/' + missingUlid, false)

    // Verify expense appears once on index
    step('W099', 'Expense index lists posted record without duplication')
    await go(p, '/expenses')
    await ready(p)
    const rowLinks = p.locator(`a#expense-${postedPublicId}[href$="/expenses/${postedPublicId}"]`)
    check(
      await rowLinks.count() === 1 &&
      await p.locator('a[href$="/expenses/create"]').count() >= 1 &&
      (await p.locator('table').innerText()).includes(postedNumber) &&
      (await p.locator('table').innerText()).includes(`${spec.amount} ILS`),
      'Expense index lists single row with number and amount'
    )
    await capture(p, 'expense-index')

    // Verify guest cannot read the newly posted expense or its attachment
    step('W101 W103', 'Guest denied newly posted expense and attachment')
    await ctx.clearCookies()
    await go(p, '/expenses/' + postedPublicId, 200, '/login')
    const loginText = await p.locator('body').innerText()
    check(!loginText.includes(spec.description) && !loginText.includes(spec.payee) && !loginText.includes(spec.fileName), 'Guest sign-in exposes no expense content')
    const guestDl = await ctx.request.get(origin + '/attachments/expenses/' + postedPublicId, { maxRedirects: 0 })
    try {
      const bodyBuf = await guestDl.body()
      check(
        guestDl.status() === 302 &&
        new URL(guestDl.headers()['location'] || '', origin).pathname === '/login' &&
        !guestDl.headers()['content-disposition'] &&
        !bodyBuf.toString('ascii').startsWith('%PDF-1.4'),
        'Guest attachment download redirects without exposing bytes',
        { http: guestDl.status() }
      )
    } finally {
      await guestDl.dispose()
    }
    ownerCompleted = true
  })

  if (postedPublicId && postedNumber) {
    await withContext('Expense filters and row return', 'W099', async p => {
      await login(p)
      await go(p, '/expenses')
      await ready(p)
      await localized(p)
      const list = p.locator('main tbody')
      const link = list.locator('#expense-' + postedPublicId)
      const row = list.locator('tr').filter({ has: p.locator('#expense-' + postedPublicId) })
      const search = p.locator('#expense-search')
      const reset = list.locator('a[href$="/expenses"]')
      const empty = async () => {
        await reset.waitFor()
        check(await list.locator('[data-row-link]').count() === 0 &&
          (await list.innerText()).includes(lang === 'ar' ? 'لا توجد مصروفات تطابق البحث.' : 'No expenses match these filters.'),
        'Localized no-match message, zero rows and reset link')
      }
      step('W099', 'Search busy state and recovery')
      check(await list.locator('[data-row-link]').count() >= 2, 'Seeded and newly posted records available')
      await duringUpdate(p, c => c.updates?.search === postedNumber, () => search.fill(postedNumber), async () => {
        const busy = p.locator('section[data-initial-filters] [role=status]')
        await busy.waitFor()
        check(!!clean(await busy.textContent()) && await p.locator('main .opacity-70 table').isVisible(),
          'Search announces busy state and dims pending results')
      })
      await p.waitForFunction(() => document.querySelectorAll('main tbody [data-row-link]').length === 1)
      await p.locator('section[data-initial-filters] [role=status]').waitFor({ state: 'hidden' })
      check(await link.isVisible() && await search.inputValue() === postedNumber, 'Number search narrows to exact row')
      await search.press('Tab')
      check(await p.locator('.scanner-field button:focus').count() === 1, 'Tab reaches clear search')
      await p.keyboard.press('Enter')
      await p.waitForFunction(() => document.querySelectorAll('main tbody [data-row-link]').length >= 2)
      await focusIs(p, 'expense-search')
      check(await search.inputValue() === '', 'Clear restores all records')
      step('W099', 'Payment and status filters')
      await p.locator('section[data-initial-filters] button[aria-controls]').press('Enter')
      const method = p.locator('#expense-payment-method-filter')
      await method.selectOption('cash')
      await link.waitFor({ state: 'detached' })
      await method.selectOption('bank')
      await link.waitFor()
      check(await method.inputValue() === 'bank' && new URL(p.url()).searchParams.get('method') === 'bank',
        'Cash excludes bank record and bank restores it with URL state')
      const statuses = p.locator('section[data-initial-filters] button[aria-pressed]')
      await statuses.nth(1).press('Space')
      await p.locator('section[data-initial-filters] button[aria-pressed=true]').filter({ hasText: spec.postedBadge }).waitFor()
      await duringUpdate(p, c => c.updates?.search === postedNumber, () => search.fill(postedNumber), async () => {
        await p.locator('section[data-initial-filters] [role=status]').waitFor()
      })
      await p.waitForFunction(number => new URL(location.href).searchParams.get('q') === number &&
        !document.querySelector('main .opacity-70 table'), postedNumber)
      await p.reload()
      await ready(p)
      await link.waitFor()
      const query = new URL(p.url()).searchParams
      check(query.get('status') === 'posted' && query.get('method') === 'bank' && query.get('q') === postedNumber &&
        await method.inputValue() === 'bank' && await search.inputValue() === postedNumber &&
        await list.locator('[data-row-link]').count() === 1 && (await row.innerText()).includes(spec.description) &&
        clean(await row.locator('.td-end bdi[dir=ltr]').innerText()) === spec.amount + ' ILS',
      'Reload preserves combined filters and correct amount on matched record')
      await mobileDetails(p, row, row.locator('td[title="' + spec.description + '"]'))
      step('W099 W101', 'Keyboard detail and filtered Back')
      await enterLink(p, link, '/expenses/' + postedPublicId)
      check((await p.locator('main h1').innerText()).includes(postedNumber), 'Row opens matching expense')
      await enterLink(p, p.locator('main header a[href*="#expense-"]'), '/expenses')
      await focusIs(p, 'expense-' + postedPublicId)
      const returned = new URL(p.url())
      check(returned.hash === '#expense-' + postedPublicId && [...query].every(([k,v]) => returned.searchParams.get(k) === v) &&
        await link.evaluate(el => { const r = el.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight &&
          el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)) }),
      'Back restores query, fragment and unobscured focused row')
      step('W099', 'No matches and reset')
      await statuses.nth(2).press('Enter')
      await empty()
      check(await statuses.nth(2).getAttribute('aria-pressed') === 'true', 'Reversed excludes posted expense')
      await Promise.all([p.waitForURL(origin + '/expenses'), reset.press('Enter')])
      await ready(p)
      check(await link.isVisible() && await search.inputValue() === '' && await method.inputValue() === '' &&
        await statuses.first().getAttribute('aria-pressed') === 'true' && await list.locator('[data-row-link]').count() >= 2,
      'Reset clears all filters and restores list')
    })
  }

  await withContext('Expense entry focus and cancel', 'W100', async p => {
    await login(p)
    const before = session.counts()
    await go(p, '/expenses/create')
    await waitFormReady(p)
    await focusIs(p, 'expense-amount')
    await p.keyboard.type('17.25')
    await p.keyboard.press('Tab')
    await focusIs(p, 'expense-currency')
    const discard = 'Discard J27 ' + lang
    await p.locator('#expense-description').fill(discard)
    await p.locator('#expense-optional-details > summary').press('Enter')
    await p.locator('#expense-notes').fill(spec.notes)
    for (const size of sizes) {
      await p.setViewportSize(size)
      for (const top of [0, 120]) {
        const geometry = await p.evaluate(async top => {
          window.scrollTo({ top, behavior: 'instant' })
          await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
          const bar = document.querySelector('.expense-actions')
          const controls = [...bar.querySelectorAll('a,button[type=submit]')]
          return { y: scrollY, sticky: getComputedStyle(bar).position === 'sticky',
            usable: controls.length === 2 && controls.every(el => {
              const r = el.getBoundingClientRect()
              return !el.matches(':disabled') && !!el.innerText.trim() && r.height >= (innerWidth < 768 ? 44 : 36) && r.width >= 44 &&
                r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight &&
                el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2))
            }) }
        }, top)
        check(geometry.sticky && geometry.usable && (!top || size !== mobile || geometry.y > 0),
          'Sticky cancel and submit remain visible and hit-testable', { width: size.width, ...geometry })
      }
    }
    await p.locator('#expense-notes').focus()
    await p.keyboard.press('Tab')
    check(await p.locator('.expense-actions a:focus').count() === 1, 'Tab from notes reaches cancel')
    await enterLink(p, p.locator('.expense-actions a'), '/expenses')
    await enterLink(p, p.locator('main a[href$="/expenses/create"]'), '/expenses/create')
    await waitFormReady(p)
    check(await p.locator('#expense-amount').inputValue() === '' && await p.locator('#expense-description').inputValue() === '' &&
      await p.locator('#expense-notes').inputValue() === '' && session.countByDescription(discard) === 0 &&
      JSON.stringify(before) === JSON.stringify(session.counts()), 'Cancel discards input without expense, posting or check and reopens clean')
  })

  await withContext('Category validation and expense availability', 'W102', async p => {
    await login(p)
    await go(p, '/expenses')
    await enterLink(p, p.locator('main a[href$="/settings/expense-categories"]'), '/settings/expense-categories')
    await focusIs(p, 'category-nameAr')
    const form = p.locator('form[data-entry-start=name]')
    const ar = form.locator('#category-nameAr')
    const en = form.locator('#category-nameEn')
    const code = form.locator('#category-code')
    for (const field of [ar, en, code]) {
      if (!await field.evaluate(el => el.placeholder.trim() && el.labels.length)) throw new Error('Missing category label or empty cue')
    }
    const ledger = form.locator('#category-ledger')
    const active = form.locator('#category-active')
    const submit = form.locator('button[type=submit]')
    const save = () => duringUpdate(p, c => c.calls.some(call => call.method === 'createCategory'),
      () => submit.press('Enter'), () => busySubmit(submit))
    const before = session.counts()
    const cid = session.companyId
    const categoryCount = () => Number(session.sql(`SELECT COUNT(*) FROM expense_categories WHERE company_id=${cid}`))
    const auditCount = () => Number(session.sql(`SELECT COUNT(*) FROM audit_events WHERE company_id=${cid} AND event_key='expense_category.created'`))
    const initial = categoryCount()
    const audits = auditCount()
    const ledgerId = session.sql(`SELECT id FROM ledger_accounts WHERE company_id=${cid} AND system_key='expense_maintenance' AND active=1`)
    check(await ledger.locator('option').count() > 2 && await ledger.inputValue() === '', 'Multiple ledgers require deliberate selection')
    await capture(p, 'expense-category-empty')
    check(/^[1-9]\d*$/.test(ledgerId) && await active.isChecked() && await submit.isEnabled() &&
      await ar.getAttribute('dir') === 'rtl' && await en.getAttribute('dir') === 'ltr' && await code.getAttribute('dir') === 'ltr',
    'Active category, eligible maintenance ledger and field directions')
    await p.keyboard.press('Tab')
    await focusIs(p, 'category-nameEn')
    const nameEn = 'J27 repairs ' + lang
    await en.fill(nameEn)
    check(await ledger.inputValue() === '', 'Blank selection preserved through keyboard navigation')
    await save()
    await form.locator('[data-form-attention][role=alert]').waitFor()
    await focusIs(p, 'category-nameAr')
    for (const field of [ar, code, ledger]) {
      const id = await field.getAttribute('id')
      const error = form.locator('#' + id + '-error[role=alert]')
      await error.waitFor()
      const message = clean(await error.innerText())
      check(await field.getAttribute('aria-invalid') === 'true' && await field.getAttribute('aria-describedby') === id + '-error' &&
        !!message && /[\u0600-\u06ff]/.test(message) === (lang === 'ar'), 'Linked localized category error', { field: id })
    }
    check(await en.inputValue() === nameEn && await ledger.inputValue() === '' && categoryCount() === initial && auditCount() === audits &&
      JSON.stringify(session.counts()) === JSON.stringify(before), 'Rejected category retains input with zero business effects')

    const saved = []
    for (const enabled of [true, false]) {
      step('W102', enabled ? 'Correct and create active category' : 'Create inactive category')
      const suffix = enabled ? 'A' : 'B'
      const key = 'j27-' + lang + '-' + suffix
      const arabic = 'صيانة تجريبية ' + lang + ' ' + suffix
      const english = enabled ? nameEn : nameEn + ' inactive'
      await ar.fill(arabic)
      if (!enabled) {
        await en.fill(english)
        await active.press('Space')
      }
      await code.fill(key)
      await ledger.selectOption(ledgerId)
      check(await ledger.inputValue() === ledgerId, 'Explicit maintenance ledger selected for repairs')
      check(await active.isChecked() === enabled, 'Requested category availability selected')
      await save()
      const row = p.locator('main tbody tr').filter({ has: p.getByText(key, { exact: true }) })
      await row.locator('td:first-child').waitFor()
      const success = lang === 'ar' ? 'تمت إضافة تصنيف المصروفات.' : 'Expense category added.'
      check(await p.locator('main p[role=status]').filter({ hasText: success }).isVisible() &&
        !await form.locator('[aria-invalid=true], [role=alert]').count() &&
        !await ar.inputValue() && !await en.inputValue() && !await code.inputValue(), 'Success announced and form errors and inputs cleared')
      check(await ledger.inputValue() === '', 'Previous ledger is not reused for a new category')
      if (enabled) await capture(p, 'expense-category-created')
      const result = session.sql(`SELECT c.id,c.name_ar,c.name_en,c.ledger_account_id,c.active,
        (SELECT COUNT(*) FROM audit_events a WHERE a.company_id=c.company_id AND a.event_key='expense_category.created'
         AND a.subject_id=c.id AND a.actor_user_id=c.created_by)
        FROM expense_categories c WHERE c.company_id=${cid} AND c.code=${sqlStr(key)} AND c.deleted_at IS NULL`)
      const [id] = result.split('\t')
      saved.push({ id, enabled, arabic, english })
      check(/^[1-9]\d*$/.test(id) && result === [id, arabic, english, ledgerId, Number(enabled), 1].join('\t') &&
        categoryCount() === initial + saved.length && auditCount() === audits + saved.length &&
        JSON.stringify(before) === JSON.stringify(session.counts()), 'One exact category and matching actor audit, no financial changes')
      await p.reload()
      await ready(p)
      const status = enabled ? ['نشط', 'Active'] : ['معطل', 'Inactive']
      check(await row.count() === 1 && clean(await row.locator('td:nth-child(2)').innerText()) === arabic &&
        clean(await row.locator('td:nth-child(3)').innerText()) === english &&
        clean(await row.locator('td:last-child').innerText()) === status[spec.ix], 'Bilingual category and status persist on reload')
      await mobileDetails(p, row, row.locator('td:nth-child(3)'))
    }
    await enterLink(p, p.locator('main header a[href$="/expenses"]'), '/expenses')
    for (const selector of ['#expense-category-filter', '#expense-category']) {
      if (selector === '#expense-category') await enterLink(p, p.locator('main a[href$="/expenses/create"]'), '/expenses/create')
      for (const item of saved) {
        const opt = p.locator(selector + ' option[value="' + item.id + '"]')
        check(item.enabled ? await opt.count() === 1 && clean(await opt.textContent()) === (lang === 'ar' ? item.arabic : item.english)
          : await opt.count() === 0, 'Only active category offered in current language', { selector, active: item.enabled })
      }
    }
  })

  if (!ownerCompleted) {
    for (const key of ids) end(key, 'PARTIAL', 'Owner workflow interrupted. Remaining assertions were not completed.')
  }

  // 3. Optional authenticated negative/scoped authorization when expense-fixtures.patch is applied
  if (session.hasAuthFixtures && postedPublicId) {
    const auth = session.user.expense_qa
    await withContext('Restricted clerk denied expense routes and attachment', 'W099 W100 W101 W102 W103', async p => {
      await login(p, auth.restricted.email, auth.restricted.secret)
      for (const [key, route] of [
        ['W099', '/expenses'],
        ['W100', '/expenses/create'],
        ['W101', '/expenses/' + postedPublicId],
        ['W102', '/settings/expense-categories']
      ]) {
        step(key, 'Restricted clerk forbidden')
        await go(p, route, 403)
        await errorShell(p, 403, [spec.description, spec.payee, spec.fileName, postedNumber])
      }
      step('W103', 'Restricted clerk attachment download forbidden')
      await fetchBinaryCheck(p, '/attachments/expenses/' + postedPublicId, false)
    })

    await withContext('Expense view-only clerk read and download boundaries', 'W099 W100 W101 W102 W103', async p => {
      await login(p, auth.viewer.email, auth.viewer.secret)
      step('W099', 'View-only clerk sees list without create or categories links')
      await go(p, '/expenses')
      await ready(p)
      check(
        await p.locator(`a#expense-${postedPublicId}`).count() === 1 &&
        await p.locator('a[href$="/expenses/create"]').count() === 0 &&
        await p.locator('a[href$="/settings/expense-categories"]').count() === 0,
        'View-only list hides manage actions'
      )
      step('W100', 'View-only clerk cannot open create form')
      await go(p, '/expenses/create', 403)
      await errorShell(p, 403)
      step('W102', 'View-only clerk cannot manage categories')
      await go(p, '/settings/expense-categories', 403)
      await errorShell(p, 403)
      step('W101', 'View-only clerk sees detail without reverse button')
      await go(p, '/expenses/' + postedPublicId)
      await ready(p)
      check(await p.locator('#expense-review').count() === 0, 'View-only detail omits reversal control')
      step('W103', 'View-only clerk can download operating expense attachment')
      await fetchBinaryCheck(p, '/attachments/expenses/' + postedPublicId, true, spec.fileName)
    })

    await withContext('Cross-company owner denied primary expense and attachment', 'W101 W103', async p => {
      await login(p, auth.foreign_owner.email, auth.foreign_owner.secret)
      step('W101', 'Cross-company owner gets 404 on foreign expense')
      await go(p, '/expenses/' + postedPublicId, 404)
      await errorShell(p, 404, [spec.description, spec.payee, spec.fileName, postedNumber])
      step('W103', 'Cross-company owner gets 404 on foreign attachment')
      await fetchBinaryCheck(p, '/attachments/expenses/' + postedPublicId, false)
    })

    for (const key of ids) {
      if (ownerCompleted) end(key, 'PASS', key === 'J27' ? 'Web only. Covers invalid submit, retention, synthetic PDF upload, single genuine bank expense post, reload persistence, and DB proof.' : null)
    }
  } else if (ownerCompleted) {
    end('J27', 'PASS', 'Web only. Covers invalid submit, retention, synthetic PDF upload, single genuine bank expense post, reload persistence, and DB proof.')
    for (const key of ['W099', 'W100', 'W101', 'W102', 'W103']) {
      end(key, 'PARTIAL', 'Guest and owner paths verified. Apply optional expense-fixtures.patch to also test restricted, view-only, and cross-company authorization.')
    }
  }
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'expense-final')
  const outDir = 'expense-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J27 expense correction & routes W099-W103',
    desktop,
    mobile,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    authFixturesApplied: false,
    safety: 'Synthetic disposable ReleaseUi data only. No credentials, raw tokens, URLs, or local paths exported.',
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
    results.authFixturesApplied = session.hasAuthFixtures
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
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(l => l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    const line = Array.from((err.stack||'').matchAll(/expense\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>320)[0]||null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

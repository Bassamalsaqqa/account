'use strict'
// J03, J29 and W024-W027 (Dashboard, Report Hub, Report View & CSV Export).
// Disposable ReleaseUi session on loopback only, after synthetic-fixtures.patch and insights-fixtures.patch.
// Usage: CANDIDATE=<sha40> node insights.cjs insights-final
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const narrow = { width: 320, height: 720 }
const sizes = [desktop, mobile]
const ids = ['J03', 'J29', 'W024', 'W025', 'W026', 'W027']
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const isoDate = /^\d{4}-\d{2}-\d{2}$/
const sha40 = /^[0-9a-f]{40}$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester|Synthetic Sales Clerk|Synthetic No Reports|UI Release Tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = (ok, msg = 'check failed') => { if (!ok) throw new Error(msg) }
const local = u => u.origin === origin && !u.username && !u.password

const L = {
  ar: {
    searchTerm: 'مبيعات',
    noReportMatch: 'لا يوجد تقرير مطابق ضمن التقارير المتاحة لك. جرّب اسمًا آخر.',
    restrictedHub: 'لا توجد تقارير متاحة بصلاحياتك الحالية.',
    restrictedHome: 'لا تتوفر صلاحيات لعرض مؤشرات لوحة التحكم لهذا الحساب.',
    noRecords: 'لا توجد سجلات مطابقة.',
    openSource: 'فتح المعاملة',
    useDefaultDates: 'استخدم التواريخ الافتراضية',
    atPeriodEnd: 'حتى نهاية الفترة',
    scopeNow: 'الأرصدة الحالية',
    applyPrompt: 'طبّق التغييرات لعرض التقرير الجديد.',
    dateRangeError: 'اختر تاريخ البداية والنهاية، على أن تكون النهاية بعد البداية أو في نفس اليوم.',
    voided: 'إلغاء (Void)',
    screenNetHeader: 'صافي المبيعات دون الضريبة (ILS)',
    csvNetHeader: 'صافي الإيراد دون الضريبة (ILS)',
  },
  en: {
    searchTerm: 'sales',
    noReportMatch: 'No matching reports in your available reports. Try another name.',
    restrictedHub: 'No reports are available with your current permissions.',
    restrictedHome: 'No permissions to view dashboard reports for this account.',
    noRecords: 'No matching records.',
    openSource: 'Open transaction',
    useDefaultDates: 'Use default dates',
    atPeriodEnd: 'At period end',
    scopeNow: 'Current balances',
    applyPrompt: 'Apply your changes to see the new report.',
    dateRangeError: 'Choose a start and end date, with the end on or after the start.',
    voided: 'Void',
    screenNetHeader: 'Net sales excluding tax (ILS)',
    csvNetHeader: 'Net revenue excluding tax (ILS)',
  },
}

// Exact decimal string helpers (no floating-point arithmetic).
function toMicros(str) {
  const s = String(str ?? '').replace(/,/g, '').trim()
  const m = /^(-?)(\d+)(?:\.(\d+))?$/.exec(s)
  must(m !== null, 'invalid decimal string')
  const frac = (m[3] || '').padEnd(6, '0')
  must(frac.length === 6, 'decimal scale exceeds 6')
  const abs = BigInt(m[2]) * 1000000n + BigInt(frac)
  return m[1] === '-' && abs !== 0n ? -abs : abs
}

function fmtMoney(micros) {
  const neg = micros < 0n
  const abs = neg ? -micros : micros
  // Round HALF_UP to 2 decimals from 6-decimal micros.
  const cents = (abs + 5000n) / 10000n
  const whole = (cents / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const frac = (cents % 100n).toString().padStart(2, '0')
  return (neg && cents !== 0n ? '-' : '') + whole + '.' + frac
}

function fmtDecimalFromMicros(micros) {
  const neg = micros < 0n
  const abs = neg ? -micros : micros
  const whole = (abs / 1000000n).toString()
  const frac = (abs % 1000000n).toString().padStart(6, '0')
  return (neg && abs !== 0n ? '-' : '') + whole + '.' + frac
}

function fmtRatio4(numMicros, denMicros) {
  must(denMicros > 0n, 'non-positive denominator')
  const neg = numMicros < 0n
  const abs = neg ? -numMicros : numMicros
  const scaled = (abs * 10000n * 2n + denMicros) / (denMicros * 2n)
  const whole = (scaled / 10000n).toString()
  const frac = (scaled % 10000n).toString().padStart(4, '0')
  return (neg && scaled !== 0n ? '-' : '') + whole + '.' + frac
}

function fmtPercent2(ratio4) {
  const m = /^(-?)(\d+)\.(\d{4})$/.exec(ratio4)
  must(m !== null, 'ratio format')
  const bp = Number(m[2]) * 10000 + Number(m[3])
  const intPart = Math.floor(bp / 100)
  const fracPart = String(bp % 100).padStart(2, '0').replace(/0+$/, '')
  return (m[1] || '') + intPart + (fracPart ? '.' + fracPart : '') + '%'
}

function parseCsv(text) {
  const rows = []
  let row = []
  let cell = ''
  let inQuotes = false
  for (let i = 0; i < text.length; i++) {
    const ch = text[i]
    if (inQuotes) {
      if (ch === '"') {
        if (text[i + 1] === '"') { cell += '"'; i++ }
        else inQuotes = false
      } else {
        cell += ch
      }
    } else if (ch === '"') {
      inQuotes = true
    } else if (ch === ',') {
      row.push(cell); cell = ''
    } else if (ch === '\r' && text[i + 1] === '\n') {
      row.push(cell); rows.push(row); row = []; cell = ''; i++
    } else if (ch === '\n' || ch === '\r') {
      row.push(cell); rows.push(row); row = []; cell = ''
    } else {
      cell += ch
    }
  }
  must(!inQuotes, 'unclosed csv quote')
  if (cell !== '' || row.length > 0) { row.push(cell); rows.push(row) }
  return rows
}

function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    must(hits.length === 1, 'unique serve log key')
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin, 'loopback server started')
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)), 'disposable session dir')
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir, 'private state dir')
  const owned = f => {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077), 'private ownership')
    return s
  }
  must(owned(dir).isDirectory(), 'state dir is directory')
  const privateJson = f => {
    must(owned(f).isFile(), 'private file')
    return JSON.parse(read(f))
  }
  const state = privateJson(path.join(dir, 'state.json'))
  const pid = get('SERVER_PID')
  const db = get('SCHEMA')
  must(state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === path.join(dir, 'credentials.json') && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid),
  'disposable state metadata')

  const verifyServer = () => {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === path.join(__dirname, 'app/public'), 'server cwd')
    must(read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php'), 'server cmdline')
  }
  verifyServer()

  const user = privateJson(state.credential_file)
  const companyId = Number(state.fixtures.company_id)
  const qa = state.fixtures.insights_qa
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email, 'owner identity')
  must(Number.isInteger(companyId) && companyId > 0, 'company id')
  must(user.insights && user.insights.clerk && user.insights.restricted, 'insights staff creds present')
  must(user.insights.clerk.email === 'sales.clerk.' + user.email && user.insights.clerk.password.length > 16, 'clerk identity')
  must(user.insights.restricted.email === 'noreports.' + user.email && user.insights.restricted.password.length > 16, 'restricted identity')
  must(qa && isoDate.test(qa.today) && isoDate.test(qa.this_month_start) &&
    isoDate.test(qa.last_month_start) && isoDate.test(qa.last_month_end) && isoDate.test(qa.last_month_date), 'qa dates')
  for (const docKey of ['base_invoice', 'base_return', 'prior_sale', 'voided_sale', 'usd_sale']) {
    must(qa[docKey] && ulid.test(qa[docKey].public_id) && !!qa[docKey].number, 'qa doc ' + docKey)
  }

  const base = process.env.MARIADB_ROOT
  must(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket(), 'mariadb socket')
  const sql = query => {
    verifyServer()
    must(/^\s*SELECT\b/i.test(query) && !query.includes(';'), 'read-only select only')
    return execFileSync(path.join(base, 'bin/mariadb'), [
      '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', db,
      '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK',
    ], {
      encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
      env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') },
    }).trimEnd()
  }
  must(sql('SELECT @@datadir,@@port,DATABASE()') === path.join(root, 'data') + '/\t3342\t' + db, 'db identity')

  return { verifyServer, user, companyId, qa, sql }
}

function queryExpected(sql, co, from, to) {
  must(isoDate.test(from) && isoDate.test(to) && from <= to, 'safe query dates')
  const invRows = sql(`
    SELECT si.invoice_number, si.issue_date, 'invoice', si.currency_code,
           si.grand_total_base, '0.000000', si.grand_total_base - si.tax_total_base, si.tax_total_base,
           si.cogs_total_base, si.grand_total_currency
    FROM sales_invoices si
    JOIN posting_batches ob ON ob.id=si.posting_batch_id AND ob.company_id=si.company_id
      AND ob.status IN ('posted','reversed') AND ob.source_type='sales_invoice' AND ob.source_id=si.id
    WHERE si.company_id=${co} AND si.status IN ('posted','void') AND si.issue_date BETWEEN '${from}' AND '${to}'
  `)
  const invVoidRows = sql(`
    SELECT si.invoice_number, vb.posting_date, 'inverse_invoice', si.currency_code,
           -si.grand_total_base, '0.000000', -(si.grand_total_base - si.tax_total_base), -si.tax_total_base,
           -si.cogs_total_base, -si.grand_total_currency
    FROM sales_invoices si
    JOIN posting_batches vb ON vb.id=si.void_posting_batch_id AND vb.company_id=si.company_id
      AND vb.status='posted' AND vb.source_type='reversal' AND vb.reversal_of_id=si.posting_batch_id
    WHERE si.company_id=${co} AND si.status='void' AND vb.posting_date BETWEEN '${from}' AND '${to}'
  `)
  const retRows = sql(`
    SELECT sr.return_number, sr.issue_date, 'return', sr.currency_code,
           '0.000000', sr.grand_total_base, -(sr.grand_total_base - sr.tax_total_base), -sr.tax_total_base,
           -sr.cogs_total_base, -sr.grand_total_currency
    FROM sales_returns sr
    JOIN posting_batches ob ON ob.id=sr.posting_batch_id AND ob.company_id=sr.company_id
      AND ob.status IN ('posted','reversed') AND ob.source_type='sales_return' AND ob.source_id=sr.id
    WHERE sr.company_id=${co} AND sr.status IN ('posted','void') AND sr.issue_date BETWEEN '${from}' AND '${to}'
  `)
  const retVoidRows = sql(`
    SELECT sr.return_number, vrb.posting_date, 'inverse_return', sr.currency_code,
           '0.000000', -sr.grand_total_base, (sr.grand_total_base - sr.tax_total_base), sr.tax_total_base,
           sr.cogs_total_base, sr.grand_total_currency
    FROM sales_returns sr
    JOIN posting_batches vrb ON vrb.id=sr.void_posting_batch_id AND vrb.company_id=sr.company_id
      AND vrb.status='posted' AND vrb.source_type='reversal' AND vrb.reversal_of_id=sr.posting_batch_id
    WHERE sr.company_id=${co} AND sr.status='void' AND vrb.posting_date BETWEEN '${from}' AND '${to}'
  `)
  const events = [invRows, invVoidRows, retRows, retVoidRows]
    .flatMap(block => block ? block.split('\n').filter(Boolean) : [])
    .map(line => {
      const [num, date, eventType, currency, gross, ret, net, tax, cogs, curAmt] = line.split('\t')
      return {
        num, date, eventType, currency,
        gross: toMicros(gross), ret: toMicros(ret), net: toMicros(net), tax: toMicros(tax),
        cogs: toMicros(cogs), curAmt: toMicros(curAmt),
      }
    })
  const sum = fn => events.reduce((a, e) => a + fn(e), 0n)
  const grossTotal = sum(e => e.gross)
  const retTotal = sum(e => e.ret)
  const commercialNet = grossTotal - retTotal
  const netRevTotal = sum(e => e.net)
  const cogsTotal = sum(e => e.cogs)
  const profitTotal = netRevTotal - cogsTotal
  const marginRatio = netRevTotal > 0n ? fmtRatio4(profitTotal, netRevTotal) : null

  const purGross = sql(`
    SELECT COALESCE(SUM(p.grand_total_base),0)
    FROM purchases p
    LEFT JOIN posting_batches ob ON ob.id=p.posting_batch_id AND ob.company_id=p.company_id
      AND ob.status IN ('posted','reversed') AND ob.source_type='purchase' AND ob.source_id=p.id
    WHERE p.company_id=${co} AND p.status IN ('posted','void') AND p.purchase_date BETWEEN '${from}' AND '${to}'
      AND (ob.id IS NOT NULL OR (p.posting_batch_id IS NULL AND p.grand_total_base=0 AND p.grand_total_currency=0))
  `)
  const purRet = sql(`
    SELECT COALESCE(SUM(pr.grand_total_base),0)
    FROM purchase_returns pr
    WHERE pr.company_id=${co} AND pr.status IN ('posted','void') AND pr.return_date BETWEEN '${from}' AND '${to}'
  `)
  const purVoid = sql(`
    SELECT COALESCE(SUM(p.grand_total_base),0)
    FROM purchases p
    LEFT JOIN posting_batches vb ON vb.id=p.void_posting_batch_id AND vb.company_id=p.company_id
      AND vb.status='posted' AND vb.source_type='reversal' AND vb.reversal_of_id=p.posting_batch_id
    WHERE p.company_id=${co} AND p.status='void' AND p.void_business_date BETWEEN '${from}' AND '${to}'
      AND ((p.void_posting_batch_id IS NOT NULL AND vb.id IS NOT NULL) OR (p.posting_batch_id IS NULL AND p.void_posting_batch_id IS NULL AND p.grand_total_base=0))
  `)
  const netPurchases = toMicros(purGross) - toMicros(purVoid) - toMicros(purRet)
  return { events, grossTotal, retTotal, commercialNet, netRevTotal, cogsTotal, profitTotal, marginRatio, netPurchases }
}

function queryBalances(sql, co, asOf) {
  must(isoDate.test(asOf), 'safe balance date')
  const raw = sql(`
    SELECT m.account_type, m.currency_code, COALESCE(SUM(CASE WHEN b.id IS NOT NULL THEN l.debit_base - l.credit_base ELSE 0 END), 0)
    FROM money_accounts m
    LEFT JOIN posting_lines l ON l.company_id=m.company_id AND l.ledger_account_id=m.ledger_account_id
    LEFT JOIN posting_batches b ON b.id=l.posting_batch_id AND b.company_id=m.company_id AND b.posting_date <= '${asOf}'
    WHERE m.company_id=${co} AND m.account_type IN ('cash','bank')
    GROUP BY m.id, m.account_type, m.currency_code
    ORDER BY m.account_type, m.id
  `)
  return raw ? raw.split('\n').filter(Boolean).map(r => {
    const [type, currency, bal] = r.split('\t')
    return { type, currency, balance: toMicros(bal), display: fmtMoney(toMicros(bal)) }
  }) : []
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const strings = L[lang]
  const output = results.locales[lang]
  const { sql, companyId: co, qa } = session
  let targets = [], stage = 'setup'
  const step = (keys, label) => { targets = keys.split(' '); stage = label }
  const check = (ok, label, evidence = {}) => {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({ stage, check: label, ok: !!ok, ...evidence })
      if (!ok) row.status = 'FAIL'
    }
    must(ok, label)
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
      locale: lang === 'ar' ? 'ar-PS' : 'en-GB',
      timezoneId: 'Asia/Hebron',
      colorScheme: 'light',
      reducedMotion: 'reduce',
      serviceWorkers: 'block',
      acceptDownloads: true,
    }
  }

  const allowedMethods = new Set([
    '$commit', '$refresh', 'choosePeriod', 'applyPeriod', 'applyFilters', 'resetFilters', 'goToPage',
  ])
  const allowedUpdates = new Set([
    'from', 'to', 'editingDates', 'filters.preset', 'filters.from', 'filters.to',
    'filters.page', 'filters.currency_code', 'filters.grouping', 'filters.per_page',
  ])

  async function withContext(label, keys, fn, opts = {}) {
    step(keys, label)
    let blocked = 0
    let runtimeErrors = 0
    const textResponses = []
    let ctx, p
    try {
      session.verifyServer()
      ctx = await browser.newContext(makeContextOptions())
      let setup = true
      await ctx.route('**/*', async route => {
        const req = route.request()
        try {
          session.verifyServer()
          const u = new URL(req.url())
          must(local(u), 'non-loopback blocked')
          if (req.method() === 'GET') {
            if (req.isNavigationRequest()) {
              must(/^\/(login|dashboard|reports(?:\/[a-z][a-z0-9.-]*(?:\/csv)?)?|invoices\/[0-7][0-9A-HJKMNP-TV-Z]{25}|returns\/[0-7][0-9A-HJKMNP-TV-Z]{25})$/.test(u.pathname),
                'unexpected navigation path')
            } else {
              must(/^\/(build\/|fonts\/|images\/|favicon|livewire|dashboard|reports(?:\/[a-z][a-z0-9.-]*(?:\/csv)?)?|invoices\/[0-7][0-9A-HJKMNP-TV-Z]{25}|returns\/[0-7][0-9A-HJKMNP-TV-Z]{25})/.test(u.pathname),
                'unexpected asset/fetch path')
            }
            return await route.continue()
          }
          must(req.method() === 'POST', 'unexpected HTTP method')
          if (setup && ['/locale', '/login'].includes(u.pathname)) return await route.continue()
          must(wireUpdate.test(u.pathname), 'unexpected POST endpoint')
          const components = req.postDataJSON().components
          must(Array.isArray(components) && components.length === 1, 'single livewire component')
          const [{ snapshot, calls, updates }] = components
          const memo = JSON.parse(snapshot).memo
          must(memo.origin === origin && '/' + memo.path === here(p), 'matching component path')
          must(calls.every(c => allowedMethods.has(c.method)), 'disallowed livewire call')
          must(Object.entries(updates).every(([k,v]) => allowedUpdates.has(k) ||
            (k === 'filters' && v && typeof v==='object' && Object.keys(v).every(key=>allowedUpdates.has('filters.'+key)))),
            'disallowed livewire update')
          return await route.continue()
        } catch (err) {
          const detail={stage,wire: wireUpdate.test(new URL(req.url()).pathname)}
          if(detail.wire)try{
            detail.calls=req.postDataJSON().components.map(c=>[c.calls.map(a=>a.method),Object.keys(c.updates), Object.keys(c.updates.filters ?? {})])
          }catch{}
          ;(output.denied ||= []).push(detail)
          blocked++
          await route.abort().catch(() => {})
        }
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(12000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { runtimeErrors++ })
      if (opts.captureResponses) {
        p.on('response', r => {
          const u = new URL(r.url())
          if (local(u) && (r.request().resourceType() === 'document' || wireUpdate.test(u.pathname))) {
            textResponses.push(r.text().catch(() => ''))
          }
        })
      }
      await fn(p, () => { setup = false }, textResponses)
      session.verifyServer()
      must(!blocked && !runtimeErrors, 'zero blocked/runtime errors')
    } catch (err) {
      const line = Array.from((err.stack || '').matchAll(/insights\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 10)[0] || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({
          stage,
          line,
          reason: err.name === 'TimeoutError' ? 'timeout' : 'workflow stopped',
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
  const go = async (p, route, status = 200, expectedPath = null) => {
    const target = new URL(route, origin)
    must(local(target))
    const dest = expectedPath || target.pathname
    const res = await p.goto(target.href, { waitUntil: 'domcontentloaded' })
    check(res.status() === status && here(p) === dest, 'Expected destination and HTTP status', { http: res.status() })
    return res
  }
  const localized = async p => {
    const ok = await p.evaluate(([l, d]) =>
      document.documentElement.lang === l &&
      document.documentElement.dir === d &&
      getComputedStyle(document.documentElement).direction === d,
    [lang, lang === 'ar' ? 'rtl' : 'ltr'])
    check(ok, 'Page language and computed direction', { locale: lang })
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
      button.click(),
    ])
    check(response.status() === status && here(p) === dest, 'Native submit and destination', { http: response.status() })
  }
  const ensureLocale = async p => {
    if (await p.locator('html').getAttribute('lang') !== lang) {
      await postNative(p, `form[action$="/locale"]:has(input[value="${lang}"]) button[type="submit"]`, '/locale', here(p))
    }
    await localized(p)
  }
  const login = async (p, creds) => {
    await go(p, '/login')
    await ensureLocale(p)
    await ready(p)
    await p.locator('#email').fill(creds.email)
    await p.locator('#password').fill(creds.password)
    await postNative(p, 'form:has(#email) button[type="submit"]', '/login', '/dashboard')
    await ensureLocale(p)
    await ready(p)
  }
  const capture = async (p, name, viewports = sizes, locator = null) => {
    await localized(p)
    for (const size of viewports) {
      await p.setViewportSize(size)
      await ready(p)
      const region = locator ? locator(p) : p.locator('main#app-main')
      const text = await region.innerText()
      must(!pageLeakScan.test(text), 'sanitized capture text')
      must(!await region.locator('canvas,iframe,#account-options').count(), 'clean capture surface')
      const audit = await p.evaluate(auditFn)
      const file = name + '__' + lang + '__' + size.width + 'x' + size.height + '.png'
      await region.screenshot({ path: path.join(outDir, file), animations: 'disabled', caret: 'hide' })
      for (const k of targets) output[k].screenshots.push(file)
      output.frames[file] = {
        ...size,
        region: locator ? 'dialog' : 'main#app-main',
        overflow: audit.overflow,
        fieldCount: audit.fields.length,
        fieldProblems: audit.fields.filter(f => f.problems.length).length,
      }
    }
    await p.setViewportSize(desktop)
  }
  const fetchCsv = async (p, rawUrl, expectedStatus = 200) => {
    const u = new URL(rawUrl, origin)
    must(local(u) && /^\/reports\/[a-z][a-z0-9.-]*\/csv$/.test(u.pathname), 'valid csv export url')
    const res = await p.evaluate(async url => {
      const r = await fetch(url, { credentials: 'same-origin', redirect: 'manual' })
      const buf = new Uint8Array(await r.arrayBuffer())
      return {
        status: r.status,
        type: r.type,
        contentType: r.headers.get('content-type') || '',
        cacheControl: r.headers.get('cache-control') || '',
        nosniff: r.headers.get('x-content-type-options') || '',
        disposition: r.headers.get('content-disposition') || '',
        bom: buf.length >= 3 && buf[0] === 0xEF && buf[1] === 0xBB && buf[2] === 0xBF,
        text: new TextDecoder('utf-8').decode(buf.slice(buf.length >= 3 && buf[0] === 0xEF && buf[1] === 0xBB && buf[2] === 0xBF ? 3 : 0)),
      }
    }, u.href)
    check(res.status === expectedStatus && res.type === 'basic', 'CSV HTTP status', { http: res.status })
    if (expectedStatus === 200) {
      check(/text\/csv/i.test(res.contentType) && /utf-8/i.test(res.contentType), 'CSV content type')
      check(/private/i.test(res.cacheControl) && /no-store/i.test(res.cacheControl), 'CSV private no-store')
      check(res.nosniff.toLowerCase() === 'nosniff', 'CSV nosniff header')
      check(/attachment/i.test(res.disposition) && /\.csv"?/i.test(res.disposition), 'CSV attachment filename')
      check(res.bom === true, 'CSV UTF-8 BOM marker')
      const control = p.locator('[data-report-export]')
      must(await control.isVisible() && new URL(await control.getAttribute('href'),origin).href === u.href, 'visible current export control')
      const [download] = await Promise.all([p.waitForEvent('download'), control.click()])
      try {
        const contents = fs.readFileSync(await download.path(), 'utf8')
        check(download.url() === u.href && /\.csv$/i.test(download.suggestedFilename()) &&
          contents === '\uFEFF' + res.text, 'Click downloads exact CSV for the displayed filters')
      } finally {
        await download.delete()
      }
      const rows = parseCsv(res.text)
      must(rows.length >= 1, 'CSV header row present')
      return { ...res, header: rows[0], rows: rows.slice(1) }
    }
    return res
  }
  const applyReportFilters = async (p, { preset, from, to, currency } = {}) => {
    const details = p.locator('main details:has(#report-preset)')
    if (await details.getAttribute('open') === null) {
      await details.locator('summary').click()
    }
    if (preset && await p.locator('#report-preset').inputValue() !== preset) {
      await Promise.all([
        p.waitForResponse(r => wireUpdate.test(new URL(r.url()).pathname) && r.status() === 200),
        p.locator('#report-preset').selectOption(preset),
      ])
    }
    if (preset === 'custom') {
      await p.locator('#report-from').waitFor()
    }
    if (from !== undefined) await p.locator('#report-from').fill(from)
    if (to !== undefined) await p.locator('#report-to').fill(to)
    if (currency !== undefined) await p.locator('#report-currency_code').selectOption(currency)
    // Wait for Alpine's reactive DOM update, then require both parts of the dirty guard.
    if (preset || from !== undefined || to !== undefined || currency !== undefined) {
      const stale = p.locator('[data-report-export]')
      const prompt = p.getByText(strings.applyPrompt, { exact: true })
      await stale.waitFor({ state: 'hidden', timeout: 2000 }).catch(() => {})
      check(!await stale.isVisible() && await prompt.isVisible(), 'Pending filter change suppresses stale export and shows apply prompt', {
        pending: await prompt.isVisible(), exportVisible: await stale.isVisible(),
        currency: await p.locator('#report-currency_code').inputValue().catch(() => null)
      })
    }
    await Promise.all([
      p.waitForResponse(r => wireUpdate.test(new URL(r.url()).pathname) && r.status() === 200),
      details.locator('form button[type="submit"]').click(),
    ])
    await ready(p)
  }

  // Track owner completion so partial statuses only transition when both roles finish.
  let ownerOk = false

  // 1. Owner Dashboard, Date Picker, Report Hub & Reports Workflow
  await withContext('Owner insights workflow', 'J03 W024 W025 W026 W027 J29', async (p, finishSetup) => {
    await login(p, session.user)
    finishSetup()

    // --- J03 & W024: Dashboard (Owner) ---
    step('J03 W024', 'Owner dashboard month-to-date')
    const balances = queryBalances(sql, co, qa.today)
    const cash = balances.find(b => b.type === 'cash')
    const bank = balances.find(b => b.type === 'bank')
    check(!!cash && cash.balance < 0n && !!bank && bank.balance > 0n, 'Fixture provides negative cash and positive bank balances')

    const mtd = queryExpected(sql, co, qa.this_month_start, qa.today)
    const salesTile = p.locator('a.home-total-sales')
    const purTile = p.locator('a.home-total-purchases')
    const walletSection = p.locator('section[aria-labelledby="home-balances"]')
    await salesTile.waitFor()
    const salesText = await salesTile.innerText()
    const purText = await purTile.innerText()
    const walletText = await walletSection.innerText()
    check(salesText.includes(fmtMoney(mtd.commercialNet)) && salesText.includes('ILS'), 'Dashboard MTD sales matches DB net-after-returns')
    check(purText.includes(fmtMoney(mtd.netPurchases)) && purText.includes('ILS'), 'Dashboard MTD purchases matches DB net-after-returns')
    check(walletText.includes(cash.display) && walletText.includes(bank.display) && walletText.includes(qa.today),
      'Dashboard current balances show exact signed amounts and today as-of date')
    // Ensure period range and current balance heading remain distinct.
    check((await p.locator('#home-balances').innerText()).trim() === strings.scopeNow, 'Current balances heading is truthful')
    await capture(p, 'J03-dashboard-owner', [desktop, mobile, narrow])

    // Switch preset to last_month and verify current balances do NOT change.
    step('J03 W024', 'Dashboard last_month switch separates period from balances')
    const lastMonth = queryExpected(sql, co, qa.last_month_start, qa.last_month_end)
    check(lastMonth.commercialNet >= 279000000n, 'Last month includes prior-month synthetic sale')
    await Promise.all([
      p.waitForResponse(r => wireUpdate.test(new URL(r.url()).pathname) && r.status() === 200),
      p.locator('#home-preset').selectOption('last_month'),
    ])
    await ready(p)
    check((await salesTile.innerText()).includes(fmtMoney(lastMonth.commercialNet)), 'Last month sales matches DB net-after-returns')
    check((await purTile.innerText()).includes(fmtMoney(lastMonth.netPurchases)), 'Last month purchases matches DB net-after-returns')
    const walletAfterPreset = await walletSection.innerText()
    check(walletAfterPreset.includes(cash.display) && walletAfterPreset.includes(bank.display) && walletAfterPreset.includes(qa.today),
      'Current balances remain unchanged across period switch')
    await capture(p, 'J03-dashboard-lastmonth', [desktop, mobile])

    // Open custom date picker dialog and test invalid range then valid range.
    step('J03 W024', 'Dashboard date picker validation and custom apply')
    await p.locator('[aria-controls="home-dates"]').click()
    const dialog = p.locator('[role="dialog"][aria-labelledby="home-period-title"]')
    await dialog.waitFor({ state: 'visible' })
    await p.locator('#home-from').fill(qa.today)
    await p.locator('#home-to').fill(qa.last_month_date)
    await Promise.all([
      p.waitForResponse(r => wireUpdate.test(new URL(r.url()).pathname) && r.status() === 200),
      p.locator('#home-dates button[type="submit"]').click(),
    ])
    await p.locator('#home-dates-error').waitFor({ state: 'visible' })
    check(await p.locator('#home-to').getAttribute('aria-invalid') === 'true', 'Reversed range flagged aria-invalid')
    await capture(p, 'W024-dashboard-error', [desktop, mobile], page => page.locator('[role="dialog"][aria-labelledby="home-period-title"] > div'))

    await p.locator('#home-from').fill(qa.last_month_date)
    await p.locator('#home-to').fill(qa.last_month_date)
    await Promise.all([
      p.waitForResponse(r => wireUpdate.test(new URL(r.url()).pathname) && r.status() === 200),
      p.locator('#home-dates button[type="submit"]').click(),
    ])
    await dialog.waitFor({ state: 'hidden' })
    await ready(p)
    check((await p.locator('[aria-controls="home-dates"]').innerText()).includes(qa.last_month_date), 'Applied custom date visible')
    check((await salesTile.innerText()).includes('279.00'), 'Custom single-day sales shows 279.00 ILS')

    // --- W025: Report Hub ---
    step('W025', 'Report hub carries dates and truthful basis')
    const hubHref = await p.locator('a[data-home-reports]').getAttribute('href')
    must(hubHref && hubHref.includes('from=' + qa.last_month_date) && hubHref.includes('to=' + qa.last_month_date), 'hub href carries dates')
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/reports'), p.locator('a[data-home-reports]').click()])
    await ready(p)
    const mainText = await p.locator('main#app-main').innerText()
    check(mainText.includes(qa.last_month_date), 'Report hub displays carried period date')
    check(mainText.includes(strings.atPeriodEnd) && mainText.includes(strings.scopeNow), 'Report hub distinguishes cutoff and current basis')
    await capture(p, 'W025-hub-owner', [desktop, mobile, narrow])

    // Filter search, empty state, reset, group filter.
    step('W025', 'Report hub search, empty, group and reset')
    const filterRequests = []
    const onFilterRequest = req => { if (['xhr','fetch','document'].includes(req.resourceType())) filterRequests.push(new URL(req.url()).pathname) }
    p.on('request', onFilterRequest)
    const totalCount = await p.locator('#report-list li[data-report]').count()
    check(totalCount >= 20, 'Owner sees full report directory', { count: totalCount })
    await p.locator('#report-search').fill(strings.searchTerm)
    await p.waitForFunction(() => document.querySelectorAll('#report-list li[data-report]:not([hidden])').length > 0)
    const filteredCount = await p.locator('#report-list li[data-report]:not([hidden])').count()
    check(filteredCount > 0 && filteredCount < totalCount, 'Search narrows visible reports')
    await p.locator('#report-search').fill('zzznomatch999')
    await p.getByText(strings.noReportMatch).waitFor({ state: 'visible' })
    check(await p.locator('#report-list li[data-report]:not([hidden])').count() === 0, 'Impossible query shows empty state')
    await capture(p, 'W025-hub-empty', [desktop, mobile])
    await p.locator('button:has(svg), button').filter({ hasText: /إعادة الضبط|Reset/ }).first().click()
    await p.waitForFunction(n => document.querySelectorAll('#report-list li[data-report]:not([hidden])').length === n, totalCount)
    check(await p.evaluate(() => document.activeElement && document.activeElement.id === 'report-search'), 'Reset restores focus to search input')
    await p.locator('#report-group').selectOption('sales')
    const salesOnlyOk = await p.evaluate(() => [...document.querySelectorAll('#report-list li[data-report]:not([hidden])')].every(li => li.dataset.group === 'sales'))
    check(salesOnlyOk, 'Group select isolates sales reports')
    await p.locator('#report-group').selectOption('')

    await p.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
    p.off('request', onFilterRequest)
    check(!filterRequests.length && await p.locator('#report-list li[data-report]:not([hidden])').count() === totalCount &&
      !await p.locator('main [aria-busy=true]:visible').count(), 'Local filtering restores the complete list with no pending load or server trip')

    // Return position from report back to hub.
    const salesLink = p.locator('#return-report-sales\\.summary')
    const hubTop = await salesLink.evaluate(a => { a.scrollIntoView({block:'center',behavior:'instant'});return scrollY })
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/reports/sales.summary'), salesLink.click()])
    await ready(p)
    const backHref = await p.locator('a[data-report-directory]').getAttribute('href')
    check(!!backHref && backHref.includes('from=' + qa.last_month_date), 'Directory back link retains dates')
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/reports'), p.goBack()])
    await ready(p)
    await p.waitForFunction(() => document.activeElement?.id === 'return-report-sales.summary')
    check(await salesLink.isVisible() && await p.evaluate(n=>Math.abs(scrollY-n)<=1,hubTop),
      'Back restores exact report and directory scroll position', { hubTop, returned: await p.evaluate(()=>scrollY) })

    await p.setViewportSize(mobile)
    await ready(p)
    const lastReport=p.locator('#report-list li[data-report]:not([hidden]) a[data-restore-focus]').last()
    const distant=await lastReport.evaluate(a=>{
      a.scrollIntoView({block:'center',behavior:'instant'})
      return {id:a.id,top:scrollY,path:new URL(a.href).pathname}
    })
    check(distant.top > 0 && distant.id.startsWith('return-report-'), 'A later report requires actual scrolling on a phone')
    await Promise.all([p.waitForURL(u=>local(u)&&u.pathname===distant.path),lastReport.click()])
    await ready(p)
    await Promise.all([p.waitForURL(u=>local(u)&&u.pathname==='/reports'),p.goBack()])
    await ready(p)
    await p.waitForFunction(id=>document.activeElement?.id===id,distant.id)
    const restored=await p.evaluate(()=>scrollY)
    check(Math.abs(restored-distant.top)<=1,'Back restores a later tile and nonzero scroll on mobile',{top:distant.top,restored})
    await p.setViewportSize(desktop)
    await ready(p)

    // Invalid hub dates recovery (scope inside main#app-main; global-search has a hidden role="alert" in header).
    await go(p, '/reports?from=2026-12-30&to=2026-12-01')
    const hubAlert = p.locator('main#app-main [role="alert"]')
    await hubAlert.waitFor({ state: 'visible' })
    check((await hubAlert.innerText()).includes(strings.dateRangeError), 'Invalid hub dates show range validation alert')
    const recoveryLink = p.locator('main#app-main a', { hasText: strings.useDefaultDates })
    check(await recoveryLink.isVisible() && new URL(await recoveryLink.getAttribute('href'), origin).pathname === '/reports',
      'Invalid hub dates expose default-dates recovery link')

    // --- J29, W027, W026: sales.summary with returns, reversals, USD, drilldown, export ---
    step('J29 W027 W026', 'Sales summary with return, reversal, FX and CSV export')
    const rangeData = queryExpected(sql, co, qa.last_month_start, qa.today)
    await go(p, '/reports/sales.summary')
    await ready(p)
    await applyReportFilters(p, { preset: 'custom', from: qa.last_month_start, to: qa.today })
    await p.locator('[data-report-export]').waitFor({ state: 'visible' })

    const scopeText = await p.locator('[data-report-scope]').innerText()
    check(scopeText.includes(qa.last_month_start) && scopeText.includes(qa.today) && scopeText.includes('ILS'), 'Applied scope shows exact range and base currency')
    const summaryText = await p.locator('section[aria-labelledby="report-summary-heading"]').innerText()
    check(summaryText.includes(fmtMoney(rangeData.commercialNet)) && summaryText.includes(fmtMoney(rangeData.retTotal)),
      'Summary matches DB net-after-returns and returns total',
      { commercialNet: fmtMoney(rangeData.commercialNet), returns: fmtMoney(rangeData.retTotal) })

    const domRows = await p.locator('tbody tr[data-row-surface]').count()
    check(domRows === rangeData.events.length, 'Rendered row count matches DB event count', { domRows, dbRows: rangeData.events.length })
    const tableText = await p.locator('tbody').innerText()
    check(tableText.includes(qa.voided_sale.number) && tableText.includes('-110.00'), 'Reversed invoice displays negative -110.00 sign')
    check(tableText.includes(qa.base_return.number) && tableText.includes('-80.00'), 'Sales return displays negative -80.00 net revenue sign')
    check(tableText.includes(qa.usd_sale.number) && tableText.includes('USD') && tableText.includes('161.00'), 'USD invoice shows currency code and base amount')
    await capture(p, 'J29-sales-summary', [desktop, mobile])

    const visibleHeaders = await p.locator('thead th[scope="col"]').allInnerTexts()
    const expectedHeaders = visibleHeaders.map(h => h.trim()).filter(h => h !== strings.openSource)
    const exportHref = await p.locator('[data-report-export]').getAttribute('href')
    const csv = await fetchCsv(p, exportHref, 200)
    check(csv.rows.length === rangeData.events.length, 'CSV row count matches visible and DB event count')
    const normSet = arr => [...arr].map(s => s.trim() === strings.screenNetHeader ? strings.csvNetHeader : s.trim()).sort().join('|')
    check(csv.header.length === expectedHeaders.length && normSet(csv.header) === normSet(expectedHeaders),
      'CSV headers match visible permitted columns (normalizing net_revenue_row label alias)')
    must(csv.header.length === 8, 'sales.summary CSV has 8 columns')
    const csvEvents = csv.rows.map(r => ({
      num: r[0], date: r[1], eventType: r[2], currency: r[3],
      gross: toMicros(r[4]), ret: toMicros(r[5]), net: toMicros(r[6]), tax: toMicros(r[7]),
    }))
    // Formula safety check on text columns (0..3).
    const safeText = csv.rows.every(r => [0, 1, 2, 3].every(i => !/^[=+\-@]/.test(r[i])))
    check(safeText, 'CSV text cells are formula-safe')
    const keyOf = e => [e.num, e.date, e.eventType, e.currency, fmtDecimalFromMicros(e.gross), fmtDecimalFromMicros(e.ret), fmtDecimalFromMicros(e.net), fmtDecimalFromMicros(e.tax)].join('|')
    const csvSet = csvEvents.map(keyOf).sort().join('\n')
    const dbSet = rangeData.events.map(keyOf).sort().join('\n')
    check(csvSet === dbSet, 'Every CSV row matches DB exact amount, date, currency and sign')

    // Currency filter USD.
    step('J29 W027 W026', 'Currency filter isolates USD invoice and CSV')
    await applyReportFilters(p, { currency: 'USD' })
    check(await p.locator('tbody tr[data-row-surface]').count() === 1, 'USD filter shows single row')
    const usdRowText = await p.locator('tbody').innerText()
    check(usdRowText.includes(qa.usd_sale.number) && usdRowText.includes('USD') && usdRowText.includes('161.00'), 'USD row matches base equivalent')
    const usdCsv = await fetchCsv(p, await p.locator('[data-report-export]').getAttribute('href'), 200)
    const usdExpected = csv.rows.filter(r => r[0] === qa.usd_sale.number && r[3] === 'USD')
    const dbUsd = rangeData.events.filter(r => r.num === qa.usd_sale.number && r.currency === 'USD')
    // Validate all eight fields against the already independently reconciled full export.
    check(dbUsd.length === 1 && dbUsd[0].gross === 161000000n && usdExpected.length === 1
      && usdCsv.rows.length === 1 && JSON.stringify(usdCsv.rows) === JSON.stringify(usdExpected),
      'USD CSV matches the original invoice and DB amounts', {
        count: usdCsv.rows.length, columns: usdCsv.header.length,
        db: dbUsd.map(x => [x.currency, String(x.gross), String(x.net), String(x.tax)]),
        observed: usdCsv.rows.slice(0,5).map(r => r.slice(3,8).map(t => /^[0-9.,-]+$|^[A-Z]{3}$/.test(t) ? t : 'text')),
        currencyFilter: new URL(await p.locator('[data-report-export]').getAttribute('href'),origin).searchParams.get('filters[currency_code]')
      })
    await capture(p, 'J29-sales-usd', [desktop, mobile])

    // Drilldown to invoice, return, and voided invoice.
    step('J29 W027', 'Report drilldown opens source documents')
    await applyReportFilters(p, { currency: '' })
    const drill = async (pubId, pathPrefix, expectedText) => {
      const link = p.locator(`tbody a[href$="/${pathPrefix}/${pubId}"]`).first()
      await link.waitFor()
      await Promise.all([p.waitForURL(u => local(u) && u.pathname === `/${pathPrefix}/${pubId}`), link.click()])
      await ready(p)
      const txt = await p.locator('main#app-main').innerText()
      check(txt.includes(expectedText), `Drilldown ${pathPrefix} matches source document`)
      await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/reports/sales.summary'), p.goBack()])
      await ready(p)
    }
    await drill(qa.usd_sale.public_id, 'invoices', qa.usd_sale.number)
    await drill(qa.base_return.public_id, 'returns', qa.base_return.number)
    await drill(qa.voided_sale.public_id, 'invoices', strings.voided)

    // Empty report range and header-only CSV.
    step('W027 W026', 'Empty report state and invalid filter failure paths')
    await applyReportFilters(p, { preset: 'custom', from: '2020-01-01', to: '2020-01-02' })
    check(await p.getByText(strings.noRecords).isVisible(), 'Empty range shows no-records state')
    const emptyCsv = await fetchCsv(p, await p.locator('[data-report-export]').getAttribute('href'), 200)
    check(emptyCsv.rows.length === 0 && emptyCsv.header.length === 8, 'Empty range CSV returns header-only BOM file')

    // Invalid report date range & CSV 422 checks.
    await applyReportFilters(p, { preset: 'custom', from: '2026-12-30', to: '2026-12-01' })
    await p.locator('#report-date-error').waitFor({ state: 'visible' })
    check(!await p.locator('[data-report-export]').isVisible(), 'Invalid range hides export link')
    await fetchCsv(p, '/reports/sales.summary/csv?filters[preset]=custom&filters[from]=2026-12-30&filters[to]=2026-12-01', 422)
    await fetchCsv(p, '/reports/customers.statement/csv', 422)

    // Money balances report (negative cash + positive bank).
    step('J29 W027 W026', 'Money balances preserves sign and currency in UI and CSV')
    await go(p, '/reports/money.balances')
    await ready(p)
    const mbText = await p.locator('tbody').innerText()
    check(mbText.includes(cash.display) && mbText.includes(bank.display) && mbText.includes('ILS'), 'Money balances shows exact signed cash and bank')
    const mbCsv = await fetchCsv(p, await p.locator('[data-report-export]').getAttribute('href'), 200)
    check(mbCsv.rows.length === balances.length, 'Money balances CSV matches DB account count')
    const csvBal = mbCsv.rows.map(r => r.join('|')).join('\n')
    check(csvBal.includes(fmtDecimalFromMicros(cash.balance)) && csvBal.includes(fmtDecimalFromMicros(bank.balance)),
      'Money balances CSV preserves exact negative and positive values')
    await capture(p, 'J29-money-balances', [desktop, mobile])

    // Owner sales.by-product baseline (includes cost/profit/margin).
    step('J29 W027 W026', 'Owner sales.by-product exposes cost/profit/margin')
    await go(p, `/reports/sales.by-product?filters[preset]=custom&filters[from]=${qa.last_month_start}&filters[to]=${qa.today}`)
    await ready(p)
    const ownerProdText = await p.locator('main#app-main').innerText()
    check(ownerProdText.includes(fmtMoney(rangeData.netRevTotal)) &&
      ownerProdText.includes(fmtMoney(rangeData.cogsTotal)) &&
      ownerProdText.includes(fmtMoney(rangeData.profitTotal)),
    'Owner sales.by-product shows revenue, COGS and gross profit')
    const ownerProdCsv = await fetchCsv(p, await p.locator('[data-report-export]').getAttribute('href'), 200)
    check(ownerProdCsv.header.length === 8, 'Owner sales.by-product CSV includes cost/profit/margin columns')
    await capture(p, 'J29-by-product-owner', [desktop])

    ownerOk = true
  })

  // 2. Restricted Sales Clerk (permitted sales metrics only, zero cost/profit/purchase/money leaks)
  const expectedAll = queryExpected(sql, co, qa.last_month_start, qa.today)
  const forbiddenNumbers = [
    fmtMoney(expectedAll.cogsTotal),
    fmtDecimalFromMicros(expectedAll.cogsTotal),
    fmtMoney(expectedAll.profitTotal),
    fmtDecimalFromMicros(expectedAll.profitTotal),
    ...(expectedAll.marginRatio ? [expectedAll.marginRatio, fmtPercent2(expectedAll.marginRatio)] : []),
  ]
  const containsForbidden = text => forbiddenNumbers.some(n => text.includes(n))

  await withContext('Sales clerk restricted workflow', 'J03 W024 W025 W026 W027 J29', async (p, finishSetup, responses) => {
    await login(p, session.user.insights.clerk)
    finishSetup()

    step('J03 W024', 'Sales clerk dashboard hides purchases, balances and create actions')
    const mtd = queryExpected(sql, co, qa.this_month_start, qa.today)
    check((await p.locator('a.home-total-sales').innerText()).includes(fmtMoney(mtd.commercialNet)), 'Clerk sees permitted sales metric')
    check(await p.locator('a.home-total-purchases').count() === 0, 'Clerk does not see purchases metric')
    check(await p.locator('#home-balances').count() === 0, 'Clerk does not see money balances')
    check(await p.locator('.home-actions a').count() === 0, 'Clerk does not see invoice create buttons')
    await capture(p, 'J03-dashboard-clerk', [desktop, mobile])

    step('W025', 'Sales clerk report hub hides restricted families')
    await go(p, '/reports')
    await ready(p)
    check(await p.locator('#return-report-sales\\.summary').isVisible(), 'Clerk sees sales.summary')
    check(await p.locator('#return-report-sales\\.by-product').isVisible(), 'Clerk sees sales.by-product')
    for (const denied of ['purchases.summary', 'profit', 'money.balances', 'sales.gross-profit']) {
      check(await p.locator(`#return-report-${denied.replaceAll('.', '\\.')}`).count() === 0, `Clerk hub hides ${denied}`)
    }
    await capture(p, 'W025-hub-clerk', [desktop])

    step('J29 W027 W026', 'Sales clerk sales.by-product redacts cost/profit/margin in DOM, responses and CSV')
    await go(p, `/reports/sales.by-product?filters[preset]=custom&filters[from]=${qa.last_month_start}&filters[to]=${qa.today}`)
    await ready(p)
    const clerkProdText = await p.locator('main#app-main').innerText()
    check(clerkProdText.includes(fmtMoney(expectedAll.netRevTotal)), 'Clerk sees permitted sales revenue')
    check(!containsForbidden(clerkProdText), 'Clerk DOM contains no forbidden COGS, profit or margin values')
    check(!containsForbidden(await p.content()), 'Clerk markup contains no forbidden cost/profit/margin values')
    const resBodies = await Promise.all(responses)
    check(resBodies.every(b => !containsForbidden(b)), 'Clerk HTTP/Livewire responses contain no forbidden cost/profit/margin values')
    const clerkCsv = await fetchCsv(p, await p.locator('[data-report-export]').getAttribute('href'), 200)
    check(clerkCsv.header.length === 5, 'Clerk sales.by-product CSV omits 3 restricted columns')
    check(!containsForbidden(clerkCsv.text), 'Clerk CSV contains no forbidden cost/profit/margin values')
    await capture(p, 'J29-by-product-clerk', [desktop, mobile])

    step('W026 W027', 'Sales clerk denied restricted reports and exports')
    for (const denied of ['purchases.summary', 'profit', 'money.balances', 'sales.gross-profit']) {
      await go(p, `/reports/${denied}`, 403)
      await fetchCsv(p, `/reports/${denied}/csv`, 403)
    }
    await fetchCsv(p, '/reports/sales.by-product/csv?filters[sort]=profit_desc', 422)
  }, { captureResponses: true })

  // 3. No-Reports Member (full denial across dashboard, hub, report and CSV)
  await withContext('No-reports member denial', 'J03 W024 W025 W026', async (p, finishSetup) => {
    await login(p, session.user.insights.restricted)
    finishSetup()

    step('J03 W024', 'No-reports member sees restricted dashboard notice')
    const homeText = await p.locator('main#app-main').innerText()
    check(homeText.includes(strings.restrictedHome), 'Restricted dashboard notice displayed')
    check(await p.locator('#home-preset, .home-totals, #home-balances, [data-home-recent]').count() === 0, 'No metrics rendered for restricted user')
    await capture(p, 'J03-dashboard-restricted', [desktop, mobile])

    step('W025', 'No-reports member sees restricted report hub')
    await go(p, '/reports')
    await ready(p)
    const hubText = await p.locator('main#app-main').innerText()
    check(hubText.includes(strings.restrictedHub), 'Restricted hub notice displayed')
    check(await p.locator('#report-search, #report-group, #report-list').count() === 0, 'No report directory controls rendered')
    await capture(p, 'W025-hub-restricted', [desktop])

    step('W026', 'No-reports member denied report and CSV endpoints')
    await go(p, '/reports/sales.summary', 403)
    await fetchCsv(p, '/reports/sales.summary/csv', 403)

    if (ownerOk) {
      end('J03 J29 W024 W025 W026 W027', 'PASS',
        'Web only. Disposable ReleaseUi synthetic data with exact DB checks for owner, sales clerk, and no-reports member.')
    }
  })
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'insights-final', 'expected insights-final argument')
  const outDir = 'insights-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J03, J29, W024-W027 dashboard, report hub, reports and CSV export',
    desktop,
    mobile,
    narrow,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    authFixturesApplied: false,
    safety: 'Synthetic disposable ReleaseUi data only. Only sanitized assertions and main/dialog regions exported.',
    locales: {},
    executedWithoutErrors: false,
  }
  for (const lang of ['ar', 'en']) {
    const row = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', runs: [], frames: {} }
    for (const key of ids) row[key] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
  }
  const flush = () => {
    const payload = JSON.stringify(results, null, 2) + '\n'
    must(!secretScan.test(payload), 'results.json secret scan')
    fs.writeFileSync(path.join(outDir, 'results.json'), payload, { mode: 0o600 })
  }
  flush()

  let browser
  try {
    must(validCandidate !== null, 'valid 40-char CANDIDATE sha required')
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
      partial: allRows.filter(r => r.status === 'PARTIAL').length,
    }
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(l => l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    const line = Array.from((err.stack || '').matchAll(/insights\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 1)[0] || null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

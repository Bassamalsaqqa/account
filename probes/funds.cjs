'use strict'

// Independent scoped verification harness for:
// - J28 (Employee statement, authorized advance, salary allocation preview, exact due, denied views; W104-W110)
// - J26 (Cash/bank transfer, incoming & outgoing cheque forms, metadata, direction, reversal review; W089-W098)
// - J20 (Standalone reversal review dialog and cancellation without mutating posted history)
// Runs on a disposable loopback ReleaseUi session after synthetic-fixtures.patch + funds-fixtures.patch.
// Never point at a shared or hosted environment. Never executes reversals or external requests.
const fs = require('node:fs')
const path = require('node:path')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J28', 'J26', 'J20', 'W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const sha40 = /^[0-9a-f]{40}$/
const isoDate = /^\d{4}-\d\d-\d\d$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const nativePosts = new Set(['/login', '/logout', '/locale'])
const errHeading = {
  403: ['غير مسموح بالوصول', 'Access denied'],
  404: ['الصفحة غير موجودة', 'Page not found']
}
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = ok => { if (!ok) throw Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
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

const phaseMethods = {
  setup: new Set([]),
  j28_advance: new Set(['$set', '$commit', '$refresh', 'save', 'reviewAdvance']),
  j28_salary_preview: new Set(['$set', '$commit', '$refresh']),
  j28_salary_pay_view: new Set(['$set', '$commit', '$refresh']),
  j28_detail_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  j26_transfer: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_transfer_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  j26_check_incoming: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_check_outgoing: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_check_detail: new Set(['$set', '$commit', '$refresh']),
  j26_index: new Set(['$set', '$commit', '$refresh', 'setAttention', 'resetFilters']),
  j20_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  denied: new Set(['$set', '$commit', '$refresh'])
}

const localeSpecs = {
  ar: {
    ix: 0,
    dir: 'rtl',
    browserLocale: 'ar-PS',
    companyName: 'شركة الأفق للاختبار',
    closeLabel: 'إغلاق',
    cashLabel: 'الصندوق',
    bankIlsLabel: 'بنك الأفق التجاري',
    bankUsdLabel: 'بنك الأفق بالدولار',
    customerLabel: 'شركة التجارة الحديثة',
    vendorLabel: 'مورد التوريدات الشاملة',
    seededEmployeeName: 'خالد عبد الله',
    employeeKey: 'employee_ar',
    employeeCode: 'EMP-J28-AR',
    employeeName: 'سامي منصور',
    employeeDefaultSalary: '2500.00',
    employeeDefaultSalaryFormatted: '2,500.00',
    advanceAmount: '125.00',
    advanceNote: 'سلفة موظف اصطناعية J28 AR',
    advanceExcess: '200.00',
    advanceApplied: '50.00',
    bonus: '100.00',
    deduction: '25.00',
    expectedEarned: '2,575.00',
    expectedNetPayable: '2,525.00',
    transferAmount: '10.00',
    transferNote: 'تحويل نقدي إلى بنكي تجريبي J26 AR',
    checkInNumber: 'IJ-IN-AR',
    checkInAmount: '20.00',
    checkInBankName: 'بنك فلسطين التجريبي',
    checkInDrawer: 'ساحب تجريبي وارد AR',
    checkInNotes: 'شيك وارد اصطناعي J26 AR',
    checkOutNumber: 'IJ-OUT-AR',
    checkOutAmount: '15.00',
    checkOutBankName: 'بنك الأفق التجاري',
    checkOutDrawer: 'محرر تجريبي صادر AR',
    checkOutNotes: 'شيك صادر اصطناعي J26 AR',
    labels: {
      incomingParty: 'من الزبون',
      outgoingParty: 'إلى المورّد',
      incomingDate: 'تاريخ الاستلام',
      outgoingDate: 'تاريخ الإصدار',
      incomingFrom: 'من',
      outgoingTo: 'إلى',
      postedMoney: 'مسجل',
      postedExpense: 'مسجّل',
      sharedAmount: 'المبلغ المرسل والمستلم',
      differentAccounts: 'اختر حسابًا آخر لاستلام المبلغ.',
      advanceExcessMsg: 'أدخل مبلغًا لا يتجاوز المتبقي من السلفة.',
      resetIncoming: 'مُسحت مبالغ الفواتير عند تغيير العملة',
      resetOutgoing: 'أُلغي اختيار البنك ومُسحت مبالغ الفواتير عند تغيير العملة',
      reviewTitle: 'مراجعة العكس',
      reviewBlocked: 'العكس ممنوع بسبب شيك أو تخصيص مرتبط فعّال',
      effectCustomer: 'عكس كامل سند القبض',
      effectVendor: 'عكس كامل الدفعة',
      effectExpense: 'عكس المصروف',
      effectTransfer: 'يرجع مبلغ المصدر لحسابه',
      effectAdvance: 'عكس السلفة',
      effectSalaryPayment: 'عكس دفعة الراتب',
      confirmTransfer: 'تسجيل التحويل الآن؟',
      confirmIncoming: 'تسجيل الشيك كدفعة من الزبون؟',
      confirmOutgoing: 'تسجيل الشيك كدفعة للمورّد؟',
      returnConfirm: 'تسجيل الشيك كمرتجع وعكس العملية المرتبطة به؟',
      otherActions: 'إرجاع الشيك أو إلغاؤه',
      confirmReversalBtn: 'تأكيد العكس',
      customerReceipt: 'قبض من زبون',
      vendorPayment: 'دفع لمورّد'
    }
  },
  en: {
    ix: 1,
    dir: 'ltr',
    browserLocale: 'en-GB',
    companyName: 'Horizon Test Trading',
    closeLabel: 'Close',
    cashLabel: 'Cash',
    bankIlsLabel: 'Horizon Commercial Bank',
    bankUsdLabel: 'Horizon USD Bank',
    customerLabel: 'Modern Trade Customer',
    vendorLabel: 'Global Supplies Vendor',
    seededEmployeeName: 'خالد عبد الله',
    employeeKey: 'employee_en',
    employeeCode: 'EMP-J28-EN',
    employeeName: 'Nabil Haddad',
    employeeDefaultSalary: '2600.00',
    employeeDefaultSalaryFormatted: '2,600.00',
    advanceAmount: '140.00',
    advanceNote: 'Synthetic J28 EN employee advance',
    advanceExcess: '220.00',
    advanceApplied: '60.00',
    bonus: '100.00',
    deduction: '40.00',
    expectedEarned: '2,660.00',
    expectedNetPayable: '2,600.00',
    transferAmount: '12.00',
    transferNote: 'Synthetic J26 EN cash to bank transfer',
    checkInNumber: 'IJ-IN-EN',
    checkInAmount: '25.00',
    checkInBankName: 'Synthetic Bank of Palestine',
    checkInDrawer: 'Synthetic Incoming Drawer EN',
    checkInNotes: 'Synthetic J26 EN incoming check',
    checkOutNumber: 'IJ-OUT-EN',
    checkOutAmount: '18.00',
    checkOutBankName: 'Horizon Commercial Bank',
    checkOutDrawer: 'Synthetic Outgoing Drawer EN',
    checkOutNotes: 'Synthetic J26 EN outgoing check',
    labels: {
      incomingParty: 'From customer',
      outgoingParty: 'To supplier',
      incomingDate: 'Date received',
      outgoingDate: 'Date issued',
      incomingFrom: 'From',
      outgoingTo: 'To',
      postedMoney: 'Posted',
      postedExpense: 'Recorded',
      sharedAmount: 'Amount sent and received',
      differentAccounts: 'Choose a different receiving account.',
      advanceExcessMsg: 'Enter no more than the remaining advance.',
      resetIncoming: 'Changing currency cleared the invoice amounts.',
      resetOutgoing: 'Changing currency reset the bank and invoice amounts.',
      reviewTitle: 'Review reversal',
      reviewBlocked: 'This reversal is blocked by a check or an active dependent allocation',
      effectCustomer: 'Reverse the entire receipt',
      effectVendor: 'Reverse the entire payment',
      effectExpense: 'Reverse this expense',
      effectTransfer: 'Return the source amount to its account',
      effectAdvance: 'Reverse this advance',
      effectSalaryPayment: 'Reverse this salary payment',
      confirmTransfer: 'Record this transfer now?',
      confirmIncoming: 'Record this check as a customer payment?',
      confirmOutgoing: 'Record this check as a supplier payment?',
      returnConfirm: 'Mark this check as returned and reverse the linked transaction?',
      otherActions: 'Return or cancel check',
      confirmReversalBtn: 'Confirm reversal',
      customerReceipt: 'Customer receipt',
      vendorPayment: 'Supplier payment'
    }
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
  const fx = state.fixtures
  const companyId = Number(fx.company_id)
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email)
  must(Number.isInteger(companyId) && companyId > 0)
  for (const key of ['employee', 'transfer', 'expense', 'customer_payment', 'vendor_payment', 'sales_invoice', 'purchase', 'customer', 'vendor']) {
    must(fx[key] && ulid.test(fx[key].public_id))
  }
  must(Number.isInteger(Number(fx.payroll_salary_entry?.id)) && Number(fx.payroll_salary_entry.id) > 0)
  must(Number.isInteger(Number(fx.payroll_salary_payment?.id)) && Number(fx.payroll_salary_payment.id) > 0)

  const hasFundsFixtures = Boolean(fx.funds_qa && user.funds_qa)
  if (hasFundsFixtures) {
    for (const k of ['bank_ils', 'bank_usd', 'cash_ils', 'employee_ar', 'employee_en']) {
      must(fx.funds_qa[k] && ulid.test(fx.funds_qa[k].public_id) && Number(fx.funds_qa[k].id) > 0)
    }
    must(ulid.test(fx.funds_qa.other_company_public_id))
    for (const role of ['restricted', 'advance_only', 'check_incoming_only', 'foreign_owner']) {
      const a = user.funds_qa[role]
      must(a && typeof a.email === 'string' && a.email.endsWith('@example.test') &&
        typeof a.secret === 'string' && a.secret.length >= 16)
    }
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
    const tables = [
      'employee_advances', 'salary_entries', 'salary_payments',
      'money_transfers', 'checks', 'check_events',
      'customer_payments', 'vendor_payments', 'expenses',
      'posting_batches', 'posting_lines'
    ]
    const parts = tables.map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${companyId})`)
    const row = sql('SELECT ' + parts.join(',')).split('\t')
    must(row.length === tables.length && row.every(n => /^\d+$/.test(n)))
    return Object.fromEntries(tables.map((t, i) => [t, Number(row[i])]))
  }

  const advanceRecordByNote = note => {
    const raw = sql(
      `SELECT JSON_OBJECT('id',a.id,'public_id',a.public_id,'advance_number',a.advance_number,` +
      `'employee_id',a.employee_id,'currency_code',a.currency_code,'amount',CAST(a.amount AS CHAR),` +
      `'base_amount',CAST(a.base_amount AS CHAR),'payment_method',a.payment_method,'status',a.status,` +
      `'money_account_id',a.money_account_id,'notes',a.notes,'check_id',a.check_id,` +
      `'batch_lines',(SELECT COUNT(*) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id),` +
      `'batch_debit',CAST((SELECT SUM(l.debit_base) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id) AS CHAR),` +
      `'batch_credit',CAST((SELECT SUM(l.credit_base) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id) AS CHAR)` +
      `) FROM employee_advances a WHERE a.company_id=${companyId} AND a.notes=${sqlStr(note)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const transferRecord = publicId => {
    must(ulid.test(publicId))
    const raw = sql(
      `SELECT JSON_OBJECT('id',t.id,'public_id',t.public_id,'transfer_number',t.transfer_number,` +
      `'from_money_account_id',t.from_money_account_id,'to_money_account_id',t.to_money_account_id,` +
      `'from_currency_code',t.from_currency_code,'to_currency_code',t.to_currency_code,` +
      `'from_amount',CAST(t.from_amount AS CHAR),'to_amount',CAST(t.to_amount AS CHAR),` +
      `'is_reversed',t.is_reversed,'notes',t.notes,` +
      `'batch_lines',(SELECT COUNT(*) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id),` +
      `'batch_debit',CAST((SELECT SUM(l.debit_base) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id) AS CHAR),` +
      `'batch_credit',CAST((SELECT SUM(l.credit_base) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id) AS CHAR)` +
      `) FROM money_transfers t WHERE t.company_id=${companyId} AND t.public_id=${sqlStr(publicId)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const checkRecord = publicId => {
    must(ulid.test(publicId))
    const raw = sql(
      `SELECT JSON_OBJECT('id',c.id,'public_id',c.public_id,'direction',c.direction,'check_number',c.check_number,` +
      `'status',c.status,'currency_code',c.currency_code,'amount',CAST(c.amount AS CHAR),` +
      `'bank_name',c.bank_name,'drawer',c.drawer,'notes',c.notes,` +
      `'drawn_money_account_id',c.drawn_money_account_id,` +
      `'received_issued_date',DATE_FORMAT(c.received_issued_date,'%Y-%m-%d'),` +
      `'due_date',DATE_FORMAT(c.due_date,'%Y-%m-%d'),` +
      `'customer_payment_id',(SELECT id FROM customer_payments cp WHERE cp.company_id=c.company_id AND cp.check_id=c.id),` +
      `'customer_payment_public_id',(SELECT public_id FROM customer_payments cp WHERE cp.company_id=c.company_id AND cp.check_id=c.id),` +
      `'vendor_payment_id',(SELECT id FROM vendor_payments vp WHERE vp.company_id=c.company_id AND vp.check_id=c.id),` +
      `'vendor_payment_public_id',(SELECT public_id FROM vendor_payments vp WHERE vp.company_id=c.company_id AND vp.check_id=c.id),` +
      `'event_count',(SELECT COUNT(*) FROM check_events e WHERE e.company_id=c.company_id AND e.check_id=c.id)` +
      `) FROM checks c WHERE c.company_id=${companyId} AND c.public_id=${sqlStr(publicId)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const accountIdByTypeCurrency = (type, currency) => {
    const raw = sql(
      `SELECT id FROM money_accounts WHERE company_id=${companyId} AND account_type=${sqlStr(type)} AND currency_code=${sqlStr(currency)} AND is_active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1`
    )
    must(/^[1-9]\d*$/.test(raw))
    return raw
  }

  const partyId = (table, publicId) => {
    must(['customers', 'vendors'].includes(table) && ulid.test(publicId))
    const raw = sql(`SELECT id FROM ${table} WHERE company_id=${companyId} AND public_id=${sqlStr(publicId)}`)
    must(/^[1-9]\d*$/.test(raw))
    return raw
  }

  const recordStatus = (table, idOrPublicId, byPublicId = false) => {
    const allowed = new Set(['customer_payments', 'vendor_payments', 'expenses', 'money_transfers', 'employee_advances', 'salary_entries', 'salary_payments', 'checks'])
    must(allowed.has(table))
    const where = byPublicId ? (must(ulid.test(idOrPublicId)), `public_id=${sqlStr(idOrPublicId)}`) : (must(/^[1-9]\d*$/.test(String(idOrPublicId))), `id=${Number(idOrPublicId)}`)
    const col = ['customer_payments', 'vendor_payments', 'money_transfers'].includes(table) ? 'is_reversed' : 'status'
    return sql(`SELECT ${col} FROM ${table} WHERE company_id=${companyId} AND ${where}`)
  }

  return {
    verifyServer, user, fx, companyId, hasFundsFixtures,
    sql, counts, advanceRecordByNote, transferRecord, checkRecord,
    accountIdByTypeCurrency, partyId, recordStatus
  }
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const spec = localeSpecs[lang]
  const output = results.locales[lang]
  const L = spec.labels
  let targets = ['J28']
  let stage = 'init'
  let createdAdvance = null
  let createdTransferPublicId = null
  let createdCheckIn = null
  let createdCheckOut = null
  const created = { advance: null, transfer: null, checkIn: null, checkOut: null }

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
      if (reason && !row.exceptions.includes(reason)) row.exceptions.push(reason)
    }
  }

  const contextOptions = () => ({
    viewport: desktop,
    deviceScaleFactor: 1,
    locale: spec.browserLocale,
    timezoneId: 'Asia/Hebron',
    colorScheme: 'light',
    reducedMotion: 'reduce',
    serviceWorkers: 'block',
    acceptDownloads: false
  })

  async function withContext(label, keys, fn) {
    step(keys, label)
    const gate = { phase: 'setup', blocked: 0, runtimeErrors: 0, allowSingleSave: false, savedPhases: new Set() }
    let ctx
    let p
    const allowRequest = req => {
      const u = new URL(req.url())
      const verb = req.method()
      if (!local(u)) return false
      if (verb === 'GET' || verb === 'HEAD') return true
      if (verb !== 'POST') return false
      if (nativePosts.has(u.pathname)) return gate.phase === 'setup'
      if (!wireUpdate.test(u.pathname)) return false
      const allowed = phaseMethods[gate.phase]
      if (!allowed) return false
      let body
      try { body = req.postDataJSON() } catch { return false }
      const calls = (body?.components || []).flatMap(c => c.calls || [])
      if (!calls.every(c => allowed.has(c.method))) return false
      if (calls.some(c => c.method === 'save')) {
        if (!gate.allowSingleSave || gate.savedPhases.has(gate.phase)) return false
        gate.savedPhases.add(gate.phase)
        gate.allowSingleSave = false
      }
      return true
    }
    try {
      session.verifyServer()
      ctx = await browser.newContext(contextOptions())
      await ctx.route('**/*', async route => {
        let ok = false
        try { ok = allowRequest(route.request()) } catch {}
        if (!ok) gate.blocked++
        await (ok ? route.continue() : route.abort()).catch(() => {})
      })
      await ctx.routeWebSocket('**/*', socket => { gate.blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(15000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { gate.runtimeErrors++ })
      await fn(p, gate)
    } catch (err) {
      const line = Array.from((err.stack || '').matchAll(/funds\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 320)[0] || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({
          stage,
          line,
          reason: /strict mode violation/i.test(err.message) ? 'ambiguous locator' : err.name === 'TimeoutError' ? 'timeout' : err.name === 'AssertionError' ? 'mismatch' : 'workflow stopped'
        })
      }
      console.log(`WARNING ${lang} ${stage.replace(/\s+/g, '_')} line=${line ?? 0}`)
    } finally {
      if (ctx) await ctx.close().catch(() => {})
      output.runs.push({ name: label, blocked: gate.blocked, runtimeErrors: gate.runtimeErrors })
      flush()
    }
  }

  const here = p => {
    const u = new URL(p.url())
    must(local(u))
    return u.pathname
  }
  const go = async (p, route, status = 200, dest = route.split('?')[0]) => {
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
  const waitWire = async (p, trigger, method = null) => {
    const [res] = await Promise.all([
      p.waitForResponse(r => {
        if (r.request().method() !== 'POST' || !wireUpdate.test(new URL(r.url()).pathname)) return false
        if (!method) return true
        try {
          const calls = (r.request().postDataJSON()?.components || []).flatMap(c => c.calls || [])
          return calls.some(c => c.method === method)
        } catch { return false }
      }),
      trigger()
    ])
    check(res.status() === 200, 'Livewire update succeeded', { http: res.status() })
    await ready(p)
    return res
  }
  const waitPaymentFormReady = async p => {
    await ready(p)
    await p.waitForFunction(() => {
      const form = document.querySelector('form[data-entry-start]')
      if (!form) return false
      const outer = form.querySelector(':scope > fieldset')
      const submit = form.querySelector('button[type="submit"]')
      return (!outer || !outer.disabled) && submit && !submit.disabled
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
  const login = async (p, gate, email = session.user.email, secret = session.user.password, dest = '/dashboard') => {
    gate.phase = 'setup'
    await go(p, '/login')
    await ensureLocale(p)
    await ready(p)
    await p.locator('#email').fill(email)
    await p.locator('#password').fill(secret)
    await postNative(p, 'form:has(#email) button[type="submit"]', '/login', dest)
    await localized(p)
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
      'Localized safe error shell without leaked data',
      { http: status }
    )
  }
  const capture = async (p, name, viewports = sizes) => {
    await localized(p)
    for (const size of viewports) {
      await p.setViewportSize(size)
      await p.evaluate(async () => {
        await document.fonts.ready
        await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
      })
      const safety = await p.evaluate(leakSource => {
        const leakRe = new RegExp(leakSource, 'i')
        const main = document.querySelector('main#app-main')
        const text = main ? main.innerText : ''
        return {
          safeText: main && !leakRe.test(text),
          noForbiddenNode: !document.querySelector('main#app-main :is(canvas,iframe,#account-options)') &&
            !document.querySelector('#account-options')?.getClientRects().length
        }
      }, pageLeakScan.source)
      check(safety.safeText && safety.noForbiddenNode, 'Screenshot DOM passed safety filter', { scene: name, width: size.width })
      const metrics = await p.evaluate(auditFn)
      const controlMeasurements = await p.evaluate(() => [...document.querySelectorAll('main details > summary, main .data-table a[data-row-link].touch-action')]
        .filter(el => el.getClientRects().length)
        .map(el => ({kind:el.tagName, height:el.getBoundingClientRect().height, width:el.getBoundingClientRect().width})))
      for (const box of controlMeasurements) {
        if (box.kind === 'A' || name.match(/check.*detail/)) {
          check(box.height >= (size.width < 1024 ? 44 : 36), 'Measured action meets the minimum height', {name,width:size.width,box})
        }
      }
      if (name.includes('salary-blocked')) {
        const labels=await p.locator('.dialog-shell[role=dialog]:visible dl dd').allTextContents()
        check(labels.filter(s => /SAL-\d+-\d+/.test(s)).length===1, 'Salary number appears only once in the blocked review')
        check(labels.some(s => /ADV-\d+-\d+/.test(s)) && labels.some(s => /SLP-\d+-\d+/.test(s)), 'Salary review retained the separate advance and payment')
      }
      const minActionHeight = await p.evaluate(() => {
        const nodes = [...document.querySelectorAll('form[data-entry-form] button[type="submit"], main a.touch-action, main button.min-h-11, [role="dialog"] button')]
          .filter(e => e.getClientRects().length)
        return nodes.length ? Math.min(...nodes.map(e => Math.floor(e.getBoundingClientRect().height))) : 999
      })
      const fieldProblems = metrics.fields.filter(f => f.problems.length).length
      const file = `${name}__${lang}__${size.width}x${size.height}.png`
      const modal = name.startsWith('j20-')
      await (modal ? p : p.locator('main#app-main')).screenshot({
        path: path.join(outDir, file),
        animations: 'disabled',
        caret: 'hide'
      })
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = {
        region: modal ? 'viewport' : 'main#app-main',
        width: size.width,
        height: size.height,
        overflow: metrics.overflow,
        fieldCount: metrics.fields.length,
        fieldProblems,
        controlMeasurements, minActionHeight: minActionHeight === 999 ? null : minActionHeight,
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
      console.log(`GEOMETRY ${file} overflow=${metrics.overflow} fieldProblems=${fieldProblems} minAction=${minActionHeight === 999 ? 'na' : minActionHeight}`)
    }
    await p.setViewportSize(desktop)
  }

  const expectConfirm = async (p, actionFn, accept, expectedFragment, onDialogAfter = null) => {
    let seen = null
    p.once('dialog', async d => {
      seen = { type: d.type(), message: d.message() }
      if (accept) await d.accept()
      else await d.dismiss()
      if (onDialogAfter) onDialogAfter()
    })
    await actionFn()
    await p.waitForFunction(() => true)
    check(seen && seen.type === 'confirm' && seen.message.includes(expectedFragment), 'Expected localized confirm prompt', { accepted: accept })
  }

  const openAndCancelReversal = async (p, triggerSelector, expectedTokens, screenshotName = null, expectBlocked = false, table = null, recordId = null, byPublicId = false) => {
    const statusBefore = table ? session.recordStatus(table, recordId, byPublicId) : null
    const countsBefore = session.counts()
    await waitWire(p, () => p.locator(triggerSelector).click(), 'openReversalReview')
    const dialog = p.locator('.dialog-shell[role="dialog"][aria-modal="true"]:visible')
    await dialog.waitFor()
    check(await p.locator('[role=dialog][aria-modal=true]:visible').count() === 1, 'Only one active modal is visible')
    const dlgText = await dialog.innerText()
    check(dlgText.includes(L.reviewTitle), 'Standalone reversal review dialog opened')
    // Compare the original and its inverse directly to the scoped synthetic row, including currencies.
    const paired = await dialog.locator('dl').first().evaluate(dl => Object.fromEntries(
      [...dl.querySelectorAll('dt')].map(dt => [dt.innerText.trim(),dt.nextElementSibling.innerText.trim()])
    ))
    const labels = lang === 'ar'
      ? ['المبلغ الأصلي','يزيد رصيد الحساب بمقدار','ينقص رصيد الحساب بمقدار','صافي الراتب الأصلي','ينقص الراتب المستحق بمقدار','المبلغ المُرسل أصلاً','يرجع إلى المصدر','المبلغ المُستلم أصلاً','يُسحب من الوجهة']
      : ['Original amount','Account increases by','Account decreases by','Original net salary','Salary due decreases by','Originally sent','Returned to source','Originally received','Removed from destination']
    const movements = table === 'money_transfers'
      ? [['from_amount','from_currency_code',5,6],['to_amount','to_currency_code',7,8]]
      : table === 'salary_entries' ? [['net_payable','currency_code',3,4]]
      : [['amount','currency_code',0,table === 'customer_payments' ? 2 : 1]]
    for (const [amount,currency,original,effect] of movements) {
      const by = byPublicId ? 'public_id' : 'id'
      const economic = session.sql(`SELECT CONCAT(FORMAT(${amount},2,'en_US'),' ',${currency}) FROM ${table} WHERE company_id=${session.companyId} AND ${by}=${sqlStr(recordId)}`)
      check(paired[labels[original]] === economic, 'Original movement agrees with stored amount and currency', {table,amount})
      check(expectBlocked ? !(labels[effect] in paired) : paired[labels[effect]] === economic,
        'Inverse shows the appropriate direction and currency only for available actions', {table,amount,expectBlocked})
    }
    for (const token of expectedTokens) {
      check(dlgText.includes(token), 'Reversal review displays expected detail', { hasToken: true })
    }
    if (expectBlocked) {
      check(
        dlgText.includes(L.reviewBlocked) &&
        await dialog.locator('button[type="submit"]').count() === 0,
        'Blocked reversal shows alert and hides confirm button'
      )
    } else {
      check(
        await dialog.locator('#review-reason').isVisible() &&
        await dialog.locator('button.bg-danger[type="submit"]').isVisible() &&
        await dialog.locator('button[type="submit"]').innerText().then(t => t.includes(L.confirmReversalBtn)),
        'Allowed reversal shows consequence, reason input and confirm button'
      )
    }
    const dismiss = dialog.getByRole('button', {name: expectBlocked ? spec.closeLabel : (lang === 'ar' ? 'إلغاء' : 'Cancel'), exact:true}).and(dialog.locator('button:not([aria-label])'))
    if (screenshotName?.startsWith('j20-')) {
      check(!/(?:Record #|السجل #|\bposted\b|Invoice ID|رقم الفاتورة الداخلي)/.test(dlgText),'Reversal presentation uses customer document numbers and localized status')
      check(await dismiss.count() === 1 && await dismiss.isVisible(), 'Review has an inline close or cancel matching its state')
    }
    if (screenshotName) await capture(p, screenshotName, sizes)
    await waitWire(p, () => screenshotName !== 'j20-expense-review' ? dismiss.click() : dialog.locator(`button[aria-label="${spec.closeLabel}"]`).click(), 'closeReversalReview')
    await dialog.waitFor({state:'hidden'})
    check(await dialog.count() === 0, 'Reversal review dialog closed cleanly')
    check(JSON.stringify(session.counts()) === JSON.stringify(countsBefore), 'Cancelling reversal review made zero DB writes')
    if (table) {
      check(session.recordStatus(table, recordId, byPublicId) === statusBefore, 'Posted record status unchanged after cancellation')
    }
  }

  const employeeMeta = session.hasFundsFixtures ? session.fx.funds_qa[spec.employeeKey] : session.fx.employee
  const cashIlsId = session.accountIdByTypeCurrency('cash', 'ILS')
  const bankIlsId = session.accountIdByTypeCurrency('bank', 'ILS')
  const bankUsdId = session.hasFundsFixtures ? String(session.fx.funds_qa.bank_usd.id) : null
  const customerId = session.partyId('customers', session.fx.customer.public_id)
  const vendorId = session.partyId('vendors', session.fx.vendor.public_id)

  // 1. Guest gates across J28 & J26 routes
  await withContext('Guest authorization gates for payroll, transfers and checks', 'W093 W094 W096 W097 W104 W107 W108 W109 W110', async p => {
    for (const [key, route] of [
      ['W093', '/money/transfers'],
      ['W094', '/money/transfers/create'],
      ['W096', '/money/checks'],
      ['W097', '/money/checks/create/incoming'],
      ['W097', '/money/checks/create/outgoing'],
      ['W104', '/employees'],
      ['W107', '/employees/' + employeeMeta.public_id],
      ['W108', '/payroll/advances/create'],
      ['W109', '/payroll/salary-entries/create'],
      ['W110', '/payroll/salary-payments/create']
    ]) {
      step(key, 'Guest redirected to login')
      await go(p, route, 200, '/login')
      check(await p.locator('#email').isVisible(), 'Guest lands on sign-in without financial data')
    }
  })

  // 2. Owner J28: advance creation, salary allocation preview (exact due + currency isolation), statement & J20 reversal reviews
  await withContext('Owner J28 payroll advance, salary preview and statement', 'J28 J20 W104 W107 W108 W109 W110', async (p, gate) => {
    await login(p, gate)
    check(await p.locator('.app-company').first().getAttribute('title') === spec.companyName, 'Active company matches fixture')

    step('W104', 'Employees directory shows active synthetic employee')
    await go(p, '/employees')
    await ready(p)
    const dirLink = p.locator(`a#employee-${employeeMeta.public_id}`)
    check(await dirLink.count() === 1, 'Employee row present in directory')
    if (session.hasFundsFixtures) {
      check((await p.locator('table').innerText()).includes(spec.employeeDefaultSalaryFormatted), 'Owner sees salary column')
    }

    // J28: Record authorized cash advance on dedicated locale employee
    step('J28 W108', 'Authorized employee advance form and currency guard')
    gate.phase = 'j28_advance'
    const beforeAdv = session.counts()
    await go(p, '/payroll/advances/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-employee').inputValue() === String(employeeMeta.id), 'Employee preselected via query')
    await capture(p, 'j28-advance-form')

    // Currency switch ILS -> USD reveals exchange rate, then back to ILS restores rate=1
    await waitWire(p, () => p.locator('#employee-advance-currency').selectOption('USD'))
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-exchange-rate').isVisible(), 'Foreign currency reveals exchange rate field')
    await waitWire(p, () => p.locator('#employee-advance-currency').selectOption('ILS'))
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-exchange-rate').count() === 0, 'Base currency hides exchange rate field')

    await p.locator('#employee-advance-amount').fill(spec.advanceAmount)
    await p.locator('#employee-advance-account').selectOption(cashIlsId)
    await p.locator('#employee-advance-notes').fill(spec.advanceNote)

    gate.allowSingleSave = true
    const advNav = p.waitForURL(u => u.pathname === '/employees/' + employeeMeta.public_id, { timeout: 20000 })
    await waitWire(p, () => p.locator('form[data-entry-start="amount"] button[type="submit"]').click(), 'save')
    await advNav
    await ready(p)

    const afterAdv = session.counts()
    createdAdvance = session.advanceRecordByNote(spec.advanceNote)
    created.advance = createdAdvance
    check(
      afterAdv.employee_advances === beforeAdv.employee_advances + 1 &&
      afterAdv.posting_batches === beforeAdv.posting_batches + 1 &&
      afterAdv.posting_lines === beforeAdv.posting_lines + 2 &&
      createdAdvance.status === 'posted' &&
      createdAdvance.payment_method === 'cash' &&
      createdAdvance.currency_code === 'ILS' &&
      exact(createdAdvance.amount) === exact(spec.advanceAmount) &&
      exact(createdAdvance.batch_debit) === exact(spec.advanceAmount) &&
      exact(createdAdvance.batch_credit) === exact(spec.advanceAmount),
      'Single balanced employee advance posted'
    )
    console.log(`POSTED ${lang} advance=${createdAdvance.advance_number} amount=${spec.advanceAmount} balanced=true`)

    // J28: Salary entry preview — excess advance rejected, exact net payable preview, currency switch clears advance
    step('J28 W109', 'Salary allocation preview and exact due calculation')
    gate.phase = 'j28_salary_preview'
    const beforePreview = session.counts()
    await go(p, '/payroll/salary-entries/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    const allocInput = p.locator(`#salary-entry-advance-${createdAdvance.id}`)
    await allocInput.waitFor()
    const summaryText = async () => clean(await p.locator('dl[role="status"]').innerText())

    await waitWire(p, () => p.locator('#salary-entry-bonus').fill(spec.bonus))
    await waitWire(p, () => p.locator('#salary-entry-deduction').fill(spec.deduction))
    if (session.hasFundsFixtures) {
      check(exact(await p.locator('#salary-entry-base-salary').inputValue()) === exact(spec.employeeDefaultSalary), 'Default salary prefilled for owner')
    } else {
      await waitWire(p, () => p.locator('#salary-entry-base-salary').fill(spec.employeeDefaultSalary))
    }

    // Excess advance allocation must warn and prevent valid preview total
    await waitWire(p, () => allocInput.fill(spec.advanceExcess))
    await p.locator(`#salary-entry-advance-${createdAdvance.id}-error[role="alert"]`).waitFor()
    check((await p.locator(`#salary-entry-advance-${createdAdvance.id}-error`).innerText()).includes(L.advanceExcessMsg), 'Excess advance allocation rejected in preview')

    // Valid partial advance allocation -> exact earned / applied / net payable
    await waitWire(p, () => allocInput.fill(spec.advanceApplied))
    await p.waitForFunction(expected => document.querySelector('dl[role="status"]')?.innerText?.includes(expected), spec.expectedNetPayable)
    const previewNow = await summaryText()
    check(
      previewNow.includes(spec.expectedEarned) &&
      previewNow.includes(spec.advanceApplied) &&
      previewNow.includes(spec.expectedNetPayable) &&
      previewNow.includes('ILS'),
      'Salary allocation preview shows exact earned, advance applied and net payable'
    )
    await capture(p, 'j28-salary-preview')

    // Currency switch to USD isolates ILS advances
    await waitWire(p, () => p.locator('#salary-entry-currency').selectOption('USD'))
    await waitPaymentFormReady(p)
    check(await allocInput.count() === 0, 'Switching salary currency to USD hides ILS advance allocation')

    // Verify zero DB side effects from preview-only salary entry
    check(JSON.stringify(session.counts()) === JSON.stringify(beforePreview), 'Salary allocation preview caused zero DB writes')
    console.log(`REVIEW ${lang} salary_preview earned=${spec.expectedEarned} applied=${spec.advanceApplied} net=${spec.expectedNetPayable}`)

    // J28: Salary payment page opens cleanly for owner (W110)
    step('W110', 'Salary payment form accessible to authorized owner')
    gate.phase = 'j28_salary_pay_view'
    await go(p, '/payroll/salary-payments/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    check(await p.locator('#salary-payment-employee').inputValue() === String(employeeMeta.id), 'Salary payment form preselects employee')

    // J28 + J20: Employee detail statement, advances tab, and advance reversal review cancelled
    step('J28 J20 W107', 'Employee detail tabs, statement and advance reversal review')
    gate.phase = 'j28_detail_review'
    await go(p, '/employees/' + employeeMeta.public_id + '?tab=statement')
    await ready(p)
    check((await p.locator('#panel-employee').innerText()).includes(createdAdvance.advance_number), 'Statement lists posted advance')
    await capture(p, 'j28-employee-statement')

    await waitWire(p, () => p.locator('#tab-employee-advances').click())
    await p.locator(`#review-advance-${createdAdvance.id}`).waitFor()
    await openAndCancelReversal(
      p,
      `#review-advance-${createdAdvance.id}`,
      [L.effectAdvance, createdAdvance.advance_number, spec.advanceAmount, spec.employeeName],
      'j20-advance-review',
      false,
      'employee_advances',
      createdAdvance.id
    )

    // J20: Seeded EMP-001 blocked salary entry reversal & allowed salary payment reversal review + cancel
    step('J20 W107', 'Seeded employee blocked salary entry and payment reversal review')
    await go(p, '/employees/' + session.fx.employee.public_id + '?tab=salaries')
    await ready(p)
    const seededEntryId = Number(session.fx.payroll_salary_entry.id)
    const seededPayId = Number(session.fx.payroll_salary_payment.id)
    await openAndCancelReversal(
      p,
      `#review-salary-${seededEntryId}`,
      [session.fx.payroll_salary_entry.salary_number, '2,700.00'],
      'j20-salary-blocked',
      true,
      'salary_entries',
      seededEntryId
    )
    await waitWire(p, () => p.locator('#tab-employee-statement').click())
    await p.locator(`#review-payment-${seededPayId}`).waitFor()
    await openAndCancelReversal(
      p,
      `#review-payment-${seededPayId}`,
      [L.effectSalaryPayment, session.fx.payroll_salary_payment.payment_number, '2,700.00'],
      'j20-salary-payment-review',
      false,
      'salary_payments',
      seededPayId
    )
  })

  // 3. Owner J26: Cash/bank transfer + incoming & outgoing cheques + direction + metadata + reversal review
  await withContext('Owner J26 transfer, incoming and outgoing cheques', 'J26 J20 W093 W094 W095 W096 W097 W098', async (p, gate) => {
    await login(p, gate)

    // J26 Part A: Transfer form validation, multi-currency FX toggle, confirm dismiss, single post, detail & reversal review
    step('J26 W094', 'Cash-to-bank transfer form validation, direction and posting')
    gate.phase = 'j26_transfer'
    const beforeTr = session.counts()
    await go(p, '/money/transfers/create')
    await ready(p)
    await capture(p, 'j26-transfer-form')

    await waitWire(p, () => p.locator('#transfer-from').selectOption(cashIlsId))
    await waitWire(p, () => p.locator('#transfer-to').selectOption(bankIlsId))
    check((await p.locator('form[data-entry-form]').innerText()).includes(L.sharedAmount), 'Same-currency transfer shows single shared amount field')

    // Verify USD leg exposes separate amounts & rate fields (when funds-fixtures.patch provides bank_usd)
    if (bankUsdId) {
      await waitWire(p, () => p.locator('#transfer-to').selectOption(bankUsdId))
      check(
        await p.locator('#money-toAmount').isVisible() &&
        await p.locator('#money-toRate').isVisible(),
        'Cross-currency destination bank exposes separate amount and FX rate fields'
      )
      await waitWire(p, () => p.locator('#transfer-to').selectOption(bankIlsId))
      check(await p.locator('#money-toAmount').count() === 0, 'Returning to same currency restores shared amount field')
    }

    // Verify disabled same-account option on destination selector
    check(await p.locator(`#transfer-to option[value="${cashIlsId}"]`).isDisabled(), 'Destination selector disables source account')

    await p.locator('#money-fromAmount').fill(spec.transferAmount)
    await p.locator('#money-notes').fill(spec.transferNote)

    // Dismiss wire:confirm -> zero DB writes
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmTransfer)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeTr), 'Dismissing transfer confirmation created zero DB writes')

    // Accept wire:confirm -> single balanced transfer
    gate.allowSingleSave = true
    const trNav = p.waitForURL(u => /^\/money\/transfers\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmTransfer)
    await trNav
    await ready(p)

    createdTransferPublicId = here(p).split('/')[3]
    created.transfer = createdTransferPublicId
    const afterTr = session.counts()
    const trRec = session.transferRecord(createdTransferPublicId)
    check(
      afterTr.money_transfers === beforeTr.money_transfers + 1 &&
      afterTr.posting_batches === beforeTr.posting_batches + 1 &&
      afterTr.posting_lines === beforeTr.posting_lines + 2 &&
      String(trRec.from_money_account_id) === cashIlsId &&
      String(trRec.to_money_account_id) === bankIlsId &&
      exact(trRec.from_amount) === exact(spec.transferAmount) &&
      exact(trRec.to_amount) === exact(spec.transferAmount) &&
      exact(trRec.batch_debit) === exact(spec.transferAmount) &&
      exact(trRec.batch_credit) === exact(spec.transferAmount) &&
      Number(trRec.is_reversed) === 0,
      'Single balanced cash-to-bank transfer committed with correct direction'
    )
    console.log(`POSTED ${lang} transfer=${trRec.transfer_number} amount=${spec.transferAmount} balanced=true`)

    step('J26 J20 W095', 'Transfer detail direction and reversal review cancel')
    gate.phase = 'j26_transfer_review'
    const trText = await p.locator('main').innerText()
    check(
      trText.includes(trRec.transfer_number) &&
      trText.includes(spec.transferAmount + ' ILS') &&
      trText.includes(spec.bankIlsLabel) &&
      trText.includes(spec.transferNote) &&
      trText.includes(L.postedMoney),
      'Transfer detail displays metadata, direction and posted status'
    )
    await capture(p, 'j26-transfer-detail')
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectTransfer, trRec.transfer_number, spec.transferAmount, spec.bankIlsLabel],
      'j20-transfer-review',
      false,
      'money_transfers',
      createdTransferPublicId,
      true
    )

    // Verify transfer appears on /money/transfers index (W093)
    step('W093', 'Transfers register lists posted transfer')
    gate.phase = 'j26_index'
    await go(p, '/money/transfers')
    await ready(p)
    check(await p.locator(`a[href*="/money/transfers/${createdTransferPublicId}"]`).count() === 1, 'Transfer listed once in register')

    // J26 Part B: Incoming cheque form -> metadata, currency reset, confirm dismiss, single post, detail & cancel return confirm
    step('J26 W097', 'Incoming cheque form metadata, direction and posting')
    gate.phase = 'j26_check_incoming'
    const beforeIn = session.counts()
    await go(p, '/money/checks/create/incoming')
    await ready(p)
    const inFormText = await p.locator('form[data-entry-form]').innerText()
    check(
      inFormText.includes(L.incomingParty) &&
      inFormText.includes(L.incomingDate) &&
      await p.locator('#check-bank').count() === 0,
      'Incoming cheque form shows customer direction and omits drawn bank'
    )
    await capture(p, 'j26-check-incoming-form')

    await waitWire(p, () => p.locator('#check-party').selectOption(customerId))
    await p.locator('input[id^="check-allocation-"][id$="-document"]').first().waitFor()
    const inAlloc = p.locator('input[id^="check-allocation-"][id$="-document"]').first()
    await inAlloc.fill('5.00')
    await waitWire(p, () => p.locator('#check-currency').selectOption('USD'))
    check(
      (await p.locator('form[data-entry-form]').innerText()).includes(L.resetIncoming) &&
      await p.locator('#money-rate').isVisible(),
      'Incoming currency switch clears allocations and shows exchange rate'
    )
    await waitWire(p, () => p.locator('#check-currency').selectOption('ILS'))
    check(await inAlloc.inputValue() === '', 'Returned allocation remains cleared')

    const todayIn = await p.locator('#money-date').inputValue()
    const dueIn = shiftIsoDate(todayIn, 14)
    await p.locator('#money-amount').fill(spec.checkInAmount)
    await p.locator('#money-number').fill(spec.checkInNumber)
    await p.locator('#money-bankName').fill(spec.checkInBankName)
    await p.locator('#money-dueDate').fill(dueIn)
    await p.locator('form[data-entry-form] details > summary').click()
    await p.locator('#money-drawer').fill(spec.checkInDrawer)
    await p.locator('#money-notes').fill(spec.checkInNotes)

    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmIncoming)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeIn), 'Dismissing incoming cheque confirm made zero DB writes')

    gate.allowSingleSave = true
    const inNav = p.waitForURL(u => /^\/money\/checks\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmIncoming)
    await inNav
    await ready(p)

    const inPublicId = here(p).split('/')[3]
    createdCheckIn = session.checkRecord(inPublicId)
    created.checkIn = createdCheckIn
    check(
      createdCheckIn.direction === 'incoming' &&
      createdCheckIn.status === 'received' &&
      createdCheckIn.check_number === spec.checkInNumber &&
      createdCheckIn.bank_name === spec.checkInBankName &&
      createdCheckIn.drawer === spec.checkInDrawer &&
      createdCheckIn.notes === spec.checkInNotes &&
      createdCheckIn.due_date === dueIn &&
      exact(createdCheckIn.amount) === exact(spec.checkInAmount) &&
      createdCheckIn.drawn_money_account_id === null &&
      Number(createdCheckIn.customer_payment_id) > 0,
      'Incoming cheque persisted with exact direction, metadata and linked receipt'
    )
    console.log(`POSTED ${lang} check_in=${spec.checkInNumber} amount=${spec.checkInAmount} status=received`)

    step('J26 J20 W098', 'Incoming cheque detail, metadata and return cancel')
    gate.phase = 'j26_check_detail'
    const inDetailText = await p.locator('main').innerText()
    check(
      inDetailText.includes(spec.checkInNumber) &&
      inDetailText.includes(spec.checkInBankName) &&
      inDetailText.includes(spec.checkInDrawer) &&
      inDetailText.includes(spec.checkInNotes) &&
      inDetailText.includes(dueIn) &&
      inDetailText.includes(L.customerReceipt),
      'Incoming cheque detail shows direction, metadata and linked source'
    )
    await capture(p, 'j26-check-incoming-detail')
    await p.locator('details > summary', { hasText: L.otherActions }).click()
    await expectConfirm(p, () => p.locator('button[wire\\:click="recordTransition(\'return\')"]').click(), false, L.returnConfirm)
    check(session.recordStatus('checks', inPublicId, true) === 'received', 'Dismissing return confirm keeps incoming cheque received')

    // Verify linked customer payment reversal is blocked by check rule
    if (createdCheckIn.customer_payment_public_id) {
      await go(p, '/payments/' + createdCheckIn.customer_payment_public_id)
      await ready(p)
      check(await p.locator('button[wire\\:click="openReversalReview"]').count() === 0, 'Check-backed customer receipt hides standalone reversal button')
    }

    // J26 Part C: Outgoing cheque form -> direction, drawn bank required, USD reset, confirm dismiss, single post, detail & cancel return
    step('J26 W097', 'Outgoing cheque form metadata, direction and posting')
    gate.phase = 'j26_check_outgoing'
    const beforeOut = session.counts()
    await go(p, '/money/checks/create/outgoing')
    await ready(p)
    const outFormText = await p.locator('form[data-entry-form]').innerText()
    check(
      outFormText.includes(L.outgoingParty) &&
      outFormText.includes(L.outgoingDate) &&
      await p.locator('#check-bank').isVisible(),
      'Outgoing cheque form shows supplier direction and requires drawn bank'
    )
    await capture(p, 'j26-check-outgoing-form')

    await waitWire(p, () => p.locator('#check-party').selectOption(vendorId))
    await p.locator('input[id^="check-allocation-"][id$="-document"]').first().waitFor()
    const outAlloc=p.locator('input[id^="check-allocation-"][id$="-document"]').first()
    await p.locator('#check-bank').selectOption(bankIlsId)
    await outAlloc.fill('5.00')
    check((await p.locator('#check-bank').inputValue()) === bankIlsId && await outAlloc.inputValue() === '5.00','Selected a real bank and allocation before changing currency')
    await waitWire(p, () => p.locator('#check-currency').selectOption('USD'))
    check(
      (await p.locator('form[data-entry-form]').innerText()).includes(L.resetOutgoing) &&
      (await p.locator('#check-bank').inputValue()) === '' &&
      (await p.locator('#check-bank option').evaluateAll(options=>options.map(o=>o.value))).every(v=>v!==bankIlsId) &&
      (bankUsdId ? (await p.locator('#check-bank option').allTextContents()).some(t => t.includes(spec.bankUsdLabel)) : true),
      'Outgoing currency switch resets bank/allocations and filters banks by currency'
    )
    await waitWire(p, () => p.locator('#check-currency').selectOption('ILS'))

    const todayOut = await p.locator('#money-date').inputValue()
    const dueOut = shiftIsoDate(todayOut, 21)
    await p.locator('#money-amount').fill(spec.checkOutAmount)
    check((await p.locator('#check-bank').inputValue()) === '' && await outAlloc.inputValue() === '', 'Bank and allocation stay clear on returning to ILS')
    await p.locator('#check-bank').selectOption(bankIlsId)
    await p.locator('#money-number').fill(spec.checkOutNumber)
    await p.locator('#money-bankName').fill(spec.checkOutBankName)
    await p.locator('#money-dueDate').fill(dueOut)
    await p.locator('form[data-entry-form] details > summary').click()
    await p.locator('#money-drawer').fill(spec.checkOutDrawer)
    await p.locator('#money-notes').fill(spec.checkOutNotes)

    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmOutgoing)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeOut), 'Dismissing outgoing cheque confirm made zero DB writes')

    gate.allowSingleSave = true
    const outNav = p.waitForURL(u => /^\/money\/checks\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmOutgoing)
    await outNav
    await ready(p)

    const outPublicId = here(p).split('/')[3]
    createdCheckOut = session.checkRecord(outPublicId)
    created.checkOut = createdCheckOut
    check(
      createdCheckOut.direction === 'outgoing' &&
      createdCheckOut.status === 'issued' &&
      createdCheckOut.check_number === spec.checkOutNumber &&
      createdCheckOut.bank_name === spec.checkOutBankName &&
      createdCheckOut.drawer === spec.checkOutDrawer &&
      createdCheckOut.notes === spec.checkOutNotes &&
      createdCheckOut.due_date === dueOut &&
      exact(createdCheckOut.amount) === exact(spec.checkOutAmount) &&
      String(createdCheckOut.drawn_money_account_id) === bankIlsId &&
      Number(createdCheckOut.vendor_payment_id) > 0,
      'Outgoing cheque persisted with exact direction, drawn bank and linked vendor payment'
    )
    console.log(`POSTED ${lang} check_out=${spec.checkOutNumber} amount=${spec.checkOutAmount} status=issued`)

    step('J26 J20 W098', 'Outgoing cheque detail, metadata and return cancel')
    gate.phase = 'j26_check_detail'
    const outDetailText = await p.locator('main').innerText()
    check(
      outDetailText.includes(spec.checkOutNumber) &&
      outDetailText.includes(spec.bankIlsLabel) &&
      outDetailText.includes(spec.checkOutDrawer) &&
      outDetailText.includes(spec.checkOutNotes) &&
      outDetailText.includes(dueOut) &&
      outDetailText.includes(L.vendorPayment),
      'Outgoing cheque detail shows drawn bank, metadata and linked vendor payment'
    )
    await capture(p, 'j26-check-outgoing-detail')
    await p.locator('details > summary', { hasText: L.otherActions }).click()
    await expectConfirm(p, () => p.locator('button[wire\\:click="recordTransition(\'return\')"]').click(), false, L.returnConfirm)
    check(session.recordStatus('checks', outPublicId, true) === 'issued', 'Dismissing return confirm keeps outgoing cheque issued')

    // Verify both checks appear in /money/checks filtered by direction (W096)
    step('W096', 'Checks register distinguishes incoming and outgoing directions')
    gate.phase = 'j26_index'
    await go(p, '/money/checks?flow=incoming')
    await ready(p)
    check(
      await p.locator(`a[href*="/money/checks/${inPublicId}"]`).count() === 1 &&
      await p.locator(`a[href*="/money/checks/${outPublicId}"]`).count() === 0,
      'Incoming filter includes incoming check and excludes outgoing check'
    )
    await go(p, '/money/checks?flow=outgoing')
    await ready(p)
    check(
      await p.locator(`a[href*="/money/checks/${outPublicId}"]`).count() === 1 &&
      await p.locator(`a[href*="/money/checks/${inPublicId}"]`).count() === 0,
      'Outgoing filter includes outgoing check and excludes incoming check'
    )
  })

  // 4. J20: Seeded customer payment, vendor payment & expense standalone reversal reviews + cancel
  await withContext('Owner J20 standalone reversal reviews cancelled without mutation', 'J20', async (p, gate) => {
    await login(p, gate)
    gate.phase = 'j20_review'

    await go(p, '/payments/' + session.fx.customer_payment.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectCustomer, '150.00', session.fx.sales_invoice.number],
      'j20-customer-payment-review',
      false,
      'customer_payments',
      session.fx.customer_payment.public_id,
      true
    )

    // The fixture's purchase.number stores the vendor's reference. The review displays the canonical purchase number.
    const purchaseNumber = session.sql(`SELECT purchase_number FROM purchases WHERE company_id=${session.companyId} AND public_id=${sqlStr(session.fx.purchase.public_id)}`)
    check(!!purchaseNumber && purchaseNumber!=='NULL','The allocated purchase has a canonical document number')
    await go(p, '/vendor-payments/' + session.fx.vendor_payment.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectVendor, '200.00', purchaseNumber],
      'j20-vendor-review',
      false,
      'vendor_payments',
      session.fx.vendor_payment.public_id,
      true
    )

    await go(p, '/expenses/' + session.fx.expense.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      '#expense-review',
      [L.effectExpense, '75.00'],
      'j20-expense-review',
      false,
      'expenses',
      session.fx.expense.public_id,
      true
    )
    console.log(`VERIFY ${lang} j20_reviews=cancelled_without_mutation`)
  })

  // 5. Optional non-owner and cross-company authorization checks when funds-fixtures.patch is applied
  if (session.hasFundsFixtures) {
    const auth = session.user.funds_qa

    await withContext('Restricted clerk denied payroll, transfers and checks', 'J28 J26 W093 W094 W096 W097 W104 W107 W108 W109 W110', async (p, gate) => {
      await login(p, gate, auth.restricted.email, auth.restricted.secret)
      gate.phase = 'denied'
      for (const [key, route, tokens] of [
        ['W104', '/employees', [spec.employeeName, spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary]],
        ['W107', '/employees/' + employeeMeta.public_id, [spec.employeeName, spec.advanceAmount]],
        ['W108', '/payroll/advances/create', []],
        ['W109', '/payroll/salary-entries/create', []],
        ['W110', '/payroll/salary-payments/create', []],
        ['W093', '/money/transfers', [spec.transferNote]],
        ['W094', '/money/transfers/create', []],
        ['W096', '/money/checks', [spec.checkInNumber, spec.checkOutNumber]],
        ['W097', '/money/checks/create/incoming', []],
        ['W097', '/money/checks/create/outgoing', []]
      ]) {
        step(key, 'Restricted clerk forbidden')
        await go(p, route, 403)
        await errorShell(p, 403, tokens)
      }
    })

    await withContext('Advance-only clerk cannot view salary or statement data', 'J28 W104 W107 W109 W110', async (p, gate) => {
      await login(p, gate, auth.advance_only.email, auth.advance_only.secret)
      gate.phase = 'denied'

      step('W104', 'Advance-only directory redacts salary column server-side')
      await go(p, '/employees')
      await ready(p)
      const dirText = await p.locator('main').innerText()
      check(
        await p.locator(`a#employee-${employeeMeta.public_id}`).count() === 1 &&
        !dirText.includes(spec.employeeDefaultSalaryFormatted) &&
        !dirText.includes(spec.employeeDefaultSalary) &&
        !dirText.includes('3,000.00') &&
        !dirText.includes('3000.00'),
        'Salary values redacted in employee directory'
      )

      step('J28 W107', 'Advance-only profile hides salaries and statement tabs and blocks query tampering')
      await go(p, '/employees/' + employeeMeta.public_id + '?tab=salaries')
      await ready(p)
      const advProfileText = await p.locator('main').innerText()
      check(
        await p.locator('#tab-employee-salaries').count() === 0 &&
        await p.locator('#tab-employee-statement').count() === 0 &&
        await p.locator('#tab-employee-overview').getAttribute('aria-selected') === 'true' &&
        !advProfileText.includes(spec.employeeDefaultSalaryFormatted) &&
        !advProfileText.includes(spec.employeeDefaultSalary),
        'Salary tab falls back to overview with zero salary leakage'
      )
      await go(p, '/employees/' + employeeMeta.public_id + '?tab=statement')
      await ready(p)
      check(
        await p.locator('#tab-employee-statement').count() === 0 &&
        await p.locator('#tab-employee-overview').getAttribute('aria-selected') === 'true',
        'Statement tab falls back to overview for advance-only actor'
      )
      await capture(p, 'j28-denied-salary-view', [desktop])

      step('W109', 'Advance-only actor denied salary entry creation')
      await go(p, '/payroll/salary-entries/create', 403)
      await errorShell(p, 403, [spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary])
      step('W110', 'Advance-only actor denied salary payment creation')
      await go(p, '/payroll/salary-payments/create', 403)
      await errorShell(p, 403, [spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary])
    })

    await withContext('Incoming-check-only clerk denied outgoing cheques and transfers', 'J26 W093 W096 W097 W098', async (p, gate) => {
      await login(p, gate, auth.check_incoming_only.email, auth.check_incoming_only.secret)
      gate.phase = 'denied'
      step('W096', 'Checks list hides outgoing filter and outgoing records')
      await go(p, '/money/checks')
      await ready(p)
      check(
        await p.locator('select[wire\\:model\\.live="direction"] option[value="outgoing"]').count() === 0 &&
        await p.locator('a[href*="/money/checks/create/outgoing"]').count() === 0 &&
        (created.checkOut ? !(await p.locator('main').innerText()).includes(spec.checkOutNumber) : true),
        'Outgoing check controls and rows hidden for incoming-only clerk'
      )
      step('W097', 'Incoming-only clerk denied outgoing cheque form')
      await go(p, '/money/checks/create/outgoing', 403)
      await errorShell(p, 403, [spec.checkOutNumber])
      if (created.checkOut) {
        step('W098', 'Incoming-only clerk denied outgoing cheque detail')
        await go(p, '/money/checks/' + created.checkOut.public_id, 403)
        await errorShell(p, 403, [spec.checkOutNumber, spec.checkOutDrawer])
      }
      step('W093', 'Incoming-only clerk denied transfers register')
      await go(p, '/money/transfers', 403)
      await errorShell(p, 403, [spec.transferNote])
    })

    await withContext('Cross-company owner gets 404 on primary funds and payroll records', 'J28 J26 W095 W098 W107', async (p, gate) => {
      await login(p, gate, auth.foreign_owner.email, auth.foreign_owner.secret)
      gate.phase = 'denied'
      for (const [key, route, tokens] of [
        ['W107', '/employees/' + employeeMeta.public_id, [spec.employeeName, spec.advanceNote]],
        ['W095', '/money/transfers/' + (created.transfer || session.fx.transfer.public_id), [spec.transferNote]],
        ...(created.checkIn ? [['W098', '/money/checks/' + created.checkIn.public_id, [spec.checkInNumber, spec.checkInDrawer]]] : []),
        ...(created.checkOut ? [['W098', '/money/checks/' + created.checkOut.public_id, [spec.checkOutNumber, spec.checkOutDrawer]]] : [])
      ]) {
        step(key, 'Cross-company owner gets 404')
        await go(p, route, 404)
        await errorShell(p, 404, tokens)
      }
    })

    end('J28', 'PASS', 'Web only. Covers authorized advance post, salary allocation preview (excess rejected, exact due, USD isolation), statement, advance reversal review cancel, and denied salary/statement views.')
    end('J26', 'PASS', 'Web only. Covers cash-to-bank transfer (incl. USD FX field toggle), incoming/outgoing cheque forms, direction, metadata, confirm dismiss, single post, detail, return confirm cancel, and denied views. Actual cheque clearing/return execution remains open.')
    end('J20', 'PASS', 'Scoped to reviewing then cancelling. Original and inverse movements checked against stored amounts and currency, blocked items omit unavailable changes. Covers StandaloneReversalReview modal + cancel across advance, blocked salary entry, salary payment, transfer, customer payment, vendor payment, and expense, plus check return confirm cancel. Executing reversals and invoice/purchase/return void modals are separate.')
    for (const key of ['W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']) {
      end(key, 'PASS')
    }
  } else {
    end('J28', 'PARTIAL', 'Owner path verified. Apply funds-fixtures.patch to verify advance-only, restricted, and cross-company denied views.')
    end('J26', 'PARTIAL', 'Owner path verified. Apply funds-fixtures.patch to verify USD bank FX toggle and incoming-only/restricted/cross-company denials.')
    end('J20', 'PARTIAL', 'Covers StandaloneReversalReview modal + cancel without executing reversals. Invoice/purchase/return void modals remain separate.')
    for (const key of ['W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']) {
      end(key, 'PARTIAL', 'Apply funds-fixtures.patch for scoped non-owner and cross-company denials.')
    }
  }
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'funds-final')
  const outDir = 'funds-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J28 payroll advance/preview/denials, J26 transfers/cheques, J20 reversal review/cancel',
    desktop,
    mobile,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    fundsFixturesApplied: false,
    limitations: [
      'Standalone reversal review flows are exercised through review and cancel only; confirming/executing reversals is intentionally not performed in this harness.',
      'Cheque deposit/clear/return/cancel lifecycle execution is not run; return confirmation dialogs are verified via dismiss only.',
      'Invoice, purchase, sales-return, and purchase-return void modals (showVoidModal) are separate from StandaloneReversalReview and remain open for J20.',
      'Salary entry and salary payment are verified through preview/access checks without posting a new payroll payment.',
      'Cheque document allocation clearing on currency switch is verified, while posted checks remain unallocated advances to avoid balance contention between AR and EN runs.'
    ],
    safety: 'Synthetic disposable ReleaseUi data only. No real payments, credentials, emails, raw tokens, URLs, or local paths exported.',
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
    results.fundsFixturesApplied = session.hasFundsFixtures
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
    const line = Array.from((err.stack || '').matchAll(/funds\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 320)[0] || null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

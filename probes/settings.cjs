'use strict'
// J32, J33, W018, W023, W028, W065-W069.
// Hosted disposable ReleaseUi session only, after synthetic-fixtures.patch and settings-fixtures.patch.
// Usage: CANDIDATE=<40-hex> node settings.cjs settings-final
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const { createHash } = require('node:crypto')
const launcher = '.ai-launcher, .ai-shell, [data-assistant]'
const discardPath = '/assistant/memory/discard'
const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J32', 'J33', 'W018', 'W023', 'W028', 'W065', 'W066', 'W067', 'W068', 'W069']
const sha40 = /^[0-9a-f]{40}$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = (ok, label = 'check failed') => { if (!ok) throw Error(label) }
const local = u => u.origin === origin && !u.username && !u.password
const sqlStr = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'"

const L = {
  ar: {
    identitySaved: 'تم حفظ بيانات المنشأة بنجاح.',
    localizationSaved: 'تم حفظ إعدادات اللغة والمنطقة الزمنية.',
    baseCurrencyLocked: 'العملة الأساسية مقفلة نهائياً',
    viewOnly: 'للعرض فقط',
    seqErrorPrefix: 'أدخل بادئة لا تتجاوز 32 حرفًا.',
    seqSaved: 'تم التحديث بنجاح',
    purchaseSaved: 'تم حفظ إعدادات المشتريات بنجاح.',
    docSaved: 'تم حفظ إعدادات المستندات بنجاح.',
    aiGlobalBadge: 'غير متوفر',
    aiGlobalNotice: 'خدمة الذكاء الاصطناعي غير متوفرة على مستوى الخادم',
    aiOwnerManaged: 'يدير مالك الشركة الاتصال بخدمة الذكاء الاصطناعي.',
  },
  en: {
    identitySaved: 'Company profile updated successfully.',
    localizationSaved: 'Localization and timezone updated successfully.',
    baseCurrencyLocked: 'The base currency is permanently locked',
    viewOnly: 'View only',
    seqErrorPrefix: 'Enter a prefix of up to 32 characters.',
    seqSaved: 'Updated successfully',
    purchaseSaved: 'Purchase settings saved successfully.',
    docSaved: 'Document settings saved successfully.',
    aiGlobalBadge: 'Unavailable',
    aiGlobalNotice: 'AI Assistant is globally unavailable',
    aiOwnerManaged: 'The company owner manages the AI connection.',
  },
}

function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    must(hits.length === 1, 'unique serve log key')
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin, 'loopback server required')
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)), 'session root')
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir, 'private state dir')
  const owned = f => {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077), 'private ownership and mode')
    return s
  }
  must(owned(dir).isDirectory(), 'state dir')
  const privateJson = f => {
    must(owned(f).isFile(), 'private file')
    return JSON.parse(read(f))
  }
  const state = privateJson(path.join(dir, 'state.json'))
  const pid = get('SERVER_PID')
  const db = get('SCHEMA')
  must(
    state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === path.join(dir, 'credentials.json') && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid),
    'supervisor state integrity'
  )

  const verifyServer = () => {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === path.join(__dirname, 'app/public'), 'server cwd')
    must(
      read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php'),
      'server cmdline'
    )
  }
  verifyServer()

  const user = privateJson(state.credential_file)
  const companyId = Number(state.fixtures.company_id)
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email, 'owner fixture')
  must(Number.isInteger(companyId) && companyId > 0, 'company id')
  must(user.settings_actors &&
    user.settings_actors.viewer.email === 'settings.viewer.' + user.email &&
    user.settings_actors.mixed.email === 'settings.mixed.' + user.email &&
    user.settings_actors.doc_ai.email === 'settings.docai.' + user.email &&
    ['viewer', 'mixed', 'doc_ai'].every(k => String(user.settings_actors[k].password || '').length > 16),
    'settings mixed-grant actors')

  const restricted = user.settings_actors.restricted
  must(restricted && restricted.email === 'settings.restricted.' + user.email &&
    typeof restricted.password === 'string' && restricted.password.length > 16, 'restricted assistant actor')
  const ai = user.settings_actors.assistant
  must(ai && ai.email === 'settings.assistant.' + user.email && typeof ai.password === 'string' &&
    ai.password.length > 16 && Number.isSafeInteger(ai.company_id) && ai.company_id > 0 &&
    ai.company_id !== companyId && Number.isSafeInteger(ai.user_id) && ai.user_id > 0, 'separate assistant actor')
  const base = process.env.MARIADB_ROOT
  must(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket(), 'mariadb socket')
  const sql = query => {
    verifyServer()
    must(/^\s*SELECT\b/i.test(query) && !query.includes(';'), 'read-only select')
    return execFileSync(path.join(base, 'bin/mariadb'), [
      '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', db,
      '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'
    ], {
      encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
      env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') }
    }).trimEnd()
  }
  must(sql('SELECT @@datadir,@@port,DATABASE()') === path.join(root, 'data') + '/\t3342\t' + db, 'db identity')

  return { verifyServer, user, companyId, sql }
}

const forbiddenMethods = new Set([
  'disableCompanyAi', 'enableCompanyAi', 'createUser', 'toggleUserStatus',
  'updateUserRole', 'toggleRolePermission', 'saveCurrencies', 'saveReportPolicy',
  'testConnection', 'refreshHealth', 'useDeepSeekOnly', 'enableCompany',
  'disableCompany', 'startUsing', 'downloadSamplePdf', 'allowAnotherTest',
])

const docLiveKeys = new Set([
  'template', 'accent_color', 'default_document_locale', 'show_logo',
  'show_qr_by_default', 'show_product_images_on_quotes', 'invoice_footer_ar',
  'invoice_footer_en', 'quotation_terms_ar', 'quotation_terms_en', 'preview_type',
])

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const copy = L[lang]
  const tag = lang.toUpperCase()
  const { sql, companyId: co } = session
  const output = results.locales[lang]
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
      if (reason && !row.exceptions.includes(reason)) row.exceptions.push(reason)
    }
  }

  const invariantCounts = () => sql('SELECT ' + [
    'posting_batches', 'posting_lines', 'stock_movements', 'inventory_balances',
    'ai_company_policies', 'ai_provider_connections', 'assistant_requests',
  ].map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${co})`).join(','))

  const auditCount = key => Number(sql(`SELECT COUNT(*) FROM audit_events WHERE company_id=${co} AND event_key=${sqlStr(key)}`))

  const baseline = invariantCounts()
  const [bBatches, , , , bPolicies, bConns, bAiReq] = baseline.split('\t').map(Number)
  step('J32 J33', 'Baseline invariants')
  check(bBatches > 0, 'Posted ledger batches exist so base currency lock applies')
  check(bPolicies === 0 && bConns === 0 && bAiReq === 0, 'No AI policies, provider connections, or requests exist')

  const synthTaxCode = 'TAXQ' + tag
  const synthCashAr = 'صندوق اختبار ' + tag
  const synthCashEn = 'Synthetic Cash ' + tag
  const synthFooter = lang === 'ar' ? 'تذييل معاينة تجريبي' : 'Synthetic preview footer'
  const synthLegal = lang === 'ar' ? 'الاسم القانوني التجريبي' : 'Synthetic Legal Name'
  const synthReg = 'SYNTH-REG-' + tag
  const targetSeqPrefix = lang === 'ar' ? 'QAR' : 'QEN'
  const targetSeqPadding = lang === 'ar' ? 5 : 4
  const targetTerms = lang === 'ar' ? '15' : '30'

  const origSeq = sql(`SELECT id,prefix,padding,reset_policy FROM document_sequences WHERE company_id=${co} AND document_type='quotation' ORDER BY id LIMIT 1`).split('\t')
  check(origSeq.length === 4 && /^\d+$/.test(origSeq[0]), 'Quotation document sequence exists')
  const [seqId, origSeqPrefix, origSeqPadding] = origSeq

  const origTz = sql(`SELECT timezone FROM companies WHERE id=${co}`)
  const origDocSettings = sql(`SELECT COUNT(*) FROM company_document_settings WHERE company_id=${co}`)
  check(/^\d+$/.test(origDocSettings), 'Document settings readable')

  const quotas = {
    identity: 0, localization: 0, security: 0, dataGate: 0,
    sequence: 0, taxNew: 0, taxEdit: 0, taxSave: 0,
    moneyNew: 0, moneyEdit: 0, moneySave: 0,
    purchases: 0, docSave: 0,
  }
  let createdTaxId = null
  let createdAccountId = null
  let bankStep = null
  const synthBankAr = 'حساب بنكي تجريبي ' + tag
  const synthBankEn = 'Synthetic Bank ' + tag
  const invalidBankLabel = 'ب'.repeat(256)

  function checkWireCall(memo, calls, updates) {
    const comp = memo.name || ''
    const pathName = '/' + (memo.path || '')
    for (const c of calls) {
      must(!forbiddenMethods.has(c.method), 'forbidden method blocked')
    }
    if (comp.endsWith('ai-settings') || comp.endsWith('deep-seek-setup')) {
      must(calls.every(c => ['$commit', '$refresh'].includes(c.method)), 'AI components strictly read-only')
      must(Object.keys(updates).length === 0, 'no AI state updates')
      return
    }
    if (comp.endsWith('settings-index')) {
      must(pathName === '/settings', 'settings-index path')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        if (c.method === 'saveIdentity') { must(++quotas.identity <= 2, 'identity quota'); continue }
        if (c.method === 'saveLocalization') { must(++quotas.localization <= 2, 'localization quota'); continue }
        if (c.method === 'saveSecurity') { must(++quotas.security <= 1, 'security gate quota'); continue }
        if (c.method === 'prepareCompanyDataDownload') { must(++quotas.dataGate <= 1, 'data gate quota'); continue }
        if (c.method === 'selectRole') {
          must(c.params.length === 1 && ['Owner', 'Viewer'].includes(c.params[0]), 'role selection allowlist')
          continue
        }
        if (['applyAuditFilters', 'clearAuditFilters'].includes(c.method)) continue
        throw Error('disallowed settings-index method')
      }
      const allowedKeys = new Set([
        'name_ar', 'name_en', 'legal_name_ar', 'legal_name_en', 'registration_number', 'tax_number',
        'timezone', 'default_locale', 'english_enabled', 'public_share_default_expiry_days',
        'auditFrom', 'auditUntil', 'auditGroup', 'auditEvent',
      ])
      must(Object.keys(updates).every(k => allowedKeys.has(k)), 'settings-index update allowlist')
      return
    }
    if (comp.endsWith('document-settings-form')) {
      must(pathName === '/settings', 'document-settings path')
      must(!('logo' in updates), 'no logo upload')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        if (c.method === 'save') { must(++quotas.docSave <= 1, 'document save quota'); continue }
        if (c.method === '$set') {
          const validV4 = c.params.length === 0 && 'preview_type' in updates &&
            ['invoice', 'quotation', 'customer_payment'].includes(updates.preview_type)
          const validLegacy = c.params.length === 2 && c.params[0] === 'preview_type' &&
            ['invoice', 'quotation', 'customer_payment'].includes(c.params[1])
          must(validV4 || validLegacy, 'preview_type allowlist')
          continue
        }
        throw Error('disallowed document-settings method')
      }
      if ('preview_type' in updates) {
        must(['invoice', 'quotation', 'customer_payment'].includes(updates.preview_type), 'preview_type value allowlist')
      }
      must(Object.keys(updates).every(k => docLiveKeys.has(k)), 'document-settings update allowlist')
      return
    }
    if (comp.endsWith('document-sequence-settings')) {
      must(pathName === '/settings/sequences', 'sequence path')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        if (c.method === 'updateSequence' && c.params.length === 1 && Number.isInteger(c.params[0])) {
          must(++quotas.sequence <= 3, 'sequence quota')
          continue
        }
        throw Error('disallowed sequence method')
      }
      must(Object.keys(updates).every(k => /^sequences\.\d+\.(prefix|padding|reset_policy)$/.test(k)), 'sequence update allowlist')
      return
    }
    if (comp.endsWith('tax-rate-settings')) {
      must(pathName === '/settings/taxes', 'tax path')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        if (c.method === 'newTaxRate') { must(++quotas.taxNew <= 2, 'taxNew quota'); continue }
        if (c.method === 'editTaxRate') {
          must(++quotas.taxEdit <= 1 && c.params.length === 1 && Number(c.params[0]) === Number(createdTaxId), 'edit synthetic tax only')
          continue
        }
        if (c.method === 'save') { must(++quotas.taxSave <= 3, 'taxSave quota'); continue }
        if (c.method === '$set') {
          const validV4 = c.params.length === 0 && updates.showFormModal === false
          const validLegacy = c.params.length === 2 && c.params[0] === 'showFormModal' && c.params[1] === false
          must(validV4 || validLegacy, 'tax modal close allowlist')
          continue
        }
        throw Error('disallowed tax method')
      }
      if ('showFormModal' in updates) {
        must(updates.showFormModal === false && calls.some(c => c.method === '$set'), 'tax modal close only')
      }
      const allowedKeys = new Set(['code', 'name_ar', 'name_en', 'rate', 'calculation', 'sales_tax_account_id', 'purchase_tax_account_id', 'active', 'showFormModal'])
      must(Object.keys(updates).every(k => allowedKeys.has(k)), 'tax update allowlist')
      return
    }
    if (comp.endsWith('money-account-settings')) {
      must(pathName === '/settings/money-accounts', 'money-account path')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        // Single-use permissions for the extra synthetic bank form and its two submissions.
        if (bankStep && c.method === bankStep.method) {
          must(c.params.length === 0 && calls.length === 1, 'single bank form action')
          if (c.method === 'save') {
            must(updates.name_ar === bankStep.label, 'expected synthetic bank label')
            if (bankStep.label === invalidBankLabel) {
              must(updates.account_type === 'bank' && updates.name_en === synthBankEn, 'synthetic bank draft only')
            }
          }
          bankStep = null
          continue
        }
        if (c.method === 'newAccount') { must(++quotas.moneyNew <= 1, 'moneyNew quota'); continue }
        if (c.method === 'editAccount') {
          must(++quotas.moneyEdit <= 1 && c.params.length === 1 && Number(c.params[0]) === Number(createdAccountId), 'edit synthetic account only')
          continue
        }
        if (c.method === 'save') { must(++quotas.moneySave <= 2, 'moneySave quota'); continue }
        if (c.method === '$set') {
          const validV4 = c.params.length === 0 && updates.showFormModal === false
          const validLegacy = c.params.length === 2 && c.params[0] === 'showFormModal' && c.params[1] === false
          must(validV4 || validLegacy, 'money modal close allowlist')
          continue
        }
        throw Error('disallowed money-account method')
      }
      if ('showFormModal' in updates) {
        must(updates.showFormModal === false && calls.some(c => c.method === '$set'), 'money modal close only')
      }
      must(!('bank_name' in updates) && !('account_number' in updates) && !('iban' in updates), 'no bank identifiers')
      const allowedKeys = new Set(['account_type', 'currency_code', 'name_ar', 'name_en', 'is_active', 'sort_order', 'showFormModal'])
      must(Object.keys(updates).every(k => allowedKeys.has(k)), 'money-account update allowlist')
      return
    }
    if (comp.endsWith('purchase-settings-form')) {
      must(pathName === '/settings/purchases', 'purchases path')
      for (const c of calls) {
        if (['$commit', '$refresh'].includes(c.method)) continue
        if (c.method === 'save') { must(++quotas.purchases <= 1, 'purchases quota'); continue }
        throw Error('disallowed purchase-settings method')
      }
      const allowedKeys = new Set(['default_payment_terms_days', 'default_receiving_warehouse_id', 'warn_duplicate_vendor_invoice'])
      must(Object.keys(updates).every(k => allowedKeys.has(k)), 'purchase-settings update allowlist')
      return
    }
    must(calls.every(c => ['$commit', '$refresh'].includes(c.method)) && Object.keys(updates).length === 0, 'unknown livewire mutation blocked')
  }

  const ai = { attempts: 0 }
  // Private sibling of the disposable app, outside both public/ and the evidence tree.
  const witness = path.join(__dirname, '.w018')
  const gate = path.join(witness, 'armed')
  const receipt = path.join(witness, 'receipt')
  const rejected = path.join(witness, 'rejected')
  const question = lang === 'ar' ? 'مبيعات اليوم' : 'sales today'
  const sale = lang === 'ar' ? 'بيع إلى "سلمى": 2 "قطعة" "QA-BOOK" بسعر 12 ILS'
    : 'sell to "Salma": 2 "piece" "QA-BOOK" at 12 ILS'
  async function withContext(label, keys, fn, assistant = null) {
    step(keys, label)
    let blocked = 0
    let runtimeErrors = 0
    let ctx
    let p
    let setup = true
    let allowOwnerWrites = false
    try {
      session.verifyServer()
      ctx = await browser.newContext({
        ...(assistant ? { extraHTTPHeaders: { 'X-Release-UI-Profile': 'settings-assistant' } } : {}),
        viewport: desktop,
        deviceScaleFactor: 1,
        locale: lang === 'ar' ? 'ar-PS' : 'en-GB',
        timezoneId: 'Asia/Hebron',
        colorScheme: 'light',
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
        acceptDownloads: false,
      })
      await ctx.route('**/*', async route => {
        const req = route.request()
        try {
          session.verifyServer()
          const u = new URL(req.url())
          must(local(u), 'non-loopback blocked')
          if (req.method() === 'GET') {
            if (req.isNavigationRequest()) {
              if (assistant === ai && ['/invoices/create', '/invoices'].includes(u.pathname)) {
                must(!setup && (u.pathname === '/invoices' ? !u.search : /^[0-9a-f-]{36}$/.test(u.searchParams.get('assistant'))), 'draft navigation')
                return await route.continue()
              }
              must(/^\/(login|dashboard|confirm-password|catalogs|profile|settings(?:\/(?:sequences|taxes|money-accounts|purchases|documents|ai))?)$/.test(u.pathname), 'navigation path allowlist')
            }
            return await route.continue()
          }
          must(req.method() === 'POST', 'http method allowlist')
          if (setup && ['/locale', '/login'].includes(u.pathname)) return await route.continue()
          if (assistant === ai && !setup && u.pathname === discardPath) {
            const data = req.postDataBuffer()?.toString('utf8') || ''
            must(assistant.departure && assistant.token && !u.search &&
              /^multipart\/form-data;/.test(req.headers()['content-type']) &&
              data.includes('name="token"\r\n\r\n' + assistant.token + '\r\n') &&
              data.includes('name="_token"\r\n\r\n') && (data.match(/name="/g) || []).length === 2, 'owned memory cleanup')
            must(assistant.pendingMemory() > 0, 'server memory remains while discard is pending')
            // Chromium can detach the departing frame before Playwright sees the ping.
            // Keep the request allowlist, but count only receipts from the disposable server.
            must(!assistant.routed, 'single departure request')
            assistant.routed = true
            return await route.continue()
          }
          must(wireUpdate.test(u.pathname), 'livewire update only')
          const components = req.postDataJSON().components
          must(Array.isArray(components) && components.length >= 1, 'wire payload')
          for (const entry of components) {
            const memo = JSON.parse(entry.snapshot).memo
            must(memo.origin === origin, 'memo origin')
            const calls = entry.calls || []
            const updates = entry.updates || {}
            if (assistant === ai && !setup && ['ai.assistant-entry', 'ai.assistant-launcher'].includes(memo.name)) {
              must(!allowOwnerWrites && memo.path === 'dashboard' && calls.length === 1 &&
                !forbiddenMethods.has(calls[0].method) && !(calls[0].params || []).length, 'bounded assistant call')
              const method = calls[0].method
              must(assistant.expected === method && (method === 'showAssistant'
                ? memo.name === 'ai.assistant-entry' && !Object.keys(updates).length
                : method === 'prepare' && memo.name === 'ai.assistant-launcher' &&
                  Object.keys(updates).length === 1 && updates.text === assistant.prompt &&
                  [question, sale].includes(updates.text)), 'expected deterministic UI action')
              assistant.expected = null
            } else if (!allowOwnerWrites) {
              must(calls.every(c => ['$commit', '$refresh'].includes(c.method)) && Object.keys(updates).length === 0, 'restricted context strictly read-only')
            } else {
              checkWireCall(memo, calls, updates)
            }
          }
          return await route.continue()
        } catch {
          blocked++
          await route.abort().catch(() => {})
        }
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(12000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { runtimeErrors++ })
      await fn(p, (ownerWrites = false) => { setup = false; allowOwnerWrites = ownerWrites })
      session.verifyServer()
      must(!blocked && !runtimeErrors, 'zero blocked requests and page errors')
    } catch (err) {
      const line = Array.from((err.stack || '').matchAll(/settings\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 80)[0] || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({ stage, line, reason: err.name === 'TimeoutError' ? 'timeout' : 'workflow stopped' })
      }
      console.log(`WARNING ${lang} ${stage.replace(/\s+/g, '_')} line=${line ?? 0}`)
    } finally {
      if (ctx) await ctx.close().catch(() => {})
      output.runs.push({ name: label, blocked, runtimeErrors })
      flush()
    }
  }

  const here = p => { const u = new URL(p.url()); must(local(u), 'local url'); return u }
  const ready = async p => {
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await p.evaluate(async () => {
      await document.fonts.ready
      await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
    })
  }
  const localized = async (p, expected = lang) => {
    const ok = await p.evaluate(([l, d]) =>
      document.documentElement.lang === l &&
      document.documentElement.dir === d &&
      getComputedStyle(document.documentElement).direction === d,
    [expected, expected === 'ar' ? 'rtl' : 'ltr'])
    check(ok, 'Page language and computed direction', { locale: expected })
  }
  const go = async (p, route, status = 200, destPath = null, destSection = null) => {
    const target = new URL(route, origin)
    must(local(target), 'local target')
    const res = await p.goto(target.href, { waitUntil: 'domcontentloaded' })
    const finalUrl = here(p)
    const expPath = destPath ?? target.pathname
    check(res.status() === status && finalUrl.pathname === expPath, 'HTTP status and destination', { http: res.status() })
    if (destSection !== null) {
      check(finalUrl.searchParams.get('section') === destSection, 'Expected section query param')
    }
    return res
  }
  const postNative = async (p, selector, endpoint, dest) => {
    const btn = p.locator(selector)
    await btn.waitFor()
    const [res] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),
      btn.click(),
    ])
    check(res.status() === 302 && here(p).pathname === dest, 'Native submit and redirect', { http: res.status() })
  }
  const ensureLocale = async p => {
    if (await p.locator('html').getAttribute('lang') !== lang) {
      await postNative(p, `form[action$="/locale"]:has(input[value="${lang}"]) button[type="submit"]`, '/locale', here(p).pathname)
    }
    await localized(p)
  }
  const login = async (p, actor) => {
    await go(p, '/login')
    await ensureLocale(p)
    await ready(p)
    await p.locator('#email').fill(actor.email)
    await p.locator('#password').fill(actor.password)
    await postNative(p, 'form:has(#email) button[type="submit"]', '/login', '/dashboard')
    await ensureLocale(p)
  }
  const waitWire = async (p, method, fn) => {
    const [res] = await Promise.all([
      p.waitForResponse(r => {
        if (!wireUpdate.test(new URL(r.url()).pathname) || r.request().method() !== 'POST') return false
        try {
          return r.request().postDataJSON().components.some(c => (c.calls || []).some(call => call.method === method))
        } catch { return false }
      }),
      fn(),
    ])
    must(res.status() === 200, 'wire response 200')
    await ready(p)
  }
  const capture = async (p, name, opts = {}) => {
    await localized(p)
    const region = opts.panel ? '.ai-shell .ai-sheet' : 'main#app-main'
    const main = p.locator(region)
    const allowIframe = !!opts.allowIframe
    const allowActorName = !!opts.allowActorName
    const actorRe = /UI Release Tester|Synthetic Settings Viewer|Synthetic Mixed Settings|Synthetic Docs AI Staff|Synthetic Assistant Owner|Synthetic Restricted Staff/
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      const text = await main.innerText()
      must(!pageLeakScan.test(text), 'page leak scan')
      if (opts.assistant) {
        must(!/PRD-OIL-01|CUST-BASE|Horizon Test Trading|شركة الأفق للاختبار|شركة التجارة الحديثة|Modern Trade Customer/.test(await p.content()), 'foreign tenant markers absent')
        must(!await main.locator('input[type=password],input[type=email]').count(), 'no private fields in frame')
      }
      if (!allowActorName) must(!actorRe.test(text), 'actor name leak scan')
      must(!await main.locator('canvas,[data-assistant],#account-options').count(), 'no unexpected canvas or assistant')
      if (!allowIframe) {
        must(!await main.locator('iframe').count(), 'no unexpected iframe')
      }
      const audit = await p.evaluate(auditFn)
      const file = name + '__' + lang + '__' + size.width + 'x' + size.height + '.png'
      await main.screenshot({ path: path.join(outDir, file), animations: 'disabled', caret: 'hide' })
      for (const k of targets) output[k].screenshots.push(file)
      output.frames[file] = {
        ...size, region, overflow: audit.overflow,
        fieldCount: audit.fields.length, fieldProblems: audit.fields.filter(f => f.problems.length).length,
      }
    }
    await p.setViewportSize(desktop)
  }
  const navHrefs = async p => p.locator('#settings-navigation aside nav a[href]').evaluateAll(els =>
    els.map(a => { const u = new URL(a.href, location.origin); return u.pathname + u.search })
  )
  const checkRedirect301 = (res, expectedLocationPart) => {
    const chain = []
    let req = res.request()
    while (req) { chain.unshift(req); req = req.redirectedFrom() }
    check(chain.length >= 2, 'Redirect chain captured')
    return chain[0].response().then(r => {
      const loc = r ? (r.headers()['location'] || '') : ''
      check(r && r.status() === 301 && loc.includes(expectedLocationPart), 'Permanent 301 redirect preserves target and query', { http: r ? r.status() : 0 })
    })
  }

  const conflictingDocs = '/settings/documents?section=identity&from=qa'
  const checkDocsConflict = async p => {
    const res = await go(p, conflictingDocs, 200, '/settings', 'documents')
    await checkRedirect301(res, 'section=documents')
    const query = here(p).searchParams
    check(query.getAll('section').length === 1 && query.get('from') === 'qa', 'Documents shortcut overrides conflicting section and preserves unrelated query')
    await ready(p)
    await localized(p)
    check(await p.locator('main#app-main iframe[srcdoc]').isVisible(), 'Conflicting shortcut opens document preview')
  }

  // 1. Owner: Redirects, settings sections, saves, corrections, persistence, preview, disabled AI
  await withContext('Owner settings workflows', 'J32 J33 W023 W028 W065 W066 W067 W068 W069', async (p, finishSetup) => {
    await login(p, session.user)
    finishSetup(true)

    // Redirects
    step('J32 W023 W069', 'Canonical redirects')
    const rAi = await go(p, '/settings/ai?from=qa', 200, '/settings', 'ai')
    await checkRedirect301(rAi, 'section=ai')
    check(here(p).searchParams.get('from') === 'qa', 'AI redirect preserves query param')
    const rDoc = await go(p, '/settings/documents?from=qa', 200, '/settings', 'documents')
    await checkRedirect301(rDoc, 'section=documents')
    check(here(p).searchParams.get('from') === 'qa', 'Documents redirect preserves query param')
    await checkDocsConflict(p)
    await go(p, '/settings?section=taxes', 200, '/settings/taxes')
    await go(p, '/settings?section=catalogs', 200, '/catalogs')
    await go(p, '/settings?section=profile', 200, '/profile')
    await go(p, '/settings?section=overview', 200, '/settings')
    await ready(p)
    check(await p.locator('#company-name-ar').count() === 1, 'Overview normalizes to identity section')

    // Identity validation + save + reload persistence
    step('J32 W028', 'Identity validation and persistence')
    const nameArBefore = sql(`SELECT name_ar FROM companies WHERE id=${co}`)
    const idAuditBefore = auditCount('company.identity_updated')
    check(await p.locator('input[id^="company-"]:not([type=hidden]), textarea[id^="company-"]').evaluateAll(fields => fields.length >= 12 && fields.every(f => f.placeholder.trim() && f.labels.length)), 'Identity inputs have labels and visible empty cues')
    await p.fill('#company-name-ar', '')
    // HTML5 required blocks native click before Livewire runs; opt out only for this negative server-validation check.
    await p.locator('form[wire\\:submit="saveIdentity"]').evaluate(f => f.setAttribute('novalidate', ''))
    await waitWire(p, 'saveIdentity', () => p.locator('form[wire\\:submit="saveIdentity"] button[type="submit"]').click())
    check(await p.locator('#company-name-ar-error').isVisible() && await p.getAttribute('#company-name-ar', 'aria-invalid') === 'true', 'Blank Arabic company name rejected inline')
    check(sql(`SELECT name_ar FROM companies WHERE id=${co}`) === nameArBefore, 'Failed identity save leaves DB unchanged')
    await p.fill('#company-name-ar', nameArBefore)
    await p.fill('#company-legal-name-' + lang, synthLegal)
    await p.fill('#company-registration-number', synthReg)
    await waitWire(p, 'saveIdentity', () => p.locator('form[wire\\:submit="saveIdentity"] button[type="submit"]').click())
    check((await p.locator('main#app-main').innerText()).includes(copy.identitySaved), 'Identity saved status shown')
    await go(p, '/settings?section=identity')
    await ready(p)
    check(await p.inputValue('#company-legal-name-' + lang) === synthLegal && await p.inputValue('#company-registration-number') === synthReg, 'Identity changes persist across reload')
    check(auditCount('company.identity_updated') === idAuditBefore + 1, 'Identity save recorded audit event')
    await capture(p, 'J32-identity')

    // Localization
    step('J32 W028', 'Localization persistence')
    await go(p, '/settings?section=localization')
    await ready(p)
    check(await p.locator('#arabic_enabled').isChecked() && await p.locator('#arabic_enabled').isDisabled(), 'Arabic always enabled and locked')
    const targetTz = lang === 'ar' ? 'Asia/Amman' : 'Asia/Riyadh'
    const locAuditBefore = auditCount('company.localization_updated')
    await p.selectOption('#localization-timezone', targetTz)
    await waitWire(p, 'saveLocalization', () => p.locator('form[wire\\:submit="saveLocalization"] button[type="submit"]').click())
    check((await p.locator('main#app-main').innerText()).includes(copy.localizationSaved), 'Localization saved status shown')
    await go(p, '/settings?section=localization')
    await ready(p)
    check(await p.inputValue('#localization-timezone') === targetTz && sql(`SELECT timezone FROM companies WHERE id=${co}`) === targetTz, 'Timezone persisted in DB and UI')
    check(auditCount('company.localization_updated') === locAuditBefore + 1, 'Localization audit event logged')
    if (targetTz !== origTz) {
      await p.selectOption('#localization-timezone', origTz)
      await waitWire(p, 'saveLocalization', () => p.locator('form[wire\\:submit="saveLocalization"] button[type="submit"]').click())
      check(sql(`SELECT timezone FROM companies WHERE id=${co}`) === origTz, 'Timezone restored after persistence check')
    }
    await p.evaluate(() => document.fonts.ready.then(() => true))
    check(await p.locator('#localization-timezone').evaluate(el => {
      const style = getComputedStyle(el)
      const ctx = document.createElement('canvas').getContext('2d')
      ctx.font = style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily
      const label = Array.from(el.options).find(o => o.value === 'Asia/Hebron').text
      return label.includes('GMT+2/+3') && ctx.measureText(label).width + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight) + 20 <= el.clientWidth
    }), 'Hebron offset fits beside dropdown arrow')
    await capture(p, 'J32-localization')

    // Currencies locked hold
    step('J32 W028', 'Currencies locked hold')
    await go(p, '/settings?section=currencies')
    await ready(p)
    const currText = await p.locator('main#app-main').innerText()
    check(currText.includes(copy.baseCurrencyLocked), 'Base currency lock notice displayed')
    const radiosDisabled = await p.locator('input[name="base_curr"]').evaluateAll(els => els.length === 3 && els.every(e => e.disabled))
    check(radiosDisabled && sql(`SELECT base_currency_code FROM companies WHERE id=${co}`) === 'ILS', 'Base currency radios locked and ILS preserved')
    await capture(p, 'J32-currencies')

    // Security hold (recent auth confirmation required; never submit credential)
    step('J32 W028', 'Security confirmation hold')
    await go(p, '/settings?section=security')
    await ready(p)
    await capture(p, 'J32-security')
    await Promise.all([
      p.waitForURL(u => local(u) && u.pathname === '/confirm-password'),
      p.locator('form[wire\\:submit="saveSecurity"] button[type="submit"]').click(),
    ])
    check(here(p).pathname === '/confirm-password', 'Security save redirects to recent-auth confirmation without modifying DB')

    // Company data export hold (owner-only, recent auth required)
    step('J32 W028', 'Data export hold')
    await go(p, '/settings?section=data')
    await ready(p)
    check(await p.locator('form[action$="/settings/company-data/download"]').count() === 0, 'No export download form without recent auth')
    check(await p.locator('button[wire\\:click="prepareCompanyDataDownload"]').count() === 1, 'Confirmation gate button shown for owner')
    await capture(p, 'J32-data-hold')

    // Users section (verify structure only; omit emails from results/logs)
    step('J32 W028', 'Users section read-only inspection')
    await go(p, '/settings?section=users')
    await ready(p)
    check(await p.locator('form[wire\\:submit="createUser"]').count() === 1, 'Owner sees add-member form')
    check(await p.locator('[wire\\:key^="member-row-"]').count() >= 4, 'Fixture members listed')
    // Intentionally skip screenshot so disposable fixture emails are not exported in image artifacts.

    // Roles section (Owner protected notice)
    step('J32 W028', 'Roles section protection')
    await go(p, '/settings?section=roles')
    await ready(p)
    await waitWire(p, 'selectRole', () => p.locator('button[wire\\:click*="Owner"]').click())
    const allDisabled = await p.locator('label[data-permission] input[type="checkbox"]').evaluateAll(els => els.length > 0 && els.every(e => e.disabled))
    check(allDisabled, 'Owner role permissions are read-only protected')
    await capture(p, 'J32-roles')

    // Document sequences (W065): blank prefix validation, save, reload persistence, restore
    step('J32 W065', 'Document sequences validation and persistence')
    await go(p, '/settings/sequences')
    await ready(p)
    const seqRow = p.locator(`tr[wire\\:key="doc-seq-row-${seqId}"]`)
    await seqRow.waitFor()
    const seqIdx = await seqRow.locator('input[type="text"]').getAttribute('wire:model')
    const idxNum = Number((seqIdx || '').match(/^sequences\.(\d+)\.prefix$/)?.[1])
    check(Number.isInteger(idxNum) && idxNum >= 0, 'Located quotation sequence row index')
    const seqAuditBefore = auditCount('settings.sequence.updated')
    const prefixInput = seqRow.locator(`input[wire\\:model="sequences.${idxNum}.prefix"]`)
    const padInput = seqRow.locator(`input[wire\\:model="sequences.${idxNum}.padding"]`)
    const saveBtn = seqRow.locator(`button[wire\\:click="updateSequence(${idxNum})"]`)
    await prefixInput.fill('')
    await waitWire(p, 'updateSequence', () => saveBtn.click())
    check(await seqRow.locator(`#sequence-${idxNum}-prefix-error`).innerText().then(t => t.includes(copy.seqErrorPrefix)), 'Blank prefix validation error displayed')
    check(await prefixInput.getAttribute('aria-invalid') === 'true', 'Invalid prefix sets aria-invalid')
    await prefixInput.fill(targetSeqPrefix)
    await padInput.fill(String(targetSeqPadding))
    await waitWire(p, 'updateSequence', () => saveBtn.click())
    check((await p.locator('main#app-main').innerText()).includes(copy.seqSaved), 'Sequence save feedback shown')
    await go(p, '/settings/sequences')
    await ready(p)
    const persistedSeq = sql(`SELECT prefix,padding FROM document_sequences WHERE id=${seqId} AND company_id=${co}`)
    check(persistedSeq === `${targetSeqPrefix}\t${targetSeqPadding}`, 'Sequence prefix and padding persisted')
    check(auditCount('settings.sequence.updated') === seqAuditBefore + 1, 'Sequence update audit event logged')
    await capture(p, 'W065-sequences')
    // Restore original quotation sequence configuration
    const seqRow2 = p.locator(`tr[wire\\:key="doc-seq-row-${seqId}"]`)
    await seqRow2.locator(`input[wire\\:model="sequences.${idxNum}.prefix"]`).fill(origSeqPrefix)
    await seqRow2.locator(`input[wire\\:model="sequences.${idxNum}.padding"]`).fill(origSeqPadding)
    await waitWire(p, 'updateSequence', () => seqRow2.locator(`button[wire\\:click="updateSequence(${idxNum})"]`).click())
    check(sql(`SELECT prefix,padding FROM document_sequences WHERE id=${seqId} AND company_id=${co}`) === `${origSeqPrefix}\t${origSeqPadding}`, 'Quotation sequence restored')

    // Taxes (W066): create, duplicate validation, edit + deactivate, reload persistence
    step('J32 W066', 'Tax rates create duplicate validation and edit')
    await go(p, '/settings/taxes')
    await ready(p)
    const taxAuditBefore = auditCount('settings.tax.saved')
    await waitWire(p, 'newTaxRate', () => p.locator('#tax-rate-add-trigger').click())
    await p.fill('#tax-code', synthTaxCode)
    await p.fill('#tax-name-ar', 'ضريبة تجريبية ' + tag)
    await p.fill('#tax-name-en', 'Synthetic Tax ' + tag)
    await p.fill('#tax-rate', '16')
    await p.selectOption('#tax-calculation', 'exclusive')
    await waitWire(p, 'save', () => p.locator('button[type="submit"][form="tax-rate-form"]').click())
    createdTaxId = sql(`SELECT id FROM tax_rates WHERE company_id=${co} AND code=${sqlStr(synthTaxCode)}`)
    check(/^\d+$/.test(createdTaxId), 'Synthetic tax rate created in DB')
    await go(p, '/settings/taxes')
    await ready(p)
    check(await p.locator(`tr[wire\\:key="tax-row-${createdTaxId}"]`).count() === 1, 'Created tax rate persists after reload')
    // Duplicate code error
    await waitWire(p, 'newTaxRate', () => p.locator('#tax-rate-add-trigger').click())
    await p.fill('#tax-code', synthTaxCode)
    await p.fill('#tax-name-ar', 'مكرر')
    await p.fill('#tax-rate', '10')
    await waitWire(p, 'save', () => p.locator('button[type="submit"][form="tax-rate-form"]').click())
    check(await p.locator('#tax-code-error').isVisible() && await p.getAttribute('#tax-code', 'aria-invalid') === 'true', 'Duplicate tax code rejected inline')
    check(Number(sql(`SELECT COUNT(*) FROM tax_rates WHERE company_id=${co} AND code=${sqlStr(synthTaxCode)}`)) === 1, 'Duplicate tax rejected without extra DB row')
    await waitWire(p, '$set', () => p.locator('[role="dialog"] button[wire\\:click*="showFormModal"]').click())
    await p.locator('.dialog-shell:has(#tax-rate-form)').waitFor({ state: 'detached' })
    // Edit and deactivate synthetic tax
    await waitWire(p, 'editTaxRate', () => p.locator(`#tax-rate-edit-trigger-${createdTaxId}`).click())
    await p.fill('#tax-rate', '15.5')
    await p.selectOption('#tax-calculation', 'inclusive')
    await p.uncheck('#taxActive')
    await waitWire(p, 'save', () => p.locator('button[type="submit"][form="tax-rate-form"]').click())
    await go(p, '/settings/taxes')
    await ready(p)
    const taxDb = sql(`SELECT CAST(rate AS CHAR),calculation,active FROM tax_rates WHERE id=${createdTaxId} AND company_id=${co}`).split('\t')
    check(/^15\.50*$/.test(taxDb[0]) && taxDb[1] === 'inclusive' && taxDb[2] === '0', 'Edited tax rate and inactive status persisted')
    check(auditCount('settings.tax.saved') === taxAuditBefore + 2, 'Tax create and edit logged audit events')
    await capture(p, 'W066-taxes')

    // Money accounts (W067): cash/bank fieldset toggle, create cash, ledger linkage, immutable type/currency on edit, deactivate
    step('J32 W067', 'Money account settings and ledger linkage')
    await go(p, '/settings/money-accounts')
    await ready(p)
    const accAuditBefore = auditCount('settings.money_account.updated')
    await waitWire(p, 'newAccount', () => p.locator('#money-account-add-trigger').click())
    await p.waitForFunction(() => document.querySelector('#money-account-bank-details')?.disabled)
    check(await p.locator('#money-account-bank-name').isDisabled() && await p.locator('#money-account-bank-details').isHidden(), 'Bank fieldset disabled for cash account')
    await p.selectOption('#money-account-type', 'bank')
    await p.waitForFunction(() => { const f = document.querySelector('#money-account-bank-details'); return f && !f.disabled })
    check(!await p.locator('#money-account-bank-name').isDisabled(), 'Bank fieldset enabled when switching to bank')
    await p.selectOption('#money-account-type', 'cash')
    await p.waitForFunction(() => { const f = document.querySelector('#money-account-bank-details'); return f && f.disabled })
    check(await p.locator('#money-account-bank-name').isDisabled(), 'Bank fieldset disabled again when returning to cash')
    await p.fill('#money-account-name-ar', synthCashAr)
    await p.fill('#money-account-name-en', synthCashEn)
    await p.selectOption('#money-account-currency', 'ILS')
    await waitWire(p, 'save', () => p.locator('button[type="submit"][form="money-account-form"]').click())
    createdAccountId = sql(`SELECT id FROM money_accounts WHERE company_id=${co} AND name_en=${sqlStr(synthCashEn)}`)
    check(/^\d+$/.test(createdAccountId), 'Synthetic cash money account created')
    const ledgerRow = sql(`SELECT l.account_type,l.normal_balance,l.is_control,p.system_key FROM money_accounts m JOIN ledger_accounts l ON l.id=m.ledger_account_id AND l.company_id=m.company_id JOIN ledger_accounts p ON p.id=l.parent_id AND p.company_id=l.company_id WHERE m.id=${createdAccountId} AND m.company_id=${co}`)
    check(ledgerRow === 'asset\tdebit\t0\tcash_control', 'Money account linked to child cash ledger account')
    await go(p, '/settings/money-accounts')
    await ready(p)
    await waitWire(p, 'editAccount', () => p.locator(`#money-account-edit-trigger-${createdAccountId}`).click())
    check(await p.locator('#money-account-type').isDisabled() && await p.locator('#money-account-currency').isDisabled(), 'Account type and currency immutable on edit')
    await p.fill('#money-account-name-en', synthCashEn + ' Off')
    await p.uncheck('#accActive')
    await waitWire(p, 'save', () => p.locator('button[type="submit"][form="money-account-form"]').click())
    await go(p, '/settings/money-accounts')
    await ready(p)
    const accCheck = sql(`SELECT m.is_active,l.name_en FROM money_accounts m JOIN ledger_accounts l ON l.id=m.ledger_account_id AND l.company_id=m.company_id WHERE m.id=${createdAccountId} AND m.company_id=${co}`)
    check(accCheck === `0\t${synthCashEn} Off`, 'Cash account deactivated and linked ledger renamed')
    check(auditCount('settings.money_account.updated') === accAuditBefore + 1, 'Money account update logged audit event')
    await capture(p, 'W067-money-accounts')

    step('J32 W067', 'Bank account validation and correction')
    const counts = () => sql(`SELECT (SELECT COUNT(*) FROM money_accounts WHERE company_id=${co}), (SELECT COUNT(*) FROM ledger_accounts WHERE company_id=${co})`).split('\t').map(Number)
    const [accountsBefore, ledgersBefore] = counts()
    bankStep = { method: 'newAccount' }
    await waitWire(p, 'newAccount', () => p.locator('#money-account-add-trigger').click())
    await p.selectOption('#money-account-type', 'bank')
    await p.locator('#money-account-bank-name').waitFor()
    await p.selectOption('#money-account-currency', 'ILS')
    await p.fill('#money-account-name-en', synthBankEn)
    const saveBank = async label => {
      await p.fill('#money-account-name-ar', label)
      bankStep = { method: 'save', label }
      await waitWire(p, 'save', () => p.locator('button[type="submit"][form="money-account-form"]').click())
      check(bankStep === null, 'Expected bank submission observed')
    }
    await saveBank(invalidBankLabel)
    const error = p.locator('#money-account-name-ar-error[role="alert"]')
    await error.waitFor()
    await localized(p)
    check((await error.innerText()).trim().length > 0 && await p.getAttribute('#money-account-name-ar', 'aria-invalid') === 'true' &&
      await p.getAttribute('#money-account-name-ar', 'aria-describedby') === 'money-account-name-ar-error', 'Overlong bank account label rejected with linked inline error')
    check(await p.inputValue('#money-account-type') === 'bank' && await p.inputValue('#money-account-currency') === 'ILS' &&
      await p.inputValue('#money-account-name-en') === synthBankEn && await p.locator('#money-account-bank-name').isEnabled(), 'Bank draft retained after rejection')
    const [accountsRejected, ledgersRejected] = counts()
    check(accountsRejected === accountsBefore && ledgersRejected === ledgersBefore, 'Rejected bank creates neither account nor ledger')
    await saveBank(synthBankAr)
    await p.locator('#money-account-form').waitFor({ state: 'detached' })
    await go(p, '/settings/money-accounts')
    await ready(p)
    const [accountsAfter, ledgersAfter] = counts()
    check(accountsAfter === accountsBefore + 1 && ledgersAfter === ledgersBefore + 1, 'Correction creates exactly one account and ledger')
    const bankId = sql(`SELECT m.id FROM money_accounts m
      JOIN ledger_accounts l ON l.id=m.ledger_account_id AND l.company_id=m.company_id
      JOIN ledger_accounts parent ON parent.id=l.parent_id AND parent.company_id=m.company_id
      WHERE m.company_id=${co} AND m.name_en=${sqlStr(synthBankEn)} AND m.name_ar=${sqlStr(synthBankAr)}
      AND m.account_type='bank' AND m.currency_code='ILS' AND m.is_active=1
      AND l.name_en=m.name_en AND l.name_ar=m.name_ar AND l.active=1 AND l.account_type='asset'
      AND l.normal_balance='debit' AND l.is_control=0 AND parent.system_key='bank_control'`)
    check(/^\d+$/.test(bankId), 'Corrected bank linked to matching active bank-control child')
    const bankRow = p.locator(`tr:has(#money-account-edit-trigger-${bankId})`)
    check(await bankRow.isVisible() && (await bankRow.innerText()).includes(lang === 'ar' ? synthBankAr : synthBankEn), 'Localized bank account visible after reload')

    // Purchase settings (W068)
    step('J32 W068', 'Purchase settings save and persistence')
    await go(p, '/settings/purchases')
    await ready(p)
    const purAuditBefore = auditCount('settings.purchases.saved')
    const purchaseState = () => sql(`SELECT default_payment_terms_days,default_receiving_warehouse_id,warn_duplicate_vendor_invoice FROM company_purchase_settings WHERE company_id=${co}`)
    const priorPurchase = purchaseState()
    await p.fill('#paymentTerms', '3651')
    const whId = sql(`SELECT id FROM warehouses WHERE company_id=${co} AND active=1 ORDER BY id LIMIT 1`)
    check(/^\d+$/.test(whId), 'Active warehouse exists')
    await p.selectOption('#receivingWarehouse', whId)
    // The native max constraint prevents a Livewire request. Observe the actual invalid event.
    const terms = p.locator('#paymentTerms')
    await terms.evaluate(el => el.addEventListener('invalid', () => { el.dataset.qaInvalid = 'true' }, { once: true }))
    await p.locator('form:has(#paymentTerms) button[type="submit"]').click()
    check(await terms.evaluate(el => el.dataset.qaInvalid === 'true' && el.validity.rangeOverflow && el.validationMessage.length > 0 &&
      document.activeElement === el), 'Browser rejects 3651 days and focuses payment terms')
    check(quotas.purchases === 0 && purchaseState() === priorPurchase && auditCount('settings.purchases.saved') === purAuditBefore, 'Invalid terms cause no save, settings change or audit')
    check(await p.inputValue('#receivingWarehouse') === whId && !(await p.locator('main#app-main').innerText()).includes(copy.purchaseSaved), 'Warehouse retained without false success')
    await p.fill('#paymentTerms', targetTerms)
    check(await terms.evaluate(el => el.validity.valid && !el.validationMessage), 'Corrected payment terms clear native error')
    await waitWire(p, 'save', () => p.locator('form[wire\\:submit="save"] button[type="submit"]').click())
    check((await p.locator('main#app-main').innerText()).includes(copy.purchaseSaved), 'Purchase settings saved status shown')
    await go(p, '/settings/purchases')
    await ready(p)
    check(await p.inputValue('#paymentTerms') === targetTerms && await p.inputValue('#receivingWarehouse') === whId, 'Purchase settings persisted after reload')
    check(sql(`SELECT default_payment_terms_days,default_receiving_warehouse_id FROM company_purchase_settings WHERE company_id=${co}`) === `${targetTerms}\t${whId}`, 'Purchase settings persisted in DB')
    check(auditCount('settings.purchases.saved') === purAuditBefore + 1, 'Purchase settings update audit event logged')
    await capture(p, 'W068-purchases')

    // Document settings & live preview (W069)
    step('J32 W069', 'Document preview and settings persistence')
    await go(p, '/settings?section=documents')
    await ready(p)
    const frame = p.locator('main#app-main iframe')
    check(await frame.count() === 1 && await frame.getAttribute('sandbox') === 'allow-same-origin' && await frame.getAttribute('src') === null, 'Preview iframe is sandboxed srcdoc without external src')
    await waitWire(p, '$set', () => p.locator('[role="tab"][wire\\:click*="quotation"]').click())
    check((await frame.getAttribute('srcdoc') || '').includes('QT-2026-0042'), 'Quotation preview renders sample quotation')
    await waitWire(p, '$set', () => p.locator('[role="tab"][wire\\:click*="customer_payment"]').click())
    check((await frame.getAttribute('srcdoc') || '').includes('REC-2026-0089'), 'Receipt preview renders sample receipt')
    await waitWire(p, '$set', () => p.locator('[role="tab"][wire\\:click*="invoice"]').click())
    const docAuditBefore = auditCount('settings.documents_updated')
    const targetTpl = lang === 'ar' ? 'modern' : 'compact'
    const targetColor = lang === 'ar' ? '#0f766e' : '#1e293b'
    const footerId = '#invoice_footer_' + lang
    await p.locator(`#template_${targetTpl}`).check()
    await p.locator(`#color_${targetColor.slice(1)}`).check({ force: true })
    // The document language is independent of the operator's interface language.
    await p.locator('#locale_' + lang).check()
    await p.fill(footerId, synthFooter)
    await p.waitForFunction(([txt]) => {
      const el = document.querySelector('main#app-main iframe')
      return el && (el.getAttribute('srcdoc') || '').includes(txt)
    }, [synthFooter])
    await waitWire(p, 'save', () => p.locator('form[wire\\:submit="save"] button[type="submit"]').click())
    check((await p.locator('main#app-main').innerText()).includes(copy.docSaved), 'Document settings saved banner shown')
    await go(p, '/settings?section=documents')
    await ready(p)
    check(await p.locator(`#template_${targetTpl}`).isChecked() && await p.locator('#locale_' + lang).isChecked() && await p.inputValue(footerId) === synthFooter, 'Document settings persisted after reload')
    check(sql(`SELECT template,accent_color,invoice_footer_${lang} FROM company_document_settings WHERE company_id=${co}`) === `${targetTpl}\t${targetColor}\t${synthFooter}`, 'Document settings persisted in DB')
    check(auditCount('settings.documents_updated') === docAuditBefore + 1, 'Document settings update audit event logged')
    await capture(p, 'W069-documents', { allowIframe: true })

    // Audit section verifies recorded settings events
    step('J32 W028', 'Audit log filter and hygiene')
    await go(p, '/settings?section=audit')
    await ready(p)
    await p.selectOption('#audit-group', 'settings')
    await waitWire(p, 'applyAuditFilters', () => p.locator('form[wire\\:submit="applyAuditFilters"] button[type="submit"]').click())
    const auditText = await p.locator('main#app-main').innerText()
    check(auditText.includes('settings.sequence.updated') || auditText.includes('settings.tax.saved') || auditText.includes('settings.documents_updated'), 'Audit log shows settings events')
    await capture(p, 'J32-audit', { allowActorName: true })
    const auditRows = p.locator('main tr[wire\\:key^="audit-row-"]')
    const rowIds = await auditRows.evaluateAll(rows => rows.map(row => row.getAttribute('wire:key').slice('audit-row-'.length)))
    check(rowIds.length > 0 && rowIds.every(id => /^\d+$/.test(id)), 'Filtered audit rows have numeric references')
    check(Number(sql(`SELECT COUNT(*) FROM audit_events WHERE company_id=${co} AND id IN (${rowIds.join(',')}) AND event_key LIKE 'settings.%'`)) === rowIds.length, 'Every displayed audit row belongs to the settings group')
    await p.locator('details:has(#audit-event) summary').click()
    await p.fill('#audit-event', 'settings.qa-no-matches-' + tag)
    await waitWire(p, 'applyAuditFilters', () => p.locator('form[wire\\:submit="applyAuditFilters"] button[type="submit"]').click())
    const emptyAudit = lang === 'ar' ? 'لا توجد أحداث تدقيق مسجلة حتى الآن.' : 'No audit events recorded yet.'
    check(await auditRows.count() === 0 && await p.getByText(emptyAudit, { exact: true }).isVisible(), 'Unmatched audit prefix shows localized empty state')
    await waitWire(p, 'clearAuditFilters', () => p.locator('button[wire\\:click="clearAuditFilters"]').click())
    check(await p.inputValue('#audit-group') === '' && await p.inputValue('#audit-event') === '' && await auditRows.first().isVisible(), 'Clearing audit filters restores events')

    // Disabled AI settings boundary (J33 / W023)
    step('J33 W023', 'Owner disabled AI boundary')
    await go(p, '/settings?section=ai')
    await ready(p)
    const aiText = await p.locator('#company-ai-control').innerText()
    check(aiText.includes(copy.aiGlobalBadge) && aiText.includes(copy.aiGlobalNotice), 'AI globally disabled hold displayed')
    check(await p.locator('#company-ai-confirm').count() === 0, 'No AI enable toggle rendered under global hold')
    const testBtn = p.locator('form button[type="submit"][wire\\:target="testConnection"]')
    check(await testBtn.count() === 1 && await testBtn.isDisabled(), 'DeepSeek test action disabled under global hold')
    check(await p.locator(launcher).count() === 0, 'No assistant launcher present when AI disabled')
    await capture(p, 'J33-ai-disabled-owner')
  })

  // 2. Mixed-grant and restricted-role verification
  await withContext('Viewer restricted settings', 'J32 J33 W023 W028 W065 W066 W067 W068 W069', async (p, finishSetup) => {
    await login(p, session.user.settings_actors.viewer)
    finishSetup(false)
    for (const sec of ['identity', 'localization', 'currencies', 'security']) {
      await go(p, `/settings?section=${sec}`, 200, '/settings', sec)
      await ready(p)
      check(await p.locator('main#app-main fieldset[disabled]').count() >= 1, `Viewer ${sec} is view-only`)
      check(await p.locator('main#app-main form button[type="submit"]').count() === 0, `Viewer ${sec} has no submit button`)
      check((await p.locator('main#app-main').innerText()).includes(copy.viewOnly), `Viewer ${sec} shows view-only legend`)
    }
    const hrefs = await navHrefs(p)
    for (const forbidden of ['/settings/taxes', '/settings/sequences', '/settings/money-accounts', '/settings/purchases', 'section=documents', 'section=ai', 'section=users', 'section=roles', 'section=audit', 'section=data']) {
      check(!hrefs.some(h => h.includes(forbidden)), 'Viewer nav omits ' + forbidden)
    }
    await capture(p, 'J32-viewer-identity')
    for (const denied of ['/settings/sequences', '/settings/taxes', '/settings/money-accounts', '/settings/purchases', '/settings/documents', conflictingDocs, '/settings?section=documents', '/settings?section=ai', '/settings?section=users', '/settings?section=roles', '/settings?section=audit', '/settings?section=data']) {
      await go(p, denied, 403)
    }
    await go(p, '/settings/ai', 403, '/settings', 'ai')
  })

  await withContext('Mixed-grant settings access', 'J32 J33 W023 W028 W065 W066 W067 W068 W069', async (p, finishSetup) => {
    await login(p, session.user.settings_actors.mixed)
    finishSetup(false)
    for (const allowed of ['/settings/sequences', '/settings/taxes', '/settings/money-accounts', '/settings/purchases']) {
      await go(p, allowed, 200)
      await ready(p)
    }
    const hrefs = await navHrefs(p)
    for (const ok of ['/settings/taxes', '/settings/sequences', '/settings/money-accounts', '/settings/purchases']) {
      check(hrefs.some(h => h.endsWith(ok)), 'Mixed nav includes ' + ok)
    }
    for (const denied of ['section=documents', 'section=ai', 'section=users', 'section=roles', 'section=audit', 'section=data']) {
      check(!hrefs.some(h => h.includes(denied)), 'Mixed nav omits ' + denied)
    }
    await go(p, '/settings/taxes', 200)
    await ready(p)
    await capture(p, 'J32-mixed-taxes')
    for (const denied of ['/settings/documents', conflictingDocs, '/settings?section=documents', '/settings?section=ai', '/settings?section=users', '/settings?section=roles', '/settings?section=audit', '/settings?section=data']) {
      await go(p, denied, 403)
    }
    await go(p, '/settings/ai', 403, '/settings', 'ai')
  })

  await withContext('Docs and non-owner AI staff boundary', 'J32 J33 W023 W028 W065 W066 W067 W068 W069', async (p, finishSetup) => {
    await login(p, session.user.settings_actors.doc_ai)
    finishSetup(false)
    const rDoc = await go(p, '/settings/documents', 200, '/settings', 'documents')
    await checkRedirect301(rDoc, 'section=documents')
    await checkDocsConflict(p)
    const rAi = await go(p, '/settings/ai', 200, '/settings', 'ai')
    await checkRedirect301(rAi, 'section=ai')
    await ready(p)
    const text = await p.locator('main#app-main').innerText()
    check(text.includes(copy.aiGlobalBadge) && text.includes(copy.aiGlobalNotice) && text.includes(copy.aiOwnerManaged), 'Non-owner AI staff sees global hold and owner-managed notice')
    check(await p.locator('main#app-main input[type="password"]').count() === 0, 'Non-owner AI staff receives no provider credential fields')
    check(await p.locator(launcher).count() === 0, 'No assistant launcher present')
    await capture(p, 'J33-ai-disabled-staff')
    for (const denied of ['/settings/sequences', '/settings/taxes', '/settings/money-accounts', '/settings/purchases', '/settings?section=users', '/settings?section=roles', '/settings?section=audit', '/settings?section=data']) {
      await go(p, denied, 403)
    }
  })

  const actor = session.user.settings_actors.assistant
  const tenant = actor.company_id
  const business = () => sql('SELECT ' + [
    'sales_invoices', 'purchases', 'posting_batches', 'posting_lines', 'stock_movements',
    'inventory_balances', 'ai_provider_connections',
  ].map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${tenant})`).join(','))
  const requests = () => Number(sql(`SELECT COUNT(*) FROM assistant_requests WHERE company_id=${tenant}`))
  const before = business()
  const initialRequests = requests()
  const unchanged = () => check(business() === before && invariantCounts() === baseline,
    'Assistant tenant business and provider counts unchanged, original tenant invariants intact')
  const noAccess = async p => {
    await ready(p)
    await localized(p)
    check(!await p.locator(launcher).count() && !await p.locator('[wire\\:name^="ai.assistant-"]').count(),
      'Dashboard omits launcher, dialog and Assistant component state')
  }
  await withContext('Global hold with configured policy', 'J33 W023', async (p, finishSetup) => {
    await login(p, actor)
    finishSetup()
    check(sql(`SELECT is_owner FROM company_user WHERE company_id=${tenant} AND user_id=${actor.user_id} AND status='active'`) === '1' &&
      sql(`SELECT enabled FROM ai_company_policies WHERE company_id=${tenant}`) === '1', 'Authorized owner and active tenant policy')
    await noAccess(p)
    const res = await go(p, '/settings/ai?open_assistant=1', 200, '/settings', 'ai')
    await checkRedirect301(res, 'section=ai')
    await ready(p)
    check(here(p).searchParams.get('open_assistant') === '1' && !await p.locator(launcher).count() &&
      (await p.locator('#company-ai-control').innerText()).includes(copy.aiGlobalNotice) &&
      !await p.locator('#company-ai-confirm').count(), 'Global hold prevents opening even with active policy and explicit link')
    check(requests() === initialRequests, 'No Assistant request under hold')
  })

  await withContext('Enabled tenant without Assistant grants', 'J33 W023', async (p, finishSetup) => {
    await login(p, session.user.settings_actors.restricted)
    finishSetup()
    await noAccess(p)
    const denied = await go(p, '/settings/ai?open_assistant=1', 403, '/settings', 'ai')
    await checkRedirect301(denied, 'section=ai')
    check(!await p.locator(launcher + ', #company-ai-control, .ai-composer').count() &&
      !/QA-BOOK|QA-SALMA|PRD-OIL-01|CUST-BASE/.test(await p.content()) && requests() === initialRequests,
      'No settings, Assistant, tenant records or requests through restricted link')
    unchanged()
  }, {})

  await withContext('Enabled deterministic Assistant', 'J33 W023 W018', async (p, finishSetup) => {
    fs.mkdirSync(witness, { recursive: true, mode: 0o700 })
    must(fs.realpathSync(witness) === witness && !(fs.statSync(witness).mode & 0o077), 'private discard fixture')
    must(!fs.existsSync(gate) && !fs.existsSync(receipt) && !fs.existsSync(rejected), 'clean discard fixture')
    await login(p, actor)
    finishSetup()
    step('J33 W023', 'Enabled owner redirect')
    const res = await go(p, '/settings/ai?open_assistant=1&from=qa', 200, '/settings', 'ai')
    await checkRedirect301(res, 'section=ai')
    await ready(p)
    await localized(p)
    const panel = p.locator('.ai-shell[role="dialog"][aria-modal="true"]')
    await panel.waitFor()
    check(here(p).searchParams.get('open_assistant') === '1' && here(p).searchParams.get('from') === 'qa' &&
      (await p.locator('#company-ai-control').innerText()).includes(lang === 'ar' ? 'مفعّل' : 'Active') &&
      await panel.locator('.ai-composer textarea').isEditable(), 'Redirect preserved query and opened authorized composer')
    await capture(p, 'W023-enabled-open', { panel: true, assistant: true })
    end('W023')

    const ask = async (prompt, handoff = false) => {
      await go(p, '/dashboard')
      await ready(p)
      await localized(p)
      ai.expected = 'showAssistant'
      await waitWire(p, 'showAssistant', () => p.locator('button.ai-launcher').click())
      const input = panel.locator('.ai-composer textarea')
      await input.waitFor()
      await input.fill(prompt)
      ai.prompt = prompt
      ai.expected = 'prepare'
      const send = () => panel.locator('.ai-send').click()
      if (handoff) {
        await Promise.all([p.waitForURL(u => local(u) && u.pathname === '/invoices/create'), send()])
        await ready(p)
      } else {
        await waitWire(p, 'prepare', send)
      }
      check(ai.expected === null, 'Only expected composer submission observed')
    }
    step('J33', 'Authorized read-only sales report')
    await ask(question)
    const heading = panel.locator('.ai-thread h3')
    await heading.waitFor()
    check((await heading.innerText()).trim() === (lang === 'ar' ? 'ملخص المبيعات' : 'Sales summary') &&
      (await panel.locator('.ai-thread').innerText()).includes('ILS') &&
      (await panel.locator('.ai-thread span.num[dir=ltr]').allTextContents()).some(v => /(^|\s)0\.00(\s|$)/.test(v)),
      'Localized sales summary shows zero sales for the empty tenant in ILS')
    const headingPeriod = heading.locator('xpath=following-sibling::p[1]')
    const caption = (await headingPeriod.innerText()).trim().replace(/\s+/g, ' ')
    check(!caption.includes('assistant_v2.') && caption.startsWith(lang === 'ar' ? 'الفترة ' : 'Period ') &&
      /^\d{4}-\d{2}-\d{2}$/.test((await headingPeriod.locator('bdi[dir=ltr]').innerText()).trim()) &&
      (caption.match(/\d{4}-\d{2}-\d{2}/g) || []).length === 1,
      'Today appears once with a localized label and an isolated date')
    check(requests() === initialRequests && before.split('\t').every(n => n === '0'), 'Empty fixture and no inference for the report')
    unchanged()
    await capture(p, 'J33-sales-report', { panel: true, assistant: true })

    step('J33 W018', 'Editable unsaved sales handoff')
    await ask(sale, true)
    const draft = here(p)
    ai.token = draft.searchParams.get('assistant')
    check(/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/.test(ai.token), 'Temporary draft reference issued')
    const digest = createHash('sha256').update(ai.token).digest('hex')
    const remaining = () => Number(sql(`SELECT COALESCE(MAX(expiration)-UNIX_TIMESTAMP(),0) FROM cache WHERE \`key\` LIKE '%ai-form-state:${digest}'`))
    ai.pendingMemory = remaining
    const remembered = () => p.evaluate(token => {
      const entry = JSON.parse(sessionStorage.getItem('accounting-assistant-form') || 'null')
      return entry?.token === token && entry.path === '/invoices/create'
    }, ai.token)
    const notice = lang === 'ar' ? 'نموذج قابل للتعديل وغير محفوظ' : 'Unsaved editable form'
    const qty = p.locator('.invoice-line input[id$="-quantity"]')
    const price = p.locator('.invoice-line input[id$="-unit-price"]')
    await p.locator('section[aria-label="' + notice + '"]').waitFor()
    check(await remembered() && remaining() > 0 && remaining() <= 600, 'Tab reference and finite server memory present')
    check((await p.locator('[data-combobox-id="invoice-customer-id"]').getAttribute('data-selected-label')).includes(lang === 'ar' ? 'سلمى' : 'Salma') &&
      (await p.locator('.invoice-line .line-product > details > summary > span > bdi[dir="ltr"]').innerText()).trim() === 'QA-BOOK' &&
      /^2(?:\.0+)?$/.test(await qty.inputValue()) && /^12(?:\.0+)?$/.test(await price.inputValue()),
      'Customer, product, quantity and unit price match the request')
    check(requests() === initialRequests + 1 && sql(`SELECT COUNT(*) FROM assistant_requests WHERE company_id=${tenant} AND user_id=${actor.user_id} AND provider='deterministic' AND status='form_ready' AND intent_kind='sales' AND connection_id IS NULL AND reserved_cost_micros=0 AND cost_status='no_text_call'`) === String(initialRequests + 1),
      'One deterministic sales handoff with no provider or reservation')
    await capture(p, 'J33-unsaved-invoice', { assistant: true })
    await p.locator('#invoice-optional-details > summary').click()
    const notes = p.locator('#invoice-notes')
    const edit = lang === 'ar' ? 'ملاحظة تجريبية' : 'Test note'
    await notes.fill(edit)
    await p.locator('#document-back').click()
    const exit = p.locator('[data-draft-exit]')
    await exit.waitFor()
    await exit.locator('button[x-ref="firstInput"]').click()
    await exit.waitFor({ state: 'hidden' })
    check(await notes.inputValue() === edit && await remembered() && ai.attempts === 0 && !fs.existsSync(rejected) && remaining() > 0,
      'Cancel exit preserves the manual edit and temporary memory without a discard')
    unchanged()
    end('J33')

    step('W018', 'Interrupted delivery and confirmed discard')
    const leave = async fail => {
      await p.locator('#document-back').click()
      await exit.waitFor()
      stage = fail ? 'Discard on interrupted delivery' : 'Discard on recovery'
      const ttl = remaining()
      check(await remembered() && ttl > 0 && ttl <= 600, 'Bounded memory pending before departure', { ttl })
      // Registered after the application listener. A cleanup on the next document alone
      // must not count as a successful pagehide.
      const csrfDigest = await p.evaluate(async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content
        if (!csrf) return null
        sessionStorage.removeItem('w018-pagehide')
        window.addEventListener('pagehide', event => {
          if (event.isTrusted && !sessionStorage.getItem('accounting-assistant-form')) {
            sessionStorage.setItem('w018-pagehide', 'cleared')
          }
        }, { once: true })
        const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(csrf))
        return Array.from(new Uint8Array(hash), b => b.toString(16).padStart(2, '0')).join('')
      })
      must(csrfDigest && !fs.existsSync(receipt) && !fs.existsSync(rejected), 'fresh owned departure')
      session.verifyServer()
      ai.departure = true
      ai.routed = false
      fs.writeFileSync(gate, JSON.stringify({ digest, csrfDigest, fail }), { flag: 'wx', mode: 0o600 })
      try {
        await Promise.all([
          p.waitForURL(origin + '/invoices'),
          exit.locator('[data-discard-edits]').click(),
        ])
        check(await p.evaluate(() => sessionStorage.getItem('w018-pagehide') === 'cleared'),
          'Trusted pagehide cleared the tab reference before the invoice list started')
        const deadline = Date.now() + 15000
        while (!fs.existsSync(receipt) && !fs.existsSync(rejected) && Date.now() < deadline) {
          await new Promise(resolve => setTimeout(resolve, 100))
        }
        session.verifyServer()
        check(!fs.existsSync(rejected) && !fs.existsSync(gate) && fs.existsSync(receipt),
          'Exactly one owned multipart discard reached the disposable server', { routed: ai.routed })
      } finally {
        ai.departure = false
        fs.rmSync(gate, { force: true })
      }
      const response = JSON.parse(read(receipt))
      fs.unlinkSync(receipt)
      ai.attempts++
      check(response.pending === true, 'Server confirmed pending memory before handling discard')
      await ready(p)
      await localized(p)
      check(!ai.departure && await p.evaluate(() => !sessionStorage.getItem('accounting-assistant-form')) &&
        !await p.locator('[data-entry-form]').count(), 'Confirmed exit clears tab memory and returns to invoice list')
      const after = remaining()
      const evidence = { http: response.status, private: response.private, noStore: response.noStore, ttl: after }
      if (fail) {
        check(response.status === 503 && response.private && response.noStore && after > 0 && after <= ttl,
          'Simulated delivery failure leaves only time-limited server state', evidence)
      } else {
        check(response.status === 204 && response.private && response.noStore &&
          after === 0 && ai.attempts === 2 &&
          sql(`SELECT COUNT(*) FROM cache WHERE \`key\` LIKE '%ai-form-state:${digest}'`) === '0', 'Real discard returns private 204 and removes server memory', evidence)
      }
      unchanged()
    }
    await leave(true)
    await go(p, draft.pathname + draft.search)
    await ready(p)
    await p.locator('section[aria-label="' + notice + '"]').waitFor()
    check(await remembered(), 'Same session can reopen the still-valid unsaved handoff')
    // Manual edits are not persisted by the handoff. Make this a dirty exit too.
    if (!await notes.isVisible()) await p.locator('#invoice-optional-details > summary').click()
    await notes.fill(edit + ' 2')
    await leave(false)
    check(requests() === initialRequests + 1, 'Recovery and disposal did not issue another Assistant request')
    await capture(p, 'W018-return', { assistant: true })
    await go(p, draft.pathname + draft.search, 409)
    check(!/QA-BOOK|QA-SALMA|Salma|سلمى/.test(await p.content()) && !await p.locator('[data-entry-form]').count(),
      'Discarded draft cannot be reopened or disclose form data')
    unchanged()
    check(!fs.existsSync(rejected) && !fs.existsSync(receipt), 'No extra discard deliveries')
    end('W018', 'PASS', 'Automatic departure beacon. Verified memory pending before each delivery. Delivery failure simulated with 503. No separate submit or pending screen exists.')
  }, ai)

  // Final invariants for the original settings tenant
  step('J32 J33', 'Final economic and AI invariants')
  check(invariantCounts() === baseline, 'Zero posting, stock, or AI rows created during settings checks')

  end('J32', 'PASS', 'Scoped web settings check. Excludes credential-confirmed security/data export saves, member/role edits, logo upload, sample PDF streaming, and bank identifiers.')

  end('W028', 'PARTIAL', 'Identity, localization, locked currency hold, security/data holds, users count, protected owner role, audit filter, and mixed grants. No member/role/currency mutations.')
  end('W065', 'PARTIAL', 'Quotation sequence blank-prefix error, save, reload persistence, audit, and restore.')
  end('W066', 'PARTIAL', 'Synthetic tax rate create, duplicate error, edit/deactivate, reload persistence, and audit.')
  end('W067', 'PARTIAL', 'Cash toggle, edit locks, deactivation, ledger rename and audit. Bank validation, correction, ledger linkage and reload. No bank identifiers entered.')
  end('W068', 'PARTIAL', 'Native terms rejection, corrected save, reload persistence, and audit.')
  end('W069', 'PARTIAL', '301 redirect including conflicting section and denied roles, sandboxed srcdoc live preview across 3 document types, save, reload persistence, and audit. No logo upload or PDF stream.')
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'settings-final', 'output dir argument')
  const outDir = 'settings-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J32 settings, mixed grants, holds, and J33 deterministic Assistant, W018 memory disposal',
    desktop,
    mobile,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    authFixturesApplied: false,
    safety: 'Synthetic disposable ReleaseUi data only. No providers, payments, external services, exports, or credentials logged.',
    locales: {},
    executedWithoutErrors: false,
  }
  for (const lang of ['ar', 'en']) {
    const row = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', runs: [], frames: {} }
    for (const key of ids) row[key] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
  }
  const flush = () => {
    const payload = JSON.stringify(results, null, 2) + '\n'
    must(!secretScan.test(payload), 'results secret scan')
    fs.writeFileSync(path.join(outDir, 'results.json'), payload, { mode: 0o600 })
  }
  flush()

  let browser
  try {
    must(validCandidate !== null, '40-hex candidate SHA required')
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
    const line = Array.from((err.stack || '').matchAll(/settings\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 1)[0] || null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

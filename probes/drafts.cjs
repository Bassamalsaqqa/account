'use strict'
// W055/W075 access only, W056, W060, W076, W081 and J13. Hosted disposable ReleaseUi session after both fixture patches.
// CANDIDATE=<pinned revision> node drafts.cjs drafts-final
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const routes = { W060: '/returns', W076: '/purchases', W081: '/purchase-returns', W056: '/invoices' }
const creates = { W055:'/invoices/create', W075:'/purchases/create' }
const invoiceQty = '.invoice-line .line-quantity input'
const ids = [...Object.keys(routes), ...Object.keys(creates), 'J13']
const out = 'drafts-final'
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
  must(owned(root).isDirectory() && owned(dir).isDirectory())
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
  const f = state.fixtures, d = f.drafts
  for (const role of ['reader', 'outside']) {
    must(user[role].email === role + '.' + user.email && user[role].password.length > 16)
  }
  must([d.W056.ar,d.W056.en].every(id => ulid.test(id)) && d.W056.ar !== d.W056.en)
  must([d.W060, d.W076.ar, d.W076.en, d.W081].every(id => ulid.test(id)) && d.W076.ar !== d.W076.en)
  must([d.other, d.unit, d.warehouse, f.sales_invoice.id, f.purchase.id].every(n => Number.isSafeInteger(n) && n > 0))
  must(d.other !== companyId && [d.purchaseDate, d.invoiceDate, d.due].every(v => /^\d{4}-\d\d-\d\d$/.test(v)))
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

  return {verifyServer, user, companyId, sql, f, d}
}

// Compare both companies in memory. Nothing from the database goes into evidence.
function proof({ sql, companyId: co, d, f }, lang) {
  const key = d.W076[lang]
  const id = sql("SELECT id FROM purchases WHERE company_id=" + co + " AND public_id='" + key + "'")
  must(/^[1-9]\d*$/.test(id))
  const rows = (table, where = '') => sql('SELECT * FROM ' + table + where + ' ORDER BY id')
  const stable = () => JSON.stringify([
    rows('purchases', ' WHERE id<>' + id), rows('purchase_lines', ' WHERE purchase_id<>' + id),
    ...['sales_returns','sales_return_lines','purchase_returns','purchase_return_lines','purchase_return_allocations',
      'document_sequences','inventory_balances','inventory_cost_states'].map(t => rows(t)),
    sql('SELECT ' + ['posting_batches','posting_lines','stock_movements','sales_invoices','customer_payments',
      'vendor_payments','goods_receipt_notes','purchase_confirmation_receipts'].map(t => '(SELECT COUNT(*) FROM '+t+')').join(','))
  ])
  const invoiceId = sql("SELECT id FROM sales_invoices WHERE company_id="+co+" AND public_id='"+d.W056[lang]+"'")
  must(/^[1-9]\d*$/.test(invoiceId))
  const invoiceExact = (qty, total) => sql("SELECT COUNT(*) FROM sales_invoices i JOIN sales_invoice_lines l ON l.sales_invoice_id=i.id AND l.company_id=i.company_id" +
    " WHERE i.id="+invoiceId+" AND i.company_id="+co+" AND i.public_id='"+d.W056[lang]+"' AND i.status='draft'" +
    " AND i.invoice_number IS NULL AND i.posted_at IS NULL AND i.posting_batch_id IS NULL AND i.currency_code='ILS'" +
    " AND i.notes='QA-W056-"+lang+"' AND i.warehouse_id="+d.warehouse+" AND i.document_locale='"+(lang==='ar'?'en':'ar')+"'" +
    " AND i.issue_date='"+d.invoiceDate+"' AND i.due_date='"+d.due+"' AND i.customer_id=(SELECT customer_id FROM sales_invoices WHERE id="+f.sales_invoice.id+" AND company_id="+co+")" +
    " AND l.product_sku='PRD-OIL-01' AND l.product_unit_id="+d.unit+" AND l.item_description='QA-OIL' AND l.quantity="+qty+
    " AND l.unit_price=80.25 AND l.line_total="+total+" AND i.grand_total_currency="+total+" AND i.grand_total_base="+total+
    " AND (SELECT COUNT(*) FROM sales_invoice_lines WHERE sales_invoice_id=i.id)=1") === '1'
  must(invoiceExact('3','240.75'))
  const otherSales = () => JSON.stringify([rows('sales_invoices',' WHERE id<>'+invoiceId),
    rows('sales_invoice_lines',' WHERE sales_invoice_id<>'+invoiceId)])
  const salesBaseline = otherSales()
  const baseline = stable()
  for (const [key, type, source, qty, total] of [
    ['W060','sales_return','sales_invoice','2','160.00'], ['W081','purchase_return','purchase','3','150.00']
  ]) {
    must(sql("SELECT COUNT(*) FROM " + type + "s r JOIN " + type + "_lines l ON l." + type + "_id=r.id AND l.company_id=r.company_id" +
      " JOIN " + source + "_lines s ON s.id=l." + source + "_line_id AND s.company_id=r.company_id AND s." + source + "_id=r." + source + "_id" +
      " WHERE r.public_id='" + d[key] + "' AND r.company_id=" + co + " AND r." + source + "_id=" + f[source].id +
      " AND r.status='draft' AND r.posting_batch_id IS NULL AND r.posted_at IS NULL AND r.grand_total_currency=" + total +
      " AND l.product_sku='PRD-OIL-01' AND l.quantity=" + qty + " AND l.line_total=" + total) === '1')
  }
  const edits = () => Number(sql("SELECT COUNT(*) FROM audit_events WHERE company_id=" + co + " AND event_key='purchase.draft.updated'"))
  const purchases = () => JSON.stringify([rows('purchases'),rows('purchase_lines'),edits()])
  const invoiceEdits = () => Number(sql("SELECT COUNT(*) FROM command_receipts WHERE company_id="+co+
    " AND action='sales_invoice.update' AND target_invoice_id="+invoiceId+" AND sales_invoice_id="+invoiceId))
  const snapshot = () => JSON.stringify([purchases(),rows('sales_invoices'),rows('sales_invoice_lines'),rows('command_receipts')])
  const exact = (qty, total) => sql("SELECT COUNT(*) FROM purchases p JOIN purchase_lines l ON l.purchase_id=p.id AND l.company_id=p.company_id" +
    " WHERE p.id=" + id + " AND p.company_id=" + co + " AND p.public_id='" + key + "' AND p.status='draft'" +
    " AND p.posting_batch_id IS NULL AND p.posted_at IS NULL AND p.purchase_number IS NULL AND l.stock_movement_id IS NULL" +
    " AND p.vendor_invoice_number='QA-W076-" + lang + "' AND p.notes='QA-W076' AND p.currency_code='ILS'" +
    " AND l.product_sku='PRD-OIL-01' AND l.quantity=" + qty + " AND l.unit_cost=51.25 AND l.line_total=" + total +
    " AND p.grand_total_currency=" + total + " AND p.grand_total_base=" + total +
    " AND (SELECT COUNT(*) FROM purchase_lines WHERE purchase_id=p.id)=1") === '1'
  must(exact('3','153.75'))
  return { snapshot, purchases, invoiceEdits, invoiceExact, exact, edits, intact: () => stable() === baseline && otherSales() === salesBaseline }
}

const here = page => {
  const u = new URL(page.url())
  must(local(u))
  return u.pathname
}
async function ready(p) {
  await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
  await p.evaluate(async () => {
    await document.fonts.ready
    await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)))
  })
}
async function login(p, user, lang) {
  const submit = async (selector, endpoint, dest) => {
    const [res] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'), p.locator(selector).click()
    ])
    must(res.status() === 302 && here(p) === dest)
  }
  const locale = async () => {
    if (await p.locator('html').getAttribute('lang') !== lang)
      await submit('form[action$="/locale"]:has(input[value="' + lang + '"]) button[type=submit]', '/locale', here(p))
    await ready(p)
    must(await p.locator('html').getAttribute('lang') === lang)
  }
  must((await p.goto(origin + '/login')).status() === 200)
  await locale()
  await p.fill('#email', user.email)
  await p.fill('#password', user.password)
  await submit('form:has(#email) button[type=submit]', '/login', '/dashboard')
  await locale()
}

// A single armed UI command per expected submit. No fresh confirmation or return posting.
async function protect(ctx, session, paths, gate, run) {
  await ctx.routeWebSocket('**/*', socket => { run.blocked++; socket.close() })
  await ctx.route('**/*', async route => {
    try {
      session.verifyServer()
      const req = route.request(), u = new URL(req.url())
      must(local(u))
      if (req.method() === 'GET') {
        if (req.isNavigationRequest()) must(paths.has(u.pathname))
        return await route.continue()
      }
      must(!run.blocked && req.method() === 'POST')
      const page = req.frame().page(), current = here(page)
      if (gate.setup && ['/login','/locale'].includes(u.pathname)) {
        must(req.isNavigationRequest() && (current === '/login' || (current === '/dashboard' && u.pathname === '/locale')))
        return await route.continue()
      }
      must(gate.editor && !gate.setup && wireUpdate.test(u.pathname))
      const components = req.postDataJSON().components
      must(components.length === 1)
      const [{ snapshot, calls, updates }] = components
      const { memo, data } = JSON.parse(snapshot)
      must(memo.origin === origin && '/' + memo.path === current)
      if (current === '/returns/create') {
        must(memo.name.endsWith('return-form') && !data.draftPublicId)
        must(Object.keys(updates).every(k => k==='lines.0.return_quantity' && updates[k]==='1'))
        must(calls.length <= 1)
        for (const {method,params} of calls) {
          if (method==='selectSource') {
            must(params.length===1 && ['',String(session.f.sales_invoice.id)].includes(params[0]))
            gate.picks.push(params[0])
          } else must(['$refresh','$commit','recalculate'].includes(method) && !params.length)
        }
        return await route.continue()
      }
      const bill = current === gate.bill + '/edit'
      const detail = current === gate.bill
      must(detail || (paths.has(current) && current.endsWith('/edit')))
      const invoice = current === gate.invoice + '/edit'
      if (invoice) {
        must(memo.name.endsWith('invoice-form') && data.isEditing === true && sha64(data.draftRevision))
        must(Object.entries(updates).every(([k,v]) => (k === 'notes' && v === 'QA-UNSAVED') ||
          (k === 'lines.0.quantity' && ['', '4'].includes(v))))
      }
      const fields = bill || invoice ? ['lines.0.quantity', 'notes'] : ['issue_date', 'return_date', 'notes']
      must(Object.keys(updates).every(k => !detail && fields.includes(k)))
      for (const { method, params } of calls) {
        if (bill && method === 'searchSelector' && ['vendor','product'].includes(params[0])) continue
        if (!detail && ['$commit', '$refresh', 'recalculate'].includes(method) && !params.length) continue
        must(calls.length === 1 && gate.once?.page === page && gate.once.method === method && gate.once.path === current)
        if (detail) {
          must(method === 'post' && memo.name.endsWith('purchase-detail') && gate.bill === '/purchases/' + data.publicId && !params.length &&
            data.reviewedDraftRevision === gate.once.old && sha64(gate.once.old) && gate.once.stillChanged())
        } else if (current.startsWith('/returns/')) {
          must(method === 'save' && JSON.stringify(params) === '[false]')
        } else must(method === 'saveDraft' && !params.length)
        const failSave = gate.once.failSave
        gate.once = null
        if (failSave) {
          must(invoice && method === 'saveDraft')
          return await route.fulfill({status:503, contentType:'text/html', body:'<div data-accounting-upgrade="true"></div>'})
        }
      }
      return await route.continue()
    } catch {
      run.blocked++
      await route.abort().catch(() => {})
    }
  })
}
const sha64 = v => /^[a-f0-9]{64}$/.test(v)
async function invoke(p, gate, method, action, stale = {}) {
  must(!gate.once)
  gate.once = { page: p, path: here(p), method, ...stale }
  const [res] = await Promise.all([
    p.waitForResponse(r => r.request().method() === 'POST' && wireUpdate.test(new URL(r.url()).pathname) &&
      r.request().postDataJSON().components.some(c => c.calls.some(x => x.method === method))),
    action()
  ])
  must(res.status() === (stale.failSave ? 503 : 200) && !gate.once)
}

async function localeRun(browser, session, lang, output, flush) {
  const ar = lang === 'ar', { f, d } = session, db = proof(session, lang)
  const details = Object.fromEntries(Object.keys(routes).map(k => [k, routes[k] + '/' + (k === 'W076' || k === 'W056' ? d[k][lang] : d[k])]))
  const paths = new Set(['/login','/dashboard','/returns/create', ...Object.values(routes), ...Object.values(creates), ...Object.values(details), ...Object.values(details).map(s => s+'/edit')])
  const vendor = ar ? 'مورد التوريدات الشاملة' : 'Global Supplies Vendor'
  const customer = ar ? 'شركة التجارة الحديثة' : 'Modern Trade Customer'
  const oil = ar ? 'زيت زيتون ممتاز' : 'Extra Virgin Olive Oil'
  const audit = require('./checks/audit.cjs')
  let key, stage
  const check = (ok, label, facts = {}) => {
    output[key].assertions.push({stage, check: label, ok: !!ok, ...facts})
    must(ok)
  }
  const localized = async p => {
    await ready(p)
    check(await p.evaluate(([l, dir]) => document.documentElement.lang === l && document.dir === dir &&
      getComputedStyle(document.documentElement).direction === dir, [lang, output.direction]), 'Language and computed direction')
  }
  const link = async (p, selector, dest) => {
    const a = p.locator(selector)
    await a.focus()
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === dest), p.keyboard.press('Enter')])
    await localized(p)
  }
  const capture = async (p, label) => {
    const main = p.locator('main#app-main')
    must([details.W076, ...Object.values(details).map(path => path + '/edit')].includes(here(p)))
    const values = await main.locator('input:visible,textarea:visible,select:visible').evaluateAll(els => els.map(e => e.value).join(' '))
    const visible = (await main.innerText()) + ' ' + values
    must(!pageLeakScan.test(visible) && !secretScan.test(visible) &&
      !/UI Release Tester|Synthetic (reader|outside)|AgyRel!|Draft!|[0-7][0-9A-HJKMNP-TV-Z]{25}/i.test(visible))
    must(!await p.locator('iframe,canvas:visible,[role=dialog]:visible,#account-options:visible,input[type=password]:visible').count())
    const size = p.viewportSize(), a = await p.evaluate(audit)
    const file = key + '-' + label + '__' + lang + '__' + size.width + 'x' + size.height + '.png'
    {
      const frame = file.replace('__','-viewport__')
      await p.screenshot({path:path.join(out,frame), animations:'disabled',caret:'hide'})
      output[key].screenshots.push(frame)
      output.frames[frame] = {...size, region:'original viewport',overflow:a.overflow,
        fieldCount:a.fields.length,fieldProblems:a.fields.filter(x => x.problems.length).length}
    }
    // The raw viewport above always keeps every action. Exclude fixed chrome only in the stitched scroll region.
    // The desktop summary footer is in normal flow, so retain it here too.
    const png = await main.screenshot({ animations:'disabled', caret:'hide', style:'.app-topbar, #app-sidebar, .app-skip-link { visibility: hidden !important } @media(max-width:856px) { [data-mobile-actions] { visibility: hidden !important } }' })
    fs.writeFileSync(path.join(out, file), png, { flag: 'wx', mode: 0o600 })
    output[key].screenshots.push(file)
    output.frames[file] = { ...size, region:'main#app-main', overflow:a.overflow, fieldCount:a.fields.length,
      fieldProblems:a.fields.filter(x => x.problems.length).length }
    check(a.overflow <= 1 && a.lang === lang && a.dir === output.direction, 'No horizontal page overflow', {width:size.width})
  }
  const totals = p => p.locator('main .document-summary-card p.text-primary bdi').innerText()
  const revision = p => p.locator('main button[wire\\:click="post"]').evaluate(button =>
    JSON.parse(button.closest('[wire\\:snapshot]').getAttribute('wire:snapshot')).data.reviewedDraftRevision)
  const editLink = edit => 'main a[href$="' + edit + '"]'
  const save = '[data-mobile-actions] button:not([data-mobile-confirm]):visible'
  const confirm = '[data-mobile-actions] button[data-mobile-confirm]'
  const textOf = async (p, selector) => (await p.locator(selector).innerText()).trim()
  const untouched = before => check(db.snapshot() === before && db.intact(), 'Draft headers, lines, allocations, stock, sequences and posting counts unchanged')

  async function fields(p, id, revised = false) {
    const bill = id === 'W076', sale = id === 'W060'
    const value = selector => p.inputValue(selector)
    if (id === 'W056') {
      const qty = revised ? '4' : '3', amount = revised ? '321.00' : '240.75'
      await p.waitForFunction(() => document.querySelector('#invoice-customer-id')?.value &&
        document.querySelector('#invoice-notes')?.getClientRects().length)
      check(here(p) === details.W056+'/edit' && await textOf(p,'[data-entry-form] h1') ===
        (ar ? 'تعديل مسودة الفاتورة' : 'Edit Invoice Draft'), 'Mounted saved invoice editor')
      const fieldPresentation = await p.evaluate(()=>{
        const field = document.querySelector('#invoice-customer-id')
        const unit = document.querySelector('.invoice-line .line-unit select')
        const style = getComputedStyle(unit)
        const cs = getComputedStyle(field)
        const ctx = document.createElement('canvas').getContext('2d')
        ctx.font = cs.font
        const available = field.clientWidth - parseFloat(cs.paddingInlineStart) - parseFloat(cs.paddingInlineEnd)
        const measured = ctx.measureText(field.value).width
        return { available, measured, customer: (innerWidth < 1200 || measured <= available) && field.title.includes(field.value) && !!field.value && (document.activeElement===field || getComputedStyle(field).textOverflow==='ellipsis'),
          unit:style.appearance==='none' && style.backgroundImage.includes('svg') && parseFloat(style.paddingInlineEnd)>=24 &&
            (style.direction==='rtl'? style.backgroundPositionX==='8px':style.backgroundPositionX.includes('100%')) }
      })
      check(fieldPresentation.customer && fieldPresentation.unit, 'Selected customer remains readable and unit disclosure is inset at the correct end', fieldPresentation)
      check((await value('#invoice-customer-id')).includes(customer) && await value('#invoice-issue-date') === d.invoiceDate &&
        await value('#invoice-due-date') === d.due && await value('#invoice-warehouse-id') === String(d.warehouse) &&
        await value('#invoice-currency-code') === 'ILS' && await value('#invoice-notes') === 'QA-W056-'+lang,
        'Saved customer, dates, warehouse, currency and expanded notes')
      const item = await textOf(p,'.invoice-line .line-product > details:not(.entry-line-details) > summary')
      check(await p.locator('[data-document-row]').count() === 1 && item.includes(oil) && item.includes('PRD-OIL-01') &&
        await value('.invoice-line .line-unit select') === String(d.unit) && await value(invoiceQty) === qty &&
        await value('.invoice-line input[id$="-item-description"]') === 'QA-OIL' &&
        await value('.invoice-line .line-price input') === '80.25' && await textOf(p,'.invoice-line .line-total bdi') === amount &&
        await textOf(p,'.document-total [data-document-total]') === amount+' ILS' && db.invoiceExact(qty,amount),
        'One saved product, unit, quantity, price and exact unposted invoice totals', {qty,amount})
      return
    }
    const title = bill ? (ar ? 'تعديل مسودة المشتريات' : 'Edit Purchase Draft') :
      sale ? (ar ? 'تعديل' : 'Edit') : (ar ? 'تعديل مردود المشتريات' : 'Edit Purchase Return')
    check(await textOf(p,'[data-entry-form] h1') === title, 'Localized edit heading')
    if (bill) {
      const qty = revised ? '4' : '3', amount = revised ? '205.00' : '153.75'
      const expected = {vendor, ref:'QA-W076-'+lang, date:d.purchaseDate, due:d.due, store:String(d.warehouse), language:ar?'en':'ar'}
      const snapshot = async () => p.evaluate(e=>{
        const value = id=>document.getElementById(id)?.value
        return { vendor:value('purchase-vendor')?.includes(e.vendor)===true,
          reference:value('supplier-number')===e.ref, date:value('purchase-purchase_date')===e.date,
          due:value('purchase-due_date')===e.due, warehouse:value('purchase-warehouse')===e.store,
          currency:value('purchase-currency')==='ILS', language:value('purchase-locale')===e.language,
          notes:value('purchase-notes')==='QA-W076', visible:!!document.getElementById('purchase-notes')?.getClientRects().length }
      },expected)
      const atRender=await snapshot()
      const startTime=Date.now()
      await p.waitForFunction(()=>!!document.getElementById('purchase-vendor')?.value &&
        !!document.getElementById('purchase-notes')?.getClientRects().length,undefined,{timeout:2500}).catch(()=>{})
      const actual=await snapshot()
      check(Object.values(actual).every(Boolean),'Saved supplier, reference, dates, warehouse, notes, currency and opposite document language',
        {atRender,actual,waitMs:Date.now()-startTime})
      const item = await textOf(p,'.purchase-entry .line-product summary')
      check(await p.locator('[data-document-row]').count() === 1 && item.includes(oil) && item.includes('PRD-OIL-01') &&
        await value('#line-unit-0') === String(d.unit) && await value('#line-description-0') === 'QA-OIL' &&
        await value('#line-quantity-0') === qty && await value('#line-unit_cost-0') === '51.25' &&
        await textOf(p,'.line-total output bdi') === amount && await textOf(p,'[data-document-total]') === amount + ' ILS' &&
        db.exact(qty,amount), 'Single saved product, unit, description, quantity and exact purchase total', {qty, amount})
      return
    }
    const qty = sale ? '2' : '3', cap = sale ? '4' : '14'
    const sourceSummary = sale ? await textOf(p,'#sales-return-invoice') : ''
    const source = sale ? f.sales_invoice.number : d.purchaseNumber
    const form = await textOf(p,'[data-entry-form]')
    check(!!source && form.includes(source) && form.includes(sale ? customer : vendor) &&
      (sale ? !await p.locator('select#sales-return-invoice, input#sales-return-invoice').count() &&
        [source,customer,d.invoiceDate,'ILS'].every(v => sourceSummary.includes(v))
        : await p.getAttribute('#return_date','min') === d.purchaseDate && !await p.locator('#return-source').count()),
      'Posted source and party retained with no source switch')
    const note = sale ? '#sales-return-notes' : '#notes'
    check(await value(sale ? '#sales-return-date' : '#return_date') === (sale ? d.invoiceDate : d.purchaseDate) &&
      await value(sale ? '#sales-return-reason' : '#reason') === (sale ? 'QA-SALES' : 'QA-SUPPLY') &&
      await value(note) === 'QA-' + id && await p.isVisible(note), 'Stored date, reason and expanded notes')
    const article = p.locator('[data-entry-form] article')
    const numbers = await article.locator('dl dd bdi[dir=ltr]').allTextContents()
    const original = sale ? '5,1' : '20,2,18'
    check(await article.count() === 1 && (await article.innerText()).includes('PRD-OIL-01') &&
      (await article.locator('h3').innerText()).trim() === (sale ? oil : 'زيت زيتون ممتاز - عبوة 1 لتر') &&
      numbers.join(',') === original && await article.locator('p.font-semibold bdi[dir=ltr]').innerText() === cap &&
      new RegExp('^' + qty + '(?:\\.0+)?$').test(await article.locator('[data-touch-stepper] input').inputValue()),
      'Original item, prior returns, remaining capacity and saved quantity', {qty, cap})
    const amounts = await p.locator('[data-testid=return-totals-summary] dd bdi[dir=ltr]').allTextContents()
    check(amounts.join('|') === (sale ? '320.00 ILS|160.00 ILS|160.00 ILS' : '900.00 ILS|150.00 ILS|750.00 ILS'),
      'Exact before, return and after amounts in isolated LTR runs')
  }

  async function editor(p, gate) {
    const id = key, detail = details[id], edit = detail + '/edit'
    const bill = id === 'W076', sale = id === 'W060'
    const invoice = id === 'W056'
    const qty = invoice ? invoiceQty : bill ? '#line-quantity-0' : sale ? '#sales-return-quantity-0' : '#purchase-return-quantity-0'
    const invalid = bill || invoice ? qty : sale ? '#sales-return-date' : '#return_date'
    const note = invoice ? '#invoice-notes' : bill ? '#purchase-notes' : sale ? '#sales-return-notes' : '#notes'
    const before = db.snapshot()
    if (sale) {
      stage = 'Interrupted invoice replacement in populated new return'
      gate.picks = []
      const q = await p.context().newPage()
      check((await q.goto(origin+'/returns/create')).status()===200,'Return form opened')
      await localized(q)
      const source=q.locator('select#sales-return-invoice')
      const original=String(f.sales_invoice.id)
      await source.selectOption(original)
      await q.locator(qty).waitFor()
      await q.locator(qty).fill('1')
      const [preview] = await Promise.all([
        q.waitForResponse(r=>wireUpdate.test(new URL(r.url()).pathname) && r.request().method()==='POST' &&
          r.request().postDataJSON().components.some(c=>c.updates['lines.0.return_quantity']==='1')),
        q.locator(qty).blur()
      ])
      check(preview.status()===200 && !await preview.finished(),'Quantity change returned a successful preview')
      await ready(q)
      await q.waitForFunction(()=>!document.querySelector('select#sales-return-invoice').disabled)
      check(await source.inputValue()===original,'Selected the posted invoice using the guarded form')
      await q.evaluate(() => {
        const read=Response.prototype.text
        window.returnsLost=0
        Response.prototype.text=async function() {
          const body=await read.call(this)
          if(this.ok && this.url && new URL(this.url).origin===location.origin && /livewire.*update/.test(this.url)){
            if (++window.returnsLost===2) Response.prototype.text=read
            throw new TypeError('fixture: interrupted response body')
          }
          return body
        }
      })
      await source.selectOption('')
      const review=q.locator('[data-operation-review]:visible')
      await review.waitFor()
      check(await source.isDisabled() && await source.inputValue()===original &&
        await q.locator(qty).inputValue()==='1' && !await q.locator('[data-stepper-recovery-card]').count(),
        'Source loss retains the original invoice and quantity with one form recovery action')
      await review.click()
      await q.waitForFunction(()=>window.returnsLost===2 && !document.querySelector('[data-operation-review]').disabled)
      check(await source.isDisabled() && await review.isVisible(),'Failed refresh keeps source locked')
      await review.click()
      await q.waitForFunction(()=>!document.querySelector('select#sales-return-invoice').disabled)
      check(await source.inputValue()===original && await q.locator(qty).inputValue()==='1' &&
        JSON.stringify(gate.picks)===JSON.stringify([original,'']),'Review restores original inputs without replay')
      await source.selectOption('')
      await q.locator(qty).waitFor({state:'detached'})
      check(await source.inputValue()==='' && gate.picks.length===3,'Only explicit reselection clears the previous source')
      await q.close()
      untouched(before)
    }
    stage = 'Register to saved draft'
    check((await p.goto(origin + routes[id])).status() === 200, 'Register returned HTTP 200')
    await localized(p)
    const row = 'a[data-row-link][href$="' + detail + '"]'
    check((await p.locator('main tr').filter({has:p.locator(row)}).innerText()).includes(ar ? 'مسودة' : 'Draft'),
      'Register row is a draft')
    await link(p, row, detail)
    await link(p, editLink(edit), edit)
    stage = 'Saved values and keyboard'
    await fields(p, id)
    const input = p.locator(qty)
    if (invoice) await input.focus()
    if (bill) {
      await p.keyboard.press('Alt+n')
      check(await p.locator('#purchase-product-search:focus').count() === 1, 'Alt+N focuses the product search')
      await p.keyboard.press('Escape')
      await p.locator('#purchase-product-search[aria-expanded=false]').waitFor()
      await ready(p)
      await input.focus()
    }
    check(await input.evaluate((e,isInvoice) => document.activeElement === e && getComputedStyle(e).direction === 'ltr' &&
      (isInvoice ? !!e.getAttribute('aria-label') && e.getBoundingClientRect().height >= 36 :
        !!e.labels.length && e.getBoundingClientRect().height >= 48), invoice), 'Labelled LTR quantity focused at desktop size')
    await p.keyboard.press('Tab')
    check(await input.evaluate(e => document.activeElement === e.nextElementSibling), 'Tab reaches the increment button')
    await p.keyboard.press('Shift+Tab')
    check(await input.evaluate(e => e === document.activeElement && e.selectionStart === 0 && e.selectionEnd === e.value.length),
      'Shift+Tab restores quantity focus and selects the existing value')
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      const saveLabel = ar ? (id === 'W081' ? 'حفظ المسودة' : 'حفظ كمسودة') : (sale ? 'Save as Draft' : 'Save Draft')
      const confirmLabel = invoice ? (ar ? 'اعتماد الفاتورة' : 'Confirm invoice') : bill ? (ar ? 'اعتماد فاتورة الشراء' : 'Confirm purchase') : (ar ? 'اعتماد المردود' : 'Confirm return')
      check(await textOf(p,save) === saveLabel && await textOf(p,confirm) === confirmLabel, 'Localized save and confirm buttons')
      for (const selector of [save, confirm]) {
        const button = p.locator(selector)
        await button.click({trial:true})
        const box = await button.boundingBox()
        check(box && box.height >= (size === mobile ? 44 : 36) && box.width >= 44 && box.y >= 0 && box.y+box.height <= size.height+1,
          selector === save ? 'Save is reachable' : 'Confirm is reachable without activation', {width:size.width})
      }
      if (size === mobile) check(await p.locator('[data-mobile-actions]').evaluate(e =>
        ['fixed','sticky'].includes(getComputedStyle(e).position)), 'Mobile action bar anchored')
      await input.evaluate(e => e.scrollIntoView({ block:'center', behavior:'instant' }))
      check(await input.evaluate((e,min) => e.scrollWidth <= e.clientWidth + 1 && e.getBoundingClientRect().height >= min,
        invoice && size === desktop ? 36 : 44),
        'Saved quantity fits in the visible field', {width:size.width})
      check(await p.locator('.app-skip-link').evaluate(e => !e.matches(':focus') && e.getBoundingClientRect().bottom <= 0),
        'Unfocused skip link remains outside the viewport', {width:size.width})
      if (!bill && !invoice) {
        const last = p.locator('[data-entry-form] article').last()
        await last.evaluate(e => e.scrollIntoView({block:'start',behavior:'instant'}))
        await ready(p)
        check(await last.evaluate(e => {
          const action = document.querySelector('[data-mobile-actions]').getBoundingClientRect()
          const r = e.getBoundingClientRect()
          return r.bottom <= Math.min(action.top,innerHeight)+1
        }), 'Last return line clears the action bar on scroll', {width:size.width})
        await input.evaluate(e => e.scrollIntoView({ block:'center', behavior:'instant' }))
      }
      await capture(p,'saved')
    }

    const finishQuantity = ar ? 'أدخل الكمية.' : 'Enter the quantity.'
    stage = 'Invalid draft save'
    await p.fill(note,'QA-UNSAVED')
    await p.fill(invalid,'')
    if (invoice) {
      await input.blur()
      const hint = '.invoice-line .line-quantity > span[role=status]'
      await p.locator(hint).waitFor()
      check(await textOf(p,hint) === finishQuantity, 'Blank quantity shows the localized completion hint')
      await ready(p)
    }
    await p.locator(save).focus()
    await invoke(p, gate, sale ? 'save' : 'saveDraft', () => p.keyboard.press('Enter'))
    const errorSelector = invoice ? '.invoice-line .line-quantity [id$="-quantity-error"]' : invalid+'-error'
    await p.locator(errorSelector + '[role=alert]').waitFor()
    await p.waitForFunction(sel => document.activeElement === document.querySelector(sel), invalid)
    await ready(p)
    const message = await textOf(p,errorSelector)
    check((invoice ? message === finishQuantity : message.includes(bill ? (ar ? 'الكمية في البند 1' : 'line 1 quantity') : (ar ? 'أدخل تاريخ الإرجاع.' : 'Enter the return date.'))) &&
      (await textOf(p,'[data-form-attention][role=alert]')) === (ar ? 'راجع الحقول المعلّمة وحاول مرة أخرى.' : 'Check the highlighted fields and try again.') &&
      (await textOf(p,'main')).split(message).length === 2, 'Localized focusable summary plus one detailed field instruction')
    check(await p.locator(invalid).evaluate(e => {
      const error = document.getElementById(e.id + '-error')
      return e.matches(':focus[aria-invalid=true]') && e.getAttribute('aria-describedby')?.split(' ').includes(error.id) &&
        [e,error].every(el => {
          const r = el.getBoundingClientRect()
          return r.top >= 0 && r.bottom <= innerHeight && el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2))
        })
    }), 'First invalid field focused with visible linked error clear of sticky actions')
    check(await p.inputValue(note) === 'QA-UNSAVED' && await p.inputValue(invalid) === '', 'Unsaved inputs retained')
    untouched(before)
    await capture(p,'validation')

    stage = 'Back without saving'
    await p.fill(invalid, bill || invoice ? '4' : sale ? d.invoiceDate : d.purchaseDate)
    if (invoice) {
      await input.blur()
      await p.locator('[data-mobile-actions] [data-document-total]').filter({hasText:'321.00 ILS'}).waitFor()
    }
    {
      const back = p.locator('#document-back')
      await back.click()
      await p.locator('#discard-impact').waitFor()
      check((await textOf(p,'#discard-impact')).includes(lang === 'ar' ? 'المسودة المحفوظة' : 'saved draft'), 'Discard applies to edits only')
      await p.keyboard.press('Escape')
      await p.locator('#discard-title').waitFor({state:'hidden'})
      check(await p.inputValue(note) === 'QA-UNSAVED', 'Cancel keeps draft edits')
      if (invoice) {
        check(await input.inputValue() === '4', 'Cancel preserves the corrected quantity')
        untouched(before)
      }
      await back.click()
      await link(p, '[data-discard-edits]', detail)
    }
    await p.locator(editLink(edit)).click({trial:true})
    check(here(p) === detail && !((await textOf(p,'main')).includes('QA-UNSAVED')), 'Back returns to same draft with Edit reachable')
    untouched(before)
    await p.setViewportSize(desktop)
    await link(p, editLink(edit), edit)
    await fields(p, id)
    untouched(before)
    if (invoice) {
      stage = 'Save and reopen revised invoice'
      const purchasesBefore = db.purchases(), editsBefore = db.invoiceEdits()
      await input.fill('4')
      await input.blur()
      await p.locator('.document-total [data-document-total]').filter({hasText:'321.00 ILS'}).waitFor()
      untouched(before)
      stage = 'Interrupted saved invoice update'
      await invoke(p,gate,'saveDraft',() => p.locator(save).click(), {failSave:true})
      const review = p.locator('[data-operation-review]:visible')
      await review.waitFor()
      const banner = p.locator('#maintenance-upgrade-banner')
      await banner.waitFor()
      check(here(p) === edit && await input.inputValue() === '4' && await review.count() === 1,
        'Failed save leaves the revised quantity and one review action')
      untouched(before)
      await banner.locator('button').click()
      await review.click()
      await review.waitFor({state:'hidden'})
      await ready(p)
      check(here(p) === edit && await input.inputValue() === '4' && await p.locator(save).isEnabled() &&
        await p.locator('.document-total [data-document-total]').filter({hasText:'321.00 ILS'}).isVisible(),
        'Review retains the revised total and enables explicit retry without replay')
      untouched(before)
      stage = 'Retry and reopen revised invoice'
      await invoke(p,gate,'saveDraft',() => p.locator(save).click())
      await p.waitForURL(origin + detail)
      await localized(p)
      check(db.invoiceExact('4','321.00') && db.invoiceEdits() === editsBefore+1 && db.intact() && db.purchases() === purchasesBefore,
        'One update receipt for the same unnumbered draft without posting, stock, payment or other document changes')
      const after = db.snapshot()
      await link(p,editLink(edit),edit)
      await fields(p,id,true)
      await capture(p,'reopened')
      untouched(after)
    }
    gate.completed.add(id)
    if (!bill) return

    key = 'J13'
    stage = 'Review the original purchase in another tab'
    const stale = await p.context().newPage()
    must((await stale.goto(origin + detail)).status() === 200)
    await localized(stale)
    const old = await revision(stale), updates = db.edits()
    check(sha64(old) && await totals(stale) === '153.75 ILS' && db.exact('3','153.75'), 'Original three-unit review totals 153.75 ILS')
    await capture(stale,'before')
    stage = 'Save revised quantity in editor'
    await p.bringToFront()
    await input.fill('4')
    await p.waitForFunction(() => document.querySelector('[data-document-total]')?.innerText.trim() === '205.00 ILS')
    await invoke(p,gate,'saveDraft',() => p.keyboard.press('Control+s'))
    await p.waitForURL(origin + detail)
    await localized(p)
    const current = await revision(p)
    const changed = () => db.exact('4','205.00') && db.edits() === updates+1
    check(changed() && db.intact() && sha64(current) && current !== old && await totals(p) === '205.00 ILS',
      'One authorized draft edit persisted four units, 205.00 ILS and a new revision')
    const after = db.snapshot()
    stage = 'Attempt stale confirmation once'
    await stale.bringToFront()
    check(await revision(stale) === old && await totals(stale) === '153.75 ILS', 'Other tab still displays the earlier review')
    await invoke(stale,gate,'post',() => stale.locator('main button[wire\\:click="post"]').click(), {old, stillChanged:changed})
    const warning = ar ? 'تغيّرت المسودة.' : 'This draft changed.'
    await stale.locator('main [role=alert]').filter({hasText:warning}).waitFor()
    await ready(stale)
    check(await totals(stale) === '205.00 ILS' && changed(), 'Stale confirmation refused with localized warning and revised total')
    untouched(after)
    await capture(stale,'refused')
    stage = 'Refresh and review revised inputs'
    await stale.reload()
    await localized(stale)
    check(await revision(stale) === current && await totals(stale) === '205.00 ILS', 'Explicit refresh shows the revised review')
    await link(stale,editLink(edit),edit)
    await fields(stale,id,true)
    await capture(stale,'reopened')
    untouched(after)
    await stale.close()
  }

  const completed = new Set()
  for (const role of ['editor','reader','outside']) {
    const run = { name:role, blocked:0, runtimeErrors:0 }
    const gate = { setup:true, editor:role === 'editor', bill:details.W076, invoice:details.W056, completed }
    const ctx = await browser.newContext({ viewport:desktop, deviceScaleFactor:1, locale:ar ? 'ar-PS' : 'en-GB',
      timezoneId:'Asia/Hebron', colorScheme:'light', reducedMotion:'reduce', serviceWorkers:'block', acceptDownloads:false })
    ctx.setDefaultTimeout(12000)
    ctx.setDefaultNavigationTimeout(20000)
    ctx.on('page', p => {
      p.on('pageerror', () => run.runtimeErrors++)
      p.on('dialog', async dialog => {
        if (gate.leaving === p && dialog.type() === 'beforeunload') return dialog.accept()
        run.runtimeErrors++
        await dialog.dismiss()
      })
    })
    output.runs.push(run)
    try {
      stage = 'Private sign in'
      await protect(ctx,session,paths,gate,run)
      let p = await ctx.newPage()
      await login(p,gate.editor ? session.user : session.user[role],lang)
      gate.setup = false
      for (const id of [...Object.keys(routes), ...(role === 'outside' ? [] : Object.keys(creates))]) {
        key = id
        try {
          if (gate.editor && creates[id]) {
            stage = 'Authorized create form mount'
            const before = db.snapshot(), target = creates[id]
            const res = await p.goto(origin + target)
            await localized(p)
            const heading = id === 'W055' ? (ar ? 'فاتورة مبيعات جديدة' : 'New Sales Invoice') :
              (ar ? 'مسودة مشتريات جديدة' : 'New Purchase Draft')
            check(res.status() === 200 && here(p) === target && !res.request().redirectedFrom() &&
              await textOf(p,'[data-entry-form] h1') === heading && await p.isVisible(id === 'W055' ? '#invoice-customer-id' : '#purchase-vendor'),
              'Authorized create form mounted in the selected language')
            untouched(before)
            completed.add(id)
          } else if (gate.editor) {
            await editor(p,gate)
          } else {
            stage = role === 'reader' ? 'Stock-only member' : 'Different company owner'
            const before = db.snapshot(), target = creates[id] || details[id] + '/edit'
            const res = await p.goto(origin + target)
            check(here(p) === target && res.status() === (role === 'reader' ? 403 : 404) && !res.request().redirectedFrom(),
              'Authenticated access denied', {http:res.status()})
            check(!/QA-(?:W0|SALES|SUPPLY|OIL)|PRD-OIL-01|data-entry-form|invoice-customer-id|invoice-notes|invoice-line-|Modern Trade Customer|شركة التجارة الحديثة|Global Supplies Vendor|مورد التوريدات الشاملة|sales-return-invoice|purchase-vendor|id="return_date"/.test(await res.text()),
              'Denied response contains no draft markers or editor')
            untouched(before)
          }
          check(!run.blocked && !run.runtimeErrors && !gate.once, 'No blocked requests or page errors')
          if (!gate.editor) completed.add(role + id)
          if ((creates[id] ? role === 'reader' : role === 'outside') && completed.has(id) && completed.has('reader' + id) && output[id].status !== 'FAIL')
            output[id].status = 'PASS'
          if (key === 'J13') output.J13.status = 'PASS'
        } catch {
          output[key].status = 'FAIL'
          output[key].exceptions.push({ stage, reason:'Journey stopped' })
          if (run.blocked || run.runtimeErrors || gate.once || !db.intact()) break
          // Isolate a failed editor's unsaved state from the next independent route.
          if (gate.editor) {
            for (const page of ctx.pages()) await page.close()
            p = await ctx.newPage()
            gate.leaving = null
          }
        } finally {
          flush()
        }
      }
    } catch {
      for (const id of [...Object.keys(routes), ...(role === 'outside' ? [] : Object.keys(creates))]) {
        output[id].status = 'FAIL'
        output[id].exceptions.push({ stage, reason:'Session stopped' })
      }
    } finally {
      await ctx.close()
      flush()
    }
  }
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === out)
  fs.mkdirSync(out, {mode:0o700})
  const candidate = process.env.CANDIDATE || ''
  const results = { candidate:sha40.test(candidate) ? candidate : null, executedWithoutErrors:false,
    scope:'Synthetic saved drafts, stale purchase review and create form access only', desktop, mobile, sizes,
    theme:'light', deviceScaleFactor:1, timezone:'Asia/Hebron', motion:'reduce', authFixturesApplied:false, locales:{} }
  for (const lang of ['ar','en']) {
    const data = results.locales[lang] = { direction:lang === 'ar' ? 'rtl' : 'ltr', runs:[], frames:{} }
    for (const id of ids) data[id] = {status:'NOT_RUN', assertions:[], screenshots:[], exceptions:[]}
    for (const id of Object.keys(creates)) data[id].scope = 'Authorized mount and stock-only denial only'
  }
  const flush = () => {
    const cases = Object.values(results.locales).flatMap(l => ids.map(id => l[id]))
    results.totals = { assertions:cases.reduce((n,c) => n+c.assertions.length,0),
      failures:cases.filter(c => c.status === 'FAIL').length, unrun:cases.filter(c => c.status === 'NOT_RUN').length, partial:0 }
    const payload = JSON.stringify(results,null,2) + '\n'
    must(!secretScan.test(payload))
    fs.writeFileSync(path.join(out,'results.json'),payload,{mode:0o600})
  }
  let browser
  try {
    must(results.candidate)
    const session = loadSession()
    results.authFixturesApplied = true
    browser = await require('./browser.cjs')()
    for (const lang of ['ar','en']) await localeRun(browser,session,lang,results.locales[lang],flush)
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(l => l.runs.length === 3 && l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch {
    results.stopped = {reason:'Candidate, disposable session or probe could not be verified'}
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

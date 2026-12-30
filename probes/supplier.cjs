'use strict'

// Run in a fresh hosted-time ReleaseUi session with supplier-fixtures.patch applied last.
// One rejected submission and one posted J17 purchase per language. Return forms are preview-only.
const fs = require('node:fs')
const path = require('node:path')
const {execFileSync} = require('node:child_process')
const assert = require('node:assert/strict')
const origin = 'http://127.0.0.1:8088'
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const update = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const create = '/purchases/create'
const common = new Set(['$set', '$commit', '$refresh', 'recalculate'])
const preview = new Set([...common, 'selectSource', 'returnFullRemaining'])
const compose = new Set([...common, 'searchSelector', 'quickAddProduct', 'toggleMoreDetails'])
const isoDate = /^\d{4}-\d\d-\d\d$/
const read = file => fs.readFileSync(file, 'utf8')
const write = (file, value) => fs.writeFileSync(file, JSON.stringify(value, null, 2) + '\n')
const clean = s => s.trim().replace(/\s+/g, ' ')
const exact = s => {
  assert.match(s, /^-?\d+(?:\.\d+)?$/)
  return s.includes('.') ? s.replace(/0+$/, '').replace(/\.$/, '') : s
}
const local = u => u.origin === origin && !u.username && !u.password
const execute = (program, args) => execFileSync(program, args, {
  encoding: 'utf8', timeout: 12000, stdio: ['ignore', 'pipe', 'pipe'],
  env: {...process.env, LD_LIBRARY_PATH: process.env.MARIADB_ROOT + '/lib/x86_64-linux-gnu'}
}).trimEnd()

function privateJSON(file) {
  const stat = fs.lstatSync(file)
  assert(stat.isFile() && stat.uid === process.getuid() && !(stat.mode & 0o077))
  return JSON.parse(read(file))
}

function session() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    assert.equal(hits.length, 1)
    return hits[0][1]
  }
  assert(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin)
  const dir = get('STATE_DIR'), root = path.dirname(dir)
  assert.equal(path.dirname(root), __dirname)
  assert.match(path.basename(root), /^session\.[a-zA-Z0-9]{8}$/)
  assert.match(path.basename(dir), /^release_ui_[a-f0-9]{16}$/)
  assert.equal(fs.realpathSync(dir), dir)
  assert.equal(fs.statSync(dir).uid, process.getuid())
  assert.equal(fs.statSync(dir).mode & 0o777, 0o700)
  const state = privateJSON(dir + '/state.json')
  const schema = get('SCHEMA')
  assert.match(schema, /^accounting_p8_tmp_[a-f0-9]{12}$/)
  assert(state.app_url === origin && state.port === 8088 && state.schema === schema &&
    state.state_dir === dir && state.credential_file === dir + '/credentials.json')
  const pid = get('SERVER_PID')
  assert(/^[1-9]\d*$/.test(pid) && pid === String(state.server_pid))
  function verifyServer() {
    assert.equal(fs.realpathSync(`/proc/${pid}/cwd`), __dirname + '/app/public')
    assert.deepEqual(read(`/proc/${pid}/cmdline`).split('\0').slice(1, 4),
      ['-S', '127.0.0.1:8088', __dirname + '/app/tests/Support/ReleaseUi/router.php'])
  }
  verifyServer()
  const user = privateJSON(state.credential_file)
  assert(user.email === state.user_email && /^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email))
  const q = state.fixtures.supplier_qa, company = state.fixtures.company_id
  for (const id of [company, q.vendor, q.cash, q.warehouse, q.unit]) assert(/^[1-9]\d*$/.test(String(id)))
  for (const id of [q.vendorKey, q.staged, q.notes['IJ-A'].key, q.notes['IJ-B'].key]) assert.match(id, ulid)
  assert.notEqual(q.notes['IJ-A'].key, q.notes['IJ-B'].key)
  assert.notEqual(q.notes['IJ-A'].number, q.notes['IJ-B'].number)
  for (const lot of ['IJ-A', 'IJ-B']) assert.match(q.expiry[lot], isoDate)
  assert(fs.lstatSync(root + '/socket').isSocket())
  const sql = query => {
    assert(/^\s*SELECT\b/i.test(query) && !query.includes(';'))
    return execute(path.join(process.env.MARIADB_ROOT, 'bin/mariadb'),
      ['--no-defaults', '--protocol=SOCKET', '--socket=' + root + '/socket', '-NB', schema,
        '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'])
  }
  function verifyDb() {
    assert.equal(sql('SELECT @@datadir,@@port,DATABASE()'), `${root}/data/\t3342\t${schema}`)
    assert.equal(sql(`SELECT COUNT(*) FROM vendors WHERE company_id=${company}
      AND name_ar='مستودع الريان' AND name_en='Rayan Supplies' AND status='active'
      AND (code='RY-01' OR (code='RY-02' AND id=${q.vendor} AND public_id='${q.vendorKey}'))`), '2')
    assert.equal(sql(`SELECT COUNT(*) FROM purchases WHERE company_id=${company} AND vendor_id=${q.vendor}
      AND public_id='${q.staged}' AND status='posted' AND is_staged=1 AND grand_total_currency=966
      AND currency_code='ILS' AND vendor_invoice_number='IJ-J19-SPLIT'`), '1')
  }
  verifyDb()
  return {q, sql, company, user, verifyServer, verifyDb}
}

// The CLI returns strings for all DECIMAL values. Count arithmetic uses only integers.
function counts({sql, company}) {
  const tables = ['purchases', 'purchase_lines', 'purchase_returns', 'purchase_return_lines', 'vendor_payments',
    'vendor_payment_allocations', 'posting_batches', 'stock_movements', 'goods_receipt_notes', 'goods_receipt_note_lines']
  const values = sql('SELECT ' + tables.map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${company})`).join(',')).split('\t')
  return Object.fromEntries(tables.map((t, i) => {
    assert.match(values[i], /^\d+$/)
    return [t, Number(values[i])]
  }))
}

function directProof({sql, company, q}, key, bill, before) {
  assert.match(key, ulid)
  assert.match(bill, /^IJ-J17-(AR|EN)$/)
  const stats = JSON.parse(execute('bash', ['document-proof', 'purchase', key]))
  for (const name of ['posted', 'lines', 'payments', 'allocations', 'movementMatches']) assert.equal(String(stats[name]), '1')
  assert.equal(String(stats.batches), '2')
  assert.equal(String(stats.reversed), '0')
  for (const [name, value] of Object.entries({total: '68', allocated: '30.5', paid: '30.5', due: '37.5', quantityDelta: '1'})) {
    assert.equal(exact(stats[name]), value)
  }
  assert.equal(sql(`SELECT COUNT(*) FROM purchases p
    JOIN purchase_lines l ON l.purchase_id=p.id AND l.company_id=p.company_id
    JOIN stock_movements m ON m.id=l.stock_movement_id AND m.company_id=p.company_id
    JOIN vendor_payment_allocations a ON a.purchase_id=p.id AND a.company_id=p.company_id
    JOIN vendor_payments v ON v.id=a.vendor_payment_id AND v.company_id=p.company_id
    WHERE p.company_id=${company} AND p.public_id='${key}' AND p.vendor_invoice_number='${bill}'
    AND p.vendor_id=${q.vendor} AND p.warehouse_id=${q.warehouse} AND p.is_staged=0 AND p.currency_code='ILS'
    AND v.vendor_id=p.vendor_id AND v.payment_method='cash' AND v.money_account_id=${q.cash} AND v.currency_code='ILS'
    AND l.product_sku='ST-308' AND l.product_unit_id=${q.unit} AND l.quantity=1 AND l.unit_cost=68 AND l.line_total=68
    AND m.movement_type='purchase' AND m.product_id=l.product_id AND m.warehouse_id=p.warehouse_id
    AND m.quantity_delta_base=1 AND m.value_delta_base=68 AND m.source_id=p.id AND m.source_line_id=l.id`), '1')
  const after = counts({sql, company})
  const delta = Object.fromEntries(Object.keys(before).map(t => [t, after[t] - before[t]]))
  assert.deepEqual(delta, {purchases: 1, purchase_lines: 1, purchase_returns: 0, purchase_return_lines: 0,
    vendor_payments: 1, vendor_payment_allocations: 1, posting_batches: 2, stock_movements: 1,
    goods_receipt_notes: 0, goods_receipt_note_lines: 0})
  return {bill, vendor: 'RY-02', sku: 'ST-308', unitCost: '68.00', currency: 'ILS', stats, delta}
}

// Join each receipt line to both of its stock movements, then reconcile movement totals
// against the independent warehouse and lot balances. No writes via SQL.
function stagedProof(s) {
  const {q, company, sql} = s
  s.verifyDb()
  const where = `p.company_id=${company} AND p.public_id='${q.staged}'`
  const lines = sql(`SELECT l.product_sku,l.quantity,l.unit_cost,l.line_total FROM purchases p
    JOIN purchase_lines l ON l.company_id=p.company_id AND l.purchase_id=p.id
    WHERE ${where} ORDER BY l.line_number`).split('\n').map(row => {
    const [sku, ...amounts] = row.split('\t')
    return [sku, ...amounts.map(exact)]
  })
  assert.deepEqual(lines, [['ST-308', '12', '68', '816'], ['QA-LOT', '10', '15', '150']])
  const receipts = {}
  for (const lot of ['IJ-A', 'IJ-B']) {
    const note = q.notes[lot]
    const rows = sql(`SELECT l.product_sku,COALESCE(i.lot_number,'-'),r.quantity_base FROM purchases p
      JOIN goods_receipt_notes n ON n.purchase_id=p.id AND n.company_id=p.company_id
      JOIN goods_receipt_note_lines r ON r.goods_receipt_note_id=n.id AND r.company_id=p.company_id
      JOIN purchase_lines l ON l.id=r.purchase_line_id AND l.purchase_id=p.id AND l.company_id=p.company_id
      LEFT JOIN inventory_lots i ON i.id=r.lot_id AND i.company_id=p.company_id
      JOIN stock_movements a ON a.id=r.transfer_out_movement_id AND a.company_id=p.company_id
      JOIN stock_movements b ON b.id=r.transfer_in_movement_id AND b.company_id=p.company_id
      WHERE ${where} AND n.public_id='${note.key}' AND n.status='posted' AND n.warehouse_id=${q.warehouse}
      AND r.quantity=r.quantity_base AND r.product_id=l.product_id AND r.product_unit_id=l.product_unit_id
      AND a.warehouse_id=p.warehouse_id AND b.warehouse_id=n.warehouse_id
      AND a.movement_type='transfer_out' AND b.movement_type='transfer_in'
      AND a.source_type='goods_receipt' AND b.source_type='goods_receipt'
      AND a.source_id=n.id AND b.source_id=n.id AND a.source_line_id=r.id AND b.source_line_id=r.id
      AND a.inventory_operation_id=n.inventory_operation_id AND b.inventory_operation_id=n.inventory_operation_id
      AND a.product_id=l.product_id AND b.product_id=l.product_id AND (a.lot_id <=> r.lot_id) AND (b.lot_id <=> r.lot_id)
      AND -a.quantity_delta_base=r.quantity_base AND b.quantity_delta_base=r.quantity_base
      AND -a.value_delta_base=b.value_delta_base AND b.value_delta_base=r.quantity_base*l.unit_cost
      ORDER BY l.line_number`).split('\n').map(row => {
      const [sku, code, amount] = row.split('\t')
      return [sku, code, exact(amount)]
    })
    assert.deepEqual(rows, [['ST-308', '-', lot === 'IJ-A' ? '3' : '4'], ['QA-LOT', lot, lot === 'IJ-A' ? '3' : '2']])
    receipts[lot] = rows
  }
  const stock = sql(`SELECT w.is_transit,pr.sku,COALESCE(i.lot_number,'-'),COALESCE(i.expiry_date,'-'),
      SUM(m.quantity_delta_base),COALESCE(lb.quantity_base,b.quantity_base),b.quantity_base
    FROM stock_movements m JOIN products pr ON pr.id=m.product_id AND pr.company_id=m.company_id
    JOIN warehouses w ON w.id=m.warehouse_id AND w.company_id=m.company_id
    JOIN inventory_balances b ON b.company_id=m.company_id AND b.warehouse_id=w.id AND b.product_id=pr.id
    LEFT JOIN inventory_lots i ON i.id=m.lot_id AND i.company_id=m.company_id
    LEFT JOIN inventory_lot_balances lb ON lb.company_id=m.company_id AND lb.warehouse_id=w.id AND lb.lot_id=i.id
    WHERE m.company_id=${company} AND pr.sku IN ('ST-308','QA-LOT')
    GROUP BY w.id,w.is_transit,pr.sku,i.lot_number,i.expiry_date,lb.quantity_base,b.quantity_base
    ORDER BY w.is_transit,pr.sku,i.lot_number`).split('\n').map(row => {
    const [transit, sku, lot, expiry, moved, balance, overall] = row.split('\t')
    assert.equal(exact(moved), exact(balance))
    return [transit === '1' ? 'transit' : 'physical', sku, lot, expiry, exact(moved), exact(overall)]
  })
  const direct = sql(`SELECT COUNT(*) FROM purchases WHERE company_id=${company} AND vendor_id=${q.vendor}
    AND vendor_invoice_number IN ('IJ-J17-AR','IJ-J17-EN') AND status='posted' AND is_staged=0`)
  assert.match(direct, /^[012]$/)
  const bags = String(7n + BigInt(direct))
  assert.deepEqual(stock, [
    ['physical','QA-LOT','IJ-A',q.expiry['IJ-A'],'3','5'], ['physical','QA-LOT','IJ-B',q.expiry['IJ-B'],'2','5'],
    ['physical','ST-308','-','-',bags,bags],
    ['transit','QA-LOT','IJ-A',q.expiry['IJ-A'],'2','5'], ['transit','QA-LOT','IJ-B',q.expiry['IJ-B'],'3','5'],
    ['transit','ST-308','-','-','5','5']
  ])
  assert.equal(sql(`SELECT COUNT(*) FROM purchases p JOIN purchase_returns r ON r.purchase_id=p.id
    AND r.company_id=p.company_id WHERE ${where}`), '0')
  const totals = counts(s)
  assert.equal(totals.goods_receipt_notes, 2)
  assert.equal(totals.goods_receipt_note_lines, 4)
  return {lines, receipts, stock, totals}
}

function mayRequest(request, pageUrl, gate) {
  const u = new URL(request.url())
  if (!local(u)) return false
  if (['GET','HEAD'].includes(request.method())) return true
  if (request.method() !== 'POST') return false
  const page = new URL(pageUrl)
  if (!local(page)) return false
  if (['/login','/locale'].includes(u.pathname)) return gate.phase === 'setup'
  if (!update.test(u.pathname)) return false
  const components = request.postDataJSON().components
  if (!Array.isArray(components) || !components.length) return false
  const calls = components.flatMap(c => c.calls.map(call => call.method))
  if (gate.phase === 'J19' && page.pathname === gate.returnPath) return calls.every(m => preview.has(m))
  if (gate.phase !== 'J17' || page.pathname !== create) return false
  if (!calls.includes('saveAndConfirm')) return calls.every(m => compose.has(m))
  if (!gate.armed || gate.sent || gate.blocked || components.length !== 1 || calls.length !== 1) return false
  const memo = JSON.parse(components[0].snapshot).memo
  if (memo.origin !== origin || memo.path !== 'purchases/create' || !memo.name.endsWith('purchase-form')) return false
  gate.sent = true
  gate.armed = false
  return true
}

// At the 1250px desktop breakpoint the shell omits the per-run account address.
const desktop = {width: 1250, height: 900}, phone = {width: 390, height: 844}
async function localeRun(browser, s, lang, output, result, flush) {
  const ar = lang === 'ar', {q} = s
  const party = ar ? 'مستودع الريان' : 'Rayan Supplies'
  const bag = ar ? 'حقيبة مدرسية' : 'School bag'
  const staged = '/purchases/' + q.staged
  const gate = {phase: 'setup', returnPath: staged + '/returns/create', armed: false, sent: false, blocked: 0}
  const ctx = await browser.newContext({viewport: desktop, hasTouch: true, deviceScaleFactor: 1,
    locale: ar ? 'ar-PS' : 'en-GB', timezoneId: 'Asia/Hebron', colorScheme: 'light',
    reducedMotion: 'reduce', serviceWorkers: 'block'})
  let stage = 'session', faults = 0, p
  const errors = []
  function failure(error) {
    const line = /supplier\.cjs:(\d+):/.exec(error.stack || '')?.[1]
    errors.push({journey: gate.phase, stage, line, blocked: gate.blocked, pageErrors: faults,
      reason: error.name === 'TimeoutError' ? 'timeout' : error.name === 'AssertionError' ? 'mismatch' : 'step failed'})
    process.exitCode = 1
  }
  try {
    await ctx.addInitScript(() => {
      if(location.pathname!=='/purchases/create')return
      document.addEventListener('DOMContentLoaded',()=>requestAnimationFrame(()=>{
        window.initialPickers=['purchase-vendor','purchase-product-search'].map(id=>{
          const el=document.getElementById(id)
          return {id,w:el?.offsetWidth || 0,h:el?.offsetHeight || 0,visible:!!el&&getComputedStyle(el).visibility==='visible'}
        })
      }),{once:true})
    })
    p = await ctx.newPage()
    p.setDefaultTimeout(20000)
    const $ = selector => p.locator(selector)
    const here = () => {
      const u = new URL(p.url())
      assert(local(u))
      return u.pathname
    }
    await ctx.route('**/*', async route => {
      try {
        const req = route.request()
        if (mayRequest(req, p.url(), gate)) {
          if (req.method() === 'POST') s.verifyServer()
          return await route.continue()
        }
      } catch {}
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
    const frames = async () => {
      await p.evaluate(async () => {
        await document.fonts.ready
        await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => done())))
      })
    }
    const mounted = async () => {
      await $(`html[lang="${lang}"][dir="${ar ? 'rtl' : 'ltr'}"]`).waitFor()
      await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
      await frames()
    }
    let serverHasPicker = false
    const goto = async target => {
      const response = await p.goto(origin + target)
      assert.equal(response.status(), 200)
      if(target===create) {
        const html=await response.text()
        serverHasPicker=html.includes('id="purchase-product-search"') && html.includes('id="purchase-vendor"')
      }
      assert.equal(here(), target)
      await mounted()
    }
    const sync = async (action, match) => {
      const [response] = await Promise.all([p.waitForResponse(r => {
        const req = r.request()
        return req.method() === 'POST' && update.test(new URL(r.url()).pathname) &&
          req.postDataJSON().components.some(c => Object.hasOwn(c.updates, match) || c.calls.some(x => x.method === match))
      }), action()])
      assert.equal(response.status(), 200)
      assert(!await response.finished())
      await frames()
      await p.waitForFunction(() => !document.querySelector('[data-row-mutation-busy=true], [data-entry-form] form[aria-busy=true]'))
    }
    const snap = async (name, center) => {
      if (gate.phase === 'setup' || !/^\/purchases\/(?:create|[A-Z0-9]{26}(?:\/returns\/create)?)$/.test(here())) return false
      if (!await $('main').isVisible() || await $('#email,#password,iframe,#account-options:visible,[role=dialog]:visible:not([data-combobox-overlay])').count()) return false
      if (await p.evaluate(() => /dev_ui_tester_|@example\.test|AgyRel!|APP_KEY|csrf_token|eyJ[\w-]{40}/i.test(document.body.innerText))) return false
      if (center) await center.evaluate(el => el.scrollIntoView({block:'center', behavior:'instant'}))
      await frames()
      const {width, height} = p.viewportSize()
      const file = `${gate.phase}-${name}__${lang}__${width}x${height}.png`
      await p.screenshot({path: path.join(output, file), animations:'disabled', caret:'hide'})
      result[gate.phase].screenshots.push(file)
      return true
    }
    const aligned = async record => {
      record.alignment = await $('#payment-summary .document-summary-card').evaluateAll(async cards=>{
        await document.fonts.ready
        return cards.map(card=>{
          const side = document.dir==='rtl'?'right':'left'
          const label = card.querySelector('span').getBoundingClientRect()
          const value = card.querySelector('div.num').getBoundingClientRect()
          return {side,delta:Math.round(value[side]-label[side]),below:value.top>=label.bottom}
        })
      })
      assert(record.alignment.length>=3 && record.alignment.every(c=>c.below && Math.abs(c.delta)<=1))
    }
    const cashWidth = async () => {
      const widths=await $('#purchase-settlement-money_account_id').evaluate(async e=>{
        await document.fonts.ready
        const css=getComputedStyle(e), c=document.createElement('canvas').getContext('2d')
        c.font=css.fontWeight+' '+css.fontSize+' '+css.fontFamily
        return {inset:css.appearance!=="none" || (parseFloat(css.paddingInlineEnd)>=24 && css.backgroundImage.includes("svg")),textWidth:Math.ceil(c.measureText(e.selectedOptions[0].label.trim()).width),
          available:Math.floor(e.clientWidth-parseFloat(css.paddingInlineStart)-parseFloat(css.paddingInlineEnd)-20)}
      })
      assert(widths.inset && widths.available>=widths.textWidth)
      return widths
    }
    const shot = async (...args) => assert(await snap(...args))
    const texts = locator => locator.evaluateAll(nodes => nodes.map(n => n.innerText.trim().replace(/\s+/g, ' ')))
    async function run(id, fn) {
      gate.phase = id
      const record = result[id]
      const startingFaults = faults
      try {
        s.verifyServer()
        s.verifyDb()
        assert.equal(gate.blocked, 0)
        await fn(record)
        assert.equal(gate.blocked + faults, startingFaults)
        record.status = 'PASS'
      } catch (error) {
        gate.armed = false
        record.status = 'FAIL'
        failure(error)
        await snap('error').catch(() => {})
      } finally {
        flush()
      }
    }

    stage = 'owner login'
    s.verifyServer()
    assert.equal((await p.goto(origin + '/login')).status(), 200)
    assert.equal(here(), '/login')
    const login = $('form:has(#email)')
    assert.equal(await login.evaluate(form => form.action), origin + '/login')
    await $('#email').fill(s.user.email)
    await $('#password').fill(s.user.password)
    await login.locator('button[type=submit]').click()
    await p.waitForURL(u => local(u) && u.pathname !== '/login')
    await p.goto(origin + '/dashboard')
    assert.equal(here(), '/dashboard')
    if (await $('html').getAttribute('lang') !== lang) {
      await $(`form.app-locale-switch:has(input[value=${lang}]) button`).first().evaluate(el => el.click())
    }
    await mounted()
    assert.equal(gate.blocked + faults, 0)

    await run('J17', async record => {
      const bill = 'IJ-J17-' + lang.toUpperCase()
      stage = 'fresh direct purchase'
      const before = counts(s)
      assert.equal(s.sql(`SELECT COUNT(*) FROM purchases WHERE company_id=${s.company} AND vendor_invoice_number='${bill}'`), '0')
      await goto(create)
      const events = []
      async function productState(where, diagnostic=false) {
        const state = await p.evaluate(() => {
          const watch = node => {
            const style = getComputedStyle(node)
            return {tag:node.tagName,display:style.display,visibility:style.visibility,width:node.offsetWidth,height:node.offsetHeight,hidden:node.hidden,
              layout:[style.position,style.contentVisibility,style.contain,style.containerType,style.width,style.height,style.float,style.transform,style.opacity,style.overflow,style.direction,style.appearance,style.zoom,node.getClientRects().length,node.offsetParent?.tagName,node.checkVisibility?.(),node.getAnimations().length],
              connected:node.isConnected,
              inert:node.inert,disabled:node.matches(':disabled'),cloak:node.hasAttribute('x-cloak'),xshow:node.hasAttribute('x-show'),
              details:node.id==='extendedDetailsDrawer',picker:node.classList.contains('product-picker'),panel:node.classList.contains('trade-panel')}
          }
          const result = {initial:window.initialPickers,supplier:watch(document.getElementById('purchase-vendor')),parents:[],panels:[...document.querySelectorAll('.trade-panel')].map(x=>Array.from(x.children,watch))}
          for(let node=document.querySelector('#purchase-product-search');node;node=node.parentElement) result.parents.push(watch(node))
          return result
        })
        events.push({where,serverHasPicker,...state})
        write(path.join(output, 'visibility-' + lang + '.json'), events)
        assert(serverHasPicker)
        assert(state.initial?.length===2 && state.initial.every(f=>f.w>0 && f.h>0 && f.visible),'Product and supplier at first frame after DOM readiness')
        assert(state.supplier.width>0 && state.supplier.height>0 && state.supplier.visibility==='visible','Supplier visibility')
        if(!diagnostic && !await $('#purchase-product-search').isVisible()){
          await p.waitForTimeout(1200)
          await productState('after-pause',true)
          await p.setViewportSize({width:1249,height:900})
          await frames()
          await productState('after-resize',true)
          await p.setViewportSize(desktop)
          await frames()
          await productState('after-reset',true)
          assert.fail('missing visible product on first paint')
        }
      }
      await productState('ready')
      for(let trial=0;trial<36;trial++) {
        // Open a fresh renderer page with the same synthetic session each time.
        await p.close()
        p=await ctx.newPage()
        p.setDefaultTimeout(20000)
        p.on('pageerror',()=>{faults++})
        p.on('dialog',async d=>{if(d.type()==='beforeunload')return d.accept();faults++;return d.dismiss()})
        await goto(create)
        await productState('arrival-'+trial)
        const matches = await search('purchase-vendor', 'الريان')
        await productState('search-'+trial)
        await sync(() => matches.filter({hasText:'RY-02'}).click(), 'vendor_id')
        await $('#purchase-vendor[aria-expanded=false]').waitFor()
        await productState('selected-'+trial)
      }
      await goto(create)
      await productState('after-fresh')
      async function search(id, query) {
        await $('#' + id).fill(query)
        const overlay = $(`[data-combobox-overlay="${id}"]:visible`)
        await overlay.waitFor()
        await $(`#${id}[aria-expanded=true]:not([aria-busy=true])`).waitFor()
        const options = overlay.locator('[role=option]:visible')
        await options.first().waitFor()
        return options
      }
      stage = 'Arabic search and duplicate supplier codes'
      const vendors = await search('purchase-vendor', 'الريان')
      const rows = await texts(vendors)
      assert.equal(rows.length, 2)
      for (const code of ['RY-01', 'RY-02']) {
        assert.equal(rows.filter(t => t.includes(party) && t.includes(code)).length, 1)
      }
      await shot('two-suppliers')
      await sync(() => vendors.filter({hasText:'RY-02'}).click(), 'vendor_id')
      await $('#purchase-vendor[aria-expanded=false]:not([aria-busy=true])').waitFor()
      const verifyParty = async () => {
        assert.equal(await $('input[name=vendor_id]').inputValue(), String(q.vendor))
        assert((await $('#purchase-vendor').inputValue()).includes(party))
      }
      await verifyParty()
      record.lookup = {query:'الريان', matched: ['RY-01','RY-02'], selected:'RY-02', supplier:party}
      stage = 'warehouse and supplier bill reference'
      const warehouse = $('#purchase-warehouse')
      if (!await warehouse.inputValue()) await warehouse.selectOption(String(q.warehouse))
      assert.equal(await warehouse.inputValue(), String(q.warehouse))
      assert.equal(await $('#purchase-currency').inputValue(), 'ILS')
      const details = $('button[aria-controls=extendedDetailsDrawer]')
      if (!await $('#supplier-number').isVisible()) await sync(() => details.click(), 'toggleMoreDetails')
      // Livewire defers model.blur until the next action. Verify it survives that round trip.
      await $('#supplier-number').fill(bill)
      await $('#supplier-number').press('Tab')
      assert.equal(await $('#supplier-number').inputValue(), bill)
      await sync(() => details.click(), 'toggleMoreDetails')
      await $('#supplier-number').waitFor({state:'hidden'})
      assert.equal(await $('#supplier-number').inputValue(), bill)
      await productState('supplier-number')
      for(let cycle=0;cycle<8;cycle++){
        await sync(() => details.click(), 'toggleMoreDetails')
        await $('#supplier-number').waitFor({state:'visible'})
        await productState('open-'+cycle)
        await sync(() => details.click(), 'toggleMoreDetails')
        await $('#supplier-number').waitFor({state:'hidden'})
        await productState('close-'+cycle)
        assert.equal(await $('#supplier-number').inputValue(), bill)
      }
      stage = 'purchase suggestion for ST-308'
      const products = await search('purchase-product-search', 'ST-308')
      assert.equal(await products.count(), 1)
      const option = products.filter({hasText:'ST-308'}).filter({hasText:bag})
      await option.waitFor()
      await shot('product')
      await sync(() => option.click(), 'quickAddProduct')
      await $('.line-product summary').filter({hasText:'ST-308'}).waitFor()
      const verifyLine = async () => {
        assert.equal(await $('[data-document-row]').count(), 1)
        assert.equal(await $('#line-unit-0').inputValue(), String(q.unit))
        assert.equal(await $('#line-quantity-0').inputValue(), '1')
        assert.equal(await $('#line-unit_cost-0').inputValue(), '68.00')
        assert(await $('#line-unit_cost-0').isEditable())
        assert.equal(clean(await $('.line-total output bdi').innerText()), '68.00')
        assert.equal(clean(await $('.document-total [data-document-total]').innerText()), '68.00 ILS')
      }
      await verifyLine()
      stage = 'partial cash settlement'
      await sync(() => $('#purchase-settlement-mode-partial').check(), 'settlement.mode')
      const amount = $('#purchase-settlement-amount')
      // W075 mirrors PurchaseFormSnapshotReplayTest. Keep all row data in memory.
      stage = 'W075 excessive partial payment'
      const confirm = $('[data-mobile-confirm]:visible')
      const errorId = 'purchase-settlement-amount-error'
      const error = $('#' + errorId)
      const message = ar ? 'للدفع الجزئي، أدخل مبلغًا أكبر من صفر وأقل من إجمالي الفاتورة.'
        : 'Enter more than zero and less than the invoice total for a partial payment.'
      const paymentDate = await $('#purchase-settlement-payment_date').inputValue()
      assert.match(paymentDate, isoDate)
      const formId = await $('[data-entry-form]').getAttribute('wire:id')
      assert(formId)
      const retained = async value => {
        assert.equal(here(), create)
        assert.equal(await $('[data-entry-form]').getAttribute('wire:id'), formId)
        await verifyParty()
        await verifyLine()
        assert.equal(await $('#supplier-number').inputValue(), bill)
        assert.equal(await warehouse.inputValue(), String(q.warehouse))
        assert.equal(await $('#purchase-currency').inputValue(), 'ILS')
        assert(await $('#purchase-settlement-mode-partial').isChecked())
        assert.equal(await $('#purchase-settlement-payment_method').inputValue(), 'cash')
        assert.equal(await $('#purchase-settlement-money_account_id').inputValue(), String(q.cash))
        assert.equal(await $('#purchase-settlement-payment_date').inputValue(), paymentDate)
        assert.equal(await amount.inputValue(), value)
        assert.equal(await amount.getAttribute('dir'), 'ltr')
        assert(await amount.isEditable())
      }
      const tables = [...Object.keys(before), 'purchase_line_lots', 'posting_lines', 'command_receipts',
        'purchase_confirmation_receipts', 'document_sequences', 'inventory_operations', 'inventory_balances']
      const rowsFor = table => s.sql(`SELECT * FROM ${table} WHERE company_id=${s.company} ORDER BY id`)
      s.verifyDb()
      const original = tables.map(rowsFor)
      const unchanged = () => {
        s.verifyDb()
        assert.deepEqual(counts(s), before)
        tables.forEach((table, i) => assert(rowsFor(table) === original[i], table))
      }
      const enterAmount = value => sync(async () => {
        await amount.fill(value)
        await amount.press('Tab')
      }, 'settlement.amount')
      await enterAmount('95.00')
      await retained('95.00')
      assert.equal(await error.count(), 0)
      assert.equal(gate.blocked + faults, 0)
      assert(!gate.sent && !gate.armed)
      s.verifyServer()
      gate.armed = true
      await sync(() => confirm.click(), 'saveAndConfirm')
      assert(gate.sent && !gate.armed)
      stage = 'W075 rejected amount, focus and retained entry'
      await $('#purchase-settlement-amount:focus[aria-invalid=true]').waitFor()
      await error.waitFor()
      assert.equal(await error.getAttribute('role'), 'alert')
      assert.equal(clean(await error.innerText()), message)
      assert.equal(await amount.getAttribute('aria-describedby'), errorId)
      assert.deepEqual(await texts($('.settlement-balance dd bdi')), ['— ILS'])
      await retained('95.00')
      await shot('partial-rejected', amount)
      unchanged()
      record.W075 = {rejected:'95.00', total:'68.00', message, describedBy:errorId, focused:true,
        retained:true, unchangedTables:tables, before, afterRejection:counts(s)}
      flush()

      stage = 'W075 correct payment on the same purchase'
      await enterAmount('30.50')
      await retained('30.50')
      assert.equal(await error.count(), 0)
      assert(!(await amount.getAttribute('aria-describedby') || '').split(/\s+/).includes(errorId))
      assert(await confirm.isEnabled())
      unchanged()
      record.W075.corrected = {amount:'30.50', sameForm:true, errorCleared:true, unchanged:true}
      await $('.settlement-balance dd bdi').filter({hasText:/^37\.50\s+ILS$/}).waitFor()
      await verifyParty()
      await verifyLine()
      assert.equal(await amount.inputValue(), '30.50')
      assert.equal(await $('#purchase-settlement-payment_method').inputValue(), 'cash')
      assert.equal(await $('#purchase-settlement-money_account_id').inputValue(), String(q.cash))
      assert.equal(await $('#supplier-number').inputValue(), bill)
      assert.equal(await warehouse.inputValue(), String(q.warehouse))
      assert.equal(await $('[data-entry-form] [aria-invalid=true]:visible').count(), 0)
      await p.evaluate(() => { window.scrollTo(0,0); document.querySelector('.trade-summary-body').scrollTop = 0 })
      record.desktopCash=await cashWidth()
      await shot('partial')
      await p.setViewportSize(phone)
      record.mobileCash=await cashWidth()
      await shot('mobile-partial', amount)
      await p.setViewportSize(desktop)
      record.preview = {sku:'ST-308', quantity:'1', suggested:'68.00', paid:'30.50', due:'37.50', currency:'ILS'}
      stage = 'one direct posting'
      s.verifyServer()
      s.verifyDb()
      assert.deepEqual(counts(s), before)
      assert.equal(gate.blocked + faults, 0)
      assert.equal(here(), create)
      // Re-arm once only after the rejection and corrected preview passed all checks.
      assert(gate.sent && !gate.armed)
      gate.sent = false
      gate.armed = true
      await confirm.click()
      await p.waitForURL(u => local(u) && /^\/purchases\/[A-Z0-9]{26}$/.test(u.pathname))
      assert(gate.sent)
      const key = here().split('/').pop()
      assert.notEqual(key, q.staged)
      stage = 'reopened purchase and posting proof'
      assert.equal((await p.reload()).status(), 200)
      await mounted()
      record.persisted = directProof(s, key, bill, before)
      assert.deepEqual((await texts($('#payment-summary .document-summary-card .num bdi'))).slice(0,3), ['68.00','30.50','37.50'])
      assert.equal(clean(await $(`main a[href$="/vendors/${q.vendorKey}"]`).innerText()), party)
      await $(`main bdi[title="${bill}"]`).waitFor()
      const line = $('main article').filter({hasText:'ST-308'})
      assert.deepEqual((await texts(line.locator('dl dd bdi'))).slice(0,5), ['1','68.00','0.00','0.00','68.00'])
      await $(`main a[href$="/purchases/${key}/returns/create"]`).waitFor()
      await aligned(record)
      await shot('reloaded')
      record.W075.retry = {postedOnce:true, reloaded:true, due:'37.50'}
    })

    await run('J19', async record => {
      stage = 'staged purchase and paired receipt movements'
      record.receiptSetup = 'Canonical Laravel staged bill and two goods receipt actions in the disposable seeder'
      const initial = stagedProof(s)
      record.before = initial
      await p.setViewportSize(desktop)
      await goto(staged)
      await $('main bdi[title="IJ-J19-SPLIT"]').waitFor()
      assert.equal(clean(await $(`main a[href$="/vendors/${q.vendorKey}"]`).innerText()), party)
      assert.deepEqual((await texts($('#payment-summary .document-summary-card .num bdi'))).slice(0,3), ['966.00','0.00','966.00'])
      const detailInk = $('main article').filter({hasText:'QA-LOT'})
      for (const lot of ['IJ-A','IJ-B']) {
        assert((await detailInk.innerText()).includes(lot))
        assert((await detailInk.innerText()).includes(q.expiry[lot]))
      }
      await aligned(record)
      await shot('staged-bill')
      stage = 'posted purchase to eligible return'
      await $(`main a[href$="${gate.returnPath}"]`).click()
      await p.waitForURL(origin + gate.returnPath)
      await mounted()
      const source = $('#return-source')
      assert.equal(await source.inputValue(), '')
      assert.equal(await source.locator('option:not([disabled])').count(), 3)
      assert.equal(await $('[data-entry-form] article').count(), 0)
      for (const note of Object.values(q.notes)) {
        assert((await source.locator(`option[value="${note.key}"]`).textContent()).includes(note.number))
      }
      await shot('choose-source')
      const summary = $('[data-testid=return-totals-summary]')
      const articles = $('[data-entry-form] article')
      const bags = articles.filter({hasText:'ST-308'}), ink = articles.filter({hasText:'QA-LOT'})
      const remaining = ar ? 'إرجاع المتبقي' : 'Return remaining'
      stage = 'interrupted source selection and recovery'
      // Consume two genuine responses on the loopback fixture. Simulate the
      // browser losing the body after headers, first on source then on refresh.
      await p.evaluate(() => {
        window.interruptedReads = 0
        window.returnEvents = []
        window.addEventListener('document-operation-state', ({detail}) => {
          const {busy,blocked,recovering} = detail
          window.returnEvents.push({busy,blocked,recovering})
        })
        const read = Response.prototype.text
        Response.prototype.text = async function() {
          const body = await read.call(this)
          if (this.ok && this.url && new URL(this.url).origin===location.origin && /livewire.*update/.test(this.url)) {
            if (++window.interruptedReads===2) Response.prototype.text = read
            throw new TypeError('fixture: response body interrupted')
          }
          return body
        }
      })
      const recovery = $('[data-operation-review]:visible')
      await source.selectOption('transit')
      await recovery.waitFor()
      await p.waitForFunction(() => window.returnEvents.at(-1)?.blocked && !window.returnEvents.at(-1).busy)
      assert(await source.isDisabled())
      assert.equal(await articles.count(),0)
      await recovery.click()
      await p.waitForFunction(() => window.interruptedReads === 2 && !window.returnEvents.at(-1).recovering)
      assert(await source.isDisabled())
      assert(await recovery.isVisible())
      stage = 'deliberate second refresh'
      await recovery.click()
      await p.waitForFunction(() => !document.getElementById('return-source').disabled)
      assert.equal(await source.inputValue(), '')
      assert.equal(await articles.count(),0)
      assert.equal(await $('[data-entry-form] [role=alert]:visible').filter({hasText: /No reply|تحقق من المرتجعات/}).count(),0)
      assert.deepEqual(counts(s), initial.totals)
      record.interruptions = await p.evaluate(() => ({reads:window.interruptedReads,events:window.returnEvents}))
      assert.equal(record.interruptions.reads,2)
      record.sources = []
      for (const [id, bagQty, inkQty, a, b, credit, after] of [
        ['transit','5','5','2','3','340.00','626.00'],
        ['IJ-A','3','3','3','0','45.00','921.00'],
        ['IJ-B','4','2','0','2','30.00','936.00']
      ]) {
        stage = id + ' source and quantity limits'
        const key = id === 'transit' ? id : q.notes[id].key
        await sync(() => source.selectOption(key), 'selectSource')
        assert.equal(await source.inputValue(), key)
        assert.equal(await articles.count(), 2)
        for (const [article, ordered, available] of [[bags, '12', bagQty], [ink, '10', inkQty]]) {
          assert.deepEqual(await texts(article.locator('dl dd bdi[dir=ltr]')), [ordered,'0'])
          assert.deepEqual(await texts(article.locator('p.font-semibold > bdi[dir=ltr]')), [available])
          assert.equal(await article.locator('[data-touch-stepper] input').inputValue(), '')
        }
        const allocations = {}
        for (const [lot, cap] of [['IJ-A',a], ['IJ-B',b]]) {
          const row = ink.getByText(lot, {exact:true}).locator('../..')
          assert.deepEqual(await texts(row.locator('bdi')), [lot, q.expiry[lot], '5', cap])
          const input = row.locator('input[id^=alloc_qty_]')
          assert.equal(await input.inputValue(), '')
          allocations[lot] = input
        }
        assert.equal(await summary.locator('dd bdi').count(), 1)
        await shot(id + '-limits', ink)
        stage = id + ' return amount'
        const target = id === 'transit' ? bags : ink
        await sync(() => target.getByRole('button', {name:remaining, exact:true}).click(), 'returnFullRemaining')
        assert.equal(exact(await target.locator('[data-touch-stepper] input').inputValue()), id === 'transit' ? bagQty : inkQty)
        async function setLot(lot, value) {
          const field = allocations[lot]
          const property = await field.getAttribute('wire:model.live.change')
          assert.match(property, /^lines\.1\.allocations\.[01]\.quantity$/)
          await sync(async () => { await field.fill(value); await field.press('Tab') }, property)
        }
        if (id === 'IJ-A') {
          stage = 'wrong lot rejected and corrected'
          await setLot('IJ-B', inkQty)
          await ink.locator('[id^=alloc_qty_][id$="-error"][role=alert]').waitFor()
          assert.equal(await summary.locator('dd bdi').count(), 1)
          await shot('unavailable-lot', allocations['IJ-B'])
          assert.deepEqual(counts(s), initial.totals)
          record.wrongLotRejected = true
          await setLot('IJ-B', '')
        }
        if (id !== 'transit') await setLot(id, inkQty)
        stage = id + ' exact preview'
        await summary.locator('dd bdi').filter({hasText:after + ' ILS'}).waitFor()
        const amounts = await texts(summary.locator('dd bdi[dir=ltr]'))
        assert.deepEqual(amounts, ['966.00 ILS', credit + ' ILS', after + ' ILS'])
        assert.equal(await $('[data-entry-form] [aria-invalid=true]:visible').count(), 0)
        assert(await $('[data-entry-form] [data-mobile-confirm]').isEnabled())
        await shot(id + '-preview', summary)
        record.sources.push({source:id === 'transit' ? id : q.notes[id].number,
          available:{'ST-308':bagQty,'QA-LOT':inkQty,'IJ-A':a,'IJ-B':b},
          chosen:id === 'transit' ? 'ST-308' : id, amounts})
        assert.deepEqual(counts(s), initial.totals)
      }
      stage = 'leave unsaved return and reopen original'
      await p.setViewportSize(phone)
      await shot('mobile-preview', summary)
      await $(`[data-entry-form] header a[href$="${staged}"]`).tap()
      await $('#discard-impact').waitFor()
      assert.match(await $('#discard-impact').innerText(), ar ? /غير المحفوظة/ : /Unsaved changes/)
      await p.keyboard.press('Escape')
      await $('#discard-title').waitFor({state:'hidden'})
      assert.equal(await source.inputValue(), q.notes['IJ-B'].key)
      assert.deepEqual(await texts(summary.locator('dd bdi[dir=ltr]')), ['966.00 ILS','30.00 ILS','936.00 ILS'])
      await $('#document-back').tap()
      await $('[data-discard-edits]').tap()
      await p.waitForURL(origin + staged)
      await p.reload()
      await mounted()
      assert.deepEqual((await texts($('#payment-summary .document-summary-card .num bdi'))).slice(0,3), ['966.00','0.00','966.00'])
      await shot('unchanged')
      record.after = stagedProof(s)
      assert.deepEqual(record.after, initial)
      record.returnSaved = false
      record.unchanged = true
    })
  } catch (error) {
    failure(error)
  } finally {
    await ctx.close()
    result.errors = errors
    write(path.join(output, 'errors-' + lang + '.json'), errors)
    flush()
  }
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  const out = process.argv[2]
  assert.match(out, /^[a-zA-Z0-9][a-zA-Z0-9_-]{0,60}$/)
  fs.mkdirSync(out, {mode:0o700})
  const candidate = process.env.CANDIDATE
  const results = {candidate:/^[a-f0-9]{40}$/.test(candidate) ? candidate : null, desktop, phone,
    role:'Synthetic owner', colorScheme:'light', deviceScaleFactor:1, locales:{}}
  const flush = () => write(path.join(out, 'results.json'), results)
  for (const lang of ['ar','en']) {
    const pending = () => ({status:'NOT_RUN',screenshots:[]})
    results.locales[lang] = {J17:pending(), J19:pending(), errors:[]}
  }
  flush()
  let browser
  try {
    assert(results.candidate)
    const sessionData = session()
    browser = await require('./browser.cjs')()
    for (const lang of ['ar','en']) {
      await localeRun(browser, sessionData, lang, out, results.locales[lang], flush)
    }
  } catch (error) {
    process.exitCode = 1
    for (const [lang, record] of Object.entries(results.locales)) {
      if (record.J19.status !== 'NOT_RUN') continue
      record.errors.push({stage:'preflight', reason:'session or runtime unavailable',
        line:/supplier\.cjs:(\d+):/.exec(error.stack || '')?.[1]})
      write(path.join(out, 'errors-' + lang + '.json'), record.errors)
    }
  } finally {
    if (browser) await browser.close()
    flush()
  }
  if (Object.values(results.locales).some(r => r.J17.status !== 'PASS' || r.J19.status !== 'PASS')) process.exitCode = 1
}

if (require.main === module) main().catch(() => {
  console.error('Supplier probe stopped before completion.')
  process.exitCode = 1
})
module.exports = {exact, mayRequest}

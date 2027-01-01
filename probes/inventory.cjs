'use strict'
// J24 and J25. Hosted disposable ReleaseUi session only.
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J24','W030','W031','W032','W033','J25','W038','W039','W044']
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
  must(user.reader.email === 'stock.' + user.email && user.reader.password.length > 16)
  must(user.noaccess && user.noaccess.email === 'none.' + user.email && user.noaccess.password.length > 16)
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
  const sku = 'IJ-J24-' + lang.toUpperCase()
  const fields = {'name-ar': 'صنف تجريبي '+sku, 'name-en': 'Synthetic '+sku, sku, 'suggested-sale-price':'42.75'}
  const product = () => sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='${sku}'`)
  const economic = () => sql('SELECT '+['stock_movements','inventory_lots','inventory_lot_balances','inventory_balances','posting_batches','posting_lines'].map(t=>`(SELECT COUNT(*) FROM ${t} WHERE company_id=${co})`).join(','))
  let armed = false, saves = 0, dropped = false, original = null
  let allowDisposalPreview = false, allowWarningValidation = false
  const allCosts = /(?:73\.61|956\.93|368\.05|147\.22|220\.83|12\.37|49\.48|10\.41|19\.83|39\.66)/
  const ar = lang === 'ar'
  const L = {
    emptyProducts: ar ? 'لم يتم العثور على أي أصناف مطابقة.' : 'No products found.',
    emptyStock: ar ? 'لا توجد سجلات مخزون مطابقة.' : 'No matching stock records found.',
    emptyMovements: ar ? 'لا توجد حركات تطابق البحث.' : 'No movements match these filters.',
    emptyLots: ar ? 'لا توجد دفعات مطابقة للشروط المحددة.' : 'No lots match the selected filter criteria.',
    statusAll: ar ? 'الكل' : 'All',
    statusActive: ar ? 'نشط' : 'Active',
    statusInactive: ar ? 'معطل' : 'Inactive',
    movementIn: ar ? 'وارد' : 'In',
    movementOut: ar ? 'صادر' : 'Out',
    companyValue: ar ? 'قيمة مخزون كل الأصناف في جميع المستودعات' : 'Stock value across all products and warehouses',
    deniedTitle: ar ? 'غير مسموح بالوصول' : 'Access denied',
    openSource: ar ? 'فتح المستند' : 'Open document'
  }
  const allowedUpdates = new Set([
    'search','timeframeFilter','selectedWarehouseId',
    'categoryFilter','brandFilter','statusFilter','lowStockOnly','expiryOnly',
    'stockFilter','productFilter','warehouseFilter','typeFilter','fromDate','toDate',
    'customFromDate','customToDate','warningDays','showDisposalModal'
  ])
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
  const observe = (ok, label, evidence = {}) => {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({ stage, check: label, ok: !!ok, ...evidence })
      if (!ok) row.status = 'FAIL'
    }
    return !!ok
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
    try {
      session.verifyServer()
      ctx = await browser.newContext(makeContextOptions())
      let setup = true
      let pendingSave = null
      const permit = (route, expected) => {
        must(!setup && !pendingSave && !blocked && here(p) === route)
        pendingSave = {route, expected}
      }
      await ctx.route('**/*', async route => {
        const req = route.request()
        try {
          session.verifyServer()
          const u = new URL(req.url())
          must(local(u))
          if (req.method() === 'GET') {
            if (req.isNavigationRequest()) must(/^\/(login|dashboard|products(?:\/(?:create|[0-9A-Z]{26}(?:\/edit)?))?|inventory(?:\/(?:expiry|movements|adjustments\/create|transfers\/create))?|purchases\/[0-9A-Z]{26}|invoices\/[0-9A-Z]{26}|barcode-labels)$/.test(u.pathname))
            return await route.continue()
          }
          must(req.method() === 'POST')
          if (setup && ['/locale','/login'].includes(u.pathname)) return await route.continue()
          must(wireUpdate.test(u.pathname))
          const components = req.postDataJSON().components
          must(components.length === 1)
          const [{snapshot, calls, updates}] = components
          const memo = JSON.parse(snapshot).memo
          must(memo.origin === origin && '/' + memo.path === here(p))
          if (calls.some(c => c.method === 'save')) {
            if (pendingSave) {
              const {route: target, expected} = pendingSave
              pendingSave = null
              must(!blocked && target === '/' + memo.path && memo.name.endsWith('product-form'))
              must(calls.length === 1 && JSON.stringify(calls[0].params) === '[false]')
              const data = JSON.parse(snapshot).data
              must(data.isEditing === target.endsWith('/edit'))
              const values = {...updates}
              if ('base_unit_id' in expected) {
                const unit = 'base_unit_id' in values ? values.base_unit_id : data.base_unit_id
                must(typeof unit === 'string' || typeof unit === 'number')
                values.base_unit_id = String(unit)
              }
              must(Object.keys(values).length === Object.keys(expected).length &&
                Object.entries(expected).every(([k, v]) => values[k] === v))
              return await route.continue()
            }
            must(label === "Product recovery" && armed && saves < 2 && !blocked && memo.path === 'products/create' && memo.name.endsWith('product-form'))
            must(calls.length === 1 && JSON.stringify(calls[0].params) === '[false]' && updates.sku === sku)
            const body = JSON.stringify(Object.entries(updates).sort())
            must(!original || original === body)
            original = body
            armed = false
            if (++saves === 1) {
              const response = await route.fetch({maxRedirects:0, maxRetries:0})
              must(response.status() === 200 && ulid.test(product()))
              dropped = true
              return await route.abort('failed')
            }
          } else {
            const updateKeys = Object.keys(updates)
            must(updateKeys.every(k => allowedUpdates.has(k)))
            if (updateKeys.includes('warningDays')) must(allowWarningValidation && memo.path === 'inventory/expiry' && String(updates.warningDays) === '0')
            if (updateKeys.includes('showDisposalModal')) must(allowDisposalPreview && memo.path === 'inventory/expiry' && updates.showDisposalModal === false)
            if (updateKeys.includes('statusFilter')) must(memo.path === 'products' && ['all','active','inactive'].includes(updates.statusFilter))
            if (updateKeys.includes('productFilter')) must(memo.path === 'inventory/movements')
            must(calls.every(c =>
              ['$commit','$refresh'].includes(c.method) ||
              (c.method === 'setTab' && ['lots','warehouses','movements'].includes(c.params[0])) ||
              (c.method === 'resetFilters' && c.params.length === 0) ||
              (c.method === 'searchSelector' && memo.path === 'inventory/movements' && c.params[0] === 'product') ||
              (c.method === '$set' && c.params.length === 0 && updateKeys.length > 0 && (
                (memo.path === 'products' && updateKeys.every(k => k === 'statusFilter')) ||
                (memo.path === 'inventory/movements' && updateKeys.every(k => k === 'productFilter')) ||
                (allowDisposalPreview && memo.path === 'inventory/expiry' && updateKeys.every(k => k === 'showDisposalModal') && updates.showDisposalModal === false)
              )) ||
              (c.method === '$set' && c.params.length === 2 && (
                (memo.path === 'products' && c.params[0] === 'statusFilter' && ['all','active','inactive'].includes(c.params[1])) ||
                (memo.path === 'inventory/movements' && c.params[0] === 'productFilter') ||
                (allowDisposalPreview && memo.path === 'inventory/expiry' && c.params[0] === 'showDisposalModal' && c.params[1] === false)
              )) ||
              (allowDisposalPreview && c.method === 'openDisposalModal' && memo.path === 'inventory/expiry' &&
                c.params.length === 1 && Number.isInteger(c.params[0]) && c.params[0] > 0) ||
              (allowWarningValidation && c.method === 'saveWarningDays' && memo.path === 'inventory/expiry' &&
                c.params.length === 0 && String(updates.warningDays) === '0')
            ))
          }
          return await route.continue()
        } catch {
          blocked++
          await route.abort().catch(()=>{})
        }
      })
      await ctx.routeWebSocket('**/*', socket => { blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(12000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { runtimeErrors++ })
      await fn(p, () => { setup = false }, permit)
      must(!pendingSave)
      session.verifyServer()
      must(!blocked && !runtimeErrors)
    } catch (err) {
      const line = Array.from((err.stack||'').matchAll(/inventory\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>70)[0]||null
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
    await ensureLocale(p)
  }
  const capture = async (p,name) => {
    await localized(p)
    const main = p.locator('main#app-main')
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      const text = await main.innerText()
      must(!pageLeakScan.test(text) && !/UI Release Tester|Synthetic Reader|Synthetic NoAccess/.test(text))
      must(!await main.locator('canvas,iframe,#account-options').count())
      const audit = await p.evaluate(auditFn)
      const file = name+'__'+lang+'__'+size.width+'x'+size.height+'.png'
      await main.screenshot({path:path.join(outDir,file), animations:'disabled',caret:'hide'})
      for (const k of targets) output[k].screenshots.push(file)
      output.frames[file] = {...size,region:'main#app-main',overflow:audit.overflow,
        fieldCount:audit.fields.length,fieldProblems:audit.fields.filter(f=>f.problems.length).length}
    }
    await p.setViewportSize(desktop)
  }
  const clickLink = async (p, link, dest) => {
    await Promise.all([p.waitForURL(u=>local(u) && u.pathname===dest),link.click()])
    await ready(p)
    await localized(p)
  }
  const search = async (p,selector,value) => {
    await Promise.all([p.waitForResponse(r=>wireUpdate.test(new URL(r.url()).pathname) &&
      r.status()===200 && r.request().postDataJSON().components.some(c=>c.updates.search===value)),p.fill(selector,value)])
    await p.waitForFunction(()=>document.querySelectorAll('main tbody tr').length===1)
  }
  const waitWire = async (p, matchFn, triggerFn) => {
    const [res] = await Promise.all([
      p.waitForResponse(r => {
        if (r.request().method() !== 'POST' || !wireUpdate.test(new URL(r.url()).pathname)) return false
        try { return r.request().postDataJSON().components.some(matchFn) } catch { return false }
      }),
      triggerFn()
    ])
    check(res.status() === 200, 'Livewire update responded 200', { http: res.status() })
    await ready(p)
    return res
  }
  const withDelayedWire = async (p, matchFn, triggerFn, sampleFn) => {
    let sampled = false
    const handler = async route => {
      try {
        const req = route.request()
        if (req.method() === 'POST' && wireUpdate.test(new URL(req.url()).pathname)) {
          let matches = false
          try { matches = req.postDataJSON().components.some(matchFn) } catch {}
          if (matches && !sampled) {
            await p.waitForTimeout(450)
            sampled = true
            await sampleFn()
          }
        }
      } finally {
        await route.fallback()
      }
    }
    await p.route('**/*', handler)
    try {
      await waitWire(p, matchFn, triggerFn)
    } finally {
      await p.unroute('**/*', handler)
    }
    observe(sampled, 'Delayed Livewire request intercepted to sample busy state')
  }
  const openFiltersIfCollapsed = async (p, searchSel) => {
    const toggle = p.locator(`section:has(${searchSel}) button[aria-controls]`).first()
    if (await toggle.count() && await toggle.getAttribute('aria-expanded') === 'false') {
      await toggle.click()
      await p.locator(`section:has(${searchSel}) button[aria-controls][aria-expanded="true"]`).first().waitFor()
    }
  }
  const checkDenied = async (p, route, forbiddenTokens = []) => {
    const res = await p.goto(new URL(route, origin).href, { waitUntil: 'domcontentloaded' })
    const body = await p.locator('body').innerText()
    const hasLeak = pageLeakScan.test(body) || allCosts.test(body) ||
      forbiddenTokens.some(t => t && body.includes(t))
    check(res.status() === 403 && here(p) === route.split('?')[0] && !hasLeak && body.includes(L.deniedTitle),
      'Unauthorized access denied with localized 403 and no leaked data', { http: res.status() })
  }
  const enterLink = async (p, link, dest) => {
    await link.focus()
    check(await link.evaluate(el => el === document.activeElement && el.tabIndex >= 0 &&
      !!(el.getAttribute('aria-label') || el.innerText.trim())), 'Named link takes keyboard focus')
    await Promise.all([p.waitForURL(u => local(u) && u.pathname === dest), p.keyboard.press('Enter')])
    await ready(p)
    await localized(p)
    check(here(p) === dest, 'Enter opens expected destination')
  }
  await withContext('Product recovery','J24 W031',async (p,finishSetup)=>{
    await login(p)
    finishSetup()
    await go(p,'/products/create')
    await ready(p)
    const [unit,publicUnit,label] = sql(`SELECT id,public_id,COALESCE(NULLIF(name_${lang},''),name_ar) FROM units
      WHERE company_id=${co} AND code='packij' AND active=1`).split('\t')
    check(ulid.test(publicUnit) && /^\d+$/.test(unit) && !product(),'Active public unit and unused SKU')
    const before = economic()
    const count = () => Number(sql('SELECT COUNT(*) FROM products WHERE company_id='+co))
    const initial = count()
    const select = p.locator('#product-base-unit-id')
    await select.selectOption({label})
    check(await select.inputValue()===unit,'Visible unit matches public unit through the native numeric option')
    for (const [key,value] of Object.entries(fields)) await p.fill('#product-'+key,value)
    const retained = async () => {
      for (const [key,value] of Object.entries(fields)) must(await p.inputValue('#product-'+key)===value)
      check(await select.inputValue()===unit,'Names, SKU, price and unit retained without re-entry')
    }
    const submit = p.locator('form[data-entry-start=name] button[type=submit]')
    await capture(p,'J24-ready')
    step('J24 W031','Lost response after commit')
    armed = true
    await submit.click()
    await p.locator('[x-ref=failure]').waitFor()
    const id = product()
    const persisted = () => ulid.test(id) && product()===id && count()===initial+1 && economic()===before &&
      sql(`SELECT COUNT(*) FROM products p JOIN product_units u ON u.product_id=p.id AND u.company_id=p.company_id
        WHERE p.company_id=${co} AND p.public_id='${id}' AND p.name_ar='${fields['name-ar']}' AND p.name_en='${fields['name-en']}'
        AND p.default_sale_price_base=42.75 AND p.track_stock=1 AND p.base_unit_id=${unit}
        AND u.unit_id=${unit} AND u.is_base=1 AND u.conversion_to_base=1
        AND NOT EXISTS (SELECT 1 FROM stock_movements WHERE product_id=p.id)
        AND NOT EXISTS (SELECT 1 FROM inventory_balances WHERE product_id=p.id)`)==='1'
    check(dropped && saves===1 && persisted(),'One committed product with exact fields, no opening stock or journal before retry')
    await retained()
    await capture(p,'J24-lost')
    step('J24 W031','Repeat the uncertain operation in the same tab')
    // A rejected save quarantines the original document queue. A second press
    // must be refused locally without authorizing another server request.
    await submit.click()
    await p.waitForFunction(() => document.activeElement === document.querySelector('[x-ref=failure]'))
    check(saves===1 && persisted() && await p.locator('[x-ref=failure]').isVisible(),
      'The uncertain save stays blocked, explains the failure and returns focus')
    await retained()
    await capture(p,'J24-blocked')
    step('J24 W031','Deliberately resubmit identical SKU on a fresh create form')
    await go(p,'/products/create')
    await ready(p)
    await select.selectOption({label})
    for (const [key,value] of Object.entries(fields)) await p.fill('#product-'+key,value)
    await retained()
    armed = true
    await submit.press('Enter')
    await p.locator('#product-sku-error').waitFor()
    await retained()
    check(saves===2 && persisted() && await p.getAttribute('#product-sku','aria-invalid')==='true','Duplicate SKU validation preserves the same single product and stock')
    await ready(p)
    const focusedDuplicate = await p.locator('#product-sku:focus[aria-describedby="product-sku-error"]').count() === 1
    await capture(p,'J24-repeat')
    step('W031','Correct the duplicate SKU locally without another save')
    const duplicate = ar ? 'هذا الرمز مستخدم. أدخل رمزًا آخر.' : 'This SKU is in use. Enter another code.'
    observe(focusedDuplicate &&
      (await p.locator('#product-sku-error[role=alert]').textContent()).trim() === duplicate,
    'Duplicate feedback is localized, linked and focused on the SKU')
    const corrected = sku + '-DRAFT'
    await p.locator('#product-sku').press('End')
    await p.keyboard.type('-DRAFT')
    await p.keyboard.press('Tab')
    observe(await p.inputValue('#product-sku') === corrected && await p.locator('#product-draft-barcode:focus').count() === 1 &&
      await p.inputValue('#product-name-ar') === fields['name-ar'] && await p.inputValue('#product-name-en') === fields['name-en'] &&
      await p.inputValue('#product-suggested-sale-price') === '42.75' && await select.inputValue() === unit,
    'Keyboard correction retains both names, price and unit and moves to barcode')
    await enterLink(p, p.locator('main [data-entry-form] header a[href$="/products"]'), '/products')
    check(saves === 2 && persisted(), 'Leaving the corrected draft preserves the single original product')
    step('J24 W030','Find original product')
    await go(p,'/products')
    await ready(p)
    await search(p,'#products-search',sku)
    const row = p.locator('#product-'+id)
    await row.waitFor()
    check(await p.locator('main tr[id^=product-]').count()===1,'One matching catalog row')
    await capture(p,'J24-catalog')
    step('J24 W033','Recover by opening committed product')
    await clickLink(p,row.locator('a[data-row-link]'),'/products/'+id)
    await p.reload()
    await ready(p)
    const text = await p.locator('main').innerText()
    check([sku,label,'42.75',fields['name-'+lang]].every(v=>text.includes(v)) && persisted(),'Reloaded product matches original submission')
    await capture(p,'J24-recovered')
    end('J24','PASS','Web with a unique SKU. Same-tab repeat is blocked. An intentional new identical submission is rejected and the saved record can be found by SKU. No general replay guarantee for blank SKUs.')
    end('W030 W033','PARTIAL','Product recovery scope only.')
    end('W031', 'PARTIAL')
  })
  // Inspect both forms without submitting here. The isolated saves run last.
  for (const id of ['W031', 'W032']) await withContext(id + ' product editor', id, async (p, finishSetup) => {
    await login(p)
    finishSetup()
    const edit = id === 'W032'
    const key = product()
    if (edit) check(ulid.test(key), 'Existing movement-free J24 product available for edit')
    const route = edit ? '/products/' + key + '/edit' : '/products/create'
    const snapshot = () => sql(`SELECT public_id,sku,name_ar,name_en,base_unit_id,default_sale_price_base,updated_at
      FROM products WHERE company_id=${co} ORDER BY id`)
    const before = snapshot(), counts = economic(), priorSaves = saves
    const localName = '#product-name-' + lang
    const otherName = '#product-name-' + (ar ? 'en' : 'ar')
    const unit = p.locator('#product-base-unit-id')
    const form = p.locator('form[data-entry-start=name]')
    const actions = form.locator('[data-mobile-actions]')
    const initial = async () => form.locator('input[type=text], select').evaluateAll(nodes => nodes.map(n => n.value))
    step(id, 'Desktop entry focus and keyboard order')
    await go(p, route)
    await ready(p)
    await localized(p)
    const originalValues = await initial()
    check(await p.inputValue('#product-sku') === (edit ? sku : '') &&
      await p.inputValue(localName) === (edit ? fields['name-' + lang] : '') &&
      await p.inputValue(otherName) === (edit ? fields[ar ? 'name-en' : 'name-ar'] : ''),
    'Editor opens with expected SKU and bilingual names')
    observe(await p.locator(localName + ':focus').count() === 1, 'Desktop entry focuses the current language name')
    await p.locator(localName).focus()
    const draftName = ar ? 'مسودة اختبار' : 'Test draft'
    await p.keyboard.press('Control+a')
    await p.keyboard.type(draftName)
    await p.keyboard.press('Tab')
    check(await p.locator(otherName + ':focus').count() === 1 &&
      await p.getAttribute('#product-name-ar', 'dir') === 'rtl' && await p.getAttribute('#product-name-en', 'dir') === 'ltr',
    'Tab reaches the other language with explicit name directions')
    await p.keyboard.press('Tab')
    const selected = await unit.inputValue()
    const selectedIndex = await unit.evaluate(el => el.selectedIndex)
    check(!!selected && await unit.evaluate(el => el === document.activeElement && el.required && el.willValidate),
      'Tab reaches a required, editable base unit')
    step(id, 'Native unit constraint and recovery without submission')
    await p.keyboard.press('Home')
    check(await unit.evaluate(el => !el.value && el.validity.valueMissing && !el.checkValidity()),
      'Home selects the blank option and fails the native required constraint')
    for (let i = 0; i < selectedIndex; i++) await p.keyboard.press('ArrowDown')
    check(await unit.evaluate(el => el.checkValidity()) && await unit.inputValue() === selected &&
      await p.inputValue(localName) === draftName, 'Arrow keys restore the unit and recover validity with draft name retained')
    await p.keyboard.press('Tab')
    check(await p.locator('#product-suggested-sale-price:focus[dir=ltr]').count() === 1, 'Tab reaches LTR price')
    await p.keyboard.press('Tab')
    check(await p.locator('#product-sku:focus[dir=ltr]').count() === 1, 'Tab reaches LTR SKU')
    await p.keyboard.press('End')
    await p.keyboard.type('-DRAFT')
    await p.keyboard.press('Enter')
    check(here(p) === route && await p.inputValue('#product-sku') === (edit ? sku : '') + '-DRAFT' &&
      await p.locator('#product-sku:focus').count() === 1, 'Scanner Enter stays on the unsaved SKU')
    check(await actions.locator('button[type=submit]').isEnabled() &&
      await actions.locator('button').count() === (edit ? 1 : 2), 'Expected save actions available')
    await capture(p, id + '-draft')
    step(id, 'Mobile viewport action clearance')
    await p.setViewportSize(mobile)
    await ready(p)
    for (const field of [localName, '#product-sku']) {
      await p.locator(field).focus()
      await ready(p)
      observe(await actions.evaluate((bar, selector) => {
        const input = document.querySelector(selector)
        const r = input.getBoundingClientRect()
        const usable = el => {
          const b = el.getBoundingClientRect()
          return b.left >= 0 && b.right <= innerWidth && b.top >= 0 && b.bottom <= innerHeight &&
            el.contains(document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2))
        }
        return getComputedStyle(bar).position === 'sticky' && input === document.activeElement &&
          usable(input) && r.bottom <= bar.getBoundingClientRect().top &&
          [...bar.querySelectorAll('button')].every(b => usable(b) && b.getBoundingClientRect().height >= 44 &&
            b.getBoundingClientRect().width >= 44 && !b.disabled)
      }, field), 'Sticky actions are reachable, at least 44px and clear of focused ' + field, mobile)
    }
    step(id, 'Leave through Products and reopen')
    await enterLink(p, p.locator('main [data-entry-form] header a[href$="/products"]'), '/products')
    await p.locator('#products-search').waitFor()
    await go(p, route)
    await ready(p)
    await localized(p)
    check(JSON.stringify(await initial()) === JSON.stringify(originalValues), 'Fresh mobile editor discards unsaved text and restores selections')
    observe(!await form.locator('input:focus, select:focus').count(), 'Mobile entry avoids automatic field focus')
    if (edit) {
      step(id, 'Movement-backed product protects its base unit')
      const [tracked, baseUnit] = sql(`SELECT public_id,base_unit_id FROM products WHERE company_id=${co} AND sku='IJ-J25'`).split('\t')
      check(ulid.test(tracked) && /^\d+$/.test(baseUnit), 'Known tracked fixture and base unit')
      await go(p, '/products/' + tracked + '/edit')
      await ready(p)
      await localized(p)
      const note = ar ? 'لا يمكن تغيير الوحدة الأساسية لوجود حركات مخزنية سابقة.' : 'Cannot change base unit because stock movements exist.'
      check(await p.inputValue('#product-sku') === 'IJ-J25' && await unit.inputValue() === baseUnit &&
        await unit.isDisabled() && await unit.getAttribute('aria-describedby') === 'product-base-unit-note' &&
        (await p.locator('#product-base-unit-note').innerText()).trim() === note,
      'Movement-backed product retains the locked base unit with localized explanation')
      await capture(p, 'W032-locked-unit')
    }
    check(saves === priorSaves && snapshot() === before && economic() === counts,
      'No additional saves, product identity, price, unit, timestamp or economic count changes')
    end(id, 'PARTIAL')
  })

  const inventoryKeys = 'J25 W038 W033 W044 W039'
  for (const role of ['owner','reader']) await withContext('Inventory '+role,inventoryKeys,async (p,finishSetup)=>{
    const restricted = role==='reader'
    const actor = restricted ? session.user.reader : session.user
    await login(p,actor.email,actor.password)
    finishSetup()
    const before = economic()
    const [pid,key,wid,bid,wh,unit,name] = sql(`SELECT p.id,p.public_id,w.id,b.id,
      COALESCE(NULLIF(w.name_${lang},''),w.name_ar),COALESCE(NULLIF(u.name_${lang},''),u.name_ar),p.name_${lang}
      FROM products p JOIN inventory_balances b ON b.product_id=p.id AND b.company_id=p.company_id
      JOIN warehouses w ON w.id=b.warehouse_id AND w.company_id=p.company_id
      JOIN units u ON u.id=p.base_unit_id AND u.company_id=p.company_id
      WHERE p.company_id=${co} AND p.sku='IJ-J25' AND p.track_expiry=1 AND b.quantity_base=13`).split('\t')
    check([pid,wid,bid].every(v=>/^\d+$/.test(v)) && ulid.test(key) && !!name,'Tracked product has 13 base units at the fixture warehouse')
    const lots = () => sql(`SELECT l.lot_number,IFNULL(l.expiry_date,'unknown'),CAST(b.quantity_base AS SIGNED),
      COUNT(m.id),SUM(m.quantity_delta_base=5),SUM(m.quantity_delta_base=-2)
      FROM inventory_lot_balances b JOIN inventory_lots l ON l.id=b.lot_id AND l.company_id=b.company_id
      JOIN stock_movements m ON m.lot_id=l.id AND m.company_id=b.company_id AND m.warehouse_id=b.warehouse_id AND m.product_id=b.product_id
      WHERE b.company_id=${co} AND b.product_id=${pid} AND b.warehouse_id=${wid}
      GROUP BY l.lot_number,l.expiry_date,b.quantity_base
      HAVING SUM(m.quantity_delta_base)=b.quantity_base AND MIN(m.unit_cost_base)=73.61 AND MAX(m.unit_cost_base)=73.61
      ORDER BY l.lot_number`)
    const snapshot = lots()
    const records = snapshot.split('\n').map(r=>r.split('\t'))
    const early = records[0]?.[1], late = records[1]?.[1]
    check(/^\d{4}-\d\d-\d\d$/.test(early) && early<late &&
      snapshot===[['IJ-EARLY',early,3,2,1,1],['IJ-LATE',late,5,1,1,0],['IJ-UNKNOWN','unknown',5,1,1,0]].map(r=>r.join('\t')).join('\n'),
      'Canonical receipt and sale prove FEFO with retained unknown expiry',{received:15,issued:2,earlyRemaining:3,lateRemaining:5,unknownRemaining:5})
    const costs = /(?:73\.61|956\.93|368\.05|147\.22|220\.83)/
    const payloads = []
    if (restricted) p.on('response',r=>{
      if (r.request().resourceType()==='document'||wireUpdate.test(new URL(r.url()).pathname))
        payloads.push(r.text().then(s=>!costs.test(s),()=>false))
    })
    const verify = async (node,values,label) => {
      const text = await node.innerText()
      check(values.every(v=>text.includes(v)),label)
      if (restricted) check(!costs.test(await p.content()) && (await Promise.all(payloads)).every(Boolean),'Reader receives no fixture costs in markup or responses')
    }
    const main = p.locator('main#app-main')
    const overview = async () => {
      await go(p,'/inventory')
      await ready(p)
      await search(p,'#inventory-stock-search','IJ-J25')
      const row = p.locator('main tr').filter({has:p.locator('#stock-product-'+bid)})
      await row.waitFor()
      await verify(row,[name,wh,unit,'13'],'Overview matches warehouse, quantity and unit')
    }
    step('J25 W038','Filtered overview '+role)
    await overview()
    await capture(p,'J25-stock-'+role)
    step('J25 W033','Product detail '+role)
    await clickLink(p,p.locator('#stock-product-'+bid),'/products/'+key)
    await verify(main,[name,unit,'13','IJ-J25',...(restricted?[]:['73.61','956.93'])],'Detail stock and permitted value')
    const tab = async (id,values) => {
      await p.click('#tab-'+id)
      const panel = p.locator('#panel-product[aria-labelledby=tab-'+id+']')
      await panel.waitFor()
      await verify(panel,values,'Product tab '+id)
    }
    await tab('warehouses',[wh,'13',unit])
    await tab('lots',['IJ-EARLY','IJ-LATE','IJ-UNKNOWN',early,late])
    const list = await p.locator('#panel-product').innerText()
    check(list.indexOf('IJ-EARLY') < list.indexOf('IJ-LATE') && list.indexOf('IJ-LATE') < list.indexOf('IJ-UNKNOWN'), 'Soonest expiry appears first, unknown expiry last')
    const productStatus = await p.locator('#panel-product tbody tr').evaluateAll(els =>
      els.map(tr=>tr.cells[3].innerText.replace(/\s+/g,'')))
    await capture(p,'J25-lots-'+role)
    step('J25 W044','Expiry filters '+role)
    await overview()
    await clickLink(p,p.locator('#stock-lots-'+bid),'/inventory/expiry')
    check(await p.inputValue('#expiry-product')===pid && await p.inputValue('#expiry-warehouse')===wid,'Product and warehouse retained')
    const rows = main.locator('tbody tr')
    for (const [tag,date,qty] of records) {
      const row = rows.filter({hasText:tag})
      await verify(row,[name,wh,unit,date==='unknown'?'—':date],'Expiry row '+tag)
      check((await row.locator('td').nth(5).locator('bdi').innerText()).trim()===qty,'Exact lot balance '+tag)
    }
    const statuses = await rows.evaluateAll(els => els.map(tr=>tr.cells[4].innerText.replace(/\s+/g,'')))
    check(productStatus.length===3 && JSON.stringify(productStatus)===JSON.stringify(statuses) &&
      (await rows.last().innerText()).includes('IJ-UNKNOWN'),'Expiry and product views agree on local day and sort undated lots last')
    if (!restricted) check(await rows.evaluateAll(els => els.every(tr=>{
      const box = tr.cells[6].getBoundingClientRect(), actions = tr.cells[7].getBoundingClientRect()
      return box.right <= actions.left+1 || actions.right <= box.left+1
    })), 'Valuation stays clear of the action column')
    await capture(p,'J25-expiry-'+role)
    await p.selectOption('#expiry-timeframe','30')
    await rows.filter({hasText:'IJ-LATE'}).waitFor({state:'detached'})
    check(await rows.count()===1 && (await rows.innerText()).includes('IJ-EARLY'),'Thirty-day expiry window isolates early lot')
    await capture(p,'J25-soon-'+role)
    await p.selectOption('#expiry-timeframe','expired')
    await rows.filter({hasText:'IJ-EARLY'}).waitFor({state:'detached'})
    check(await rows.count()===1 && !await rows.locator('td + td').count(),'Expired filter shows an empty list')
    await capture(p,'J25-expired-'+role)
    await p.selectOption('#expiry-timeframe','unknown')
    await rows.filter({hasText:'IJ-UNKNOWN'}).waitFor()
    check(await rows.count()===1 && (await rows.innerText()).includes('IJ-UNKNOWN'),'Unknown expiry filter isolates undated lot')
    await capture(p,'J25-unknown-'+role)
    step('J25 W039','Movement detail '+role)
    await clickLink(p,main.locator('[id^=expiry-movements-desktop-]'),'/inventory/movements')
    const movement = main.locator('li').filter({has:p.locator('[id^=movement-product-]')})
    check(await p.inputValue('#stock-movements-warehouse')===wid && await movement.count()===4,'Three receipts and one issue at selected warehouse')
    for (const [tag,date] of records) {
      const incoming = movement.filter({hasText:tag}).filter({hasText:'+5'})
      await verify(incoming,[name,wh,unit,...(date==='unknown'?[]:[date])],'Inbound '+tag)
    }
    const issue = movement.filter({has:p.locator('bdi').filter({hasText:/^-2$/})}).filter({hasText:'IJ-EARLY'})
    await verify(issue,[wh,unit,early],'Outbound movement uses earliest lot')
    await issue.locator('summary').click()
    await verify(issue,restricted?[]:['73.61','147.22'],'Expanded issue details follow cost permission')
    await capture(p,'J25-expanded-'+role)
    await issue.locator('summary').click()
    check((await main.locator('button[aria-expanded] span[aria-label]').allTextContents()).some(x=>x.trim()==='2'),
      'Active filters count includes product and warehouse')
    await capture(p,'J25-movements-'+role)
    check(lots()===snapshot && economic()===before,'Read workflow preserved stock, lot movements and journal counts')
    if (restricted && output.ownerComplete) {
      end('J25','PASS','Web only. Canonical fixture sale exercises FEFO with dated and undated lots.')
      end('W038 W033 W044 W039','PARTIAL','Scoped to stock inspection, expiry filtering, movement directions and reader cost restrictions.')
    }
    if (restricted) {
      step('W031','Stock reader denied creation')
      await go(p,'/products/create',403)
      check(!await p.locator('#product-sku').count(),'No creation fields returned')
    }
    if (!restricted) output.ownerComplete = true
  })

  for (const role of ['owner', 'reader']) await withContext('W033 detail ' + role, 'W033', async (p, finishSetup) => {
    const restricted = role === 'reader'
    const actor = restricted ? session.user.reader : session.user
    await login(p, actor.email, actor.password)
    finishSetup()
    const before = economic()
    const [key, name] = sql(`SELECT public_id,name_${lang} FROM products WHERE company_id=${co} AND sku='IJ-J25'`).split('\t')
    check(ulid.test(key) && !!name, 'Known tracked product for detail navigation')
    const detail = '/products/' + key
    const main = p.locator('main#app-main')
    const row = main.locator('#product-link-' + key)
    const panel = main.locator('#panel-product[role=tabpanel]')
    step('W033', 'Filtered register to tracked record ' + role)
    await go(p, '/products?q=IJ-J25', 200, '/products')
    await ready(p)
    check(await p.inputValue('#products-search') === 'IJ-J25' && (await row.innerText()).trim() === name,
      'Filtered register identifies the expected localized product')
    await enterLink(p, row, detail)
    check((await main.locator('header h1 bdi').innerText()).trim() === name &&
      (await main.locator('header bdi[dir=ltr]').first().innerText()).trim() === 'IJ-J25' &&
      (await main.locator('dl dd bdi[dir=ltr]').first().innerText()).trim() === '13',
    'Header identity and exact LTR stock quantity match the tracked fixture')
    const editLink = main.locator('a[href$="' + detail + '/edit"]')
    check(restricted ? !await editLink.count() && !await main.locator('#tab-purchase_history').count() :
      await editLink.isVisible(), 'Edit visibility matches role and reader lacks purchase history')
    step('W033', 'Browser Back from detail ' + role)
    await p.goBack({ waitUntil: 'domcontentloaded' })
    await ready(p)
    check(here(p) === '/products' && await p.inputValue('#products-search') === 'IJ-J25' && await row.isVisible(),
      'Browser Back restores the tracked product filter and row')
    observe(await row.evaluate(el => el === document.activeElement), 'Browser Back restores the originating row link focus')
    await enterLink(p, row, detail)
    step('W033', 'Directional keyboard navigation ' + role)
    await main.locator('#tab-overview[aria-selected=true][tabindex="0"]').focus()
    const advance = async target => {
      const response = await waitWire(p, c => c.calls.some(call => call.method === 'setTab' && call.params[0] === target),
        () => p.keyboard.press(ar ? 'ArrowLeft' : 'ArrowRight'))
      await main.locator('#panel-product[aria-labelledby=tab-' + target + ']').waitFor()
      await ready(p)
      check(await main.locator('[role=tab][tabindex="0"]').count() === 1 &&
        await main.locator('[role=tab][aria-selected=true]').count() === 1 &&
        await main.locator('#tab-' + target + ':focus[tabindex="0"][aria-selected=true][aria-controls=panel-product]').count() === 1,
      'Directional arrow moves focus and selection to linked panel ' + target)
      if (restricted) check(!allCosts.test(await response.text()) && !allCosts.test(await p.content()),
        'Reader keyboard tab response and markup exclude fixture costs')
    }
    await advance('warehouses')
    check((await panel.locator('tbody tr td:nth-child(2) bdi[dir=ltr]').first().innerText()).trim() === '13',
      'Warehouse panel shows the same exact LTR quantity')
    await advance('movements')
    await advance('lots')
    const lotText = await panel.innerText()
    check(['IJ-EARLY', 'IJ-LATE', 'IJ-UNKNOWN'].every(tag => lotText.includes(tag)) && await panel.locator('tbody tr').count() === 3,
      'Keyboard navigation reaches three lot rows')
    await p.keyboard.press('Tab')
    check(await panel.evaluate(el => document.activeElement === el), 'Tab leaves the tablist for its active panel')
    await capture(p, 'W033-keyboard-' + role)
    step('W033', 'Header return from selected tab ' + role)
    await enterLink(p, main.locator('header a[href$="#product-' + key + '"]'), '/products')
    check(new URL(p.url()).hash === '#product-' + key && await p.inputValue('#products-search') === 'IJ-J25' &&
      await row.isVisible(), 'Products header link preserves search and points to the original product')
    step('W033', 'Barcode empty state ' + role)
    await go(p, detail + '?tab=barcodes', 200, detail)
    await ready(p)
    const empty = ar ? 'لا توجد باركودات مسجلة لهذا الصنف.' : 'No barcodes registered for this product.'
    check(await panel.getAttribute('aria-labelledby') === 'tab-barcodes' && (await panel.innerText()).includes(empty) &&
      !await panel.locator('a[href*="/barcode-labels"]').count(), 'No print link for a product without barcodes')
    if (restricted) {
      step('W033', 'Restricted purchase history deep link')
      const response = await go(p, detail + '?tab=purchase_history', 200, detail)
      await ready(p)
      check(await panel.getAttribute('aria-labelledby') === 'tab-overview' &&
        !await main.locator('#tab-purchase_history').count() && !allCosts.test(await response.text()) &&
        !allCosts.test(await p.content()), 'Reader receives overview without purchase history or fixture costs')
    }
    check(economic() === before, 'Detail navigation preserves economic row counts')
    end('W033', 'PARTIAL', 'Keyboard, Back and barcode empty state checked for ' + role +
      '. No printable barcode in the tracked fixture. No print or share execution.')
  })

  // Extended W030 acceptance checks: bilingual filters, empty, reset, busy, row actions, return focus, redaction.
  for (const role of ['owner', 'reader']) await withContext('W030 products register ' + role, 'W030', async (p, finishSetup) => {
    const restricted = role === 'reader'
    const actor = restricted ? session.user.reader : session.user
    const payloads = []
    await login(p, actor.email, actor.password)
    finishSetup()
    if (restricted) p.on('response', r => {
      if (r.request().resourceType() === 'document' || wireUpdate.test(new URL(r.url()).pathname))
        payloads.push(r.text().then(s => !allCosts.test(s), () => false))
    })
    const before = economic()
    const [catKey] = sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='IJ-CAT'`).split('\t')
    const [offKey] = sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='IJ-OFF'`).split('\t')
    const [expKey] = sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='IJ-EXP'`).split('\t')
    const [catId, catName] = sql(`SELECT id,COALESCE(NULLIF(name_${lang},''),name_ar) FROM product_categories WHERE company_id=${co} AND name_en='Test Category'`).split('\t')
    const [brandId, brandName] = sql(`SELECT id,COALESCE(NULLIF(name_${lang},''),name_ar) FROM brands WHERE company_id=${co} AND name_en='Test Brand'`).split('\t')
    check(ulid.test(catKey) && ulid.test(offKey) && ulid.test(expKey) && /^\d+$/.test(catId) && /^\d+$/.test(brandId),
      'Extended W030 product, category and brand fixtures present')
    const main = p.locator('main#app-main')
    const rows = main.locator('tbody tr[id^="product-"]')
    const checkRedaction = async label => {
      if (!restricted) return
      const html = await p.content()
      check(!allCosts.test(html) && (await Promise.all(payloads)).every(Boolean), label)
    }

    step('W030', 'Initial products list and role controls ' + role)
    await go(p, '/products')
    await ready(p)
    await checkRedaction('Reader receives no fixture costs on initial /products load')
    if (restricted) {
      check(!await main.locator('a[href$="/products/create"]').count(), 'Reader cannot see add-product link')
      check(!await main.locator('a[href$="/edit"], a[href*="/barcode-labels"]').count(), 'Reader sees no row edit or label actions')
    } else {
      check(await main.locator('a[href$="/products/create"]').isVisible(), 'Owner sees add-product link')
      check(await main.locator('details summary').first().isVisible(), 'Owner sees tools menu')
    }

    step('W030', 'Delayed search busy state and empty list ' + role)
    await withDelayedWire(
      p,
      c => c.updates?.search === 'NO-MATCH-QA-W030',
      () => p.fill('#products-search', 'NO-MATCH-QA-W030'),
      async () => {
        const busyVisible = await main.locator('p[role="status"]:visible, .scanner-field:has(#products-search) [role="status"]:visible').count() > 0
        observe(busyVisible, 'Visible status or loading indicator while product search is pending')
      }
    )
    const emptyText = (await main.locator('tbody td[colspan] p').innerText()).trim()
    check(await rows.count() === 0 && emptyText === L.emptyProducts, 'Localized empty products state shown')
    if (!restricted) await capture(p, 'W030-empty-owner')
    await checkRedaction('Reader receives no fixture costs on empty /products search')

    step('W030', 'Reset clears search and restores focus ' + role)
    const resetOutside = p.locator('section:has(#products-search) button[wire\\:click="resetFilters"]')
    check(await resetOutside.isVisible(), 'Reset button visible when only search is active')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetOutside.click())
    check(await p.inputValue('#products-search') === '' && await rows.count() > 0, 'Reset clears search and restores product rows')
    observe(await p.evaluate(() => document.activeElement?.id === 'products-search'), 'Reset returns focus to #products-search')

    step('W030', 'Secondary filters and status pills ' + role)
    await openFiltersIfCollapsed(p, '#products-search')
    await waitWire(p, c => String(c.updates?.categoryFilter) === catId, () => p.selectOption('#products-category-filter', catId))
    check(await rows.count() === 1 && await p.locator('#product-' + catKey).isVisible(), 'Category filter isolates IJ-CAT', { category: !!catName })
    await waitWire(p, c => String(c.updates?.brandFilter) === brandId, () => p.selectOption('#products-brand-filter', brandId))
    check(await rows.count() === 1 && await p.locator('#product-' + catKey).isVisible(), 'Brand filter keeps IJ-CAT', { brand: !!brandName })
    await waitWire(p, c => c.updates?.lowStockOnly === true, () => p.check('#products-low-stock-only'))
    check(await rows.count() === 1 && await p.locator('#product-' + catKey).isVisible(), 'Low-stock filter includes IJ-CAT')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetOutside.click())
    await openFiltersIfCollapsed(p, '#products-search')
    await waitWire(p, c => c.updates?.expiryOnly === true, () => p.check('#products-expiry-only'))
    check(await p.locator('#product-' + expKey).isVisible() && !await p.locator('#product-' + catKey).count(), 'Expiry filter shows tracked expiry products only')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetOutside.click())
    const statusGroup = p.locator('section:has(#products-search) [role="group"]')
    await waitWire(
      p,
      c => c.calls?.some(x => x.method === '$set' && x.params[0] === 'statusFilter' && x.params[1] === 'inactive') || c.updates?.statusFilter === 'inactive',
      () => statusGroup.getByRole('button', { name: L.statusInactive, exact: true }).click()
    )
    check(await rows.count() === 1 && await p.locator('#product-' + offKey).isVisible(), 'Inactive status pill isolates IJ-OFF')
    await waitWire(
      p,
      c => c.calls?.some(x => x.method === '$set' && x.params[0] === 'statusFilter' && x.params[1] === 'active') || c.updates?.statusFilter === 'active',
      () => statusGroup.getByRole('button', { name: L.statusActive, exact: true }).click()
    )
    check(!await p.locator('#product-' + offKey).count(), 'Active status pill excludes IJ-OFF')
    if (!restricted) await capture(p, 'W030-filters-owner')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetOutside.click())
    check(await p.inputValue('#products-category-filter') === '' && await p.inputValue('#products-brand-filter') === '' &&
      !await p.isChecked('#products-low-stock-only') && !await p.isChecked('#products-expiry-only'),
      'Reset clears category, brand and checkbox filters')
    await checkRedaction('Reader receives no fixture costs after /products filters')

    if (!restricted) {
      step('W030', 'Row actions desktop and mobile')
      await waitWire(p, c => c.updates?.search === 'IJ-CAT', () => p.fill('#products-search', 'IJ-CAT'))
      const catRow = p.locator('#product-' + catKey)
      await catRow.waitFor()
      const editLink = catRow.locator(`a[href$="/products/${catKey}/edit"]`)
      const labelLink = catRow.locator('a[href*="/barcode-labels"]')
      check(await editLink.isVisible() && await labelLink.isVisible(), 'Desktop row actions expose edit and barcode labels for active product')
      await p.setViewportSize(mobile)
      await ready(p)
      const toggle = catRow.locator('[data-row-details-toggle]')
      await toggle.click()
      check(await toggle.getAttribute('aria-expanded') === 'true', 'Mobile row details toggle expands')
      const mobileEditBox = await editLink.boundingBox()
      observe(!!mobileEditBox && mobileEditBox.height >= 44, 'Mobile edit row action meets 44px touch target', { height: mobileEditBox ? Math.round(mobileEditBox.height) : 0 })
      await p.setViewportSize(desktop)
      await ready(p)

      step('W030', 'Return position and focus after row navigation')
      const rowLink = catRow.locator('a[data-row-link]')
      const hasRestoreAttr = await rowLink.getAttribute('data-restore-focus') !== null && !!(await rowLink.getAttribute('id'))
      await clickLink(p, rowLink, '/products/' + catKey)
      await p.goBack({ waitUntil: 'domcontentloaded' })
      await ready(p)
      check(await p.inputValue('#products-search') === 'IJ-CAT' && await p.locator('#product-' + catKey).isVisible(),
        'Back restores filtered search and IJ-CAT row')
      const focusRestored = await p.evaluate(key => {
        const el = document.activeElement
        const row = document.getElementById('product-' + key)
        return !!(el && row && row.contains(el) && el.hasAttribute('data-row-link'))
      }, catKey)
      observe(hasRestoreAttr && focusRestored, 'Back restores focus to product row link (requires id and data-restore-focus on product-index)', { hasRestoreAttr, focusRestored })
    } else {
      await capture(p, 'W030-reader')
    }
    check(economic() === before, 'W030 workflow caused zero stock or journal mutations')
    if (restricted && output.W030.status !== 'FAIL') {
      end('W030', 'PASS', 'Web only. Covers bilingual search, category/brand/status/low-stock/expiry filters, empty, reset, busy, row actions, return focus, permissions and cost redaction.')
    }
  })

  // Extended W038 acceptance checks: warehouse/stock filters, empty, reset, busy, row actions, return focus, redaction.
  for (const role of ['owner', 'reader']) await withContext('W038 inventory overview ' + role, 'W038', async (p, finishSetup) => {
    const restricted = role === 'reader'
    const actor = restricted ? session.user.reader : session.user
    const payloads = []
    await login(p, actor.email, actor.password)
    finishSetup()
    if (restricted) p.on('response', r => {
      if (r.request().resourceType() === 'document' || wireUpdate.test(new URL(r.url()).pathname))
        payloads.push(r.text().then(s => !allCosts.test(s), () => false))
    })
    const before = economic()
    const [j25Bid, j25Key] = sql(`SELECT b.id,p.public_id FROM inventory_balances b JOIN products p ON p.id=b.product_id AND p.company_id=b.company_id WHERE b.company_id=${co} AND p.sku='IJ-J25'`).split('\t')
    const [catBid] = sql(`SELECT b.id FROM inventory_balances b JOIN products p ON p.id=b.product_id AND p.company_id=b.company_id WHERE b.company_id=${co} AND p.sku='IJ-CAT'`).split('\t')
    const [outBid] = sql(`SELECT b.id FROM inventory_balances b JOIN products p ON p.id=b.product_id AND p.company_id=b.company_id WHERE b.company_id=${co} AND p.sku='IJ-OUT'`).split('\t')
    const [wh2Id] = sql(`SELECT id FROM warehouses WHERE company_id=${co} AND code='WH-QA2'`).split('\t')
    check([j25Bid, catBid, outBid, wh2Id].every(v => /^\d+$/.test(v)) && ulid.test(j25Key), 'Extended W038 balance and warehouse fixtures present')
    const main = p.locator('main#app-main')
    const checkRedaction = async label => {
      if (!restricted) return
      const html = await p.content()
      check(!allCosts.test(html) && !html.includes(L.companyValue) && (await Promise.all(payloads)).every(Boolean), label)
    }

    step('W038', 'Role actions and valuation visibility ' + role)
    await go(p, '/inventory')
    await ready(p)
    await checkRedaction('Reader receives no valuation or fixture costs on /inventory')
    check(await p.locator('#stock-all-movements').isVisible() && await p.locator('#stock-all-lots').isVisible(), 'Movements and expiry quick links visible')
    if (restricted) {
      check(!await p.locator('#stock-opening, #stock-adjust, #stock-transfer').count(), 'Reader cannot see opening, adjust or transfer actions')
    } else {
      check(await p.locator('#stock-opening').isVisible() && await p.locator('#stock-adjust').isVisible() && await p.locator('#stock-transfer').isVisible(),
        'Owner sees opening, adjust and transfer actions')
      check((await main.innerText()).includes(L.companyValue), 'Owner sees company valuation summary')
    }

    step('W038', 'Delayed search busy state and empty list ' + role)
    await withDelayedWire(
      p,
      c => c.updates?.search === 'NO-MATCH-QA-W038',
      () => p.fill('#inventory-stock-search', 'NO-MATCH-QA-W038'),
      async () => {
        const spinner = await p.locator('.scanner-field:has(#inventory-stock-search) [role="status"]:visible').count() > 0
        observe(spinner, 'Visible search spinner while inventory search is pending')
      }
    )
    const emptyText = (await main.locator('tbody td[colspan="4"]').innerText()).trim()
    check(emptyText === L.emptyStock, 'Localized empty stock state shown')
    if (!restricted) await capture(p, 'W038-empty-owner')
    await checkRedaction('Reader receives no fixture costs on empty /inventory search')

    step('W038', 'Reset button visibility and behavior ' + role)
    const resetBtn = p.locator('section:has(#inventory-stock-search) button[wire\\:click="resetFilters"]')
    observe(await resetBtn.isVisible(), 'Reset button visible when only search is active (currently inside collapsed panel)')
    await openFiltersIfCollapsed(p, '#inventory-stock-search')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    check(await p.inputValue('#inventory-stock-search') === '' && await p.locator('[id^="stock-product-"]').count() > 0, 'Reset clears search and restores balances')
    observe(await p.evaluate(() => document.activeElement?.id === 'inventory-stock-search'), 'Reset returns focus to #inventory-stock-search')

    step('W038', 'Warehouse and stock status filters with busy check ' + role)
    await openFiltersIfCollapsed(p, '#inventory-stock-search')
    await withDelayedWire(
      p,
      c => String(c.updates?.selectedWarehouseId) === wh2Id,
      () => p.selectOption('#inventory-stock-warehouse', wh2Id),
      async () => {
        const resetDisabled = await resetBtn.isDisabled()
        const statusVisible = await main.locator('[role="status"]:visible').count() > 0
        observe(resetDisabled, 'Reset control disabled while warehouse filter is pending')
        observe(statusVisible, 'Visible status indicator while warehouse filter is pending')
      }
    )
    check(await p.locator('#stock-product-' + catBid).isVisible() && !await p.locator('#stock-product-' + j25Bid).count(),
      'Warehouse filter isolates WH-QA2 balance IJ-CAT')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    await openFiltersIfCollapsed(p, '#inventory-stock-search')
    await waitWire(p, c => c.updates?.stockFilter === 'low_stock', () => p.selectOption('#inventory-stock-status', 'low_stock'))
    check(await p.locator('#stock-product-' + catBid).isVisible(), 'Low-stock filter includes IJ-CAT')
    await waitWire(p, c => c.updates?.stockFilter === 'out_of_stock', () => p.selectOption('#inventory-stock-status', 'out_of_stock'))
    check(await p.locator('#stock-product-' + outBid).isVisible() && !await p.locator('#stock-product-' + j25Bid).count(),
      'Out-of-stock filter includes IJ-OUT and excludes stocked IJ-J25')
    await waitWire(p, c => c.updates?.stockFilter === 'in_stock', () => p.selectOption('#inventory-stock-status', 'in_stock'))
    check(!await p.locator('#stock-product-' + outBid).count() && await p.locator('#stock-product-' + j25Bid).isVisible(),
      'In-stock filter excludes IJ-OUT and includes IJ-J25')
    if (!restricted) await capture(p, 'W038-filters-owner')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    await checkRedaction('Reader receives no fixture costs after /inventory filters')

    step('W038', 'Row actions and return focus ' + role)
    await waitWire(p, c => c.updates?.search === 'IJ-CAT', () => p.fill('#inventory-stock-search', 'IJ-CAT'))
    await p.locator('#stock-product-' + catBid).waitFor()
    check(await p.locator('#stock-movements-' + catBid).isVisible() && !await p.locator('#stock-lots-' + catBid).count(),
      'Non-expiry row exposes movements link only (no expiry link)')
    await waitWire(p, c => c.updates?.search === 'IJ-J25', () => p.fill('#inventory-stock-search', 'IJ-J25'))
    const j25Link = p.locator('#stock-product-' + j25Bid)
    await j25Link.waitFor()
    check(await p.locator('#stock-movements-' + j25Bid).isVisible() && await p.locator('#stock-lots-' + j25Bid).isVisible(),
      'Expiry-tracked row exposes both movements and lots links')
    await clickLink(p, j25Link, '/products/' + j25Key)
    await p.goBack({ waitUntil: 'domcontentloaded' })
    await ready(p)
    check(await p.inputValue('#inventory-stock-search') === 'IJ-J25' && await j25Link.isVisible(),
      'Back restores inventory search and IJ-J25 row')
    observe(await p.evaluate(id => document.activeElement?.id === id, 'stock-product-' + j25Bid),
      'Back restores focus to #stock-product-' + j25Bid)
    if (restricted) await capture(p, 'W038-reader')
    check(economic() === before, 'W038 workflow caused zero stock or journal mutations')
    if (restricted && output.W038.status !== 'FAIL') {
      end('W038', 'PASS', 'Web only. Covers bilingual search, warehouse/stock filters, empty, reset, busy, row actions, return focus, permissions and cost redaction.')
    }
  })

  // Extended W039 acceptance checks: product/warehouse/type/date filters, empty, reset, busy, directions, source redaction, return focus.
  for (const role of ['owner', 'reader']) await withContext('W039 movements workspace ' + role, 'W039', async (p, finishSetup) => {
    const restricted = role === 'reader'
    const actor = restricted ? session.user.reader : session.user
    const payloads = []
    await login(p, actor.email, actor.password)
    finishSetup()
    if (restricted) p.on('response', r => {
      if (r.request().resourceType() === 'document' || wireUpdate.test(new URL(r.url()).pathname))
        payloads.push(r.text().then(s => !allCosts.test(s), () => false))
    })
    const before = economic()
    const [j25Pid, j25Key] = sql(`SELECT id,public_id FROM products WHERE company_id=${co} AND sku='IJ-J25'`).split('\t')
    const [wh2Id] = sql(`SELECT id FROM warehouses WHERE company_id=${co} AND code='WH-QA2'`).split('\t')
    check(/^\d+$/.test(j25Pid) && ulid.test(j25Key) && /^\d+$/.test(wh2Id), 'Extended W039 product and warehouse fixtures present')
    const main = p.locator('main#app-main')
    const items = main.locator('ul li').filter({ has: p.locator('[id^="movement-product-"]') })
    const checkRedaction = async label => {
      if (!restricted) return
      const html = await p.content()
      check(!allCosts.test(html) && (await Promise.all(payloads)).every(Boolean), label)
    }

    step('W039', 'Directions and source links ' + role)
    await go(p, '/inventory/movements?product=' + j25Pid, 200, '/inventory/movements')
    await ready(p)
    await checkRedaction('Reader receives no fixture costs on /inventory/movements')
    check(await items.count() === 4, 'Product filter shows 3 receipts and 1 sale for IJ-J25')
    const inboundItems = items.filter({ hasText: L.movementIn }).filter({ has: p.locator('bdi.text-success').filter({ hasText: /^\+5$/ }) })
    const outboundItems = items.filter({ hasText: L.movementOut }).filter({ has: p.locator('bdi').filter({ hasText: /^-2$/ }) })
    check(await inboundItems.count() === 3 && await outboundItems.count() === 1, 'Both inbound (+) and outbound (-) directions clearly shown')
    const sourceLinks = main.locator('a[id^="movement-source-"]')
    if (restricted) {
      check(await sourceLinks.count() === 0, 'Reader without sales/purchasing view sees no document source links')
    } else {
      check(await sourceLinks.count() === 4, 'Owner sees source links for IJ-J25 purchase receipts and sales invoice')
      const hrefs = await sourceLinks.evaluateAll(els => els.map(e => new URL(e.href).pathname))
      check(hrefs.some(h => /^\/purchases\/[0-9A-Z]{26}$/.test(h)) && hrefs.some(h => /^\/invoices\/[0-9A-Z]{26}$/.test(h)),
        'Source links resolve to canonical purchase and invoice detail routes')
    }

    step('W039', 'Type, warehouse and date filters with busy check ' + role)
    await openFiltersIfCollapsed(p, '#stock-movement-product-filter')
    const resetBtn = p.locator('section:has(#stock-movement-product-filter) button[wire\\:click="resetFilters"]')
    await withDelayedWire(
      p,
      c => c.updates?.typeFilter === 'purchase',
      () => p.selectOption('#stock-movements-type', 'purchase'),
      async () => {
        observe(await resetBtn.isDisabled(), 'Reset control disabled while movement type filter is pending')
        observe(await main.locator('[role="status"]:visible').count() > 0, 'Visible status indicator while movement type filter is pending')
      }
    )
    check(await items.count() === 3 && await outboundItems.count() === 0, 'Purchase type filter isolates inbound receipts')
    await waitWire(p, c => c.updates?.typeFilter === 'sale', () => p.selectOption('#stock-movements-type', 'sale'))
    check(await items.count() === 1 && await outboundItems.count() === 1, 'Sale type filter isolates outbound issue')
    if (!restricted) await capture(p, 'W039-filters-owner')
    await waitWire(p, c => c.updates?.warehouseFilter === wh2Id, () => p.selectOption('#stock-movements-warehouse', wh2Id))
    check(await items.count() === 0 && (await main.locator('ul > li').innerText()).trim() === L.emptyMovements,
      'Warehouse mismatch shows localized empty movements state')
    if (!restricted) await capture(p, 'W039-empty-owner')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    check(await p.inputValue('#stock-movements-type') === '' && await p.inputValue('#stock-movements-warehouse') === '' &&
      await p.inputValue('#stock-movements-from-date') === '' && await p.inputValue('#stock-movements-to-date') === '' &&
      await items.count() >= 4, 'Reset clears all movement filters and restores rows')
    await openFiltersIfCollapsed(p, '#stock-movement-product-filter')
    await waitWire(p, c => c.updates?.fromDate === '2099-01-01', () => p.fill('#stock-movements-from-date', '2099-01-01'))
    check(await items.count() === 0 && (await main.locator('ul > li').innerText()).trim() === L.emptyMovements,
      'Future from-date shows localized empty movements state')
    await waitWire(p, c=>c.updates?.toDate === '2098-01-01', () => p.fill('#stock-movements-to-date','2098-01-01'))
    const dateError=main.locator('#movement-date-error[role=alert]')
    const endInput=main.locator('#stock-movements-to-date')
    check(await dateError.innerText() === (ar ? 'تحقّق من التواريخ. يجب ألا يسبق تاريخ النهاية تاريخ البداية.' : 'Check the dates. The end date must be on or after the start date.') &&
     await endInput.getAttribute('aria-invalid') === 'true' && await endInput.getAttribute('aria-describedby')==='movement-date-error' &&
     !(await main.innerText()).includes(L.emptyMovements) && await items.count()===0,'Reversed dates explain error at end date instead of no movements')
    if(!restricted)await capture(p,'W039-reversed-dates')
    await waitWire(p,c=>c.updates?.fromDate==='2098-01-01',()=>p.fill('#stock-movements-from-date','2098-01-01'))
    check(await dateError.count()===0 && await endInput.getAttribute('aria-invalid')!=='true' && (await main.innerText()).includes(L.emptyMovements),'Same-day correction restores the valid empty indication')

    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    await checkRedaction('Reader receives no fixture costs after /inventory/movements filters')

    step('W039', 'Product combobox busy search ' + role)
    const combo = p.locator('#stock-movement-product-filter')
    await withDelayedWire(
      p,
      c => c.calls?.some(x => x.method === 'searchSelector' && x.params[0] === 'product'),
      () => combo.fill('IJ-J25'),
      async () => {
        observe(await combo.getAttribute('aria-busy') === 'true', 'Product combobox exposes aria-busy during live search')
      }
    )

    await combo.press('ArrowDown')
    await p.waitForFunction(()=>{const a=document.querySelector('#stock-movement-product-filter');return !!document.getElementById(a.getAttribute('aria-activedescendant'))})
    await waitWire(p,c=>String(c.updates?.productFilter)===j25Pid,()=>combo.press('Enter'))
    check(await items.count()>0 && new URL(p.url()).searchParams.get('product')===j25Pid,'Keyboard choice filters movement history to the selected product')
    await waitWire(p, c => c.calls?.some(x=>x.method==='resetFilters'), () => resetBtn.click())
    check(!new URL(p.url()).searchParams.has('product') && (await combo.inputValue())==='','Reset removes product selection and restores search')
    step('W039', 'Return focus after row link navigation ' + role)
    await go(p, '/inventory/movements?product=' + j25Pid, 200, '/inventory/movements')
    await ready(p)
    const prodLink = main.locator('a[id^="movement-product-"]').first()
    const prodLinkId = await prodLink.getAttribute('id')
    await clickLink(p, prodLink, '/products/' + j25Key)
    await p.goBack({ waitUntil: 'domcontentloaded' })
    await ready(p)
    observe(await p.evaluate(id => document.activeElement?.id === id, prodLinkId),
      'Back restores focus to movement product link')
    if (!restricted) {
      const srcLink = main.locator('a[id^="movement-source-"]').first()
      const srcLinkId = await srcLink.getAttribute('id')
      const srcDest = new URL(await srcLink.evaluate(el => el.href)).pathname
      await clickLink(p, srcLink, srcDest)
      await p.goBack({ waitUntil: 'domcontentloaded' })
      await ready(p)
      observe(await p.evaluate(id => document.activeElement?.id === id, srcLinkId),
        'Back restores focus to movement source link')
    } else {
      await capture(p, 'W039-reader')
    }
    check(economic() === before, 'W039 workflow caused zero stock or journal mutations')
    if (restricted && output.W039.status !== 'FAIL') {
      end('W039', 'PASS', 'Web only. Covers directions, product combobox, type/warehouse/date filters, empty, reset, busy, source redaction, return focus and cost restrictions.')
    }
  })

  // Extended W044 acceptance checks: timeframe/custom/search filters, empty, reset, busy, enabled controls, validation error, return focus, redaction.
  for (const role of ['owner', 'reader']) await withContext('W044 expiry workspace ' + role, 'W044', async (p, finishSetup) => {
    const restricted = role === 'reader'
    const actor = restricted ? session.user.reader : session.user
    const payloads = []
    await login(p, actor.email, actor.password)
    finishSetup()
    if (restricted) p.on('response', r => {
      if (r.request().resourceType() === 'document' || wireUpdate.test(new URL(r.url()).pathname))
        payloads.push(r.text().then(s => !allCosts.test(s), () => false))
    })
    const before = economic()
    const [expLbId] = sql(`SELECT b.id FROM inventory_lot_balances b JOIN inventory_lots l ON l.id=b.lot_id AND l.company_id=b.company_id WHERE b.company_id=${co} AND l.lot_number='IJ-EXPIRED'`).split('\t')
    const [earlyLbId, j25Key] = sql(`SELECT b.id,p.public_id FROM inventory_lot_balances b JOIN inventory_lots l ON l.id=b.lot_id AND l.company_id=b.company_id JOIN products p ON p.id=b.product_id AND p.company_id=b.company_id WHERE b.company_id=${co} AND l.lot_number='IJ-EARLY'`).split('\t')
    check(/^\d+$/.test(expLbId) && /^\d+$/.test(earlyLbId) && ulid.test(j25Key), 'Extended W044 expired and early lot fixtures present')
    const main = p.locator('main#app-main')
    const rows = main.locator('table tbody tr')
    const checkRedaction = async label => {
      if (!restricted) return
      const html = await p.content()
      check(!allCosts.test(html) && (await Promise.all(payloads)).every(Boolean), label)
    }

    step('W044', 'Unfiltered lots, warning window and redaction ' + role)
    await go(p, '/inventory/expiry')
    await ready(p)
    await checkRedaction('Reader receives no fixture costs on /inventory/expiry')
    check((await rows.count()) >= 4 && (await rows.last().innerText()).includes('IJ-UNKNOWN'),
      'Unfiltered expiry center shows IJ-EXP and IJ-J25 lots with undated last')
    if (restricted) {
      check(!await p.locator('#expiry-warning-days').count(), 'Reader cannot see expiry warning window form')
    } else {
      const warningBefore = sql(`SELECT COALESCE(default_expiry_warning_days,30) FROM company_inventory_settings WHERE company_id=${co}`) || '30'
      const warningSummary = main.locator('details:has(#expiry-warning-days) summary')
      await warningSummary.click()
      check(await p.locator('#expiry-warning-days').isVisible() && await p.locator('#expiry-warning-days').isEnabled(),
        'Owner sees enabled expiry warning window input')
      allowWarningValidation = true
      try {
        await p.fill('#expiry-warning-days', '0')
        await waitWire(
          p,
          c => c.calls?.some(x => x.method === 'saveWarningDays'),
          () => main.locator('form:has(#expiry-warning-days) button[type="submit"]').click()
        )
      } finally {
        allowWarningValidation = false
      }
      await p.locator('#expiry-warning-error').waitFor()
      const warningAfter = sql(`SELECT COALESCE(default_expiry_warning_days,30) FROM company_inventory_settings WHERE company_id=${co}`) || '30'
      check(await p.getAttribute('#expiry-warning-days', 'aria-invalid') === 'true' && warningAfter === warningBefore,
        'Invalid warning window 0 returns validation error without changing stored setting')
    }

    step('W044', 'Expired filter and disposal button gating ' + role)
    await openFiltersIfCollapsed(p, '#expiry-search')
    const resetBtn = p.locator('section:has(#expiry-search) button[wire\\:click="resetFilters"]')
    await waitWire(p, c => c.updates?.timeframeFilter === 'expired', () => p.selectOption('#expiry-timeframe', 'expired'))
    check(await rows.count() === 1 && (await rows.innerText()).includes('IJ-EXPIRED'), 'Expired filter isolates IJ-EXPIRED')
    if (restricted) {
      check(!await p.locator('[id^="expiry-dispose-"]').count(), 'Reader sees no dispose button on expired lot')
      await capture(p, 'W044-expired-reader')
    } else {
      const disposeBtn = p.locator('#expiry-dispose-desktop-' + expLbId)
      check(await disposeBtn.isVisible() && await disposeBtn.isEnabled(), 'Owner sees enabled dispose button on expired lot')
      const actions=await disposeBtn.evaluate(el => [...el.parentElement.querySelectorAll('a,button')].map(item => {
        const words=[]
        const walker=document.createTreeWalker(item,NodeFilter.SHOW_TEXT)
        let node
        while (node=walker.nextNode()) {
          for (const m of node.textContent.matchAll(/\S+/gu)) {
            const r=document.createRange()
            r.setStart(node,m.index)
            r.setEnd(node,m.index+m[0].length)
            words.push(new Set([...r.getClientRects()].filter(x=>x.width>0).map(x=>Math.round(x.y))).size)
          }
        }
        const rect=item.getBoundingClientRect()
        return {words,width:rect.width,height:rect.height,visible:rect.left>=0 && rect.right<=innerWidth}
      }))
      check(actions.length===2 && actions.every(v=>v.visible && v.words.length>0 && v.words.every(n=>n===1) && v.height>=44),
        'Expired stock movement and disposal actions display every word unbroken',actions)
      await capture(p, 'W044-expired-owner')
      allowDisposalPreview = true
      try {
        await waitWire(p, c => c.calls?.some(x => x.method === 'openDisposalModal'), () => disposeBtn.click())
        const dialog = p.locator('.dialog-shell[role="dialog"][aria-modal="true"]')
        await dialog.waitFor()
        check(await dialog.evaluate(el => el.contains(document.activeElement)), 'Opening disposal preview moves focus into dialog')
        await waitWire(
          p,
          c => c.updates?.showDisposalModal === false || c.calls?.some(x => x.method === '$set' && x.params[0] === 'showDisposalModal' && x.params[1] === false),
          () => p.keyboard.press('Escape')
        )
        await dialog.waitFor({ state: 'detached' })
        await ready(p)
      } finally {
        allowDisposalPreview = false
      }
      observe(await p.evaluate(id => document.activeElement?.id === id, 'expiry-dispose-desktop-' + expLbId),
        'Closing disposal preview via Escape returns focus to dispose trigger')
      check(economic() === before, 'Cancelling disposal preview preserves all stock and journal records')
    }

    step('W044', 'Timeframe and custom date filters ' + role)
    const tbody = main.locator('table tbody')
    await waitWire(p, c => c.updates?.timeframeFilter === 'warning', () => p.selectOption('#expiry-timeframe', 'warning'))
    const warningText = await tbody.innerText()
    check(warningText.includes('IJ-EARLY') && !warningText.includes('IJ-LATE') && !warningText.includes('IJ-UNKNOWN'),
      'Warning window isolates upcoming IJ-EARLY lot')
    await waitWire(p, c => c.updates?.timeframeFilter === '7', () => p.selectOption('#expiry-timeframe', '7'))
    const weekText = await tbody.innerText()
    check(weekText.includes('IJ-EARLY') && !weekText.includes('IJ-LATE'), '7-day filter isolates IJ-EARLY')
    await waitWire(p, c => c.updates?.timeframeFilter === '60', () => p.selectOption('#expiry-timeframe', '60'))
    const sixtyText = await tbody.innerText()
    check(sixtyText.includes('IJ-EARLY') && !sixtyText.includes('IJ-LATE'), '60-day filter excludes 90-day IJ-LATE')
    await waitWire(p, c => c.updates?.timeframeFilter === '90', () => p.selectOption('#expiry-timeframe', '90'))
    const ninetyText = await tbody.innerText()
    check(ninetyText.includes('IJ-EARLY') && ninetyText.includes('IJ-LATE') && !ninetyText.includes('IJ-UNKNOWN'),
      '90-day filter includes IJ-EARLY and IJ-LATE and excludes undated lot')
    await waitWire(p, c => c.updates?.timeframeFilter === 'custom', () => p.selectOption('#expiry-timeframe', 'custom'))
    check(await p.locator('#expiry-from-date').isVisible() && await p.locator('#expiry-to-date').isVisible(), 'Custom range date inputs render')
    await waitWire(p, c => c.updates?.customFromDate === '2099-01-01', () => p.fill('#expiry-from-date', '2099-01-01'))
    check((await main.locator('table tbody td[colspan]').innerText()).trim() === L.emptyLots, 'Empty custom range shows localized empty lots message')

    step('W044', 'Delayed search busy state, empty and reset ' + role)
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    await withDelayedWire(
      p,
      c => c.updates?.search === 'NO-MATCH-QA-W044',
      () => p.fill('#expiry-search', 'NO-MATCH-QA-W044'),
      async () => {
        observe(await p.locator('.scanner-field:has(#expiry-search) [role="status"]:visible').count() > 0,
          'Visible search spinner while expiry lot search is pending')
      }
    )
    check((await main.locator('table tbody td[colspan]').innerText()).trim() === L.emptyLots, 'Localized empty lots state shown for unmatched search')
    if (!restricted) await capture(p, 'W044-empty-owner')
    await openFiltersIfCollapsed(p, '#expiry-search')
    await waitWire(p, c => c.calls?.some(x => x.method === 'resetFilters'), () => resetBtn.click())
    check(await p.inputValue('#expiry-search') === '' && await p.inputValue('#expiry-timeframe') === 'all' && (await rows.count()) >= 4,
      'Reset clears expiry search and timeframe filters')
    await checkRedaction('Reader receives no fixture costs after /inventory/expiry filters')

    step('W044', 'Return focus after expiry row links ' + role)
    const movLink = p.locator('#expiry-movements-desktop-' + earlyLbId)
    await clickLink(p, movLink, '/inventory/movements')
    await p.goBack({ waitUntil: 'domcontentloaded' })
    await ready(p)
    observe(await p.evaluate(id => document.activeElement?.id === id, 'expiry-movements-desktop-' + earlyLbId),
      'Back restores focus to #expiry-movements-desktop-' + earlyLbId)
    const prodLink = p.locator('#expiry-product-desktop-' + earlyLbId)
    await clickLink(p, prodLink, '/products/' + j25Key)
    await p.goBack({ waitUntil: 'domcontentloaded' })
    await ready(p)
    observe(await p.evaluate(id => document.activeElement?.id === id, 'expiry-product-desktop-' + earlyLbId),
      'Back restores focus to #expiry-product-desktop-' + earlyLbId)
    check(economic() === before, 'W044 workflow caused zero stock or journal mutations')
    if (restricted && output.W044.status !== 'FAIL') {
      end('W044', 'PASS', 'Web only. Covers warning validation error, disposal preview cancel, timeframe/custom/search filters, empty, reset, busy, return focus, permissions and cost redaction.')
    }
  })

  // Permission denials across all four routes (noaccess user + extra reader write-route denials).
  await withContext('Inventory denial noaccess', 'W030 W038 W039 W044', async (p, finishSetup) => {
    await login(p, session.user.noaccess.email, session.user.noaccess.password)
    finishSetup()
    const forbidden = ['IJ-J25', 'IJ-CAT', 'IJ-EXPIRED', 'IJ-EARLY', 'WH-QA2']
    for (const [id, route] of [['W030', '/products'], ['W038', '/inventory'], ['W039', '/inventory/movements'], ['W044', '/inventory/expiry']]) {
      step(id, 'No-access user denied ' + route)
      await checkDenied(p, route, forbidden)
    }
    step('W033', 'No-access user denied tracked product detail')
    const key = sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='IJ-J25'`)
    check(ulid.test(key), 'Known tracked product for permission check')
    await checkDenied(p, '/products/' + key, forbidden)
  })
  await withContext('Inventory reader write denials', 'W030 W038 W039 W044', async (p, finishSetup) => {
    await login(p, session.user.reader.email, session.user.reader.password)
    finishSetup()
    const [j25Key] = sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='IJ-J25'`).split('\t')
    const forbidden = ['IJ-J25', 'IJ-CAT']
    step('W030 W032', 'Stock reader denied product edit')
    check(ulid.test(j25Key), 'Known tracked product for edit denial')
    await checkDenied(p, '/products/' + j25Key + '/edit', forbidden)
    check(!await p.locator('#product-sku, form[data-entry-start=name]').count(), 'Denied response contains no product editor')
    step('W038', 'Stock reader denied stock adjustment and transfer creation')
    await checkDenied(p, '/inventory/adjustments/create', forbidden)
    await checkDenied(p, '/inventory/transfers/create', forbidden)
    step('W031', 'Stock reader denied product creation with localized feedback')
    await checkDenied(p, '/products/create', forbidden)
  })
  // Run last, with a dedicated SKU namespace. Never edit the duplicate fixture or J24.
  await withContext('Product correction and persistence', 'W031 W032', async (p, finishSetup, permit) => {
    await login(p)
    finishSetup()
    const code = 'QA-W031-' + lang.toUpperCase()
    const revised = 'QA-W032-' + lang.toUpperCase()
    const duplicate = 'IJ-J25'
    const unit = sql(`SELECT id FROM units WHERE company_id=${co} AND code='packij' AND active=1`)
    const lookup = sku => sql(`SELECT public_id FROM products WHERE company_id=${co} AND sku='${sku}'`)
    check(/^\d+$/.test(unit) && ulid.test(lookup(duplicate)) && !lookup(code) && !lookup(revised),
      'Active unit, duplicate fixture and two unused locale-specific codes')
    const catalog = (exclude = '') => sql(`SELECT id,public_id,sku,name_ar,name_en,base_unit_id,default_sale_price_base,updated_at
      FROM products WHERE company_id=${co} AND public_id<>'${exclude}' ORDER BY id`)
    const baseline = catalog(), counts = economic()
    const submit = p.locator('form[data-entry-start=name] button[type=submit]')
    const input = k => p.locator('#product-' + k.replaceAll('_', '-'))
    const verify = async values => {
      for (const [k, value] of Object.entries(values)) {
        const actual = await input(k).inputValue()
        check(actual === value || (k === 'suggested_sale_price' && actual.startsWith(value) &&
          /^0+$/.test(actual.slice(value.length))), 'Expected editor value for ' + k)
      }
    }
    let key
    for (const edit of [false, true]) {
      const id = edit ? 'W032' : 'W031'
      const route = edit ? '/products/' + key + '/edit' : '/products/create'
      const next = edit ? revised : code
      const changes = {name_ar: 'اختبار حفظ ' + next, name_en: 'Save test ' + next,
        suggested_sale_price: edit ? '53.29' : '31.17', sku: duplicate}
      const before = catalog()
      step(id, 'Submit duplicate and retain changes')
      await go(p, route)
      await ready(p)
      await localized(p)
      if (!edit) await input('base_unit_id').selectOption(unit)
      for (const [k, value] of Object.entries(changes)) await input(k).fill(value)
      const save = async expected => {
        permit(route, expected)
        await waitWire(p, c => c.calls.some(call => call.method === 'save'), () => submit.click())
      }
      await save(edit ? changes : {...changes, base_unit_id: unit})
      const error = p.locator('#product-sku-error[role=alert]')
      await error.waitFor()
      await p.locator('#product-sku:focus[aria-invalid=true][aria-describedby="product-sku-error"]').waitFor()
      check((await error.innerText()).trim() === (ar ? 'هذا الرمز مستخدم. أدخل رمزًا آخر.' : 'This SKU is in use. Enter another code.') &&
        before === catalog() && counts === economic(), 'Localized duplicate error with unchanged catalog fields and economic counts')
      await verify({...changes, base_unit_id: unit})
      await capture(p, id + '-duplicate-retained')
      step(id, 'Correct only SKU and reload saved record')
      await input('sku').fill(next)
      await save({sku: next})
      await p.locator('[data-entry-form] [role=status]').getByText(
        ar ? 'تم حفظ الصنف بنجاح.' : 'Product saved successfully.', {exact:true}).waitFor()
      check(!await error.count(), 'SKU error cleared after save')
      if (!edit) key = lookup(next)
      check(ulid.test(key) && lookup(next) === key && (!edit || !lookup(code)), 'Unique SKU resolves to the same saved identity')
      const path = '/products/' + key + '/edit'
      await go(p, path)
      const res = await p.reload()
      check(res.status() === 200 && here(p) === path, 'Saved editor reloads by public ID')
      await ready(p)
      await localized(p)
      await verify({...changes, sku: next, base_unit_id: unit})
      check(catalog(key) === baseline && economic() === counts && sql(`SELECT COUNT(*) FROM products p
        JOIN product_units u ON u.product_id=p.id AND u.company_id=p.company_id
        WHERE p.company_id=${co} AND p.public_id='${key}' AND p.sku='${next}' AND p.base_unit_id=${unit}
        AND p.name_ar='${changes.name_ar}' AND p.name_en='${changes.name_en}' AND p.default_sale_price_base=${changes.suggested_sale_price}
        AND p.track_stock=1 AND u.unit_id=${unit} AND u.is_base=1 AND u.conversion_to_base=1
        AND NOT EXISTS (SELECT 1 FROM stock_movements WHERE product_id=p.id)
        AND NOT EXISTS (SELECT 1 FROM inventory_balances WHERE product_id=p.id)`) === '1',
      'Exact persisted product and base conversion, unchanged other catalog fields and economic counts, no opening stock')
      await capture(p, id + '-saved-reloaded')
      end(id)
    }
  })
}
async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'inventory-final')
  const outDir = 'inventory-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J24 and J25 inventory, product editors and product detail',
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
    results.executedWithoutErrors = !results.totals.failures && !results.totals.unrun &&
      Object.values(results.locales).every(l => l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    const line = Array.from((err.stack||'').matchAll(/inventory\.cjs:(\d+):/g),x=>Number(x[1])).filter(x=>x>1)[0]||null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })

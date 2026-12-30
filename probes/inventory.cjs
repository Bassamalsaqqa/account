'use strict'
// J24 and J25. Hosted disposable ReleaseUi session only.
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J24','W030','W031','W033','J25','W038','W039','W044']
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
    try {
      session.verifyServer()
      ctx = await browser.newContext(makeContextOptions())
      let setup = true
      await ctx.route('**/*', async route => {
        const req = route.request()
        try {
          session.verifyServer()
          const u = new URL(req.url())
          must(local(u))
          if (req.method() === 'GET') {
            if (req.isNavigationRequest()) must(/^\/(login|dashboard|products(?:\/(?:create|[0-9A-Z]{26}))?|inventory(?:\/(?:expiry|movements))?)$/.test(u.pathname))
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
            must(armed && saves < 2 && !blocked && memo.path === 'products/create' && memo.name.endsWith('product-form'))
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
            must(calls.every(c => ['$commit','$refresh'].includes(c.method) ||
              (c.method === 'setTab' && ['lots','warehouses','movements'].includes(c.params[0]))))
            must(Object.keys(updates).every(k=>['search','timeframeFilter','selectedWarehouseId'].includes(k)))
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
      await fn(p, () => { setup = false })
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
      must(!pageLeakScan.test(text) && !/UI Release Tester|Synthetic Reader/.test(text))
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
    await submit.click()
    await p.locator('#product-sku-error').waitFor()
    await retained()
    check(saves===2 && persisted() && await p.getAttribute('#product-sku','aria-invalid')==='true','Duplicate SKU validation preserves the same single product and stock')
    await capture(p,'J24-repeat')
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
    end('W030 W031 W033','PARTIAL','Product recovery scope only.')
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
    scope: 'Web only — J24 and J25 inventory',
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

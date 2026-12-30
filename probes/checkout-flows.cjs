'use strict'

// Copy beside decision.cjs and run with node checkout-flows.cjs checkout-flows-final.
// Optional existing fixtures: CHECKOUT_FRACTION_SKU (fractional default sale unit)
// and CHECKOUT_BARCODE (registered leading-zero barcode on ST-301's piece unit).
// J06 saves one disposable, unpaid draft and reuses it. No confirm or catalog writes.
const fs = require('node:fs')
const path = require('node:path')
const origin = 'http://127.0.0.1:8088'
const updatePath = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const safeCalls = new Set(['$set', '$commit', '$refresh', 'searchSelector', 'quickAddProduct',
  'scanCameraBarcode', 'changeUnit', 'recalculate', 'batchStepQuantity',
  'openQuickCustomerModal', 'closeQuickCustomerModal'])
const draftPath = /^\/invoices\/[a-zA-Z0-9-]{12,}$/
const editorPath = /^\/invoices\/(create|[a-zA-Z0-9-]{12,}\/edit)$/
const code = 'ST-301'
const product = '#invoice-product-search'
const party = '#invoice-customer-id'
const amount = '#settlement-amount'
const summary = '#settlement-prospective-summary'
const excess = '[data-cash-excess]'
const nameOf = id => '[data-combobox-overlay="' + id.slice(1) + '"]'
const norm = text => text.trim().replace(/\s+/g, ' ')
const frames = p => p.evaluate(() => new Promise(done =>
  requestAnimationFrame(() => requestAnimationFrame(() => requestAnimationFrame(() => done())))))
const isWire = request => request.method() === 'POST' && updatePath.test(new URL(request.url()).pathname)
const components = request => request.postDataJSON().components
const calls = request => components(request).flatMap(component => component.calls)
const focused = loc => loc.evaluate(e => document.activeElement === e)
const center = loc => loc.evaluate(e => e.scrollIntoView({block: 'center', behavior: 'instant'}))
const seen = async loc => norm(await loc.innerText())
const onlyNumber = value => /^\d+(?:\.\d+)?$/.test(value) ? value : null
function fixed(n, scale) {
  const digits = String(n).padStart(scale + 1, '0')
  return digits.slice(0, -scale) + '.' + digits.slice(-scale)
}

async function main() {
  process.umask(0o077)
  const out = process.argv[2]
  const log = fs.readFileSync('serve.log', 'utf8')
  const endpoint = log.match(/^URL: (.+)$/m)?.[1]
  if (endpoint !== origin || !/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/.test(out || '')) throw Error()
  const state = fs.realpathSync(log.match(/^STATE_DIR: (.+)$/m)[1])
  if (!state.startsWith(fs.realpathSync(__dirname) + path.sep) ||
      !/^release_ui_[a-f0-9]+$/.test(path.basename(state))) throw Error()
  const account = path.join(state, 'credentials.json')
  if (fs.realpathSync(account) !== account) throw Error()
  const credentials = JSON.parse(fs.readFileSync(account, 'utf8'))
  const fixture = require('./fixture.json')
  const item = fixture.products.find(x => x.code === code)
  const barcode = process.env.CHECKOUT_BARCODE || '0000000301'
  if (fixture.kind !== 'synthetic presentation fixtures only' ||
      item?.sale !== '25.00' || fixture.currency !== 'ILS' || !/^0\d{2,127}$/.test(barcode)) throw Error()
  const audit = require('./checks/audit.cjs')
  fs.mkdirSync(out, {mode: 0o700})
  const record = entry => {
    const line = JSON.stringify(entry)
    fs.appendFileSync(path.join(out, 'results.jsonl'), line + '\n')
    console.log(line)
  }
  const browser = await require('./browser.cjs')()
  let draftEdit, draftAttempted = false
  try {
    for (const lang of ['ar', 'en']) {
      const ar = lang === 'ar'
      const choose = (arabic, english) => ar ? arabic : english
      const ctx = await browser.newContext({
        viewport: {width: 1363, height: 936}, hasTouch: true, deviceScaleFactor: 1,
        locale: choose('ar-PS', 'en-GB'), timezoneId: 'Asia/Hebron', colorScheme: 'light',
        reducedMotion: 'reduce', serviceWorkers: 'block'
      })
      const p = await ctx.newPage()
      p.setDefaultTimeout(15000)
      const $ = selector => p.locator(selector)
      const rows = $('[data-document-row]')
      const line = rows.first()
      const quantity = line.locator('.line-quantity input')
      const unit = line.locator('.line-unit select')
      const price = line.locator('.line-price input')
      const steps = line.locator('[data-touch-stepper] button')
      const total = $('.document-total [data-document-total]')
      let journey = 'setup', stage = 'login', allowDraft = false, faults = 0
      const checks = []
      const note = (status, check, evidence = {}) => {
        const result = {journey, lang, stage, status, check, ...evidence}
        if (status === 'FAIL') process.exitCode = 1
        checks.push(result)
        record(result)
      }
      const check = (name, condition, detail) => note(condition ? 'PASS' : 'FAIL', name, detail)
      const gap = name => note('MISSING', name)
      const here = () => {
        const url = new URL(p.url())
        if (url.origin !== origin) throw Error()
        return url.pathname
      }
      // Fail closed on other origins, unexpected mutations and ALL posting methods.
      // Never write network payloads, snapshots, URLs, user identifiers or raw exceptions.
      await ctx.route('**/*', async route => {
        const request = route.request()
        const u = new URL(request.url())
        let ok = false
        try {
          if (u.origin === origin && !u.username && !u.password) {
            if (['GET', 'HEAD'].includes(request.method())) ok = true
            else if (request.method() === 'POST' && ['/login', '/locale'].includes(u.pathname)) ok = journey === 'setup'
            else if (isWire(request)) {
              const actions = calls(request)
              const saves = actions.filter(c => c.method === 'saveDraft').length
              ok = actions.every(c => safeCalls.has(c.method) || c.method === 'saveDraft') &&
                (!saves || (saves === 1 && allowDraft && !draftAttempted && journey === 'J06' && here() === '/invoices/create'))
              if (ok && saves) draftAttempted = true
            }
          }
        } catch { ok = false }
        if (ok) return route.continue()
        faults++
        return route.abort('blockedbyclient')
      })
      await ctx.routeWebSocket('**/*', socket => socket.close())
      p.on('pageerror', () => { faults++ })
      p.on('dialog', dialog => dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss())

      async function readable(select, label) {
        const result = await select.evaluate(async e => {
          await document.fonts.ready
          const css = getComputedStyle(e)
          const c = document.createElement('canvas').getContext('2d')
          c.font = css.fontWeight + ' ' + css.fontSize + ' ' + css.fontFamily
          const textWidth = Math.ceil(c.measureText(e.selectedOptions[0].label.trim()).width)
          const available = Math.floor(e.clientWidth - parseFloat(css.paddingInlineStart) - parseFloat(css.paddingInlineEnd) - 20)
          return {textWidth,available,paddingEnd:parseFloat(css.paddingInlineEnd),width:e.clientWidth, inset:css.appearance !== 'none' || (parseFloat(css.paddingInlineEnd)>=24 && css.backgroundImage.includes('svg'))}
        })
        check(label, result.inset && result.available >= result.textWidth, result)
      }
      async function snap(name, target) {
        if (!editorPath.test(here()) || !await $(product).isVisible()) throw Error()
        if (target) await center(target)
        await p.evaluate(() => document.fonts.ready.then(() => true))
        await frames(p)
        const {width, height} = p.viewportSize()
        const key = [journey + '-' + name, lang, width + 'x' + height].join('__')
        const file = path.join(out, key)
        const result = await p.evaluate(audit)
        if (await $('#email, #password, iframe, #account-options:visible').count()) throw Error()
        await p.screenshot({path: file + '.png', animations: 'disabled', caret: 'hide'})
        fs.writeFileSync(file + '.json', JSON.stringify(result))
        const fieldIssues = result.fields.filter(f => f.problems.length).length
        check('render and field audit', result.lang === lang && result.dir === choose('rtl', 'ltr') &&
          result.overflow === 0 && fieldIssues === 0, {key, overflow: result.overflow, fieldIssues})
      }

      async function run(id, label, test) {
        journey = id
        stage = label
        const before = faults
        try { await test() }
        catch (err) {
          note('FAIL', err.name === 'TimeoutError' ? 'timed out waiting for editor' : 'editor step failed')
        } finally {
          allowDraft = false
          if (faults > before) note('FAIL', 'blocked requests or page errors', {count: faults - before})
        }
      }

      async function sync(method, action, property) {
        const [response] = await Promise.all([
          p.waitForResponse(r => {
            const req = r.request()
            if (!isWire(req)) return false
            return property ? components(req).some(c => Object.hasOwn(c.updates, property))
              : calls(req).some(c => c.method === method)
          }),
          action()
        ])
        if (response.status() !== 200 || await response.finished()) throw Error()
        await frames(p)
        await p.waitForFunction(() => !document.querySelector('[data-row-mutation-busy=true]'))
        return response.request()
      }

      async function editor(width = 1363, where = '/invoices/create') {
        if (!editorPath.test(where)) throw Error()
        await p.setViewportSize({width, height: width === 1363 ? 936 : 844})
        const response = await p.goto(origin + where)
        if (response.status() !== 200 || here() !== where) throw Error()
        await $(product + '[aria-expanded]').waitFor()
        await p.waitForFunction(() => window.Livewire && window.Alpine && window.enqueueDocumentOperation != null)
        check('editor language and direction', await $('html').getAttribute('lang') === lang &&
          await $('html').getAttribute('dir') === choose('rtl', 'ltr'))
      }

      async function search(id, term) {
        await $(id).fill(term)
        await $(nameOf(id)).waitFor()
        await $(id + '[aria-expanded=true]:not([aria-busy=true])').waitFor()
        return $(nameOf(id) + ' [role=option]:visible')
      }

      async function add(term = code, sku = code, key = false) {
        stage = key ? 'search by SKU and press Enter' : term === item.ar ? 'add by Arabic name' : 'add product'
        const option = (await search(product, term)).filter({hasText: sku})
        await option.waitFor()
        if (key || term === item.ar) {
          check('one matching product', await option.count() === 1 && (await seen(option)).includes(item[lang]))
          await snap(key ? 'sku' : 'arabic-query')
        }
        await sync('quickAddProduct', async () => {
          if (!key) return option.click()
          await p.keyboard.press('Home')
          await $(nameOf(product) + ' [role=option][data-active=true]').filter({hasText: sku}).waitFor()
          await p.keyboard.press('Enter')
        })
        await $(product + '[aria-expanded=false]:not([aria-busy=true])').waitFor()
        await line.waitFor()
        if (key || term === item.ar) check('focus ready for next item', await focused($(product)) && await $(product).inputValue() === '')
      }

      async function selectParty(term = 'الندى') {
        stage = 'select customer'
        const options = await search(party, term)
        const label = term === 'CUST-BASE' ? choose('شركة التجارة الحديثة', 'Modern Trade Customer') : fixture.customers[0][ar ? 0 : 1]
        const option = options.filter({hasText: label})
        await option.waitFor()
        await sync(null, () => option.click(), 'customer_id')
        await $(party + '[aria-expanded=false]:not([aria-busy=true])').waitFor()
        check('localized selected customer', await $(party).inputValue() === label + ' (ILS)' &&
          Boolean(await $('input[name=customer_id]').inputValue()))
      }

      async function edit(field, value) {
        if (await field.inputValue() === value) return
        await sync('recalculate', async () => {
          await field.fill(value)
          await field.press('Tab')
        })
      }
      const identity = () => rows.evaluateAll(list => list.map(row => ({
        key: row.dataset.documentRow, product: row.querySelector('.line-product summary').innerText,
        unit: row.querySelector('.line-unit select')?.value, qty: row.querySelector('.line-quantity input').value,
        price: row.querySelector('.line-price input').value, total: row.querySelector('.line-total bdi').innerText
      })))
      async function stock() {
        const details = line.locator('.line-product details').first()
        const value = details.locator('[data-line-stock] > span.font-bold.tabular-nums[dir=ltr]')
        const initiallyVisible = await value.isVisible()
        if (await details.getAttribute('open') === null) await details.locator('summary').click()
        await value.waitFor()
        const available = onlyNumber(await seen(value))
        check('stock shown in product disclosure', available !== null && BigInt(available.split('.')[0]) > 0n &&
          (await seen(details)).includes(choose('المتاح', 'Available')), {available, initiallyVisible})
        return {available, initiallyVisible}
      }

      async function verifyLine(qty, money, extended, expectedUnit) {
        const values = await identity()
        const displayed = extended.replace(/\B(?=(\d{3})+\.)/g, ',')
        const exact = values.length === 1 && values[0].unit === expectedUnit && values[0].qty === qty &&
          values[0].price === money && norm(values[0].total) === displayed &&
          await seen(total) === displayed + ' ILS'
        check('unit, exact quantity, price and totals', exact, {
          qty: onlyNumber(values[0]?.qty), price: onlyNumber(values[0]?.price),
          extended: onlyNumber(values[0]?.total.trim().replaceAll(',', '')), expected: [qty, money, extended]
        })
      }
      const step = async up => {
        await sync('batchStepQuantity', () => steps.nth(up ? 1 : 0).tap())
        await p.waitForFunction(() => {
          const e = document.querySelector('.line-quantity input')
          return e && !e.readOnly && !e.disabled
        })
        check('stepper synchronized without recovery', !await $('[data-stepper-recovery-card]').count())
      }

      try {
        async function login(user) {
          await p.goto(origin + '/login')
          if (here() !== '/login') throw Error()
          await $('#email').fill(user.email)
          await $('#password').fill(credentials.password)
          await $('form:has(#email) button[type=submit]').click()
          await p.waitForURL(u => u.origin === origin && u.pathname !== '/login')
          await p.goto(origin + '/dashboard')
          if (await $('html').getAttribute('lang') !== lang) {
            await $('form.app-locale-switch:has(input[value=' + lang + ']) button').first().evaluate(e => e.click())
            await $('html[lang=' + lang + ']').waitFor()
          }
        }
        await login(credentials)
        if (faults) note('FAIL', 'setup network or page errors', {count: faults})

        await run('J05', 'duplicate product search', async () => {
          await editor()
          await add(code, code, true)
          const first = await identity()
          check('first add', first.length === 1 && first[0].qty === '1' && first[0].product.includes(code))
          await add(item.ar)
          const after = await identity()
          check('duplicate increments same line', after.length === 1 && after[0].qty === '2' &&
            after[0].key === first[0].key && after[0].unit === first[0].unit && after[0].price === first[0].price &&
            after[0].product.includes(code), {lines: after.length, quantities: after.map(x => onlyNumber(x.qty))})
          await snap('duplicate', line)
          stage = 'stock visibility after duplicate'
          const {initiallyVisible} = await stock()
          check('stock remains visible without opening details', initiallyVisible)
          await snap('stock', line)
        })

        await run('J05', 'scan and retry', async () => {
          await editor(390)
          await $('button[aria-controls=invoice-scan]').click()
          const scan = $('#invoice-barcodeSearch')
          async function submit(value) {
            await scan.fill(value)
            const req = await sync('scanCameraBarcode', () => scan.press('Enter'))
            check('scanner transmits exact text', calls(req).some(c => c.method === 'scanCameraBarcode' && c.params[0] === value))
          }
          await submit(barcode)
          if (process.env.CHECKOUT_BARCODE) {
            check('registered leading-zero barcode selects matching piece', (await identity())[0]?.product.includes(code) &&
              await seen(unit.locator('option:checked')) === choose('قطعة', 'Piece'))
          } else {
            await $('#invoice-scan [role=alert]:visible').first().waitFor()
            check('unknown barcode recovered with leading zeros', await scan.inputValue() === barcode && await rows.count() === 0)
            gap('no registered leading-zero barcode in ReleaseUiFixtures')
            await snap('leading-zero-retry', scan)
            await submit(code)
          }
          const before = await identity()
          await submit(code)
          const after = await identity()
          check('scan twice increments one matching row and keeps focus', before.length === 1 && before[0].qty === '1' &&
            after.length === 1 && after[0].key === before[0].key && after[0].qty === '2' &&
            after[0].product.includes(code) && await scan.inputValue() === '' && await focused(scan))
          await snap('scanner', scan)
        })

        await run('J06', 'existing draft', async () => {
          if (!draftEdit) {
            await editor()
            await selectParty('CUST-BASE')
            await add()
            await edit(price, item.sale)
            stage = 'save unpaid draft once'
            if (draftAttempted || !await $('#settlement-mode-unpaid').isChecked() || await seen(total) !== '25.00 ILS') throw Error()
            allowDraft = true
            await $('[data-mobile-actions] button[data-row-mutation-action]:not([data-mobile-confirm])').click()
            await p.waitForURL(u => u.origin === origin && draftPath.test(u.pathname))
            allowDraft = false
            draftEdit = here() + '/edit'
            note('INFO', 'one disposable draft retained for both locales')
          }
          await editor(390, draftEdit)
          const original = await identity()
          check('reopened draft has the saved line', original.length === 1 && original[0].product.includes(code) &&
            original[0].qty === '1' && original[0].price === '25.00')
          check('draft presents the current warehouse and unclipped price', await p.evaluate(() => {
            const wh = document.getElementById('invoice-warehouse-id')
            const field = document.querySelector('.line-price input')
            return !!wh.value && wh.selectedOptions[0].textContent.trim() === document.querySelector('.trade-defaults-toggle bdi').textContent.trim()
              && field.scrollWidth <= field.clientWidth + 1
          }))
          await selectParty()
          const stateOfDraft = async () => JSON.stringify([await $(party).inputValue(), await $('input[name=customer_id]').inputValue(),
            await $('[data-combobox-id=invoice-customer-id]').getAttribute('data-selected-id'), await identity(), await seen(total)])
          const selected = await stateOfDraft()
          stage = 'cancel unmatched search'
          const unused = choose('عميل تجريبي غير مسجل', 'Unregistered test customer')
          const options = await search(party, unused)
          await $(nameOf(party) + ' [role=status]').filter({hasText: choose('لا توجد نتائج مطابقة', 'No matching results found')}).waitFor()
          check('new name has no match', await options.count() === 0)
          await snap('no-match')
          await p.keyboard.press('Escape')
          await $(nameOf(party)).waitFor({state: 'hidden'})
          await frames(p)
          check('search cancel retains focus, selection and lines', await focused($(party)) && selected === await stateOfDraft())
          stage = 'cancel quick customer creation'
          const trigger = $('#invoice-create-customer')
          await p.evaluate(() => scrollTo(0, 66))
          await frames(p)
          const beforeDialog = await p.evaluate(() => scrollY)
          await sync('openQuickCustomerModal', () => trigger.click())
          const name = $('#quick-customer-name-' + lang)
          await name.waitFor()
          check('dialog focuses primary name', await focused(name))
          await name.fill(unused)
          await snap('quick-party')
          await sync('closeQuickCustomerModal', () => p.keyboard.press('Escape'))
          await $('#quick-customer-modal-title').waitFor({state: 'hidden'})
          await frames(p)
          check('modal cancel restores trigger and draft', await focused(trigger) && selected === await stateOfDraft() &&
            JSON.stringify(original) === JSON.stringify(await identity()))
          check('J42 Escape restores original scroll on a long invoice', beforeDialog > 0 && await p.evaluate(() => scrollY) === beforeDialog,
            {beforeDialog, afterDialog:await p.evaluate(() => scrollY)})
          await snap('cancelled', trigger)
          for (let attempt = 1; attempt <= 5; attempt++) {
            const beforeScrim = await p.evaluate(() => scrollY)
            stage = 'dismiss one layer by pointer'
            await sync('openQuickCustomerModal', () => trigger.click())
            await name.waitFor()
            const edge = await p.evaluate(() => {
              const dialog = document.querySelector('.dialog-shell[role=dialog]')
              window.qaOutsideClicks = 0
              window.qaGuard = new AbortController()
              window.qaPressPrevented = false
              document.addEventListener('mousedown', e => {window.qaPressPrevented = e.defaultPrevented}, {once:true})
              document.addEventListener('click', e => {if (!dialog.contains(e.target)) window.qaOutsideClicks++}, {capture:true, signal:window.qaGuard.signal})
              for (const button of document.querySelectorAll('button:not(:disabled),a[href]')) {
                if (dialog.contains(button)) continue
                const r = button.getBoundingClientRect()
                const x=r.x+r.width/2, y=r.y+r.height/2
                if (r.width && r.height && document.elementFromPoint(x,y) === dialog &&
                    document.elementsFromPoint(x,y).some(e => e === button || button.contains(e))) return {x,y,overButton:true}
              }
              throw new Error('No covered button behind the exposed backdrop')
            })
            stage = 'click verified scrim above a real control'
            await sync('closeQuickCustomerModal', () => p.mouse.click(edge.x, edge.y))
            await $('#quick-customer-modal-title').waitFor({state:'hidden'})
            await frames(p)
            const backdrop = await p.evaluate(() => ({outside:window.qaOutsideClicks,pressPrevented:window.qaPressPrevented,active:document.activeElement.tagName,
              trigger:document.activeElement===document.getElementById('invoice-create-customer'),disabled:document.getElementById('invoice-create-customer').disabled,
              dialog:!!document.querySelector('.dialog-shell[role=dialog]'),afterScrim:scrollY}))
            backdrop.unchanged = selected === await stateOfDraft()
            await frames(p)
            backdrop.stillFocused = await focused(trigger)
            backdrop.outside = await p.evaluate(() => {window.qaGuard.abort(); return window.qaOutsideClicks})
            check('J42 backdrop closes only the upper layer without click-through', backdrop.outside === 0 &&
              backdrop.pressPrevented && backdrop.trigger && backdrop.stillFocused && backdrop.unchanged && !await $('.dialog-shell:visible').count() && backdrop.afterScrim === beforeScrim, {attempt,overButton:edge.overButton,beforeScrim,...backdrop})
          }
          stage = 'explicit cancel via dialog footer'
          await p.evaluate(() => {
            const r=document.getElementById('invoice-create-customer').getBoundingClientRect()
            scrollTo(0, scrollY + r.top - 95)
          })
          await frames(p)
          const beforeCancel = await p.evaluate(() => scrollY)
          await sync('openQuickCustomerModal', () => trigger.click())
          await name.waitFor()
          await name.fill(unused)
          await sync('closeQuickCustomerModal', () => $('.dialog-shell button[wire\\:target="closeQuickCustomerModal"]').last().click())
          await $('#quick-customer-modal-title').waitFor({state:'hidden'})
          await frames(p)
          check('J42 cancel keeps original scroll, caller and draft', beforeCancel > 0 && await p.evaluate(() => scrollY) === beforeCancel &&
            await focused(trigger) && selected === await stateOfDraft(), {beforeCancel, afterCancel:await p.evaluate(() => scrollY)})
        })

        await run('J07', 'alternate sale unit', async () => {
          await editor()
          await add()
          stage = 'piece to pack conversion'
          const base = await unit.inputValue()
          const before = await stock()
          const pack = choose('حزمة', 'Pack')
          const options = await unit.evaluate(e => Array.from(e.options, o => ({name: o.text.trim(), value: o.value, enabled: !o.disabled})))
          const alternate = options.find(o => o.enabled && o.name === pack)
          if (!alternate || !await unit.isEnabled()) return gap('no authorized ST-301 Pack option')
          await sync('changeUnit', () => unit.selectOption(alternate.value))
          const after = await stock()
          check('five pieces per pack', base !== alternate.value && await unit.inputValue() === alternate.value &&
            /^\d+$/.test(before.available) && after.available === fixed(BigInt(before.available) * 2n, 1).replace(/\.0$/, ''),
          {pieces: before.available, packs: after.available})
          await snap('pack-stock', line)
          await line.locator('.line-product summary').first().click()
          stage = 'type quantity and retain focus through recalculation'
          await edit(price, '19.25')
          await edit(quantity, '2')
          check('Tab stays on the same row increment button', await focused(steps.last()))
          await verifyLine('2', '19.25', '38.50', alternate.value)
          for (const [width, height] of [[390, 844], [320, 720]]) {
            stage = 'phone unit, price and stepper at ' + width
            await p.setViewportSize({width, height})
            await frames(p)
            await center(line)
            await step(true)
            await verifyLine('3', '19.25', '57.75', alternate.value)
            await snap('pack-plus', line)
            const geometry = await line.locator('.line-unit select, .line-quantity input, .line-price input, [data-touch-stepper] button').evaluateAll(items =>
              items.map(e => {
                const r = e.getBoundingClientRect()
                return {width: Math.round(r.width), height: Math.round(r.height),
                  fits: r.left >= -1 && r.right <= innerWidth + 1 && r.top >= 0 && r.bottom <= innerHeight &&
                    e.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)),
                  ltr: e.tagName !== 'INPUT' || getComputedStyle(e).direction === 'ltr'}
              }))
            check('phone controls reachable and numeric direction preserved', geometry.length === 5 &&
              geometry.every(e => e.fits && e.ltr && e.width >= 44 && e.height >= 44), {geometry})
            await step(false)
            await verifyLine('2', '19.25', '38.50', alternate.value)
          }
          await p.setViewportSize({width: 1363, height: 936})
          await verifyLine('2', '19.25', '38.50', alternate.value)
          await snap('pack-return', line)
        })

        await run('J07', 'fractional quantity', async () => {
          await editor(390)
          const sku = process.env.CHECKOUT_FRACTION_SKU || code
          await add(sku, sku)
          stage = 'fractional eligibility and exact typed input'
          const quantum = await line.locator('[data-touch-stepper] [data-quantum]').getAttribute('data-quantum')
          const selected = await unit.inputValue()
          const eligible = /^0\.0{0,5}1$/.test(quantum)
          if (!eligible) gap('eligible fractional product absent, whole-unit refusal checked separately')
          // Choose prices that give exactly two money decimals even at the smallest step.
          const scale = eligible ? quantum.length - 2 : 3
          const digits = '375137'.slice(0, scale)
          const count = BigInt('2' + digits)
          const cents = 10n ** BigInt(scale)
          const rate = fixed(cents, 2)
          const typed = fixed(count, scale)
          await edit(price, rate)
          await edit(quantity, typed)
          check('typed digits preserved without rounding', await quantity.inputValue() === typed &&
            await unit.inputValue() === selected && await price.inputValue() === rate,
          {typed, quantum: onlyNumber(quantum), eligible})
          await snap('typed-fraction', line)
          if (!eligible) {
            stage = 'whole unit refuses fractional step'
            await sync('batchStepQuantity', () => steps.last().tap())
            check('invalid whole-unit tap cannot round or change the entry', await quantity.inputValue() === typed &&
              await quantity.getAttribute('aria-invalid') === 'true' && await $('[data-stepper-recovery-card]').isVisible())
            await snap('whole-unit-refusal', line)
            return
          }
          stage = 'eligible fractional stepper'
          check('fractional keyboard', await quantity.getAttribute('inputmode') === 'decimal')
          await verifyLine(typed, rate, fixed(count, 2), selected)
          await step(true)
          await verifyLine(fixed(count + 1n, scale), rate, fixed(count + 1n, 2), selected)
          await readable(unit, 'fractional unit label fits the closed selector')
          await snap('fraction-plus', line)
          await step(false)
          await verifyLine(typed, rate, fixed(count, 2), selected)
          await snap('fraction-minus', line)
        })

        const mode = async name => {
          stage = 'switch to ' + name
          const radio = $('#settlement-mode-' + name)
          await sync(null, () => radio.check(), 'settlement.mode')
          check('one active payment mode', await radio.isChecked() && await $('[name=settlement-mode]:checked').count() === 1)
        }
        const method = async value => {
          stage = 'switch to ' + value
          await sync(null, () => $('#settlement-method').selectOption(value), 'settlement.payment_method')
        }
        const tender = async value => {
          stage = 'enter tender ' + value
          await sync(null, () => $(amount).fill(value), 'settlement.amount')
          check('amount and focus retained after server response', await $(amount).inputValue() === value &&
            await focused($(amount)) && await $(amount).getAttribute('dir') === 'ltr')
        }
        async function settlement(kind, expectedAmount, originalAccount) {
          const account = $('#settlement-account')
          const id = await account.inputValue()
          const label = kind === 'cash' ? choose('الصندوق - ILS', 'Cash - ILS') : choose('بنك الأفق التجاري', 'Horizon Commercial Bank')
          const selected = await seen(account.locator('option:checked'))
          const receipt = await seen($('label[for=settlement-amount]'))
          const invoiceDate = await $('#invoice-issue-date').inputValue()
          check('receipt direction and eligible account', !!id && (!originalAccount || originalAccount === id) &&
            selected === (kind === 'cash' ? label : label + ' — ILS') && await $('#settlement-method').inputValue() === kind &&
            receipt.includes(choose('كم استلمت؟', 'How much did you receive?')) && receipt.includes('ILS'))
          check('date, amount and same-currency fields', !!invoiceDate &&
            await $('#settlement-payment_date').inputValue() === invoiceDate && await $(amount).inputValue() === expectedAmount &&
            !await $('#settlement-invoice_amount, #settlement-exchange_rate, #settlement-payment_currency_amount, #settlement-check_number, #settlement-currency').count())
          return id
        }
        async function remaining(value) {
          const el = $(summary)
          check('partial balance only', await el.isVisible() && (await seen(el)).includes(choose('متبقي الفاتورة بعد الترحيل', 'Invoice balance after posting')) &&
            await seen(el.locator('span[dir=ltr]')) === value && !await $(excess + ', #settlement-credit-help').count(), {expected: value})
        }
        async function preparePayment() {
          await editor()
          await selectParty()
          await add()
          await edit(price, item.sale)
          stage = 'unpaid defaults'
          check('unpaid, no stale fields or invented credit limit', await $('#settlement-mode-unpaid').isChecked() &&
            !await $('#settlement-method, #settlement-amount, #settlement-account, #settlement-payment_date, #settlement-prospective-summary, [data-cash-excess]').count() &&
            !await $('[data-entry-form] > [role=status]').filter({hasText: choose('حدّ الائتمان', 'credit limit')}).count() &&
            await seen(total) === '25.00 ILS')
        }

        await run('J10', 'mode transitions', async () => {
          await preparePayment()
          await mode('full')
          const cash = await settlement('cash', '25.00')
          stage = 'automatic full payment follows changed total'
          await edit(quantity, '2')
          await settlement('cash', '50.00', cash)
          check('full amount has no partial balance or change', await seen(total) === '50.00 ILS' &&
            !await $(summary + ', ' + excess).count())
          await snap('auto-full', $(amount))
          await mode('partial')
          await settlement('cash', '', cash)
          await tender('50.00')
          const error = $('#settlement-amount-error')
          check('partial rejects full amount with linked correction', await error.isVisible() &&
            (await seen(error)).includes(choose('أدخل مبلغًا أقل', 'Enter less than the invoice total')) &&
            await $(amount).getAttribute('aria-describedby') === 'settlement-amount-error' &&
            await $(amount).getAttribute('aria-invalid') === 'true')
          await remaining('—')
          await snap('partial-limit', $(amount))
          await tender('17.35')
          check('corrected amount clears error', !await error.count() && await $(amount).getAttribute('aria-invalid') !== 'true')
          await remaining('32.65 ILS')
          await method('bank_transfer')
          const bank = await settlement('bank_transfer', '17.35')
          check('bank transfer leaves cash account', bank !== cash)
          await remaining('32.65 ILS')
          await readable($('#settlement-method'), 'transfer method fits the closed selector')
          await readable($('#settlement-account'), 'bank name and currency fit the closed selector')
          await snap('bank-partial', $(summary))
          await mode('unpaid')
          check('unpaid hides receipt controls and balance', !await $('.settlement-choices select, .settlement-choices input:not([type=radio]), ' + summary + ', ' + excess).count())
          await mode('partial')
          await settlement('bank_transfer', '17.35', bank)
          await remaining('32.65 ILS')
          await method('cash')
          await settlement('cash', '17.35', cash)
          await tender('')
          await mode('full')
          await settlement('cash', '50.00', cash)
          await p.setViewportSize({width: 390, height: 844})
          await snap('restored-full', $(amount))
        })

        await run('J11', 'cash excess', async () => {
          await preparePayment()
          await edit(quantity, '2')
          await mode('full')
          const cash = await settlement('cash', '50.00')
          await p.setViewportSize({width: 390, height: 844})
          const choice = which => $(excess + ' input[name=cash-excess][value=' + which + ']')
          const status = $(excess + ' p[role=status]')
          async function alternatives(difference) {
            const change = $(excess + ' label:has(input[value=change])')
            const credit = $(excess + ' label:has(input[value=credit])')
            check('localized change and credit are separate, both show the excess',
              (await seen(change)).includes(choose('أرجِع للزبون', 'Give back to customer')) &&
              (await seen(credit)).includes(choose('اتركها رصيدًا للزبون', 'Keep as customer credit')) &&
              await seen(change.locator('bdi[dir=ltr]')) === difference + ' ILS' &&
              await seen(credit.locator('bdi[dir=ltr]')) === difference + ' ILS' && !await $(summary).count(), {difference})
            check('no implied excess decision', !await $(excess + ' input:checked').count() && !await status.count())
          }
          async function decide(which, kept) {
            stage = 'cash decision ' + which
            await sync(null, () => choice(which).check(), 'cashExcess')
            check('localized receipt shows only the amount kept', await choice(which).isChecked() &&
              await $(excess + ' input:checked').count() === 1 &&
              (await seen(status)).includes(choose('سيُسجَّل قبض', 'Receipt amount')) &&
              await seen(status.locator('bdi[dir=ltr]')) === kept + ' ILS' && await seen(total) === '50.00 ILS' &&
              !await $(summary).count(), {kept})
            await snap(which, $(excess))
          }
          await tender('56.25')
          await alternatives('6.25')
          await snap('undecided', $(excess))
          await decide('change', '50.00')
          await decide('credit', '56.25')
          await tender('56.26')
          await alternatives('6.26')
          await method('bank_transfer')
          await settlement('bank_transfer', '56.26')
          check('bank overpayment explains credit without offering cash change', !await $(excess).count() &&
            (await seen($('#settlement-credit-help'))).includes(choose('رصيدًا للزبون', 'customer credit')) &&
            await $(amount).getAttribute('aria-describedby') === 'settlement-credit-help')
          await snap('bank-credit', $(amount))
          await method('cash')
          await settlement('cash', '56.26', cash)
          await alternatives('6.26')
          await sync(null, () => choice('credit').check(), 'cashExcess')
          await mode('partial')
          check('partial overpayment gives correction and removes credit', await $('#settlement-amount-error').isVisible() &&
            !await $(excess + ', #settlement-credit-help').count())
          await remaining('—')
          await mode('full')
          await alternatives('6.26')
          await tender('50.00')
          check('exact tender clears choices and remaining', !await $(excess + ', ' + summary + ', #settlement-credit-help, #settlement-amount-error').count())
          await snap('exact', $(amount))
        })
        if (!fs.existsSync(path.join(state, 'clerk.json'))) {
          journey = 'J06'
          gap('missing restricted clerk fixture')
        } else {
          journey = 'setup'
          await ctx.clearCookies()
          await login(JSON.parse(fs.readFileSync(path.join(state, 'clerk.json'), 'utf8')))
          if (faults) note('FAIL', 'restricted clerk network or page errors', {count: faults})
          await run('J06', 'restricted invoice clerk', async () => {
            await editor(390, draftEdit)
            check('no quick customer action without management grant', !await $('#invoice-create-customer').count())
            await snap('clerk', $(party))
            const directory = await p.goto(origin + '/customers')
            check('direct customer directory denied', directory.status() === 403)
          })
        }
      } catch {
        note('FAIL', 'could not establish authenticated local session')
      } finally {
        await ctx.close()
        for (const id of ['J05', 'J06', 'J07', 'J10', 'J11']) {
          const subset = checks.filter(result => result.journey === id)
          const count = status => subset.filter(x => x.status === status).length
          const status = !subset.length ? 'NOT_RUN' : count('FAIL') ? 'FAIL' : count('MISSING') ? 'INCOMPLETE' : 'PASS'
          record({lang, journey: id, status, passed: count('PASS'), failed: count('FAIL'), missing: count('MISSING')})
          if (status !== 'PASS') process.exitCode = 1
        }
      }
    }
  } finally { await browser.close() }
}

main().catch(() => {
  console.error('Checkout harness stopped. Verify local endpoint, disposable state, output directory and browser setup.')
  process.exitCode = 1
})

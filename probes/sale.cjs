'use strict'
const fs = require('node:fs')
const assert = require('node:assert/strict')
const {execFileSync} = require('node:child_process')
const fixture = require('./fixture.json')
const sale = fixture.drafts.find(d => d.kind === 'sale')
const out = process.argv[2], group = process.env.GROUP
const [lang, kind] = group.split('-')
const ar = lang === 'ar', partial = kind === 'partial', credit = kind === 'credit'
const kept = partial ? '100' : credit ? '200' : '170'
const log = fs.readFileSync('serve.log','utf8')
const url = log.match(/^URL: (.*)$/m)[1]
assert.equal(url,'http://127.0.0.1:8088')
const creds = require(log.match(/^STATE_DIR: (.*)$/m)[1]+'/credentials.json')
const viewport = {width:390,height:844}
const report = {group, viewport, candidate:process.env.CANDIDATE, taps:[], passed:false}
fs.mkdirSync(out)
const clean = s => s.trim().replace(/\s+/g,' ')
async function run(browser) {
  const p = await browser.newPage({viewport,hasTouch:true,isMobile:true,locale:ar?'ar-PS':'en-GB',
    timezoneId:'Asia/Hebron',reducedMotion:'reduce'})
  p.setDefaultTimeout(16000)
  const $ = s => p.locator(s)
  const snap = name => p.screenshot({path:out+'/'+group+'-'+name+'.png',animations:'disabled'})
  const settle = () => p.waitForTimeout(950)
  async function edit(field, value) {
    await field.fill(value)
    await field.press('Tab')
    await settle()
  }
  async function choose(id, term) {
    await $('#'+id).fill(term)
    await $('[role=option]:visible').first().tap()
    await settle()
  }
  async function money(selector, expected) {
    await p.waitForFunction(([s,want])=>{
      const e=document.querySelector(s)
      return e?.getClientRects().length && getComputedStyle(e).visibility==='visible' &&
        e.innerText.trim().replace(/\s+/g,' ')===want
    }, [selector,expected+'.00 ILS'])
  }
  const action = $('#invoice-actions [data-mobile-confirm]')
  const panel = $('#sales-command-preview-panel')
  async function tap(button, label) {
    assert.equal(clean(await button.innerText()),label)
    await button.scrollIntoViewIfNeeded()
    const box = await button.boundingBox()
    assert.ok(box && box.height>=44 && box.width>=44)
    await button.tap()
    report.taps.push({label,box})
  }
  async function next(expected) {
    const result = await p.waitForFunction(()=>{
      if (/^\/invoices\/[A-Za-z0-9-]{12,64}$/.test(location.pathname)) return 'detail'
      if (document.querySelector('#sales-command-preview-panel')?.getClientRects().length) return 'review'
      return false
    })
    const observed = await result.jsonValue()
    report.steps.push(observed)
    assert.equal(observed,expected)
  }
  try {
    report.stage='login'
    await p.goto(url+'/login')
    await $('#email').fill(creds.email)
    await $('#password').fill(creds.password)
    await $('form:has(#email) button[type=submit]').tap()
    await p.waitForURL(u=>u.origin===url && u.pathname!=='/login')
    await p.goto(url+'/dashboard')
    if(await $('html').getAttribute('lang')!==lang)
      await $('form.app-locale-switch:has(input[value='+lang+']) button:visible').first().tap()
    await $('html[lang='+lang+']').waitFor()
    await p.goto(url+'/invoices/create')
    await $('html[lang='+lang+'][dir='+(ar?'rtl':'ltr')+']').waitFor()
    if (partial) {
      report.lookup=[]
      for(const [width,height] of [[1024,768],[1363,936],[1366,768]]) {
        report.stage='lookup-'+width
        await p.setViewportSize({width,height})
        await p.reload()
        const field=$('#invoice-product-search')
        await field.fill('ST-301')
        const result=$('[role=option]:visible').filter({hasText:'ST-301'}).first()
        await result.waitFor()
        await settle()
        const input=await field.boundingBox(), row=await result.boundingBox()
        await snap('lookup-'+width)
        report.lookup.push({width,height,input,row})
        assert.ok(input && row && row.y>=input.y+input.height && row.y<=input.y+input.height+24)
        assert.ok(row.x>=0 && row.x+row.width<=width && row.y+row.height<=height)
        await field.press('Escape')
      }
      await p.setViewportSize(viewport)
      await p.reload()
    }
    report.stage='create'
    await choose('invoice-customer-id','الندى')
    if(!await $('#invoice-due-date').isVisible()) await $('.trade-date-summary').tap()
    await edit($('#invoice-due-date'),fixture.dueDate)
    for(const [i,item] of sale.items.entries()) {
      report.stage='item-'+i
      await choose('invoice-product-search',item.code)
      await edit($('input[id^="invoice-line-"][id$="-quantity"]').nth(i),item.qty)
      await edit($('input[id^="invoice-line-"][id$="-unit-price"]').nth(i),item.unit)
    }
    report.stage='discount'
    await $('button[wire\\:click=toggleDiscountControl]').tap()
    await $('#sales-discount-type').selectOption('fixed')
    await edit($('#sales-discount-value'),sale.discount)
    await $('[data-document-total]:visible').filter({hasText:'170.00'}).first().waitFor()
    report.stage='tender'
    const mode = partial?'partial':'full'
    await $('label[for=settlement-mode-'+mode+']').tap()
    await settle()
    const amount=$('#settlement-amount')
    await edit(amount,partial?'100.00':'200.00')
    if(partial) {
      await money('#settlement-prospective-summary span[dir=ltr]','70')
    } else {
      const choice='[data-cash-excess] label:has(input[value='+kind+'])'
      await money(choice+' bdi','30')
      assert.equal(await $('[name=cash-excess]:checked').count(),0)
      await $(choice).tap()
      await money('[data-cash-excess] p[role=status] bdi',kept)
    }
    assert.match(await amount.inputValue(),partial?/^100(?:\.00)?$/:/^200(?:\.00)?$/)
    await amount.scrollIntoViewIfNeeded()
    await snap('tender')
    report.steps=[]
    const submit=async()=>{
      report.stage='sale-tap'
      await tap(action,ar?'مراجعة الفاتورة':'Review invoice')
      await next('review')
    }
    await submit()
    {
      for(const pass of [1,2]) {
        report.stage='review-'+pass
        await p.waitForSelector('#sales-command-preview-panel:focus')
        const section=panel.locator('section[aria-labelledby=settlement-review-heading]')
        await section.scrollIntoViewIfNeeded()
        const values=(await section.locator('[data-sale-outcome] dd bdi[dir=ltr]').allInnerTexts()).map(clean)
        report['review'+pass]=values
        assert.deepEqual(values,partial?['100.00 ILS','70.00 ILS']:['200.00 ILS','170.00 ILS','30.00 ILS'])
        const field=partial?'outstanding_invoice_amount':credit?'customer_credit':'return_change'
        const outcome=section.locator('[data-sale-outcome='+field+'] dt')
        assert.equal(await outcome.count(),1)
        if(!partial) assert.equal(clean(await outcome.innerText()),credit?(ar?'رصيد لصالح الزبون':'Customer credit'):(ar?'أعد للزبون':'Give back to the customer'))
        assert.ok(!(await panel.innerText()).includes('1.0000000000'))
        await snap('review-'+pass)
        if(pass===1) {
          report.stage='cancel'
          await tap(panel.locator('button[wire\\:click=cancelPreview]'),ar?'إلغاء المعاينة':'Cancel Preview')
          await panel.waitFor({state:'hidden'})
          await p.waitForSelector('#invoice-actions [data-mobile-confirm]:focus')
          await settle()
          report.restored=await action.evaluate(e=>{
            const r=e.getBoundingClientRect()
            return document.activeElement===e && r.top>=0 && r.bottom<=innerHeight &&
              e.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2))
          })
          assert.ok(report.restored)
          if(!partial) {
            assert.ok(await $('[name=cash-excess][value='+kind+']').isChecked())
            await money('[data-cash-excess] p[role=status] bdi',kept)
          } else await money('#settlement-prospective-summary span[dir=ltr]','70')
          await snap('restored')
          await submit()
        } else {
          report.stage='confirm-'+kind
          await tap(panel.locator('button[wire\\:click=confirmPost]'),ar?'اعتماد':'Confirm')
          await panel.waitFor({state:'hidden'})
          await next('detail')
        }
      }
    }
    report.stage='reload'
    const detail=p.url()
    assert.equal(new URL(detail).origin,url)
    await p.waitForLoadState('load')
    await p.reload()
    assert.equal(p.url(),detail)
    await $('tr[wire\\:key^="inv-alloc-"] a[data-row-link]').first().waitFor({state:'attached'})
    await snap('posted')
    report.stage='persistence'
    const proof=JSON.parse(execFileSync('bash',['document-proof','sale',new URL(detail).pathname.split('/').pop()],{encoding:'utf8'}))
    report.proof=proof
    for(const [key,value] of Object.entries({posted:1,allocations:1,payments:1,reversed:0,batches:2,lines:3,movementMatches:3,
      total:170,paid:kept,allocated:partial?100:170,due:partial?70:0,quantityDelta:-9}))
      assert.equal(String(proof[key]).replace(/\.0+$/,''),String(value),key)
    if (partial) {
      report.stage='tablet-detail'
      await p.setViewportSize({width:768,height:1024})
      await settle()
      await snap('tablet-detail')
      const lines=await $('h1 bdi[dir=ltr]').first().evaluate(e=>e.getClientRects().length)
      assert.equal(lines,1)
      report.stage='register'
      await p.setViewportSize({width:1366,height:768})
      await p.goto(url+'/invoices')
      await $('.trade-register').waitFor()
      assert.equal(clean(await $('.trade-register thead th').nth(3).innerText()),ar?'الإجمالي والرصيد':'Total and balance')
      await snap('register')
      report.stage='drawer'
      await p.setViewportSize({width:320,height:720})
      const toggle=$('header [aria-controls=app-sidebar]')
      await p.waitForFunction(()=>document.getElementById('app-sidebar').inert)
      await toggle.tap()
      await settle()
      const close=$('#app-sidebar button[aria-label][class*=shrink-0]').first()
      const box=await close.boundingBox()
      assert.ok(box && box.width>=44 && box.height>=44)
      await snap('drawer')
      await close.tap()
      await p.waitForSelector('header [aria-controls=app-sidebar]:focus')
      await p.waitForFunction(()=>document.getElementById('app-sidebar').inert)
      report.stage='receipt-summary'
      const record=$('.trade-register tbody tr').filter({has:$('a[data-row-link][href="'+detail+'"]')})
      await record.locator('[id^=collect-trade-]').tap()
      const modal=$('[role=dialog]:visible').first()
      await modal.locator('[data-payment-amount]').waitFor()
      await settle()
      await snap('receipt-summary')
      const summary=modal.locator('section[aria-label] dl').filter({hasText:'70.00'}).first()
      const last=summary.locator('dd').last()
      await last.waitFor()
      const remaining=await last.boundingBox(), footer=await modal.locator('.payment-dialog-actions').boundingBox()
      report.receipt={remaining,footer}
      assert.ok(remaining && footer && remaining.y>=0 && remaining.y+remaining.height<=footer.y)
      await modal.locator('.payment-dialog-actions button[type=button]').first().tap()
      await modal.waitFor({state:'hidden'})
    }
    if (credit) {
      report.stage='purchase-entry'
      const buy=fixture.drafts.find(d=>d.kind==='buy')
      await p.goto(url+'/purchases/create')
      await choose('purchase-vendor','الورّاق')
      if (!await $('#purchase-warehouse').inputValue()) {
        await $('#purchase-warehouse').selectOption({index:1})
        await settle()
      }
      await $('button[aria-controls=extendedDetailsDrawer][aria-expanded=false]').tap()
      await settle()
      await edit($('#purchase-due_date'),fixture.dueDate)
      await edit($('#supplier-number'),'IJ-'+lang+'-FOOTER')
      for (const [i,it] of buy.items.entries()) {
        await choose('purchase-product-search',it.code)
        await edit($('#line-quantity-'+i),it.qty)
        await edit($('#line-unit_cost-'+i),it.unit)
      }
      await $('button[wire\\:click=toggleDiscountControl]').tap()
      await $('#purchase-discount-type').selectOption('fixed')
      await edit($('#purchase-discount-value'),buy.discount)
      await $('[data-document-total]').filter({hasText:buy.total}).first().waitFor()
      await $('label[for=purchase-settlement-mode-partial]').tap()
      await settle()
      const paid=$('#purchase-settlement-amount')
      await edit(paid,buy.paid)
      assert.ok((await $('body').innerText()).includes(buy.remaining))
      report.purchase=[]
      await p.setViewportSize({width:320,height:720})
      for (const scale of [100,150,200]) {
        report.stage='purchase-'+scale
        await p.evaluate(n=>document.documentElement.style.fontSize=n+'%',scale)
        await paid.focus()
        await paid.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}))
        await settle()
        await snap('purchase-'+scale)
        const bar=$('footer[data-mobile-actions]')
        const rect=await bar.boundingBox(), input=await paid.boundingBox()
        const buttons=await bar.locator('button[data-row-mutation-action]:visible').evaluateAll(els=>els.map(e=>e.getBoundingClientRect().toJSON()))
        report.purchase.push({scale,rect,input,buttons})
        assert.ok(input && rect && input.y>=0 && input.y+input.height<=rect.y)
        assert.equal(buttons.length,2)
        assert.ok(buttons.every(b=>b.height>=44 && b.width>=44 && b.left>=0 && b.right<=320 && b.bottom<=720))
        assert.equal(await bar.locator('#purchase-confirm-hint').count(),0)
        assert.equal(await bar.locator('[data-mobile-confirm]').getAttribute('aria-describedby'),'purchase-confirm-hint')
        await $('#purchase-confirm-hint').waitFor()
      }
    }
    report.passed=true
  } catch(error) {
    report.error=error.name
    if(report.stage!=='login' && new URL(p.url()).origin===url && !p.url().includes('/login'))
      await snap('failure').catch(()=>{})
    throw error
  } finally {
    fs.writeFileSync(out+'/'+group+'.json',JSON.stringify(report,null,2))
    console.log('VERIFY',group,report.stage,report.passed)
  }
}
;(async()=>{
  const browser=await require('./browser.cjs')()
  try {await run(browser)} finally {await browser.close()}
})().catch(()=>{process.exitCode=1})

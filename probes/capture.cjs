// Call once per language in the authenticated disposable gates.cjs session.
const fs = require('node:fs')
const assert = require('node:assert/strict')
const path = require('node:path')
module.exports = async function capture(page,origin,f,lang,out){
  assert.equal(origin,'http://127.0.0.1:8088')
  assert(['ar','en'].includes(lang))
  const routes = [
    ['purchase',f.purchase.public_id],['purchase-return',f.purchase_return.public_id],
    ['vendor-payment',f.vendor_payment.public_id],['vendor-statement',f.vendor.public_id],
    ['quotation',f.quoteKey],['invoice',f.sales_invoice.public_id],
    ['return',f.sales_return.public_id],['payment',f.customer_payment.public_id],
    ['statement',f.customer.public_id],['quotation',f.printLongKey],['purchase',f.printBuyKey]
  ]
  fs.mkdirSync(out,{recursive:true})
  for(const [i,[route,key]] of routes.entries()){
    assert(key && /^[a-zA-Z0-9-]+$/.test(key))
    const label=i===9?'long':i===10?'longBuy':'W'+(111+i)
    const prefix=path.join(out,label+'-'+lang+'-')
    const url=origin+'/pdf/'+route+'/'+key+'?locale='+lang+'&format='
    const r=await page.request.get(url+'pdf',{maxRedirects:0})
    assert.equal(r.status(),200)
    assert.match(r.headers()['content-type'],/^application\/pdf/)
    const bytes=await r.body()
    assert.equal(bytes.subarray(0,5).toString(),'%PDF-')
    fs.writeFileSync(prefix+'pdf.pdf',bytes,{flag:'wx'})
    await r.dispose()
    const p=await page.context().newPage()
    await p.route("**/*",r=>new URL(r.request().url()).origin===origin?r.continue():r.abort())
    try{
      await p.emulateMedia({media:'print'})
      const resp=await p.goto(url+'print')
      assert.equal(resp.status(),200)
      assert.equal(p.url(),url+'print')
      assert.equal(await p.locator('html').getAttribute('lang'),lang)
      assert.equal(await p.locator('html').getAttribute('dir'),lang==='ar'?'rtl':'ltr')
      await p.evaluate(()=>document.fonts.ready)
      assert.equal(await p.locator('.print-controls :is(a,button):visible').count(),0)
      for(const mode of (i===2||i===7)?['print','58','80']:['print']){
        const size=mode==='print'?{format:'A4'}:{width:mode+'mm',height:'240mm'}
        const bytes=await p.pdf({...size,printBackground:false,displayHeaderFooter:false,scale:1})
        fs.writeFileSync(prefix+mode+'.pdf',bytes,{flag:'wx'})
      }
    }finally{await p.close()}
  }
}

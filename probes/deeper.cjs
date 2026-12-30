const fs=require('fs'),audit=require('./checks/audit.cjs'),out=process.argv[2],log=fs.readFileSync('serve.log','utf8'),url=log.match(/URL: (.*)/)[1],creds=require(log.match(/STATE_DIR: (.*)/)[1]+'/credentials.json')
if(url !== 'http://127.0.0.1:8088')throw Error('Use a disposable ReleaseUi session on loopback');
fs.mkdirSync(out)
;(async()=>{const b=await require('./browser.cjs')()
try{
for(const lang of ['ar','en']){
const p=await b.newPage({viewport:{width:1363,height:936},deviceScaleFactor:1,locale:lang==='ar'?'ar-PS':'en-GB',timezoneId:'Asia/Hebron',colorScheme:'light',reducedMotion:'reduce'})
p.setDefaultTimeout(30000)
async function snap(name){await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))})
const {width,height}=p.viewportSize(),key=out+'/'+name+'__'+lang+'__'+width+'x'+height
const a=await p.evaluate(audit);fs.writeFileSync(key+'.json',JSON.stringify(a));await p.screenshot({path:key+'.png',animations:'disabled',caret:'hide'});console.log(key,a.overflow,a.fields.filter(x=>x.problems.length).length)}
await p.goto(url+'/login')
if(await p.locator('html').getAttribute('lang')===lang)await snap('login')
await p.fill('#email',creds.email);await p.fill('#password',creds.password);await p.locator('form:has(#email) button[type=submit]').click();await p.waitForTimeout(1300);console.log(p.url(),await p.locator('h1').allTextContents());await p.goto(url+'/dashboard');console.log(p.url())
if(await p.locator('html').getAttribute('lang')!==lang){await p.locator('form.app-locale-switch:has(input[value='+lang+']) button').first().evaluate(e=>e.click());await p.waitForSelector('html[lang='+lang+']')}
if(url!=='http://127.0.0.1:8088')throw Error('unexpected URL')
const {fixtures}=require(log.match(/STATE_DIR: (.*)/)[1]+'/state.json')
let results=[]
async function capture(name,path){
 const u=url+'/'+path
 const rr=await p.goto(u)
 let result={name,status:rr.status(),redirect:p.url()!==u}
 results.push(result)
 if(rr.status()!==200||result.redirect)return
 for(const [width,height] of [[1363,936],[390,844],[320,720]]){
  await p.setViewportSize({width,height});await p.waitForTimeout(180);await snap('route-'+name)
 }
 await p.setViewportSize({width:1363,height:936})
}
for(const [type,kind,trigger] of [['invoices','customer','invoice'],['quotations','customer','quotation'],['purchases','vendor','purchase']]){
 try{
 await p.goto(url+'/'+type+'/create')
 const open='#'+trigger+'-create-'+kind
 await p.locator(open).click({timeout:6000})
 const modal=p.locator('#quick-'+kind+'-modal-title')
 await modal.waitFor({timeout:8000})
 const submit=p.locator('[role=dialog]:visible button[wire\\:click="saveQuick'+(kind==='customer'?'Customer':'Vendor')+'"]')
 if(kind==='customer'){
  await p.fill('#quick-customer-name-'+lang,lang==='en'?'Synthetic duplicate':'اسم مكرر')
  await p.fill('#quick-customer-code','CUST-BASE')
 }
 await submit.click({timeout:6000})
 const expected='#quick-'+kind+'-'+(kind==='customer'?'code':'name-'+lang)
 const invalid=p.locator(expected)
 await p.waitForFunction(id=>document.querySelector(id)?.getAttribute('aria-invalid')==='true',expected,{timeout:6400})
 await p.waitForTimeout(320)
 let observation={name:'quick-'+trigger,focus:await invalid.evaluate(x=>x===document.activeElement),linked:await invalid.evaluate(x=>Boolean(x.getAttribute('aria-describedby')?.split(' ').some(id=>document.getElementById(id)?.textContent.trim()))),parent:await p.locator('[data-form-attention]').count()}
 await snap('invalid-'+trigger)
 await p.keyboard.press('Escape')
 await modal.waitFor({state:'hidden',timeout:6000})
 await p.waitForTimeout(350)
 observation.restored=await p.evaluate(id=>document.activeElement.id===id.slice(1),open)
 results.push(observation);console.log('VERIFY',lang,JSON.stringify(observation))
 }catch(e){console.log('GAP',lang,trigger,e.message.substring(0,160));results.push({name:'quick-'+trigger,failed:true})}
}
const routes={W032:'products/productID/edit',W033:'products/productID',W047:'customers/customerID/edit',W048:'customers/customerID/statement',W049:'customers/customerID',W057:'invoices/sales_invoiceID',W061:'returns/sales_returnID',W064:'payments/customer_paymentID',W077:'purchases/purchaseID',W078:'purchases/purchaseID/returns/create',W080:'purchase-returns/purchase_returnID',W084:'vendors/vendorID/edit',W085:'vendors/vendorID',W088:'vendor-payments/vendor_paymentID',W092:'money/accounts/accountID',W095:'money/transfers/transferID','W097-incoming':'money/checks/create/incoming','W097-outgoing':'money/checks/create/outgoing',W101:'expenses/expenseID',W106:'employees/employeeID/edit',W107:'employees/employeeID'}
for(const [k,v] of Object.entries(routes)){
 try{
 const path=v.replace(/([a-z_]+)ID/,(_,key)=>{const id=fixtures[key]?.public_id;if(!id||!/^[a-z0-9-]+$/i.test(id))throw Error('missing fixture '+key);return id})
 await capture(k,path)
 }catch(e){results.push({name:k,failed:true});console.log('GAP',k,e.message.slice(0,112))}
}
for(const [k,v] of Object.entries({W111:['purchase','purchase'],W112:['purchase-return','purchase_return'],W113:['vendor-payment','vendor_payment'],W114:['vendor-statement','vendor'],W116:['invoice','sales_invoice'],W117:['return','sales_return'],W118:['payment','customer_payment'],W119:['statement','customer']})){
 try {
 const f=fixtures[v[1]].public_id
 if(!f)throw Error('missing fixture')
 const pdf=await p.request.get(url+'/pdf/'+v[0]+'/'+f+'?locale='+lang,{timeout:40000,maxRedirects:0})
 const data=await pdf.body()
 const ok=pdf.ok()&&data.subarray(0,5).toString()==='%PDF-'
 results.push({name:k,status:pdf.status(),ok})
 if(ok)fs.writeFileSync(out+'/'+k+'-'+lang+'.pdf',data)
 await pdf.dispose()
 }catch(e){results.push({name:k,failed:true});console.log('GAP',k,e.message.slice(0,100))}
}
fs.writeFileSync(out+'/results-'+lang+'.json',JSON.stringify(results,null,2))
await p.close()
}
}finally{await b.close()}})()
